<?php

use App\Http\Controllers\Auth\ChangePasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\MeController;
use App\Http\Controllers\Auth\RegisterController;

use Illuminate\Support\Facades\Route;

// Sesión
Route::post('/login', LoginController::class)->middleware('throttle:login');
Route::post('/register', RegisterController::class)->middleware('throttle:10,1');

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::post('/logout', LogoutController::class);
    Route::get('/me', MeController::class);
    Route::post('/cambiar-contrasena', ChangePasswordController::class);

    // Con contraseña restablecida por el administrador, solo se permiten las rutas de arriba.
    Route::middleware('password.changed')->group(function () {
        // Un archivo por módulo, con el mismo nombre que su carpeta de controladores.
        foreach (['solicitudes', 'trips', 'vehicles', 'fuel', 'compensations', 'workshop', 'documents', 'reports', 'admin', 'alerts'] as $module) {
            require __DIR__."/api/{$module}.php";
        }
    });
});
