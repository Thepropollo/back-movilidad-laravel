<?php

namespace Domain\Requests\Models;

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

    /** Claves que leen los cálculos de viáticos, horas extra y combustible: no se pueden suspender. */
    public const SYSTEM_KEYS = [
        'viatico_diario', 'alojamiento_diario', 'alimentacion_diaria', 'extra_50', 'extra_100',
        'precio_diesel', 'precio_extra', 'precio_super',
    ];

    protected function casts(): array
    {
        return [
            'rate_value' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }
}
