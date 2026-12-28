<?php

namespace App\Http\Controllers\Compensations;

use App\Http\Controllers\Controller;
use Domain\Compensations\Models\DriverCompensation;
use Illuminate\Support\Facades\Storage;

class DriverCompensationReceiptDownloadController extends Controller
{
    public function __invoke(int $hoja_ruta_id)
    {
        $receipt = DriverCompensation::where('route_sheet_id', $hoja_ruta_id)->value('payment_receipt_url');

        if (! is_string($receipt) || ! str_starts_with($receipt, DriverCompensationReceiptUploadController::PREFIX)) {
            return response()->json(['message' => 'Esta liquidación no tiene un comprobante adjunto.'], 404);
        }

        // Evita rutas fuera del directorio de comprobantes.
        if (str_contains($receipt, '..') || ! Storage::disk('local')->exists($receipt)) {
            return response()->json(['message' => 'El comprobante no está disponible.'], 404);
        }

        return Storage::disk('local')->response($receipt);
    }
}
