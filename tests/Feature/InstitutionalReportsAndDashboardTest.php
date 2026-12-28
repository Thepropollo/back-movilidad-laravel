<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Documents\Models\GeneratedDocument;
use Domain\Solicitudes\Models\MobilizationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsignaHojaRuta;
use Tests\TestCase;

class InstitutionalReportsAndDashboardTest extends TestCase
{
    use AsignaHojaRuta, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        // El solicitante de los formularios debe tener cargo: la plantilla lo imprime.
        User::where('email', 'docente@uleam.edu.ec')->update(['job_title' => 'Docente']);
    }

    public function test_secretaria_dashboard_incluye_cola_y_kpis(): void
    {
        $this->actingAsEmail('secretaria@uleam.edu.ec');

        $this->getJson('/api/dashboard/metrics?focus=secretaria')
            ->assertOk()
            ->assertJsonPath('title', 'Operación de la flota')
            ->assertJsonStructure([
                'kpis',
                'queue',
                'charts',
                'exports',
                'recent',
            ]);
    }

    public function test_docente_dashboard_no_ve_cola_de_secretaria(): void
    {
        $this->actingAsEmail('docente@uleam.edu.ec');

        $response = $this->getJson('/api/dashboard/metrics?focus=docente')->assertOk();
        $this->assertSame('Mis movilizaciones', $response->json('title'));
        $labels = collect($response->json('kpis'))->pluck('label')->all();
        $this->assertNotContains('Por autorizar', $labels);
        $this->assertContains('En autorización', $labels);
        $this->assertContains('Salidas del mes', $labels);
    }

    public function test_facultad_y_gerencia_administrativa_tienen_tablero(): void
    {
        $this->actingAsEmail('decano@uleam.edu.ec');
        $facultad = $this->getJson('/api/dashboard/metrics?focus=responsable_facultad')->assertOk();
        $this->assertSame('Movilidad de la facultad', $facultad->json('title'));
        $this->assertGreaterThanOrEqual(4, count($facultad->json('kpis')));
        $this->assertNotEmpty($facultad->json('recent'));

        $this->actingAsEmail('gerencia@uleam.edu.ec');
        $vic = $this->getJson('/api/dashboard/metrics?focus=gerencia_administrativa')->assertOk();
        $this->assertSame('Autorización de viajes externos', $vic->json('title'));
        $labels = collect($vic->json('kpis'))->pluck('label')->all();
        $this->assertContains('Por aprobar', $labels);
        $this->assertContains('Externas del mes', $labels);
    }

    public function test_flujo_devuelve_linea_de_fases_y_alerta_al_solicitante(): void
    {
        $this->actingAsEmail('docente@uleam.edu.ec');
        $requestId = $this->postJson('/api/solicitudes', [
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'CHONE FASES',
            'travel_reason' => 'Práctica de campo para línea de proceso',
            'departure_date' => now()->addDays(3)->toDateString(),
            'departure_time' => '08:00',
            'return_date' => now()->addDays(3)->toDateString(),
            'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true,
        ])->assertCreated()->json('request.id');

        $flujo = $this->getJson("/api/solicitudes/{$requestId}/flujo")->assertOk();
        $phases = collect($flujo->json('phases'));
        $this->assertContains('secretaria', $phases->pluck('key')->all());
        $this->assertSame('current', $phases->firstWhere('key', 'secretaria')['state']);
        $this->assertSame('pending', $phases->firstWhere('key', 'asignacion')['state']);

        $alerts = collect($this->getJson('/api/alertas')->assertOk()->json('alerts'));
        $this->assertTrue(
            $alerts->contains(fn (array $alert) => $alert['type'] === 'solicitud_en_tramite'),
            'El docente debe ver el aviso de trámite en Secretaría.'
        );

        $this->actingAsEmail('secretaria@uleam.edu.ec');
        $this->patchJson("/api/solicitudes/{$requestId}/autorizar-secretaria", [
            'action' => 'approve',
            'observation' => 'Autorizada para asignar.',
        ])->assertOk();

        $this->actingAsEmail('docente@uleam.edu.ec');
        $after = collect($this->getJson('/api/alertas')->assertOk()->json('alerts'));
        // Solo el aviso de esta solicitud: el seed deja otras solicitudes del docente en trámite.
        $this->assertFalse(
            $after->contains(fn (array $alert) => $alert['type'] === 'solicitud_en_tramite'
                && ($alert['detail']['motivo'] ?? null) === 'Práctica de campo para línea de proceso'),
            'Al autorizar, el aviso de espera en Secretaría debe desaparecer.'
        );
        $this->assertTrue(
            $after->contains(fn (array $alert) => $alert['type'] === 'solicitud_autorizada'),
            'El docente debe ver que ya está autorizada y espera unidad.'
        );

        $asignada = collect(
            $this->getJson("/api/solicitudes/{$requestId}/flujo")->assertOk()->json('phases')
        )->firstWhere('key', 'secretaria');
        $this->assertSame('done', $asignada['state']);
    }

    public function test_reportes_se_exportan_en_pdf_institucional(): void
    {
        $this->actingAsEmail('secretaria@uleam.edu.ec');

        foreach (['solicitudes', 'mensual', 'aceite', 'novedades', 'flota'] as $kind) {
            $response = $this->get("/api/reportes/{$kind}?format=pdf");
            $response->assertOk();
            $this->assertStringStartsWith('%PDF', $response->streamedContent());
            $this->assertStringContainsString('application/pdf', (string) $response->headers->get('content-type'));
        }
    }

    public function test_informe_mensual_pdf_responde_error_claro_sin_libreoffice(): void
    {
        $this->actingAsEmail('secretaria@uleam.edu.ec');
        config(['services.libreoffice.binary' => '/ruta/inexistente/soffice']);

        $this->getJson('/api/reportes/mensual?format=pdf')
            ->assertStatus(503)
            ->assertJsonStructure(['message']);
    }

    public function test_mecanico_descarga_control_de_aceite_y_no_flota(): void
    {
        $this->actingAsEmail('mecanico@uleam.edu.ec');

        $this->get('/api/reportes/aceite?format=pdf')->assertOk();
        $this->getJson('/api/reportes/flota')->assertForbidden();
    }

    public function test_generar_orden_pdf_deja_trazabilidad(): void
    {
        $this->actingAsEmail('docente@uleam.edu.ec');
        $requestId = $this->postJson('/api/solicitudes', [
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO PDF',
            'travel_reason' => 'Prueba de formato institucional',
            'departure_date' => now()->addDays(3)->toDateString(),
            'departure_time' => '08:00',
            'return_date' => now()->addDays(4)->toDateString(),
            'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true,
            'occupant_count' => 5,
            'activity_type' => 'visitas_academicas',
            'academic_program' => 'Sistemas',
        ])->assertCreated()->json('request.id');

        $this->actingAsEmail('secretaria@uleam.edu.ec');
        $this->asignarHojaRutaDisponible($requestId);
        $created = $this->postJson('/api/documentos/generar', [
            'type' => 'orden_movilizacion',
            'request_id' => $requestId,
        ])->assertCreated()->json('document');

        $this->assertSame('orden_movilizacion', $created['document_type']);

        $file = $this->get("/api/documentos/{$created['id']}/archivo");
        $file->assertOk();
        $this->assertStringStartsWith('PK', $file->streamedContent());
        $this->assertStringContainsString('wordprocessingml.document', (string) $file->headers->get('content-type'));
        $this->assertStringContainsString('ORDEN DE MOVILIZACIÓN INTERNA', $this->docxText($file->streamedContent()));

        $flujo = $this->getJson("/api/solicitudes/{$requestId}/flujo")->assertOk();
        $actions = collect($flujo->json('timeline'))->pluck('action')->all();
        $this->assertContains('DOCUMENTO_GENERADO', $actions);
    }

    public function test_generar_orden_dos_veces_reutiliza_el_mismo_documento(): void
    {
        $this->actingAsEmail('docente@uleam.edu.ec');
        $requestId = $this->postJson('/api/solicitudes', [
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO UNICA',
            'travel_reason' => 'Prueba de orden unica',
            'departure_date' => now()->addDays(3)->toDateString(),
            'departure_time' => '08:00',
            'return_date' => now()->addDays(4)->toDateString(),
            'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true,
            'occupant_count' => 5,
            'activity_type' => 'visitas_academicas',
            'academic_program' => 'Sistemas',
        ])->assertCreated()->json('request.id');

        $this->actingAsEmail('secretaria@uleam.edu.ec');
        $this->asignarHojaRutaDisponible($requestId);
        $primera = $this->postJson('/api/documentos/generar', [
            'type' => 'orden_movilizacion',
            'request_id' => $requestId,
        ])->assertCreated()->json('document.id');
        $segunda = $this->postJson('/api/documentos/generar', [
            'type' => 'orden_movilizacion',
            'request_id' => $requestId,
        ])->assertCreated()->json('document.id');

        $this->assertSame($primera, $segunda);
        $this->assertSame(1, GeneratedDocument::query()
            ->where('document_type', 'orden_movilizacion')
            ->where('request_id', $requestId)
            ->count());
    }

    public function test_orden_descarga_el_archivo_guardado_sin_regenerar(): void
    {
        $documentId = $this->crearOrdenParaDocumento('PORTOVIEJO VIEJO');
        $requestId = GeneratedDocument::findOrFail($documentId)->request_id;
        MobilizationRequest::query()->whereKey($requestId)->update(['destination' => 'PORTOVIEJO NUEVO']);

        $docx = $this->docxText($this->get("/api/documentos/{$documentId}/archivo")->streamedContent());
        $this->assertStringContainsString('PORTOVIEJO VIEJO', $docx);
        $this->assertStringNotContainsString('PORTOVIEJO NUEVO', $docx);
    }

    private function docxText(string $binary): string
    {
        $path = tempnam(sys_get_temp_dir(), 'docxtest');
        file_put_contents($path, $binary);
        $zip = new \ZipArchive;
        $zip->open($path);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($path);

        return html_entity_decode(strip_tags($xml));
    }

    public function test_listado_marca_can_download_segun_permiso_real(): void
    {
        $this->actingAsEmail('docente@uleam.edu.ec');
        $requestId = $this->postJson('/api/solicitudes', [
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO LISTADO',
            'travel_reason' => 'Prueba de listado',
            'departure_date' => now()->addDays(3)->toDateString(),
            'departure_time' => '08:00',
            'return_date' => now()->addDays(4)->toDateString(),
            'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true,
        ])->assertCreated()->json('request.id');

        $this->actingAsEmail('secretaria@uleam.edu.ec');
        $this->asignarHojaRutaDisponible($requestId);
        $documentId = $this->postJson('/api/documentos/generar', [
            'type' => 'orden_movilizacion',
            'request_id' => $requestId,
        ])->assertCreated()->json('document.id');
        // Documento de tipo que el docente no puede generar: aparece en su listado por la solicitud.
        \Domain\Documents\Models\GeneratedDocument::query()->whereKey($documentId)->update(['document_type' => 'informe_mensual']);

        $this->actingAsEmail('docente@uleam.edu.ec');
        $docente = collect($this->getJson('/api/documentos')->assertOk()->json())->firstWhere('id', $documentId);
        $this->assertNotNull($docente);
        $this->assertFalse($docente['can_download']);
        $this->get("/api/documentos/{$documentId}/archivo")->assertForbidden();

        $this->actingAsEmail('secretaria@uleam.edu.ec');
        $secretaria = collect($this->getJson('/api/documentos')->assertOk()->json())->firstWhere('id', $documentId);
        $this->assertTrue($secretaria['can_download']);
    }

    private function crearOrdenParaDocumento(string $destino): int
    {
        $this->actingAsEmail('docente@uleam.edu.ec');
        $requestId = $this->postJson('/api/solicitudes', [
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => $destino,
            'travel_reason' => 'Prueba de orden de movilización',
            'departure_date' => now()->addDays(3)->toDateString(),
            'departure_time' => '08:00',
            'return_date' => now()->addDays(4)->toDateString(),
            'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true,
        ])->assertCreated()->json('request.id');

        $this->actingAsEmail('secretaria@uleam.edu.ec');
        // La orden se genera después de asignar chofer y vehículo.
        $this->asignarHojaRutaDisponible($requestId);

        return $this->postJson('/api/documentos/generar', [
            'type' => 'orden_movilizacion',
            'request_id' => $requestId,
        ])->assertCreated()->json('document.id');
    }

    public function test_gerencia_administrativa_no_puede_exportar_flota(): void
    {
        $this->actingAsEmail('gerencia@uleam.edu.ec');
        $this->getJson('/api/reportes/flota')->assertForbidden();
        $this->get('/api/reportes/mensual?format=pdf')->assertOk();
    }

    public function test_alertas_de_viaje_incluyen_detalle_visible(): void
    {
        $this->actingAsEmail('docente@uleam.edu.ec');
        $requestId = $this->postJson('/api/solicitudes', [
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO ALERTA',
            'travel_reason' => 'Práctica de campo',
            'departure_date' => now()->addDays(2)->toDateString(),
            'departure_time' => '07:30',
            'return_date' => now()->addDays(2)->toDateString(),
            'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true,
        ])->assertCreated()->json('request.id');

        $this->actingAsEmail('secretaria@uleam.edu.ec');
        $pending = collect($this->getJson('/api/alertas')->assertOk()->json('alerts'))
            ->first(fn (array $alert) => $alert['type'] === 'viaje_autorizar' && ($alert['detail']['destino'] ?? null) === 'PORTOVIEJO ALERTA');

        $this->assertNotEmpty($pending);
        $this->assertSame('MANTA', $pending['detail']['origen']);
        $this->assertStringContainsString('Autorizar', $pending['detail']['accion']);

        $this->patchJson("/api/solicitudes/{$requestId}/autorizar-secretaria", [
            'action' => 'approve',
            'observation' => 'Autorizada; el aviso debe desaparecer.',
        ])->assertOk();

        $after = collect($this->getJson('/api/alertas')->assertOk()->json('alerts'));
        $this->assertFalse(
            $after->contains(fn (array $alert) => $alert['type'] === 'viaje_autorizar' && ($alert['detail']['destino'] ?? null) === 'PORTOVIEJO ALERTA'),
            'La notificación debe eliminarse cuando Secretaría ya autorizó el viaje.'
        );

        $this->actingAsEmail('conductor1@uleam.edu.ec');
        $driverPending = collect($this->getJson('/api/alertas')->assertOk()->json('alerts'))
            ->contains(fn (array $alert) => $alert['type'] === 'viaje_autorizar');
        $this->assertFalse($driverPending);
    }

    private function actingAsEmail(string $email): User
    {
        $user = User::where('email', $email)->firstOrFail();
        Sanctum::actingAs($user);

        return $user;
    }
}
