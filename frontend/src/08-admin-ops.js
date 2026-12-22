/* ---------------------------------------------------------------- admin: pengaturan sistem, skill, operasi produksi */

/** Hasil verifikasi/self-test sebagai daftar cek. */
function checkList(checks) {
  const tone = (st) => (st === 'pass' || st === 'ok' ? 'ok' : st === 'warn' ? 'warn' : st === 'skip' ? 'skip' : 'fail');
  const ic = { ok: 'circle-check', warn: 'triangle-exclamation', skip: 'circle-minus', fail: 'circle-xmark' };
  return h('div', { class: 'check-list' }, (checks || []).map((c) => h('div', { class: 'check-row ' + tone(c.status) },
    icon(ic[tone(c.status)]),
    h('div', null, h('strong', { text: c.label }), h('small', { text: (c.note || '') + (c.ms ? ' · ' + c.ms + ' ms' : '') })))));
}

/* ---------- pengaturan sistem */
const RESEARCH_LABELS = {
  none: 'Nonaktif', searxng: 'SearXNG (Google + Bing + DuckDuckGo, gratis)', wikipedia: 'Wikipedia (gratis, tanpa API key)',
  serper: 'Google — Serper.dev', serpapi_google: 'Google — SerpApi', serpapi_bing: 'Bing — SerpApi', tavily: 'Tavily', brave: 'Brave Search',
};
async function adminSystem(ctx) {
  const data = await api('admin_settings');
  const byKey = new Map(data.settings.map((s) => [s.key, s]));
  const controls = new Map();
  const clears = new Set();

  function control(key, opts = {}) {
    const s = byKey.get(key);
    if (!s) return null;
    let node;
    let get;
    if (s.type === 'bool') {
      node = switchEl(Boolean(s.value), null, s.label);
      get = () => node.input.checked;
    } else if (s.type === 'select') {
      const labels = opts.labels || {};
      node = selectEl((s.options || []).map((o) => [o, labels[o] || o || '(tanpa)']), s.value);
      get = () => node.value;
    } else if (s.type === 'textarea') {
      node = h('textarea', { class: 'settings-textarea', rows: opts.rows || 3, placeholder: opts.placeholder || '', spellcheck: 'false' });
      node.value = s.value ?? '';
      get = () => node.value.trim();
    } else if (s.type === 'secret') {
      const inp = passwordInput({ autocomplete: 'new-password', placeholder: s.has_value ? '•••••••• (tersimpan — kosongkan bila tidak diubah)' : 'Belum diisi' });
      const clear = s.has_value ? btn('Hapus', { class: 'sm ghost', icon: 'trash', onClick: () => { clears.add(key); clear.disabled = true; inp.input.placeholder = 'Akan dihapus saat disimpan'; } }) : null;
      node = h('div', { class: 'copy-field' }, inp, clear);
      get = () => inp.input.value;
    } else {
      node = input(s.type === 'int' ? 'number' : (/email/.test(key) ? 'email' : 'text'), { value: s.value ?? '', placeholder: opts.placeholder || '' });
      get = () => (s.type === 'int' ? Number(node.value || 0) : node.value.trim());
    }
    controls.set(key, { get, initial: s.type === 'secret' ? '' : s.value, type: s.type, node });
    if (s.type === 'bool') return h('div', { class: 'field' + (opts.span ? ' span-2' : '') }, node, opts.hint ? h('small', { text: opts.hint }) : null);
    const wrapped = field(s.label, node, opts.hint);
    if (opts.span) wrapped.classList.add('span-2');
    return wrapped;
  }

  function section(title, desc, keys, extra) {
    const save = btn('Simpan', { icon: 'floppy-disk', class: 'primary', onClick: () => saveKeys(keys.map((k) => (Array.isArray(k) ? k[0] : k))) });
    return card(title, desc, h('div', { class: 'stack' },
      h('div', { class: 'settings-grid' }, keys.map((k) => (Array.isArray(k) ? control(k[0], k[1]) : control(k)))),
      extra || null,
      h('div', { class: 'form-actions' }, save, ...(extra?.actions || []))));
  }

  async function saveKeys(keys) {
    const values = {};
    const clear = [];
    for (const key of keys) {
      const c = controls.get(key);
      if (!c) continue;
      const value = c.get();
      if (c.type === 'secret') { if (value) values[key] = value; if (clears.has(key)) clear.push(key); continue; }
      if (String(value) !== String(c.initial ?? '')) values[key] = value;
    }
    if (!Object.keys(values).length && !clear.length) { toast('Tidak ada perubahan.', 'info'); return; }
    await api('admin_settings_save', { values, clear });
    toast('Pengaturan disimpan.', 'success');
    if ('app.name' in values) {
      const ses = await api('session');
      state.app = ses.app || state.app;
      if (ses.csrf) state.csrf = ses.csrf;
      adminUI = null;
      return renderRoute();
    }
    state.mail = null;
    ctx.reload();
  }

  const mail = data.mail || {};
  const testTo = input('email', { placeholder: state.user.email });
  const testMail = btn('Kirim email uji', { icon: 'paper-plane', onClick: async () => {
    const result = await api('admin_test_email', { to: testTo.value.trim() });
    toast(result.message, 'success');
  } });
  const mailExtra = h('div', { class: 'stack' },
    mail.status === 'configured' ? callout('success', 'circle-check', 'SMTP aktif', 'Sumber konfigurasi: ' + (mail.source === 'settings' ? 'pengaturan ini' : '.env')) : callout('warning', 'envelope', 'SMTP belum dikonfigurasi', 'Verifikasi email, reset kata sandi, undangan, dan alert email belum terkirim.'),
    h('div', { class: 'copy-field' }, testTo, testMail));

  // Unggah gambar QR DANA → baca isinya di server → isi kolom QRIS statis.
  const qrisFile = input('file', { accept: 'image/png,image/jpeg,image/webp', hidden: true, 'aria-label': 'Gambar QRIS' });
  const qrisInfo = h('div');
  const qrisBtn = btn('Unggah gambar QRIS DANA', { icon: 'qrcode', onClick: () => qrisFile.click() });
  qrisFile.addEventListener('change', () => runBusy(qrisBtn, async () => {
    const file = qrisFile.files?.[0];
    qrisFile.value = '';
    if (!file) return;
    const result = await uploadForm('admin_qris_decode', {}, 'image', file);
    const c = controls.get('billing.qris_payload');
    if (c) c.node.value = result.payload;
    qrisInfo.replaceChildren(callout('success', 'circle-check', 'QRIS terbaca: ' + (result.merchant || 'merchant'), (result.city ? result.city + ' · ' : '') + 'Klik Simpan untuk memakai QRIS ini. Nominal akan diisi otomatis per invoice.'));
  }));
  const current = byKey.get('billing.qris_payload')?.value;
  const manualExtra = h('div', { class: 'stack' },
    callout('info', 'circle-info', 'Cara kerja', 'Pelanggan memilih paket → mendapat invoice dengan QRIS ber-nominal (dibuat dari QRIS statis DANA Anda) dan/atau rekening bank → mengunggah bukti → Anda verifikasi di Dashboard → Pembayaran. Di aplikasi DANA: Profil → DANA Bisnis / QRIS Saya → simpan gambar QR.'),
    h('div', { class: 'row wrap' }, qrisFile, qrisBtn, current ? badge('QRIS tersimpan', 'success') : badge('QRIS belum diisi', '')),
    qrisInfo);

  // QRIS otomatis DANA: URL notifikasi, buat kunci RSA, uji koneksi.
  const danaNotify = data.notify_url_dana;
  const danaOut = h('div', { class: 'stack' });
  const showPublic = (pem) => danaOut.replaceChildren(callout('success', 'key', 'Kunci publik merchant', 'Unggah kunci ini di dashboard DANA (Developer → Merchant Public Key), lalu klik Simpan bila ada perubahan lain.'),
    h('pre', { class: 'mono key-pem', text: pem }), btn('Salin kunci publik', { icon: 'copy', class: 'sm', onClick: () => copyText(pem, 'Kunci publik disalin.') }));
  const keygenBtn = btn('Buat pasangan kunci', { icon: 'key', onClick: async () => {
    const has = byKey.get('billing.dana_private_key')?.has_value;
    if (has && !(await confirmDialog({ title: 'Ganti kunci DANA?', text: 'Kunci lama tidak berlaku lagi. Anda harus mengunggah kunci publik baru ke dashboard DANA sebelum QRIS bisa dibuat lagi.', confirmLabel: 'Buat kunci baru', danger: true }))) return;
    const r = await api('admin_dana_keygen', { replace: has ? 1 : 0 });
    const c = controls.get('billing.dana_merchant_public_key');
    if (c) c.node.value = r.public_key;
    const priv = byKey.get('billing.dana_private_key');
    if (priv) priv.has_value = true;
    showPublic(r.public_key);
    toast('Kunci DANA dibuat. Kunci privat tersimpan terenkripsi.', 'success');
  } });
  const danaTestBtn = btn('Uji koneksi DANA', { icon: 'plug', onClick: async () => {
    danaOut.replaceChildren(h('small', { class: 'muted', text: 'Menghubungi DANA…' }));
    try {
      const r = await api('admin_dana_test');
      danaOut.replaceChildren(callout(r.ok ? 'success' : 'danger', r.ok ? 'circle-check' : 'circle-xmark',
        (r.ok ? 'Terhubung ke DANA ' : 'DANA menolak permintaan ') + '(' + r.env + ', ' + r.ms + ' ms)',
        r.ok ? 'Tanda tangan, Client ID, dan Merchant ID diterima. QRIS otomatis siap dipakai.' : (r.message || 'Tanpa pesan') + ' — kode ' + r.code + '. Periksa Client ID, Merchant ID, dan kunci publik yang diunggah ke DANA.'));
    } catch (error) {
      danaOut.replaceChildren(callout('danger', 'circle-xmark', 'Uji gagal', error.message));
    }
  } });
  const danaPub = byKey.get('billing.dana_merchant_public_key')?.value;
  const danaExtra = h('div', { class: 'stack' },
    callout('info', 'circle-info', 'Cara kerja', 'Setiap invoice mendapat QRIS dinamis dari API DANA dengan nominal pas. Pelanggan membayar dari aplikasi apa saja yang mendukung QRIS, DANA mengirim notifikasi, dan invoice langsung lunas — tanpa unggah bukti. Transfer bank (mis. BCA) tetap memakai bukti bayar. Panduan lengkap: docs/DANA.md.'),
    h('small', { class: 'muted', text: 'URL notifikasi (Finish Notify) — isi di dashboard DANA:' }),
    h('div', { class: 'copy-field' }, h('code', { text: danaNotify }), btn('Salin', { icon: 'copy', class: 'sm', onClick: () => copyText(danaNotify, 'URL notifikasi disalin.') })),
    h('div', { class: 'row wrap' }, keygenBtn, danaTestBtn, danaPub ? btn('Lihat kunci publik', { icon: 'eye', class: 'ghost', onClick: () => showPublic(danaPub) }) : null),
    danaOut);

  const modOut = h('div');
  const moderationExtra = h('div', { class: 'stack' }, modOut);
  moderationExtra.actions = [btn('Lihat permintaan yang ditolak', { icon: 'shield-halved', onClick: async () => {
    const { events } = await api('admin_moderation_events');
    modOut.replaceChildren(events.length ? table([
      { label: 'Waktu', render: (r) => h('small', { text: fmtDate(r.created_at) }) },
      { label: 'Pengguna', render: (r) => h('small', { text: r.email || '—' }) },
      { label: 'Sumber', render: (r) => badge(r.source === 'api' ? 'API' : 'Chat', '', true) },
      { label: 'Kategori', render: (r) => h('small', { text: r.category }) },
      { label: 'Cuplikan', render: (r) => h('small', { class: 'muted', text: r.excerpt || '' }) },
    ], events) : h('p', { class: 'muted', text: 'Belum ada permintaan yang ditolak.' }));
  } })];

  const googleUri = data.google_redirect_uri;
  const googleExtra = h('div', { class: 'stack' },
    callout('info', 'circle-info', 'Cara mengaktifkan', 'Google Cloud Console → APIs & Services → Credentials → Create credentials → OAuth client ID (Web application). Tambahkan Authorized redirect URI di bawah, lalu salin Client ID & Secret ke sini. Isi juga OAuth consent screen (nama aplikasi, email dukungan, domain).'),
    h('div', { class: 'copy-field' }, h('code', { text: googleUri }), btn('Salin', { icon: 'copy', class: 'sm', onClick: () => copyText(googleUri, 'Redirect URI disalin.') })),
    h('small', { class: 'muted', text: 'Akun dengan email yang sama otomatis ditautkan (email Google sudah terverifikasi). Pengguna dengan 2FA tetap diminta kode Authenticator.' }));

  const notifyUrl = data.notify_url_midtrans;
  const midtransExtra = h('div', { class: 'stack' },
    callout('info', 'circle-info', 'URL notifikasi Midtrans', 'Isi di Dashboard Midtrans → Settings → Configuration → Payment Notification URL.'),
    h('div', { class: 'copy-field' }, h('code', { text: notifyUrl }), btn('Salin', { icon: 'copy', class: 'sm', onClick: () => copyText(notifyUrl, 'URL disalin.') })));

  const alertBtn = btn('Kirim alert uji', { icon: 'bell', onClick: async () => {
    const result = await api('admin_alert_test');
    toast(result.sent ? 'Alert terkirim via ' + result.channels.join(', ') + '.' : 'Alert tidak terkirim: ' + result.reason, result.sent ? 'success' : 'warning');
  } });
  const alertExtra = h('div', { class: 'stack' }, callout('info', 'bell', 'Alert otomatis', 'Cron "php spark chatai:alert" tiap 5 menit mengirim alert saat health menurun, error rate ≥ 5%, provider gagal, atau uji restore > 35 hari.'));
  alertExtra.actions = [alertBtn];

  const ip = data.ip_info || {};
  const hosts = data.hosts || {};
  const netExtra = h('div', { class: 'stack' }, ipDiagnosis(ip, { reload: ctx.reload, settings: { get: (k) => byKey.get(k)?.value } }),
    callout('info', 'globe', 'Domain', 'Utama: ' + (hosts.base || '—') + ' · Tambahan: ' + ((hosts.extra || []).join(', ') || 'belum ada') + '. Tambah domain lewat .env: app.extraHostnames = \'ai.domainlain.com\' lalu daftarkan juga redirect URI Google untuk domain itu.'));

  const remoteOut = h('div');
  const remoteTest = btn('Uji salinan backup', { icon: 'cloud-arrow-up', onClick: async () => {
    const r = await api('admin_backup_remote_test');
    remoteOut.replaceChildren(callout(r.ok ? 'success' : 'danger', r.ok ? 'circle-check' : 'circle-xmark', r.ok ? 'Berhasil' : 'Gagal', r.detail));
  } });
  const remoteExtra = h('div', { class: 'stack' }, callout('info', 'cloud', 'Kapan disalin', 'Setiap backup dari cron "php spark chatai:backup" atau tombol Buat backup langsung disalin. Telegram memakai bot & chat ID di bagian Alert (maks. 49 MB). Untuk R2/S3, buat bucket privat dan kunci yang hanya boleh menulis ke bucket itu.'), remoteOut);
  remoteExtra.actions = [remoteTest];

  const testProvider = selectEl(Object.entries(RESEARCH_LABELS).filter(([k]) => k !== 'none'), byKey.get('research.provider')?.value !== 'none' ? byKey.get('research.provider')?.value : 'wikipedia');
  const testQuery = input('text', { value: 'berita teknologi terbaru', 'aria-label': 'Kata kunci uji' });
  const testOut = h('div', { class: 'stack' });
  const testBtn = btn('Uji pencarian', { icon: 'magnifying-glass', onClick: async () => {
    testOut.replaceChildren(h('small', { class: 'muted', text: 'Mencari…' }));
    try {
      const r = await api('admin_research_test', { provider: testProvider.value, query: testQuery.value });
      testOut.replaceChildren(
        callout(r.count ? 'success' : 'warning', r.count ? 'circle-check' : 'triangle-exclamation', r.label + ': ' + r.count + ' hasil · ' + r.ms + ' ms', r.count ? 'Mesin pencari berfungsi. Simpan pengaturan bila belum.' : 'Tidak ada hasil untuk kata kunci ini.'),
        h('ol', { class: 'research-results' }, r.sources.map((src) => h('li', null,
          h('a', { href: src.url, target: '_blank', rel: 'noopener noreferrer', text: src.title }),
          h('small', { class: 'muted', text: src.snippet || src.url })))));
    } catch (error) {
      testOut.replaceChildren(callout('danger', 'circle-xmark', 'Uji gagal', error.message));
    }
  } });
  const researchExtra = h('div', { class: 'stack' },
    callout('info', 'circle-info', 'Pilihan mesin pencari',
      'Gratis tanpa API key: SearXNG self-host (mengambil hasil Google, Bing, DuckDuckGo) dan Wikipedia. Hasil Google: Serper.dev atau SerpApi. Hasil Bing: SerpApi. API resmi Bing sudah ditutup Microsoft dan Google Custom Search tidak menerima pengguna baru, jadi keduanya tidak tersedia langsung. Simpan dulu, lalu uji di bawah.'),
    h('div', { class: 'row wrap research-test' }, testProvider, testQuery, testBtn),
    testOut);

  const metricsExtra = h('div', { class: 'stack' }, callout('info', 'chart-line', 'Endpoint Prometheus', 'GET ' + location.origin + '/metrics dengan header "Authorization: Bearer <token>". Kosong = endpoint nonaktif (404).'));

  return [
    section('Aplikasi', 'Nama aplikasi tampil di judul halaman, landing page, menu, email, PWA, dokumen, dan kwitansi. Versi terpasang: ' + (appVersion() || '—') + '.', [
      ['app.name', { placeholder: 'Chat AI', hint: 'Maks. 40 karakter. Kosongkan untuk memakai nama bawaan.' }],
      ['app.tagline', { span: true, placeholder: 'Asisten AI untuk dokumen, riset, kode & gambar', hint: 'Judul besar dan deskripsi landing page (maks. 160 karakter).' }],
      ['app.registration_open', { hint: 'Nonaktifkan untuk layanan undangan saja; pengguna lama tetap bisa masuk.' }], 'app.support_email']),
    section('Login Google', 'Tombol "Masuk dengan Google" tampil di halaman masuk & daftar setelah Client ID dan Secret diisi.', [['auth.google_client_id', { span: true, placeholder: '1234567890-abc.apps.googleusercontent.com' }], ['auth.google_client_secret', { span: true }]], googleExtra),
    section('Email (SMTP)', 'Menimpa konfigurasi .env bila diisi. Password disimpan terenkripsi.', ['mail.host', 'mail.port', ['mail.crypto', { labels: { tls: 'STARTTLS (587)', ssl: 'SSL/TLS (465)', '': 'Tanpa enkripsi' } }], 'mail.user', 'mail.pass', 'mail.from_email', 'mail.from_name'], mailExtra),
    section('QRIS otomatis (API DANA)', 'Pembayaran QRIS terverifikasi otomatis lewat DANA Payment Gateway. Butuh akun DANA Bisnis yang sudah terdaftar sebagai merchant API. Metode pembayaran harus "Manual".', [
      'billing.dana_enabled', ['billing.dana_env', { labels: { sandbox: 'Sandbox (uji coba)', production: 'Produksi' } }],
      'billing.dana_merchant_id', 'billing.dana_client_id', 'billing.dana_store_id', ['billing.dana_mcc', { hint: 'Diberikan DANA saat onboarding.' }],
      ['billing.dana_qr_minutes', { hint: '5–1440 menit. QR kedaluwarsa dibuat ulang otomatis.' }],
      ['billing.dana_private_key', { span: true, hint: 'Klik "Buat pasangan kunci" atau tempel kunci privat PEM milik Anda.' }],
      ['billing.dana_merchant_public_key', { span: true, rows: 3, hint: 'Pasangan dari kunci privat; unggah ke dashboard DANA.' }],
      ['billing.dana_public_key', { span: true, rows: 3, placeholder: '-----BEGIN PUBLIC KEY-----', hint: 'Salin dari dashboard DANA. Wajib untuk menerima notifikasi pembayaran.' }]], danaExtra),
    section('Pembayaran', 'QRIS statis dan transfer bank (mis. BCA) dengan verifikasi bukti bayar oleh admin.', [
      ['billing.gateway', { labels: { manual: 'Manual — QRIS & transfer bank', midtrans: 'Midtrans (otomatis)', none: 'Nonaktif' } }], 'billing.yearly_discount_pct',
      ['billing.qris_payload', { span: true, rows: 3, placeholder: '000201010211…6304XXXX' }],
      ['billing.bank_accounts', { span: true, rows: 3, placeholder: 'BCA | 1234567890 | PT Nama Usaha', hint: 'Transfer manual ke BCA: satu baris "BCA | nomor rekening | atas nama". Bisa tambah bank lain di baris berikutnya.' }],
      'billing.unique_code', 'billing.payment_hours',
      ['billing.manual_instructions', { span: true, rows: 2, placeholder: 'mis. Verifikasi pukul 08.00–21.00 WIB.' }]], manualExtra),
    section('Kwitansi & pengingat', 'Kwitansi PDF bisa diunduh pelanggan untuk setiap invoice lunas. Pengingat dikirim lewat email (SMTP) oleh cron harian chatai:retention.', [
      ['billing.business_name', { placeholder: 'PT Nama Usaha', hint: 'Kosong = nama aplikasi.' }], ['billing.reminder_days', { hint: '1–14 hari.' }],
      ['billing.business_address', { span: true, rows: 2, placeholder: 'Jl. Contoh No. 1, Jakarta · 0812-xxxx · halo@contoh.id' }],
      ['billing.reminders', { span: true, hint: 'Paket langganan & token Toko akan berakhir, paket masuk masa tenggang/berakhir, dan kuota token bulanan 90%.' }]]),
    section('Midtrans (opsional)', 'Checkout otomatis via Midtrans Snap — dipakai bila metode pembayaran = Midtrans.', ['billing.midtrans_production', 'billing.midtrans_server_key', 'billing.midtrans_client_key'], midtransExtra),
    section('Jaringan, IP & domain', 'Menentukan IP asli pengunjung untuk batas percobaan login, rate limit, IP per API key, dan audit log. Di belakang Cloudflare Tunnel atau Nginx, IP asli dibaca dari header proxy; header hanya dipercaya dari jaringan lokal, rentang IP Cloudflare, atau daftar di bawah.', [
      ['security.proxy_mode', { labels: { auto: 'Otomatis (Cloudflare lalu X-Forwarded-For)', cloudflare: 'Cloudflare saja (CF-Connecting-IP)', forwarded: 'Proxy biasa (X-Forwarded-For)', none: 'Tanpa proxy (server langsung terbuka)' }, hint: 'Pilih "Tanpa proxy" bila server diakses langsung tanpa Cloudflare/Nginx di depannya.' }],
      ['security.trusted_proxies', { rows: 2, placeholder: 'mis. 203.0.113.10 atau 10.8.0.0/16', hint: 'Jaringan lokal & rentang Cloudflare sudah otomatis tepercaya.' }]], netExtra),
    section('Keamanan: anti-robot', 'Formulir daftar, masuk, dan lupa kata sandi selalu memakai honeypot dan menolak email sekali pakai. Tambahkan Cloudflare Turnstile (gratis) untuk perlindungan lebih kuat: dash.cloudflare.com → Turnstile → Add widget (domain situs Anda), lalu salin Site key & Secret key.', [
      ['security.turnstile_site_key', { span: true, placeholder: '0x4AAAAAAA…' }], ['security.turnstile_secret', { span: true }],
      ['security.blocked_email_domains', { span: true, rows: 2, placeholder: 'contoh-spam.com, domain-lain.net', hint: 'Pisahkan dengan koma atau baris baru.' }]]),
    section('Moderasi konten', 'Pesan chat dan permintaan API diperiksa sebelum dikirim ke model. Daftar bawaan selalu menolak konten seksual anak; tambahkan kata/frasa lain di bawah. Permintaan yang ditolak dicatat.', [
      'moderation.enabled', 'moderation.provider_check',
      ['moderation.blocklist', { span: true, rows: 3, placeholder: 'satu kata/frasa per baris', hint: 'Dicocokkan sebagai kata utuh, tidak peka huruf besar/kecil.' }],
      ['moderation.model', { hint: 'Contoh OpenAI: omni-moderation-latest (gratis). Provider harus punya endpoint /moderations.' }], ['moderation.provider_id', { hint: '0 = provider model utama.' }]], moderationExtra),
    section('Audit konten', 'Untuk menelusuri dugaan penyalahgunaan (mis. kejahatan siber) di Dashboard → Audit konten. Prompt yang cocok dengan kata kunci hanya ditandai, tidak diblokir. Pastikan Kebijakan Privasi menyebutkan pemantauan ini.', [
      ['audit.keywords', { span: true, rows: 4, placeholder: 'kosongkan untuk memakai daftar bawaan (ransomware, phishing, carding, keylogger, bypass otp, …)', hint: 'Satu kata/frasa per baris, dicocokkan sebagai kata utuh. Bila diisi, daftar bawaan tidak dipakai.' }],
      ['audit.archive_days', { hint: 'Percakapan yang dihapus atau diedit pengguna disalin ke arsip audit selama jumlah hari ini.' }], ['audit.flag_days', { hint: 'Penanda berstatus Ditinjau/Diabaikan dihapus setelah ini; yang Terbuka/Eskalasi disimpan.' }],
      'audit.flag_alert', ['api.store_prompts', { hint: 'Disimpan selama masa simpan riwayat API.' }]]),
    section('Referral / afiliasi', 'Pengguna mendapat tautan ?ref=KODE (menu akun → Ajak teman). Komisi diberikan saat pembayaran teman yang diajak lunas, dan ditarik kembali bila invoice itu direfund.', [
      'referral.enabled', ['referral.reward_type', { labels: { credit: 'Saldo API (persen dari pembayaran)', tokens: 'Token bonus (jumlah tetap, 90 hari)' } }],
      'referral.percent', ['referral.max_reward', { hint: '0 = tanpa batas.' }], 'referral.tokens', 'referral.first_only']),
    section('Pajak (PPN) & faktur', 'Bila aktif, kwitansi menjadi Faktur/Kwitansi berisi DPP dan PPN. Harga dianggap sudah termasuk PPN, jadi nominal yang dibayar tidak berubah. Pelanggan mengisi nama/NPWP/alamat di halaman Workspace.', [
      'billing.tax_enabled', 'billing.tax_rate', ['billing.seller_npwp', { placeholder: '15 atau 16 digit', hint: 'Tampil di kepala faktur. Faktur Pajak resmi (e-Faktur/Coretax) tetap dibuat di sistem DJP.' }]]),
    section('Privasi & fitur AI', 'Banner persetujuan cookie tampil sekali di landing page dan aplikasi; pilihan pengunjung disimpan di perangkatnya. Aplikasi hanya memakai cookie sesi & keamanan (wajib); cookie lain (mis. analitik) hanya boleh dimuat setelah pengunjung menyetujui.', [
      'privacy.cookie_banner', ['privacy.cookie_text', { span: true, placeholder: 'Kosong = teks bawaan' }],
      ['ai.memory_enabled', { hint: 'Pengguna dapat mengisi instruksi khusus dan memori di Akun → Personalisasi AI.' }], ['ai.voice_enabled', { hint: 'Memakai fitur suara bawaan browser; audio tidak dikirim ke server aplikasi.' }],
      ['api.low_balance_rp', { hint: 'Ambang peristiwa webhook credit.low (maks. sekali per 24 jam per workspace).' }]]),
    section('Halaman legal', 'Tampil di /syarat, /privasi, dan /refund, ditautkan dari landing page dan formulir daftar. Kosongkan untuk memakai teks bawaan. Format: ## Judul, - daftar, **tebal**, [teks](/tautan). Placeholder: {app}, {usaha}, {email}, {alamat}, {situs}.', [
      ['legal.terms', { span: true, rows: 6, placeholder: 'Kosong = teks bawaan (lihat /syarat)' }],
      ['legal.privacy', { span: true, rows: 6, placeholder: 'Kosong = teks bawaan (lihat /privasi)' }],
      ['legal.refund', { span: true, rows: 6, placeholder: 'Kosong = teks bawaan (lihat /refund)' }]],
      h('div', { class: 'row wrap' }, ...[['syarat', 'Syarat'], ['privasi', 'Privasi'], ['refund', 'Refund']].map(([slug, label]) => h('a', { class: 'btn sm ghost', href: '/' + slug, target: '_blank', rel: 'noopener' }, icon('arrow-up-right-from-square'), ' Lihat ' + label)))),
    section('Status layanan', 'Halaman publik /status menampilkan kondisi layanan. Kondisi komponen dihitung otomatis; pengumuman di bawah tampil selama status tidak "Normal".', [
      ['status.level', { labels: { none: 'Normal (otomatis)', minor: 'Gangguan sebagian', major: 'Gangguan besar', maintenance: 'Pemeliharaan' } }],
      ['status.notice', { span: true, rows: 3, placeholder: 'mis. Pemeliharaan server 23.00–23.30 WIB; chat mungkin lambat.' }]],
      h('div', { class: 'row wrap' }, h('a', { class: 'btn sm ghost', href: '/status', target: '_blank', rel: 'noopener' }, icon('arrow-up-right-from-square'), ' Lihat halaman status'))),
    section('Riset web', 'Mesin pencari untuk skill Riset (sumber terkini dengan sitasi). Bila mesin utama gagal atau tidak memberi hasil, mesin cadangan dipakai otomatis.', [
      ['research.provider', { labels: RESEARCH_LABELS }], ['research.fallback', { labels: RESEARCH_LABELS, hint: 'Saran: Wikipedia (gratis, tanpa API key) sebagai cadangan.' }],
      ['research.url', { placeholder: 'https://search.contoh.id', hint: 'Instance SearXNG milik sendiri dengan format JSON aktif.' }],
      ['research.searxng_engines', { placeholder: 'google,bing,duckduckgo', hint: 'Engine yang dipakai SearXNG untuk setiap pencarian.' }],
      ['research.searxng_auth', { hint: 'Isi bila SearXNG dilindungi Basic Auth di Nginx/Caddy (lihat docs/SEARXNG.md). Kosongkan bila tidak.' }],
      ['research.key_serper', { hint: 'serper.dev → API key. Kuota gratis saat daftar.' }], ['research.key_serpapi', { hint: 'serpapi.com → API key. Satu kunci untuk Google & Bing; paket gratis bulanan.' }],
      ['research.key', { hint: 'app.tavily.com → API key. Kredit gratis bulanan.' }], ['research.key_brave', { hint: 'api-dashboard.search.brave.com' }],
      ['research.country', { placeholder: 'id', hint: 'Kode negara 2 huruf untuk hasil lokal (id = Indonesia).' }], 'research.max_results'], researchExtra),
    section('Pembuatan gambar', 'Dipakai skill Gambar (endpoint /images/generations, OpenAI-compatible).', [['image.model', { span: true, placeholder: 'gpt-image-1' }], ['image.provider_id', { hint: 'ID provider dari halaman Provider; 0 = provider model utama.' }], 'image.size']),
    section('Layanan API', 'Endpoint OpenAI-compatible ' + location.origin + '/v1 untuk pelanggan. Akses per workspace diatur lewat fitur paket "Akses API".', [
      'api.enabled', ['api.billing_mode', { labels: { quota: 'Kuota paket (token termasuk langganan)', credit: 'Bayar per token (saldo prabayar)' }, hint: 'Bayar per token: atur harga tiap model di halaman Model, pelanggan top up saldo lewat QRIS/transfer.' }],
      ['api.rpm', { hint: 'Pengguna dapat menurunkan per kunci, tidak menaikkan.' }], 'api.concurrency', 'api.max_keys',
      ['billing.markup_percent', { hint: 'Harga jual = modal × (1 + markup). Contoh 20: modal Rp500 → jual Rp600 per 1 jt token. Terapkan ke semua model lewat tombol di halaman Model.' }],
      ['billing.markup_auto', { hint: 'Modal provider Tokenku (tokenku.cloud) diambil otomatis saat sinkron provider.' }], ['api.max_output_tokens', { hint: 'max_tokens dari klien dipangkas ke nilai ini.' }], 'api.topup_min', 'api.topup_max',
      ['api.log_days', { hint: 'Riwayat permintaan per kunci untuk pelanggan; dibersihkan cron harian chatai:retention.' }],
      ['api.accept_legacy_keys', { hint: data.legacy_keys ? data.legacy_keys + ' kunci lama (mai-…) masih aktif. Bila dimatikan, kunci itu langsung ditolak (HTTP 401) dan pemiliknya perlu membuat kunci baru.' : 'Tidak ada kunci lama (mai-…) yang aktif; aman dimatikan.' }]]),
    section('Pembaruan aplikasi', 'Notifikasi & update dari GitHub (Dashboard → Pembaruan). Repo dan branch diatur di .env (chatai.updateRepo, chatai.updateBranch).', [
      ['update.github_token', { span: true, hint: 'Wajib untuk repo privat. GitHub → Settings → Developer settings → Fine-grained token: pilih repo ini saja, izin Contents: Read-only.' }], 'update.auto_check']),
    h('div', { class: 'grid cols-2' },
      section('Alert', 'Notifikasi operasional ke tim: gangguan sistem, bukti bayar, tiket, dan pembaruan.', [['alerts.webhook_url', { span: true }], ['alerts.email', { span: true }],
        ['alerts.telegram_bot_token', { span: true, hint: 'Buat bot lewat @BotFather, kirim satu pesan ke bot (atau tambahkan ke grup), lalu ambil chat ID dari @userinfobot.' }], ['alerts.telegram_chat_id', { placeholder: 'mis. 123456789 atau -100…' }],
        ['alerts.events', { labels: { all: 'Semua', ops: 'Gangguan sistem saja', business: 'Pembayaran, tiket & pembaruan saja' }, hint: 'Berlaku untuk Telegram & WhatsApp.' }],
        ['alerts.whatsapp_token', { span: true, hint: 'fonnte.com → hubungkan nomor WhatsApp pengirim → salin token perangkat.' }], ['alerts.whatsapp_target', { span: true, placeholder: '08123456789' }]], alertExtra),
      section('Metrics', 'Observability untuk Prometheus/Grafana.', [['metrics.token', { span: true }]], metricsExtra)),
    section('Backup ke luar server', 'Salinan otomatis setiap backup database, supaya data tetap aman bila server rusak.', [
      ['backup.remote', { labels: { none: 'Nonaktif (hanya di server ini)', s3: 'Bucket S3 / Cloudflare R2 / Backblaze B2', telegram: 'Kirim ke Telegram (bot Alert)' } }],
      ['backup.s3_endpoint', { span: true, placeholder: 'https://<id-akun>.r2.cloudflarestorage.com' }], ['backup.s3_bucket', { placeholder: 'backup-chatai' }],
      ['backup.s3_region', { placeholder: 'auto', hint: 'R2: auto. AWS: mis. ap-southeast-1.' }], ['backup.s3_prefix', { placeholder: 'chatai-backup/' }],
      ['backup.s3_access_key'], ['backup.s3_secret_key', { span: true }]], remoteExtra),
  ];
}

