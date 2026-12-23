<?php

namespace App\Libraries;

use PhpOffice\PhpWord\Element\Header;
use PhpOffice\PhpWord\IOFactory as WordIO;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Shared\Converter;
use PhpOffice\PhpWord\Style\Language;

/**
 * Pembuat DOCX profesional dari Markdown jawaban AI.
 *
 * - Blok judul (judul "# ", subjudul, tanggal) dengan garis aksen warna tema; "Tema: x" memilih warna.
 * - Daftar isi otomatis untuk dokumen panjang (≥ 4 bagian), header judul dokumen & footer "Halaman X dari Y".
 * - Format inline: **tebal**, *miring*, ~~coret~~, `kode`, [tautan](https://...).
 * - Daftar bertingkat (penomoran mulai ulang per daftar), tabel penuh lebar dengan header berulang,
 *   kolom angka rata kanan, baris berselang & baris Total ditebalkan.
 * - Kotak info: "> [!NOTE]/[!TIP]/[!WARNING]/[!IMPORTANT]" atau "> **Catatan:** ..." / Penting / Peringatan / Tips.
 * - Grafik Word asli dari tabel: baris "Grafik: kolom|batang|garis|area|pai|donat|tumpuk" sebelum tabel.
 * - Blok kode berlatar, garis pemisah "---", pemisah halaman "\newpage" / "[halaman baru]".
 */
final class WordDocument
{
    private const FONT = 'Calibri';
    private const WIDTH = 9638;   // lebar isi A4 (twip) dengan margin 2,2 cm

    private const CHART_ALIAS = ['kolom' => 'column', 'column' => 'column', 'batang' => 'bar', 'bar' => 'bar', 'horizontal' => 'bar', 'garis' => 'line', 'line' => 'line',
        'tren' => 'line', 'area' => 'area', 'pai' => 'pie', 'pie' => 'pie', 'lingkaran' => 'pie', 'donat' => 'doughnut', 'doughnut' => 'doughnut', 'donut' => 'doughnut',
        'tumpuk' => 'stacked_column', 'stacked' => 'stacked_column', 'bertumpuk' => 'stacked_column'];

    /** jenis → [label, warna aksen, ikon teks] */
    private const CALLOUTS = [
        'note' => ['Catatan', 'p', 'ℹ'], 'info' => ['Info', 'p', 'ℹ'], 'tip' => ['Tips', '15803D', '✓'], 'important' => ['Penting', '7E22CE', '!'],
        'warning' => ['Peringatan', 'B45309', '⚠'], 'caution' => ['Perhatian', 'B91C1C', '⚠'],
    ];

    private PhpWord $word;
    private array $t = [];
    private int $lists = 0;
    private int $headingShift = 0;
    private array $charts = [];

    /** $colors: permintaan warna dari pesan pengguna (Presentation::colorRequest), mengalahkan "Tema:". */
    public static function build(string $path, string $md, string $title, string $colors = ''): void
    {
        (new self())->render($md, $title, $path, $colors);
    }

    /** Pecah teks berformat Markdown inline menjadi potongan bergaya. @return list<array{0:string,1:array<string,mixed>}> */
    public static function inline(string $text): array
    {
        $out = [];
        $pattern = '/(\*\*\*[^*]+\*\*\*|\*\*[^*]+\*\*|__[^_]+__|~~[^~]+~~|`[^`]+`|\[[^\]]+\]\(https?:\/\/[^)\s]+\)|(?<![\w*])\*(?!\s)[^*\n]+?(?<!\s)\*(?!\w)|(?<![\w_])_(?!\s)[^_\n]+?(?<!\s)_(?![\w_]))/u';
        foreach (preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (preg_match('/^\*\*\*(.+)\*\*\*$/su', $part, $m)) {
                $out[] = [$m[1], ['bold' => true, 'italic' => true]];
            } elseif (preg_match('/^(\*\*|__)(.+)\1$/su', $part, $m)) {
                $out[] = [$m[2], ['bold' => true]];
            } elseif (preg_match('/^~~(.+)~~$/su', $part, $m)) {
                $out[] = [$m[1], ['strike' => true]];
            } elseif (preg_match('/^`(.+)`$/su', $part, $m)) {
                $out[] = [$m[1], ['code' => true]];
            } elseif (preg_match('/^\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)$/u', $part, $m)) {
                $out[] = [$m[1], ['link' => $m[2]]];
            } elseif (preg_match('/^[*_](.+)[*_]$/su', $part, $m) && mb_strlen($part) > 2) {
                $out[] = [$m[1], ['italic' => true]];
            } else {
                $out[] = [$part, []];
            }
        }

        return $out;
    }

