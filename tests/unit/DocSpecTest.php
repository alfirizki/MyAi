<?php

use App\Libraries\DocSpec;
use App\Libraries\SpecWorkbook;
use CodeIgniter\Test\CIUnitTestCase;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Mesin dokumen JSON: ekstraksi blok docspec, perakitan XLSX berumus, pemeriksaan otomatis, dan terjemahan DOCX/PPTX.
 *
 * @internal
 */
final class DocSpecTest extends CIUnitTestCase
{
    private function xlsxSpec(): array
    {
        return ['format' => 'xlsx', 'title' => 'Penjualan Q1', 'theme' => 'hijau', 'sheets' => [
            ['name' => 'Asumsi', 'cells' => [['ref' => 'A1', 'v' => 'Diskon', 'style' => 'label'], ['ref' => 'B1', 'v' => 0.1, 'fmt' => 'pct', 'style' => 'input']]],
            ['name' => 'Penjualan', 'title' => 'Penjualan Q1 2027', 'subtitle' => 'Cabang Pekanbaru', 'tables' => [[
                'id' => 'jual', 'header' => ['Produk', 'Qty', 'Harga', 'Total', 'Setelah diskon'], 'formats' => ['text', 'int', 'idr', 'idr', 'idr'],
                'rows' => [['Kopi', 120, 25000, '=B{r}*C{r}', "=D{r}*(1-'Asumsi'!B1)"], ['Teh', 80, 18000, '=B{r}*C{r}', "=D{r}*(1-'Asumsi'!B1)"]],
                'total' => ['label' => 'Total', 'cols' => ['Qty' => 'sum', 'Total' => 'sum', 'E' => 'sum']],
            ]],
                'cells' => [['ref' => 'H4', 'v' => 'Rata-rata harga'], ['ref' => 'I4', 'f' => '=AVERAGE(C{first:jual}:C{last:jual})', 'fmt' => 'idr', 'style' => 'kpi']],
                'conditional' => [['range' => 'D5:D6', 'when' => '>', 'value' => 2000000, 'fill' => 'DCFCE7']],
                'validation' => [['range' => 'F5:F6', 'list' => ['Lunas', 'Belum']]],
                'charts' => [['type' => 'column', 'title' => 'Total per produk', 'table' => 'jual', 'category' => 'Produk', 'values' => ['Total']]],
            ],
        ]];
    }

    public function testExtractsSpecAndKeepsExplanation(): void
    {
        $answer = "Berikut workbook penjualan.\n\n```docspec\n{\"format\":\"xlsx\",\"sheets\":[{\"name\":\"A\",}],}\n```";
        [$spec, $rest, $err] = DocSpec::extract($answer);
        $this->assertNull($err);
        $this->assertSame('A', $spec['sheets'][0]['name'], 'koma di akhir dimaafkan');
        $this->assertSame('Berikut workbook penjualan.', $rest);

        [$spec, , $err] = DocSpec::extract("Ini dia\n```docspec\n{\"format\":\"xlsx\",\"sheets\":[{\"name\":");
        $this->assertNull($spec);
        $this->assertStringContainsString('terpotong', $err);

        [$spec, $rest, $err] = DocSpec::extract("## Judul\n\n| a | b |\n|---|---|\n| 1 | 2 |");
        $this->assertNull($spec);
        $this->assertNull($err, 'jawaban Markdown biasa → mesin lama');
    }

    public function testBuildsWorkbookWithLiveFormulas(): void
    {
        [$book, $problems] = SpecWorkbook::check($this->xlsxSpec());
        $this->assertSame([], $problems);
        $ws = $book->getSheetByName('Penjualan');
        $this->assertSame('Penjualan Q1 2027', $ws->getCell('A1')->getValue());
        $this->assertSame('Produk', $ws->getCell('A4')->getValue(), 'tabel otomatis di bawah judul + subjudul');
        $this->assertSame('=B5*C5', $ws->getCell('D5')->getValue(), '{r} diganti nomor baris');
        $this->assertEquals(3000000, $ws->getCell('D5')->getCalculatedValue());
        $this->assertEquals(2700000, $ws->getCell('E5')->getCalculatedValue(), 'rujukan ke sheet asumsi');
        $this->assertSame('=SUM(D5:D6)', $ws->getCell('D7')->getValue());
        $this->assertSame('=AVERAGE(C5:C6)', $ws->getCell('I4')->getValue(), '{first:id}/{last:id}');
        $this->assertCount(1, $ws->getChartCollection());
        $this->assertCount(1, $ws->getStyle('D5:D6')->getConditionalStyles());
        $this->assertSame('list', $ws->getDataValidationCollection()['F5:F6']->getType());
        $this->assertStringContainsString('Rp', $ws->getStyle('C5')->getNumberFormat()->getFormatCode());
        $this->assertSame('A5', $ws->getFreezePane());
    }

