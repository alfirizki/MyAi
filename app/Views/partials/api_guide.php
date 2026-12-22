<?php
/**
 * Isi halaman /docs/api: cara memakai API /v1 (kompatibel OpenAI) di editor kode, agen AI, aplikasi chat, dan SDK.
 * @var string $apiBase @var array $models @var string $model @var array $apiPlans @var bool $apiEnabled @var string $appName
 */
$b = esc($apiBase);
$m = esc($model);
$code = static function (string $lang, string $body, string $file = ''): string {
    return '<div class="g-code"><div class="g-code-head"><span>' . esc($file !== '' ? $file : $lang) . '</span>'
        . '<button type="button" class="g-copy" aria-label="Salin kode"><i class="fa-solid fa-copy" aria-hidden="true"></i> Salin</button></div>'
        . '<pre><code>' . $body . '</code></pre></div>';
};
$toc = [
    'siapkan' => 'Persiapan', 'vscode' => 'VS Code', 'opencode' => 'OpenCode', 'hermes' => 'Hermes Agent',
    'cursor' => 'Cursor', 'aider' => 'Aider', 'chat' => 'Aplikasi chat', 'sdk' => 'SDK & kode', 'masalah' => 'Mengatasi masalah',
];
?>
<p class="g-lead">API <?= esc($appName) ?> kompatibel dengan OpenAI. Artinya hampir semua editor, agen AI, dan aplikasi yang punya pilihan <b>“OpenAI Compatible”</b> atau <b>“Custom OpenAI”</b> bisa memakainya: cukup isi <b>base URL</b>, <b>API key</b>, dan <b>nama model</b>.</p>

<?php if (! $apiEnabled): ?>
<div class="g-note warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><p>Layanan API sedang dinonaktifkan oleh admin. Panduan ini tetap bisa dibaca, tetapi permintaan ke API akan ditolak sampai layanan diaktifkan.</p></div>
<?php endif ?>

<nav class="g-toc" aria-label="Isi panduan">
  <?php foreach ($toc as $id => $label): ?><a href="#<?= $id ?>"><?= esc($label) ?></a><?php endforeach ?>
</nav>

<section class="g-sec" id="siapkan">
  <h2><span class="g-no">01</span> Persiapan</h2>
  <ol class="g-steps">
    <li><b>Buat API key.</b> Masuk ke aplikasi, buka menu akun → <b>API &amp; developer</b> → <b>Buat API key</b>. Salin kuncinya (diawali <code>symdig-</code>) dan simpan; kunci hanya ditampilkan sekali.<?php if ($apiPlans): ?> Akses API tersedia di paket <b><?= esc(implode(', ', $apiPlans)) ?></b>.<?php endif ?></li>
    <li><b>Catat tiga nilai ini</b>, dipakai di semua aplikasi:</li>
  </ol>
  <dl class="g-kv">
    <div><dt>Base URL</dt><dd><code><?= $b ?></code> <button type="button" class="g-copy inline" data-copy="<?= esc($apiBase, 'attr') ?>" aria-label="Salin base URL"><i class="fa-solid fa-copy" aria-hidden="true"></i></button></dd></div>
    <div><dt>API key</dt><dd><code>symdig-…</code> dari menu API &amp; developer</dd></div>
    <div><dt>Model</dt><dd><?php if ($models): ?><?php foreach ($models as $mm): ?><code class="g-model"><?= esc($mm['name']) ?></code><?php endforeach ?><?php else: ?>lihat daftar model di dashboard<?php endif ?></dd></div>
  </dl>
  <p>Tulis nama model <b>persis</b> seperti di atas (huruf besar/kecil berpengaruh). Daftar lengkap yang boleh dipakai kunci Anda bisa dicek dengan perintah ini:</p>
  <?= $code('bash', 'curl ' . $b . '/models \\' . "\n" . '  -H "Authorization: Bearer $API_KEY"', 'Terminal') ?>
  <div class="g-note"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i><p>Jangan menaruh API key di kode yang dibagikan atau di repositori publik. Simpan di variabel lingkungan (mis. <code>MYAI_API_KEY</code>) dan cabut kunci dari menu API &amp; developer bila bocor.</p></div>
