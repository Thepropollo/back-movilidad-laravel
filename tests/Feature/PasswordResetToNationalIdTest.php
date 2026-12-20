<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Domain\Auth\Support\RoleCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PasswordResetToNationalIdTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Strong-Test-Password-123';

    private const NATIONAL_ID = '1717171717';

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['administrador', 'secretaria', 'conductor', 'mecanico', 'docente', 'responsable_facultad', 'gerencia_administrativa', 'estudiante'] as $name) {
            Role::query()->firstOrCreate(['name' => $name], ['description' => 'Test role']);
        }
        $this->seed(PermissionSeeder::class);
    }

    public function test_admin_reset_forces_national_id_login_and_password_change(): void
    {
        $admin = $this->makeUser([RoleCatalog::ADMINISTRADOR], 'admin@example.invalid');
        $target = $this->makeUser([RoleCatalog::DOCENTE], 'docente@example.invalid', self::NATIONAL_ID);
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/usuarios/{$target->id}/restablecer-contrasena")
            ->assertOk()
            ->assertJsonPath('message', 'Contraseña restablecida a la cédula del usuario. Deberá cambiarla al ingresar.');

        // Sanctum::actingAs deja al admin en el guard; se limpia para probar con el token del usuario.
        $this->app['auth']->forgetGuards();

        $login = $this->postJson('/api/login', [
            'email' => 'docente@example.invalid',
            'password' => self::NATIONAL_ID,
        ])->assertOk();

        $this->assertTrue($login->json('data.user.must_change_password'));
        $token = $login->json('data.access_token');

        $this->withToken($token)->getJson('/api/admin/roles')
            ->assertForbidden()
            ->assertJsonPath('code', 'password_change_required');

        $this->withToken($token)->getJson('/api/me')->assertOk();
    }

    public function test_change_password_clears_flag_and_unblocks_routes(): void
    {
        $user = $this->makeUser([RoleCatalog::DOCENTE], 'docente@example.invalid', self::NATIONAL_ID);
        $user->forceFill(['password' => self::NATIONAL_ID, 'must_change_password' => true])->save();
        Sanctum::actingAs($user);

        $this->postJson('/api/cambiar-contrasena', [
            'current_password' => self::NATIONAL_ID,
            'password' => 'Nueva-Clave-Propia-456',
            'password_confirmation' => 'Nueva-Clave-Propia-456',
        ])->assertOk()
            ->assertJsonPath('data.user.must_change_password', false);

        $this->assertFalse($user->fresh()->must_change_password);
        $this->getJson('/api/admin/roles')->assertForbidden()->assertJsonMissing(['code' => 'password_change_required']);
    }

    public function test_change_password_rejects_national_id_as_new_password(): void
    {
        $user = $this->makeUser([RoleCatalog::DOCENTE], 'docente@example.invalid', self::NATIONAL_ID);
        $user->forceFill(['password' => self::NATIONAL_ID, 'must_change_password' => true])->save();
        Sanctum::actingAs($user);

        // La cédula (10 caracteres) también incumple el mínimo de 12; se valida que no se acepte.
        $this->postJson('/api/cambiar-contrasena', [
            'current_password' => self::NATIONAL_ID,
            'password' => self::NATIONAL_ID,
            'password_confirmation' => self::NATIONAL_ID,
        ])->assertStatus(422);

        $this->assertTrue($user->fresh()->must_change_password);
    }

    public function test_user_without_national_id_cannot_be_reset(): void
    {
        $admin = $this->makeUser([RoleCatalog::ADMINISTRADOR], 'admin@example.invalid');
        $target = $this->makeUser([RoleCatalog::DOCENTE], 'sin-cedula@example.invalid');
        $target->forceFill(['national_id' => ''])->save();
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/usuarios/{$target->id}/restablecer-contrasena")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['national_id']);
    }

    public function test_non_admin_cannot_reset_password(): void
    {
        $docente = $this->makeUser([RoleCatalog::DOCENTE], 'docente@example.invalid');
        $target = $this->makeUser([RoleCatalog::CONDUCTOR], 'conductor@example.invalid');
        Sanctum::actingAs($docente);

        $this->postJson("/api/admin/usuarios/{$target->id}/restablecer-contrasena")->assertForbidden();
    }

    public function test_reset_revokes_previous_tokens(): void
    {
        $admin = $this->makeUser([RoleCatalog::ADMINISTRADOR], 'admin@example.invalid');
        $target = $this->makeUser([RoleCatalog::DOCENTE], 'docente@example.invalid');
        $target->createToken('sesion-previa');
        $this->assertSame(1, $target->tokens()->count());

        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/usuarios/{$target->id}/restablecer-contrasena")->assertOk();

        $this->assertSame(0, $target->tokens()->count());
    }

    private function makeUser(array $roleNames, string $email, ?string $nationalId = null): User
    {
        $this->sequence++;

        $roles = collect($roleNames)->map(fn (string $name) => Role::query()->firstOrCreate(
            ['name' => $name],
            ['description' => 'Test role'],
        ));

        $user = User::create([
            'national_id' => $nationalId ?? str_pad((string) $this->sequence, 10, '0', STR_PAD_LEFT),
            'first_name' => 'Test',
            'last_name' => 'Usuario',
            'email' => $email,
            'password' => self::PASSWORD,
            'faculty_institution' => 'Test',
            'role_id' => $roles->first()->id,
            'is_active' => true,
        ]);

        $user->syncRoleNames($roleNames, $roleNames[0]);

        return $user->fresh();
    }
}
