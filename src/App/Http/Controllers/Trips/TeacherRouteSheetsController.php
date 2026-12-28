<?php

namespace App\Http\Controllers\Trips;

use App\Http\Controllers\Controller;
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

        // Obtener hojas de ruta en estado 'pendiente_feedback'
        // donde el docente solicitante es el usuario autenticado
        // y el estado del pago no está aún verificado
        $sheets = RouteSheet::with(['vehicle', 'driver.user', 'request.requester:id,first_name,last_name', 'compensation'])
            ->where('trip_status', 'pendiente_feedback')
            ->when(! $user->hasRole('secretaria'), fn ($q) => $q->whereHas('request', function ($query) use ($user) {
                $query->where('requester_id', $user->id);
            }))
            ->where(function ($query) {
                $query->whereDoesntHave('compensation')
                    ->orWhereHas('compensation', function ($q) {
                        $q->whereIn('payment_status', ['pendiente_comprobante', 'en_disputa', 'confirmado_conductor']);
                    });
            })
            ->get();

        return response()->json($sheets);
    }
}
