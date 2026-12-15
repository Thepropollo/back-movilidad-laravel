<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Requests\Models\FuelOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverFuelOrdersAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_secretaria_sees_all_fuel_orders(): void
    {
        $secretaria = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
        $total = FuelOrder::count();
        $this->assertGreaterThan(0, $total);

        Sanctum::actingAs($secretaria);

        $this->getJson('/api/mis-ordenes-combustible')
            ->assertOk()
            ->assertJsonCount($total);
    }

    public function test_user_without_conductor_or_fuel_permissions_gets_empty_list(): void
    {
        $docente = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();

        Sanctum::actingAs($docente);

        $this->getJson('/api/mis-ordenes-combustible')
            ->assertOk()
            ->assertExactJson([]);
    }
}
