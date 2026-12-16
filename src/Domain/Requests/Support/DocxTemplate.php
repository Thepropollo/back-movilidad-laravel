<?php

namespace Domain\Requests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Rellena una plantilla .docx institucional conservando su formato original.
 *
 * Opera sobre word/document.xml: busca celdas por su etiqueta y escribe el
 * valor en la celda vecina (o a continuación de la etiqueta cuando el formato
 * usa texto en línea). Todo lo demás (logo, bordes, fuentes) queda intacto.
 */
final class DocxTemplate
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private DOMDocument $dom;

    private DOMXPath $xpath;

    /** @var array<string, string> entradas del zip original, sin tocar */
    private array $entries = [];

    private function __construct(string $binary)
    {
        $zip = new ZipArchive;
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($tmp, $binary);
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new RuntimeException('Plantilla .docx no válida.');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $this->entries[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($tmp);

        $this->dom = new DOMDocument;
        $this->dom->preserveWhiteSpace = true;
        $this->dom->loadXML($this->entries['word/document.xml']);
        $this->xpath = new DOMXPath($this->dom);
        $this->xpath->registerNamespace('w', self::W);
    }

    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new RuntimeException('No existe la plantilla: '.basename($path));
        }

        return new self((string) file_get_contents($path));
    }

    /**
     * Escribe el valor en la celda situada a la derecha de la etiqueta.
     * $occurrence permite elegir la n-ésima coincidencia (0 = primera).
     */
    public function setRight(string $label, mixed $value, int $occurrence = 0): bool
    {
        $cell = $this->findCell($label, $occurrence);
        if (! $cell) {
            return false;
        }
        $next = $this->nextSiblingCell($cell);
        if (! $next) {
            return false;
        }
        $this->setCellText($next, $this->plain($value));

        return true;
    }

    /**
     * Escribe el valor en la misma columna, $rows filas más abajo (firmas y
     * celdas de "Nombre, apellido y cargo").
     */
    public function setBelow(string $label, mixed $value, int $occurrence = 0, int $rows = 1): bool
    {
        $cell = $this->findCell($label, $occurrence);
        if (! $cell) {
            return false;
        }
        $below = $this->cellBelow($cell, $rows);
        if (! $below) {
            return false;
        }
        $this->setCellText($below, $this->plain($value));

        return true;
    }

    /**
     * Para formatos con etiqueta y valor en la misma celda ("PLACA: ____").
     * Sustituye el texto de la etiqueta por "ETIQUETA: valor".
     */
    public function setInline(string $label, mixed $value, int $occurrence = 0): bool
    {
        $cell = $this->findCell($label, $occurrence, true);
        if (! $cell) {
            return false;
        }
        $paragraph = $this->firstParagraph($cell);
        $rPr = $this->firstRunProperties($paragraph);
        $text = trim(preg_replace('/\s+/', ' ', $this->cellText($cell)) ?? '');
        $labelText = $this->findLabelText($text, $label);
        $this->clearParagraphs($cell);
        $this->appendRun($paragraph, rtrim($labelText, ': ').': '.$this->plain($value), $rPr);

        return true;
    }

    /**
     * Rellena filas repetibles (lugares visitados, insumos, componentes).
     * Usa como plantilla la fila $templateRow de la tabla $tableIndex y
     * añade una copia por cada elemento de $rows; cada fila es una lista de
     * textos, una por columna.
     *
     * @param  list<list<mixed>>  $rows
     */
    public function fillRepeatingRows(int $tableIndex, int $templateRow, array $rows): void
    {
        $table = $this->tables()[$tableIndex] ?? null;
        if (! $table) {
            return;
        }
        $trs = $this->directChildren($table, 'tr');
        $template = $trs[$templateRow] ?? null;
        if (! $template) {
            return;
        }

        $anchor = $template;
        foreach ($rows as $i => $values) {
            if ($i === 0) {
                $row = $template;
            } else {
                $row = $template->cloneNode(true);
                $anchor->parentNode?->insertBefore($row, $anchor->nextSibling);
            }
            $anchor = $row;
            $cells = $this->directChildren($row, 'tc');
            foreach ($cells as $c => $cell) {
                $this->setCellText($cell, $this->plain($values[$c] ?? ''));
            }
        }
    }

    /**
     * Añade párrafos de texto al final de una celda identificada por su etiqueta.
     * Útil para bloques de firma con varias personas.
     *
     * @param  list<string>  $lines
     */
    public function appendBelowLabel(string $label, array $lines, int $occurrence = 0, bool $contains = false): bool
    {
        $cell = $this->findCell($label, $occurrence, $contains);
        if (! $cell) {
            return false;
        }
        $below = $this->cellBelow($cell);
        if (! $below) {
            return false;
        }
        foreach ($lines as $line) {
            $p = $this->dom->createElementNS(self::W, 'w:p');
            $this->appendRun($p, $this->plain($line), null);
            $below->appendChild($p);
        }

        return true;
    }

    /**
     * Marca con "X" la casilla asociada a una opción de lista (valor "/" en la
     * celda contigua, como en las plantillas originales).
     */
    public function markOption(string $label, bool $checked): bool
    {
        $cell = $this->findCell($label, 0, true);
        if (! $cell) {
            return false;
        }
        $next = $this->nextSiblingCell($cell);
        if (! $next) {
            return false;
        }
        $this->setCellText($next, $checked ? 'X' : '');

        return true;
    }

    /**
     * Escribe en la celda que está $offset columnas a la derecha de la etiqueta
     * (p. ej. la columna "SI" o "BUENO" de una fila de checklist).
     */
    public function setRelative(string $label, int $offset, string $value): bool
    {
        $cell = $this->findCell($label, 0);
        if (! $cell) {
            return false;
        }
        $target = $cell;
        for ($i = 0; $i < $offset; $i++) {
            $target = $this->nextSiblingCell($target);
            if (! $target) {
                return false;
            }
        }
        $this->setCellText($target, $this->plain($value));

        return true;
    }

    /**
     * Reescribe una celda que contiene varias etiquetas ("N.º ALUMNOS: CURSO: ...")
     * con un párrafo por par etiqueta/valor, conservando el formato original.
     *
     * @param  array<string, mixed>  $pairs  etiqueta => valor
     */
    public function setCellPairs(string $containsLabel, array $pairs): bool
    {
        $cell = $this->findCell($containsLabel, 0, true);
        if (! $cell) {
            return false;
        }

        // Cada párrafo original conserva su posición: solo se reescribe su texto
        // con las etiquetas que contiene, en el orden en que aparecen.
        foreach ($this->directChildren($cell, 'p') as $paragraph) {
            $text = $this->normalize($paragraph->textContent);
            $hits = [];
            foreach (array_keys($pairs) as $label) {
                $pos = mb_strpos($text, $this->normalize((string) $label));
                if ($pos !== false) {
                    $hits[] = [$pos, (string) $label];
                }
            }
            if ($hits === []) {
                continue;
            }
            usort($hits, fn ($a, $b) => $a[0] <=> $b[0]);
            $rPr = $this->firstRunProperties($paragraph);
            $parts = [];
            foreach ($hits as [, $label]) {
                $parts[] = rtrim($label, ': ').': '.$this->plain($pairs[$label]);
            }
            foreach (iterator_to_array($paragraph->childNodes) as $child) {
                if ($child instanceof DOMElement && $child->localName === 'pPr') {
                    continue;
                }
                $paragraph->removeChild($child);
            }
            $this->appendRun($paragraph, implode('   ', $parts), $rPr);
        }

        return true;
    }

    /**
     * Elimina los párrafos vacíos de una celda (dejando al menos uno), para que
     * el texto añadido no herede líneas en blanco del formato original.
     */
    public function removeEmptyParagraphs(string $containsLabel): bool
    {
        $cell = $this->findCell($containsLabel, 0, true);
        if (! $cell) {
            return false;
        }
        $paragraphs = $this->directChildren($cell, 'p');
        foreach ($paragraphs as $i => $p) {
            if ($i > 0 && trim($p->textContent) === '' && count($paragraphs) > 1) {
                $cell->removeChild($p);
            }
        }

        return true;
    }

    /**
     * Añade párrafos al final de una celda (sin borrar lo que ya tiene), por
     * ejemplo bajo "DESCRIPCIÓN DE LA ACTIVIDAD:" o en la línea de firma.
     *
     * @param  list<string>  $lines
     */
    public function appendInCell(string $containsLabel, array $lines): bool
    {
        $cell = $this->findCell($containsLabel, 0, true);
        if (! $cell) {
            return false;
        }
        $paragraphs = $this->directChildren($cell, 'p');
        $last = end($paragraphs) ?: $this->firstParagraph($cell);
        $rPr = $this->firstRunProperties($last);
        foreach ($lines as $line) {
            $p = $this->dom->createElementNS(self::W, 'w:p');
            $cell->appendChild($p);
            $this->appendRun($p, $this->plain($line), $rPr);
        }

        return true;
    }

    /**
     * Marca una opción de casillas dibujadas (cuadros de texto): añade un
     * marcador junto a la etiqueta del párrafo más interno que la contiene.
     */
    public function markInside(string $label, string $mark = 'X'): bool
    {
        $needle = $this->normalize($label);
        $best = null;
        $bestLen = PHP_INT_MAX;
        // Coincidencias exactas (p. ej. "ACEITE" y no "FILTRO DE ACEITE"). Una misma
        // etiqueta puede aparecer duplicada en el XML (texto y respaldo), así que se marcan todas.
        $exact = [];
        foreach ($this->xpath->query('//w:p') as $p) {
            if ($this->normalize($p->textContent) === $needle) {
                $exact[] = $p;
            }
        }
        if ($exact !== []) {
            foreach ($exact as $p) {
                $this->appendRun($p, ' '.$mark, $this->firstRunProperties($p));
            }

            return true;
        }
        if (! $best) {
            foreach ($this->xpath->query('//w:p') as $p) {
                $text = $this->normalize($p->textContent);
                if ($text !== '' && str_contains($text, $needle) && strlen($text) < $bestLen) {
                    $best = $p;
                    $bestLen = strlen($text);
                }
            }
        }
        if (! $best) {
            return false;
        }
        $this->appendRun($best, ' '.$mark, $this->firstRunProperties($best));

        return true;
    }

    /**
     * @param  list<string>  $lines
     */
    private function writeLines(DOMElement $first, array $lines, ?DOMElement $rPr): void
    {
        $this->appendRun($first, array_shift($lines) ?? '', $rPr);
        foreach ($lines as $line) {
            $p = $this->dom->createElementNS(self::W, 'w:p');
            $first->parentNode?->appendChild($p);
            $this->appendRun($p, $line, $rPr);
        }
    }

    public function toBinary(): string
    {
        $this->entries['word/document.xml'] = (string) $this->dom->saveXML();

        $tmp = tempnam(sys_get_temp_dir(), 'docxout');
        $zip = new ZipArchive;
        if ($zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            throw new RuntimeException('No se pudo generar el .docx.');
        }
        foreach ($this->entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $binary = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $binary;
    }

    // ---------------------------------------------------------------------
    // Búsqueda y estructura

    /** @return list<DOMElement> */
    private function tables(): array
    {
        $out = [];
        foreach ($this->xpath->query('//w:body/w:tbl') as $tbl) {
            $out[] = $tbl;
        }

        return $out;
    }

    private function findCell(string $label, int $occurrence = 0, bool $contains = false): ?DOMElement
    {
        $needle = $this->normalize($label);
        $seen = 0;
        foreach ($this->xpath->query('//w:tc') as $cell) {
            $text = $this->normalize($this->cellText($cell));
            $hit = $contains
                ? $needle !== '' && str_contains($text, $needle)
                : $text === $needle || $text === $needle.':';
            if (! $hit) {
                continue;
            }
            if ($seen === $occurrence) {
                return $cell;
            }
            $seen++;
        }

        return null;
    }

    private function nextSiblingCell(DOMElement $cell): ?DOMElement
    {
        $node = $cell->nextSibling;
        while ($node && ! ($node instanceof DOMElement && $node->localName === 'tc')) {
            $node = $node->nextSibling;
        }

        return $node instanceof DOMElement ? $node : null;
    }

    private function cellBelow(DOMElement $cell, int $rows = 1): ?DOMElement
    {
        $index = $this->columnIndex($cell);
        $target = $cell->parentNode;
        for ($step = 0; $step < $rows; $step++) {
            $next = $target?->nextSibling;
            while ($next && ! ($next instanceof DOMElement && $next->localName === 'tr')) {
                $next = $next->nextSibling;
            }
            if (! $next instanceof DOMElement) {
                return null;
            }
            $target = $next;
        }
        $cells = $this->directChildren($target, 'tc');

        return $cells[$index] ?? null;
    }

    private function columnIndex(DOMElement $cell): int
    {
        $i = 0;
        for ($n = $cell->previousSibling; $n; $n = $n->previousSibling) {
            if ($n instanceof DOMElement && $n->localName === 'tc') {
                $i++;
            }
        }

        return $i;
    }

    /** @return list<DOMElement> */
    private function directChildren(DOMElement $parent, string $local): array
    {
        $out = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === $local) {
                $out[] = $node;
            }
        }

        return $out;
    }

    private function firstParagraph(DOMElement $cell): DOMElement
    {
        $p = $this->directChildren($cell, 'p')[0] ?? null;
        if (! $p) {
            $p = $this->dom->createElementNS(self::W, 'w:p');
            $cell->appendChild($p);
        }

        return $p;
    }

    private function firstRunProperties(DOMElement $paragraph): ?DOMElement
    {
        foreach ($paragraph->getElementsByTagNameNS(self::W, 'rPr') as $rPr) {
            return $rPr;
        }

        return null;
    }

    private function cellText(DOMElement $cell): string
    {
        $parts = [];
        foreach ($cell->getElementsByTagNameNS(self::W, 't') as $t) {
            $parts[] = $t->textContent;
        }

        return implode('', $parts);
    }

    private function findLabelText(string $text, string $label): string
    {
        $pos = mb_stripos($text, $label);

        return $pos === false ? $label : mb_substr($text, $pos, mb_strlen($label));
    }

    // ---------------------------------------------------------------------
    // Escritura

    private function setCellText(DOMElement $cell, string $text): void
    {
        $first = $this->firstParagraph($cell);
        $rPr = $this->firstRunProperties($first);
        $this->clearParagraphs($cell);
        $this->appendRun($first, $text, $rPr);
    }

    private function clearParagraphs(DOMElement $cell): void
    {
        $paragraphs = $this->directChildren($cell, 'p');
        foreach ($paragraphs as $i => $p) {
            if ($i === 0) {
                foreach (iterator_to_array($p->childNodes) as $child) {
                    if ($child instanceof DOMElement && $child->localName === 'pPr') {
                        continue;
                    }
                    $p->removeChild($child);
                }
            } else {
                $cell->removeChild($p);
            }
        }
    }

    private function appendRun(DOMElement $paragraph, string $text, ?DOMElement $rPr): void
    {
        $run = $this->dom->createElementNS(self::W, 'w:r');
        if ($rPr) {
            // Los textos de ejemplo de la plantilla suelen ir en gris; el valor debe salir en negro.
            $copy = $rPr->cloneNode(true);
            foreach (iterator_to_array($copy->childNodes) as $child) {
                if ($child instanceof DOMElement && $child->localName === 'color') {
                    $copy->removeChild($child);
                }
            }
            $run->appendChild($copy);
        }
        $t = $this->dom->createElementNS(self::W, 'w:t');
        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        $t->appendChild($this->dom->createTextNode($text));
        $run->appendChild($t);
        $paragraph->appendChild($run);
    }

    private function plain(mixed $value): string
    {
        if ($value === null || $value === false) {
            return '';
        }
        if ($value === true) {
            return 'X';
        }

        // Quita caracteres de control que XML no admite.
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value) ?? '';
    }

    private function normalize(string $text): string
    {
        $text = mb_strtoupper(trim(preg_replace('/\s+/', ' ', $text) ?? ''));

        return rtrim($text, ': ');
    }
}
