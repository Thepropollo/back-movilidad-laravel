<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FundDeclarationStoredTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba de constancia de fondos',
            'departure_date' => now()->addDays(3)->toDateString(),
            'departure_time' => '08:00',
            'return_date' => now()->addDays(4)->toDateString(),
            'return_time' => '18:00',
        ], $extra);
    }

    public function test_sin_confirmar_no_crea_solicitud_ni_constancia(): void
    {
        $docente = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        Sanctum::actingAs($docente);

        $this->postJson('/api/solicitudes', $this->payload())
            ->assertOk()
            ->assertJsonPath('requires_confirmation', true);

        $this->assertSame(0, MobilizationRequest::where('travel_reason', 'Prueba de constancia de fondos')->count());
    }

    public function test_confirmar_guarda_quien_cuando_y_monto(): void
    {
        $docente = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        Sanctum::actingAs($docente);

        $response = $this->postJson('/api/solicitudes', $this->payload(['declaracion_fondos_aceptada' => true]))
            ->assertCreated();

        $request = MobilizationRequest::findOrFail($response->json('request.id'));

        $this->assertNotNull($request->fund_declaration_accepted_at);
        $this->assertSame($docente->id, $request->fund_declaration_user_id);
        $this->assertSame((float) $request->projected_cost, (float) $request->fund_declaration_amount);
    }
}
