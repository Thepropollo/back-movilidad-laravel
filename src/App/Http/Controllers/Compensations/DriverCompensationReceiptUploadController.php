<?php

namespace App\Http\Controllers\Compensations;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class DriverCompensationReceiptUploadController extends Controller
{
    public function __invoke(Request $request)
    {
        $request->validate([
            'comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'comprobante.mimes' => 'El comprobante debe ser una imagen (jpg, png, webp) o un PDF.',
            'comprobante.max' => 'El comprobante no puede superar 5 MB.',
        ]);

        $path = $request->file('comprobante')->store('comprobantes-compensacion', 'public');

        return response()->json(['url' => Storage::disk('public')->url($path)], 201);
    }
}
