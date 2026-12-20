<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegisterEmailDomainRoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_role_follows_the_institutional_email_domain(): void
    {
        $this->register('1710034065', 'profe.nuevo@uleam.edu.ec')->assertCreated();
        $this->register('0926687856', 'e0962735635@live.uleam.edu.ec')->assertCreated();

        $this->assertSame(['docente'], User::where('email', 'profe.nuevo@uleam.edu.ec')->first()->roleNames());
        $this->assertSame(['estudiante'], User::where('email', 'e0962735635@live.uleam.edu.ec')->first()->roleNames());
    }

    public function test_other_domains_cannot_register(): void
    {
        $this->register('1710034065', 'alguien@gmail.com')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertNull(User::where('email', 'alguien@gmail.com')->first());
    }

    private function register(string $nationalId, string $email)
    {
        return $this->postJson('/api/register', [
            'national_id' => $nationalId,
            'first_name' => 'Nombre',
            'last_name' => 'Apellido',
            'email' => $email,
            'password' => 'ClaveSegura2026',
            'faculty_institution' => 'FACULTAD DE CIENCIAS INFORMATICAS',
        ]);
    }
}
