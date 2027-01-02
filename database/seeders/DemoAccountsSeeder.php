<?php

namespace Database\Seeders;

use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Extra demo accounts behind the login page buttons. Password: "password".
 * Local and test use only, never on deploy: the password is public. Only creates what is missing and never edits existing users.
 */
class DemoAccountsSeeder extends Seeder
{
    public function run(): void
    {
        $transport = 'DIRECCIÓN DE TRANSPORTE Y MOVILIDAD';
        $education = 'FACULTAD DE CIENCIAS DE LA EDUCACIÓN';
        $engineering = 'FACULTAD DE INGENIERÍA';
        $management = 'GERENCIA ADMINISTRATIVA';

        $people = [
            ['secretaria2', '1399000101', 'Carmen Elena', 'Ruiz (Secretaría)', $transport, ['secretaria']],
            ['secretaria3', '1399000102', 'José Luis', 'Palma (Secretaría)', $transport, ['secretaria']],
            ['docente2', '1399000103', 'María Fernanda', 'Castro (Docente)', $education, ['docente']],
            ['docente3', '1399000104', 'Pedro Javier', 'Almeida (Docente)', $engineering, ['docente']],
            ['gerencia2', '1399000105', 'Carlos Eduardo', 'Bravo (Gerencia Administrativa)', $management, ['gerencia_administrativa']],
            ['gerencia3', '1399000106', 'Lucía Beatriz', 'Navarrete (Gerencia Administrativa)', $management, ['gerencia_administrativa']],
            ['mecanico3', '1399000110', 'Diana Carolina', 'Mero (Mecánica)', $transport, ['mecanico']],
            ['facultad2', '1399000111', 'Elena Patricia', 'Moreira (Facultad)', $education, ['responsable_facultad', 'docente']],
            ['facultad3', '1399000112', 'Roberto Daniel', 'Cedeño (Facultad)', $engineering, ['responsable_facultad', 'docente']],
        ];

        foreach ($people as [$alias, $nationalId, $first, $last, $faculty, $roles]) {
            $email = "{$alias}@uleam.edu.ec";

            // A taken email or national id must not abort the container start.
            if (User::withoutGlobalScopes()->where('email', $email)->orWhere('national_id', $nationalId)->exists()) {
                continue;
            }

            foreach ($roles as $name) {
                Role::firstOrCreate(['name' => $name], ['description' => $name]);
            }

            User::create([
                'email' => $email,
                'national_id' => $nationalId,
                'first_name' => $first,
                'last_name' => $last,
                'password' => Hash::make('password'),
                'faculty_institution' => $faculty,
                'role_id' => Role::where('name', $roles[0])->value('id'),
            ])->syncRoleNames($roles, $roles[0]);
        }
    }
}