/** Diagnosis IP asli: header proxy yang diterima server, kesimpulan, dan perbaikan sekali klik. */
function ipDiagnosis(ip, ctx) {
  const hd = ip.headers || {};
  const hasCf = Boolean(hd['CF-Connecting-IP']);
  const hasXff = Boolean(hd['X-Forwarded-For']);
  const viaCloudflare = Boolean(hd['CF-Ray'] || hd['CDN-Loop'] || hasCf);
  const save = async (values, msg) => { await api('admin_settings_save', { values }); toast(msg, 'success'); ctx.reload(); };
  const existing = (ctx.settings?.get?.('security.trusted_proxies') || '').trim();
  let verdict;
  if (ip.via === 'cf-connecting-ip' || ip.via === 'x-forwarded-for') {
    verdict = callout('success', 'circle-check', 'IP asli terbaca: ' + ip.ip, 'Diambil dari header ' + (ip.via === 'cf-connecting-ip' ? 'CF-Connecting-IP (Cloudflare)' : 'X-Forwarded-For') + '; koneksi datang dari proxy tepercaya ' + ip.remote + '. Tidak perlu tindakan.');
  } else if (ip.mode === 'none' && (hasCf || hasXff)) {
    verdict = h('div', { class: 'stack xs' }, callout('warning', 'triangle-exclamation', 'Header IP diterima, tetapi mode "Tanpa proxy" aktif', 'Server menerima ' + (hasCf ? 'CF-Connecting-IP' : 'X-Forwarded-For') + ' namun mengabaikannya, sehingga semua pengunjung tercatat sebagai ' + ip.remote + '.'),
      h('div', null, btn('Pakai mode Otomatis', { icon: 'wand-magic-sparkles', class: 'primary sm', onClick: () => save({ 'security.proxy_mode': 'auto' }, 'Mode IP: Otomatis.') })));
  } else if ((hasCf || hasXff) && !ip.trusted) {
    verdict = h('div', { class: 'stack xs' }, callout('warning', 'triangle-exclamation', 'Header IP ada, tetapi pengirimnya belum dipercaya', 'Koneksi datang dari ' + ip.remote + ' (bukan jaringan lokal atau IP Cloudflare). Bila itu server cloudflared/proxy milik Anda, percayai IP tersebut. Jangan lakukan ini bila Anda tidak mengenal IP itu.'),
      h('div', null, btn('Percayai ' + ip.remote, { icon: 'shield-halved', class: 'primary sm', onClick: () => save({ 'security.trusted_proxies': [existing, ip.remote].filter(Boolean).join('\n') }, ip.remote + ' ditambahkan sebagai proxy tepercaya.') })));
  } else if (viaCloudflare && !hasCf) {
    verdict = callout('danger', 'circle-xmark', 'Lewat Cloudflare, tetapi CF-Connecting-IP hilang', 'CF-Ray terlihat, jadi request melewati Cloudflare, namun header IP asli tidak sampai. Penyebab umum: (1) Cloudflare → domain → Rules → Settings → Managed Transforms → "Remove visitor IP headers" aktif; matikan. (2) Nginx/Apache menghapus header (cari "CF-Connecting-IP" di konfigurasi).');
  } else if (ip.private || ip.remote === '127.0.0.1' || ip.remote === '::1') {
    verdict = callout('warning', 'triangle-exclamation', 'Tidak ada header IP dari proxy', 'Koneksi datang dari ' + ip.remote + ' tanpa CF-Ray maupun CF-Connecting-IP. Kemungkinan halaman ini dibuka tidak lewat domain Cloudflare (mis. lewat IP server atau localhost). Buka dashboard lewat domain publik Anda lalu tekan Periksa ulang. Bila tetap begini, periksa apakah web server meneruskan header ke PHP.');
  } else if (ip.cloudflare_edge) {
    verdict = callout('warning', 'triangle-exclamation', 'Koneksi dari IP Cloudflare tanpa header IP', 'Cloudflare biasanya selalu mengirim CF-Connecting-IP. Periksa Managed Transforms "Remove visitor IP headers" di Cloudflare.');
  } else {
    verdict = callout('success', 'circle-check', 'Server diakses langsung: ' + ip.ip, 'Tidak ada proxy di depan server; IP koneksi adalah IP pengunjung. Tidak perlu tindakan.');
  }
  const rows = Object.entries(hd).map(([k, v]) => ({ k, v }));
  return h('div', { class: 'stack' }, verdict,
    h('details', { class: 'usage-table', open: ip.via === 'remote' ? true : undefined }, h('summary', { text: 'Detail yang diterima server' }),
      table([
        { label: 'Data', render: (r) => h('code', { class: 'mono', text: r.k }) },
        { label: 'Nilai', render: (r) => r.v ? h('code', { class: 'mono', text: r.v }) : h('small', { class: 'muted', text: 'tidak ada' }) },
      ], [{ k: 'IP koneksi (REMOTE_ADDR)', v: ip.remote + (ip.cloudflare_edge ? ' · IP Cloudflare' : ip.trusted ? ' · proxy tepercaya' : ' · bukan proxy') },
        { k: 'Mode', v: ip.mode }, { k: 'IP yang dipakai aplikasi', v: ip.ip + ' (dari ' + ip.via + ')' }, ...rows])),
    h('div', null, btn('Periksa ulang', { icon: 'rotate', class: 'sm ghost', onClick: () => ctx.reload() })));
}

