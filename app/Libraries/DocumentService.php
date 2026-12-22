<?php

namespace App\Libraries;

use Config\ChatAI;
use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpPresentation\PhpPresentation;
use PhpOffice\PhpPresentation\IOFactory as PresentationIO;
use PhpOffice\PhpPresentation\Style\Alignment as PAlign;
use PhpOffice\PhpPresentation\Style\Color as PColor;
use PhpOffice\PhpPresentation\Style\Fill as PFill;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\IOFactory as WordIO;

/** Membuat file TXT, PDF, DOCX, XLSX, PPTX dari jawaban Markdown model. */
final class DocumentService
{
    public const FORMATS = ['txt' => 'text/plain; charset=utf-8', 'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'html' => 'text/html; charset=utf-8'];

    /** Instruksi sistem tambahan agar model menghasilkan konten yang cocok untuk format. */
    public static function instruction(string $format): string
    {
        return match ($format) {
            'pptx' => 'Keluarkan isi presentasi dalam Markdown: "# Judul presentasi" lalu setiap slide diawali "## Judul slide" diikuti 3–6 poin "- " (maks. 12 kata per poin) atau satu tabel Markdown untuk data. Tambahkan catatan pembicara per slide dengan baris "> Catatan: ...". Akhiri dengan slide "## Terima kasih". Jangan menulis pengantar di luar slide.',
            'xlsx' => 'Keluarkan data dalam satu atau beberapa tabel Markdown (baris header + baris data). Beri judul "## Nama sheet" di atas setiap tabel. Angka tanpa pemisah ribuan.',
            'docx', 'pdf' => 'Tulis dokumen lengkap dan rapi dalam Markdown: judul "# ", subjudul "## ", paragraf, daftar, dan tabel bila perlu. Tanpa basa-basi pembuka.',
            'txt' => 'Tulis isi dokumen dalam teks yang rapi. Tanpa basa-basi pembuka.',
            'html' => 'Keluarkan SATU dokumen HTML lengkap yang berdiri sendiri (<!doctype html>, <style> inline, JavaScript vanilla bila perlu, tanpa CDN eksternal) di dalam satu blok ```html. Responsif, aksesibel, siap dipakai.',
            default => '',
        };
    }

    /** @return array{name:string, stored_name:string, mime:string, size:int} */
    public static function generate(string $format, string $markdown, string $title, int $userId = 0): array
    {
        if (! isset(self::FORMATS[$format])) {
            throw new ApiException('Format dokumen tidak didukung.', 422);
        }
        // Disimpan di folder pribadi akun (u0 = dokumen sistem, mis. uji mandiri).
        $dir = UserStorage::dir($userId, 'documents');
        $stored = Util::token(20) . '.' . $format;
        $path = $dir . DIRECTORY_SEPARATOR . $stored;
        $title = Markdown::plain(Util::title($title, 120)) ?: 'Dokumen';
        match ($format) {
            'txt'  => file_put_contents($path, self::toText($markdown)),
            'html' => file_put_contents($path, self::html($markdown, $title)),
            'pdf'  => self::pdf($path, $markdown, $title),
            'docx' => self::docx($path, $markdown, $title),
            'xlsx' => self::xlsx($path, $markdown, $title),
            'pptx' => self::pptx($path, $markdown, $title),
        };
        chmod($path, 0640);

        return ['name' => 'dokumen.' . $format, 'stored_name' => $stored, 'mime' => self::FORMATS[$format], 'size' => (int) filesize($path)];
    }

    private static function toText(string $md): string
    {
        $out = [];
        foreach (Markdown::blocks($md) as $b) {
            $out[] = match ($b['type']) {
                'heading' => mb_strtoupper(Markdown::plain($b['text'])),
                'list'    => implode("\n", array_map(static fn ($it, $i) => str_repeat('  ', $it['depth']) . ($b['ordered'] ? ($i + 1) . '. ' : '• ') . Markdown::plain($it['text']), $b['items'], array_keys($b['items']))),
                'table'   => implode("\n", array_map(static fn ($r) => implode(' | ', array_map([Markdown::class, 'plain'], $r)), $b['rows'])),
                'code'    => $b['text'],
                'hr'      => str_repeat('-', 40),
                default   => Markdown::plain($b['text'] ?? ''),
            };
        }

        return implode("\n\n", $out) . "\n";
    }

    private static function pdf(string $path, string $md, string $title): void
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->setChroot([dirname($path)]);
        $dompdf = new Dompdf($options);
        $css = 'body{font-family:"DejaVu Sans",sans-serif;font-size:11pt;line-height:1.5;color:#1f2433;margin:24px}h1,h2,h3,h4{color:#2a1f9e;margin:16px 0 6px}h1{font-size:20pt}h2{font-size:15pt}h3{font-size:12.5pt}'
            . 'table{border-collapse:collapse;width:100%;margin:8px 0}th,td{border:1px solid #cfd4e2;padding:5px 7px;font-size:10pt;text-align:left}th{background:#eef0f8}'
            . 'pre{background:#f3f4f8;padding:8px;font-size:9pt;white-space:pre-wrap}code{font-family:"DejaVu Sans Mono",monospace}blockquote{border-left:3px solid #5b4ff5;margin:6px 0;padding:2px 10px;color:#4a5272}'
            . '.meta{color:#7a819c;font-size:9pt;border-bottom:1px solid #e3e6ef;padding-bottom:6px;margin-bottom:12px}';
        $html = '<!doctype html><html><head><meta charset="utf-8"><style>' . $css . '</style></head><body><div class="meta">'
            . htmlspecialchars(\App\Libraries\Util::appName() . ' · ' . gmdate('d M Y H:i') . ' UTC', ENT_QUOTES, 'UTF-8') . '</div>'
            . Markdown::toHtml($md) . '</body></html>';
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->addInfo('Title', $title);
        $dompdf->render();
        file_put_contents($path, $dompdf->output());
    }

