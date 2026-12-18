<?php

namespace App\Http\Controllers\Workshop;

use App\Http\Controllers\Controller;
use Domain\Workshop\Models\SupplyInventory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class SupplyInventoryListController extends Controller
{
    /** Palabras del nombre que definen cada categoría; gana la primera que coincide. */
    private const CATEGORIES = [
        'aceite' => ['aceite', 'lubricante', 'motor'],
        'filtro' => ['filtro'],
        'freno' => ['freno', 'pastilla', 'líquido', 'liquido'],
    ];

    public function __invoke(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'No autenticado.'], 401);
        }

        $filters = $request->validate([
            'q' => 'nullable|string|max:100',
            'stock' => 'nullable|in:ok,bajo,agotado',
            'category' => 'nullable|in:aceite,filtro,freno,otro',
        ]);

        $query = SupplyInventory::query()
            ->withMax('entries as last_entry_at', 'created_at')
            ->withCasts(['last_entry_at' => 'datetime'])
            ->when($filters['q'] ?? null, fn (Builder $q, string $search) => $q->where('supply_name', 'ilike', "%{$search}%"));

        // Mismo criterio que stockStatus() del frontend.
        match ($filters['stock'] ?? null) {
            'agotado' => $query->where('current_stock', '<=', 0),
            'bajo' => $query->whereBetween('current_stock', [1, 4]),
            'ok' => $query->where('current_stock', '>=', 5),
            default => null,
        };

        if ($category = $filters['category'] ?? null) {
            $this->filterCategory($query, $category);
        }

        $supplies = $query->orderBy('supply_name')->paginate($this->resolvePerPage($request));

        // Totales del inventario completo, sin filtros, para las tarjetas.
        $summary = SupplyInventory::query()
            ->selectRaw('count(*) as total, count(*) filter (where current_stock <= 0) as agotados, count(*) filter (where current_stock between 1 and 4) as bajos')
            ->toBase()
            ->first();

        return response()->json($supplies->toArray() + ['summary' => $summary]);
    }

    private function filterCategory(Builder $query, string $category): void
    {
        foreach (self::CATEGORIES as $name => $words) {
            $matches = fn (Builder $q) => collect($words)->each(fn ($word) => $q->orWhere('supply_name', 'ilike', "%{$word}%"));
            if ($name === $category) {
                $query->where($matches);

                return;
            }
            $query->whereNot($matches);
        }
    }
}
