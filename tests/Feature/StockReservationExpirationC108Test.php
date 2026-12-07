<?php

namespace Tests\Feature;

use App\Jobs\ExpireStockReservationsJob;
use App\Models\Audit;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\PaymentReconciliationService;
use App\Services\StockReservationExpirationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * C-108: Expiración segura de reservas de stock, conciliación de pagos e idempotencia.
 */
class StockReservationExpirationC108Test extends TestCase
{
    use RefreshDatabase;

    private function acting(User $user): static
    {
        if ($user->tenant_id !== null) {
            $this->createTestTenant((int) $user->tenant_id);
        }

        return $this->withHeaders([
            'Authorization' => 'Bearer ' . auth('api')->login($user),
            'Accept' => 'application/json',
        ]);
    }

    private function createProductFixture(int $tenantId, int $stock = 20, string $suffix = 'c108'): Product
    {
        $this->createTestTenant($tenantId);

        $owner = User::factory()->vendor()->create(['tenant_id' => $tenantId]);

        $brand = Brand::create([
            'user_id' => $owner->user_id,
            'brand_name' => "Marca {$suffix}-{$tenantId}",
            'visibility_status' => 'visible',
        ]);
        DB::table('brands')->where('brand_id', $brand->brand_id)->update(['tenant_id' => $tenantId]);

        $category = Category::create([
            'name' => "Categoria {$suffix}-{$tenantId}",
            'slug' => "cat-{$suffix}-{$tenantId}-" . uniqid(),
        ]);
        DB::table('categories')->where('category_id', $category->category_id)->update(['tenant_id' => $tenantId]);

        $product = Product::create([
            'brand_id' => $brand->brand_id,
            'category_id' => $category->category_id,
            'name' => "Producto {$suffix}-{$tenantId}",
            'slug' => "prod-{$suffix}-{$tenantId}-" . uniqid(),
            'price' => 50.00,
            'stock' => $stock,
            'status' => 'active',
        ]);
        DB::table('products')->where('product_id', $product->product_id)->update(['tenant_id' => $tenantId]);

        return $product->fresh();
    }

    private function createOrderViaApi(User $customer, array $items): Order
    {
        $response = $this->acting($customer)->postJson('/api/orders', [
            'items' => $items,
            'shipping_address' => ['city' => 'Lima', 'street' => 'Av. Arequipa 100'],
            'billing_address' => ['city' => 'Lima', 'street' => 'Av. Arequipa 100'],
        ])->assertCreated();

        return Order::where('order_id', $response->json('order.order_id'))->firstOrFail();
    }

