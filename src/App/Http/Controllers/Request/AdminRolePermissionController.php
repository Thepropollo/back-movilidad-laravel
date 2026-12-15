<?php

namespace App\Http\Controllers\Request;

use App\Http\Controllers\Controller;
use Domain\Auth\Actions\SyncRolePermissionsAction;
use Domain\Auth\Models\Role;
use Domain\Auth\Support\PermissionCatalog;
use Domain\Auth\Support\PermissionResolver;
use Domain\Auth\Support\RoleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class AdminRolePermissionController extends Controller
{
    public function update(Request $request, int $id, SyncRolePermissionsAction $action): JsonResponse
    {
        $data = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in(PermissionCatalog::keys())],
        ], [
            'permissions.present' => 'Debe indicar el conjunto de permisos del rol.',
            'permissions.array' => 'Los permisos deben enviarse como lista.',
            'permissions.*.in' => 'Uno o más permisos no existen en el catálogo.',
        ]);

        $role = Role::query()->findOrFail($id);

        try {
            $role = $action->execute($role, $data['permissions']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $canonical = RoleCatalog::canonicalize($role->name) ?? $role->name;

        return response()->json([
            'message' => 'Permisos del rol actualizados.',
            'role' => [
                'id' => $role->id,
                'name' => $role->name,
                'label' => RoleCatalog::label($role->name),
                'description' => $role->description,
                'permissions' => PermissionResolver::keysForCanonicalRoles([$canonical]),
            ],
        ]);
    }
}
