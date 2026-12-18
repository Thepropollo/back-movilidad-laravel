<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Domain\Auth\Models\Driver;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminUserDeletionSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // La autorización de admin/usuarios y admin/roles se resuelve por la matriz rol × permiso.
        foreach (['administrador', 'secretaria', 'conductor', 'mecanico', 'docente', 'responsable_facultad', 'gerencia_administrativa', 'estudiante'] as $name) {
            Role::query()->firstOrCreate(['name' => $name], ['description' => 'Test role']);
        }
        $this->seed(PermissionSeeder::class);
    }

    public function test_driver_with_route_history_is_deactivated_instead_of_deleted(): void
    {
        $secretariatRole = Role::where('name', 'administrador')->firstOrFail();
        $driverRole = Role::where('name', 'conductor')->firstOrFail();
        $secretariat = $this->makeUser('administrador', $secretariatRole->id);
        $driverUser = $this->makeUser('conductor', $driverRole->id);
        $secretariat->syncRoleNames(['administrador']);
        $driverUser->syncRoleNames(['conductor']);
        $this->assertTrue($secretariat->fresh()->hasRole('administrador'));
        $this->assertTrue((bool) $secretariat->fresh()->is_active);

        $driver = Driver::create([
            'user_id' => $driverUser->id,
            'contract_type' => 'LOSEP',
            'is_available' => true,
        ]);
        $vehicle = Vehicle::create([
            'plate' => 'TEST-01',
            'brand' => 'Test',
            'model' => 'Unit',
            'year' => 2025,
            'color' => 'White',
            'fuel_type' => 'diesel',
        ]);
        $request = MobilizationRequest::create([
            'requester_id' => $secretariat->id,
            'mobilization_type' => 'interna',
            'destination' => 'Test destination',
            'travel_reason' => 'Test history retention',
            'departure_date' => '2026-10-01',
            'return_date' => '2026-10-01',
            'estimated_days' => 1,
            'projected_cost' => 0,
        ]);
        RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'transport_chief_id' => $secretariat->id,
            'trip_status' => 'finalizado',
        ]);

        $token = $secretariat->createToken('admin-deletion-safety-test')->plainTextToken;
        $response = $this->withToken($token)->deleteJson('/api/admin/usuarios/'.$driverUser->id);
        $this->assertSame(200, $response->status(), 'Respuesta HTTP: '.($response->json('message') ?? 'sin mensaje'));
        $response->assertJsonPath('soft_deleted', true);

        $this->assertDatabaseHas('users', [
            'id' => $driverUser->id,
            'is_active' => false,
        ]);
    }

    private function makeUser(string $suffix, int $roleId): User
    {
        return User::create([
            'national_id' => 'ID'.str_pad((string) random_int(1, 99999999), 8, '0', STR_PAD_LEFT),
            'first_name' => ucfirst($suffix),
            'last_name' => 'Test',
            'email' => $suffix.'+'.uniqid().'@example.invalid',
            'password' => 'A-Strong-Test-Password-1',
            'faculty_institution' => 'Test',
            'role_id' => $roleId,
        ]);
    }
}
