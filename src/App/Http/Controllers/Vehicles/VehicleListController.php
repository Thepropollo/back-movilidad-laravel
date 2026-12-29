<?php

namespace App\Http\Controllers\Vehicles;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Domain\Compensations\Models\RateConfiguration;
use Domain\Trips\Support\ResourceAssignmentSummary;
use Domain\Vehicles\Models\Vehicle;
use Domain\Vehicles\Models\VehicleLegalDocument;
use Illuminate\Http\Request;

class VehicleListController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        if (! $user || ! $user->hasPermission('flota.gestionar')) {
            return $this->permissionDenied();
        }

        // Precio por galón según combustible; null si no hay tarifa o está suspendida.
        $prices = collect(['diesel', 'extra', 'super'])
            ->mapWithKeys(fn (string $fuel) => [$fuel => RateConfiguration::amount("precio_{$fuel}") ?: null]);

        $vehicles = Vehicle::with(['legalDocuments', 'consumptionCategory', 'routeSheets' => ResourceAssignmentSummary::relation()])->get()->map(function ($vehicle) use ($prices) {
            $oilChangeRequired = $vehicle->isOilChangeOverdue();

            $statusLabel = 'available';
            $statusDetails = 'Disponible';

            if ($vehicle->operational_status === 'en_viaje') {
                $statusLabel = 'on_trip';
                $statusDetails = $vehicle->routeSheets->contains('trip_status', 'en_ruta')
                    ? 'En ruta' : 'No disponible para una nueva asignación';
            } elseif ($vehicle->operational_status === 'en_taller') {
                $statusLabel = 'in_maintenance';
                $statusDetails = 'En taller / mantenimiento';
            } elseif ($vehicle->operational_status === 'inactivo') {
                $statusLabel = 'inactive';
                $statusDetails = 'Inactivo';
            } elseif ($oilChangeRequired) {
                $statusLabel = 'blocked_oil';
                $statusDetails = 'Bloqueado: requiere cambio de aceite';
            }

            $documents = collect([
                'permiso_circulacion',
                'revision_tecnica',
                'matricula',
            ])->mapWithKeys(function (string $type) use ($vehicle) {
                /** @var VehicleLegalDocument|null $document */
                $document = $vehicle->legalDocuments->firstWhere('document_type', $type);
                if (! $document || ! $document->expiration_date) {
                    return [$type => [
                        'issue_date' => $document?->issue_date,
                        'expiration_date' => $document?->expiration_date,
                        'status' => 'missing',
                    ]];
                }

                $expirationDate = Carbon::parse($document->expiration_date);
                $status = $expirationDate->lt(Carbon::today())
                    ? 'expired'
                    : ($expirationDate->lte(Carbon::today()->addDays(30)) ? 'expiring' : 'valid');

                return [$type => [
                    'issue_date' => $document->issue_date,
                    'expiration_date' => $document->expiration_date,
                    'status' => $status,
                ]];
            });

            $gallonsPer100Km = 100 / $vehicle->kmPerGallon();
            $price = $prices->get(strtolower((string) $vehicle->fuel_type));

            return [
                'active_assignments' => $vehicle->routeSheets->map(fn ($sheet) => ResourceAssignmentSummary::present($sheet))->values(),
                'id' => $vehicle->id,
                'plate' => $vehicle->plate,
                'registration_number' => $vehicle->registration_number,
                'brand' => $vehicle->brand,
                'model' => $vehicle->model,
                'year' => $vehicle->year,
                'color' => $vehicle->color,
                'fuel_type' => $vehicle->fuel_type,
                'seats' => $vehicle->seats,
                'consumption_category_id' => $vehicle->consumption_category_id,
                'consumption_category' => $vehicle->consumptionCategory?->name,
                'km_per_gallon' => $vehicle->kmPerGallon(),
                'gallons_per_100km' => round($gallonsPer100Km, 2),
                'cost_per_100km' => $price ? round($gallonsPer100Km * $price, 2) : null,
                'current_mileage' => $vehicle->current_mileage,
                'next_oil_change_mileage' => $vehicle->next_oil_change_mileage,
                'operational_status' => $vehicle->operational_status,
                'status_label' => $statusLabel,
                'status_details' => $statusDetails,
                'is_selectable' => ($vehicle->operational_status === 'disponible' && ! $oilChangeRequired),
                'documents' => $documents,
            ];
        });

        return response()->json($vehicles);
    }
}
