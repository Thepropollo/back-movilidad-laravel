<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverRespondVehicleStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_driver_cannot_accept_when_vehicle_is_no_longer_available(): void
    {
        $driverUser = User::where('email', 'conductor1@uleam.edu.ec')->firstOrFail();
        $sheet = $this->pendingSheet($driverUser);
        $sheet->vehicle->update(['operational_status' => 'inactivo']);

        Sanctum::actingAs($driverUser);
        $this->patchJson("/api/hojas-ruta/{$sheet->id}/responder", ['action' => 'accept'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'El vehículo ya no está disponible. Secretaría debe reasignar la hoja de ruta.');

        $this->assertSame('inactivo', $sheet->vehicle->fresh()->operational_status);
        $this->assertSame('pendiente', $sheet->fresh()->driver_response);
    }

    public function test_driver_accepts_and_vehicle_becomes_en_viaje_when_available(): void
    {
        $driverUser = User::where('email', 'conductor1@uleam.edu.ec')->firstOrFail();
        $sheet = $this->pendingSheet($driverUser);
        $sheet->vehicle->update(['operational_status' => 'disponible']);

        Sanctum::actingAs($driverUser);
        $this->patchJson("/api/hojas-ruta/{$sheet->id}/responder", ['action' => 'accept'])
            ->assertOk();

        $this->assertSame('aceptado', $sheet->fresh()->driver_response);
        $this->assertSame('en_viaje', $sheet->vehicle->fresh()->operational_status);
    }

    private function pendingSheet(User $driverUser): RouteSheet
    {
        $secretariat = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
        $vehicle = Vehicle::query()->firstOrFail();
        $driver = Driver::where('user_id', $driverUser->id)->firstOrFail();
        $request = MobilizationRequest::create([
            'requester_id' => User::where('email', 'docente@uleam.edu.ec')->value('id'),
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba de aceptacion',
            'departure_date' => today()->toDateString(),
            'departure_time' => '09:00',
            'return_date' => today()->toDateString(),
            'return_time' => '12:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'status' => 'aprobada',
        ]);

        return RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'transport_chief_id' => $secretariat->id,
            'initial_mileage' => (int) $vehicle->current_mileage,
            'trip_status' => 'programado',
            'driver_response' => 'pendiente',
        ]);
    }
}
