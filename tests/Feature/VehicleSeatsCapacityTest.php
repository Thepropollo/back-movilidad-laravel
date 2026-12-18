<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FirmaOrdenMovilizacion;
use Tests\TestCase;

class VehicleSeatsCapacityTest extends TestCase
{
    use FirmaOrdenMovilizacion, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_vehicle_with_too_few_seats_is_rejected_with_422(): void
    {
        $vehicle = Vehicle::where('operational_status', 'disponible')->orderBy('id')->firstOrFail(); // unordered first() picked a vehicle in the workshop at random
        $vehicle->update(['seats' => 5]);

        $this->assignSheet($vehicle, occupants: 8)
            ->assertUnprocessable()
            ->assertJsonPath('errors.vehicle_id.0', 'El vehículo tiene 5 asientos y la solicitud requiere 8 personas.');
    }

    public function test_vehicle_with_enough_seats_is_assigned(): void
    {
        $vehicle = Vehicle::where('operational_status', 'disponible')->orderBy('id')->firstOrFail(); // unordered first() picked a vehicle in the workshop at random
        $vehicle->update(['seats' => 8]);

        $this->assignSheet($vehicle, occupants: 8)->assertCreated();
    }

    public function test_vehicle_without_registered_seats_does_not_block(): void
    {
        $vehicle = Vehicle::where('operational_status', 'disponible')->orderBy('id')->firstOrFail(); // unordered first() picked a vehicle in the workshop at random
        $vehicle->update(['seats' => null]);

        $this->assignSheet($vehicle, occupants: 32)->assertCreated();
    }

    private function assignSheet(Vehicle $vehicle, int $occupants)
    {
        $secretariat = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
        $driver = Driver::where('user_id', User::where('email', 'conductor1@uleam.edu.ec')->value('id'))->firstOrFail();
        $request = MobilizationRequest::create([
            'requester_id' => User::where('email', 'docente@uleam.edu.ec')->value('id'),
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba de capacidad',
            'occupant_count' => $occupants,
            'departure_date' => today()->toDateString(),
            'departure_time' => '09:00',
            'return_date' => today()->toDateString(),
            'return_time' => '12:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'status' => 'autorizada_secretaria',
        ]);
        $this->firmarOrdenMovilizacion($request->id);

        return $this->actingAs($secretariat)->postJson('/api/hojas-ruta', [
            'request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
        ]);
    }
}
