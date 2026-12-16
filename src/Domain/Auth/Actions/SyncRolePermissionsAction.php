<?php

namespace Domain\Auth\Actions;

use Domain\Auth\Models\Permission;
use Domain\Auth\Models\Role;
use Domain\Auth\Support\PermissionCatalog;
use Domain\Auth\Support\RoleCatalog;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SyncRolePermissionsAction
{
    /**
     * Reemplaza el conjunto de permisos de un rol canónico. Los alias no
     * tienen permisos propios: se editan a través de su rol canónico.
     *
     * @param  list<string>  $keys
     *
     * @throws InvalidArgumentException
     */
    public function execute(Role $role, array $keys): Role
    {
        $canonical = RoleCatalog::canonicalize($role->name) ?? $role->name;

        if ($canonical !== $role->name) {
            throw new InvalidArgumentException(
                "«{$role->name}» es un alias de «{$canonical}». Edite los permisos del rol «{$canonical}»."
            );
        }

        $keys = array_values(array_unique($keys));

        if ($canonical === RoleCatalog::ADMINISTRADOR) {
            foreach (PermissionCatalog::PROTECTED_ADMIN_PERMISSIONS as $protected) {
                if (! in_array($protected, $keys, true)) {
                    throw new InvalidArgumentException(
                        "No se puede quitar el permiso «{$protected}» al rol administrador."
                    );
                }
            }
        }

        $ids = Permission::query()->whereIn('key', $keys)->pluck('id');

        if ($ids->count() !== count($keys)) {
            throw new InvalidArgumentException(
                'El catálogo de permisos no está sincronizado. Ejecute el seeder de permisos.'
            );
        }

        DB::transaction(fn () => $role->permissions()->sync($ids->all()));

        return $role->load('permissions:id,key');
    }
}
