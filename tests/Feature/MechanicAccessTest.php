<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MechanicAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_mechanic_gets_403_on_route_sheets_stops_maps_and_evaluations(): void
    {
        $mechanic = User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail();
        Sanctum::actingAs($mechanic);

        $this->getJson('/api/hojas-ruta/1/paradas')->assertForbidden();
        $this->postJson('/api/hojas-ruta/1/paradas', ['location' => 'Portoviejo'])->assertForbidden();
        $this->postJson('/api/hojas-ruta', [])->assertForbidden();
        $this->getJson('/api/mapas/viajes')->assertForbidden();
        $this->getJson('/api/mapas/viajes/1')->assertForbidden();
        $this->postJson('/api/evaluaciones', [])->assertForbidden();
        $this->getJson('/api/mis-evaluaciones-pendientes')->assertForbidden();
    }

    public function test_mechanic_sees_and_closes_only_assigned_work_orders(): void
    {
        $mechanic = User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail();
        $other = User::where('email', 'mecanico2@uleam.edu.ec')->firstOrFail();
        $secretary = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();

        [$mine, $theirs] = $this->openOrdersFor($mechanic, $other, $secretary);

        Sanctum::actingAs($mechanic);
        $ids = collect($this->getJson('/api/ordenes-taller')->assertOk()->json())->pluck('id');
        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($theirs->id));

        $this->patchJson("/api/ordenes-taller/{$theirs->id}/cerrar", $this->closePayload())
            ->assertForbidden();

        Sanctum::actingAs($secretary);
        $ids = collect($this->getJson('/api/ordenes-taller')->assertOk()->json())->pluck('id');
        $this->assertTrue($ids->contains($mine->id) && $ids->contains($theirs->id));
    }

    /** @return array{0: WorkshopWorkOrder, 1: WorkshopWorkOrder} */
    private function openOrdersFor(User $mechanic, User $other, User $supervisor): array
    {
        $vehicles = Vehicle::query()
            ->whereNotIn('id', WorkshopWorkOrder::whereNull('exit_date')->pluck('vehicle_id'))
            ->take(2)
            ->get();
        $this->assertCount(2, $vehicles);

        return [
            $this->openOrder($vehicles[0], $mechanic, $supervisor),
            $this->openOrder($vehicles[1], $other, $supervisor),
        ];
    }

    private function openOrder(Vehicle $vehicle, User $mechanic, User $supervisor): WorkshopWorkOrder
    {
        $vehicle->update(['operational_status' => 'en_taller']);

        return WorkshopWorkOrder::create([
            'vehicle_id' => $vehicle->id,
            'responsible_mechanic_id' => $mechanic->id,
            'supervisor_id' => $supervisor->id,
            'maintenance_type' => 'correctivo',
            'work_details' => 'Revisión general.',
            'entry_date' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function closePayload(): array
    {
        return [
            'trabajo_realizado' => 'Cambio de pastillas de freno realizado.',
            'insumos_utilizados' => [],
        ];
    }
}
