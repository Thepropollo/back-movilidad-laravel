<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Domain\Auth\Actions\CreateInitialSecretariatUserAction;
use Domain\Auth\Actions\CreateUserAccountAction;
use Domain\Auth\Models\SystemLog;
use Domain\Auth\Support\RoleCatalog;
use Domain\Documents\Actions\GenerateInstitutionalDocumentAction;
use Domain\Documents\Models\GeneratedDocument;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Support\CommunicationNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Reglas de alta compartidas por app:create-user y app:import-users (espejo de AdminUserController::store).
$usuariosReglasAlta = function (): array {
    return [
        'national_id' => ['required', 'string', 'size:10', 'unique:users,national_id', new \App\Rules\EcuadorianNationalId],
        'first_name' => ['required', 'string', 'max:100'],
        'last_name' => ['required', 'string', 'max:100'],
        'email' => ['required', 'email', 'max:100', 'unique:users,email'],
        'faculty_institution' => ['required', 'string', 'max:150'],
        'job_title' => ['required', 'string', 'max:150'],
        'roles' => ['required', 'array', 'min:1'],
        'roles.*' => ['required', 'string', Rule::in(RoleCatalog::knownNames())],
    ];
};

// Crea la cuenta y su SystemLog (user_id null: no hay sesión de administrador en CLI).
$usuariosProvisionar = function (CreateUserAccountAction $action, array $data, array $roles): \Domain\Auth\Models\User {
    $user = $action->execute($data, $roles);

    SystemLog::create([
        'user_id' => null,
        'action' => mb_substr("CREÓ_USUARIO (CLI): {$user->first_name} {$user->last_name} ({$user->email})", 0, 100),
        'affected_table' => 'users',
        'record_id' => $user->id,
        'ip_address' => null,
    ]);

    return $user;
};

// Contraseña temporal de 16 caracteres que cumple letras + números.
$usuariosPasswordTemporal = function (): string {
    do {
        $password = Str::password(16);
    } while (! preg_match('/[A-Za-z]/', $password) || ! preg_match('/\d/', $password));

    return $password;
};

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

Artisan::command('app:create-user', function (CreateUserAccountAction $action) use ($usuariosReglasAlta, $usuariosProvisionar) {
    $data = [
        'national_id' => trim((string) $this->ask('Cédula')),
        'first_name' => trim((string) $this->ask('Nombres')),
        'last_name' => trim((string) $this->ask('Apellidos')),
        'email' => mb_strtolower(trim((string) $this->ask('Correo'))),
        'faculty_institution' => trim((string) $this->ask('Unidad institucional')),
        'job_title' => trim((string) $this->ask('Cargo')),
    ];
    $roles = array_values((array) $this->choice('Roles (el primero será el principal)', array_keys(RoleCatalog::LABELS), null, null, true));
    $data['password'] = (string) $this->secret('Contraseña (no se mostrará)');

    $validator = Validator::make(
        $data + ['password_confirmation' => (string) $this->secret('Repita la contraseña'), 'roles' => $roles],
        $usuariosReglasAlta() + ['password' => ['required', 'string', Password::min(12)->letters()->numbers(), 'same:password_confirmation']],
    );
    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return Command::FAILURE;
    }

    try {
        $user = $usuariosProvisionar($action, $data, $roles);
    } catch (Throwable) {
        $this->error('No se pudo crear la cuenta. Verifique que las migraciones estén aplicadas.');

        return Command::FAILURE;
    }

    $this->info("Usuario {$user->email} creado con los roles: ".implode(', ', RoleCatalog::canonicalizeMany($roles)).'.');

    return Command::SUCCESS;
})->purpose('Crear un usuario real (cualquier rol, incluido administrador)');

