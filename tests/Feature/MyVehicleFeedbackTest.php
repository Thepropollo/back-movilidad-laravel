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

class MyVehicleFeedbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_mi_vehiculo_devuelve_vehiculo_en_pendiente_feedback(): void
    {
        $driverUser = User::where('email', 'conductor1@uleam.edu.ec')->firstOrFail();
        $vehicle = Vehicle::query()->firstOrFail();
        $request = MobilizationRequest::create([
            'requester_id' => User::where('email', 'docente@uleam.edu.ec')->value('id'),
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba novedades',
            'departure_date' => today()->toDateString(),
            'departure_time' => '09:00',
            'return_date' => today()->toDateString(),
            'return_time' => '12:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'status' => 'pendiente_feedback',
        ]);
        RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => Driver::where('user_id', $driverUser->id)->firstOrFail()->id,
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail()->id,
            'trip_status' => 'pendiente_feedback',
            'driver_response' => 'aceptado',
        ]);

        Sanctum::actingAs($driverUser);
        $this->getJson('/api/mi-vehiculo')
            ->assertOk()
            ->assertJsonPath('vehicle.id', $vehicle->id);
    }
}