/* ---------- skill AI */
async function adminSkills(ctx) {
  const data = await api('admin_skill_list');
  const capLabel = { chat: 'Chat', image: 'Gambar', research: 'Riset web' };
  const warnings = [];
  if (!data.research_live) warnings.push(callout('warning', 'magnifying-glass-chart', 'Riset web belum aktif', 'Atur mesin pencari di Pengaturan sistem agar skill Riset memakai sumber terkini.'));
  if (!data.image_model) warnings.push(callout('warning', 'image', 'Model gambar belum diatur', 'Skill Gambar membutuhkan "Model gambar" di Pengaturan sistem.'));
  const addBtn = btn('Skill baru', { icon: 'plus', class: 'primary sm', onClick: () => skillDialog(null, data, ctx) });
  return [
    ...warnings,
    card('Daftar skill', 'Skill aktif dipilih otomatis dari isi pesan pengguna berdasarkan kata kunci pemicu, dan tampil di landing page.', table([
      { label: 'Skill', render: (s) => h('div', { class: 'row' }, icon(s.icon || 'wand-magic-sparkles'), h('div', { class: 'stack xs' }, h('strong', { text: s.name }), h('small', { class: 'muted', text: s.code }))) },
      { label: 'Kapabilitas', render: (s) => badge(capLabel[s.capability] || s.capability, s.capability === 'chat' ? '' : 'accent', true) },
      { label: 'Format default', render: (s) => s.default_format ? h('code', { class: 'mono', text: s.default_format.toUpperCase() }) : '—' },
      { label: 'Fitur paket', render: (s) => s.plan_feature ? h('code', { class: 'mono', text: s.plan_feature }) : '—' },
      { label: 'Dipakai bulan ini', num: true, render: (s) => fmtNum(s.used_month) },
      { label: 'Aktif', render: (s) => switchEl(Number(s.active), async (on) => {
        await api('admin_skill_save', { id: s.id, name: s.name, icon: s.icon, description: s.description, system_prompt: s.system_prompt, placeholder: s.placeholder || '', keywords: s.keywords || '', default_format: s.default_format || '', active: on });
        toast('Skill ' + s.name + (on ? ' diaktifkan.' : ' dinonaktifkan.'), 'success');
      }, null, { ariaLabel: 'Aktifkan ' + s.name }) },
      { label: '', render: (s) => btn('Ubah', { icon: 'pen', class: 'sm ghost', onClick: () => skillDialog(s, data, ctx) }) },
    ], data.skills), addBtn),
  ];
}

