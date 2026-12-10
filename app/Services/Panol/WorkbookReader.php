<?php

namespace App\Services\Panol;

use DomainException;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

class WorkbookReader
{
    private const MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const PACKAGE_REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const HEADERS = [
        'bodega' => 'Bodega',
        'codigoinstituto' => 'Codigo Instituto',
        'categoria' => 'Categoria',
        'marca' => 'Marca',
        'modelo' => 'Modelo',
        'serial' => 'Serial',
        'estado' => 'Estado',
        'comentario' => 'Comentario',
    ];

    private const MAX_ENTRIES = 1500;

    private const MAX_UNCOMPRESSED_BYTES = 80_000_000;

    private const MAX_XML_BYTES = 8_000_000;

    private const MAX_ROWS = 10_000;

    public function read(string $path): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new DomainException('El servidor no tiene habilitada la lectura XLSX.');
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new DomainException('El archivo no es un XLSX válido.');
        }

        try {
            $this->assertSafeArchive($zip);
            $workbook = $this->xml($zip, 'xl/workbook.xml', self::MAX_XML_BYTES);
            $relationships = $this->xml($zip, 'xl/_rels/workbook.xml.rels', self::MAX_XML_BYTES);
            $sharedStrings = $this->sharedStrings($zip);
            $formats = $this->numberFormats($zip);
            $relationshipMap = $this->relationshipMap($relationships);
            $xpath = new DOMXPath($workbook);
            $xpath->registerNamespace('m', self::MAIN_NS);
            $xpath->registerNamespace('r', self::REL_NS);
            $sheets = [];
            $rows = [];

            foreach ($xpath->query('/m:workbook/m:sheets/m:sheet') as $sheet) {
                if (! $sheet instanceof DOMElement || in_array(strtolower($sheet->getAttribute('state') ?: 'visible'), ['hidden', 'veryhidden'], true)) {
                    continue;
                }

                $name = $sheet->getAttribute('name');
                $relationId = $sheet->getAttributeNS(self::REL_NS, 'id');
                $target = $relationshipMap[$relationId] ?? null;
                if (! is_string($target) || ! str_starts_with($target, 'xl/worksheets/') || str_contains($target, '..')) {
                    throw new DomainException('El libro contiene una relación de hoja no admitida.');
                }

                $worksheet = $this->xml($zip, $target, self::MAX_XML_BYTES);
                $sheetRows = $this->worksheetRows($worksheet, $sharedStrings, $formats, $name);
                $rows = [...$rows, ...$sheetRows['rows']];
                $sheets[] = ['nombre' => $name, 'filas' => count($sheetRows['rows'])];

                if (count($rows) > self::MAX_ROWS) {
                    throw new DomainException('El libro supera el límite de filas permitido.');
                }
            }

            if ($sheets === []) {
                throw new DomainException('El libro no contiene hojas visibles con datos.');
            }

            return ['sheets' => $sheets, 'rows' => $rows];
        } finally {
            $zip->close();
        }
    }

    private function assertSafeArchive(ZipArchive $zip): void
    {
        if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
            throw new DomainException('El libro supera el límite de archivos internos permitido.');
        }

        $uncompressed = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            $name = str_replace('\\', '/', (string) ($entry['name'] ?? ''));
            $size = (int) ($entry['size'] ?? 0);
            $compressed = max(1, (int) ($entry['comp_size'] ?? 0));
            if ($name === '' || str_starts_with($name, '/') || preg_match('~(^|/)\.\.(/|$)~', $name)) {
                throw new DomainException('El libro contiene una ruta interna no válida.');
            }
            if (str_contains(strtolower($name), 'vbaproject') || str_starts_with($name, 'xl/externalLinks/')) {
                throw new DomainException('No se admiten macros ni vínculos externos en el libro.');
            }
            if ($size > self::MAX_UNCOMPRESSED_BYTES || $size / $compressed > 250) {
                throw new DomainException('El libro supera los límites de expansión permitidos.');
            }
            $uncompressed += $size;
        }

        if ($uncompressed > self::MAX_UNCOMPRESSED_BYTES) {
            throw new DomainException('El libro supera el límite de contenido descomprimido permitido.');
        }
    }

    private function xml(ZipArchive $zip, string $path, int $maxBytes): DOMDocument
    {
        $index = $zip->locateName($path);
        if ($index === false) {
            throw new DomainException('El libro no contiene la estructura XLSX requerida.');
        }
        $entry = $zip->statIndex($index);
        if ((int) ($entry['size'] ?? 0) > $maxBytes) {
            throw new DomainException('Una hoja del libro supera el límite XML permitido.');
        }
        $contents = $zip->getFromIndex($index);
        if (! is_string($contents) || strlen($contents) > $maxBytes) {
            throw new DomainException('No se pudo leer una parte del libro.');
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->resolveExternals = false;
        $loaded = $document->loadXML($contents, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $loaded) {
            throw new DomainException('El libro contiene XML no válido.');
        }

        return $document;
    }

    private function relationshipMap(DOMDocument $document): array
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('p', self::PACKAGE_REL_NS);
        $map = [];
        foreach ($xpath->query('/p:Relationships/p:Relationship') as $relationship) {
            if (! $relationship instanceof DOMElement || $relationship->getAttribute('TargetMode') === 'External') {
                throw new DomainException('No se admiten vínculos externos en el libro.');
            }
            $id = $relationship->getAttribute('Id');
            $target = ltrim(str_replace('\\', '/', $relationship->getAttribute('Target')), '/');
            $target = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            $map[$id] = $target;
        }

        return $map;
    }

    private function sharedStrings(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }
        $document = $this->xml($zip, 'xl/sharedStrings.xml', self::MAX_XML_BYTES);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('m', self::MAIN_NS);
        $strings = [];
        foreach ($xpath->query('/m:sst/m:si') as $item) {
            $text = '';
            foreach ($xpath->query('.//m:t', $item) as $part) {
                $text .= $part->textContent;
            }
            $strings[] = $text;
        }

        return $strings;
    }

    private function numberFormats(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/styles.xml') === false) {
            return [];
        }
        $document = $this->xml($zip, 'xl/styles.xml', self::MAX_XML_BYTES);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('m', self::MAIN_NS);
        $custom = [];
        foreach ($xpath->query('/m:styleSheet/m:numFmts/m:numFmt') as $format) {
            if ($format instanceof DOMElement) {
                $custom[$format->getAttribute('numFmtId')] = $format->getAttribute('formatCode');
            }
        }
        $result = [];
        foreach ($xpath->query('/m:styleSheet/m:cellXfs/m:xf') as $index => $format) {
            $id = $format instanceof DOMElement ? $format->getAttribute('numFmtId') : '';
            $result[$index] = $custom[$id] ?? '';
        }

        return $result;
    }

    private function worksheetRows(DOMDocument $document, array $sharedStrings, array $formats, string $sheetName): array
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('m', self::MAIN_NS);
        $sourceRows = $xpath->query('/m:worksheet/m:sheetData/m:row');
        $header = null;
        $rows = [];

        foreach ($sourceRows as $sourceRow) {
            if (! $sourceRow instanceof DOMElement) {
                continue;
            }
            $line = (int) $sourceRow->getAttribute('r');
            if ($line < 1) {
                throw new DomainException('Una hoja contiene un número de fila no válido.');
            }
            $cells = [];
            $cellTypes = [];
            foreach ($xpath->query('./m:c', $sourceRow) as $cell) {
                if (! $cell instanceof DOMElement) {
                    continue;
                }
                if (! preg_match('/^([A-Z]+)\d+$/', $cell->getAttribute('r'), $matches)) {
                    throw new DomainException('Una hoja contiene una referencia de celda no válida.');
                }
                $column = $this->columnNumber($matches[1]);
                $type = $cell->getAttribute('t') ?: 'n';
                $formula = $xpath->query('./m:f', $cell)->length > 0;
                $valueNode = $xpath->query('./m:v', $cell)->item(0);
                $value = $valueNode?->textContent ?? '';

                if ($type === 's' && $value !== '') {
                    $sharedIndex = filter_var($value, FILTER_VALIDATE_INT);
                    $value = is_int($sharedIndex) ? ($sharedStrings[$sharedIndex] ?? '') : '';
                } elseif ($type === 'inlineStr') {
                    $value = '';
                    foreach ($xpath->query('./m:is//m:t', $cell) as $part) {
                        $value .= $part->textContent;
                    }
                }

                $format = $formats[(int) $cell->getAttribute('s')] ?? '';
                $field = array_values(self::HEADERS)[$column - 1] ?? null;
                $numericIdentifier = in_array($field, ['Codigo Instituto', 'Serial'], true) && $type === 'n' && $value !== '';
                $precisionDoubt = false;
                if ($numericIdentifier) {
                    $value = $this->expandNumeric($value);
                    if (! preg_match('/^\d+$/', $value)) {
                        $precisionDoubt = true;
                    } else {
                        $significantDigits = strlen(ltrim($value, '0'));
                        $precisionDoubt = $significantDigits > 15;
                        if (! $precisionDoubt && preg_match('/^0+$/', $format)) {
                            $value = str_pad($value, strlen($format), '0', STR_PAD_LEFT);
                        }
                    }
                }

                if (in_array($field, ['Codigo Instituto', 'Serial'], true) && strtoupper(trim($value)) === 'N/A') {
                    $value = '';
                }

                $cells[$column] = $value;
                $cellTypes[$column] = [
                    'type' => $type,
                    'numeric_identifier' => $numericIdentifier,
                    'precision_doubt' => $precisionDoubt,
                    'formula' => $formula,
                ];
            }

            if ($cells === []) {
                continue;
            }
            $values = array_fill(1, count(self::HEADERS), '');
            foreach ($cells as $column => $value) {
                if ($column > count(self::HEADERS) && trim((string) $value) !== '') {
                    throw new DomainException('La hoja «'.$sheetName.'» contiene columnas fuera del formato aprobado.');
                }
                if ($column <= count(self::HEADERS)) {
                    $values[$column] = $value;
                }
            }

            if ($header === null) {
                if ($line !== 1) {
                    throw new DomainException('La cabecera de la hoja «'.$sheetName.'» debe estar en la primera fila.');
                }
                $actual = array_map(fn ($value) => $this->normalizeHeader((string) $value), $values);
                $expected = array_keys(self::HEADERS);
                if (array_slice($actual, 0, count($expected)) !== $expected) {
                    throw new DomainException('La cabecera de la hoja «'.$sheetName.'» no coincide con las ocho columnas aprobadas.');
                }
                $header = true;

                continue;
            }

            if (collect($values)->every(fn ($value) => trim((string) $value) === '')) {
                continue;
            }

            $data = array_combine(array_values(self::HEADERS), $values);
            $types = [];
            foreach ($cellTypes as $column => $metadata) {
                $types[array_values(self::HEADERS)[$column - 1] ?? ''] = $metadata;
            }
            $rows[] = ['sheet' => $sheetName, 'row' => $line, 'data' => $data, 'cell_types' => $types];
        }

        if ($header === null) {
            throw new DomainException('La hoja «'.$sheetName.'» no contiene una cabecera válida.');
        }

        return ['rows' => $rows];
    }

    private function normalizeHeader(string $value): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', trim($value)) ?: trim($value);

        return strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', $ascii));
    }

    private function expandNumeric(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\d+$/', $value)) {
            return $value;
        }
        if (! preg_match('/^(\d+)(?:\.(\d+))?[eE]([+-]?\d+)$/', $value, $parts)) {
            return $value;
        }
        $whole = $parts[1];
        $fraction = $parts[2] ?? '';
        $exponent = (int) $parts[3];
        $digits = $whole.$fraction;
        $decimal = strlen($whole) + $exponent;
        if ($decimal <= 0) {
            return '0.'.str_repeat('0', min(100, abs($decimal))).$digits;
        }
        if ($decimal >= strlen($digits)) {
            return $digits.str_repeat('0', min(100, $decimal - strlen($digits)));
        }

        return substr($digits, 0, $decimal).'.'.substr($digits, $decimal);
    }

    private function columnNumber(string $letters): int
    {
        return array_reduce(str_split($letters), fn (int $number, string $letter) => $number * 26 + ord($letter) - 64, 0);
    }
}
