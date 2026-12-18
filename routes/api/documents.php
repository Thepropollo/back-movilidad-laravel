<?php

// Documentos institucionales y firmas

use App\Http\Controllers\Documents\InstitutionalDocumentController;
use Illuminate\Support\Facades\Route;

Route::get('/documentos/catalogo', [InstitutionalDocumentController::class, 'catalog']);
Route::get('/documentos', [InstitutionalDocumentController::class, 'index']);
Route::post('/documentos/generar', [InstitutionalDocumentController::class, 'generate']);
Route::post('/documentos/adjuntar', [InstitutionalDocumentController::class, 'upload']);
Route::post('/documentos/{id}/firmar', [InstitutionalDocumentController::class, 'sign']);
Route::get('/documentos/{id}/verificar', [InstitutionalDocumentController::class, 'verify']);
Route::get('/documentos/{id}/archivo', [InstitutionalDocumentController::class, 'download']);
Route::get('/documentos/{id}/constancia-firmas', [InstitutionalDocumentController::class, 'signatureCertificate']);
Route::get('/documentos/{id}/paquete-firmado', [InstitutionalDocumentController::class, 'signedPackage']);
Route::get('/documentos/{id}/vista-previa', [InstitutionalDocumentController::class, 'preview']);