function skillDialog(skill, data, ctx) {
  const name = input('text', { value: skill?.name || '', maxLength: 80, required: true });
  const code = input('text', { value: skill?.code || '', maxLength: 40, placeholder: 'mis. legal-draft', disabled: Boolean(skill) });
  const iconInput = input('text', { value: skill?.icon || 'wand-magic-sparkles', maxLength: 40 });
  const desc = input('text', { value: skill?.description || '', maxLength: 255 });
  const placeholder = input('text', { value: skill?.placeholder || '', maxLength: 160 });
  const keywords = h('textarea', { class: 'settings-textarea', rows: 3, maxLength: 600, placeholder: 'presentasi, slide, powerpoint, pptx' });
  keywords.value = skill?.keywords || '';
  const allowed = skill ? String(skill.allowed_formats || '').split(',').filter(Boolean) : data.formats;
  const fmt = selectEl([['', 'Tanpa (chat)'], ...data.formats.filter((f) => !skill || !allowed.length || allowed.includes(f)).map((f) => [f, f.toUpperCase()])], skill?.default_format || '');
  const prompt = h('textarea', { class: 'code-input', rows: 10, maxLength: 8000, required: true });
  prompt.value = skill?.system_prompt || '';
  const active = switchEl(skill ? Number(skill.active) : true, null, 'Aktif');
  const isDefault = skill && ['ui-frontend', 'ppt', 'office', 'research', 'image', 'backend', 'file'].includes(skill.code);
  openModal({
    title: skill ? 'Ubah skill · ' + skill.name : 'Skill baru', icon: 'wand-magic-sparkles', wide: true,
    body: h('div', { class: 'stack' },
      h('div', { class: 'settings-grid' }, field('Nama', name), field('Kode', code, skill ? 'Kode tidak dapat diubah.' : 'Huruf kecil, angka, tanda minus.'),
        field('Ikon (Font Awesome solid)', iconInput, 'mis. palette, server, file-word'), field('Format default', fmt),
        (() => { const f = field('Deskripsi', desc); f.classList.add('span-2'); return f; })(),
        (() => { const f = field('Placeholder kolom pesan', placeholder); f.classList.add('span-2'); return f; })(),
        (() => { const f = field('Kata kunci pemicu otomatis', keywords, 'Pisahkan dengan koma. Skill dipilih otomatis bila pesan pengguna memuat salah satu frasa ini (tanpa membedakan huruf besar/kecil, mengenali imbuhan seperti "buatkan").'); f.classList.add('span-2'); return f; })()),
      field(skill?.capability === 'image' ? 'Gaya tambahan untuk prompt gambar' : 'Instruksi sistem', prompt, 'Ditambahkan ke instruksi sistem setiap percakapan dengan skill ini.'),
      active),
    actions: [
      isDefault ? { label: 'Kembalikan bawaan', icon: 'rotate-left', class: 'ghost', onClick: async () => {
        if (!await confirmDialog({ title: 'Kembalikan ke bawaan?', text: 'Nama, deskripsi, instruksi, format, dan kata kunci skill dikembalikan ke nilai awal.', confirmLabel: 'Kembalikan' })) return false;
        await api('admin_skill_save', { id: skill.id, reset: true });
        toast('Skill dikembalikan ke bawaan.', 'success');
        ctx.reload();
      } } : null,
      { label: 'Batal' },
      { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
        await api('admin_skill_save', { id: skill?.id || 0, code: code.value.trim(), name: name.value.trim(), icon: iconInput.value.trim(), description: desc.value.trim(),
          placeholder: placeholder.value.trim(), keywords: keywords.value.trim(), default_format: fmt.value, system_prompt: prompt.value.trim(), active: active.input.checked });
        toast('Skill disimpan.', 'success');
        ctx.reload();
      } },
    ].filter(Boolean),
  });
}