    private function render(string $md, string $title, string $path, string $colors = ''): void
    {
        $blocks = Markdown::blocks($md);
        // Opsi dokumen: "Tema: x" (dibuang dari isi).
        $themeWanted = '';
        foreach ($blocks as $i => $b) {
            if ($b['type'] !== 'paragraph') {
                continue;
            }
            $keep = [];
            $found = false;
            foreach (preg_split('/\R/u', $b['text']) as $line) {
                if (! $found && ($v = Presentation::themeLine($line)) !== null) {
                    [$themeWanted, $found] = [$v, true];
                } else {
                    $keep[] = $line;
                }
            }
            if ($found) {
                $rest = trim(implode("\n", $keep));
                if ($rest === '') {
                    unset($blocks[$i]);
                } else {
                    $blocks[$i]['text'] = $rest;
                }
            }
        }
        $blocks = array_values($blocks);
        $docTitle = $title;
        $subtitle = '';
        $hasTitle = false;
        if (($blocks[0]['type'] ?? '') === 'heading' && $blocks[0]['level'] === 1) {
            $docTitle = trim(Markdown::plain($blocks[0]['text']));
            $hasTitle = true;
            array_shift($blocks);
            if (($blocks[0]['type'] ?? '') === 'paragraph' && mb_strlen($blocks[0]['text']) <= 180 && ! str_contains($blocks[0]['text'], "\n")) {
                $subtitle = trim(Markdown::plain($blocks[0]['text']));
                array_shift($blocks);
            }
        }
        $levels = array_map(static fn ($b) => $b['level'], array_filter($blocks, static fn ($b) => $b['type'] === 'heading'));
        $this->headingShift = $levels ? max(0, min($levels) - 1) : 0;   // "##" jadi Heading 1 bila tidak ada "#" lain
        $sections = count(array_filter($blocks, fn ($b) => $b['type'] === 'heading' && $b['level'] - $this->headingShift === 1));
        $words = str_word_count(Markdown::plain($md));

        [, [$p, $dark, $soft, $ink, $muted, $series]] = Presentation::palette($colors !== '' ? $colors : $themeWanted, $docTitle . ' ' . $subtitle, 'biru');
        $this->t = ['p' => $p, 'dark' => $dark, 'soft' => $soft, 'ink' => $ink, 'muted' => $muted, 'series' => $series, 'line' => 'D9DEE8', 'body' => '262B40',
            'band' => self::mix($soft, 'FFFFFF', 0.45)];

        $this->word = $w = new PhpWord();
        $w->getDocInfo()->setTitle($docTitle)->setCreator(Util::appName())->setLastModifiedBy(Util::appName())->setCompany(Util::appName());
        \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled(true);
        $w->getSettings()->setThemeFontLang(new Language('id-ID'));
        $w->setDefaultFontName(self::FONT);
        $w->setDefaultFontSize(11);
        $w->setDefaultParagraphStyle(['spaceAfter' => 140, 'spacing' => 40, 'lineHeight' => 1.2]);
        $w->addFontStyle('body', ['color' => $this->t['body']]);
        foreach ([1 => [16, true, $dark, 360, 120], 2 => [13, true, $p, 280, 80], 3 => [12, true, $dark, 220, 60], 4 => [11, true, $muted, 180, 40]] as $level => [$size, $bold, $color, $before, $after]) {
            $w->addTitleStyle($level, ['name' => self::FONT, 'size' => $size, 'bold' => $bold, 'color' => $color], ['spaceBefore' => $before, 'spaceAfter' => $after, 'keepNext' => true]);
        }

        $section = $w->addSection(['paperSize' => 'A4', 'marginTop' => 1247, 'marginBottom' => 1134, 'marginLeft' => 1247, 'marginRight' => 1247,
            'headerHeight' => 567, 'footerHeight' => 567]);
        // Header judul (tidak di halaman pertama) & footer nomor halaman.
        $section->addHeader(Header::FIRST);
        $head = $section->addHeader();
        $head->addText(self::x(mb_substr($docTitle, 0, 90)), ['size' => 8.5, 'color' => $muted], ['alignment' => 'right', 'spaceAfter' => 0]);
        foreach ([$section->addFooter(), $section->addFooter(Header::FIRST)] as $footer) {
            $footer->addPreserveText('Halaman {PAGE} dari {NUMPAGES}', ['size' => 8.5, 'color' => $muted], ['alignment' => 'center', 'spaceAfter' => 0]);
        }

        if ($hasTitle) {
            $section->addText(self::x($docTitle), ['size' => 24, 'bold' => true, 'color' => $dark], ['spaceAfter' => 60, 'lineHeight' => 1.05]);
            $meta = array_filter([$subtitle, Workbook::dateId()]);
            $section->addText(self::x(implode('  ·  ', $meta)), ['size' => 11, 'color' => $muted], ['spaceAfter' => 80]);
            $this->rule($section, $p, 18, 240);
        }
        if ($sections >= 4 && $words >= 600) {
            $section->addText('Daftar Isi', ['size' => 13, 'bold' => true, 'color' => $dark], ['spaceAfter' => 80]);
            $section->addTOC(['size' => 10.5, 'color' => $this->t['body']], ['tabLeader' => 'dot'], 1, 2);
            $w->getSettings()->setUpdateFields(true);   // Word mengisi nomor halaman daftar isi saat dibuka
            $section->addPageBreak();
        }

        $chart = null;
        foreach ($blocks as $b) {
            switch ($b['type']) {
                case 'heading':
                    $level = max(1, min(4, $b['level'] - $this->headingShift));
                    $section->addTitle(self::x(Markdown::plain($b['text'])), $level);
                    break;
                case 'paragraph':
                    $lines = preg_split('/\R/u', $b['text']) ?: [];
                    $buf = [];
                    foreach ($lines as $line) {
                        $plain = trim(Markdown::plain($line));
                        if (preg_match('/^(?:grafik|chart|diagram)\s*:\s*([\p{L}]+)\s*(?:[—–\-:|]\s*(.+))?$/iu', $plain, $m)) {
                            $chart = ['kind' => self::CHART_ALIAS[mb_strtolower($m[1])] ?? 'column', 'title' => trim($m[2] ?? '')];
                            continue;
                        }
                        if (preg_match('/^(\\\\newpage|\\\\pagebreak|\[halaman baru\]|<!--\s*pagebreak\s*-->)$/iu', trim($line))) {
                            if ($buf) {
                                $this->paragraph($section, $buf);
                                $buf = [];
                            }
                            $section->addPageBreak();
                            continue;
                        }
                        $buf[] = $line;
                    }
                    if ($buf) {
                        $this->paragraph($section, $buf);
                    }
                    break;
                case 'list':
                    $this->listBlock($section, $b);
                    break;
                case 'table':
                    if ($chart) {
                        $this->chart($section, $b['rows'], $chart);
                        $chart = null;
                    }
                    $this->table($section, $b['rows']);
                    break;
                case 'quote':
                    $this->quote($section, $b['text']);
                    break;
                case 'code':
                    $this->code($section, $b['text']);
                    break;
                case 'hr':
                    $this->rule($section, $this->t['line'], 6, 160);
                    break;
            }
        }
        WordIO::createWriter($w, 'Word2007')->save($path);
        $this->colorSeries($path);
    }

