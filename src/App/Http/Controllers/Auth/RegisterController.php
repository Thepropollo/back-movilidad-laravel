<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rules\EcuadorianNationalId;
use Domain\Auth\Actions\RegisterUserAction;
use Domain\Auth\DataTransferObjects\UserData;
use Domain\Auth\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class RegisterController extends Controller
{
    public function __invoke(Request $request, RegisterUserAction $action): JsonResponse
    {
        $allowRegister = filter_var(
            env('ALLOW_PUBLIC_REGISTER', ! app()->environment('production')),
            FILTER_VALIDATE_BOOLEAN
        );

        if (! $allowRegister) {
            return response()->json([
                'status' => 'error',
                'message' => 'El registro público está deshabilitado. Use el acceso institucional o solicite alta a Secretaría.',
            ], 403);
        }

        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $validator = Validator::make($request->all(), [
            'national_id' => ['required', 'string', 'max:10', new EcuadorianNationalId],
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => 'required|string|email|max:100|ends_with:@uleam.edu.ec,@live.uleam.edu.ec',
            'password' => ['required', 'string', Password::defaults()],
            'faculty_institution' => 'required|string|max:150',
            'id' => 'prohibited',
            'role_id' => 'prohibited',
            'role_name' => 'prohibited',
            'roles' => 'prohibited',
            'is_active' => 'prohibited',
        ], [
            'email.ends_with' => 'Use su correo institucional (@uleam.edu.ec o @live.uleam.edu.ec).',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error de validación',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Un solo mensaje para correo o cédula ya usados: no dice cuál existe.
        if (User::query()->where('email', $request->input('email'))
            ->orWhere('national_id', $request->input('national_id'))->exists()) {
            return response()->json([
                'status' => 'error',
                'message' => 'No se pudo crear la cuenta con estos datos. Si ya tiene una cuenta, inicie sesión o contacte a Secretaría.',
            ], 422);
        }

        // RegisterUserAction elige el rol según el dominio del correo.
        $dto = UserData::fromRequest($request);
        $user = $action->execute($dto);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'status' => 'success',
            'message' => 'Usuario registrado exitosamente',
            'data' => [
                'user' => $user->toAuthArray(),
                'access_token' => $token,
                'token_type' => 'Bearer',
            ],
        ], 201);
    }
}
