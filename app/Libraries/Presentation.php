<?php

namespace App\Libraries;

use PhpOffice\PhpPresentation\DocumentLayout;
use PhpOffice\PhpPresentation\IOFactory;
use PhpOffice\PhpPresentation\PhpPresentation;
use PhpOffice\PhpPresentation\Shape\AutoShape;
use PhpOffice\PhpPresentation\Shape\Chart\Gridlines;
use PhpOffice\PhpPresentation\Shape\Chart\Legend;
use PhpOffice\PhpPresentation\Shape\Chart\Marker;
use PhpOffice\PhpPresentation\Shape\Chart\Series;
use PhpOffice\PhpPresentation\Shape\Chart\Type\AbstractTypeBar;
use PhpOffice\PhpPresentation\Shape\Chart\Type\Area;
use PhpOffice\PhpPresentation\Shape\Chart\Type\Bar;
use PhpOffice\PhpPresentation\Shape\Chart\Type\Doughnut;
use PhpOffice\PhpPresentation\Shape\Chart\Type\Line;
use PhpOffice\PhpPresentation\Shape\Chart\Type\Pie;
use PhpOffice\PhpPresentation\Shape\RichText;
use PhpOffice\PhpPresentation\Slide;
use PhpOffice\PhpPresentation\Slide\Background\Color as BgColor;
use PhpOffice\PhpPresentation\Style\Alignment;
use PhpOffice\PhpPresentation\Style\Color;
use PhpOffice\PhpPresentation\Style\Fill;
use PhpOffice\PhpPresentation\Style\Font;

/**
 * Pembuat presentasi PPTX profesional dari Markdown jawaban AI.
 *
 * Sintaks (semua opsional kecuali "## Judul slide"):
 *   # Judul deck            baris berikutnya = subjudul;  "Tema: biru" memilih tema warna, "Gaya: korporat" gaya tampilan
 *                           (keduanya ditebak dari topik seluruh deck bila tidak ditulis)
 *   # Bagian baru           heading level 1 di tengah deck = slide pembatas bagian
 *   ## Judul slide
 *   Layout: kartu|poin|statistik|timeline|perbandingan|kutipan|tabel|grafik   (pemaksa tata letak)
 *   Grafik: kolom|batang|garis|area|pai|donat|tumpuk   + tabel Markdown = grafik asli PowerPoint (bisa diedit)
 *   - 45% | Kenaikan penjualan     poin "nilai | keterangan" = kartu statistik (KPI)
 *   - Q1 2026: Riset pasar         poin "waktu: kegiatan" berurutan = timeline
 *   ### Kolom A / ### Kolom B      = perbandingan / beberapa kolom
 *   > "Kutipan" — Nama             = slide kutipan;  "> Catatan: ..." = catatan pembicara
 *
 * Tata letak dipilih otomatis bila "Layout:" tidak ditulis. Ukuran huruf menyesuaikan panjang teks agar tidak meluber.
 */
final class Presentation
{
    public const W = 960;
    public const H = 540;
    private const M = 56;
    private const FONT = 'Calibri';

    /** primary, dark (latar sampul), soft (latar kartu), ink, muted, warna seri grafik */
    public const THEMES = [
        'indigo' => ['5B4FF5', '1E1B4B', 'F1F0FF', '151A2D', '6B7190', ['5B4FF5', '14B8A6', 'F59E0B', 'EC4899', '64748B', '0EA5E9']],
        'biru'   => ['1D4ED8', '0B1B3F', 'EEF3FF', '0F172A', '5B6478', ['1D4ED8', '0EA5E9', 'F59E0B', '10B981', 'A855F7', '64748B']],
        'hijau'  => ['15803D', '0B2A1A', 'ECFDF3', '0F1F17', '5A6B61', ['15803D', '0EA5E9', 'EAB308', 'F97316', '64748B', '14B8A6']],
        'teal'   => ['0F766E', '07302D', 'E9FBF8', '0F1F1E', '58706D', ['0F766E', '6366F1', 'F59E0B', 'E11D48', '64748B', '0EA5E9']],
        'merah'  => ['B91C1C', '3B0A0A', 'FEF1F1', '1F1111', '7A5F5F', ['B91C1C', '334155', 'F59E0B', '0EA5E9', '10B981', 'A855F7']],
        'oranye' => ['EA580C', '2A1406', 'FFF4EC', '1F160F', '7A6A5E', ['EA580C', '0F766E', '6366F1', 'EAB308', '64748B', 'DB2777']],
        'ungu'   => ['7E22CE', '22093A', 'F7F0FF', '1B1124', '6E6280', ['7E22CE', '0EA5E9', 'F59E0B', '10B981', 'E11D48', '64748B']],
        'gelap'  => ['38BDF8', '0B1120', 'EAF6FD', '0F172A', '5B6478', ['0EA5E9', 'F59E0B', '10B981', 'F43F5E', 'A855F7', '64748B']],
        'navy'   => ['1F3A68', '0A1628', 'EEF2F8', '0F172A', '5B6478', ['1F3A68', 'C9A227', '0EA5E9', '64748B', '10B981', 'B91C1C']],
        'pink'   => ['BE185D', '3A0A22', 'FDF0F6', '24111A', '7A5E6B', ['BE185D', '7C3AED', 'F59E0B', '0EA5E9', '64748B', '10B981']],
        'emas'   => ['A16207', '1C1917', 'FBF6E9', '1C1917', '78716C', ['A16207', '1C1917', '0F766E', 'B91C1C', '78716C', '6366F1']],
        'cokelat' => ['92400E', '2A1608', 'FBF3EA', '241A12', '7A6A5E', ['92400E', '15803D', 'D97706', '0F766E', '78716C', 'B91C1C']],
    ];

    /** Gaya tampilan: bentuk sampul/pembatas/penutup, hiasan judul & kaki slide, dan huruf judul besar. */
    public const STYLES = ['modern', 'korporat', 'ceria', 'teknologi', 'alam', 'elegan'];

    private const HEAD_FONT = ['korporat' => 'Georgia', 'elegan' => 'Georgia', 'ceria' => 'Trebuchet MS'];

    /** Lebar relatif huruf judul terhadap Calibri (untuk menghitung ukuran agar tidak meluber). */
    private const HEAD_WIDTH = ['Georgia' => 1.5, 'Trebuchet MS' => 1.15];

    /**
     * Topik → [tema, gaya, pola kata]. Dinilai dari judul/subjudul (bobot 3) dan judul slide + isi (bobot 1);
     * topik dengan skor tertinggi menang, urutan menentukan pemenang bila seri.
     */
    private const TOPICS = [
        'kesehatan' => ['teal', 'alam', 'kesehatan|kesehatan mental|mental health|medis|medical|rumah sakit|hospital|klinik|puskesmas|farmasi|obat\\b|kapsul|dokter|perawat|pasien|penyakit|gizi|nutrisi|stunting|vaksin|imunisasi|donor darah|darah\\b|jantung|diabetes|wellness|kebugaran|bpjs|posyandu|sanitasi|stetoskop'],
        'lingkungan' => ['hijau', 'alam', 'lingkungan|environment|hijau|pertanian|petani|perkebunan|kebun|sawit|hutan|alam\\b|ekologi|keberlanjutan|sustainab|esg|energi terbarukan|surya|iklim|climate|emisi|karbon|sampah|daur ulang|recycle|air bersih|konservasi|peternakan|perikanan|organik'],
        'agama' => ['hijau', 'elegan', 'islam|islami|masjid|ramadan|ramadhan|idul|zakat|wakaf|dakwah|pesantren|syariah|haji|umrah|gereja|natal|ibadah|keagamaan'],
        'pendidikan' => ['ungu', 'modern', 'pendidikan|education|sekolah|kampus|universitas|mahasiswa|siswa|murid|guru|dosen|belajar|pembelajaran|kurikulum|kelas\\b|pelajaran|ujian|skripsi|beasiswa|pelatihan|training|edukasi|e-learning|online learning|literasi'],
        'anak' => ['oranye', 'ceria', 'anak|kids|balita|paud|\\btk\\b|taman kanak|mainan|dongeng|mewarnai|permainan|game edukasi|kreativitas|seni\\b|art\\b|menggambar|kerajinan|hobi\\b|festival|lomba\\b'],
        'kecantikan' => ['pink', 'elegan', 'kecantikan|beauty|kosmetik|skincare|make ?up|salon|spa\\b|fashion|busana|butik|wanita|perempuan|ibu\\b|bunda|kehamilan|pernikahan|wedding|bridal|parfum|hijab'],
        'properti' => ['emas', 'elegan', 'properti|property|real estate|perumahan|rumah\\b|apartemen|hunian|developer|kpr|hotel\\b|resort|mewah|luxury|premium|perhiasan|emas\\b|arsitektur|interior|furnitur|gedung\\b|bangunan|kota\\b'],
        'kuliner' => ['merah', 'modern', 'kuliner|makanan|food|minuman|restoran|resto|rumah makan|warung|catering|katering|resep\\b|masakan|mie\\b|bakso|snack|camilan|frozen food|ukm makanan|umkm kuliner'],
        'kopi' => ['cokelat', 'modern', 'kopi|coffee|kafe|cafe|barista|teh\\b|cokelat|chocolate|roti\\b|bakery|kue\\b|pastry'],
        'wisata' => ['teal', 'alam', 'pariwisata|wisata|tourism|travel|liburan|destinasi|pantai|gunung|budaya|desa wisata|ekowisata|kuliner daerah'],
        'olahraga' => ['merah', 'ceria', 'olahraga|sport|sepak bola|futsal|basket|badminton|lari\\b|marathon|turnamen|atlet|fitness|gym\\b|senam'],
        'teknologi' => ['gelap', 'teknologi', 'teknologi|technology|digital|software|perangkat lunak|aplikasi|\\bapp\\b|\\bit\\b|\\bai\\b|kecerdasan buatan|artificial|machine learning|data science|big data|cloud|siber|cyber|keamanan siber|jaringan|server|api\\b|blockchain|robot|otomasi|iot|internet|startup teknologi|transformasi digital|coding|pemrograman|industri 4|industri 5|metaverse'],
        'industri' => ['gelap', 'teknologi', 'industri|manufaktur|pabrik|produksi massal|mesin\\b|otomotif|pertambangan|tambang\\b|migas|minyak|energi|listrik|konstruksi|k3|keselamatan kerja'],
        'logistik' => ['navy', 'korporat', 'logistik|logistics|rantai pasok|supply chain|gudang|warehouse|distribusi|pengiriman|ekspedisi|transportasi|armada|pelabuhan|ekspor|impor|pengadaan|procurement|inventori|stok barang'],
        'pemasaran' => ['oranye', 'modern', 'pemasaran|marketing|kampanye|campaign|promosi|promo\\b|penjualan|sales|brand\\b|branding|iklan\\b|advertising|media sosial|social media|konten\\b|influencer|outdoor|billboard|retail|toko\\b|e-commerce|pelanggan|customer|market share|go-to-market'],
        'keuangan' => ['biru', 'korporat', 'keuangan|finansial|finance|bank|perbankan|investasi|investor|saham|stock|trading|obligasi|reksa ?dana|akuntansi|audit keuangan|pajak|laba\\b|rugi\\b|neraca|arus kas|cash ?flow|valuasi|kredit\\b|pinjaman|asuransi|fintech|laporan tahunan|annual report|dividen|portofolio|ekonomi'],
        'hukum' => ['navy', 'korporat', 'hukum|legal|regulasi|undang-undang|peraturan|perda|kebijakan publik|pemerintah|pemerintahan|kementerian|dinas |instansi|kepatuhan|compliance|tata kelola|governance|kontrak|perjanjian|notaris|pengadilan|birokrasi|anggaran negara|apbn|apbd'],
        'risiko' => ['merah', 'korporat', 'risiko|risk|krisis|darurat|bencana|mitigasi|insiden|fraud|kecurangan|investigasi|keamanan|security|audit internal|temuan audit'],
        'sdm' => ['indigo', 'modern', 'sdm|sumber daya manusia|human resource|\\bhr\\b|rekrutmen|karyawan|kepegawaian|onboarding|kinerja|kpi karyawan|budaya kerja|organisasi|kepemimpinan|leadership|tim\\b'],
        'startup' => ['indigo', 'teknologi', 'startup|pitch deck|pitch\\b|venture|pendanaan|funding|inovasi|innovation|produk baru|mvp|bisnis model|business model|unicorn'],
    ];

    /** Kata pada judul → tema yang cocok bila "Tema:" tidak ditulis. */
    private const THEME_HINTS = [
        'biru' => 'keuangan|finansial|bank|investasi|laporan tahunan|korporat|perusahaan|teknologi|it |digital|data',
        'hijau' => 'lingkungan|hijau|pertanian|keberlanjutan|sustainab|esg|energi terbarukan|alam',
        'teal' => 'kesehatan|medis|rumah sakit|klinik|farmasi|wellness',
        'oranye' => 'pemasaran|marketing|kampanye|promosi|penjualan|sales|brand|kreatif',
        'merah' => 'risiko|krisis|keamanan|darurat|audit',
        'ungu' => 'pendidikan|sekolah|kampus|pelatihan|training|startup|inovasi',
    ];

    private const LAYOUT_ALIAS = ['proses' => 'process', 'alur' => 'process', 'process' => 'process', 'chevron' => 'process', 'piramida' => 'pyramid', 'pyramid' => 'pyramid',
        'hierarki' => 'pyramid', 'corong' => 'funnel', 'funnel' => 'funnel', 'siklus' => 'cycle', 'cycle' => 'cycle', 'daur' => 'cycle', 'aksi' => 'actions', 'actions' => 'actions',
        'tindakan' => 'actions', 'rekomendasi' => 'actions', 'langkah' => 'actions', 'baris' => 'rows', 'rows' => 'rows', 'ringkasan' => 'rows',
        'kartu' => 'cards', 'cards' => 'cards', 'poin' => 'bullets', 'bullets' => 'bullets', 'statistik' => 'stats', 'stats' => 'stats',
        'kpi' => 'stats', 'angka' => 'stats', 'timeline' => 'timeline', 'linimasa' => 'timeline', 'tahapan' => 'timeline', 'perbandingan' => 'columns',
        'kolom' => 'columns', 'columns' => 'columns', 'kutipan' => 'quote', 'quote' => 'quote', 'tabel' => 'table', 'table' => 'table', 'grafik' => 'chart', 'chart' => 'chart'];

    private const CHART_ALIAS = ['kolom' => 'column', 'column' => 'column', 'batang' => 'bar', 'bar' => 'bar', 'horizontal' => 'bar', 'garis' => 'line', 'line' => 'line',
        'tren' => 'line', 'area' => 'area', 'pai' => 'pie', 'pie' => 'pie', 'lingkaran' => 'pie', 'donat' => 'doughnut', 'doughnut' => 'doughnut', 'donut' => 'doughnut',
        'tumpuk' => 'stacked', 'stacked' => 'stacked', 'bertumpuk' => 'stacked'];

    private array $t;
    private string $deckTitle;
    private string $deckSource = '';
    public string $theme = '';
    private string $source = '';
    private int $page = 0;
    private int $pages = 0;

    /** $colors: permintaan warna dari pesan pengguna (Presentation::colorRequest), mengalahkan "Tema:" di Markdown. */
    public static function build(string $path, string $md, string $title, string $colors = ''): void
    {
        $deck = self::parse($md, $title);
        if ($colors !== '') {
            $deck['theme'] = $colors;
        }
        (new self())->render($deck, $path);
    }

