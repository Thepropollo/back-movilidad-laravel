<?php

namespace Domain\Vehicles\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'km_per_gallon'])]
class ConsumptionCategory extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['km_per_gallon' => 'float'];
    }
}
