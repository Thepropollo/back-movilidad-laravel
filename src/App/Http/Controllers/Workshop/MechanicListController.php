<?php

namespace App\Http\Controllers\Workshop;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\User;
use Domain\Auth\Support\RoleCatalog;

class MechanicListController extends Controller
{
    public function __invoke()
    {
        $mechanics = User::query()
            ->where(function ($query) {
                // Electricistas también reciben órdenes de taller.
                $roles = [RoleCatalog::MECANICO, RoleCatalog::ELECTRICISTA];
                $query->whereHas('roles', fn ($q) => $q->whereIn('name', $roles))
                    ->orWhereHas('role', fn ($q) => $q->whereIn('name', $roles));
            })
            ->with(['role', 'roles'])
            ->get();

        return response()->json($mechanics);
    }
}
