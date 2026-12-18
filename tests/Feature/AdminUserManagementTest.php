<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Domain\Auth\Support\RoleCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // La autorización de admin/usuarios y admin/roles se resuelve por la matriz rol × permiso.
        foreach (['administrador', 'secretaria', 'conductor', 'mecanico', 'docente', 'responsable_facultad', 'gerencia_administrativa', 'estudiante'] as $name) {
            Role::query()->firstOrCreate(['name' => $name], ['description' => 'Test role']);
        }
        $this->seed(PermissionSeeder::class);
    }

    private const PASSWORD = 'Strong-Test-Password-123';

    private int $sequence = 0;

    public function test_admin_creates_user_with_frontend_contract(): void
    {
        Sanctum::actingAs($this->makeUser([RoleCatalog::ADMINISTRADOR]));

        $this->postJson('/api/admin/usuarios', [
            'name' => 'Nuevo Usuario Prueba',
            'email' => 'nuevo-usuario@example.invalid',
            'password' => self::PASSWORD,
            'roles' => [RoleCatalog::DOCENTE],
            'job_title' => 'Docente',
        ])->assertCreated()
            ->assertJsonPath('user.name', 'Nuevo Usuario Prueba')
            ->assertJsonPath('user.email', 'nuevo-usuario@example.invalid')
            ->assertJsonPath('user.is_active', true)
            ->assertJsonPath('user.roles.0.name', RoleCatalog::DOCENTE);

        $user = User::where('email', 'nuevo-usuario@example.invalid')->firstOrFail();
        $this->assertSame('Nuevo', $user->first_name);
        $this->assertSame('Usuario Prueba', $user->last_name);
        $this->assertSame(10, strlen($user->national_id));
        $this->assertTrue($user->hasRole(RoleCatalog::DOCENTE));
    }

    public function test_create_accepts_legacy_role_alias_and_multiple_roles(): void
    {
        Sanctum::actingAs($this->makeUser([RoleCatalog::ADMINISTRADOR]));

        $this->postJson('/api/admin/usuarios', [
            'name' => 'Multi Rol',
            'email' => 'multi-rol@example.invalid',
            'password' => self::PASSWORD,
            'roles' => ['chofer', RoleCatalog::MECANICO],
            'job_title' => 'Mecánico',
        ])->assertCreated();

        $user = User::where('email', 'multi-rol@example.invalid')->firstOrFail();
        $this->assertTrue($user->hasRole(RoleCatalog::CONDUCTOR));
        $this->assertTrue($user->hasRole(RoleCatalog::MECANICO));
    }

    public function test_create_requires_at_least_one_role(): void
    {
        Sanctum::actingAs($this->makeUser([RoleCatalog::ADMINISTRADOR]));

        $this->postJson('/api/admin/usuarios', [
            'name' => 'Sin Rol',
            'email' => 'sin-rol@example.invalid',
            'password' => self::PASSWORD,
            'roles' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['roles']);
    }

    public function test_index_returns_paginated_list_with_contract_fields(): void
    {
        $admin = $this->makeUser([RoleCatalog::ADMINISTRADOR]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/usuarios')
            ->assertOk()
            ->assertJsonFragment(['id' => $admin->id, 'email' => $admin->email, 'is_active' => true])
            ->assertJsonFragment(['name' => RoleCatalog::ADMINISTRADOR]);
    }

    public function test_index_paginates_searches_and_counts_the_whole_directory(): void
    {
        $admin = $this->makeUser([RoleCatalog::ADMINISTRADOR]);
        $this->makeUser([RoleCatalog::DOCENTE])->update(['first_name' => 'María', 'last_name' => 'Zambrano']);
        $this->makeUser([RoleCatalog::DOCENTE])->update(['is_active' => false]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/usuarios?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('total', 3)
            ->assertJsonPath('summary.total', 3)
            ->assertJsonPath('summary.activos', 2);

        $this->getJson('/api/admin/usuarios?search=maria+zambrano')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.first_name', 'María');

        $this->getJson('/api/admin/usuarios?status=bloqueados&role='.RoleCatalog::DOCENTE)
            ->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_show_returns_single_user_in_listing_format(): void
    {
        $admin = $this->makeUser([RoleCatalog::ADMINISTRADOR]);
        $target = $this->makeUser([RoleCatalog::DOCENTE]);
        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/usuarios/{$target->id}")
            ->assertOk()
            ->assertJsonPath('id', $target->id)
            ->assertJsonPath('email', $target->email)
            ->assertJsonPath('is_active', true)
            ->assertJsonPath('roles.0.name', RoleCatalog::DOCENTE);
    }

    public function test_admin_roles_endpoint_returns_name_and_label(): void
    {
        Sanctum::actingAs($this->makeUser([RoleCatalog::ADMINISTRADOR]));

        $this->getJson('/api/admin/roles')
            ->assertOk()
            ->assertJsonFragment([
                'name' => RoleCatalog::ADMINISTRADOR,
                'label' => 'Administrador',
            ]);
    }

    public function test_secretaria_gets_403_on_user_and_role_endpoints(): void
    {
        $secretaria = $this->makeUser([RoleCatalog::SECRETARIA]);
        Sanctum::actingAs($secretaria);

        $this->getJson('/api/admin/usuarios')->assertForbidden();
        $this->getJson("/api/admin/usuarios/{$secretaria->id}")->assertForbidden();
        $this->getJson('/api/admin/roles')->assertForbidden();
        $this->postJson('/api/admin/usuarios', [
            'name' => 'X Y', 'email' => 'x@example.invalid',
            'password' => self::PASSWORD, 'roles' => [RoleCatalog::DOCENTE],
        ])->assertForbidden();
    }

    public function test_block_and_unblock_with_only_is_active(): void
    {
        Sanctum::actingAs($this->makeUser([RoleCatalog::ADMINISTRADOR]));
        $user = $this->makeUser([RoleCatalog::DOCENTE]);
        $rolesBefore = $user->roleNames();

        $this->patchJson("/api/admin/usuarios/{$user->id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('user.is_active', false);
        $this->assertFalse((bool) $user->fresh()->is_active);
        $this->assertSame($rolesBefore, $user->fresh()->roleNames());

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(401);

        Sanctum::actingAs($this->makeUser([RoleCatalog::ADMINISTRADOR]));
        $this->patchJson("/api/admin/usuarios/{$user->id}", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('user.is_active', true);
        $this->assertTrue((bool) $user->fresh()->is_active);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertOk();
    }

    public function test_blocking_revokes_existing_tokens(): void
    {
        $user = $this->makeUser([RoleCatalog::DOCENTE]);
        $user->createToken('session');
        $this->assertSame(1, $user->tokens()->count());

        Sanctum::actingAs($this->makeUser([RoleCatalog::ADMINISTRADOR]));
        $this->patchJson("/api/admin/usuarios/{$user->id}", ['is_active' => false])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_assign_roles_by_name_replaces_the_set(): void
    {
        Sanctum::actingAs($this->makeUser([RoleCatalog::ADMINISTRADOR]));
        $user = $this->makeUser([RoleCatalog::DOCENTE, RoleCatalog::ESTUDIANTE]);

        $this->patchJson("/api/admin/usuarios/{$user->id}", [
            'roles' => ['pasajero', RoleCatalog::RESPONSABLE_FACULTAD],
        ])->assertOk();

        $fresh = $user->fresh();
        $this->assertEqualsCanonicalizing(
            [RoleCatalog::ESTUDIANTE, RoleCatalog::RESPONSABLE_FACULTAD],
            $fresh->roleNames(),
        );
        $this->assertFalse($fresh->hasRole(RoleCatalog::DOCENTE));
        $this->assertTrue((bool) $fresh->is_active);
    }

    public function test_partial_patch_changes_only_sent_fields(): void
    {
        Sanctum::actingAs($this->makeUser([RoleCatalog::ADMINISTRADOR]));
        $user = $this->makeUser([RoleCatalog::DOCENTE]);
        $originalEmail = $user->email;

        $this->patchJson("/api/admin/usuarios/{$user->id}", ['first_name' => 'Cambiado'])
            ->assertOk()
            ->assertJsonPath('user.name', 'Cambiado Usuario');

        $fresh = $user->fresh();
        $this->assertSame('Cambiado', $fresh->first_name);
        $this->assertSame($originalEmail, $fresh->email);
        $this->assertTrue($fresh->hasRole(RoleCatalog::DOCENTE));
    }

    public function test_administrador_cannot_remove_own_role_or_block_himself(): void
    {
        $admin = $this->makeUser([RoleCatalog::ADMINISTRADOR]);
        Sanctum::actingAs($admin);

        $this->patchJson("/api/admin/usuarios/{$admin->id}", [
            'roles' => [RoleCatalog::DOCENTE],
        ])->assertStatus(422)
            ->assertJsonFragment(['message' => 'No puede quitarse su propio rol de administrador.']);

        $this->patchJson("/api/admin/usuarios/{$admin->id}", [
            'is_active' => false,
        ])->assertStatus(422)
            ->assertJsonFragment(['message' => 'No puede desactivar su propia cuenta.']);

        $this->assertTrue($admin->fresh()->hasRole(RoleCatalog::ADMINISTRADOR));
        $this->assertTrue((bool) $admin->fresh()->is_active);
    }

    public function test_assigning_conductor_to_pure_mecanico_is_rejected(): void
    {
        Sanctum::actingAs($this->makeUser([RoleCatalog::ADMINISTRADOR]));
        $mecanico = $this->makeUser([RoleCatalog::MECANICO]);

        $this->patchJson("/api/admin/usuarios/{$mecanico->id}", [
            'roles' => [RoleCatalog::CONDUCTOR],
        ])->assertStatus(422)
            ->assertJsonFragment(['message' => 'Un mecánico puro no puede recibir el rol de conductor.']);

        $this->assertTrue($mecanico->fresh()->hasRole(RoleCatalog::MECANICO));
        $this->assertFalse($mecanico->fresh()->hasRole(RoleCatalog::CONDUCTOR));
    }

    private function roleId(string $name): int
    {
        return Role::query()->firstOrCreate(['name' => $name], ['description' => 'Test role'])->id;
    }

    /** @param  list<string>  $roleNames */
    private function makeUser(array $roleNames): User
    {
        $roles = collect($roleNames)->map(fn (string $name) => Role::query()->firstOrCreate(
            ['name' => $name],
            ['description' => 'Test role'],
        ));

        $this->sequence++;

        $user = User::create([
            'national_id' => str_pad((string) $this->sequence, 10, '0', STR_PAD_LEFT),
            'first_name' => 'Test',
            'last_name' => 'Usuario',
            'email' => "admin-test-{$this->sequence}@example.invalid",
            'password' => self::PASSWORD,
            'faculty_institution' => 'Test',
            'role_id' => $roles->first()->id,
            'is_active' => true,
        ]);

        $user->syncRoleNames($roleNames, $roleNames[0]);

        return $user->fresh();
    }
}
