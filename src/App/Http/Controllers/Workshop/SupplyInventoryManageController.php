<?php

namespace App\Http\Controllers\Workshop;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Domain\Auth\Models\SystemLog;
use Domain\Workshop\Models\SupplyEntry;
use Domain\Workshop\Models\SupplyInventory;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Ingresos de materiales al taller y movimientos de cada material. */
class SupplyInventoryManageController extends Controller
{
    /** Una tanda: varios materiales, existentes (supply_id) o nuevos (nombre y unidad). */
    public function storeEntry(Request $request)
    {
        $data = $request->validate([
            'reference' => 'nullable|string|max:100',
            'items' => 'required|array|min:1|max:50',
            'items.*.supply_id' => 'nullable|integer|exists:supply_inventories,id',
            'items.*.supply_name' => 'required_without:items.*.supply_id|string|max:100',
            'items.*.measurement_unit' => 'required_without:items.*.supply_id|string|max:20',
            'items.*.quantity' => 'required|integer|min:1|max:100000',
        ]);

        $count = DB::transaction(function () use ($request, $data) {
            $now = now();
            foreach ($data['items'] as $index => $item) {
                $supply = isset($item['supply_id'])
                    ? SupplyInventory::findOrFail($item['supply_id'])
                    : $this->newSupply(trim($item['supply_name']), $item['measurement_unit'], $index);

                $supply->increment('current_stock', (int) $item['quantity']); // UPDATE atómico
                SupplyEntry::create([
                    'supply_id' => $supply->id,
                    'user_id' => $request->user()->id,
                    'quantity' => $item['quantity'],
                    'reference' => $data['reference'] ?? null,
                    'created_at' => $now,
                ]);
                SystemLog::create([
                    'user_id' => $request->user()->id,
                    'action' => "Ingresó {$item['quantity']} {$supply->measurement_unit} de {$supply->supply_name}",
                    'affected_table' => 'supply_inventories',
                    'record_id' => $supply->id,
                    'ip_address' => $request->ip(),
                ]);
            }

            return count($data['items']);
        });

        return response()->json([
            'message' => $count === 1 ? 'Ingreso registrado: 1 material.' : "Ingreso registrado: {$count} materiales.",
        ], 201);
    }

    /**
     * Entradas (ingresos) y salidas (órdenes cerradas) de un material, lo último primero.
     * Se filtra y pagina en la base: el historial nunca se carga completo.
     */
    public function movements(Request $request, int $id)
    {
        $filters = $request->validate([
            'type' => 'nullable|in:ingreso,salida',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ], ['to.after_or_equal' => 'La fecha "Hasta" no puede ser anterior a "Desde".']);
        $supply = SupplyInventory::findOrFail($id);

        $inRange = fn (Builder $query, string $column) => $query
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where($column, '>=', "{$from} 00:00:00"))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where($column, '<=', "{$to} 23:59:59"));

        $entries = $inRange(DB::table('supply_entries')->where('supply_id', $supply->id), 'created_at')
            ->selectRaw("'ingreso' as type, created_at as date, quantity, user_id, reference, null::bigint as order_id, null::varchar as plate");

        // Salidas anteriores a guardar el usuario: se muestra el mecánico de la orden.
        $outputs = $inRange(DB::table('work_order_supply_provisions as p')
            ->join('workshop_work_orders as o', 'o.id', '=', 'p.work_order_id')
            ->join('vehicles as v', 'v.id', '=', 'o.vehicle_id')
            ->where('p.supply_id', $supply->id), 'o.exit_date')
            ->selectRaw("'salida' as type, o.exit_date as date, p.quantity_used as quantity, coalesce(p.user_id, o.responsible_mechanic_id) as user_id, null::varchar as reference, o.id as order_id, v.plate");

        $movements = match ($filters['type'] ?? null) {
            'ingreso' => $entries,
            'salida' => $outputs,
            default => $entries->unionAll($outputs),
        };

        return response()->json(
            DB::query()->fromSub($movements, 'm')
                ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
                ->select('m.*', 'u.first_name', 'u.last_name')
                ->orderByDesc('m.date')
                ->paginate(10)
                ->through(fn (object $row) => [
                    'type' => $row->type,
                    'date' => $row->date ? Carbon::parse($row->date)->toIso8601String() : null,
                    'quantity' => $row->quantity,
                    'person' => trim("{$row->first_name} {$row->last_name}"),
                    'detail' => $row->type === 'salida' ? "Orden #{$row->order_id} · {$row->plate}" : ($row->reference ?? ''),
                ])
        );
    }

    private function newSupply(string $name, string $unit, int $index): SupplyInventory
    {
        if (SupplyInventory::whereRaw('lower(supply_name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages([
                "items.{$index}.supply_name" => ["'{$name}' ya está registrado o repetido; elíjalo de la lista."],
            ]);
        }

        return SupplyInventory::create(['supply_name' => $name, 'measurement_unit' => trim($unit), 'current_stock' => 0]);
    }
}