    /** PhpWord hanya mewarnai per titik data; beri warna per seri (legenda ikut benar) langsung di XML grafik. */
    private function colorSeries(string $path): void
    {
        if (! array_filter($this->charts)) {
            return;
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return;
        }
        foreach ($this->charts as $i => $spec) {
            $name = 'word/charts/chart' . ($i + 1) . '.xml';
            $xml = $spec ? $zip->getFromName($name) : false;
            if ($xml === false) {
                continue;
            }
            $n = 0;
            $xml = preg_replace_callback('/<c:dLbls>/', function () use (&$n, $spec) {
                $c = $this->t['series'][$n++ % count($this->t['series'])];
                $fill = '<a:solidFill><a:srgbClr val="' . $c . '"/></a:solidFill>';

                return ($spec['line'] ? '<c:spPr><a:ln w="28575" cap="rnd">' . $fill . '</a:ln></c:spPr><c:marker><c:symbol val="circle"/><c:size val="6"/><c:spPr>' . $fill . '</c:spPr></c:marker>'
                    : '<c:spPr>' . $fill . '</c:spPr>') . '<c:dLbls>';
            }, $xml, -1);
            if (is_string($xml)) {
                $zip->addFromString($name, $xml);
            }
        }
        $zip->close();
    }

    /* ------------------------------------------------------------------ blok */

