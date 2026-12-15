<?php

namespace App\Http\Controllers\Request;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\Permission;

class AdminPermissionController extends Controller
{
    public function __invoke()
    {
        $permissions = Permission::query()
            ->orderBy('group')
            ->orderBy('label')
            ->get(['key', 'label', 'description', 'group']);

        return response()->json($permissions);
    }
}
