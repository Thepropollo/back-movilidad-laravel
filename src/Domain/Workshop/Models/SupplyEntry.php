<?php

namespace Domain\Workshop\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['supply_id', 'user_id', 'quantity', 'reference', 'created_at'])]
class SupplyEntry extends Model
{
    public $timestamps = false;

    protected $casts = ['created_at' => 'datetime'];
}
