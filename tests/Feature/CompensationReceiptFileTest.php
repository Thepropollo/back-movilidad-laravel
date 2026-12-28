<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompensationReceiptFileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Storage::fake('local');
    }

    public function test_comprobante_subido_se_liquida_y_se_descarga_por_el_endpoint(): void
    {
        $sheet = $this->hoja('pendiente_feedback');
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());

        $upload = $this->postJson('/api/compensaciones/comprobantes', [
            'comprobante' => UploadedFile::fake()->create('pago.pdf', 20, 'application/pdf'),
        ])->assertCreated()->json('path');

        $this->assertStringStartsWith('comprobantes-compensacion/', $upload);
        Storage::disk('local')->assertExists($upload);

        $this->postJson("/api/compensaciones/{$sheet->id}/liquidar", [
            'comprobante_pago_url' => $upload,
        ])->assertOk();

        $this->assertDatabaseHas('driver_compensations', [
            'route_sheet_id' => $sheet->id,
            'payment_receipt_url' => $upload,
        ]);

        $this->get("/api/compensaciones/{$sheet->id}/comprobante")->assertOk();
    }

    public function test_liquidar_rechaza_comprobante_subido_que_no_existe(): void
    {
        $sheet = $this->hoja('pendiente_feedback');
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());

        $this->postJson("/api/compensaciones/{$sheet->id}/liquidar", [
            'comprobante_pago_url' => 'comprobantes-compensacion/no-existe.pdf',
        ])->assertUnprocessable();
    }

    public function test_descarga_sin_comprobante_responde_404(): void
    {
        $sheet = $this->hoja('pendiente_feedback');
        DriverCompensation::create([
            'route_sheet_id' => $sheet->id,
            'applied_rate_id' => \Domain\Compensations\Models\RateConfiguration::query()->value('id') ?? 1,
            'allowances_amount' => 0,
            'overtime_50_amount' => 0,
            'overtime_100_amount' => 0,
            'total_payout' => 0,
            'payment_receipt_url' => 'TRX-1',
            'payment_status' => 'pendiente_comprobante',
        ]);
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());

        $this->get("/api/compensaciones/{$sheet->id}/comprobante")->assertNotFound();
    }

    private function hoja(string $tripStatus): RouteSheet
    {
        $vehicle = Vehicle::query()->firstOrFail();
        $driver = Driver::query()->orderBy('id')->firstOrFail();

        $request = MobilizationRequest::create([
            'requester_id' => User::where('email', 'docente@uleam.edu.ec')->value('id'),
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba de comprobante',
            'departure_date' => today()->toDateString(),
            'departure_time' => '09:00',
            'return_date' => today()->toDateString(),
            'return_time' => '12:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'occupant_count' => 1,
            'status' => 'aprobada',
        ]);

        return RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'initial_mileage' => 10000,
            'trip_status' => $tripStatus,
            'driver_response' => 'aceptado',
        ]);
    }
}
