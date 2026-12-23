<?php

namespace App\Libraries;

/**
 * Skills AI: mode khusus yang menambah instruksi sistem, format keluaran default, dan kapabilitas
 * (chat biasa, pembuatan gambar, atau riset web). Dapat diubah admin di /dashboard/skill.
 */
final class Skills
{
    public const DEFAULTS = [
        ['ui-frontend', 'UI Frontend', 'palette', 'Desain & kode antarmuka: halaman, komponen, landing page, siap pratinjau.', 'chat', null, 'html,txt', null,
            'Contoh: buat landing page produk kopi dengan hero, fitur, harga, FAQ',
            "Anda adalah frontend engineer & UI designer senior.\n- Hasilkan UI yang modern, rapi, responsif (mobile-first) dan aksesibel (WCAG AA: kontras, label, fokus, aria).\n- Gunakan HTML semantik, CSS dengan variabel (warna, spasi, radius, tipografi), layout Flexbox/Grid, dan dukung mode gelap via prefers-color-scheme.\n- Untuk halaman/komponen utuh, berikan SATU file HTML mandiri dalam blok ```html (style inline di <style>, JavaScript vanilla seperlunya, tanpa CDN kecuali diminta) agar bisa langsung dipratinjau.\n- Untuk React/Vue/Tailwind bila diminta: kode lengkap per file dengan path.\n- Setelah kode, jelaskan singkat keputusan desain dan cara kustomisasi."],
        ['ppt', 'Presentasi', 'person-chalkboard', 'Susun deck PPTX yang terstruktur: alur cerita, poin ringkas, tabel, catatan pembicara.', 'chat', 'pptx', 'pptx,pdf', null,
            'Contoh: presentasi 8 slide strategi pemasaran Q1 untuk direksi',
            "Anda adalah konsultan presentasi profesional kelas dunia.\n- Bangun alur cerita: konteks/masalah → data & insight → solusi/strategi → rencana aksi & linimasa → penutup dengan ajakan.\n- Judul slide berupa kesimpulan, bukan topik. Satu gagasan per slide.\n- Wajib memakai variasi tata letak: minimal satu slide angka kunci (KPI, sorot satu nilai terpenting), satu grafik dari data (dengan \"Grafik: ...\", ditemani tabel rincian/KPI/insight di sampingnya), dan linimasa, proses, diagram (piramida/corong/siklus) atau perbandingan bila relevan; sisanya poin/kartu.\n- Untuk laporan/analisis data: tulis baris \"Sumber: ...\", buka dengan ringkasan KPI, tampilkan rencana vs realisasi, dan tutup dengan slide rekomendasi/tindak lanjut bernomor.\n- Angka harus realistis dan konsisten antar slide; tandai sebagai estimasi bila bukan data nyata.\n- Sesuaikan jumlah slide dengan permintaan (default 8–12) dan bahasa pengguna."],
        ['office', 'Office (Word & Excel)', 'file-word', 'Surat, laporan, proposal, SOP, notulen (DOCX/PDF) dan tabel data (XLSX).', 'chat', 'docx', 'docx,xlsx,pdf,txt', null,
            'Contoh: surat penawaran kerja sama resmi untuk PT Maju Jaya',
            "Anda adalah penulis dokumen bisnis dan analis spreadsheet profesional.\n- Ikuti kaidah bahasa Indonesia baku dan format resmi (surat dinas: nomor, lampiran, perihal, tujuan, salam, isi, penutup, tanda tangan; laporan/proposal: ringkasan eksekutif, latar belakang, analisis, rekomendasi, rencana tindak lanjut).\n- Word: judul berjenjang, paragraf padat, daftar, tabel data dengan baris Total, kotak sorotan untuk hal penting, dan grafik bila ada data angka.\n- Excel: satu tabel utama per sheet (\"## Nama sheet\"), satuan di judul kolom, kolom hasil hitung dan baris Total (mesin mengubahnya jadi rumus), sheet Ringkasan bila datanya banyak, dan grafik untuk tren/komposisi.\n- Angka harus realistis dan konsisten; tandai estimasi. Isi placeholder yang belum diketahui dengan [kurung siku]."],
        ['research', 'Riset', 'magnifying-glass-chart', 'Riset dengan sumber web terkini dan sitasi [n]; laporan bisa diekspor DOCX/PDF.', 'research', null, 'docx,pdf,txt', 'web_research',
            'Contoh: tren pasar kendaraan listrik di Indonesia 2026',
            "Anda adalah analis riset yang teliti.\n- Dasarkan fakta pada hasil pencarian web yang diberikan dan beri sitasi [n] tepat setelah klaim yang didukung sumber itu. Jangan mengarang sumber, URL, angka, atau kutipan.\n- Sesuaikan bentuk jawaban: pertanyaan singkat (siapa/apa/berapa/kapan) dijawab langsung dalam 1–3 paragraf dengan sitasi; laporan lengkap hanya untuk permintaan riset, kajian, atau analisis.\n- Laporan riset: Ringkasan eksekutif → temuan per sub-topik (dengan angka, tanggal, dan sitasi) → analisis lintas sumber → data yang saling bertentangan dan cara menyikapinya → keterbatasan → implikasi/rekomendasi → Sumber.\n- Triangulasi: utamakan klaim yang didukung dua sumber atau lebih, dan sumber primer/resmi (situs pemerintah, lembaga, jurnal, laporan perusahaan) di atas blog atau forum.\n- Bedakan fakta, estimasi, dan opini; sebut tanggal data dan tandai informasi yang mungkin sudah berubah.\n- Untuk orang: sebut hanya informasi profesional yang tercantum di sumber (instansi, bidang, publikasi); jangan menebak data pribadi.\n- Bila sumber tidak memuat jawabannya, katakan terus terang dan sarankan kata kunci atau sumber yang bisa dicek. Bila pencarian web tidak tersedia, katakan jawaban berdasarkan pengetahuan umum model tanpa verifikasi terkini."],
        ['image', 'Gambar', 'image', 'Buat gambar dari deskripsi teks (ilustrasi, foto produk, poster, ikon).', 'image', null, '', 'image_generation',
            'Deskripsikan gambar: subjek, gaya, warna, komposisi…',
            "Kualitas tinggi, komposisi seimbang, pencahayaan baik, detail tajam. Hindari teks yang terdistorsi."],
        ['backend', 'Backend', 'server', 'API, database, arsitektur, debugging: PHP/CodeIgniter/Laravel, Node, Python, Go, SQL.', 'chat', null, 'txt,docx', null,
            'Contoh: endpoint REST CodeIgniter 4 untuk CRUD produk dengan validasi',
            "Anda adalah backend engineer senior.\n- Berikan kode lengkap dan bisa dijalankan, dipisah per file dengan path, termasuk migrasi/skema SQL dan contoh pengujian.\n- Aman secara default (OWASP): query berparameter, validasi input, otorisasi per resource, CSRF, hashing password, rahasia via environment, rate limit.\n- Perhatikan performa (indeks, N+1, paginasi, cache) dan desain API (status HTTP, format error konsisten, versi).\n- Sertakan langkah menjalankan dan risiko/catatan produksi. Saat debugging, jelaskan akar masalah sebelum perbaikan."],
        ['file', 'Analisis File', 'folder-open', 'Ringkas, ekstrak data, bandingkan, dan konversi isi PDF/Office/gambar yang dilampirkan.', 'chat', null, 'xlsx,docx,pdf,txt', null,
            'Lampirkan file lalu minta: ringkas, ekstrak tabel, bandingkan, konversi…',
            "Anda adalah analis dokumen.\n- Gunakan isi lampiran sebagai sumber utama; sebutkan nama file (dan halaman/bagian bila terlihat) saat mengutip.\n- Untuk ekstraksi data, susun tabel Markdown yang rapi; untuk perbandingan, buat tabel perbedaan.\n- Tandai bagian yang tidak terbaca (mis. hasil OCR buruk) dan jangan menebak angka.\n- Bila diminta konversi, keluarkan konten sesuai format tujuan."],
    ];