    /* ------------------------------------------------------------------ parsing */

    /** @return array{title:string, subtitle:string, theme:string, slides:list<array>} */
    public static function parse(string $md, string $title): array
    {
        $deck = ['title' => $title, 'subtitle' => '', 'theme' => '', 'style' => '', 'source' => '', 'slides' => []];
        $cur = null;
        $col = null;
        $started = false;
        $push = static function () use (&$cur, &$deck) {
            if ($cur !== null) {
                $deck['slides'][] = $cur;
            }
            $cur = null;
        };
        $new = static fn (string $t, string $kind = 'content') => ['kind' => $kind, 'title' => $t, 'layout' => '', 'chart' => '', 'lead' => [], 'items' => [],
            'table' => null, 'tables' => [], 'columns' => [], 'quote' => null, 'notes' => [], 'source' => ''];

        foreach (Markdown::blocks($md) as $b) {
            $type = $b['type'];
            if ($type === 'heading' && $b['level'] === 1) {
                if (! $started && ! $deck['slides'] && $cur === null) {
                    $deck['title'] = Markdown::plain($b['text']);
                    $started = true;
                    continue;
                }
                $push();
                $deck['slides'][] = $new(Markdown::plain($b['text']), 'section');
                $col = null;
                continue;
            }
            if ($type === 'heading' && $b['level'] === 2) {
                $push();
                $cur = $new(Markdown::plain($b['text']));
                $col = null;
                continue;
            }
            if ($type === 'heading' && $cur !== null) {
                $cur['columns'][] = ['title' => Markdown::plain($b['text']), 'items' => []];
                $col = count($cur['columns']) - 1;
                continue;
            }
            if ($cur === null) {
                // Area sebelum slide pertama: subjudul dan pilihan tema.
                if ($type === 'paragraph') {
                    foreach (preg_split('/\R/', $b['text']) as $line) {
                        $line = trim(Markdown::plain($line));
                        if (($v = self::themeLine($line)) !== null) {
                            $deck['theme'] = $v;
                        } elseif (preg_match('/^(gaya|style)\s*:\s*(\w+)/iu', $line, $m)) {
                            $deck['style'] = mb_strtolower($m[2]);
                        } elseif (preg_match('/^(sumber|source)\s*:\s*(.+)$/iu', $line, $m)) {
                            $deck['source'] = mb_substr(trim($m[2]), 0, 160);
                        } elseif ($line !== '' && $deck['subtitle'] === '') {
                            $deck['subtitle'] = mb_substr($line, 0, 160);
                        }
                    }
                    continue;
                }
                $cur = $new($deck['title']);
            }
            switch ($type) {
                case 'paragraph':
                    foreach (preg_split('/\R/', $b['text']) as $line) {
                        $plain = trim(Markdown::plain($line));
                        if ($plain === '') {
                            continue;
                        }
                        if (preg_match('/^(layout|tata\s*letak)\s*:\s*([\w-]+)/iu', $plain, $m)) {
                            $cur['layout'] = self::LAYOUT_ALIAS[mb_strtolower($m[2])] ?? '';
                        } elseif (preg_match('/^(grafik|chart|diagram)\s*:\s*([\w-]+)/iu', $plain, $m)) {
                            $cur['chart'] = self::CHART_ALIAS[mb_strtolower($m[2])] ?? 'column';
                        } elseif (preg_match('/^(sumber|source)\s*:\s*(.+)$/iu', $plain, $m)) {
                            $cur['source'] = mb_substr(trim($m[2]), 0, 160);
                        } elseif ($col !== null) {
                            $cur['columns'][$col]['items'][] = $plain;
                        } else {
                            $cur['lead'][] = $plain;
                        }
                    }
                    break;
                case 'list':
                    // "**Rp598 jt** | Realisasi" = kartu KPI yang disorot (ditandai awalan "!").
                    $items = array_values(array_filter(array_map(static function ($it) {
                        $plain = trim(Markdown::plain($it['text']));
                        $hi = preg_match('/^\s*\*\*[^*]+\*\*\s*(\||—|–|:|-)/u', $it['text']) && self::statParts($plain) ? '!' : '';

                        return $plain === '' ? '' : $hi . $plain;
                    }, $b['items']), 'strlen'));
                    if ($col !== null) {
                        array_push($cur['columns'][$col]['items'], ...$items);
                    } else {
                        array_push($cur['items'], ...$items);
                    }
                    break;
                case 'table':
                    $rows = array_values(array_filter(array_map(static fn ($r) => array_map(static fn ($c) => trim(Markdown::plain($c)), $r), $b['rows']), static fn ($r) => implode('', $r) !== ''));
                    // Baris "- 20% | keterangan" tepat di bawah tabel (tanpa baris kosong) ikut terbaca sebagai tabel:
                    // pindahkan kembali menjadi butir daftar.
                    while (count($rows) > 2 && preg_match('/^\s*[-*•]\s+/u', (string) end($rows)[0])) {
                        $r = array_pop($rows);
                        $r[0] = preg_replace('/^\s*[-*•]\s+/u', '', $r[0]);
                        $line = implode(' | ', array_filter($r, static fn ($c) => trim((string) $c) !== ''));
                        $cur ??= $new($deck['title']);
                        array_unshift($cur['items'], $line);
                    }
                    if ($rows) {
                        $cur['tables'][] = $rows;
                        $cur['table'] ??= $rows;
                    }
                    break;
                case 'quote':
                    $q = trim(Markdown::plain($b['text']));
                    if (preg_match('/^(catatan|notes?|catatan pembicara)\s*:\s*(.*)$/isu', $q, $m)) {
                        $cur['notes'][] = trim($m[2]);
                    } elseif (! $cur['quote']) {
                        $cur['quote'] = $q;
                    }
                    break;
                case 'code':
                    if (in_array(mb_strtolower((string) $b['lang']), ['chart', 'grafik'], true)) {
                        // ```chart  type: kolom  lalu baris "Label, nilai, nilai"
                        $lines = array_values(array_filter(array_map('trim', explode("\n", $b['text']))));
                        $rows = [];
                        foreach ($lines as $l) {
                            if (preg_match('/^(type|jenis|tipe)\s*:\s*(\w+)/iu', $l, $m)) {
                                $cur['chart'] = self::CHART_ALIAS[mb_strtolower($m[2])] ?? 'column';
                            } elseif (! str_contains($l, '---')) {
                                $rows[] = array_map('trim', preg_split('/\s*[|,;\t]\s*/', trim($l, '| ')));
                            }
                        }
                        if (count($rows) >= 2) {
                            $cur['table'] = $rows;
                            $cur['chart'] = $cur['chart'] ?: 'column';
                        }
                    }
                    break;
            }
        }
        $push();
        $deck['slides'] = array_values(array_filter($deck['slides'], static fn ($s) => $s['kind'] === 'section' || $s['title'] !== '' || $s['items'] || $s['table'] || $s['quote']));
        $deck['title'] = Util::title($deck['title'], 120) ?: 'Presentasi';

        return $deck;
    }

    /** Tata letak untuk satu slide (dipaksa lewat "Layout:" atau ditebak dari isinya). */
    public static function layoutOf(array $s): string
    {
        if ($s['kind'] === 'section') {
            return 'section';
        }
        if (preg_match('/^(terima kasih|thank you|penutup|tanya jawab|q\s*&\s*a|sekian)/iu', $s['title']) && ! $s['table']) {
            return 'closing';
        }
        $forced = $s['layout'];
        if ($forced === 'chart' && ! self::chartData($s['table'])) {
            $forced = $s['table'] ? 'table' : '';
        }
        $n = count($s['items']);
        $diagram = in_array($forced, ['process', 'pyramid', 'funnel', 'cycle', 'actions', 'rows'], true);
        if ($diagram && ($n < 2 || $n > 8)) {
            $forced = '';
        }
        if ($forced !== '' && ($forced !== 'columns' || count($s['columns']) >= 2) && ($forced !== 'quote' || $s['quote'])) {
            return $forced;
        }
        if ($s['table'] && ($s['chart'] !== '' || (preg_match('/grafik|chart|tren|pertumbuhan|perbandingan|komposisi|proporsi|pangsa|market share/iu', $s['title']) && self::chartData($s['table'])))) {
            return self::chartData($s['table']) ? 'chart' : 'table';
        }
        if ($s['table']) {
            return 'table';
        }
        if (count($s['columns']) >= 2) {
            return 'columns';
        }
        if ($s['quote'] && count($s['items']) <= 1) {
            return 'quote';
        }
        $stat = count(array_filter($s['items'], [self::class, 'statParts']));
        $label = count(array_filter($s['items'], [self::class, 'labelParts']));
        // 2–4 KPI, boleh diikuti beberapa baris "Label: penjelasan" (ringkasan eksekutif).
        if ($stat >= 2 && $stat <= 4 && $n - $stat <= 4) {
            return 'stats';
        }
        $title = $s['title'];
        if ($n >= 3 && $n <= 6 && $label === $n) {
            if (preg_match('/piramida|hierarki|tingkatan|pyramid/iu', $title)) {
                return 'pyramid';
            }
            if (preg_match('/corong|funnel|konversi|saringan/iu', $title)) {
                return 'funnel';
            }
            if (preg_match('/siklus|daur|cycle|pdca|berulang|berkelanjutan/iu', $title)) {
                return 'cycle';
            }
        }
        $steps = array_filter(array_map([self::class, 'stepParts'], $s['items']));
        if ($n >= 3 && $n <= 8 && count($steps) === $n) {
            // "Tahap/Langkah/Fase n: …" = proses (panah chevron); tanggal/kuartal = linimasa.
            $phase = count(array_filter($steps, static fn ($st) => preg_match('/^(tahap|langkah|fase|step)\b/iu', $st[0])));

            return $phase === $n && $n <= 6 ? 'process' : 'timeline';
        }
        // Daftar "Label: penjelasan" berisi tindakan/rekomendasi, atau 5–6 butir = baris bernomor.
        if ($n >= 3 && $n <= 6 && $label === $n && ($n >= 5 || preg_match('/langkah|rekomendasi|tindak lanjut|aksi|yang perlu|prioritas|perbaikan|saran|action|next step|hal yang|agenda kerja|rencana kerja/iu', $title))) {
            return 'actions';
        }
        if ($n >= 3 && $n <= 4 && $label === $n && ! $s['lead']) {
            return 'cards';
        }

        return 'bullets';
    }

    /** "45% | Kenaikan penjualan", "**Rp 2,1 M** — Pendapatan" → [nilai, label] */
    public static function statParts(string $item): ?array
    {
        $item = ltrim($item, '!');
        if (preg_match('/^\s*([~±+\-−]?\s*(?:Rp\.?\s*|US\$\s*|\$\s*)?[\d][\d.,]*\s*(?:%|x|×|[kKmMbBjJtT]\w{0,6}|rb|ribu|juta|miliar|triliun|jt|M|T|K)?\+?)\s*(?:\||—|–|-|:)\s*(.{3,120})$/u', $item, $m)) {
            return [trim($m[1]), trim($m[2])];
        }
        // "-3,2 poin | Prevalensi", "1.240 balita | Dipantau": satuan berupa kata hanya dengan pemisah "|" (tegas KPI).
        if (preg_match('/^\s*([~±+\-−]?\s*[\d][\d.,]*\s*\p{L}{1,10}\+?)\s*\|\s*(.{3,120})$/u', $item, $m)) {
            return [trim($m[1]), trim($m[2])];
        }

        return null;
    }

    /** "Q1 2026: Riset", "2024 — Peluncuran", "Tahap 1: Persiapan", "Minggu 3: Uji" → [waktu, kegiatan] */
    public static function stepParts(string $item): ?array
    {
        if (preg_match('/^\s*((?:Q[1-4]|K[1-4]|kuartal\s*\d|semester\s*\d|H[12]|tahap\s*\d+|fase\s*\d+|langkah\s*\d+|minggu\s*(?:ke-?)?\d+|bulan\s*(?:ke-?)?\d+|hari\s*(?:ke-?)?\d+|tahun\s*\d+|(?:jan|feb|mar|apr|mei|jun|jul|agu|agt|sep|okt|nov|des)\w*\.?)\s*(?:\d{2,4})?|\d{4}(?:\s*[-–]\s*\d{2,4})?)\s*(?::|—|–|-|\|)\s*(.{2,140})$/iu', $item, $m)) {
            return [trim($m[1]), trim($m[2])];
        }

        return null;
    }

    /** "Label: penjelasan" → [label, penjelasan] (label pendek) */
    public static function labelParts(string $item): ?array
    {
        $item = ltrim($item, '!');
        if (preg_match('/^\s*([^:|—–]{2,40}?)\s*(?::|—|–|\|)\s+(.{3,})$/u', $item, $m)) {
            return [trim($m[1]), trim($m[2])];
        }

        return null;
    }

