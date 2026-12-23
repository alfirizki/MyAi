<?php

namespace App\Libraries;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Menambahkan sheet rekap (resume/pivot) ke file Excel milik pengguna.
 *
 * Alur: profile() membaca struktur (header, kolom, nilai yang sering muncul) → AI menyusun spesifikasi JSON
 * (baris = kolom apa, dipecah menurut kolom apa, filter, hitung/jumlah) → apply() menulis sheet baru berisi rumus
 * COUNTIFS/SUMIFS yang merujuk data asli, jadi angka ikut berubah bila data diubah. Sheet lain tidak disentuh.
 */
final class SheetEditor
{
    /** Kata yang menandakan permintaan mengolah file Excel yang dilampirkan. */
    public static function wants(string $text): bool
    {
        return (bool) preg_match('/(?<!\p{L})(resume|rekap(?:an|itulasi)?|pivot|ringkasan|summary|ringkas(?:kan)?|rangkum(?:an)?|total(?:kan)? per|jumlah(?:kan)? per|hitung(?:kan)? per|per ?distrik|per ?wilayah|per ?cabang|per ?area|per ?kota|(?:tambah|tambahkan|buat|buatkan|bikin|bikinkan|sisipkan)\s+(?:\S+\s+){0,3}(?:sheet|tab|lembar))(?!\p{L})/iu', $text);
    }

    public static function isWorkbook(array $attachment): bool
    {
        return in_array(strtolower(pathinfo((string) ($attachment['original_name'] ?? ''), PATHINFO_EXTENSION)), ['xlsx', 'xls'], true);
    }

    public static function load(string $path, string $name): Spreadsheet
    {
        Util::raiseMemory();
        $reader = IOFactory::createReader(strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'xls' ? 'Xls' : 'Xlsx');

        return $reader->load($path);
    }

    /**
     * Ringkasan struktur untuk AI: tiap sheet → baris awal mentah, perkiraan baris header, profil kolom.
     *
     * @return array{text:string, sheets:array<string,array>}
     */
    public static function profile(Spreadsheet $book): array
    {
        $lines = [];
        $sheets = [];
        foreach ($book->getWorksheetIterator() as $ws) {
            $maxRow = min(5000, $ws->getHighestDataRow());
            $maxCol = min(80, Coordinate::columnIndexFromString($ws->getHighestDataColumn()));
            if ($maxRow < 1 || $maxCol < 1) {
                continue;
            }
            $header = self::guessHeader($ws, $maxRow, $maxCol);
            $names = self::headerNames($ws, $header, $maxCol);
            $start = $header + 1;
            $lines[] = '### Sheet "' . $ws->getTitle() . '" — ' . $maxRow . ' baris, kolom A–' . Coordinate::stringFromColumnIndex($maxCol)
                . ', perkiraan header baris ' . $header . ', data mulai baris ' . $start;
            $lines[] = 'Baris awal (mentah):';
            for ($r = 1; $r <= min($maxRow, $header + 3, 14); $r++) {
                $cells = [];
                for ($c = 1; $c <= $maxCol; $c++) {
                    $v = self::value($ws, $c, $r);
                    if ($v !== '') {
                        $cells[] = Coordinate::stringFromColumnIndex($c) . '=' . mb_substr($v, 0, 40);
                    }
                }
                if ($cells) {
                    $lines[] = '  ' . $r . ': ' . implode(' | ', $cells);
                }
            }
            $lines[] = 'Kolom (dari baris ' . $start . '):';
            $cols = [];
            for ($c = 1; $c <= $maxCol; $c++) {
                $letter = Coordinate::stringFromColumnIndex($c);
                $counts = [];
                $nums = 0;
                $filled = 0;
                for ($r = $start; $r <= $maxRow; $r++) {
                    $v = self::value($ws, $c, $r);
                    if ($v === '') {
                        continue;
                    }
                    $filled++;
                    $nums += is_numeric($v) ? 1 : 0;
                    $counts[$v] = ($counts[$v] ?? 0) + 1;
                }
                if ($filled === 0) {
                    continue;
                }
                arsort($counts);
                $cols[$letter] = ['name' => $names[$c] ?? '', 'filled' => $filled, 'distinct' => count($counts)];
                $desc = '  ' . $letter . ' "' . ($names[$c] ?? '') . '": ' . $filled . ' terisi, ' . count($counts) . ' nilai berbeda';
                if ($nums > $filled * 0.8 && count($counts) > 12) {
                    $vals = array_map('floatval', array_keys($counts));
                    $desc .= ', angka (min ' . min($vals) . ', maks ' . max($vals) . ')';
                } else {
                    $top = array_slice($counts, 0, 15, true);
                    $desc .= ': ' . implode('; ', array_map(static fn ($k, $n) => '"' . mb_substr((string) $k, 0, 30) . '"×' . $n, array_keys($top), $top)) . (count($counts) > 15 ? '; …' : '');
                }
                $lines[] = $desc;
            }
            $sheets[$ws->getTitle()] = ['header' => $header, 'start' => $start, 'max_row' => $maxRow, 'cols' => $cols];
            $lines[] = '';
        }

        return ['text' => implode("\n", $lines), 'sheets' => $sheets];
    }

