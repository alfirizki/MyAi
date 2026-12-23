<?php

namespace App\Libraries;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Chart\Chart;
use PhpOffice\PhpSpreadsheet\Chart\DataSeries;
use PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues;
use PhpOffice\PhpSpreadsheet\Chart\Legend;
use PhpOffice\PhpSpreadsheet\Chart\PlotArea;
use PhpOffice\PhpSpreadsheet\Chart\Title;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Pembuat XLSX profesional dari Markdown jawaban AI.
 *
 *   # Judul workbook            ← judul di setiap sheet
 *   Subjudul singkat            ← (opsional) baris di bawah judul
 *   Tema: hijau                 ← (opsional) warna
 *   ## Nama sheet               ← sheet baru
 *   ### Judul tabel             ← (opsional) keterangan di atas tabel
 *   Grafik: kolom|batang|garis|area|pai|donat|tumpuk   ← grafik Excel asli dari tabel di bawahnya
 *   | Produk | Qty | Harga (Rp) | Total (Rp) |        ← tabel; angka Indonesia/Inggris, %, Rp, tanggal dikenali
 *   | ...    | 3   | 15.000     | =B2*C2     |        ← rumus diizinkan (anggap tabel mulai di A1)
 *   | Total  |     |            |            |        ← baris total → SUM otomatis
 *
 * Kecerdasan: format angka/mata uang/persen/tanggal per kolom, kolom hasil (Qty × Harga, selisih, rasio, jumlah)
 * dikenali lalu diganti rumus hidup, baris Total/Rata-rata menjadi SUM/AVERAGE, lebar kolom & bungkus teks,
 * header beku + filter, baris berselang, pengaturan cetak (muat 1 halaman lebar, header berulang, nomor halaman).
 * Keamanan: hanya fungsi rumus dari daftar putih (tanpa HYPERLINK/WEBSERVICE/INDIRECT/DDE/tautan workbook lain).
 */
final class Workbook
{
    private const FONT = 'Calibri';

    private const CHART_ALIAS = ['kolom' => 'column', 'column' => 'column', 'batang' => 'bar', 'bar' => 'bar', 'horizontal' => 'bar', 'garis' => 'line', 'line' => 'line',
        'tren' => 'line', 'area' => 'area', 'pai' => 'pie', 'pie' => 'pie', 'lingkaran' => 'pie', 'donat' => 'doughnut', 'doughnut' => 'doughnut', 'donut' => 'doughnut',
        'tumpuk' => 'stacked', 'stacked' => 'stacked', 'bertumpuk' => 'stacked'];

    /** Fungsi rumus yang boleh dipakai (semuanya lokal, tanpa akses jaringan/berkas). */
    public const FUNCTIONS = ['SUM', 'SUMIF', 'SUMIFS', 'SUMPRODUCT', 'PRODUCT', 'SUBTOTAL', 'AVERAGE', 'AVERAGEA', 'AVERAGEIF', 'AVERAGEIFS', 'MEDIAN', 'MIN', 'MAX',
        'MINIFS', 'MAXIFS', 'COUNT', 'COUNTA', 'COUNTBLANK', 'COUNTIF', 'COUNTIFS', 'LARGE', 'SMALL', 'RANK', 'RANK.EQ', 'STDEV', 'STDEV.S', 'STDEV.P', 'VAR', 'PERCENTILE',
        'ROUND', 'ROUNDUP', 'ROUNDDOWN', 'INT', 'ABS', 'MOD', 'POWER', 'SQRT', 'CEILING', 'FLOOR', 'EXP', 'LN', 'LOG', 'LOG10',
        'IF', 'IFS', 'IFERROR', 'IFNA', 'AND', 'OR', 'NOT', 'XOR', 'TRUE', 'FALSE', 'CHOOSE', 'SWITCH',
        'VLOOKUP', 'HLOOKUP', 'XLOOKUP', 'LOOKUP', 'INDEX', 'MATCH', 'ROW', 'COLUMN', 'ROWS', 'COLUMNS',
        'TODAY', 'NOW', 'DATE', 'YEAR', 'MONTH', 'DAY', 'WEEKDAY', 'WEEKNUM', 'EOMONTH', 'EDATE', 'DATEDIF', 'DAYS', 'NETWORKDAYS', 'WORKDAY',
        'TEXT', 'VALUE', 'CONCAT', 'CONCATENATE', 'TEXTJOIN', 'LEFT', 'RIGHT', 'MID', 'LEN', 'UPPER', 'LOWER', 'PROPER', 'TRIM', 'SUBSTITUTE', 'REPT', 'FIND', 'SEARCH',
        'PMT', 'IPMT', 'PPMT', 'FV', 'PV', 'NPV', 'IRR', 'RATE', 'NPER', 'SLN'];

    /** Format angka Excel per jenis kolom. */
    private const FORMATS = [
        'int' => '#,##0;[Red]-#,##0', 'dec' => '#,##0.00;[Red]-#,##0.00', 'dec1' => '#,##0.0;[Red]-#,##0.0',
        'idr' => '"Rp"\ #,##0;[Red]-"Rp"\ #,##0', 'usd' => '"$"#,##0.00;[Red]-"$"#,##0.00', 'eur' => '"€"#,##0.00;[Red]-"€"#,##0.00',
        'pct' => '0%', 'pct1' => '0.0%', 'date' => 'dd mmm yyyy', 'year' => '0', 'text' => '@',
    ];

    private const MONTHS = ['jan' => 1, 'januari' => 1, 'january' => 1, 'feb' => 2, 'februari' => 2, 'february' => 2, 'mar' => 3, 'maret' => 3, 'march' => 3,
        'apr' => 4, 'april' => 4, 'mei' => 5, 'may' => 5, 'jun' => 6, 'juni' => 6, 'june' => 6, 'jul' => 7, 'juli' => 7, 'july' => 7, 'agu' => 8, 'agt' => 8,
        'agustus' => 8, 'aug' => 8, 'august' => 8, 'sep' => 9, 'sept' => 9, 'september' => 9, 'okt' => 10, 'oktober' => 10, 'oct' => 10, 'october' => 10,
        'nov' => 11, 'november' => 11, 'des' => 12, 'desember' => 12, 'dec' => 12, 'december' => 12];

    private array $t = [];
    private array $layout = [];   // nama sheet (lower) → baris header tabel pertama

    /** $colors: permintaan warna dari pesan pengguna (Presentation::colorRequest), mengalahkan "Tema:". */
    public static function build(string $path, string $md, string $title, string $colors = ''): void
    {
        $wb = self::parse($md, $title);
        if ($colors !== '') {
            $wb['theme'] = $colors;
        }
        (new self())->render($wb, $path);
    }

