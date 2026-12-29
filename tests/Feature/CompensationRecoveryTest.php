<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Compensations\Actions\CalculateDriverCompensationAction;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\DeliveryReceptionAct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Escenarios HTTP del anexo M. Ejecutar únicamente en la base aislada de pruebas. */
class CompensationRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_dispute_preserves_receipt_and_returns_to_secretaria_until_corrected_and_closed(): void
    {
        $sheet = $this->departed();
        $this->arrive($sheet);
        $this->as('secretaria@uleam.edu.ec');
        $comp = $this->postJson("/api/compensaciones/{$sheet}/liquidar", ['comprobante_pago_url' => 'RECIBO-ORIGINAL-PRUEBA'])
            ->assertOk()->json('compensation.id');
        $this->as('conductor1@uleam.edu.ec');
        $this->patchJson("/api/compensaciones/{$comp}/confirmar", ['action' => 'dispute', 'observation' => 'El comprobante no corresponde al valor recibido.'])
            ->assertOk()->assertJsonPath('compensation.payment_status', 'en_disputa')
            ->assertJsonPath('compensation.payment_receipt_url', 'RECIBO-ORIGINAL-PRUEBA')
            ->assertJsonPath('compensation.dispute_observation', 'El comprobante no corresponde al valor recibido.');
        $this->as('secretaria@uleam.edu.ec');
        $this->getJson('/api/mis-comisiones-pendientes-liquidar')->assertOk()->assertJsonFragment(['id' => $sheet]);
        $this->postJson("/api/compensaciones/{$sheet}/aprobar")->assertUnprocessable();
        $this->postJson("/api/compensaciones/{$sheet}/liquidar", ['comprobante_pago_url' => 'RECIBO-CORREGIDO-PRUEBA'])
            ->assertOk()->assertJsonPath('compensation.payment_receipt_url', 'RECIBO-CORREGIDO-PRUEBA')
            ->assertJsonPath('compensation.dispute_observation', null);
        $this->as('conductor1@uleam.edu.ec');
        $this->patchJson("/api/compensaciones/{$comp}/confirmar", ['action' => 'confirm'])->assertOk();
        $this->as('secretaria@uleam.edu.ec');
        $this->getJson('/api/mis-comisiones-pendientes-liquidar')->assertOk()->assertJsonFragment(['id' => $sheet]);
        $this->postJson("/api/compensaciones/{$sheet}/liquidar", ['comprobante_pago_url' => 'NO-DEBE-SOBRESCRIBIR'])->assertStatus(409);
        $this->postJson("/api/compensaciones/{$sheet}/aprobar")->assertOk()->assertJsonPath('route_sheet.trip_status', 'finalizado');
        $this->getJson('/api/mis-comisiones-pendientes-liquidar')->assertOk()->assertJsonMissing(['id' => $sheet]);
        $this->assertDatabaseHas('driver_compensations', ['id' => $comp, 'payment_receipt_url' => 'RECIBO-CORREGIDO-PRUEBA']);
    }

    public function test_calculation_preserves_actual_times_and_counts_work_outside_shift(): void
    {
        $sheet = $this->departed();
        $this->arrive($sheet);
        $cases = [
            // 06:00-19:00 martes: 06-08 (2h 50%) + 17-19 (2h 50%) = 4.0h 50%, 0.0h 100%
            ['2026-12-22 06:00:00', '2026-12-22 19:00:00', 0, 4.0, 0.0],
            // 09:00-14:00 sábado: 5.0h 100%
            ['2026-12-26 09:00:00', '2026-12-26 14:00:00', 0, 0.0, 5.0],
            // 22:00 martes - 06:00 miércoles: 22-24 (2h 50%) + 00-06 madrugada (6h 100%, Art. 55)
            ['2026-12-22 22:00:00', '2026-12-23 06:00:00', 1, 2.0, 6.0],
        ];
        $routeSheet = \Domain\Trips\Models\RouteSheet::findOrFail($sheet);
        foreach ($cases as [$departure, $arrival, $nights, $hours50, $hours100]) {
            $dep = \Carbon\Carbon::parse($departure);
            $arr = \Carbon\Carbon::parse($arrival);
            $routeSheet->request->update([
                'departure_date' => $dep->toDateString(),
                'departure_time' => $dep->format('H:i:s'),
                'return_date' => $arr->toDateString(),
                'return_time' => $arr->format('H:i:s'),
            ]);
            DeliveryReceptionAct::where('route_sheet_id', $sheet)
                ->where('registration_type', 'salida')->update(['created_at' => $departure]);
            DeliveryReceptionAct::where('route_sheet_id', $sheet)
                ->where('registration_type', 'llegada')->update(['created_at' => $arrival]);
            $result = app(CalculateDriverCompensationAction::class)->execute($sheet);
            $this->assertSame($departure, $result['departure_real']);
            $this->assertSame($arrival, $result['arrival_real']);
            $this->assertSame($nights, $result['nights_outside']);
            $this->assertEqualsWithDelta($hours50, $result['overtime_50_hours'], 0.01);
            $this->assertEqualsWithDelta($hours100, $result['overtime_100_hours'], 0.01);
        }
    }

    private function as(string $email): User
    {
        $user = User::where('email', $email)->firstOrFail();
        Sanctum::actingAs($user);

        return $user;
    }

    private function driver(string $email): int
    {
        return (int) Driver::where('user_id', User::where('email', $email)->value('id'))->value('id');
    }

    private function request(string $type = 'interna'): int
    {
        $this->as('docente@uleam.edu.ec');

        return $this->postJson('/api/solicitudes', [
            'mobilization_type' => $type, 'origin' => 'MANTA', 'destination' => 'PORTOVIEJO CU',
            'travel_reason' => 'Escenario académico automatizado sin operación real.',
            'departure_date' => now()->addDays(10)->toDateString(), 'departure_time' => '08:00',
            'return_date' => now()->addDays(11)->toDateString(), 'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true, 'occupant_count' => 2,
        ])->assertCreated()->json('request.id');
    }

    private function assigned(?int $request = null): int
    {
        $request ??= $this->request();
        $this->as('secretaria@uleam.edu.ec');
        $this->patchJson("/api/solicitudes/{$request}/autorizar-secretaria", ['action' => 'approve'])->assertOk();

        $vehicleId = Vehicle::where('operational_status', 'disponible')
            ->whereColumn('current_mileage', '<', 'next_oil_change_mileage')
            ->value('id');

        return $this->postJson('/api/hojas-ruta', [
            'request_id' => $request, 'vehicle_id' => $vehicleId,
            'driver_id' => $this->driver('conductor1@uleam.edu.ec'),
        ])->assertCreated()->json('route_sheet.id');
    }

    private function departed(?int $request = null): int
    {
        $sheet = $this->assigned($request);
        $this->as('conductor1@uleam.edu.ec');
        $this->patchJson("/api/hojas-ruta/{$sheet}/responder", ['action' => 'accept'])->assertOk();
        $this->as('mecanico@uleam.edu.ec');
        $components = collect($this->getJson('/api/inspecciones/componentes')->assertOk()->json())->values()
            ->map(fn ($c) => ['id' => $c['id'], 'physical_condition' => 'BUENO'])->all();
        $this->postJson('/api/actas-entrega', [
            'route_sheet_id' => $sheet, 'registration_type' => 'salida', 'fuel_level' => 'full',
            'checkpoint_mileage' => 45000, 'components' => $components,
        ])->assertCreated();

        return $sheet;
    }

    private function arrive(int $sheet): void
    {
        $this->as('mecanico@uleam.edu.ec');
        $this->postJson('/api/actas-recepcion-llegada', [
            'hoja_ruta_id' => $sheet, 'kilometraje_garita' => 45100, 'nivel_combustible' => '3/4',
        ])->assertOk();
    }
}
