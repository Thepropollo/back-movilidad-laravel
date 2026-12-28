<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Models\PassengerManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_reinvitar_a_quien_rechazo_lo_devuelve_a_invitado(): void
    {
        $docente = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        $estudiante = User::where('email', 'e1314433382@live.uleam.edu.ec')->firstOrFail();
        $solicitud = MobilizationRequest::where('status', 'pendiente_secretaria')->firstOrFail();

        Sanctum::actingAs($docente);
        $this->postJson("/api/solicitudes/{$solicitud->id}/participantes", ['user_id' => $estudiante->id])->assertCreated();

        Sanctum::actingAs($estudiante);
        $fila = PassengerManifest::where('request_id', $solicitud->id)->where('user_id', $estudiante->id)->firstOrFail();
        $this->patchJson("/api/participantes/{$fila->id}/responder", ['action' => 'reject', 'reason' => 'No puedo asistir'])->assertOk();
        $this->assertSame('rechazado', $fila->fresh()->invitation_status);

        Sanctum::actingAs($docente);
        $this->postJson("/api/solicitudes/{$solicitud->id}/participantes", ['user_id' => $estudiante->id])->assertCreated();

        $this->assertSame('invitado', $fila->fresh()->invitation_status);
        $this->assertNull($fila->fresh()->reject_reason);
    }

    public function test_endpoint_liquidadas_responde_sin_error(): void
    {
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->getJson('/api/compensaciones/liquidadas')->assertOk();
    }

    public function test_disputa_guarda_motivo_aparte_y_conserva_el_comprobante(): void
    {
        Storage::fake('local');
        $sheet = RouteSheet::where('trip_status', 'pendiente_feedback')->firstOrFail();
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $upload = $this->postJson('/api/compensaciones/comprobantes', [
            'comprobante' => UploadedFile::fake()->create('pago.pdf', 20, 'application/pdf'),
        ])->assertCreated()->json('path');
        $this->postJson("/api/compensaciones/{$sheet->id}/liquidar", ['comprobante_pago_url' => $upload])->assertOk();

        $conductor = $sheet->driver->user;
        Sanctum::actingAs($conductor);
        $comp = DriverCompensation::where('route_sheet_id', $sheet->id)->firstOrFail();
        $this->patchJson("/api/compensaciones/{$comp->id}/confirmar", ['action' => 'dispute', 'observation' => 'Monto no coincide'])->assertOk();

        $comp->refresh();
        $this->assertSame('en_disputa', $comp->payment_status);
        $this->assertSame('Monto no coincide', $comp->payment_dispute_reason);
        $this->assertSame($upload, $comp->payment_receipt_url);
    }

    public function test_liquidar_congela_las_tarifas_usadas(): void
    {
        Storage::fake('local');
        $sheet = RouteSheet::where('trip_status', 'pendiente_feedback')->firstOrFail();
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $upload = $this->postJson('/api/compensaciones/comprobantes', [
            'comprobante' => UploadedFile::fake()->create('pago.pdf', 20, 'application/pdf'),
        ])->assertCreated()->json('path');
        $this->postJson("/api/compensaciones/{$sheet->id}/liquidar", ['comprobante_pago_url' => $upload])->assertOk();

        $comp = DriverCompensation::where('route_sheet_id', $sheet->id)->firstOrFail();
        $this->assertNotNull($comp->lodging_rate_applied);
        $this->assertNotNull($comp->food_rate_applied);
        $this->assertNotNull($comp->overtime_50_rate_applied);
        $this->assertNotNull($comp->overtime_100_rate_applied);
    }
}
