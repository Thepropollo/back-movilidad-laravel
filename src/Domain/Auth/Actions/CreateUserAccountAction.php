<?php

namespace Domain\Auth\Actions;

use Domain\Auth\Models\Role;
use Domain\Auth\Models\User;
use Domain\Auth\Support\RoleCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CreateUserAccountAction
{
    /**
     * Crea una cuenta administrada (alta por administrador).
     *
     * - Si llegan `first_name` y `last_name` (no vacíos) se usan tal cual.
     * - Si no, `name` se parte en first_name (primera palabra) y last_name (resto).
     * - Si no llega `national_id` se genera una cédula provisional única.
     * - `faculty_institution` es NOT NULL en BD y se guarda vacío si no llega.
     * - El primer rol de la lista es el primario.
     *
     * @param  array{name?: string, first_name?: string, last_name?: string, email: string, password: string, national_id?: ?string, faculty_institution?: ?string, job_title?: ?string}  $data
     * @param  list<string>  $roleNames  nombres canónicos, mínimo uno
     */
    public function execute(array $data, array $roleNames): User
    {
        $roleNames = RoleCatalog::canonicalizeMany($roleNames);
        $primaryName = $roleNames[0];

        if (filled($data['first_name'] ?? null) && filled($data['last_name'] ?? null)) {
            $firstName = trim($data['first_name']);
            $lastName = trim($data['last_name']);
        } else {
            [$firstName, $lastName] = $this->splitName($data['name'] ?? '');
        }

        return DB::transaction(function () use ($data, $roleNames, $primaryName, $firstName, $lastName) {
            $primaryRole = Role::query()->where('name', $primaryName)->firstOrFail();

            $user = User::create([
                'national_id' => $data['national_id'] ?? $this->provisionalNationalId(),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'faculty_institution' => $data['faculty_institution'] ?? '',
                'job_title' => $data['job_title'] ?? null,
                'role_id' => $primaryRole->id,
                'is_active' => true,
            ]);

            $user->syncRoleNames($roleNames, $primaryName);

            return $user->fresh(['role', 'roles']);
        });
    }

    /** @return array{0: string, 1: string} */
    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name), 2, PREG_SPLIT_NO_EMPTY) ?: [];

        return [$parts[0] ?? '', $parts[1] ?? ''];
    }

    /** Cédula provisional de 10 caracteres, única en users.national_id. */
    private function provisionalNationalId(): string
    {
        do {
            $candidate = 'PRV'.str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT);
        } while (User::query()->where('national_id', $candidate)->exists());

        return $candidate;
    }
}
