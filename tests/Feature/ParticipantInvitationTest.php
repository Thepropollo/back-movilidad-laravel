<?php

namespace Tests\Feature;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Models\PassengerManifest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ParticipantInvitationTest extends TestCase
{
    use RefreshDatabase;

    private const STUDENT_EMAIL = 'e1314433382@live.uleam.edu.ec';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_invitacion_incluye_hora_de_salida_conductor_y_placa(): void
    {
        $student = User::where('email', self::STUDENT_EMAIL)->firstOrFail();
        $sheet = $this->sheetWithInvitation($student, 'pendiente');

        $this->actingAs($student)
            ->getJson('/api/mis-invitaciones')
            ->assertOk()
            ->assertJsonPath('data.0.request.departure_time', '09:00:00')
            ->assertJsonPath('data.0.request.route_sheet.vehicle.plate', $sheet->vehicle->plate)
            ->assertJsonPath('data.0.request.route_sheet.driver.first_name', $sheet->driver->user->first_name);
    }

    public function test_aceptar_no_marca_asistencia(): void
    {
        $student = User::where('email', self::STUDENT_EMAIL)->firstOrFail();
        $this->sheetWithInvitation($student, 'invitado');
        $row = PassengerManifest::where('user_id', $student->id)->firstOrFail();

        $this->actingAs($student)
            ->patchJson("/api/participantes/{$row->id}/responder", ['action' => 'accept'])
            ->assertOk()
            ->assertJsonPath('participant.invitation_status', 'aceptado')
            ->assertJsonPath('participant.attended', false);

        $this->assertFalse($row->fresh()->attended);
    }

    private function sheetWithInvitation(User $student, string $invitationStatus): RouteSheet
    {
        $teacher = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();
        $driverUser = User::where('email', 'conductor1@uleam.edu.ec')->firstOrFail();
        $request = MobilizationRequest::create([
            'requester_id' => $teacher->id,
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Prueba de invitación',
            'departure_date' => today()->toDateString(),
            'departure_time' => '09:00',
            'return_date' => today()->toDateString(),
            'return_time' => '12:00',
            'estimated_days' => 1,
            'projected_cost' => 0,
            'status' => 'aprobada',
        ]);
        PassengerManifest::create([
            'request_id' => $request->id,
            'user_id' => $student->id,
            'attended' => false,
            'invitation_status' => $invitationStatus,
        ]);

        return RouteSheet::create([
            'request_id' => $request->id,
            'vehicle_id' => Vehicle::query()->firstOrFail()->id,
            'driver_id' => Driver::where('user_id', $driverUser->id)->firstOrFail()->id,
            'transport_chief_id' => User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail()->id,
            'trip_status' => 'programado',
            'driver_response' => 'aceptado',
        ])->load(['vehicle', 'driver.user']);
    }
}
