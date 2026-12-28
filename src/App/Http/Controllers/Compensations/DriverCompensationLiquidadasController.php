<?php

namespace App\Http\Controllers\Compensations;

use App\Http\Controllers\Controller;
use Domain\Compensations\Models\DriverCompensation;
use Illuminate\Http\Request;

class DriverCompensationLiquidadasController extends Controller
{
    public function __invoke(Request $request)
    {
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $q = trim((string) $request->query('q', ''));

        $query = DriverCompensation::with([
            'routeSheet.vehicle',
            'routeSheet.driver.user',
            'routeSheet.request.requester',
        ])
            ->where('payment_status', 'verificado_movilidad')
            ->orderBy('id', 'desc');

        if ($q !== '') {
            // Busca por id de hoja de ruta, placa, nombre de conductor o fecha de salida (Y-m-d).
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(function ($w) use ($q, $like) {
                if (ctype_digit($q)) {
                    $w->orWhere('route_sheet_id', (int) $q);
                }
                $w->orWhereHas('routeSheet.vehicle', fn ($v) => $v->where('plate', 'ilike', $like))
                    ->orWhereHas('routeSheet.driver.user', fn ($u) => $u
                        ->where('first_name', 'ilike', $like)
                        ->orWhere('last_name', 'ilike', $like));
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $q)) {
                    $w->orWhereHas('routeSheet.request', fn ($r) => $r->whereDate('departure_date', $q));
                }
            });
        }

        // shortcut: resultados limitados sin paginar, agregar paginación si hay más de 50 liquidaciones relevantes
        return response()->json($query->limit(50)->get());
    }
}
