<?php

namespace Database\Seeders;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\DriverLicense;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Domain\Compensations\Actions\CalculateDriverCompensationAction;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Compensations\Models\RateConfiguration;
use Domain\Fuel\Actions\CreateFuelOrderAction;
use Domain\Fuel\Models\ServiceStation;
use Domain\Solicitudes\Actions\CreateMobilizationRequestAction;
use Domain\Solicitudes\DataTransferObjects\MobilizationRequestData;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Models\PassengerManifest;
use Domain\Solicitudes\Support\RequestWorkflow;
use Domain\Trips\Actions\CreateRouteSheetAction;
use Domain\Trips\Actions\RecordTripEvaluationAction;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Domain\Vehicles\Models\VehicleLegalDocument;
use Domain\Workshop\Actions\CloseWorkOrderAction;
use Domain\Workshop\Actions\CreateDeliveryReceptionActAction;
use Domain\Workshop\Actions\CreateWorkOrderAction;
use Domain\Workshop\Actions\RegisterDeliveryArrivalAction;
use Domain\Workshop\Models\ChecklistInventoryComponent;
use Domain\Workshop\Models\SupplyInventory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Operación de diciembre de 2026 (fecha de referencia: 25/12/2026).
 *
 * Todo se crea con las acciones de dominio o con las mismas transiciones que hacen los controladores,
 * así cada registro queda en el estado que la app le daría en el uso real.
 * Idempotente con migrate:fresh --seed. Contraseña de todas las cuentas: "password".
 *
 * Estados resultantes:
 *  - Hoja #1 (21–23/12) finalizada: viaje completo con pasajera evaluada y liquidación verificada.
 *  - Hoja #2 (25/12) en ruta: salida registrada y combustible emitido.
 *  - Hoja #3 (24/12) atascada en pendiente_feedback: llegada sin evaluación ni liquidación.
 *  - Solicitudes: pendiente de Secretaría, autorizada para asignar y externa pendiente de Gerencia.
 *  - Taller: cambio de aceite vencido en MBA-5678, correctivo abierto en MBA-9012, historial de aceite cerrado en MBA-2468.
 */
class OperacionDiciembreSeeder extends Seeder
{
    /** @var array<string, User> */
    protected array $users = [];

