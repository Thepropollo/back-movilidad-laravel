<?php

namespace Domain\Compensations\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'rate_key',
    'rate_label',
    'rate_group',
    'rate_value',
    'is_active',
])]
class RateConfiguration extends Model
{
    use HasFactory;

    protected $table = 'rate_configurations';

    const CREATED_AT = null;

    /**
     * Valor que usan los cálculos: null si la tarifa no existe (el cálculo aplica su valor por defecto)
     * y 0 si está suspendida (ese concepto no se paga).
     */
    public static function amount(string $key): ?float
    {
        $rate = static::where('rate_key', $key)->first(['rate_value', 'is_active']);
        if (! $rate) {
            return null;
        }

        return $rate->is_active ? (float) $rate->rate_value : 0.0;
    }

    protected function casts(): array
    {
        return [
            'rate_value' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }
}
