<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WorkshopMechanicFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_mechanic_sees_only_own_orders_gets_alert_and_must_describe_work_to_close(): void
    {
        $mechanic = User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail();
        $other = User::where('email', 'mecanico2@uleam.edu.ec')->firstOrFail();
        $secretary = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();

        $free = Vehicle::query()
            ->whereNotIn('id', WorkshopWorkOrder::whereNull('exit_date')->pluck('vehicle_id'))
            ->take(2)
            ->get();
        $this->assertCount(2, $free);

        $mine = $this->openOrder($free[0], $mechanic, $secretary, 'Cambiar pastillas de freno delanteras.');
        $theirs = $this->openOrder($free[1], $other, $secretary, 'Revisar el sistema eléctrico.');

        // 1. El mecánico solo ve sus órdenes; Secretaría ve todas.
        Sanctum::actingAs($mechanic);
        $ids = collect($this->getJson('/api/novedades')->assertOk()->json('work_orders'))->pluck('id');
        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($theirs->id));

        Sanctum::actingAs($secretary);
        $ids = collect($this->getJson('/api/novedades')->assertOk()->json('work_orders'))->pluck('id');
        $this->assertTrue($ids->contains($mine->id) && $ids->contains($theirs->id));

        // 2. Le llega una alerta por su orden, no por la del otro mecánico.
        Sanctum::actingAs($mechanic);
        $alerts = collect($this->getJson('/api/alertas')->assertOk()->json('alerts'))
            ->where('type', 'orden_taller');
        $orders = $alerts->pluck('detail.orden');
        $this->assertTrue($orders->contains('#'.$mine->id));
        $this->assertFalse($orders->contains('#'.$theirs->id));

        // 3-4. Sin describir el trabajo no se puede cerrar.
        $this->patchJson("/api/ordenes-taller/{$mine->id}/cerrar", ['insumos_utilizados' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('trabajo_realizado');

        $this->patchJson("/api/ordenes-taller/{$mine->id}/cerrar", [
            'trabajo_realizado' => 'Se cambiaron las pastillas delanteras y se probó el frenado.',
            'insumos_utilizados' => [],
        ])->assertOk();

        $this->assertSame(
            'Se cambiaron las pastillas delanteras y se probó el frenado.',
            $mine->fresh()->work_performed
        );
        $this->assertSame('disponible', $free[0]->fresh()->operational_status);

        // 6. Secretaría recibe el aviso de que la unidad está lista.
        Sanctum::actingAs($secretary);
        $ready = collect($this->getJson('/api/alertas')->assertOk()->json('alerts'))
            ->where('type', 'orden_taller_cerrada')
            ->firstWhere('detail.orden', '#'.$mine->id);
        $this->assertNotNull($ready);
        $this->assertSame('#'.$mine->id, $ready['detail']['orden']);
        $this->assertStringContainsString('pastillas delanteras', $ready['message']);
    }

    public function test_electrician_works_like_a_mechanic(): void
    {
        $electrician = User::where('email', 'electricista@uleam.edu.ec')->firstOrFail();
        $mechanic = User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail();
        $secretary = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();

        $this->assertTrue($electrician->hasPermission('talleres.gestionar'));

        // Secretaría puede asignarle órdenes.
        Sanctum::actingAs($secretary);
        $this->assertTrue(collect($this->getJson('/api/mecanicos')->assertOk()->json())->pluck('id')->contains($electrician->id));

        $free = Vehicle::query()
            ->whereNotIn('id', WorkshopWorkOrder::whereNull('exit_date')->pluck('vehicle_id'))
            ->take(2)
            ->get();
        $mine = $this->openOrder($free[0], $electrician, $secretary, 'Revisar alternador.');
        $theirs = $this->openOrder($free[1], $mechanic, $secretary, 'Cambiar aceite.');

        // Ve solo sus órdenes y el panel de taller.
        Sanctum::actingAs($electrician);
        $ids = collect($this->getJson('/api/novedades')->assertOk()->json('work_orders'))->pluck('id');
        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($theirs->id));
        $this->assertSame('Taller y patio', $this->getJson('/api/dashboard/metrics')->assertOk()->json('title'));
    }

    private function openOrder(Vehicle $vehicle, User $mechanic, User $supervisor, string $details): WorkshopWorkOrder
    {
        $vehicle->update(['operational_status' => 'en_taller']);

        return WorkshopWorkOrder::create([
            'vehicle_id' => $vehicle->id,
            'responsible_mechanic_id' => $mechanic->id,
            'supervisor_id' => $supervisor->id,
            'maintenance_type' => 'correctivo',
            'work_details' => $details,
            'entry_date' => now(),
        ]);
    }
}
