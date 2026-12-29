<?php

namespace Domain\Compensations\Models;

use Domain\Trips\Models\RouteSheet;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'route_sheet_id',
    'applied_rate_id',
    'allowances_amount',
    'overtime_50_amount',
    'overtime_100_amount',
    'total_payout',
    'payment_receipt_url',
    'payment_status',
    'lodging_rate_applied',
    'food_rate_applied',
    'overtime_50_rate_applied',
    'overtime_100_rate_applied',
    'payment_dispute_reason',
    'dispute_observation',
])]
class DriverCompensation extends Model
{
    use HasFactory;

    protected $table = 'driver_compensations';

    public $timestamps = false;

    protected $casts = [
        'allowances_amount' => 'float',
        'overtime_50_amount' => 'float',
        'overtime_100_amount' => 'float',
        'total_payout' => 'float',
        'lodging_rate_applied' => 'decimal:2',
        'food_rate_applied' => 'decimal:2',
        'overtime_50_rate_applied' => 'decimal:2',
        'overtime_100_rate_applied' => 'decimal:2',
    ];

    public function routeSheet(): BelongsTo
    {
        return $this->belongsTo(RouteSheet::class, 'route_sheet_id');
    }
}
