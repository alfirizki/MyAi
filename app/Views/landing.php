<?php
/**
 * Landing page publik. Semua angka (paket, harga, model, tarif token, paket token) berasal dari data yang diatur admin.
 * @var string $appName @var string $tagline @var string $version @var array $skills @var array $plans @var array $models @var array $packs
 * @var string $billingMode @var bool $apiEnabled @var array $payment @var bool $registrationOpen @var string $supportEmail @var int $yearlyDiscount
 * @var ?array $status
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
$minPrice = null;
foreach ($plans as $p) {
    $minPrice = $minPrice === null ? $p['price_minor'] : min($minPrice, $p['price_minor']);
}
$headline = $tagline !== '' ? $tagline : 'Asisten AI yang menyelesaikan pekerjaan, bukan sekadar menjawab.';
$payText = $payment['manual'] ? 'QRIS (DANA, GoPay, OVO, ShopeePay, m-banking) atau transfer bank' : ($payment['midtrans'] ? 'pembayaran online (transfer bank, e-wallet, kartu)' : 'QRIS atau transfer bank');
$landingData = ['models' => $models, 'yearlyDiscount' => $yearlyDiscount];
$minToken = null;
foreach ($priced as $m) {
    foreach ([$m['input'], $m['output']] as $pv) {
        if ($pv !== null && $pv > 0) {
            $minToken = $minToken === null ? $pv : min($minToken, $pv);
        }
    }
}
$overall = $status['overall'] ?? null;
$chatStatus = null;
foreach ($status['components'] ?? [] as $c) {
    if ($c['name'] === 'Chat AI') {
        $chatStatus = $c['status'];
    }
}
$statusLabels = \App\Libraries\StatusPage::LABELS;
$apiBase = rtrim(base_url('v1'), '/');
$demoModel = $models[0]['name'] ?? 'Otomatis';
$payShort = $payment['manual'] ? 'QRIS & transfer bank' : ($payment['midtrans'] ? 'Pembayaran online' : 'QRIS & transfer');
$stats = [[(string) count($models), 'Model AI tersedia']];
if ($minToken !== null) {
    $stats[] = [$fmtRp($minToken), 'Tarif mulai / 1 jt token'];
}
if ($apiEnabled) {
    $stats[] = ['/v1', 'API kompatibel OpenAI'];
}
$stats[] = [$minPrice ? $fmtRp($minPrice) : 'Gratis', 'Paket mulai dari'];
$ticker = ['Chat streaming', 'Riset web bersumber', 'Analisis dokumen & OCR', 'Workspace tim', '2FA & audit log', 'Bayar ' . $payShort];
if ($apiEnabled) {
    array_splice($ticker, 1, 0, ['chat/completions', 'embeddings', 'function calling']);
}
$icon = static fn (string $name) => '<i class="fa-solid fa-' . $name . '" aria-hidden="true"></i>';
$features = [
    ['Presentasi siap pakai', 'Tulis topik, dapatkan presentasi lengkap dengan struktur slide dan poin bicara, siap diunduh.'],
    ['Dokumen & tabel', 'Surat resmi, laporan, notulen, dan lembar kerja langsung dari percakapan.'],
    ['Riset bersumber', 'Jawaban dengan rujukan web terbaru bernomor yang bisa diperiksa satu per satu.'],
    ['Analisis dokumen', 'Ringkas dokumen hasil scan, bandingkan isi, dan ambil tabel dari gambar.'],
    ['Kode frontend & backend', 'Halaman web yang bisa dipratinjau, endpoint REST, dan penjelasan arsitektur.'],
    ['Aman untuk tim', 'Workspace bersama, peran anggota, 2FA, kontrol sesi perangkat, dan audit log.'],
];
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#f7f9fc" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#070a10" media="(prefers-color-scheme: dark)">
<title><?= esc($appName) ?> — <?= esc($tagline !== '' ? $tagline : 'Asisten AI untuk dokumen, riset, kode & gambar') ?></title>
<meta name="description" content="<?= esc($tagline !== '' ? $appName . ': ' . $tagline : $appName . ': chat AI berbahasa Indonesia untuk presentasi, dokumen, riset bersumber, kode, dan analisis file, plus API kompatibel OpenAI.') ?>">
<meta property="og:title" content="<?= esc($appName) ?>">
<meta property="og:description" content="<?= esc($tagline !== '' ? $tagline : 'Asisten AI untuk dokumen, riset, kode dan gambar.') ?>">
<meta property="og:type" content="website">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="icon" href="/favicon.ico">
<link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
<script src="/theme-init.js?v=<?= $v('theme-init.js') ?>"></script>
<link rel="preload" href="/assets/fonts/inter-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/assets/fonts/space-grotesk-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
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
    <a class="brand" href="/"><span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="5" r="2"/><circle cx="5" cy="17" r="2"/><circle cx="19" cy="17" r="2"/><circle cx="12" cy="12" r="2.4" fill="currentColor"/><path d="M12 7v2.6M10 13.4 6.6 15.8M14 13.4l3.4 2.4"/></svg></span><?= esc($appName) ?></a>
    <nav class="nav-links" id="nav-links" aria-label="Navigasi utama">
      <a href="#fitur">Fitur</a><?php if ($apiEnabled): ?><a href="#api">API</a><?php endif ?><?php if ($models): ?><a href="#model">Model</a><?php endif ?><?php if ($plans): ?><a href="#harga">Harga</a><?php endif ?><a href="#faq">FAQ</a>
      <a class="only-mobile" href="/auth">Masuk</a>
    </nav>
    <div class="nav-cta">
      <button class="icon-btn theme-toggle" type="button" id="theme-toggle" aria-label="Ganti mode terang atau gelap"><?= $icon('sun') ?><?= $icon('moon') ?></button>
      <a class="btn line hide-sm" href="/auth">Masuk</a>
      <?php if ($registrationOpen): ?><a class="btn primary" href="/auth/daftar">Daftar gratis</a><?php endif ?>
      <button class="icon-btn nav-toggle" type="button" aria-expanded="false" aria-controls="nav-links" aria-label="Buka menu"><?= $icon('bars') ?></button>
    </div>
  </div>
</header>

<main id="isi">
  <section class="hero">
    <div class="hero-grid-bg" aria-hidden="true"></div>
    <div class="hero-scan" aria-hidden="true"></div>
    <div class="wrap hero-inner">
      <div class="hero-copy">
        <?php if ($overall !== null): ?>
        <a class="status-badge is-<?= esc($overall, 'attr') ?>" href="/status"><span class="dot"></span><?= esc($status['headline']) ?><?= $apiEnabled ? ' · API v1 kompatibel OpenAI' : '' ?></a>
        <?php endif ?>
        <?php $hw = preg_split('/\s+/u', trim($headline)); $hLast = array_pop($hw); ?>
        <h1><?= esc(implode(' ', $hw)) ?> <span class="nowrap"><?= esc($hLast) ?><span class="caret" aria-hidden="true"></span></span></h1>
        <p class="lead">Tulis kebutuhan Anda dalam bahasa Indonesia, dapatkan hasil kerja yang siap dipakai: dari riset bersumber hingga kode dan analisis dokumen.<?= $apiEnabled ? ' Tersedia juga sebagai API untuk aplikasi Anda.' : '' ?></p>
        <div class="hero-cta">
          <a class="btn primary lg glow" href="<?= $cta ?>"><?= $registrationOpen ? 'Mulai gratis' : 'Masuk ke aplikasi' ?> <?= $icon('arrow-right') ?></a>
          <?php if ($apiEnabled): ?><a class="btn line lg mono" href="/docs/api">&lt;/&gt; Panduan API</a><?php else: ?><a class="btn line lg" href="#fitur">Lihat fitur</a><?php endif ?>
        </div>
        <ul class="trust">
          <li><?= $icon('check') ?> Tanpa kartu kredit</li>
          <li><?= $icon('check') ?> Bayar <?= esc($payShort) ?></li>
          <li><?= $icon('check') ?> 2FA &amp; audit log</li>
        </ul>
      </div>

      <div class="hero-art">
        <svg class="net" viewBox="0 0 600 520" aria-hidden="true">
          <g class="net-lines"><path d="M40 80 L160 40 L300 70 L440 30 L560 90"/><path d="M40 80 L120 220 L40 380 L140 480"/><path d="M560 90 L500 240 L580 400 L470 490"/><path d="M160 40 L120 220 L300 260"/><path d="M440 30 L500 240 L300 260"/><path d="M40 380 L300 260 L580 400"/></g>
          <g class="net-nodes"><circle cx="40" cy="80" r="4"/><circle cx="160" cy="40" r="3"/><circle cx="440" cy="30" r="4"/><circle cx="560" cy="90" r="3"/><circle cx="120" cy="220" r="3"/><circle cx="500" cy="240" r="4"/><circle cx="40" cy="380" r="3"/><circle cx="580" cy="400" r="4"/><circle cx="140" cy="480" r="3"/><circle cx="470" cy="490" r="3"/></g>
        </svg>
        <div class="glow-frame">
          <div class="demo" role="img" aria-label="Contoh percakapan: pengguna meminta presentasi, AI membuat file presentasi 8 slide">
            <div class="demo-bar"><i></i><i></i><i></i><b>Percakapan baru</b><span class="demo-model"><span class="dot"></span>model: <?= esc($demoModel) ?></span></div>
            <div class="demo-body" aria-hidden="true">
              <div class="msg user k1">Buat presentasi 8 slide strategi pemasaran Q1 untuk direksi</div>
              <div class="thinking"><span class="k2"><span class="bars"><i></i><i></i><i></i></span>Menganalisis permintaan · menyusun kerangka…</span><span class="k3"><?= $icon('check') ?> Selesai · siap diunduh</span></div>
              <div class="msg ai">
                <p class="k4"><strong>Strategi Pemasaran Q1</strong></p>
                <p class="k5 muted">1. Ringkasan kinerja · 2. Insight pelanggan · 3. Target &amp; KPI · 4. Kanal · 5. Anggaran …</p>
                <div class="file k6"><span class="file-ic"><?= $icon('file-lines') ?></span><span><b>Strategi Pemasaran Q1</b><small>8 slide · siap diunduh</small></span><?= $icon('download') ?></div>
              </div>
              <div class="composer">Tulis pesan atau lampirkan file…<span><?= $icon('arrow-up') ?></span></div>
            </div>
          </div>
        </div>
        <?php if ($apiEnabled): ?>
        <div class="live-log hide-sm" aria-hidden="true">
          <div class="live-head"><span class="dot"></span>contoh log · /v1</div>
          <div class="live-win"><div class="live-roll">
            <div><em>200</em> chat/completions · 812 tok</div><div><em>200</em> embeddings · 64 tok</div><div><em>200</em> chat/completions · stream</div><div><em>200</em> images/generations</div><div><em>200</em> chat/completions · 812 tok</div>
          </div></div>
        </div>
        <?php endif ?>
      </div>
    </div>
    <div class="wrap">
      <dl class="stats">
        <?php foreach ($stats as [$val, $label]): ?><div class="reveal"><dt><?= esc($label) ?></dt><dd><?= esc($val) ?></dd></div><?php endforeach ?>
      </dl>
    </div>
  </section>

  <div class="ticker" aria-hidden="true"><div class="ticker-track">
    <?php foreach (array_merge($ticker, $ticker) as $tk): ?><span><b>◆</b> <?= esc($tk) ?></span><?php endforeach ?>
  </div></div>

  <section class="band" id="fitur">
    <div class="wrap">
      <p class="eyebrow">01 · Kemampuan</p>
      <h2>Satu percakapan, hasil kerja yang siap dipakai.</h2>
      <div class="feature-grid">
        <?php foreach ($features as $i => [$title, $text]): ?>
        <article class="card reveal">
          <div class="card-top"><span class="mono-no"><?= sprintf('%02d', $i + 1) ?></span><svg class="signal s<?= $i % 3 ?>" viewBox="0 0 54 22" aria-hidden="true"><path d="M3 11h12l4-8 6 16 5-12 4 4h17"/></svg></div>
          <h3><?= esc($title) ?></h3>
          <p><?= esc($text) ?></p>
        </article>
        <?php endforeach ?>
      </div>
    </div>
  </section>

  <?php if ($apiEnabled): ?>
  <section class="band alt" id="api">
    <div class="wrap split-grid">
      <div>
        <p class="eyebrow">02 · Untuk developer</p>
        <h2>API kompatibel OpenAI. Ganti base URL, selesai.</h2>
        <p class="sub">Pakai SDK OpenAI yang sudah ada. <?= $billingMode === 'credit' ? 'Bayar per token dari saldo rupiah, pantau' : 'Pantau' ?> pemakaian per API key, dan batasi akses per proyek.</p>
        <dl class="kv">
          <div><dt>base_url</dt><dd><code><?= esc($apiBase) ?></code></dd></div>
          <div><dt>endpoints</dt><dd>chat/completions, embeddings, images, models</dd></div>
          <div><dt>penagihan</dt><dd><?= $billingMode === 'credit' ? 'Saldo rupiah prabayar, per token' : 'Kuota token paket' ?></dd></div>
          <div><dt>akses</dt><dd><?= $apiPlans ? 'Paket ' . esc(implode(', ', $apiPlans)) : 'Diatur per paket' ?> · banyak API key, batas per kunci</dd></div>
        </dl>
        <a class="btn line" href="/docs/api"><i class="fa-solid fa-book" aria-hidden="true"></i> Panduan VS Code, OpenCode, Hermes &amp; lainnya</a>
      </div>
      <div class="code-card">
        <div class="code-tabs" role="tablist" aria-label="Contoh kode">
          <button type="button" role="tab" aria-selected="true" data-code="curl">curl</button><button type="button" role="tab" aria-selected="false" data-code="python">python</button><button type="button" role="tab" aria-selected="false" data-code="node">node</button>
          <span class="code-live"><span class="dot"></span>stream: true</span>
        </div>
<pre class="code" data-code-panel="curl"><code><span class="t-cmd">curl</span> <?= esc($apiBase) ?>/chat/completions \
  -H <span class="t-str">"Authorization: Bearer $API_KEY"</span> \
  -H <span class="t-str">"Content-Type: application/json"</span> \
  -d <span class="t-str">'{"model": "<?= esc($demoModel) ?>", "stream": true,
       "messages": [{"role": "user", "content": "Halo!"}]}'</span></code></pre>
<pre class="code" data-code-panel="python" hidden><code><span class="t-cmd">from</span> openai <span class="t-cmd">import</span> OpenAI

client = OpenAI(base_url=<span class="t-str">"<?= esc($apiBase) ?>"</span>, api_key=API_KEY)
stream = client.chat.completions.create(
    model=<span class="t-str">"<?= esc($demoModel) ?>"</span>, stream=<span class="t-cmd">True</span>,
    messages=[{<span class="t-str">"role"</span>: <span class="t-str">"user"</span>, <span class="t-str">"content"</span>: <span class="t-str">"Halo!"</span>}])</code></pre>
<pre class="code" data-code-panel="node" hidden><code><span class="t-cmd">import</span> OpenAI <span class="t-cmd">from</span> <span class="t-str">"openai"</span>;

<span class="t-cmd">const</span> client = <span class="t-cmd">new</span> OpenAI({ baseURL: <span class="t-str">"<?= esc($apiBase) ?>"</span>, apiKey: API_KEY });
<span class="t-cmd">const</span> stream = <span class="t-cmd">await</span> client.chat.completions.create({
  model: <span class="t-str">"<?= esc($demoModel) ?>"</span>, stream: <span class="t-cmd">true</span>,
  messages: [{ role: <span class="t-str">"user"</span>, content: <span class="t-str">"Halo!"</span> }] });</code></pre>
        <div class="stream-out" aria-hidden="true">
          <div class="k4">data: {"delta": {"content": "Halo"}}</div>
          <div class="k5">data: {"delta": {"content": "! Ada yang bisa saya bantu?"}}</div>
          <div class="k6"><em>data: [DONE]</em><span class="caret sm"></span></div>
        </div>
      </div>
    </div>
  </section>
  <?php endif ?>

  <?php if ($models): ?>
  <section class="band" id="model">
    <div class="wrap">
      <div class="head-row">
        <div>
          <p class="eyebrow"><?= $apiEnabled ? '03' : '02' ?> · Model &amp; tarif</p>
          <h2><?= $priced ? 'Tarif transparan per 1 juta token.' : 'Model yang tersedia.' ?></h2>
        </div>
        <p class="sub"><?php if ($choicePlans): ?>Paket <?= esc(implode(', ', $choicePlans)) ?> dapat memilih model sendiri; paket lain memakai model otomatis.<?php else: ?>Model dipilih otomatis untuk setiap percakapan.<?php endif ?><?= $priced ? ' Harga dalam rupiah, saldo hanya terpotong sesuai token yang dipakai.' : '' ?></p>
      </div>
      <div class="model-tools">
        <div class="seg" role="group" aria-label="Saring model">
          <button type="button" class="is-active" data-filter="all">Semua</button>
          <button type="button" data-filter="vision"><?= $icon('eye') ?> Baca gambar</button>
          <?php if ($priced): ?><button type="button" data-filter="cheap"><?= $icon('arrow-down-short-wide') ?> Termurah</button><?php endif ?>
        </div>
        <?php if ($chatStatus !== null): ?><a class="status-chip is-<?= esc($chatStatus, 'attr') ?>" href="/status"><span class="dot"></span>Chat AI: <?= esc($statusLabels[$chatStatus] ?? $chatStatus) ?></a><?php endif ?>
        <label class="search"><?= $icon('magnifying-glass') ?><input type="search" id="model-search" placeholder="Cari model…" aria-label="Cari model"></label>
      </div>
      <div class="table-wrap">
        <table class="data models stack">
          <thead><tr><th scope="col">Model</th><th scope="col">Kemampuan</th><th scope="col" class="num">Input / 1 jt token</th><th scope="col" class="num">Output / 1 jt token</th></tr></thead>
          <tbody id="model-grid">
            <?php foreach ($models as $i => $m): ?>
            <tr class="model-card" data-name="<?= esc(strtolower($m['name']), 'attr') ?>" data-vision="<?= $m['vision'] ? '1' : '0' ?>" data-price="<?= $m['input'] === null && $m['output'] === null ? '' : esc((string) (($m['input'] ?? 0) + ($m['output'] ?? 0)), 'attr') ?>" data-order="<?= $i ?>">
              <th scope="row" data-l="Model"><?= esc($m['name']) ?><?php if ($m['is_default']): ?> <span class="tag">OTOMATIS</span><?php endif ?></th>
              <td data-l="Kemampuan"><?= $m['vision'] ? 'Teks &amp; gambar' : 'Teks' ?></td>
              <?php if ($m['input'] !== null || $m['output'] !== null): ?>
              <td class="num" data-l="Input"><?= $m['input'] === null ? '—' : $fmtRp($m['input']) ?></td>
              <td class="num" data-l="Output"><?= $m['output'] === null ? '—' : $fmtRp($m['output']) ?></td>
              <?php else: ?>
              <td class="num muted" data-l="Tarif" colspan="2">Termasuk kuota token paket</td>
              <?php endif ?>
            </tr>
            <?php endforeach ?>
            <tr id="model-empty" hidden><td colspan="4" class="muted">Tidak ada model yang cocok.</td></tr>
          </tbody>
        </table>
      </div>

      <?php if ($priced): ?>
      <div class="calc" id="calc">
        <div class="calc-copy">
          <h3>Perkirakan biaya token Anda</h3>
          <p><?= $billingMode === 'credit' ? 'Pemakaian API dibayar per token dari saldo prabayar.' : 'Perkiraan biaya berdasarkan tarif token per model.' ?> Geser untuk menyesuaikan pemakaian.</p>
          <div class="calc-result" aria-live="polite">
            <div><small>Per bulan</small><strong id="calc-month">—</strong></div>
            <div><small>Per permintaan</small><strong id="calc-one">—</strong></div>
            <div><small>Token per bulan</small><strong id="calc-tokens">—</strong></div>
          </div>
        </div>
        <form class="calc-form" id="calc-form">
          <label for="calc-model">Model</label>
          <select id="calc-model">
            <?php foreach ($priced as $m): ?><option value="<?= esc($m['name'], 'attr') ?>"><?= esc($m['name']) ?></option><?php endforeach ?>
          </select>
          <label for="calc-in">Token input per permintaan <output id="calc-in-v">1.000</output></label><input type="range" id="calc-in" min="100" max="20000" step="100" value="1000">
          <label for="calc-out">Token output per permintaan <output id="calc-out-v">500</output></label><input type="range" id="calc-out" min="50" max="8000" step="50" value="500">
          <label for="calc-n">Permintaan per bulan <output id="calc-n-v">1.000</output></label><input type="range" id="calc-n" min="10" max="50000" step="10" value="1000">
          <small>Perkiraan. Biaya sebenarnya mengikuti jumlah token yang dilaporkan model.</small>
        </form>
      </div>
      <?php endif ?>
    </div>
  </section>
  <?php endif ?>

  <?php if ($plans): ?>
  <section class="band alt" id="harga">
    <div class="wrap">
      <div class="center-head">
        <p class="eyebrow">Paket</p>
        <h2>Mulai gratis, naik paket kapan saja.</h2>
        <?php if ($yearlyDiscount > 0): ?>
        <div class="seg billing-toggle" role="group" aria-label="Periode pembayaran">
          <button type="button" class="is-active" data-period="month">Bulanan</button>
          <button type="button" data-period="year">Tahunan · hemat <?= $yearlyDiscount ?>%</button>
        </div>
        <?php endif ?>
      </div>
      <div class="plan-grid">
        <?php foreach ($plans as $p): $year = (int) round($p['price_minor'] * 12 * (100 - min(50, $yearlyDiscount)) / 100); $isFeat = $p['code'] === $featured; ?>
        <div class="plan-ring<?= $isFeat ? ' featured' : '' ?> reveal">
        <article class="plan">
          <div class="plan-top"><h3><?= esc($p['name']) ?></h3><?php if ($isFeat): ?><span class="tag">PALING POPULER</span><?php endif ?></div>
          <p class="plan-desc"><?= esc((string) ($p['description'] ?? '')) ?></p>
          <p class="price" data-month="<?= $p['price_minor'] ?>" data-year="<?= $year ?>">
            <?php if ($p['price_minor'] > 0): ?><span class="amount"><?= $fmtRp($p['price_minor']) ?></span> <small class="per">/bulan</small><?php else: ?><span class="amount">Gratis</span><?php endif ?>
          </p>
          <?php if ($p['price_minor'] > 0 && $yearlyDiscount > 0): ?><p class="price-note" data-year-note="<?= esc($fmtRp($year), 'attr') ?>" hidden></p><?php endif ?>
          <a class="btn <?= $isFeat ? 'primary' : 'line' ?> block" href="<?= $cta ?>"><?= $p['price_minor'] > 0 ? 'Pilih ' . esc($p['name']) : 'Mulai gratis' ?></a>
          <ul>
            <?php foreach ($p['features'] as $f): $t = $featureText($f); if ($t === '') { continue; } ?>
            <li><?= $icon('check') ?> <?= esc($t) ?></li>
            <?php endforeach ?>
            <?php foreach ($p['features'] as $f): if ($f['enabled'] || ! in_array($f['feature_key'], ['model_choice', 'api_access', 'conversation_share'], true)) { continue; } ?>
            <li class="off"><?= $icon('xmark') ?> <?= esc($featureLabels[$f['feature_key']] ?? $f['feature_key']) ?></li>
            <?php endforeach ?>
          </ul>
        </article>
        </div>
        <?php endforeach ?>
      </div>
      <details class="compare">
        <summary>Bandingkan semua fitur paket</summary>
        <div class="table-wrap">
          <table class="data">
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
      <div class="packs">
        <div class="packs-head">
          <h3>Paket token tambahan</h3>
          <p>Kuota bulanan habis? Beli token tambahan dari Toko. Token dipakai otomatis setelah kuota paket habis.</p>
        </div>
        <div class="pack-grid">
          <?php foreach ($packs as $pk): ?>
          <article class="pack<?= $pk['highlight'] ? ' featured' : '' ?>">
            <strong class="pack-tokens"><?= $fmtCompact($pk['tokens']) ?> <small>token</small></strong>
            <span class="pack-name"><?= esc($pk['name']) ?><?php if ($pk['highlight']): ?> <span class="tag">TERLARIS</span><?php endif ?></span>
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

  <section class="band" id="faq">
    <div class="wrap split-grid top">
      <div>
        <p class="eyebrow">FAQ</p>
        <h2>Pertanyaan umum</h2>
        <p class="sub">Belum terjawab? <?= $supportEmail !== '' ? 'Kirim email ke <a href="mailto:' . esc($supportEmail, 'attr') . '">' . esc($supportEmail) . '</a> atau buat' : 'Buat' ?> tiket dari menu Bantuan setelah masuk.</p>
      </div>
      <div class="faq">
        <details><summary>Apakah data dan file saya aman?<span class="plus" aria-hidden="true">+</span></summary><p>Lampiran disimpan di luar folder publik, diperiksa terhadap makro, path traversal, zip bomb dan JavaScript PDF. Akses dibatasi per akun dan workspace, dan semua tindakan penting tercatat di audit log.</p></details>
        <details><summary>Model AI apa yang dipakai?<span class="plus" aria-hidden="true">+</span></summary><p><?= $models ? 'Saat ini tersedia ' . esc(implode(', ', array_column($models, 'name'))) . '. ' : '' ?><?= $choicePlans ? 'Paket ' . esc(implode(', ', $choicePlans)) . ' dapat memilih model untuk setiap percakapan; paket lain memakai model otomatis.' : 'Model dipilih otomatis.' ?></p></details>
        <details><summary>File apa yang bisa dilampirkan?<span class="plus" aria-hidden="true">+</span></summary><p>PDF (termasuk hasil scan), Word, Excel, PowerPoint, dan gambar hingga 10 MB per file.</p></details>
        <details><summary>Apa yang terjadi bila kuota token habis?<span class="plus" aria-hidden="true">+</span></summary><p>Beli paket token tambahan di menu Toko (dipakai otomatis setelah kuota bulanan habis) atau tingkatkan paket. Kuota bulanan direset setiap awal bulan.</p></details>
        <?php if ($apiEnabled): ?><details><summary>Apakah API bisa dipakai dengan SDK OpenAI?<span class="plus" aria-hidden="true">+</span></summary><p>Bisa. Ganti base URL ke <code><?= esc($apiBase) ?></code> dan pakai API key dari dashboard<?= $apiPlans ? ' (paket ' . esc(implode(', ', $apiPlans)) . ')' : '' ?>.<?= $billingMode === 'credit' ? ' Pemakaian API dibayar per token dari saldo prabayar.' : '' ?></p></details><?php endif ?>
        <details><summary>Bisakah dipakai bersama tim?<span class="plus" aria-hidden="true">+</span></summary><p>Bisa. Buat workspace, undang anggota lewat email, dan atur peran owner/admin/anggota. Kuota mengikuti paket workspace.</p></details>
        <details><summary>Bagaimana cara pembayarannya?<span class="plus" aria-hidden="true">+</span></summary><p>Melalui <?= esc($payText) ?>. Paket atau token aktif setelah pembayaran dikonfirmasi, dan kwitansi PDF bisa diunduh setelah lunas.</p></details>
        <details><summary>Bisa dipasang di ponsel?<span class="plus" aria-hidden="true">+</span></summary><p>Bisa. Buka aplikasi di browser ponsel lalu pilih “Tambahkan ke layar utama” atau “Pasang aplikasi”.</p></details>
      </div>
    </div>
  </section>

  <section class="cta-wrap">
    <div class="wrap cta">
      <svg class="cta-net" viewBox="0 0 1200 300" preserveAspectRatio="none" aria-hidden="true"><g class="net-lines"><path d="M0 240 L200 180 L380 230 L560 120 L760 170 L940 60 L1200 110"/><path d="M0 60 L180 110 L400 40 L620 200 L840 140 L1040 250 L1200 200"/></g><g class="net-nodes"><circle cx="560" cy="120" r="3"/><circle cx="940" cy="60" r="3"/><circle cx="620" cy="200" r="3"/><circle cx="200" cy="180" r="3"/></g></svg>
      <div>
        <h2>Siap mempercepat pekerjaan Anda?</h2>
        <p>Buat akun dalam satu menit. Tidak perlu kartu kredit.</p>
      </div>
      <a class="btn primary lg glow" href="<?= $cta ?>"><?= $registrationOpen ? 'Daftar gratis' : 'Masuk' ?> <?= $icon('arrow-right') ?></a>
    </div>
  </section>
</main>

<footer class="footer">
  <div class="wrap footer-inner">
    <span class="brand small"><?= esc($appName) ?> <span class="ver">v<?= esc($version) ?></span></span>
    <nav aria-label="Tautan"><a href="/docs/api">Panduan API</a><a href="/syarat">Syarat</a><a href="/privasi">Privasi</a><a href="/refund">Refund</a><a href="/status" class="status-link<?= $overall ? ' is-' . esc($overall, 'attr') : '' ?>"><span class="dot"></span>Status</a><a href="/auth">Masuk</a><?php if ($registrationOpen): ?><a href="/auth/daftar">Daftar</a><?php endif ?></nav>
    <span class="copy">© <?= date('Y') ?> <?= esc($appName) ?><?php if ($supportEmail !== ''): ?> · <a href="mailto:<?= esc($supportEmail, 'attr') ?>"><?= esc($supportEmail) ?></a><?php endif ?></span>
  </div>
</footer>
<button type="button" class="to-top" id="to-top" aria-label="Kembali ke atas" hidden><?= $icon('arrow-up') ?></button>
<?php if (! empty($cookieBanner)): ?>
<div class="cookie-bar" id="cookie-bar" role="dialog" aria-label="Persetujuan cookie" hidden>
  <?= $icon('cookie-bite') ?>
  <p><?= esc($cookieText !== '' ? $cookieText : 'Kami memakai cookie yang diperlukan agar Anda tetap masuk dan aplikasi aman. Cookie opsional (mis. analitik) hanya dipakai bila Anda setuju.') ?> <a href="/privasi">Kebijakan privasi</a></p>
  <div class="cookie-actions"><button type="button" class="btn ghost sm" data-consent="necessary">Hanya yang diperlukan</button><button type="button" class="btn primary sm" data-consent="all">Terima semua</button></div>
</div>
<?php endif ?>
</body>
</html>
