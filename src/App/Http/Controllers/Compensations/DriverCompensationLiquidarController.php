<?php

namespace App\Http\Controllers\Compensations;

use App\Http\Controllers\Controller;
use Domain\Compensations\Actions\CalculateDriverCompensationAction;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\Request;

class DriverCompensationLiquidarController extends Controller
{
    public function __construct(
        protected CalculateDriverCompensationAction $calculateAction
    ) {}

    public function __invoke(Request $request, $hoja_ruta_id)
    {
        $request->validate([
            // Referencia de texto o URL http(s); se rechazan otros esquemas (javascript:, data:, "DISPUTA:").
            'comprobante_pago_url' => ['required', 'string', 'max:500', 'not_regex:/^\s*(?!https?:)[a-z][a-z0-9+.\-]*:/i'],
        ], [
            'comprobante_pago_url.required' => 'El comprobante de pago es obligatorio.',
            'comprobante_pago_url.not_regex' => 'El comprobante debe ser una referencia o un enlace http(s).',
        ]);

        $hojaRutaId = (int) $hoja_ruta_id;
        $routeSheet = RouteSheet::findOrFail($hojaRutaId);
        if ($routeSheet->trip_status !== 'pendiente_feedback') {
            return response()->json(['message' => 'Solo se liquidan viajes con llegada registrada y aún no cerrados.'], 422);
        }

        $existing = DriverCompensation::where('route_sheet_id', $hojaRutaId)->value('payment_status');
        if (in_array($existing, ['confirmado_conductor', 'verificado_movilidad'], true)) {
            return response()->json(['message' => 'Esta liquidación ya fue confirmada o verificada y no puede reemplazarse.'], 422);
        }
        $receiptUrl = $request->input('comprobante_pago_url');

        // 1. Calcular haberes
        $calc = $this->calculateAction->execute($hojaRutaId);

        // 2. Registrar en la tabla driver_compensations
        $compensation = DriverCompensation::updateOrCreate(
            ['route_sheet_id' => $hojaRutaId],
            [
                'applied_rate_id' => $calc['applied_rate_id'],
                'allowances_amount' => $calc['allowances_amount'],
                'overtime_50_amount' => $calc['overtime_50_amount'],
                'overtime_100_amount' => $calc['overtime_100_amount'],
                'total_payout' => $calc['total_payout'],
                'payment_receipt_url' => $receiptUrl,
                'payment_status' => 'pendiente_comprobante',
                'dispute_observation' => null,
            ]
        );

        return response()->json([
            'message' => 'Comprobante cargado. Liquidación registrada en estado pendiente de auditoría.',
            'compensation' => $compensation,
        ]);
    }
}
