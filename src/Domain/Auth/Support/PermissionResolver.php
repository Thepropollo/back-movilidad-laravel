<?php

namespace Domain\Auth\Support;

use Domain\Auth\Models\Role;
use Illuminate\Support\Collection;

/**
 * Resuelve permisos efectivos por rol canónico. Un alias (p. ej. `chofer`)
 * comparte los permisos de su rol canónico (`conductor`).
 */
final class PermissionResolver
{
    /**
     * Permisos efectivos (unión) de los roles canónicos indicados.
     *
     * @param  list<string>  $canonicalRoles
     * @return list<string>
     */
    public static function keysForCanonicalRoles(array $canonicalRoles): array
    {
        $names = array_values(array_filter(
            RoleCatalog::knownNames(),
            fn (string $name) => in_array(RoleCatalog::canonicalize($name), $canonicalRoles, true),
        ));

        if ($names === []) {
            return [];
        }

        $roles = Role::query()->whereIn('name', $names)->with('permissions:id,key')->get();

        return self::unique($roles->flatMap(fn (Role $role) => $role->permissions->pluck('key')));
    }

    /**
     * Mapa rol canónico => permisos efectivos, calculado sobre una colección
     * de roles ya cargada con `permissions`.
     *
     * @param  Collection<int, Role>  $roles
     * @return array<string, list<string>>
     */
    public static function mapByCanonicalRole(Collection $roles): array
    {
        $grouped = $roles->groupBy(fn (Role $role) => RoleCatalog::canonicalize($role->name) ?? $role->name);

        return $grouped->map(fn (Collection $group) => self::unique(
            $group->flatMap(fn (Role $role) => $role->permissions->pluck('key'))
        ))->all();
    }

    /**
     * @param  Collection<int, string>  $keys
     * @return list<string>
     */
    private static function unique(Collection $keys): array
    {
        $unique = $keys->unique()->sort()->values()->all();

        return array_values($unique);
    }
}