/* ---------- operasi produksi (dipakai di halaman Audit & operasi) */
function opsPanel(ctx) {
  const out = h('div', { class: 'stack' });
  const withProvider = switchEl(false, null, 'Sertakan panggilan provider AI (memakai token)');
  const actions = h('div', { class: 'form-actions' },
    btn('Buat backup', { icon: 'database', onClick: async () => {
      const result = await api('admin_backup_create');
      toast('Backup ' + result.backup.id + ' dibuat (' + fmtBytes(Number(result.backup.size)) + ', ' + result.backup.engine + ').', 'success');
      ctx.reload();
    } }),
    btn('Uji restore', { icon: 'rotate', onClick: async () => {
      const result = await api('admin_restore_test');
      out.replaceChildren(callout(result.ok ? 'success' : 'danger', result.ok ? 'circle-check' : 'circle-xmark', 'Uji restore ' + (result.ok ? 'berhasil' : 'gagal') + ' · ' + result.backup_id,
        (result.mode === 'import' ? 'Diimpor ke database uji "' + (result.database || '') + '"' : 'Verifikasi struktur (atur chatai.restoreTestDatabase untuk impor penuh)') + (result.note ? ' · ' + result.note : '')));
      if (result.ok) toast('Uji restore berhasil.', 'success');
    } }),
    btn('Jalankan verifikasi', { icon: 'list-check', class: 'primary', onClick: async () => {
      out.replaceChildren(skeletonRows(4));
      const result = await api('admin_verify', { provider: withProvider.input.checked });
      out.replaceChildren(
        callout(result.ok ? (result.warnings ? 'warning' : 'success') : 'danger', result.ok ? 'list-check' : 'circle-xmark',
          result.ok ? 'Verifikasi lulus' + (result.warnings ? ' dengan ' + result.warnings + ' peringatan' : '') : result.failed + ' pemeriksaan gagal', 'Dijalankan ' + fmtDate(result.ran_at)),
        checkList(result.checks));
    } }));
  return card('Verifikasi & pemulihan', 'Self-test end-to-end (DB, storage, OCR, PDF, keamanan lampiran, semua format dokumen, migrasi, cron, backup, email, PWA, HTTPS, SSRF) serta backup & uji restore.',
    h('div', { class: 'stack' }, withProvider, actions, out));
}

