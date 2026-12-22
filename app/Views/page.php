<?php
/**
 * Halaman publik sederhana (legal & status) dengan gaya landing page.
 * @var string $title @var string $slug @var string $appName @var string $supportEmail @var bool $registrationOpen
 * @var ?string $html @var ?string $updated @var ?array $status @var ?array $guide
 */
$links = ['docs/api' => 'Panduan API', 'syarat' => 'Syarat & Ketentuan', 'privasi' => 'Kebijakan Privasi', 'refund' => 'Kebijakan Refund', 'status' => 'Status layanan'];
$icons = ['ok' => 'circle-check', 'degraded' => 'triangle-exclamation', 'down' => 'circle-xmark', 'maintenance' => 'screwdriver-wrench'];
$labels = \App\Libraries\StatusPage::LABELS;
$fmtDate = static function (?string $utc): string {
    if (! $utc) {
        return '';
    }
    $d = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Jakarta'));
    $bulan = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    return $d->format('j') . ' ' . $bulan[(int) $d->format('n')] . ' ' . $d->format('Y, H.i') . ' WIB';
};
?><!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#f7f9fc" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#070a10" media="(prefers-color-scheme: dark)">
<title><?= esc($title) ?> — <?= esc($appName) ?></title>
<link rel="icon" href="/favicon.ico">
<script src="/theme-init.js?v=<?= $v('theme-init.js') ?>"></script>
<link rel="preload" href="/assets/fonts/inter-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/assets/fontawesome/css/fontawesome.min.css?v=6.7.2">
<link rel="stylesheet" href="/assets/fontawesome/css/solid.min.css?v=6.7.2">
<link rel="stylesheet" href="/landing.css?v=<?= $v('landing.css') ?>">
<script src="/landing.js?v=<?= $v('landing.js') ?>" defer></script>
</head>
<body class="doc-page">
<header class="nav" id="nav">
  <div class="wrap nav-inner">
    <a class="brand" href="/"><span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="5" r="2"/><circle cx="5" cy="17" r="2"/><circle cx="19" cy="17" r="2"/><circle cx="12" cy="12" r="2.4" fill="currentColor"/><path d="M12 7v2.6M10 13.4 6.6 15.8M14 13.4l3.4 2.4"/></svg></span><?= esc($appName) ?></a>
    <div class="nav-cta">
      <button class="icon-btn theme-toggle" type="button" id="theme-toggle" aria-label="Ganti mode terang atau gelap"><i class="fa-solid fa-sun" aria-hidden="true"></i><i class="fa-solid fa-moon" aria-hidden="true"></i></button>
      <a class="btn line hide-sm" href="/auth">Masuk</a>
      <?php if ($registrationOpen): ?><a class="btn primary" href="/auth/daftar">Daftar</a><?php endif ?>
    </div>
  </div>
</header>
<main class="wrap doc<?= isset($guide) ? ' doc-wide' : '' ?>" id="isi">
  <nav class="doc-tabs" aria-label="Halaman informasi">
    <?php foreach ($links as $k => $label): ?><a href="/<?= $k ?>"<?= $k === $slug ? ' aria-current="page"' : '' ?>><?= esc($label) ?></a><?php endforeach ?>
  </nav>
  <h1><?= esc($title) ?></h1>
  <?php if (isset($status)): $s = $status; ?>
    <section class="status-hero is-<?= esc($s['overall'], 'attr') ?>">
      <i class="fa-solid fa-<?= $icons[$s['overall']] ?? 'circle-info' ?>" aria-hidden="true"></i>
      <div><strong><?= esc($s['headline']) ?></strong><small>Diperbarui <?= esc($fmtDate($s['checked_at'])) ?></small></div>
    </section>
    <?php if ($s['notice']): ?>
      <section class="status-notice"><strong>Pengumuman<?= $s['notice_at'] ? ' · ' . esc($fmtDate($s['notice_at'])) : '' ?></strong><p><?= nl2br(esc($s['notice'])) ?></p></section>
    <?php endif ?>
    <ul class="status-list">
      <?php foreach ($s['components'] as $c): ?>
        <li><span><?= esc($c['name']) ?></span><span class="status-pill is-<?= esc($c['status'], 'attr') ?>"><i class="fa-solid fa-<?= $icons[$c['status']] ?? 'circle' ?>" aria-hidden="true"></i> <?= esc($labels[$c['status']] ?? $c['status']) ?></span></li>
      <?php endforeach ?>
    </ul>
    <?php if ($s['uptime']): ?>
      <p class="muted">Ketersediaan (permintaan tanpa galat server): 24 jam <?= $s['uptime']['24h'] === null ? '—' : esc(number_format($s['uptime']['24h'], 2, ',', '.')) . '%' ?> · 7 hari <?= $s['uptime']['7d'] === null ? '—' : esc(number_format($s['uptime']['7d'], 2, ',', '.')) . '%' ?></p>
    <?php endif ?>
    <p class="muted">Data mentah: <a href="/status?format=json">/status?format=json</a>. Ada masalah yang tidak tercantum? <?= $supportEmail !== '' ? 'Hubungi <a href="mailto:' . esc($supportEmail, 'attr') . '">' . esc($supportEmail) . '</a> atau buat' : 'Buat' ?> tiket di menu Bantuan.</p>
  <?php elseif (isset($guide)): ?>
    <?= view('partials/api_guide', $guide) ?>
  <?php else: ?>
    <?php if ($updated): ?><p class="muted">Terakhir diperbarui <?= esc($fmtDate($updated)) ?></p><?php endif ?>
    <article class="doc-body"><?= $html ?></article>
  <?php endif ?>
</main>
<footer class="footer">
  <div class="wrap footer-inner">
    <span>© <?= date('Y') ?> <?= esc($appName) ?><?php if ($supportEmail !== ''): ?> · <a href="mailto:<?= esc($supportEmail, 'attr') ?>"><?= esc($supportEmail) ?></a><?php endif ?></span>
    <nav aria-label="Tautan"><?php foreach ($links as $k => $label): ?><a href="/<?= $k ?>"><?= esc($label) ?></a><?php endforeach ?></nav>
  </div>
</footer>
</body>
</html>
