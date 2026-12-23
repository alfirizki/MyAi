<?php

use App\Libraries\SheetEditor;
use CodeIgniter\Test\CIUnitTestCase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Tambah sheet rekap ke file Excel pengguna: deteksi header, spesifikasi dari AI, rumus COUNTIFS/SUMIFS, sheet lain utuh.
 *
 * @internal
 */
final class SheetEditorTest extends CIUnitTestCase
{
    /** Mirip "Form Outdoor Branding": judul di atas, header di baris 4, data baris 5+, satu rumus di kolom total. */
    private function book(): Spreadsheet
    {
        $book = new Spreadsheet();
        $ws = $book->getActiveSheet();
        $ws->setTitle('Form Outdoor Branding');
        $ws->setCellValue('A1', 'FORM OUTDOOR BRANDING 2026-2027');
        $ws->setCellValue('A2', 'Cabang Pekanbaru');
        $ws->fromArray(['No', 'Distrik', 'Nama Toko', 'Brand', 'Status', 'Type Outdoor', 'Ukuran', 'Unit', 'Total'], null, 'A4');
        $rows = [
            ['Pekanbaru Kota', 'Toko A', 'Noodle', 'New', 'Billboard', '4x6', 1],
            ['Pekanbaru Kota', 'Toko B', 'Noodle', 'Exist', 'Neon Box', '1x2', 2],
            ['Pekanbaru Kota', 'Toko C', 'Nici', 'WO', 'Billboard', '4x6', 1],
            ['Kampar', 'Toko D', 'Noodle', 'New', 'Neon Box', '1x2', 3],
            ['Kampar', 'Toko E', 'Nici', 'New', 'Neon Box', '1x2', 1],
            ['Kampar', 'Toko F', 'Nici', 'Exist', 'Billboard', '4x6', 1],
            ['Dumai', 'Toko G', 'Noodle', 'WO', 'Billboard', '4x6', 2],
        ];
        foreach ($rows as $i => $r) {
            $n = 5 + $i;
            $ws->fromArray(array_merge([$i + 1], $r), null, 'A' . $n);
            $ws->setCellValue('I' . $n, '=H' . $n . '*1');
        }
        // sheet lain harus tetap utuh
        $book->createSheet()->setTitle('Catatan')->setCellValue('A1', 'jangan diubah');

        return $book;
    }

    public function testDetectsRequests(): void
    {
        $this->assertTrue(SheetEditor::wants('bantu bikin kan dan tambahkan sheet resume dari sheet form outdoor branding, bikin resume perdistrik'));
        $this->assertTrue(SheetEditor::wants('buatkan rekap per wilayah'));
        $this->assertTrue(SheetEditor::wants('tolong tambahkan satu sheet baru berisi pivot'));
        $this->assertFalse(SheetEditor::wants('jelaskan isi file ini'));
        $this->assertTrue(SheetEditor::isWorkbook(['original_name' => 'Outdoor 2026 2027 - Cabang Pekanbaru.xlsx']));
        $this->assertFalse(SheetEditor::isWorkbook(['original_name' => 'laporan.pdf']));
    }

    public function testProfileFindsHeaderAndValues(): void
    {
        $p = SheetEditor::profile($this->book());
        $info = $p['sheets']['Form Outdoor Branding'];
        $this->assertSame(4, $info['header']);
        $this->assertSame(5, $info['start']);
        $this->assertSame('Distrik', $info['cols']['B']['name']);
        $this->assertSame(3, $info['cols']['B']['distinct']);
        $this->assertStringContainsString('"Noodle"×4', $p['text']);
        $this->assertStringContainsString('"Billboard"×4', $p['text']);
    }

