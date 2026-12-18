<?php

namespace App\Http\Controllers\Vehicles;

use App\Http\Controllers\Controller;
use Domain\Auth\Models\SystemLog;
use Domain\Vehicles\Models\ConsumptionCategory;
use Illuminate\Http\Request;

class ConsumptionCategoryController extends Controller
{
    public function index()
    {
        return response()->json(ConsumptionCategory::orderBy('name')->get());
    }

    public function store(Request $request)
    {
        $category = ConsumptionCategory::create($this->validated($request));
        $this->log($request, "Creó categoría de consumo {$category->name}", $category->id);

        return response()->json(['message' => 'Categoría creada.', 'category' => $category], 201);
    }

    public function update(Request $request, int $id)
    {
        $category = ConsumptionCategory::findOrFail($id);
        $category->update($this->validated($request, $id));
        $this->log($request, "Actualizó categoría de consumo {$category->name}", $category->id);

        return response()->json(['message' => 'Categoría actualizada.', 'category' => $category]);
    }

    private function validated(Request $request, ?int $id = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:60|unique:consumption_categories,name,'.($id ?? 'NULL'),
            'km_per_gallon' => 'required|numeric|min:1|max:200',
        ], [
            'name.unique' => 'Ya existe una categoría con ese nombre.',
            'km_per_gallon.min' => 'El consumo debe ser de al menos 1 km por galón.',
            'km_per_gallon.max' => 'El consumo no puede superar 200 km por galón.',
        ]);
    }

    private function log(Request $request, string $action, int $id): void
    {
        SystemLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'affected_table' => 'consumption_categories',
            'record_id' => $id,
            'ip_address' => $request->ip(),
        ]);
    }
}
