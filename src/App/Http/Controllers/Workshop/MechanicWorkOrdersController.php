<?php

namespace App\Http\Controllers\Workshop;

use App\Http\Controllers\Controller;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Http\Request;

class MechanicWorkOrdersController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        $query = WorkshopWorkOrder::with(['vehicle', 'issueLog', 'responsibleMechanic', 'supplyProvisions'])
            ->orderByDesc('id');

        if ($user->hasPermission('talleres.gestionar') && ! $user->hasPermission('hojas_ruta.gestionar')) {
            $query->where('responsible_mechanic_id', $user->id);
        }

        // shortcut: solo alimenta el desplegable de documentos, así que van las 100 últimas; upgrade: búsqueda en servidor.
        return response()->json($query->limit(100)->get());
    }
}
