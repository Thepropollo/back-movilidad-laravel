<?php

namespace Domain\Vehicles\Models;

use Domain\Trips\Models\RouteSheet;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

#[Fillable([
    'plate',
    'brand',
    'model',
    'year',
    'color',
    'fuel_type',
    'current_mileage',
    'next_oil_change_mileage',
    'operational_status',
    'registration_number',
    'seats',
    'consumption_category_id',
])]
class Vehicle extends Model
{
    use HasFactory;

    protected $table = 'vehicles';

    /**
     * Obtener los documentos legales del vehículo.
     */
    public function legalDocuments(): HasMany
    {
        return $this->hasMany(VehicleLegalDocument::class, 'vehicle_id');
    }

    public function consumptionCategory(): BelongsTo
    {
        return $this->belongsTo(ConsumptionCategory::class);
    }

    /**
     * Rendimiento de la categoría; sin categoría se usa el valor general por combustible.
     */
    public function kmPerGallon(): float
    {
        return $this->consumptionCategory?->km_per_gallon
            ?? (strtolower((string) $this->fuel_type) === 'diesel' ? 35.0 : 30.0);
    }

    /**
     * Regla compartida por asignación y reasignación: no se asigna más personas
     * que asientos. Sin capacidad registrada (null) no bloquea.
     */
    public function ensureCanCarry(int $occupants): void
    {
        if ($this->seats !== null && $occupants > $this->seats) {
            throw ValidationException::withMessages([
                'vehicle_id' => ["El vehículo tiene {$this->seats} asientos y la solicitud requiere {$occupants} personas."],
            ]);
        }
    }

    /**
     * Obtener las hojas de ruta en las que se ha asignado este vehículo.
     */
    public function routeSheets(): HasMany
    {
        return $this->hasMany(RouteSheet::class, 'vehicle_id');
    }
}
