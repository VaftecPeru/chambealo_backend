<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;

/**
 * Evalúa el estado de los pagos de un pedido antes de permitir
 * la liberación automática de reservas de stock (fail-closed).
 */
class PaymentReconciliationService
{
    public const OUTCOME_PAID = 'paid';
    public const OUTCOME_UNCERTAIN = 'uncertain';
    public const OUTCOME_RELEASABLE = 'releasable';

    private const COMPLETED_STATUSES = ['completed', 'paid'];
    private const UNCERTAIN_STATUSES = ['creating', 'creation_uncertain', 'pending', 'approved'];
    private const TERMINAL_UNPAID_STATUSES = ['failed', 'cancelled', 'expired'];

    /**
     * Hook opcional para consultar un proveedor externo (ej. PayPal)
     * cuando existen pagos en estado incierto.
     *
     * @var (callable(Payment, Order): ?string)|null
     */
    private $externalResolver = null;

    /**
     * Configura un resolvedor externo para conciliación activa.
     *
     * @param (callable(Payment, Order): ?string)|null $resolver
     */
    public function setExternalResolver(?callable $resolver): void
    {
        $this->externalResolver = $resolver;
    }

    /**
     * Determina si la reserva puede liberarse ('releasable'), si el pedido
     * ya fue pagado ('paid') o si debe retenerse por estado incierto ('uncertain').
     */
    public function reconcile(Order $order): string
    {
        $payments = $order->payments()->lockForUpdate()->get();

        if ($payments->isEmpty()) {
            return self::OUTCOME_RELEASABLE;
        }

        foreach ($payments as $payment) {
            $status = strtolower((string) $payment->status);
            if (in_array($status, self::COMPLETED_STATUSES, true)) {
                return self::OUTCOME_PAID;
            }
        }

        if ($this->externalResolver !== null) {
            foreach ($payments as $payment) {
                $status = strtolower((string) $payment->status);
                if (!in_array($status, self::UNCERTAIN_STATUSES, true)) {
                    continue;
                }

                $resolved = ($this->externalResolver)($payment, $order);
                if (!is_string($resolved) || $resolved === '') {
                    continue;
                }

                $normalized = strtolower($resolved);
                if (in_array($normalized, self::COMPLETED_STATUSES, true)) {
                    $payment->status = 'paid';
                    $payment->save();

                    return self::OUTCOME_PAID;
                }

                if (in_array($normalized, self::TERMINAL_UNPAID_STATUSES, true)) {
                    $payment->status = $normalized;
                    $payment->save();
                }
            }
        }

        foreach ($payments as $payment) {
            $status = strtolower((string) $payment->status);
            if (in_array($status, self::COMPLETED_STATUSES, true)) {
                return self::OUTCOME_PAID;
            }
            if (!in_array($status, self::TERMINAL_UNPAID_STATUSES, true)) {
                return self::OUTCOME_UNCERTAIN;
            }
        }

        return self::OUTCOME_RELEASABLE;
    }
}