    private static function docx(string $path, string $md, string $title): void
    {
        $word = new PhpWord();
        $word->getDocInfo()->setTitle($title)->setCreator(\App\Libraries\Util::appName());
        $word->setDefaultFontName('Calibri');
        $word->setDefaultFontSize(11);
        foreach ([1 => 20, 2 => 16, 3 => 13, 4 => 12] as $level => $size) {
            $word->addTitleStyle($level, ['size' => $size, 'bold' => true, 'color' => '2A1F9E'], ['spaceBefore' => 240, 'spaceAfter' => 120]);
        }
        $word->addTableStyle('md', ['borderSize' => 6, 'borderColor' => 'CFD4E2', 'cellMargin' => 80], ['bgColor' => 'EEF0F8']);
        $section = $word->addSection();
        foreach (Markdown::blocks($md) as $b) {
            switch ($b['type']) {
                case 'heading':
                    $section->addTitle(Markdown::plain($b['text']), min(4, $b['level']));
                    break;
                case 'list':
                    foreach ($b['items'] as $it) {
                        $section->addListItem(Markdown::plain($it['text']), $it['depth'], null, $b['ordered'] ? ['listType' => \PhpOffice\PhpWord\Style\ListItem::TYPE_NUMBER] : null);
                    }
                    break;
                case 'table':
                    $table = $section->addTable('md');
                    foreach ($b['rows'] as $r => $cells) {
                        $table->addRow();
                        foreach ($cells as $c) {
                            $table->addCell(2400)->addText(Markdown::plain($c), $r === 0 ? ['bold' => true] : []);
                        }
                    }
                    $section->addTextBreak();
                    break;
                case 'code':
                    foreach (explode("\n", $b['text']) as $l) {
                        $section->addText($l === '' ? ' ' : $l, ['name' => 'Consolas', 'size' => 9.5], ['spaceAfter' => 0]);
                    }
                    break;
                case 'hr':
                    $section->addTextBreak();
                    break;
                case 'quote':
                    $section->addText(Markdown::plain($b['text']), ['italic' => true, 'color' => '4A5272'], ['indentation' => ['left' => 400]]);
                    break;
                default:
                    foreach (explode("\n", $b['text']) as $l) {
                        self::richParagraph($section, $l);
                    }
            }
        }
        WordIO::createWriter($word, 'Word2007')->save($path);
    }