    /** Paragraf; baris "Label: isi" pendek berurutan (mis. Nomor/Lampiran/Perihal surat) dipertahankan per baris. */
    private function paragraph($container, array $lines): void
    {
        $lines = array_values(array_filter(array_map('trim', $lines), static fn ($l) => $l !== ''));
        if (! $lines) {
            return;
        }
        $keepLines = count($lines) > 1 && count(array_filter($lines, static fn ($l) => mb_strlen($l) <= 90)) === count($lines);
        $groups = $keepLines ? array_map(static fn ($l) => [$l], $lines) : [[implode(' ', $lines)]];
        foreach ($groups as $gi => $g) {
            $last = $gi === count($groups) - 1;
            // Salam penutup surat → ruang tanda tangan.
            $closing = $last && preg_match('/^(hormat (kami|saya)|salam( hormat)?|wassalam|teriring salam|best regards|sincerely)\b[^.]{0,30}[,.]?$/iu', trim(Markdown::plain($g[0])));
            $run = $container->addTextRun(['spaceAfter' => $closing ? 1100 : ($keepLines && ! $last ? 0 : 140), 'alignment' => $keepLines || $closing ? 'left' : 'both']);
            $this->runs($run, $g[0]);
        }
    }

    private function runs($run, string $text, array $base = []): void
    {
        foreach (self::inline($text) as [$part, $st]) {
            $font = array_merge(['color' => $this->t['body']], $base);
            if (! empty($st['bold'])) {
                $font['bold'] = true;
                $font['color'] = $base['color'] ?? $this->t['ink'];
            }
            if (! empty($st['italic'])) {
                $font['italic'] = true;
            }
            if (! empty($st['strike'])) {
                $font['strikethrough'] = true;
            }
            if (! empty($st['code'])) {
                $font += ['name' => 'Consolas', 'size' => 9.5];
                $font['bgColor'] = 'F1F3F8';
                $font['color'] = 'B42318';
            }
            $part = str_replace(["\r", "\n"], ' ', $part);
            if (isset($st['link'])) {
                $run->addLink($st['link'], self::x($part), ['color' => $this->t['p'], 'underline' => 'single']);
            } else {
                $run->addText(self::x($part), $font);
            }
        }
    }

    private function listBlock($section, array $b): void
    {
        $name = 'list' . (++$this->lists);
        $levels = [];
        for ($d = 0; $d < 4; $d++) {
            $left = 360 * ($d + 1) + 60;
            $levels[] = $b['ordered']
                ? ['format' => ['decimal', 'lowerLetter', 'lowerRoman', 'decimal'][$d], 'text' => '%' . ($d + 1) . '.', 'left' => $left, 'hanging' => 360, 'tabPos' => $left, 'start' => 1]
                : ['format' => 'bullet', 'text' => ['•', '◦', '▪', '•'][$d], 'left' => $left, 'hanging' => 300, 'tabPos' => $left, 'font' => self::FONT];
        }
        $this->word->addNumberingStyle($name, ['type' => 'multilevel', 'levels' => $levels]);
        foreach ($b['items'] as $i => $it) {
            $last = $i === count($b['items']) - 1;
            $run = $section->addListItemRun(min(3, $it['depth']), $name, ['spaceAfter' => $last ? 160 : 60]);
            $text = trim($it['text']);
            // "- [x] tugas" → kotak centang
            if (preg_match('/^\[( |x|X)\]\s+(.*)$/u', $text, $m)) {
                $run->addText(trim($m[1]) !== '' ? '☑ ' : '☐ ', ['color' => $this->t['p']]);
                $text = $m[2];
            }
            $this->runs($run, $text);
        }
    }