    /** Instruksi untuk AI penyusun spesifikasi sheet rekap. */
    public static function specPrompt(): string
    {
        return "Anda analis data Excel. Dari struktur workbook dan permintaan pengguna, susun spesifikasi sheet rekap.\n"
            . "Balas HANYA JSON dengan bentuk:\n"
            . '{"sheet_name":"Resume","tables":[{"title":"judul tabel","source_sheet":"nama sheet","data_start_row":5,'
            . '"rows":"C","columns":[{"col":"H","values":["New","Exist","WO"]},{"col":"J","values":null}],'
            . '"filters":[{"col":"E","value":"Noodle"}],"measure":{"type":"count"}}],"note":"asumsi singkat"}' . "\n"
            . "Aturan:\n"
            . "- rows: huruf kolom untuk label baris (mis. distrik). Semua nilai berbeda di kolom itu jadi baris.\n"
            . "- columns: 0–2 tingkat pemecahan kolom (tingkat 1 jadi kelompok header, tingkat 2 di bawahnya). values = daftar nilai PERSIS seperti di data (pakai daftar nilai yang diberikan), atau null untuk semua nilai.\n"
            . "- Bila datanya berbentuk kolom angka terpisah per kategori (mis. kolom 'Noodle New', 'Noodle Exist'), pakai \"measures\" sebagai pengganti columns: "
            . '[{"label":"New","group":"Noodle","col":"H","type":"sum"}] (type sum = jumlahkan angka, count = hitung yang terisi).' . "\n"
            . "- filters: kondisi tambahan (nilai persis). measure: count (hitung baris) atau sum dengan col (jumlahkan kolom angka).\n"
            . "- Buat satu tabel per kelompok yang diminta pengguna (mis. satu untuk Noodle, satu untuk Nici). Jangan mengarang kolom yang tidak ada.\n"
            . "- data_start_row: baris pertama data (setelah header).";
    }

