<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Compensations\Models\RateConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RateConfigurationStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_rates_can_be_created_suspended_and_reactivated(): void
    {
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());

        $id = $this->postJson('/api/tarifas', [
            'rate_key' => 'parqueadero_diario',
            'rate_label' => 'Parqueadero diario',
            'rate_group' => 'other',
            'rate_value' => 3,
        ])->assertCreated()->json('rate.id');

        $this->patchJson("/api/tarifas/{$id}/estado", ['is_active' => false])
            ->assertOk()->assertJsonPath('rate.is_active', false);
        $this->assertFalse(RateConfiguration::find($id)->is_active);

        $this->patchJson("/api/tarifas/{$id}/estado", ['is_active' => true])
            ->assertOk()->assertJsonPath('rate.is_active', true);

        // Una tarifa del sistema suspendida vale 0 en los cálculos.
        $food = RateConfiguration::where('rate_key', 'alimentacion_diaria')->firstOrFail();
        $this->assertSame((float) $food->rate_value, RateConfiguration::amount('alimentacion_diaria'));
        $this->patchJson("/api/tarifas/{$food->id}/estado", ['is_active' => false])->assertOk();
        $this->assertSame(0.0, RateConfiguration::amount('alimentacion_diaria'));
        $this->assertNull(RateConfiguration::amount('no_existe'));
    }
}
