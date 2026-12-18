<?php

namespace Domain\Documents\Support;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * Rellena una plantilla .xlsx institucional conservando su formato original.
 *
 * Cada página o vehículo se genera a partir de una copia limpia de la hoja
 * original, así las celdas combinadas, bordes y logos no se desplazan.
 */
final class SpreadsheetTemplate
{
    private Spreadsheet $book;

    private Worksheet $pristine;

    private function __construct(string $path)
    {
        if (! is_file($path)) {
            throw new RuntimeException('No existe la plantilla: '.basename($path));
        }
        $this->book = IOFactory::load($path);
        $this->pristine = $this->book->getSheet(0);

        // Conserva solo la primera hoja como referencia; el resto se genera por página.
        while ($this->book->getSheetCount() > 1) {
            $this->book->removeSheetByIndex($this->book->getSheetCount() - 1);
        }
    }

    public static function fromFile(string $path): self
    {
        return new self($path);
    }

    /**
     * Añade una hoja nueva copiada de la plantilla original.
     */
    public function newPage(string $title): Worksheet
    {
        $sheet = clone $this->pristine;
        $sheet->setTitle($this->uniqueTitle($title));
        $this->book->addSheet($sheet);

        return $sheet;
    }

    /**
     * Quita la hoja de referencia cuando ya hay páginas generadas.
     */
    public function finish(): void
    {
        if ($this->book->getSheetCount() > 1) {
            $this->book->removeSheetByIndex(0);
        }
    }

    public function toBinary(): string
    {
        $this->finish();
        $this->book->setActiveSheetIndex(0);

        $tmp = tempnam(sys_get_temp_dir(), 'xlsxout');
        $writer = IOFactory::createWriter($this->book, 'Xlsx');
        $writer->save($tmp);
        $binary = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $binary;
    }

    private function uniqueTitle(string $title): string
    {
        // Los nombres de hoja de Excel admiten 31 caracteres y no admiten : \ / ? * [ ]
        $base = mb_substr(preg_replace('/[:\\\\\/?*\[\]]/', '-', $title) ?? 'Hoja', 0, 28);
        $name = $base;
        $i = 2;
        while ($this->book->sheetNameExists($name)) {
            $name = $base.' '.$i++;
        }

        return $name;
    }
}
