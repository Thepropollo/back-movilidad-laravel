<?php

// Flota: vehículos y choferes

use App\Http\Controllers\Vehicles\ConsumptionCategoryController;
use App\Http\Controllers\Vehicles\DriverListController;
use App\Http\Controllers\Vehicles\FleetManageController;
use App\Http\Controllers\Vehicles\MyVehicleController;
use App\Http\Controllers\Vehicles\VehicleListController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:flota.gestionar')->group(function () {
    Route::get('/vehicles', VehicleListController::class);
    Route::post('/vehicles', [FleetManageController::class, 'storeVehicle']);
    Route::patch('/vehicles/{id}', [FleetManageController::class, 'updateVehicle']);
    Route::patch('/vehicles/{id}/documentos', [FleetManageController::class, 'updateVehicleDocuments']);
    Route::get('/drivers', DriverListController::class);
    Route::post('/drivers', [FleetManageController::class, 'storeDriver']);
    Route::patch('/drivers/{id}', [FleetManageController::class, 'updateDriver']);
});

// La lista la usan la flota (asignar) y tarifas (editar)
Route::get('/categorias-consumo', [ConsumptionCategoryController::class, 'index'])
    ->middleware('permission:flota.gestionar,tarifas.gestionar');

Route::middleware('permission:tarifas.gestionar')->group(function () {
    Route::post('/categorias-consumo', [ConsumptionCategoryController::class, 'store']);
    Route::put('/categorias-consumo/{id}', [ConsumptionCategoryController::class, 'update'])->whereNumber('id');
});

Route::middleware('permission:conductor.operar')->group(function () {
    Route::get('/mi-vehiculo', MyVehicleController::class);
});