    public function test_configurable_ttl_expires_only_due_orders_and_supports_created_at_fallback(): void
    {
        config(['inventory.reservation_ttl_minutes' => 15]);

        $customer = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createProductFixture(1, 20, 'ttl');

        // Pedido 1: dentro de TTL (creado con 15 min)
        $activeOrder = $this->createOrderViaApi($customer, [
            ['product_id' => $product->product_id, 'quantity' => 3],
        ]);
        $this->assertNotNull($activeOrder->reservation_expires_at);
        $this->assertTrue(
            $activeOrder->reservation_expires_at->greaterThan(now()->addMinutes(10))
        );

        // Pedido 2: reserva vencida por reservation_expires_at
        $expiredOrder = $this->createOrderViaApi($customer, [
            ['product_id' => $product->product_id, 'quantity' => 4],
        ]);
        $expiredOrder->reservation_expires_at = now()->subMinute();
        $expiredOrder->save();

        // Pedido 3: legacy sin reservation_expires_at, usando fallback de TTL configurable sobre created_at
        $legacyExpiredOrder = $this->createOrderViaApi($customer, [
            ['product_id' => $product->product_id, 'quantity' => 2],
        ]);
        DB::table('orders')->where('id', $legacyExpiredOrder->id)->update([
            'reservation_expires_at' => null,
            'created_at' => now()->subMinutes(16),
        ]);

        $this->assertSame(11, $product->fresh()->stock);

        $summary = app(StockReservationExpirationService::class)->expireDueReservations();

        $this->assertSame(2, $summary['scanned']);
        $this->assertSame(2, $summary['expired']);
        $this->assertSame(6, $summary['released_units']);

        $this->assertSame(17, $product->fresh()->stock);
        $this->assertSame(Order::STATUS_CHECKOUT, $activeOrder->fresh()->status);
        $this->assertNull($activeOrder->fresh()->stock_released_at);

        $this->assertSame(Order::STATUS_CANCELLED, $expiredOrder->fresh()->status);
        $this->assertNotNull($expiredOrder->fresh()->stock_released_at);
        $this->assertSame(Order::STATUS_CANCELLED, $legacyExpiredOrder->fresh()->status);
        $this->assertNotNull($legacyExpiredOrder->fresh()->stock_released_at);

        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->product_id,
            'type' => 'in',
            'quantity' => 4,
            'reference_type' => 'order',
            'reference_id' => $expiredOrder->order_id,
            'tenant_id' => 1,
        ]);

        $this->assertDatabaseHas('audits', [
            'entity_type' => 'Order',
            'entity_id' => $expiredOrder->id,
            'action' => 'reservation_expired',
            'tenant_id' => 1,
        ]);
    }

    public function test_uncertain_and_active_payments_block_stock_release_fail_closed(): void
    {
        $customer = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createProductFixture(1, 30, 'uncertain');

        $uncertainStatuses = ['creating', 'creation_uncertain', 'pending', 'approved'];
        $orders = [];

        foreach ($uncertainStatuses as $idx => $paymentStatus) {
            $order = $this->createOrderViaApi($customer, [
                ['product_id' => $product->product_id, 'quantity' => 2],
            ]);
            $order->update([
                'status' => Order::STATUS_PAYMENT_PENDING,
                'reservation_expires_at' => now()->subMinutes(45),
            ]);

            Payment::create([
                'order_id' => $order->order_id,
                'email' => $customer->email,
                'amount' => 28.57,
                'currency' => 'USD',
                'status' => $paymentStatus,
                'gateway' => 'paypal',
                'payment_id' => $paymentStatus === 'creating' || $paymentStatus === 'creation_uncertain'
                    ? null
                    : "PP-UNCERTAIN-{$idx}",
                'tenant_id' => 1,
                'user_id' => $customer->user_id,
            ]);

            $orders[] = $order;
        }

        $this->assertSame(22, $product->fresh()->stock);

        $summary = app(StockReservationExpirationService::class)->expireDueReservations();

        $this->assertSame(4, $summary['scanned']);
        $this->assertSame(0, $summary['expired']);
        $this->assertSame(4, $summary['deferred_uncertain']);
        $this->assertSame(0, $summary['released_units']);
        $this->assertSame(22, $product->fresh()->stock);

        foreach ($orders as $order) {
            $fresh = $order->fresh();
            $this->assertSame(Order::STATUS_PAYMENT_PENDING, $fresh->status);
            $this->assertNull($fresh->stock_released_at);
        }
    }

    public function test_reconciliation_marks_paid_orders_without_releasing_stock_and_releases_failed_or_cancelled(): void
    {
        $customer = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createProductFixture(1, 25, 'reconcile');

        // Caso 1: pago creation_uncertain que el proveedor confirma capturado/pagado
        $paidOrder = $this->createOrderViaApi($customer, [
            ['product_id' => $product->product_id, 'quantity' => 3],
        ]);
        $paidOrder->update([
            'status' => Order::STATUS_PAYMENT_PENDING,
            'reservation_expires_at' => now()->subMinutes(40),
        ]);
        Payment::create([
            'order_id' => $paidOrder->order_id,
            'email' => $customer->email,
            'amount' => 42.86,
            'currency' => 'USD',
            'status' => 'creation_uncertain',
            'gateway' => 'paypal',
            'payment_id' => null,
            'tenant_id' => 1,
            'user_id' => $customer->user_id,
        ]);

        // Caso 2: pago definitivamente fallido -> debe expirar y liberar stock
        $failedOrder = $this->createOrderViaApi($customer, [
            ['product_id' => $product->product_id, 'quantity' => 2],
        ]);
        $failedOrder->update([
            'status' => Order::STATUS_PAYMENT_PENDING,
            'reservation_expires_at' => now()->subMinutes(40),
        ]);
        Payment::create([
            'order_id' => $failedOrder->order_id,
            'email' => $customer->email,
            'amount' => 28.57,
            'currency' => 'USD',
            'status' => 'failed',
            'gateway' => 'paypal',
            'payment_id' => 'PP-FAILED-1',
            'tenant_id' => 1,
            'user_id' => $customer->user_id,
        ]);

        // Caso 3: pago cancelado por el usuario -> debe expirar y liberar stock
        $cancelledPaymentOrder = $this->createOrderViaApi($customer, [
            ['product_id' => $product->product_id, 'quantity' => 1],
        ]);
        $cancelledPaymentOrder->update([
            'status' => Order::STATUS_CHECKOUT,
            'reservation_expires_at' => now()->subMinutes(40),
        ]);
        Payment::create([
            'order_id' => $cancelledPaymentOrder->order_id,
            'email' => $customer->email,
            'amount' => 14.29,
            'currency' => 'USD',
            'status' => 'cancelled',
            'gateway' => 'paypal',
            'payment_id' => 'PP-CANCELLED-1',
            'tenant_id' => 1,
            'user_id' => $customer->user_id,
        ]);

        $reconciler = new PaymentReconciliationService();
        $reconciler->setExternalResolver(function (Payment $payment) use ($paidOrder): ?string {
            if ($payment->order_id === $paidOrder->order_id) {
                return 'paid';
            }

            return null;
        });
        $this->app->instance(PaymentReconciliationService::class, $reconciler);

        try {
            $summary = app(StockReservationExpirationService::class)->expireDueReservations();
        } finally {
            $reconciler->setExternalResolver(null);
            $this->app->forgetInstance(PaymentReconciliationService::class);
        }

        $this->assertSame(3, $summary['scanned']);
        $this->assertSame(1, $summary['reconciled_paid']);
        $this->assertSame(2, $summary['expired']);
        $this->assertSame(3, $summary['released_units']);

        $this->assertSame(Order::STATUS_PAID, $paidOrder->fresh()->status);
        $this->assertNull($paidOrder->fresh()->stock_released_at);
        $this->assertSame(22, $product->fresh()->stock);

        $this->assertSame(Order::STATUS_CANCELLED, $failedOrder->fresh()->status);
        $this->assertNotNull($failedOrder->fresh()->stock_released_at);

        $this->assertSame(Order::STATUS_CANCELLED, $cancelledPaymentOrder->fresh()->status);
        $this->assertNotNull($cancelledPaymentOrder->fresh()->stock_released_at);

        $this->assertDatabaseHas('audits', [
            'entity_type' => 'Order',
            'entity_id' => $paidOrder->id,
            'action' => 'reconciled_paid',
        ]);
    }

    public function test_expiration_job_and_artisan_command_are_idempotent_without_double_restock(): void
    {
        $customer = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createProductFixture(1, 15, 'idempotent');

        $order = $this->createOrderViaApi($customer, [
            ['product_id' => $product->product_id, 'quantity' => 5],
        ]);
        $order->update(['reservation_expires_at' => now()->subMinutes(10)]);

        $this->assertSame(10, $product->fresh()->stock);

        // Ejecutar comando Artisan 2 veces + Job síncrono 2 veces
        $this->artisan('orders:expire-reservations')->assertSuccessful();
        $this->artisan('orders:expire-reservations', ['--ttl' => 10, '--batch' => 50])->assertSuccessful();
        ExpireStockReservationsJob::dispatchSync();
        ExpireStockReservationsJob::dispatchSync();

        $this->assertSame(15, $product->fresh()->stock);

        $inMovements = InventoryMovement::where('reference_type', 'order')
            ->where('reference_id', $order->order_id)
            ->where('type', 'in')
            ->count();

        $this->assertSame(1, $inMovements);

        // Verificar también la opción --queue
        Queue::fake();
        $this->artisan('orders:expire-reservations', ['--queue' => true, '--ttl' => 20, '--batch' => 25])
            ->assertSuccessful();
        Queue::assertPushed(ExpireStockReservationsJob::class);
    }

    public function test_manual_cancellation_and_expiration_race_never_double_releases_stock(): void
    {
        $customer = User::factory()->create(['tenant_id' => 1]);
        $productA = $this->createProductFixture(1, 10, 'race-a');
        $productB = $this->createProductFixture(1, 10, 'race-b');

        // Caso A: cancelación manual ocurre primero; expiración posterior se omite
        $orderManualFirst = $this->createOrderViaApi($customer, [
            ['product_id' => $productA->product_id, 'quantity' => 2],
            ['product_id' => $productB->product_id, 'quantity' => 3],
        ]);
        $orderManualFirst->update(['reservation_expires_at' => now()->subMinutes(5)]);

        $this->acting($customer)
            ->patchJson("/api/orders/{$orderManualFirst->order_id}/cancel")
            ->assertOk();

        $this->assertNotNull($orderManualFirst->fresh()->stock_released_at);

        $secondPass = app(StockReservationExpirationService::class)
            ->expireOrderById($orderManualFirst->id);
        $this->assertSame('skipped', $secondPass['outcome']);
        $this->assertSame(0, $secondPass['released_units']);

        // Caso B: expiración automática ocurre primero; cancelación manual posterior recibe 422
        $orderExpireFirst = $this->createOrderViaApi($customer, [
            ['product_id' => $productB->product_id, 'quantity' => 4],
            ['product_id' => $productA->product_id, 'quantity' => 1],
        ]);
        $orderExpireFirst->update(['reservation_expires_at' => now()->subMinutes(5)]);

        $firstPass = app(StockReservationExpirationService::class)
            ->expireOrderById($orderExpireFirst->id);
        $this->assertSame('expired', $firstPass['outcome']);
        $this->assertSame(5, $firstPass['released_units']);

        $this->acting($customer)
            ->patchJson("/api/orders/{$orderExpireFirst->order_id}/cancel")
            ->assertUnprocessable();

        // Repetir expiración directa sobre ambos pedidos no altera inventario
        $repeatA = app(StockReservationExpirationService::class)->expireOrderById($orderManualFirst->id);
        $repeatB = app(StockReservationExpirationService::class)->expireOrderById($orderExpireFirst->id);
        $this->assertSame('skipped', $repeatA['outcome']);
        $this->assertSame('skipped', $repeatB['outcome']);

        $this->assertSame(10, $productA->fresh()->stock);
        $this->assertSame(10, $productB->fresh()->stock);
    }

    public function test_expiration_preserves_multi_tenant_isolation_for_movements_and_audits(): void
    {
        $customerT1 = User::factory()->create(['tenant_id' => 101]);
        $customerT2 = User::factory()->create(['tenant_id' => 202]);

        $productT1 = $this->createProductFixture(101, 12, 't1');
        $productT2 = $this->createProductFixture(202, 18, 't2');

        $orderT1 = $this->createOrderViaApi($customerT1, [
            ['product_id' => $productT1->product_id, 'quantity' => 4],
        ]);
        $orderT2 = $this->createOrderViaApi($customerT2, [
            ['product_id' => $productT2->product_id, 'quantity' => 6],
        ]);

        $orderT1->update(['reservation_expires_at' => now()->subMinutes(5)]);
        $orderT2->update(['reservation_expires_at' => now()->subMinutes(5)]);

        $summary = app(StockReservationExpirationService::class)->expireDueReservations();

        $this->assertSame(2, $summary['expired']);
        $this->assertSame(10, $summary['released_units']);
        $this->assertSame(12, $productT1->fresh()->stock);
        $this->assertSame(18, $productT2->fresh()->stock);

        $this->assertDatabaseHas('inventory_movements', [
            'reference_id' => $orderT1->order_id,
            'type' => 'in',
            'quantity' => 4,
            'tenant_id' => 101,
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'reference_id' => $orderT2->order_id,
            'type' => 'in',
            'quantity' => 6,
            'tenant_id' => 202,
        ]);

        $this->assertSame(
            1,
            Audit::withoutGlobalScopes()
                ->where('entity_type', 'Order')
                ->where('entity_id', $orderT1->id)
                ->where('action', 'reservation_expired')
                ->where('tenant_id', 101)
                ->count()
        );
        $this->assertSame(
            1,
            Audit::withoutGlobalScopes()
                ->where('entity_type', 'Order')
                ->where('entity_id', $orderT2->id)
                ->where('action', 'reservation_expired')
                ->where('tenant_id', 202)
                ->count()
        );
    }
}
