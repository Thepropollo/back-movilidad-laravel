<?php

namespace App\Http\Controllers\Trips;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\Driver;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\Request;

class DriverTripsController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        $query = RouteSheet::query();
        $with = ['request.requester', 'vehicle', 'driver.user'];

        if (! $user->hasPermission('hojas_ruta.gestionar')) {
            $query->where('driver_id', Driver::where('user_id', $user->id)->value('id') ?? 0);
            array_push($with, 'stops', 'compensation');
        }

        // Los totales son sobre todo el historial visible, no sobre la página ni los filtros.
        $summary = [
            'total' => (clone $query)->count(),
            'pendientes' => (clone $query)->where('driver_response', 'pendiente')->count(),
            'aceptados' => (clone $query)->where('driver_response', 'aceptado')->count(),
            'rechazados' => (clone $query)->where('driver_response', 'rechazado')->count(),
            'en_ruta' => (clone $query)->where('trip_status', 'en_ruta')->count(),
        ];

        if ($request->boolean('activos')) {
            $query->where('trip_status', '!=', 'finalizado')->where('driver_response', '!=', 'rechazado');
        }
        if ($request->boolean('por_reasignar')) {
            $query->whereIn('driver_response', ['pendiente', 'rechazado']);
        }

        $trips = $query->with($with)->orderByDesc('id')->paginate($this->resolvePerPage($request));

        return response()->json($trips->toArray() + ['summary' => $summary]);
    }
}
