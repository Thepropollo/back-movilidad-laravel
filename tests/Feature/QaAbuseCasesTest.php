<?php

namespace Tests\Feature;

use App\Rules\EcuadorianNationalId;
use Carbon\Carbon;
use Domain\Alerts\Models\Alert;
use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FirmaOrdenMovilizacion;
use Tests\TestCase;

/** Regresiones del QA: entradas raras o fuera de orden que antes se aceptaban. */
class QaAbuseCasesTest extends TestCase
{
    use FirmaOrdenMovilizacion;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_cedula_valida_digito_verificador(): void
    {
        $this->assertTrue(EcuadorianNationalId::isValid('1710034065'));
        $this->assertFalse(EcuadorianNationalId::isValid('1234567890'));
        $this->assertFalse(EcuadorianNationalId::isValid('ABCDEFGHIJ'));
        $this->assertFalse(EcuadorianNationalId::isValid('9910034065'));
    }

    public function test_accion_desconocida_no_aprueba(): void
    {
        $requestId = $this->createRequest('PRUEBA ACCION');

        $this->as('secretaria@uleam.edu.ec');
        $this->patchJson("/api/solicitudes/{$requestId}/autorizar-secretaria", ['action' => 'rechazar'])
            ->assertUnprocessable();
        $this->getJson("/api/solicitudes/{$requestId}/flujo")->assertJsonPath('request.status', 'pendiente_secretaria');
    }

    public function test_solicitudes_incoherentes_o_duplicadas(): void
    {
        $this->as('docente@uleam.edu.ec');
        $sameDay = $this->payload('MISMO DIA');
        $sameDay['return_date'] = $sameDay['departure_date'];
        $sameDay['return_time'] = '07:00';
        $this->postJson('/api/solicitudes', $sameDay)->assertUnprocessable()->assertJsonValidationErrors('return_time', 'errors');

        $tooLong = $this->payload('MUY LARGA');
        $tooLong['return_date'] = now()->addDays(200)->toDateString();
        $this->postJson('/api/solicitudes', $tooLong)->assertUnprocessable();

        $this->postJson('/api/solicitudes', $this->payload('DOBLE CLIC'))->assertCreated();
        $this->postJson('/api/solicitudes', $this->payload('DOBLE CLIC'))->assertUnprocessable();

        $this->getJson('/api/solicitudes?from=hola')->assertUnprocessable();
        $this->getJson('/api/solicitudes/abc/flujo')->assertNotFound();
    }

    public function test_viaje_no_sale_con_vehiculo_en_taller_ni_se_paga_antes_de_tiempo(): void
    {
        $sheetId = $this->acceptedTrip();
        $vehicleId = Vehicle::where('plate', 'MBA-2468')->value('id');

        $this->as('mecanico@uleam.edu.ec');
        $components = collect($this->getJson('/api/inspecciones/componentes')->json())->values();
        $inspect = fn (string $first) => $this->postJson('/api/actas-entrega', [
            'route_sheet_id' => $sheetId,
            'registration_type' => 'salida',
            'fuel_level' => 'full',
            'checkpoint_mileage' => 45000,
            'components' => $components->map(fn ($c, $i) => ['id' => $c['id'], 'physical_condition' => $i === 0 ? $first : 'BUENO'])->all(),
        ]);

        $inspect('MALO')->assertCreated();
        $inspect('BUENO')->assertUnprocessable();
        $this->assertSame('en_taller', Vehicle::find($vehicleId)->operational_status);

        $this->as('secretaria@uleam.edu.ec');
        $this->postJson("/api/compensaciones/{$sheetId}/liquidar", ['comprobante_pago_url' => 'TRX-1'])->assertUnprocessable();
        $this->postJson("/api/compensaciones/{$sheetId}/aprobar")->assertNotFound();
        $this->assertSame('en_taller', Vehicle::find($vehicleId)->operational_status);
    }

