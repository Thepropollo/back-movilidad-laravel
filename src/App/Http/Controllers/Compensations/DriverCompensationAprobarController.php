<?php

namespace App\Http\Controllers\Compensations;

use App\Http\Controllers\Controller;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Trips\Models\RouteSheet;
use Domain\Solicitudes\Support\RequestWorkflow;
use Illuminate\Support\Facades\DB;

class DriverCompensationAprobarController extends Controller
{
    public function __invoke($hoja_ruta_id)
    {
        $hojaRutaId = (int) $hoja_ruta_id;

        $compensation = DriverCompensation::where('route_sheet_id', $hojaRutaId)->firstOrFail();
        $routeSheet = RouteSheet::with(['driver', 'vehicle'])->findOrFail($hojaRutaId);

        if ($routeSheet->trip_status !== 'pendiente_feedback') {
            return response()->json(['message' => 'Solo se cierran viajes con llegada registrada y aún no finalizados.'], 422);
        }
        if (! in_array($compensation->payment_status, ['pendiente_comprobante', 'confirmado_conductor'], true)) {
            return response()->json(['message' => $compensation->payment_status === 'en_disputa'
                ? 'El conductor disputó este pago. Cargue un nuevo comprobante antes de aprobar.'
                : 'Esta liquidación ya fue aprobada.'], 422);
        }

        DB::transaction(function () use ($compensation, $routeSheet) {
            // 1. Cambiar estado_pago = verificado_movilidad
            $compensation->update([
                'payment_status' => 'verificado_movilidad',
            ]);

            // 2. Mudar hojas_ruta.estado_viaje = finalizado
            $routeSheet->update([
                'trip_status' => 'finalizado',
            ]);

            // 3. Liberar al chofer
            $routeSheet->driver->update([
                'is_available' => true,
            ]);

            // 4. Liberar el vehículo de vuelta a patio
            $routeSheet->vehicle->update([
                'operational_status' => 'disponible',
            ]);
            // 5. Cerrar la solicitud: sin esto queda en "aprobada" para siempre.
            $mobilization = $routeSheet->request;
            RequestWorkflow::record($mobilization, 'finalizada', 'SECRETARIA_CIERRA', auth()->id());
            $mobilization->update(['status' => 'finalizada']);
        });

        return response()->json([
            'message' => 'Comisión liquidada y cerrada financieramente con éxito. El chofer está liberado.',
            'compensation' => $compensation->fresh(),
            'route_sheet' => $routeSheet->fresh(),
        ]);
    }
}
