<?php

namespace Tests\Concerns;

use Domain\Auth\Models\Driver;
use Domain\Auth\Models\User;
use Domain\Documents\Models\DocumentSignature;
use Domain\Documents\Models\GeneratedDocument;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Vehicles\Models\Vehicle;

/** Registra la orden de movilización de una solicitud con las firmas de todos sus espacios (sin criptografía). */
trait FirmaOrdenMovilizacion
{
    /** Asigna chofer (con licencia y cédula) y vehículo disponible con placa y matrícula; el actor debe ser secretaría. */
    protected function asignarHojaRutaDisponible(int $requestId): void
    {
        MobilizationRequest::whereKey($requestId)->update(['status' => 'autorizada_secretaria']);
        $this->postJson('/api/hojas-ruta', [
            'request_id' => $requestId,
            'vehicle_id' => Vehicle::query()->where('operational_status', 'disponible')
                ->whereColumn('current_mileage', '<', 'next_oil_change_mileage')->orderBy('id')->value('id'),
            'driver_id' => Driver::query()->where('is_available', true)->whereHas('licenses')->value('id'),
        ])->assertSuccessful();
    }

    protected function firmarOrdenMovilizacion(int $requestId): GeneratedDocument
    {
        $signerId = User::where('email', 'secretaria@uleam.edu.ec')->value('id');
        $orden = GeneratedDocument::create([
            'document_type' => 'orden_movilizacion',
            'source' => 'uploaded',
            'request_id' => $requestId,
            'file_path' => 'documentos/orden.pdf',
            'original_filename' => 'orden.pdf',
            'mime_type' => 'application/pdf',
            'file_hash' => str_repeat('b', 64),
            'generated_by' => $signerId,
        ]);

        foreach (GeneratedDocument::signatureSlots('orden_movilizacion') as $slot => $config) {
            DocumentSignature::create([
                'document_id' => $orden->id,
                'user_id' => $signerId,
                'slot' => $slot,
                'slot_label' => $config['label'],
                'document_hash' => str_repeat('b', 64),
                'signed_payload' => '{}',
                'crypto_signature' => 'x',
                'key_fingerprint' => 'x',
                'signed_at' => now(),
            ]);
        }

        return $orden;
    }
}
