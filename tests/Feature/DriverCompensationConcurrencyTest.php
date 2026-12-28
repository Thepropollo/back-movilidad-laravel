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
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Concurrencia de compensaciones, probada de forma secuencial: la segunda llamada debe encontrar
 * el estado ya cambiado y responder 409 sin volver a escribir.
 */
class DriverCompensationConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_aprobar_dos_veces_la_segunda_responde_409(): void
    {
        $sheet = $this->hoja('pendiente_feedback');
        $this->compensacion($sheet, 'confirmado_conductor');
        Sanctum::actingAs($this->secretaria());

        $this->postJson("/api/compensaciones/{$sheet->id}/aprobar")->assertOk();
        $this->postJson("/api/compensaciones/{$sheet->id}/aprobar")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Esta liquidación ya fue aprobada.');

        $this->assertDatabaseHas('driver_compensations', ['route_sheet_id' => $sheet->id, 'payment_status' => 'verificado_movilidad']);
    }

    public function test_liquidar_tras_confirmacion_responde_409_y_no_recalcula(): void
    {
        $sheet = $this->hoja('pendiente_feedback');
        Sanctum::actingAs($this->secretaria());

        $this->postJson("/api/compensaciones/{$sheet->id}/liquidar", ['comprobante_pago_url' => 'TRX-1'])->assertOk();
        DriverCompensation::where('route_sheet_id', $sheet->id)->update(['payment_status' => 'confirmado_conductor', 'total_payout' => 999]);

        $this->postJson("/api/compensaciones/{$sheet->id}/liquidar", ['comprobante_pago_url' => 'TRX-2'])
            ->assertStatus(409);

        $this->assertDatabaseHas('driver_compensations', [
            'route_sheet_id' => $sheet->id,
            'payment_status' => 'confirmado_conductor',
            'total_payout' => 999,
            'payment_receipt_url' => 'TRX-1',
        ]);
    }

    public function test_liquidar_tras_disputa_limpia_el_motivo(): void
    {
        $sheet = $this->hoja('pendiente_feedback');
        Sanctum::actingAs($this->secretaria());

        $this->postJson("/api/compensaciones/{$sheet->id}/liquidar", ['comprobante_pago_url' => 'TRX-1'])->assertOk();
        DriverCompensation::where('route_sheet_id', $sheet->id)
            ->update(['payment_status' => 'en_disputa', 'payment_dispute_reason' => 'Monto no coincide']);

        $this->postJson("/api/compensaciones/{$sheet->id}/liquidar", ['comprobante_pago_url' => 'TRX-2'])->assertOk();

        $this->assertDatabaseHas('driver_compensations', [
            'route_sheet_id' => $sheet->id,
            'payment_status' => 'pendiente_comprobante',
            'payment_dispute_reason' => null,
        ]);
    }

    public function test_confirmar_y_disputar_en_secuencia_la_segunda_responde_409(): void
    {
        $sheet = $this->hoja('pendiente_feedback');
        $comp = $this->compensacion($sheet, 'pendiente_comprobante');
        $driverUser = $sheet->driver->user;
        Sanctum::actingAs($driverUser);

        $this->patchJson("/api/compensaciones/{$comp->id}/confirmar", ['action' => 'confirm'])->assertOk();
        $this->patchJson("/api/compensaciones/{$comp->id}/confirmar", ['action' => 'dispute', 'observation' => 'Tarde'])
            ->assertStatus(409);

        $this->assertDatabaseHas('driver_compensations', ['id' => $comp->id, 'payment_status' => 'confirmado_conductor', 'payment_dispute_reason' => null]);
    }

    public function test_liquidar_hoja_sin_llegada_responde_422(): void
    {
        $sheet = $this->hoja('pendiente_feedback');
        // La columna es NOT NULL en el esquema: se relaja solo para simular una solicitud sin fecha de llegada.
        DB::statement('ALTER TABLE mobilization_requests ALTER COLUMN return_date DROP NOT NULL');
        MobilizationRequest::whereKey($sheet->request_id)->update(['return_date' => null, 'return_time' => null]);
        Sanctum::actingAs($this->secretaria());

        $this->postJson("/api/compensaciones/{$sheet->id}/liquidar", ['comprobante_pago_url' => 'TRX-1'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'La hoja no tiene llegada registrada; no se puede liquidar.');

        $this->assertDatabaseMissing('driver_compensations', ['route_sheet_id' => $sheet->id]);
    }

    public function test_hoja_en_disputa_sigue_en_pendientes_del_docente(): void
    {
        $sheet = $this->hoja('pendiente_feedback');
        $this->compensacion($sheet, 'en_disputa');
        Sanctum::actingAs($this->secretaria());

        $this->getJson('/api/mis-comisiones-pendientes-liquidar')
            ->assertOk()
            ->assertJsonFragment(['id' => $sheet->id]);
    }

    private function secretaria(): User
    {
        return User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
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
        $driver = Driver::query()->whereNotNull('user_id')->orderBy('id')->firstOrFail();

        $request = MobilizationRequest::create([
            'requester_id' => User::where('email', 'docente@uleam.edu.ec')->value('id'),
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba de concurrencia de compensaciones',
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
