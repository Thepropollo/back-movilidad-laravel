<?php

namespace App\Http\Controllers\Compensations;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\Driver;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Compensations\Support\PaymentStatus;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DriverCompensationMineController extends Controller
{
    public function index(Request $request)
    {
        $driverId = Driver::where('user_id', $request->user()->id)->value('id') ?? 0;
        $mine = DriverCompensation::whereHas('routeSheet', fn ($q) => $q->where('driver_id', $driverId));

        $summary = [
            'total_payout' => (float) (clone $mine)->sum('total_payout'),
            'pendientes' => (clone $mine)->where('payment_status', PaymentStatus::PENDIENTE_COMPROBANTE)->count(),
            'aceptados' => (clone $mine)->whereIn('payment_status', [PaymentStatus::CONFIRMADO_CONDUCTOR, PaymentStatus::VERIFICADO_MOVILIDAD])->count(),
            'disputa' => (clone $mine)->where('payment_status', PaymentStatus::EN_DISPUTA)->count(),
        ];

        $rows = $mine->with('routeSheet.request')->orderByDesc('id')->paginate($this->resolvePerPage($request));

        return response()->json($rows->toArray() + ['summary' => $summary]);
    }

    public function confirm(Request $request, int $id)
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();
        if (! $driver) {
            return response()->json(['message' => 'No es conductor.'], 403);
        }

        $comp = DriverCompensation::with('routeSheet')->findOrFail($id);
        if ($comp->routeSheet?->driver_id !== $driver->id) {
            return response()->json(['message' => 'Acceso denegado.'], 403);
        }

        $request->validate([
            'action' => 'sometimes|in:confirm,dispute',
            'observation' => 'required_if:action,dispute|string|max:500',
        ]);
        $action = $request->input('action', 'confirm');

        return DB::transaction(fn () => $this->responder($id, $action, $request->input('observation')));
    }

    private function responder(int $id, string $action, ?string $observation): JsonResponse
    {
        // Bloqueo de la hoja y luego de la compensación: confirmar y disputar en paralelo no se pisan.
        $comp = DriverCompensation::findOrFail($id);
        RouteSheet::whereKey($comp->route_sheet_id)->lockForUpdate()->first();
        $comp = DriverCompensation::whereKey($id)->lockForUpdate()->firstOrFail();

        if ($comp->payment_status !== PaymentStatus::PENDIENTE_COMPROBANTE) {
            return response()->json(['message' => 'Este pago ya fue respondido o cerrado.'], 409);
        }

        if ($action === 'dispute') {
            // La disputa no toca el comprobante: se guarda su motivo aparte.
            $comp->update([
                'payment_status' => PaymentStatus::EN_DISPUTA,
                'payment_dispute_reason' => $observation,
                'dispute_observation' => $observation,
            ]);
        } else {
            $comp->update([
                'payment_status' => PaymentStatus::CONFIRMADO_CONDUCTOR,
            ]);
        }

        return response()->json([
            'message' => 'Respuesta de pago registrada.',
            'compensation' => $comp->fresh('routeSheet.request'),
        ]);
    }
}
