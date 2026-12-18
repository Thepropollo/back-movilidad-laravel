<?php

// Viajes: hojas de ruta, agenda, paradas, mapas y evaluaciones

use App\Http\Controllers\Trips\AgendaController;
use App\Http\Controllers\Trips\DriverRespondController;
use App\Http\Controllers\Trips\DriverTripsController;
use App\Http\Controllers\Trips\PendingEvaluationsController;
use App\Http\Controllers\Trips\ReassignRouteSheetController;
use App\Http\Controllers\Trips\RouteMapController;
use App\Http\Controllers\Trips\RoutePositionController;
use App\Http\Controllers\Trips\RouteSheetStopController;
use App\Http\Controllers\Trips\RouteSheetStoreController;
use App\Http\Controllers\Trips\TeacherRouteSheetsController;
use App\Http\Controllers\Trips\TripEvaluationStoreController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:hojas_ruta.gestionar')->group(function () {
    Route::post('/hojas-ruta', RouteSheetStoreController::class);
    Route::patch('/hojas-ruta/{id}/reasignar', ReassignRouteSheetController::class);
});

Route::middleware('permission:agenda.ver')->group(function () {
    Route::get('/agenda', AgendaController::class);
});

// El conductor acepta o rechaza la hoja de ruta
Route::middleware('permission:conductor.operar')->group(function () {
    Route::patch('/hojas-ruta/{id}/responder', DriverRespondController::class)->whereNumber('id');
    Route::post('/hojas-ruta/{id}/posicion', RoutePositionController::class)->whereNumber('id');
});

// El conductor ve sus viajes; secretaría ve todos (para reasignar)
Route::middleware('permission:viajes.ver')->group(function () {
    Route::get('/mis-viajes', DriverTripsController::class);
});

// Secretaría liquida estas comisiones desde la misma pantalla (ve todas, no solo las propias).
Route::get('/mis-comisiones-pendientes-liquidar', TeacherRouteSheetsController::class)
    ->middleware('role:docente,solicitante,responsable_facultad,secretaria');

Route::get('/hojas-ruta/{id}/paradas', [RouteSheetStopController::class, 'index']);
Route::post('/hojas-ruta/{id}/paradas', [RouteSheetStopController::class, 'store']);
Route::get('/mapas/viajes', [RouteMapController::class, 'index']);
Route::get('/mapas/viajes/{id}', [RouteMapController::class, 'show']);
Route::post('/evaluaciones', TripEvaluationStoreController::class);
Route::get('/mis-evaluaciones-pendientes', PendingEvaluationsController::class);
