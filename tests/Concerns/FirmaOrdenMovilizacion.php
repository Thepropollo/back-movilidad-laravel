<?php

namespace Tests\Concerns;

use Domain\Auth\Models\User;
use Domain\Requests\Models\DocumentSignature;
use Domain\Requests\Models\GeneratedDocument;

/** Registra la orden de movilización de una solicitud con las firmas de todos sus espacios (sin criptografía). */
trait FirmaOrdenMovilizacion
{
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
