<?php

namespace App\Http\Controllers\Workshop;

use App\Http\Controllers\Controller;
use Domain\Workshop\Models\IssueLog;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Domain\Workshop\Support\WorkOrderVisibility;
use Illuminate\Http\Request;

class IssueLogListController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        // Obtener novedades pendientes o en revisión
        $issues = IssueLog::with(['vehicle', 'routeSheet.driver.user', 'reportingDriver'])
            ->whereIn('status', ['pendiente', 'en_revision'])
            ->orderBy('id', 'desc')
            ->get();

        // Obtener órdenes de trabajo activas
        // El mecánico solo ve sus órdenes; Secretaría (que gestiona hojas de ruta) ve todas.
        $workOrders = WorkOrderVisibility::scopeFor(
            WorkshopWorkOrder::with(['vehicle', 'issueLog', 'responsibleMechanic', 'supervisor'])
                ->whereNull('exit_date')
                ->orderBy('id', 'desc'),
            $user
        )->get();

        return response()->json([
            'issues' => $issues,
            'work_orders' => $workOrders,
        ]);
    }
}