    public function test_solicitud_del_mismo_dia_en_la_noche_de_ecuador(): void
    {
        // 20:00 en Ecuador ya es el día siguiente en UTC: "hoy" debe ser el de Ecuador.
        $this->travelTo(Carbon::parse('2026-12-15 20:00', 'America/Guayaquil'));
        $this->as('docente@uleam.edu.ec');
        $this->postJson('/api/solicitudes', array_merge($this->payload('NOCHE'), [
            'departure_date' => '2026-12-15', 'departure_time' => '23:00',
            'return_date' => '2026-12-16', 'return_time' => '18:00',
        ]))->assertCreated();
    }

    public function test_secretaria_liquida_y_cierra_viaje_de_otro_docente(): void
    {
        $sheetId = $this->acceptedTrip();
        $this->as('mecanico@uleam.edu.ec');
        $components = collect($this->getJson('/api/inspecciones/componentes')->json())->values();
        $this->postJson('/api/actas-entrega', [
            'route_sheet_id' => $sheetId, 'registration_type' => 'salida', 'fuel_level' => 'full', 'checkpoint_mileage' => 45000,
            'components' => $components->map(fn ($c) => ['id' => $c['id'], 'physical_condition' => 'BUENO'])->all(),
        ])->assertCreated();
        $this->postJson('/api/actas-recepcion-llegada', ['hoja_ruta_id' => $sheetId, 'kilometraje_garita' => 45100, 'nivel_combustible' => '3/4'])->assertOk();

        // Secretaría ve el viaje aunque no lo solicitó; el gerencia_administrativa no tiene acceso a la lista.
        $this->as('secretaria@uleam.edu.ec');
        $this->getJson('/api/mis-comisiones-pendientes-liquidar')->assertOk()->assertJsonFragment(['id' => $sheetId]);
        $this->postJson("/api/compensaciones/{$sheetId}/liquidar", ['comprobante_pago_url' => 'TRX-1'])->assertOk();
        $this->postJson("/api/compensaciones/{$sheetId}/aprobar")->assertOk();
        $this->assertSame('finalizada', RouteSheet::find($sheetId)->request->status);
        $this->as('gerencia@uleam.edu.ec');
        $this->getJson('/api/mis-comisiones-pendientes-liquidar')->assertForbidden();
    }

    public function test_conductor_mecanico_no_inspecciona_su_propio_viaje(): void
    {
        $dual = User::where('email', 'conductor.mecanico@uleam.edu.ec')->firstOrFail();
        $sheetId = $this->acceptedTrip(Driver::where('user_id', $dual->id)->value('id'), 'conductor.mecanico@uleam.edu.ec');

        $this->as('conductor.mecanico@uleam.edu.ec');
        $components = collect($this->getJson('/api/inspecciones/componentes')->json())->values();
        $this->postJson('/api/actas-entrega', [
            'route_sheet_id' => $sheetId,
            'registration_type' => 'salida',
            'fuel_level' => 'full',
            'checkpoint_mileage' => 45000,
            'components' => $components->map(fn ($c) => ['id' => $c['id'], 'physical_condition' => 'BUENO'])->all(),
        ])->assertUnprocessable();
    }

