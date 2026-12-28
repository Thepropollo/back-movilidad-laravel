<?php

namespace Tests\Concerns;

use Domain\Vehicles\Models\Vehicle;

/** Unidad libre del seed (sin viajes, taller ni aceite vencido), asignable en los flujos de prueba. */
trait VehiculoLibre
{
    protected function vehiculoLibreId(): int
    {
        return (int) Vehicle::query()->where('plate', 'MBA-3579')->value('id');
    }
}