function sparkline(series, key) {
  const values = (series || []).map((p) => Number(p[key]) || 0);
  const max = Math.max(1, ...values);
  return h('div', { class: 'spark' }, values.map((v) => { const bar = h('i'); bar.style.height = Math.max(4, v / max * 100) + '%'; bar.title = fmtNum(v); return bar; }));
}

async function metricsCard() {
  const m = await api('admin_metrics', { minutes: 60 }).catch(() => null);
  if (!m) return null;
  return card('Metrics 60 menit', 'Request API, error, latensi, dan panggilan provider.', h('div', { class: 'stack' },
    h('div', { class: 'kpis' },
      kpi('Request', fmtNum(m.requests), m.errors_4xx + ' error 4xx', 'arrow-right-arrow-left'),
      kpi('Error rate 5xx', m.error_rate + '%', m.errors_5xx + ' error', 'triangle-exclamation', m.error_rate >= 5 ? 'amber' : 'green'),
      kpi('Latensi rata-rata', fmtNum(m.avg_ms) + ' ms', 'maks ' + fmtNum(m.max_ms) + ' ms · ' + m.slow + ' lambat', 'gauge', 'blue'),
      kpi('Provider AI', fmtNum(m.provider.calls) + ' panggilan', m.provider.errors + ' gagal · ' + fmtNum(m.provider.avg_ms) + ' ms', 'server', m.provider.errors ? 'amber' : '')),
    (m.series || []).length ? sparkline(m.series, 'n') : null,
    (m.top || []).length ? table([
      { label: 'Aksi', render: (r) => h('code', { class: 'mono', text: r.action }) },
      { label: 'Request', num: true, render: (r) => fmtNum(r.requests ?? r.n) },
      { label: 'Rata-rata', num: true, render: (r) => fmtNum(r.avg_ms) + ' ms' },
      { label: 'Error', num: true, render: (r) => fmtNum(r.errors ?? 0) },
    ], m.top.slice(0, 8)) : null));
}

