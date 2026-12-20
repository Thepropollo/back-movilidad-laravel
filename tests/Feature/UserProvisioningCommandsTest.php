<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\SystemLog;
use Domain\Auth\Models\User;
use Domain\Auth\Support\RoleCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserProvisioningCommandsTest extends TestCase
{
    use RefreshDatabase;

    private const STRONG_PASSWORD = 'Strong-Test-Password-123';

    /** Cédulas ecuatorianas válidas (dígito verificador correcto). */
    private const CEDULA_A = '0912100005';

    private const CEDULA_B = '0912100013';

    /** @var list<string> */
    private array $credentialFilesBefore = [];

    /** @var list<string> */
    private array $csvFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (RoleCatalog::LABELS as $name => $label) {
            Role::query()->firstOrCreate(['name' => $name], ['description' => 'Test role']);
        }
        $this->seed(PermissionSeeder::class);

        $this->credentialFilesBefore = $this->credentialFiles();
    }

    protected function tearDown(): void
    {
        foreach (array_diff($this->credentialFiles(), $this->credentialFilesBefore) as $file) {
            @unlink($file);
        }
        foreach ($this->csvFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_create_user_creates_account_with_roles_and_compound_names(): void
    {
        $this->artisan('app:create-user')
            ->expectsQuestion('Cédula', self::CEDULA_A)
            ->expectsQuestion('Nombres', 'María Fernanda')
            ->expectsQuestion('Apellidos', 'Castro de la Torre')
            ->expectsQuestion('Correo', 'MARIA.CASTRO@example.invalid')
            ->expectsQuestion('Unidad institucional', 'Facultad de Ingeniería')
            ->expectsQuestion('Cargo', 'Docente')
            ->expectsChoice('Roles (el primero será el principal)', ['docente', 'responsable_facultad'], array_keys(RoleCatalog::LABELS))
            ->expectsQuestion('Contraseña (no se mostrará)', self::STRONG_PASSWORD)
            ->expectsQuestion('Repita la contraseña', self::STRONG_PASSWORD)
            ->assertSuccessful();

        $user = User::where('email', 'maria.castro@example.invalid')->firstOrFail();
        $this->assertSame('María Fernanda', $user->first_name);
        $this->assertSame('Castro de la Torre', $user->last_name);
        $this->assertSame(self::CEDULA_A, $user->national_id);
        $this->assertSame('Docente', $user->job_title);
        $this->assertTrue($user->hasRole(RoleCatalog::DOCENTE));
        $this->assertTrue($user->hasRole(RoleCatalog::RESPONSABLE_FACULTAD));
        $this->assertSame(RoleCatalog::DOCENTE, $user->role->name, 'El primer rol elegido es el primario.');
        $this->assertTrue(Hash::check(self::STRONG_PASSWORD, $user->password));

        $log = SystemLog::where('record_id', $user->id)->firstOrFail();
        $this->assertNull($log->user_id);
        $this->assertSame('users', $log->affected_table);
    }

    public function test_create_user_rejects_weak_password_and_creates_nothing(): void
    {
        $this->artisan('app:create-user')
            ->expectsQuestion('Cédula', self::CEDULA_A)
            ->expectsQuestion('Nombres', 'Ana')
            ->expectsQuestion('Apellidos', 'Pérez')
            ->expectsQuestion('Correo', 'ana.perez@example.invalid')
            ->expectsQuestion('Unidad institucional', 'Movilidad')
            ->expectsQuestion('Cargo', 'Secretaria')
            ->expectsChoice('Roles (el primero será el principal)', ['secretaria'], array_keys(RoleCatalog::LABELS))
            ->expectsQuestion('Contraseña (no se mostrará)', 'debil')
            ->expectsQuestion('Repita la contraseña', 'debil')
            ->assertFailed();

        $this->assertFalse(User::where('email', 'ana.perez@example.invalid')->exists());
    }

    public function test_import_creates_all_users_and_credentials_file(): void
    {
        $path = $this->writeCsv([
            'cedula,nombres,apellidos,correo,cargo,unidad,roles',
            self::CEDULA_A.',María Fernanda,Castro Loor,maria.castro@example.invalid,Docente,Facultad de Ingeniería,docente|responsable_facultad',
            self::CEDULA_B.',Juan Carlos,Pérez Vera,juan.perez@example.invalid,Conductor,Movilidad,chofer',
        ]);

        $this->artisan('app:import-users', ['archivo' => $path])->assertSuccessful();

        $this->assertSame(2, User::whereIn('email', ['maria.castro@example.invalid', 'juan.perez@example.invalid'])->count());

        $maria = User::where('email', 'maria.castro@example.invalid')->firstOrFail();
        $this->assertSame('María Fernanda', $maria->first_name);
        $this->assertSame('Castro Loor', $maria->last_name);
        $this->assertTrue($maria->hasRole(RoleCatalog::RESPONSABLE_FACULTAD));

        $juan = User::where('email', 'juan.perez@example.invalid')->firstOrFail();
        $this->assertTrue($juan->hasRole(RoleCatalog::CONDUCTOR), 'El alias "chofer" se canoniza a conductor.');

        $file = $this->newCredentialFile();
        $this->assertSame(0600, fileperms($file) & 0777);

        $lines = array_map('str_getcsv', file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $this->assertSame(['correo', 'contrasena_temporal'], $lines[0]);
        $this->assertCount(3, $lines);

        [$email, $password] = $lines[1];
        $this->assertSame('maria.castro@example.invalid', $email);
        $this->assertTrue(Hash::check($password, $maria->password));
        $this->assertMatchesRegularExpression('/[A-Za-z]/', $password);
        $this->assertMatchesRegularExpression('/\d/', $password);
        $this->assertGreaterThanOrEqual(12, strlen($password));
    }

    public function test_import_with_one_bad_row_creates_nothing(): void
    {
        $path = $this->writeCsv([
            'cedula,nombres,apellidos,correo,cargo,unidad,roles',
            self::CEDULA_A.',María,Castro,maria.castro@example.invalid,Docente,Facultad,docente',
            '0912100000,Juan,Pérez,juan.perez@example.invalid,Conductor,Movilidad,conductor',
        ]);

        $this->artisan('app:import-users', ['archivo' => $path])
            ->expectsOutputToContain('Fila 3')
            ->assertFailed();

        $this->assertFalse(User::where('email', 'maria.castro@example.invalid')->exists());
        $this->assertFalse(User::where('email', 'juan.perez@example.invalid')->exists());
        $this->assertSame([], array_diff($this->credentialFiles(), $this->credentialFilesBefore));
    }

    public function test_dry_run_validates_without_creating(): void
    {
        $path = $this->writeCsv([
            'cedula,nombres,apellidos,correo,cargo,unidad,roles',
            self::CEDULA_A.',María,Castro,maria.castro@example.invalid,Docente,Facultad,docente',
        ]);

        $this->artisan('app:import-users', ['archivo' => $path, '--dry-run' => true])
            ->expectsOutputToContain('se crearían 1 usuarios')
            ->assertSuccessful();

        $this->assertFalse(User::where('email', 'maria.castro@example.invalid')->exists());
        $this->assertSame([], array_diff($this->credentialFiles(), $this->credentialFilesBefore));
    }

    public function test_import_reports_duplicate_email_inside_file(): void
    {
        $path = $this->writeCsv([
            'cedula,nombres,apellidos,correo,cargo,unidad,roles',
            self::CEDULA_A.',María,Castro,repetido@example.invalid,Docente,Facultad,docente',
            self::CEDULA_B.',Juan,Pérez,REPETIDO@example.invalid,Conductor,Movilidad,conductor',
        ]);

        $this->artisan('app:import-users', ['archivo' => $path])
            ->expectsOutputToContain('Fila 3: el correo repetido@example.invalid ya aparece en la fila 2.')
            ->assertFailed();

        $this->assertFalse(User::where('email', 'repetido@example.invalid')->exists());
    }

    public function test_create_superuser_is_refused_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('app:create-superuser')
            ->expectsOutputToContain('en producción use app:create-user')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    /** @param list<string> $lines */
    private function writeCsv(array $lines): string
    {
        $path = tempnam(sys_get_temp_dir(), 'usuarios-test-');
        file_put_contents($path, implode("\n", $lines)."\n");
        $this->csvFiles[] = $path;

        return $path;
    }

    /** @return list<string> */
    private function credentialFiles(): array
    {
        return glob(storage_path('app/private/credenciales-*.csv')) ?: [];
    }

    private function newCredentialFile(): string
    {
        $new = array_values(array_diff($this->credentialFiles(), $this->credentialFilesBefore));
        $this->assertCount(1, $new, 'Debe existir exactamente un archivo de credenciales nuevo.');

        return $new[0];
    }
}
