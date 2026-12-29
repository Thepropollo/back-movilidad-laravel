<?php

namespace Domain\Compensations\Actions;

use Carbon\Carbon;
use Domain\Auth\Models\DailyAttendance;
use Domain\Compensations\Exceptions\MissingArrivalException;
use Domain\Compensations\Exceptions\MissingRateException;
use Domain\Compensations\Models\RateConfiguration;
use Domain\Compensations\Support\RateKey;
use Domain\Trips\Models\RouteSheet;
use Domain\Workshop\Models\DeliveryReceptionAct;

class CalculateDriverCompensationAction
{
    /**
     * Calcula de forma atómica y O(1) los viáticos y horas extras de un conductor en comisión.
     *
     * @throws MissingRateException si falta alguna tarifa requerida (no se usan valores por defecto).
     * @throws MissingArrivalException si la hoja no tiene llegada (ni fecha de solicitud ni acta); no se usa la hora actual.
     */
    public function execute(int $routeSheetId): array
    {
        $routeSheet = RouteSheet::with(['vehicle', 'driver'])->findOrFail($routeSheetId);
        $driver = $routeSheet->driver;

        // 1. Obtener marcas de tiempo de salida y llegada real desde las actas (última salida aprobada)
        $salidaAct = DeliveryReceptionAct::where('route_sheet_id', $routeSheetId)
            ->where('registration_type', 'salida')
            ->orderByDesc('id')
            ->first();

        $llegadaAct = DeliveryReceptionAct::where('route_sheet_id', $routeSheetId)
            ->where('registration_type', 'llegada')
            ->orderByDesc('id')
            ->first();

        // created_at de las actas es el momento del registro, no del viaje: la hora real sale de la solicitud.
        // shortcut: solicitudes sin hora (columna nullable) usan 00:00; las actas solo si no hay fecha.
        $request = $routeSheet->request;
        $departureTime = $this->eventTime($request?->departure_date, $request?->departure_time)
            ?? ($salidaAct ? Carbon::parse($salidaAct->created_at) : Carbon::parse($routeSheet->created_at));
        $arrivalTime = $this->eventTime($request?->return_date, $request?->return_time)
            ?? ($llegadaAct ? Carbon::parse($llegadaAct->created_at) : null);
        if ($arrivalTime === null) {
            throw new MissingArrivalException;
        }

        // 2. Tarifas vigentes. Suspendida = 0 (ese concepto no se paga); inexistente = error.
        $lodgingRate = $this->requiredRate(RateKey::ALOJAMIENTO);
        $foodRate = $this->requiredRate(RateKey::ALIMENTACION);
        $rate50 = $this->requiredRate(RateKey::EXTRA_50);
        $rate100 = $this->requiredRate(RateKey::EXTRA_100);
        // applied_rate_id (no nulo en el esquema) apunta a la tarifa principal de la fórmula; los montos quedan en los snapshots.
        $appliedRateId = RateConfiguration::where('rate_key', RateKey::ALOJAMIENTO)->value('id');

        // 3. Calcular noches afuera (Viáticos)
        // Alojamiento: por noche. Alimentación: por día de comisión (inclusive), como indica su tarifa.
        $nights = (int) $departureTime->copy()->startOfDay()->diffInDays($arrivalTime->copy()->startOfDay());
        $commissionDays = $nights + 1;
        $lodgingAmount = $nights * $lodgingRate;
        $foodAmount = $commissionDays * $foodRate;
        $allowancesAmount = $lodgingAmount + $foodAmount;

        // 4. Calcular horas extras (50% Suplementarias vs 100% Extraordinarias)
        [$overtime50Hours, $overtime100Hours] = $this->overtimeHours($driver->id, $departureTime, $arrivalTime);

        $overtime50Amount = $overtime50Hours * $rate50;
        $overtime100Amount = $overtime100Hours * $rate100;
        $totalPayout = $allowancesAmount + $overtime50Amount + $overtime100Amount;

        return [
            'route_sheet_id' => $routeSheetId,
            'applied_rate_id' => $appliedRateId,
            'nights_outside' => $nights,
            'commission_days' => $commissionDays,
            'allowances_amount' => round($allowancesAmount, 2),
            'lodging_rate' => round($lodgingRate, 2),
            'food_rate' => round($foodRate, 2),
            'lodging_amount' => round($lodgingAmount, 2),
            'food_amount' => round($foodAmount, 2),
            'overtime_50_hours' => $overtime50Hours,
            'overtime_50_rate' => $rate50,
            'overtime_50_amount' => round($overtime50Amount, 2),
            'overtime_100_hours' => $overtime100Hours,
            'overtime_100_rate' => $rate100,
            'overtime_100_amount' => round($overtime100Amount, 2),
            'total_payout' => round($totalPayout, 2),
            'departure_real' => $departureTime->toDateTimeString(),
            'arrival_real' => $arrivalTime->toDateTimeString(),
        ];
    }

