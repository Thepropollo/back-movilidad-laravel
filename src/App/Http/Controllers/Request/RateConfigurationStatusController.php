<?php

namespace App\Http\Controllers\Request;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\SystemLog;
use Domain\Requests\Models\RateConfiguration;
use Illuminate\Http\Request;

class RateConfigurationStatusController extends Controller
{
    public function __invoke(Request $request, $id)
    {
        $user = $request->user();
        if (! $user || ! $user->hasPermission('tarifas.gestionar')) {
            return $this->permissionDenied();
        }

        $request->validate(['is_active' => 'required|boolean']);

        $rate = RateConfiguration::findOrFail($id);
        $active = $request->boolean('is_active');

        if (! $active && in_array($rate->rate_key, RateConfiguration::SYSTEM_KEYS, true)) {
            return response()->json([
                'message' => 'Esta tarifa la usan los cálculos del sistema y no se puede suspender. Modifique su valor.',
            ], 422);
        }

        $rate->update(['is_active' => $active]);

        SystemLog::create([
            'user_id' => $user->id,
            'action' => ($active ? 'Reactivó' : 'Suspendió').' tarifa '.substr($rate->rate_key, 0, 50),
            'affected_table' => 'rate_configurations',
            'record_id' => $rate->id,
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'message' => "Tarifa '".($rate->rate_label ?: $rate->rate_key)."' ".($active ? 'reactivada.' : 'suspendida.'),
            'rate' => $rate,
        ]);
    }
}
