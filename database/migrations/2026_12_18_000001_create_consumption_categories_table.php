<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consumption_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->decimal('km_per_gallon', 5, 2);
        });

        Schema::table('vehicles', function (Blueprint $table) {
            $table->foreignId('consumption_category_id')->nullable()->index()->constrained()->nullOnDelete();
        });

        // Valores de partida, editables en la pantalla de Tarifas.
        foreach (['Automóvil' => 40, 'Camioneta' => 32, 'SUV' => 30, 'Furgoneta' => 25, 'Bus / buseta' => 12] as $name => $km) {
            DB::table('consumption_categories')->insert(['name' => $name, 'km_per_gallon' => $km]);
        }
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('consumption_category_id');
        });
        Schema::dropIfExists('consumption_categories');
    }
};
