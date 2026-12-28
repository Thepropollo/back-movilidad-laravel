<?php

namespace App\Http\Controllers\Compensations;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class DriverCompensationReceiptUploadController extends Controller
{
    // Prefijo que identifica en payment_receipt_url un comprobante subido (y no una referencia de texto).
    public const PREFIX = 'comprobantes-compensacion/';

    public function __invoke(Request $request)
    {
        $request->validate([
            'comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'comprobante.mimes' => 'El comprobante debe ser una imagen (jpg, png, webp) o un PDF.',
            'comprobante.max' => 'El comprobante no puede superar 5 MB.',
        ]);

        // Disco privado: el archivo solo se entrega por el endpoint autenticado de descarga.
        $path = $request->file('comprobante')->store(rtrim(self::PREFIX, '/'), 'local');

        return response()->json(['path' => $path], 201);
    }
}
