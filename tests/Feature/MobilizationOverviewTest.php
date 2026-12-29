<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MobilizationOverviewTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['administrador', 'secretaria', 'docente', 'conductor', 'responsable_facultad', 'gerencia_administrativa'] as $name) {
            Role::firstOrCreate(['name' => $name], ['description' => 'Prueba']);
        }
        $this->seed(PermissionSeeder::class);
    }

    private function user(string $role, string $first = 'María', string $last = 'Prueba'): User
    {
        $this->sequence++;
        $user = User::create([
            'national_id' => str_pad((string) $this->sequence, 10, '0', STR_PAD_LEFT),
            'first_name' => $first, 'last_name' => $last,
            'email' => "overview-{$this->sequence}@example.invalid", 'password' => 'Test-Password-123',
            'faculty_institution' => 'Ingeniería', 'is_active' => true,
            'role_id' => Role::where('name', $role)->firstOrFail()->id,
        ]);
        $user->syncRoleNames([$role], $role);

        return $user->fresh();
    }

    private function requestFor(User $user, string $status = 'pendiente_secretaria', string $destination = 'QUITO'): int
    {
        return DB::table('mobilization_requests')->insertGetId([
            'requester_id' => $user->id, 'mobilization_type' => 'externa', 'origin' => 'MANTA',
            'destination' => $destination, 'travel_reason' => 'Visita académica',
            'departure_date' => now()->addDays(10)->toDateString(),
            'return_date' => now()->addDays(11)->toDateString(),
            'estimated_days' => 1, 'projected_cost' => 0, 'status' => $status,
            'created_at' => now(),
        ]);
    }

    public function test_guest_and_operationally_unrelated_roles_cannot_read_overview(): void
    {
        $this->getJson('/api/admin/movilizaciones')->assertUnauthorized();
        Sanctum::actingAs($this->user('docente'));
        $this->getJson('/api/admin/movilizaciones')->assertForbidden();
        Sanctum::actingAs($this->user('conductor'));
        $this->getJson('/api/admin/movilizaciones')->assertForbidden();
    }

    public function test_admin_still_needs_audit_permission(): void
    {
        $admin = $this->user('administrador');
        $permission = DB::table('permissions')->where('key', 'auditoria.ver')->value('id');
        DB::table('permission_role')->where('role_id', $admin->role_id)->where('permission_id', $permission)->delete();
        Sanctum::actingAs($admin->fresh());
        $this->getJson('/api/admin/movilizaciones')->assertForbidden();
    }

    public function test_request_requires_consistent_occupant_counts_before_simulation(): void
    {
        Sanctum::actingAs($this->user('docente'));
        $payload = [
            'mobilization_type' => 'interna', 'origin' => 'MANTA', 'destination' => 'PORTOVIEJO',
            'travel_reason' => 'Visita académica', 'departure_date' => now()->addDays(2)->toDateString(),
            'return_date' => now()->addDays(2)->toDateString(), 'departure_time' => '08:00', 'return_time' => '17:00',
            'occupant_count' => 2, 'public_servants_count' => 3,
        ];
        $this->postJson('/api/solicitudes', $payload)->assertUnprocessable()->assertJsonValidationErrors('public_servants_count');
        $payload['public_servants_count'] = 2;
        $this->postJson('/api/solicitudes', $payload)->assertOk()->assertJsonPath('requires_confirmation', true);
        $this->assertDatabaseCount('mobilization_requests', 0);
    }

    public function test_admin_and_secretaria_can_page_and_filter_unassigned_requests(): void
    {
        $teacher = $this->user('docente');
        foreach (range(1, 12) as $i) {
            $this->requestFor($teacher, destination: "DESTINO {$i}");
        }
        Sanctum::actingAs($this->user('administrador'));
        $this->getJson('/api/admin/movilizaciones?per_page=5&page=3&assignment=unassigned')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('total', 12)
            ->assertJsonPath('data.0.route_sheet', null);
        Sanctum::actingAs($this->user('secretaria'));
        $this->getJson('/api/admin/movilizaciones?status=rechazada')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/movilizaciones?page=0')->assertUnprocessable();
        $this->getJson('/api/admin/movilizaciones?assignment=invalid')->assertUnprocessable();
    }

    public function test_blank_faculty_does_not_expose_other_requesters(): void
    {
        $manager = $this->user('responsable_facultad');
        $teacher = $this->user('docente');
        $manager->update(['faculty_institution' => '']);
        $teacher->update(['faculty_institution' => '']);
        $other = $this->requestFor($teacher);
        $own = $this->requestFor($manager);
        Sanctum::actingAs($manager->fresh());
        $this->getJson('/api/solicitudes')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own);
        $this->getJson('/api/solicitudes/'.$other.'/flujo')->assertForbidden();
        $this->getJson('/api/solicitudes/'.$other.'/participantes')->assertForbidden();
        $this->getJson('/api/reportes/solicitudes')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.id', $own);
        $this->getJson('/api/solicitudes/'.$own.'/flujo')->assertOk();
    }

    public function test_secretaria_with_additional_management_role_keeps_pending_queue(): void
    {
        $secretary = $this->user('secretaria');
        $secretary->syncRoleNames(['secretaria', 'gerencia_administrativa'], 'secretaria');
        $id = $this->requestFor($this->user('docente'));
        Sanctum::actingAs($secretary->fresh());
        $this->getJson('/api/solicitudes?status=pendiente_secretaria')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    }

    public function test_management_history_keeps_closed_requests_it_reviewed(): void
    {
        $manager = $this->user('gerencia_administrativa');
        $teacher = $this->user('docente');
        $closed = $this->requestFor($teacher, 'finalizada');
        DB::table('mobilization_requests')->where('id', $closed)->update(['management_approver_id' => $manager->id]);
        $this->requestFor($teacher, 'finalizada', 'SIN REVISIÓN');
        Sanctum::actingAs($manager);
        $this->getJson('/api/solicitudes')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $closed);
    }

    public function test_admin_can_correct_profile_without_changing_roles_or_password(): void
    {
        $teacher = $this->user('docente');
        $password = $teacher->password;
        Sanctum::actingAs($this->user('administrador'));
        $this->patchJson('/api/admin/usuarios/'.$teacher->id, [
            'first_name' => 'Ana María', 'last_name' => 'Zambrano',
            'email' => 'ANA.ZAMBRANO@example.invalid', 'job_title' => 'Docente titular',
            'faculty_institution' => 'Ciencias Informáticas',
        ])->assertOk()->assertJsonPath('user.first_name', 'Ana María')
            ->assertJsonPath('user.email', 'ana.zambrano@example.invalid')
            ->assertJsonPath('user.job_title', 'Docente titular');
        $this->assertSame($password, $teacher->fresh()->password);
        $this->assertTrue($teacher->fresh()->hasRole('docente'));
        $this->patchJson('/api/admin/usuarios/'.$teacher->id, ['job_title' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors('job_title');
    }

    public function test_assigned_resources_are_searchable_and_personal_data_is_not_exposed(): void
    {
        $teacher = $this->user('docente', 'Ana', 'Docente');
        $driverUser = $this->user('conductor', 'Luis', 'Conductor');
        $secretary = $this->user('secretaria', 'Sofía', 'Secretaría');
        $id = $this->requestFor($teacher, 'aprobada', 'CUENCA');
        $this->requestFor($teacher, 'rechazada', 'CUENCA');
        $vehicle = DB::table('vehicles')->insertGetId([
            'plate' => 'MBA-1234', 'brand' => 'Toyota', 'model' => 'Bus', 'year' => 2024,
            'color' => 'Blanco', 'fuel_type' => 'diesel',
        ]);
        $driver = DB::table('drivers')->insertGetId(['user_id' => $driverUser->id, 'contract_type' => 'LOSEP']);
        DB::table('route_sheets')->insert([
            'request_id' => $id, 'vehicle_id' => $vehicle, 'driver_id' => $driver,
            'transport_chief_id' => $secretary->id, 'trip_status' => 'programado', 'driver_response' => 'pendiente',
        ]);
        Sanctum::actingAs($this->user('administrador'));
        foreach (['mba-1234', 'Luis Conductor', 'Ana Docente', '#'.$id, 'cuenca'] as $term) {
            $this->getJson('/api/admin/movilizaciones?'.http_build_query(['search' => $term, 'status' => 'aprobada', 'assignment' => 'assigned']))
                ->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $id)
                ->assertJsonPath('data.0.requester_name', 'Ana Docente')
                ->assertJsonPath('data.0.route_sheet.driver_name', 'Luis Conductor')
                ->assertJsonPath('data.0.route_sheet.vehicle_plate', 'MBA-1234')
                ->assertJsonPath('data.0.route_sheet.assigned_by', 'Sofía Secretaría')
                ->assertJsonMissingPath('data.0.requester')
                ->assertJsonMissingPath('data.0.passengers')
                ->assertDontSee($teacher->email);
        }
        $replacement = $this->user('secretaria', 'Elena', 'Reasignación');
        DB::table('request_status_histories')->insert([
            'request_id' => $id, 'user_id' => $replacement->id, 'from_status' => 'aprobada',
            'to_status' => 'aprobada', 'action' => 'REASIGNACION', 'created_at' => now(),
        ]);
        // Un evento posterior ajeno a la asignación no cambia su responsable.
        DB::table('request_status_histories')->insert([
            'request_id' => $id, 'user_id' => $driverUser->id, 'from_status' => 'aprobada',
            'to_status' => 'aprobada', 'action' => 'ACEPTACION', 'created_at' => now(),
        ]);
        $this->getJson('/api/admin/movilizaciones?search=%23'.$id)->assertOk()
            ->assertJsonPath('data.0.route_sheet.assigned_by', 'Elena Reasignación')
            ->assertJsonPath('data.0.route_sheet.issued_by', 'Sofía Secretaría');
        $this->assertDatabaseCount('mobilization_requests', 2);
        $this->assertDatabaseCount('route_sheets', 1);
    }
}
