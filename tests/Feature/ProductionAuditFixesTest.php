<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Compensations\Models\RateConfiguration;
use Domain\Compensations\Support\PaymentStatus;
use Domain\Fuel\Models\ServiceStation;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Models\PassengerManifest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\DeliveryReceptionAct;
use Domain\Workshop\Models\IssueLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_vehicles_list_includes_registration_number(): void
    {
        $this->as('secretaria@uleam.edu.ec');
        $response = $this->getJson('/api/vehicles')->assertOk();
        $first = $response->json('0');
        $this->assertArrayHasKey('registration_number', $first);
        $this->assertNotEmpty($first['registration_number']);
    }

    public function test_solicitud_list_shows_accepted_trips_for_student_and_only_external_for_gerencia(): void
    {
        $student = User::where('email', 'estudiante2@uleam.edu.ec')->firstOrFail();
        $teacher = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        $gerencia = User::where('email', 'gerencia@uleam.edu.ec')->firstOrFail();
        $internal = MobilizationRequest::create([
            'requester_id' => $teacher->id,
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO AUD',
            'travel_reason' => 'Interna test',
            'departure_date' => now()->addDays(5)->toDateString(),
            'return_date' => now()->addDays(5)->toDateString(),
            'estimated_days' => 1,
            'projected_cost' => 100,
            'status' => 'aprobada',
        ]);
        $finalExternal = MobilizationRequest::create([
            'requester_id' => $teacher->id,
            'mobilization_type' => 'externa',
            'origin' => 'MANTA',
            'destination' => 'QUITO AUD',
            'travel_reason' => 'Externa finalizada test',
            'departure_date' => now()->addDays(5)->toDateString(),
            'return_date' => now()->addDays(6)->toDateString(),
            'estimated_days' => 2,
            'projected_cost' => 180,
            'management_approver_id' => $gerencia->id,
            'status' => 'finalizada',
        ]);
        PassengerManifest::create([
            'request_id' => $internal->id,
            'user_id' => $student->id,
            'invitation_status' => 'aceptado',
        ]);

        Sanctum::actingAs($student);
        $this->getJson('/api/solicitudes?per_page=100')->assertOk()
            ->assertJsonFragment(['id' => $internal->id]);

        $this->as('gerencia@uleam.edu.ec');
        $gerencia = $this->getJson('/api/solicitudes?per_page=100')->assertOk();
        $this->assertContains($finalExternal->id, collect($gerencia->json('data'))->pluck('id')->all());
        $this->assertNotContains($internal->id, collect($gerencia->json('data'))->pluck('id')->all());
    }

    public function test_student_cannot_view_map_of_rejected_invitation(): void
    {
        $student = User::where('email', 'estudiante3@uleam.edu.ec')->firstOrFail();
        $teacher = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        $vehicle = Vehicle::where('operational_status', 'disponible')->firstOrFail();
        $driver = Driver::firstOrFail();
        $req = MobilizationRequest::create([
            'requester_id' => $teacher->id,
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'CHONE MAPA',
            'travel_reason' => 'Mapa test',
            'departure_date' => now()->addDays(5)->toDateString(),
            'return_date' => now()->addDays(5)->toDateString(),
            'estimated_days' => 1,
            'projected_cost' => 100,
            'status' => 'aprobada',
        ]);
        $sheet = RouteSheet::create([
            'request_id' => $req->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'trip_status' => 'programado',
            'driver_response' => 'aceptado',
        ]);
        PassengerManifest::create([
            'request_id' => $req->id,
            'user_id' => $student->id,
            'invitation_status' => 'rechazado',
            'reject_reason' => 'Cruce de horario',
        ]);

        Sanctum::actingAs($student);
        $this->getJson("/api/mapas/viajes/{$sheet->id}")->assertForbidden();
        $ids = collect($this->getJson('/api/mapas/viajes')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($sheet->id, $ids);
    }

    public function test_fuel_order_requires_accepted_driver_response(): void
    {
        $teacher = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        $vehicle = Vehicle::where('operational_status', 'disponible')->firstOrFail();
        $driver = Driver::firstOrFail();
        $station = ServiceStation::where('active_agreement', true)->firstOrFail();
        $req = MobilizationRequest::create([
            'requester_id' => $teacher->id,
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO FUEL',
            'travel_reason' => 'Fuel test',
            'departure_date' => now()->addDays(5)->toDateString(),
            'return_date' => now()->addDays(5)->toDateString(),
            'estimated_days' => 1,
            'projected_cost' => 100,
            'status' => 'aprobada',
        ]);
        $sheet = RouteSheet::create([
            'request_id' => $req->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'trip_status' => 'programado',
            'driver_response' => 'pendiente',
        ]);

        $this->as('secretaria@uleam.edu.ec');
        $this->postJson('/api/ordenes-combustible', [
            'route_sheet_id' => $sheet->id,
            'station_id' => $station->id,
        ])->assertUnprocessable();
    }

    public function test_approving_compensation_does_not_release_vehicle_in_workshop(): void
    {
        $teacher = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        $vehicle = Vehicle::where('operational_status', 'disponible')->firstOrFail();
        $vehicle->update(['operational_status' => 'en_taller']);
        $driver = Driver::firstOrFail();
        $req = MobilizationRequest::create([
            'requester_id' => $teacher->id,
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO TALLER',
            'travel_reason' => 'Taller protection',
            'departure_date' => now()->subDays(2)->toDateString(),
            'return_date' => now()->subDay()->toDateString(),
            'estimated_days' => 2,
            'projected_cost' => 100,
            'status' => 'aprobada',
        ]);
        $sheet = RouteSheet::create([
            'request_id' => $req->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'trip_status' => 'pendiente_feedback',
            'driver_response' => 'aceptado',
        ]);
        IssueLog::create([
            'vehicle_id' => $vehicle->id,
            'route_sheet_id' => $sheet->id,
            'reporting_driver_id' => $driver->user_id,
            'breakdown_date' => now()->toDateString(),
            'description' => 'Freno dañado',
            'status' => 'pendiente',
        ]);
        $rateId = RateConfiguration::value('id');
        DriverCompensation::create([
            'route_sheet_id' => $sheet->id,
            'applied_rate_id' => $rateId,
            'allowances_amount' => 10,
            'overtime_50_amount' => 0,
            'overtime_100_amount' => 0,
            'total_payout' => 10,
            'payment_receipt_url' => 'REF-TEST',
            'payment_status' => PaymentStatus::CONFIRMADO_CONDUCTOR,
        ]);

        $this->as('secretaria@uleam.edu.ec');
        $this->postJson("/api/compensaciones/{$sheet->id}/aprobar")->assertOk();
        $this->assertSame('en_taller', $vehicle->fresh()->operational_status);
    }

    public function test_mechanic_oil_alert_routes_to_mechanic_orders(): void
    {
        $vehicle = Vehicle::firstOrFail();
        $vehicle->update(['current_mileage' => $vehicle->next_oil_change_mileage + 100]);

        $this->as('mecanico@uleam.edu.ec');
        $alerts = collect($this->getJson('/api/alertas')->assertOk()->json('alerts'));
        $oilAlert = $alerts->firstWhere('type', 'mantenimiento');
        $this->assertNotNull($oilAlert);
        $this->assertSame('/app/mecanico/ordenes', $oilAlert['route']);
    }

    public function test_search_students_finds_by_email(): void
    {
        $this->as('docente@uleam.edu.ec');
        $this->getJson('/api/estudiantes?q=estudiante2@uleam.edu.ec')
            ->assertOk()
            ->assertJsonFragment(['first_name' => 'Andrea Sofía']);
    }

    public function test_stop_arrival_time_is_normalized_to_app_timezone(): void
    {
        $teacher = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        $vehicle = Vehicle::where('operational_status', 'disponible')->firstOrFail();
        $driver = Driver::where('user_id', User::where('email', 'conductor1@uleam.edu.ec')->value('id'))->firstOrFail();
        $req = MobilizationRequest::create([
            'requester_id' => $teacher->id,
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'CRUCITA TZ',
            'travel_reason' => 'TZ test',
            'departure_date' => now()->toDateString(),
            'return_date' => now()->toDateString(),
            'estimated_days' => 1,
            'projected_cost' => 100,
            'status' => 'aprobada',
        ]);
        $sheet = RouteSheet::create([
            'request_id' => $req->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'trip_status' => 'en_ruta',
            'driver_response' => 'aceptado',
            'initial_mileage' => 1000,
        ]);

        $this->as('conductor1@uleam.edu.ec');
        $res = $this->postJson("/api/hojas-ruta/{$sheet->id}/paradas", [
            'location' => 'Crucita',
            'arrival_time' => '2026-12-29T04:35:00Z',
            'odometer_km' => 1020,
        ])->assertCreated();

        $stored = \Illuminate\Support\Facades\DB::table('route_sheet_stops')
            ->where('id', $res->json('stop.id'))
            ->value('arrival_time');
        $this->assertStringContainsString('2026-12-28 23:35', (string) $stored);
    }

    private function as(string $email): User
    {
        $user = User::where('email', $email)->firstOrFail();
        Sanctum::actingAs($user);

        return $user;
    }
}
