<?php

// Alertas (campana de notificaciones)

use App\Http\Controllers\Alerts\AlertsController;
use Illuminate\Support\Facades\Route;

Route::get('/alertas', [AlertsController::class, 'index']);
Route::post('/alertas/{id}/leida', [AlertsController::class, 'markRead']);