    private function requiredRate(string $key): float
    {
        $amount = RateConfiguration::amount($key);
        if ($amount === null) {
            throw new MissingRateException($key);
        }

        return $amount;
    }

    /** @return array{0: float, 1: float} [horas 50 %, horas 100 %] de la comisión, día por día. */
    private function overtimeHours(int $driverId, Carbon $departure, Carbon $arrival): array
    {
        $hours50 = 0.0;
        $hours100 = 0.0;
        $lastDay = $arrival->copy()->startOfDay();

        for ($date = $departure->copy()->startOfDay(); $date->lte($lastDay); $date->addDay()) {
            // Primer y último día acotados por la salida y la llegada reales.
            $dayStart = $date->isSameDay($departure) ? $departure : $date->copy()->startOfDay();
            $dayEnd = $date->isSameDay($arrival) ? $arrival : $date->copy()->addDay()->startOfDay();

            [$day50, $day100] = $this->dayOvertime($driverId, $date, $dayStart, $dayEnd);
            $hours50 += $day50;
            $hours100 += $day100;
        }

        return [round($hours50, 2), round($hours100, 2)];
    }

    /** @return array{0: float, 1: float} */
    private function dayOvertime(int $driverId, Carbon $date, Carbon $from, Carbon $to): array
    {
        // Fin de semana y feriado: 100 % las 24 horas.
        if ($date->isWeekend() || $this->isHoliday($date)) {
            return [0.0, $this->hoursBetween($from, $to)];
        }

        [$workStart, $workEnd] = $this->workWindow($driverId, $date);
        $nightEnd = $this->atTime($date, config('compensations.jornada.madrugada_fin'));

        // Madrugada 00:00-06:00 al 100 %; resto antes de la jornada y después de la jornada al 50 %.
        $hours100 = $this->hoursBetween($from, $to->min($nightEnd));
        $hours50 = $this->hoursBetween($from->max($nightEnd), $to->min($workStart))
            + $this->hoursBetween($from->max($workEnd), $to);

        return [$hours50, $hours100];
    }

    private function hoursBetween(Carbon $from, Carbon $to): float
    {
        return $to->gt($from) ? $from->diffInMinutes($to) / 60.0 : 0.0;
    }

    /** @return array{0: Carbon, 1: Carbon} Inicio y fin de jornada del día (asistencia si existe, si no config). */
    private function workWindow(int $driverId, Carbon $date): array
    {
        $attendance = DailyAttendance::where('driver_id', $driverId)
            ->where('date', $date->toDateString())
            ->first();

        return [
            $this->atTime($date, $attendance?->check_in_time ?? config('compensations.jornada.inicio')),
            $this->atTime($date, $attendance?->check_out_time ?? config('compensations.jornada.fin')),
        ];
    }

    private function isHoliday(Carbon $date): bool
    {
        return in_array($date->toDateString(), config('compensations.feriados', []), true);
    }

    private function atTime(Carbon $date, string $time): Carbon
    {
        return Carbon::parse($date->toDateString().' '.$time);
    }

    private function eventTime(?Carbon $date, ?string $time): ?Carbon
    {
        if ($date === null) {
            return null;
        }

        return Carbon::parse($date->toDateString().' '.($time ?: '00:00:00'));
    }
}
