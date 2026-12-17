<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Requests\Models\GeneratedDocument;
use Domain\Requests\Models\MobilizationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InstitutionalReportsAndDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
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

    public function test_facultad_y_vicerrector_tienen_tablero_con_constancia(): void
    {
        $this->actingAsEmail('decano@uleam.edu.ec');
        $facultad = $this->getJson('/api/dashboard/metrics?focus=responsable_facultad')->assertOk();
        $this->assertSame('Movilidad de la facultad', $facultad->json('title'));
        $this->assertGreaterThanOrEqual(4, count($facultad->json('kpis')));
        $this->assertNotEmpty($facultad->json('recent'));

        $this->actingAsEmail('vicerrector@uleam.edu.ec');
        $vic = $this->getJson('/api/dashboard/metrics?focus=vicerrector')->assertOk();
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
        $this->assertFalse(
            $after->contains(fn (array $alert) => $alert['type'] === 'solicitud_en_tramite'),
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
            'occupant_count' => 12,
            'activity_type' => 'visitas_academicas',
            'academic_program' => 'Sistemas',
        ])->assertCreated()->json('request.id');

        $this->actingAsEmail('secretaria@uleam.edu.ec');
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
            'occupant_count' => 12,
            'activity_type' => 'visitas_academicas',
            'academic_program' => 'Sistemas',
        ])->assertCreated()->json('request.id');

        $this->actingAsEmail('secretaria@uleam.edu.ec');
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

    public function test_nombre_de_autoridad_no_aparece_en_docx_sin_firma(): void
    {
        $documentId = $this->crearOrdenParaFirma('PORTOVIEJO AUTORIDAD');
        $autoridad = User::where('email', 'vicerrector@uleam.edu.ec')->firstOrFail();
        $nombre = trim($autoridad->first_name.' '.$autoridad->last_name);

        $sinFirma = $this->docxText($this->get("/api/documentos/{$documentId}/archivo")->streamedContent());
        $this->assertStringNotContainsString($nombre, $sinFirma);
    }

    public function test_orden_sin_firmas_se_regenera_al_descargar_y_firmada_no_cambia(): void
    {
        $documentId = $this->crearOrdenParaFirma('PORTOVIEJO VIEJO');
        $requestId = GeneratedDocument::findOrFail($documentId)->request_id;
        MobilizationRequest::query()->whereKey($requestId)->update(['destination' => 'PORTOVIEJO NUEVO']);

        $sinFirma = $this->docxText($this->get("/api/documentos/{$documentId}/archivo")->streamedContent());
        $this->assertStringContainsString('PORTOVIEJO NUEVO', $sinFirma);

        $this->postJson("/api/documentos/{$documentId}/firmar", ['slot' => 'autoridad', 'declaration' => true])
            ->assertOk();
        $hashFirmado = GeneratedDocument::findOrFail($documentId)->file_hash;

        MobilizationRequest::query()->whereKey($requestId)->update(['destination' => 'PORTOVIEJO OTRO']);
        $this->get("/api/documentos/{$documentId}/archivo")->assertOk();

        $this->assertSame($hashFirmado, GeneratedDocument::findOrFail($documentId)->file_hash);
        $this->getJson("/api/documentos/{$documentId}/verificar")->assertOk()->assertJsonPath('valid', true);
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

    public function test_solo_autoridad_firma_la_orden_y_queda_registrada(): void
    {
        $this->actingAsEmail('docente@uleam.edu.ec');
        $requestId = $this->postJson('/api/solicitudes', [
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO FIRMA',
            'travel_reason' => 'Prueba de firma electrónica',
            'departure_date' => now()->addDays(3)->toDateString(),
            'departure_time' => '08:00',
            'return_date' => now()->addDays(4)->toDateString(),
            'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true,
        ])->assertCreated()->json('request.id');

        $this->actingAsEmail('secretaria@uleam.edu.ec');
        \Domain\Requests\Models\MobilizationRequest::whereKey($requestId)->update(['status' => 'autorizada_secretaria']);
        $this->postJson('/api/hojas-ruta', [
            'request_id' => $requestId,
            'vehicle_id' => \Domain\Vehicles\Models\Vehicle::query()->where('operational_status', 'disponible')->value('id'),
            'driver_id' => \Domain\Auth\Models\Driver::query()->value('id'),
        ])->assertSuccessful();
        $documentId = $this->postJson('/api/documentos/generar', [
            'type' => 'orden_movilizacion',
            'request_id' => $requestId,
        ])->assertCreated()->json('document.id');

        // La orden solo tiene el espacio de autoridad: solicitante y secretaría ya no son espacios.
        $this->postJson("/api/documentos/{$documentId}/firmar", [
            'slot' => 'solicitante',
            'declaration' => true,
        ])->assertStatus(422);

        $this->postJson("/api/documentos/{$documentId}/firmar", [
            'slot' => 'autoridad',
            'declaration' => true,
        ])->assertOk()->assertJsonPath('signature.slot', 'autoridad');

        $this->postJson("/api/documentos/{$documentId}/firmar", [
            'slot' => 'autoridad',
            'declaration' => true,
        ])->assertStatus(422);

        $this->actingAsEmail('docente@uleam.edu.ec');
        $this->postJson("/api/documentos/{$documentId}/firmar", [
            'slot' => 'autoridad',
            'declaration' => true,
        ])->assertStatus(422);

        $this->getJson("/api/documentos/{$documentId}/verificar")
            ->assertOk()
            ->assertJsonPath('valid', true);

        $flujo = $this->getJson("/api/solicitudes/{$requestId}/flujo")->assertOk();
        $this->assertContains('DOCUMENTO_FIRMADO', collect($flujo->json('timeline'))->pluck('action')->all());
    }

    public function test_firma_de_slot_ya_firmado_devuelve_422_y_no_duplica(): void
    {
        $documentId = $this->crearOrdenParaFirma('PORTOVIEJO DUP');

        $this->postJson("/api/documentos/{$documentId}/firmar", ['slot' => 'autoridad', 'declaration' => true])
            ->assertOk();
        $this->postJson("/api/documentos/{$documentId}/firmar", ['slot' => 'autoridad', 'declaration' => true])
            ->assertStatus(422);

        $this->assertSame(1, \Domain\Requests\Models\DocumentSignature::where('document_id', $documentId)->where('slot', 'autoridad')->count());
    }

    public function test_misma_persona_no_puede_firmar_dos_espacios_del_mismo_documento(): void
    {
        $user = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
        $user->roles()->syncWithoutDetaching([\Domain\Auth\Models\Role::where('name', 'docente')->value('id')]);
        $document = \Domain\Requests\Models\GeneratedDocument::create([
            'document_type' => 'hoja_ruta',
            'source' => 'uploaded',
            'file_path' => 'documentos/hoja.docx',
            'original_filename' => 'hoja.docx',
            'mime_type' => 'application/pdf',
            'file_hash' => str_repeat('c', 64),
            'generated_by' => $user->id,
        ]);
        $service = app(\Domain\Requests\Actions\SignInstitutionalDocumentAction::class);
        $service->execute($document, $user, 'secretaria');

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->expectExceptionMessage('Ya firmó este documento con otro espacio');
        $service->execute($document, $user->refresh(), 'solicitante');
    }

    public function test_verificar_detecta_archivo_alterado(): void
    {
        $documentId = $this->crearOrdenParaFirma('PORTOVIEJO ALTER');
        $this->postJson("/api/documentos/{$documentId}/firmar", ['slot' => 'autoridad', 'declaration' => true])
            ->assertOk();

        $path = \Domain\Requests\Models\GeneratedDocument::findOrFail($documentId)->file_path;
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, 'contenido alterado');

        $this->getJson("/api/documentos/{$documentId}/verificar")
            ->assertOk()
            ->assertJsonPath('file_integrity_valid', false)
            ->assertJsonPath('valid', false);
    }

    public function test_documento_sin_hash_ni_archivo_no_se_firma(): void
    {
        $actor = $this->actingAsEmail('secretaria@uleam.edu.ec');
        $document = \Domain\Requests\Models\GeneratedDocument::create([
            'document_type' => 'orden_movilizacion',
            'source' => 'uploaded',
            'file_path' => 'documentos/inexistente.docx',
            'original_filename' => 'inexistente.docx',
            'mime_type' => 'application/pdf',
            'file_hash' => null,
            'generated_by' => $actor->id,
        ]);

        $this->postJson("/api/documentos/{$document->id}/firmar", ['slot' => 'autoridad', 'declaration' => true])
            ->assertStatus(422);

        $this->assertSame(0, \Domain\Requests\Models\DocumentSignature::where('document_id', $document->id)->count());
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
        $documentId = $this->postJson('/api/documentos/generar', [
            'type' => 'orden_movilizacion',
            'request_id' => $requestId,
        ])->assertCreated()->json('document.id');
        // Documento de tipo que el docente no puede generar: aparece en su listado por la solicitud.
        \Domain\Requests\Models\GeneratedDocument::query()->whereKey($documentId)->update(['document_type' => 'informe_mensual']);

        $this->actingAsEmail('docente@uleam.edu.ec');
        $docente = collect($this->getJson('/api/documentos')->assertOk()->json())->firstWhere('id', $documentId);
        $this->assertNotNull($docente);
        $this->assertFalse($docente['can_download']);
        $this->get("/api/documentos/{$documentId}/archivo")->assertForbidden();

        $this->actingAsEmail('secretaria@uleam.edu.ec');
        $secretaria = collect($this->getJson('/api/documentos')->assertOk()->json())->firstWhere('id', $documentId);
        $this->assertTrue($secretaria['can_download']);
    }

    public function test_constancia_de_firmas_devuelve_pdf_y_422_sin_firmas(): void
    {
        $documentId = $this->crearOrdenParaFirma('PORTOVIEJO CONSTANCIA');

        $this->get("/api/documentos/{$documentId}/constancia-firmas")
            ->assertStatus(422)
            ->assertJsonPath('message', 'El documento aún no tiene firmas. No hay constancia que emitir.');

        $this->postJson("/api/documentos/{$documentId}/firmar", ['slot' => 'autoridad', 'declaration' => true])
            ->assertOk();

        $response = $this->get("/api/documentos/{$documentId}/constancia-firmas");
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('Content-Disposition', 'inline; filename="constancia-firmas-'.$documentId.'.pdf"');
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    public function test_paquete_firmado_une_documento_y_constancia_en_pdf(): void
    {
        $soffice = (string) config('services.libreoffice.binary');
        if (trim((string) shell_exec('command -v '.escapeshellarg($soffice).' 2>/dev/null')) === '') {
            $this->markTestSkipped('LibreOffice (LIBREOFFICE_BIN) no está disponible en este entorno de pruebas.');
        }

        $documentId = $this->crearOrdenParaFirma('PORTOVIEJO PAQUETE');

        $this->get("/api/documentos/{$documentId}/paquete-firmado")
            ->assertStatus(422)
            ->assertJsonPath('message', 'El documento aún no tiene firmas. No hay constancia que emitir.');

        $this->postJson("/api/documentos/{$documentId}/firmar", ['slot' => 'autoridad', 'declaration' => true])
            ->assertOk();

        $response = $this->get("/api/documentos/{$documentId}/paquete-firmado");
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('Content-Disposition', 'inline; filename="PST-01-F-003-firmado-'.$documentId.'.pdf"');
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    private function crearOrdenParaFirma(string $destino): int
    {
        $this->actingAsEmail('docente@uleam.edu.ec');
        $requestId = $this->postJson('/api/solicitudes', [
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => $destino,
            'travel_reason' => 'Prueba de firma electrónica',
            'departure_date' => now()->addDays(3)->toDateString(),
            'departure_time' => '08:00',
            'return_date' => now()->addDays(4)->toDateString(),
            'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true,
        ])->assertCreated()->json('request.id');

        $this->actingAsEmail('secretaria@uleam.edu.ec');
        \Domain\Requests\Models\MobilizationRequest::whereKey($requestId)->update(['status' => 'autorizada_secretaria']);
        // La orden se firma después de asignar chofer y vehículo.
        $this->postJson('/api/hojas-ruta', [
            'request_id' => $requestId,
            'vehicle_id' => \Domain\Vehicles\Models\Vehicle::query()->where('operational_status', 'disponible')->value('id'),
            'driver_id' => \Domain\Auth\Models\Driver::query()->value('id'),
        ])->assertSuccessful();

        return $this->postJson('/api/documentos/generar', [
            'type' => 'orden_movilizacion',
            'request_id' => $requestId,
        ])->assertCreated()->json('document.id');
    }

    public function test_vicerrector_no_puede_exportar_flota(): void
    {
        $this->actingAsEmail('vicerrector@uleam.edu.ec');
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
