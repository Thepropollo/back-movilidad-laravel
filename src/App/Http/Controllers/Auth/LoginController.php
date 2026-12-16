<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Domain\Auth\Actions\LoginUserAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    /**
     * Controlador invocable para iniciar sesión.
     */
    public function __invoke(Request $request, LoginUserAction $action): JsonResponse
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email',
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error de validación',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $data = $action->execute(
                $request->input('email'),
                $request->input('password')
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Sesión iniciada exitosamente',
                'data' => $data,
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->errors()['email'][0] ?? 'Las credenciales proporcionadas son incorrectas.',
            ], 401);
        }
    }
}
