<?php

namespace App\Http\Controllers\Solicitudes;

use App\Http\Controllers\Controller;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Support\RequestWorkflow;
use Illuminate\Http\Request;

class SolicitudListController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $request->validate([
            'status' => 'nullable|string|max:50',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);

        $query = MobilizationRequest::with([
            'requester',
            'managementApprover',
            'secretariaApprover',
            'routeSheet.driver.user',
            'routeSheet.vehicle',
            'passengers',
        ]);

        if ($user->hasPermission('hojas_ruta.gestionar')) {
            // Ve todo el flujo operativo, incluso si también tiene rol de gerencia.
        } elseif ($user->hasPermission('viajes.aprobar')) {
            $query->where(fn ($q) => $q->where(fn ($ext) => $ext
                ->where('mobilization_type', 'externa')
                ->whereIn('status', ['pendiente_gerencia', 'aprobado_gerencia', 'rechazada', 'aprobada']))
                ->orWhereNotNull('management_approver_id'));
        } elseif ($user->hasPermission('solicitudes.ver_facultad') && trim((string) $user->faculty_institution) !== '') {
            $query->whereHas('requester', function ($q) use ($user) {
                $q->where('faculty_institution', $user->faculty_institution);
            });
        } else {
            $query->where(fn ($q) => $q
                ->where('requester_id', $user->id)
                ->orWhereHas('passengers', fn ($p) => $p
                    ->where('user_id', $user->id)
                    ->where('invitation_status', 'aceptado')));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('from')) {
            $query->whereDate('departure_date', '>=', $request->query('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('departure_date', '<=', $request->query('to'));
        }

        $requests = $query->orderBy('created_at', 'desc')
            ->paginate($this->resolvePerPage($request));

        return response()->json(
            $requests->through(function (MobilizationRequest $row) {
                $payload = $row->toArray();
                $payload['phases'] = RequestWorkflow::phases($row);

                return $payload;
            })
        );
    }
}