    /* ------------------------------------------------------------------ parsing */

    /** @return array{title:string, subtitle:string, theme:string, sheets:list<array{name:string, blocks:list<array>}>} */
    public static function parse(string $md, string $title): array
    {
        $wb = ['title' => $title, 'subtitle' => '', 'theme' => '', 'sheets' => []];
        $sheet = null;
        $caption = null;
        $chart = null;
        $loose = [];   // isi sebelum sheet pertama
        $add = static function (array $block) use (&$sheet, &$loose) {
            if ($sheet === null) {
                $loose[] = $block;
            } else {
                $sheet['blocks'][] = $block;
            }
        };
        $close = static function () use (&$sheet, &$wb) {
            if ($sheet !== null && $sheet['blocks']) {
                $wb['sheets'][] = $sheet;
            }
            $sheet = null;
        };
        $seenTitle = false;
        foreach (Markdown::blocks($md) as $b) {
            switch ($b['type']) {
                case 'heading':
                    $text = trim(Markdown::plain($b['text']));
                    if ($b['level'] === 1 && ! $seenTitle && $sheet === null && ! $loose) {
                        $wb['title'] = $text;
                        $seenTitle = true;
                    } elseif ($b['level'] <= 2) {
                        $close();
                        $sheet = ['name' => $text, 'blocks' => []];
                    } else {
                        $caption = $text;
                    }
                    break;
                case 'table':
                    $rows = array_values(array_filter($b['rows'], static fn ($r) => implode('', $r) !== ''));
                    if (count($rows) >= 1) {
                        $add(['type' => 'table', 'caption' => $caption, 'chart' => $chart, 'rows' => $rows]);
                    }
                    $caption = $chart = null;
                    break;
                case 'paragraph':
                    $lines = [];
                    foreach (preg_split('/\R/u', $b['text']) as $line) {
                        $plain = trim(Markdown::plain($line));
                        if (($v = Presentation::themeLine($plain)) !== null) {
                            $wb['theme'] = $v;
                        } elseif (preg_match('/^(?:grafik|chart|diagram)\s*:\s*([\p{L}]+)\s*(?:[—–\-:|]\s*(.+))?$/iu', $plain, $m)) {
                            $kind = self::CHART_ALIAS[mb_strtolower($m[1])] ?? 'column';
                            $chart = ['kind' => $kind, 'title' => trim($m[2] ?? '')];
                        } elseif ($plain !== '') {
                            $lines[] = $plain;
                        }
                    }
                    if ($lines) {
                        if ($seenTitle && $sheet === null && ! $loose && $wb['subtitle'] === '' && mb_strlen($lines[0]) <= 160 && count($lines) === 1) {
                            $wb['subtitle'] = $lines[0];
                        } else {
                            $add(['type' => 'text', 'style' => 'para', 'lines' => $lines]);
                        }
                    }
                    break;
                case 'list':
                    $add(['type' => 'text', 'style' => 'list', 'lines' => array_map(static fn ($it, $i) => str_repeat('   ', $it['depth']) . ($b['ordered'] ? ($i + 1) . '. ' : '• ') . trim(Markdown::plain($it['text'])), $b['items'], array_keys($b['items']))]);
                    break;
                case 'quote':
                    $add(['type' => 'text', 'style' => 'note', 'lines' => [trim(Markdown::plain($b['text']))]]);
                    break;
                case 'code':
                    $add(['type' => 'text', 'style' => 'para', 'lines' => explode("\n", $b['text'])]);
                    break;
            }
        }
        $close();
        if ($loose) {
            // Isi tanpa "## sheet": tabel jadi sheet sendiri, teks jadi sheet Ringkasan.
            $tables = array_values(array_filter($loose, static fn ($x) => $x['type'] === 'table'));
            $texts = array_values(array_filter($loose, static fn ($x) => $x['type'] !== 'table'));
            $first = [];
            foreach ($tables as $i => $t) {
                $first[] = ['name' => $t['caption'] ?: (count($tables) > 1 ? 'Data ' . ($i + 1) : ($wb['title'] ?: 'Data')), 'blocks' => [array_merge($t, ['caption' => null])]];
            }
            if ($texts) {
                $first[] = ['name' => $tables || $wb['sheets'] ? 'Catatan' : ($wb['title'] ?: 'Dokumen'), 'blocks' => $texts];
            }
            $wb['sheets'] = array_merge($first, $wb['sheets']);
        }
        if (! $wb['sheets']) {
            $wb['sheets'][] = ['name' => $wb['title'] ?: 'Dokumen', 'blocks' => [['type' => 'text', 'style' => 'para', 'lines' => ['(kosong)']]]];
        }

        return $wb;
    }

    /**
     * Arti satu sel teks: nilai, jenis format, dan apakah rumus.
     *
     * @return array{v:mixed, fmt:string, formula:bool, bold:bool, num:bool}
     */
    public static function cell(string $raw): array
    {
        $raw = trim($raw);
        $bold = (bool) preg_match('/^(\*\*|__).+\1$/u', $raw);
        $s = trim(Markdown::plain($raw));
        $out = ['v' => $s, 'fmt' => 'text', 'formula' => false, 'bold' => $bold, 'num' => false];
        if ($s === '' || $s === '-' || $s === '—') {
            return ['v' => null, 'fmt' => 'text', 'formula' => false, 'bold' => $bold, 'num' => false];
        }
        if ($s[0] === '=') {
            $f = self::safeFormula($s);

            return $f !== null ? ['v' => $f, 'fmt' => '', 'formula' => true, 'bold' => $bold, 'num' => true] : $out;
        }
        // Kode/telepon/rekening dengan nol di depan atau terlalu panjang: tetap teks.
        if (preg_match('/^0\d{3,}$/', $s) || preg_match('/^\+?\d[\d ]{15,}$/', $s)) {
            return $out;
        }
        $lower = mb_strtolower($s);
        if (preg_match('/^[-−]?\s*\d[\d.,]*\s*%$/u', $s)) {
            $n = Presentation::number(rtrim($s, '% '));
            if ($n !== null) {
                return ['v' => $n / 100, 'fmt' => preg_match('/[.,]\d+\s*%$/', $s) ? 'pct1' : 'pct', 'formula' => false, 'bold' => $bold, 'num' => true];
            }
        }
        if (preg_match('/^(?:[-−(]\s*)?(rp\.?|idr|usd|us\$|\$|€|eur)\s*[-−]?\s*\d/iu', $lower, $m) || preg_match('/^[-−]?\d[\d.,]*\s*(rp|idr|usd|eur)$/iu', $lower, $m)) {
            $n = Presentation::number($s);
            if ($n !== null) {
                $cur = str_contains($m[1], '$') || str_contains($m[1], 'usd') ? 'usd' : (str_contains($m[1], '€') || $m[1] === 'eur' ? 'eur' : 'idr');

                return ['v' => $n, 'fmt' => $cur, 'formula' => false, 'bold' => $bold, 'num' => true];
            }
        }
        if (($d = self::date($s)) !== null) {
            return ['v' => $d, 'fmt' => 'date', 'formula' => false, 'bold' => $bold, 'num' => true];
        }
        if (preg_match('/^[-−(]?\d[\d.,]*\)?\s*(juta|jt|ribu|rb|miliar|triliun)?$/iu', $s)) {
            $n = Presentation::number($s);
            if ($n !== null) {
                if (preg_match('/^\(.*\)$/', $s)) {
                    $n = -abs($n);   // (1.234) = negatif dalam laporan keuangan
                }
                $isInt = abs($n - round($n)) < 1e-9;

                return ['v' => $isInt ? (int) round($n) : $n, 'fmt' => $isInt ? 'int' : 'dec', 'formula' => false, 'bold' => $bold, 'num' => true];
            }
        }

        return $out;
    }

