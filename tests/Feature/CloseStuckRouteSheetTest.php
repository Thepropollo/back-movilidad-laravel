<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CloseStuckRouteSheetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_secretaria_closes_pending_feedback_sheet_and_releases_resources(): void
    {
        [$sheet, $vehicle, $driver] = $this->hoja('pendiente_feedback');

        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->postJson("/api/hojas-ruta/{$sheet->id}/cerrar-administrativo", [
            'motivo' => 'Nadie evaluó el viaje tras la llegada registrada.',
        ])->assertOk();

        $this->assertSame('finalizado', $sheet->fresh()->trip_status);
        $this->assertSame('disponible', $vehicle->fresh()->operational_status);
        $this->assertTrue((bool) $driver->fresh()->is_available);
        $this->assertDatabaseHas('system_logs', [
            'action' => 'HOJA_CERRADA_ADMINISTRATIVAMENTE',
            'record_id' => $sheet->id,
            'user_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
        ]);
    }

    public function test_rejects_sheet_not_pending_feedback(): void
    {
        [$sheet, $vehicle] = $this->hoja('en_ruta');

        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->postJson("/api/hojas-ruta/{$sheet->id}/cerrar-administrativo", [
            'motivo' => 'Motivo suficientemente largo para pasar.',
        ])->assertUnprocessable();

        $this->assertSame('en_ruta', $sheet->fresh()->trip_status);
    }

    public function test_rejects_short_motivo(): void
    {
        [$sheet] = $this->hoja('pendiente_feedback');

        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->postJson("/api/hojas-ruta/{$sheet->id}/cerrar-administrativo", [
            'motivo' => 'corto',
        ])->assertUnprocessable()->assertJsonValidationErrors('motivo');

        $this->assertSame('pendiente_feedback', $sheet->fresh()->trip_status);
    }

    /** @return array{0: RouteSheet, 1: Vehicle, 2: Driver} */
    private function hoja(string $tripStatus): array
    {
        $vehicle = Vehicle::create([
            'plate' => 'CSR-'.strtoupper(substr(uniqid(), -5)),
            'brand' => 'Toyota',
            'model' => 'Hiace',
            'year' => 2023,
            'color' => 'Blanco',
            'fuel_type' => 'diesel',
            'seats' => 12,
            'current_mileage' => 10000,
            'next_oil_change_mileage' => 20000,
            'operational_status' => 'en_viaje',
            'registration_number' => 'CSR-'.uniqid(),
        ]);
        $driver = Driver::query()->where('is_available', true)->orderBy('id')->firstOrFail();
        $driver->update(['is_available' => false]);

        $request = MobilizationRequest::create([
            'requester_id' => User::where('email', 'docente@uleam.edu.ec')->value('id'),
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba de cierre administrativo',
            'departure_date' => today()->toDateString(),
            'departure_time' => '09:00',
            'return_date' => today()->toDateString(),
            'return_time' => '12:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'occupant_count' => 1,
            'status' => 'aprobada',
        ]);

        $sheet = RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'initial_mileage' => 10000,
            'trip_status' => $tripStatus,
            'driver_response' => 'aceptado',
        ]);

        return [$sheet, $vehicle, $driver];
    }
}
