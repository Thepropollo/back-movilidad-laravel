<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Compensations\Models\RateConfiguration;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverCompensationAprobarFinalizadoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_hoja_finalizada_con_comprobante_confirmado_se_aprueba_y_libera_chofer(): void
    {
        $sheet = $this->hoja('finalizado');
        $sheet->driver->update(['is_available' => false]);
        $this->compensacion($sheet, 'confirmado_conductor');

        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->postJson("/api/compensaciones/{$sheet->id}/aprobar")->assertOk();

        $this->assertDatabaseHas('driver_compensations', [
            'route_sheet_id' => $sheet->id,
            'payment_status' => 'verificado_movilidad',
        ]);
        $this->assertDatabaseHas('route_sheets', ['id' => $sheet->id, 'trip_status' => 'finalizado']);
        $this->assertTrue((bool) $sheet->driver->fresh()->is_available);
    }

    public function test_hoja_finalizada_sin_compensacion_no_se_aprueba(): void
    {
        $sheet = $this->hoja('finalizado');

        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->postJson("/api/compensaciones/{$sheet->id}/aprobar")->assertStatus(422);

        $this->assertDatabaseMissing('driver_compensations', ['route_sheet_id' => $sheet->id]);
    }

    private function compensacion(RouteSheet $sheet, string $paymentStatus): DriverCompensation
    {
        return DriverCompensation::create([
            'route_sheet_id' => $sheet->id,
            'applied_rate_id' => RateConfiguration::query()->value('id') ?? 1,
            'allowances_amount' => 0,
            'overtime_50_amount' => 0,
            'overtime_100_amount' => 0,
            'total_payout' => 0,
            'payment_status' => $paymentStatus,
        ]);
    }

    private function hoja(string $tripStatus): RouteSheet
    {
        $vehicle = Vehicle::query()->firstOrFail();
        $driver = Driver::query()->orderBy('id')->firstOrFail();

        $request = MobilizationRequest::create([
            'requester_id' => User::where('email', 'docente@uleam.edu.ec')->value('id'),
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba de aprobacion de hoja finalizada',
            'departure_date' => today()->toDateString(),
            'departure_time' => '09:00',
            'return_date' => today()->toDateString(),
            'return_time' => '12:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'occupant_count' => 1,
            'status' => 'aprobada',
        ]);

        return RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'initial_mileage' => 10000,
            'trip_status' => $tripStatus,
            'driver_response' => 'aceptado',
        ]);
    }
}