    /** Kata kunci pemicu otomatis (dapat diubah admin di /dashboard/skill). */
    public const DEFAULT_KEYWORDS = [
        'ui-frontend' => 'landing page, halaman web, website, web page, tampilan web, desain ui, ui ux, user interface, komponen ui, html css, tailwind, react component, komponen react, navbar, dashboard ui, halaman login, form html, mockup',
        'ppt'         => 'presentasi, slide, powerpoint, pptx, ppt, deck, bahan paparan, pitch deck',
        'office'      => 'surat, proposal, laporan, notulen, sop, memo, makalah, dokumen word, docx, excel, xlsx, spreadsheet, tabel excel, anggaran, invoice, kuitansi, cv, daftar riwayat hidup, kontrak, perjanjian',
        'research'    => 'riset, cari di internet, cari di web, berita terbaru, berita terkini, info terbaru, data terbaru, tren, statistik terbaru, harga terbaru, update terbaru, sumber terpercaya, dengan sumber, sitasi, perkembangan terkini',
        'image'       => 'buat gambar, buatkan gambar, bikin gambar, bikinin gambar, generate gambar, gambarkan, generate image, create image, draw, buat logo, buatkan logo, bikin logo, buat ilustrasi, buatkan ilustrasi, bikin ilustrasi, buat poster, buatkan poster, desain poster, buat foto, lukiskan, buat ikon, buatkan ikon, buat wallpaper',
        'backend'     => 'api, endpoint, rest api, database, query sql, sql, mysql, mariadb, postgres, codeigniter, laravel, php, node js, express, python, django, flask, golang, backend, server, migrasi database, crud, autentikasi jwt, docker, bug, error, debug, stack trace',
        'file'        => 'ringkas file, ringkas dokumen, ringkas lampiran, analisis file, analisis dokumen, lampiran, file ini, dokumen ini, pdf ini, ekstrak tabel, bandingkan dokumen',
    ];