Artisan::command('app:import-users {archivo : CSV UTF-8 con cabecera cedula,nombres,apellidos,correo,cargo,unidad,roles} {--dry-run : Solo valida, no crea nada}', function (CreateUserAccountAction $action) use ($usuariosReglasAlta, $usuariosProvisionar, $usuariosPasswordTemporal) {
    $path = (string) $this->argument('archivo');
    $handle = is_file($path) ? fopen($path, 'rb') : false;
    if ($handle === false) {
        $this->error("No se puede leer el archivo: {$path}");

        return Command::FAILURE;
    }

    $expectedHeader = ['cedula', 'nombres', 'apellidos', 'correo', 'cargo', 'unidad', 'roles'];
    $header = fgetcsv($handle, 0, ',');
    if (is_array($header)) {
        $header[0] = ltrim((string) $header[0], "\u{FEFF}"); // BOM de Excel
        $header = array_map('trim', $header);
    }
    if ($header !== $expectedHeader) {
        fclose($handle);
        $this->error('La cabecera debe ser exactamente: '.implode(',', $expectedHeader));

        return Command::FAILURE;
    }

    // Fila N = línea del archivo (la cabecera es la 1).
    $rows = [];
    $errors = [];
    $seenEmails = [];
    $seenIds = [];
    $line = 1;
    while (($cells = fgetcsv($handle, 0, ',')) !== false) {
        $line++;
        if ($cells === [null]) {
            continue; // línea en blanco
        }
        if (count($cells) !== count($expectedHeader)) {
            $errors[] = "Fila {$line}: se esperaban 7 columnas y llegaron ".count($cells).'.';

            continue;
        }

        [$nationalId, $firstName, $lastName, $email, $jobTitle, $unit, $rolesRaw] = array_map('trim', $cells);
        $email = mb_strtolower($email);
        $roles = array_values(array_filter(array_map('trim', explode('|', $rolesRaw)), fn (string $role) => $role !== ''));
        $data = [
            'national_id' => $nationalId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'faculty_institution' => $unit,
            'job_title' => $jobTitle,
            'roles' => $roles,
        ];

        $validator = Validator::make($data, $usuariosReglasAlta());
        if ($validator->fails()) {
            $errors[] = "Fila {$line}: ".$validator->errors()->first();

            continue;
        }
        if (isset($seenEmails[$email])) {
            $errors[] = "Fila {$line}: el correo {$email} ya aparece en la fila {$seenEmails[$email]}.";

            continue;
        }
        if (isset($seenIds[$nationalId])) {
            $errors[] = "Fila {$line}: la cédula {$nationalId} ya aparece en la fila {$seenIds[$nationalId]}.";

            continue;
        }

        $seenEmails[$email] = $line;
        $seenIds[$nationalId] = $line;
        $rows[] = [$line, $data];
    }
    fclose($handle);

    if ($errors !== []) {
        foreach ($errors as $error) {
            $this->error($error);
        }
        $this->error('No se creó ningún usuario. Corrija el archivo y vuelva a intentarlo.');

        return Command::FAILURE;
    }
    if ($rows === []) {
        $this->error('El archivo no contiene filas de usuarios.');

        return Command::FAILURE;
    }
    if ($this->option('dry-run')) {
        $this->info('Validación correcta: se crearían '.count($rows).' usuarios. No se creó nada.');

        return Command::SUCCESS;
    }

    // Las credenciales se escriben antes de crear las cuentas: si fallara la escritura, no queda ningún usuario sin contraseña entregable.
    $dir = storage_path('app/private');
    if (! is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $file = $dir.DIRECTORY_SEPARATOR.'credenciales-'.now()->format('Ymd-His').'.csv';
    $previousUmask = umask(0177);
    $out = fopen($file, 'xb');
    umask($previousUmask);
    if ($out === false) {
        $this->error('No se pudo crear el archivo de credenciales. No se creó ningún usuario.');

        return Command::FAILURE;
    }
    chmod($file, 0600);

    $passwords = array_map(fn () => $usuariosPasswordTemporal(), $rows);
    fputcsv($out, ['correo', 'contrasena_temporal']);
    foreach ($rows as $i => [, $data]) {
        fputcsv($out, [$data['email'], $passwords[$i]]);
    }
    fclose($out);

    try {
        DB::transaction(function () use ($action, $rows, $passwords, $usuariosProvisionar) {
            foreach ($rows as $i => [, $data]) {
                $usuariosProvisionar($action, [
                    'national_id' => $data['national_id'],
                    'first_name' => $data['first_name'],
                    'last_name' => $data['last_name'],
                    'email' => $data['email'],
                    'faculty_institution' => $data['faculty_institution'],
                    'job_title' => $data['job_title'],
                    'password' => $passwords[$i],
                ], $data['roles']);
            }
        });
    } catch (Throwable) {
        unlink($file); // sin usuarios creados, el archivo de credenciales no sirve
        $this->error('No se pudo crear los usuarios; no se guardó ningún cambio. Verifique que las migraciones estén aplicadas.');

        return Command::FAILURE;
    }

    $this->info('Usuarios creados: '.count($rows).'. Credenciales temporales en: '.$file);

    return Command::SUCCESS;
})->purpose('Cargar usuarios reales desde un CSV (valida todo antes de crear)');

// shortcut: demo-only account holding every role; remove it before real use.
Artisan::command('app:create-superuser', function () {
    if (app()->environment('production')) {
        $this->error('Comando solo para demostración; en producción use app:create-user.');

        return Command::FAILURE;
    }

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

    $roles = ['administrador', 'secretaria', 'conductor', 'mecanico', 'docente', 'responsable_facultad', 'gerencia_administrativa', 'estudiante'];
    $user = \Illuminate\Support\Facades\DB::transaction(function () use ($data, $roles) {
        $user = \Domain\Auth\Models\User::create($data + ['faculty_institution' => 'Demo', 'is_active' => true]);
        $user->syncRoleNames($roles, 'secretaria');
        \Domain\Auth\Models\Driver::create(['user_id' => $user->id, 'contract_type' => 'contrato']); // conductor screens need a driver profile

        return $user;
    });

    $this->info("Superusuario {$user->email} creado con los roles: ".implode(', ', $roles).'.');

    return Command::SUCCESS;
})->purpose('Crear una cuenta de demostración con todos los roles');

Artisan::command('solicitudes:asignar-comunicacion', function () {
    $total = DB::transaction(function () {
        $count = 0;
        MobilizationRequest::query()
            ->whereNull('communication_number')
            ->orderBy('id')
            ->each(function (MobilizationRequest $request) use (&$count) {
                if (CommunicationNumber::assignIfBlank($request)) {
                    $count++;
                }
            });

        return $count;
    });

    $this->info("Números de comunicación asignados: {$total}.");

    return Command::SUCCESS;
})->purpose('Asignar COM-AAAA-NNNN a las solicitudes sin número de comunicación, en orden de id');

Artisan::command('documentos:regenerar-pdf {--dry-run : Solo lista los ids}', function (GenerateInstitutionalDocumentAction $generator) {
    $documents = GeneratedDocument::query()
        ->where('mime_type', 'application/pdf')
        ->orderBy('id')
        ->get();

    $this->info('Documentos PDF a regenerar: '.($documents->pluck('id')->implode(', ') ?: 'ninguno'));
    if ($this->option('dry-run')) {
        return Command::SUCCESS;
    }

    foreach ($documents as $document) {
        $generator->rebuildAsPdf($document);
        $this->line("Regenerado id {$document->id} ({$document->document_type}).");
    }

    return Command::SUCCESS;
})->purpose('Regenera PDFs antiguos con la plantilla actual');
