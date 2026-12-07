<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'reservation_expires_at')) {
                $table->timestamp('reservation_expires_at')->nullable()->after('discount');
            }

            if (!Schema::hasColumn('orders', 'stock_released_at')) {
                $table->timestamp('stock_released_at')->nullable()->after('reservation_expires_at');
            }

            $table->index(['status', 'reservation_expires_at'], 'orders_status_reservation_expires_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_status_reservation_expires_at_index');

            if (Schema::hasColumn('orders', 'stock_released_at')) {
                $table->dropColumn('stock_released_at');
            }

            if (Schema::hasColumn('orders', 'reservation_expires_at')) {
                $table->dropColumn('reservation_expires_at');
            }
        });
    }
};
