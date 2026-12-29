<?php

namespace App\Http\Controllers\Trips;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\Driver;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\Request;

class RouteMapController extends Controller
{
    public function show(Request $request, int $id)
    {
        $sheet = RouteSheet::with([
            'request.requester',
            'vehicle',
            'driver.user',
            'stops',
        ])->findOrFail($id);

        if (! $this->canViewSheet($request->user(), $sheet)) {
            return $this->permissionDenied();
        }

        return response()->json([
            'route_sheet_id' => $sheet->id,
            'trip_status' => $sheet->trip_status,
            'driver_response' => $sheet->driver_response,
            'origin' => $sheet->request?->origin,
            'destination' => $sheet->request?->destination,
            'destination_address' => $sheet->request?->destination_address,
            'destination_latitude' => $sheet->request?->destination_latitude,
            'destination_longitude' => $sheet->request?->destination_longitude,
            'departure_date' => optional($sheet->request?->departure_date)?->toDateString(),
            'return_date' => optional($sheet->request?->return_date)?->toDateString(),
            'vehicle' => $sheet->vehicle ? [
                'id' => $sheet->vehicle->id,
                'plate' => $sheet->vehicle->plate,
                'brand' => $sheet->vehicle->brand,
                'model' => $sheet->vehicle->model,
            ] : null,
            'driver' => $sheet->driver?->user ? [
                'id' => $sheet->driver->user->id,
                'first_name' => $sheet->driver->user->first_name,
                'last_name' => $sheet->driver->user->last_name,
            ] : null,
            // La ubicación en vivo solo la ve quien gestiona o aprueba viajes, y solo mientras está en curso.
            'position' => $sheet->trip_status === 'en_ruta' && $sheet->last_position_at
                && $request->user()->hasPermission(['hojas_ruta.gestionar', 'viajes.aprobar']) ? [
                    'latitude' => (float) $sheet->last_latitude,
                    'longitude' => (float) $sheet->last_longitude,
                    'age_seconds' => (int) $sheet->last_position_at->diffInSeconds(now()),
                ] : null,
            'stops' => $sheet->stops->map(fn ($s) => [
                'id' => $s->id,
                'sequence' => $s->sequence,
                'location' => $s->location ?: $s->visited_canton,
                'latitude' => $s->latitude,
                'longitude' => $s->longitude,
                'odometer_km' => $s->odometer_km,
                'arrival_time' => $s->arrival_time,
                'notes' => $s->notes,
            ]),
        ]);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $query = RouteSheet::with(['request', 'vehicle', 'driver.user', 'stops'])
            ->orderByDesc('id');

        if ($user->hasPermission(['hojas_ruta.gestionar', 'viajes.aprobar'])) {
            // visión global
        } elseif ($user->hasPermission('conductor.operar')) {
            $driver = Driver::where('user_id', $user->id)->first();
            if (! $driver) {
                return response()->json([]);
            }
            $query->where('driver_id', $driver->id);
        } elseif ($user->hasPermission('solicitudes.crear') && ! $user->hasPermission('solicitudes.ver_facultad')) {
            $query->whereHas('request', fn ($q) => $q->where('requester_id', $user->id));
        } elseif ($user->hasPermission('solicitudes.ver_facultad')) {
            $faculty = $user->faculty_institution;
            if (trim((string) $faculty) === '') {
                $query->whereHas('request', fn ($q) => $q->where('requester_id', $user->id));
            } else {
                $query->whereHas('request.requester', fn ($q) => $q->where('faculty_institution', $faculty));
            }
        } elseif ($user->hasPermission('invitaciones.responder')) {
            $query->whereHas('request.passengers', fn ($q) => $q
                ->where('user_id', $user->id)
                ->where('invitation_status', 'aceptado'));
        } else {
            return response()->json([]);
        }

        $rows = $query->paginate($this->resolvePerPage($request));
        $rows->setCollection($rows->getCollection()->map(function (RouteSheet $sheet) {
            return [
                'id' => $sheet->id,
                'origin' => $sheet->request?->origin,
                'destination' => $sheet->request?->destination,
                'trip_status' => $sheet->trip_status,
                'driver' => trim(($sheet->driver?->user?->first_name.' '.$sheet->driver?->user?->last_name) ?: ''),
                'vehicle' => $sheet->vehicle?->plate,
                'stops_count' => $sheet->stops->count(),
                'has_geo' => $sheet->stops->whereNotNull('latitude')->count() > 0
                    || ($sheet->request?->destination_latitude !== null
                        && $sheet->request?->destination_longitude !== null),
            ];
        }));

        return response()->json($rows);
    }

    private function canViewSheet($user, RouteSheet $sheet): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->hasPermission(['hojas_ruta.gestionar', 'viajes.aprobar'])) {
            return true;
        }

        if (optional($sheet->driver)->user_id === $user->id) {
            return true;
        }

        if ($sheet->request?->requester_id === $user->id) {
            return true;
        }

        if ($sheet->request && $sheet->request->passengers()
            ->where('user_id', $user->id)
            ->where('invitation_status', 'aceptado')
            ->exists()) {
            return true;
        }

        if ($user->hasPermission('solicitudes.ver_facultad')) {
            return trim((string) $user->faculty_institution) !== ''
                && $sheet->request?->requester?->faculty_institution === $user->faculty_institution;
        }

        return false;
    }
}
