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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ResourceAssignmentsTest extends TestCase
{
    use RefreshDatabase;

    private User $secretary;

    private User $teacher;

    private Driver $driver;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['secretaria', 'conductor', 'docente'] as $role) {
            Role::firstOrCreate(['name' => $role], ['description' => 'Prueba']);
        }
        $this->seed(PermissionSeeder::class);
        $users = [];
        foreach (['secretaria', 'conductor', 'docente'] as $index => $role) {
            $users[$role] = User::create([
                'national_id' => str_pad((string) ($index + 1), 10, '0', STR_PAD_LEFT),
                'first_name' => ucfirst($role), 'last_name' => 'Prueba',
                'email' => $role.'@example.invalid', 'password' => 'Testing-Password-123',
                'faculty_institution' => 'Ingeniería', 'is_active' => true,
                'role_id' => Role::where('name', $role)->value('id'),
            ]);
            $users[$role]->syncRoleNames([$role], $role);
        }
        $this->secretary = $users['secretaria']->fresh();
        $this->teacher = $users['docente']->fresh();
        $this->driver = Driver::create(['user_id' => $users['conductor']->id, 'contract_type' => 'LOSEP', 'is_available' => false]);
        $this->vehicle = Vehicle::create([
            'plate' => 'TST-9876', 'brand' => 'Toyota', 'model' => 'Bus', 'year' => 2024,
            'color' => 'Blanco', 'fuel_type' => 'diesel', 'operational_status' => 'en_viaje',
            'current_mileage' => 1000, 'next_oil_change_mileage' => 10000,
        ]);
        Sanctum::actingAs($this->secretary);
    }

    private function sheet(string $status = 'programado', string $requestStatus = 'aprobada', string $response = 'aceptado'): RouteSheet
    {
        $request = MobilizationRequest::create([
            'requester_id' => $this->teacher->id, 'mobilization_type' => 'externa',
            'origin' => 'MANTA', 'destination' => 'QUITO', 'travel_reason' => 'Visita académica',
            'departure_date' => '2027-02-10', 'return_date' => '2027-02-11',
            'departure_time' => '08:00', 'return_time' => '17:00',
            'estimated_days' => 2, 'projected_cost' => 0, 'status' => $requestStatus,
        ]);

        return RouteSheet::create([
            'request_id' => $request->id, 'vehicle_id' => $this->vehicle->id,
            'driver_id' => $this->driver->id, 'transport_chief_id' => $this->secretary->id,
            'trip_status' => $status, 'driver_response' => $response,
        ]);
    }

    public function test_vehicle_and_driver_show_the_same_real_assignment_without_private_account_fields(): void
    {
        $sheet = $this->sheet();
        foreach (['vehicles', 'drivers'] as $endpoint) {
            $this->getJson('/api/'.$endpoint)->assertOk()
                ->assertJsonCount(1, '0.active_assignments')
                ->assertJsonPath('0.active_assignments.0.request_id', $sheet->request_id)
                ->assertJsonPath('0.active_assignments.0.route_sheet_id', $sheet->id)
                ->assertJsonPath('0.active_assignments.0.driver_name', 'Conductor Prueba')
                ->assertJsonPath('0.active_assignments.0.vehicle_plate', 'TST-9876')
                ->assertJsonPath('0.active_assignments.0.destination', 'QUITO')
                ->assertJsonPath('0.active_assignments.0.departure_date', '2027-02-10')
                ->assertJsonPath('0.active_assignments.0.trip_status', 'programado')
                ->assertJsonMissingPath('0.active_assignments.0.email')
                ->assertJsonMissingPath('0.active_assignments.0.national_id')
                ->assertJsonMissingPath('0.active_assignments.0.request');
        }
        $this->assertSame('programado', $sheet->fresh()->trip_status);
        $this->assertSame('en_viaje', $this->vehicle->fresh()->operational_status);
    }

    public function test_all_open_assignments_are_visible_and_closed_or_cancelled_trips_are_excluded(): void
    {
        $this->sheet('programado');
        $this->sheet('en_ruta');
        $this->sheet('pendiente_feedback');
        $this->sheet('programado', response: 'rechazado');
        $this->sheet('finalizado');
        $this->sheet('programado', 'cancelada');
        $this->sheet('programado', 'finalizada');
        foreach (['vehicles', 'drivers'] as $endpoint) {
            $response = $this->getJson('/api/'.$endpoint)->assertOk()->assertJsonCount(4, '0.active_assignments');
            $this->assertSame('rechazado', $response->json('0.active_assignments.0.driver_response'));
            $this->assertSame('En ruta', $response->json('0.status_details'));
        }
    }

    public function test_unavailable_resource_without_open_sheet_does_not_invent_an_assignment(): void
    {
        $this->sheet('finalizado');
        foreach (['vehicles', 'drivers'] as $endpoint) {
            $this->getJson('/api/'.$endpoint)->assertOk()->assertJsonCount(0, '0.active_assignments');
        }
        Sanctum::actingAs($this->teacher);
        $this->getJson('/api/vehicles')->assertForbidden();
        $this->getJson('/api/drivers')->assertForbidden();
    }
}
