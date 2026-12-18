<?php

namespace Domain\Documents\Actions;

use Domain\Documents\Models\GeneratedDocument;
use Domain\Documents\Support\SignatureQr;
use Domain\Documents\Support\SimplePdf;

class GenerateSignatureCertificateAction
{
    /**
     * Constancia PDF de quién firmó un documento. Espera `signatures.user` cargado.
     */
    public function execute(GeneratedDocument $document): string
    {
        $signatures = $document->signatures->sortBy('signed_at')->values();

        $pdf = new SimplePdf('Constancia de firmas', $document->code(), null, false, 'Rev. 01');
        $pdf->heading('Documento');
        $pdf->fields([
            ['Documento', $document->label()],
            ['Código', $document->code()],
            ['ID de documento', $document->id],
            ['Huella del archivo (SHA-256)', $document->file_hash ? substr($document->file_hash, 0, 16).'…' : null],
        ], 2);

        $pdf->heading('Firmas');
        $rows = $signatures->map(fn ($s) => [
            $s->slot_label,
            trim(($s->user?->first_name.' '.$s->user?->last_name) ?: ''),
            (string) $s->user?->national_id,
            optional($s->signed_at)?->format('d/m/Y H:i'),
            substr((string) $s->key_fingerprint, 0, 16),
        ])->all();
        $pdf->table(['Espacio', 'Nombre', 'Cédula', 'Firmado el', 'Huella'], $rows);

        $pdf->heading('Verificación');
        foreach ($signatures as $s) {
            $payload = SignatureQr::payload($document->id, (string) $s->slot, (int) $s->user_id, (string) $s->user?->national_id);
            $pdf->qr(SignatureQr::matrix($payload), $s->slot_label.': '.trim(($s->user?->first_name.' '.$s->user?->last_name) ?: ''));
        }
        $pdf->note('Constancia generada por SIGMOV a partir de las firmas registradas. No reemplaza el certificado acreditado.');

        return $pdf->output();
    }
}
