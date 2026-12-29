<?php

namespace App\Http\Controllers\Compensations;

use App\Http\Controllers\Controller;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Compensations\Support\PaymentStatus;
use Domain\Trips\Models\RouteSheet;
use Domain\Solicitudes\Support\RequestWorkflow;
use Domain\Workshop\Models\IssueLog;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class DriverCompensationAprobarController extends Controller
{
    public function __invoke($hoja_ruta_id)
    {
        $hojaRutaId = (int) $hoja_ruta_id;

        return DB::transaction(fn () => $this->aprobar($hojaRutaId));
    }

    private function aprobar(int $hojaRutaId): JsonResponse
    {
        // Bloqueo de la hoja y luego de la compensación: el segundo aprobador espera y ve el estado ya cerrado.
        $routeSheet = RouteSheet::with(['driver', 'vehicle', 'request'])->lockForUpdate()->findOrFail($hojaRutaId);
        $compensation = DriverCompensation::where('route_sheet_id', $hojaRutaId)->lockForUpdate()->first();
        if (! $compensation) {
            return response()->json(['message' => 'Esta hoja no tiene liquidación registrada para aprobar.'], 422);
        }
        if ($compensation->payment_status === PaymentStatus::VERIFICADO_MOVILIDAD) {
            return response()->json(['message' => 'Esta liquidación ya fue aprobada.'], 409);
        }

        if ($error = $this->errorDeEstado($routeSheet, $compensation)) {
            return $error;
        }

        $this->cerrarHoja($routeSheet, $compensation);

        return response()->json([
            'message' => 'Comisión liquidada y cerrada financieramente con éxito. El chofer está liberado.',
            'compensation' => $compensation->fresh(),
            'route_sheet' => $routeSheet->fresh(),
        ]);
    }

    private function errorDeEstado(RouteSheet $routeSheet, DriverCompensation $compensation): ?JsonResponse
    {
        // Hoja cerrada administrativamente (finalizado) con comisión ya cargada: también se aprueba.
        $aprobable = [PaymentStatus::PENDIENTE_COMPROBANTE, PaymentStatus::CONFIRMADO_CONDUCTOR];
        $closedWithPayment = $routeSheet->trip_status === 'finalizado'
            && in_array($compensation->payment_status, $aprobable, true);
        if ($routeSheet->trip_status !== 'pendiente_feedback' && ! $closedWithPayment) {
            return response()->json(['message' => 'Solo se cierran viajes con llegada registrada y aún no finalizados.'], 422);
        }
        if (! in_array($compensation->payment_status, $aprobable, true)) {
            return response()->json(['message' => $compensation->payment_status === PaymentStatus::EN_DISPUTA
                ? 'El conductor disputó este pago. Cargue un nuevo comprobante antes de aprobar.'
                : 'Esta liquidación ya fue aprobada.'], 422);
        }

        return null;
    }

    private function cerrarHoja(RouteSheet $routeSheet, DriverCompensation $compensation): void
    {
        // 1. Cambiar estado_pago = verificado_movilidad
        $compensation->update([
            'payment_status' => PaymentStatus::VERIFICADO_MOVILIDAD,
        ]);

        // 2. Mudar hojas_ruta.estado_viaje = finalizado (no-op si ya lo estaba)
        $routeSheet->update([
            'trip_status' => 'finalizado',
        ]);

        // Solo liberar si el chofer/vehículo no tienen otra hoja activa.
        $otherActive = fn ($column, $id) => RouteSheet::query()
            ->where($column, $id)
            ->whereIn('trip_status', ['programado', 'en_ruta', 'pendiente_feedback'])
            ->where('id', '!=', $routeSheet->id)
            ->exists();

        // 3. Liberar al chofer
        if (! $otherActive('driver_id', $routeSheet->driver_id)) {
            $routeSheet->driver->update([
                'is_available' => true,
            ]);
        }

        // 4. Liberar el vehículo solo si no tiene otra hoja, OT abierta ni novedad pendiente/en revisión.
        $vehicle = $routeSheet->vehicle;
        $hasWorkshopBlock = $vehicle && (
            WorkshopWorkOrder::where('vehicle_id', $vehicle->id)->whereNull('exit_date')->exists()
            || IssueLog::where('vehicle_id', $vehicle->id)->whereIn('status', ['pendiente', 'en_revision'])->exists()
        );
        if ($vehicle && $vehicle->operational_status === 'en_viaje' && ! $otherActive('vehicle_id', $routeSheet->vehicle_id) && ! $hasWorkshopBlock) {
            $vehicle->update([
                'operational_status' => 'disponible',
            ]);
        }
        // 5. Cerrar la solicitud: sin esto queda en "aprobada" para siempre.
        $mobilization = $routeSheet->request;
        RequestWorkflow::record($mobilization, 'finalizada', 'SECRETARIA_CIERRA', auth()->id());
        $mobilization->update(['status' => 'finalizada']);
    }
}
