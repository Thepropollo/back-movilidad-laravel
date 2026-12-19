<?php

namespace Database\Seeders;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\DriverLicense;
use Domain\Auth\Models\User;
use Domain\Requests\Models\MobilizationRequest;
use Domain\Requests\Support\CommunicationNumber;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Database\Seeder;

/**
 * Datos para probar la orden de movilización: solicitud autorizada sin asignar,
 * vehículo disponible, conductor con licencia vigente y un caso de error.
 * Requiere que DatabaseSeeder ya haya creado usuarios y roles.
 * Ejecutar: php artisan db:seed --class=MovilizacionFlujoSeeder
 */
class MovilizacionFlujoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('MovilizacionFlujoSeeder solo es para datos de prueba; no ejecutar en producción.');
        }

        $docente = User::where('email', 'docente@uleam.edu.ec')->first();
        $conductor = User::where('email', 'conductor2@uleam.edu.ec')->first();
        $secretaria = User::where('email', 'secretaria@uleam.edu.ec')->first();
        if (! $docente || ! $conductor || ! $secretaria) {
            throw new \RuntimeException('Faltan usuarios base; ejecute primero php artisan db:seed.');
        }

        // Datos de solicitante y conductor requeridos para firmar la orden (cargo).
        $docente->job_title ??= 'Docente';
        $docente->save();
        $conductor->job_title ??= 'Conductor institucional';
        $conductor->save();
        $secretaria->job_title ??= 'Analista de Transporte';
        $secretaria->save();

        $driver = Driver::firstOrCreate(
            ['user_id' => $conductor->id],
            ['contract_type' => 'nombramiento', 'is_available' => true]
        );
        DriverLicense::firstOrCreate(
            ['driver_id' => $driver->id],
            [
                'license_type' => 'E',
                'current_points' => 30,
                'expiration_date' => now()->addYears(4)->toDateString(),
            ]
        );

        Vehicle::firstOrCreate(
            ['plate' => 'MBA-7001'],
            [
                'brand' => 'Toyota',
                'model' => 'Hiace',
                'year' => 2023,
                'color' => 'Blanco',
                'fuel_type' => 'diesel',
                'seats' => 12,
                'current_mileage' => 10000,
                'next_oil_change_mileage' => 15000,
                'operational_status' => 'disponible',
                'registration_number' => 'MT-2026-101',
            ]
        );

        // Caso de error: unidad en mantenimiento, no debe poder asignarse.
        Vehicle::firstOrCreate(
            ['plate' => 'MBA-7002'],
            [
                'brand' => 'Chevrolet',
                'model' => 'N300',
                'year' => 2019,
                'color' => 'Gris',
                'fuel_type' => 'diesel',
                'seats' => 3,
                'current_mileage' => 30000,
                'next_oil_change_mileage' => 35000,
                'operational_status' => 'en_taller',
                'registration_number' => 'MT-2026-102',
            ]
        );

        // Solicitud lista para asignar: autorizada por secretaría, sin hoja de ruta.
        $lista = MobilizationRequest::firstOrCreate(
            ['travel_reason' => 'Prueba flujo orden de movilización (seed)'],
            [
                'requester_id' => $docente->id,
                'mobilization_type' => 'interna',
                'origin' => 'MANTA',
                'destination' => 'PORTOVIEJO',
                'departure_date' => '2027-01-15',
                'departure_time' => '09:00',
                'return_date' => '2027-01-15',
                'return_time' => '12:00',
                'estimated_days' => 1,
                'projected_cost' => 0,
                'occupant_count' => 2,
                'status' => 'autorizada_secretaria',
            ]
        );
        CommunicationNumber::assignIfBlank($lista);

        // Caso de error: viaje externo sin aprobación de rectorado; el asignador debe rechazarlo.
        MobilizationRequest::firstOrCreate(
            ['travel_reason' => 'Prueba flujo: externa sin aprobación de rectorado (seed)'],
            [
                'requester_id' => $docente->id,
                'mobilization_type' => 'externa',
                'origin' => 'MANTA',
                'destination' => 'QUITO',
                'departure_date' => '2027-01-20',
                'departure_time' => '08:00',
                'return_date' => '2027-01-21',
                'return_time' => '18:00',
                'estimated_days' => 2,
                'projected_cost' => 0,
                'occupant_count' => 1,
                'status' => 'pendiente',
            ]
        );
    }
}
