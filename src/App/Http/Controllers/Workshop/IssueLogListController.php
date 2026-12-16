<?php

namespace App\Http\Controllers\Workshop;

use App\Http\Controllers\Controller;
use Domain\Workshop\Models\IssueLog;
use Domain\Workshop\Models\WorkshopWorkOrder;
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
        $workOrders = WorkshopWorkOrder::with(['vehicle', 'issueLog', 'responsibleMechanic', 'supervisor'])
            ->whereNull('exit_date')
            // El mecánico solo ve sus órdenes; Secretaría (que gestiona hojas de ruta) ve todas.
            ->when(
                $user->hasPermission('talleres.gestionar') && ! $user->hasPermission('hojas_ruta.gestionar'),
                fn ($query) => $query->where('responsible_mechanic_id', $user->id)
            )
            ->orderBy('id', 'desc')
            ->get();

        return response()->json([
            'issues' => $issues,
            'work_orders' => $workOrders,
        ]);
    }
}
