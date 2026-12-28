<?php

// Compensaciones (viáticos) de conductores

use App\Http\Controllers\Compensations\DriverCompensationAprobarController;
use App\Http\Controllers\Compensations\DriverCompensationCalculateController;
use App\Http\Controllers\Compensations\DriverCompensationLiquidadasController;
use App\Http\Controllers\Compensations\DriverCompensationLiquidarController;
use App\Http\Controllers\Compensations\DriverCompensationListController;
use App\Http\Controllers\Compensations\DriverCompensationMineController;
use App\Http\Controllers\Compensations\DriverCompensationReceiptDownloadController;
use App\Http\Controllers\Compensations\DriverCompensationReceiptUploadController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:compensaciones.gestionar')->group(function () {
    Route::get('/compensaciones/pendientes', DriverCompensationListController::class);
    Route::get('/compensaciones/liquidadas', DriverCompensationLiquidadasController::class);
    Route::post('/compensaciones/comprobantes', DriverCompensationReceiptUploadController::class);
    Route::get('/compensaciones/{hoja_ruta_id}/comprobante', DriverCompensationReceiptDownloadController::class);
    Route::get('/compensaciones/{hoja_ruta_id}/calcular', DriverCompensationCalculateController::class);
    Route::post('/compensaciones/{hoja_ruta_id}/liquidar', DriverCompensationLiquidarController::class);
    Route::post('/compensaciones/{hoja_ruta_id}/aprobar', DriverCompensationAprobarController::class);
});

Route::middleware('permission:conductor.operar')->group(function () {
    Route::get('/mis-compensaciones', [DriverCompensationMineController::class, 'index']);
    Route::patch('/compensaciones/{id}/confirmar', [DriverCompensationMineController::class, 'confirm']);
});
