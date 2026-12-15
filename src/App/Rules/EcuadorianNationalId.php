<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Cédula ecuatoriana: 10 dígitos, provincia 01-24 o 30, tercer dígito < 6 y dígito verificador módulo 10. */
class EcuadorianNationalId implements ValidationRule
{
    public static function isValid(string $id): bool
    {
        if (! preg_match('/^\d{10}$/', $id)) {
            return false;
        }

        $province = (int) substr($id, 0, 2);
        if (! (($province >= 1 && $province <= 24) || $province === 30) || (int) $id[2] >= 6) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $value = (int) $id[$i] * ($i % 2 === 0 ? 2 : 1);
            $sum += $value > 9 ? $value - 9 : $value;
        }

        return (10 - $sum % 10) % 10 === (int) $id[9];
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isValid($value)) {
            $fail('La cédula ingresada no es válida.');
        }
    }
}
