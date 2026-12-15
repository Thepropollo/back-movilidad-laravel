<?php

namespace Domain\Requests\Actions;

use Domain\Requests\Models\GeneratedDocument;
use Domain\Requests\Support\OfficeConverter;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Paquete imprimible: documento institucional en PDF seguido de la constancia de firmas.
 */
class GenerateSignedPackageAction
{
    public function __construct(
        protected GenerateSignatureCertificateAction $certificateAction,
        protected OfficeConverter $converter,
    ) {}

    public function execute(GeneratedDocument $document): string
    {
        $document->loadMissing('signatures.user');
        if ($document->signatures->isEmpty()) {
            throw new \RuntimeException('El documento aún no tiene firmas. No hay constancia que emitir.');
        }

        $pdf = new Fpdi;
        $this->append($pdf, $this->documentPdf($document));
        $this->append($pdf, $this->certificateAction->execute($document));

        return $pdf->Output('S');
    }

    private function documentPdf(GeneratedDocument $document): string
    {
        $binary = Storage::disk('local')->get($document->file_path);
        if ($document->mime_type === 'application/pdf') {
            return $binary;
        }

        $extension = strtolower(pathinfo((string) $document->original_filename, PATHINFO_EXTENSION));

        return $this->converter->toPdf($binary, $extension);
    }

    private function append(Fpdi $pdf, string $bytes): void
    {
        $count = $pdf->setSourceFile(StreamReader::createByString($bytes));
        for ($i = 1; $i <= $count; $i++) {
            $tpl = $pdf->importPage($i);
            $size = $pdf->getTemplateSize($tpl);
            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($tpl);
        }
    }
}
