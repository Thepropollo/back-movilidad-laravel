<?php

namespace App\Http\Controllers\Workshop;

use App\Http\Controllers\Controller;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\Request;

class PendingRouteSheetsController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        // Obtener las hojas de ruta en estado programado (pendiente de salida) o en_ruta (pendiente de llegada)
        $routeSheets = RouteSheet::with(['vehicle', 'driver.user', 'request.requester'])
            ->whereIn('trip_status', ['programado', 'en_ruta'])
            ->withExists('fuelOrders')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json($routeSheets);
    }
}
