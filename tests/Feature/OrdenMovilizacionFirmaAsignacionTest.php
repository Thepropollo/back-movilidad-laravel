<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Auth\Models\DriverLicense;
use Domain\Documents\Actions\GenerateInstitutionalDocumentAction;
use Domain\Documents\Actions\SignInstitutionalDocumentAction;
use Domain\Documents\Models\DocumentSignature;
use Domain\Documents\Models\GeneratedDocument;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\FirmaOrdenMovilizacion;
use Tests\TestCase;

class OrdenMovilizacionFirmaAsignacionTest extends TestCase
{
    use FirmaOrdenMovilizacion, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        // El chofer de los fixtures debe tener licencia: la orden exige su tipo.
        DriverLicense::firstOrCreate(
            ['driver_id' => Driver::query()->value('id')],
            ['license_type' => 'E', 'current_points' => 30, 'expiration_date' => now()->addYears(5)->toDateString()]
        );
    }

    public function test_asignar_no_exige_orden_firmada(): void
    {
        $request = $this->solicitudAprobada();

        $this->actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail())
            ->postJson('/api/hojas-ruta', $this->payloadAsignacion($request))
            ->assertSuccessful();

        $this->assertDatabaseHas('route_sheets', ['request_id' => $request->id]);
    }

    public function test_firmar_orden_sin_chofer_y_vehiculo_asignados_falla(): void
    {
        $request = $this->solicitudAprobada();
        $this->asignar($request);
        $orden = $this->ordenGenerada($request);
        RouteSheet::where('request_id', $request->id)->delete();
        $secretaria = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();

        $this->expectException(ValidationException::class);
        app(SignInstitutionalDocumentAction::class)->execute($orden, $secretaria, 'autoridad');
    }

    public function test_firmar_orden_asignada_incluye_chofer_y_placa_en_el_documento(): void
    {
        $request = $this->solicitudAprobada();
        $sheet = $this->asignar($request);
        $orden = $this->ordenGenerada($request);
        $secretaria = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();

        $firma = app(SignInstitutionalDocumentAction::class)->execute($orden, $secretaria, 'autoridad');

        $this->assertSame('autoridad', $firma->slot);
        $xml = $this->contenidoDocx($orden->fresh());
        $this->assertStringContainsString($sheet->vehicle->plate, $xml);
        $this->assertStringContainsString($sheet->driver->user->last_name, $xml);
        $this->assertStringContainsString($sheet->vehicle->registration_number, $xml);
    }

    public function test_autoridad_puede_firmar_la_orden_despues_de_asignada(): void
    {
        $request = $this->solicitudAprobada();
        $orden = $this->firmarOrdenMovilizacion($request->id);
        $orden->signatures()->delete();
        RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => Vehicle::query()->value('id'),
            'driver_id' => Driver::query()->value('id'),
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'initial_mileage' => 0,
            'trip_status' => 'programado',
            'driver_response' => 'pendiente',
        ]);
        $secretaria = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
        $action = app(SignInstitutionalDocumentAction::class);

        $firma = $action->execute($orden, $secretaria, 'autoridad');
        $this->assertSame('autoridad', $firma->slot);

        // Si la orden ya tiene firma de autoridad, se rechaza por duplicado.
        $this->expectException(ValidationException::class);
        $action->execute($orden->fresh(), $secretaria, 'autoridad');
    }

    public function test_firmar_orden_sin_cargo_del_solicitante_falla_con_mensaje(): void
    {
        $request = $this->solicitudAprobada();
        $this->asignar($request);
        $orden = $this->ordenGenerada($request);
        $request->requester->update(['job_title' => null]);
        $secretaria = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();

        try {
            app(SignInstitutionalDocumentAction::class)->execute($orden, $secretaria, 'autoridad');
            $this->fail('Debió bloquear la firma sin cargo.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('no tiene cargo registrado', $e->errors()['document'][0]);
        }
        $this->assertSame(0, $orden->signatures()->count());
    }

    public function test_firmar_orden_sin_numero_de_comunicacion_lo_asigna(): void
    {
        $request = $this->solicitudAprobada();
        $this->assertNull($request->communication_number);
        $this->asignar($request);
        $orden = $this->ordenGenerada($request);
        $secretaria = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();

        app(SignInstitutionalDocumentAction::class)->execute($orden, $secretaria, 'autoridad');

        $numero = (string) $request->fresh()->communication_number;
        $this->assertMatchesRegularExpression('/^COM-\d{4}-\d{4}$/', $numero);
        $xml = $this->contenidoDocx($orden->fresh());
        $this->assertStringContainsString($numero, $xml);
        $this->assertStringNotContainsString('Pendiente de datos', $xml);
    }

    public function test_la_orden_sin_firma_muestra_a_quien_aprobo(): void
    {
        $gerencia = User::where('email', '!=', 'secretaria@uleam.edu.ec')->orderByDesc('id')->firstOrFail();
        $request = $this->solicitudAprobada();
        $request->update(['mobilization_type' => 'externa', 'management_approver_id' => $gerencia->id]);
        $this->asignar($request);

        $xml = $this->contenidoDocx($this->ordenGenerada($request));

        $this->assertStringContainsString($gerencia->last_name, $xml);
        $this->assertStringNotContainsString('MARCOS BRIONES, JEFE DE BODEGA', $xml);
    }

    private function solicitudAprobada(): MobilizationRequest
    {
        return MobilizationRequest::create([
            'requester_id' => User::where('email', 'docente@uleam.edu.ec')->value('id'),
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba firma orden',
            'departure_date' => today()->addDay()->toDateString(),
            'departure_time' => '09:00',
            'return_date' => today()->addDay()->toDateString(),
            'return_time' => '12:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'occupant_count' => 1,
            'status' => 'autorizada_secretaria',
        ]);
    }

    private function asignar(MobilizationRequest $request): RouteSheet
    {
        return RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => Vehicle::query()->value('id'),
            'driver_id' => Driver::query()->value('id'),
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'initial_mileage' => 0,
            'trip_status' => 'programado',
            'driver_response' => 'pendiente',
        ])->load(['vehicle', 'driver.user']);
    }

    private function ordenGenerada(MobilizationRequest $request): GeneratedDocument
    {
        $secretaria = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();

        return app(GenerateInstitutionalDocumentAction::class)->execute('orden_movilizacion', $secretaria, $request->id);
    }

    private function contenidoDocx(GeneratedDocument $orden): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'orden').'.docx';
        file_put_contents($tmp, Storage::disk()->get($orden->file_path));
        $zip = new \ZipArchive;
        $zip->open($tmp);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($tmp);

        return (string) $xml;
    }

    private function payloadAsignacion(MobilizationRequest $request): array
    {
        return [
            'request_id' => $request->id,
            'vehicle_id' => Vehicle::query()->where('operational_status', 'disponible')
                ->whereColumn('current_mileage', '<', 'next_oil_change_mileage')->orderBy('id')->value('id'),
            'driver_id' => Driver::query()->where('is_available', true)->whereHas('licenses')->value('id'),
        ];
    }
}
