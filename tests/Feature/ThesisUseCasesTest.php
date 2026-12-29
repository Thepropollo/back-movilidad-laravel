<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Fuel\Models\ServiceStation;
use Domain\Solicitudes\Models\PassengerManifest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\SupplyInventory;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Escenarios HTTP del anexo M. Ejecutar únicamente en la base aislada de pruebas. */
class ThesisUseCasesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_cu01_administrar_cuenta_editar_roles_bloquear_y_reactivar(): void
    {
        $this->as('admin@uleam.edu.ec');
        $id = $this->postJson('/api/admin/usuarios', [
            'name' => 'Ana Prueba CU01', 'email' => 'cu01@example.invalid',
            'password' => 'Prueba-CU01-Segura-123', 'roles' => ['docente'], 'job_title' => 'Docente',
        ])->assertCreated()->json('user.id');
        $this->patchJson("/api/admin/usuarios/{$id}", ['first_name' => 'Ana María', 'job_title' => 'Investigadora'])
            ->assertOk()->assertJsonPath('user.first_name', 'Ana María');
        $this->patchJson("/api/admin/usuarios/{$id}", ['roles' => ['estudiante']])->assertOk();
        $this->getJson("/api/admin/usuarios/{$id}")->assertOk()->assertJsonPath('roles.0.name', 'estudiante');
        $this->patchJson("/api/admin/usuarios/{$id}", ['is_active' => false])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => 'cu01@example.invalid', 'password' => 'Prueba-CU01-Segura-123'])->assertUnauthorized();
        $this->as('admin@uleam.edu.ec');
        $this->patchJson("/api/admin/usuarios/{$id}", ['is_active' => true])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => 'cu01@example.invalid', 'password' => 'Prueba-CU01-Segura-123'])->assertOk();
    }

    public function test_cu02_registrar_solicitud_e_invitar_participante(): void
    {
        $id = $this->request();
        $student = User::where('email', 'e1314433382@live.uleam.edu.ec')->firstOrFail();
        $invitation = $this->postJson("/api/solicitudes/{$id}/participantes", ['user_id' => $student->id])
            ->assertCreated()->assertJsonPath('participant.invitation_status', 'invitado')->json('participant.id');
        $this->getJson("/api/solicitudes/{$id}/participantes")->assertOk()->assertJsonFragment(['user_id' => $student->id]);
        $this->postJson("/api/solicitudes/{$id}/participantes", ['user_id' => $student->id])
            ->assertCreated()->assertJsonPath('participant.id', $invitation);
        $this->assertSame(1, PassengerManifest::where('request_id', $id)->where('user_id', $student->id)->count());
        $this->getJson("/api/solicitudes/{$id}/flujo")->assertOk()->assertJsonPath('request.status', 'pendiente_secretaria');
    }

    public function test_cu03_autorizar_solicitud_interna_y_comprobar_estado(): void
    {
        $id = $this->request();
        $this->as('secretaria@uleam.edu.ec');
        $this->getJson('/api/solicitudes?status=pendiente_secretaria')->assertOk()->assertJsonFragment(['id' => $id]);
        $this->patchJson("/api/solicitudes/{$id}/autorizar-secretaria", ['action' => 'approve', 'observation' => 'Requisitos revisados.'])
            ->assertOk()->assertJsonPath('request.status', 'autorizada_secretaria');
        $this->as('docente@uleam.edu.ec');
        $this->getJson("/api/solicitudes/{$id}/flujo")->assertOk()->assertJsonPath('request.status', 'autorizada_secretaria');
    }

    public function test_cu04_aprobar_externa_despues_de_secretaria(): void
    {
        $id = $this->request('externa');
        $this->as('secretaria@uleam.edu.ec');
        $this->patchJson("/api/solicitudes/{$id}/autorizar-secretaria", ['action' => 'approve'])
            ->assertOk()->assertJsonPath('request.status', 'pendiente_gerencia');
        $this->as('gerencia@uleam.edu.ec');
        $this->getJson('/api/solicitudes')->assertOk()->assertJsonFragment(['id' => $id]);
        $this->patchJson("/api/solicitudes/{$id}/aprobar-gerencia", ['action' => 'approve'])
            ->assertOk()->assertJsonPath('request.status', 'aprobado_gerencia');
        $this->as('secretaria@uleam.edu.ec');
        $this->getJson("/api/solicitudes/{$id}/flujo")->assertOk()->assertJsonPath('request.status', 'aprobado_gerencia');
    }

    public function test_cu05_asignar_rechazar_reasignar_y_ver_relacion(): void
    {
        $sheet = $this->assigned();
        $this->as('conductor1@uleam.edu.ec');
        $this->patchJson("/api/hojas-ruta/{$sheet}/responder", ['action' => 'reject', 'reason' => 'Impedimento para el horario.'])->assertOk();
        $this->as('secretaria@uleam.edu.ec');
        $driver = $this->driver('conductor.mecanico@uleam.edu.ec');
        $this->patchJson("/api/hojas-ruta/{$sheet}/reasignar", ['driver_id' => $driver])
            ->assertOk()->assertJsonPath('route_sheet.driver_id', $driver)->assertJsonPath('route_sheet.driver_response', 'pendiente');
        $requestId = RouteSheet::findOrFail($sheet)->request_id;
        $this->getJson('/api/vehicles')->assertOk()->assertJsonFragment(['route_sheet_id' => $sheet, 'request_id' => $requestId]);
        $this->getJson('/api/drivers')->assertOk()->assertJsonFragment(['route_sheet_id' => $sheet, 'request_id' => $requestId]);
        $this->as('conductor.mecanico@uleam.edu.ec');
        $this->getJson('/api/mis-viajes')->assertOk()->assertJsonFragment(['id' => $sheet]);
    }

    public function test_cu06_conductor_consulta_acepta_y_no_responde_dos_veces(): void
    {
        $sheet = $this->assigned();
        $this->as('conductor1@uleam.edu.ec');
        $this->getJson('/api/mis-viajes')->assertOk()->assertJsonFragment(['id' => $sheet]);
        $this->patchJson("/api/hojas-ruta/{$sheet}/responder", ['action' => 'accept'])
            ->assertOk()->assertJsonPath('route_sheet.driver_response', 'aceptado');
        $this->assertFalse((bool) RouteSheet::findOrFail($sheet)->driver->is_available);
        $this->patchJson("/api/hojas-ruta/{$sheet}/responder", ['action' => 'accept'])->assertStatus(400);
    }

    public function test_cu07_inspeccionar_salida_registrar_llegada_y_kilometraje(): void
    {
        $sheet = $this->departed();
        $this->assertSame('en_ruta', RouteSheet::findOrFail($sheet)->trip_status);
        $this->arrive($sheet);
        $route = RouteSheet::findOrFail($sheet);
        $this->assertSame('pendiente_feedback', $route->trip_status);
        $this->assertSame(45100, (int) $route->final_mileage);
    }

    public function test_cu08_registrar_parada_y_posicion_consultable_por_secretaria(): void
    {
        $sheet = $this->departed();
        $this->as('conductor1@uleam.edu.ec');
        $this->postJson("/api/hojas-ruta/{$sheet}/paradas", ['location' => 'Portoviejo', 'odometer_km' => 45050])
            ->assertCreated()->assertJsonPath('stop.sequence', 1);
        $this->postJson("/api/hojas-ruta/{$sheet}/posicion", ['latitude' => -0.95, 'longitude' => -80.72])->assertNoContent();
        $this->as('secretaria@uleam.edu.ec');
        $this->getJson("/api/hojas-ruta/{$sheet}/paradas")->assertOk()->assertJsonFragment(['location' => 'Portoviejo']);
        $this->getJson("/api/mapas/viajes/{$sheet}")->assertOk()->assertJsonPath('position.latitude', -0.95);
        $this->arrive($sheet);
        $this->as('conductor1@uleam.edu.ec');
        $this->postJson("/api/hojas-ruta/{$sheet}/posicion", ['latitude' => -0.95, 'longitude' => -80.72])->assertUnprocessable();
    }

    public function test_cu09_emitir_despachar_y_evitar_doble_despacho(): void
    {
        $sheet = $this->assigned();
        $this->as('conductor1@uleam.edu.ec');
        $this->patchJson("/api/hojas-ruta/{$sheet}/responder", ['action' => 'accept'])->assertOk();
        $this->as('secretaria@uleam.edu.ec');
        $order = $this->postJson('/api/ordenes-combustible', ['route_sheet_id' => $sheet, 'station_id' => ServiceStation::where('active_agreement', true)->value('id')])
            ->assertCreated()->json('fuel_order');
        $data = ['galones_reales_despachados' => 0.01, 'valor_total_pagado' => 0.01];
        $this->patchJson("/api/ordenes-combustible/{$order['order_code']}/despachar", $data)
            ->assertOk()->assertJsonPath('fuel_order.order_status', 'despachada');
        $this->patchJson("/api/ordenes-combustible/{$order['order_code']}/despachar", $data)->assertUnprocessable();
    }

    public function test_cu10_abrir_taller_ingresar_consumir_insumos_y_cerrar(): void
    {
        $mechanic = $this->as('mecanico@uleam.edu.ec');
        $supply = SupplyInventory::firstOrFail();
        $stock = $supply->current_stock;
        $this->postJson('/api/insumos/ingresos', ['reference' => 'CU10-PRUEBA', 'items' => [['supply_id' => $supply->id, 'quantity' => 3]]])->assertCreated();
        $vehicle = Vehicle::where('operational_status', 'disponible')
            ->whereColumn('current_mileage', '<', 'next_oil_change_mileage')
            ->firstOrFail();
        $order = $this->postJson('/api/ordenes-taller', [
            'vehicle_id' => $vehicle->id, 'responsible_mechanic_id' => $mechanic->id,
            'maintenance_type' => 'correctivo', 'work_details' => 'Revisión de frenos para escenario CU10.',
        ])->assertCreated()->json('work_order.id');
        $this->assertSame('en_taller', $vehicle->fresh()->operational_status);
        $this->patchJson("/api/ordenes-taller/{$order}/cerrar", [
            'trabajo_realizado' => 'Frenos revisados y probados.', 'insumos_utilizados' => [['id' => $supply->id, 'quantity' => 1]],
        ])->assertOk();
        $this->assertSame($stock + 2, $supply->fresh()->current_stock);
        $this->assertNotNull(WorkshopWorkOrder::findOrFail($order)->exit_date);
        $this->assertSame('disponible', $vehicle->fresh()->operational_status);
        $this->getJson("/api/insumos/{$supply->id}/movimientos")->assertOk()->assertJsonFragment(['type' => 'salida']);
    }

    public function test_cu11_calcular_liquidar_confirmar_y_cerrar(): void
    {
        $sheet = $this->departed();
        $this->arrive($sheet);
        $this->as('secretaria@uleam.edu.ec');
        $row = collect($this->getJson('/api/mis-comisiones-pendientes-liquidar')->assertOk()->json())->firstWhere('id', $sheet);
        $this->assertNotNull($row);
        $this->assertSame(User::where('email', 'docente@uleam.edu.ec')->value('first_name'), $row['request']['requester']['first_name']);
        $this->assertArrayNotHasKey('email', $row['request']['requester']);
        $this->getJson("/api/compensaciones/{$sheet}/calcular")->assertOk();
        $comp = $this->postJson("/api/compensaciones/{$sheet}/liquidar", ['comprobante_pago_url' => 'SIMULACION-CU11-SIN-PAGO-REAL'])
            ->assertOk()->json('compensation.id');
        $this->as('conductor1@uleam.edu.ec');
        $this->getJson('/api/mis-compensaciones')->assertOk()->assertJsonFragment(['id' => $comp]);
        $this->patchJson("/api/compensaciones/{$comp}/confirmar", ['action' => 'confirm'])
            ->assertOk()->assertJsonPath('compensation.payment_status', 'confirmado_conductor');
        $this->as('secretaria@uleam.edu.ec');
        $this->postJson("/api/compensaciones/{$sheet}/aprobar")->assertOk()->assertJsonPath('route_sheet.trip_status', 'finalizado');
        $route = RouteSheet::findOrFail($sheet);
        $this->assertSame('finalizada', $route->request->status);
        $this->assertTrue((bool) $route->driver->is_available);
        $this->assertSame('disponible', $route->vehicle->operational_status);
        $this->postJson("/api/compensaciones/{$sheet}/aprobar")->assertStatus(409);
    }

    public function test_cu12_generar_descargar_ver_pdf_y_exportar_reporte(): void
    {
        Storage::fake('local');
        $sheet = $this->assigned();
        $requestId = RouteSheet::findOrFail($sheet)->request_id;
        $this->as('secretaria@uleam.edu.ec');
        $document = $this->postJson('/api/documentos/generar', ['type' => 'hoja_ruta', 'request_id' => $requestId])
            ->assertCreated()->json('document.id');
        $this->getJson("/api/documentos?request_id={$requestId}")->assertOk()->assertJsonFragment(['id' => $document]);
        $download = $this->get("/api/documentos/{$document}/archivo")->assertOk();
        $this->assertStringStartsWith('PK', $download->streamedContent());
        $pdf = $this->get("/api/documentos/{$document}/vista-previa")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $csv = $this->get('/api/reportes/solicitudes?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('PORTOVIEJO CU', $csv);
    }

    public function test_cu13_aceptar_invitacion_viajar_y_evaluar_una_vez(): void
    {
        $request = $this->request();
        $student = User::where('email', 'e1314433382@live.uleam.edu.ec')->firstOrFail();
        $invitation = $this->postJson("/api/solicitudes/{$request}/participantes", ['user_id' => $student->id])->assertCreated()->json('participant.id');
        $this->as($student->email);
        $this->getJson('/api/mis-invitaciones')->assertOk()->assertJsonFragment(['id' => $invitation]);
        $this->patchJson("/api/participantes/{$invitation}/responder", ['action' => 'accept'])->assertOk();
        $sheet = $this->departed($request);
        $this->arrive($sheet);
        $this->as($student->email);
        $this->getJson('/api/mis-evaluaciones-pendientes')->assertOk()->assertJsonFragment(['id' => $sheet]);
        $evaluation = ['hoja_ruta_id' => $sheet, 'calificacion_conductor' => 5, 'calificacion_vehiculo' => 4];
        $this->postJson('/api/evaluaciones', $evaluation)->assertCreated();
        $this->postJson('/api/evaluaciones', $evaluation)->assertUnprocessable();
        $this->getJson('/api/mis-evaluaciones-pendientes')->assertOk()->assertJsonMissing(['id' => $sheet]);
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
            'academic_program' => 'Sistemas',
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
