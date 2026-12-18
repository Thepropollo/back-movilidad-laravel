<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Verifica que la matriz rol × permiso gobierna los controladores migrados
 * (ya no existen checks hasRole internos que rechacen a un rol con permiso).
 */
class PermissionGatingTest extends TestCase
{
    use RefreshDatabase;

    private const ROLE_NAMES = [
        'administrador', 'secretaria', 'conductor', 'mecanico', 'docente',
        'responsable_facultad', 'gerencia_administrativa', 'estudiante',
        'solicitante', 'rector', 'jefe_transporte', 'chofer', 'pasajero',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ROLE_NAMES as $name) {
            Role::query()->firstOrCreate(['name' => $name], ['description' => 'Test role']);
        }

        $this->seed(PermissionSeeder::class);
    }

    public function test_permission_denied_response_matches_middleware_shape(): void
    {
        Sanctum::actingAs($this->makeUser(['docente']));

        $this->getJson('/api/reportes/kpis')
            ->assertForbidden()
            ->assertExactJson([
                'status' => 'error',
                'message' => 'No tiene permisos para esta acción.',
            ]);
    }

    public function test_admin_controllers_follow_permissions(): void
    {
        Sanctum::actingAs($this->makeUser(['secretaria']));
        $this->getJson('/api/reportes/kpis')->assertOk();
        $this->getJson('/api/reportes/facultades')->assertOk();
        $this->getJson('/api/logs-sistema')->assertOk();
        $this->getJson('/api/vehicles')->assertOk();
        $this->getJson('/api/drivers')->assertOk();
        $this->getJson('/api/tarifas')->assertOk();

        Sanctum::actingAs($this->makeUser(['docente']));
        $this->getJson('/api/reportes/kpis')->assertForbidden();
        $this->getJson('/api/logs-sistema')->assertForbidden();
        $this->getJson('/api/vehicles')->assertForbidden();
        $this->getJson('/api/tarifas')->assertForbidden();

        Sanctum::actingAs($this->makeUser(['administrador']));
        $this->getJson('/api/admin/usuarios')->assertOk();
        $this->getJson('/api/admin/roles')->assertOk();
    }

    public function test_reportes_viajes_and_mensual_exclude_docente_even_though_route_allows_informes(): void
    {
        Sanctum::actingAs($this->makeUser(['docente']));
        $this->getJson('/api/reportes/viajes')->assertForbidden();
        $this->getJson('/api/reportes/mensual')->assertForbidden();

        Sanctum::actingAs($this->makeUser(['secretaria']));
        $this->getJson('/api/reportes/viajes')->assertOk();
        $this->getJson('/api/reportes/mensual')->assertOk();

        Sanctum::actingAs($this->makeUser(['gerencia_administrativa']));
        $this->getJson('/api/reportes/viajes')->assertOk();
        $this->getJson('/api/reportes/mensual')->assertOk();
    }

    public function test_fleet_and_workshop_reports_follow_permissions(): void
    {
        Sanctum::actingAs($this->makeUser(['mecanico']));
        $this->getJson('/api/reportes/aceite')->assertOk();
        $this->getJson('/api/reportes/novedades')->assertOk();

        Sanctum::actingAs($this->makeUser(['conductor']));
        $this->getJson('/api/reportes/aceite')->assertForbidden();
        $this->getJson('/api/reportes/novedades')->assertOk();

        Sanctum::actingAs($this->makeUser(['docente']));
        $this->getJson('/api/reportes/novedades')->assertForbidden();
    }

    public function test_route_map_and_documents_follow_permissions(): void
    {
        Sanctum::actingAs($this->makeUser(['estudiante']));
        $this->getJson('/api/mapas/viajes')->assertOk();

        Sanctum::actingAs($this->makeUser(['docente']));
        $this->getJson('/api/mapas/viajes')->assertOk();
        $this->getJson('/api/documentos')->assertOk();
    }

    public function test_removing_tarifas_permission_from_secretaria_blocks_and_restoring_allows(): void
    {
        $secretaria = Role::where('name', 'secretaria')->firstOrFail();
        $secretariaUser = $this->makeUser(['secretaria']);
        $admin = $this->makeUser(['administrador']);

        Sanctum::actingAs($secretariaUser);
        $this->getJson('/api/tarifas')->assertOk();

        $keys = array_values(array_diff($secretaria->permissions()->pluck('key')->all(), ['tarifas.gestionar']));
        Sanctum::actingAs($admin);
        $this->putPermissions($secretaria->id, $keys)->assertOk();

        Sanctum::actingAs($secretariaUser);
        $this->getJson('/api/tarifas')->assertForbidden();

        Sanctum::actingAs($admin);
        $this->putPermissions($secretaria->id, array_merge($keys, ['tarifas.gestionar']))->assertOk();

        Sanctum::actingAs($secretariaUser);
        $this->getJson('/api/tarifas')->assertOk();
    }

    public function test_removing_informes_viajes_from_gerencia_administrativa_blocks_controller_and_restoring_allows(): void
    {
        $gerencia = Role::where('name', 'gerencia_administrativa')->firstOrFail();
        $gerenciaUser = $this->makeUser(['gerencia_administrativa']);
        $admin = $this->makeUser(['administrador']);

        Sanctum::actingAs($gerenciaUser);
        $this->getJson('/api/reportes/viajes')->assertOk();

        $keys = array_values(array_diff($gerencia->permissions()->pluck('key')->all(), ['informes.viajes']));
        Sanctum::actingAs($admin);
        $this->putPermissions($gerencia->id, $keys)->assertOk();

        Sanctum::actingAs($gerenciaUser);
        $this->getJson('/api/reportes/viajes')->assertForbidden();

        Sanctum::actingAs($admin);
        $this->putPermissions($gerencia->id, array_merge($keys, ['informes.viajes']))->assertOk();

        Sanctum::actingAs($gerenciaUser);
        $this->getJson('/api/reportes/viajes')->assertOk();
    }

    public function test_granting_tarifas_permission_to_docente_opens_tarifas(): void
    {
        $docente = Role::where('name', 'docente')->firstOrFail();
        $docenteUser = $this->makeUser(['docente']);
        $admin = $this->makeUser(['administrador']);

        Sanctum::actingAs($docenteUser);
        $this->getJson('/api/tarifas')->assertForbidden();

        $keys = array_merge($docente->permissions()->pluck('key')->all(), ['tarifas.gestionar']);
        Sanctum::actingAs($admin);
        $this->putPermissions($docente->id, $keys)->assertOk();

        Sanctum::actingAs($docenteUser);
        $this->getJson('/api/tarifas')->assertOk();
    }

    public function test_granting_informes_viajes_to_docente_opens_controller_check(): void
    {
        $docente = Role::where('name', 'docente')->firstOrFail();
        $docenteUser = $this->makeUser(['docente']);
        $admin = $this->makeUser(['administrador']);

        Sanctum::actingAs($docenteUser);
        $this->getJson('/api/reportes/viajes')->assertForbidden();

        $keys = array_merge($docente->permissions()->pluck('key')->all(), ['informes.viajes']);
        Sanctum::actingAs($admin);
        $this->putPermissions($docente->id, $keys)->assertOk();

        Sanctum::actingAs($docenteUser);
        $this->getJson('/api/reportes/viajes')->assertOk();
    }

    /** @param list<string> $keys */
    private function putPermissions(int $roleId, array $keys)
    {
        return $this->putJson("/api/admin/roles/{$roleId}/permisos", ['permissions' => $keys]);
    }

    /** @param list<string> $roleNames */
    private function makeUser(array $roleNames): User
    {
        static $sequence = 0;
        $sequence++;

        $primary = Role::query()->where('name', $roleNames[0])->firstOrFail();

        $user = User::create([
            'national_id' => str_pad((string) (7000 + $sequence), 10, '0', STR_PAD_LEFT),
            'first_name' => 'Gating',
            'last_name' => 'Test',
            'email' => "gating-test-{$sequence}@example.invalid",
            'password' => 'Strong-Test-Password-123',
            'faculty_institution' => 'Test',
            'role_id' => $primary->id,
            'is_active' => true,
        ]);

        $user->syncRoleNames($roleNames, $roleNames[0]);

        return $user;
    }
}
