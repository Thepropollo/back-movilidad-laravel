<?php

namespace Tests\Feature;

use Database\Seeders\DemoAccountsSeeder;
use Domain\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DemoAccountsSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_crea_las_cuentas_que_faltan_sin_tocar_las_existentes(): void
    {
        $this->seed(DemoAccountsSeeder::class);
        User::where('email', 'docente2@uleam.edu.ec')->update(['first_name' => 'Editado']);

        $this->seed(DemoAccountsSeeder::class);

        $this->assertSame(9, User::count());
        $this->assertSame('Editado', User::where('email', 'docente2@uleam.edu.ec')->value('first_name'));
        $decano = User::where('email', 'facultad2@uleam.edu.ec')->firstOrFail();
        $this->assertTrue(Hash::check('password', $decano->password));
        $this->assertEqualsCanonicalizing(['responsable_facultad', 'docente'], $decano->roleNames());
    }
}
