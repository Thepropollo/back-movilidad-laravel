<?php

namespace App\Http\Controllers\Request;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\Role;
use Domain\Auth\Support\PermissionResolver;
use Domain\Auth\Support\RoleCatalog;
use Illuminate\Http\Request;

class AdminRoleController extends Controller
{
    public function __invoke(Request $request)
    {
        $admin = $request->user();
        if (! $admin || ! $admin->hasPermission('roles.gestionar')) {
            return $this->permissionDenied();
        }

        $roles = Role::with('permissions:id,key')->orderBy('name')->get();
        $permissionsByRole = PermissionResolver::mapByCanonicalRole($roles);

        $roles = $roles->map(fn (Role $role) => [
            'id' => $role->id,
            'name' => $role->name,
            'label' => RoleCatalog::label($role->name),
            'description' => $role->description,
            'permissions' => $permissionsByRole[RoleCatalog::canonicalize($role->name) ?? $role->name] ?? [],
        ]);

        return response()->json($roles);
    }
}
