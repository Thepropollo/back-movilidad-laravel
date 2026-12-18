<?php

namespace App\Http\Controllers\Fuel;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\Driver;
use Domain\Fuel\Models\FuelOrder;
use Illuminate\Http\Request;

class DriverFuelOrdersController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        $query = FuelOrder::query();

        // Transporte ve todos los vales; el conductor solo los de sus hojas de ruta.
        if (! $user->hasPermission('combustible.gestionar')) {
            $driverId = Driver::where('user_id', $user->id)->value('id') ?? 0;
            $query->whereHas('routeSheet', fn ($sheet) => $sheet->where('driver_id', $driverId));
        }

        $summary = [
            'total' => (clone $query)->count(),
            'emitidas' => (clone $query)->where('order_status', 'emitida')->count(),
            'despachadas' => (clone $query)->where('order_status', 'despachada')->count(),
            'galones' => (float) (clone $query)->sum('authorized_gallons'),
        ];

        if ($request->boolean('activos')) {
            $query->where('order_status', '!=', 'despachada');
        }

        $fuelOrders = $query->with(['routeSheet.vehicle', 'routeSheet.driver.user', 'routeSheet.request', 'station'])
            ->orderByDesc('id')
            ->paginate($this->resolvePerPage($request));

        return response()->json($fuelOrders->toArray() + ['summary' => $summary]);
    }
}
