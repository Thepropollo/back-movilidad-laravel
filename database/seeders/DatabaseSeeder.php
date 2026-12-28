<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Operación de diciembre de 2026: solo registros de diciembre, creados con las acciones reales del dominio.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('DatabaseSeeder contiene cuentas y datos de prueba; no debe ejecutarse en producción.');
        }

        $this->call(OperacionDiciembreSeeder::class);
    }
}
