<?php

namespace Tests\Concerns;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;

/** Asigna chofer y vehículo a una solicitud autorizada por secretaría. */
trait AsignaHojaRuta
{
    /** Asigna chofer (con licencia y cédula) y vehículo disponible con placa y matrícula; el actor debe ser secretaría. */
    protected function asignarHojaRutaDisponible(int $requestId): void
    {
        // Autorizada por secretaría implica firmante: la orden de movilización lo exige.
        MobilizationRequest::whereKey($requestId)->update([
            'status' => 'autorizada_secretaria',
            'secretaria_approver_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'fund_declaration_accepted_at' => now(),
        ]);
        $this->postJson('/api/hojas-ruta', [
            'request_id' => $requestId,
            // Excluye vehículos y conductores con viaje pendiente de retroalimentación (no asignables).
            'vehicle_id' => Vehicle::query()->where('operational_status', 'disponible')
                ->whereColumn('current_mileage', '<', 'next_oil_change_mileage')
                ->whereNotIn('id', RouteSheet::where('trip_status', 'pendiente_feedback')->select('vehicle_id'))
                ->orderBy('id')->value('id'),
            // Misma regla que CreateRouteSheetAction: licencia vigente con puntos.
            'driver_id' => Driver::query()->where('is_available', true)
                ->whereHas('licenses', fn ($q) => $q->where('current_points', '>', 0)->where('expiration_date', '>=', today()))
                ->whereNotIn('id', RouteSheet::where('trip_status', 'pendiente_feedback')->select('driver_id'))
                ->orderBy('id')->value('id'),
        ])->assertSuccessful();
    }
}