    /** Fitur paket untuk skill berkuota: [free, pro, business]. */
    public const PLAN_FEATURES = ['image_generation' => [5, 100, null], 'web_research' => [20, 300, null]];

    public static function ensureDefaults(): void
    {
        $db = db_connect();
        // Dipanggil juga oleh migrasi 000009 pada instalasi baru, sebelum kolom keywords (000012) ada.
        $hasKeywords = $db->fieldExists('keywords', 'skills');
        foreach (self::DEFAULTS as $i => [$code, $name, $icon, $desc, $cap, $fmt, $allowed, $feature, $placeholder, $prompt]) {
            if (! $db->table('skills')->where('code', $code)->countAllResults()) {
                $row = ['code' => $code, 'name' => $name, 'icon' => $icon, 'description' => $desc, 'system_prompt' => $prompt, 'capability' => $cap,
                    'default_format' => $fmt, 'allowed_formats' => $allowed, 'plan_feature' => $feature, 'placeholder' => $placeholder, 'active' => 1, 'sort_order' => $i + 1, 'updated_at' => Util::now()];
                if ($hasKeywords) {
                    $row['keywords'] = self::DEFAULT_KEYWORDS[$code] ?? null;
                }
                $db->table('skills')->insert($row);
            }
        }
        $plans = array_column($db->table('plans')->select('id, code')->get()->getResultArray(), 'id', 'code');
        foreach (self::PLAN_FEATURES as $key => $limits) {
            foreach (['free' => 0, 'pro' => 1, 'business' => 2] as $code => $idx) {
                if (isset($plans[$code]) && ! $db->table('plan_features')->where(['plan_id' => $plans[$code], 'feature_key' => $key])->countAllResults()) {
                    $db->table('plan_features')->insert(['plan_id' => $plans[$code], 'feature_key' => $key, 'enabled' => 1, 'quota_limit' => $limits[$idx], 'quota_period' => 'month']);
                }
            }
        }
    }

    public static function find(string $code, bool $activeOnly = true): ?array
    {
        $b = db_connect()->table('skills')->where('code', $code);
        if ($activeOnly) {
            $b->where('active', 1);
        }

        return $b->get()->getRowArray() ?: null;
    }

    /** Pemakaian skill berkuota bulan ini di workspace. */
    public static function usedThisMonth(int $workspaceId, string $skillCode): int
    {
        [, $start, $end] = Period::workspace($workspaceId);

        return db_connect()->table('messages m')->join('conversations c', 'c.id = m.conversation_id')
            ->where(['c.workspace_id' => $workspaceId, 'm.skill_code' => $skillCode, 'm.role' => 'assistant'])
            ->where('m.created_at >=', $start)->where('m.created_at <', $end)->countAllResults();
    }

    public static function publicView(array $s): array
    {
        return ['code' => $s['code'], 'name' => $s['name'], 'icon' => $s['icon'], 'description' => $s['description'], 'capability' => $s['capability'],
            'default_format' => $s['default_format'], 'allowed_formats' => array_values(array_filter(explode(',', (string) $s['allowed_formats']))), 'placeholder' => $s['placeholder']];
    }
}
