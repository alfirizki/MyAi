<?php
/** @var string $appName @var array $skills @var array $plans @var bool $registrationOpen @var string $supportEmail @var int $yearlyDiscount */
$featureLabels = [
    'tokens' => 'Token AI', 'chat' => 'Chat AI', 'attachments' => 'Lampiran', 'attachment_bytes' => 'Ukuran lampiran',
    'ocr' => 'OCR dokumen & gambar', 'generated_documents' => 'Dokumen dibuat', 'members' => 'Anggota workspace',
    'conversation_share' => 'Bagikan percakapan', 'image_generation' => 'Pembuatan gambar', 'web_research' => 'Riset web', 'api_access' => 'Akses API',
];
$fmtNum = static fn ($n) => number_format((float) $n, 0, ',', '.');
$featureText = static function (array $f) use ($featureLabels, $fmtNum): string {
    $label = $featureLabels[$f['feature_key']] ?? $f['feature_key'];
    if (! $f['enabled']) {
        return '';
    }
    if ($f['quota_limit'] === null) {
        return $label . (in_array($f['feature_key'], ['chat', 'conversation_share', 'ocr'], true) ? '' : ' tanpa batas');
    }
    $value = $f['feature_key'] === 'attachment_bytes' ? round($f['quota_limit'] / 1048576) . ' MB' : $fmtNum($f['quota_limit']);

    return $label . ': ' . $value . ($f['quota_period'] === 'month' && $f['feature_key'] !== 'members' ? '/bulan' : '');
};
$cta = $registrationOpen ? '/daftar' : '/masuk';
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#5b4ff5">
<title><?= esc($appName) ?> — Asisten AI untuk dokumen, riset, kode & gambar</title>
<meta name="description" content="<?= esc($appName) ?>: chat AI berbahasa Indonesia yang membuat presentasi, dokumen Office, riset bersumber, kode frontend & backend, analisis file dan gambar.">
<meta property="og:title" content="<?= esc($appName) ?>">
<meta property="og:description" content="Asisten AI untuk dokumen, riset, kode dan gambar.">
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
<a class="skip" href="#isi">Lompat ke konten</a>
<header class="nav">
  <div class="wrap nav-inner">
    <a class="brand" href="/"><span class="mark"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i></span><?= esc($appName) ?></a>
    <nav class="nav-links" aria-label="Navigasi utama">
      <a href="#skill">Skill</a><a href="#fitur">Fitur</a><?php if ($plans): ?><a href="#harga">Harga</a><?php endif ?><a href="#faq">FAQ</a>
    </nav>
    <div class="nav-cta">
      <a class="btn ghost" href="/masuk">Masuk</a>
      <?php if ($registrationOpen): ?><a class="btn primary" href="/daftar">Daftar gratis</a><?php endif ?>
    </div>
  </div>
</header>