/** Papan kesiapan dari server (admin_readiness); null bila endpoint tidak ada. */
async function serverReadiness() {
  const r = await api('admin_readiness').catch(() => null);
  if (!r || !Array.isArray(r.columns)) return null;
  const meter = h('div', { class: 'meter lg' }, h('i'));
  meter.firstChild.style.width = r.score + '%';
  return card('Kesiapan produksi', 'Dihitung langsung dari kondisi server · ' + fmtDate(r.computed_at),
    h('div', { class: 'stack lg' },
      h('div', { class: 'progress-ring' }, h('strong', { text: r.score + '%' }), h('div', { class: 'spacer stack' }, meter, h('div', { class: 'legend' },
        h('span', null, icon('circle-check'), ' Tersedia'), h('span', null, icon('circle-half-stroke'), ' Sebagian'), h('span', null, icon('circle'), ' Belum')))),
      h('div', { class: 'readiness' }, r.columns.map((col) => h('div', { class: 'ready-col' }, h('h3', null, icon(col.icon || 'list'), col.title),
        h('ul', { class: 'ready-list' }, col.items.map((i) => {
          const li = h('li', { class: i.status + (i.route ? ' readiness-item is-link' : '') }, icon(i.status === 'done' ? 'circle-check' : i.status === 'partial' ? 'circle-half-stroke' : 'circle'),
            h('div', null, i.label, i.note ? h('small', { text: i.note }) : null));
          if (i.route) { li.tabIndex = 0; li.setAttribute('role', 'link'); li.addEventListener('click', () => navigate(i.route)); li.addEventListener('keydown', (e) => { if (e.key === 'Enter') navigate(i.route); }); }
          return li;
        })))))));
}
