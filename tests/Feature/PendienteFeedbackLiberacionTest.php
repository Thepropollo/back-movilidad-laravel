<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\ChecklistInventoryComponent;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PendienteFeedbackLiberacionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_llegada_acta_leaves_vehicle_disponible(): void
    {
        $mechanic = User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail();
        [$sheet, $vehicle] = $this->hojaEnRuta();

        Sanctum::actingAs($mechanic);
        $this->postJson('/api/actas-entrega', $this->payloadLlegada($sheet, $vehicle->current_mileage + 10))
            ->assertCreated();

        $this->assertSame('pendiente_feedback', $sheet->fresh()->trip_status);
        $this->assertSame('disponible', $vehicle->fresh()->operational_status);
    }

    public function test_vehicle_with_pending_feedback_sheet_can_enter_workshop(): void
    {
        $mechanic = User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail();
        $secretariat = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
        [$sheet, $vehicle] = $this->hojaEnRuta('pendiente_feedback');
        $vehicle->update(['operational_status' => 'disponible']);

        Sanctum::actingAs($secretariat);
        $this->postJson('/api/ordenes-taller', [
            'vehicle_id' => $vehicle->id,
            'responsible_mechanic_id' => $mechanic->id,
            'maintenance_type' => 'correctivo',
            'work_details' => 'Revisión posterior al retorno.',
        ])->assertCreated();

        $this->assertSame(1, WorkshopWorkOrder::where('vehicle_id', $vehicle->id)->whereNull('exit_date')->count());
    }

    public function test_assigning_vehicle_with_pending_feedback_is_allowed(): void
    {
        [$sheet, $vehicle] = $this->hojaEnRuta('pendiente_feedback');
        $vehicle->update(['operational_status' => 'disponible']);
        // Tras la llegada el conductor queda libre (ver CreateDeliveryReceptionActAction).
        $sheet->driver->update(['is_available' => true]);
        $request = $this->solicitud();

        // La evaluación y la liquidación no bloquean la unidad: el pasajero puede tardar en calificar.
        $this->asignar($request, $vehicle, $sheet->driver)->assertCreated();

        $this->assertSame(1, RouteSheet::where('request_id', $request->id)->count());
    }

    public function test_assigning_driver_with_pending_feedback_is_allowed(): void
    {
        [$sheet] = $this->hojaEnRuta('pendiente_feedback');
        $sheet->driver->update(['is_available' => true]);
        $freeVehicle = $this->vehiculoLibre();
        $request = $this->solicitud();

        $this->asignar($request, $freeVehicle, $sheet->driver)->assertCreated();

        $this->assertSame(1, RouteSheet::where('request_id', $request->id)->count());
    }

    public function test_assigning_free_vehicle_and_driver_still_works(): void
    {
        $request = $this->solicitud();

        $this->asignar($request, $this->vehiculoLibre(), $this->conductorLibre())->assertCreated();

        $this->assertSame(1, RouteSheet::where('request_id', $request->id)->count());
    }

    private function asignar(MobilizationRequest $request, Vehicle $vehicle, Driver $driver)
    {
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());

        return $this->postJson('/api/hojas-ruta', [
            'request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
        ]);
    }

    /** Hoja aceptada sobre un vehículo libre; por defecto en curso (en_ruta). */
    private function hojaEnRuta(string $tripStatus = 'en_ruta'): array
    {
        $vehicle = $this->vehiculoLibre();
        $vehicle->update(['operational_status' => 'en_viaje', 'current_mileage' => 10000, 'next_oil_change_mileage' => 20000]);
        $driver = $this->conductorLibre();
        $driver->update(['is_available' => false]);

        $request = $this->solicitud();
        $sheet = RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'initial_mileage' => 10000,
            'trip_status' => $tripStatus,
            'driver_response' => 'aceptado',
        ]);

        return [$sheet->load('driver'), $vehicle->fresh()];
    }

    private function vehiculoLibre(): Vehicle
    {
        $busy = WorkshopWorkOrder::whereNull('exit_date')->pluck('vehicle_id')
            ->merge(RouteSheet::whereIn('trip_status', ['programado', 'en_ruta', 'pendiente_feedback'])->pluck('vehicle_id'));

        $libre = Vehicle::query()
            ->whereNotIn('id', $busy)
            ->where('operational_status', 'disponible')
            ->orderBy('id')
            ->first();

        // El seeder tiene pocas unidades libres: se crea una nueva si hace falta.
        return $libre ?? Vehicle::create([
            'plate' => 'PFB-'.strtoupper(substr(uniqid(), -5)),
            'brand' => 'Toyota',
            'model' => 'Hiace',
            'year' => 2023,
            'color' => 'Blanco',
            'fuel_type' => 'diesel',
            'seats' => 12,
            'current_mileage' => 10000,
            'next_oil_change_mileage' => 20000,
            'operational_status' => 'disponible',
            'registration_number' => 'PFB-'.uniqid(),
        ]);
    }

    private function conductorLibre(): Driver
    {
        $busy = RouteSheet::whereIn('trip_status', ['programado', 'en_ruta', 'pendiente_feedback'])->pluck('driver_id');

        return Driver::query()
            ->whereNotIn('id', $busy)
            ->where('is_available', true)
            ->orderBy('id')
            ->firstOrFail();
    }

    private function solicitud(): MobilizationRequest
    {
        return MobilizationRequest::create([
            'requester_id' => User::where('email', 'docente@uleam.edu.ec')->value('id'),
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba de liberacion por retroalimentacion',
            'fund_declaration_accepted_at' => now(),
            'departure_date' => today()->toDateString(),
            'departure_time' => '09:00',
            'return_date' => today()->toDateString(),
            'return_time' => '12:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'occupant_count' => 1,
            'status' => 'autorizada_secretaria',
        ]);
    }

    private function payloadLlegada(RouteSheet $sheet, int $checkpoint): array
    {
        return [
            'route_sheet_id' => $sheet->id,
            'registration_type' => 'llegada',
            'fuel_level' => 'full',
            'checkpoint_mileage' => $checkpoint,
            'components' => [[
                'id' => ChecklistInventoryComponent::query()->value('id'),
                'physical_condition' => 'BUENO',
            ]],
        ];
    }
}
