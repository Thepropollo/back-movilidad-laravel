<?php

namespace App\Http\Controllers\Solicitudes;

use App\Http\Controllers\Controller;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Support\RequestWorkflow;
use Illuminate\Http\Request;

class SolicitudFlujoController extends Controller
{
    public function __invoke(Request $request, int $id)
    {
        $user = $request->user();
        $mobilization = MobilizationRequest::with([
            'requester.role',
            'secretariaApprover',
            'managementApprover',
            'fundDeclarationUser',
            'routeSheet.vehicle',
            'routeSheet.driver.user',
            'statusHistories.user',
            'passengers.user',
        ])->findOrFail($id);

        $allowed = $user->hasPermission(['hojas_ruta.gestionar', 'viajes.aprobar'])
            || $mobilization->requester_id === $user->id
            || $mobilization->passengers()->where('user_id', $user->id)->exists()
            || optional($mobilization->routeSheet?->driver)->user_id === $user->id
            || (
                $user->hasPermission('solicitudes.ver_facultad')
                && trim((string) $user->faculty_institution) !== ''
                && optional($mobilization->requester)->faculty_institution === $user->faculty_institution
            );

        if (! $allowed) {
            return $this->permissionDenied();
        }

        return response()->json([
            'request' => $mobilization,
            'timeline' => $mobilization->statusHistories,
            'phases' => RequestWorkflow::phases($mobilization),
        ]);
    }
}
