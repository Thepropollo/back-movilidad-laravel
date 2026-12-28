<?php

namespace App\Http\Controllers\Workshop;

use App\Http\Controllers\Controller;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\WorkshopWorkOrder;

class OilChangeDueListController extends Controller
{
    public function __invoke()
    {
        // Vehículos con cambio de aceite vencido, con o sin novedad. En viaje, inactivos o con orden abierta quedan fuera.
        $vehicles = Vehicle::query()
            ->oilChangeOverdue()
            ->whereNotIn('operational_status', ['en_viaje', 'inactivo'])
            ->whereNotIn('id', WorkshopWorkOrder::query()->whereNull('exit_date')->select('vehicle_id'))
            ->orderBy('plate')
            ->get(['id', 'plate', 'brand', 'model', 'current_mileage', 'next_oil_change_mileage']);

        return response()->json($vehicles);
    }
}
