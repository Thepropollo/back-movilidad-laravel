<?php

namespace Domain\Requests\Actions;

use Carbon\Carbon;
use Domain\Requests\Models\FuelOrder;
use Domain\Requests\Models\RateConfiguration;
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

            // 3. Validar cupo de galones reales frente a autorizados
            if ($actualDispatchedGallons > $fuelOrder->authorized_gallons) {
                throw ValidationException::withMessages([
                    'actual_dispatched_gallons' => ['El despacho excede el límite de galones autorizados para este vale institucional.'],
                ]);
            }

            // 3b. El precio por galón no puede superar el 50% sobre la tarifa configurada para el combustible.
            // Precio suspendido: no se controla.
            $referencePrice = RateConfiguration::where('rate_key', 'precio_'.$fuelOrder->dispatched_fuel_type)->where('is_active', true)->value('rate_value');
            if ($referencePrice !== null && $totalAmountPaid / $actualDispatchedGallons > (float) $referencePrice * 1.5) {
                throw ValidationException::withMessages([
                    'valor_total_pagado' => ['El valor pagado no corresponde al precio por galón de '.$fuelOrder->dispatched_fuel_type.' (referencia USD '.number_format((float) $referencePrice, 2).').'],
                ]);
            }

            // 4. Registrar despacho
            $fuelOrder->update([
                'actual_dispatched_gallons' => $actualDispatchedGallons,
                'total_amount_paid' => $totalAmountPaid,
                'dispatch_date' => Carbon::now(),
                'order_status' => 'despachada',
            ]);

            return $fuelOrder;
        });
    }
}
