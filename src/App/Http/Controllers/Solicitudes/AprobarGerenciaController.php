<?php

namespace App\Http\Controllers\Solicitudes;

use App\Http\Controllers\Controller;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Support\RequestWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AprobarGerenciaController extends Controller
{
    public function __invoke(Request $request, $id)
    {
        $user = $request->user();
        if (! $user || ! $user->hasPermission('viajes.aprobar')) {
            return $this->permissionDenied();
        }

        $request->validate(['action' => 'sometimes|in:approve,reject']);
        $action = $request->input('action', 'approve');

        if ($action === 'reject') {
            $request->validate([
                'justification' => 'required|string|max:500',
            ]);
        }

        return DB::transaction(function () use ($request, $id, $user, $action) {
            $mobilizationRequest = MobilizationRequest::lockForUpdate()->findOrFail($id);

            if ((int) $mobilizationRequest->requester_id === (int) $user->id) {
                return response()->json(['message' => 'No puede aprobar ni rechazar su propia solicitud.'], 403);
            }

            if ($mobilizationRequest->status !== 'pendiente_gerencia') {
                return response()->json(['message' => 'La solicitud no está pendiente de la Gerencia Administrativa.'], 400);
            }

            if ($action === 'reject') {
                $from = $mobilizationRequest->status;
                $mobilizationRequest->update([
                    'status' => 'rechazada',
                    'management_approver_id' => $user->id,
                    'travel_reason' => $mobilizationRequest->travel_reason."\n\n[RECHAZADO GERENCIA ADMINISTRATIVA: ".$request->input('justification').']',
                ]);

                RequestWorkflow::record(
                    $mobilizationRequest,
                    'rechazada',
                    'GERENCIA_RECHAZA',
                    $user->id,
                    $request->input('justification'),
                    $from
                );

                return response()->json([
                    'message' => 'Solicitud rechazada.',
                    'request' => $mobilizationRequest,
                ]);
            }

            $from = $mobilizationRequest->status;
            $mobilizationRequest->update([
                'status' => 'aprobado_gerencia',
                'management_approver_id' => $user->id,
            ]);

            RequestWorkflow::record(
                $mobilizationRequest,
                'aprobado_gerencia',
                'GERENCIA_APRUEBA',
                $user->id,
                'Aprobado por la Gerencia Administrativa.',
                $from
            );

            return response()->json([
                'message' => 'Solicitud aprobada por la Gerencia Administrativa.',
                'request' => $mobilizationRequest,
            ]);
        });
    }
}
