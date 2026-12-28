<?php

// Taller y mantenimiento: actas, inspecciones, novedades y órdenes

use App\Http\Controllers\Workshop\ChecklistComponentsController;
use App\Http\Controllers\Workshop\CloseWorkOrderController;
use App\Http\Controllers\Workshop\CreateWorkOrderController;
use App\Http\Controllers\Workshop\DeliveryReceptionActArrivalController;
use App\Http\Controllers\Workshop\DeliveryReceptionActStoreController;
use App\Http\Controllers\Workshop\IssueLogListController;
use App\Http\Controllers\Workshop\IssueLogStoreController;
use App\Http\Controllers\Workshop\MechanicListController;
use App\Http\Controllers\Workshop\MechanicWorkOrdersController;
use App\Http\Controllers\Workshop\OilChangeDueListController;
use App\Http\Controllers\Workshop\PendingRouteSheetsController;
use App\Http\Controllers\Workshop\SupplyInventoryListController;
use App\Http\Controllers\Workshop\SupplyInventoryManageController;
use Illuminate\Support\Facades\Route;

// El conductor reporta una novedad del vehículo
Route::middleware('permission:conductor.operar')->group(function () {
    Route::post('/novedades', IssueLogStoreController::class);
});

Route::middleware('permission:talleres.gestionar')->group(function () {
    Route::post('/actas-entrega', DeliveryReceptionActStoreController::class);
    Route::post('/actas-recepcion-llegada', DeliveryReceptionActArrivalController::class);
    Route::get('/inspecciones/pendientes', PendingRouteSheetsController::class);
    Route::get('/inspecciones/componentes', ChecklistComponentsController::class);
    Route::get('/novedades', IssueLogListController::class);
    Route::get('/cambios-aceite-vencidos', OilChangeDueListController::class);
    Route::get('/ordenes-taller', MechanicWorkOrdersController::class);
    Route::post('/ordenes-taller', CreateWorkOrderController::class);
    Route::patch('/ordenes-taller/{id}/cerrar', CloseWorkOrderController::class);
    Route::get('/insumos', SupplyInventoryListController::class);
    Route::post('/insumos/ingresos', [SupplyInventoryManageController::class, 'storeEntry']);
    Route::get('/insumos/{id}/movimientos', [SupplyInventoryManageController::class, 'movements'])->whereNumber('id');
    Route::get('/mecanicos', MechanicListController::class);
});
