<?php

namespace App\Http\Controllers\Solicitudes;

use App\Http\Controllers\Controller;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Support\RequestWorkflow;
use Illuminate\Http\Request;

class AutorizarSecretariaController extends Controller
{
    public function __invoke(Request $request, int $id)
    {
        $user = $request->user();
        if (! $user || ! $user->hasPermission('viajes.autorizar')) {
            return $this->permissionDenied();
        }

        $mobilization = MobilizationRequest::findOrFail($id);

        if ($mobilization->status !== 'pendiente_secretaria') {
            return response()->json(['message' => 'La solicitud no está pendiente de Secretaría.'], 400);
        }

        $request->validate(['action' => 'sometimes|in:approve,reject']);
        $action = $request->input('action', 'approve');
        $observation = $request->input('observation');

        if ($action === 'reject') {
            $request->validate([
                'observation' => 'required|string|max:500',
            ]);

            $from = $mobilization->status;
            $mobilization->update([
                'status' => 'rechazada',
                'secretaria_approver_id' => $user->id,
                'secretaria_observation' => $observation,
            ]);

            RequestWorkflow::record($mobilization, 'rechazada', 'SECRETARIA_RECHAZA', $user->id, $observation, $from);

            return response()->json([
                'message' => 'Solicitud rechazada por Secretaría.',
                'request' => $mobilization->fresh(['requester', 'secretariaApprover']),
            ]);
        }

        $from = $mobilization->status;
        $next = $mobilization->mobilization_type === 'externa'
            ? 'pendiente_gerencia'
            : 'autorizada_secretaria';

        $mobilization->update([
            'status' => $next,
            'secretaria_approver_id' => $user->id,
            'secretaria_observation' => $observation,
        ]);

        RequestWorkflow::record(
            $mobilization,
            $next,
            'SECRETARIA_AUTORIZA',
            $user->id,
            $observation ?? 'Autorizada por Secretaría.',
            $from
        );

        return response()->json([
            'message' => $next === 'pendiente_gerencia'
                ? 'Autorizada. Pasa a la Gerencia Administrativa (viaje externo).'
                : 'Autorizada. Lista para asignación de recursos.',
            'request' => $mobilization->fresh(['requester', 'secretariaApprover']),
        ]);
    }
}
