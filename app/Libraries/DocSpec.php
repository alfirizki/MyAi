<?php

namespace App\Libraries;

/**
 * Mesin dokumen berbasis spesifikasi JSON ("docspec").
 *
 * AI menulis penjelasan singkat untuk chat + satu blok ```docspec berisi JSON yang menjelaskan dokumen secara
 * eksplisit. Server memvalidasi, merakit (XLSX: SpecWorkbook; DOCX/PPTX: diterjemahkan ke mesin desain
 * WordDocument/Presentation), lalu memeriksa hasilnya (rumus error, slide terlalu padat, tabel terlalu lebar, dst.).
 * Masalah dikirim balik ke AI untuk diperbaiki (maks. beberapa putaran). Tanpa blok yang valid → mesin Markdown lama.
 */
final class DocSpec
{
    public const FORMATS = ['xlsx', 'docx', 'pptx'];

    public static function enabled(string $format): bool
    {
        return in_array($format, self::FORMATS, true) && (bool) Settings::get('office.spec_engine');
    }

    /** Instruksi sistem untuk format yang diminta. */
    public static function instruction(string $format): string
    {
        $common = "\n\n## Cara menyerahkan dokumen (WAJIB, mengalahkan aturan format Markdown di atas)\n"
            . "Tulis 1–3 kalimat penjelasan untuk pengguna (apa isi dokumennya), lalu SATU blok kode berbahasa `docspec` berisi JSON valid yang menjelaskan seluruh dokumen. "
            . "Jangan menulis isi dokumen di luar blok itu. JSON tanpa komentar, tanpa koma di akhir, kutip ganda. Isi harus lengkap dan siap pakai (bukan contoh/placeholder). "
            . "Jangan mengarang data faktual; bila datanya tidak ada, buat struktur/template yang jelas dengan nilai contoh yang ditandai.\n";

        return $common . match ($format) {
            'xlsx' => self::XLSX_GUIDE,
            'docx' => self::DOCX_GUIDE,
            'pptx' => self::PPTX_GUIDE,
            default => '',
        };
    }

    private const XLSX_GUIDE = <<<'TXT'
Skema XLSX:
```docspec
{"format":"xlsx","title":"Judul workbook","theme":"biru",
 "sheets":[{"name":"Ringkasan","title":"Judul di A1","subtitle":"keterangan di A2",
   "tables":[{"id":"jual","at":"A4","title":"Penjualan Q1","header":["Produk","Qty","Harga","Total"],
     "formats":["text","int","idr","idr"],
     "rows":[["Kopi",120,25000,"=B{r}*C{r}"],["Teh",80,18000,"=B{r}*C{r}"]],
     "total":{"label":"Total","cols":{"Qty":"sum","Total":"sum"}}}],
   "cells":[{"ref":"F4","v":"Rata-rata harga","style":"label"},{"ref":"G4","f":"=AVERAGE(C{first:jual}:C{last:jual})","fmt":"idr","style":"kpi"}],
   "merges":["A1:D1"],
   "conditional":[{"range":"D5:D6","when":">","value":2000000,"fill":"DCFCE7","color":"166534"}],
   "validation":[{"range":"E5:E50","list":["Lunas","Belum"]}],
   "charts":[{"type":"column","title":"Total per produk","table":"jual","category":"Produk","values":["Total"],"at":"F7"}],
   "columns":{"A":22},"freeze":"A5"}]}
```
Aturan XLSX:
- Rumus Excel bahasa Inggris dengan koma (SUM, IF, VLOOKUP, XLOOKUP, SUMIFS, IFERROR, …). Di baris tabel pakai {r} = baris ini, {first}/{last} = baris data pertama/terakhir tabel ini, {first:id}/{last:id} = tabel lain. Rujukan antar-sheet: 'Nama Sheet'!B5.
- Semua angka turunan (total, selisih, persen, rata-rata) WAJIB rumus, bukan angka ketikan. Bungkus pembagian dengan IFERROR bila penyebut bisa 0.
- Asumsi/masukan yang bisa diubah pengguna taruh di sel sendiri dengan "style":"input" (biru), lalu dirujuk oleh rumus.
- Angka sebagai number JSON (25000, 0.125 untuk 12,5%), bukan teks "Rp25.000". formats: int, dec, idr, usd, pct, pct1, date (nilai "2026-01-31"), text.
- Tabel tanpa "at" otomatis ditaruh di bawah isi sebelumnya. "total": true = jumlahkan kolom angka otomatis.
- style sel: title, subtitle, header, label, kpi, total, input, note; atau bold, italic, size, color, fill (hex), align, wrap, border.
- Grafik: type column|bar|line|area|pie|doughnut|stacked, dari "table"+"category"+"values" (nama kolom) atau "categories"/"series" rentang sel.
- Satu topik per sheet; sheet ringkasan/dashboard di depan bila datanya banyak.
TXT;