    /** JSON dari jawaban AI → spesifikasi yang sudah divalidasi terhadap workbook. */
    public static function parseSpec(string $raw, array $profile): array
    {
        $json = preg_match('/\{.*\}/su', $raw, $m) ? json_decode($m[0], true) : null;
        if (! is_array($json) || empty($json['tables']) || ! is_array($json['tables'])) {
            throw new ApiException('Spesifikasi rekap dari AI tidak valid.', 502);
        }
        $letter = static fn ($v): string => is_string($v) && preg_match('/^[A-Z]{1,3}$/', strtoupper(trim($v))) ? strtoupper(trim($v)) : '';
        $tables = [];
        foreach (array_slice($json['tables'], 0, 8) as $t) {
            $src = (string) ($t['source_sheet'] ?? '');
            if (! isset($profile['sheets'][$src])) {
                $src = (string) array_key_first($profile['sheets']);
            }
            $info = $profile['sheets'][$src];
            $rows = $letter($t['rows'] ?? '');
            if ($rows === '' || ! isset($info['cols'][$rows])) {
                continue;
            }
            $spec = ['title' => mb_substr(trim((string) ($t['title'] ?? 'Rekap')), 0, 120) ?: 'Rekap', 'source' => $src, 'rows' => $rows,
                'start' => max(1, (int) ($t['data_start_row'] ?? $info['start'])), 'columns' => [], 'measures' => [], 'filters' => [],
                'measure' => ['type' => 'count', 'col' => '']];
            foreach (array_slice((array) ($t['columns'] ?? []), 0, 2) as $c) {
                $col = $letter($c['col'] ?? '');
                if ($col !== '' && isset($info['cols'][$col])) {
                    $vals = is_array($c['values'] ?? null) ? array_values(array_filter(array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $c['values']), static fn ($v) => $v !== '')) : null;
                    $spec['columns'][] = ['col' => $col, 'values' => $vals ? array_slice($vals, 0, 30) : null];
                }
            }
            foreach (array_slice((array) ($t['measures'] ?? []), 0, 40) as $ms) {
                $col = $letter($ms['col'] ?? '');
                if ($col !== '' && isset($info['cols'][$col])) {
                    $spec['measures'][] = ['label' => mb_substr((string) ($ms['label'] ?? $info['cols'][$col]['name']), 0, 60) ?: $col,
                        'group' => mb_substr((string) ($ms['group'] ?? ''), 0, 60), 'col' => $col, 'type' => ($ms['type'] ?? 'sum') === 'count' ? 'count' : 'sum'];
                }
            }
            foreach (array_slice((array) ($t['filters'] ?? []), 0, 5) as $f) {
                $col = $letter($f['col'] ?? '');
                if ($col !== '' && isset($info['cols'][$col]) && is_scalar($f['value'] ?? null)) {
                    $spec['filters'][] = ['col' => $col, 'value' => (string) $f['value']];
                }
            }
            $mt = $t['measure'] ?? [];
            if (is_array($mt) && ($mt['type'] ?? '') === 'sum' && ($sc = $letter($mt['col'] ?? '')) !== '' && isset($info['cols'][$sc])) {
                $spec['measure'] = ['type' => 'sum', 'col' => $sc];
            }
            $tables[] = $spec;
        }
        if (! $tables) {
            throw new ApiException('Spesifikasi rekap tidak cocok dengan kolom di file.', 422);
        }
        $name = preg_replace('/[\\\\\/?*\[\]:]/', '', (string) ($json['sheet_name'] ?? 'Resume')) ?: 'Resume';