</section>

<section class="g-sec" id="vscode">
  <h2><span class="g-no">02</span> VS Code</h2>
  <p>Pilih salah satu ekstensi berikut. Semuanya gratis dan mendukung endpoint kompatibel OpenAI.</p>

  <h3>Cline, Roo Code, atau Kilo Code</h3>
  <ol class="g-steps">
    <li>Pasang ekstensinya dari Marketplace VS Code, lalu buka panelnya di sidebar.</li>
    <li>Buka <b>Settings</b> (ikon roda gigi) → <b>API Provider</b> → pilih <b>OpenAI Compatible</b>.</li>
    <li>Isi <b>Base URL</b> <code><?= $b ?></code>, <b>API Key</b> dengan kunci Anda, dan <b>Model ID</b> <code><?= $m ?></code>.</li>
    <li>Simpan, lalu coba perintah sederhana, mis. “jelaskan isi file ini”.</li>
  </ol>
  <p class="muted">Agen seperti Cline memakai <i>function calling</i> untuk membaca dan mengubah file; fitur ini didukung API kami.</p>

  <h3>Continue</h3>
  <p>Pasang ekstensi <b>Continue</b>, klik ikon roda gigi di panelnya untuk membuka <code>config.yaml</code>, lalu tambahkan model:</p>
  <?= $code('yaml', "name: " . esc($appName) . "\nversion: 1.0.0\nschema: v1\nmodels:\n  - name: " . esc($appName) . " " . $m . "\n    provider: openai\n    model: " . $m . "\n    apiBase: " . $b . "\n    apiKey: symdig-ganti-dengan-kunci-anda\n    roles:\n      - chat\n      - edit\n      - apply", '~/.continue/config.yaml') ?>
</section>

<section class="g-sec" id="opencode">
  <h2><span class="g-no">03</span> OpenCode</h2>
  <p><a href="https://opencode.ai" rel="noopener" target="_blank">OpenCode</a> adalah agen coding di terminal. Tambahkan provider kustom di file konfigurasi global atau di <code>opencode.json</code> pada folder proyek:</p>
  <?= $code('json', "{\n  \"\$schema\": \"https://opencode.ai/config.json\",\n  \"provider\": {\n    \"myai\": {\n      \"npm\": \"@ai-sdk/openai-compatible\",\n      \"name\": \"" . esc($appName) . "\",\n      \"options\": {\n        \"baseURL\": \"" . $b . "\",\n        \"apiKey\": \"{env:MYAI_API_KEY}\"\n      },\n      \"models\": {\n" . implode(",\n", array_map(static fn ($mm) => '        "' . esc($mm['name']) . '": { "name": "' . esc($mm['name']) . '" }', $models ?: [['name' => $model]])) . "\n      }\n    }\n  },\n  \"model\": \"myai/" . $m . "\"\n}", '~/.config/opencode/opencode.json') ?>
  <p>Simpan API key di variabel lingkungan, lalu jalankan OpenCode:</p>
  <?= $code('bash', "export MYAI_API_KEY=\"symdig-ganti-dengan-kunci-anda\"\nopencode", 'Terminal') ?>
  <p class="muted">Ganti model kapan saja dengan perintah <code>/models</code> di dalam OpenCode. Bila versi OpenCode Anda memakai format konfigurasi baru, ikuti bagian <i>custom provider</i> di dokumentasi OpenCode dengan nilai base URL dan model yang sama.</p>
</section>

<section class="g-sec" id="hermes">
  <h2><span class="g-no">04</span> Hermes Agent</h2>
  <p>Hermes Agent (Nous Research) mendukung endpoint kustom. Cara termudah lewat wizard:</p>
  <?= $code('bash', 'hermes model', 'Terminal') ?>
  <p>Pilih <b>Custom endpoint</b>, lalu isi URL <code><?= $b ?></code>, API key, dan nama model <code><?= $m ?></code>. Atau tulis langsung di file konfigurasi:</p>
  <?= $code('yaml', "model:\n  default: " . $m . "\n  provider: custom\n  base_url: " . $b . "\n  api_key: \${MYAI_API_KEY}", '~/.hermes/config.yaml') ?>
  <p>Simpan kuncinya di <code>~/.hermes/.env</code>:</p>
  <?= $code('bash', 'MYAI_API_KEY=symdig-ganti-dengan-kunci-anda', '~/.hermes/.env') ?>
  <p class="muted">Base URL diakhiri <code>/v1</code>, tanpa <code>/chat/completions</code>; aplikasi menambahkannya sendiri.</p>