    /** @var array<string, Vehicle> */
    protected array $vehicles = [];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('OperacionDiciembreSeeder contiene cuentas de prueba; no debe ejecutarse en producción.');
        }

        $this->seedRoles();
        $this->call(PermissionSeeder::class);
        $this->seedUsers();
        $this->call(DemoAccountsSeeder::class);
        $this->seedCatalogos();
        $this->seedVehiculos();
        $this->seedTaller();
        $this->seedSolicitudes();
        $this->seedViajeFinalizado();
        $this->seedViajeEnRuta();
        $this->seedViajeAtascado();
    }

    protected function seedRoles(): void
    {
        foreach (['administrador', 'secretaria', 'conductor', 'mecanico', 'electricista', 'docente', 'gerencia_administrativa', 'estudiante'] as $name) {
            Role::firstOrCreate(['name' => $name], ['description' => $name]);
        }
    }

    protected function seedUsers(): void
    {
        $password = Hash::make('password');
        $people = [
            'admin' => ['admin@uleam.edu.ec', '1399000201', 'Administrador', 'Sistema (Administrador)', 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'administrador'],
            'secretaria' => ['secretaria@uleam.edu.ec', '1399000002', 'Ricardo Andrés', 'Loor (Secretaría)', 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'secretaria'],
            'gerencia' => ['gerencia@uleam.edu.ec', '1399000003', 'Martha Sofía', 'Mendoza (Gerencia Administrativa)', 'GERENCIA ADMINISTRATIVA', 'gerencia_administrativa'],
            'docente' => ['docente@uleam.edu.ec', '1399000001', 'Juan Carlos', 'Pérez (Docente)', 'FACULTAD DE CIENCIAS INFORMATICAS', 'docente'],
            'mecanico' => ['mecanico@uleam.edu.ec', '1344444444', 'Andrés', 'Cedeño (Mecánico)', 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'mecanico'],
            'conductor1' => ['conductor1@uleam.edu.ec', '1399000004', 'Luis Alberto', 'Moreira (Conductor)', 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'conductor'],
            'conductor2' => ['conductor2@uleam.edu.ec', '1399000107', 'Miguel Ángel', 'Santos (Conductor)', 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'conductor'],
            'conductor3' => ['conductor3@uleam.edu.ec', '1399000108', 'Rosa Isabel', 'Chávez (Conductora)', 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'conductor'],
            'chofer2' => ['chofer2@test.com', '1322222222', 'Carlos Andrés', 'Vera (Conductor Inhabilitado)', 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'conductor'],
            'estudiante2' => ['estudiante2@uleam.edu.ec', '1399000113', 'Andrea Sofía', 'Loor (Estudiante)', 'FACULTAD DE CIENCIAS DE LA EDUCACIÓN', 'estudiante'],
            'estudiante3' => ['estudiante3@uleam.edu.ec', '1399000114', 'Kevin Alexander', 'Zambrano (Estudiante)', 'FACULTAD DE INGENIERÍA', 'estudiante'],
            'mecanico2' => ['mecanico2@uleam.edu.ec', '1344444445', 'Javier', 'Mora (Mecánico)', 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'mecanico'],
            'electricista' => ['electricista@uleam.edu.ec', '1344444446', 'Hernán', 'Bravo (Electricista)', 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'electricista'],
            // Cuentas de compatibilidad con pruebas automáticas existentes (varios roles en una sola cuenta).
            'dual' => ['conductor.mecanico@uleam.edu.ec', '1333333333', 'Pedro', 'Zambrano (Conductor+Mecánico)', 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'conductor', ['conductor', 'mecanico']],
            'decano' => ['decano@uleam.edu.ec', '1355555555', 'Ana', 'Vera (Docente + Facultad)', 'FACULTAD DE CIENCIAS INFORMATICAS', 'docente', ['docente', 'responsable_facultad']],
            'estudiante1' => ['e1314433382@live.uleam.edu.ec', '1399000008', 'Jean Pierre', 'Mendoza (Estudiante)', 'FACULTAD DE CIENCIAS INFORMATICAS', 'estudiante'],
        ];

        foreach ($people as $key => $persona) {
            [$email, $nationalId, $first, $last, $faculty, $roleName] = $persona;
            $roles = $persona[6] ?? [$roleName];
            $role = Role::where('name', $roleName)->firstOrFail();
            $user = User::firstOrCreate(
                ['email' => $email],
                [
                    'national_id' => $nationalId,
                    'first_name' => $first,
                    'last_name' => $last,
                    'password' => $password,
                    'faculty_institution' => $faculty,
                    'role_id' => $role->id,
                ]
            );
            $user->syncRoleNames($roles, $roleName);
            $this->users[$key] = $user;

            if (in_array('conductor', $roles, true)) {
                // chofer2 tiene la licencia caducada: queda inhabilitado para asignaciones.
                $this->seedConductor($user, $key === 'chofer2');
            }
        }
    }

    protected function seedConductor(User $user, bool $licenciaCaducada): void
    {
        $driver = Driver::firstOrCreate(
            ['user_id' => $user->id],
            ['contract_type' => 'nombramiento', 'is_available' => true]
        );
        DriverLicense::firstOrCreate(
            ['driver_id' => $driver->id],
            [
                'license_type' => $licenciaCaducada ? 'C' : 'E',
                'current_points' => $licenciaCaducada ? 15 : 30,
                'expiration_date' => $licenciaCaducada ? '2026-12-20' : '2030-12-31',
            ]
        );
    }

    protected function seedCatalogos(): void
    {
        $tarifas = [
            'viatico_diario' => 80.00,
            'alojamiento_diario' => 45.00,
            'alimentacion_diaria' => 35.00,
            'extra_50' => 5.00,
            'extra_100' => 7.50,
            'precio_diesel' => 1.80,
            'precio_extra' => 2.40,
            'precio_super' => 4.00,
        ];
        foreach ($tarifas as $key => $value) {
            RateConfiguration::firstOrCreate(['rate_key' => $key], ['rate_value' => $value]);
        }

        foreach (['Luces Delanteras y Traseras', 'Extintor de Incendios', 'Botiquín de Primeros Auxilios', 'Cinturones de Seguridad', 'Neumático de Repuesto'] as $name) {
            ChecklistInventoryComponent::firstOrCreate(['component_name' => $name], ['category' => 'Seguridad']);
        }

        foreach (['Aceite Motor 15W40' => ['Galón', 50], 'Filtro de Aceite Hilux' => ['Unidad', 12]] as $name => [$unidad, $stock]) {
            SupplyInventory::firstOrCreate(['supply_name' => $name], ['current_stock' => $stock, 'measurement_unit' => $unidad]);
        }

        ServiceStation::firstOrCreate(
            ['ruc' => '1301234567001'],
            ['commercial_name' => 'Gasolinera Primax Tarqui', 'address' => 'Av. 108 y Calle 101, Manta', 'active_agreement' => true]
        );
    }

    protected function seedVehiculos(): void
    {
        $flota = [
            'MBA-1234' => ['Toyota', 'Hilux', 2022, 'Plateado', 5, 44000, 50000, 'MT-2026-001'],
            'MBA-5678' => ['Chevrolet', 'D-Max', 2021, 'Blanco', 5, 80200, 80000, 'MT-2026-002'],
            'MBA-2468' => ['Kia', 'Carnival', 2023, 'Azul', 8, 12000, 20000, 'MT-2026-003'],
            'MBA-9012' => ['Hyundai', 'H1', 2020, 'Gris', 12, 60000, 65000, 'MT-2026-004'],
            // Unidad libre sin viajes ni taller: asignable en escenarios que requieren un vehículo disponible.
            'MBA-3579' => ['Toyota', 'Corolla Cross', 2024, 'Blanco', 5, 40000, 50000, 'MT-2026-005'],
        ];

        foreach ($flota as $placa => [$marca, $modelo, $anio, $color, $asientos, $km, $proximoAceite, $matricula]) {
            $vehicle = Vehicle::firstOrCreate(
                ['plate' => $placa],
                [
                    'brand' => $marca,
                    'model' => $modelo,
                    'year' => $anio,
                    'color' => $color,
                    'fuel_type' => 'diesel',
                    'seats' => $asientos,
                    'current_mileage' => $km,
                    'next_oil_change_mileage' => $proximoAceite,
                    'operational_status' => 'disponible',
                    'registration_number' => $matricula,
                ]
            );
            $this->seedDocumentosVigentes($vehicle);
            $this->vehicles[$placa] = $vehicle;
        }
    }

    /** Los tres documentos legales vigentes hasta 30/06/2027: ninguna unidad queda bloqueada por documentos. */
    protected function seedDocumentosVigentes(Vehicle $vehicle): void
    {
        foreach (['permiso_circulacion', 'revision_tecnica', 'matricula'] as $tipo) {
            VehicleLegalDocument::firstOrCreate(
                ['vehicle_id' => $vehicle->id, 'document_type' => $tipo],
                ['issue_date' => '2026-01-15', 'expiration_date' => '2027-06-30']
            );
        }
    }

    /**
     * Taller: un cambio de aceite cerrado (MBA-2468), un correctivo abierto (MBA-9012) y un cambio vencido abierto (MBA-5678).
     */
    protected function seedTaller(): void
    {
        $crear = app(CreateWorkOrderAction::class);
        $cerrar = app(CloseWorkOrderAction::class);
        $mecanico = $this->users['mecanico'];
        $secretaria = $this->users['secretaria'];

        $aceiteCerrado = $crear->execute(
            issueLogId: null,
            vehicleId: $this->vehicles['MBA-2468']->id,
            mechanicId: $mecanico->id,
            supervisorId: $secretaria->id,
            maintenanceType: 'cambio_aceite',
            workDetails: 'Cambio de aceite preventivo a 12000 km.'
        );
        $cerrar->execute($aceiteCerrado->id, [], 'Aceite y filtro cambiados. Sin novedades.', $mecanico->id);

        $crear->execute(
            issueLogId: null,
            vehicleId: $this->vehicles['MBA-5678']->id,
            mechanicId: $mecanico->id,
            supervisorId: $secretaria->id,
            maintenanceType: 'cambio_aceite',
            workDetails: 'Cambio de aceite por kilometraje vencido (80200 km, límite 80000 km).'
        );

        $crear->execute(
            issueLogId: null,
            vehicleId: $this->vehicles['MBA-9012']->id,
            mechanicId: $mecanico->id,
            supervisorId: $secretaria->id,
            maintenanceType: 'correctivo',
            workDetails: 'Revisión del sistema de frenos reportada en patio.'
        );
    }

    /**
     * Solicitudes en estados de Secretaría y Gerencia, sin hoja de ruta.
     */
    protected function seedSolicitudes(): void
    {
        $crear = app(CreateMobilizationRequestAction::class);
        $docente = $this->users['docente'];
        $secretaria = $this->users['secretaria'];

        // Interna pendiente de Secretaría.
        $this->solicitud($crear, $docente, 'interna', 'PORTOVIEJO', 'Reunión de coordinación con la Dirección Provincial', '2026-12-28', '07:30', '2026-12-28', '16:00', 1);

        // Interna autorizada y lista para asignar.
        $autorizada = $this->solicitud($crear, $docente, 'interna', 'JIPIJAPA', 'Visita de seguimiento a prácticas pre-profesionales', '2026-12-29', '08:00', '2026-12-29', '17:00', 1);
        $this->autorizarSecretaria($autorizada, $secretaria, 'Autorizada por Secretaría.');

        // Externa autorizada por Secretaría y pendiente de Gerencia.
        $externa = $this->solicitud($crear, $docente, 'externa', 'QUITO', 'Congreso Académico de TI', '2026-12-30', '06:00', '2026-12-31', '18:00', 2);
        $this->autorizarSecretaria($externa, $secretaria, 'Autorizada por Secretaría. Pasa a Gerencia.');
    }

    /**
     * Viaje completo: asignado, aceptado, salida, llegada, pasajera evaluada, liquidación verificada y hoja finalizada.
     */
    protected function seedViajeFinalizado(): void
    {
        $solicitud = $this->solicitudAsignable(
            'interna', 'PORTOVIEJO', 'Taller de vinculación con la comunidad', '2026-12-21', '07:00', '2026-12-23', '17:00', 3,
            $this->users['docente'], $this->users['secretaria']
        );

        $sheet = $this->emitirYAceptar($solicitud, 'MBA-1234', 'conductor1');
        $this->invitarYAceptar($solicitud, 'estudiante2');

        $this->salida($sheet, 44000, 'FULL');
        $this->llegada($sheet, 44300, 'FULL');

        app(RecordTripEvaluationAction::class)->execute($sheet->id, $this->users['estudiante2']->id, 5, 5, 'Viaje puntual y vehículo en buen estado.');

        $this->liquidarYVerificar($sheet, 'COMP-DIC-0001');

        $sheet->update(['trip_status' => 'finalizado']);
        $sheet->driver->update(['is_available' => true]);
        $sheet->vehicle->update(['operational_status' => 'disponible']);
        $solicitud->update(['status' => 'finalizada']);
    }

    /**
     * Viaje en curso hoy: salida registrada, combustible emitido y pasajera aceptada.
     */
    protected function seedViajeEnRuta(): void
    {
        $solicitud = $this->solicitudAsignable(
            'interna', 'JIPIJAPA', 'Visita de seguimiento a prácticas pre-profesionales en curso', '2026-12-25', '07:00', '2026-12-25', '15:00', 1,
            $this->users['docente'], $this->users['secretaria']
        );

        $sheet = $this->emitirYAceptar($solicitud, 'MBA-2468', 'conductor2');
        $this->invitarYAceptar($solicitud, 'estudiante3');

        $this->salida($sheet, 12000, 'FULL');

        app(CreateFuelOrderAction::class)->execute(
            $sheet->id,
            ServiceStation::where('ruc', '1301234567001')->firstOrFail()->id,
            $this->users['secretaria']->id,
        );
    }

    /**
     * Llegada registrada sin evaluación: queda atascada en pendiente_feedback para probar el cierre administrativo.
     */
    protected function seedViajeAtascado(): void
    {
        $solicitud = $this->solicitudAsignable(
            'interna', 'PORTOVIEJO', 'Reunión de evaluación de convenio', '2026-12-24', '08:00', '2026-12-24', '13:00', 1,
            $this->users['docente'], $this->users['secretaria']
        );

        $sheet = $this->emitirYAceptar($solicitud, 'MBA-1234', 'conductor3');
        $this->invitarYAceptar($solicitud, 'estudiante2');

        $this->salida($sheet, 44300, 'FULL');
        $this->llegada($sheet, 44450, 'FULL');
    }

    /** Crea una solicitud (mismo cálculo de costo que SolicitudStoreController) en pendiente_secretaria. */
    protected function solicitud(
        CreateMobilizationRequestAction $crear,
        User $solicitante,
        string $tipo,
        string $destino,
        string $motivo,
        string $salida,
        string $horaSalida,
        string $retorno,
        string $horaRetorno,
        int $dias,
    ): MobilizationRequest {
        $solicitud = $crear->execute(new MobilizationRequestData(
            requester_id: $solicitante->id,
            mobilization_type: $tipo,
            origin: 'MANTA',
            destination: $destino,
            destination_address: null,
            destination_latitude: null,
            destination_longitude: null,
            travel_reason: $motivo,
            departure_date: $salida,
            departure_time: $horaSalida,
            return_date: $retorno,
            return_time: $horaRetorno,
            estimated_days: $dias,
            projected_cost: $this->costoProyectado($dias),
            status: 'pendiente_secretaria',
        ));

        // El docente certifica la declaración al enviar; se guarda igual que en la API.
        $solicitud->update([
            'fund_declaration_accepted_at' => now(),
            'fund_declaration_user_id' => $solicitante->id,
            'fund_declaration_amount' => $solicitud->projected_cost,
        ]);

        return $solicitud;
    }

    /** Solicitud interna ya autorizada por Secretaría, lista para asignar. */
    protected function solicitudAsignable(
        string $tipo,
        string $destino,
        string $motivo,
        string $salida,
        string $horaSalida,
        string $retorno,
        string $horaRetorno,
        int $dias,
        User $docente,
        User $secretaria,
    ): MobilizationRequest {
        $solicitud = $this->solicitud(app(CreateMobilizationRequestAction::class), $docente, $tipo, $destino, $motivo, $salida, $horaSalida, $retorno, $horaRetorno, $dias);
        $this->autorizarSecretaria($solicitud, $secretaria, 'Autorizada por Secretaría.');

        return $solicitud->refresh();
    }

    /** Misma fórmula que SolicitudStoreController: viáticos por día + 4 h extra al 50 %. */
    protected function costoProyectado(int $dias): float
    {
        $diaria = (float) RateConfiguration::amount('alojamiento_diario') + (float) RateConfiguration::amount('alimentacion_diaria');

        return $dias * $diaria + $dias * 4 * (float) RateConfiguration::amount('extra_50');
    }

    /** Transición igual a AutorizarSecretariaController (approve). */
    protected function autorizarSecretaria(MobilizationRequest $solicitud, User $secretaria, string $observacion): void
    {
        $desde = $solicitud->status;
        $siguiente = $solicitud->mobilization_type === 'externa' ? 'pendiente_gerencia' : 'autorizada_secretaria';

        $solicitud->update([
            'status' => $siguiente,
            'secretaria_approver_id' => $secretaria->id,
            'secretaria_observation' => $observacion,
        ]);

        RequestWorkflow::record($solicitud, $siguiente, 'SECRETARIA_AUTORIZA', $secretaria->id, $observacion, $desde);
    }

    /** Asigna la unidad y el conductor con la acción real y acepta el viaje como lo haría el conductor. */
    protected function emitirYAceptar(MobilizationRequest $solicitud, string $placa, string $conductorKey): RouteSheet
    {
        $conductor = $this->users[$conductorKey];
        $driver = Driver::where('user_id', $conductor->id)->firstOrFail();

        $sheet = app(CreateRouteSheetAction::class)->execute(
            $solicitud->id,
            $this->vehicles[$placa]->id,
            $driver->id,
            $this->users['secretaria']->id,
        );

        $sheet->update([
            'driver_response' => 'aceptado',
            'driver_responded_at' => now(),
        ]);

        return $sheet->refresh();
    }

    /** Pasajera invitada por el docente y aceptada por ella. */
    protected function invitarYAceptar(MobilizationRequest $solicitud, string $pasajeroKey): void
    {
        PassengerManifest::create([
            'request_id' => $solicitud->id,
            'user_id' => $this->users[$pasajeroKey]->id,
            // Igual que ParticipantController: aceptar la invitación marca la asistencia.
            'attended' => true,
            'invitation_status' => 'aceptado',
            'responded_at' => now(),
        ]);
    }

    /** Salida real: acta de salida con la lista de verificación completa en BUENO. */
    protected function salida(RouteSheet $sheet, int $kilometraje, string $combustible): void
    {
        $componentes = ChecklistInventoryComponent::all()->map(fn ($c) => [
            'id' => $c->id,
            'physical_condition' => 'BUENO',
        ])->all();

        app(CreateDeliveryReceptionActAction::class)->execute(
            routeSheetId: $sheet->id,
            mechanicOrGuardId: $this->users['mecanico']->id,
            registrationType: 'salida',
            fuelLevel: $combustible,
            checkpointMileage: $kilometraje,
            components: $componentes,
        );

        // Conductor ocupado mientras el viaje está en ruta o pendiente de evaluación.
        $sheet->driver->update(['is_available' => false]);
    }

    /** Llegada real con el kilometraje de garita. */
    protected function llegada(RouteSheet $sheet, int $kilometraje, string $combustible): void
    {
        app(RegisterDeliveryArrivalAction::class)->execute(
            routeSheetId: $sheet->id,
            actorId: $this->users['mecanico']->id,
            checkpointMileage: $kilometraje,
            fuelLevel: $combustible,
        );
    }

    /** Liquidación con los haberes calculados por el mismo cálculo de la app, y pago verificado por Movilidad. */
    protected function liquidarYVerificar(RouteSheet $sheet, string $referencia): void
    {
        $calc = app(CalculateDriverCompensationAction::class)->execute($sheet->id);

        DriverCompensation::create([
            'route_sheet_id' => $sheet->id,
            'applied_rate_id' => $calc['applied_rate_id'],
            'allowances_amount' => $calc['allowances_amount'],
            'overtime_50_amount' => $calc['overtime_50_amount'],
            'overtime_100_amount' => $calc['overtime_100_amount'],
            'total_payout' => $calc['total_payout'],
            'payment_receipt_url' => $referencia,
            'payment_status' => 'verificado_movilidad',
        ]);
    }
}