        return ['sheet' => mb_substr($name, 0, 28), 'tables' => $tables, 'note' => mb_substr(trim((string) ($json['note'] ?? '')), 0, 500)];
    }

    /**
     * Tulis sheet rekap ke workbook. Mengembalikan pratinjau angka (dihitung di PHP) per tabel.
     *
     * @return array{sheet:string, previews:list<array{title:string, header:list<string>, rows:list<list<string>>}>}
     */
    public static function apply(Spreadsheet $book, array $spec, array $profile): array
    {
        $title = $spec['sheet'];
        for ($i = 2; $book->sheetNameExists($title); $i++) {
            $title = mb_substr($spec['sheet'], 0, 25) . ' ' . $i;
        }
        $ws = new Worksheet($book, $title);
        $book->addSheet($ws);
        $previews = [];
        $r = 1;
        foreach ($spec['tables'] as $t) {
            [$r, $preview] = self::writeTable($book, $ws, $t, $profile['sheets'][$t['source']], $r);
            $previews[] = $preview;
            $r += 2;
        }
        $ws->getColumnDimension('A')->setWidth(max(14, min(40, 2 + max(array_map(static fn ($p) => max(array_map(static fn ($row) => mb_strlen($row[0] ?? ''), $p['rows'] ?: [['']])), $previews ?: [['rows' => [['']]]])))));
        $book->setActiveSheetIndex($book->getIndex($ws));

        return ['sheet' => $title, 'previews' => $previews];
    }

    public static function save(Spreadsheet $book, string $path): void
    {
        $writer = IOFactory::createWriter($book, 'Xlsx');
        // Rumus tidak dihitung di server (file pengguna bisa memuat rumus yang tidak didukung); Excel/Sheets
        // menghitung ulang saat file dibuka (fullCalcOnLoad).
        $writer->setPreCalculateFormulas(false);
        $writer->save($path);
    }

    private static function writeTable(Spreadsheet $book, Worksheet $ws, array $t, array $info, int $r0): array
    {
        $src = $book->getSheetByName($t['source']);
        $last = self::lastRow($src, $t['rows'], $t['start'], $info['max_row']);
        $q = "'" . str_replace("'", "''", $t['source']) . "'!";
        $range = static fn (string $col): string => $q . '$' . $col . '$' . $t['start'] . ':$' . $col . '$' . $last;

        // Data mentah untuk pratinjau & daftar nilai
        $data = [];
        $needed = array_unique(array_merge([$t['rows']], array_column($t['columns'], 'col'), array_column($t['filters'], 'col'), array_column($t['measures'], 'col'), $t['measure']['col'] ? [$t['measure']['col']] : []));
        for ($r = $t['start']; $r <= $last; $r++) {
            $row = [];
            foreach ($needed as $col) {
                $row[$col] = self::value($src, Coordinate::columnIndexFromString($col), $r);
            }
            $data[] = $row;
        }
        $match = static fn (string $a, string $b): bool => mb_strtolower($a) === mb_strtolower($b);
        $rows = array_values(array_filter(array_filter($data, static function ($d) use ($t, $match) {
            foreach ($t['filters'] as $f) {
                if (! $match($d[$f['col']], $f['value'])) {
                    return false;
                }
            }

            return true;
        }), static fn ($d) => $d[$t['rows']] !== ''));
        $labels = array_values(array_unique(array_map(static fn ($d) => $d[$t['rows']], $rows)));
        natcasesort($labels);
        $labels = array_values($labels);

        // Kolom hasil: daftar [group, label, criteria(list of [col, value]), measureType, measureCol]
        $outCols = [];
        if ($t['measures']) {
            foreach ($t['measures'] as $m) {
                $outCols[] = ['group' => $m['group'], 'label' => $m['label'], 'crit' => [], 'type' => $m['type'], 'col' => $m['col']];
            }
        } else {
            $levels = [];
            foreach ($t['columns'] as $c) {
                $vals = $c['values'] ?? array_values(array_unique(array_filter(array_map(static fn ($d) => $d[$c['col']], $rows), static fn ($v) => $v !== '')));
                if (! $c['values']) {
                    natcasesort($vals);
                }
                $levels[] = ['col' => $c['col'], 'values' => array_slice(array_values($vals), 0, 30)];
            }
            $type = $t['measure']['type'];
            $mcol = $t['measure']['col'];
            if (! $levels) {
                $outCols[] = ['group' => '', 'label' => $type === 'sum' ? 'Jumlah' : 'Jumlah data', 'crit' => [], 'type' => $type, 'col' => $mcol];
            } elseif (count($levels) === 1) {
                foreach ($levels[0]['values'] as $v) {
                    $outCols[] = ['group' => '', 'label' => $v, 'crit' => [[$levels[0]['col'], $v]], 'type' => $type, 'col' => $mcol];
                }
            } else {
                foreach ($levels[0]['values'] as $g) {
                    foreach ($levels[1]['values'] as $v) {
                        $outCols[] = ['group' => $g, 'label' => $v, 'crit' => [[$levels[0]['col'], $g], [$levels[1]['col'], $v]], 'type' => $type, 'col' => $mcol];
                    }
                }
            }
        }
        $outCols = array_slice($outCols, 0, 60);
        $grouped = (bool) array_filter(array_column($outCols, 'group'));
        $rowName = $info['cols'][$t['rows']]['name'] ?: 'Kategori';

        // Judul
        $ws->setCellValue('A' . $r0, $t['title']);
        $ws->getStyle('A' . $r0)->getFont()->setBold(true)->setSize(13)->getColor()->setRGB('1F3864');
        $filterNote = $t['filters'] ? 'Filter: ' . implode(', ', array_map(static fn ($f) => ($info['cols'][$f['col']]['name'] ?: $f['col']) . ' = ' . $f['value'], $t['filters'])) . ' · ' : '';
        $ws->setCellValue('A' . ($r0 + 1), $filterNote . 'Sumber: sheet "' . $t['source'] . '" baris ' . $t['start'] . '–' . $last . ' (rumus, ikut berubah bila data diubah)');
        $ws->getStyle('A' . ($r0 + 1))->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('666666');
        $h1 = $r0 + 2;
        $h2 = $grouped ? $h1 + 1 : $h1;
        $first = $h2 + 1;
        $nCols = count($outCols);
        $totalCol = Coordinate::stringFromColumnIndex($nCols + 2);
        $lastDataCol = Coordinate::stringFromColumnIndex($nCols + 1);

        // Header
        $ws->setCellValue('A' . $h1, $rowName);
        if ($grouped) {
            $ws->mergeCells('A' . $h1 . ':A' . $h2);
        }
        $c = 2;
        $groupStart = null;
        foreach ($outCols as $i => $oc) {
            $col = Coordinate::stringFromColumnIndex($c);
            if ($grouped) {
                if ($i === 0 || $oc['group'] !== $outCols[$i - 1]['group']) {
                    $ws->setCellValue($col . $h1, $oc['group']);
                    $groupStart = $col;
                }
                if (! isset($outCols[$i + 1]) || $outCols[$i + 1]['group'] !== $oc['group']) {
                    if ($groupStart !== $col) {
                        $ws->mergeCells($groupStart . $h1 . ':' . $col . $h1);
                    }
                }
                $ws->setCellValueExplicit($col . $h2, $oc['label'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            } else {
                $ws->setCellValueExplicit($col . $h1, $oc['label'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
            $ws->getColumnDimension($col)->setWidth(max(9, min(22, mb_strlen($oc['label']) + 3)));
            $c++;
        }
        $ws->setCellValue($totalCol . $h1, 'Total');
        if ($grouped) {
            $ws->mergeCells($totalCol . $h1 . ':' . $totalCol . $h2);
        }
        $ws->getColumnDimension($totalCol)->setWidth(10);

        // Isi (rumus) + pratinjau
        $preview = ['title' => $t['title'], 'header' => array_merge([$rowName], array_map(static fn ($oc) => trim($oc['group'] . ' ' . $oc['label']), $outCols), ['Total']), 'rows' => []];
        $crit = static function (string $col, string $value) use ($range): string {
            return $range($col) . ',' . (is_numeric($value) ? $value : '"' . str_replace('"', '""', preg_replace('/([*?~])/', '~$1', $value)) . '"');
        };
        $sumTotals = array_fill(0, $nCols, 0.0);
        foreach ($labels as $li => $label) {
            $rr = $first + $li;
            $ws->setCellValueExplicit('A' . $rr, $label, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $line = [$label];
            $rowSum = 0.0;
            foreach ($outCols as $i => $oc) {
                $col = Coordinate::stringFromColumnIndex($i + 2);
                $parts = [$range($t['rows']) . ',$A' . $rr];
                foreach (array_merge($oc['crit'], array_map(static fn ($f) => [$f['col'], $f['value']], $t['filters'])) as [$cc, $vv]) {
                    $parts[] = $crit($cc, $vv);
                }
                if ($oc['type'] === 'sum' && $oc['col'] !== '') {
                    $formula = '=SUMIFS(' . $range($oc['col']) . ',' . implode(',', $parts) . ')';
                } elseif ($oc['col'] !== '' && $t['measures']) {
                    $formula = '=COUNTIFS(' . implode(',', $parts) . ',' . $range($oc['col']) . ',"<>")';
                } else {
                    $formula = '=COUNTIFS(' . implode(',', $parts) . ')';
                }
                $ws->setCellValue($col . $rr, $formula);
                // nilai pratinjau dengan aturan yang sama
                $v = 0.0;
                foreach ($rows as $d) {
                    if (! $match($d[$t['rows']], $label)) {
                        continue;
                    }
                    foreach ($oc['crit'] as [$cc, $vv]) {
                        if (! $match($d[$cc], $vv)) {
                            continue 2;
                        }
                    }
                    if ($oc['type'] === 'sum' && $oc['col'] !== '') {
                        $v += is_numeric($d[$oc['col']]) ? (float) $d[$oc['col']] : 0;
                    } elseif ($oc['col'] !== '' && $t['measures']) {
                        $v += $d[$oc['col']] !== '' ? 1 : 0;
                    } else {
                        $v++;
                    }
                }
                $sumTotals[$i] += $v;
                $rowSum += $v;
                $line[] = self::num($v);
            }
            $ws->setCellValue($totalCol . $rr, '=SUM(B' . $rr . ':' . $lastDataCol . $rr . ')');
            $line[] = self::num($rowSum);
            $preview['rows'][] = $line;
        }
        $tr = $first + count($labels);
        $ws->setCellValue('A' . $tr, 'Total');
        for ($i = 0; $i <= $nCols; $i++) {
            $col = Coordinate::stringFromColumnIndex($i + 2);
            $ws->setCellValue($col . $tr, '=SUM(' . $col . $first . ':' . $col . max($first, $tr - 1) . ')');
        }
        $preview['rows'][] = array_merge(['Total'], array_map([self::class, 'num'], $sumTotals), [self::num(array_sum($sumTotals))]);

        // Gaya
        $all = 'A' . $h1 . ':' . $totalCol . $tr;
        $ws->getStyle($all)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');
        $head = $ws->getStyle('A' . $h1 . ':' . $totalCol . $h2);
        $head->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F4E79');
        $head->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $head->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $ws->getStyle('B' . $first . ':' . $totalCol . $tr)->getNumberFormat()->setFormatCode('#,##0;-#,##0;"-"');
        $ws->getStyle('B' . $first . ':' . $totalCol . $tr)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $tot = $ws->getStyle('A' . $tr . ':' . $totalCol . $tr);
        $tot->getFont()->setBold(true);
        $tot->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('DDEBF7');
        $ws->getStyle($totalCol . $first . ':' . $totalCol . $tr)->getFont()->setBold(true);
        for ($rr = $first; $rr < $tr; $rr += 2) {
            $ws->getStyle('A' . $rr . ':' . $totalCol . $rr)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F7F9FC');
        }

        return [$tr, $preview];
    }

    /** Baris terakhir yang berisi data di kolom label (bukan sekadar baris berformat). */
    private static function lastRow(Worksheet $ws, string $col, int $start, int $max): int
    {
        $idx = Coordinate::columnIndexFromString($col);
        for ($r = $max; $r > $start; $r--) {
            if (self::value($ws, $idx, $r) !== '') {
                return $r;
            }
        }

        return $start;
    }

    /** Baris header: baris (dari 20 teratas) dengan sel teks terbanyak, diikuti baris data. */
    private static function guessHeader(Worksheet $ws, int $maxRow, int $maxCol): int
    {
        $best = 1;
        $bestScore = -1;
        for ($r = 1; $r <= min(20, $maxRow); $r++) {
            $text = 0;
            $filled = 0;
            for ($c = 1; $c <= $maxCol; $c++) {
                $v = self::value($ws, $c, $r);
                if ($v !== '') {
                    $filled++;
                    $text += ! is_numeric($v) && mb_strlen($v) <= 60 ? 1 : 0;
                }
            }
            $score = $text * 2 + $filled * 0.2;
            if ($text >= 2 && $score > $bestScore) {
                $best = $r;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /** Nama kolom: teks header + induknya (sel gabungan di baris atas, mis. "NOODLE" di atas "New/Exist/WO"). */
    private static function headerNames(Worksheet $ws, int $header, int $maxCol): array
    {
        $parent = [];
        if ($header > 1) {
            foreach ($ws->getMergeCells() as $range) {
                [$a, $b] = array_pad(explode(':', $range), 2, null);
                if ($b === null) {
                    continue;
                }
                [$c1, $r1] = Coordinate::coordinateFromString($a);
                [$c2, $r2] = Coordinate::coordinateFromString($b);
                if ((int) $r1 <= $header - 1 && (int) $r2 >= $header - 1) {
                    $txt = self::value($ws, Coordinate::columnIndexFromString($c1), (int) $r1);
                    for ($c = Coordinate::columnIndexFromString($c1); $c <= Coordinate::columnIndexFromString($c2); $c++) {
                        $parent[$c] = $txt;
                    }
                }
            }
        }
        $names = [];
        for ($c = 1; $c <= $maxCol; $c++) {
            $own = self::value($ws, $c, $header);
            $up = $parent[$c] ?? ($header > 1 ? self::value($ws, $c, $header - 1) : '');
            $names[$c] = trim(($up !== '' && $up !== $own ? $up . ' / ' : '') . $own);
        }

        return $names;
    }

    /** Nilai sel sebagai teks: rumus memakai nilai tersimpan (tidak dihitung ulang). */
    private static function value(Worksheet $ws, int $col, int $row): string
    {
        $cell = $ws->getCell([$col, $row]);
        $v = $cell->getValue();
        if (is_string($v) && str_starts_with($v, '=')) {
            $v = $cell->getOldCalculatedValue();
        } elseif ($v instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
            $v = $v->getPlainText();
        }
        if ($v === null || $v === false) {
            return '';
        }
        if (is_float($v)) {
            return (string) round($v, 6);
        }

        return trim((string) $v);
    }

    private static function num(float $v): string
    {
        return $v == floor($v) ? number_format($v, 0, ',', '.') : number_format($v, 2, ',', '.');
    }

    /** Pratinjau markdown untuk chat (maks. 25 baris per tabel). */
    public static function markdown(array $result, string $note): string
    {
        $out = ['Sheet **' . $result['sheet'] . '** sudah ditambahkan ke file Excel Anda. Angkanya memakai rumus COUNTIFS/SUMIFS yang merujuk data asli, jadi ikut berubah bila data diubah. Sheet lain tidak diubah.'];
        if ($note !== '') {
            $out[] = '_Asumsi: ' . $note . '_';
        }
        foreach ($result['previews'] as $p) {
            $out[] = '### ' . $p['title'];
            $cols = count($p['header']);
            $esc = static fn ($s) => str_replace('|', '\|', (string) $s);
            $out[] = '| ' . implode(' | ', array_map($esc, $p['header'])) . " |\n|" . str_repeat(' --- |', $cols);
            $rows = $p['rows'];
            $shown = count($rows) > 26 ? array_merge(array_slice($rows, 0, 25), [array_merge(['…'], array_fill(0, $cols - 1, '')), end($rows)]) : $rows;
            $out[count($out) - 1] .= "\n" . implode("\n", array_map(static fn ($r) => '| ' . implode(' | ', array_map($esc, $r)) . ' |', $shown));
        }
        $out[] = 'Bila pengelompokan atau nama kolom kurang tepat, sebutkan perubahannya (mis. "pisahkan per type outdoor" atau "hitung jumlah unit, bukan jumlah baris"), lalu saya buat ulang.';

        return implode("\n\n", $out);
    }
}
