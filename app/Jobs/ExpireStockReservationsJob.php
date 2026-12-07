<?php

namespace App\Jobs;

use App\Services\StockReservationExpirationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Job idempotente para expirar reservas de stock vencidas en segundo plano.
 */
class ExpireStockReservationsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;
    public int $uniqueFor = 300;

    public function __construct(
        public readonly ?int $ttlMinutes = null,
        public readonly ?int $batchSize = null,
    ) {
    }

    public function uniqueId(): string
    {
        return 'expire-stock-reservations';
    }

    public function handle(StockReservationExpirationService $expirationService): void
    {
        $expirationService->expireDueReservations(
            ttlMinutes: $this->ttlMinutes,
            batchSize: $this->batchSize,
        );
    }
}