    /** Tanggal ISO, d/m/Y (Indonesia), atau "12 Januari 2026" → nomor seri Excel. */
    public static function date(string $s): ?float
    {
        $s = trim(mb_strtolower($s));
        $y = $m = $d = 0;
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $s, $x)) {
            [$y, $m, $d] = [(int) $x[1], (int) $x[2], (int) $x[3]];
        } elseif (preg_match('#^(\d{1,2})[/.](\d{1,2})[/.](\d{4})$#', $s, $x)) {
            [$d, $m, $y] = [(int) $x[1], (int) $x[2], (int) $x[3]];
        } elseif (preg_match('/^(\d{1,2})\s+([\p{L}]+)\.?\s+(\d{4})$/u', $s, $x) && isset(self::MONTHS[$x[2]])) {
            [$d, $m, $y] = [(int) $x[1], self::MONTHS[$x[2]], (int) $x[3]];
        }
        if (! $y || ! checkdate($m, $d, $y) || $y < 1900 || $y > 2200) {
            return null;
        }

        return (float) XlDate::formattedPHPToExcel($y, $m, $d);
    }

    /** Rumus aman (daftar putih fungsi, tanpa referensi eksternal/DDE) atau null. */
    public static function safeFormula(string $f): ?string
    {
        $f = trim($f);
        if (! str_starts_with($f, '=') || strlen($f) > 400 || preg_match('/[\[\]|{}\\\\]|\x00/', $f)) {
            return null;
        }
        $code = preg_replace('/"[^"]*"/', '""', $f);   // abaikan isi string
        if ($code === null || substr_count($code, '(') !== substr_count($code, ')')) {
            return null;
        }
        preg_match_all('/([A-Za-z_][A-Za-z0-9_.]*)\s*\(/', $code, $m);
        foreach ($m[1] as $fn) {
            if (! in_array(strtoupper($fn), self::FUNCTIONS, true)) {
                return null;
            }
        }
        // Nama selain fungsi & referensi sel (mis. nama yang ditentukan) tidak dikenal → tolak.
        $rest = preg_replace('/([A-Za-z_][A-Za-z0-9_.]*)\s*\(/', '(', $code);
        $rest = preg_replace("/'(?:[^']|'')+'!/", '', (string) $rest);
        $rest = preg_replace('/\b[A-Za-z_][A-Za-z0-9_]*!/', '', (string) $rest);
        $rest = preg_replace('/\$?[A-Z]{1,3}\$?\d{1,7}/', '', (string) $rest);
        if (preg_match('/[A-Za-z_]{2,}/', (string) $rest, $mm) && ! in_array(strtoupper($mm[0]), ['TRUE', 'FALSE'], true)) {
            return null;
        }

        return $f;
    }

    /**
     * Geser nomor baris referensi sel: AI menulis rumus seolah tabel mulai di A1 (header = baris 1),
     * padahal di sheet tabel diletakkan di bawah judul. Referensi ke sheet lain digeser dengan posisi tabel sheet tsb.
     *
     * @param array<string,int> $sheetOffsets nama sheet (huruf kecil) → offset baris
     */
    public static function shiftRefs(string $formula, int $offset, array $sheetOffsets = []): string
    {
        if ($offset === 0 && ! $sheetOffsets) {
            return $formula;
        }
        $parts = preg_split('/("[^"]*")/', $formula, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$formula];
        $ref = '(\$?)([A-Z]{1,3})(\$?)(\d{1,7})';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                continue;   // literal string
            }
            $parts[$i] = preg_replace_callback(
                "/(?<![A-Za-z0-9_.\$'])((?:'(?:[^']|'')+'|[A-Za-z_][A-Za-z0-9_.]*)!)?{$ref}(?::{$ref})?(?![A-Za-z0-9_(])/",
                static function ($m) use ($offset, $sheetOffsets) {
                    $sheet = $m[1] ?? '';
                    $off = $offset;
                    if ($sheet !== '') {
                        $name = mb_strtolower(str_replace("''", "'", trim(rtrim($sheet, '!'), "'")));
                        $off = $sheetOffsets[$name] ?? 0;
                    }
                    $one = static fn ($a, $c, $b, $r) => $a . $c . $b . ((int) $r + $off);
                    $out = $sheet . $one($m[2], $m[3], $m[4], $m[5]);
                    if (isset($m[9]) && $m[9] !== '') {
                        $out .= ':' . $one($m[6], $m[7], $m[8], $m[9]);
                    }

                    return $out;
                },
                $part
            ) ?? $part;
        }

        return implode('', $parts);
    }

    /* ------------------------------------------------------------------ analisis tabel */

    /**
     * Ubah tabel teks menjadi model sel: format per kolom, baris total, dan kolom hasil hitung.
     *
     * @return array{head:list<string>, rows:list<list<array>>, colFmt:list<string>, numeric:list<bool>, totals:list<int>, derived:array<int,string>}
     */
    public static function analyze(array $rows): array
    {
        $head = array_map(static fn ($c) => trim(Markdown::plain((string) $c)), $rows[0]);
        $cols = count($head);
        $data = [];
        foreach (array_slice($rows, 1) as $r) {
            $r = array_pad(array_slice(array_values($r), 0, $cols), $cols, '');
            $data[] = array_map([self::class, 'cell'], $r);
        }
        $totals = [];
        foreach ($data as $i => $r) {
            $label = mb_strtolower((string) ($r[0]['v'] ?? ''));
            if ($i > 0 && preg_match('/^(grand\s+total|total|jumlah|sub\s*-?total|rata-?rata|average|rerata)\b/u', $label)) {
                $totals[] = $i;
            }
        }
        $colFmt = [];
        $numeric = [];
        for ($c = 0; $c < $cols; $c++) {
            $cells = [];
            foreach ($data as $i => $r) {
                if (! in_array($i, $totals, true) && $r[$c]['v'] !== null) {
                    $cells[] = $r[$c];
                }
            }
            $nums = array_filter($cells, static fn ($x) => $x['num']);
            $isNum = $c > 0 && $cells && count($nums) >= max(1, (int) ceil(count($cells) * 0.6));
            $numeric[$c] = $isNum;
            $fmt = 'text';
            if ($isNum) {
                $counts = array_count_values(array_filter(array_map(static fn ($x) => $x['fmt'], $nums)));
                arsort($counts);
                $fmt = (string) (array_key_first($counts) ?: 'int');
                $h = mb_strtolower($head[$c]);
                if (in_array($fmt, ['int', 'dec'], true)) {
                    if (preg_match('/\b(rp|idr|rupiah)\b|\(rp|harga|biaya|anggaran|realisasi|pendapatan|penjualan|omzet|omset|gaji|upah|laba|rugi|pengeluaran|pemasukan|belanja|saldo|nominal|tagihan|pajak|ppn|modal|kas|dana|diskon \(rp/u', $h)
                        && ! preg_match('/%|persen|qty|jumlah unit|unit|pcs|kuantitas/u', $h)) {
                        $fmt = 'idr';
                    } elseif (preg_match('/\b(tahun|year)\b/u', $h) && count(array_filter($nums, static fn ($x) => is_int($x['v']) && $x['v'] >= 1900 && $x['v'] <= 2200)) === count($nums)) {
                        $fmt = 'year';
                    } elseif ($fmt === 'int' && count(array_filter($nums, static fn ($x) => is_float($x['v']))) > 0) {
                        $fmt = 'dec';
                    }
                }
                if ($fmt === 'dec') {
                    $maxDec = 0;
                    foreach ($nums as $x) {
                        if (is_float($x['v'])) {
                            $maxDec = max($maxDec, strlen(rtrim(substr(strrchr(sprintf('%.6F', $x['v']), '.') ?: '', 1), '0')));
                        }
                    }
                    $fmt = $maxDec <= 1 ? 'dec1' : 'dec';
                }
            } elseif ($c === 0 && $cells && count($nums) === count($cells) && count(array_filter($nums, static fn ($x) => $x['fmt'] === 'date')) === count($nums)) {
                $fmt = 'date';
            }
            $colFmt[$c] = $fmt;
        }
        $body = array_values(array_diff(array_keys($data), $totals));
        $derived = self::derived($data, $body, $numeric, $head);
        // Kolom yang dijumlah/dikurangi/dikali dengan kolom Rupiah ikut berformat Rupiah (mis. Realisasi & Sisa terhadap Anggaran).
        foreach ($derived as $t => $tpl) {
            if (str_contains($tpl, '/')) {
                continue;
            }
            preg_match_all('/([A-Z]{1,3})\{r\}/', $tpl, $m);
            $group = array_merge([$t], array_map(static fn ($L) => Coordinate::columnIndexFromString($L) - 1, $m[1]));
            $money = array_values(array_intersect(array_map(static fn ($c) => $colFmt[$c] ?? '', $group), ['idr', 'usd', 'eur']));
            if ($money) {
                foreach ($group as $c) {
                    $isProductInput = str_contains($tpl, '*') && $c !== $t && ! in_array($colFmt[$c], ['idr', 'usd', 'eur'], true);
                    if (! $isProductInput && in_array($colFmt[$c], ['int', 'dec', 'dec1'], true)) {
                        $colFmt[$c] = $money[0];
                    }
                }
            }
        }

        return ['head' => $head, 'rows' => $data, 'colFmt' => $colFmt, 'numeric' => $numeric, 'totals' => $totals, 'derived' => $derived];
    }

    /**
     * Kolom yang ternyata hasil hitung kolom lain di setiap baris → rumus per baris (pakai huruf kolom & baris relatif tabel).
     * Contoh: Total = Qty × Harga, Sisa = Anggaran − Realisasi, Margin = Laba ÷ Pendapatan, Jumlah = B + C + D.
     *
     * @return array<int,string> kolom → templat rumus dengan {r} untuk nomor baris
     */
    private static function derived(array $data, array $body, array $numeric, array $head): array
    {
        if (count($body) < 2) {
            return [];
        }
        $val = static function (int $i, int $c) use ($data): ?float {
            $x = $data[$i][$c] ?? null;

            return $x && $x['num'] && ! $x['formula'] && is_numeric($x['v']) ? (float) $x['v'] : null;
        };
        $near = static fn (?float $a, ?float $b) => $a !== null && $b !== null && abs($a - $b) <= max(0.005 * max(abs($a), abs($b)), 0.011);
        $numCols = array_keys(array_filter($numeric));
        $L = static fn (int $c) => Coordinate::stringFromColumnIndex($c + 1);
        $out = [];
        foreach ($numCols as $t) {
            // Kolom yang semua nilainya nol/kosong tidak dianalisis.
            $vals = array_map(static fn ($i) => $val($i, $t), $body);
            if (count(array_filter($vals, static fn ($v) => $v !== null && $v != 0)) < 2) {
                continue;
            }
            $ok = static function (callable $f) use ($body, $t, $val, $near): bool {
                foreach ($body as $i) {
                    if (! $near($val($i, $t), $f($i))) {
                        return false;
                    }
                }

                return true;
            };
            $found = null;
            // Hanya kolom di kirinya yang boleh jadi masukan, dan bukan kolom yang sudah jadi rumus: tidak pernah melingkar.
            $others = array_values(array_filter($numCols, static fn ($c) => $c < $t && ! isset($out[$c])));
            if (count($others) < 2) {
                continue;
            }
            // a × b
            foreach ($others as $x => $a) {
                foreach (array_slice($others, $x + 1) as $b) {
                    if ($ok(static fn ($i) => ($va = $val($i, $a)) !== null && ($vb = $val($i, $b)) !== null ? $va * $vb : null)) {
                        $found = '=' . $L($a) . '{r}*' . $L($b) . '{r}';
                        break 2;
                    }
                }
            }
            // jumlah beberapa kolom berurutan di kiri
            if (! $found && $t >= 2) {
                for ($from = $t - 2; $from >= 1; $from--) {
                    $range = range($from, $t - 1);
                    if (count(array_intersect($range, $numCols)) !== count($range)) {
                        break;
                    }
                    if ($ok(static function ($i) use ($range, $val) {
                        $s = 0.0;
                        foreach ($range as $c) {
                            if (($v = $val($i, $c)) === null) {
                                return null;
                            }
                            $s += $v;
                        }

                        return $s;
                    })) {
                        $found = '=SUM(' . $L($from) . '{r}:' . $L($t - 1) . '{r})';
                        break;
                    }
                }
            }
            // a − b, a ÷ b (rasio, juga dalam persen)
            if (! $found) {
                foreach ($others as $a) {
                    foreach ($others as $b) {
                        if ($a === $b) {
                            continue;
                        }
                        if ($ok(static fn ($i) => ($va = $val($i, $a)) !== null && ($vb = $val($i, $b)) !== null ? $va - $vb : null)) {
                            $found = '=' . $L($a) . '{r}-' . $L($b) . '{r}';
                            break 2;
                        }
                        if ($ok(static fn ($i) => ($va = $val($i, $a)) !== null && ($vb = $val($i, $b)) ? $va / $vb : null)) {
                            $found = '=IFERROR(' . $L($a) . '{r}/' . $L($b) . '{r},0)';
                            break 2;
                        }
                    }
                }
            }
            if ($found) {
                $out[$t] = $found;
            }
        }

        return $out;
    }

    /* ------------------------------------------------------------------ rendering */

    private function render(array $wb, string $path): void
    {
        [, [$p, $dark, $soft, $ink, $muted, $series]] = Presentation::palette($wb['theme'], $wb['title'] . ' ' . $wb['subtitle'], 'biru');
        $this->t = ['p' => $p, 'dark' => $dark, 'soft' => $soft, 'ink' => $ink, 'muted' => $muted, 'series' => $series, 'line' => 'D9DEE8', 'band' => self::mix($soft, 'FFFFFF', 0.5)];

        $book = new Spreadsheet();
        $book->getProperties()->setTitle($wb['title'])->setCreator(Util::appName())->setLastModifiedBy(Util::appName())->setCompany(Util::appName());
        $book->getDefaultStyle()->getFont()->setName(self::FONT)->setSize(11);
        $book->removeSheetByIndex(0);

        // Nama sheet unik & aman, lalu posisi tabel pertama tiap sheet (untuk rumus antar-sheet).
        $used = [];
        foreach ($wb['sheets'] as $i => $s) {
            $name = trim(mb_substr(preg_replace('/[\\\\\/?*\[\]:\']/u', ' ', $s['name']) ?: 'Sheet', 0, 31)) ?: 'Sheet';
            $final = $name;
            for ($n = 2; isset($used[mb_strtolower($final)]); $n++) {
                $final = mb_substr($name, 0, 27) . ' ' . $n;
            }
            $used[mb_strtolower($final)] = true;
            $wb['sheets'][$i]['final'] = $final;
            $this->layout[mb_strtolower($final)] = 0;
            $this->layout[mb_strtolower($s['name'])] = 0;
            $row = 4;
            foreach ($s['blocks'] as $b) {
                if ($b['type'] === 'table') {
                    $this->layout[mb_strtolower($final)] = $this->layout[mb_strtolower($s['name'])] = $row + ($b['caption'] ? 1 : 0) - 1;
                    break;
                }
                $row += count($b['lines']) + 1;
            }
        }
        foreach ($wb['sheets'] as $i => $s) {
            $sheet = $book->createSheet();
            $sheet->setTitle($s['final']);
            $this->sheet($sheet, $s, $wb, $i);
        }
        $book->setActiveSheetIndex(0);
        $writer = new Xlsx($book);
        $writer->setIncludeCharts(true);
        try {
            $writer->save($path);
        } catch (\Throwable $e) {
            log_message('warning', '[xlsx] pra-hitung rumus gagal, disimpan tanpa cache: {e}', ['e' => $e->getMessage()]);
            $writer->setPreCalculateFormulas(false);
            $writer->save($path);
        }
    }

    private function sheet(Worksheet $sheet, array $s, array $wb, int $index): void
    {
        $t = $this->t;
        $sheet->setShowGridlines(false);
        $sheet->getTabColor()->setRGB($index === 0 ? $t['p'] : $t['series'][$index % count($t['series'])]);
        $widths = [];
        $maxCols = 1;
        foreach ($s['blocks'] as $b) {
            if ($b['type'] === 'table') {
                $maxCols = max($maxCols, count($b['rows'][0]));
            }
        }
        $span = max($maxCols, 6);
        $lastSpan = Coordinate::stringFromColumnIndex($span);

        // Judul
        $sheet->setCellValue('A1', $s['name'] !== '' ? $s['name'] : $wb['title']);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB($t['dark']);
        $sub = array_filter([mb_strtolower($s['name']) !== mb_strtolower($wb['title']) ? $wb['title'] : '', $wb['subtitle'], 'Dibuat ' . self::dateId()]);
        $sheet->setCellValueExplicit('A2', implode('  ·  ', $sub), DataType::TYPE_STRING);
        $sheet->getStyle('A2')->getFont()->setSize(10)->getColor()->setRGB($t['muted']);
        $sheet->getRowDimension(1)->setRowHeight(26);
        $sheet->getStyle('A3:' . $lastSpan . '3')->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB($t['p']);
        $sheet->getStyle('A2:' . $lastSpan . '2')->getBorders()->getBottom()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB($t['p']);
        $sheet->getRowDimension(3)->setRowHeight(8);

        $row = 4;
        $firstTable = null;
        $chartBottom = 0;
        foreach ($s['blocks'] as $b) {
            if ($b['type'] === 'text') {
                $row = $this->textBlock($sheet, $b, $row, $span);
                continue;
            }
            $row = max($row, $chartBottom);
            $info = $this->table($sheet, $b, $row, $widths);
            $firstTable ??= $info;
            $row = $info['end'] + 2;
            if ($b['chart']) {
                [$row, $bottom] = $this->chart($sheet, $b['chart'], $info, $row, $s['final'], $span);
                $chartBottom = max($chartBottom, $bottom);
            }
        }

        foreach ($widths as $c => $w) {
            $sheet->getColumnDimensionByColumn($c + 1)->setWidth($w);
        }
        for ($c = count($widths) + 1; $c <= $span; $c++) {
            $sheet->getColumnDimensionByColumn($c)->setWidth(14);
        }
        if ($firstTable) {
            $sheet->freezePane('A' . ($firstTable['header'] + 1));
            if ($firstTable['dataRows'] >= 3) {
                $sheet->setAutoFilter('A' . $firstTable['header'] . ':' . $firstTable['lastCol'] . $firstTable['bodyEnd']);
            }
            $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($firstTable['header'], $firstTable['header']);
        }
        $ps = $sheet->getPageSetup();
        $ps->setPaperSize(PageSetup::PAPERSIZE_A4);
        $ps->setOrientation(array_sum($widths) > 95 ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT);
        $ps->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageMargins()->setTop(0.6)->setBottom(0.6)->setLeft(0.5)->setRight(0.5);
        $sheet->getHeaderFooter()->setOddFooter('&L&8' . str_replace('&', '&&', mb_substr($wb['title'], 0, 60)) . '&R&8Halaman &P dari &N');
        $sheet->setSelectedCell('A1');
    }

    private function textBlock(Worksheet $sheet, array $b, int $row, int $span): int
    {
        $t = $this->t;
        $last = Coordinate::stringFromColumnIndex($span);
        $charsPerLine = max(40, $span * 13);
        foreach ($b['lines'] as $line) {
            $line = mb_substr($line, 0, 2000);
            $sheet->setCellValueExplicit('A' . $row, $line, DataType::TYPE_STRING);
            $sheet->mergeCells('A' . $row . ':' . $last . $row);
            $style = $sheet->getStyle('A' . $row);
            $style->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
            $style->getFont()->getColor()->setRGB($b['style'] === 'note' ? $t['muted'] : $t['ink']);
            if ($b['style'] === 'note') {
                $style->getFont()->setItalic(true);
                $sheet->getStyle('A' . $row . ':' . $last . $row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($t['soft']);
                $sheet->getStyle('A' . $row)->getBorders()->getLeft()->setBorderStyle(Border::BORDER_THICK)->getColor()->setRGB($t['p']);
            }
            $lines = max(1, (int) ceil(mb_strlen($line) / $charsPerLine));
            $sheet->getRowDimension($row)->setRowHeight(max(15, $lines * 15 + 2));
            $row++;
        }

        return $row + 1;
    }

    /** Tulis satu tabel mulai baris $row. */
    private function table(Worksheet $sheet, array $b, int $row, array &$widths): array
    {
        $t = $this->t;
        $a = self::analyze($b['rows']);
        $cols = count($a['head']);
        $lastCol = Coordinate::stringFromColumnIndex($cols);
        if ($b['caption']) {
            $sheet->setCellValueExplicit('A' . $row, $b['caption'], DataType::TYPE_STRING);
            $sheet->getStyle('A' . $row)->getFont()->setBold(true)->setSize(12)->getColor()->setRGB($t['dark']);
            $row++;
        }
        $header = $row;
        $offset = $header - 1;
        foreach ($a['head'] as $c => $label) {
            $sheet->setCellValueExplicit([$c + 1, $header], $label, DataType::TYPE_STRING);
        }
        $hs = $sheet->getStyle('A' . $header . ':' . $lastCol . $header);
        $hs->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $hs->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($t['p']);
        $hs->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $sheet->getRowDimension($header)->setRowHeight(22);
        for ($c = 0; $c < $cols; $c++) {
            if ($a['numeric'][$c]) {
                $sheet->getStyle([$c + 1, $header])->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            }
        }

        $body = array_values(array_diff(array_keys($a['rows']), $a['totals']));
        $firstData = $header + 1;
        $bodyRows = array_map(static fn ($i) => $header + 1 + $i, $body);
        $lastBodyRow = $bodyRows ? max($bodyRows) : $header;
        foreach ($a['rows'] as $i => $cells) {
            $r = $header + 1 + $i;
            $isTotal = in_array($i, $a['totals'], true);
            foreach ($cells as $c => $cell) {
                $coord = [$c + 1, $r];
                $fmt = $a['colFmt'][$c];
                if (! $isTotal && isset($a['derived'][$c]) && $cell['v'] !== null && ! $cell['formula']) {
                    // Nilai yang ternyata hasil hitung → rumus hidup.
                    $sheet->setCellValueExplicit($coord, str_replace('{r}', (string) $r, $a['derived'][$c]), DataType::TYPE_FORMULA);
                } elseif ($isTotal && $c > 0 && $a['numeric'][$c] && ! $cell['formula']) {
                    $f = $this->totalFormula($a, $c, $i, $body, $header);
                    if ($f !== null) {
                        $sheet->setCellValueExplicit($coord, $f, DataType::TYPE_FORMULA);
                    } elseif ($cell['v'] !== null && is_numeric($cell['v'])) {
                        $sheet->setCellValueExplicit($coord, $cell['v'], DataType::TYPE_NUMERIC);
                    } elseif ($cell['v'] !== null) {
                        $sheet->setCellValueExplicit($coord, (string) $cell['v'], DataType::TYPE_STRING);
                    }
                } elseif ($cell['formula']) {
                    $sheet->setCellValueExplicit($coord, self::shiftRefs((string) $cell['v'], $offset, $this->layout), DataType::TYPE_FORMULA);
                } elseif ($cell['v'] === null) {
                    continue;
                } elseif ($cell['num']) {
                    $sheet->setCellValueExplicit($coord, $cell['v'], DataType::TYPE_NUMERIC);
                    if ($cell['fmt'] !== $fmt && in_array($cell['fmt'], ['pct', 'pct1', 'date', 'usd', 'eur'], true)) {
                        $sheet->getStyle($coord)->getNumberFormat()->setFormatCode(self::FORMATS[$cell['fmt']]);
                    }
                } else {
                    $sheet->setCellValueExplicit($coord, (string) $cell['v'], DataType::TYPE_STRING);
                }
                if ($cell['bold']) {
                    $sheet->getStyle($coord)->getFont()->setBold(true);
                }
            }
            $range = 'A' . $r . ':' . $lastCol . $r;
            if ($isTotal) {
                $st = $sheet->getStyle($range);
                $st->getFont()->setBold(true)->getColor()->setRGB($t['dark']);
                $st->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($t['soft']);
                $st->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB($t['p']);
                $st->getBorders()->getBottom()->setBorderStyle(Border::BORDER_DOUBLE)->getColor()->setRGB($t['p']);
            } elseif ((array_search($i, $body, true) % 2) === 1) {
                $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($t['band']);
            }
        }
        $end = $header + count($a['rows']);
        // Format & perataan per kolom
        for ($c = 0; $c < $cols; $c++) {
            $L = Coordinate::stringFromColumnIndex($c + 1);
            $fmt = $a['colFmt'][$c];
            if ($end > $header && isset(self::FORMATS[$fmt]) && $fmt !== 'text') {
                $sheet->getStyle($L . $firstData . ':' . $L . $end)->getNumberFormat()->setFormatCode(self::FORMATS[$fmt]);
            }
            if ($a['numeric'][$c]) {
                $sheet->getStyle($L . $firstData . ':' . $L . $end)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            }
        }
        $all = $sheet->getStyle('A' . $header . ':' . $lastCol . $end);
        $all->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB($t['line']);
        $all->getBorders()->getOutline()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB(self::mix($t['p'], 'FFFFFF', 0.45));
        $sheet->getStyle('A' . $firstData . ':' . $lastCol . $end)->getAlignment()->setVertical(Alignment::VERTICAL_TOP);

        // Lebar kolom dari isi (teks panjang dibungkus).
        for ($c = 0; $c < $cols; $c++) {
            $len = mb_strlen($a['head'][$c]) * 1.15 + 4;
            foreach ($a['rows'] as $cells) {
                $cell = $cells[$c];
                if ($cell['v'] === null) {
                    continue;
                }
                $l = match (true) {
                    $cell['formula'] => 12,
                    $cell['num'] && in_array($a['colFmt'][$c], ['idr', 'usd', 'eur'], true) => strlen(number_format(abs((float) $cell['v']))) + 5,
                    $cell['fmt'] === 'date' => 12,
                    $cell['num'] => strlen(number_format(abs((float) $cell['v']), 2)) + 1,
                    default => mb_strlen((string) $cell['v']) * 1.05 + 2,
                };
                $len = max($len, $l);
            }
            $w = (int) ceil(min(55, max(9, $len)));
            if ($len > 55) {
                $L = Coordinate::stringFromColumnIndex($c + 1);
                $sheet->getStyle($L . $firstData . ':' . $L . $end)->getAlignment()->setWrapText(true);
            }
            $widths[$c] = max($widths[$c] ?? 0, $w);
        }

        return ['header' => $header, 'end' => $end, 'bodyEnd' => $lastBodyRow, 'firstData' => $firstData, 'lastCol' => $lastCol, 'cols' => $cols,
            'dataRows' => count($body), 'body' => $bodyRows, 'numeric' => $a['numeric'], 'head' => $a['head'], 'derived' => $a['derived'], 'colFmt' => $a['colFmt']];
    }

    /** Baris Total/Rata-rata: SUM atau AVERAGE dari baris data di atasnya, sesuai nilai yang ditulis AI. */
    private function totalFormula(array $a, int $c, int $i, array $body, int $header): ?string
    {
        $rows = array_values(array_filter($body, static fn ($x) => $x < $i));
        if (! $rows) {
            return null;
        }
        $L = Coordinate::stringFromColumnIndex($c + 1);
        $from = $header + 1 + min($rows);
        $to = $header + 1 + max($rows);
        $range = $L . $from . ':' . $L . $to;
        $label = mb_strtolower((string) ($a['rows'][$i][0]['v'] ?? ''));
        $given = $a['rows'][$i][$c];
        $vals = array_values(array_filter(array_map(static fn ($r) => $a['rows'][$r][$c]['num'] && is_numeric($a['rows'][$r][$c]['v']) ? (float) $a['rows'][$r][$c]['v'] : null, $rows), static fn ($v) => $v !== null));
        $sum = array_sum($vals);
        $avg = $vals ? $sum / count($vals) : 0;
        $isAvgLabel = (bool) preg_match('/rata|average|rerata/u', $label);
        // Harga satuan (masukan perkalian Qty × Harga) tidak dijumlahkan.
        foreach ($a['derived'] as $tpl) {
            if (str_contains($tpl, '*') && preg_match('/\b' . $L . '\{r\}/', $tpl) && in_array($a['colFmt'][$c], ['idr', 'usd', 'eur', 'dec', 'dec1'], true)) {
                return null;
            }
        }
        if (isset($a['derived'][$c]) && str_contains($a['derived'][$c], '/')) {
            // Rasio/persentase total = rasio dari total (mis. serapan total = realisasi total ÷ anggaran total).
            return str_replace('{r}', (string) ($header + 1 + $i), $a['derived'][$c]);
        }
        if ($given['v'] === null || ! is_numeric($given['v'])) {
            // Kolom persen/rasio tidak dijumlahkan kecuali porsi yang totalnya 100%.
            if (in_array($a['colFmt'][$c], ['pct', 'pct1'], true) && abs($sum - 1) > 0.02) {
                return $isAvgLabel ? '=AVERAGE(' . $range . ')' : null;
            }

            return ($isAvgLabel ? '=AVERAGE(' : '=SUM(') . $range . ')';
        }
        $g = (float) $given['v'];
        $tol = static fn ($x) => max(0.01 * abs($x), 0.6);
        if (! $isAvgLabel && abs($g - $sum) <= $tol($sum)) {
            return '=SUM(' . $range . ')';
        }
        if (abs($g - $avg) <= $tol($avg)) {
            return '=AVERAGE(' . $range . ')';
        }
        if (isset($a['derived'][$c])) {
            // Total kolom turunan (mis. margin total = laba total ÷ pendapatan total) memakai rumus baris yang sama.
            return str_replace('{r}', (string) ($header + 1 + $i), $a['derived'][$c]);
        }

        return null;
    }

    /** Grafik Excel asli di kanan tabel (atau di bawahnya bila tabel lebar). */
    /**
     * Kolom yang layak digrafikkan: hasil kali/jumlah menggantikan masukannya (Total, bukan Qty & Harga), selisih & rasio
     * dilewati, persen dibuang bila ada kolom nilai, lalu satu keluarga skala saja (Rupiah tidak dicampur jumlah unit).
     *
     * @return list<int>
     */
    public static function chartSeries(array $info): array
    {
        $cols = array_values(array_filter(range(1, max(1, $info['cols'] - 1)), static fn ($c) => $info['numeric'][$c] ?? false));
        $derived = $info['derived'] ?? [];
        $drop = [];
        foreach ($derived as $t => $tpl) {
            if (str_contains($tpl, '/') || preg_match('/^=[A-Z]+\{r\}-/', $tpl)) {
                $drop[] = $t;   // rasio & selisih
            } else {
                preg_match_all('/([A-Z]{1,3})\{r\}/', $tpl, $m);
                foreach ($m[1] as $L) {
                    $drop[] = Coordinate::columnIndexFromString($L) - 1;   // masukan dari kolom hasil
                }
            }
        }
        $keep = array_values(array_diff($cols, $drop)) ?: $cols;
        $family = static fn ($f) => match (true) {
            in_array($f, ['idr', 'usd', 'eur'], true) => 'money',
            in_array($f, ['pct', 'pct1'], true) => 'pct',
            default => 'num',
        };
        $fmt = $info['colFmt'] ?? [];
        $noPct = array_values(array_filter($keep, static fn ($c) => $family($fmt[$c] ?? 'int') !== 'pct'));
        $keep = $noPct ?: $keep;
        $groups = [];
        foreach ($keep as $c) {
            $groups[$family($fmt[$c] ?? 'int')][] = $c;
        }
        uasort($groups, static fn ($a, $b) => count($b) <=> count($a));

        return array_slice((array) reset($groups), 0, 6);
    }

    /** @return array{0:int, 1:int} baris berikutnya untuk isi lain, baris di bawah grafik */
    private function chart(Worksheet $sheet, array $spec, array $info, int $row, string $sheetName, int $span): array
    {
        $series = self::chartSeries($info);
        if (! $series || $info['dataRows'] < 2) {
            return [$row, 0];
        }
        $kind = $spec['kind'];
        $isPie = in_array($kind, ['pie', 'doughnut'], true);
        if ($isPie) {
            $series = [$series[0]];
        }
        $series = array_slice($series, 0, 6);
        $q = "'" . str_replace("'", "''", $sheetName) . "'";
        $first = $info['firstData'];
        $last = $info['bodyEnd'];
        $cats = [new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, $q . '!$A$' . $first . ':$A$' . $last, null, $last - $first + 1)];
        $labels = [];
        $values = [];
        foreach ($series as $i => $c) {
            $L = Coordinate::stringFromColumnIndex($c + 1);
            $labels[] = new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, $q . '!$' . $L . '$' . $info['header'], null, 1);
            $v = new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_NUMBER, $q . '!$' . $L . '$' . $first . ':$' . $L . '$' . $last, null, $last - $first + 1);
            if (! $isPie) {
                $v->setFillColor($this->t['series'][$i % count($this->t['series'])]);
                if ($kind === 'line') {
                    $v->setLineColorProperties($this->t['series'][$i % count($this->t['series'])]);
                    $v->setLineWidth(28575);
                }
            } else {
                $v->setFillColor(array_slice(array_merge($this->t['series'], $this->t['series']), 0, $last - $first + 1));
            }
            $values[] = $v;
        }
        $type = match ($kind) {
            'line' => DataSeries::TYPE_LINECHART,
            'area' => DataSeries::TYPE_AREACHART,
            'pie' => DataSeries::TYPE_PIECHART,
            'doughnut' => DataSeries::TYPE_DONUTCHART,
            default => DataSeries::TYPE_BARCHART,
        };
        $grouping = match ($kind) {
            'stacked' => DataSeries::GROUPING_STACKED,
            'line', 'area' => DataSeries::GROUPING_STANDARD,
            'pie', 'doughnut' => null,
            default => DataSeries::GROUPING_CLUSTERED,
        };
        $ds = new DataSeries($type, $grouping, range(0, count($values) - 1), $labels, $cats, $values);
        if ($type === DataSeries::TYPE_BARCHART) {
            $ds->setPlotDirection($kind === 'bar' ? DataSeries::DIRECTION_BAR : DataSeries::DIRECTION_COL);
        }
        $layout = new \PhpOffice\PhpSpreadsheet\Chart\Layout();
        if ($isPie) {
            $layout->setShowPercent(true)->setShowVal(false)->setShowCatName(false)->setShowSerName(false)->setShowLeaderLines(true);
        }
        $plot = new PlotArea($layout, [$ds]);
        $yAxis = new \PhpOffice\PhpSpreadsheet\Chart\Axis();
        $f = $info['colFmt'][$series[0]] ?? 'int';
        $yAxis->setAxisNumberProperties(in_array($f, ['pct', 'pct1'], true) ? '0%' : (in_array($f, ['dec', 'dec1'], true) ? '#,##0.0' : '#,##0'));
        $legend = ($isPie || count($values) > 1) ? new Legend($isPie ? Legend::POSITION_RIGHT : Legend::POSITION_BOTTOM, null, false) : null;
        $title = $spec['title'] !== '' ? $spec['title'] : ($isPie || count($values) === 1 ? $info['head'][$series[0]] : implode(' vs ', array_map(static fn ($c) => $info['head'][$c], $series)));
        $chart = new Chart('grafik' . $info['header'], new Title(mb_substr($title, 0, 80)), $legend, $plot, true, DataSeries::EMPTY_AS_GAP, null, null, null, $isPie ? null : $yAxis);
        $wide = $info['cols'] > 5;
        $h = max(16, min(22, $info['dataRows'] + 6));
        if ($wide) {
            $chart->setTopLeftPosition('A' . $row);
            $chart->setBottomRightPosition(Coordinate::stringFromColumnIndex(min(max($span, 7), 10)) . ($row + $h));
            $next = $row + $h + 2;
            $bottom = $next;
        } else {
            $start = Coordinate::stringFromColumnIndex($info['cols'] + 2);
            $chart->setTopLeftPosition($start . $info['header']);
            $chart->setBottomRightPosition(Coordinate::stringFromColumnIndex($info['cols'] + 9) . ($info['header'] + $h));
            $next = $row;   // teks boleh di bawah tabel, grafik ada di kanannya
            $bottom = $info['header'] + $h + 2;
        }
        $sheet->addChart($chart);

        return [$next, $bottom];
    }

    private static function mix(string $a, string $b, float $t): string
    {
        $out = '';
        for ($i = 0; $i < 3; $i++) {
            $x = hexdec(substr($a, $i * 2, 2));
            $y = hexdec(substr($b, $i * 2, 2));
            $out .= sprintf('%02X', (int) round($x + ($y - $x) * $t));
        }

        return $out;
    }

    public static function dateId(): string
    {
        $m = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

        $d = new \DateTimeImmutable('now', new \DateTimeZone(Period::TZ)); // tanggal WIB

        return $d->format('j') . ' ' . $m[(int) $d->format('n') - 1] . ' ' . $d->format('Y');
    }
}
