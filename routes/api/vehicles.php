<?php

// Flota: vehículos y choferes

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

Route::middleware('permission:conductor.operar')->group(function () {
    Route::get('/mi-vehiculo', MyVehicleController::class);
});
