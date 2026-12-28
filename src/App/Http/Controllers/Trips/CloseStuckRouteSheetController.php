<?php

namespace App\Http\Controllers\Trips;

use App\Http\Controllers\Controller;
use Domain\Trips\Actions\CloseStuckRouteSheetAction;
use Illuminate\Http\Request;

class CloseStuckRouteSheetController extends Controller
{
    public function __invoke(Request $request, int $id, CloseStuckRouteSheetAction $action)
    {
        $data = $request->validate([
            'motivo' => 'required|string|min:10|max:1000',
        ]);

        $sheet = $action->execute(
            routeSheetId: $id,
            motivo: $data['motivo'],
            actorId: (int) $request->user()->id,
            ipAddress: $request->ip()
        );

        return response()->json([
            'message' => 'Hoja cerrada administrativamente. Vehículo y conductor liberados si no tienen otra hoja activa.',
            'route_sheet' => $sheet,
        ]);
    }
}
