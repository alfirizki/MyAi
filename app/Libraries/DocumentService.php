<?php

namespace App\Libraries;

use Config\ChatAI;
use Dompdf\Dompdf;
use Dompdf\Options;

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
        - Baris 1: "# Judul presentasi"; baris 2: subjudul singkat (audiens/tanggal/tujuan); baris 3 opsional: "Tema: biru|navy|indigo|hijau|teal|merah|oranye|ungu|pink|emas|cokelat|gelap" dan/atau "Gaya: modern|korporat|ceria|teknologi|alam|elegan". Bila tidak ditulis, warna dan gaya dipilih otomatis sesuai topik (mis. kesehatan → teal/alam, keuangan → biru/korporat, anak → oranye/ceria, teknologi → gelap/teknologi, properti → emas/elegan), jadi tulis hanya bila pengguna meminta warna/gaya tertentu atau ada warna brand. Bila pengguna meminta perpaduan warna, tulis "Warna: warna utama, warna aksen" dengan nama warna atau kode hex (mis. "Warna: biru dongker, kuning" atau "Warna: #0F4C81, #F2A900"); warna pertama untuk judul/grafik, warna kedua untuk aksen; baris berikutnya opsional: "Sumber: asal data" (tampil di kaki setiap slide; boleh juga per slide).
        - Setiap slide diawali "## Judul slide" berupa kesimpulan/insight yang memuat angka (mis. "Realisasi baru 50% dari plan, PKU 1 paling tertinggal"), bukan sekadar topik.
        - Poin biasa: 3–5 baris "- " (maks. 14 kata). Bentuk "- Label: penjelasan" menebalkan label; 3–4 poin seperti ini tampil sebagai kartu.
        - Ringkasan eksekutif/KPI: 2–4 baris "- 38% | Pertumbuhan pendapatan" (nilai | keterangan); tebalkan satu nilai terpenting ("- **Rp598 jt** | Realisasi") agar menjadi kartu sorotan. Boleh diikuti 2–4 baris "- Label: penjelasan" (mis. Distrik/Lokasi/Data) yang tampil sebagai baris rincian.
        - Grafik: tulis "Grafik: kolom|batang|garis|area|pai|donat|tumpuk" lalu tabel Markdown (kolom pertama = kategori, kolom lain = angka tanpa satuan di sel, satuan di judul kolom, mis. "Pendapatan (Rp juta)"). Untuk rencana vs realisasi pakai 2 kolom dengan kolom pertama "Plan/Target/Anggaran" (otomatis abu-abu) dan kolom kedua realisasi (warna utama). Di samping grafik boleh salah satu: tabel kedua (rincian, maks. 6 baris), 2–3 KPI "nilai | keterangan", atau 1–3 poin insight; "- Cara membaca: …" tampil sebagai kotak penjelasan berjudul. Garis untuk tren waktu, donat untuk komposisi (≤6 bagian, total tampil di tengah), batang untuk peringkat, tumpuk untuk komposisi per periode.
        - Linimasa: 3–8 baris "- Q1 2026: kegiatan". Proses/alur: 3–6 baris "- Tahap 1: Nama tahap — penjelasan" (tampil sebagai panah chevron).
        - Diagram: 3–6 baris "- Label: penjelasan" dengan judul berisi kata piramida/hierarki (piramida), corong/funnel (corong), atau siklus/daur (siklus); atau tulis "Layout: piramida|corong|siklus|proses".
        - Rekomendasi/tindak lanjut: 3–6 baris "- Tindakan: penjelasan" dengan judul berisi "rekomendasi", "langkah", "yang perlu", atau "prioritas" (tampil sebagai baris bernomor). Akhiri laporan dengan slide seperti ini.
        - Perbandingan: subjudul "### Sebelum" dan "### Sesudah" (2–3 kolom), masing-masing berisi poin.
        - Tabel data biasa (tanpa "Grafik:") untuk rincian; maksimal 10 baris dan 6 kolom; baris "Total" di akhir bila relevan; kolom "Selisih/Perubahan" ditulis dengan tanda +/− (kenaikan otomatis disorot).
        - Kutipan: > "isi kutipan" — Nama, jabatan.
        - Pembatas bagian untuk deck panjang: "# Nama bagian" di antara slide.
        - Catatan pembicara per slide: "> Catatan: ...".
        - Alur laporan yang baik: ringkasan KPI → grafik + rincian per dimensi → temuan → rekomendasi bernomor. Variasikan pola antar slide (jangan semua poin), satu gagasan per slide, angka harus konsisten antar slide dan masuk akal. Untuk deck non-laporan, akhiri dengan "## Terima kasih" berisi 1 baris ajakan/kontak.
        TXT;

    /** Panduan untuk model: mesin Workbook mengubah pola ini menjadi spreadsheet berformat, berumus, dan bergrafik. */
    public const XLSX_GUIDE = <<<'TXT'
        Keluarkan spreadsheet dalam Markdown (tanpa pengantar). Mesin kami membuat file Excel profesional otomatis: format Rupiah/persen/tanggal, rumus hidup, baris total, filter, header beku, dan grafik.
        - Baris 1: "# Judul workbook"; baris 2 opsional: subjudul singkat; opsional "Tema: biru|hijau|teal|merah|oranye|ungu|indigo|gelap" atau, bila pengguna meminta perpaduan warna, "Warna: biru dongker, kuning" / "Warna: #0F4C81, #F2A900".
        - Setiap sheet diawali "## Nama sheet" (maks. 31 karakter), berisi satu tabel utama. "### Judul tabel" opsional di atas tabel.
        - Tabel: baris header jelas dengan satuan di judul kolom (mis. "Harga (Rp)", "Porsi (%)"). Angka boleh 1.250.000 atau 1250000; persen ditulis 12,5%; tanggal 2026-01-31 atau 31/01/2026. Nomor telepon/rekening ditulis apa adanya.
        - Kolom hasil hitung (Total = Qty × Harga, Sisa = Anggaran − Realisasi, Margin = Laba ÷ Pendapatan) cukup diisi angkanya; mesin mengubahnya menjadi rumus. Rumus juga boleh ditulis langsung, mis. "=B2*C2" atau "=SUM(B2:B6)", dengan anggapan tabel dimulai di sel A1 (header = baris 1). Rumus antar-sheet: "='Nama sheet'!D2".
        - Akhiri tabel angka dengan baris "Total" (atau "Rata-rata") di kolom pertama; nilainya boleh dikosongkan, mesin mengisi SUM/AVERAGE.
        - Untuk grafik, tulis "Grafik: kolom|batang|garis|area|pai|donat|tumpuk" (opsional "— judul") tepat di atas tabelnya.
        - Catatan/asumsi ditulis sebagai paragraf atau "> Catatan: ..." di bawah tabel. Data harus konsisten dan masuk akal.
        TXT;

    /** Panduan untuk model: mesin WordDocument menata Markdown menjadi dokumen Word profesional. */
    public const DOCX_GUIDE = <<<'TXT'
        Tulis dokumen lengkap dalam Markdown tanpa basa-basi pembuka. Mesin kami menatanya otomatis menjadi dokumen Word profesional (judul berwarna, daftar isi untuk dokumen panjang, header/footer bernomor halaman, tabel rapi, grafik).
        - Laporan/proposal/SOP: mulai dengan "# Judul", baris berikutnya subjudul singkat (instansi/tujuan), lalu bagian "## " dan subbagian "### ". Opsional "Tema: biru|hijau|teal|merah|oranye|ungu|indigo|gelap", atau "Warna: warna utama, warna aksen" (nama warna atau kode hex) bila pengguna meminta perpaduan warna.
        - Surat resmi: JANGAN pakai "# "; mulai dari kop/nomor, tiap baris "Nomor: …", "Lampiran: …", "Perihal: …" di baris sendiri, lalu tujuan, salam, isi, "Hormat kami," dan nama penanda tangan **tebal** + jabatan.
        - Gunakan **tebal**, *miring*, daftar bernomor/berpoin (boleh bertingkat), daftar centang "- [ ] tugas", dan tabel Markdown untuk data (baris "Total" di akhir bila relevan).
        - Kotak sorotan: "> [!NOTE] …", "> [!TIP] …", "> [!WARNING] …", "> [!IMPORTANT] …" atau "> **Catatan:** …".
        - Grafik dari data: tulis "Grafik: kolom|batang|garis|area|pai|donat|tumpuk" (opsional "— judul") tepat di atas tabelnya.
        - Pemisah halaman: baris "\newpage". Isi placeholder yang belum diketahui dengan [kurung siku].
        TXT;

    /** Instruksi sistem tambahan agar model menghasilkan konten yang cocok untuk format. */
    public static function instruction(string $format): string
    {
        return match ($format) {
            'pptx' => self::PPTX_GUIDE,
            'xlsx' => self::XLSX_GUIDE,
            'docx' => self::DOCX_GUIDE,
            'pdf' => 'Tulis dokumen lengkap dan rapi dalam Markdown: judul "# ", subjudul "## ", paragraf, daftar, dan tabel bila perlu. Tanpa basa-basi pembuka.',
            'txt' => 'Tulis isi dokumen dalam teks yang rapi. Tanpa basa-basi pembuka.',
            'html' => 'Keluarkan SATU dokumen HTML lengkap yang berdiri sendiri (<!doctype html>, <style> inline, JavaScript vanilla bila perlu, tanpa CDN eksternal) di dalam satu blok ```html. Responsif, aksesibel, siap dipakai.',
            default => '',
        };
    }

    /** @return array{name:string, stored_name:string, mime:string, size:int} */
    /** $colors: permintaan warna dari pesan pengguna (mis. "#1D4ED8, #FACC15"), dipakai DOCX/XLSX/PPTX. */
    public static function generate(string $format, string $markdown, string $title, int $userId = 0, string $colors = ''): array
    {
        Util::raiseMemory(); // PPTX/XLSX dengan grafik & PDF bisa melewati 128 MB
        @set_time_limit(300);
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
            'docx' => WordDocument::build($path, $markdown, $title, $colors),
            'xlsx' => Workbook::build($path, $markdown, $title, $colors),
            'pptx' => Presentation::build($path, $markdown, $title, $colors),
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
            . htmlspecialchars(\App\Libraries\Util::appName() . ' · ' . \App\Libraries\Period::wib(\App\Libraries\Util::now()), ENT_QUOTES, 'UTF-8') . '</div>'
            . Markdown::toHtml($md) . '</body></html>';
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->addInfo('Title', $title);
        $dompdf->render();
        file_put_contents($path, $dompdf->output());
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
}
