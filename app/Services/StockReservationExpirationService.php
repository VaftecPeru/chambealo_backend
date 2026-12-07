<?php

namespace App\Services;

use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Expira reservas de stock vencidas de forma idempotente, ordenada
 * y segura frente a pagos inciertos o concurrencia.
 */
class StockReservationExpirationService
{
    public function __construct(
        private readonly PaymentReconciliationService $reconciliationService,
        private readonly AuditService $auditService,
    ) {
    }

    /**
     * Procesa un lote de pedidos cuya reserva ha superado el TTL.
     *
     * @return array{
     *   scanned: int,
     *   expired: int,
     *   reconciled_paid: int,
     *   deferred_uncertain: int,
     *   skipped: int,
     *   released_units: int
     * }
     */
    public function expireDueReservations(
        ?int $ttlMinutes = null,
        ?int $batchSize = null,
        ?CarbonInterface $now = null,
    ): array {
        $now ??= now();
        $resolvedTtl = max(1, $ttlMinutes ?? (int) config('inventory.reservation_ttl_minutes', 30));
        $resolvedBatch = max(1, $batchSize ?? (int) config('inventory.expiration_batch_size', 100));
        $cutoff = $now->copy()->subMinutes($resolvedTtl);

        $candidateIds = Order::query()
            ->whereIn('status', [Order::STATUS_CHECKOUT, Order::STATUS_PAYMENT_PENDING])
            ->whereNull('stock_released_at')
            ->where(function ($query) use ($now, $cutoff) {
                $query->where(function ($withExpiry) use ($now) {
                    $withExpiry->whereNotNull('reservation_expires_at')
                        ->where('reservation_expires_at', '<=', $now);
                })->orWhere(function ($withoutExpiry) use ($cutoff) {
                    $withoutExpiry->whereNull('reservation_expires_at')
                        ->where('created_at', '<=', $cutoff);
                });
            })
            ->orderBy('id')
            ->limit($resolvedBatch)
            ->pluck('id');

        $summary = [
            'scanned' => $candidateIds->count(),
            'expired' => 0,
            'reconciled_paid' => 0,
            'deferred_uncertain' => 0,
            'skipped' => 0,
            'released_units' => 0,
        ];

        foreach ($candidateIds as $orderPrimaryId) {
            $result = $this->expireOrderById((int) $orderPrimaryId, $now, $resolvedTtl);
            $outcome = $result['outcome'];

            if (isset($summary[$outcome])) {
                $summary[$outcome]++;
            } else {
                $summary['skipped']++;
            }

            $summary['released_units'] += (int) $result['released_units'];
        }

        return $summary;
    }

    /**
     * Intenta expirar o conciliar un pedido individual dentro de una transacción con lockForUpdate.
     *
     * @return array{outcome: string, released_units: int}
     */
    public function expireOrderById(
        int $orderPrimaryId,
        ?CarbonInterface $now = null,
        ?int $ttlMinutes = null,
    ): array {
        $now ??= now();
        $resolvedTtl = max(1, $ttlMinutes ?? (int) config('inventory.reservation_ttl_minutes', 30));
        $cutoff = $now->copy()->subMinutes($resolvedTtl);

        return DB::transaction(function () use ($orderPrimaryId, $now, $cutoff) {
            $order = Order::whereKey($orderPrimaryId)->lockForUpdate()->first();

            if (!$order || $order->stock_released_at !== null) {
                return ['outcome' => 'skipped', 'released_units' => 0];
            }

            if (!in_array($order->status, [Order::STATUS_CHECKOUT, Order::STATUS_PAYMENT_PENDING], true)) {
                return ['outcome' => 'skipped', 'released_units' => 0];
            }

            if (!$this->isReservationDue($order, $now, $cutoff)) {
                return ['outcome' => 'skipped', 'released_units' => 0];
            }

            $reconciliation = $this->reconciliationService->reconcile($order);

            if ($reconciliation === PaymentReconciliationService::OUTCOME_PAID) {
                $oldValues = $order->toArray();
                $order->update(['status' => Order::STATUS_PAID]);
                $fresh = $order->fresh();

                $this->auditService->recordModel(
                    $fresh,
                    'reconciled_paid',
                    $oldValues,
                    $fresh->toArray(),
                    "Pedido {$order->order_id} conciliado como pagado",
                    null,
                    (int) $order->user_id,
                );

                return ['outcome' => 'reconciled_paid', 'released_units' => 0];
            }

            if ($reconciliation !== PaymentReconciliationService::OUTCOME_RELEASABLE) {
                return ['outcome' => 'deferred_uncertain', 'released_units' => 0];
            }

            $releasedUnits = $this->releaseReservedStock($order);

            $oldValues = $order->toArray();
            $order->update([
                'status' => Order::STATUS_CANCELLED,
                'stock_released_at' => $now,
            ]);
            $fresh = $order->fresh();

            $this->auditService->recordModel(
                $fresh,
                'reservation_expired',
                $oldValues,
                $fresh->toArray(),
                "Reserva de pedido {$order->order_id} expirada automaticamente",
                null,
                (int) $order->user_id,
            );

            return ['outcome' => 'expired', 'released_units' => $releasedUnits];
        }, 3);
    }

    private function isReservationDue(Order $order, CarbonInterface $now, CarbonInterface $cutoff): bool
    {
        if ($order->reservation_expires_at !== null) {
            return $order->reservation_expires_at->lessThanOrEqualTo($now);
        }

        return $order->created_at !== null && $order->created_at->lessThanOrEqualTo($cutoff);
    }

    private function releaseReservedStock(Order $order): int
    {
        $itemsToRelease = collect($order->items ?? [])
            ->map(function ($item) {
                $quantity = (int) ($item['quantity'] ?? 0);
                $productId = $item['product_id'] ?? null;

                if ($quantity < 1 || !$productId) {
                    throw new \RuntimeException('Detalle de inventario del pedido inválido.');
                }

                return [
                    'product_id' => (int) $productId,
                    'quantity' => $quantity,
                ];
            })
            ->groupBy('product_id')
            ->map(fn ($group, $productId) => [
                'product_id' => (int) $productId,
                'quantity' => (int) $group->sum('quantity'),
            ])
            ->sortKeys()
            ->values();

        $releasedUnits = 0;

        foreach ($itemsToRelease as $item) {
            $quantity = $item['quantity'];
            $productId = $item['product_id'];

            $product = Product::where('product_id', $productId)
                ->when($order->tenant_id !== null, function ($query) use ($order) {
                    $query->where(function ($tenantQuery) use ($order) {
                        $tenantQuery->where('tenant_id', $order->tenant_id)
                            ->orWhereNull('tenant_id');
                    });
                })
                ->lockForUpdate()
                ->first();

            if (!$product) {
                throw new \RuntimeException('No se pudo restaurar el stock del pedido expirado.');
            }

            $stockBefore = (int) $product->stock;
            if ($stockBefore + $quantity > 2147483647) {
                throw new \RuntimeException('El stock excede el limite permitido.');
            }

            $product->increment('stock', $quantity);

            InventoryMovement::create([
                'product_id' => $product->product_id,
                'performed_by' => (int) $order->user_id,
                'tenant_id' => $product->tenant_id,
                'type' => 'in',
                'quantity' => $quantity,
                'stock_before' => $stockBefore,
                'stock_after' => $stockBefore + $quantity,
                'reason' => 'Expiracion automatica de reserva de pedido',
                'reference_type' => 'order',
                'reference_id' => $order->order_id,
            ]);

            $releasedUnits += $quantity;
        }

        return $releasedUnits;
    }
}
