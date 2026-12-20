<?php

namespace Domain\Auth\Support;

final class RoleCatalog
{
    public const SECRETARIA = 'secretaria';

    public const CONDUCTOR = 'conductor';

    public const MECANICO = 'mecanico';

    public const ELECTRICISTA = 'electricista';

    public const DOCENTE = 'docente';

    public const RESPONSABLE_FACULTAD = 'responsable_facultad';

    public const GERENCIA_ADMINISTRATIVA = 'gerencia_administrativa';

    public const ESTUDIANTE = 'estudiante';

    public const ADMINISTRADOR = 'administrador';

    /** @var array<string, string> */
    public const LABELS = [
        self::ADMINISTRADOR => 'Administrador',
        self::SECRETARIA => 'Secretaría',
        self::CONDUCTOR => 'Conductor',
        self::MECANICO => 'Mecánico',
        self::ELECTRICISTA => 'Electricista',
        self::DOCENTE => 'Docente',
        self::RESPONSABLE_FACULTAD => 'Responsable de facultad',
        self::GERENCIA_ADMINISTRATIVA => 'Gerencia Administrativa',
        self::ESTUDIANTE => 'Estudiante',
    ];

    public static function label(string $role): string
    {
        $canonical = self::canonicalize($role) ?? $role;

        return self::LABELS[$canonical] ?? $canonical;
    }

    /**
     * Docentes y trabajadores usan @uleam.edu.ec; estudiantes, @live.uleam.edu.ec.
     * Otro dominio no puede registrarse (null). El administrador ajusta el rol después.
     */
    public static function publicRegistrationRole(string $email): ?string
    {
        $email = mb_strtolower(trim($email));

        return match (true) {
            str_ends_with($email, '@live.uleam.edu.ec') => self::ESTUDIANTE,
            str_ends_with($email, '@uleam.edu.ec') => self::DOCENTE,
            default => null,
        };
    }

    /** @var array<string, string> */
    public const ALIASES = [
        'jefe_transporte' => self::SECRETARIA,
        'chofer' => self::CONDUCTOR,
        'solicitante' => self::DOCENTE,
        'rector' => self::GERENCIA_ADMINISTRATIVA,
        'pasajero' => self::ESTUDIANTE,
    ];

    /**
     * Nombres canónicos y alias aceptados como entrada.
     *
     * @return list<string>
     */
    public static function knownNames(): array
    {
        return array_values(array_unique(array_merge(array_keys(self::LABELS), array_keys(self::ALIASES))));
    }

    public static function canonicalize(?string $role): ?string
    {
        if ($role === null || $role === '') {
            return null;
        }

        return self::ALIASES[$role] ?? $role;
    }

    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    public static function canonicalizeMany(array $roles): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (?string $role) => self::canonicalize($role),
            $roles
        ))));
    }

    /**
     * Replace only the primary role and retain any secondary roles.
     *
     * @param  list<string>  $current
     * @return list<string>
     */
    public static function replacePrimaryRole(array $current, ?string $currentPrimary, string $nextPrimary): array
    {
        $currentPrimary = self::canonicalize($currentPrimary);
        $next = array_values(array_filter(
            self::canonicalizeMany($current),
            fn (string $role) => $role !== $currentPrimary
        ));
        $next[] = $nextPrimary;

        return self::canonicalizeMany($next);
    }

    /**
     * Mechanic-only users cannot receive conductor. Conductor may gain mechanic.
     *
     * @param  list<string>  $current
     * @param  list<string>  $next
     */
    public static function canAssign(array $current, array $next): bool
    {
        $current = self::canonicalizeMany($current);
        $next = self::canonicalizeMany($next);

        $wasMechanicOnly = in_array(self::MECANICO, $current, true)
            && ! in_array(self::CONDUCTOR, $current, true);
        $nextHasConductor = in_array(self::CONDUCTOR, $next, true);

        return ! ($wasMechanicOnly && $nextHasConductor);
    }
}
