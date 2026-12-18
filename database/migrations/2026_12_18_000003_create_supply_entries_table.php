<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cada línea de un ingreso de materiales: qué entró, cuánto, cuándo y quién lo registró. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supply_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supply_id')->constrained('supply_inventories')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->integer('quantity');
            $table->string('reference', 100)->nullable(); // proveedor o factura de la tanda
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supply_entries');
    }
};
