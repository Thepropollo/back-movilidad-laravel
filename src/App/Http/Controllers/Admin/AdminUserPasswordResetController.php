<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Domain\Auth\Actions\ResetPasswordToNationalIdAction;
use Domain\Auth\Models\SystemLog;
use Domain\Auth\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminUserPasswordResetController extends Controller
{
    public function __invoke(Request $request, int $id, ResetPasswordToNationalIdAction $resetPassword): JsonResponse
    {
        $user = User::findOrFail($id);

        $resetPassword->execute($user);

        SystemLog::create([
            'user_id' => $request->user()->id,
            'action' => "RESTABLECIÓ_CONTRASEÑA: {$user->first_name} {$user->last_name} ({$user->email})",
            'affected_table' => 'users',
            'record_id' => $user->id,
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Contraseña restablecida a la cédula del usuario. Deberá cambiarla al ingresar.',
        ]);
    }
}
