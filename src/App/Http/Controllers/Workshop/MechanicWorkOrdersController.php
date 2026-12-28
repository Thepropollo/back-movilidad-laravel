<?php

namespace App\Http\Controllers\Workshop;

use App\Http\Controllers\Controller;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Domain\Workshop\Support\WorkOrderVisibility;
use Illuminate\Http\Request;

class MechanicWorkOrdersController extends Controller
{
    public function __invoke(Request $request)
    {
        $query = WorkshopWorkOrder::with(['vehicle', 'issueLog', 'responsibleMechanic', 'supplyProvisions'])
            ->orderByDesc('id');

        WorkOrderVisibility::scopeFor($query, $request->user());

        // shortcut: solo alimenta el desplegable de documentos, así que van las 100 últimas; upgrade: búsqueda en servidor.
        return response()->json($query->limit(100)->get());
    }
}
