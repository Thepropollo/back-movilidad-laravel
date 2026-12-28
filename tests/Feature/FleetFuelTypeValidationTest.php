<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FleetFuelTypeValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
    }

    public function test_fuel_type_solo_acepta_valores_del_catalogo(): void
    {
        $payload = [
            'plate' => 'PRU-9876', 'brand' => 'Toyota', 'model' => 'Hilux', 'year' => 2020,
            'current_mileage' => 0, 'next_oil_change_mileage' => 5000, 'seats' => 5,
            'registration_number' => 'MAT-2',
        ];

        $this->postJson('/api/vehicles', $payload + ['fuel_type' => 'gasolina'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('fuel_type')
            ->assertJsonPath('message', 'Tipo de combustible no válido. Valores permitidos: diesel, extra, super.');

        $this->postJson('/api/vehicles', $payload + ['fuel_type' => 'extra'])->assertStatus(201);
    }
}
