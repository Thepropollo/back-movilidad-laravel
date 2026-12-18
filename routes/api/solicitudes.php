<?php

// Solicitudes de movilización: crear, consultar, autorizar y aprobar

use App\Http\Controllers\Solicitudes\AprobarGerenciaController;
use App\Http\Controllers\Solicitudes\AutorizarSecretariaController;
use App\Http\Controllers\Solicitudes\ParticipantController;
use App\Http\Controllers\Solicitudes\SolicitudFlujoController;
use App\Http\Controllers\Solicitudes\SolicitudListController;
use App\Http\Controllers\Solicitudes\SolicitudStoreController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:solicitudes.crear')->group(function () {
    Route::post('/solicitudes', SolicitudStoreController::class);
    Route::post('/solicitudes/{id}/participantes', [ParticipantController::class, 'store']);
    Route::get('/estudiantes', [ParticipantController::class, 'searchStudents']);
});

Route::get('/solicitudes', SolicitudListController::class);
Route::get('/solicitudes/{id}/flujo', SolicitudFlujoController::class);
Route::get('/solicitudes/{id}/participantes', [ParticipantController::class, 'index']);

// Aprobaciones: primero secretaría, luego Gerencia Administrativa
Route::middleware('permission:viajes.autorizar')->group(function () {
    Route::patch('/solicitudes/{id}/autorizar-secretaria', AutorizarSecretariaController::class);
});

Route::middleware('permission:viajes.aprobar')->group(function () {
    Route::patch('/solicitudes/{id}/aprobar-gerencia', AprobarGerenciaController::class);
});

// Estudiantes invitados como pasajeros
Route::middleware('permission:invitaciones.responder')->group(function () {
    Route::get('/mis-invitaciones', [ParticipantController::class, 'myInvitations']);
    Route::patch('/participantes/{id}/responder', [ParticipantController::class, 'respond']);
});
