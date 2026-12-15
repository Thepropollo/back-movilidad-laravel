<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Respuesta 403 estándar de permisos, idéntica a la del middleware `permission`.
     */
    protected function permissionDenied(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => 'No tiene permisos para esta acción.',
        ], 403);
    }

    protected function resolvePerPage(
        Request $request,
        string $configKey = 'app.pagination_per_page',
        int $min = 1,
        int $max = 100
    ): int {
        $default = (int) config($configKey, 10);
        $perPage = (int) $request->integer('per_page', $default);

        return max($min, min($max, $perPage));
    }
}
