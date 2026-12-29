<?php

namespace App\Http\Controllers\Trips;

use App\Http\Controllers\Controller;
use Domain\Compensations\Support\PaymentStatus;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\Request;

class TeacherRouteSheetsController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        // Hojas pendientes de liquidar: 'pendiente_feedback' con pago sin comprobar o en disputa, o
        // 'finalizado' sin compensación (cierre administrativo sin evaluación, aún sin haberes).
        $sheets = RouteSheet::with(['vehicle', 'driver.user', 'request.requester:id,first_name,last_name', 'compensation'])
            ->when(! $user->hasRole('secretaria'), fn ($q) => $q->whereHas('request', function ($query) use ($user) {
                $query->where('requester_id', $user->id);
            }))
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->where('trip_status', 'pendiente_feedback')
                        ->where(function ($q) {
                            $q->whereDoesntHave('compensation')
                                ->orWhereHas('compensation', fn ($q) => $q->whereIn('payment_status', [
                                    PaymentStatus::PENDIENTE_COMPROBANTE,
                                    PaymentStatus::EN_DISPUTA,
                                    PaymentStatus::CONFIRMADO_CONDUCTOR,
                                ]));
                        });
                })->orWhere(function ($q) {
                    $q->where('trip_status', 'finalizado')
                        ->whereDoesntHave('compensation');
                });
            })
            ->get();

        return response()->json($sheets);
    }
}
