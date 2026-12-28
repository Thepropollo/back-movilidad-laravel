<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Compensations\Actions\CalculateDriverCompensationAction;
use Domain\Compensations\Exceptions\MissingRateException;
use Domain\Compensations\Models\RateConfiguration;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CalculateDriverCompensationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_viaje_de_un_dia_con_horas_cobra_alimentacion_y_horas_extra(): void
    {
        // Martes 29/12: 08:00 a 19:00. Sin noche (alojamiento 0), 1 día de alimentación, 2 h al 50 %.
        $result = $this->calculate('2026-12-29', '08:00', '2026-12-29', '19:00');

        $this->assertSame(0, $result['nights_outside']);
        $this->assertSame(0.0, $result['lodging_amount']);
        $this->assertSame(35.0, $result['food_amount']);
        $this->assertSame(2.0, $result['overtime_50_hours']);
        $this->assertSame(10.0, $result['overtime_50_amount']);
        $this->assertSame(45.0, $result['total_payout']);
        $this->assertSame('2026-12-29 08:00:00', $result['departure_real']);
        $this->assertSame('2026-12-29 19:00:00', $result['arrival_real']);
    }

    public function test_viaje_de_varios_dias_usa_horas_reales_de_la_solicitud(): void
    {
        // Lunes 28/12 08:00 a miércoles 30/12 18:00: 2 noches, 3 días de alimentación.
        // 50 %: 28 (17-24) = 7, 29 (6-8 y 17-24) = 9, 30 (6-8 y 17-18) = 3 → 19 h.
        // 100 %: madrugadas 29 y 30 (0-6) = 12 h.
        $result = $this->calculate('2026-12-28', '08:00', '2026-12-30', '18:00');

        $this->assertSame(2, $result['nights_outside']);
        $this->assertSame(90.0, $result['lodging_amount']);
        $this->assertSame(105.0, $result['food_amount']);
        $this->assertSame(19.0, $result['overtime_50_hours']);
        $this->assertSame(95.0, $result['overtime_50_amount']);
        $this->assertSame(12.0, $result['overtime_100_hours']);
        $this->assertSame(90.0, $result['overtime_100_amount']);
        $this->assertSame(380.0, $result['total_payout']);
    }

    public function test_madrugada_se_paga_al_100_y_el_resto_antes_de_jornada_al_50(): void
    {
        // Lunes 28/12 05:00 a 09:00: 05-06 al 100 %, 06-08 al 50 %, 08-09 dentro de jornada.
        $result = $this->calculate('2026-12-28', '05:00', '2026-12-28', '09:00');

        $this->assertSame(1.0, $result['overtime_100_hours']);
        $this->assertSame(2.0, $result['overtime_50_hours']);
    }

    public function test_feriado_se_paga_al_100_las_24_horas(): void
    {
        config(['compensations.feriados' => ['2026-12-29']]);

        $result = $this->calculate('2026-12-29', '08:00', '2026-12-29', '19:00');

        $this->assertSame(0.0, $result['overtime_50_hours']);
        $this->assertSame(11.0, $result['overtime_100_hours']);
    }

    public function test_falta_una_tarifa_requerida_lanza_error_sin_usar_defaults(): void
    {
        RateConfiguration::where('rate_key', 'extra_50')->delete();

        $this->expectException(MissingRateException::class);
        $this->calculate('2026-12-29', '08:00', '2026-12-29', '19:00');
    }

    private function calculate(string $departureDate, string $departureTime, string $returnDate, string $returnTime): array
    {
        $requester = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        $request = MobilizationRequest::create([
            'requester_id' => $requester->id,
            'mobilization_type' => 'interna',
            'origin' => 'Campus',
            'destination' => 'Destino de prueba',
            'travel_reason' => 'Prueba de cálculo',
            'departure_date' => $departureDate,
            'departure_time' => $departureTime,
            'return_date' => $returnDate,
            'return_time' => $returnTime,
            'estimated_days' => 1,
            'projected_cost' => 0,
            'status' => 'autorizada_secretaria',
        ]);

        // Las actas se registran después del viaje: su created_at no debe usarse como hora real.
        $sheet = RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => Vehicle::query()->value('id'),
            'driver_id' => Driver::query()->value('id'),
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'trip_status' => 'pendiente_feedback',
            'driver_response' => 'aceptado',
        ]);

        return app(CalculateDriverCompensationAction::class)->execute($sheet->id);
    }
}
