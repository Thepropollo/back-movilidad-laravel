<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Quién registró la salida de cada material al cerrar la orden. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_order_supply_provisions', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('work_order_supply_provisions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
