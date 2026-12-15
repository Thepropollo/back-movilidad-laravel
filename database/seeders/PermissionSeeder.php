<?php

namespace Database\Seeders;

use Domain\Auth\Models\Permission;
use Domain\Auth\Models\Role;
use Domain\Auth\Support\PermissionCatalog;
use Illuminate\Database\Seeder;

/**
 * Carga el catálogo de permisos y la matriz inicial por rol.
 *
 * Idempotente y no destructivo: actualiza etiquetas y descripciones, y solo
 * asigna la matriz por defecto a permisos recién creados. Así, re-ejecutar el
 * seeder no revierte cambios hechos desde la API de matriz.
 */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $newKeys = [];

        foreach (PermissionCatalog::all() as $definition) {
            $permission = Permission::query()->firstOrNew(['key' => $definition['key']]);
            $isNew = ! $permission->exists;

            $permission->fill([
                'label' => $definition['label'],
                'description' => $definition['description'],
                'group' => $definition['group'],
            ])->save();

            if ($isNew) {
                $newKeys[] = $definition['key'];
            }
        }

        foreach (PermissionCatalog::DEFAULT_ROLE_PERMISSIONS as $roleName => $keys) {
            $role = Role::query()->where('name', $roleName)->first();

            if (! $role) {
                continue;
            }

            $ids = Permission::query()
                ->whereIn('key', array_intersect($keys, $newKeys))
                ->pluck('id');

            $role->permissions()->syncWithoutDetaching($ids->all());
        }
    }
}
