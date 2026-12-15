<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Domain\Auth\Models\AuditRequestLog;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditRequestLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['administrador', 'secretaria', 'conductor'] as $name) {
            Role::query()->firstOrCreate(['name' => $name], ['description' => 'Test role']);
        }
        $this->seed(PermissionSeeder::class);
    }

    public function test_authenticated_post_is_logged_with_user_and_method(): void
    {
        $user = $this->makeUser('secretaria');
        Sanctum::actingAs($user);

        $this->postJson('/api/logout')->assertOk();

        $this->assertDatabaseHas('audit_request_logs', [
            'user_id' => $user->id,
            'user_name' => 'Role Test',
            'method' => 'POST',
            'path' => 'api/logout',
            'status_code' => 200,
        ]);
    }

    public function test_password_is_redacted_in_payload(): void
    {
        $this->makeUser('conductor', 'Strong-Test-Password-123', 'login@example.invalid');

        $this->postJson('/api/login', [
            'email' => 'login@example.invalid',
            'password' => 'Strong-Test-Password-123',
        ])->assertOk();

        $log = AuditRequestLog::query()->where('path', 'api/login')->firstOrFail();
        $this->assertSame('[REDACTED]', $log->payload['password']);
        $this->assertSame('login@example.invalid', $log->payload['email']);
    }

    public function test_successful_login_is_logged_with_the_user(): void
    {
        $user = $this->makeUser('conductor', 'Strong-Test-Password-123', 'ok-login@example.invalid');

        $this->postJson('/api/login', [
            'email' => 'ok-login@example.invalid',
            'password' => 'Strong-Test-Password-123',
        ])->assertOk();

        $this->assertDatabaseHas('audit_request_logs', [
            'user_id' => $user->id,
            'user_name' => 'Role Test',
            'user_email' => 'ok-login@example.invalid',
            'path' => 'api/login',
        ]);
    }

    public function test_failed_login_is_logged_as_intento_fallido_with_the_email(): void
    {
        $this->makeUser('conductor', 'Strong-Test-Password-123', 'bad-login@example.invalid');

        $this->postJson('/api/login', [
            'email' => 'bad-login@example.invalid',
            'password' => 'Wrong-Password-999',
        ])->assertStatus(401);

        $this->assertDatabaseHas('audit_request_logs', [
            'user_id' => null,
            'user_name' => 'Intento fallido',
            'user_email' => 'bad-login@example.invalid',
            'path' => 'api/login',
        ]);
    }

    public function test_password_never_appears_in_the_stored_row(): void
    {
        $this->makeUser('conductor', 'Strong-Test-Password-123', 'secret-check@example.invalid');

        $this->postJson('/api/login', [
            'email' => 'secret-check@example.invalid',
            'password' => 'Strong-Test-Password-123',
        ])->assertOk();

        $row = AuditRequestLog::query()->where('path', 'api/login')->firstOrFail();
        $this->assertStringNotContainsString('Strong-Test-Password-123', json_encode($row->getAttributes()));
    }

    public function test_method_filter_returns_only_requested_method(): void
    {
        Sanctum::actingAs($this->makeUser('secretaria'));
        AuditRequestLog::create(['user_name' => 'A', 'method' => 'DELETE', 'path' => 'api/x/{id}', 'status_code' => 200]);
        AuditRequestLog::create(['user_name' => 'A', 'method' => 'POST', 'path' => 'api/x', 'status_code' => 201]);

        $response = $this->getJson('/api/auditoria/peticiones?method=DELETE')->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame(['DELETE'], collect($response->json('data'))->pluck('method')->unique()->values()->all());
    }

    public function test_user_without_permission_gets_403_on_listing(): void
    {
        Sanctum::actingAs($this->makeUser('conductor'));

        $this->getJson('/api/auditoria/peticiones')->assertForbidden();
    }

    public function test_get_request_does_not_create_a_row(): void
    {
        Sanctum::actingAs($this->makeUser('secretaria'));

        $this->getJson('/api/me')->assertOk();

        $this->assertSame(0, AuditRequestLog::query()->count());
    }

    private function makeUser(string $roleName, string $password = 'Strong-Test-Password-123', ?string $email = null): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        static $sequence = 0;
        $sequence++;

        $user = User::create([
            'national_id' => str_pad((string) $sequence, 10, '0', STR_PAD_LEFT),
            'first_name' => 'Role',
            'last_name' => 'Test',
            'email' => $email ?? "audit-test-{$sequence}@example.invalid",
            'password' => $password,
            'faculty_institution' => 'Test',
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        $user->syncRoleNames([$roleName], $roleName);

        return $user;
    }
}