<main id="isi">
  <section class="hero">
    <div class="wrap hero-grid">
      <div class="hero-copy">
        <span class="eyebrow"><i class="fa-solid fa-bolt" aria-hidden="true"></i> <?= count($skills) ?: 7 ?> skill AI dalam satu ruang kerja</span>
        <h1>Asisten AI yang <em>menyelesaikan pekerjaan</em>, bukan sekadar menjawab.</h1>
        <p class="lead">Minta presentasi PPTX, surat & laporan Word, tabel Excel, riset bersumber, kode UI dan backend, analisis PDF hasil scan, hingga gambar — langsung dari satu percakapan berbahasa Indonesia.</p>
        <div class="hero-cta">
          <a class="btn primary lg" href="<?= $cta ?>"><?= $registrationOpen ? 'Mulai gratis' : 'Masuk ke aplikasi' ?> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
          <a class="btn ghost lg" href="#skill">Lihat skill</a>
        </div>
        <ul class="trust">
          <li><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> 2FA & audit log</li>
          <li><i class="fa-solid fa-lock" aria-hidden="true"></i> File diperiksa keamanannya</li>
          <li><i class="fa-solid fa-users" aria-hidden="true"></i> Workspace tim</li>
        </ul>
      </div>
      <div class="hero-demo" aria-hidden="true">
        <div class="demo-window">
          <div class="demo-bar"><i></i><i></i><i></i><span>Percakapan baru</span></div>
          <div class="demo-body">
            <div class="demo-chip"><i class="fa-solid fa-person-chalkboard"></i> Presentasi</div>
            <div class="demo-msg user">Buat presentasi 8 slide strategi pemasaran Q1 untuk direksi</div>
            <div class="demo-msg ai">
              <p><strong>Strategi Pemasaran Q1 2027</strong></p>
              <p>1. Ringkasan kinerja Q4 · 2. Insight pelanggan · 3. Target & KPI …</p>
              <div class="demo-file"><span class="ic pptx"><i class="fa-solid fa-file-powerpoint"></i></span><span><b>strategi-q1.pptx</b><small>Presentasi · siap diunduh</small></span><i class="fa-solid fa-download"></i></div>
            </div>
            <div class="demo-msg user">Sekarang buatkan gambar poster peluncurannya</div>
            <div class="demo-typing"><i></i><i></i><i></i></div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <?php if ($skills): ?>
  <section class="section" id="skill">
    <div class="wrap">
      <div class="section-head">
        <span class="eyebrow">Skill AI</span>
        <h2>Satu asisten, keahlian spesialis</h2>
        <p>Cukup tulis kebutuhan Anda — skill, format file, dan kemampuan (riset web, pembuatan gambar) dipilih otomatis dari isi pesan.</p>
      </div>
      <div class="skill-grid">
        <?php foreach ($skills as $s): ?>
        <article class="skill">
          <span class="skill-ic"><i class="fa-solid fa-<?= esc(preg_replace('/[^a-z0-9-]/', '', $s['icon'] ?: 'wand-magic-sparkles'), 'attr') ?>" aria-hidden="true"></i></span>
          <h3><?= esc($s['name']) ?></h3>
          <p><?= esc($s['description']) ?></p>
          <?php if ($s['allowed_formats'] || $s['capability'] !== 'chat'): ?>
          <div class="tags">
            <?php if ($s['capability'] === 'image'): ?><span>PNG</span><?php endif ?>
            <?php if ($s['capability'] === 'research'): ?><span>Sumber web</span><?php endif ?>
            <?php foreach ($s['allowed_formats'] as $f): ?><span><?= esc(strtoupper($f)) ?></span><?php endforeach ?>
          </div>
          <?php endif ?>
        </article>
        <?php endforeach ?>
      </div>
    </div>
  </section>
  <?php endif ?>

  <section class="section alt" id="fitur">
    <div class="wrap">
      <div class="section-head">
        <span class="eyebrow">Fitur</span>
        <h2>Siap dipakai tim, aman untuk produksi</h2>
      </div>
      <div class="feature-grid">
        <div class="feature"><i class="fa-solid fa-file-export" aria-hidden="true"></i><h3>Dokumen jadi</h3><p>DOCX, XLSX, PPTX, PDF, TXT dan HTML dibuat langsung dari jawaban, lengkap dengan pratinjau.</p></div>
        <div class="feature"><i class="fa-solid fa-eye" aria-hidden="true"></i><h3>OCR & analisis file</h3><p>Lampirkan PDF scan, gambar, Word, Excel atau PowerPoint — teks diekstrak dan dianalisis.</p></div>
        <div class="feature"><i class="fa-solid fa-bolt" aria-hidden="true"></i><h3>Jawaban streaming</h3><p>Teks muncul seketika saat dihasilkan, tanpa menunggu jawaban selesai.</p></div>
        <div class="feature"><i class="fa-solid fa-magnifying-glass-chart" aria-hidden="true"></i><h3>Riset bersumber</h3><p>Hasil pencarian web terkini dengan sitasi [n] yang bisa ditelusuri.</p></div>
        <div class="feature"><i class="fa-solid fa-users" aria-hidden="true"></i><h3>Workspace & paket</h3><p>Undang anggota, atur peran, kuota per paket dan pembayaran online.</p></div>
        <div class="feature"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i><h3>Keamanan</h3><p>2FA TOTP, manajemen sesi, CSP ketat, pemindaian lampiran, audit log tak dapat diubah.</p></div>
        <div class="feature"><i class="fa-solid fa-share-nodes" aria-hidden="true"></i><h3>Bagikan & arsip</h3><p>Sematkan, arsipkan, dan bagikan snapshot percakapan dengan tautan kedaluwarsa.</p></div>
        <div class="feature"><i class="fa-solid fa-mobile-screen" aria-hidden="true"></i><h3>Pasang sebagai aplikasi</h3><p>PWA: pasang di ponsel atau desktop dan terima notifikasi saat jawaban siap.</p></div>
      </div>
    </div>
  </section>

  <?php if ($plans): ?>
  <section class="section" id="harga">
    <div class="wrap">
      <div class="section-head">
        <span class="eyebrow">Harga</span>
        <h2>Mulai gratis, tingkatkan kapan saja</h2>
        <?php if ($yearlyDiscount > 0): ?><p>Bayar tahunan hemat <?= $yearlyDiscount ?>%.</p><?php endif ?>
      </div>
      <div class="plan-grid">
        <?php foreach ($plans as $i => $p): ?>
        <article class="plan<?= $p['code'] === 'pro' ? ' featured' : '' ?>">
          <?php if ($p['code'] === 'pro'): ?><span class="ribbon">Paling populer</span><?php endif ?>
          <h3><?= esc($p['name']) ?></h3>
          <p class="plan-desc"><?= esc((string) ($p['description'] ?? '')) ?></p>
          <p class="price"><?php if ($p['price_minor'] > 0): ?>Rp<?= $fmtNum($p['price_minor']) ?><small>/bulan</small><?php else: ?>Gratis<?php endif ?></p>
          <ul>
            <?php foreach ($p['features'] as $f): $t = $featureText($f); if ($t === '') { continue; } ?>
            <li><i class="fa-solid fa-check" aria-hidden="true"></i> <?= esc($t) ?></li>
            <?php endforeach ?>
          </ul>
          <a class="btn <?= $p['code'] === 'pro' ? 'primary' : 'ghost' ?>" href="<?= $cta ?>"><?= $p['price_minor'] > 0 ? 'Pilih ' . esc($p['name']) : 'Mulai gratis' ?></a>
        </article>
        <?php endforeach ?>
      </div>
    </div>
  </section>
  <?php endif ?>

  <section class="section alt" id="faq">
    <div class="wrap narrow">
      <div class="section-head"><span class="eyebrow">FAQ</span><h2>Pertanyaan umum</h2></div>
      <details><summary>Apakah data dan file saya aman?</summary><p>Lampiran disimpan di luar folder publik, diperiksa terhadap makro, path traversal, zip bomb dan JavaScript PDF. Akses dibatasi per akun dan workspace, dan semua tindakan penting tercatat di audit log.</p></details>
      <details><summary>Format file apa yang bisa dibuat?</summary><p>DOCX, XLSX, PPTX, PDF, TXT, HTML (untuk desain UI, dapat dipratinjau), dan gambar PNG dari skill Gambar.</p></details>
      <details><summary>File apa yang bisa dilampirkan?</summary><p>PDF (termasuk hasil scan), Word, Excel, PowerPoint, dan gambar JPG/PNG/WebP/GIF/BMP/AVIF hingga 10 MB per file.</p></details>
      <details><summary>Bisakah dipakai bersama tim?</summary><p>Bisa. Buat workspace, undang anggota lewat email, dan atur peran owner/admin/anggota. Kuota mengikuti paket workspace.</p></details>
      <details><summary>Bagaimana cara pembayarannya?</summary><p>Pembayaran online (transfer bank, e-wallet, kartu) melalui gateway pembayaran; paket aktif otomatis setelah pembayaran terkonfirmasi.</p></details>
      <details><summary>Bisa dipasang di ponsel?</summary><p>Bisa. Buka aplikasi di browser ponsel lalu pilih “Tambahkan ke layar utama” / “Pasang aplikasi”.</p></details>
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
    <span class="brand small"><span class="mark"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i></span><?= esc($appName) ?></span>
    <span>© <?= date('Y') ?> <?= esc($appName) ?><?php if ($supportEmail !== ''): ?> · <a href="mailto:<?= esc($supportEmail, 'attr') ?>"><?= esc($supportEmail) ?></a><?php endif ?></span>
    <nav aria-label="Tautan"><a href="/masuk">Masuk</a><?php if ($registrationOpen): ?><a href="/daftar">Daftar</a><?php endif ?></nav>
  </div>
</footer>
</body>
</html>
