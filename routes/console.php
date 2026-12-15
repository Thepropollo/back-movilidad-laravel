<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Domain\Auth\Actions\CreateInitialSecretariatUserAction;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('app:bootstrap-secretaria', function (CreateInitialSecretariatUserAction $action) {
    $data = [
        'national_id' => trim((string) $this->ask('Cédula de la persona responsable')),
        'first_name' => trim((string) $this->ask('Nombres')),
        'last_name' => trim((string) $this->ask('Apellidos')),
        'email' => trim((string) $this->ask('Correo institucional')),
        'faculty_institution' => trim((string) $this->ask('Unidad institucional')),
    ];

    $password = (string) $this->secret('Contraseña inicial (no se mostrará)');
    $passwordConfirmation = (string) $this->secret('Repita la contraseña');
    $data['password'] = $password;

    $validator = Validator::make($data + ['password_confirmation' => $passwordConfirmation], [
        'national_id' => ['required', 'digits:10', 'unique:users,national_id'],
        'first_name' => ['required', 'string', 'max:100'],
        'last_name' => ['required', 'string', 'max:100'],
        'email' => ['required', 'email', 'max:100', 'unique:users,email'],
        'faculty_institution' => ['required', 'string', 'max:150'],
        'password' => ['required', 'string', Password::min(12)->letters()->numbers(), 'same:password_confirmation'],
    ]);

    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return Command::FAILURE;
    }

    try {
        $action->execute($data);
    } catch (Throwable) {
        $this->error('No se pudo crear la cuenta inicial. Verifique que las migraciones estén aplicadas y que no exista ya una cuenta de Secretaría.');

        return Command::FAILURE;
    }

    $this->info('Se creó la cuenta inicial de Secretaría. Guarde la contraseña en un gestor seguro.');

    return Command::SUCCESS;
})->purpose('Crear de forma interactiva la primera cuenta privilegiada de Secretaría');

Artisan::command('app:reset-password', function () {
    $email = mb_strtolower(trim((string) $this->ask('Correo de la cuenta')));
    $user = \Domain\Auth\Models\User::where('email', $email)->first();
    if (! $user) {
        $this->error('No existe una cuenta con ese correo.');

        return Command::FAILURE;
    }

    $password = (string) $this->secret('Nueva contraseña (no se mostrará)');
    $validator = Validator::make(
        ['password' => $password, 'password_confirmation' => (string) $this->secret('Repita la contraseña')],
        ['password' => ['required', 'string', Password::min(12)->letters()->numbers(), 'same:password_confirmation']],
    );
    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return Command::FAILURE;
    }

    $user->forceFill(['password' => $password, 'is_active' => true])->save(); // 'hashed' cast hashes it
    $user->tokens()->delete(); // close any open sessions

    $this->info("Contraseña actualizada para {$user->email}. Las sesiones abiertas se cerraron.");

    return Command::SUCCESS;
})->purpose('Cambiar la contraseña de una cuenta desde el servidor');

// shortcut: demo-only account holding every role; remove it before real use.
Artisan::command('app:create-superuser', function () {
    $data = [
        'national_id' => trim((string) $this->ask('Cédula')),
        'first_name' => trim((string) $this->ask('Nombres')),
        'last_name' => trim((string) $this->ask('Apellidos')),
        'email' => mb_strtolower(trim((string) $this->ask('Correo'))),
        'password' => (string) $this->secret('Contraseña (no se mostrará)'),
    ];

    $validator = Validator::make($data + ['password_confirmation' => (string) $this->secret('Repita la contraseña')], [
        'national_id' => ['required', 'unique:users,national_id', new \App\Rules\EcuadorianNationalId],
        'first_name' => ['required', 'string', 'max:100'],
        'last_name' => ['required', 'string', 'max:100'],
        'email' => ['required', 'email', 'max:100', 'unique:users,email'],
        'password' => ['required', 'string', Password::min(12)->letters()->numbers(), 'same:password_confirmation'],
    ]);
    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return Command::FAILURE;
    }

    $roles = ['secretaria', 'conductor', 'mecanico', 'docente', 'responsable_facultad', 'vicerrector', 'estudiante'];
    $user = \Illuminate\Support\Facades\DB::transaction(function () use ($data, $roles) {
        $user = \Domain\Auth\Models\User::create($data + ['faculty_institution' => 'Demo', 'is_active' => true]);
        $user->syncRoleNames($roles, 'secretaria');
        \Domain\Auth\Models\Driver::create(['user_id' => $user->id, 'contract_type' => 'contrato']); // conductor screens need a driver profile

        return $user;
    });

    $this->info("Superusuario {$user->email} creado con los roles: ".implode(', ', $roles).'.');

    return Command::SUCCESS;
})->purpose('Crear una cuenta de demostración con todos los roles');