    private const DOCX_GUIDE = <<<'TXT'
Skema DOCX:
```docspec
{"format":"docx","title":"Judul dokumen","subtitle":"Subjudul/instansi","theme":"biru",
 "blocks":[
  {"type":"heading","level":1,"text":"Pendahuluan"},
  {"type":"paragraph","text":"Teks paragraf; boleh **tebal**, *miring*, [tautan](https://contoh.id)."},
  {"type":"bullets","items":["Poin satu",{"text":"Poin dua","items":["Sub poin"]}]},
  {"type":"numbered","items":["Langkah satu","Langkah dua"]},
  {"type":"table","caption":"Tabel 1. Anggaran","header":["Pos","Jumlah (Rp)"],"rows":[["Honor","5.000.000"],["Total","5.000.000"]]},
  {"type":"chart","chart":"kolom","title":"Tren penjualan","header":["Bulan","Penjualan"],"rows":[["Jan","120"],["Feb","150"]]},
  {"type":"callout","kind":"note|tip|important|warning|caution","text":"Isi kotak info"},
  {"type":"quote","text":"Kutipan"},
  {"type":"code","text":"kode"},
  {"type":"pagebreak"},{"type":"divider"}]}
```
Aturan DOCX: heading level 1–3 berurutan (jangan lompat), paragraf padat 2–5 kalimat, tabel maks. 6 kolom, baris "Total" di akhir tabel bila ada angka, kotak callout untuk hal penting. Surat/undangan resmi: pakai paragraph untuk kop, tempat-tanggal, perihal, salam, dan tanda tangan.
TXT;

    private const PPTX_GUIDE = <<<'TXT'
Skema PPTX:
```docspec
{"format":"pptx","title":"Judul deck","subtitle":"Subjudul","theme":"biru","style":"korporat","source":"Sumber data",
 "slides":[
  {"layout":"bullets","title":"Latar belakang","lead":"Kalimat pengantar","items":["Poin singkat","Poin singkat"],"notes":"catatan pembicara"},
  {"layout":"stats","title":"Kinerja 2026","stats":[{"value":"Rp2,1 M","label":"Pendapatan","highlight":true},{"value":"+18%","label":"Pertumbuhan"}],"items":["Penjelasan: satu baris"]},
  {"layout":"chart","title":"Tren penjualan","chart":{"type":"kolom","header":["Bulan","2025","2026"],"rows":[["Jan","10","12"],["Feb","11","15"]]},"items":["Insight singkat"]},
  {"layout":"table","title":"Rincian","table":{"header":["Pos","Plan","Aktual"],"rows":[["A","10","12"]]}},
  {"layout":"timeline","title":"Rencana","steps":[{"when":"Q1 2027","text":"Riset"},{"when":"Q2 2027","text":"Uji coba"}]},
  {"layout":"process","title":"Alur","steps":[{"when":"Tahap 1","text":"Identifikasi"},{"when":"Tahap 2","text":"Analisis"}]},
  {"layout":"columns","title":"Perbandingan","columns":[{"title":"Opsi A","items":["..."]},{"title":"Opsi B","items":["..."]}]},
  {"layout":"cards","title":"Tiga pilar","items":["Judul: penjelasan","Judul: penjelasan","Judul: penjelasan"]},
  {"layout":"actions","title":"Rekomendasi","items":["Aksi: penjelasan","Aksi: penjelasan","Aksi: penjelasan"]},
  {"layout":"quote","title":"Testimoni","quote":"Isi kutipan","author":"Nama"},
  {"layout":"section","title":"Bagian 2"},
  {"layout":"closing","title":"Terima kasih","items":["kontak@contoh.id"]}]}
```
layout lain: pyramid, funnel, cycle, rows (3–6 butir "Label: penjelasan"). Aturan PPTX: 8–14 slide, satu pesan per slide, judul ≤ 60 karakter, maks. 6 butir per slide dan ≤ 110 karakter per butir, angka penting jadi stats/chart, tabel maks. 7 baris × 5 kolom, variasikan layout (jangan semua bullets).
TXT;

