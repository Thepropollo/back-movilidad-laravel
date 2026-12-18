<?php

namespace App\Http\Controllers\Trips;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\Driver;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\Request;

/** El celular del conductor reporta dónde va mientras el viaje está en curso. */
class RoutePositionController extends Controller
{
    public function __invoke(Request $request, int $id)
    {
        $sheet = RouteSheet::findOrFail($id);
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver || (int) $sheet->driver_id !== (int) $driver->id) {
            return $this->permissionDenied();
        }

        $data = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        if ($sheet->driver_response !== 'aceptado' || $sheet->trip_status !== 'en_ruta') {
            return response()->json(['message' => 'El viaje no está en curso.'], 422);
        }

        $sheet->update([
            'last_latitude' => $data['latitude'],
            'last_longitude' => $data['longitude'],
            'last_position_at' => now(),
        ]);

        return response()->noContent();
    }
}
