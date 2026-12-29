<?php

namespace Domain\Fuel\Actions;

use Carbon\Carbon;
use Domain\Fuel\Enums\FuelType;
use Domain\Fuel\Models\FuelOrder;
use Domain\Fuel\Models\ServiceStation;
use Domain\Compensations\Models\RateConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DispatchFuelOrderAction
{
    /**
     * Procesa el despacho en bomba por parte de la gasolinera.
     *
     * @throws ValidationException
     */
    public function execute(string $orderCode, float $actualDispatchedGallons, float $totalAmountPaid): FuelOrder
    {
        return DB::transaction(function () use ($orderCode, $actualDispatchedGallons, $totalAmountPaid) {
            // 1. Obtener y bloquear la orden de combustible
            $fuelOrder = FuelOrder::query()->where('order_code', $orderCode)->lockForUpdate()->first();

            if (! $fuelOrder) {
                throw ValidationException::withMessages([
                    'order_code' => ['El código de vale de combustible ingresado no existe en los registros.'],
                ]);
            }

            // 2. Verificar estado de la orden
            if ($fuelOrder->order_status !== 'emitida') {
                throw ValidationException::withMessages([
                    'order_code' => ["Este vale de combustible no se encuentra activo. Estado actual: '{$fuelOrder->order_status}'."],
                ]);
            }

            if ($actualDispatchedGallons <= 0 || $totalAmountPaid <= 0) {
                throw ValidationException::withMessages([
                    'actual_dispatched_gallons' => ['Los galones y el monto pagado deben ser mayores que cero.'],
                ]);
            }

            // 2b. La estación del vale debe estar activa
            $this->ensureStationActive($fuelOrder);

            // 3. Validar cupo de galones reales frente a autorizados
            if ($actualDispatchedGallons > $fuelOrder->authorized_gallons) {
                throw ValidationException::withMessages([
                    'actual_dispatched_gallons' => ['El despacho excede el límite de galones autorizados para este vale institucional.'],
                ]);
            }

            // 3b. El precio por galón no puede superar el 50% sobre la tarifa configurada para el combustible.
            // Precio suspendido: no se controla.
            $referencePrice = $this->referencePrice($fuelOrder);
            if ($referencePrice !== null && $totalAmountPaid / $actualDispatchedGallons > $referencePrice * 1.5) {
                throw ValidationException::withMessages([
                    'valor_total_pagado' => ['El valor pagado no corresponde al precio por galón de '.$fuelOrder->dispatched_fuel_type.' (referencia USD '.number_format($referencePrice, 2).').'],
                ]);
            }

            // 4. Registrar despacho e incrementar consumo mensual de la estación (gal → litros)
            $fuelOrder->update([
                'actual_dispatched_gallons' => $actualDispatchedGallons,
                'total_amount_paid' => $totalAmountPaid,
                'dispatch_date' => Carbon::now(),
                'order_status' => 'despachada',
            ]);

            if ($fuelOrder->station_id) {
                $station = ServiceStation::query()->lockForUpdate()->find($fuelOrder->station_id);
                if ($station) {
                    $liters = round($actualDispatchedGallons * 3.78541, 2);
                    $station->increment('consumed_liters', $liters);
                }
            }

            return $fuelOrder;
        });
    }

    /** Tarifa activa del combustible del vale; null si no hay tipo válido o la tarifa está suspendida. */
    private function referencePrice(FuelOrder $fuelOrder): ?float
    {
        $fuelType = FuelType::fromLoose($fuelOrder->dispatched_fuel_type);
        if ($fuelType === null) {
            return null;
        }

        $rate = RateConfiguration::where('rate_key', $fuelType->rateKey())->where('is_active', true)->value('rate_value');

        return $rate === null ? null : (float) $rate;
    }

    /** shortcut: no existe modelo de asignación despachador-estación; solo se valida que la estación esté activa. Revisar si se agrega esa tabla. */
    private function ensureStationActive(FuelOrder $fuelOrder): void
    {
        if (! $fuelOrder->station?->active_agreement) {
            throw ValidationException::withMessages([
                'order_code' => ['La estación de servicio de este vale no tiene un convenio activo. No se puede despachar.'],
            ]);
        }
    }
}