    private function table($section, array $rows): void
    {
        $rows = array_values(array_filter($rows, static fn ($r) => implode('', $r) !== ''));
        if (! $rows) {
            return;
        }
        $t = $this->t;
        $cols = max(array_map('count', $rows));
        $rows = array_map(static fn ($r) => array_pad(array_slice($r, 0, $cols), $cols, ''), $rows);
        $a = Workbook::analyze($rows);
        // Lebar kolom proporsional dengan isi (min. sesuai judul kolom).
        $lens = [];
        for ($c = 0; $c < $cols; $c++) {
            $lens[$c] = max(4, min(14, mb_strlen(Markdown::plain($rows[0][$c])) + 1));
            foreach (array_slice($rows, 1) as $r) {
                $lens[$c] = max($lens[$c], min(42, mb_strlen(Markdown::plain((string) $r[$c])) + 2));
            }
        }
        $sum = array_sum($lens) ?: 1;
        $widths = array_map(static fn ($l) => (int) round(self::WIDTH * $l / $sum), $lens);
        $table = $section->addTable(['width' => 5000, 'unit' => 'pct', 'layout' => 'fixed', 'borderSize' => 4, 'borderColor' => $t['line'], 'cellMarginLeft' => 100,
            'cellMarginRight' => 100, 'cellMarginTop' => 50, 'cellMarginBottom' => 50, 'alignment' => 'center']);
        $bodyIndex = 0;
        foreach ($rows as $r => $cells) {
            $isHead = $r === 0;
            $isTotal = ! $isHead && in_array($r - 1, $a['totals'], true);
            $row = $table->addRow(null, $isHead ? ['tblHeader' => true, 'cantSplit' => true] : ['cantSplit' => true]);
            $bg = $isHead ? $t['p'] : ($isTotal ? $t['soft'] : (($bodyIndex % 2 === 1) ? $t['band'] : null));
            if (! $isHead && ! $isTotal) {
                $bodyIndex++;
            }
            foreach ($cells as $c => $cell) {
                $style = ['valign' => 'center'];
                if ($bg) {
                    $style['bgColor'] = $bg;
                }
                if ($isTotal) {
                    $style['borderTopSize'] = 8;
                    $style['borderTopColor'] = $t['p'];
                }
                $align = $c > 0 && ($a['numeric'][$c] ?? false) ? 'right' : 'left';
                $run = $row->addCell($widths[$c], $style)->addTextRun(['alignment' => $align, 'spaceAfter' => 0, 'lineHeight' => 1.0]);
                $base = $isHead ? ['bold' => true, 'color' => 'FFFFFF', 'size' => 10] : ['size' => 10];
                if ($isTotal) {
                    $base += ['bold' => true, 'color' => $t['dark']];
                }
                $this->runs($run, (string) $cell, $base);
            }
        }
        $section->addText('', [], ['spaceAfter' => 120]);
    }

