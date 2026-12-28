<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\IssueLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardMetricsCountsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
    }

    public function test_externas_en_gerencia_cuenta_solo_externas(): void
    {
        $before = $this->queueCount('vic');
        $requester = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();

        $this->makeRequest($requester, 'interna', 'pendiente_gerencia');
        $this->assertSame($before, $this->queueCount('vic'));

        $this->makeRequest($requester, 'externa', 'pendiente_gerencia');
        $this->assertSame($before + 1, $this->queueCount('vic'));
    }

    public function test_interna_pendiente_gerencia_no_cuenta_en_gerencia(): void
    {
        $before = $this->vicPendingCount();
        $requester = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();

        $this->makeRequest($requester, 'interna', 'pendiente_gerencia');
        $this->assertSame($before, $this->vicPendingCount());

        $this->makeRequest($requester, 'externa', 'pendiente_gerencia');
        $this->assertSame($before + 1, $this->vicPendingCount());
    }

    public function test_novedades_solventadas_no_cuentan_como_alertas_de_flota(): void
    {
        $vehicle = $this->freeVehicle();
        $before = $this->fleetCount();

        $this->makeIssue($vehicle, 'solventado');
        $this->assertSame($before, $this->fleetCount());

        $this->makeIssue($vehicle, 'en_revision');
        // El mismo vehículo no se cuenta dos veces.
        $this->assertSame($before + 1, $this->fleetCount());
    }

    public function test_conductor_rechazado_aparece_en_reasignar_y_pendiente_no(): void
    {
        $before = $this->queueCount('driver');
        $driverId = Driver::query()->value('id');
        $requestId = $this->makeRequest(User::where('email', 'docente@uleam.edu.ec')->firstOrFail(), 'interna', 'autorizada_secretaria')->id;

        RouteSheet::create([
            'request_id' => $requestId,
            'vehicle_id' => $this->freeVehicle()->id,
            'driver_id' => $driverId,
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'trip_status' => 'programado',
            'driver_response' => 'pendiente',
        ]);
        $this->assertSame($before, $this->queueCount('driver'));

        RouteSheet::where('request_id', $requestId)->update(['driver_response' => 'rechazado']);
        $this->assertSame($before + 1, $this->queueCount('driver'));
    }

    public function test_por_asignar_usa_el_mismo_criterio_que_la_pantalla_de_asignar(): void
    {
        $before = $this->kpiValue('asignar');
        $requester = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();

        // Externa en autorizada_secretaria: la pantalla de asignar no la muestra.
        $this->makeRequest($requester, 'externa', 'autorizada_secretaria');
        $this->assertSame($before, $this->kpiValue('asignar'));

        // Interna autorizada y externa aprobada por Gerencia sí se muestran.
        $this->makeRequest($requester, 'interna', 'autorizada_secretaria');
        $this->makeRequest($requester, 'externa', 'aprobado_gerencia');
        $this->assertSame($before + 2, $this->kpiValue('asignar'));
    }

    private function kpiValue(string $key): int
    {
        $kpi = collect($this->getJson('/api/dashboard/metrics?focus=secretaria')->assertOk()->json('kpis'))
            ->firstWhere('key', $key);

        return (int) $kpi['value'];
    }

    private function queueCount(string $id): int
    {
        $item = collect($this->getJson('/api/dashboard/metrics?focus=secretaria')->assertOk()->json('queue'))
            ->firstWhere('id', $id);

        return (int) ($item['count'] ?? 0);
    }

    private function vicPendingCount(): int
    {
        Sanctum::actingAs(User::where('email', 'gerencia@uleam.edu.ec')->firstOrFail());
        $kpi = collect($this->getJson('/api/dashboard/metrics?focus=gerencia_administrativa')->assertOk()->json('kpis'))
            ->firstWhere('key', 'pendientes');

        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());

        return (int) $kpi['value'];
    }

    private function fleetCount(): int
    {
        $kpi = collect($this->getJson('/api/dashboard/metrics?focus=secretaria')->assertOk()->json('kpis'))
            ->firstWhere('key', 'flota');

        return (int) $kpi['value'];
    }

    private function freeVehicle(): Vehicle
    {
        // Vehículo sin aceite vencido ni orden abierta, para que el conteo parta de cero.
        return Vehicle::query()
            ->whereColumn('current_mileage', '<', 'next_oil_change_mileage')
            ->whereNotIn('id', \Domain\Workshop\Models\WorkshopWorkOrder::whereNull('exit_date')->pluck('vehicle_id'))
            ->firstOrFail();
    }

    private function makeRequest(User $requester, string $type, string $status): MobilizationRequest
    {
        return MobilizationRequest::create([
            'requester_id' => $requester->id,
            'mobilization_type' => $type,
            'origin' => 'Campus',
            'destination' => 'Destino de prueba',
            'travel_reason' => 'Prueba de conteo',
            'departure_date' => now()->addDays(10)->toDateString(),
            'departure_time' => '08:00',
            'return_date' => now()->addDays(11)->toDateString(),
            'return_time' => '18:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'status' => $status,
        ]);
    }

    private function makeIssue(Vehicle $vehicle, string $status): IssueLog
    {
        return IssueLog::create([
            'vehicle_id' => $vehicle->id,
            'reporting_driver_id' => User::where('email', 'conductor1@uleam.edu.ec')->value('id'),
            'breakdown_date' => now()->toDateString(),
            'description' => 'Novedad de prueba',
            'status' => $status,
        ]);
    }
}
