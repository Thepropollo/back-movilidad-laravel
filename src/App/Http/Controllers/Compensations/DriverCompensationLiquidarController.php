<?php

namespace App\Http\Controllers\Compensations;

use App\Http\Controllers\Controller;
use Domain\Compensations\Actions\CalculateDriverCompensationAction;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Compensations\Support\PaymentStatus;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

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
        $receiptUrl = $request->input('comprobante_pago_url');

        return DB::transaction(fn () => $this->liquidar($hojaRutaId, $receiptUrl));
    }

    private function liquidar(int $hojaRutaId, string $receiptUrl): JsonResponse
    {
        // Bloqueo de la hoja: serializa liquidaciones concurrentes (también las de la primera vez, sin fila previa).
        $routeSheet = RouteSheet::lockForUpdate()->findOrFail($hojaRutaId);
        $existing = DriverCompensation::where('route_sheet_id', $hojaRutaId)->lockForUpdate()->value('payment_status');
        if (in_array($existing, [PaymentStatus::CONFIRMADO_CONDUCTOR, PaymentStatus::VERIFICADO_MOVILIDAD], true)) {
            return response()->json(['message' => 'Esta liquidación ya fue confirmada o verificada y no puede reemplazarse.'], 409);
        }

        // Igual que el listado: finalizado solo si nunca se liquidó (cierre administrativo sin evaluación).
        $closedWithoutCompensation = $routeSheet->trip_status === 'finalizado' && $existing === null;
        if ($routeSheet->trip_status !== 'pendiente_feedback' && ! $closedWithoutCompensation) {
            return response()->json(['message' => 'Solo se liquidan viajes con llegada registrada y aún no cerrados.'], 422);
        }

        if (str_starts_with($receiptUrl, DriverCompensationReceiptUploadController::PREFIX)
            && (str_contains($receiptUrl, '..') || ! Storage::disk()->exists($receiptUrl))) {
            return response()->json(['message' => 'El comprobante subido no existe. Vuelva a cargarlo.'], 422);
        }

        // 1. Calcular haberes (lanza MissingArrivalException 422 si la hoja no tiene llegada)
        $calc = $this->calculateAction->execute($hojaRutaId);

        // 2. Registrar en la tabla driver_compensations; al volver a liquidar se limpia el motivo de disputa previo.
        $compensation = DriverCompensation::updateOrCreate(
            ['route_sheet_id' => $hojaRutaId],
            [
                'applied_rate_id' => $calc['applied_rate_id'],
                'allowances_amount' => $calc['allowances_amount'],
                'overtime_50_amount' => $calc['overtime_50_amount'],
                'overtime_100_amount' => $calc['overtime_100_amount'],
                'total_payout' => $calc['total_payout'],
                'payment_receipt_url' => $receiptUrl,
                'payment_status' => PaymentStatus::PENDIENTE_COMPROBANTE,
                'payment_dispute_reason' => null,
                'dispute_observation' => null,
                'lodging_rate_applied' => $calc['lodging_rate'],
                'food_rate_applied' => $calc['food_rate'],
                'overtime_50_rate_applied' => $calc['overtime_50_rate'],
                'overtime_100_rate_applied' => $calc['overtime_100_rate'],
            ]
        );

        return response()->json([
            'message' => 'Comprobante cargado. Liquidación registrada en estado pendiente de auditoría.',
            'compensation' => $compensation,
        ]);
    }
}
