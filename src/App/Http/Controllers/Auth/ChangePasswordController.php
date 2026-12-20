<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class ChangePasswordController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            'password' => ['required', 'string', 'confirmed', Password::min(12)->letters()->numbers()],
        ], [
            'current_password.required' => 'Ingrese su contraseña actual.',
            'current_password.current_password' => 'La contraseña actual es incorrecta.',
            'password.required' => 'Ingrese la nueva contraseña.',
            'password.confirmed' => 'La confirmación no coincide con la nueva contraseña.',
            'password.min' => 'La contraseña debe tener al menos 12 caracteres, con letras y números.',
        ]);

        if (hash_equals((string) $user->national_id, $validated['password'])) {
            throw ValidationException::withMessages([
                'password' => ['La nueva contraseña no puede ser su número de cédula.'],
            ]);
        }

        $user->forceFill([
            'password' => $validated['password'],
            'must_change_password' => false,
        ])->save();

        // Cierra las demás sesiones; la actual sigue activa.
        $currentToken = $user->currentAccessToken();
        $user->tokens()->when($currentToken, fn ($q) => $q->whereKeyNot($currentToken->getKey()))->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Contraseña actualizada con éxito.',
            'data' => ['user' => $user->fresh()->toAuthArray()],
        ]);
    }
}
