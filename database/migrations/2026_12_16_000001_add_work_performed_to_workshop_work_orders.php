<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workshop_work_orders', function (Blueprint $table) {
            // Lo que el mecánico declara haber hecho al cerrar la orden; null en órdenes cerradas antes de este campo.
            $table->text('work_performed')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workshop_work_orders', function (Blueprint $table) {
            $table->dropColumn('work_performed');
        });
    }
};
