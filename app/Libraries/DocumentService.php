<?php

namespace App\Libraries;

use Config\ChatAI;
use Dompdf\Dompdf;
use Dompdf\Options;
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

    /** Panduan format deck untuk model: mesin Presentation memilih tata letak dari pola ini. */
    public const PPTX_GUIDE = <<<'TXT'
        Keluarkan presentasi dalam Markdown dengan format berikut (tanpa pengantar di luar slide). Mesin kami menata setiap slide secara otomatis menjadi desain profesional berdasarkan pola isinya, jadi pilih pola yang paling cocok untuk tiap slide:
        - Baris 1: "# Judul presentasi"; baris 2: subjudul singkat (audiens/tanggal/tujuan); baris 3 opsional: "Tema: biru|indigo|hijau|teal|merah|oranye|ungu|gelap" sesuai topik.
        - Setiap slide diawali "## Judul slide" berupa kesimpulan/insight (mis. "Penjualan Q4 naik 39%"), bukan sekadar topik.
        - Poin biasa: 3–5 baris "- " (maks. 14 kata). Bentuk "- Label: penjelasan" menebalkan label; 3–4 poin seperti ini tampil sebagai kartu.
        - Angka kunci/KPI: 2–4 baris "- 38% | Pertumbuhan pendapatan" (nilai | keterangan).
        - Grafik: tulis "Grafik: kolom|batang|garis|area|pai|donat|tumpuk" lalu tabel Markdown (kolom pertama = kategori, kolom lain = angka tanpa satuan di sel, satuan di judul kolom, mis. "Pendapatan (Rp juta)"). Boleh tambah 2–3 poin insight di bawah tabel. Gunakan garis untuk tren waktu, pai/donat untuk komposisi (≤6 bagian), batang untuk peringkat, tumpuk untuk komposisi per periode.
        - Linimasa/tahapan: 3–8 baris "- Q1 2026: kegiatan" atau "- Tahap 1: kegiatan".
        - Perbandingan: subjudul "### Sebelum" dan "### Sesudah" (2–3 kolom), masing-masing berisi poin.
        - Tabel data biasa (tanpa "Grafik:") untuk rincian; maksimal 8 baris dan 6 kolom; baris "Total" di akhir bila relevan.
        - Kutipan: > "isi kutipan" — Nama, jabatan.
        - Pembatas bagian untuk deck panjang: "# Nama bagian" di antara slide.
        - Catatan pembicara per slide: "> Catatan: ...".
        - Variasikan pola antar slide (jangan semua poin), satu gagasan per slide, data harus konsisten dan masuk akal. Akhiri dengan "## Terima kasih" berisi 1 baris ajakan/kontak.
        TXT;

    /** Instruksi sistem tambahan agar model menghasilkan konten yang cocok untuk format. */
    public static function instruction(string $format): string
    {
        return match ($format) {
            'pptx' => self::PPTX_GUIDE,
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
        Presentation::build($path, $md, $title);
    }
}