</section>

<section class="g-sec" id="cursor">
  <h2><span class="g-no">05</span> Cursor</h2>
  <ol class="g-steps">
    <li>Buka <b>Cursor Settings</b> → <b>Models</b>.</li>
    <li>Di bagian <b>OpenAI API Key</b>, tempel API key Anda, aktifkan <b>Override OpenAI Base URL</b>, lalu isi <code><?= $b ?></code>.</li>
    <li>Klik <b>Add model</b>, tulis <code><?= $m ?></code>, dan aktifkan modelnya. Klik <b>Verify</b>.</li>
  </ol>
  <p class="muted">Cursor memanggil API dari servernya, jadi base URL harus bisa diakses publik lewat HTTPS. Beberapa fitur bawaan Cursor (mis. Tab autocomplete) tetap memakai model Cursor sendiri.</p>
</section>

<section class="g-sec" id="aider">
  <h2><span class="g-no">06</span> Aider</h2>
  <p>Aider membaca endpoint kompatibel OpenAI dari variabel lingkungan. Awali nama model dengan <code>openai/</code>:</p>
  <?= $code('bash', "export OPENAI_API_BASE=" . $b . "\nexport OPENAI_API_KEY=symdig-ganti-dengan-kunci-anda\naider --model openai/" . $m, 'Terminal') ?>
</section>

<section class="g-sec" id="chat">
  <h2><span class="g-no">07</span> Aplikasi chat &amp; LLM lainnya</h2>
  <p>Aplikasi berikut punya pilihan penyedia kustom. Polanya selalu sama: <b>tambah penyedia OpenAI / OpenAI Compatible</b> → isi base URL, API key → tambahkan nama model.</p>
  <div class="table-wrap">
    <table class="data">
      <thead><tr><th scope="col">Aplikasi</th><th scope="col">Lokasi pengaturan</th></tr></thead>
      <tbody>
        <tr><th scope="row">Open WebUI</th><td>Admin Panel → Settings → Connections → <b>OpenAI API</b> → tambah koneksi</td></tr>
        <tr><th scope="row">Chatbox</th><td>Settings → Model Provider → <b>Add Custom Provider</b> (API mode: OpenAI API Compatible)</td></tr>
        <tr><th scope="row">Cherry Studio</th><td>Settings → Model Provider → <b>Add</b> → tipe OpenAI</td></tr>
        <tr><th scope="row">LobeChat / LibreChat</th><td>Pengaturan penyedia OpenAI → isi <b>API Proxy / Base URL</b> dan model kustom</td></tr>
        <tr><th scope="row">n8n, Make, Flowise</th><td>Kredensial <b>OpenAI</b> → ubah <b>Base URL</b>, lalu tulis nama model secara manual</td></tr>
        <tr><th scope="row">JetBrains, Zed, dan editor lain</th><td>Cari pilihan <b>OpenAI-compatible</b> / <b>Custom provider</b> di pengaturan AI-nya</td></tr>
      </tbody>
    </table>
  </div>
  <p class="muted">Bila aplikasi meminta URL lengkap endpoint chat, gunakan <code><?= $b ?>/chat/completions</code>.</p>
</section>

