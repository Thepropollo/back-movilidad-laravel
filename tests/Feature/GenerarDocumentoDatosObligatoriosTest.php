<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Documents\Models\GeneratedDocument;
use Domain\Solicitudes\Models\MobilizationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GenerarDocumentoDatosObligatoriosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        User::where('email', 'docente@uleam.edu.ec')->update(['job_title' => 'Docente']);
    }

    public function test_orden_movilizacion_sin_chofer_asignado_no_se_genera(): void
    {
        $request = MobilizationRequest::create([
            'requester_id' => User::where('email', 'docente@uleam.edu.ec')->value('id'),
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba datos obligatorios',
            'fund_declaration_accepted_at' => now(),
            'departure_date' => today()->addDay()->toDateString(),
            'departure_time' => '09:00',
            'return_date' => today()->addDay()->toDateString(),
            'return_time' => '12:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'occupant_count' => 1,
            'status' => 'autorizada_secretaria',
        ]);
        $secretaria = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();

        $this->actingAs($secretaria)
            ->postJson('/api/documentos/generar', ['type' => 'orden_movilizacion', 'request_id' => $request->id])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Faltan datos para generar este documento: '.'Hoja de ruta: chofer, Chofer: cédula, Chofer: tipo de licencia, Vehículo: placa, Vehículo: matrícula, Solicitud: número de comunicación, Firmante de la autorización.']);

        $this->assertSame(0, GeneratedDocument::where('request_id', $request->id)->count());
    }
}
