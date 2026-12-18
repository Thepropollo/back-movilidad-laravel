<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Actions\CloseWorkOrderAction;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Domain\Workshop\Models\SupplyInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SupplyInventoryEntryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_una_tanda_suma_stock_crea_nuevos_y_deja_el_detalle(): void
    {
        Sanctum::actingAs(User::whereHas('roles', fn ($q) => $q->where('name', 'mecanico'))->firstOrFail());
        $existente = SupplyInventory::firstOrFail();
        $antes = $existente->current_stock;
        $nuevo = ['supply_name' => 'Grasa de chasis', 'measurement_unit' => 'Libra', 'quantity' => 4];

        $this->postJson('/api/insumos/ingresos', [
            'reference' => 'Factura 001',
            'items' => [['supply_id' => $existente->id, 'quantity' => 6], $nuevo],
        ])->assertCreated();

        $this->assertSame($antes + 6, $existente->refresh()->current_stock);
        $creado = SupplyInventory::where('supply_name', 'Grasa de chasis')->firstOrFail();
        $this->assertSame(4, $creado->current_stock);
        $this->getJson("/api/insumos/{$creado->id}/movimientos")->assertOk()
            ->assertJsonPath('data.0.type', 'ingreso')
            ->assertJsonPath('data.0.quantity', 4);
        $this->assertNotNull($this->getJson('/api/insumos?q=Grasa')->json('data.0.last_entry_at'));
    }

    public function test_si_una_linea_falla_no_se_guarda_nada_de_la_tanda(): void
    {
        Sanctum::actingAs(User::whereHas('roles', fn ($q) => $q->where('name', 'mecanico'))->firstOrFail());
        $existente = SupplyInventory::firstOrFail();
        $antes = $existente->current_stock;

        $this->postJson('/api/insumos/ingresos', ['items' => [
            ['supply_id' => $existente->id, 'quantity' => 6],
            ['supply_name' => mb_strtoupper($existente->supply_name), 'measurement_unit' => 'Unidad', 'quantity' => 1],
        ]])->assertStatus(422);

        $this->assertSame($antes, $existente->refresh()->current_stock);
    }

    public function test_la_salida_dice_quien_saco_el_material(): void
    {
        $mecanico = User::whereHas('roles', fn ($q) => $q->where('name', 'mecanico'))->firstOrFail();
        Sanctum::actingAs($mecanico);
        $supply = SupplyInventory::where('current_stock', '>', 0)->firstOrFail();
        $order = WorkshopWorkOrder::create([
            'vehicle_id' => Vehicle::firstOrFail()->id,
            'responsible_mechanic_id' => $mecanico->id,
            'supervisor_id' => $mecanico->id,
            'maintenance_type' => 'correctivo',
            'work_details' => 'Cambio de pastillas',
            'entry_date' => now(),
        ]);

        app(CloseWorkOrderAction::class)->execute($order->id, [['id' => $supply->id, 'quantity' => 1]], 'Pastillas cambiadas', $mecanico->id);

        $this->getJson("/api/insumos/{$supply->id}/movimientos")->assertOk()->assertJsonFragment([
            'type' => 'salida',
            'person' => trim("{$mecanico->first_name} {$mecanico->last_name}"),
            'detail' => "Orden #{$order->id} · {$order->vehicle->plate}",
        ]);

        $url = "/api/insumos/{$supply->id}/movimientos";
        $this->getJson("{$url}?type=ingreso")->assertJsonPath('total', 0);
        $this->getJson("{$url}?type=salida&from=".now()->toDateString())->assertJsonPath('per_page', 10);
        $this->getJson("{$url}?to=2000-01-01")->assertJsonPath('total', 0);
        $this->getJson("{$url}?from=2026-02-01&to=2026-01-01")->assertStatus(422);
    }

    public function test_la_lista_va_paginada_y_filtrada(): void
    {
        Sanctum::actingAs(User::whereHas('roles', fn ($q) => $q->where('name', 'mecanico'))->firstOrFail());
        SupplyInventory::create(['supply_name' => 'Filtro de motor agotado', 'measurement_unit' => 'Unidad', 'current_stock' => 0]);

        $this->getJson('/api/insumos?per_page=2')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('summary.total', SupplyInventory::count());
        $this->getJson('/api/insumos?stock=agotado')->assertJsonPath('data.0.supply_name', 'Filtro de motor agotado');
        // "motor" gana sobre "filtro": cada material cae en una sola categoría.
        $this->getJson('/api/insumos?category=aceite&q=agotado')->assertJsonPath('total', 1);
        $this->getJson('/api/insumos?category=filtro&q=agotado')->assertJsonPath('total', 0);
    }

    public function test_un_conductor_no_puede_ingresar_materiales(): void
    {
        Sanctum::actingAs(User::whereHas('roles', fn ($q) => $q->where('name', 'conductor'))
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'mecanico'))->firstOrFail());

        $this->postJson('/api/insumos/ingresos', [])->assertForbidden();
    }
}
