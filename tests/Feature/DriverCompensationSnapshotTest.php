<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Compensations\Models\RateConfiguration;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverCompensationSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_editar_tarifas_no_altera_la_liquidacion_cerrada(): void
    {
        $sheet = $this->liquidar();
        $before = DriverCompensation::where('route_sheet_id', $sheet->id)->firstOrFail()->only($this->fields());

        RateConfiguration::where('rate_key', 'alojamiento_diario')->update(['rate_value' => 999.00]);
        RateConfiguration::where('rate_key', 'alimentacion_diaria')->update(['rate_value' => 999.00]);
        RateConfiguration::where('rate_key', 'extra_50')->update(['rate_value' => 999.00]);
        RateConfiguration::where('rate_key', 'extra_100')->update(['rate_value' => 999.00]);

        $after = DriverCompensation::where('route_sheet_id', $sheet->id)->firstOrFail()->only($this->fields());
        $this->assertSame($before, $after);
        $this->assertSame(['lodging_rate_applied' => '45.00', 'food_rate_applied' => '35.00', 'overtime_50_rate_applied' => '5.00', 'overtime_100_rate_applied' => '7.50'], array_intersect_key($after, array_flip(['lodging_rate_applied', 'food_rate_applied', 'overtime_50_rate_applied', 'overtime_100_rate_applied'])));
    }

    private function fields(): array
    {
        return ['applied_rate_id', 'allowances_amount', 'overtime_50_amount', 'overtime_100_amount', 'total_payout',
            'lodging_rate_applied', 'food_rate_applied', 'overtime_50_rate_applied', 'overtime_100_rate_applied'];
    }

    private function liquidar(): RouteSheet
    {
        Storage::fake('local');
        $sheet = RouteSheet::where('trip_status', 'pendiente_feedback')->firstOrFail();
        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $upload = $this->postJson('/api/compensaciones/comprobantes', [
            'comprobante' => UploadedFile::fake()->create('pago.pdf', 20, 'application/pdf'),
        ])->assertCreated()->json('path');
        $this->postJson("/api/compensaciones/{$sheet->id}/liquidar", ['comprobante_pago_url' => $upload])->assertOk();

        return $sheet;
    }
}
