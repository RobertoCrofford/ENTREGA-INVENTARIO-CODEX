<?php

namespace App\Services\Panol;

use RuntimeException;
use ZipArchive;

class CatalogXlsxExporter
{
    /** @return array{path:string,rows:int} */
    public function create(iterable $rows): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('La extensión ZIP es necesaria para exportar el catálogo.');
        }

        $path = tempnam(sys_get_temp_dir(), 'panol-catalog-');
        if ($path === false) {
            throw new RuntimeException('No fue posible preparar la exportación.');
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($path);

            throw new RuntimeException('No fue posible generar el archivo XLSX.');
        }

        $sheetPath = tempnam(sys_get_temp_dir(), 'panol-sheet-');
        if ($sheetPath === false) {
            $zip->close();
            @unlink($path);

            throw new RuntimeException('No fue posible preparar la hoja de cálculo.');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Catálogo" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');

        $headers = ['Tipo', 'Nombre visible', 'Categoría', 'Marca', 'Modelo', 'Ubicación', 'Estado', 'Cantidad', 'Cantidad disponible', 'Código instituto', 'Serial', 'Disponibilidad', 'Detalle'];
        $stream = fopen($sheetPath, 'wb');
        if ($stream === false) {
            $zip->close();
            @unlink($path);
            @unlink($sheetPath);

            throw new RuntimeException('No fue posible escribir la hoja de cálculo.');
        }
        fwrite($stream, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>');
        fwrite($stream, $this->row(1, $headers, []));
        $index = 0;

        foreach ($rows as $item) {
            $values = [
                $item->tipo, $item->material, $item->categoria, $item->marca, $item->modelo,
                $item->ubicacion, $item->estado, (int) $item->cantidad, (int) $item->cantidad_disponible,
                $item->codigo, $item->serial, $item->disponibilidad === 'disponible' ? 'Disponible' : 'No disponible',
                $item->estado_detalle,
            ];
            fwrite($stream, $this->row($index + 2, $values, [7, 8]));
            $index++;
        }
        fwrite($stream, '</sheetData></worksheet>');
        fclose($stream);

        $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($sheetPath);

        return ['path' => $path, 'rows' => $index];
    }

    /** @param array<int, mixed> $values @param array<int, int> $numericColumns */
    private function row(int $row, array $values, array $numericColumns): string
    {
        $xml = '<row r="'.$row.'">';
        foreach ($values as $index => $value) {
            $reference = $this->columnName($index + 1).$row;
            if (in_array($index, $numericColumns, true)) {
                $xml .= '<c r="'.$reference.'"><v>'.(int) $value.'</v></c>';

                continue;
            }

            $text = htmlspecialchars((string) ($value ?? ''), ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $xml .= '<c r="'.$reference.'" t="inlineStr"><is><t xml:space="preserve">'.$text.'</t></is></c>';
        }

        return $xml.'</row>';
    }

    private function columnName(int $column): string
    {
        $name = '';
        while ($column > 0) {
            $remainder = ($column - 1) % 26;
            $name = chr(65 + $remainder).$name;
            $column = intdiv($column - 1, 26);
        }

        return $name;
    }
}
