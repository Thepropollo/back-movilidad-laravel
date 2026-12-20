<?php

namespace Domain\Auth\Actions;

use Domain\Auth\Models\User;
use Illuminate\Validation\ValidationException;

class ResetPasswordToNationalIdAction
{
    public function execute(User $user): void
    {
        if (blank($user->national_id)) {
            throw ValidationException::withMessages([
                'national_id' => 'El usuario no tiene cédula registrada; no se puede restablecer.',
            ]);
        }

        // El cast 'hashed' del modelo hashea la contraseña al asignarla.
        $user->forceFill([
            'password' => $user->national_id,
            'must_change_password' => true,
        ])->save();

        $user->tokens()->delete();
    }
}
