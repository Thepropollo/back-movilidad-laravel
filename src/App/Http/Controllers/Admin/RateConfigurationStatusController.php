<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\SystemLog;
use Domain\Compensations\Models\RateConfiguration;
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
