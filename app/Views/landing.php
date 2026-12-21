<?php
/**
 * Landing page publik. Semua angka (paket, harga, model, tarif token, paket token) berasal dari data yang diatur admin.
 * @var string $appName @var string $tagline @var string $version @var array $skills @var array $plans @var array $models @var array $packs
 * @var string $billingMode @var bool $apiEnabled @var array $payment @var bool $registrationOpen @var string $supportEmail @var int $yearlyDiscount
 */
$featureLabels = [
    'tokens' => 'Token AI', 'chat' => 'Chat AI', 'attachments' => 'Lampiran', 'attachment_bytes' => 'Ukuran lampiran',
    'ocr' => 'OCR dokumen & gambar', 'generated_documents' => 'Dokumen dibuat', 'members' => 'Anggota workspace',
    'conversation_share' => 'Bagikan percakapan', 'image_generation' => 'Pembuatan gambar', 'web_research' => 'Riset web',
    'api_access' => 'Akses API', 'model_choice' => 'Pilih model AI',
];
$featureOrder = array_keys($featureLabels);
$fmtNum = static fn ($n) => number_format((float) $n, 0, ',', '.');
$fmtRp = static fn ($n) => 'Rp' . number_format((float) $n, ((float) $n) < 100 && fmod((float) $n, 1.0) !== 0.0 ? 2 : 0, ',', '.');
$fmtCompact = static function ($n) use ($fmtNum): string {
    $n = (float) $n;
    if ($n >= 1e6) {
        return rtrim(rtrim(number_format($n / 1e6, 1, ',', '.'), '0'), ',') . ' jt';
    }
    if ($n >= 1e3) {
        return rtrim(rtrim(number_format($n / 1e3, 1, ',', '.'), '0'), ',') . ' rb';
    }

    return $fmtNum($n);
};
$limitText = static function (array $f) use ($fmtNum): string {
    if (! $f['enabled']) {
        return '';
    }
    if ($f['quota_limit'] === null) {
        return in_array($f['feature_key'], ['chat', 'conversation_share', 'model_choice', 'ocr'], true) ? '✓' : 'Tanpa batas';
    }
    $value = $f['feature_key'] === 'attachment_bytes' ? round($f['quota_limit'] / 1048576) . ' MB' : $fmtNum($f['quota_limit']);

    return $value . ($f['quota_period'] === 'month' && $f['feature_key'] !== 'members' ? '/bln' : '');
};
$featureText = static function (array $f) use ($featureLabels, $limitText): string {
    $label = $featureLabels[$f['feature_key']] ?? $f['feature_key'];
    $v = $limitText($f);
    if ($v === '') {
        return '';
    }

    return $v === '✓' ? $label : $label . ': ' . $v;
};
$sortFeatures = static function (array $features) use ($featureOrder): array {
    $rank = static fn (string $k) => ($i = array_search($k, $featureOrder, true)) === false ? 99 : $i;
    usort($features, static fn ($a, $b) => $rank($a['feature_key']) <=> $rank($b['feature_key']));

    return $features;
};
$plans = array_map(static function ($p) use ($sortFeatures) {
    $p['features'] = $sortFeatures($p['features']);

    return $p;
}, $plans);
$featured = '';
foreach ($plans as $p) {
    if ($p['price_minor'] > 0) {
        $featured = $p['code'];
        break;
    }
}
$cta = $registrationOpen ? '/auth/daftar' : '/auth';
$priced = array_values(array_filter($models, static fn ($m) => $m['input'] !== null || $m['output'] !== null));
$choicePlans = [];
$apiPlans = [];
foreach ($plans as $p) {
    foreach ($p['features'] as $f) {
        if ($f['feature_key'] === 'model_choice' && $f['enabled']) {
            $choicePlans[] = $p['name'];
        }
        if ($f['feature_key'] === 'api_access' && $f['enabled']) {
            $apiPlans[] = $p['name'];
        }
    }
}
$formats = [];
foreach ($skills as $s) {
    foreach ($s['allowed_formats'] as $f) {
        $formats[strtoupper($f)] = true;
    }
}
$minPrice = null;
foreach ($plans as $p) {
    $minPrice = $minPrice === null ? $p['price_minor'] : min($minPrice, $p['price_minor']);
}
$headline = $tagline !== '' ? $tagline : 'Asisten AI yang menyelesaikan pekerjaan, bukan sekadar menjawab.';
$payText = $payment['manual'] ? 'QRIS (DANA, GoPay, OVO, ShopeePay, m-banking) atau transfer bank' : ($payment['midtrans'] ? 'pembayaran online (transfer bank, e-wallet, kartu)' : 'QRIS atau transfer bank');
$landingData = [
    'skills' => array_map(static fn ($s) => ['code' => $s['code'], 'name' => $s['name'], 'icon' => $s['icon'], 'placeholder' => $s['placeholder'], 'format' => $s['default_format'], 'capability' => $s['capability']], $skills),
    'models' => $models,
    'yearlyDiscount' => $yearlyDiscount,
];
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#5b4ff5">
<title><?= esc($appName) ?> — <?= esc($tagline !== '' ? $tagline : 'Asisten AI untuk dokumen, riset, kode & gambar') ?></title>
<meta name="description" content="<?= esc($tagline !== '' ? $appName . ': ' . $tagline : $appName . ': chat AI berbahasa Indonesia yang membuat presentasi, dokumen Office, riset bersumber, kode frontend & backend, analisis file dan gambar.') ?>">
<meta property="og:title" content="<?= esc($appName) ?>">
<meta property="og:description" content="<?= esc($tagline !== '' ? $tagline : 'Asisten AI untuk dokumen, riset, kode dan gambar.') ?>">
<meta property="og:type" content="website">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="icon" href="/favicon.ico">
<link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
<link rel="stylesheet" href="/assets/fontawesome/css/fontawesome.min.css?v=6.7.2">
<link rel="stylesheet" href="/assets/fontawesome/css/solid.min.css?v=6.7.2">
<link rel="stylesheet" href="/landing.css?v=<?= $v('landing.css') ?>">
<script src="/landing.js?v=<?= $v('landing.js') ?>" defer></script>
</head>
<body>
<script type="application/json" id="landing-data"><?= json_encode($landingData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<a class="skip" href="#isi">Lompat ke konten</a>
<header class="nav" id="nav">
  <div class="wrap nav-inner">
    <a class="brand" href="/"><span class="mark"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i></span><?= esc($appName) ?></a>
    <nav class="nav-links" id="nav-links" aria-label="Navigasi utama">
      <a href="#fitur">Fitur</a><?php if ($skills): ?><a href="#skill">Skill</a><?php endif ?><?php if ($models): ?><a href="#model">Model</a><?php endif ?><?php if ($plans): ?><a href="#harga">Harga</a><?php endif ?><a href="#faq">FAQ</a>
      <a class="only-mobile" href="/auth">Masuk</a>
    </nav>
    <div class="nav-cta">
      <a class="btn ghost" href="/auth">Masuk</a>
      <?php if ($registrationOpen): ?><a class="btn primary" href="/auth/daftar">Daftar gratis</a><?php endif ?>
      <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="nav-links" aria-label="Buka menu"><i class="fa-solid fa-bars" aria-hidden="true"></i></button>
    </div>
  </div>
</header>

<main id="isi">
  <section class="hero">
    <div class="hero-glow" aria-hidden="true"></div>
    <div class="wrap hero-grid">
      <div class="hero-copy reveal">
        <span class="eyebrow"><i class="fa-solid fa-bolt" aria-hidden="true"></i> <?= count($skills) ?: 7 ?> skill AI<?= $models ? ' · ' . count($models) . ' model' : '' ?> dalam satu ruang kerja</span>
        <h1><?= $tagline !== '' ? esc($headline) : 'Asisten AI yang <em>menyelesaikan pekerjaan</em>, bukan sekadar menjawab.' ?></h1>
        <p class="lead">Minta presentasi PPTX, surat & laporan Word, tabel Excel, riset bersumber, kode UI dan backend, analisis PDF hasil scan, hingga gambar — langsung dari satu percakapan berbahasa Indonesia.</p>
        <div class="hero-cta">
          <a class="btn primary lg" href="<?= $cta ?>"><?= $registrationOpen ? 'Mulai gratis' : 'Masuk ke aplikasi' ?> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
          <a class="btn ghost lg" href="#fitur">Lihat fitur</a>
        </div>
        <ul class="trust">
          <li><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> 2FA & audit log</li>
          <li><i class="fa-solid fa-lock" aria-hidden="true"></i> File diperiksa keamanannya</li>
          <li><i class="fa-solid fa-users" aria-hidden="true"></i> Workspace tim</li>
        </ul>
      </div>
      <div class="hero-demo reveal">
        <div class="demo-window" id="demo" aria-label="Contoh percakapan" role="img">
          <div class="demo-bar"><i></i><i></i><i></i><span id="demo-title">Percakapan baru</span><span class="demo-model" id="demo-model"><i class="fa-solid fa-microchip" aria-hidden="true"></i> <?= esc($models[0]['name'] ?? 'Model otomatis') ?></span></div>
          <div class="demo-body" id="demo-body">
            <div class="demo-chip"><i class="fa-solid fa-person-chalkboard" aria-hidden="true"></i> Presentasi</div>
            <div class="demo-msg user">Buat presentasi 8 slide strategi pemasaran Q1 untuk direksi</div>
            <div class="demo-msg ai">
              <p><strong>Strategi Pemasaran Q1</strong></p>
              <p>1. Ringkasan kinerja · 2. Insight pelanggan · 3. Target & KPI …</p>
              <div class="demo-file"><span class="ic pptx"><i class="fa-solid fa-file-powerpoint" aria-hidden="true"></i></span><span><b>strategi-q1.pptx</b><small>Presentasi · siap diunduh</small></span><i class="fa-solid fa-download" aria-hidden="true"></i></div>
            </div>
          </div>
        </div>
        <?php if (count($skills) > 1): ?>
        <div class="demo-pick" role="group" aria-label="Pilih contoh skill">
          <?php foreach (array_slice($skills, 0, 7) as $i => $s): ?>
          <button type="button" class="demo-dot<?= $i === 0 ? ' is-active' : '' ?>" data-demo="<?= $i ?>" title="<?= esc($s['name'], 'attr') ?>"><i class="fa-solid fa-<?= esc(preg_replace('/[^a-z0-9-]/', '', $s['icon'] ?: 'wand-magic-sparkles'), 'attr') ?>" aria-hidden="true"></i><span class="sr"><?= esc($s['name']) ?></span></button>
          <?php endforeach ?>
        </div>
        <?php endif ?>
      </div>
    </div>
    <div class="wrap">
      <dl class="stats reveal">
        <div><dt>Skill AI</dt><dd data-count="<?= count($skills) ?>"><?= count($skills) ?></dd></div>
        <div><dt>Model AI</dt><dd data-count="<?= count($models) ?>"><?= count($models) ?></dd></div>
        <div><dt>Format file</dt><dd data-count="<?= count($formats) + 1 ?>"><?= count($formats) + 1 ?></dd></div>
        <div><dt>Mulai dari</dt><dd><?= $minPrice ? $fmtRp($minPrice) : 'Gratis' ?></dd></div>
      </dl>
    </div>
  </section>

  <section class="section" id="fitur">
    <div class="wrap">
      <div class="section-head reveal">
        <span class="eyebrow">Fitur</span>
        <h2>Semua yang dibutuhkan untuk bekerja dengan AI</h2>
        <p>Pilih topik untuk melihat apa yang bisa dilakukan <?= esc($appName) ?>.</p>
      </div>
      <?php
      $tabs = [
          ['chat', 'comments', 'Chat cerdas', 'Percakapan yang benar-benar membantu', 'Jawaban muncul seketika (streaming), bisa dihentikan kapan saja, dibuat ulang, atau diedit lalu dikirim ulang. Skill dan format file dipilih otomatis dari isi pesan Anda.', [
              'Skill dipilih otomatis: tulis "buatkan presentasi" → PPTX, "jadikan Excel" → XLSX',
              $choicePlans ? 'Pilih model AI sendiri di paket ' . implode(', ', $choicePlans) . '; paket lain memakai model otomatis terbaik' : 'Model AI dipilih otomatis oleh admin',
              'Failover otomatis ke model cadangan bila provider sedang gangguan',
              'Cari judul & isi percakapan, sematkan, arsipkan, ekspor Markdown',
              'Bagikan snapshot percakapan lewat tautan yang bisa kedaluwarsa',
          ]],
          ['docs', 'file-export', 'Dokumen & file', 'Hasil jadi, bukan sekadar teks', 'Jawaban langsung dibuat menjadi file siap pakai dan bisa dipratinjau di browser. Lampirkan file untuk diringkas, dibandingkan, atau diekstrak datanya.', [
              'Buat DOCX, XLSX, PPTX, PDF, TXT, dan HTML (pratinjau UI langsung)',
              'Lampirkan PDF (termasuk hasil scan), Word, Excel, PowerPoint, dan gambar',
              'OCR bahasa Indonesia & Inggris untuk dokumen hasil scan',
              'Setiap file diperiksa: makro, zip bomb, JavaScript PDF, dan file berbahaya ditolak',
          ]],
          ['research', 'magnifying-glass-chart', 'Riset & gambar', 'Informasi terkini dan visual dalam sekali minta', 'Skill Riset mencari sumber web terbaru lalu menulis ringkasan dengan sitasi [n] yang bisa ditelusuri. Skill Gambar membuat ilustrasi, poster, atau foto produk dari deskripsi teks.', [
              'Sitasi bernomor yang menaut ke sumber aslinya',
              'Laporan riset bisa langsung dijadikan DOCX atau PDF',
              'Gambar PNG dari deskripsi teks, siap diunduh',
              'Kuota riset dan gambar mengikuti paket workspace',
          ]],
          ['team', 'users', 'Tim & workspace', 'Satu ruang kerja untuk seluruh tim', 'Buat workspace, undang rekan lewat email, dan atur peran. Kuota token dan fitur mengikuti paket workspace, dengan dasbor pemakaian untuk setiap anggota.', [
              'Peran owner, admin, dan member dengan undangan bertoken',
              'Dasbor: sisa token, grafik pemakaian 30 hari, kuota fitur, dan tagihan',
              'Pindah antar-workspace tanpa logout',
              'Pasang sebagai aplikasi (PWA) dan terima notifikasi saat jawaban siap',
          ]],
          ['api', 'code', 'API developer', 'Pakai model AI dari aplikasi Anda sendiri', 'Endpoint kompatibel OpenAI: cukup ganti base URL dan API key di SDK yang sudah Anda pakai. Mendukung streaming dan input gambar untuk model vision.', [
              'GET /v1/models dan POST /v1/chat/completions (stream & non-stream)',
              'API key per pengguna dengan masa berlaku, batas request/menit, batas token, dan pembatasan model',
              $apiPlans ? 'Tersedia di paket ' . implode(', ', $apiPlans) : 'Diaktifkan per paket oleh admin',
              $billingMode === 'credit' ? 'Bayar per token dari saldo prabayar — tarif per model tercantum di bawah' : 'Memakai kuota token paket yang sama dengan chat',
          ]],
          ['pay', 'qrcode', 'Pembayaran & Toko', 'Bayar dengan cara yang Anda pakai sehari-hari', 'Beli paket langganan atau paket token tambahan dari menu Toko. Bayar lewat ' . $payText . ', lalu kwitansi PDF bisa diunduh setelah lunas.', [
              'QRIS dengan nominal otomatis per tagihan',
              'Paket token tambahan dipakai setelah kuota bulanan habis',
              'Kode voucher diskon dengan harga terhitung langsung',
              'Pengingat email sebelum paket berakhir atau token kedaluwarsa',
          ]],
          ['security', 'shield-halved', 'Keamanan', 'Dirancang aman sejak awal', 'Data Anda hanya bisa diakses pemiliknya. Setiap tindakan penting tercatat di audit log yang tidak dapat diubah.', [
              '2FA TOTP dengan recovery code, daftar perangkat, dan cabut sesi',
              'Masuk dengan Google atau email & kata sandi (argon2id)',
              'CSP ketat, proteksi CSRF, dan rate limit',
              'Lampiran disimpan privat dan diperiksa sebelum diproses',
          ]],
      ];
      ?>
      <div class="tabs reveal" data-tabs>
        <div class="tab-list" role="tablist" aria-label="Kategori fitur">
          <?php foreach ($tabs as $i => [$id, $icon, $label]): ?>
          <button type="button" role="tab" id="tab-<?= $id ?>" aria-controls="panel-<?= $id ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" tabindex="<?= $i === 0 ? '0' : '-1' ?>"><i class="fa-solid fa-<?= $icon ?>" aria-hidden="true"></i> <?= esc($label) ?></button>
          <?php endforeach ?>
        </div>
        <?php foreach ($tabs as $i => [$id, $icon, $label, $title, $desc, $points]): ?>
        <div class="tab-panel" role="tabpanel" id="panel-<?= $id ?>" aria-labelledby="tab-<?= $id ?>"<?= $i === 0 ? '' : ' hidden' ?>>
          <div class="panel-copy">
            <span class="panel-ic"><i class="fa-solid fa-<?= $icon ?>" aria-hidden="true"></i></span>
            <h3><?= esc($title) ?></h3>
            <p><?= esc($desc) ?></p>
            <ul class="checks">
              <?php foreach ($points as $pt): ?><li><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <?= esc($pt) ?></li><?php endforeach ?>
            </ul>
          </div>
          <div class="panel-visual" aria-hidden="true">
            <?php if ($id === 'chat'): ?>
              <div class="mock"><div class="mock-row user">Ringkas rapat ini jadi 5 poin</div><div class="mock-row ai"><span class="mock-skill"><i class="fa-solid fa-wand-magic-sparkles"></i> Otomatis</span>1. Target Q1 naik 20% · 2. Tim baru …</div><div class="mock-actions"><span><i class="fa-solid fa-rotate-right"></i> Buat ulang</span><span><i class="fa-solid fa-pen"></i> Edit</span><span><i class="fa-solid fa-thumbs-up"></i></span><span><i class="fa-solid fa-copy"></i></span></div></div>
            <?php elseif ($id === 'docs'): ?>
              <div class="mock files"><?php foreach ([['DOCX', 'file-word', 'docx'], ['XLSX', 'file-excel', 'xlsx'], ['PPTX', 'file-powerpoint', 'pptx'], ['PDF', 'file-pdf', 'pdf'], ['HTML', 'code', 'html'], ['TXT', 'file-lines', 'txt']] as [$n, $ic, $cls]): ?><span class="fchip <?= $cls ?>"><i class="fa-solid fa-<?= $ic ?>"></i> <?= $n ?></span><?php endforeach ?></div>
            <?php elseif ($id === 'research'): ?>
              <div class="mock"><div class="mock-row ai">Penjualan mobil listrik naik 2× pada 2025 <sup>[1]</sup>, didorong insentif pajak <sup>[2]</sup>.</div><div class="mock-src"><span>[1] gaikindo.or.id</span><span>[2] kemenkeu.go.id</span></div><div class="mock-img"><i class="fa-solid fa-image"></i> poster-peluncuran.png</div></div>
            <?php elseif ($id === 'team'): ?>
              <div class="mock"><div class="mock-bars"><?php foreach ([40, 65, 30, 80, 55, 90, 70, 45, 85, 60] as $hgt): ?><i data-h="<?= $hgt ?>"></i><?php endforeach ?></div><div class="mock-people"><span>AN</span><span>BS</span><span>CK</span><span>+3</span></div></div>
            <?php elseif ($id === 'api'): ?>
              <pre class="mock code"><code>curl <?= esc(rtrim(base_url('v1'), '/')) ?>/chat/completions \
  -H "Authorization: Bearer $API_KEY" \
  -d '{"model": "<?= esc($models[0]['name'] ?? 'auto') ?>",
       "messages": [{"role": "user",
                     "content": "Halo!"}]}'</code></pre>
            <?php elseif ($id === 'pay'): ?>
              <div class="mock pay"><i class="fa-solid fa-qrcode"></i><div><b>Total bayar</b><span><?= $packs ? $fmtRp($packs[0]['price_minor']) : 'Rp99.000' ?></span><small>Nominal otomatis · kode unik</small></div></div>
            <?php else: ?>
              <div class="mock sec"><span><i class="fa-solid fa-key"></i> 2FA aktif</span><span><i class="fa-solid fa-laptop"></i> 2 perangkat</span><span><i class="fa-solid fa-clipboard-list"></i> Audit log</span><span><i class="fa-solid fa-file-shield"></i> File aman</span></div>
            <?php endif ?>
          </div>
        </div>
        <?php endforeach ?>
      </div>
    </div>
  </section>

  <?php if ($skills): ?>
  <section class="section alt" id="skill">
    <div class="wrap">
      <div class="section-head reveal">
        <span class="eyebrow">Skill AI</span>
        <h2>Satu asisten, keahlian spesialis</h2>
        <p>Cukup tulis kebutuhan Anda — skill, format file, dan kemampuan (riset web, pembuatan gambar) dipilih otomatis. Klik kartu untuk melihat contohnya.</p>
      </div>
      <div class="skill-grid">
        <?php foreach ($skills as $i => $s): ?>
        <button type="button" class="skill reveal" data-demo="<?= $i ?>">
          <span class="skill-ic"><i class="fa-solid fa-<?= esc(preg_replace('/[^a-z0-9-]/', '', $s['icon'] ?: 'wand-magic-sparkles'), 'attr') ?>" aria-hidden="true"></i></span>
          <h3><?= esc($s['name']) ?></h3>
          <p><?= esc($s['description']) ?></p>
          <?php if ($s['allowed_formats'] || $s['capability'] !== 'chat'): ?>
          <span class="tags">
            <?php if ($s['capability'] === 'image'): ?><span>PNG</span><?php endif ?>
            <?php if ($s['capability'] === 'research'): ?><span>Sumber web</span><?php endif ?>
            <?php foreach ($s['allowed_formats'] as $f): ?><span><?= esc(strtoupper($f)) ?></span><?php endforeach ?>
          </span>
          <?php endif ?>
          <span class="skill-try">Lihat contoh <i class="fa-solid fa-arrow-up" aria-hidden="true"></i></span>
        </button>
        <?php endforeach ?>
      </div>
    </div>
  </section>
  <?php endif ?>

  <?php if ($models): ?>
  <section class="section" id="model">
    <div class="wrap">
      <div class="section-head reveal">
        <span class="eyebrow">Model AI</span>
        <h2>Model yang tersedia</h2>
        <p><?php if ($choicePlans): ?>Paket <?= esc(implode(', ', $choicePlans)) ?> dapat memilih model sendiri. Paket lain memakai model otomatis yang ditandai di bawah.<?php else: ?>Model dipilih otomatis untuk setiap percakapan.<?php endif ?><?php if ($priced): ?> Tarif dalam rupiah per 1 juta token.<?php endif ?></p>
      </div>
      <div class="model-tools reveal">
        <div class="seg" role="group" aria-label="Saring model">
          <button type="button" class="is-active" data-filter="all">Semua</button>
          <button type="button" data-filter="vision"><i class="fa-solid fa-eye" aria-hidden="true"></i> Bisa membaca gambar</button>
          <?php if ($priced): ?><button type="button" data-filter="cheap"><i class="fa-solid fa-arrow-down-short-wide" aria-hidden="true"></i> Termurah</button><?php endif ?>
        </div>
        <label class="search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" id="model-search" placeholder="Cari model…" aria-label="Cari model"></label>
      </div>
      <div class="model-grid reveal" id="model-grid">
        <?php foreach ($models as $i => $m): ?>
        <article class="model-card" data-name="<?= esc(strtolower($m['name']), 'attr') ?>" data-vision="<?= $m['vision'] ? '1' : '0' ?>" data-price="<?= $m['input'] === null && $m['output'] === null ? '' : esc((string) (($m['input'] ?? 0) + ($m['output'] ?? 0)), 'attr') ?>" data-order="<?= $i ?>">
          <div class="model-head"><span class="model-ic"><i class="fa-solid fa-microchip" aria-hidden="true"></i></span><h3><?= esc($m['name']) ?></h3></div>
          <div class="model-badges">
            <?php if ($m['is_default']): ?><span class="badge accent">Model otomatis</span><?php endif ?>
            <?php if ($m['vision']): ?><span class="badge"><i class="fa-solid fa-eye" aria-hidden="true"></i> Gambar</span><?php endif ?>
          </div>
          <?php if ($m['input'] !== null || $m['output'] !== null): ?>
          <dl class="model-price">
            <div><dt>Input</dt><dd><?= $m['input'] === null ? '—' : $fmtRp($m['input']) ?></dd></div>
            <div><dt>Output</dt><dd><?= $m['output'] === null ? '—' : $fmtRp($m['output']) ?></dd></div>
          </dl>
          <small class="muted">per 1 juta token</small>
          <?php else: ?>
          <p class="muted small">Termasuk kuota token paket</p>
          <?php endif ?>
        </article>
        <?php endforeach ?>
        <p class="empty" id="model-empty" hidden>Tidak ada model yang cocok.</p>
      </div>

      <?php if ($priced): ?>
      <div class="calc reveal" id="calc">
        <div class="calc-copy">
          <span class="eyebrow"><i class="fa-solid fa-calculator" aria-hidden="true"></i> Kalkulator biaya</span>
          <h3>Perkirakan biaya token Anda</h3>
          <p><?= $billingMode === 'credit' ? 'Pemakaian API dibayar per token dari saldo prabayar.' : 'Perkiraan biaya berdasarkan tarif token per model.' ?> Geser untuk menyesuaikan pemakaian.</p>
        </div>
        <form class="calc-form" id="calc-form">
          <label>Model
            <select id="calc-model">
              <?php foreach ($priced as $m): ?><option value="<?= esc($m['name'], 'attr') ?>"><?= esc($m['name']) ?></option><?php endforeach ?>
            </select>
          </label>
          <label>Token input per permintaan <output id="calc-in-v">1.000</output><input type="range" id="calc-in" min="100" max="20000" step="100" value="1000"></label>
          <label>Token output per permintaan <output id="calc-out-v">500</output><input type="range" id="calc-out" min="50" max="8000" step="50" value="500"></label>
          <label>Permintaan per bulan <output id="calc-n-v">1.000</output><input type="range" id="calc-n" min="10" max="50000" step="10" value="1000"></label>
          <div class="calc-result" aria-live="polite">
            <div><small>Per permintaan</small><strong id="calc-one">—</strong></div>
            <div><small>Per bulan</small><strong id="calc-month">—</strong></div>
            <div><small>Total token/bulan</small><strong id="calc-tokens">—</strong></div>
          </div>
          <small class="muted">Perkiraan. Biaya sebenarnya mengikuti jumlah token yang dilaporkan model.</small>
        </form>
      </div>
      <?php endif ?>
    </div>
  </section>
  <?php endif ?>

  <?php if ($plans): ?>
  <section class="section alt" id="harga">
    <div class="wrap">
      <div class="section-head reveal">
        <span class="eyebrow">Harga</span>
        <h2>Mulai gratis, tingkatkan kapan saja</h2>
        <p>Harga dan kuota sesuai paket yang berlaku saat ini.</p>
        <?php if ($yearlyDiscount > 0): ?>
        <div class="seg billing-toggle" role="group" aria-label="Periode pembayaran">
          <button type="button" class="is-active" data-period="month">Bulanan</button>
          <button type="button" data-period="year">Tahunan <span class="save">hemat <?= $yearlyDiscount ?>%</span></button>
        </div>
        <?php endif ?>
      </div>
      <div class="plan-grid">
        <?php foreach ($plans as $p): $year = (int) round($p['price_minor'] * 12 * (100 - min(50, $yearlyDiscount)) / 100); ?>
        <article class="plan reveal<?= $p['code'] === $featured ? ' featured' : '' ?>">
          <?php if ($p['code'] === $featured): ?><span class="ribbon">Paling populer</span><?php endif ?>
          <h3><?= esc($p['name']) ?></h3>
          <p class="plan-desc"><?= esc((string) ($p['description'] ?? '')) ?></p>
          <p class="price" data-month="<?= $p['price_minor'] ?>" data-year="<?= $year ?>">
            <?php if ($p['price_minor'] > 0): ?><span class="amount"><?= $fmtRp($p['price_minor']) ?></span><small class="per">/bulan</small><?php else: ?>Gratis<?php endif ?>
          </p>
          <?php if ($p['price_minor'] > 0 && $yearlyDiscount > 0): ?><p class="price-note" data-year-note="<?= esc($fmtRp($year), 'attr') ?>" hidden></p><?php endif ?>
          <ul>
            <?php foreach ($p['features'] as $f): $t = $featureText($f); if ($t === '') { continue; } ?>
            <li><i class="fa-solid fa-check" aria-hidden="true"></i> <?= esc($t) ?></li>
            <?php endforeach ?>
            <?php foreach ($p['features'] as $f): if ($f['enabled'] || ! in_array($f['feature_key'], ['model_choice', 'api_access', 'conversation_share'], true)) { continue; } ?>
            <li class="off"><i class="fa-solid fa-xmark" aria-hidden="true"></i> <?= esc($featureLabels[$f['feature_key']] ?? $f['feature_key']) ?></li>
            <?php endforeach ?>
          </ul>
          <a class="btn <?= $p['code'] === $featured ? 'primary' : 'ghost' ?>" href="<?= $cta ?>"><?= $p['price_minor'] > 0 ? 'Pilih ' . esc($p['name']) : 'Mulai gratis' ?></a>
        </article>
        <?php endforeach ?>
      </div>

      <details class="compare reveal">
        <summary>Bandingkan semua fitur paket</summary>
        <div class="table-wrap">
          <table>
            <thead><tr><th scope="col">Fitur</th><?php foreach ($plans as $p): ?><th scope="col"><?= esc($p['name']) ?></th><?php endforeach ?></tr></thead>
            <tbody>
              <?php foreach ($featureOrder as $key): $has = false; foreach ($plans as $p) { foreach ($p['features'] as $f) { if ($f['feature_key'] === $key) { $has = true; } } } if (! $has) { continue; } ?>
              <tr><th scope="row"><?= esc($featureLabels[$key]) ?></th>
                <?php foreach ($plans as $p): $cell = null; foreach ($p['features'] as $f) { if ($f['feature_key'] === $key) { $cell = $f; } } ?>
                <td><?php if (! $cell || ! $cell['enabled']): ?><i class="fa-solid fa-xmark off" aria-label="Tidak termasuk"></i><?php else: $t = $limitText($cell); ?><?= $t === '✓' ? '<i class="fa-solid fa-check on" aria-label="Termasuk"></i>' : esc($t) ?><?php endif ?></td>
                <?php endforeach ?>
              </tr>
              <?php endforeach ?>
            </tbody>
          </table>
        </div>
      </details>

      <?php if ($packs): ?>
      <div class="packs reveal">
        <div class="packs-head">
          <h3><i class="fa-solid fa-coins" aria-hidden="true"></i> Paket token tambahan</h3>
          <p>Kuota bulanan habis? Beli token tambahan dari Toko — dipakai otomatis setelah kuota paket habis.</p>
        </div>
        <div class="pack-grid">
          <?php foreach ($packs as $pk): ?>
          <article class="pack<?= $pk['highlight'] ? ' featured' : '' ?>">
            <?php if ($pk['highlight']): ?><span class="ribbon sm">Terlaris</span><?php endif ?>
            <strong class="pack-tokens"><?= $fmtCompact($pk['tokens']) ?> <small>token</small></strong>
            <span class="pack-name"><?= esc($pk['name']) ?></span>
            <span class="pack-price"><?= $fmtRp($pk['price_minor']) ?></span>
            <small class="muted"><?= $fmtRp(round($pk['price_minor'] / max(1, $pk['tokens'] / 1000))) ?> per 1.000 token · <?= $pk['valid_days'] ? 'berlaku ' . $pk['valid_days'] . ' hari' : 'tidak kedaluwarsa' ?></small>
          </article>
          <?php endforeach ?>
        </div>
      </div>
      <?php endif ?>
    </div>
  </section>
  <?php endif ?>

  <section class="section" id="faq">
    <div class="wrap narrow">
      <div class="section-head reveal"><span class="eyebrow">FAQ</span><h2>Pertanyaan umum</h2></div>
      <div class="faq">
        <details class="reveal"><summary>Apakah data dan file saya aman?</summary><p>Lampiran disimpan di luar folder publik, diperiksa terhadap makro, path traversal, zip bomb dan JavaScript PDF. Akses dibatasi per akun dan workspace, dan semua tindakan penting tercatat di audit log.</p></details>
        <details class="reveal"><summary>Model AI apa yang dipakai?</summary><p><?= $models ? 'Saat ini tersedia ' . esc(implode(', ', array_column($models, 'name'))) . '. ' : '' ?><?= $choicePlans ? 'Paket ' . esc(implode(', ', $choicePlans)) . ' dapat memilih model untuk setiap percakapan; paket lain memakai model otomatis.' : 'Model dipilih otomatis.' ?></p></details>
        <details class="reveal"><summary>Format file apa yang bisa dibuat?</summary><p>DOCX, XLSX, PPTX, PDF, TXT, HTML (untuk desain UI, dapat dipratinjau), dan gambar PNG dari skill Gambar.</p></details>
        <details class="reveal"><summary>File apa yang bisa dilampirkan?</summary><p>PDF (termasuk hasil scan), Word, Excel, PowerPoint, dan gambar JPG/PNG/WebP/GIF/BMP/AVIF hingga 10 MB per file.</p></details>
        <details class="reveal"><summary>Apa yang terjadi bila kuota token habis?</summary><p>Beli paket token tambahan di menu Toko — token dipakai otomatis setelah kuota bulanan habis — atau tingkatkan paket. Kuota bulanan direset setiap awal bulan.</p></details>
        <?php if ($apiEnabled): ?><details class="reveal"><summary>Apakah tersedia API untuk developer?</summary><p>Ya. Endpoint kompatibel OpenAI di <code><?= esc(rtrim(base_url('v1'), '/')) ?></code><?= $apiPlans ? ', tersedia di paket ' . esc(implode(', ', $apiPlans)) : '' ?>.<?= $billingMode === 'credit' ? ' Pemakaian API dibayar per token dari saldo prabayar.' : '' ?></p></details><?php endif ?>
        <details class="reveal"><summary>Bisakah dipakai bersama tim?</summary><p>Bisa. Buat workspace, undang anggota lewat email, dan atur peran owner/admin/anggota. Kuota mengikuti paket workspace.</p></details>
        <details class="reveal"><summary>Bagaimana cara pembayarannya?</summary><p>Melalui <?= esc($payText) ?>. Paket atau token aktif setelah pembayaran dikonfirmasi, dan kwitansi PDF bisa diunduh setelah lunas.</p></details>
        <details class="reveal"><summary>Bisa dipasang di ponsel?</summary><p>Bisa. Buka aplikasi di browser ponsel lalu pilih “Tambahkan ke layar utama” / “Pasang aplikasi”.</p></details>
      </div>
    </div>
  </section>

  <section class="final-cta">
    <div class="wrap">
      <h2>Siap mempercepat pekerjaan Anda?</h2>
      <p>Buat akun dalam satu menit. Tidak perlu kartu kredit.</p>
      <a class="btn light lg" href="<?= $cta ?>"><?= $registrationOpen ? 'Daftar gratis' : 'Masuk' ?> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
    </div>
  </section>
</main>

<footer class="footer">
  <div class="wrap footer-inner">
    <span class="brand small"><span class="mark"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i></span><?= esc($appName) ?> <span class="ver">v<?= esc($version) ?></span></span>
    <span>© <?= date('Y') ?> <?= esc($appName) ?><?php if ($supportEmail !== ''): ?> · <a href="mailto:<?= esc($supportEmail, 'attr') ?>"><?= esc($supportEmail) ?></a><?php endif ?></span>
    <nav aria-label="Tautan"><a href="/syarat">Syarat</a><a href="/privasi">Privasi</a><a href="/refund">Refund</a><a href="/status">Status</a><a href="/auth">Masuk</a><?php if ($registrationOpen): ?><a href="/auth/daftar">Daftar</a><?php endif ?></nav>
  </div>
</footer>
<button type="button" class="to-top" id="to-top" aria-label="Kembali ke atas" hidden><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></button>
</body>
</html>