    public function testAddsResumeSheetWithFormulas(): void
    {
        $book = $this->book();
        $profile = SheetEditor::profile($book);
        $ai = 'Berikut spesifikasinya: {"sheet_name":"Resume","tables":['
            . '{"title":"Noodle per distrik","source_sheet":"Form Outdoor Branding","data_start_row":5,"rows":"B","columns":[{"col":"E","values":["New","Exist","WO"]},{"col":"F","values":null}],"filters":[{"col":"D","value":"Noodle"}],"measure":{"type":"count"}},'
            . '{"title":"Nici per distrik","source_sheet":"Form Outdoor Branding","data_start_row":5,"rows":"B","columns":[{"col":"E","values":["New","Exist","WO"]}],"filters":[{"col":"D","value":"Nici"}],"measure":{"type":"sum","col":"H"}}'
            . '],"note":"dihitung per baris toko"}';
        $spec = SheetEditor::parseSpec($ai, $profile);
        $this->assertCount(2, $spec['tables']);
        $out = SheetEditor::apply($book, $spec, $profile);

        $this->assertSame('Resume', $out['sheet']);
        $this->assertSame(['Form Outdoor Branding', 'Catatan', 'Resume'], $book->getSheetNames());
        $this->assertSame('jangan diubah', $book->getSheetByName('Catatan')->getCell('A1')->getValue());
        $ws = $book->getSheetByName('Resume');

        // Tabel 1: header 2 tingkat (status → type), baris = distrik terurut
        $this->assertSame('Noodle per distrik', $ws->getCell('A1')->getValue());
        $this->assertSame('Distrik', $ws->getCell('A3')->getValue());
        $this->assertSame('New', $ws->getCell('B3')->getValue());
        $this->assertSame('Billboard', $ws->getCell('B4')->getValue());
        $this->assertSame('Neon Box', $ws->getCell('C4')->getValue());
        $this->assertSame('Dumai', $ws->getCell('A5')->getValue());
        $formula = $ws->getCell('C6')->getValue(); // Kampar, New, Neon Box
        $this->assertStringStartsWith('=COUNTIFS(', $formula);
        $this->assertStringContainsString("'Form Outdoor Branding'!\$B\$5:\$B\$11,\$A6", $formula);
        $this->assertStringContainsString('"Noodle"', $formula);
        // Excel menghitung rumus yang sama dengan pratinjau
        $this->assertEquals(1, $ws->getCell('C6')->getCalculatedValue());
        $this->assertSame(['Kampar', '0', '1', '0', '0', '0', '0', '1'], $out['previews'][0]['rows'][1]);
        $this->assertSame('4', end($out['previews'][0]['rows'])[7], 'total Noodle = 4 baris');

        // Tabel 2: SUMIFS unit Nici
        $last = $out['previews'][1]['rows'];
        $this->assertSame(['Total', '1', '1', '1', '3'], end($last));
        $sumCell = null;
        foreach ($ws->getRowIterator() as $row) {
            if ($ws->getCell('A' . $row->getRowIndex())->getValue() === 'Nici per distrik') {
                $sumCell = 'B' . ($row->getRowIndex() + 4); // judul, catatan, header, baris pertama = Dumai
            }
        }
        $this->assertStringStartsWith('=SUMIFS(', $ws->getCell($sumCell)->getValue());

        $md = SheetEditor::markdown($out, $spec['note']);
        $this->assertStringContainsString('### Noodle per distrik', $md);
        $this->assertStringContainsString('| Kampar |', $md);
    }

    public function testRejectsUnknownColumnsAndSavesFile(): void
    {
        $book = $this->book();
        $profile = SheetEditor::profile($book);
        try {
            SheetEditor::parseSpec('{"tables":[{"rows":"ZZ"}]}', $profile);
            $this->fail('kolom tidak ada harus ditolak');
        } catch (\App\Libraries\ApiException $e) {
            $this->assertStringContainsString('tidak cocok', $e->getMessage());
        }
        $spec = SheetEditor::parseSpec('{"sheet_name":"Resume","tables":[{"title":"Per distrik","source_sheet":"salah","rows":"B","columns":[{"col":"E"}]}]}', $profile);
        $this->assertSame('Form Outdoor Branding', $spec['tables'][0]['source'], 'sheet tidak dikenal → sheet pertama');
        $book->createSheet()->setTitle('Resume');
        $out = SheetEditor::apply($book, $spec, $profile);
        $this->assertSame('Resume 2', $out['sheet'], 'nama bentrok tidak menimpa sheet yang ada');

        $path = tempnam(sys_get_temp_dir(), 'sh') . '.xlsx';
        SheetEditor::save($book, $path);
        $again = SheetEditor::load($path, 'x.xlsx');
        $this->assertContains('Resume 2', $again->getSheetNames());
        $this->assertSame('=H5*1', $again->getSheetByName('Form Outdoor Branding')->getCell('I5')->getValue(), 'rumus asli utuh');
        @unlink($path);
    }

    public function testExtractionSurvivesExternalAndUnknownFormulas(): void
    {
        $book = new Spreadsheet();
        $ws = $book->getActiveSheet()->setTitle('Form Outdoor Branding');
        $ws->fromArray([['Distrik', 'Brand'], ['Kampar', 'Noodle']]);
        $ws->setCellValue('C2', '=[Lain.xlsx]Sheet1!A1'); // rujukan ke workbook lain
        $ws->setCellValue('D2', '=FUNGSITIDAKADA(1)');
        $path = tempnam(sys_get_temp_dir(), 'ex') . '.xlsx';
        SheetEditor::save($book, $path);
        [$text] = \App\Libraries\AttachmentService::extract($path, 'xlsx', false);
        @unlink($path);
        $this->assertStringContainsString('--- Sheet: Form Outdoor Branding ---', $text);
        $this->assertStringContainsString("Kampar\tNoodle", $text, 'isi tetap terbaca walau ada rumus yang tidak bisa dihitung');
    }
}
