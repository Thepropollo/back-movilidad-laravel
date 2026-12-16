<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Requests\Models\RateConfiguration;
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

    public function test_custom_rate_can_be_created_suspended_and_reactivated_but_system_rates_cannot(): void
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

        $system = RateConfiguration::where('rate_key', 'viatico_diario')->firstOrFail();
        $this->patchJson("/api/tarifas/{$system->id}/estado", ['is_active' => false])->assertUnprocessable();
        $this->assertTrue($system->fresh()->is_active);
    }
}
