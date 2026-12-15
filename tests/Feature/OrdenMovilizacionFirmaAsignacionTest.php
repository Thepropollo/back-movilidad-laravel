<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Requests\Actions\SignInstitutionalDocumentAction;
use Domain\Requests\Models\DocumentSignature;
use Domain\Requests\Models\GeneratedDocument;
use Domain\Requests\Models\MobilizationRequest;
use Domain\Requests\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    }

    public function test_asignar_sin_firmas_completas_falla_con_422_en_request_id(): void
    {
        $request = $this->solicitudAprobada();
        $this->firmarOrdenMovilizacion($request->id)->signatures()->delete();
        $payload = $this->payloadAsignacion($request);

        $this->actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail())
            ->postJson('/api/hojas-ruta', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['request_id'])
            ->assertJsonPath('errors.request_id.0', 'Debe firmarse la orden de movilización antes de asignar. Faltan: Autoridad');

        $this->assertDatabaseMissing('route_sheets', ['request_id' => $request->id]);
    }

    public function test_asignar_con_firma_de_autoridad_pasa_la_validacion_de_firmas(): void
    {
        $request = $this->solicitudAprobada();
        $this->firmarOrdenMovilizacion($request->id);
        $payload = $this->payloadAsignacion($request);

        $response = $this->actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail())
            ->postJson('/api/hojas-ruta', $payload);

        $this->assertStringNotContainsString(
            'Debe firmarse la orden de movilización',
            (string) $response->getContent()
        );
        $response->assertJsonMissingValidationErrors(['request_id']);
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

    private function payloadAsignacion(MobilizationRequest $request): array
    {
        return [
            'request_id' => $request->id,
            'vehicle_id' => Vehicle::query()->value('id'),
            'driver_id' => Driver::query()->value('id'),
        ];
    }
}
