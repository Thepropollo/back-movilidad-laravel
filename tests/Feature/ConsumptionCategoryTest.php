<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Vehicles\Models\ConsumptionCategory;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConsumptionCategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_category_sets_the_vehicle_consumption(): void
    {
        $this->seed();
        $admin = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
        $vehicle = Vehicle::where('fuel_type', 'diesel')->firstOrFail();
        $bus = ConsumptionCategory::where('name', 'Bus / buseta')->firstOrFail();

        $this->assertSame(35.0, $vehicle->kmPerGallon());

        $this->actingAs($admin)
            ->patchJson("/api/vehicles/{$vehicle->id}", ['consumption_category_id' => $bus->id])
            ->assertOk();
        $this->assertSame(12.0, $vehicle->fresh()->kmPerGallon());

        $this->actingAs($admin)->getJson('/api/vehicles')
            ->assertJsonFragment(['consumption_category' => 'Bus / buseta', 'gallons_per_100km' => 8.33]);

        $this->actingAs($admin)
            ->putJson("/api/categorias-consumo/{$bus->id}", ['name' => 'Bus / buseta', 'km_per_gallon' => 0])
            ->assertUnprocessable();

        $teacher = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        $this->actingAs($teacher)->getJson('/api/categorias-consumo')->assertForbidden();
    }
}
