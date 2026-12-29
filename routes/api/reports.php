<?php

// Reportes, indicadores y tablero

use App\Http\Controllers\Reports\AdminFacultyReportController;
use App\Http\Controllers\Reports\AdminKpiController;
use App\Http\Controllers\Reports\DashboardMetricsController;
use App\Http\Controllers\Reports\ReportsController;
use Illuminate\Support\Facades\Route;

Route::get('/dashboard/metrics', DashboardMetricsController::class);

Route::get('/reportes/aceite', [ReportsController::class, 'aceite']);
Route::get('/reportes/novedades', [ReportsController::class, 'novedades']);

Route::middleware('permission:informes.ver')->group(function () {
    Route::get('/reportes/solicitudes', [ReportsController::class, 'solicitudes']);
    Route::get('/reportes/viajes', [ReportsController::class, 'viajes']);
});

Route::middleware('permission:informes.mensual')->group(function () {
    Route::get('/reportes/mensual', [ReportsController::class, 'mensual'])->middleware('throttle:20,1');
});

Route::middleware('permission:informes.flota')->group(function () {
    Route::get('/reportes/flota', [ReportsController::class, 'flota']);
});

Route::middleware('permission:informes.kpis')->group(function () {
    Route::get('/reportes/kpis', AdminKpiController::class);
    Route::get('/reportes/facultades', AdminFacultyReportController::class);
});