    /** Paragraf DOCX dengan dukungan **tebal**. */
    private static function richParagraph($section, string $line): void
    {
        $run = $section->addTextRun(['spaceAfter' => 120]);
        foreach (preg_split('/(\*\*[^*]+\*\*)/', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $bold = str_starts_with($part, '**') && str_ends_with($part, '**');
            $run->addText(Markdown::plain($bold ? substr($part, 2, -2) : $part), $bold ? ['bold' => true] : []);
        }
    }

    private static function cellValue(string $raw): string|float|int
    {
        $v = Markdown::plain(trim($raw));
        if (preg_match('/^-?\d{1,15}$/', $v)) {
            return (int) $v;
        }
        if (preg_match('/^-?\d+[.,]\d+$/', $v)) {
            return (float) str_replace(',', '.', $v);
        }
        // Cegah formula/CSV injection.
        return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
    }

    private static function xlsx(string $path, string $md, string $title): void
    {
        $book = new Spreadsheet();
        $book->getProperties()->setTitle($title)->setCreator(\App\Libraries\Util::appName());
        $book->removeSheetByIndex(0);
        $pendingName = null;
        $used = [];
        $makeSheet = static function (string $name) use ($book, &$used) {
            $name = mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', Markdown::plain($name)) ?: 'Sheet', 0, 28);
            $base = trim($name) ?: 'Sheet';
            $final = $base;
            for ($i = 2; isset($used[mb_strtolower($final)]); $i++) {
                $final = mb_substr($base, 0, 25) . ' ' . $i;
            }
            $used[mb_strtolower($final)] = true;
            $sheet = $book->createSheet();
            $sheet->setTitle($final);

            return $sheet;
        };
        $notes = [];
        foreach (Markdown::blocks($md) as $b) {
            if ($b['type'] === 'heading') {
                $pendingName = $b['text'];
                continue;
            }
            if ($b['type'] === 'table') {
                $sheet = $makeSheet($pendingName ?? 'Tabel ' . (count($used) + 1));
                $pendingName = null;
                foreach ($b['rows'] as $r => $cells) {
                    foreach (array_values($cells) as $c => $cell) {
                        $sheet->setCellValue([$c + 1, $r + 1], $r === 0 ? Markdown::plain($cell) : self::cellValue($cell));
                    }
                }
                $cols = count($b['rows'][0]);
                $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($cols);
                $sheet->getStyle('A1:' . $last . '1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
                $sheet->getStyle('A1:' . $last . '1')->getFill()->setFillType('solid')->getStartColor()->setRGB('5B4FF5');
                $sheet->freezePane('A2');
                $sheet->setAutoFilter('A1:' . $last . count($b['rows']));
                for ($c = 1; $c <= $cols; $c++) {
                    $sheet->getColumnDimensionByColumn($c)->setAutoSize(true);
                }
            } else {
                $notes[] = Markdown::plain($b['text'] ?? implode("\n", array_column($b['items'] ?? [], 'text')));
            }
        }
        if (! $used || array_filter($notes)) {
            $sheet = $makeSheet($used ? 'Catatan' : 'Dokumen');
            $row = 1;
            foreach (array_filter($notes) as $note) {
                foreach (explode("\n", $note) as $line) {
                    $sheet->setCellValue([1, $row++], self::cellValue($line));
                }
            }
            $sheet->getColumnDimension('A')->setWidth(100);
        }
        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
    }

    /** HTML mandiri: pakai blok ```html dari jawaban bila ada; selain itu render Markdown dengan gaya bawaan. */
    private static function html(string $md, string $title): string
    {
        if (preg_match('/```html\s*\n(.*?)```/is', $md, $m) && stripos($m[1], '<html') !== false) {
            return trim($m[1]) . "\n";
        }
        if (preg_match('/```html\s*\n(.*?)```/is', $md, $m)) {
            $body = $m[1];
        } else {
            $body = Markdown::toHtml($md);
        }
        $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');

        return "<!doctype html>\n<html lang=\"id\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">\n<title>{$t}</title>\n<style>"
            . ':root{color-scheme:light dark;--fg:#151a2d;--bg:#fff;--muted:#5b6280;--line:#e3e5ef;--accent:#5b4ff5}@media(prefers-color-scheme:dark){:root{--fg:#e8eaf4;--bg:#10131f;--muted:#a1a7c2;--line:#2a2f45}}'
            . 'body{font:16px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--fg);background:var(--bg);max-width:860px;margin:0 auto;padding:40px 22px}'
            . 'h1,h2,h3{line-height:1.25}h1{font-size:2rem}table{border-collapse:collapse;width:100%}th,td{border:1px solid var(--line);padding:8px 10px;text-align:left}'
            . 'pre{background:#0f1222;color:#e8eaf4;padding:14px;border-radius:10px;overflow:auto}code{font-family:ui-monospace,Menlo,monospace}blockquote{border-left:3px solid var(--accent);margin:0;padding:4px 14px;color:var(--muted)}'
            . "</style>\n</head>\n<body>\n{$body}\n</body>\n</html>\n";
    }

    private static function pptx(string $path, string $md, string $title): void
    {
        $blocks = Markdown::blocks($md);
        $deckTitle = $title;
        $deckSub = '';
        $slides = [];
        $current = null;
        foreach ($blocks as $b) {
            if ($b['type'] === 'heading' && $b['level'] === 1 && ! $slides && ! $current) {
                $deckTitle = Markdown::plain($b['text']);
                continue;
            }
            if ($b['type'] === 'heading') {
                if ($current) {
                    $slides[] = $current;
                }
                $current = ['title' => Markdown::plain($b['text']), 'lines' => [], 'table' => null, 'notes' => []];
                continue;
            }
            if (! $current && ! $slides && $b['type'] === 'paragraph' && $deckSub === '') {
                $deckSub = mb_substr(Markdown::plain($b['text']), 0, 160);
                continue;
            }
            $current ??= ['title' => $deckTitle, 'lines' => [], 'table' => null, 'notes' => []];
            if ($b['type'] === 'quote' && preg_match('/^\s*(catatan|notes?)\s*:\s*(.*)$/is', Markdown::plain($b['text']), $m)) {
                $current['notes'][] = trim($m[2]);
                continue;
            }
            if ($b['type'] === 'table' && ! $current['table']) {
                $current['table'] = array_map(static fn ($r) => array_map([Markdown::class, 'plain'], $r), $b['rows']);
                continue;
            }
            $lines = match ($b['type']) {
                'list'  => array_map(static fn ($it) => Markdown::plain($it['text']), $b['items']),
                'table' => array_map(static fn ($r) => implode(' · ', array_map([Markdown::class, 'plain'], $r)), $b['rows']),
                'hr', 'code' => [],
                default => array_filter(array_map([Markdown::class, 'plain'], explode("\n", $b['text']))),
            };
            array_push($current['lines'], ...$lines);
        }
        if ($current) {
            $slides[] = $current;
        }
        // Pecah slide yang terlalu padat menjadi lanjutan.
        $final = [];
        foreach ($slides as $s) {
            $chunks = $s['lines'] ? array_chunk(array_values($s['lines']), 7) : [[]];
            foreach ($chunks as $i => $chunk) {
                $final[] = ['title' => $s['title'] . ($i ? ' (lanjutan)' : ''), 'lines' => $chunk, 'table' => $i ? null : $s['table'], 'notes' => $i ? [] : $s['notes']];
            }
        }

        $accent = 'FF5B4FF5';
        $ink = 'FF151A2D';
        $deck = new PhpPresentation();
        $deck->getDocumentProperties()->setTitle($deckTitle)->setCreator(\App\Libraries\Util::appName());
        $deck->getLayout()->setDocumentLayout(\PhpOffice\PhpPresentation\DocumentLayout::LAYOUT_SCREEN_16X9);
        $w = 960;
        $hgt = 540;

        $cover = $deck->getActiveSlide();
        $cover->setBackground((new \PhpOffice\PhpPresentation\Slide\Background\Color())->setColor(new PColor('FF1E1B4B')));
        $stripe = $cover->createRichTextShape()->setHeight($hgt)->setWidth(14)->setOffsetX(0)->setOffsetY(0);
        $stripe->getFill()->setFillType(PFill::FILL_SOLID)->setStartColor(new PColor($accent));
        $shape = $cover->createRichTextShape()->setHeight(170)->setWidth($w - 140)->setOffsetX(70)->setOffsetY(150);
        $shape->getActiveParagraph()->getAlignment()->setHorizontal(PAlign::HORIZONTAL_LEFT);
        $shape->createTextRun(mb_substr($deckTitle, 0, 120))->getFont()->setBold(true)->setSize(40)->setColor(new PColor('FFFFFFFF'));
        $sub = $cover->createRichTextShape()->setHeight(70)->setWidth($w - 140)->setOffsetX(70)->setOffsetY(330);
        $sub->createTextRun($deckSub !== '' ? $deckSub : \App\Libraries\Util::appName() . ' · ' . gmdate('d M Y'))->getFont()->setSize(18)->setColor(new PColor('FFC7C2FF'));

        $total = count(array_slice($final, 0, 50));
        foreach (array_slice($final, 0, 50) as $n => $s) {
            $slide = $deck->createSlide();
            $closing = (bool) preg_match('/^(terima kasih|thank you|penutup|q&a|tanya jawab)/i', $s['title']);
            if ($closing) {
                $slide->setBackground((new \PhpOffice\PhpPresentation\Slide\Background\Color())->setColor(new PColor('FF1E1B4B')));
                $t = $slide->createRichTextShape()->setHeight(120)->setWidth($w - 140)->setOffsetX(70)->setOffsetY(190);
                $t->getActiveParagraph()->getAlignment()->setHorizontal(PAlign::HORIZONTAL_CENTER);
                $t->createTextRun($s['title'])->getFont()->setBold(true)->setSize(44)->setColor(new PColor('FFFFFFFF'));
                if ($s['lines']) {
                    $t2 = $slide->createRichTextShape()->setHeight(60)->setWidth($w - 140)->setOffsetX(70)->setOffsetY(310);
                    $t2->getActiveParagraph()->getAlignment()->setHorizontal(PAlign::HORIZONTAL_CENTER);
                    $t2->createTextRun(mb_substr(implode(' · ', $s['lines']), 0, 160))->getFont()->setSize(18)->setColor(new PColor('FFC7C2FF'));
                }
            } else {
                $bar = $slide->createRichTextShape()->setHeight($hgt)->setWidth(10)->setOffsetX(0)->setOffsetY(0);
                $bar->getFill()->setFillType(PFill::FILL_SOLID)->setStartColor(new PColor($accent));
                $t = $slide->createRichTextShape()->setHeight(70)->setWidth($w - 110)->setOffsetX(50)->setOffsetY(28);
                $t->createTextRun(mb_substr($s['title'], 0, 90))->getFont()->setBold(true)->setSize(28)->setColor(new PColor($ink));
                $top = 110;
                if ($s['lines']) {
                    $bodyH = $s['table'] ? 150 : $hgt - 170;
                    $body = $slide->createRichTextShape()->setHeight($bodyH)->setWidth($w - 110)->setOffsetX(50)->setOffsetY($top);
                    foreach ($s['lines'] as $idx => $line) {
                        $p = $idx === 0 ? $body->getActiveParagraph() : $body->createParagraph();
                        $p->getBulletStyle()->setBulletType(\PhpOffice\PhpPresentation\Style\Bullet::TYPE_BULLET)->setBulletChar('•')->setBulletColor(new PColor($accent));
                        $p->getAlignment()->setMarginLeft(22)->setIndent(-22);
                        $p->setSpacingAfter(8);
                        $p->createTextRun(mb_substr($line, 0, 220))->getFont()->setSize(count($s['lines']) > 5 || $s['table'] ? 17 : 21)->setColor(new PColor('FF2B3150'));
                    }
                    $top += $bodyH + 10;
                }
                if ($s['table']) {
                    $rows = array_slice($s['table'], 0, 10);
                    $cols = max(1, min(6, max(array_map('count', $rows))));
                    $tbl = $slide->createTableShape($cols)->setWidth($w - 110)->setOffsetX(50)->setOffsetY($top);
                    foreach ($rows as $ri => $r) {
                        $row = $tbl->createRow()->setHeight(36);
                        for ($ci = 0; $ci < $cols; $ci++) {
                            $cell = $row->nextCell();
                            $cell->createTextRun(mb_substr((string) ($r[$ci] ?? ''), 0, 60))->getFont()->setSize(15)->setBold($ri === 0)->setColor(new PColor($ri === 0 ? 'FFFFFFFF' : 'FF2B3150'));
                            $cell->getFill()->setFillType(PFill::FILL_SOLID)->setStartColor(new PColor($ri === 0 ? $accent : ($ri % 2 ? 'FFF4F3FF' : 'FFFFFFFF')));
                        }
                    }
                }
                $num = $slide->createRichTextShape()->setHeight(24)->setWidth(120)->setOffsetX($w - 150)->setOffsetY($hgt - 36);
                $num->getActiveParagraph()->getAlignment()->setHorizontal(PAlign::HORIZONTAL_RIGHT);
                $num->createTextRun(($n + 2) . ' / ' . ($total + 1))->getFont()->setSize(11)->setColor(new PColor('FF8A90AB'));
            }
            if ($s['notes']) {
                $note = $slide->getNote();
                $ns = $note->createRichTextShape()->setHeight(300)->setWidth(600)->setOffsetX(20)->setOffsetY(20);
                $ns->createTextRun(mb_substr(implode("\n", $s['notes']), 0, 2000));
            }
        }
        PresentationIO::createWriter($deck, 'PowerPoint2007')->save($path);
    }
}
