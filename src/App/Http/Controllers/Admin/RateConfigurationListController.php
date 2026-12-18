<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Domain\Compensations\Models\RateConfiguration;
use Illuminate\Http\Request;

class RateConfigurationListController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        if (! $user || ! $user->hasPermission('tarifas.gestionar')) {
            return $this->permissionDenied();
        }

        $rates = RateConfiguration::orderBy('rate_group')->orderBy('rate_key')->get();

        return response()->json($rates);
    }
}
