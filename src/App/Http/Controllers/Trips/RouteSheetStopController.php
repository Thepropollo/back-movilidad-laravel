<?php

namespace App\Http\Controllers\Trips;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Domain\Auth\Models\Driver;
use Domain\Trips\Actions\CreateRouteSheetStopAction;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\Request;

class RouteSheetStopController extends Controller
{
    public function index(Request $request, int $id)
    {
        $sheet = RouteSheet::with('stops')->findOrFail($id);
        $this->authorizeSheet($request, $sheet);

        return response()->json($sheet->stops);
    }

    public function store(Request $request, int $id, CreateRouteSheetStopAction $action)
    {
        $sheet = RouteSheet::findOrFail($id);
        $this->authorizeSheet($request, $sheet, true);

        $data = $request->validate([
            'location' => 'required|string|max:150',
            'departure_at' => 'nullable|date',
            'arrival_time' => 'nullable|date',
            'odometer_km' => 'nullable|integer|min:0',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'notes' => 'nullable|string|max:500',
        ]);

        if (! empty($data['arrival_time'])) {
            $data['arrival_time'] = Carbon::parse($data['arrival_time'])->setTimezone(config('app.timezone'))->toDateTimeString();
        }
        if (! empty($data['departure_at'])) {
            $data['departure_at'] = Carbon::parse($data['departure_at'])->setTimezone(config('app.timezone'))->toDateTimeString();
        }

        $stop = $action->execute((int) $sheet->id, (int) $request->user()->id, $data);

        return response()->json(['message' => 'Parada registrada.', 'stop' => $stop], 201);
    }

    private function authorizeSheet(Request $request, RouteSheet $sheet, bool $write = false): void
    {
        $user = $request->user();
        if (! $write && $user->hasPermission('hojas_ruta.gestionar')) {
            return;
        }

        $driver = Driver::where('user_id', $user->id)->first();
        if ($driver && (int) $sheet->driver_id === (int) $driver->id) {
            return;
        }

        abort(response()->json(['message' => 'Acceso denegado.'], 403));
    }
}
