<?php

namespace Domain\Trips\Actions;

use Domain\Auth\Models\SystemLog;
use Domain\Solicitudes\Support\RequestWorkflow;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Cierre administrativo de una hoja atascada en pendiente_feedback (sin evaluación ni liquidación). */
class CloseStuckRouteSheetAction
{
    public function execute(int $routeSheetId, string $motivo, int $actorId, ?string $ipAddress = null): RouteSheet
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 10) {
            throw ValidationException::withMessages([
                'motivo' => ['El motivo debe tener al menos 10 caracteres.'],
            ]);
        }

        return DB::transaction(function () use ($routeSheetId, $motivo, $actorId, $ipAddress) {
            $routeSheet = RouteSheet::query()
                ->with(['request', 'vehicle', 'driver'])
                ->lockForUpdate()
                ->findOrFail($routeSheetId);

            if ($routeSheet->trip_status !== 'pendiente_feedback') {
                throw ValidationException::withMessages([
                    'hoja_ruta_id' => ['Solo se puede cerrar administrativamente una hoja pendiente de retroalimentación.'],
                ]);
            }

            $routeSheet->update(['trip_status' => 'finalizado']);

            $hasOtherActive = fn (string $column, int $id) => RouteSheet::query()
                ->where($column, $id)
                ->whereIn('trip_status', ['programado', 'en_ruta', 'pendiente_feedback'])
                ->where('id', '!=', $routeSheet->id)
                ->exists();

            if (! $hasOtherActive('vehicle_id', $routeSheet->vehicle_id)) {
                $routeSheet->vehicle->update(['operational_status' => 'disponible']);
            }
            if (! $hasOtherActive('driver_id', $routeSheet->driver_id)) {
                $routeSheet->driver->update(['is_available' => true]);
            }

            if ($routeSheet->request) {
                RequestWorkflow::record(
                    $routeSheet->request,
                    $routeSheet->request->status,
                    'CIERRE_ADMINISTRATIVO_HOJA',
                    $actorId,
                    $motivo
                );
            }

            SystemLog::create([
                'user_id' => $actorId,
                'action' => 'HOJA_CERRADA_ADMINISTRATIVAMENTE',
                'affected_table' => 'route_sheets',
                'record_id' => $routeSheet->id,
                'ip_address' => $ipAddress,
            ]);

            return $routeSheet->fresh();
        });
    }
}
