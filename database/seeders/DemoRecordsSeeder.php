<?php

namespace Database\Seeders;

use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Domain\Fuel\Actions\CreateFuelOrderAction;
use Domain\Fuel\Models\ServiceStation;
use Domain\Solicitudes\Actions\CreateMobilizationRequestAction;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Actions\RecordTripEvaluationAction;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Actions\CloseWorkOrderAction;
use Domain\Workshop\Actions\CreateWorkOrderAction;
use Domain\Workshop\Actions\ReportVehicleIssueAction;
use Domain\Workshop\Models\SupplyInventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Recent demo records for every flow, added next to whatever is already stored.
 * Local and test use only, never on deploy. Runs once: the first DMO vehicle marks it as done.
 * Uses its own vehicles and drivers so it does not collide with existing trips.
 */
class DemoRecordsSeeder extends OperacionDiciembreSeeder
{
    private const MARKER_PLATE = 'DMO-1001';

    /** @var array<string, string> blocks that could not be created */
    public array $failed = [];

    public function run(): void
    {
        if (! Vehicle::withoutGlobalScopes()->where('plate', self::MARKER_PLATE)->exists()) {
            $this->records();
        }

        $this->block('datos para documentos', fn () => $this->documentData());
    }

    private function records(): void
    {

        if (! $this->block('base', fn () => $this->base())) {
            return;
        }

        $this->block('solicitudes', fn () => $this->solicitudes());
        $this->block('taller', fn () => $this->taller());
        $this->block('viaje finalizado', fn () => $this->viajeFinalizado());
        $this->block('viaje sin evaluar', fn () => $this->viajeSinEvaluar());
        $this->block('viaje en ruta', fn () => $this->viajeEnRuta());
        $this->block('viaje por aceptar', fn () => $this->viajePorAceptar());
    }

    /** Fills only the blanks the mobilization order and route sheet require on demo data. */
    private function documentData(): void
    {
        $requests = MobilizationRequest::whereHas('routeSheet.vehicle', fn ($q) => $q->where('plate', 'like', 'DMO-%'))->get();

        foreach ($requests as $request) {
            $request->forceFill([
                'communication_number' => $request->communication_number ?: sprintf('ULEAM-DEMO-%04d', $request->id),
                'academic_program' => $request->academic_program ?: 'Tecnologías de la Información',
                'public_servants_count' => $request->public_servants_count ?? 1,
            ])->save();
        }

        User::whereIn('id', $requests->pluck('requester_id'))->whereNull('job_title')->update(['job_title' => 'Docente titular']);
    }

    /** A failed block is rolled back and reported; it must never abort the container start. */
    private function block(string $name, callable $work): bool
    {
        try {
            DB::transaction($work);

            return true;
        } catch (Throwable $e) {
            $this->failed[$name] = $e->getMessage();
            report($e);

            return false;
        }
    }

    private function day(int $offset): string
    {
        return now()->addDays($offset)->toDateString();
    }

    private function base(): void
    {
        $this->seedCatalogos();

        foreach (['secretaria', 'mecanico', 'docente', 'docente2', 'docente3', 'conductor1', 'estudiante2', 'estudiante3'] as $key) {
            $this->users[$key] = User::where('email', "{$key}@uleam.edu.ec")->firstOrFail();
        }

        $role = Role::where('name', 'conductor')->firstOrFail();
        foreach (['conductor4' => ['1399000301', 'Fabián'], 'conductor5' => ['1399000302', 'Gabriela']] as $key => [$nationalId, $first]) {
            $user = User::firstOrCreate(['email' => "{$key}@uleam.edu.ec"], [
                'national_id' => $nationalId,
                'first_name' => $first,
                'last_name' => 'Delgado (Conductor)',
                'password' => Hash::make('password'),
                'faculty_institution' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD',
                'role_id' => $role->id,
            ]);
            $user->syncRoleNames(['conductor'], 'conductor');
            $this->seedConductor($user, false);
            $this->users[$key] = $user;
        }

        $fleet = [
            self::MARKER_PLATE => ['Toyota', 'Hilux', 30000],
            'DMO-1002' => ['Chevrolet', 'D-Max', 41000],
            'DMO-1003' => ['Kia', 'Carnival', 15000],
            'DMO-1004' => ['Hyundai', 'H1', 52000],
            'DMO-1005' => ['Mazda', 'BT-50', 8000],
        ];
        foreach ($fleet as $plate => [$brand, $model, $mileage]) {
            $vehicle = Vehicle::create([
                'plate' => $plate,
                'brand' => $brand,
                'model' => $model,
                'year' => 2024,
                'color' => 'Blanco',
                'fuel_type' => 'diesel',
                'seats' => 5,
                'current_mileage' => $mileage,
                'next_oil_change_mileage' => $mileage + 5000,
                'operational_status' => 'disponible',
                'registration_number' => "MT-{$plate}",
            ]);
            $this->seedDocumentosVigentes($vehicle);
            $this->vehicles[$plate] = $vehicle;
        }
    }