    private function chart($section, array $rows, array $spec): void
    {
        $data = Presentation::chartData($rows);
        if (! $data) {
            return;
        }
        [$cats, $series] = $data;
        $kind = $spec['kind'];
        $isPie = in_array($kind, ['pie', 'doughnut'], true);
        if ($isPie) {
            $series = array_slice($series, 0, 1, true);
        }
        $names = array_keys($series);
        $style = ['width' => Converter::cmToEmu(16), 'height' => Converter::cmToEmu($isPie ? 7.5 : 8), 'showAxisLabels' => ! $isPie, 'showGridY' => ! $isPie,
            'showLegend' => $isPie || count($series) > 1, 'legendPosition' => $isPie ? 'r' : 'b', 'colors' => $isPie ? $this->t['series'] : [],
            'dataLabelOptions' => ['showVal' => ! $isPie && count($cats) <= 12 && count($series) === 1, 'showCatName' => false, 'showSerName' => false, 'showPercent' => $isPie, 'showLegendKey' => false]];
        // Judul & nama seri ditulis mentah oleh PhpWord → di-escape di sini.
        $xml = static fn (string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
        if ($spec['title'] !== '') {
            $style['title'] = $xml($spec['title']);
        }
        $chart = $section->addChart($kind, $cats, array_values($series[$names[0]]), $style, $xml((string) $names[0]));
        foreach (array_slice($names, 1) as $n) {
            $chart->addSeries($cats, array_values($series[$n]), $xml((string) $n));
        }
        $this->charts[] = $isPie ? null : ['line' => $kind === 'line', 'count' => count($names)];
        $section->addText('', [], ['spaceAfter' => 60]);
    }

    private function quote($section, string $text): void
    {
        $t = $this->t;
        $text = trim($text);
        $kind = null;
        if (preg_match('/^\[!(\w+)\]\s*/u', $text, $m) && isset(self::CALLOUTS[strtolower($m[1])])) {
            $kind = strtolower($m[1]);
            $text = trim(substr($text, strlen($m[0])));
        } elseif (preg_match('/^\*\*(catatan|note|info|tips?|penting|peringatan|perhatian|warning)\s*:?\*\*\s*:?\s*/iu', $text, $m)) {
            $kind = ['catatan' => 'note', 'note' => 'note', 'info' => 'info', 'tip' => 'tip', 'tips' => 'tip', 'penting' => 'important', 'peringatan' => 'warning', 'warning' => 'warning', 'perhatian' => 'caution'][mb_strtolower($m[1])];
            $text = trim(substr($text, strlen($m[0])));
        }
        if ($kind) {
            [$label, $color] = self::CALLOUTS[$kind];
            $color = $color === 'p' ? $t['p'] : $color;
            $table = $section->addTable(['width' => 5000, 'unit' => 'pct', 'cellMarginLeft' => 180, 'cellMarginRight' => 180, 'cellMarginTop' => 100, 'cellMarginBottom' => 100]);
            $cell = $table->addRow()->addCell(self::WIDTH, ['bgColor' => self::mix($color, 'FFFFFF', 0.9), 'borderLeftSize' => 36, 'borderLeftColor' => $color]);
            $cell->addText(self::x($label), ['bold' => true, 'color' => $color, 'size' => 10], ['spaceAfter' => 40]);
            foreach (preg_split('/\R/u', $text) ?: [] as $line) {
                if (trim($line) !== '') {
                    $this->runs($cell->addTextRun(['spaceAfter' => 40]), trim($line), ['size' => 10.5]);
                }
            }
            $section->addText('', [], ['spaceAfter' => 80]);

            return;
        }
        $table = $section->addTable(['width' => 5000, 'unit' => 'pct', 'cellMarginLeft' => 220, 'cellMarginTop' => 60, 'cellMarginBottom' => 60]);
        $cell = $table->addRow()->addCell(self::WIDTH, ['borderLeftSize' => 24, 'borderLeftColor' => $t['p']]);
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (trim($line) !== '') {
                $this->runs($cell->addTextRun(['spaceAfter' => 40]), trim($line), ['italic' => true, 'color' => $t['muted'], 'size' => 11.5]);
            }
        }
        $section->addText('', [], ['spaceAfter' => 80]);
    }

    private function code($section, string $text): void
    {
        $table = $section->addTable(['width' => 5000, 'unit' => 'pct', 'cellMarginLeft' => 160, 'cellMarginRight' => 160, 'cellMarginTop' => 100, 'cellMarginBottom' => 100]);
        $cell = $table->addRow()->addCell(self::WIDTH, ['bgColor' => 'F3F4F8', 'borderSize' => 4, 'borderColor' => 'E3E6EF']);
        foreach (explode("\n", rtrim($text)) as $l) {
            $cell->addText(self::x($l === '' ? ' ' : str_replace("\t", '    ', $l)), ['name' => 'Consolas', 'size' => 9, 'color' => '1F2433'], ['spaceAfter' => 0, 'lineHeight' => 1.0]);
        }
        $section->addText('', [], ['spaceAfter' => 80]);
    }

    /** Garis horizontal (tabel 1 sel dengan garis bawah). */
    private function rule($section, string $color, int $size, int $after): void
    {
        $table = $section->addTable(['width' => 5000, 'unit' => 'pct', 'cellMarginTop' => 0, 'cellMarginBottom' => 0]);
        $table->addRow(60)->addCell(self::WIDTH, ['borderBottomSize' => $size, 'borderBottomColor' => $color])->addText('', ['size' => 2], ['spaceAfter' => 0, 'lineHeight' => 1.0]);
        $section->addText('', ['size' => 4], ['spaceAfter' => $after - 100 > 0 ? $after - 100 : 0, 'lineHeight' => 1.0]);
    }

    private static function x(string $s): string
    {
        // PhpWord menulis teks apa adanya (escaping diaktifkan lewat Settings); buang karakter kontrol yang membuat XML rusak.
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s);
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
}