    public function testVerificationFindsFormulaErrors(): void
    {
        $spec = ['sheets' => [['name' => 'Data', 'tables' => [['header' => ['A', 'B', 'Rasio'], 'rows' => [[10, 0, '=A{r}/B{r}'], [5, 1, "='Tidak Ada'!A1"]]]],
            'cells' => [['ref' => 'E1', 'f' => '=WEBSERVICE("http://x")'], ['ref' => 'E2', 'f' => '=SUM({last:salah})']]]]];
        [, $problems] = SpecWorkbook::check($spec);
        $all = implode("\n", $problems);
        $this->assertStringContainsString('C2', $all);
        $this->assertStringContainsString('#DIV/0!', $all);
        $this->assertStringContainsString('C3', $all, 'rujukan ke sheet yang tidak ada');
        $this->assertStringContainsString('WEBSERVICE', $all, 'fungsi di luar daftar putih ditolak');
        $this->assertStringContainsString('E2', $all, 'id tabel tak dikenal');
    }

    public function testSavesReadableFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ds') . '.xlsx';
        $problems = DocSpec::build('xlsx', $this->xlsxSpec(), $path, 'Cadangan');
        $this->assertSame([], $problems);
        $book = IOFactory::load($path);
        $this->assertSame(['Asumsi', 'Penjualan'], $book->getSheetNames());
        $this->assertEquals(3000000, $book->getSheetByName('Penjualan')->getCell('D5')->getOldCalculatedValue(), 'nilai rumus tersimpan untuk pratinjau');
        @unlink($path);
    }

    public function testDocxAndPptxTranslationAndLint(): void
    {
        $docx = ['title' => 'Proposal', 'subtitle' => 'Dinas X', 'blocks' => [
            ['type' => 'heading', 'level' => 1, 'text' => 'Latar'], ['type' => 'paragraph', 'text' => 'Isi **penting**.'],
            ['type' => 'bullets', 'items' => ['Satu', ['text' => 'Dua', 'items' => ['Dua a']]]],
            ['type' => 'callout', 'kind' => 'warning', 'text' => 'Hati-hati'],
            ['type' => 'chart', 'chart' => 'garis', 'title' => 'Tren', 'header' => ['Bulan', 'Nilai'], 'rows' => [['Jan', '10'], ['Feb', '12']]],
            ['type' => 'heading', 'level' => 3, 'text' => 'Lompat'], ['type' => 'heading', 'level' => 1, 'text' => 'Penutup'], ['type' => 'paragraph', 'text' => 'Akhir']]];
        $md = DocSpec::docxMarkdown($docx);
        $this->assertStringContainsString("# Proposal\n\nDinas X", $md);
        $this->assertStringContainsString("- Satu\n- Dua\n  - Dua a", $md);
        $this->assertStringContainsString("> [!WARNING]\n> Hati-hati", $md);
        $this->assertStringContainsString("Grafik: garis — Tren\n\n| Bulan | Nilai |", $md);
        $lint = implode("\n", DocSpec::lint('docx', $docx));
        $this->assertStringContainsString('melompat dari level 1 ke 3', $lint);
        $this->assertStringContainsString('"Lompat" kosong', $lint);

        $pptx = ['title' => 'Strategi', 'theme' => 'biru', 'slides' => [
            ['layout' => 'stats', 'title' => 'Kinerja', 'stats' => [['value' => '45%', 'label' => 'Naik', 'highlight' => true], ['value' => 'Rp2 M', 'label' => 'Omzet']]],
            ['layout' => 'section', 'title' => 'Bagian 2'],
            ['layout' => 'timeline', 'title' => 'Rencana', 'steps' => [['when' => 'Q1', 'text' => 'Riset'], ['when' => 'Q2', 'text' => 'Uji'], ['when' => 'Q3', 'text' => 'Rilis']], 'notes' => 'Bicara pelan'],
            ['layout' => 'bullets', 'title' => 'Padat', 'items' => array_fill(0, 9, 'butir')],
            ['layout' => 'chart', 'title' => 'Tren', 'chart' => ['type' => 'kolom', 'header' => ['Bulan', 'X'], 'rows' => [['Jan', 'banyak']]]]]];
        $md = DocSpec::pptxMarkdown($pptx);
        $this->assertStringContainsString("## Kinerja\n\nLayout: statistik\n\n- **45%** | Naik", $md);
        $this->assertStringContainsString("\n# Bagian 2\n", $md);
        $this->assertStringContainsString('- Q1: Riset', $md);
        $this->assertStringContainsString('> Catatan: Bicara pelan', $md);
        $deck = \App\Libraries\Presentation::parse($md, 'x');
        $this->assertSame('stats', \App\Libraries\Presentation::layoutOf($deck['slides'][0]));
        $this->assertSame('timeline', \App\Libraries\Presentation::layoutOf($deck['slides'][2]));
        $lint = implode("\n", DocSpec::lint('pptx', $pptx));
        $this->assertStringContainsString('9 butir terlalu padat', $lint);
        $this->assertStringContainsString('grafik butuh', $lint);
    }
}
