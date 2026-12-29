<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Domain\Solicitudes\Models\MobilizationRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MobilizationOverviewController extends Controller
{
    public function __invoke(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:150',
            'status' => 'nullable|string|max:50',
            'assignment' => ['nullable', Rule::in(['assigned', 'unassigned'])],
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);

        $query = MobilizationRequest::query()->with([
            'requester:id,first_name,last_name,faculty_institution',
            'routeSheet.driver.user:id,first_name,last_name',
            'routeSheet.vehicle:id,plate,brand,model',
            'routeSheet.transportChief:id,first_name,last_name',
            'latestAssignment.user:id,first_name,last_name',
        ]);

        if ($request->filled('status')) {
            $query->where('status', $filters['status']);
        }
        if (($filters['assignment'] ?? '') === 'assigned') {
            $query->whereHas('routeSheet');
        } elseif (($filters['assignment'] ?? '') === 'unassigned') {
            $query->whereDoesntHave('routeSheet');
        }
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $person = fn (Builder $q) => $q->whereRaw("LOWER(first_name || ' ' || last_name) LIKE ?", [$like]);
            $query->where(function (Builder $q) use ($search, $like, $person) {
                $q->whereRaw('LOWER(destination) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(origin) LIKE ?', [$like])
                    ->orWhereHas('requester', $person)
                    ->orWhereHas('routeSheet.driver.user', $person)
                    ->orWhereHas('routeSheet.vehicle', fn (Builder $v) => $v->whereRaw('LOWER(plate) LIKE ?', [$like]));
                if (preg_match('/^#?([0-9]{1,18})$/', $search, $match)) {
                    $q->orWhere('id', (int) $match[1]);
                }
            });
        }

        // Contrato explícito: no se exponen cuentas, cédulas, pasajeros ni credenciales.
        return response()->json($query->orderByDesc('id')
            ->paginate($this->resolvePerPage($request))
            ->through(function (MobilizationRequest $row) {
                $sheet = $row->routeSheet;
                $name = fn ($user) => $user ? trim($user->first_name.' '.$user->last_name) : null;

                return [
                    'id' => $row->id,
                    'status' => $row->status,
                    'mobilization_type' => $row->mobilization_type,
                    'origin' => $row->origin,
                    'destination' => $row->destination,
                    'departure_date' => $row->departure_date,
                    'return_date' => $row->return_date,
                    'requester_name' => $name($row->requester),
                    'faculty' => $row->requester?->faculty_institution,
                    'route_sheet' => $sheet ? [
                        'id' => $sheet->id,
                        'trip_status' => $sheet->trip_status,
                        'driver_response' => $sheet->driver_response,
                        'driver_name' => $name($sheet->driver?->user),
                        'vehicle_plate' => $sheet->vehicle?->plate,
                        'vehicle_description' => trim(($sheet->vehicle?->brand ?? '').' '.($sheet->vehicle?->model ?? '')),
                        'issued_by' => $name($sheet->transportChief),
                        'assigned_by' => $row->latestAssignment ? $name($row->latestAssignment->user) : $name($sheet->transportChief),
                    ] : null,
                ];
            }));
    }
}
