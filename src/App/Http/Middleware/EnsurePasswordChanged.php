<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->must_change_password) {
            return response()->json([
                'status' => 'error',
                'code' => 'password_change_required',
                'message' => 'Debe cambiar su contraseña antes de continuar.',
            ], 403);
        }

        return $next($request);
    }
}