<section class="g-sec" id="sdk">
  <h2><span class="g-no">08</span> SDK &amp; kode</h2>
  <p>Pakai SDK resmi OpenAI, cukup ganti base URL.</p>
  <h3>Python</h3>
  <?= $code('python', "# pip install openai\nimport os\nfrom openai import OpenAI\n\nclient = OpenAI(base_url=\"" . $b . "\", api_key=os.environ[\"MYAI_API_KEY\"])\nres = client.chat.completions.create(\n    model=\"" . $m . "\",\n    messages=[{\"role\": \"user\", \"content\": \"Halo!\"}],\n)\nprint(res.choices[0].message.content)", 'main.py') ?>
  <h3>JavaScript / Node.js</h3>
  <?= $code('javascript', "// npm install openai\nimport OpenAI from \"openai\";\n\nconst client = new OpenAI({ baseURL: \"" . $b . "\", apiKey: process.env.MYAI_API_KEY });\nconst stream = await client.chat.completions.create({\n  model: \"" . $m . "\",\n  stream: true,\n  messages: [{ role: \"user\", content: \"Halo!\" }],\n});\nfor await (const chunk of stream) process.stdout.write(chunk.choices[0]?.delta?.content ?? \"\");", 'index.mjs') ?>
  <h3>Responses API</h3>
  <p>Alat yang memakai format OpenAI terbaru (mis. Codex CLI dan Agents SDK) dapat langsung memakai <code>/v1/responses</code>. Kirim riwayat lengkap di <code>input</code>; <code>previous_response_id</code> tidak didukung karena percakapan tidak disimpan di server.</p>
  <?= $code('python', "res = client.responses.create(\n    model=\"" . $m . "\",\n    instructions=\"Jawab singkat dalam bahasa Indonesia.\",\n    input=\"Apa itu API?\",\n)\nprint(res.output_text)", 'responses.py') ?>
  <p>Endpoint yang tersedia: <code>GET /v1/models</code>, <code>POST /v1/chat/completions</code> (streaming, <i>function calling</i>, input gambar untuk model vision), <code>POST /v1/responses</code> (teks, gambar, <i>function tools</i>, streaming), <code>POST /v1/completions</code> (format lama, untuk plugin editor tertentu), <code>POST /v1/embeddings</code>, dan <code>POST /v1/images/generations</code>.</p>
  <p>Setiap request tercatat di menu <b>API &amp; developer → Riwayat permintaan</b> beserta model, token, biaya, durasi, dan pesan galat. Kode referensinya sama dengan header <code>X-Request-ID</code>.</p>
</section>

<section class="g-sec" id="masalah">
  <h2><span class="g-no">09</span> Mengatasi masalah</h2>
  <div class="table-wrap">
    <table class="data">
      <thead><tr><th scope="col">Pesan / kode</th><th scope="col">Penyebab &amp; solusi</th></tr></thead>
      <tbody>
        <tr><th scope="row"><code>401</code></th><td>API key tidak dikirim, salah, dicabut, atau kedaluwarsa. Pastikan header <code>Authorization: Bearer symdig-…</code> terkirim, atau buat kunci baru di menu API &amp; developer.</td></tr>
        <tr><th scope="row"><code>403</code></th><td>Paket workspace tidak mencakup akses API atau fitur itu<?= $apiPlans ? ' (akses API ada di paket ' . esc(implode(', ', $apiPlans)) . ')' : '' ?>, atau kunci dibatasi ke model tertentu.</td></tr>
                <tr><th scope="row"><code>404</code> model_not_found</th><td>Nama model salah ketik atau tidak diizinkan untuk kunci ini. Cek dengan <code>GET /v1/models</code> dan salin persis.</td></tr>
        <tr><th scope="row"><code>502</code></th><td>Model sedang tidak tersedia di sisi penyedia. Coba lagi beberapa saat atau pilih model lain.</td></tr>
        <tr><th scope="row"><code>429</code></th><td>Batas tercapai: terlalu banyak permintaan per menit atau paralel (tunggu sebentar), batas token kunci habis, atau saldo/kuota token akun habis (isi saldo atau beli paket token di Toko). Baca pesan errornya untuk tahu yang mana.</td></tr>
        <tr><th scope="row">Tidak bisa terhubung</th><td>Pastikan base URL diakhiri <code>/v1</code>, memakai <code>https://</code>, dan tanpa garis miring di akhir.</td></tr>
      </tbody>
    </table>
  </div>
  <p>Kondisi layanan terkini ada di halaman <a href="/status">Status</a>. Masih bermasalah? Buat tiket dari menu Bantuan setelah masuk.</p>
</section>
