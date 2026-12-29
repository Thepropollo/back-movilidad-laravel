<?php

namespace Domain\Trips\Support;

use Closure;
use Domain\Trips\Models\RouteSheet;

class ResourceAssignmentSummary
{
    public static function relation(): Closure
    {
        return fn ($query) => $query
            ->whereIn('trip_status', ['programado', 'en_ruta', 'pendiente_feedback'])
            ->whereHas('request', fn ($request) => $request->whereNotIn('status', [
                'finalizada', 'cancelada', 'rechazada', 'rechazado', 'rechazada_gerencia', 'rechazado_gerencia',
            ]))
            ->with(['request', 'driver.user:id,first_name,last_name', 'vehicle:id,plate'])
            ->orderByDesc('id');
    }

    public static function present(RouteSheet $sheet): array
    {
        return [
            'route_sheet_id' => $sheet->id,
            'request_id' => $sheet->request_id,
            'trip_status' => $sheet->trip_status,
            'driver_response' => $sheet->driver_response,
            'driver_name' => $sheet->driver?->user
                ? trim($sheet->driver->user->first_name.' '.$sheet->driver->user->last_name) : null,
            'vehicle_plate' => $sheet->vehicle?->plate,
            'origin' => $sheet->request?->origin,
            'destination' => $sheet->request?->destination,
            'departure_date' => $sheet->request?->departure_date?->toDateString(),
            'departure_time' => $sheet->request?->departure_time,
            'return_date' => $sheet->request?->return_date?->toDateString(),
            'return_time' => $sheet->request?->return_time,
        ];
    }
}
