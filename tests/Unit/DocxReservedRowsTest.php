<?php

namespace Tests\Unit;

use Domain\Documents\Support\DocxTemplate;
use PHPUnit\Framework\TestCase;

class DocxReservedRowsTest extends TestCase
{
    public function test_reserved_rows_are_reused_and_extra_stops_are_preserved(): void
    {
        foreach ([0, 1, 2, 5, 7] as $count) {
            $template = DocxTemplate::fromFile(dirname(__DIR__, 2).'/resources/documentos/plantillas/PST-01-F-006-hoja-de-ruta.docx');
            $rows = [];
            for ($i = 0; $i < $count; $i++) {
                $rows[] = ['Parada de prueba '.($i + 1), '08:00', ''];
            }
            $template->fillRepeatingRows(0, 9, $rows, 5);
            $file = tempnam(sys_get_temp_dir(), 'route-test-');
            try {
                file_put_contents($file, $template->toBinary());
                $zip = new \ZipArchive;
                self::assertTrue($zip->open($file));
                $xml = $zip->getFromName('word/document.xml');
                $zip->close();
                $dom = new \DOMDocument;
                $dom->loadXML($xml);
                $xpath = new \DOMXPath($dom);
                $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
                self::assertSame(16 + max(0, $count - 5), $xpath->query('//w:body/w:tbl[1]/w:tr')->length);
                foreach ($rows as $row) {
                    self::assertStringContainsString($row[0], $xml);
                }
                self::assertStringContainsString('OBSERVACIONES:', $xml);
                self::assertStringContainsString('FIRMA CHOFER:', $xml);
            } finally {
                @unlink($file);
            }
        }
    }
}
