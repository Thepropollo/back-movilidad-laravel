<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Domain\Auth\Models\Permission;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Domain\Auth\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RolePermissionMatrixTest extends TestCase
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

    public function test_default_matrix_reproduces_current_route_access(): void
    {
        $cases = [
            ['secretaria', 'GET', '/api/reportes/kpis', true],
            ['conductor', 'GET', '/api/reportes/kpis', false],
            ['docente', 'GET', '/api/tarifas', false],
            ['mecanico', 'GET', '/api/ordenes-taller', true],
            ['gerencia_administrativa', 'PATCH', '/api/solicitudes/1/aprobar-gerencia', true],
            ['docente', 'PATCH', '/api/solicitudes/1/aprobar-gerencia', false],
            ['secretaria', 'GET', '/api/logs-sistema', true],
            ['estudiante', 'GET', '/api/mis-invitaciones', true],
            ['gerencia_administrativa', 'GET', '/api/reportes/mensual', true],
            ['conductor', 'GET', '/api/mis-compensaciones', true],
            ['administrador', 'GET', '/api/reportes/kpis', false],
            ['administrador', 'GET', '/api/admin/usuarios', true],
        ];

        foreach ($cases as [$role, $method, $uri, $allowed]) {
            Sanctum::actingAs($this->makeUser([$role]));

            $status = $this->json($method, $uri)->getStatusCode();

            if ($allowed) {
                $this->assertNotSame(403, $status, "{$role} debería acceder a {$method} {$uri}");
            } else {
                $this->assertSame(403, $status, "{$role} no debería acceder a {$method} {$uri}");
            }
        }
    }

    public function test_seeded_default_matrix_matches_route_roles_for_secretaria_and_alias(): void
    {
        $secretaria = Role::where('name', 'secretaria')->firstOrFail();
        $this->assertEqualsCanonicalizing(
            PermissionCatalog::DEFAULT_ROLE_PERMISSIONS['secretaria'],
            $secretaria->permissions()->pluck('key')->all(),
        );

        Sanctum::actingAs($this->makeUser(['jefe_transporte']));
        $this->getJson('/api/reportes/kpis')->assertOk();
    }

    public function test_removing_permission_from_role_blocks_and_restoring_allows(): void
    {
        $secretaria = Role::where('name', 'secretaria')->firstOrFail();
        $secretariaUser = $this->makeUser(['secretaria']);
        $admin = $this->makeUser(['administrador']);

        Sanctum::actingAs($secretariaUser);
        $this->getJson('/api/reportes/kpis')->assertOk();

        $keys = array_values(array_diff(
            $secretaria->permissions()->pluck('key')->all(),
            ['informes.kpis'],
        ));
        Sanctum::actingAs($admin);
        $this->putPermissions($secretaria->id, $keys)->assertOk();

        Sanctum::actingAs($secretariaUser);
        $this->getJson('/api/reportes/kpis')->assertForbidden();

        Sanctum::actingAs($admin);
        $this->putPermissions($secretaria->id, array_merge($keys, ['informes.kpis']))->assertOk();

        Sanctum::actingAs($secretariaUser);
        $this->getJson('/api/reportes/kpis')->assertOk();
    }

    public function test_user_with_two_roles_gets_the_union_of_permissions(): void
    {
        Sanctum::actingAs($this->makeUser(['docente']));
        $this->getJson('/api/reportes/kpis')->assertForbidden();

        Sanctum::actingAs($this->makeUser(['docente', 'secretaria']));
        $this->getJson('/api/reportes/kpis')->assertOk();
        $this->getJson('/api/reportes/mensual')->assertOk();
    }

    public function test_administrador_cannot_lose_roles_gestionar_or_usuarios_gestionar(): void
    {
        $admin = Role::where('name', 'administrador')->firstOrFail();
        Sanctum::actingAs($this->makeUser(['administrador']));

        $this->putPermissions($admin->id, ['usuarios.gestionar'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No se puede quitar el permiso «roles.gestionar» al rol administrador.');

        $this->putPermissions($admin->id, ['roles.gestionar'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No se puede quitar el permiso «usuarios.gestionar» al rol administrador.');

        $this->putPermissions($admin->id, [])->assertStatus(422);
    }

    public function test_secretaria_without_roles_gestionar_gets_403_on_admin_roles(): void
    {
        Sanctum::actingAs($this->makeUser(['secretaria']));

        $this->getJson('/api/admin/roles')->assertForbidden();
        $this->getJson('/api/admin/permisos')->assertForbidden();
        $this->putPermissions(Role::where('name', 'docente')->value('id'), [])->assertForbidden();
    }

    public function test_admin_roles_listing_exposes_permissions_and_catalog_endpoint(): void
    {
        Sanctum::actingAs($this->makeUser(['administrador']));

        $roles = $this->getJson('/api/admin/roles')->assertOk()->json();
        $secretaria = collect($roles)->firstWhere('name', 'secretaria');
        $this->assertContains('informes.kpis', $secretaria['permissions']);
        $this->assertArrayHasKey('label', $secretaria);

        $catalog = $this->getJson('/api/admin/permisos')->assertOk()->json();
        $this->assertCount(count(PermissionCatalog::keys()), $catalog);
        $this->assertArrayHasKey('key', $catalog[0]);
        $this->assertArrayHasKey('description', $catalog[0]);
        $this->assertArrayHasKey('group', $catalog[0]);
    }

    public function test_put_rejects_unknown_permission_keys_and_alias_roles(): void
    {
        Sanctum::actingAs($this->makeUser(['administrador']));

        $this->putPermissions(Role::where('name', 'docente')->value('id'), ['no.existe'])
            ->assertStatus(422);

        $this->putPermissions(Role::where('name', 'chofer')->value('id'), ['conductor.operar'])
            ->assertStatus(422)
            ->assertJsonPath('message', '«chofer» es un alias de «conductor». Edite los permisos del rol «conductor».');
    }

    public function test_seeder_is_idempotent_and_keeps_matrix_edits(): void
    {
        $docente = Role::where('name', 'docente')->firstOrFail();
        $docente->permissions()->sync([]);

        $this->seed(PermissionSeeder::class);

        $this->assertSame(count(PermissionCatalog::keys()), Permission::count());
        $this->assertSame([], $docente->fresh()->permissions()->pluck('key')->all());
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
            'national_id' => str_pad((string) (5000 + $sequence), 10, '0', STR_PAD_LEFT),
            'first_name' => 'Matrix',
            'last_name' => 'Test',
            'email' => "matrix-test-{$sequence}@example.invalid",
            'password' => 'Strong-Test-Password-123',
            'faculty_institution' => 'Test',
            'role_id' => $primary->id,
            'is_active' => true,
        ]);

        $user->syncRoleNames($roleNames, $roleNames[0]);

        return $user;
    }
}
