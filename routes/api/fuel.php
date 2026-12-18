<?php

// Combustible: órdenes y estaciones de servicio

use App\Http\Controllers\Fuel\DriverFuelOrdersController;
use App\Http\Controllers\Fuel\FuelOrderDespacharController;
use App\Http\Controllers\Fuel\FuelOrderShowController;
use App\Http\Controllers\Fuel\FuelOrderStoreController;
use App\Http\Controllers\Fuel\ServiceStationListController;
use App\Http\Controllers\Fuel\ServiceStationManageController;
use App\Http\Controllers\Fuel\ServiceStationToggleController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:combustible.gestionar')->group(function () {
    Route::post('/ordenes-combustible', FuelOrderStoreController::class);
    Route::get('/ordenes-combustible/{codigo_orden}', FuelOrderShowController::class);
    Route::patch('/ordenes-combustible/{codigo_orden}/despachar', FuelOrderDespacharController::class);
    Route::post('/estaciones-servicio', [ServiceStationManageController::class, 'store']);
    Route::patch('/estaciones-servicio/{id}', [ServiceStationManageController::class, 'update']);
    Route::patch('/estaciones-servicio/{id}/toggle', ServiceStationToggleController::class);
});

Route::middleware('permission:combustible.ver')->group(function () {
    Route::get('/estaciones-servicio', ServiceStationListController::class);
});

// Sin permiso de rol: el controlador decide el alcance (todas o las del conductor)
Route::get('/mis-ordenes-combustible', DriverFuelOrdersController::class);