    private function solicitudes(): void
    {
        $create = app(CreateMobilizationRequestAction::class);
        $secretaria = $this->users['secretaria'];

        $this->solicitud($create, $this->users['docente2'], 'interna', 'PORTOVIEJO', 'Entrega de informes de vinculación', $this->day(2), '07:30', $this->day(2), '16:00', 1);

        $authorized = $this->solicitud($create, $this->users['docente3'], 'interna', 'CHONE', 'Visita técnica a laboratorios', $this->day(3), '08:00', $this->day(3), '17:00', 1);
        $this->autorizarSecretaria($authorized, $secretaria, 'Autorizada por Secretaría.');

        $external = $this->solicitud($create, $this->users['docente'], 'externa', 'GUAYAQUIL', 'Feria de ciencia y tecnología', $this->day(5), '06:00', $this->day(6), '18:00', 2);
        $this->autorizarSecretaria($external, $secretaria, 'Autorizada por Secretaría. Pasa a Gerencia.');
    }

    private function taller(): void
    {
        $open = app(CreateWorkOrderAction::class);
        $mechanic = $this->users['mecanico']->id;
        $supervisor = $this->users['secretaria']->id;

        $oil = $open->execute(
            issueLogId: null,
            vehicleId: $this->vehicles['DMO-1005']->id,
            mechanicId: $mechanic,
            supervisorId: $supervisor,
            maintenanceType: 'cambio_aceite',
            workDetails: 'Cambio de aceite preventivo.'
        );
        $supply = SupplyInventory::where('current_stock', '>=', 1)->firstOrFail();
        app(CloseWorkOrderAction::class)->execute($oil->id, [['id' => $supply->id, 'quantity' => 1]], 'Aceite cambiado. Sin novedades.', $mechanic);

        $open->execute(
            issueLogId: null,
            vehicleId: $this->vehicles['DMO-1005']->id,
            mechanicId: $mechanic,
            supervisorId: $supervisor,
            maintenanceType: 'correctivo',
            workDetails: 'Revisión del sistema de frenos.'
        );
    }

    private function viajeFinalizado(): void
    {
        $request = $this->solicitudAsignable('interna', 'PORTOVIEJO', 'Taller con la comunidad', $this->day(-4), '07:00', $this->day(-3), '17:00', 2, $this->users['docente'], $this->users['secretaria']);
        $sheet = $this->emitirYAceptar($request, self::MARKER_PLATE, 'conductor4');
        $this->invitarYAceptar($request, 'estudiante2');
        $this->salida($sheet, 30000, 'FULL');
        $this->llegada($sheet, 30300, 'FULL');
        app(RecordTripEvaluationAction::class)->execute($sheet->id, $this->users['estudiante2']->id, 5, 5, 'Viaje puntual y vehículo en buen estado.');
        $this->liquidarYVerificar($sheet, 'COMP-DEMO-0001');

        $sheet->update(['trip_status' => 'finalizado']);
        $sheet->driver->update(['is_available' => true]);
        $sheet->vehicle->update(['operational_status' => 'disponible']);
        $request->update(['status' => 'finalizada']);
    }

    private function viajeSinEvaluar(): void
    {
        $request = $this->solicitudAsignable('interna', 'MONTECRISTI', 'Reunión de convenio', $this->day(-1), '08:00', $this->day(-1), '13:00', 1, $this->users['docente2'], $this->users['secretaria']);
        $sheet = $this->emitirYAceptar($request, 'DMO-1002', 'conductor5');
        $this->invitarYAceptar($request, 'estudiante2');
        $this->salida($sheet, 41000, 'FULL');
        $this->llegada($sheet, 41150, 'FULL');
    }

    private function viajeEnRuta(): void
    {
        $request = $this->solicitudAsignable('interna', 'JIPIJAPA', 'Seguimiento a prácticas en curso', $this->day(0), '07:00', $this->day(0), '18:00', 1, $this->users['docente3'], $this->users['secretaria']);
        $sheet = $this->emitirYAceptar($request, 'DMO-1003', 'conductor4');
        $this->invitarYAceptar($request, 'estudiante3');
        $this->salida($sheet, 15000, 'FULL');
        app(CreateFuelOrderAction::class)->execute(
            $sheet->id,
            ServiceStation::where('active_agreement', true)->firstOrFail()->id,
            $this->users['secretaria']->id,
        );
        app(ReportVehicleIssueAction::class)->execute(
            userId: $this->users['conductor4']->id,
            vehicleId: $this->vehicles['DMO-1003']->id,
            routeSheetId: $sheet->id,
            description: 'Ruido en la suspensión delantera.',
            city: 'MANTA',
            issueType: null,
            breakdownDate: $this->day(0)
        );
    }

    private function viajePorAceptar(): void
    {
        $request = $this->solicitudAsignable('interna', 'BAHÍA DE CARÁQUEZ', 'Jornada académica', $this->day(4), '07:00', $this->day(4), '17:00', 1, $this->users['docente'], $this->users['secretaria']);
        $this->emitirYAceptar($request, 'DMO-1004', 'conductor1')->update(['driver_response' => 'pendiente', 'driver_responded_at' => null]);
    }
}
