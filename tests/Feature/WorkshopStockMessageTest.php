<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\SupplyInventory;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WorkshopStockMessageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_stock_insuficiente_llega_en_el_campo_message(): void
    {
        $mechanic = User::where('email', 'mecanico@uleam.edu.ec')->firstOrFail();
        $secretary = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
        $vehicle = Vehicle::query()
            ->whereNotIn('id', WorkshopWorkOrder::whereNull('exit_date')->pluck('vehicle_id'))
            ->firstOrFail();
        $order = WorkshopWorkOrder::create([
            'vehicle_id' => $vehicle->id,
            'responsible_mechanic_id' => $mechanic->id,
            'supervisor_id' => $secretary->id,
            'maintenance_type' => 'correctivo',
            'work_details' => 'Cambiar filtro.',
            'entry_date' => now(),
        ]);
        $supply = SupplyInventory::create([
            'supply_name' => 'Filtro de prueba', 'current_stock' => 1, 'measurement_unit' => 'u',
        ]);

        Sanctum::actingAs($mechanic);
        $this->patchJson("/api/ordenes-taller/{$order->id}/cerrar", [
            'trabajo_realizado' => 'Se cambió el filtro de prueba correctamente.',
            'insumos_utilizados' => [['id' => $supply->id, 'quantity' => 5]],
        ])->assertUnprocessable()
            ->assertJsonPath('message', "Stock insuficiente para el insumo 'Filtro de prueba'. Stock actual: 1, Requerido: 5.");
    }
}
