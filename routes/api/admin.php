<?php

// Administración: usuarios, roles, tarifas y auditoría

use App\Http\Controllers\Admin\AdminPermissionController;
use App\Http\Controllers\Admin\AdminRoleController;
use App\Http\Controllers\Admin\AdminRolePermissionController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AdminUserPasswordResetController;
use App\Http\Controllers\Admin\AuditRequestLogListController;
use App\Http\Controllers\Admin\AuditRequestLogShowController;
use App\Http\Controllers\Admin\MobilizationOverviewController;
use App\Http\Controllers\Admin\RateConfigurationListController;
use App\Http\Controllers\Admin\RateConfigurationStatusController;
use App\Http\Controllers\Admin\RateConfigurationStoreController;
use App\Http\Controllers\Admin\RateConfigurationUpdateController;
use App\Http\Controllers\Admin\SystemLogListController;
use Illuminate\Support\Facades\Route;

// Usuarios y roles: exclusivo del administrador
Route::middleware('role:administrador')->group(function () {
    Route::apiResource('admin/usuarios', AdminUserController::class);
    Route::post('admin/usuarios/{id}/restablecer-contrasena', AdminUserPasswordResetController::class)->whereNumber('id');
    Route::get('admin/roles', AdminRoleController::class);
    Route::get('admin/permisos', AdminPermissionController::class);
    Route::put('admin/roles/{id}/permisos', [AdminRolePermissionController::class, 'update'])->whereNumber('id');
});

Route::middleware('permission:tarifas.gestionar')->group(function () {
    Route::get('/tarifas', RateConfigurationListController::class);
    Route::post('/tarifas', RateConfigurationStoreController::class);
    Route::put('/tarifas/{id}', RateConfigurationUpdateController::class);
    Route::patch('/tarifas/{id}/estado', RateConfigurationStatusController::class);
});

Route::middleware('permission:auditoria.ver')->group(function () {
    Route::get('/logs-sistema', SystemLogListController::class);
    Route::get('/auditoria/peticiones', AuditRequestLogListController::class);
    Route::get('/auditoria/peticiones/{id}', AuditRequestLogShowController::class)->whereNumber('id');
});

// Consulta operativa: lectura con el permiso de auditoría existente.
Route::get('admin/movilizaciones', MobilizationOverviewController::class)
    ->middleware(['role:administrador,secretaria', 'permission:auditoria.ver']);
