<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Índices del historial por material (PostgreSQL no indexa las claves foráneas solo). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supply_entries', fn (Blueprint $table) => $table->index(['supply_id', 'created_at']));
        Schema::table('work_order_supply_provisions', fn (Blueprint $table) => $table->index('supply_id'));
    }

    public function down(): void
    {
        Schema::table('supply_entries', fn (Blueprint $table) => $table->dropIndex(['supply_id', 'created_at']));
        Schema::table('work_order_supply_provisions', fn (Blueprint $table) => $table->dropIndex(['supply_id']));
    }
};