    /**
     * Ambil blok docspec dari jawaban. @return array{0:?array,1:string,2:?string} [spec, teks tanpa blok, error JSON]
     */
    public static function extract(string $answer): array
    {
        $re = '/```\s*(docspec|json)\s*\n(.*?)(?:\n```|$)/su';
        if (preg_match_all($re, $answer, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                if ($m[1] === 'json' && ! preg_match('/"(sheets|slides|blocks)"\s*:/', $m[2])) {
                    continue;
                }
                $rest = trim(str_replace($m[0], '', $answer));
                $json = self::decode($m[2]);
                if (! is_array($json)) {
                    return [null, $rest, 'JSON tidak valid (' . json_last_error_msg() . ')' . (str_ends_with(rtrim($answer), '```') ? '' : '; kemungkinan terpotong karena terlalu panjang')];
                }

                return [$json, $rest, null];
            }
        }
        $trim = trim($answer);
        if (str_starts_with($trim, '{') && preg_match('/"(sheets|slides|blocks)"\s*:/', $trim) && is_array($json = self::decode($trim))) {
            return [$json, '', null];
        }

        return [null, $answer, null];
    }

    /** json_decode yang memaafkan koma di akhir dan komentar baris. */
    public static function decode(string $raw): ?array
    {
        $raw = trim($raw);
        $j = json_decode($raw, true);
        if (! is_array($j)) {
            $clean = preg_replace(['/^\s*\/\/.*$/m', '/,\s*([}\]])/'], ['', '$1'], $raw);
            $j = json_decode((string) $clean, true);
        }

        return is_array($j) ? $j : null;
    }

    /**
     * Rakit dokumen dari spesifikasi dan periksa. @return list<string> masalah (kosong = lolos)
     */
    public static function build(string $format, array $spec, string $path, string $title, string $colors = ''): array
    {
        $spec['title'] = trim((string) ($spec['title'] ?? '')) ?: $title;
        $problems = self::lint($format, $spec);
        switch ($format) {
            case 'xlsx':
                return array_merge($problems, SpecWorkbook::build($spec, $path, $colors));
            case 'docx':
                WordDocument::build($path, self::docxMarkdown($spec), $spec['title'], $colors);
                break;
            case 'pptx':
                Presentation::build($path, self::pptxMarkdown($spec), $spec['title'], $colors);
                break;
        }

        return $problems;
    }

