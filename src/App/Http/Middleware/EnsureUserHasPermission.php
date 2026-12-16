<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasPermission
{
    /**
     * Permite el acceso si el usuario tiene al menos uno de los permisos.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermission($permissions)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No tiene permisos para esta acción.',
            ], 403);
        }

        return $next($request);
    }
}
