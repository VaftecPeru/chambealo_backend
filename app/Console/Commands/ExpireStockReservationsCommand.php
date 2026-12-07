<?php

namespace App\Console\Commands;

use App\Jobs\ExpireStockReservationsJob;
use App\Services\StockReservationExpirationService;
use Illuminate\Console\Command;

/**
 * Comando Artisan para expirar o conciliar reservas de stock vencidas.
 */
class ExpireStockReservationsCommand extends Command
{
    protected $signature = 'orders:expire-reservations
        {--ttl= : TTL de reserva en minutos}
        {--batch= : Máximo de pedidos por lote}
        {--queue : Encolar el job en lugar de ejecutar síncronamente}';

    protected $description = 'Expira reservas de stock vencidas y concilia pagos pendientes de forma segura';

    public function handle(StockReservationExpirationService $expirationService): int
    {
        $ttlOption = $this->option('ttl');
        $batchOption = $this->option('batch');

        $ttl = $ttlOption !== null && $ttlOption !== '' ? max(1, (int) $ttlOption) : null;
        $batch = $batchOption !== null && $batchOption !== '' ? max(1, (int) $batchOption) : null;

        if ($this->option('queue')) {
            ExpireStockReservationsJob::dispatch($ttl, $batch);
            $this->info('Job ExpireStockReservationsJob encolado correctamente.');

            return self::SUCCESS;
        }

        $summary = $expirationService->expireDueReservations($ttl, $batch);

        $this->info(sprintf(
            'Expiración completada: scanned=%d expired=%d reconciled_paid=%d deferred_uncertain=%d skipped=%d released_units=%d',
            $summary['scanned'],
            $summary['expired'],
            $summary['reconciled_paid'],
            $summary['deferred_uncertain'],
            $summary['skipped'],
            $summary['released_units'],
        ));

        return self::SUCCESS;
    }
}