    /** Pemeriksaan struktur & kepadatan sebelum dirakit. @return list<string> */
    public static function lint(string $format, array $spec): array
    {
        $p = [];
        $numeric = static fn ($v) => is_int($v) || is_float($v) || (is_string($v) && Presentation::number($v) !== null);
        if ($format === 'pptx') {
            $slides = array_values(array_filter((array) ($spec['slides'] ?? []), 'is_array'));
            if (! $slides) {
                return ['Tidak ada "slides".'];
            }
            if (count($slides) > 30) {
                $p[] = 'Deck terlalu panjang (' . count($slides) . ' slide); ringkas menjadi ≤ 20 slide.';
            }
            foreach ($slides as $i => $s) {
                $n = 'Slide ' . ($i + 1) . ' "' . mb_substr((string) ($s['title'] ?? ''), 0, 40) . '"';
                $layout = (string) ($s['layout'] ?? '');
                $items = array_values((array) ($s['items'] ?? []));
                if (trim((string) ($s['title'] ?? '')) === '') {
                    $p[] = 'Slide ' . ($i + 1) . ' tidak punya judul.';
                }
                if (mb_strlen((string) ($s['title'] ?? '')) > 80) {
                    $p[] = $n . ': judul terlalu panjang (maks. 60 karakter).';
                }
                if (count($items) > 7) {
                    $p[] = $n . ': ' . count($items) . ' butir terlalu padat (maks. 6), pecah jadi 2 slide atau ringkas.';
                }
                foreach ($items as $it) {
                    if (is_string($it) && mb_strlen($it) > 160) {
                        $p[] = $n . ': ada butir ' . mb_strlen($it) . ' karakter (maks. 110), persingkat.';
                        break;
                    }
                }
                if ($layout === 'stats' && (count((array) ($s['stats'] ?? [])) < 2 || count((array) ($s['stats'] ?? [])) > 4)) {
                    $p[] = $n . ': layout stats butuh 2–4 "stats".';
                }
                if ($layout === 'columns' && count((array) ($s['columns'] ?? [])) < 2) {
                    $p[] = $n . ': layout columns butuh minimal 2 "columns".';
                }
                if (in_array($layout, ['timeline', 'process'], true) && count((array) ($s['steps'] ?? [])) < 3) {
                    $p[] = $n . ': layout ' . $layout . ' butuh minimal 3 "steps".';
                }
                if ($layout === 'chart') {
                    $rows = (array) ($s['chart']['rows'] ?? []);
                    $ok = $rows && count(array_filter($rows, static fn ($r) => is_array($r) && count($r) >= 2 && $numeric(array_values($r)[1]))) === count($rows);
                    if (! $ok) {
                        $p[] = $n . ': grafik butuh "chart.rows" berisi label + angka di setiap baris.';
                    }
                }
                $table = $s['table'] ?? null;
                if (is_array($table) && (count((array) ($table['rows'] ?? [])) > 9 || count((array) ($table['header'] ?? [])) > 6)) {
                    $p[] = $n . ': tabel terlalu besar untuk slide (maks. 7 baris × 5 kolom); ringkas atau pecah.';
                }
            }
        } elseif ($format === 'docx') {
            $blocks = array_values(array_filter((array) ($spec['blocks'] ?? []), 'is_array'));
            if (! $blocks) {
                return ['Tidak ada "blocks".'];
            }
            $prev = 0;
            foreach ($blocks as $i => $b) {
                $type = (string) ($b['type'] ?? '');
                if ($type === 'heading') {
                    $lvl = (int) ($b['level'] ?? 1);
                    if ($prev && $lvl > $prev + 1) {
                        $p[] = 'Heading "' . mb_substr((string) ($b['text'] ?? ''), 0, 40) . '" melompat dari level ' . $prev . ' ke ' . $lvl . '.';
                    }
                    $prev = $lvl;
                    if (($blocks[$i + 1]['type'] ?? 'heading') === 'heading' && (int) ($blocks[$i + 1]['level'] ?? 1) <= $lvl) {
                        $p[] = 'Bagian "' . mb_substr((string) ($b['text'] ?? ''), 0, 40) . '" kosong (tidak ada isi sebelum heading berikutnya).';
                    }
                }
                if (in_array($type, ['table', 'chart'], true) && count((array) ($b['header'] ?? [])) > 7) {
                    $p[] = 'Tabel "' . mb_substr((string) ($b['caption'] ?? $b['title'] ?? ''), 0, 40) . '" punya ' . count((array) $b['header']) . ' kolom; maks. 7 agar muat di A4.';
                }
                if ($type === 'chart') {
                    $rows = (array) ($b['rows'] ?? []);
                    if (! $rows || count(array_filter($rows, static fn ($r) => is_array($r) && count($r) >= 2 && $numeric(array_values($r)[1]))) !== count($rows)) {
                        $p[] = 'Grafik "' . mb_substr((string) ($b['title'] ?? ''), 0, 40) . '" butuh baris label + angka.';
                    }
                }
                if (! in_array($type, ['heading', 'paragraph', 'bullets', 'numbered', 'list', 'table', 'chart', 'callout', 'quote', 'code', 'pagebreak', 'divider'], true)) {
                    $p[] = 'Jenis blok "' . mb_substr($type, 0, 20) . '" tidak dikenal.';
                }
            }
        }

        return array_slice($p, 0, 25);
    }

    /* ------------------------------------------------------------------ DOCX → dialek Markdown WordDocument */