    /** Angka dari sel tabel: "Rp 1.200.000" → 1200000, "12,5%" → 12.5, "1,2 juta" → 1200000. */
    public static function number(string $raw): ?float
    {
        $s = mb_strtolower(trim($raw));
        if ($s === '' || ! preg_match('/\d/', $s)) {
            return null;
        }
        $mult = 1;
        foreach (['triliun' => 1e12, 'miliar' => 1e9, 'juta' => 1e6, 'jt' => 1e6, 'ribu' => 1e3, 'rb' => 1e3] as $w => $v) {
            if (preg_match('/\d\s*' . $w . '\b/u', $s)) {
                $mult = $v;
                break;
            }
        }
        $neg = (bool) preg_match('/^\s*[-−(]/u', $s);
        $n = preg_replace('/[^\d.,]/', '', $s);
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $n) || (str_contains($n, ',') && ! str_contains($n, '.') && preg_match('/,\d{1,2}$/', $n))) {
            $n = str_replace(['.', ','], ['', '.'], $n);      // format Indonesia 1.234,5
        } else {
            $n = str_replace(',', '', $n);                      // format Inggris 1,234.5
        }
        if (! is_numeric($n)) {
            return null;
        }

        return ($neg ? -1 : 1) * (float) $n * $mult;
    }

    /** Tabel → [kategori[], [namaSeri => nilai[]]] bila kolom angka cukup; null bila bukan data grafik. */
    public static function chartData(?array $table): ?array
    {
        if (! $table || count($table) < 3) {
            return null;
        }
        $head = $table[0];
        $rows = array_slice($table, 1, 24);
        $rows = array_values(array_filter($rows, static fn ($r) => ! preg_match('/^(total|jumlah|rata-rata|average)\b/iu', (string) ($r[0] ?? ''))));
        $series = [];
        for ($c = 1; $c < count($head); $c++) {
            $vals = array_map(static fn ($r) => self::number((string) ($r[$c] ?? '')), $rows);
            if (count(array_filter($vals, static fn ($v) => $v !== null)) >= max(2, (int) ceil(count($rows) * 0.7))) {
                $series[$head[$c] !== '' ? $head[$c] : 'Seri ' . $c] = array_map(static fn ($v) => $v ?? 0.0, $vals);
            }
        }
        if (! $series || count($rows) < 2) {
            return null;
        }

        return [array_map(static fn ($r) => mb_substr((string) ($r[0] ?? ''), 0, 40), $rows), array_slice($series, 0, 6, true)];
    }

    /**
     * Topik deck yang paling cocok: [kode topik, tema, gaya] atau null. $head = judul/subjudul (bobot 3),
     * $body = judul slide dan isi (bobot 1, tiap kata unik dihitung sekali agar satu kata yang diulang tidak mendominasi).
     */
    public static function topicOf(string $head, string $body = ''): ?array
    {
        $best = null;
        $bestScore = 0;
        $body = mb_substr($body, 0, 20000);
        foreach (self::TOPICS as $code => [$theme, $style, $re]) {
            $score = 0;
            $re = '(?<!\\p{L})(?:' . $re . ')';   // awal kata: "alam" tidak cocok dengan "dalam"
            if (preg_match_all('/' . $re . '/iu', $head, $m)) {
                $score += 3 * count(array_unique(array_map('mb_strtolower', $m[0])));
            }
            if ($body !== '' && preg_match_all('/' . $re . '/iu', $body, $m)) {
                $score += min(6, count(array_unique(array_map('mb_strtolower', $m[0]))));
            }
            if ($score > $bestScore) {
                [$best, $bestScore] = [[$code, $theme, $style], $score];
            }
        }

        return $best;
    }

    /** Nama warna (Indonesia & Inggris) → hex. Frasa lebih panjang dicocokkan dulu ("biru tua" sebelum "biru"). */
    public const COLOR_NAMES = [
        'biru dongker' => '1E3A8A', 'biru tua' => '1E3A8A', 'biru navy' => '1E3A8A', 'biru muda' => '38BDF8', 'biru langit' => '0EA5E9', 'biru laut' => '0369A1',
        'hijau tua' => '166534', 'hijau muda' => '4ADE80', 'hijau army' => '4B5320', 'hijau botol' => '14532D', 'hijau mint' => '34D399', 'hijau tosca' => '0D9488',
        'merah tua' => '7F1D1D', 'merah muda' => 'EC4899', 'merah marun' => '7F1D1D', 'merah bata' => 'B45309', 'abu tua' => '374151', 'abu muda' => 'CBD5E1',
        'ungu muda' => 'A78BFA', 'ungu tua' => '4C1D95', 'kuning emas' => 'CA8A04', 'kuning muda' => 'FDE68A', 'cokelat muda' => 'C08457', 'coklat muda' => 'C08457',
        'abu-abu' => '6B7280', 'dongker' => '1E3A8A', 'navy' => '1E3A8A', 'biru' => '1D4ED8', 'hijau' => '15803D', 'merah' => 'B91C1C', 'kuning' => 'FACC15',
        'oranye' => 'EA580C', 'orange' => 'EA580C', 'jingga' => 'EA580C', 'ungu' => '7E22CE', 'violet' => '7C3AED', 'lavender' => 'A78BFA', 'pink' => 'DB2777',
        'magenta' => 'C026D3', 'fuchsia' => 'C026D3', 'tosca' => '0D9488', 'toska' => '0D9488', 'teal' => '0F766E', 'cyan' => '06B6D4', 'sian' => '06B6D4',
        'turquoise' => '14B8A6', 'mint' => '34D399', 'lime' => '84CC16', 'olive' => '708238', 'zaitun' => '708238', 'emas' => 'CA8A04', 'gold' => 'CA8A04',
        'perak' => '94A3B8', 'silver' => '94A3B8', 'cokelat' => '92400E', 'coklat' => '92400E', 'brown' => '92400E', 'krem' => 'E7D7B5', 'cream' => 'E7D7B5',
        'beige' => 'D6C7A1', 'marun' => '7F1D1D', 'maroon' => '7F1D1D', 'burgundy' => '800020', 'salem' => 'FA8072', 'salmon' => 'FA8072', 'koral' => 'F97362',
        'coral' => 'F97362', 'peach' => 'FDBA8C', 'persik' => 'FDBA8C', 'nila' => '4F46E5', 'indigo' => '4F46E5', 'hitam' => '111827', 'black' => '111827',
        'abu' => '6B7280', 'grey' => '6B7280', 'gray' => '6B7280', 'blue' => '1D4ED8', 'green' => '15803D', 'red' => 'B91C1C', 'yellow' => 'FACC15', 'purple' => '7E22CE',
    ];

    /** Daftar warna (hex, tanpa #) dari teks: kode #RGB/#RRGGBB dan nama warna, urut kemunculan, maks. 4; putih diabaikan (latar). */
    public static function colorSpec(string $text): array
    {
        $names = array_keys(self::COLOR_NAMES);
        usort($names, static fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $alt = implode('|', array_map(static fn ($n) => preg_quote($n, '/'), $names));
        preg_match_all('/#([0-9a-f]{6}|[0-9a-f]{3})\b|(?<!\p{L})(' . $alt . ')(?!\p{L})/iu', $text, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $hit) {
            if (($hit[1] ?? '') !== '') {
                $h = strtoupper($hit[1]);
                $out[] = strlen($h) === 3 ? $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2] : $h;
            } else {
                $out[] = self::COLOR_NAMES[mb_strtolower($hit[2])];
            }
        }

        return array_slice(array_values(array_unique($out)), 0, 4);
    }

    /**
     * Permintaan warna di pesan pengguna, mis. "pakai warna hijau dan emas", "kombinasi biru dongker + kuning",
     * "warna brand #0F4C81 #F2A900". Kembali "" bila tidak ada. Warna setelah "jangan/tanpa/selain/bukan" diabaikan.
     */
    public static function colorRequest(string $msg): string
    {
        if (! preg_match_all('/(?<!\p{L})(warna|warnanya|tema|palet|palette|kombinasi warna|perpaduan warna|paduan warna|nuansa|bernuansa|dominan|colou?rs?|brand colou?rs?)(?!\p{L})(.{0,90})/iu', $msg, $mm, PREG_SET_ORDER)) {
            return '';
        }
        $colors = [];
        foreach ($mm as $hit) {
            $window = preg_split('/[.\n;!?]/u', $hit[2])[0];
            // buang warna yang ditolak: "jangan merah", "selain biru"
            $window = preg_replace('/(?<!\p{L})(jangan|tanpa|selain|bukan|hindari|kecuali|no|not)(?!\p{L})\s+(?:pakai\s+|warna\s+)?(#[0-9a-f]{3,6}|[\p{L}-]+(?:\s(?:tua|muda))?)/iu', ' ', $window);
            $colors = array_merge($colors, self::colorSpec((string) $window));
        }
        $colors = array_slice(array_values(array_unique($colors)), 0, 4);

        return $colors ? '#' . implode(', #', $colors) : '';
    }

    /**
     * Baris opsi warna: "Tema: x" selalu; "Warna:/Palet:" hanya bila isinya murni daftar warna
     * (agar "Warna: Merah" di isi spesifikasi produk tidak dianggap perintah). Kembali nilainya atau null.
     */
    public static function themeLine(string $line): ?string
    {
        if (! preg_match('/^\s*(tema|warna|palet|palette|colou?rs?)\s*:\s*(.{2,120})$/iu', $line, $m)) {
            return null;
        }
        $v = trim($m[2]);
        if (mb_strtolower($m[1]) === 'tema') {
            return $v;
        }
        $names = array_keys(self::COLOR_NAMES);
        usort($names, static fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $rest = preg_replace('/#[0-9a-f]{3,6}\b/iu', ' ', mb_strtolower($v));
        $rest = preg_replace('/(?<!\p{L})(' . implode('|', array_map(static fn ($n) => preg_quote($n, '/'), $names)) . '|putih|white|dan|and|dengan|serta|tua|muda|aksen|utama|kombinasi|perpaduan)(?!\p{L})/u', ' ', $rest);

        return trim(preg_replace('/[\s,&+\/\-–—]+/u', '', $rest)) === '' && self::colorSpec($v) ? $v : null;
    }

    /** Luminans relatif WCAG. */
    public static function luminance(string $hex): float
    {
        $c = array_map(static function ($i) use ($hex) {
            $v = hexdec(substr($hex, $i, 2)) / 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, [0, 2, 4]);

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    public static function contrast(string $a, string $b): float
    {
        [$x, $y] = [self::luminance($a), self::luminance($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    /** Warna teks yang terbaca di atas latar $bg. */
    public static function onColor(string $bg, string $dark = '111827'): string
    {
        return self::contrast($bg, 'FFFFFF') >= 3 ? 'FFFFFF' : $dark;
    }

    /**
     * Palet lengkap: [nama, [primary, dark, soft, ink, muted, series], accent]. $wanted boleh nama tema ("hijau"),
     * atau perpaduan warna ("biru dongker dan emas", "#0F4C81, #F2A900"); kosong = tebakan topik.
     */
    public static function palette(string $wanted, string $topic, string $default = 'indigo', string $body = ''): array
    {
        $plain = mb_strtolower(trim($wanted));
        $theme = self::themeFor($plain, '', '');
        $colors = self::colorSpec($plain);
        // satu kata yang memang nama tema bawaan → tema bawaan (palet yang sudah diselaraskan)
        if ($theme !== '' && ! str_contains($plain, '#') && count($colors) <= 1 && ! preg_match('/\s(dan|&|\+|,)\s?/u', $plain)) {
            return [$theme, self::THEMES[$theme], self::THEMES[$theme][0]];
        }
        if ($colors) {
            return ['kustom', self::customTheme($colors), self::accentOf($colors)];
        }
        $theme = self::themeFor('', $topic, $default, $body);

        return [$theme, self::THEMES[$theme], self::THEMES[$theme][0]];
    }

    /** Warna aksen (warna kedua permintaan, atau versi terang warna pertama bila warna itu terlalu terang untuk teks). */
    private static function accentOf(array $colors): string
    {
        $usable = array_values(array_filter($colors, static fn ($c) => self::luminance($c) > 0.02 || count($colors) === 1));
        if (isset($usable[1])) {
            return $usable[1];
        }

        return $usable[0] ?? $colors[0];
    }

    /** Tema dari 1–4 warna pengguna; warna utama digelapkan seperlunya agar teks berwarna tetap terbaca (kontras ≥ 3:1). */
    public static function customTheme(array $colors): array
    {
        // warna sangat gelap (hitam/dongker) dipakai sebagai latar sampul bila ada warna lain
        $darkPick = null;
        if (count($colors) > 1) {
            foreach ($colors as $i => $c) {
                if (self::luminance($c) < 0.03) {
                    $darkPick = $c;
                    unset($colors[$i]);
                    break;
                }
            }
            $colors = array_values($colors);
        }
        $p = $colors[0];
        for ($i = 0; $i < 20 && self::contrast($p, 'FFFFFF') < 3.2; $i++) {
            $p = self::mix($p, '000000', 0.08);
        }
        $dark = $darkPick ?? (self::luminance($p) < 0.03 ? self::mix($p, '000000', 0.35) : self::mix($p, '0A0F1C', 0.72));
        $soft = self::mix($p, 'FFFFFF', 0.92);
        $ink = self::mix($p, '0F1115', 0.86);
        $muted = self::mix($p, '6B7280', 0.78);
        $series = [$p];
        foreach (array_slice($colors, 1) as $c) {
            $series[] = $c;
        }
        if ($darkPick) {
            $series[] = $darkPick;
        }
        foreach (['64748B', '0EA5E9', 'F59E0B', '10B981', 'E11D48', '8B5CF6'] as $c) {
            if (count($series) >= 6) {
                break;
            }
            $close = false;
            foreach ($series as $x) {
                $close = $close || self::distance($x, $c) < 60;
            }
            if (! $close) {
                $series[] = $c;
            }
        }
        while (count($series) < 6) {
            $series[] = self::mix($p, 'FFFFFF', 0.25 * (count($series) - 1));
        }

        return [$p, $dark, $soft, $ink, $muted, $series];
    }

    private static function distance(string $a, string $b): float
    {
        $d = 0;
        foreach ([0, 2, 4] as $i) {
            $d += (hexdec(substr($a, $i, 2)) - hexdec(substr($b, $i, 2))) ** 2;
        }

        return sqrt($d);
    }

    /** Tema yang diminta ("Tema: x") atau ditebak dari topik; dipakai juga oleh pembuat Excel & Word. */
    public static function themeFor(string $wanted, string $topic, string $default = 'indigo', string $body = ''): string
    {
        $wanted = mb_strtolower(trim($wanted));
        $alias = ['blue' => 'biru', 'green' => 'hijau', 'red' => 'merah', 'orange' => 'oranye', 'purple' => 'ungu', 'dark' => 'gelap', 'gold' => 'emas',
            'brown' => 'cokelat', 'coklat' => 'cokelat', 'kuning' => 'emas', 'emas' => 'emas', 'tosca' => 'teal', 'toska' => 'teal', 'hitam' => 'gelap', 'merah muda' => 'pink', 'magenta' => 'pink',
            'nila' => 'indigo', 'biru tua' => 'navy', 'dongker' => 'navy'];
        $wanted = $alias[$wanted] ?? $wanted;
        if (isset(self::THEMES[$wanted])) {
            return $wanted;
        }

        return self::topicOf($topic, $body)[1] ?? $default;
    }

    /** Gaya yang diminta ("Gaya: x") atau dari topik; default modern. */
    public static function styleFor(string $wanted, string $topic, string $body = ''): string
    {
        $wanted = mb_strtolower(trim($wanted));
        $alias = ['formal' => 'korporat', 'corporate' => 'korporat', 'bisnis' => 'korporat', 'resmi' => 'korporat', 'fun' => 'ceria', 'playful' => 'ceria', 'anak' => 'ceria',
            'tech' => 'teknologi', 'futuristik' => 'teknologi', 'nature' => 'alam', 'natural' => 'alam', 'lembut' => 'alam', 'mewah' => 'elegan', 'luxury' => 'elegan', 'minimalis' => 'modern'];
        $wanted = $alias[$wanted] ?? $wanted;
        if (in_array($wanted, self::STYLES, true)) {
            return $wanted;
        }

        return self::topicOf($topic, $body)[2] ?? 'modern';
    }

    /* ------------------------------------------------------------------ rendering */

    private function render(array $deck, string $path): void
    {
        // Warna dan gaya mengikuti topik seluruh deck (judul berbobot lebih), kecuali ditulis "Tema:" / "Gaya:".
        $head = $deck['title'] . ' ' . $deck['subtitle'];
        $body = implode("\n", array_map(static fn ($s) => $s['title'] . ' ' . implode(' ', $s['lead']) . ' ' . implode(' ', $s['items']), $deck['slides']));
        [$theme, [$p, $dark, $soft, $ink, $muted, $series], $accent] = self::palette($deck['theme'], $head, 'indigo', $body);
        $style = self::styleFor($deck['style'] ?? '', $head, $body);
        $this->t = ['p' => $p, 'dark' => $dark, 'soft' => $soft, 'ink' => $ink, 'muted' => $muted, 'series' => $series, 'line' => 'E3E6EF', 'body' => '2B3150', 'bg' => 'FFFFFF',
            'style' => $style, 'hfont' => self::HEAD_FONT[$style] ?? self::FONT, 'a' => $accent];
        $this->theme = $theme;
        $this->deckTitle = $deck['title'];
        $this->deckSource = $deck['source'] ?? '';

        // Slide yang terlalu padat dipecah; agenda disisipkan untuk deck panjang.
        $slides = [];
        foreach ($deck['slides'] as $s) {
            $layout = self::layoutOf($s);
            $chars = array_sum(array_map('mb_strlen', $s['items']));
            if (in_array($layout, ['bullets', 'cards'], true) && (count($s['items']) > 6 || ($chars > 620 && count($s['items']) > 3))) {
                $per = count($s['items']) > 6 ? 6 : (int) ceil(count($s['items']) / 2);
                if ($chars / max(1, count($s['items'])) * $per > 620) {
                    $per = max(2, (int) floor(620 / max(1, $chars / count($s['items']))));
                }
                foreach (array_chunk($s['items'], $per) as $i => $chunk) {
                    $slides[] = [$i ? array_merge($s, ['items' => $chunk, 'title' => $s['title'] . ' (lanjutan)', 'lead' => [], 'notes' => []]) : array_merge($s, ['items' => $chunk]), 'bullets'];
                }
                continue;
            }
            $slides[] = [$s, $layout];
        }
        $slides = array_slice($slides, 0, 60);
        $hasAgenda = (bool) array_filter($slides, static fn ($x) => preg_match('/^(agenda|daftar isi|outline|pokok bahasan)/iu', $x[0]['title']));
        $sections = array_values(array_filter($slides, static fn ($x) => $x[1] === 'section'));
        $content = array_values(array_filter($slides, static fn ($x) => ! in_array($x[1], ['section', 'closing'], true)));
        $agenda = [];
        if (! $hasAgenda && (count($sections) >= 2 || count($content) >= 6)) {
            $agenda = array_values(array_unique(array_map(static fn ($x) => preg_replace('/\s*\(lanjutan\)$/u', '', $x[0]['title']), count($sections) >= 2 ? $sections : $content)));
            $agenda = array_slice($agenda, 0, 7);
        }
        $this->pages = count($slides) + 1 + ($agenda ? 1 : 0);

        $pres = new PhpPresentation();
        $pres->getDocumentProperties()->setTitle($deck['title'])->setCreator(Util::appName())->setCompany(Util::appName());
        $pres->getLayout()->setDocumentLayout(DocumentLayout::LAYOUT_SCREEN_16X9);

        $this->cover($pres->getActiveSlide(), $deck);
        if ($agenda) {
            $this->agenda($this->newSlide($pres), $agenda);
        }
        $sectionNo = 0;
        foreach ($slides as [$s, $layout]) {
            $slide = $this->newSlide($pres);
            $this->source = ($s['source'] ?? '') !== '' ? $s['source'] : $this->deckSource;
            match ($layout) {
                'section' => $this->section($slide, $s, ++$sectionNo),
                'closing' => $this->closing($slide, $s),
                'chart' => $this->chartSlide($slide, $s),
                'table' => $this->tableSlide($slide, $s),
                'stats' => $this->stats($slide, $s),
                'timeline' => $this->timeline($slide, $s),
                'columns' => $this->columns($slide, $s),
                'quote' => $this->quote($slide, $s),
                'cards' => $this->cards($slide, $s),
                'actions' => $this->actions($slide, $s),
                'rows' => $this->rows($slide, $s),
                'process' => $this->process($slide, $s),
                'pyramid' => $this->pyramid($slide, $s, false),
                'funnel' => $this->pyramid($slide, $s, true),
                'cycle' => $this->cycle($slide, $s),
                default => $this->bullets($slide, $s),
            };
            if ($s['notes']) {
                $note = $slide->getNote();
                $ns = $note->createRichTextShape()->setHeight(300)->setWidth(600)->setOffsetX(20)->setOffsetY(20);
                $ns->createTextRun(mb_substr(implode("\n", $s['notes']), 0, 3000));
            }
        }
        IOFactory::createWriter($pres, 'PowerPoint2007')->save($path);
    }

    private function newSlide(PhpPresentation $pres): Slide
    {
        $this->page++;

        return $pres->createSlide();
    }

    /* ---------- primitif */

    private function rect(Slide $slide, float $x, float $y, float $w, float $h, string $color, bool $round = false, string $type = ''): AutoShape
    {
        $s = $slide->createAutoShape()->setType($type ?: ($round ? AutoShape::TYPE_ROUNDED_RECTANGLE : AutoShape::TYPE_RECTANGLE));
        $s->setOffsetX((int) round($x))->setOffsetY((int) round($y))->setWidth((int) round($w))->setHeight((int) round($h));
        $s->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $color));
        $s->getOutline()->setWidth(0)->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $color));

        return $s;
    }

    /**
     * Kotak teks. $runs: string atau daftar paragraf; tiap paragraf string atau daftar [teks, ['bold'=>, 'color'=>, 'size'=>, 'italic'=>]].
     */
    private function text(Slide $slide, float $x, float $y, float $w, float $h, string|array $paras, float $size, string $color, array $o = []): RichText
    {
        $shape = $slide->createRichTextShape()->setOffsetX((int) round($x))->setOffsetY((int) round($y))->setWidth((int) round($w))->setHeight((int) round($h));
        $shape->setInsetLeft(0)->setInsetRight(0)->setInsetTop(0)->setInsetBottom(0);
        $shape->setAutoFit(RichText::AUTOFIT_NOAUTOFIT);
        // Perataan vertikal ditulis dari paragraf pertama (atribut anchor); anchorCtr justru memusatkan horizontal.
        $vAlign = empty($o['middle']) ? Alignment::VERTICAL_TOP : Alignment::VERTICAL_CENTER;
        $paras = is_array($paras) ? $paras : [$paras];
        foreach (array_values($paras) as $i => $para) {
            $p = $i === 0 ? $shape->getActiveParagraph() : $shape->createParagraph();
            $p->getAlignment()->setHorizontal($o['align'] ?? Alignment::HORIZONTAL_LEFT)->setVertical($vAlign);
            if (isset($o['spacing'])) {
                $p->setSpacingAfter($o['spacing']);
            }
            foreach (is_array($para) ? $para : [[$para, []]] as $run) {
                [$txt, $ro] = is_array($run) ? $run + [1 => []] : [$run, []];
                $r = $p->createTextRun((string) $txt);
                $r->getFont()->setName($o['font'] ?? self::FONT)->setSize((int) round($ro['size'] ?? $size))->setBold((bool) ($ro['bold'] ?? $o['bold'] ?? false))
                    ->setItalic((bool) ($ro['italic'] ?? $o['italic'] ?? false))->setColor(new Color('FF' . ($ro['color'] ?? $color)));
            }
        }

        return $shape;
    }

    /** Daftar berpoin dalam SATU kotak teks (pembungkusan baris diurus PowerPoint, jadi tidak pernah saling menimpa). */
    private function list(Slide $slide, float $x, float $y, float $w, float $h, array $items, float $size, string $bullet, float $gap = 10): void
    {
        $t = $this->t;
        $shape = $slide->createRichTextShape()->setOffsetX((int) round($x))->setOffsetY((int) round($y))->setWidth((int) round($w))->setHeight((int) round($h));
        $shape->setInsetLeft(0)->setInsetRight(0)->setInsetTop(0)->setInsetBottom(0);
        $shape->setAutoFit(RichText::AUTOFIT_NOAUTOFIT);
        foreach (array_values($items) as $i => $it) {
            $p = $i === 0 ? $shape->getActiveParagraph() : $shape->createParagraph();
            $p->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT)->setMarginLeft((int) round($size * 1.5))->setIndent((int) -round($size * 1.5));
            $p->getBulletStyle()->setBulletType(\PhpOffice\PhpPresentation\Style\Bullet::TYPE_BULLET)->setBulletChar('■')->setBulletColor(new Color('FF' . $bullet))
                ->setBulletFont(self::FONT);
            $p->setSpacingAfter((int) round($gap));
            $it = ltrim($it, '!');
            $parts = self::labelParts($it);
            $runs = $parts ? [[$parts[0] . ': ', true, $t['ink']], [$parts[1], false, $t['body']]] : [[$it, false, $t['body']]];
            foreach ($runs as [$txt, $bold, $color]) {
                $p->createTextRun($txt)->getFont()->setName(self::FONT)->setSize((int) round($size))->setBold($bold)->setColor(new Color('FF' . $color));
            }
        }
    }

    /** Ukuran huruf daftar berpoin (jarak antarpoin = 0,8 × ukuran huruf) agar muat di w×h piksel. */
    public static function fitList(array $items, float $w, float $h, float $max, float $min = 11): float
    {
        for ($size = $max; $size > $min; $size -= 1) {
            $perLine = max(8, (int) floor(($w - $size * 2) / ($size * 0.6)));
            $lines = 0;
            foreach ($items as $t) {
                $lines += max(1, (int) ceil(mb_strlen((string) $t) / $perLine));
            }
            if ($lines * $size * 1.62 + count($items) * $size * 0.8 * 1.333 <= $h) {
                return $size;
            }
        }

        return $min;
    }

    /** Ukuran huruf terbesar (pt) agar teks muat di kotak w×h piksel. */
    public static function fit(array $paras, float $w, float $h, float $max, float $min = 11, float $gap = 0): float
    {
        for ($size = $max; $size > $min; $size -= 1) {
            $perLine = max(8, (int) floor($w / ($size * 0.62)));
            $lines = 0;
            foreach ($paras as $t) {
                $lines += max(1, (int) ceil(mb_strlen((string) $t) / $perLine));
            }
            if ($lines * $size * 1.62 + count($paras) * $gap <= $h) {
                return $size;
            }
        }

        return $min;
    }

    private static function clip(string $s, int $n): string
    {
        return mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1)) . '…' : $s;
    }

    /** Judul slide + garis aksen + footer. Mengembalikan Y awal area konten. */
    private function frame(Slide $slide, string $title, string $kicker = ''): float
    {
        $t = $this->t;
        $y = 34;
        if ($kicker !== '') {
            $this->text($slide, self::M, $y, 600, 18, mb_strtoupper(self::clip($kicker, 60)), 11, $t['p'], ['bold' => true]);
            $y += 20;
        }
        $title = self::clip($title, 90);
        $size = self::fit([$title], self::W - 2 * self::M, 52, 28, 20);
        $this->text($slide, self::M, $y, self::W - 2 * self::M, 52, $title, $size, $t['ink'], ['bold' => true]);
        $lines = mb_strlen($title) * $size * 0.55 > self::W - 2 * self::M ? 2 : 1;
        $y += $lines * $size * 1.62 + 8;
        $this->titleAccent($slide, $y);
        $this->footerDecor($slide);
        // Kaki slide: sumber data (bila ada) atau judul deck.
        $foot = $this->source !== '' ? 'Sumber: ' . self::clip($this->source, 130) : self::clip($this->deckTitle, 80);
        $this->text($slide, self::M, self::H - 30, self::W - 2 * self::M - 90, 16, $foot, $this->source !== '' ? 9 : 10, $t['muted']);
        $this->text($slide, self::W - self::M - 80, self::H - 30, 80, 16, $this->page . ' / ' . $this->pages, 10, $t['muted'], ['align' => Alignment::HORIZONTAL_RIGHT]);

        return $y + 22;
    }

    /* ---------- tata letak */

    /** Hiasan di bawah judul slide isi, sesuai gaya. */
    private function titleAccent(Slide $slide, float $y): void
    {
        $t = $this->t;
        match ($t['style']) {
            'korporat' => [$this->rect($slide, self::M, $y + 1, self::W - 2 * self::M, 1, $t['line']), $this->rect($slide, self::M, $y, 64, 3, $t['p']), $this->rect($slide, self::M + 64, $y, 16, 3, $t['a'])],
            'ceria' => array_map(fn ($i) => $this->rect($slide, self::M + $i * 22, $y, 16, 6, $t['series'][$i], true), [0, 1, 2]),
            'teknologi' => [$this->rect($slide, self::M, $y, 28, 4, $t['p']), $this->rect($slide, self::M + 34, $y, 8, 4, $t['a']), $this->rect($slide, self::M + 48, $y, 4, 4, $t['a'])],
            'alam' => [$this->rect($slide, self::M, $y, 44, 5, $t['p'], true), $this->rect($slide, self::M + 50, $y, 14, 5, $t['a'] !== $t['p'] ? $t['a'] : self::mix($t['p'], 'FFFFFF', 0.5), true)],
            'elegan' => [$this->rect($slide, self::M, $y + 1, 70, 2, $t['p']), $this->rect($slide, self::M + 76, $y - 1, 6, 6, $t['a'], false, AutoShape::TYPE_DIAMOND)],
            default => $t['a'] !== $t['p'] ? [$this->rect($slide, self::M, $y, 44, 4, $t['p'], true), $this->rect($slide, self::M + 48, $y, 12, 4, $t['a'], true)] : $this->rect($slide, self::M, $y, 44, 4, $t['p'], true),
        };
    }

    /** Garis/strip kaki slide isi, sesuai gaya. */
    private function footerDecor(Slide $slide): void
    {
        $t = $this->t;
        $y = self::H - 6;
        switch ($t['style']) {
            case 'korporat':
                $this->rect($slide, self::M, self::H - 40, self::W - 2 * self::M, 1, $t['line']);
                $this->rect($slide, 0, self::H - 4, self::W, 4, $t['dark']);
                $this->rect($slide, 0, self::H - 4, 220, 4, $t['p']);
                $this->rect($slide, 220, self::H - 4, 60, 4, $t['a']);
                break;
            case 'ceria':
                $w = self::W / 4;
                foreach ([0, 1, 2, 3] as $i) {
                    $this->rect($slide, $i * $w, $y, $w, 6, $t['series'][$i]);
                }
                $this->rect($slide, self::W - 46, 18, 22, 22, self::mix($t['series'][1], 'FFFFFF', 0.55), false, AutoShape::TYPE_OVAL);
                $this->rect($slide, self::W - 70, 34, 12, 12, self::mix($t['series'][2], 'FFFFFF', 0.4), false, AutoShape::TYPE_OVAL);
                break;
            case 'teknologi':
                $this->rect($slide, 0, self::H - 3, self::W, 3, $t['dark']);
                $this->rect($slide, 0, self::H - 3, self::W * 0.32, 3, $t['p']);
                $this->rect($slide, self::W * 0.32, self::H - 3, self::W * 0.08, 3, $t['a']);
                foreach ([0, 1, 2] as $i) {
                    $this->rect($slide, self::W - self::M - 10 - $i * 12, 22, 6, 6, self::mix($i === 0 ? $t['a'] : $t['p'], 'FFFFFF', $i * 0.3));
                }
                break;
            case 'alam':
                $this->rect($slide, 0, $y, self::W, 6, $t['a'] !== $t['p'] ? $t['a'] : self::mix($t['p'], 'FFFFFF', 0.55));
                $this->rect($slide, 0, $y, self::W * 0.6, 6, $t['p']);
                $this->rect($slide, self::W - 90, -60, 150, 150, $t['soft'], false, AutoShape::TYPE_OVAL);
                break;
            case 'elegan':
                $this->rect($slide, self::M, self::H - 40, self::W - 2 * self::M, 1, self::mix($t['p'], 'FFFFFF', 0.55));
                $this->rect($slide, 0, self::H - 3, self::W, 3, $t['p']);
                $this->rect($slide, self::W / 2 - 40, self::H - 3, 80, 3, $t['a']);
                break;
            default:
                $this->rect($slide, 0, $y, self::W, 6, $t['p']);
                if ($t['a'] !== $t['p']) {
                    $this->rect($slide, self::W * 0.78, $y, self::W * 0.22, 6, $t['a']);
                }
        }
    }

    /**
     * Latar & hiasan slide besar (sampul/pembatas/penutup) sesuai gaya. Mengembalikan warna teks judul dan teks kedua.
     *
     * @return array{0:string,1:string}
     */
    private function heroDecor(Slide $slide, string $kind, string $bg = ''): array
    {
        $t = $this->t;
        $bg = $bg ?: $t['dark'];
        $p = $t['p'];
        $light = [self::mix('FFFFFF', $p, 0.25), self::mix('FFFFFF', $bg, 0.4)];
        $closing = $kind === 'closing';
        switch ($t['style']) {
            case 'korporat':
                $slide->setBackground((new BgColor())->setColor(new Color('FF' . $bg)));
                if ($kind === 'cover') {
                    $this->rect($slide, self::W * 0.7, 0, self::W * 0.3, self::H, $bg === $p ? self::mix($p, $t['dark'], 0.4) : $p);
                    $this->rect($slide, self::W * 0.7 - 10, 0, 4, self::H, $t['a'] !== $p ? $t['a'] : self::mix($p, 'FFFFFF', 0.35));
                    $this->rect($slide, self::W * 0.7 + 40, self::H - 120, self::W * 0.3 - 80, 1, self::mix('FFFFFF', $p, 0.5));
                } else {
                    $this->rect($slide, 0, 0, self::W, 8, $bg === $p ? $t['dark'] : $p);
                    $this->rect($slide, 0, self::H - 8, self::W, 8, self::mix($bg, $bg === $p ? $t['dark'] : $p, 0.5));
                    if (! $closing) {
                        $this->rect($slide, 0, self::H - 70, 320, 62, self::mix($bg, $t['dark'], 0.5));
                    }
                }
                break;
            case 'ceria':
                // latar terang dengan bulatan warna-warni
                $soft = $kind === 'section' ? self::mix($p, 'FFFFFF', 0.12) : $t['soft'];
                $slide->setBackground((new BgColor())->setColor(new Color('FF' . $soft)));
                $dots = $closing ? [[-80, self::H - 200, 300, 0], [self::W - 170, -70, 240, 1], [140, 60, 40, 2], [self::W - 230, self::H - 120, 64, 3], [self::W - 120, 230, 28, 0]]
                    : [[self::W - 330, -120, 420, 0], [self::W - 140, 320, 260, 1], [self::W - 420, 380, 90, 2], [self::W - 470, 70, 44, 3], [self::M + 640, 40, 26, 1]];
                foreach ($dots as [$x, $y, $d, $c]) {
                    $col = $kind === 'section' ? self::mix('FFFFFF', $p, 0.18 + 0.12 * $c) : self::mix($t['series'][$c], 'FFFFFF', $c === 0 ? 0 : 0.15);
                    $this->rect($slide, $x, $y, $d, $d, $col, false, AutoShape::TYPE_OVAL);
                }

                return $kind === 'section' ? ['FFFFFF', self::mix('FFFFFF', $p, 0.2)] : [$t['ink'], $t['muted']];
            case 'teknologi':
                $slide->setBackground((new BgColor())->setColor(new Color('FF' . $bg)));
                // matriks titik/kotak kecil
                // penutup: sudut kiri atas (judul di tengah); sampul/pembatas: kanan atas
                [$x0, $rows, $cols] = $closing ? [36, 4, 6] : [self::W - 330, 7, 9];
                for ($r = 0; $r < $rows; $r++) {
                    for ($c = 0; $c < $cols; $c++) {
                        $k = (($r * 7 + $c * 13) % 10) / 10;
                        if ($k < 0.35) {
                            continue;
                        }
                        $dot = $k >= 0.9 && $t['a'] !== $p ? $t['a'] : self::mix($p, $bg, 1.05 - $k);   // sebagian titik memakai warna aksen
                        $this->rect($slide, $x0 + $c * 32, ($closing ? 36 : 60) + $r * 32, 12, 12, $dot);
                    }
                }
                $this->rect($slide, 0, self::H - 4, self::W, 4, $bg === $p ? $t['dark'] : $p);
                $this->rect($slide, $closing ? self::W - 260 : self::W - 300, self::H - 110, 220, 1, $t['a'] !== $p ? $t['a'] : self::mix($p, $bg, 0.4));
                break;
            case 'alam':
                $slide->setBackground((new BgColor())->setColor(new Color('FF' . $bg)));
                // bukit lembut di bawah
                $hill = $bg === $p ? self::mix('FFFFFF', $p, 0.15) : $p;
                $this->rect($slide, -200, self::H - 120, 760, 320, self::mix($hill, $bg, 0.55), false, AutoShape::TYPE_OVAL);
                $this->rect($slide, 380, self::H - 90, 820, 340, self::mix($hill, $bg, 0.3), false, AutoShape::TYPE_OVAL);
                $this->rect($slide, self::W - 210, 46, 120, 120, $t['a'] !== $p ? $t['a'] : self::mix($hill, $bg, 0.75), false, AutoShape::TYPE_OVAL);
                break;
            case 'elegan':
                $slide->setBackground((new BgColor())->setColor(new Color('FF' . $bg)));
                $frame = $slide->createAutoShape()->setType(AutoShape::TYPE_RECTANGLE);
                $frame->setOffsetX(28)->setOffsetY(28)->setWidth(self::W - 56)->setHeight(self::H - 56);
                $frame->getFill()->setFillType(Fill::FILL_NONE);
                $frame->getOutline()->setWidth(1)->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . ($bg === $p ? self::mix('FFFFFF', $p, 0.5) : $p)));
                $this->rect($slide, self::W / 2 - 5, 23, 10, 10, $bg === $p ? 'FFFFFF' : $t['a'], false, AutoShape::TYPE_DIAMOND);
                $this->rect($slide, self::W / 2 - 5, self::H - 33, 10, 10, $bg === $p ? 'FFFFFF' : $t['a'], false, AutoShape::TYPE_DIAMOND);
                break;
            default:
                $slide->setBackground((new BgColor())->setColor(new Color('FF' . $bg)));
                if ($kind === 'cover') {
                    $this->rect($slide, self::W - 300, -140, 460, 460, $p, false, AutoShape::TYPE_OVAL);
                    $this->rect($slide, self::W - 150, 300, 300, 300, $t['a'] !== $p ? $t['a'] : self::mix($p, $t['dark'], 0.45), false, AutoShape::TYPE_OVAL);
                } elseif ($kind === 'section') {
                    $this->rect($slide, self::W - 260, -80, 380, 380, self::mix('FFFFFF', $p, 0.12), false, AutoShape::TYPE_OVAL);
                } else {
                    $this->rect($slide, -120, self::H - 220, 360, 360, $p, false, AutoShape::TYPE_OVAL);
                    $this->rect($slide, self::W - 140, -100, 260, 260, $t['a'] !== $p ? $t['a'] : self::mix($p, $t['dark'], 0.45), false, AutoShape::TYPE_OVAL);
                }
        }

        return $bg === $p ? ['FFFFFF', self::mix('FFFFFF', $p, 0.2)] : ['FFFFFF', $light[0]];
    }

    /** fit() untuk huruf judul besar gaya ini (Georgia/Trebuchet lebih lebar dari Calibri). */
    private function hfit(string $text, float $w, float $h, int $max, int $min): int
    {
        for ($size = $max; $size > $min; $size--) {
            if ($this->hlines($text, $w, $size) * $size * 1.62 <= $h) {
                return $size;
            }
        }

        return $min;
    }

    /** Jumlah baris judul besar dengan pemenggalan per kata (huruf tebal, lebar sesuai huruf judul gaya). */
    private function hlines(string $text, float $w, float $size): int
    {
        $k = self::HEAD_WIDTH[$this->t['hfont']] ?? 1.0;
        $per = max(4, (int) floor($w / ($size * 0.68 * $k)));   // 0,68: huruf tebal + margin aman
        $lines = 1;
        $len = 0;
        foreach (preg_split('/\s+/u', trim($text)) as $word) {
            $wl = mb_strlen($word);
            if ($len > 0 && $len + 1 + $wl > $per) {
                $lines++;
                $len = $wl;
            } else {
                $len += ($len > 0 ? 1 : 0) + $wl;
            }
            $lines += (int) floor(max(0, $len - 1) / $per);   // kata lebih panjang dari satu baris
            $len = $len > $per ? $len % $per : $len;
        }

        return $lines;
    }

    private function cover(Slide $slide, array $deck): void
    {
        $t = $this->t;
        $this->page = 1;
        [$ink, $sub] = $this->heroDecor($slide, 'cover');
        $center = $t['style'] === 'elegan';
        $w = in_array($t['style'], ['korporat', 'teknologi'], true) ? 560 : 640;
        $x = $center ? (self::W - 700) / 2 : self::M;
        $w = $center ? 700 : $w;
        $align = $center ? Alignment::HORIZONTAL_CENTER : Alignment::HORIZONTAL_LEFT;
        $accent = $t['style'] === 'ceria' ? $t['series'][1] : $t['a'];
        $this->rect($slide, $center ? self::W / 2 - 28 : self::M, 150, 56, 6, $accent, true);
        $title = self::clip($deck['title'], 140);
        $size = $this->hfit($title, $w, 186, 44, 20);
        // Subjudul tepat di bawah judul (perkiraan jumlah baris memakai lebar huruf judul gaya ini).
        $lines = $this->hlines($title, $w, $size);
        $titleH = min(196, $lines * $size * 1.62);
        $this->text($slide, $x, 172, $w, $titleH + 10, $title, $size, $ink, ['bold' => true, 'align' => $align, 'font' => $t['hfont']]);
        $subTxt = $deck['subtitle'] !== '' ? $deck['subtitle'] : Util::appName();
        $this->text($slide, $x, max(300, 172 + $titleH + 22), $w, 60, self::clip($subTxt, 150), 18, $sub, ['align' => $align]);
        $this->text($slide, $x, self::H - 62, $w, 18, Util::appName() . '  ·  ' . self::dateId(), 11, $t['style'] === 'ceria' ? $t['muted'] : self::mix('FFFFFF', $t['dark'], 0.4), ['align' => $align]);
    }

    private function agenda(Slide $slide, array $items): void
    {
        $t = $this->t;
        $this->rect($slide, 0, 0, 330, self::H, $t['style'] === 'ceria' ? $t['p'] : $t['dark']);
        $this->rect($slide, 56, 200, 44, 5, $t['style'] === 'ceria' ? $t['series'][1] : $t['a'], true);
        $this->text($slide, 56, 214, 240, 60, 'Agenda', 38, 'FFFFFF', ['bold' => true, 'font' => $t['hfont']]);
        $this->text($slide, 56, 272, 240, 40, count($items) . ' pokok bahasan', 14, self::mix('FFFFFF', $t['dark'], 0.4));
        $items = array_slice($items, 0, 7);
        $rowH = min(64, (self::H - 120) / max(1, count($items)));
        $y = (self::H - $rowH * count($items)) / 2;
        $labels = array_map(static fn ($it) => self::clip($it, 52), $items);
        $fs = max(12, min(19, (int) floor((self::W - 440 - self::M) / (max(array_map('mb_strlen', $labels)) * 0.62))));
        foreach ($items as $i => $it) {
            $cy = $y + $i * $rowH;
            $first = $t['a'];
            $this->rect($slide, 384, $cy + ($rowH - 38) / 2, 38, 38, $i === 0 ? $first : $t['soft'], false, AutoShape::TYPE_OVAL);
            $this->text($slide, 384, $cy + ($rowH - 38) / 2 + 9, 38, 22, sprintf('%02d', $i + 1), 13, $i === 0 ? self::onColor($first, $t['ink']) : $t['p'], ['bold' => true, 'align' => Alignment::HORIZONTAL_CENTER]);
            $label = $labels[$i];
            $this->text($slide, 440, $cy + ($rowH - $fs * 1.4) / 2, self::W - 440 - self::M, $fs * 1.6, $label, $fs, $t['ink'], ['bold' => $i === 0]);
            if ($i < count($items) - 1) {
                $this->rect($slide, 440, $cy + $rowH - 1, self::W - 440 - self::M, 1, $t['line']);
            }
        }
    }

    private function section(Slide $slide, array $s, int $no): void
    {
        $t = $this->t;
        [$ink, $sub] = $this->heroDecor($slide, 'section', $t['style'] === 'teknologi' || $t['style'] === 'elegan' ? $t['dark'] : $t['p']);
        $center = $t['style'] === 'elegan';
        $x = $center ? 130 : self::M;
        $w = $center ? self::W - 260 : ($t['style'] === 'teknologi' ? 560 : 700);
        $align = $center ? Alignment::HORIZONTAL_CENTER : Alignment::HORIZONTAL_LEFT;
        $numColor = in_array($t['style'], ['teknologi', 'elegan'], true) ? $t['a'] : ($t['a'] !== $t['p'] && self::contrast($t['a'], $t['p']) >= 1.8 ? $t['a'] : self::mix('FFFFFF', $t['p'], 0.35));
        $this->text($slide, $x, 150, $center ? $w : 300, 110, sprintf('%02d', $no), 80, $numColor, ['bold' => true, 'align' => $align, 'font' => $t['hfont']]);
        $title = self::clip(preg_replace('/^(bagian|section|bab)\s*\d+\s*[:.\-–]\s*/iu', '', $s['title']), 90);
        $this->text($slide, $x, 268, $w, 130, $title, $this->hfit($title, $w, 120, 38, 22), $ink, ['bold' => true, 'align' => $align, 'font' => $t['hfont']]);
        $lead = implode(' ', array_merge($s['lead'], $s['items']));
        if ($lead !== '') {
            $this->text($slide, $x, 400, $w, 60, self::clip($lead, 180), 16, $sub, ['align' => $align]);
        }
    }

    private function closing(Slide $slide, array $s): void
    {
        $t = $this->t;
        [$ink, $sub] = $this->heroDecor($slide, 'closing');
        $closeTitle = self::clip($s['title'], 60);
        $this->text($slide, 120, 180, self::W - 240, 80, $closeTitle, $this->hfit($closeTitle, self::W - 240, 70, 48, 26), $ink, ['bold' => true, 'align' => Alignment::HORIZONTAL_CENTER, 'font' => $t['hfont']]);
        $this->rect($slide, self::W / 2 - 28, 272, 56, 5, $t['style'] === 'ceria' ? $t['series'][1] : $t['a'], true);
        $lines = array_merge($s['lead'], $s['items']);
        if ($lines) {
            $this->text($slide, 140, 296, self::W - 280, 90, array_map(static fn ($l) => self::clip($l, 110), array_slice($lines, 0, 3)), 17,
                $sub, ['align' => Alignment::HORIZONTAL_CENTER, 'spacing' => 4]);
        }
    }

    /** Paragraf pembuka (lead) di bawah judul; mengembalikan Y berikutnya. */
    private function lead(Slide $slide, array $s, float $y, float $w = 0): float
    {
        if (! $s['lead']) {
            return $y;
        }
        $w = $w ?: self::W - 2 * self::M;
        $txt = self::clip(implode(' ', $s['lead']), 320);
        $size = self::fit([$txt], $w, 64, 17, 13);
        $h = min(70, ceil(mb_strlen($txt) * $size * 0.62 / $w) * $size * 1.62 + 4);
        $this->text($slide, self::M, $y, $w, $h, $txt, $size, $this->t['muted']);

        return $y + $h + 14;
    }

    private function bullets(Slide $slide, array $s): void
    {
        $t = $this->t;
        $y = $this->frame($slide, $s['title']);
        if (! $s['items'] && $s['lead']) {
            $txt = self::clip(implode("\n", $s['lead']), 600);
            $paras = preg_split('/\n/', $txt);
            $size = self::fit($paras, self::W - 2 * self::M - 40, self::H - 80 - $y, 26, 13, 10);
            $this->rect($slide, self::M, $y + 4, 6, min(self::H - 80 - $y, count($paras) * 30 + mb_strlen($txt) / 70 * $size * 1.62), $t['p']);
            $this->text($slide, self::M + 28, $y, self::W - 2 * self::M - 40, self::H - 70 - $y, $paras, $size, $t['ink'], ['spacing' => 10]);

            return;
        }
        $y = $this->lead($slide, $s, $y);
        $items = array_map(static fn ($i) => self::clip($i, 230), $s['items']);
        if (! $items) {
            return;
        }
        // Slide panjang dipecah lebih awal bila 6 poin tidak muat dengan huruf yang masih terbaca.
        $bottom = self::H - 52;
        $w = self::W - 2 * self::M;
        $size = self::fitList($items, $w, $bottom - $y - 4, 24, 12);
        $this->list($slide, self::M, $y + 4, $w, $bottom - $y, $items, $size, $t['p'], $size * 0.8);
    }

    private function cards(Slide $slide, array $s): void
    {
        $t = $this->t;
        $y = $this->frame($slide, $s['title']);
        $items = array_slice($s['items'], 0, 4);
        $n = count($items);
        $gap = 20;
        $w = (self::W - 2 * self::M - ($n - 1) * $gap) / $n;
        $avail = self::H - 60 - $y;
        $details = [];
        foreach ($items as $it) {
            $details[] = (self::labelParts($it) ?? ['', $it])[1];
        }
        $size = min(array_map(static fn ($d) => self::fit([$d], $w - 40, $avail - 150, 18, 11), $details));
        $need = max(array_map(static fn ($d) => ceil(mb_strlen(self::clip($d, 260)) / max(8, floor(($w - 40) / ($size * 0.62)))), $details)) * $size * 1.62;
        $h = min($avail, max(220, 160 + $need));
        $y += ($avail - $h) / 2;
        foreach ($items as $i => $it) {
            [$label, $detail] = self::labelParts($it) ?? [self::clip($it, 30), ''];
            $x = self::M + $i * ($w + $gap);
            $this->rect($slide, $x, $y, $w, $h, $t['soft'], true);
            $this->rect($slide, $x, $y, $w, 6, $t['series'][$i % count($t['series'])], true);
            $this->rect($slide, $x + 20, $y + 26, 40, 40, $t['series'][$i % count($t['series'])], false, AutoShape::TYPE_OVAL);
            $this->text($slide, $x + 20, $y + 36, 40, 22, (string) ($i + 1), 15, 'FFFFFF', ['bold' => true, 'align' => Alignment::HORIZONTAL_CENTER]);
            $this->text($slide, $x + 20, $y + 80, $w - 40, 50, self::clip($label, 50), self::fit([$label], $w - 40, 46, 19, 13), $t['ink'], ['bold' => true]);
            if ($detail !== '') {
                $this->text($slide, $x + 20, $y + 134, $w - 40, $h - 150, self::clip(self::ucfirst($detail), 260), $size, $t['body']);
            }
        }
    }

    /**
     * Kartu KPI (maks. 4; nilai "**…**" = kartu sorotan berwarna) + baris "Label: penjelasan" di bawahnya
     * (gaya ringkasan eksekutif) atau poin biasa.
     */
    private function stats(Slide $slide, array $s): void
    {
        $t = $this->t;
        $y = $this->frame($slide, $s['title']);
        $y = $this->lead($slide, $s, $y);
        $stats = [];
        $other = [];
        foreach ($s['items'] as $it) {
            if (($st = self::statParts($it)) && count($stats) < 4) {
                $stats[] = [$st[0], $st[1], str_starts_with($it, '!')];
            } else {
                $other[] = ltrim($it, '!');
            }
        }
        $n = max(1, count($stats));
        $gap = 18;
        $w = (self::W - 2 * self::M - ($n - 1) * $gap) / $n;
        $avail = self::H - 60 - $y;
        $valSize = 40;
        foreach ($stats as [$val]) {
            $valSize = min($valSize, max(20, (int) floor(($w - 44) / (mb_strlen(self::clip($val, 16)) * 0.6))));
        }
        $labelSize = min(array_map(static fn ($st) => self::fit([$st[1]], $w - 44, 60, 15, 11), $stats ?: [['', '']]));
        $labelLines = max(array_map(static fn ($st) => max(1, (int) ceil(mb_strlen($st[1]) * $labelSize * 0.6 / ($w - 44))), $stats ?: [['', '']]));
        $h = min($other ? 150 : 210, max(110, 30 + $valSize * 1.35 + 8 + $labelLines * $labelSize * 1.45 + 24));
        if (! $other) {
            $y += max(0, ($avail - $h) / 2 - 20);
        }
        foreach ($stats as $i => [$val, $label, $hi]) {
            $x = self::M + $i * ($w + $gap);
            $this->rect($slide, $x, $y, $w, $h, $hi ? self::mix($t['p'], $t['dark'], 0.3) : $t['soft']);
            $this->text($slide, $x + 22, $y + 24, $w - 40, $valSize * 1.4, self::clip($val, 16), $valSize, $hi ? 'FFFFFF' : $t['p'], ['bold' => true]);
            $this->text($slide, $x + 22, $y + 30 + $valSize * 1.35, $w - 44, $h - $valSize * 1.35 - 40, self::clip(self::ucfirst($label), 110), $labelSize,
                $hi ? self::mix('FFFFFF', $t['p'], 0.15) : $t['body']);
        }
        if ($other) {
            $yy = $y + $h + 26;
            $this->labelRows($slide, array_slice($other, 0, 4), self::M, $yy, self::W - 2 * self::M, self::H - 56 - $yy);
        }
    }

    /** Baris "Label  penjelasan" (label tebal berwarna di kolom kiri); butir tanpa label menjadi poin biasa. */
    private function labelRows(Slide $slide, array $items, float $x, float $y, float $w, float $h): void
    {
        $t = $this->t;
        $parts = array_map(static fn ($i) => self::labelParts($i), $items);
        if (count(array_filter($parts)) < count($items)) {
            $items = array_map(static fn ($i) => self::clip($i, 180), $items);
            $this->list($slide, $x, $y, $w, $h, $items, self::fitList($items, $w, $h, 17, 11), $t['p'], 8);

            return;
        }
        $labelW = min(200, max(110, max(array_map(static fn ($p) => mb_strlen($p[0]), $parts)) * 9.5 + 10));
        $descW = $w - $labelW - 20;
        $n = count($items);
        $rowH = min(64, $h / $n);
        $size = min(array_map(static fn ($p) => self::fit([$p[1]], $descW, $rowH - 8, 16, 10), $parts));
        foreach ($parts as $i => [$label, $desc]) {
            $yy = $y + $i * $rowH;
            $this->text($slide, $x, $yy, $labelW, $rowH, self::clip($label, 32), min(17, $size + 1), $t['p'], ['bold' => true]);
            $this->text($slide, $x + $labelW + 20, $yy, $descW, $rowH, self::clip(self::ucfirst($desc), 220), $size, $t['body']);
        }
    }

    private function rows(Slide $slide, array $s): void
    {
        $y = $this->frame($slide, $s['title']);
        $y = $this->lead($slide, $s, $y);
        $this->labelRows($slide, array_slice(array_map(static fn ($i) => ltrim($i, '!'), $s['items']), 0, 7), self::M, $y + 6, self::W - 2 * self::M, self::H - 62 - $y);
    }

    /** Daftar tindakan bernomor: lingkaran nomor, label tebal, penjelasan di kolom kanan. */
    private function actions(Slide $slide, array $s): void
    {
        $t = $this->t;
        $y = $this->frame($slide, $s['title']);
        $y = $this->lead($slide, $s, $y);
        $items = array_slice(array_map(static fn ($i) => ltrim($i, '!'), $s['items']), 0, 6);
        $n = count($items);
        $avail = self::H - 56 - $y;
        $rowH = min(76, $avail / $n);
        $parts = array_map(static fn ($i) => self::labelParts($i) ?? [self::clip($i, 60), ''], $items);
        $hasDesc = (bool) array_filter(array_column($parts, 1));
        $labelW = $hasDesc ? 270 : self::W - 2 * self::M - 60;
        $descX = self::M + 58 + $labelW + 14;
        $descW = self::W - self::M - $descX;
        $labelSize = min(array_map(static fn ($p) => self::fit([$p[0]], $labelW, $rowH - 14, 18, 12), $parts));
        $descSize = $hasDesc ? min(array_map(static fn ($p) => self::fit([$p[1]], $descW, $rowH - 10, 15, 10), $parts)) : 12;
        $d = min(40, $rowH - 16);
        foreach ($parts as $i => [$label, $desc]) {
            $cy = $y + $i * $rowH;
            $this->rect($slide, self::M, $cy + ($rowH - $d) / 2, $d, $d, $t['p'], false, AutoShape::TYPE_OVAL);
            $this->text($slide, self::M, $cy + ($rowH - $d) / 2, $d, $d, (string) ($i + 1), $d * 0.42, 'FFFFFF', ['bold' => true, 'align' => Alignment::HORIZONTAL_CENTER, 'middle' => true]);
            $this->text($slide, self::M + 58, $cy, $labelW, $rowH, self::clip($label, 70), $labelSize, $t['p'], ['bold' => true, 'middle' => true]);
            if ($desc !== '') {
                $this->text($slide, $descX, $cy, $descW, $rowH, self::clip(self::ucfirst($desc), 220), $descSize, $t['body'], ['middle' => true]);
            }
            if ($i < $n - 1) {
                $this->rect($slide, self::M + 58, $cy + $rowH - 1, self::W - 2 * self::M - 58, 1, $t['line']);
            }
        }
    }

    /** Warna bertingkat dari aksen terang ke gelap (untuk proses/piramida/siklus). */
    private function shade(int $i, int $n): string
    {
        $t = $this->t;
        $k = $n > 1 ? $i / ($n - 1) : 0.5;

        return self::mix(self::mix($t['p'], 'FFFFFF', 0.28), self::mix($t['p'], $t['dark'], 0.38), $k);
    }

    /** Butir → [label, penjelasan] dari "Tahap 1: …" atau "Label: …". */
    private static function pair(string $item): array
    {
        $item = ltrim($item, '!');
        $p = self::stepParts($item) ?? self::labelParts($item) ?? ['', $item];
        // "Tahap 1: Riset — wawancara pelanggan" → label "Riset", keterangan sisanya
        if (preg_match('/^(tahap|langkah|fase|step)\b/iu', $p[0]) && preg_match('/^(.{2,40}?)\s*(?:—|–|:| - )\s*(.{3,})$/u', $p[1], $m)) {
            return [trim($m[1]), trim($m[2]), $p[0]];
        }

        return [$p[0], $p[1], ''];
    }

    /** Proses: panah chevron berurutan berisi nama tahap, penjelasan di bawah masing-masing. */
    private function process(Slide $slide, array $s): void
    {
        $t = $this->t;
        $y = $this->frame($slide, $s['title']);
        $y = $this->lead($slide, $s, $y);
        $items = array_slice($s['items'], 0, 6);
        $n = count($items);
        $w = self::W - 2 * self::M;
        $over = 14;
        $cw = ($w + $over * ($n - 1)) / $n;
        $ch = 62;
        $y += 10;
        $pairs = array_map([self::class, 'pair'], $items);
        $labelSize = min(array_map(static fn ($p) => self::fit([$p[0] !== '' ? $p[0] : 'Tahap'], $cw - 40, $ch - 10, 16, 10), $pairs));
        $descW = $cw - $over - 12;
        $descH = self::H - 70 - ($y + $ch + 24);
        $descSize = min(array_map(static fn ($p) => self::fit([$p[1]], $descW - 24, $descH - 46, 15, 10), $pairs));
        // Tinggi kartu mengikuti isi terpanjang, dan proses dipusatkan vertikal bila ruang tersisa.
        $lines = max(array_map(static fn ($p) => ceil(mb_strlen($p[1]) * $descSize * 0.6 / ($descW - 24)), $pairs));
        $fitH = min($descH, max(110, 60 + $lines * $descSize * 1.5));
        $y += max(0, ($descH - $fitH) / 2 - 10);
        $descH = $fitH;
        foreach ($pairs as $i => [$label, $desc, $kicker]) {
            $x = self::M + $i * ($cw - $over);
            $c = $this->shade($i, $n);
            $this->rect($slide, $x, $y, $cw, $ch, $c, false, $i === 0 ? AutoShape::TYPE_PENTAGON : AutoShape::TYPE_CHEVRON);
            $this->text($slide, $x + ($i === 0 ? 14 : 26), $y, $cw - 46, $ch, self::clip($label !== '' ? $label : 'Tahap ' . ($i + 1), 34), $labelSize, 'FFFFFF',
                ['bold' => true, 'middle' => true, 'align' => Alignment::HORIZONTAL_CENTER]);
            $dx = $x + ($i === 0 ? 0 : $over / 2);
            $dy = $y + $ch + 22;
            $this->rect($slide, $dx, $dy, $descW, $descH, $t['soft']);
            $this->rect($slide, $dx, $dy, $descW, 4, $c);
            $this->text($slide, $dx + 12, $dy + 16, $descW - 24, 20, $kicker !== '' ? mb_strtoupper(self::clip($kicker, 18)) : sprintf('%02d', $i + 1), 11, $c, ['bold' => true]);
            $this->text($slide, $dx + 12, $dy + 40, $descW - 24, $descH - 48, self::clip(self::ucfirst($desc), 170), $descSize, $t['body']);
        }
    }

    /**
     * Piramida (puncak sempit di atas) atau corong ($funnel: lebar di atas). Tingkatan bertrapesium di kiri,
     * label + penjelasan sejajar tiap tingkat di kanan.
     */
    private function pyramid(Slide $slide, array $s, bool $funnel): void
    {
        $t = $this->t;
        $y = $this->frame($slide, $s['title']);
        $y = $this->lead($slide, $s, $y);
        $items = array_slice($s['items'], 0, 6);
        $n = count($items);
        $avail = self::H - 60 - $y;
        $gap = 6;
        $lh = min(84, ($avail - ($n - 1) * $gap) / $n);
        $y += ($avail - ($lh * $n + $gap * ($n - 1))) / 2;
        // Trapesium bawaan PowerPoint menjorok 25% tinggi di tiap sisi; lebar tiap tingkat dihitung agar sisi miringnya menyambung.
        $step = 0.5 * $lh + 0.5 * $gap;
        $base = $lh + $step * ($n - 1);
        $cx = self::M + max($base, 260) / 2;
        $pairs = array_map([self::class, 'pair'], $items);
        $textX = self::M + max($base, 260) + 50;
        $textW = self::W - self::M - $textX;
        $descSize = min(array_map(static fn ($p) => self::fit([$p[1]], $textW, $lh - 26, 15, 10), $pairs));
        foreach ($pairs as $i => [$label, $desc]) {
            $level = $funnel ? $n - 1 - $i : $i;           // indeks lebar (0 = tersempit)
            $lw = $lh + $step * $level;
            $yy = $y + $i * ($lh + $gap);
            $c = $this->shade($i, $n);
            $shape = $this->rect($slide, $cx - $lw / 2, $yy, $lw, $lh, $c, false, AutoShape::TYPE_TRAPEZOID);
            if ($funnel) {
                $shape->setRotation(180);
            }
            $this->text($slide, $cx - $lw / 2, $yy, $lw, $lh, (string) ($i + 1), min(22, $lh * 0.4), 'FFFFFF', ['bold' => true, 'middle' => true, 'align' => Alignment::HORIZONTAL_CENTER]);
            $edge = $cx + $lw / 2 - $lh * 0.125;
            $this->rect($slide, $edge + 8, $yy + 12, $textX - $edge - 30, 1, $t['line']);
            $this->rect($slide, $textX - 22, $yy + 8, 9, 9, $c, false, AutoShape::TYPE_OVAL);
            $this->text($slide, $textX, $yy + 2, $textW, 22, self::clip($label !== '' ? $label : $desc, 48), 16, $c === self::mix($t['p'], 'FFFFFF', 0.28) ? $t['p'] : $c, ['bold' => true]);
            if ($label !== '') {
                $this->text($slide, $textX, $yy + 24, $textW, $lh - 24, self::clip(self::ucfirst($desc), 160), $descSize, $t['body']);
            }
        }
    }

    /** Siklus: simpul bernomor mengelilingi cincin, penjelasan di kanan. */
    private function cycle(Slide $slide, array $s): void
    {
        $t = $this->t;
        $y = $this->frame($slide, $s['title']);
        $y = $this->lead($slide, $s, $y);
        $items = array_slice($s['items'], 0, 6);
        $n = count($items);
        $avail = self::H - 60 - $y;
        $r = min(130, $avail / 2 - 36);
        $cx = self::M + $r + 40;
        $cy = $y + $avail / 2;
        $ring = $slide->createAutoShape()->setType(AutoShape::TYPE_OVAL);
        $ring->setOffsetX((int) round($cx - $r))->setOffsetY((int) round($cy - $r))->setWidth((int) round(2 * $r))->setHeight((int) round(2 * $r));
        $ring->getFill()->setFillType(Fill::FILL_NONE);
        $ring->getOutline()->setWidth(3)->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $t['line']));
        $this->rect($slide, $cx - $r * 0.55, $cy - $r * 0.55, $r * 1.1, $r * 1.1, $t['soft'], false, AutoShape::TYPE_OVAL);
        $this->text($slide, $cx - $r * 0.5, $cy - 24, $r, 48, [[[(string) $n, ['bold' => true, 'size' => 28, 'color' => $t['p']]]], [['tahap berulang', ['size' => 11, 'color' => $t['muted']]]]],
            12, $t['muted'], ['align' => Alignment::HORIZONTAL_CENTER]);
        $pairs = array_map([self::class, 'pair'], $items);
        $d = 54;
        foreach ($pairs as $i => $p) {
            $ang = -M_PI / 2 + 2 * M_PI * $i / $n;
            $x = $cx + $r * cos($ang);
            $yy = $cy + $r * sin($ang);
            $c = $this->shade($i, $n);
            $this->rect($slide, $x - $d / 2 - 4, $yy - $d / 2 - 4, $d + 8, $d + 8, 'FFFFFF', false, AutoShape::TYPE_OVAL);
            $this->rect($slide, $x - $d / 2, $yy - $d / 2, $d, $d, $c, false, AutoShape::TYPE_OVAL);
            $this->text($slide, $x - $d / 2, $yy - $d / 2, $d, $d, (string) ($i + 1), 20, 'FFFFFF', ['bold' => true, 'middle' => true, 'align' => Alignment::HORIZONTAL_CENTER]);
        }
        $textX = $cx + $r + 70;
        $textW = self::W - self::M - $textX;
        $rowH = min(70, $avail / $n);
        $ty = $cy - $rowH * $n / 2;
        $descSize = min(array_map(static fn ($p) => self::fit([$p[1]], $textW - 40, $rowH - 26, 14, 10), $pairs));
        foreach ($pairs as $i => [$label, $desc]) {
            $yy = $ty + $i * $rowH;
            $c = $this->shade($i, $n);
            $this->rect($slide, $textX, $yy + 2, 26, 26, $c, false, AutoShape::TYPE_OVAL);
            $this->text($slide, $textX, $yy + 2, 26, 26, (string) ($i + 1), 12, 'FFFFFF', ['bold' => true, 'middle' => true, 'align' => Alignment::HORIZONTAL_CENTER]);
            $this->text($slide, $textX + 38, $yy, $textW - 40, 22, self::clip($label !== '' ? $label : $desc, 44), 16, $t['ink'], ['bold' => true]);
            if ($label !== '') {
                $this->text($slide, $textX + 38, $yy + 22, $textW - 40, $rowH - 24, self::clip(self::ucfirst($desc), 130), $descSize, $t['body']);
            }
        }
    }

    private function timeline(Slide $slide, array $s): void
    {
        $t = $this->t;
        $y = $this->frame($slide, $s['title']);
        $y = $this->lead($slide, $s, $y);
        $steps = array_values(array_filter(array_map([self::class, 'stepParts'], $s['items'])));
        $n = count($steps);
        if ($n > 5) {
            $cols = (int) ceil($n / 2);
            $gap = 16;
            $cw = (self::W - 2 * self::M - ($cols - 1) * $gap) / $cols;
            $ch = (self::H - 70 - $y - $gap) / 2;
            $size = min(array_map(static fn ($st) => self::fit([$st[1]], $cw - 32, $ch - 66, 20, 10), $steps));
            foreach ($steps as $i => [$when, $what]) {
                $x = self::M + ($i % $cols) * ($cw + $gap);
                $yy = $y + intdiv($i, $cols) * ($ch + $gap);
                $c = $t['series'][$i % count($t['series'])];
                $this->rect($slide, $x, $yy, $cw, $ch, $t['soft'], true);
                $this->rect($slide, $x + 16, $yy + 18, 30, 30, $c, false, AutoShape::TYPE_OVAL);
                $this->text($slide, $x + 16, $yy + 24, 30, 20, (string) ($i + 1), 13, 'FFFFFF', ['bold' => true, 'align' => Alignment::HORIZONTAL_CENTER]);
                $this->text($slide, $x + 54, $yy + 22, $cw - 66, 24, self::clip($when, 20), 14, $c, ['bold' => true]);
                $this->text($slide, $x + 16, $yy + 60, $cw - 32, $ch - 66, self::clip(self::ucfirst($what), 110), $size, $t['body']);
                if ($i % $cols < $cols - 1 && $i < $n - 1) {
                    $this->rect($slide, $x + $cw + 3, $yy + $ch / 2 - 5, 10, 10, $t['line'], false, AutoShape::TYPE_CHEVRON);
                }
            }

            return;
        }
        $colW = (self::W - 2 * self::M) / $n;
        $lineY = $y + (self::H - 60 - $y) / 2 - 20;
        $this->rect($slide, self::M + $colW / 2, $lineY - 2, $colW * ($n - 1), 4, $t['line']);
        $size = min(array_map(static fn ($st) => self::fit([$st[1]], $colW - 16, 96, 17, 10), $steps));
        $longest = max(array_map(static fn ($st) => max(array_map('mb_strlen', preg_split('/\s+/u', $st[1]))), $steps));
        $size = min($size, max(10, (int) floor(($colW - 20) / ($longest * 0.6))));
        foreach ($steps as $i => [$when, $what]) {
            $cx = self::M + $colW * $i + $colW / 2;
            $c = $t['series'][$i % count($t['series'])];
            $this->rect($slide, $cx - 13, $lineY - 13, 26, 26, 'FFFFFF', false, AutoShape::TYPE_OVAL);
            $this->rect($slide, $cx - 9, $lineY - 9, 18, 18, $c, false, AutoShape::TYPE_OVAL);
            $up = $i % 2 === 0;
            $this->text($slide, $cx - $colW / 2 + 6, $up ? $lineY - 58 : $lineY + 26, $colW - 12, 26, self::clip($when, 22), 15, $c, ['bold' => true, 'align' => Alignment::HORIZONTAL_CENTER]);
            $this->text($slide, $cx - $colW / 2 + 8, $up ? $lineY + 26 : $lineY - 128, $colW - 16, 100, self::clip($what, 110), $size, $t['body'],
                ['align' => Alignment::HORIZONTAL_CENTER]);
        }
    }

    private function columns(Slide $slide, array $s): void
    {
        $t = $this->t;
        $y = $this->frame($slide, $s['title']);
        $y = $this->lead($slide, $s, $y);
        $cols = array_slice($s['columns'], 0, 3);
        $n = count($cols);
        $gap = 24;
        $w = (self::W - 2 * self::M - ($n - 1) * $gap) / $n;
        $avail = self::H - 56 - $y;
        $h = $avail;
        $all = array_merge(...array_map(static fn ($c) => array_map(static fn ($i) => self::clip($i, 150), array_slice($c['items'], 0, 6)), $cols)) ?: [''];
        $maxItems = max(1, max(array_map(static fn ($c) => count(array_slice($c['items'], 0, 6)), $cols)));
        $size = 11;
        for ($try = 19; $try >= 11; $try--) {
            $need = 0;
            foreach ($cols as $c) {
                $hh = 0;
                foreach (array_slice($c['items'], 0, 6) as $it) {
                    $hh += max(1, ceil(mb_strlen(self::clip($it, 150)) / max(8, floor(($w - 60) / ($try * 0.62))))) * $try * 1.62 + 12;
                }
                $need = max($need, $hh);
            }
            if ($need + 90 <= $avail) {
                $size = $try;
                break;
            }
        }
        $h = min($avail, max(200, $need + 96));
        foreach ($cols as $i => $c) {
            $x = self::M + $i * ($w + $gap);
            $head = $n === 2 && $i === 0 ? self::mix($t['muted'], 'FFFFFF', 0.15) : $t['series'][($n === 2 ? 0 : $i) % count($t['series'])];
            $this->rect($slide, $x, $y, $w, $h, $t['soft'], true);
            $this->rect($slide, $x, $y, $w, 52, $head, true);
            $this->rect($slide, $x, $y + 30, $w, 22, $head);
            $this->text($slide, $x + 20, $y + 14, $w - 40, 28, self::clip($c['title'], 40), 18, 'FFFFFF', ['bold' => true]);
            $this->list($slide, $x + 22, $y + 70, $w - 44, $h - 84, array_map(static fn ($i) => self::clip($i, 150), array_slice($c['items'], 0, 6)), $size, $head, 8);
        }
    }

    private function quote(Slide $slide, array $s): void
    {
        $t = $this->t;
        $this->frame($slide, $s['title']);
        $q = $s['quote'];
        $who = '';
        if (preg_match('/^(.*?)\s*[—–-]{1,2}\s*([^—–\-"”]{2,60})$/us', $q, $m)) {
            [$q, $who] = [trim($m[1]), trim($m[2])];
        }
        $q = self::clip(trim($q, " \"“”'"), 300);
        $this->rect($slide, self::M, 150, self::W - 2 * self::M, 300, $t['soft'], true);
        $this->text($slide, self::M + 36, 150, 80, 100, '“', 110, $t['p'], ['bold' => true]);
        $size = self::fit([$q], self::W - 2 * self::M - 200, 190, 28, 15);
        $this->text($slide, self::M + 120, 190, self::W - 2 * self::M - 180, 200, $q, $size, $t['ink'], ['italic' => true]);
        if ($who !== '') {
            $this->text($slide, self::M + 120, 400, 500, 26, '— ' . $who, 15, $t['p'], ['bold' => true]);
        }
    }

    private function tableSlide(Slide $slide, array $s): void
    {
        $t = $this->t;
        $y = $this->frame($slide, $s['title']);
        $y = $this->lead($slide, $s, $y);
        $w = self::W - 2 * self::M;
        $avail = self::H - 56 - $y - ($s['items'] ? 50 : 0);
        $this->drawTable($slide, $s['table'], self::M, $y, $w, $avail);
        if ($s['items']) {
            $txt = self::clip(implode('  ·  ', array_map(static fn ($i) => ltrim($i, '!'), $s['items'])), 200);
            $this->text($slide, self::M, self::H - 92, $w, 40, [[['Catatan: ', ['bold' => true, 'color' => $t['p']]], [$txt, []]]], 13, $t['muted']);
        }
    }

    /**
     * Tabel bergaya laporan: kepala gelap, baris bergaris tipis, baris Total tebal, kolom angka rata kanan,
     * kolom selisih/perubahan diwarnai. Mengembalikan tinggi yang dipakai.
     */
    private function drawTable(Slide $slide, array $rows, float $x, float $y, float $w, float $avail, int $maxRows = 13): float
    {
        $t = $this->t;
        $rows = array_slice($rows, 0, $maxRows);
        $cols = max(1, min(8, max(array_map('count', $rows))));
        $rowH = max(22, min(36, $avail / count($rows)));
        $size = $rowH >= 32 ? 13 : ($rowH >= 27 ? 12 : ($rowH >= 24 ? 11 : 10));
        if ($w < 420) {
            $size = min($size, 11);
        }
        // Lebar kolom: kebutuhan minimum agar teks terpanjang (kepala tebal) muat, sisa ruang dibagi rata.
        $need = array_fill(0, $cols, 30.0);
        foreach ($rows as $ri => $r) {
            for ($c = 0; $c < $cols; $c++) {
                $len = min(34, mb_strlen((string) ($r[$c] ?? '')));
                // ukuran huruf dalam pt → px (×1,333); lebar rata-rata karakter Calibri ±0,55 em (tebal ±0,6 em)
                $need[$c] = max($need[$c], $len * $size * 1.333 * ($ri === 0 ? 0.68 : 0.58) + 26);
            }
        }
        while (array_sum($need) > $w && $size > 9) {
            $size--;
            $need = array_map(static fn ($v) => $v * ($size / ($size + 1)), $need);
        }
        $extra = max(0, $w - array_sum($need)) / $cols;
        $lens = array_map(static fn ($v) => $v + $extra, $need);
        $sum = array_sum($lens);
        $numeric = [];
        $delta = [];
        for ($c = 0; $c < $cols; $c++) {
            $vals = array_slice(array_column($rows, $c), 1);
            $numeric[$c] = $c > 0 && $vals && count(array_filter($vals, static fn ($v) => self::number((string) $v) !== null)) >= count($vals) * 0.7;
            $delta[$c] = $numeric[$c] && preg_match('/selisih|perubahan|growth|pertumbuhan|naik|turun|delta|\bvs\b|yoy|mom|beda/iu', (string) ($rows[0][$c] ?? ''));
        }
        $head = self::mix($t['p'], $t['dark'], 0.3);
        $tbl = $slide->createTableShape($cols)->setWidth((int) $w)->setOffsetX((int) $x)->setOffsetY((int) $y);
        foreach ($rows as $ri => $r) {
            $row = $tbl->createRow()->setHeight((int) $rowH);
            $isTotal = $ri > 0 && preg_match('/^(total|jumlah|grand total|rata-rata)\b/iu', (string) ($r[0] ?? ''));
            for ($c = 0; $c < $cols; $c++) {
                $cell = $row->nextCell();
                $cell->setWidth((int) round($w * $lens[$c] / $sum));
                $val = (string) ($r[$c] ?? '');
                $p = $cell->getActiveParagraph();
                $p->getAlignment()->setHorizontal($numeric[$c] ? Alignment::HORIZONTAL_RIGHT : Alignment::HORIZONTAL_LEFT)->setVertical(Alignment::VERTICAL_CENTER)
                    ->setMarginLeft(8)->setMarginRight(8);
                $color = $ri === 0 ? 'FFFFFF' : $t['body'];
                $bold = $ri === 0 || $isTotal;
                if ($ri > 0 && $delta[$c] && ! $isTotal && preg_match('/^\s*\+/', $val) && (self::number($val) ?? 0) != 0) {
                    [$color, $bold] = [$t['p'], true];   // kenaikan disorot warna aksen
                }
                $run = $cell->createTextRun(self::clip($val, 60));
                $run->getFont()->setName(self::FONT)->setSize($size)->setBold($bold)->setColor(new Color('FF' . $color));
                $fill = $ri === 0 ? $head : ($isTotal ? self::mix($t['soft'], $t['line'], 0.35) : 'FFFFFF');
                $cell->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $fill));
                $b = $cell->getBorders();
                foreach ([$b->getLeft(), $b->getRight()] as $bd) {
                    $bd->setLineWidth(0)->setColor(new Color('FF' . $fill));
                }
                $b->getTop()->setLineWidth(1)->setColor(new Color('FF' . ($ri <= 1 ? $head : $t['line'])));
                $b->getBottom()->setLineWidth(1)->setColor(new Color('FF' . ($ri === 0 ? $head : $t['line'])));
            }
        }

        return $rowH * count($rows);
    }

    private function chartSlide(Slide $slide, array $s): void
    {
        $t = $this->t;
        $y = $this->frame($slide, $s['title']);
        [$cats, $series] = self::chartData($s['table']);
        $kind = $s['chart'] ?: (count($series) === 1 && count($cats) <= 6 && preg_match('/komposisi|proporsi|pangsa|share|porsi|distribusi/iu', $s['title']) ? 'doughnut'
            : (count($cats) >= 6 && preg_match('/tren|bulan|tahun|periode|minggu/iu', $s['title'] . ' ' . ($s['table'][0][0] ?? '')) ? 'line' : 'column'));
        $side = array_merge($s['lead'], $s['items']);
        $sideTable = $s['tables'][1] ?? null;     // tabel kedua = rincian di samping grafik
        $w = self::W - 2 * self::M;
        $chartW = $sideTable ? $w * 0.5 : ($side ? $w * 0.6 : $w);
        $h = self::H - 52 - $y;
        // Warna seri: "Plan/Target vs Actual" → rencana abu-abu, realisasi warna aksen (gaya laporan).
        $colors = $t['series'];
        $names = array_keys($series);
        if (count($series) === 2 && preg_match('/plan|target|rencana|anggaran|budget|proyeksi|estimasi|sebelum|lalu|lama|baseline|rkap/iu', (string) $names[0])) {
            $colors = [self::mix($t['muted'], 'FFFFFF', 0.55), $t['p']];
        } elseif (count($series) === 1) {
            $colors = [$t['p']];
        }

        $isPie = in_array($kind, ['pie', 'doughnut'], true);
        if (! $isPie && count($series) > 1) {
            $y += 10;   // ruang legenda di atas grafik
            $h -= 10;
        }
        $chart = $slide->createChartShape()->setOffsetX(self::M)->setOffsetY((int) $y)->setWidth((int) ($isPie ? $chartW * 0.56 : $chartW))->setHeight((int) $h);
        $chart->setIncludeSpreadsheet(true);
        $chart->getTitle()->setVisible(false);
        $chart->getFill()->setFillType(Fill::FILL_NONE);
        $chart->getBorder()->setLineStyle(\PhpOffice\PhpPresentation\Style\Border::LINE_NONE);
        $font = (new Font())->setName(self::FONT)->setSize(11)->setColor(new Color('FF' . $t['muted']));
        $type = match ($kind) {
            'line' => new Line(),
            'area' => new Area(),
            'pie' => new Pie(),
            'doughnut' => (new Doughnut())->setHoleSize(58),
            default => new Bar(),
        };
        if ($type instanceof Bar) {
            $type->setBarDirection($kind === 'bar' ? AbstractTypeBar::DIRECTION_HORIZONTAL : AbstractTypeBar::DIRECTION_VERTICAL);
            $type->setBarGrouping($kind === 'stacked' ? AbstractTypeBar::GROUPING_STACKED : AbstractTypeBar::GROUPING_CLUSTERED);
            $type->setGapWidthPercent(count($series) > 1 ? 80 : 60);
            if ($kind === 'stacked') {
                $type->setOverlapWidthPercent(100);
            }
        }
        $max = 0.0;
        foreach ($series as $vals) {
            $max = max($max, ...array_map('abs', $vals));
        }
        $fractional = (bool) array_filter(array_merge(...array_values($series)), static fn ($v) => floor($v) != $v);
        $fmt = $fractional && $max < 100000 ? '#,##0.0' : '#,##0';
        $si = 0;
        foreach (array_slice($series, 0, $isPie ? 1 : 6, true) as $name => $vals) {
            $data = [];
            foreach ($cats as $ci => $cat) {
                $data[$cat !== '' ? $cat : (string) ($ci + 1)] = $vals[$ci];
            }
            $ser = new Series((string) $name, $data);
            $color = $colors[$si % count($colors)];
            $ser->setShowSeriesName(false)->setShowCategoryName(false)->setShowLegendKey(false)->setShowPercentage(false)->setShowLeaderLines(false);
            $ser->setFont((new Font())->setName(self::FONT)->setSize(11)->setBold(true)->setColor(new Color('FF' . ($isPie ? 'FFFFFF' : $t['body']))));
            if ($isPie) {
                $ser->setShowValue(false)->setShowPercentage(true);
                foreach (array_keys($cats) as $ci) {
                    $ser->getDataPointFill($ci)->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $t['series'][$ci % count($t['series'])]));
                }
            } else {
                $ser->setShowValue(((count($series) === 1 && count($cats) <= 12) || (count($series) === 2 && count($cats) <= 8)) && $kind !== 'stacked' && $kind !== 'area');
                $ser->setDlblNumFormat($fmt);
                if ($kind === 'line') {
                    $ser->setOutline(new \PhpOffice\PhpPresentation\Style\Outline());
                    $ser->getOutline()->setWidth(3)->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $color));
                    $ser->getMarker()->setSymbol(Marker::SYMBOL_CIRCLE)->setSize(7);
                    $ser->getMarker()->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $color));
                    $ser->setLabelPosition(Series::LABEL_TOP);
                } else {
                    $ser->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $color));
                    $ser->setLabelPosition($kind === 'bar' || $kind === 'column' ? Series::LABEL_OUTSIDEEND : Series::LABEL_CENTER);
                }
            }
            $type->addSeries($ser);
            $si++;
        }
        $plot = $chart->getPlotArea();
        $plot->setType($type);
        if (! $isPie) {
            $grid = new Gridlines();
            $grid->getOutline()->setWidth(1)->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $t['line']));
            foreach ([$plot->getAxisX(), $plot->getAxisY()] as $ax) {
                $ax->setTitle('')->setTickLabelFont(clone $font);
                $ax->getOutline()->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $t['line']));
            }
            $plot->getAxisY()->setMajorGridlines($grid)->setFormatCode($max >= 10 ? '#,##0' : $fmt);
            if ($kind === 'bar') {
                $plot->getAxisX()->setIsReversedOrder(true);
            }
        }
        // Legenda bawaan ditulis tanpa posisi (sebagian aplikasi menaruhnya di pojok kiri atas menimpa grafik),
        // jadi legenda digambar sendiri sebagai bentuk biasa.
        $chart->getLegend()->setVisible(false);
        if ($isPie) {
            $first = reset($series);
            $sum = array_sum(array_map('abs', $first)) ?: 1;
            $lx = self::M + $chartW * 0.58;
            $lw = $chartW * 0.42;
            $n = min(8, count($cats));
            $rowH = min(44, ($h - 20) / max(1, $n));
            $ly = $y + ($h - $rowH * $n) / 2;
            foreach (array_slice($cats, 0, $n) as $ci => $cat) {
                $c = $t['series'][$ci % count($t['series'])];
                $this->rect($slide, $lx, $ly + $ci * $rowH + 6, 14, 14, $c, true);
                $this->text($slide, $lx + 24, $ly + $ci * $rowH + 2, $lw - 100, 22, self::clip($cat, 28), 14, $t['body']);
                $pct = round(abs($first[$ci]) / $sum * 100);
                $this->text($slide, $lx + $lw - 70, $ly + $ci * $rowH + 1, 64, 22, $pct . '%', 16, $t['ink'], ['bold' => true, 'align' => Alignment::HORIZONTAL_RIGHT]);
            }
            if ($kind === 'doughnut' && ! preg_match('/%|persen|porsi|pangsa|share|proporsi|komposisi/iu', (string) array_key_first($series))) {
                // Total di tengah donat, mis. "452 / baris".
                $pw = $chartW * 0.56;
                $unit = mb_strtolower(trim(preg_replace('/\(.*?\)/u', '', (string) array_key_first($series))));
                $total = self::fmtNum(array_sum($first));
                $this->text($slide, self::M + $pw / 2 - 70, $y + $h / 2 - 26, 140, 52,
                    [[[$total, ['bold' => true, 'size' => mb_strlen($total) > 7 ? 18 : 26, 'color' => $t['ink']]]], [[self::clip($unit, 18), ['size' => 11, 'color' => $t['muted']]]]],
                    12, $t['muted'], ['align' => Alignment::HORIZONTAL_CENTER]);
            }
        } elseif (count($series) > 1) {
            $lx = self::M + $chartW;
            foreach (array_reverse(array_keys($series), true) as $si2 => $name) {
                $label = self::clip((string) $name, 22);
                $lw = mb_strlen($label) * 7.5 + 34;
                $lx -= $lw;
                $this->rect($slide, $lx, $y - 22, 12, 12, $colors[$si2 % count($colors)], true);
                $this->text($slide, $lx + 18, $y - 25, $lw - 18, 18, $label, 12, $t['body']);
            }
        }

        if ($side || $sideTable) {
            $this->chartSide($slide, $s, self::M + $chartW + 24, $y, $w - $chartW - 24, $h, $sideTable, $side);
        }
    }

    /**
     * Panel di samping grafik: tabel rincian (tabel kedua), kartu KPI ("nilai | keterangan"), dan/atau
     * kotak penjelasan ("Judul: isi" → judul tebal + paragraf; selain itu daftar insight).
     */
    private function chartSide(Slide $slide, array $s, float $x, float $y, float $pw, float $h, ?array $table, array $side): void
    {
        $t = $this->t;
        $bottom = $y + $h;
        $stats = [];
        $text = [];
        foreach ($side as $it) {
            if (($st = self::statParts($it)) && count($stats) < 4) {
                $stats[] = [$st[0], $st[1], str_starts_with($it, '!')];
            } else {
                $text[] = ltrim($it, '!');
            }
        }
        if ($table) {
            $used = $this->drawTable($slide, $table, $x, $y + 4, $pw, min($h * ($text ? 0.62 : 1), $h - 10), 9);
            $y += $used + 24;
        }
        if ($stats) {
            $n = count($stats);
            $room = ($text ? $h * 0.62 : $h) - ($table ? $h : 0);
            $ch = max(64, min(108, ($room - ($n - 1) * 10) / $n));
            foreach ($stats as $i => [$val, $label, $hi]) {
                if ($y + $ch > $bottom) {
                    break;
                }
                $this->rect($slide, $x, $y, $pw, $ch, $hi ? self::mix($t['p'], $t['dark'], 0.3) : $t['soft']);
                $vs = max(18, min(30, (int) floor(($pw - 36) / (mb_strlen($val) * 0.6))));
                $this->text($slide, $x + 18, $y + 12, $pw - 36, $vs * 1.4, self::clip($val, 16), $vs, $hi ? 'FFFFFF' : $t['p'], ['bold' => true]);
                $this->text($slide, $x + 18, $y + 16 + $vs * 1.35, $pw - 36, $ch - $vs * 1.35 - 20, self::clip(self::ucfirst($label), 90),
                    self::fit([$label], $pw - 36, $ch - $vs * 1.35 - 22, 13, 10), $hi ? self::mix('FFFFFF', $t['p'], 0.15) : $t['body']);
                $y += $ch + 10;
            }
            $y += 10;
        }
        if (! $text || $bottom - $y < 50) {
            return;
        }
        $room = $bottom - $y;
        $first = self::labelParts($text[0]);
        if ($first && count($text) <= 2 && mb_strlen($first[0]) <= 40) {
            // Judul kecil + paragraf penjelasan (mis. "Cara membaca: …").
            $paras = array_merge([self::ucfirst($first[1])], array_slice($text, 1));
            $size = self::fit($paras, $pw - 40, $room - 64, 15, 10, 6);
            $need = min($room, 64 + array_sum(array_map(static fn ($p) => ceil(mb_strlen($p) * $size * 0.6 / ($pw - 40)), $paras)) * $size * 1.5 + count($paras) * 6);
            $headLines = max(1, (int) ceil(mb_strlen($first[0]) * 15 * 0.58 / ($pw - 40)));
            $headH = $headLines * 21;
            $need = min($room, $need + $headH - 21);
            $this->rect($slide, $x, $y, $pw, $need, $t['soft']);
            $this->text($slide, $x + 20, $y + 16, $pw - 40, $headH, self::clip($first[0], 60), 15, $t['p'], ['bold' => true]);
            $this->text($slide, $x + 20, $y + 26 + $headH, $pw - 40, $need - 32 - $headH, array_map(static fn ($p) => self::clip($p, 240), $paras), $size, $t['body'], ['spacing' => 6]);

            return;
        }
        $items = array_map(static fn ($i) => self::clip($i, 160), array_slice($text, 0, 5));
        $size = self::fit($items, $pw - 70, $room - 60 - count($items) * 12, 15, 10);
        $need = min($room, 58 + array_sum(array_map(static fn ($p) => ceil(mb_strlen($p) * $size * 0.6 / ($pw - 70)), $items)) * $size * 1.5 + count($items) * 12);
        $this->rect($slide, $x, $y, $pw, $need, $t['soft']);
        $this->text($slide, $x + 20, $y + 16, $pw - 40, 20, 'INSIGHT', 11, $t['p'], ['bold' => true]);
        $this->list($slide, $x + 20, $y + 44, $pw - 40, $need - 50, $items, $size, $t['p'], 10);
    }

    /** Angka gaya Indonesia: 1.234 atau 1.234,5 */
    private static function fmtNum(float $v): string
    {
        return number_format($v, floor($v) == $v ? 0 : 1, ',', '.');
    }

    /* ---------- utilitas */

    /** Campur dua warna hex: $a*(1-$k) + $b*$k */
    private static function mix(string $a, string $b, float $k): string
    {
        $out = '';
        for ($i = 0; $i < 6; $i += 2) {
            $out .= sprintf('%02X', (int) round(hexdec(substr($a, $i, 2)) * (1 - $k) + hexdec(substr($b, $i, 2)) * $k));
        }

        return $out;
    }

    private static function ucfirst(string $s): string
    {
        return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    private static function dateId(): string
    {
        $m = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

        $d = new \DateTimeImmutable('now', new \DateTimeZone(Period::TZ)); // tanggal WIB

        return $d->format('j') . ' ' . $m[(int) $d->format('n') - 1] . ' ' . $d->format('Y');
    }
}
