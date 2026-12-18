<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CommunicationNumberTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Sanctum::actingAs(User::where('email', 'docente@uleam.edu.ec')->firstOrFail());
    }

    public function test_numero_manual_duplicado_se_rechaza_con_422(): void
    {
        $this->postJson('/api/solicitudes', $this->tripPayload() + ['communication_number' => 'DUP-1'])->assertCreated();

        $this->postJson('/api/solicitudes', $this->tripPayload() + ['communication_number' => 'DUP-1'])
            ->assertStatus(422)->assertJsonValidationErrors('communication_number');
    }

    public function test_indice_unico_rechaza_numero_repetido_en_bd(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);
        MobilizationRequest::query()->update(['communication_number' => null]);
        $a = MobilizationRequest::query()->orderBy('id')->firstOrFail();
        $b = MobilizationRequest::query()->orderBy('id')->skip(1)->firstOrFail();
        $a->update(['communication_number' => 'X-UNICO']);
        $b->update(['communication_number' => 'X-UNICO']);
    }

    public function test_solicitud_sin_numero_recibe_com_secuencial_por_anio(): void
    {
        $year = now()->year;
        MobilizationRequest::query()->update(['communication_number' => null]);

        $first = $this->postJson('/api/solicitudes', $this->tripPayload())->assertCreated()->json('request.communication_number');
        $second = $this->postJson('/api/solicitudes', $this->tripPayload('09:00'))->assertCreated()->json('request.communication_number');

        $this->assertSame("COM-{$year}-0001", $first);
        $this->assertSame("COM-{$year}-0002", $second);
    }

    public function test_comando_asigna_numeros_solo_a_solicitudes_sin_numero(): void
    {
        $year = now()->year;
        $manual = $this->postJson('/api/solicitudes', $this->tripPayload())->assertCreated()->json('request.id');
        $blankA = $this->postJson('/api/solicitudes', $this->tripPayload('09:00'))->assertCreated()->json('request.id');
        $blankB = $this->postJson('/api/solicitudes', $this->tripPayload('10:00'))->assertCreated()->json('request.id');
        MobilizationRequest::whereKey($manual)->update(['communication_number' => 'MANUAL-1']);
        MobilizationRequest::whereIn('id', [$blankA, $blankB])->update(['communication_number' => null]);

        // El seeder también deja solicitudes sin número: se numeran todas en orden de id.
        $this->artisan('solicitudes:asignar-comunicacion')->assertSuccessful();

        $a = MobilizationRequest::find($blankA)->communication_number;
        $b = MobilizationRequest::find($blankB)->communication_number;
        $this->assertSame('MANUAL-1', MobilizationRequest::find($manual)->communication_number);
        $this->assertMatchesRegularExpression("/^COM-{$year}-\\d{4}$/", $a);
        $this->assertSame(
            sprintf('COM-%d-%04d', $year, (int) substr($a, -4) + 1),
            $b
        );
        $this->assertSame(0, MobilizationRequest::whereNull('communication_number')->count());
    }

    private function tripPayload(string $time = '08:00'): array
    {
        return [
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba de numeración',
            'departure_date' => now()->addDays(10)->toDateString(),
            'departure_time' => $time, // distinct times: identical trips are rejected as duplicates
            'return_date' => now()->addDays(11)->toDateString(),
            'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true,
        ];
    }
}
