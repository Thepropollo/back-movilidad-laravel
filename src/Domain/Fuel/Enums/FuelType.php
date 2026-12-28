<?php

namespace Domain\Fuel\Enums;

/**
 * Tipos de combustible válidos. Único punto de normalización y de la clave de tarifa ('precio_*').
 */
enum FuelType: string
{
    case Diesel = 'diesel';
    case Extra = 'extra';
    case Super = 'super';

    /** Normaliza texto libre (mayúsculas, espacios) al tipo válido; null si no existe. */
    public static function fromLoose(?string $raw): ?self
    {
        return self::tryFrom(strtolower(trim((string) $raw)));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function rateKey(): string
    {
        return 'precio_'.$this->value;
    }
}
