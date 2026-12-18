<?php

namespace App\Http\Controllers\Compensations;

use App\Http\Controllers\Controller;
use Domain\Compensations\Models\DriverCompensation;

class DriverCompensationListController extends Controller
{
    public function __invoke()
    {
        $compensations = DriverCompensation::with([
            'routeSheet.vehicle',
            'routeSheet.driver.user',
            'routeSheet.request.requester',
        ])
            ->whereIn('payment_status', [
                'pendiente_comprobante',
                'confirmado_conductor',
                'en_disputa',
            ])
            ->orderBy('id', 'desc')
            ->get();

        return response()->json($compensations);
    }
}
