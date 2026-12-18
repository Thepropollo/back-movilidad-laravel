<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Domain\Auth\Models\DailyAttendance;
use Domain\Auth\Models\Driver;
use Domain\Auth\Models\DriverLicense;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\SystemLog;
use Domain\Auth\Models\User;
use Domain\Workshop\Models\ChecklistInventoryComponent;
use Domain\Workshop\Models\DeliveryReceptionAct;
use Domain\Fuel\Models\FuelOrder;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Models\PassengerManifest;
use Domain\Compensations\Models\RateConfiguration;
use Domain\Trips\Models\RouteSheet;
use Domain\Fuel\Models\ServiceStation;
use Domain\Vehicles\Models\Vehicle;
use Domain\Vehicles\Models\VehicleLegalDocument;
use Domain\Workshop\Models\SupplyInventory;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException(
                'DatabaseSeeder contiene cuentas y datos de demostración; no debe ejecutarse en producción.'
            );
        }

        $roles = [
            ['name' => 'secretaria', 'description' => 'Secretaría / Administrativo — eje central operativo.'],
            ['name' => 'conductor', 'description' => 'Conductor de vehículos institucionales.'],
            ['name' => 'mecanico', 'description' => 'Encargado de mantenimiento y patio.'],
            ['name' => 'electricista', 'description' => 'Encargado de sistema eléctrico de vehículos.'],
            ['name' => 'analista_transporte', 'description' => 'Analista de transporte: firma la orden de revisión mecánica.'],
            ['name' => 'supervisor_transporte', 'description' => 'Supervisor/a de sección transporte: firma la orden de revisión mecánica.'],
            ['name' => 'docente', 'description' => 'Docente / tutor que solicita movilizaciones.'],
            ['name' => 'responsable_facultad', 'description' => 'Autoridad de facultad que supervisa solicitudes de su unidad.'],
            ['name' => 'gerencia_administrativa', 'description' => 'Aprueba viajes externos tras autorización de secretaría.'],
            ['name' => 'estudiante', 'description' => 'Estudiante participante en viajes académicos.'],
            ['name' => 'administrador', 'description' => 'Administrador del sistema: gestiona usuarios, roles y bloqueo de cuentas.'],
            // Aliases legacy (compatibilidad)
            ['name' => 'solicitante', 'description' => 'Alias legacy de docente.'],
            ['name' => 'rector', 'description' => 'Alias legacy de la Gerencia Administrativa.'],
            ['name' => 'jefe_transporte', 'description' => 'Alias legacy de secretaria.'],
            ['name' => 'chofer', 'description' => 'Alias legacy de conductor.'],
            ['name' => 'pasajero', 'description' => 'Alias legacy de estudiante.'],
        ];

        foreach ($roles as $role) {
            Role::firstOrCreate(
                ['name' => $role['name']],
                ['description' => $role['description']]
            );
        }

        $this->call(PermissionSeeder::class);

        $attach = static function (User $user, array $roleNames): void {
            $user->syncRoleNames($roleNames, $roleNames[0] ?? null);
        };

        $docenteRole = Role::where('name', 'docente')->first();
        $docente = User::firstOrCreate(
            ['email' => 'docente@uleam.edu.ec'],
            [
                'national_id' => '1399000001',
                'first_name' => 'Juan Carlos',
                'last_name' => 'Pérez (Docente)',
                'password' => Hash::make('password'),
                'faculty_institution' => 'FACULTAD DE CIENCIAS INFORMATICAS',
                'role_id' => $docenteRole?->id,
            ]
        );
        $attach($docente, ['docente']);

        $legacyDocente = User::where('email', 'solicitante@test.com')->first();
        if ($legacyDocente) {
            $attach($legacyDocente, ['docente']);
        }

        $secretariaRole = Role::where('name', 'secretaria')->first();
        $secretaria = User::firstOrCreate(
            ['email' => 'secretaria@uleam.edu.ec'],
            [
                'national_id' => '1399000002',
                'first_name' => 'Ricardo Andrés',
                'last_name' => 'Loor (Secretaría)',
                'password' => Hash::make('password'),
                'faculty_institution' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD',
                'role_id' => $secretariaRole?->id,
            ]
        );
        $attach($secretaria, ['secretaria']);

        $administradorRole = Role::where('name', 'administrador')->first();
        $administrador = User::firstOrCreate(
            ['email' => 'admin@uleam.edu.ec'],
            [
                'national_id' => '1399000201',
                'first_name' => 'Administrador',
                'last_name' => 'Sistema (Administrador)',
                'password' => Hash::make('password'),
                'faculty_institution' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD',
                'role_id' => $administradorRole?->id,
            ]
        );
        $attach($administrador, ['administrador']);

        $legacySec = User::where('email', 'jefe@test.com')->first();
        if ($legacySec) {
            $attach($legacySec, ['secretaria']);
        }

        $gerenciaRole = Role::where('name', 'gerencia_administrativa')->first();
        $gerencia = User::firstOrCreate(
            ['email' => 'gerencia@uleam.edu.ec'],
            [
                'national_id' => '1399000003',
                'first_name' => 'Martha Sofía',
                'last_name' => 'Mendoza (Gerencia Administrativa)',
                'password' => Hash::make('password'),
                'faculty_institution' => 'GERENCIA ADMINISTRATIVA',
                'role_id' => $gerenciaRole?->id,
            ]
        );
        $attach($gerencia, ['gerencia_administrativa']);

        $legacyVic = User::where('email', 'rector@test.com')->first();
        if ($legacyVic) {
            $attach($legacyVic, ['gerencia_administrativa']);
        }

        $conductorRole = Role::where('name', 'conductor')->first();
        $mecanicoRole = Role::where('name', 'mecanico')->first();

        $userDriver1 = User::firstOrCreate(
            ['email' => 'conductor1@uleam.edu.ec'],
            [
                'national_id' => '1399000004',
                'first_name' => 'Luis Alberto',
                'last_name' => 'Moreira (Conductor)',
                'password' => Hash::make('password'),
                'faculty_institution' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD',
                'role_id' => $conductorRole?->id,
            ]
        );
        $attach($userDriver1, ['conductor']);

        $legacyDriver = User::where('email', 'chofer1@test.com')->first();
        if ($legacyDriver) {
            $attach($legacyDriver, ['conductor']);
        }
        $driver1 = Driver::firstOrCreate(
            ['user_id' => $userDriver1->id],
            [
                'contract_type' => 'nombramiento',
                'is_available' => true,
            ]
        );
        DriverLicense::firstOrCreate(
            ['driver_id' => $driver1->id],
            [
                'license_type' => 'E',
                'current_points' => 30,
                'expiration_date' => self::ahora()->addYears(5)->toDateString(),
            ]
        );

        $userDriver2 = User::firstOrCreate(
            ['email' => 'chofer2@test.com'],
            [
                'national_id' => '1322222222',
                'first_name' => 'Carlos Andrés',
                'last_name' => 'Vera (Conductor Inhabilitado)',
                'password' => Hash::make('password'),
                'faculty_institution' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD',
                'role_id' => $conductorRole?->id,
            ]
        );
        $attach($userDriver2, ['conductor']);

        // Conductor + Mecánico (doble rol permitido)
        $userDual = User::firstOrCreate(
            ['email' => 'conductor.mecanico@uleam.edu.ec'],
            [
                'national_id' => '1333333333',
                'first_name' => 'Pedro',
                'last_name' => 'Zambrano (Conductor+Mecánico)',
                'password' => Hash::make('password'),
                'faculty_institution' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD',
                'role_id' => $conductorRole?->id,
            ]
        );
        $attach($userDual, ['conductor', 'mecanico']);
        $driverDual = Driver::firstOrCreate(
            ['user_id' => $userDual->id],
            [
                'contract_type' => 'nombramiento',
                'is_available' => true,
            ]
        );
        DriverLicense::firstOrCreate(
            ['driver_id' => $driverDual->id],
            [
                'license_type' => 'E',
                'current_points' => 30,
                'expiration_date' => self::ahora()->addYears(5)->toDateString(),
            ]
        );

        $mecanico = User::firstOrCreate(
            ['email' => 'mecanico@uleam.edu.ec'],
            [
                'national_id' => '1344444444',
                'first_name' => 'Andrés',
                'last_name' => 'Cedeño (Mecánico)',
                'password' => Hash::make('password'),
                'faculty_institution' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD',
                'role_id' => $mecanicoRole?->id,
            ]
        );
        $attach($mecanico, ['mecanico']);

        $respFacultadRole = Role::where('name', 'responsable_facultad')->first();
        $docenteDecano = User::firstOrCreate(
            ['email' => 'decano@uleam.edu.ec'],
            [
                'national_id' => '1355555555',
                'first_name' => 'Ana',
                'last_name' => 'Vera (Docente + Facultad)',
                'password' => Hash::make('password'),
                'faculty_institution' => 'FACULTAD DE CIENCIAS INFORMATICAS',
                'role_id' => $docenteRole?->id,
            ]
        );
        $attach($docenteDecano, ['docente', 'responsable_facultad']);
        $driver2 = Driver::firstOrCreate(
            ['user_id' => $userDriver2->id],
            [
                'contract_type' => 'contrato',
                'is_available' => true,
            ]
        );
        DriverLicense::firstOrCreate(
            ['driver_id' => $driver2->id],
            [
                'license_type' => 'C',
                'current_points' => 15,
                'expiration_date' => self::ahora()->subDays(5)->toDateString(), // Expirada
            ]
        );

        // Sembrar vehículos de prueba
        // Vehículo 1: Disponible y listo
        Vehicle::firstOrCreate(
            ['plate' => 'MBA-1234'],
            [
                'brand' => 'Toyota',
                'model' => 'Hilux',
                'year' => 2022,
                'color' => 'Plateado',
                'fuel_type' => 'diesel',
                'current_mileage' => 45000,
                'next_oil_change_mileage' => 50000,
                'operational_status' => 'disponible',
            ]
        );

        // Vehículo 2: Bloqueado por Aceite
        Vehicle::firstOrCreate(
            ['plate' => 'MBA-5678'],
            [
                'brand' => 'Chevrolet',
                'model' => 'D-Max',
                'year' => 2021,
                'color' => 'Blanco',
                'fuel_type' => 'diesel',
                'current_mileage' => 80200,
                'next_oil_change_mileage' => 80000, // Superó límite
                'operational_status' => 'disponible',
            ]
        );

        // Vehículo extra disponible para probar Dual C+M en paralelo
        Vehicle::firstOrCreate(
            ['plate' => 'MBA-2468'],
            [
                'brand' => 'Kia',
                'model' => 'Carnival',
                'year' => 2023,
                'color' => 'Azul',
                'fuel_type' => 'diesel',
                'current_mileage' => 12000,
                'next_oil_change_mileage' => 20000,
                'operational_status' => 'disponible',
            ]
        );

        // Vehículo 3: Bloqueado por estado taller
        Vehicle::firstOrCreate(
            ['plate' => 'MBA-9012'],
            [
                'brand' => 'Hyundai',
                'model' => 'H1',
                'year' => 2020,
                'color' => 'Gris',
                'fuel_type' => 'diesel',
                'current_mileage' => 60000,
                'next_oil_change_mileage' => 65000,
                'operational_status' => 'en_taller', // No disponible en patio
            ]
        );

        // Documentación de ejemplo para consultar la vigencia de la flota.
        $documentDates = [
            'MBA-1234' => [
                'permiso_circulacion' => [self::ahora()->subYear(), self::ahora()->addYear()],
                'revision_tecnica' => [self::ahora()->subMonths(6), self::ahora()->addMonths(6)],
                'matricula' => [self::ahora()->subMonths(4), self::ahora()->addMonths(8)],
            ],
            'MBA-5678' => [
                'permiso_circulacion' => [self::ahora()->subYear(), self::ahora()->subDays(3)],
                'revision_tecnica' => [self::ahora()->subYear(), self::ahora()->addDays(15)],
                'matricula' => [self::ahora()->subMonths(5), self::ahora()->addMonths(7)],
            ],
            'MBA-9012' => [
                'permiso_circulacion' => [self::ahora()->subYear(), self::ahora()->addMonths(4)],
                'revision_tecnica' => [self::ahora()->subYear(), self::ahora()->subDays(10)],
            ],
        ];

        foreach ($documentDates as $plate => $documents) {
            $vehicle = Vehicle::where('plate', $plate)->first();
            foreach ($documents as $type => [$issueDate, $expirationDate]) {
                VehicleLegalDocument::updateOrCreate(
                    ['vehicle_id' => $vehicle?->id, 'document_type' => $type],
                    [
                        'issue_date' => $issueDate->toDateString(),
                        'expiration_date' => $expirationDate->toDateString(),
                    ]
                );
            }
        }

        // Sembrar tarifas
        RateConfiguration::firstOrCreate(
            ['rate_key' => 'viatico_diario'],
            ['rate_value' => 80.00]
        );
        RateConfiguration::firstOrCreate(
            ['rate_key' => 'alojamiento_diario'],
            ['rate_value' => 45.00]
        );
        RateConfiguration::firstOrCreate(
            ['rate_key' => 'alimentacion_diaria'],
            ['rate_value' => 35.00]
        );
        RateConfiguration::firstOrCreate(
            ['rate_key' => 'extra_50'],
            ['rate_value' => 5.00]
        );
        RateConfiguration::firstOrCreate(
            ['rate_key' => 'extra_100'],
            ['rate_value' => 7.50]
        );
        RateConfiguration::firstOrCreate(
            ['rate_key' => 'precio_diesel'],
            ['rate_value' => 1.80]
        );
        RateConfiguration::firstOrCreate(
            ['rate_key' => 'precio_extra'],
            ['rate_value' => 2.40]
        );
        RateConfiguration::firstOrCreate(
            ['rate_key' => 'precio_super'],
            ['rate_value' => 4.00]
        );

        // Sembrar componentes de checklist
        $checklistComponents = [
            ['component_name' => 'Luces Delanteras y Traseras', 'category' => 'Luces'],
            ['component_name' => 'Luces de Freno y Direccionales', 'category' => 'Luces'],
            ['component_name' => 'Extintor de Incendios', 'category' => 'Seguridad'],
            ['component_name' => 'Botiquín de Primeros Auxilios', 'category' => 'Seguridad'],
            ['component_name' => 'Cinturones de Seguridad', 'category' => 'Seguridad'],
            ['component_name' => 'Gato Hidráulico y Llave de Ruedas', 'category' => 'Herramientas'],
            ['component_name' => 'Triángulos de Seguridad', 'category' => 'Herramientas'],
            ['component_name' => 'Limpia Parabrisas', 'category' => 'Carrocería'],
            ['component_name' => 'Retrovisores y Espejos', 'category' => 'Carrocería'],
            ['component_name' => 'Neumático de Repuesto', 'category' => 'Carrocería'],
        ];

        foreach ($checklistComponents as $item) {
            ChecklistInventoryComponent::firstOrCreate(
                ['component_name' => $item['component_name']],
                ['category' => $item['category']]
            );
        }

        // Sembrar insumos de taller
        $supplies = [
            ['supply_name' => 'Aceite Motor 15W40', 'current_stock' => 50, 'measurement_unit' => 'Galón'],
            ['supply_name' => 'Filtro de Aceite Hilux', 'current_stock' => 12, 'measurement_unit' => 'Unidad'],
            ['supply_name' => 'Pastillas de Freno Delanteras', 'current_stock' => 8, 'measurement_unit' => 'Juego'],
            ['supply_name' => 'Líquido de Frenos Dot4', 'current_stock' => 15, 'measurement_unit' => 'Litro'],
            ['supply_name' => 'Filtro de Aire Hilux', 'current_stock' => 10, 'measurement_unit' => 'Unidad'],
        ];

        foreach ($supplies as $item) {
            SupplyInventory::firstOrCreate(
                ['supply_name' => $item['supply_name']],
                [
                    'current_stock' => $item['current_stock'],
                    'measurement_unit' => $item['measurement_unit'],
                ]
            );
        }

        // Sembrar solicitud y hoja de ruta pendiente de salida
        $requester = $docente;
        $driver = $driver1;
        $vehicle = Vehicle::where('plate', 'MBA-1234')->first();
        $jefe = $secretaria;

        if ($requester && $driver && $vehicle && $jefe) {
            $req = MobilizationRequest::firstOrCreate(
                ['destination' => 'QUITO', 'travel_reason' => 'Congreso Académico de TI ULEAM'],
                [
                    'requester_id' => $requester->id,
                    'mobilization_type' => 'externa',
                    'origin' => 'MANTA',
                    'departure_date' => self::ahora()->addDay()->toDateString(),
                    'departure_time' => '07:00:00',
                    'return_time' => '17:00:00',
                    'created_at' => self::ahora()->subDays(2),
                    'return_date' => self::ahora()->addDays(4)->toDateString(),
                    'estimated_days' => 3,
                    'projected_cost' => 240.00,
                    'status' => 'aprobada',
                    'management_approver_id' => $gerencia->id,
                ]
            );

            // Crear la hoja de ruta pendiente de salida (trip_status = programado)
            $sheet1 = RouteSheet::firstOrCreate(
                ['request_id' => $req->id],
                [
                    'vehicle_id' => $vehicle->id,
                    'driver_id' => $driver->id,
                    'transport_chief_id' => $jefe->id,
                    'initial_mileage' => 10000,
                    'final_mileage' => null,
                    'trip_status' => 'programado',
                ]
            );

            // Sembrar estaciones de servicio
            $stations = [
                [
                    'commercial_name' => 'Gasolinera Primax Tarqui',
                    'ruc' => '1301234567001',
                    'address' => 'Av. 108 y Calle 101, Manta',
                    'active_agreement' => true,
                ],
                [
                    'commercial_name' => 'Estación de Servicio Petrolecuador Manta',
                    'ruc' => '1309876543001',
                    'address' => 'Vía San Mateo km 1, Manta',
                    'active_agreement' => true,
                ],
            ];

            $stationModels = [];
            foreach ($stations as $item) {
                $stationModels[] = ServiceStation::firstOrCreate(
                    ['ruc' => $item['ruc']],
                    [
                        'commercial_name' => $item['commercial_name'],
                        'address' => $item['address'],
                        'active_agreement' => $item['active_agreement'],
                    ]
                );
            }

            // Sembrar una orden de combustible pre-existente asociada a la hoja de ruta anterior
            if (count($stationModels) > 0) {
                FuelOrder::firstOrCreate(
                    ['route_sheet_id' => $sheet1->id],
                    [
                        'order_code' => 'ULEAM-FUEL12',
                        'station_id' => $stationModels[0]->id,
                        'transport_chief_id' => $jefe->id,
                        'dispatched_fuel_type' => $vehicle->fuel_type,
                        'authorized_gallons' => 12.86,
                        'actual_dispatched_gallons' => null,
                        'total_amount_paid' => null,
                        'order_status' => 'emitida',
                        'dispatch_date' => null,
                    ]
                );
            }

            $estudianteRole = Role::where('name', 'estudiante')->first();
            $estudiante = User::firstOrCreate(
                ['email' => 'e1314433382@live.uleam.edu.ec'],
                [
                    'national_id' => '1399000008',
                    'first_name' => 'Jean Pierre',
                    'last_name' => 'Mendoza (Estudiante)',
                    'password' => Hash::make('password'),
                    'faculty_institution' => 'FACULTAD DE CIENCIAS INFORMATICAS',
                    'role_id' => $estudianteRole?->id,
                ]
            );
            $estudiante->syncRoleNames(['estudiante']);

            $legacyEst = User::where('email', 'estudiante@test.com')->first();
            if ($legacyEst) {
                $legacyEst->syncRoleNames(['estudiante']);
            }

            // Sembrar manifiesto de pasajeros para la primera solicitud (Quito)
            PassengerManifest::firstOrCreate(
                ['request_id' => $req->id, 'user_id' => $estudiante->id],
                ['attended' => true]
            );

            // Sembrar asistencias del conductor (Luis Alberto) para cálculo de horas extras
            $today = self::ahora()->startOfDay();
            $yesterday = self::ahora()->subDay()->startOfDay();
            $twoDaysAgo = self::ahora()->startOfDay()->subDays(2);

            $datesToSeed = [$twoDaysAgo, $yesterday, $today];
            foreach ($datesToSeed as $d) {
                DailyAttendance::firstOrCreate(
                    ['driver_id' => $driver->id, 'date' => $d->toDateString()],
                    [
                        'check_in_time' => '08:00:00',
                        'check_out_time' => '17:00:00',
                        'notes' => 'Asistencia regular local.',
                    ]
                );
            }

            // Sembrar una segunda solicitud ya retornada y en estado 'pendiente_feedback' (Guayaquil)
            $req2 = MobilizationRequest::firstOrCreate(
                ['destination' => 'GUAYAQUIL', 'travel_reason' => 'Visita Técnica a Puerto de Guayaquil'],
                [
                    'requester_id' => $requester->id,
                    'mobilization_type' => 'externa',
                    'origin' => 'MANTA',
                    'departure_date' => $twoDaysAgo->toDateString(),
                    'departure_time' => '07:00:00',
                    'return_time' => '17:00:00',
                    'created_at' => $twoDaysAgo->copy()->subDays(4),
                    'return_date' => $today->toDateString(),
                    'estimated_days' => 3,
                    'projected_cost' => 160.00,
                    'status' => 'aprobada',
                    'management_approver_id' => $gerencia->id,
                ]
            );

            $sheet2 = RouteSheet::firstOrCreate(
                ['request_id' => $req2->id],
                [
                    'vehicle_id' => $vehicle->id,
                    'driver_id' => $driver->id,
                    'transport_chief_id' => $jefe->id,
                    'initial_mileage' => 45000,
                    'final_mileage' => 45400,
                    'created_at' => $twoDaysAgo->copy()->subDays(3),
                    'trip_status' => 'pendiente_feedback',
                    'driver_response' => 'aceptado',
                ]
            );

            // Manifiesto de pasajeros para Guayaquil
            PassengerManifest::firstOrCreate(
                ['request_id' => $req2->id, 'user_id' => $estudiante->id],
                ['attended' => true]
            );

            // Crear actas de salida y llegada para Guayaquil para permitir calcular tiempos reales
            // Salida: Hace 2 días a las 06:00 AM (2 horas suplementarias antes de las 08:00 AM)
            $salidaDate = $twoDaysAgo->copy()->setTime(6, 0, 0);
            DeliveryReceptionAct::firstOrCreate(
                ['route_sheet_id' => $sheet2->id, 'registration_type' => 'salida'],
                [
                    'mechanic_or_guard_id' => $jefe->id,
                    'fuel_level' => 'full',
                    'checkpoint_mileage' => 45000,
                    'general_observations' => 'Salida autorizada.',
                    'created_at' => $salidaDate,
                ]
            );

            // Llegada: Hoy a las 21:00 PM (4 horas suplementarias después de las 17:00 PM)
            $llegadaDate = $today->copy()->setTime(21, 0, 0);
            DeliveryReceptionAct::firstOrCreate(
                ['route_sheet_id' => $sheet2->id, 'registration_type' => 'llegada'],
                [
                    'mechanic_or_guard_id' => $jefe->id,
                    'fuel_level' => '1/2',
                    'checkpoint_mileage' => 45400,
                    'general_observations' => 'Llegada registrada.',
                    'created_at' => $llegadaDate,
                ]
            );

            // Sembrar logs de auditoría de seguridad
            SystemLog::firstOrCreate(
                ['action' => 'APROBÓ_SOLICITUD: Manta -> QUITO (ID #1)'],
                [
                    'user_id' => $gerencia->id,
                    'affected_table' => 'mobilization_requests',
                    'record_id' => $req->id,
                    'ip_address' => '192.168.10.15',
                    'created_at' => self::ahora()->subDays(3),
                ]
            );

            SystemLog::firstOrCreate(
                ['action' => 'EMITIÓ_HOJA_RUTA: Vehículo MBA-1234 (ID #1)'],
                [
                    'user_id' => $jefe->id,
                    'affected_table' => 'route_sheets',
                    'record_id' => $sheet1->id,
                    'ip_address' => '192.168.10.50',
                    'created_at' => self::ahora()->subDays(2),
                ]
            );

            SystemLog::firstOrCreate(
                ['action' => 'EMITIÓ_VALE_COMBUSTIBLE: ULEAM-FUEL12 para Primax Tarqui'],
                [
                    'user_id' => $jefe->id,
                    'affected_table' => 'fuel_orders',
                    'record_id' => 1,
                    'ip_address' => '192.168.10.50',
                    'created_at' => self::ahora()->subDays(2),
                ]
            );

            SystemLog::firstOrCreate(
                ['action' => 'REGISTRÓ_INSPECCION_SALIDA: Kilometraje 45000 (ID #2)'],
                [
                    'user_id' => $jefe->id,
                    'affected_table' => 'delivery_reception_acts',
                    'record_id' => 1,
                    'ip_address' => '192.168.10.22',
                    'created_at' => $salidaDate,
                ]
            );

            SystemLog::firstOrCreate(
                ['action' => 'REGISTRÓ_INSPECCION_LLEGADA: Kilometraje 45400 (ID #2)'],
                [
                    'user_id' => $jefe->id,
                    'affected_table' => 'delivery_reception_acts',
                    'record_id' => 2,
                    'ip_address' => '192.168.10.22',
                    'created_at' => $llegadaDate,
                ]
            );
        }

        $this->seedExtraAccounts();
        $this->call(OctoberOperationalSeeder::class);
        $this->completarDatosInstitucionales();
        $this->call(WorkflowCoverageSeeder::class);
        // Las pruebas cuentan registros exactos de la semilla base; la cobertura es solo para la demo.
        if (! app()->environment('testing')) {
            $this->call(CatalogCoverageSeeder::class);
        }
    }

    /**
     * Fecha de referencia de los datos demo: fija (no depende de la hora de ejecución ni de la zona UTC del servidor).
     */
    public static function ahora(): Carbon
    {
        return Carbon::parse(app()->environment('testing') ? '2026-12-08 12:00:00' : '2026-12-18 12:00:00');
    }

    /**
     * Datos demo obligatorios para documentos e informes: matrícula, cargo y número de comunicación.
     */
    private function completarDatosInstitucionales(): void
    {
        $matriculas = [
            'MBA-1234' => 'MT-2026-001',
            'MBA-5678' => 'MT-2026-002',
            'MBA-2468' => 'MT-2026-003',
            'MBA-9012' => 'MT-2026-004',
        ];
        foreach ($matriculas as $placa => $matricula) {
            Vehicle::where('plate', $placa)->whereNull('registration_number')->update(['registration_number' => $matricula]);
        }
        Vehicle::whereNull('registration_number')->orderBy('id')->get()->each(
            fn (Vehicle $vehicle) => $vehicle->update(['registration_number' => 'MT-2026-'.str_pad((string) $vehicle->id, 3, '0', STR_PAD_LEFT)])
        );

        $cargos = [
            'administrador' => 'Administrador del sistema',
            'secretaria' => 'Analista de Transporte',
            'conductor' => 'Conductor institucional',
            'mecanico' => 'Mecánico de flota',
            'docente' => 'Docente',
            'gerencia_administrativa' => 'Gerencia Administrativa',
        ];
        User::whereNull('job_title')->with('role')->get()->each(
            fn (User $user) => $user->update(['job_title' => $cargos[$user->role?->name] ?? 'Usuario institucional'])
        );

        MobilizationRequest::whereNull('communication_number')->orderBy('id')->get()->each(
            fn (MobilizationRequest $request) => \Domain\Solicitudes\Support\CommunicationNumber::assignIfBlank($request)
        );
    }

    /**
     * Dos cuentas adicionales por rol, para probar el flujo con personas distintas.
     * Contraseña de todas: password
     */
    private function seedExtraAccounts(): void
    {
        $password = Hash::make('password');
        $people = [
            ['email' => 'secretaria2@uleam.edu.ec', 'national_id' => '1399000101', 'first_name' => 'Carmen Elena', 'last_name' => 'Ruiz (Secretaría)', 'faculty' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'roles' => ['secretaria']],
            ['email' => 'secretaria3@uleam.edu.ec', 'national_id' => '1399000102', 'first_name' => 'José Luis', 'last_name' => 'Palma (Secretaría)', 'faculty' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'roles' => ['secretaria']],
            ['email' => 'docente2@uleam.edu.ec', 'national_id' => '1399000103', 'first_name' => 'María Fernanda', 'last_name' => 'Castro (Docente)', 'faculty' => 'FACULTAD DE CIENCIAS DE LA EDUCACIÓN', 'roles' => ['docente']],
            ['email' => 'docente3@uleam.edu.ec', 'national_id' => '1399000104', 'first_name' => 'Pedro Javier', 'last_name' => 'Almeida (Docente)', 'faculty' => 'FACULTAD DE INGENIERÍA', 'roles' => ['docente']],
            ['email' => 'gerencia2@uleam.edu.ec', 'national_id' => '1399000105', 'first_name' => 'Carlos Eduardo', 'last_name' => 'Bravo (Gerencia Administrativa)', 'faculty' => 'GERENCIA ADMINISTRATIVA', 'roles' => ['gerencia_administrativa']],
            ['email' => 'gerencia3@uleam.edu.ec', 'national_id' => '1399000106', 'first_name' => 'Lucía Beatriz', 'last_name' => 'Navarrete (Gerencia Administrativa)', 'faculty' => 'GERENCIA ADMINISTRATIVA', 'roles' => ['gerencia_administrativa']],
            ['email' => 'conductor2@uleam.edu.ec', 'national_id' => '1399000107', 'first_name' => 'Miguel Ángel', 'last_name' => 'Santos (Conductor)', 'faculty' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'roles' => ['conductor'], 'driver' => true],
            ['email' => 'conductor3@uleam.edu.ec', 'national_id' => '1399000108', 'first_name' => 'Rosa Isabel', 'last_name' => 'Chávez (Conductora)', 'faculty' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'roles' => ['conductor'], 'driver' => true],
            ['email' => 'mecanico2@uleam.edu.ec', 'national_id' => '1399000109', 'first_name' => 'Jorge Luis', 'last_name' => 'Pincay (Mecánico)', 'faculty' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'roles' => ['mecanico']],
            ['email' => 'mecanico3@uleam.edu.ec', 'national_id' => '1399000110', 'first_name' => 'Diana Carolina', 'last_name' => 'Mero (Mecánica)', 'faculty' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'roles' => ['mecanico']],
            ['email' => 'electricista@uleam.edu.ec', 'national_id' => '1399000115', 'first_name' => 'Electricista', 'last_name' => '(Demo)', 'faculty' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'roles' => ['electricista']],
            ['email' => 'analista@uleam.edu.ec', 'national_id' => '1399000116', 'first_name' => 'Analista', 'last_name' => '(Demo)', 'faculty' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'roles' => ['analista_transporte']],
            ['email' => 'supervisor@uleam.edu.ec', 'national_id' => '1399000117', 'first_name' => 'Supervisor', 'last_name' => '(Demo)', 'faculty' => 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD', 'roles' => ['supervisor_transporte']],
            ['email' => 'facultad2@uleam.edu.ec', 'national_id' => '1399000111', 'first_name' => 'Elena Patricia', 'last_name' => 'Moreira (Facultad)', 'faculty' => 'FACULTAD DE CIENCIAS DE LA EDUCACIÓN', 'roles' => ['responsable_facultad', 'docente']],
            ['email' => 'facultad3@uleam.edu.ec', 'national_id' => '1399000112', 'first_name' => 'Roberto Daniel', 'last_name' => 'Cedeño (Facultad)', 'faculty' => 'FACULTAD DE INGENIERÍA', 'roles' => ['responsable_facultad', 'docente']],
            ['email' => 'estudiante2@uleam.edu.ec', 'national_id' => '1399000113', 'first_name' => 'Andrea Sofía', 'last_name' => 'Loor (Estudiante)', 'faculty' => 'FACULTAD DE CIENCIAS DE LA EDUCACIÓN', 'roles' => ['estudiante']],
            ['email' => 'estudiante3@uleam.edu.ec', 'national_id' => '1399000114', 'first_name' => 'Kevin Alexander', 'last_name' => 'Zambrano (Estudiante)', 'faculty' => 'FACULTAD DE INGENIERÍA', 'roles' => ['estudiante']],
        ];

        foreach ($people as $person) {
            $primary = Role::where('name', $person['roles'][0])->first();
            $user = User::firstOrCreate(
                ['email' => $person['email']],
                [
                    'national_id' => $person['national_id'],
                    'first_name' => $person['first_name'],
                    'last_name' => $person['last_name'],
                    'password' => $password,
                    'faculty_institution' => $person['faculty'],
                    'role_id' => $primary?->id,
                ]
            );
            $user->syncRoleNames($person['roles'], $person['roles'][0]);

            if (! empty($person['driver'])) {
                $driver = Driver::firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'contract_type' => 'nombramiento',
                        'is_available' => true,
                    ]
                );
                DriverLicense::firstOrCreate(
                    ['driver_id' => $driver->id],
                    [
                        'license_type' => 'E',
                        'current_points' => 30,
                        'expiration_date' => self::ahora()->addYears(4)->toDateString(),
                    ]
                );
            }
        }
    }
}
