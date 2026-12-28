<?php

namespace Domain\Workshop\Actions;

use Carbon\Carbon;
use Domain\Auth\Models\User;
use Domain\Workshop\Models\ActChecklistDetail;
use Domain\Workshop\Models\ChecklistInventoryComponent;
use Domain\Workshop\Models\DeliveryReceptionAct;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\IssueLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateDeliveryReceptionActAction
{
    /**
     * Ejecuta el registro de la inspección y aplica las reglas de despacho o derivación al taller.
     *
     * @throws ValidationException
     */
    public function execute(
        int $routeSheetId,
        int $mechanicOrGuardId,
        string $registrationType,
        string $fuelLevel,
        int $checkpointMileage,
        array $components
    ): DeliveryReceptionAct {
        return DB::transaction(function () use (
            $routeSheetId,
            $mechanicOrGuardId,
            $registrationType,
            $fuelLevel,
            $checkpointMileage,
            $components
        ) {
            // 1. Obtener la hoja de ruta
            $routeSheet = RouteSheet::query()->with('driver')->lockForUpdate()->findOrFail($routeSheetId);
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($routeSheet->vehicle_id);

            if ($registrationType === 'salida'
                && ($routeSheet->trip_status !== 'programado' || $routeSheet->driver_response !== 'aceptado')) {
                throw ValidationException::withMessages([
                    'route_sheet_id' => ['La salida requiere una asignación aceptada que aún no ha iniciado el viaje.'],
                ]);
            }

            // Al aceptar la asignación el vehículo queda 'en_viaje' (reservado); taller o baja bloquean la salida.
            if ($registrationType === 'salida' && in_array($vehicle->operational_status, ['en_taller', 'inactivo'], true)) {
                throw ValidationException::withMessages([
                    'route_sheet_id' => ["El vehículo está en estado '{$vehicle->operational_status}'. Debe cerrarse la orden de taller antes de despachar el viaje."],
                ]);
            }

            if ((int) $routeSheet->driver?->user_id === $mechanicOrGuardId) {
                throw ValidationException::withMessages([
                    'route_sheet_id' => ['El conductor asignado no puede firmar la inspección de su propio viaje.'],
                ]);
            }

            if ($registrationType === 'llegada'
                && ($routeSheet->trip_status !== 'en_ruta' || $routeSheet->driver_response !== 'aceptado')) {
                throw ValidationException::withMessages([
                    'route_sheet_id' => ['La llegada requiere un viaje aceptado y en curso.'],
                ]);
            }

            if ($registrationType === 'llegada'
                && $routeSheet->deliveryActs()->where('registration_type', 'llegada')->exists()) {
                throw ValidationException::withMessages([
                    'route_sheet_id' => ['La inspección de llegada ya fue registrada.'],
                ]);
            }

            // Validar kilometraje coherente
            if ($registrationType === 'salida' && $checkpointMileage < $vehicle->current_mileage) {
                throw ValidationException::withMessages([
                    'checkpoint_mileage' => ["El kilometraje de salida ({$checkpointMileage}) no puede ser menor al kilometraje actual del vehículo ({$vehicle->current_mileage})."],
                ]);
            }

            // Las paradas actualizan final_mileage: la llegada no puede quedar por debajo de la última lectura.
            $lastReading = max((int) $routeSheet->initial_mileage, (int) $routeSheet->final_mileage, (int) $vehicle->current_mileage);
            if ($registrationType === 'llegada' && $checkpointMileage < $lastReading) {
                throw ValidationException::withMessages([
                    'checkpoint_mileage' => ["El kilometraje de llegada ({$checkpointMileage}) no puede ser menor a la última lectura registrada ({$lastReading})."],
                ]);
            }

            // En la salida no se limita el salto: el kilometraje de flota puede estar desactualizado.
            if ($registrationType === 'llegada') {
                RouteSheet::assertPlausibleMileageJump($lastReading, $checkpointMileage);
            }

            // Solo un mecánico abre orden por aceite; otros firmantes guardan el acta sin orden.
            $oilDue = $vehicle->isOilChangeOverdue($checkpointMileage)
                && User::query()->find($mechanicOrGuardId)?->hasRole('mecanico');

            // 2. Crear acta de entrega/recepción
            $act = DeliveryReceptionAct::create([
                'route_sheet_id' => $routeSheetId,
                'mechanic_or_guard_id' => $mechanicOrGuardId,
                'registration_type' => $registrationType,
                'fuel_level' => $fuelLevel,
                'checkpoint_mileage' => $checkpointMileage,
                'general_observations' => null,
            ]);

            // 3. Registrar detalles y verificar estado "MALO"
            $hasMalo = false;
            $failedComponents = [];

            foreach ($components as $item) {
                ActChecklistDetail::create([
                    'act_id' => $act->id,
                    'component_id' => $item['id'],
                    'physical_condition' => $item['physical_condition'],
                ]);

                if ($item['physical_condition'] === 'MALO') {
                    $hasMalo = true;
                    $comp = ChecklistInventoryComponent::find($item['id']);
                    $failedComponents[] = $comp ? $comp->component_name : "Componente #{$item['id']}";
                }
            }

            // 4. Aplicar flujo según resultado del checklist
            if ($hasMalo) {
                // FLUJO DE EXCEPCIÓN DEL TALLER
                // Cambia el estado del vehículo a 'en_taller'
                $vehicle->update([
                    'operational_status' => 'en_taller',
                    'current_mileage' => $checkpointMileage, // actualiza el kilometraje reportado
                ]);

                // Inserta fila en libro_novedades (issue_logs)
                IssueLog::create([
                    'vehicle_id' => $vehicle->id,
                    'route_sheet_id' => $routeSheet->id,
                    'reporting_driver_id' => $routeSheet->driver->user_id,
                    'breakdown_date' => Carbon::today(),
                    'description' => "Novedad en inspección de {$registrationType}. Componentes defectuosos: ".implode(', ', $failedComponents),
                    'status' => 'pendiente',
                ]);

                // Bloquea el viaje manteniendo estado 'programado'
                if ($registrationType === 'salida') {
                    $routeSheet->update([
                        'trip_status' => 'programado',
                    ]);
                } else {
                    $routeSheet->update([
                        'final_mileage' => $checkpointMileage,
                        'trip_status' => 'pendiente_feedback',
                    ]);
                }
            } elseif ($oilDue) {
                // Cambio de aceite vencido: el mecánico abre la orden y el vehículo queda en taller (no en viaje).
                $vehicle->update(['current_mileage' => $checkpointMileage]);

                if ($registrationType === 'llegada') {
                    $routeSheet->update([
                        'final_mileage' => $checkpointMileage,
                        'trip_status' => 'pendiente_feedback',
                    ]);
                }

                app(CreateWorkOrderAction::class)->execute(
                    issueLogId: null,
                    vehicleId: $vehicle->id,
                    mechanicId: $mechanicOrGuardId,
                    supervisorId: (int) $routeSheet->transport_chief_id,
                    maintenanceType: 'cambio_aceite',
                    workDetails: "Cambio de aceite vencido en inspección de {$registrationType} (km {$checkpointMileage}).",
                    pendingRouteSheetId: $routeSheet->id,
                );
            } else {
                // CAMINO FELIZ
                if ($registrationType === 'salida') {
                    $routeSheet->update([
                        'initial_mileage' => $checkpointMileage,
                        'trip_status' => 'en_ruta',
                    ]);

                    $vehicle->update([
                        'operational_status' => 'en_viaje',
                        'current_mileage' => $checkpointMileage,
                    ]);
                } else {
                    // llegada sin novedades
                    $routeSheet->update([
                        'final_mileage' => $checkpointMileage,
                        'trip_status' => 'pendiente_feedback',
                    ]);

                    $vehicle->update([
                        'operational_status' => 'disponible',
                        'current_mileage' => $checkpointMileage,
                    ]);

                }
            }

            // Al registrar la llegada el conductor queda libre; la evaluación y la liquidación no lo bloquean.
            if ($registrationType === 'llegada' && $routeSheet->driver) {
                $routeSheet->driver->update(['is_available' => true]);
            }

            return $act;
        });
    }
}
