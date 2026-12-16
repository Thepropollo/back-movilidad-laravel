<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SolicitudesPaginationAndLoginThrottleTest extends TestCase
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

    public function test_solicitudes_list_is_paginated_and_per_page_is_capped(): void
    {
        $user = $this->makeUser('secretaria');
        Sanctum::actingAs($user);

        foreach (range(1, 12) as $i) {
            DB::table('mobilization_requests')->insert([
                'requester_id' => $user->id,
                'mobilization_type' => 'interna',
                'origin' => 'MANTA',
                'destination' => "DESTINO {$i}",
                'travel_reason' => 'Prueba de paginación',
                'departure_date' => now()->addDays(10)->toDateString(),
                'return_date' => now()->addDays(11)->toDateString(),
                'estimated_days' => 1,
                'projected_cost' => 0,
                'status' => 'pendiente_rectorado',
                'created_at' => now(),
            ]);
        }

        $this->getJson('/api/solicitudes?per_page=5')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('per_page', 5)
            ->assertJsonPath('total', 12)
            ->assertJsonPath('last_page', 3);

        $this->getJson('/api/solicitudes?per_page=100000')
            ->assertOk()
            ->assertJsonPath('per_page', 100)
            ->assertJsonCount(12, 'data');
    }

    public function test_login_is_limited_to_ten_attempts_per_email_and_ip(): void
    {
        $this->makeUser('conductor', 'Strong-Test-Password-123', 'campus-a@example.invalid');

        foreach (range(1, 10) as $_) {
            $this->postJson('/api/login', ['email' => 'campus-a@example.invalid', 'password' => 'wrong-password'])
                ->assertStatus(401);
        }

        $this->postJson('/api/login', ['email' => 'CAMPUS-A@example.invalid', 'password' => 'wrong-password'])
            ->assertStatus(429);
    }

    public function test_login_limit_does_not_block_other_users_from_same_ip(): void
    {
        $this->makeUser('conductor', 'Strong-Test-Password-123', 'campus-b@example.invalid');
        $this->makeUser('conductor', 'Strong-Test-Password-123', 'campus-c@example.invalid');

        foreach (range(1, 10) as $_) {
            $this->postJson('/api/login', ['email' => 'campus-b@example.invalid', 'password' => 'wrong-password']);
        }

        $this->postJson('/api/login', ['email' => 'campus-c@example.invalid', 'password' => 'Strong-Test-Password-123'])
            ->assertOk();
    }

    public function test_disabled_account_is_told_only_with_the_right_password(): void
    {
        $user = $this->makeUser('docente', email: 'disabled@example.invalid');
        $user->update(['is_active' => false]);

        $this->postJson('/api/login', ['email' => 'disabled@example.invalid', 'password' => 'wrong-password-1'])
            ->assertStatus(401)->assertJsonPath('message', 'Las credenciales proporcionadas son incorrectas.');
        $this->postJson('/api/login', ['email' => 'disabled@example.invalid', 'password' => 'Strong-Test-Password-123'])
            ->assertStatus(401)->assertJsonPath('message', 'Su cuenta está desactivada. Contacte al administrador.');
    }

    private function makeUser(string $roleName, string $password = 'Strong-Test-Password-123', ?string $email = null): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        static $sequence = 0;
        $sequence++;

        $user = User::create([
            'national_id' => str_pad((string) (900 + $sequence), 10, '0', STR_PAD_LEFT),
            'first_name' => 'Role',
            'last_name' => 'Test',
            'email' => $email ?? "pag-test-{$sequence}@example.invalid",
            'password' => $password,
            'faculty_institution' => 'Test',
            'role_id' => $role->id,
            'is_active' => true,
        ]);
        $user->syncRoleNames([$roleName], $roleName);

        return $user;
    }
}