    public static function docxMarkdown(array $spec): string
    {
        $md = ['# ' . self::line($spec['title'] ?? 'Dokumen')];
        if (trim((string) ($spec['subtitle'] ?? '')) !== '') {
            $md[] = self::line($spec['subtitle']);
        }
        if (trim((string) ($spec['theme'] ?? '')) !== '') {
            $md[] = 'Tema: ' . self::line($spec['theme']);
        }
        foreach ((array) ($spec['blocks'] ?? []) as $b) {
            if (! is_array($b)) {
                continue;
            }
            $md[] = match ((string) ($b['type'] ?? '')) {
                'heading' => str_repeat('#', max(1, min(3, (int) ($b['level'] ?? 1))) + 1) . ' ' . self::line($b['text'] ?? ''),
                'paragraph' => self::para($b['text'] ?? ''),
                'bullets', 'list' => self::items((array) ($b['items'] ?? []), false),
                'numbered' => self::items((array) ($b['items'] ?? []), true),
                'table' => (trim((string) ($b['caption'] ?? '')) !== '' ? '**' . self::line($b['caption']) . "**\n\n" : '') . self::table($b),
                'chart' => 'Grafik: ' . self::line($b['chart'] ?? 'kolom') . (trim((string) ($b['title'] ?? '')) !== '' ? ' — ' . self::line($b['title']) : '') . "\n\n" . self::table($b),
                'callout' => '> [!' . strtoupper(in_array($b['kind'] ?? '', ['note', 'tip', 'important', 'warning', 'caution', 'info'], true) ? $b['kind'] : 'note') . "]\n" . self::quoted($b['text'] ?? ''),
                'quote' => self::quoted($b['text'] ?? ''),
                'code' => "```\n" . str_replace('```', "'''", (string) ($b['text'] ?? '')) . "\n```",
                'pagebreak' => '[halaman baru]',
                'divider' => '---',
                default => self::para($b['text'] ?? ''),
            };
        }

        return implode("\n\n", array_filter($md, static fn ($x) => trim($x) !== ''));
    }

    /* ------------------------------------------------------------------ PPTX → dialek Markdown Presentation */

    public static function pptxMarkdown(array $spec): string
    {
        $md = ['# ' . self::line($spec['title'] ?? 'Presentasi')];
        foreach (['subtitle' => '', 'theme' => 'Tema: ', 'style' => 'Gaya: ', 'source' => 'Sumber: '] as $k => $prefix) {
            if (trim((string) ($spec[$k] ?? '')) !== '') {
                $md[] = $prefix . self::line($spec[$k]);
            }
        }
        $layoutMap = ['bullets' => 'poin', 'cards' => 'kartu', 'stats' => 'statistik', 'timeline' => 'timeline', 'process' => 'proses', 'columns' => 'perbandingan',
            'quote' => 'kutipan', 'table' => 'tabel', 'chart' => 'grafik', 'pyramid' => 'piramida', 'funnel' => 'corong', 'cycle' => 'siklus', 'actions' => 'aksi', 'rows' => 'baris'];
        foreach ((array) ($spec['slides'] ?? []) as $s) {
            if (! is_array($s)) {
                continue;
            }
            $layout = strtolower((string) ($s['layout'] ?? ''));
            $title = self::line($s['title'] ?? '');
            if ($layout === 'section') {
                $md[] = '# ' . $title;
                continue;
            }
            $out = ['## ' . ($title !== '' ? $title : 'Slide')];
            if (isset($layoutMap[$layout])) {
                $out[] = 'Layout: ' . $layoutMap[$layout];
            }
            if (trim((string) ($s['lead'] ?? '')) !== '') {
                $out[] = self::line($s['lead']);
            }
            $items = [];
            foreach ((array) ($s['stats'] ?? []) as $st) {
                if (is_array($st)) {
                    $v = self::line($st['value'] ?? '');
                    $items[] = '- ' . (! empty($st['highlight']) ? '**' . $v . '**' : $v) . ' | ' . self::line($st['label'] ?? '');
                }
            }
            foreach ((array) ($s['steps'] ?? []) as $st) {
                if (is_array($st)) {
                    $items[] = '- ' . self::line($st['when'] ?? '') . ': ' . self::line($st['text'] ?? '');
                }
            }
            foreach ((array) ($s['items'] ?? []) as $it) {
                if (is_scalar($it) && trim((string) $it) !== '') {
                    $items[] = '- ' . self::line($it);
                }
            }
            if ($items) {
                $out[] = implode("\n", $items);
            }
            foreach ((array) ($s['columns'] ?? []) as $c) {
                if (is_array($c)) {
                    $out[] = '### ' . self::line($c['title'] ?? '') . "\n" . implode("\n", array_map(static fn ($x) => '- ' . self::line($x), array_filter((array) ($c['items'] ?? []), 'is_scalar')));
                }
            }
            if (is_array($s['chart'] ?? null)) {
                $out[] = 'Grafik: ' . self::line($s['chart']['type'] ?? 'kolom');
                $out[] = self::table($s['chart']);
            } elseif (is_array($s['table'] ?? null)) {
                $out[] = self::table($s['table']);
            }
            if (trim((string) ($s['quote'] ?? '')) !== '') {
                $out[] = '> "' . self::line($s['quote']) . '"' . (trim((string) ($s['author'] ?? '')) !== '' ? ' — ' . self::line($s['author']) : '');
            }
            if (trim((string) ($s['source'] ?? '')) !== '') {
                $out[] = 'Sumber: ' . self::line($s['source']);
            }
            if (trim((string) ($s['notes'] ?? '')) !== '') {
                $out[] = '> Catatan: ' . self::line($s['notes']);
            }
            $md[] = implode("\n\n", $out);
        }

        return implode("\n\n", $md);
    }

