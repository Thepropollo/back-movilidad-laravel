<?php

namespace Tests\Feature;

use App\Http\Controllers\Documents\InstitutionalDocumentController;
use Domain\Auth\Models\User;
use Domain\Documents\Actions\GenerateInstitutionalDocumentAction;
use Domain\Documents\Models\GeneratedDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;
use ZipArchive;

class InstitutionalDocumentResponseTest extends TestCase
{
    use RefreshDatabase;

    public function test_document_response_omits_storage_path_and_private_signature_data(): void
    {
        $author = new User;
        $author->setAttribute('id', 5);
        $author->setAttribute('first_name', 'Ada');
        $author->setAttribute('last_name', 'Vera');
        $author->setAttribute('email', 'ada@example.test');
        $author->setAttribute('national_id', '0000000000');

        $document = new GeneratedDocument;
        $document->setAttribute('id', 42);
        $document->setAttribute('document_type', 'custom');
        $document->setAttribute('file_path', 'private/secret.pdf');
        $document->setAttribute('original_filename', 'document.pdf');
        $document->setAttribute('file_hash', str_repeat('a', 64));
        $document->setRelation('author', $author);
        $document->setRelation('signatures', collect());

        $controller = app(InstitutionalDocumentController::class);
        $present = new ReflectionMethod($controller, 'present');
        $payload = $present->invoke($controller, $document, new User);

        $this->assertArrayNotHasKey('file_path', $payload);
        $this->assertArrayNotHasKey('signatures', $payload);
        $this->assertArrayNotHasKey('email', $payload['author']);
        $this->assertArrayNotHasKey('national_id', $payload['author']);
        $this->assertSame(42, $payload['id']);
    }

    public function test_vista_previa_sirve_pdf_inline(): void
    {
        $this->seed();
        Storage::fake('local');
        $this->actingAsEmail('secretaria@uleam.edu.ec');
        $bytes = "%PDF-1.4\n%fake\n";
        Storage::disk('local')->put('documentos/prueba.pdf', $bytes);
        $document = $this->documentWith('documentos/prueba.pdf', 'prueba.pdf', 'application/pdf', $bytes);

        $response = $this->get("/api/documentos/{$document->id}/vista-previa")->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
        $this->assertSame($bytes, $response->getContent());
    }

    public function test_vista_previa_sirve_imagen_png_inline(): void
    {
        $this->seed();
        Storage::fake('local');
        $this->actingAsEmail('secretaria@uleam.edu.ec');
        $bytes = "\x89PNG\r\n\x1a\nfake";
        Storage::disk('local')->put('documentos/foto.png', $bytes);
        $document = $this->documentWith('documentos/foto.png', 'foto.png', 'image/png', $bytes);

        $response = $this->get("/api/documentos/{$document->id}/vista-previa")->assertOk();

        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
        $this->assertSame($bytes, $response->getContent());
    }

    public function test_vista_previa_convierte_docx_y_xlsx_a_pdf(): void
    {
        $soffice = (string) config('services.libreoffice.binary');
        if (trim((string) shell_exec('command -v '.escapeshellarg($soffice).' 2>/dev/null')) === '') {
            $this->markTestSkipped('LibreOffice (LIBREOFFICE_BIN) no está disponible en este entorno de pruebas.');
        }

        $this->seed();
        Storage::fake('local');
        $this->actingAsEmail('secretaria@uleam.edu.ec');

        $docx = $this->minimalDocx();
        Storage::disk('local')->put('documentos/prueba.docx', $docx);
        $docxDocument = $this->documentWith('documentos/prueba.docx', 'prueba.docx', GenerateInstitutionalDocumentAction::DOCX_MIME, $docx);
        $response = $this->get("/api/documentos/{$docxDocument->id}/vista-previa")->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());

        $xlsx = app(GenerateInstitutionalDocumentAction::class)->informeMensual();
        Storage::disk('local')->put('documentos/prueba.xlsx', $xlsx);
        $xlsxDocument = $this->documentWith('documentos/prueba.xlsx', 'prueba.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $xlsx);
        $response = $this->get("/api/documentos/{$xlsxDocument->id}/vista-previa")->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    private function actingAsEmail(string $email): void
    {
        Sanctum::actingAs(\Domain\Auth\Models\User::where('email', $email)->firstOrFail());
    }

    private function documentWith(string $path, string $filename, string $mime, string $binary): GeneratedDocument
    {
        return GeneratedDocument::create([
            'document_type' => 'hoja_ruta',
            'source' => 'generated',
            'file_path' => $path,
            'original_filename' => $filename,
            'mime_type' => $mime,
            'file_hash' => hash('sha256', $binary),
            'generated_by' => \Domain\Auth\Models\User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
        ]);
    }

    /** DOCX mínimo (un párrafo) para probar la conversión con LibreOffice. */
    private function minimalDocx(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Prueba</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $binary = (string) file_get_contents($file);
        @unlink($file);

        return $binary;
    }
}
