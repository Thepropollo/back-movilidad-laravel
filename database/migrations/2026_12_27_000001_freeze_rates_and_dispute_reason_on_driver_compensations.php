<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_compensations', function (Blueprint $table) {
            // Tarifas usadas al liquidar: quedan fijas aunque la tarifa vigente cambie después.
            $table->decimal('lodging_rate_applied', 10, 2)->nullable();
            $table->decimal('food_rate_applied', 10, 2)->nullable();
            $table->decimal('overtime_50_rate_applied', 10, 2)->nullable();
            $table->decimal('overtime_100_rate_applied', 10, 2)->nullable();
            // Motivo de la disputa, separado del comprobante.
            $table->text('payment_dispute_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('driver_compensations', function (Blueprint $table) {
            $table->dropColumn([
                'lodging_rate_applied', 'food_rate_applied',
                'overtime_50_rate_applied', 'overtime_100_rate_applied',
                'payment_dispute_reason',
            ]);
        });
    }
};
