<?php

namespace App\Libraries;

use PhpOffice\PhpSpreadsheet\Calculation\Calculation;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Chart\Chart;
use PhpOffice\PhpSpreadsheet\Chart\DataSeries;
use PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues;
use PhpOffice\PhpSpreadsheet\Chart\Legend;
use PhpOffice\PhpSpreadsheet\Chart\PlotArea;
use PhpOffice\PhpSpreadsheet\Chart\Title;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Conditional;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Pembuat XLSX dari spesifikasi JSON (DocSpec): AI mengatur posisi tabel, isi & gaya sel, rumus, sel gabungan,
 * format bersyarat, validasi data, dan grafik secara eksplisit. Setelah dirakit, setiap rumus dihitung untuk
 * menemukan error (#REF!, #DIV/0!, #NAME?, rumus ditolak) yang dikirim balik ke AI untuk diperbaiki.
 *
 * Rumus di baris tabel boleh memakai {r} (baris ini), {first}/{last} (baris data pertama/terakhir tabel ini) dan
 * {first:id}/{last:id} (tabel lain berdasarkan id).
 */
final class SpecWorkbook
{
    private const FONT = 'Calibri';

    public const FORMATS = [
        'int' => '#,##0;[Red]-#,##0', 'dec' => '#,##0.00;[Red]-#,##0.00', 'dec1' => '#,##0.0;[Red]-#,##0.0',
        'idr' => '"Rp"\ #,##0;[Red]-"Rp"\ #,##0', 'usd' => '"$"#,##0.00;[Red]-"$"#,##0.00', 'eur' => '"€"#,##0.00;[Red]-"€"#,##0.00',
        'pct' => '0%', 'pct1' => '0.0%', 'date' => 'dd mmm yyyy', 'datetime' => 'dd mmm yyyy hh:mm', 'year' => '0', 'text' => '@',
    ];

    private const CHARTS = ['column' => [DataSeries::TYPE_BARCHART, 'col', DataSeries::GROUPING_CLUSTERED], 'kolom' => [DataSeries::TYPE_BARCHART, 'col', DataSeries::GROUPING_CLUSTERED],
        'bar' => [DataSeries::TYPE_BARCHART, 'bar', DataSeries::GROUPING_CLUSTERED], 'batang' => [DataSeries::TYPE_BARCHART, 'bar', DataSeries::GROUPING_CLUSTERED],
        'stacked' => [DataSeries::TYPE_BARCHART, 'col', DataSeries::GROUPING_STACKED], 'tumpuk' => [DataSeries::TYPE_BARCHART, 'col', DataSeries::GROUPING_STACKED],
        'line' => [DataSeries::TYPE_LINECHART, null, DataSeries::GROUPING_STANDARD], 'garis' => [DataSeries::TYPE_LINECHART, null, DataSeries::GROUPING_STANDARD],
        'area' => [DataSeries::TYPE_AREACHART, null, DataSeries::GROUPING_STANDARD],
        'pie' => [DataSeries::TYPE_PIECHART, null, null], 'pai' => [DataSeries::TYPE_PIECHART, null, null],
        'doughnut' => [DataSeries::TYPE_DONUTCHART, null, null], 'donat' => [DataSeries::TYPE_DONUTCHART, null, null]];

    private const ERRORS = ['#DIV/0!', '#REF!', '#NAME?', '#VALUE!', '#N/A', '#NUM!', '#NULL!', '#CALC!', '#SPILL!'];

    private array $t = [];
    private array $problems = [];
    /** id tabel → [sheet, first, last, cols(header→huruf)] */
    private array $tables = [];
    private int $charts = 0;

    /**
     * Rakit, periksa, dan simpan. @return list<string> masalah yang ditemukan (kosong = bersih)
     */
    public static function build(array $spec, string $path, string $colors = ''): array
    {
        $self = new self();
        $book = $self->assemble($spec, $colors);
        $self->verify($book);
        $writer = new Xlsx($book);
        $writer->setIncludeCharts($self->charts > 0);
        try {
            $writer->setPreCalculateFormulas(true);   // nilai tersimpan → pratinjau/HP tanpa mesin hitung tetap tampil
            $writer->save($path);
        } catch (\Throwable) {
            $writer->setPreCalculateFormulas(false);
            $writer->save($path);
        }
        $book->disconnectWorksheets();

        return $self->problems;
    }

    /** Hanya rakit & periksa (untuk uji). @return array{0:Spreadsheet,1:list<string>} */
    public static function check(array $spec): array
    {
        $self = new self();
        $book = $self->assemble($spec, '');
        $self->verify($book);

        return [$book, $self->problems];
    }

    private function assemble(array $spec, string $colors): Spreadsheet
    {
        Util::raiseMemory();
        $title = Util::title((string) ($spec['title'] ?? ''), 120) ?: 'Workbook';
        [, [$p, $dark, $soft, $ink, $muted, $series]] = Presentation::palette($colors !== '' ? $colors : (string) ($spec['theme'] ?? ''), $title, 'biru');
        $this->t = ['p' => $p, 'dark' => $dark, 'soft' => $soft, 'ink' => $ink, 'muted' => $muted, 'series' => $series];

        $book = new Spreadsheet();
        $book->getProperties()->setTitle($title)->setCreator(Util::appName());
        $book->getDefaultStyle()->getFont()->setName(self::FONT)->setSize(11);
        $book->removeSheetByIndex(0);
        $sheets = array_slice(array_values(array_filter((array) ($spec['sheets'] ?? []), 'is_array')), 0, 20);
        if (! $sheets) {
            $this->problems[] = 'Spesifikasi tidak berisi "sheets".';
            $sheets = [['name' => $title, 'cells' => [['ref' => 'A1', 'v' => '(kosong)']]]];
        }
        // Buat semua sheet dulu agar rumus antar-sheet bisa dirujuk.
        $used = [];
        foreach ($sheets as $i => $s) {
            $name = self::sheetName((string) ($s['name'] ?? 'Sheet ' . ($i + 1)), $used);
            $sheets[$i]['name'] = $name;
            $book->addSheet(new Worksheet($book, $name));
        }
        // Posisi tabel dulu (untuk {first:id}/{last:id} lintas sheet), baru isi.
        foreach ($sheets as $s) {
            $this->planTables($s);
        }
        foreach ($sheets as $s) {
            $this->fillSheet($book->getSheetByName($s['name']), $s);
        }
        $book->setActiveSheetIndex(0);

        return $book;
    }

    private static function sheetName(string $name, array &$used): string
    {
        $name = trim((string) preg_replace('/[\\\\\/?*\[\]:]/', ' ', $name)) ?: 'Sheet';
        $name = mb_substr($name, 0, 31);
        $base = $name;
        for ($n = 2; in_array(mb_strtolower($name), $used, true); $n++) {
            $name = mb_substr($base, 0, 28) . ' ' . $n;
        }
        $used[] = mb_strtolower($name);

        return $name;
    }

    /** Tentukan sel awal setiap tabel; tanpa "at" → di bawah isi sebelumnya. */
    private function planTables(array $s): void
    {
        $next = isset($s['title']) && trim((string) $s['title']) !== '' ? (trim((string) ($s['subtitle'] ?? '')) !== '' ? 4 : 3) : 1;
        foreach ((array) ($s['cells'] ?? []) as $c) {
            // Hanya sel bebas di kolom A (label/catatan) yang mendorong tabel ke bawah; KPI di samping tabel tidak.
            if (is_array($c) && preg_match('/^A(\d{1,6})$/', strtoupper((string) ($c['ref'] ?? '')), $m)) {
                $next = max($next, (int) $m[1] + 2);
            }
        }
        foreach (array_values(array_filter((array) ($s['tables'] ?? []), 'is_array')) as $i => $t) {
            [$col, $row] = self::anchor((string) ($t['at'] ?? ''), 'A', $next);
            $hasTitle = trim((string) ($t['title'] ?? '')) !== '';
            $head = $row + ($hasTitle ? 1 : 0);
            $count = count(array_filter((array) ($t['rows'] ?? []), 'is_array'));
            $first = $head + 1;
            $last = max($first, $head + $count);
            $letters = [];
            $c0 = Coordinate::columnIndexFromString($col);
            foreach (array_values((array) ($t['header'] ?? [])) as $k => $h) {
                $letters[mb_strtolower(trim((string) $h))] = Coordinate::stringFromColumnIndex($c0 + $k);
            }
            $id = mb_strtolower(trim((string) ($t['id'] ?? ''))) ?: mb_strtolower($s['name']) . '#' . $i;
            $this->tables[$id] = ['sheet' => $s['name'], 'col' => $col, 'row' => $row, 'head' => $head, 'first' => $first, 'last' => $last, 'cols' => $letters,
                'width' => max(1, count((array) ($t['header'] ?? [])))];
            $next = $last + (empty($t['total']) ? 0 : 1) + 3;
        }
    }

    private static function anchor(string $at, string $col, int $row): array
    {
        if (preg_match('/^\s*([A-Za-z]{1,3})(\d{1,6})\s*$/', $at, $m)) {
            return [strtoupper($m[1]), max(1, (int) $m[2])];
        }

        return [$col, $row];
    }

    private function fillSheet(Worksheet $ws, array $s): void
    {
        $ws->getSheetView()->setZoomScale(100);
        $ws->setShowGridlines(! empty($s['gridlines']));
        $maxCol = 1;
        // Judul sheet
        if (trim((string) ($s['title'] ?? '')) !== '') {
            $ws->setCellValue('A1', mb_substr(trim((string) $s['title']), 0, 200));
            $ws->getStyle('A1')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB($this->t['dark']);
            $ws->getRowDimension(1)->setRowHeight(26);
            if (trim((string) ($s['subtitle'] ?? '')) !== '') {
                $ws->setCellValue('A2', mb_substr(trim((string) $s['subtitle']), 0, 300));
                $ws->getStyle('A2')->getFont()->setItalic(true)->setSize(10)->getColor()->setRGB($this->t['muted']);
            }
        }
        // Tabel
        foreach (array_values(array_filter((array) ($s['tables'] ?? []), 'is_array')) as $i => $t) {
            $id = mb_strtolower(trim((string) ($t['id'] ?? ''))) ?: mb_strtolower($s['name']) . '#' . $i;
            $maxCol = max($maxCol, $this->table($ws, $t, $this->tables[$id]));
        }
        // Sel bebas
        foreach (array_slice((array) ($s['cells'] ?? []), 0, 3000) as $c) {
            if (is_array($c)) {
                $maxCol = max($maxCol, $this->cell($ws, $c));
            }
        }
        foreach (array_slice((array) ($s['merges'] ?? []), 0, 200) as $range) {
            if (is_string($range) && preg_match('/^[A-Z]{1,3}\d{1,6}:[A-Z]{1,3}\d{1,6}$/', strtoupper(trim($range)))) {
                try {
                    $ws->mergeCells(strtoupper(trim($range)));
                } catch (\Throwable $e) {
                    $this->problems[] = 'Sheet "' . $ws->getTitle() . '": sel gabungan ' . $range . ' bertumpuk dengan gabungan lain.';
                }
            }
        }
        foreach (array_slice((array) ($s['conditional'] ?? []), 0, 50) as $cf) {
            if (is_array($cf)) {
                $this->conditional($ws, $cf);
            }
        }
        foreach (array_slice((array) ($s['validation'] ?? []), 0, 50) as $dv) {
            if (is_array($dv)) {
                $this->validation($ws, $dv);
            }
        }
        // Lebar kolom: dari spesifikasi, sisanya otomatis dari isi.
        $widths = [];
        foreach ((array) ($s['columns'] ?? []) as $k => $w) {
            $letter = is_int($k) ? Coordinate::stringFromColumnIndex($k + 1) : strtoupper((string) $k);
            if (preg_match('/^[A-Z]{1,3}$/', $letter) && is_numeric($w)) {
                $widths[$letter] = max(3, min(80, (float) $w));
            }
        }
        $highest = Coordinate::columnIndexFromString($ws->getHighestDataColumn());
        $lastRow = min(400, $ws->getHighestDataRow());
        for ($c = 1; $c <= $highest; $c++) {
            $letter = Coordinate::stringFromColumnIndex($c);
            if (isset($widths[$letter])) {
                $ws->getColumnDimension($letter)->setWidth($widths[$letter]);
                continue;
            }
            $len = 6;
            for ($r = 1; $r <= $lastRow; $r++) {
                $cell = $ws->getCell($letter . $r);
                if ($ws->getCell($letter . $r)->isMergeRangeValueCell() || $r <= 2 && $c === 1 && trim((string) ($s['title'] ?? '')) !== '') {
                    continue;   // judul panjang/sel gabungan tidak melebarkan kolom
                }
                $v = $cell->getValue();
                $len = max($len, is_string($v) && ! str_starts_with($v, '=') ? min(50, mb_strlen($v)) : (is_numeric($v) ? strlen(number_format((float) $v)) + 4 : 10));
            }
            $ws->getColumnDimension($letter)->setWidth(min(55, $len * 1.12 + 2));
        }
        foreach (array_slice((array) ($s['charts'] ?? []), 0, 8) as $ch) {
            if (is_array($ch)) {
                $this->chart($ws, $ch);
            }
        }
        // Beku & cetak
        $freeze = strtoupper(trim((string) ($s['freeze'] ?? '')));
        if (preg_match('/^[A-Z]{1,3}\d{1,6}$/', $freeze)) {
            $ws->freezePane($freeze);
        } else {
            $own = array_values(array_filter($this->tables, static fn ($t) => $t['sheet'] === $ws->getTitle()));
            if (count($own) === 1 && $own[0]['col'] === 'A' && $own[0]['head'] <= 6) {
                $ws->freezePane('A' . ($own[0]['head'] + 1));
            }
        }
        $setup = $ws->getPageSetup();
        $setup->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0)
            ->setOrientation(! empty($s['landscape']) || $highest > 6 ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT);
        $ws->getPageMargins()->setLeft(0.4)->setRight(0.4)->setTop(0.5)->setBottom(0.5);
        $ws->getHeaderFooter()->setOddFooter('&L&8' . str_replace('&', '&&', $ws->getTitle()) . '&R&8Halaman &P dari &N');
    }

    /** @return int kolom terakhir yang terisi */
    private function table(Worksheet $ws, array $t, array $pos): int
    {
        $header = array_map(static fn ($h) => mb_substr(trim((string) $h), 0, 120), array_values((array) ($t['header'] ?? [])));
        $rows = array_values(array_filter((array) ($t['rows'] ?? []), 'is_array'));
        $width = max(count($header), $rows ? max(array_map('count', $rows)) : 0, 1);
        $c0 = Coordinate::columnIndexFromString($pos['col']);
        $L = static fn (int $k): string => Coordinate::stringFromColumnIndex($c0 + $k);
        $lastL = $L($width - 1);
        $formats = $this->formatsFor($t, $header, $width, $L);

        if (trim((string) ($t['title'] ?? '')) !== '') {
            $ws->setCellValue($pos['col'] . $pos['row'], mb_substr(trim((string) $t['title']), 0, 200));
            $ws->getStyle($pos['col'] . $pos['row'])->getFont()->setBold(true)->setSize(12)->getColor()->setRGB($this->t['p']);
        }
        foreach ($header as $k => $h) {
            $ws->setCellValueExplicit($L($k) . $pos['head'], $h, DataType::TYPE_STRING);
        }
        $hs = $ws->getStyle($pos['col'] . $pos['head'] . ':' . $lastL . $pos['head']);
        $hs->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($this->t['dark']);
        $hs->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $hs->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $ws->getRowDimension($pos['head'])->setRowHeight(max(20, 15 * min(3, (int) ceil(max(array_map('mb_strlen', $header ?: [''])) / 18))));

        foreach ($rows as $i => $row) {
            $r = $pos['first'] + $i;
            foreach (array_slice(array_values($row), 0, $width) as $k => $v) {
                $this->put($ws, $L($k) . $r, $v, $formats[$k] ?? '', $r, $pos);
            }
            if (($i % 2) === 1 && ($t['style'] ?? 'band') !== 'plain') {
                $ws->getStyle($pos['col'] . $r . ':' . $lastL . $r)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::mix($this->t['soft'], 'FFFFFF', 0.4));
            }
        }
        $end = $pos['last'];
        // Baris total
        if (! empty($t['total'])) {
            $tr = $pos['last'] + 1;
            $end = $tr;
            $tot = is_array($t['total']) ? $t['total'] : [];
            $ws->setCellValue($pos['col'] . $tr, mb_substr((string) ($tot['label'] ?? 'Total'), 0, 60));
            $ops = [];
            foreach ((array) ($tot['cols'] ?? []) as $key => $op) {
                $letter = $this->colRef((string) $key, $pos, $L, $header);
                if ($letter !== null) {
                    $ops[$letter] = in_array(strtolower((string) $op), ['average', 'avg', 'rata-rata', 'min', 'max', 'count'], true) ? strtolower((string) $op) : 'sum';
                }
            }
            if (! $ops) {   // otomatis: jumlahkan kolom angka (bukan persen/tahun/tanggal)
                for ($k = 1; $k < $width; $k++) {
                    $f = $formats[$k] ?? '';
                    $nums = count(array_filter($rows, static fn ($row) => isset(array_values($row)[$k]) && (is_int(array_values($row)[$k]) || is_float(array_values($row)[$k]) || is_string(array_values($row)[$k]) && str_starts_with(array_values($row)[$k], '='))));
                    if ($nums > 0 && ! in_array($f, ['pct', 'pct1', 'year', 'date', 'datetime', 'text'], true)) {
                        $ops[$L($k)] = 'sum';
                    }
                }
            }
            foreach ($ops as $letter => $op) {
                $fn = ['sum' => 'SUM', 'average' => 'AVERAGE', 'avg' => 'AVERAGE', 'rata-rata' => 'AVERAGE', 'min' => 'MIN', 'max' => 'MAX', 'count' => 'COUNT'][$op];
                $ws->setCellValue($letter . $tr, '=' . $fn . '(' . $letter . $pos['first'] . ':' . $letter . $pos['last'] . ')');
                $k = Coordinate::columnIndexFromString($letter) - $c0;
                if (($formats[$k] ?? '') !== '') {
                    $ws->getStyle($letter . $tr)->getNumberFormat()->setFormatCode(self::FORMATS[$formats[$k]] ?? $formats[$k]);
                }
            }
            $ts = $ws->getStyle($pos['col'] . $tr . ':' . $lastL . $tr);
            $ts->getFont()->setBold(true);
            $ts->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($this->t['soft']);
            $ts->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB($this->t['p']);
        }
        $all = $ws->getStyle($pos['col'] . $pos['head'] . ':' . $lastL . $end);
        $all->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('D9DEE8');
        $all->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        if (($t['filter'] ?? count($rows) >= 8) && $rows) {
            $ws->setAutoFilter($pos['col'] . $pos['head'] . ':' . $lastL . $pos['last']);
        }

        return $c0 + $width - 1;
    }

    /** Format per kolom: daftar, peta {huruf|nama header: fmt}, atau tebakan dari judul kolom. */
    private function formatsFor(array $t, array $header, int $width, callable $L): array
    {
        $out = array_fill(0, $width, '');
        $given = $t['formats'] ?? [];
        if (is_array($given) && array_is_list($given)) {
            foreach (array_slice($given, 0, $width) as $k => $f) {
                $out[$k] = self::fmtKey((string) $f);
            }
        } elseif (is_array($given)) {
            foreach ($given as $key => $f) {
                for ($k = 0; $k < $width; $k++) {
                    if (strtoupper((string) $key) === $L($k) || mb_strtolower(trim((string) $key)) === mb_strtolower($header[$k] ?? "\0")) {
                        $out[$k] = self::fmtKey((string) $f);
                    }
                }
            }
        }
        foreach ($header as $k => $h) {
            if ($out[$k] === '') {
                $out[$k] = match (true) {
                    (bool) preg_match('/\b(rp|rupiah|idr|harga|biaya|total|nilai|anggaran|pendapatan|omzet|gaji|laba|budget)\b/iu', $h) => 'idr',
                    (bool) preg_match('/%|persen|rasio|margin|pertumbuhan|growth/iu', $h) => 'pct1',
                    (bool) preg_match('/\b(tanggal|tgl|date|jatuh tempo)\b/iu', $h) => 'date',
                    default => '',
                };
            }
        }

        return $out;
    }

    private static function fmtKey(string $f): string
    {
        $f = trim($f);
        $alias = ['rupiah' => 'idr', 'rp' => 'idr', 'currency' => 'idr', 'number' => 'int', 'angka' => 'int', 'integer' => 'int', 'decimal' => 'dec', 'desimal' => 'dec',
            'percent' => 'pct1', 'persen' => 'pct1', '%' => 'pct1', 'tanggal' => 'date', 'teks' => 'text', 'string' => 'text', 'tahun' => 'year'];
        $k = $alias[strtolower($f)] ?? strtolower($f);
        if (isset(self::FORMATS[$k])) {
            return $k;
        }
        // format Excel mentah yang wajar (tanpa karakter aneh)
        return mb_strlen($f) <= 40 && preg_match('/^[#0.,;%\-"$€Rp \\\\\[\]A-Za-z()_*@]+$/u', $f) && preg_match('/[0#@]|yy|mm|dd/', $f) ? $f : '';
    }

    /** Tulis satu nilai (angka, teks, rumus, tanggal, atau objek bergaya). */
    private function put(Worksheet $ws, string $ref, mixed $v, string $fmt, int $r, array $pos): void
    {
        $style = [];
        if (is_array($v)) {
            $style = $v;
            $fmt = isset($v['fmt']) ? self::fmtKey((string) $v['fmt']) : $fmt;
            $v = $v['f'] ?? ($v['v'] ?? null);
        }
        if (is_string($v) && str_starts_with(ltrim($v), '=')) {
            $f = $this->formula(trim($v), $r, $pos);
            $safe = $f !== null ? Workbook::safeFormula($f) : null;
            if ($safe === null) {
                $this->problems[] = 'Sheet "' . $ws->getTitle() . '" sel ' . $ref . ': rumus ' . mb_substr($v, 0, 80) . ' ditolak (hanya fungsi umum Excel, tanpa tautan file lain).';
                $ws->setCellValueExplicit($ref, mb_substr($v, 0, 200), DataType::TYPE_STRING);
            } else {
                $ws->setCellValue($ref, $safe);
            }
        } elseif (is_string($v) && in_array($fmt, ['date', 'datetime'], true) && ($d = Workbook::date($v)) !== null) {
            $ws->setCellValue($ref, $d);
        } elseif (is_string($v)) {
            $ws->setCellValueExplicit($ref, mb_substr($v, 0, 32000), DataType::TYPE_STRING);
        } elseif (is_bool($v)) {
            $ws->setCellValueExplicit($ref, $v, DataType::TYPE_BOOL);
        } elseif (is_int($v) || is_float($v)) {
            $ws->setCellValue($ref, $v);
        }
        if ($fmt !== '') {
            $ws->getStyle($ref)->getNumberFormat()->setFormatCode(self::FORMATS[$fmt] ?? $fmt);
        }
        if ($style) {
            $this->style($ws, $ref, $style);
        }
    }

    /** Ganti {r}, {first}, {last}, {first:id}, {last:id}, {col:id:Nama kolom}. null = placeholder tidak dikenal. */
    private function formula(string $f, int $r, array $pos): ?string
    {
        $bad = false;
        $f = preg_replace_callback('/\{(r|row|first|last)(?::([^}:]+))?(?::([^}]+))?\}/iu', function ($m) use ($r, $pos, &$bad) {
            $key = strtolower($m[1]);
            if ($key === 'r' || $key === 'row') {
                return (string) $r;
            }
            $tab = isset($m[2]) && $m[2] !== '' ? ($this->tables[mb_strtolower(trim($m[2]))] ?? null) : $pos;
            if ($tab === null) {
                $bad = true;

                return '';
            }

            return (string) $tab[$key];
        }, $f);

        return $bad ? null : $f;
    }

    private function colRef(string $key, array $pos, callable $L, array $header): ?string
    {
        if (preg_match('/^[A-Z]{1,3}$/', strtoupper($key))) {
            return strtoupper($key);
        }
        foreach ($header as $k => $h) {
            if (mb_strtolower(trim($h)) === mb_strtolower(trim($key))) {
                return $L($k);
            }
        }

        return null;
    }

    /** @return int indeks kolom */
    private function cell(Worksheet $ws, array $c): int
    {
        $ref = strtoupper(trim((string) ($c['ref'] ?? '')));
        if (! preg_match('/^([A-Z]{1,3})(\d{1,6})$/', $ref, $m)) {
            $this->problems[] = 'Sheet "' . $ws->getTitle() . '": alamat sel "' . mb_substr((string) ($c['ref'] ?? ''), 0, 20) . '" tidak valid.';

            return 1;
        }
        $fmt = isset($c['fmt']) ? self::fmtKey((string) $c['fmt']) : '';
        $this->put($ws, $ref, $c['f'] ?? ($c['v'] ?? null), $fmt, (int) $m[2], ['first' => (int) $m[2], 'last' => (int) $m[2]]);
        $this->style($ws, $ref, $c);

        return Coordinate::columnIndexFromString($m[1]);
    }

    private function style(Worksheet $ws, string $ref, array $c): void
    {
        $st = $ws->getStyle($ref);
        $preset = (string) ($c['style'] ?? '');
        $hex = static fn ($v) => is_string($v) && preg_match('/^#?([0-9a-f]{6})$/i', trim($v), $m) ? strtoupper($m[1]) : null;
        switch ($preset) {
            case 'title':
                $st->getFont()->setBold(true)->setSize(16)->getColor()->setRGB($this->t['dark']);
                break;
            case 'subtitle':
            case 'note':
                $st->getFont()->setItalic(true)->setSize(10)->getColor()->setRGB($this->t['muted']);
                break;
            case 'header':
                $st->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($this->t['dark']);
                $st->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
                break;
            case 'total':
                $st->getFont()->setBold(true);
                $st->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($this->t['soft']);
                break;
            case 'input':   // konvensi model keuangan: angka masukan biru, rumus hitam
                $st->getFont()->getColor()->setRGB('1D4ED8');
                $st->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFF9DB');
                break;
            case 'label':
                $st->getFont()->setBold(true)->getColor()->setRGB($this->t['ink']);
                break;
            case 'kpi':
                $st->getFont()->setBold(true)->setSize(18)->getColor()->setRGB($this->t['p']);
                break;
        }
        if (! empty($c['bold'])) {
            $st->getFont()->setBold(true);
        }
        if (! empty($c['italic'])) {
            $st->getFont()->setItalic(true);
        }
        if (isset($c['size']) && is_numeric($c['size'])) {
            $st->getFont()->setSize(max(7, min(36, (float) $c['size'])));
        }
        if ($h = $hex($c['color'] ?? null)) {
            $st->getFont()->getColor()->setRGB($h);
        }
        if ($h = $hex($c['fill'] ?? null)) {
            $st->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($h);
        }
        if (isset($c['align']) && in_array($c['align'], ['left', 'center', 'right'], true)) {
            $st->getAlignment()->setHorizontal($c['align']);
        }
        if (! empty($c['wrap'])) {
            $st->getAlignment()->setWrapText(true);
        }
        if (! empty($c['border'])) {
            $st->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFC5D2');
        }
    }

    private function conditional(Worksheet $ws, array $cf): void
    {
        $range = strtoupper(trim((string) ($cf['range'] ?? '')));
        if (! preg_match('/^[A-Z]{1,3}\d{1,6}(:[A-Z]{1,3}\d{1,6})?$/', $range)) {
            $this->problems[] = 'Sheet "' . $ws->getTitle() . '": rentang format bersyarat "' . mb_substr($range, 0, 20) . '" tidak valid.';

            return;
        }
        $when = strtolower((string) ($cf['when'] ?? '>'));
        $c = new Conditional();
        $ops = ['>' => Conditional::OPERATOR_GREATERTHAN, '<' => Conditional::OPERATOR_LESSTHAN, '>=' => Conditional::OPERATOR_GREATERTHANOREQUAL,
            '<=' => Conditional::OPERATOR_LESSTHANOREQUAL, '=' => Conditional::OPERATOR_EQUAL, '!=' => Conditional::OPERATOR_NOTEQUAL, 'between' => Conditional::OPERATOR_BETWEEN];
        $lit = static fn ($v) => is_numeric($v) ? (string) $v : '"' . str_replace('"', '""', (string) $v) . '"';
        if (isset($ops[$when])) {
            $c->setConditionType(Conditional::CONDITION_CELLIS)->setOperatorType($ops[$when]);
            $c->addCondition($lit($cf['value'] ?? 0));
            if ($when === 'between') {
                $c->addCondition($lit($cf['value2'] ?? 0));
            }
        } elseif ($when === 'text' || $when === 'contains') {
            $text = (string) ($cf['value'] ?? '');
            $first = explode(':', $range)[0];
            $c->setConditionType(Conditional::CONDITION_CONTAINSTEXT)->setOperatorType(Conditional::OPERATOR_CONTAINSTEXT)->setText($text);
            $c->addCondition('NOT(ISERROR(SEARCH(' . $lit($text) . ',' . $first . ')))');
        } elseif ($when === 'formula') {
            $f = Workbook::safeFormula('=' . ltrim((string) ($cf['formula'] ?? ''), '='));
            if ($f === null) {
                $this->problems[] = 'Sheet "' . $ws->getTitle() . '": rumus format bersyarat ' . $range . ' ditolak.';

                return;
            }
            $c->setConditionType(Conditional::CONDITION_EXPRESSION)->addCondition(substr($f, 1));
        } else {
            $this->problems[] = 'Sheet "' . $ws->getTitle() . '": jenis format bersyarat "' . $when . '" tidak dikenal (pakai >, <, >=, <=, =, !=, between, text, formula).';

            return;
        }
        $hex = static fn ($v, $d) => is_string($v) && preg_match('/^#?([0-9a-f]{6})$/i', trim($v), $m) ? strtoupper($m[1]) : $d;
        $c->getStyle()->getFill()->setFillType(Fill::FILL_SOLID)->getEndColor()->setRGB($hex($cf['fill'] ?? null, 'FDE2E1'));
        $c->getStyle()->getFont()->getColor()->setRGB($hex($cf['color'] ?? null, '9B1C1C'));
        if (! empty($cf['bold'])) {
            $c->getStyle()->getFont()->setBold(true);
        }
        $list = $ws->getStyle($range)->getConditionalStyles();
        $list[] = $c;
        $ws->getStyle($range)->setConditionalStyles($list);
    }

    private function validation(Worksheet $ws, array $dv): void
    {
        $range = strtoupper(trim((string) ($dv['range'] ?? '')));
        if (! preg_match('/^[A-Z]{1,3}\d{1,6}(:[A-Z]{1,3}\d{1,6})?$/', $range)) {
            $this->problems[] = 'Sheet "' . $ws->getTitle() . '": rentang validasi "' . mb_substr($range, 0, 20) . '" tidak valid.';

            return;
        }
        $v = new DataValidation();
        $v->setAllowBlank(true)->setShowErrorMessage(true)->setShowDropDown(true)->setErrorTitle('Nilai tidak valid');
        if (! empty($dv['list']) && is_array($dv['list'])) {
            $items = array_slice(array_map(static fn ($x) => str_replace([',', '"'], ['', ''], (string) $x), $dv['list']), 0, 40);
            $v->setType(DataValidation::TYPE_LIST)->setFormula1('"' . mb_substr(implode(',', $items), 0, 250) . '"')->setError('Pilih dari daftar.');
        } else {
            $v->setType(($dv['type'] ?? '') === 'whole' ? DataValidation::TYPE_WHOLE : DataValidation::TYPE_DECIMAL)->setOperator(DataValidation::OPERATOR_BETWEEN)
                ->setFormula1((string) (is_numeric($dv['min'] ?? null) ? $dv['min'] : -1e12))->setFormula2((string) (is_numeric($dv['max'] ?? null) ? $dv['max'] : 1e12))
                ->setError('Masukkan angka dalam rentang yang diizinkan.');
        }
        $ws->setDataValidation($range, $v);
    }

    private function chart(Worksheet $ws, array $ch): void
    {
        [$type, $dir, $grouping] = self::CHARTS[strtolower((string) ($ch['type'] ?? 'column'))] ?? self::CHARTS['column'];
        $q = "'" . str_replace("'", "''", $ws->getTitle()) . "'!";
        $cat = '';
        $series = [];
        if (! empty($ch['table'])) {
            $tab = $this->tables[mb_strtolower(trim((string) $ch['table']))] ?? null;
            if ($tab === null) {
                $this->problems[] = 'Grafik "' . ($ch['title'] ?? '') . '": tabel "' . $ch['table'] . '" tidak ada (isi "id" pada tabel).';

                return;
            }
            $q = "'" . str_replace("'", "''", $tab['sheet']) . "'!";
            $c = $this->colOf($tab, (string) ($ch['category'] ?? $tab['col']));
            $cat = '$' . $c . '$' . $tab['first'] . ':$' . $c . '$' . $tab['last'];
            foreach ((array) ($ch['values'] ?? []) as $col) {
                $l = $this->colOf($tab, (string) $col);
                if ($l !== null) {
                    $series[] = ['name' => '$' . $l . '$' . $tab['head'], 'values' => '$' . $l . '$' . $tab['first'] . ':$' . $l . '$' . $tab['last']];
                }
            }
        } else {
            $abs = static fn (string $r) => preg_replace('/([A-Z]{1,3})(\d+)/', '\$$1\$$2', strtoupper(trim($r)));
            $cat = preg_match('/^[A-Z]{1,3}\d+:[A-Z]{1,3}\d+$/i', trim((string) ($ch['categories'] ?? ''))) ? $abs((string) $ch['categories']) : '';
            foreach ((array) ($ch['series'] ?? []) as $s) {
                if (is_array($s) && preg_match('/^[A-Z]{1,3}\d+:[A-Z]{1,3}\d+$/i', trim((string) ($s['values'] ?? '')))) {
                    $series[] = ['label' => mb_substr((string) ($s['name'] ?? ''), 0, 60), 'values' => $abs((string) $s['values'])];
                }
            }
        }
        if (! $series || $cat === '') {
            $this->problems[] = 'Grafik "' . ($ch['title'] ?? '') . '" di sheet "' . $ws->getTitle() . '" tidak punya kategori/seri yang valid.';

            return;
        }
        $points = static function (string $range): int {
            preg_match_all('/\d+/', $range, $m);

            return count($m[0]) === 2 ? abs((int) $m[0][1] - (int) $m[0][0]) + 1 : 1;
        };
        $n = $points($cat);
        $labels = [];
        $values = [];
        foreach ($series as $i => $s) {
            $labels[] = isset($s['name']) ? new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, $q . $s['name'], null, 1)
                : new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, null, null, 1, [$s['label'] !== '' ? $s['label'] : 'Seri ' . ($i + 1)]);
            $dsv = new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_NUMBER, $q . $s['values'], null, $n);
            $dsv->setFillColor($this->t['series'][$i % count($this->t['series'])]);
            $values[] = $dsv;
        }
        if (in_array($type, [DataSeries::TYPE_PIECHART, DataSeries::TYPE_DONUTCHART], true)) {
            $labels = array_slice($labels, 0, 1);
            $values = array_slice($values, 0, 1);
            $values[0]->setFillColor(array_slice(array_merge($this->t['series'], $this->t['series']), 0, max(1, $n)));
        }
        $ds = new DataSeries($type, $grouping, range(0, count($values) - 1), $labels,
            [new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, $q . $cat, null, $n)], $values);
        if ($dir) {
            $ds->setPlotDirection($dir);
        }
        $chart = new Chart('grafik' . (++$this->charts), new Title(mb_substr((string) ($ch['title'] ?? ''), 0, 120)), new Legend(Legend::POSITION_BOTTOM, null, false), new PlotArea(null, [$ds]));
        [$col, $row] = self::anchor((string) ($ch['at'] ?? ''), Coordinate::stringFromColumnIndex(Coordinate::columnIndexFromString($ws->getHighestDataColumn()) + 2), 1);
        $w = max(4, min(20, (int) ($ch['width'] ?? 8)));
        $h = max(8, min(40, (int) ($ch['height'] ?? 16)));
        $chart->setTopLeftPosition($col . $row);
        $chart->setBottomRightPosition(Coordinate::stringFromColumnIndex(Coordinate::columnIndexFromString($col) + $w) . ($row + $h));
        $ws->addChart($chart);
    }

    private function colOf(array $tab, string $key): ?string
    {
        if (preg_match('/^[A-Z]{1,3}$/', strtoupper(trim($key)))) {
            return strtoupper(trim($key));
        }

        return $tab['cols'][mb_strtolower(trim($key))] ?? null;
    }

    /** Hitung setiap rumus; catat error agar AI bisa memperbaikinya. */
    private function verify(Spreadsheet $book): void
    {
        $calc = Calculation::getInstance($book);
        $calc->disableCalculationCache();
        $checked = 0;
        foreach ($book->getWorksheetIterator() as $ws) {
            foreach ($ws->getCoordinates() as $coord) {
                $cell = $ws->getCell($coord);
                if (! $cell->isFormula()) {
                    continue;
                }
                if (++$checked > 4000 || count($this->problems) >= 25) {
                    return;
                }
                $where = 'Sheet "' . $ws->getTitle() . '" sel ' . $coord . ' (' . mb_substr((string) $cell->getValue(), 0, 80) . ')';
                try {
                    $v = $cell->getCalculatedValue();
                    if (is_string($v) && in_array($v, self::ERRORS, true)) {
                        $this->problems[] = $where . ' menghasilkan ' . $v . '.';
                    }
                } catch (\Throwable $e) {
                    $msg = preg_replace('/^.*?->\s*/', '', $e->getMessage());
                    if (! preg_match('/not implemented|isn\'t implemented|belum didukung/i', (string) $msg)) {
                        $this->problems[] = $where . ': ' . mb_substr((string) $msg, 0, 140) . '.';
                    }
                }
            }
        }
    }

    private static function mix(string $a, string $b, float $t): string
    {
        $out = '';
        for ($i = 0; $i < 3; $i++) {
            $out .= sprintf('%02X', (int) round(hexdec(substr($a, $i * 2, 2)) * (1 - $t) + hexdec(substr($b, $i * 2, 2)) * $t));
        }

        return $out;
    }
}