    public function test_administracion_de_usuarios(): void
    {
        $this->as('secretaria@uleam.edu.ec');
        $this->getJson('/api/admin/usuarios')->assertForbidden(); // user management belongs to administrador only

        $admin = $this->as('admin@uleam.edu.ec');
        $this->deleteJson("/api/admin/usuarios/{$admin->id}")->assertUnprocessable();
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'is_active' => true]);

        $base = [
            'national_id' => '1710034065',
            'name' => 'QA Prueba',
            'email' => 'nuevo.qa@uleam.edu.ec',
            'password' => 'Clave-Segura-12345',
            'roles' => ['docente'],
            'job_title' => 'Docente',
        ];
        $this->postJson('/api/admin/usuarios', ['email' => 'DOCENTE@ULEAM.EDU.EC'] + $base)->assertUnprocessable();
        $this->postJson('/api/admin/usuarios', ['national_id' => '1234567890'] + $base)->assertUnprocessable();
        $this->postJson('/api/admin/usuarios', ['email' => 'Nuevo.QA@ULEAM.edu.ec'] + $base)->assertCreated()
            ->assertJsonPath('user.email', 'nuevo.qa@uleam.edu.ec');
    }

    public function test_reportes_alertas_y_csv(): void
    {
        $this->as('secretaria@uleam.edu.ec');
        foreach (['solicitudes', 'viajes', 'mensual'] as $report) {
            $this->getJson("/api/reportes/{$report}?from=hola")->assertStatus(422);
        }

        $this->as('docente@uleam.edu.ec');
        $this->postJson('/api/solicitudes', $this->payload('=HYPERLINK("http://x.test","clic")'))->assertCreated();
        $this->as('secretaria@uleam.edu.ec');
        $csv = $this->get('/api/reportes/solicitudes?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('"\'=HYPERLINK', $csv);

        $alert = Alert::forceCreate(['key' => 'qa-secretaria', 'type' => 'qa', 'severity' => 'baja', 'title' => 'QA', 'message' => 'QA', 'audience_role' => 'secretaria']);
        $this->as('docente@uleam.edu.ec');
        $this->postJson("/api/alertas/{$alert->id}/leida")->assertNotFound();
        $this->as('secretaria@uleam.edu.ec');
        $this->postJson("/api/alertas/{$alert->id}/leida")->assertOk();
    }

    public function test_no_se_invita_ni_acepta_cuando_el_viaje_ya_salio(): void
    {
        $this->as('docente@uleam.edu.ec');
        $requestId = $this->createRequest('INVITACION TARDIA');
        $student = User::where('email', 'e1314433382@live.uleam.edu.ec')->firstOrFail();
        $invitationId = $this->postJson("/api/solicitudes/{$requestId}/participantes", ['user_id' => $student->id])
            ->assertCreated()->json('participant.id');

        MobilizationRequest::whereKey($requestId)->update(['status' => 'en_ruta']);

        $this->postJson("/api/solicitudes/{$requestId}/participantes", ['user_id' => $student->id])->assertStatus(422);
        $this->as('e1314433382@live.uleam.edu.ec');
        $this->patchJson("/api/participantes/{$invitationId}/responder", ['action' => 'accept'])->assertStatus(422);
        $this->patchJson("/api/participantes/{$invitationId}/responder", ['action' => 'reject', 'reason' => 'Tarde'])->assertOk();
    }

    private function acceptedTrip(?int $driverId = null, string $driverEmail = 'conductor1@uleam.edu.ec'): int
    {
        $requestId = $this->createRequest('PRUEBA VIAJE');
        $this->as('secretaria@uleam.edu.ec');
        $this->patchJson("/api/solicitudes/{$requestId}/autorizar-secretaria", ['action' => 'approve'])->assertOk();
        $this->firmarOrdenMovilizacion($requestId);
        $sheetId = $this->postJson('/api/hojas-ruta', [
            'request_id' => $requestId,
            'vehicle_id' => Vehicle::where('plate', 'MBA-2468')->value('id'),
            'driver_id' => $driverId ?? Driver::where('user_id', User::where('email', $driverEmail)->value('id'))->value('id'),
        ])->assertCreated()->json('route_sheet.id');

        $this->as($driverEmail);
        $this->patchJson("/api/hojas-ruta/{$sheetId}/responder", ['action' => 'acepto'])->assertUnprocessable();
        $this->patchJson("/api/hojas-ruta/{$sheetId}/responder", ['action' => 'accept'])->assertOk();

        return $sheetId;
    }

    private function createRequest(string $destination): int
    {
        $this->as('docente@uleam.edu.ec');

        return $this->postJson('/api/solicitudes', $this->payload($destination))->assertCreated()->json('request.id');
    }

    private function as(string $email): User
    {
        $user = User::where('email', $email)->firstOrFail();
        Sanctum::actingAs($user);

        return $user;
    }

    /** @return array<string, mixed> */
    private function payload(string $destination): array
    {
        return [
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => $destination,
            'travel_reason' => 'Prueba QA',
            'departure_date' => now()->addDays(10)->toDateString(),
            'departure_time' => '08:00',
            'return_date' => now()->addDays(11)->toDateString(),
            'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true,
        ];
    }
}
