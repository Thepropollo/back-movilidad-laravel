<?php

namespace App\Http\Controllers\Compensations;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\Driver;
use Domain\Compensations\Models\DriverCompensation;
use Illuminate\Http\Request;

class DriverCompensationMineController extends Controller
{
    public function index(Request $request)
    {
        $driverId = Driver::where('user_id', $request->user()->id)->value('id') ?? 0;
        $mine = DriverCompensation::whereHas('routeSheet', fn ($q) => $q->where('driver_id', $driverId));

        $summary = [
            'total_payout' => (float) (clone $mine)->sum('total_payout'),
            'pendientes' => (clone $mine)->where('payment_status', 'pendiente_comprobante')->count(),
            'aceptados' => (clone $mine)->whereIn('payment_status', ['confirmado_conductor', 'verificado_movilidad'])->count(),
            'disputa' => (clone $mine)->where('payment_status', 'en_disputa')->count(),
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

        $request->validate(['action' => 'sometimes|in:confirm,dispute']);
        if ($comp->payment_status !== 'pendiente_comprobante') {
            return response()->json(['message' => 'Este pago ya fue respondido o cerrado.'], 422);
        }

        $action = $request->input('action', 'confirm');
        if ($action === 'dispute') {
            $request->validate(['observation' => 'required|string|max:500']);
            $comp->update([
                'payment_status' => 'en_disputa',
                'payment_receipt_url' => 'DISPUTA: '.$request->input('observation'),
            ]);
        } else {
            $comp->update([
                'payment_status' => 'confirmado_conductor',
            ]);
        }

        return response()->json([
            'message' => 'Respuesta de pago registrada.',
            'compensation' => $comp->fresh('routeSheet.request'),
        ]);
    }
}