    /** Ringkasan isi untuk chat bila AI tidak menulis penjelasan. */
    public static function summary(string $format, array $spec): string
    {
        $title = self::line($spec['title'] ?? 'Dokumen');

        return match ($format) {
            'xlsx' => '**' . $title . '** — sheet: ' . implode(', ', array_map(static fn ($s) => self::line($s['name'] ?? ''), array_filter((array) ($spec['sheets'] ?? []), 'is_array'))) . '.',
            'pptx' => '**' . $title . '** — ' . count((array) ($spec['slides'] ?? [])) . ' slide: ' . implode(' · ', array_slice(array_map(static fn ($s) => self::line($s['title'] ?? ''), array_filter((array) ($spec['slides'] ?? []), 'is_array')), 0, 12)) . '.',
            default => '**' . $title . '** — ' . implode(' · ', array_slice(array_map(static fn ($b) => self::line($b['text'] ?? ''), array_filter((array) ($spec['blocks'] ?? []), static fn ($b) => is_array($b) && ($b['type'] ?? '') === 'heading' && (int) ($b['level'] ?? 1) === 1)), 0, 12)) . '.',
        };
    }

    /** Pesan perbaikan untuk AI. */
    public static function repairPrompt(string $format, array $problems): string
    {
        return "Dokumen " . strtoupper($format) . " dari spesifikasi Anda sudah dirakit dan diperiksa otomatis. Ditemukan masalah berikut:\n- "
            . implode("\n- ", array_slice($problems, 0, 25))
            . "\n\nPerbaiki SEMUA masalah itu tanpa mengurangi isi yang sudah benar. Balas HANYA dengan satu blok ```docspec berisi JSON lengkap yang sudah diperbaiki.";
    }

    private static function line(mixed $v): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : ''));
    }

    private static function para(mixed $v): string
    {
        return trim(preg_replace('/\n{3,}/', "\n\n", is_scalar($v) ? (string) $v : '') ?? '');
    }

    private static function quoted(mixed $v): string
    {
        return implode("\n", array_map(static fn ($l) => '> ' . $l, preg_split('/\R/u', self::para($v)) ?: ['']));
    }

    private static function items(array $items, bool $ordered, int $depth = 0): string
    {
        $out = [];
        $n = 0;
        foreach ($items as $it) {
            $text = is_array($it) ? ($it['text'] ?? '') : $it;
            if (! is_scalar($text)) {
                continue;
            }
            $out[] = str_repeat('  ', $depth) . ($ordered ? (++$n) . '. ' : '- ') . self::line($text);
            if (is_array($it) && ! empty($it['items']) && $depth < 2) {
                $out[] = self::items((array) $it['items'], $ordered, $depth + 1);
            }
        }

        return implode("\n", $out);
    }

    private static function table(array $t): string
    {
        $cell = static fn ($v) => str_replace('|', '/', self::line($v));
        $header = array_map($cell, array_values((array) ($t['header'] ?? [])));
        $rows = array_values(array_filter((array) ($t['rows'] ?? []), 'is_array'));
        $w = max(count($header), $rows ? max(array_map('count', $rows)) : 0);
        if ($w === 0) {
            return '';
        }
        $header = array_pad($header, $w, '');
        $lines = ['| ' . implode(' | ', $header) . ' |', '|' . str_repeat(' --- |', $w)];
        foreach ($rows as $r) {
            $lines[] = '| ' . implode(' | ', array_pad(array_map($cell, array_values($r)), $w, '')) . ' |';
        }

        return implode("\n", $lines);
    }
}
