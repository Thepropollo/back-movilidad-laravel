<?php

namespace Tests\Concerns;

use Domain\Auth\Models\Driver;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Vehicles\Models\Vehicle;

/** Asigna chofer y vehículo a una solicitud autorizada por secretaría. */
trait AsignaHojaRuta
{
    /** Asigna chofer (con licencia y cédula) y vehículo disponible con placa y matrícula; el actor debe ser secretaría. */
    protected function asignarHojaRutaDisponible(int $requestId): void
    {
        MobilizationRequest::whereKey($requestId)->update(['status' => 'autorizada_secretaria']);
        $this->postJson('/api/hojas-ruta', [
            'request_id' => $requestId,
            'vehicle_id' => Vehicle::query()->where('operational_status', 'disponible')
                ->whereColumn('current_mileage', '<', 'next_oil_change_mileage')->orderBy('id')->value('id'),
            'driver_id' => Driver::query()->where('is_available', true)->whereHas('licenses')->value('id'),
        ])->assertSuccessful();
    }
}
