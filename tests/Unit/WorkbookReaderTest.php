<?php

namespace Tests\Unit;

use App\Services\Panol\WorkbookReader;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class WorkbookReaderTest extends TestCase
{
    public function test_skips_hidden_and_very_hidden_sheets_and_flags_precision_before_zero_padding(): void
    {
        $path = $this->syntheticWorkbook();

        try {
            $workbook = (new WorkbookReader)->read($path);
        } finally {
            @unlink($path);
        }

        $this->assertSame([['nombre' => 'Visible', 'filas' => 2]], $workbook['sheets']);
        $row = $workbook['rows'][0];
        $this->assertSame('12345678901234567', $row['data']['Codigo Instituto']);
        $this->assertTrue($row['cell_types']['Codigo Instituto']['precision_doubt']);
        $this->assertTrue($row['cell_types']['Codigo Instituto']['formula']);
        $safeRow = $workbook['rows'][1];
        $this->assertSame('00001234', $safeRow['data']['Codigo Instituto']);
        $this->assertFalse($safeRow['cell_types']['Codigo Instituto']['precision_doubt']);
    }

    private function syntheticWorkbook(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'panol-xlsx-');
        $zip = new ZipArchive;
        $this->assertSame(true, $zip->open($path, ZipArchive::OVERWRITE));

        $zip->addFromString('xl/workbook.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Visible" sheetId="1" r:id="rId1"/>
    <sheet name="Hidden" sheetId="2" state="hidden" r:id="rId2"/>
    <sheet name="VeryHidden" sheetId="3" state="veryHidden" r:id="rId3"/>
  </sheets>
</workbook>
XML);
        $zip->addFromString('xl/_rels/workbook.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="worksheet" Target="worksheets/sheet2.xml"/>
  <Relationship Id="rId3" Type="worksheet" Target="worksheets/sheet3.xml"/>
</Relationships>
XML);
        $zip->addFromString('xl/styles.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <numFmts count="2"><numFmt numFmtId="164" formatCode="000000000000000000"/><numFmt numFmtId="165" formatCode="00000000"/></numFmts>
  <cellXfs count="3"><xf numFmtId="0"/><xf numFmtId="164"/><xf numFmtId="165"/></cellXfs>
</styleSheet>
XML);
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->sheetXml());
        $zip->addFromString('xl/worksheets/sheet2.xml', '<not-a-worksheet/>');
        $zip->addFromString('xl/worksheets/sheet3.xml', '<not-a-worksheet/>');
        $zip->close();

        return $path;
    }

    private function sheetXml(): string
    {
        $headers = ['Bodega', 'Codigo Instituto', 'Categoria', 'Marca', 'Modelo', 'Serial', 'Estado', 'Comentario'];
        $cells = [];
        foreach ($headers as $index => $header) {
            $column = chr(ord('A') + $index);
            $cells[] = '<c r="'.$column.'1" t="inlineStr"><is><t>'.$header.'</t></is></c>';
        }
        $cells[] = '<c r="A2" t="inlineStr"><is><t>Bodega de prueba</t></is></c>';
        $cells[] = '<c r="B2" s="1"><f>12345678901234567</f><v>12345678901234567</v></c>';
        $cells[] = '<c r="C2" t="inlineStr"><is><t>Computador</t></is></c>';
        $cells[] = '<c r="E2" t="inlineStr"><is><t>Modelo sintético</t></is></c>';
        $cells[] = '<c r="A3" t="inlineStr"><is><t>Bodega de prueba</t></is></c>';
        $cells[] = '<c r="B3" s="2"><v>1234</v></c>';
        $cells[] = '<c r="C3" t="inlineStr"><is><t>Computador</t></is></c>';
        $cells[] = '<c r="E3" t="inlineStr"><is><t>Modelo sintético</t></is></c>';

        return '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1">'.implode('', array_slice($cells, 0, 8)).'</row><row r="2">'.implode('', array_slice($cells, 8, 4)).'</row><row r="3">'.implode('', array_slice($cells, 12)).'</row></sheetData></worksheet>';
    }
}
