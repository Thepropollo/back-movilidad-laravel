<?php

namespace Tests\Feature;

use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Domain\Auth\Support\RoleCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ObligatoriosFormulariosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $role = Role::query()->firstOrCreate(['name' => RoleCatalog::ADMINISTRADOR], ['description' => 'Test role']);
        $admin = User::create([
            'national_id' => '0999999999', 'first_name' => 'Admin', 'last_name' => 'Prueba',
            'email' => 'admin-obligatorios@example.invalid', 'password' => 'Password12345',
            'faculty_institution' => 'Test', 'role_id' => $role->id, 'is_active' => true,
        ]);
        $admin->syncRoleNames([RoleCatalog::ADMINISTRADOR], RoleCatalog::ADMINISTRADOR);
        Sanctum::actingAs($admin->fresh());
    }

    public function test_vehiculo_exige_matricula_al_crear_y_al_editar(): void
    {
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $payload = [
            'plate' => 'PRU-1234', 'brand' => 'Toyota', 'model' => 'Hilux', 'year' => 2020,
            'fuel_type' => 'diesel', 'current_mileage' => 0, 'next_oil_change_mileage' => 5000, 'seats' => 5,
        ];

        $this->postJson('/api/vehicles', $payload)->assertStatus(422)->assertJsonValidationErrors('registration_number');

        $vehicleId = $this->postJson('/api/vehicles', $payload + ['registration_number' => 'MAT-1'])
            ->assertStatus(201)->json('vehicle.id');
        $this->patchJson("/api/vehicles/{$vehicleId}", ['registration_number' => null])
            ->assertStatus(422)->assertJsonValidationErrors('registration_number');
    }

    public function test_usuario_exige_cargo_al_crear_y_al_editar(): void
    {
        $this->postJson('/api/admin/usuarios', [
            'name' => 'Sin Cargo', 'email' => 'sin-cargo@example.invalid',
            'password' => 'Password12345', 'roles' => ['docente'],
        ])->assertStatus(422)->assertJsonValidationErrors('job_title');

        $user = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        $this->patchJson("/api/admin/usuarios/{$user->id}", ['job_title' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('job_title');
    }

    public function test_reporte_muestra_pendiente_de_datos_en_celdas_vacias(): void
    {
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        \Domain\Vehicles\Models\Vehicle::query()->update(['registration_number' => null]);

        $this->getJson('/api/reportes/flota')
            ->assertOk()
            ->assertJsonFragment(['matricula' => 'Pendiente de datos']);
    }
}
