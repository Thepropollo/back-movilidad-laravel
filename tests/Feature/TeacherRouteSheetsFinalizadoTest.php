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

class TeacherRouteSheetsFinalizadoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_hoja_finalizada_sin_compensacion_aparece_en_lista_de_secretaria(): void
    {
        $sheet = $this->hoja('finalizado');

        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->getJson('/api/mis-comisiones-pendientes-liquidar')
            ->assertOk()
            ->assertJsonFragment(['id' => $sheet->id]);
    }

    public function test_hoja_finalizada_con_compensacion_verificada_no_aparece(): void
    {
        $sheet = $this->hoja('finalizado');
        DriverCompensation::create([
            'route_sheet_id' => $sheet->id,
            'applied_rate_id' => RateConfiguration::query()->value('id') ?? 1,
            'allowances_amount' => 0,
            'overtime_50_amount' => 0,
            'overtime_100_amount' => 0,
            'total_payout' => 0,
            'payment_status' => 'verificado_movilidad',
        ]);

        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->getJson('/api/mis-comisiones-pendientes-liquidar')
            ->assertOk()
            ->assertJsonMissing(['id' => $sheet->id]);
    }

    public function test_liquidar_hoja_finalizada_sin_compensacion_registra_haberes(): void
    {
        $sheet = $this->hoja('finalizado');

        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->postJson("/api/compensaciones/{$sheet->id}/liquidar", [
            'comprobante_pago_url' => 'https://example.test/comprobante.pdf',
        ])->assertOk();

        $this->assertDatabaseHas('driver_compensations', [
            'route_sheet_id' => $sheet->id,
            'payment_status' => 'pendiente_comprobante',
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
            'travel_reason' => 'Prueba de hoja finalizada',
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
