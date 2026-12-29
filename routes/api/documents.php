<?php

// Documentos institucionales

use App\Http\Controllers\Documents\InstitutionalDocumentController;
use Illuminate\Support\Facades\Route;

Route::get('/documentos/catalogo', [InstitutionalDocumentController::class, 'catalog']);
Route::get('/documentos', [InstitutionalDocumentController::class, 'index']);
Route::post('/documentos/generar', [InstitutionalDocumentController::class, 'generate'])->middleware('throttle:20,1');
Route::get('/documentos/requisitos', [InstitutionalDocumentController::class, 'requisitos']);
Route::get('/documentos/disponibles', [InstitutionalDocumentController::class, 'disponibles']);
Route::get('/documentos/{id}/archivo', [InstitutionalDocumentController::class, 'download']);
Route::get('/documentos/{id}/vista-previa', [InstitutionalDocumentController::class, 'preview'])->middleware('throttle:20,1');
