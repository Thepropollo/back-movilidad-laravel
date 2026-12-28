<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OilChangeDueListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_lists_overdue_vehicle_without_issue_skips_up_to_date_and_en_viaje(): void
    {
        $vehicles = Vehicle::query()->orderBy('id')->take(3)->get();
        $this->assertCount(3, $vehicles);
        [$overdue, $upToDate, $onTrip] = $vehicles;

        $overdue->update(['current_mileage' => 10000, 'next_oil_change_mileage' => 9000, 'operational_status' => 'disponible']);
        $upToDate->update(['current_mileage' => 1000, 'next_oil_change_mileage' => 9000, 'operational_status' => 'disponible']);
        $onTrip->update([
            'current_mileage' => 10000,
            'next_oil_change_mileage' => 9000,
            'operational_status' => 'en_viaje',
        ]);

        Sanctum::actingAs(User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail());
        $ids = collect($this->getJson('/api/cambios-aceite-vencidos')->assertOk()->json())->pluck('id');

        $this->assertTrue($ids->contains($overdue->id));
        $this->assertFalse($ids->contains($upToDate->id));
        $this->assertFalse($ids->contains($onTrip->id));
    }

    public function test_overdue_vehicle_with_open_work_order_is_not_listed(): void
    {
        $vehicle = Vehicle::query()->orderBy('id')->firstOrFail();
        $vehicle->update(['current_mileage' => 10000, 'next_oil_change_mileage' => 9000, 'operational_status' => 'en_taller']);
        \Domain\Workshop\Models\WorkshopWorkOrder::create([
            'vehicle_id' => $vehicle->id,
            'responsible_mechanic_id' => User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail()->id,
            'supervisor_id' => User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail()->id,
            'maintenance_type' => 'cambio_aceite',
            'work_details' => 'Cambio de aceite preventivo',
            'entry_date' => now(),
            'exit_date' => null,
        ]);

        Sanctum::actingAs(User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail());
        $ids = collect($this->getJson('/api/cambios-aceite-vencidos')->assertOk()->json())->pluck('id');

        $this->assertFalse($ids->contains($vehicle->id));
    }

    public function test_secretary_can_read_the_list(): void
    {
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->getJson('/api/cambios-aceite-vencidos')->assertOk();
    }
}
