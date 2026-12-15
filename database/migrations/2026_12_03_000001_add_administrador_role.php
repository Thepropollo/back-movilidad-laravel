<?php

use Domain\Auth\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Inserta el rol `administrador` en bases existentes. Idempotente.
     */
    public function up(): void
    {
        Role::firstOrCreate(
            ['name' => 'administrador'],
            ['description' => 'Administrador del sistema: gestiona usuarios, roles y bloqueo de cuentas.']
        );
    }

    public function down(): void
    {
        // No se elimina el rol: podría estar asignado a usuarios.
    }
};
