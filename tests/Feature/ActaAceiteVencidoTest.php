<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\ChecklistInventoryComponent;
use Domain\Workshop\Models\DeliveryReceptionAct;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ActaAceiteVencidoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_departure_with_overdue_oil_signed_by_mechanic_opens_oil_order_and_vehicle_goes_to_workshop(): void
    {
        $mechanic = User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail();
        [$sheet, $vehicle] = $this->programadaConAceiteVencido();

        Sanctum::actingAs($mechanic);
        $this->postJson('/api/actas-entrega', $this->payload($sheet, 'salida', $vehicle->next_oil_change_mileage))
            ->assertCreated();

        $this->assertSame(1, DeliveryReceptionAct::where('route_sheet_id', $sheet->id)->count());
        $order = WorkshopWorkOrder::where('vehicle_id', $vehicle->id)->whereNull('exit_date')->first();
        $this->assertNotNull($order);
        $this->assertSame('cambio_aceite', $order->maintenance_type);
        $this->assertSame('en_taller', $vehicle->fresh()->operational_status);
        $this->assertSame('programado', $sheet->fresh()->trip_status);
    }

    public function test_departure_below_oil_threshold_creates_no_order(): void
    {
        $mechanic = User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail();
        [$sheet, $vehicle] = $this->programadaConAceiteVencido();

        // Aceite aún no vencido: el próximo cambio queda por encima del checkpoint.
        $vehicle->update(['next_oil_change_mileage' => 10500]);

        Sanctum::actingAs($mechanic);
        $this->postJson('/api/actas-entrega', $this->payload($sheet, 'salida', 10100))
            ->assertCreated();

        $this->assertSame(1, DeliveryReceptionAct::where('route_sheet_id', $sheet->id)->count());
        $this->assertSame(0, WorkshopWorkOrder::where('vehicle_id', $vehicle->id)->count());
        $this->assertSame('en_viaje', $vehicle->fresh()->operational_status);
    }

    public function test_departure_with_overdue_oil_signed_by_non_mechanic_saves_act_without_order(): void
    {
        // Secretaría tiene talleres.gestionar pero no el rol mecánico (el electricista cuenta como mecánico en User::hasRole).
        $guard = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
        [$sheet, $vehicle] = $this->programadaConAceiteVencido();

        Sanctum::actingAs($guard);
        $this->postJson('/api/actas-entrega', $this->payload($sheet, 'salida', $vehicle->next_oil_change_mileage))
            ->assertCreated();

        $this->assertSame(1, DeliveryReceptionAct::where('route_sheet_id', $sheet->id)->count());
        $this->assertSame(0, WorkshopWorkOrder::where('vehicle_id', $vehicle->id)->count());
    }

    /** Hoja programada/aceptada sobre un vehículo libre, con el aceite vencido al momento de la inspección. */
    private function programadaConAceiteVencido(): array
    {
        $busy = WorkshopWorkOrder::whereNull('exit_date')->pluck('vehicle_id')
            ->merge(RouteSheet::whereIn('trip_status', ['programado', 'en_ruta', 'pendiente_feedback'])->pluck('vehicle_id'));
        $vehicle = Vehicle::query()->whereNotIn('id', $busy)->firstOrFail();
        $vehicle->update(['current_mileage' => 10000, 'next_oil_change_mileage' => 10500, 'operational_status' => 'en_viaje']);

        $requester = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        $secretariat = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
        $request = MobilizationRequest::create([
            'requester_id' => $requester->id,
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba de aceite vencido',
            'departure_date' => today()->toDateString(),
            'departure_time' => '09:00',
            'return_date' => today()->toDateString(),
            'return_time' => '12:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'status' => 'aprobada',
        ]);
        $sheet = RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => Driver::query()->firstOrFail()->id,
            'transport_chief_id' => $secretariat->id,
            'initial_mileage' => 10000,
            'trip_status' => 'programado',
            'driver_response' => 'aceptado',
        ]);

        // El aceite vence durante la preparación: la hoja se creó con km < próximo cambio.
        $vehicle->update(['next_oil_change_mileage' => 10000]);

        return [$sheet, $vehicle->fresh()];
    }

    private function payload(RouteSheet $sheet, string $type, int $checkpoint): array
    {
        return [
            'route_sheet_id' => $sheet->id,
            'registration_type' => $type,
            'fuel_level' => 'full',
            'checkpoint_mileage' => $checkpoint,
            'components' => [[
                'id' => ChecklistInventoryComponent::query()->value('id'),
                'physical_condition' => 'BUENO',
            ]],
        ];
    }
}
