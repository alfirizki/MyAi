/* ---------------------------------------------------------------- page shell (non-admin) */

function pageShell(title, backLabel, backPath) {
  const body = h('div', { class: 'page-body' });
  const page = h('div', { class: 'page' },
    h('header', { class: 'page-top' },
      iconBtn('arrow-left', backLabel, () => navigate(backPath)),
      h('h1', { text: title }), h('div', { class: 'spacer' }), themeToggleButton()),
    body);
  appRoot.replaceChildren(page);
  return body;
}

/* ---------------------------------------------------------------- account settings */

const ACCOUNT_TABS = [
  ['profil', 'Profil', 'user'],
  ['keamanan', 'Keamanan', 'shield-halved'],
  ['sesi', 'Sesi & perangkat', 'laptop'],
  ['personal', 'Personalisasi AI', 'brain'],
  ['template', 'Template prompt', 'bookmark'],
  ['privasi', 'Privasi & data', 'user-shield'],
];

async function showAccountPage() {
  const body = pageShell('Pengaturan akun', 'Kembali ke chat', '/');
  const tab = new URL(location.href).searchParams.get('tab');
  await renderAccountSettings(body, ACCOUNT_TABS.some(([key]) => key === tab) ? tab : 'profil');
}

async function renderAccountSettings(container, initialTab = 'profil') {
  container.dataset.account = '1';
  const nav = h('nav', { class: 'settings-nav', 'aria-label': 'Bagian pengaturan' });
  const content = h('div', { class: 'stack lg' });
  container.replaceChildren(h('div', { class: 'settings-layout' }, nav, content));
  let active = initialTab;
  async function select(tab) {
    active = tab;
    nav.replaceChildren(...ACCOUNT_TABS.map(([key, label, ic]) => h('button', {
      type: 'button', class: 'nav-link' + (key === active ? ' is-active' : ''), 'aria-current': key === active ? 'page' : null,
      onclick: () => select(key),
    }, icon(ic), label)));
    content.replaceChildren(skeletonRows(5));
    const renderers = { profil: accountProfile, keamanan: accountSecurity, sesi: accountSessions, privasi: accountPrivacy, personal: accountPersonal, template: accountPrompts };
    try {
      const nodes = await renderers[tab]();
      if (active === tab) content.replaceChildren(...[nodes].flat());
    } catch (error) {
      content.replaceChildren(callout('danger', 'circle-exclamation', 'Gagal memuat', error.message));
    }
  }
  await select(active);
}

async function accountProfile() {
  const verified = Boolean(state.user?.email_verified_at);
  const mail = await mailStatus();
  const mailReady = mail.status === 'configured';
  const sendVerify = btn('Kirim tautan verifikasi', {
    icon: 'paper-plane', class: 'sm', disabled: verified || !mailReady,
    onClick: async () => {
      const result = await api('email_verify_request', { email: state.user.email });
      toast(result.message || 'Tautan verifikasi dikirim.', 'success');
    },
  });
  const themeSeg = h('div', { class: 'seg', role: 'radiogroup', 'aria-label': 'Tema' });
  function renderSeg() {
    const pref = getThemePref();
    themeSeg.replaceChildren(...[['light', 'Terang', 'sun'], ['dark', 'Gelap', 'moon'], ['system', 'Sistem', 'circle-half-stroke']].map(([value, label, ic]) =>
      h('button', { type: 'button', role: 'radio', 'aria-checked': String(pref === value), class: pref === value ? 'is-active' : '', onclick: () => { setTheme(value); renderSeg(); } }, icon(ic), ' ', label)));
  }
  renderSeg();
  return [
    h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'Profil' }), h('p', { text: 'Informasi akun dan preferensi tampilan.' }))),
    h('section', { class: 'card card-pad stack' }, h('div', { class: 'profile-card' }, selfAvatar('lg'),
      h('div', { class: 'p-text' }, h('strong', { class: 'truncate', text: state.user.email }),
        h('div', { class: 'row wrap' }, badge(state.user.role_label || (state.user.role === 'admin' ? 'Administrator' : 'Pengguna'), 'accent'), verified ? badge('Email terverifikasi', 'success') : badge('Email belum terverifikasi', 'warning')))),
      state.user.role === 'admin' ? null : h('small', { class: 'muted', text: 'Email akun tidak dapat diubah sendiri. Hubungi admin melalui Bantuan & tiket bila perlu mengganti email.' })),
    card('Foto profil', null, avatarEditor()),
    await profileDetailsCard().catch((error) => callout('danger', 'circle-exclamation', 'Data diri gagal dimuat', error.message)),
    card('Verifikasi email', 'Email terverifikasi diperlukan untuk reset kata sandi mandiri dan notifikasi.', h('div', { class: 'stack' },
      verified ? callout('success', 'circle-check', 'Email terverifikasi', 'Diverifikasi ' + fmtDate(state.user.email_verified_at) + '.')
        : mailReady ? callout('info', 'envelope', 'Belum terverifikasi', 'Kirim tautan verifikasi satu kali ke ' + state.user.email + '.')
          : callout('warning', 'envelope-circle-check', 'Layanan email belum dikonfigurasi', 'Pengiriman tautan verifikasi dinonaktifkan sampai SMTP/provider email diatur admin.'),
      verified ? null : h('div', null, sendVerify))),
    card('Tampilan', 'Tema disimpan di perangkat ini.', themeSeg),
    card('Aplikasi & notifikasi', 'Pasang ' + appName() + ' sebagai aplikasi (PWA) dan terima notifikasi saat jawaban siap ketika tab tidak aktif.', h('div', { class: 'stack' },
      notificationsSupported()
        ? switchEl(notificationsEnabled(), async (on) => { await setNotifications(on); toast(on ? 'Notifikasi diaktifkan di perangkat ini.' : 'Notifikasi dinonaktifkan.', 'success'); }, 'Notifikasi jawaban di perangkat ini')
        : callout('info', 'bell-slash', 'Notifikasi tidak didukung', 'Browser ini tidak mendukung notifikasi web.'),
      h('div', null, btn('Pasang aplikasi', { icon: 'download', class: 'sm', onClick: async () => { await installApp(); } })),
      h('small', { class: 'muted', text: 'iPhone/iPad: buka di Safari → Bagikan → “Tambahkan ke Layar Utama”.' }))),
  ];
}

async function accountSecurity() {
  const current = passwordInput({ autocomplete: 'current-password' });
  const next = passwordInput({ autocomplete: 'new-password', placeholder: 'Minimal ' + MIN_PASSWORD + ' karakter' });
  const confirm = passwordInput({ autocomplete: 'new-password' });
  const save = btn('Simpan kata sandi', { icon: 'floppy-disk', class: 'primary', type: 'submit' });
  const firstPassword = state.user?.has_password === false;
  const form = h('form', { class: 'form-grid' },
    firstPassword ? callout('info', 'key', 'Akun Anda masuk dengan Google', 'Buat kata sandi agar bisa juga masuk dengan email, mengaktifkan 2FA, dan mengekspor/menghapus akun.') : field('Kata sandi saat ini', current), h('div', { class: 'form-grid two' }, h('div', { class: 'stack' }, field('Kata sandi baru', next), pwMeter(next.input)), field('Ulangi kata sandi baru', confirm)), h('div', { class: 'form-actions' }, save, h('span', { class: 'hint', text: 'Perubahan akan mengeluarkan sesi lain pada akun ini.' })));
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(save, async () => {
      if (next.input.value.length < MIN_PASSWORD) throw Error('Kata sandi baru minimal ' + MIN_PASSWORD + ' karakter.');
      if (next.input.value !== confirm.input.value) throw Error('Konfirmasi kata sandi tidak sama.');
      await api('password_change', { current_password: current.input.value, new_password: next.input.value });
      [current, next, confirm].forEach((w) => { w.input.value = ''; });
      if (firstPassword) { state.user.has_password = true; toast('Kata sandi dibuat. Sekarang Anda juga bisa masuk dengan email.', 'success'); return; }
      toast('Kata sandi diubah. Sesi lain telah dibatalkan.', 'success');
    });
  });
  const totp = await api('totp_status');
  const totpBody = h('div', { class: 'stack' });
  if (totp.enabled) {
    totpBody.append(
      callout('success', 'shield-halved', '2FA aktif', 'Login memerlukan kode Authenticator. Recovery code tersisa: ' + totp.recovery_remaining + '.'),
      Number(totp.recovery_remaining) <= 2 ? callout('warning', 'triangle-exclamation', 'Recovery code hampir habis', 'Nonaktifkan lalu aktifkan ulang 2FA untuk mendapatkan recovery code baru.') : null,
      h('div', null, btn('Nonaktifkan 2FA', { icon: 'lock-open', class: 'danger-ghost', onClick: disableTotpDialog })));
  } else {
    totpBody.append(
      callout('warning', 'shield', '2FA belum aktif', 'Lindungi akun dengan kode dari Google Authenticator, Microsoft Authenticator, 1Password, atau aplikasi TOTP lain.'),
      h('div', null, btn('Aktifkan 2FA', { icon: 'qrcode', class: 'primary', onClick: setupTotpDialog })));
  }
  return [
    h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'Keamanan' }), h('p', { text: 'Kata sandi dan verifikasi dua langkah.' }))),
    card('Ganti kata sandi', null, form),
    card('Authenticator (2FA)', 'Verifikasi dua langkah berbasis TOTP.', totpBody, totp.enabled ? badge('Aktif', 'success') : badge('Nonaktif', 'warning')),
  ];
}

/** Menampilkan QR 2FA tanpa blob:/data: URL (CSP img-src 'self'). */
async function renderTotpQr(target) {
  const response = await apiBlob('totp_qr', {});
  const blob = await response.blob();
  if (/svg/.test(blob.type)) {
    const doc = new DOMParser().parseFromString(await blob.text(), 'image/svg+xml');
    const svg = doc.documentElement;
    if (svg?.nodeName.toLowerCase() !== 'svg') throw Error('QR tidak valid.');
    svg.querySelectorAll('script, foreignObject').forEach((n) => n.remove());
    for (const el of [svg, ...svg.querySelectorAll('*')]) for (const attr of [...el.attributes]) if (/^on|^style$|href/i.test(attr.name)) el.removeAttribute(attr.name);
    target.replaceChildren(document.importNode(svg, true));
    return;
  }
  const bitmap = await createImageBitmap(blob);
  const canvas = h('canvas', { width: bitmap.width, height: bitmap.height, role: 'img', 'aria-label': 'QR setup Authenticator' });
  canvas.getContext('2d').drawImage(bitmap, 0, 0);
  target.replaceChildren(canvas);
}

function setupTotpDialog() {
  const pw = passwordInput();
  const modal = openModal({
    title: 'Aktifkan verifikasi dua langkah', icon: 'shield-halved',
    desc: 'Langkah 1 dari 3 — konfirmasi kata sandi Anda.',
    body: field('Kata sandi saat ini', pw),
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Lanjut', class: 'primary', icon: 'arrow-right', submit: true, onClick: async (ctx) => { await stepQr(ctx); return false; } },
    ],
  });
  async function stepQr(ctx) {
    const data = await api('totp_begin', { current_password: pw.input.value });
    const qr = h('div', { class: 'qr-box' }, h('div', { class: 'spinner' }));
    const code = input('text', { autocomplete: 'one-time-code', inputMode: 'numeric', class: 'code-input', placeholder: '000000', maxLength: 6 });
    ctx.root.querySelector('.modal-head p').textContent = 'Langkah 2 dari 3 — pindai QR lalu masukkan kode 6 digit.';
    ctx.setBody(qr,
      h('div', { class: 'stack' }, h('span', { class: 'field-label', text: 'Tidak bisa memindai? Masukkan secret manual:' }),
        h('div', { class: 'secret-box' }, h('span', { text: data.secret }), iconBtn('copy', 'Salin secret', () => copyText(data.secret, 'Secret disalin.'), 'sm'))),
      field('Kode 6 digit dari aplikasi', code));
    ctx.setActions([
      { label: 'Batal', class: 'ghost' },
      { label: 'Verifikasi & aktifkan', class: 'primary', icon: 'check', submit: true, onClick: async (c) => { await stepCodes(c, code.value.trim()); return false; } },
    ]);
    renderTotpQr(qr).catch((error) => qr.replaceChildren(h('small', { class: 'muted', text: 'QR gagal dimuat (' + error.message + '). Gunakan secret manual.' })));
    requestAnimationFrame(() => code.focus());
  }
  async function stepCodes(ctx, codeValue) {
    const enabled = await api('totp_enable', { code: codeValue });
    const codes = enabled.recovery_codes || [];
    ctx.dismissible = false;
    ctx.root.querySelector('.modal-head p').textContent = 'Langkah 3 dari 3 — simpan recovery code.';
    ctx.setBody(callout('success', 'circle-check', '2FA aktif', 'Simpan recovery code ini sekarang. Masing-masing hanya dapat dipakai sekali dan tidak akan ditampilkan lagi.'),
      h('div', { class: 'recovery-grid' }, codes.map((c) => h('span', { text: c }))));
    ctx.setActions([
      { label: 'Salin', class: 'ghost', icon: 'copy', onClick: () => { copyText(codes.join('\n'), 'Recovery code disalin.'); return false; } },
      { label: 'Unduh .txt', class: 'ghost', icon: 'download', onClick: () => { downloadBlob(new Blob(['Recovery code ' + appName() + ' (' + state.user.email + ')\n\n' + codes.join('\n') + '\n'], { type: 'text/plain' }), 'chatai-recovery-codes.txt'); return false; } },
      { label: 'Saya sudah menyimpannya', class: 'primary', onClick: () => { rerenderAccount('keamanan'); } },
    ]);
  }
  return modal;
}

function disableTotpDialog() {
  const pw = passwordInput();
  const code = input('text', { autocomplete: 'one-time-code', placeholder: 'Kode 6 digit atau recovery code' });
  openModal({
    title: 'Nonaktifkan 2FA?', icon: 'lock-open', tone: 'danger',
    desc: 'Akun hanya akan dilindungi kata sandi. Anda akan diminta masuk ulang.',
    body: [field('Kata sandi saat ini', pw), field('Kode Authenticator atau recovery', code)],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Nonaktifkan', class: 'danger', submit: true, onClick: async () => {
        await api('totp_disable', { current_password: pw.input.value, code: code.value.trim() });
        toast('2FA dinonaktifkan. Silakan masuk kembali.', 'success');
        state.user = null;
        chatUI = null;
        adminUI = null;
        history.replaceState(null, '', '/');
        await start();
      } },
    ],
  });
}

async function accountSessions() {
  const [deviceData, historyData] = await Promise.all([api('session_devices'), api('login_history')]);
  const devices = deviceData.devices || [];
  const active = devices.filter((d) => !d.revoked_at);
  const list = h('div', { class: 'list-rows' }, devices.map((device) => {
    const info = parseDevice(device.device);
    const current = Number(device.is_current) === 1;
    return h('div', { class: 'list-row' },
      h('div', { class: 'lr-icon' }, icon(info.icon)),
      h('div', { class: 'lr-text' }, h('strong', { text: info.name, title: device.device }),
        h('small', { text: (current ? 'Sesi ini · ' : '') + 'Aktif ' + relTime(device.last_seen_at) + ' · masuk ' + fmtDate(device.created_at) })),
      device.revoked_at ? badge('Dicabut', '') : current ? badge('Saat ini', 'success') :
        btn('Cabut', { icon: 'link-slash', class: 'sm danger-ghost', onClick: async () => {
          await api('session_revoke', { id: Number(device.id) });
          toast('Sesi dicabut.', 'success');
          rerenderAccount('sesi');
        } }));
  }));
  const rows = (historyData.rows || []).slice(0, 30);
  const outcome = (o) => o === 'success' ? badge('Berhasil', 'success') : o === 'registered' ? badge('Pendaftaran', 'info') : badge('Gagal', 'danger');
  return [
    h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'Sesi & perangkat' }), h('p', { text: 'Cabut perangkat yang tidak Anda kenali. Sesi yang dicabut langsung kehilangan akses.' })),
      btn('Cabut semua sesi lain', { icon: 'shield-halved', disabled: active.length <= 1, onClick: async () => {
        if (!await confirmDialog({ title: 'Cabut semua sesi lain?', text: 'Semua perangkat selain yang sedang Anda pakai akan dikeluarkan.', confirmLabel: 'Cabut semua', danger: true })) return;
        await api('session_revoke_all', { except_current: true });
        toast('Semua sesi lain dicabut.', 'success');
        rerenderAccount('sesi');
      } })),
    card('Perangkat aktif', active.length + ' sesi aktif', devices.length ? list : emptyState('laptop', 'Tidak ada sesi', null)),
    card('Riwayat login', '30 aktivitas terakhir', rows.length ? table([
      { label: 'Hasil', render: (r) => outcome(r.outcome) },
      { label: 'Perangkat', render: (r) => h('span', { title: r.device, text: parseDevice(r.device).name }) },
      { label: 'Waktu', render: (r) => fmtDate(r.created_at) },
    ], rows) : emptyState('clock-rotate-left', 'Belum ada riwayat login', null)),
  ];
}

async function accountPrivacy() {
  const exportBtn = btn('Ekspor data saya', { icon: 'file-export', onClick: async () => {
    const response = await fetch('?action=' + OPTIONAL_ACTIONS.accountExport, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf }, body: '{}' });
    if (response.status === 404) throw Error('Fitur ekspor belum tersedia di server (action "' + OPTIONAL_ACTIONS.accountExport + '").');
    if (!response.ok) await parseApiResponse(response);
    const blob = await response.blob();
    const ext = /zip/.test(blob.type) ? 'zip' : 'json';
    downloadBlob(blob, 'chatai-ekspor-' + new Date().toISOString().slice(0, 10) + '.' + ext);
    toast('Ekspor data diunduh.', 'success');
  } });
  const deleteBtn = btn('Hapus akun', { icon: 'trash-can', class: 'danger', onClick: deleteAccountDialog });
  return [
    h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'Privasi & data' }), h('p', { text: 'Kendalikan data pribadi Anda sesuai prinsip UU PDP.' }))),
    card('Ekspor data', 'Unduh salinan profil, percakapan, pesan, dan metadata lampiran Anda dalam format yang dapat dibaca mesin.', h('div', { class: 'stack' }, h('div', null, exportBtn))),
    card('Retensi data', null, h('div', { class: 'stack small' },
      h('div', { class: 'list-row' }, h('div', { class: 'lr-icon' }, icon('comments')), h('div', { class: 'lr-text' }, h('strong', { text: 'Percakapan & pesan' }), h('small', { text: 'Disimpan sampai Anda menghapusnya.' }))),
      h('div', { class: 'list-row' }, h('div', { class: 'lr-icon' }, icon('paperclip')), h('div', { class: 'lr-text' }, h('strong', { text: 'Lampiran' }), h('small', { text: 'Disimpan privat; hanya pemilik yang dapat mengunduh.' }))),
      h('div', { class: 'list-row' }, h('div', { class: 'lr-icon' }, icon('clock-rotate-left')), h('div', { class: 'lr-text' }, h('strong', { text: 'Log keamanan' }), h('small', { text: 'Riwayat login & sesi disimpan untuk deteksi penyalahgunaan.' }))))),
    h('section', { class: 'card danger-zone' }, h('div', { class: 'card-head' }, h('div', null, h('h2', { text: 'Zona berbahaya' }), h('p', { text: 'Menghapus akun bersifat permanen: semua percakapan, lampiran, dan dokumen akan dihapus.' }))),
      h('div', { class: 'card-body' }, deleteBtn)),
  ];
}

function deleteAccountDialog() {
  const confirmEmail = input('email', { placeholder: state.user.email, autocomplete: 'off' });
  const pw = passwordInput();
  openModal({
    title: 'Hapus akun secara permanen?', icon: 'trash-can', tone: 'danger',
    desc: 'Tindakan ini tidak dapat dibatalkan.',
    body: [field('Ketik email Anda untuk konfirmasi', confirmEmail), field('Kata sandi saat ini', pw)],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Hapus akun saya', class: 'danger', submit: true, onClick: async () => {
        if (confirmEmail.value.trim().toLowerCase() !== state.user.email.toLowerCase()) throw Error('Email konfirmasi tidak cocok.');
        await apiOptional('accountDelete', { current_password: pw.input.value });
        toast('Akun dihapus.', 'success');
        state.user = null;
        history.replaceState(null, '', '/');
        await start();
      } },
    ],
  });
}

function rerenderAccount(tab) {
  const container = document.querySelector('[data-account]');
  if (container) renderAccountSettings(container, tab).catch(reportError);
}

/* ---------------------------------------------------------------- workspace */

const FEATURE_LABELS = {
  tokens: ['Token AI', 'coins'],
  chat: ['Chat', 'comments'],
  attachments: ['Lampiran', 'paperclip'],
  attachment_bytes: ['Total ukuran lampiran', 'hard-drive'],
  ocr: ['OCR dokumen', 'eye'],
  generated_documents: ['Dokumen dibuat', 'file-export'],
  members: ['Anggota workspace', 'users'],
  conversation_share: ['Bagikan percakapan', 'share-nodes'],
  image_generation: ['Pembuatan gambar', 'image'],
  web_research: ['Riset web', 'magnifying-glass-chart'],
  api_access: ['Akses API (request)', 'key'],
  model_choice: ['Pilih model AI', 'microchip'],
  storage_mb: ['Penyimpanan file', 'database'],
  file_retention_days: ['Masa simpan file', 'clock-rotate-left'],
  projects: ['Proyek & basis pengetahuan', 'folder-tree'],
  webhooks: ['Webhook API', 'satellite-dish'],
};
function featureText(f) {
  const [label] = FEATURE_LABELS[f.feature_key] || [f.feature_key];
  if (!Number(f.enabled)) return label;
  if (f.feature_key === 'file_retention_days' && (f.quota_limit === null || f.quota_limit === undefined)) return label + ' · selamanya';
  if (f.quota_limit === null || f.quota_limit === undefined) return label + (['conversation_share', 'chat', 'model_choice'].includes(f.feature_key) ? '' : ' · tanpa batas');
  const value = f.feature_key === 'attachment_bytes' ? fmtBytes(Number(f.quota_limit)) : f.feature_key === 'storage_mb' ? fmtBytes(Number(f.quota_limit) * 1048576)
    : f.feature_key === 'file_retention_days' ? fmtNum(f.quota_limit) + ' hari' : fmtNum(f.quota_limit);
  return label + ' · ' + value + (f.quota_period === 'month' && f.feature_key !== 'members' ? '/bulan' : '');
}
function planCard(plan, currentCode, footer = null) {
  const order = ['tokens', 'chat', 'attachments', 'attachment_bytes', 'ocr', 'generated_documents', 'image_generation', 'web_research', 'storage_mb', 'file_retention_days', 'projects', 'model_choice', 'api_access', 'webhooks', 'members', 'conversation_share'];
  const features = (plan.features || []).slice().sort((a, b) => order.indexOf(a.feature_key) - order.indexOf(b.feature_key));
  const price = Number(plan.price_minor) > 0 ? fmtMoney(plan.price_minor, plan.currency) : 'Gratis';
  return h('article', { class: 'plan' + (plan.code === currentCode ? ' is-current' : '') },
    h('div', { class: 'plan-name' }, h('strong', { text: plan.name }), plan.code === currentCode ? badge('Paket aktif', 'accent') : Number(plan.active ?? 1) ? null : badge('Nonaktif', '')),
    h('div', { class: 'price' }, price, plan.billing_interval === 'month' && Number(plan.price_minor) > 0 ? h('small', { text: ' /bulan' }) : null),
    h('p', { class: 'muted small', text: plan.description || '' }),
    features.length ? h('ul', null, features.map((f) => h('li', { class: Number(f.enabled) ? '' : 'off' }, icon(Number(f.enabled) ? 'check' : 'xmark'), h('span', { text: featureText(f) })))) : null,
    footer);
}

/** Tombol checkout per paket (bulanan/tahunan) → halaman pembayaran gateway. */
function checkoutButtons(plan, billing, currentCode, onChange) {
  if (!billing?.checkout_enabled || !(Number(plan.price_minor) > 0)) return null;
  const discount = Number(billing.yearly_discount_pct) || 0;
  const yearly = Math.round(Number(plan.price_minor) * 12 * (100 - Math.min(50, discount)) / 100);
  const go = async (months) => {
    const voucher = billing.voucher && voucherDiscount(billing.voucher, months === 12 ? yearly : Number(plan.price_minor), 'subscription') ? billing.voucher.code : undefined;
    const result = await voucherGuard(() => api('billing_checkout', { plan_code: plan.code, months, voucher }), onChange);
    if (voucher) setStoreVoucher(null);
    if (result.mode === 'manual') { paymentDialog(result.invoice, onChange); onChange?.(); return; }
    sessionStorage.setItem('chatai-checkout', result.order_id);
    location.href = result.redirect_url;
  };
  const renew = plan.code === currentCode;
  const v = billing.voucher;
  const d1 = v ? voucherDiscount(v, Number(plan.price_minor), 'subscription') : 0;
  const d12 = v ? voucherDiscount(v, yearly, 'subscription') : 0;
  return h('div', { class: 'plan-actions' },
    d1 || d12 ? h('small', { class: 'voucher-note ok' }, icon('ticket'), ' ' + v.code + ': ' + [d1 ? '1 bulan ' + fmtMoney(Number(plan.price_minor) - d1, plan.currency) : null, d12 ? '12 bulan ' + fmtMoney(yearly - d12, plan.currency) : null].filter(Boolean).join(' · ')) : null,
    btn((renew ? 'Perpanjang' : 'Pilih') + ' 1 bulan', { icon: billing.checkout_mode === 'manual' ? 'qrcode' : 'credit-card', class: 'sm ' + (renew ? '' : 'primary'), onClick: () => go(1) }),
    btn('12 bulan · ' + fmtMoney(yearly, plan.currency) + (discount ? ' (hemat ' + discount + '%)' : ''), { icon: 'calendar', class: 'sm ghost', onClick: () => go(12) }));
}

/** Kembali dari gateway: ?view=workspace&checkout=ORDER → cek status invoice. */
async function checkCheckoutReturn() {
  const url = new URL(location.href);
  const orderId = url.searchParams.get('checkout') || url.searchParams.get('order_id');
  if (!orderId || !/^[\w-]{6,80}$/.test(orderId)) return;
  url.searchParams.delete('checkout');
  ['order_id', 'status_code', 'transaction_status'].forEach((k) => url.searchParams.delete(k));
  history.replaceState(history.state, '', url.pathname + url.search);
  sessionStorage.removeItem('chatai-checkout');
  try {
    const { invoice } = await api('billing_invoice_status', { order_id: orderId });
    if (invoice.status === 'paid') toast('Pembayaran ' + invoice.invoice_number + ' berhasil. Paket sudah aktif.', 'success', 'Terima kasih!');
    else if (invoice.status === 'open') toast('Pembayaran ' + invoice.invoice_number + ' belum selesai. Paket aktif otomatis setelah pembayaran terkonfirmasi.', 'warning');
    else toast('Status pembayaran ' + invoice.invoice_number + ': ' + invoice.status + '.', 'info');
  } catch (error) { reportError(error); }
}

async function showWorkspacePage() {
  const body = pageShell('Workspace', 'Kembali ke chat', '/');
  body.replaceChildren(skeletonRows(6));
  await checkCheckoutReturn();
  const [data, wsList] = await Promise.all([api('workspace_members'), api('workspace_list')]);
  const canManage = ['owner', 'admin'].includes(data.workspace.role);
  let billing = null;
  if (canManage) billing = await api('billing_workspace_status').catch(() => null);

  const membersTable = table([
    { label: 'Anggota', render: (m) => h('div', { class: 'cell-user' }, avatar(m.email, 'sm', m.avatar_url), h('span', { class: 'truncate', text: m.email }), Number(m.id) === Number(state.user.id) ? badge('Anda', 'accent', true) : null) },
    { label: 'Peran', render: (m) => {
      if (!canManage || Number(m.id) === Number(state.user.id)) return badge(m.role, m.role === 'owner' ? 'accent' : '', true);
      const sel = selectEl([['owner', 'Owner'], ['admin', 'Admin'], ['member', 'Member']], m.role, { class: 'role-select', 'aria-label': 'Peran ' + m.email });
      sel.addEventListener('change', async () => {
        try {
          await api('workspace_member_update', { user_id: Number(m.id), role: sel.value });
          toast('Peran ' + m.email + ' diubah menjadi ' + sel.value + '.', 'success');
          m.role = sel.value;
        } catch (error) { sel.value = m.role; reportError(error); }
      });
      return sel;
    } },
    { label: 'Bergabung', render: (m) => fmtDate(m.created_at, false) },
    { label: '', render: (m) => canManage && Number(m.id) !== Number(state.user.id) ? iconBtn('user-minus', 'Keluarkan ' + m.email, async () => {
      if (!await confirmDialog({ title: 'Keluarkan anggota?', text: m.email + ' akan kehilangan akses ke workspace ini.', confirmLabel: 'Keluarkan', danger: true })) return;
      await api('workspace_member_update', { user_id: Number(m.id), remove: true });
      toast('Anggota dikeluarkan.', 'success');
      showWorkspacePage().catch(reportError);
    }, 'sm') : null },
  ], data.members || []);

  const inviteEmail = input('email', { placeholder: 'rekan@perusahaan.com' });
  const inviteRole = selectEl([['member', 'Member'], ['admin', 'Admin']], 'member');
  const inviteBtn = btn('Buat undangan', { icon: 'user-plus', class: 'primary', type: 'submit' });
  const inviteForm = h('form', { class: 'form-grid' }, h('div', { class: 'form-grid two' }, field('Email', inviteEmail), field('Peran', inviteRole)), h('div', null, inviteBtn));
  inviteForm.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(inviteBtn, async () => {
      const result = await api('workspace_invite_create', { email: inviteEmail.value.trim(), role: inviteRole.value, ttl_seconds: 86400 });
      const tokenValue = result.invite?.token || '';
      openModal({
        title: 'Undangan dibuat', icon: 'envelope-open-text',
        desc: 'Token satu kali, berlaku 24 jam. Kirim melalui kanal yang aman — token tidak akan ditampilkan lagi.',
        body: h('div', { class: 'secret-box' }, h('span', { text: tokenValue }), iconBtn('copy', 'Salin token', () => copyText(tokenValue, 'Token undangan disalin.'), 'sm')),
        actions: [{ label: 'Selesai', class: 'primary' }],
      });
      inviteEmail.value = '';
    });
  });

  const acceptToken = input('text', { placeholder: 'Tempel token undangan', autocomplete: 'off' });
  const acceptBtn = btn('Gabung', { icon: 'right-to-bracket', type: 'submit' });
  const acceptForm = h('form', { class: 'row' }, h('div', { class: 'spacer' }, acceptToken), acceptBtn);
  acceptForm.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(acceptBtn, async () => {
      await api('workspace_invite_accept', { token: acceptToken.value.trim() });
      toast('Berhasil bergabung ke workspace.', 'success');
      chatUI = null;
      showWorkspacePage().catch(reportError);
    });
  });

  const sub = billing?.subscription;
  const reloadPage = () => { showWorkspacePage().catch(reportError); };
  body.replaceChildren(h('div', { class: 'stack lg' },
    h('div', { class: 'section-title' },
      h('div', null, h('h2', { text: data.workspace.name }), h('p', null, 'Peran Anda: ', badge(data.workspace.role, 'accent', true), ' · ', String((data.members || []).length), ' anggota · ', String((wsList.workspaces || []).length), ' workspace tersedia')),
      btn('Workspace baru', { icon: 'plus', onClick: async () => {
        const name = await promptDialog({ title: 'Workspace baru', label: 'Nama workspace', placeholder: 'mis. Tim Pemasaran', confirmLabel: 'Buat workspace' });
        if (!name) return;
        await api('workspace_create', { name });
        toast('Workspace dibuat. Pilih dari menu workspace di sidebar chat.', 'success');
        chatUI = null;
      } })),
    canManage && billing ? card('Paket langganan', sub ? 'Status: ' + sub.status + (sub.current_period_end ? ' · periode berakhir ' + fmtDate(sub.current_period_end, false) : '') : 'Workspace belum memiliki paket.', h('div', { class: 'stack' },
      !billing.checkout_enabled ? callout('info', 'credit-card', 'Checkout belum aktif', 'Gateway pembayaran: ' + billing.gateway_status + '. Hubungi admin untuk perubahan paket.') : null,
      billing.checkout_mode === 'manual' ? callout('info', 'qrcode', 'Bayar dengan QRIS atau transfer bank', 'Pilih paket → bayar via QRIS (DANA, GoPay, OVO, m-banking) atau transfer → unggah bukti. Paket aktif setelah diverifikasi admin.') : null,
      h('div', { class: 'plan-grid' }, (billing.plans || []).map((plan) => planCard(plan, sub?.plan_code, checkoutButtons(plan, billing, sub?.plan_code, reloadPage)))),
      (billing.invoices || []).length ? table([
        { label: 'Invoice', render: (r) => h('code', { class: 'mono', text: r.invoice_number }) },
        { label: 'Pesanan', render: (r) => r.kind === 'subscription' ? (r.months || 1) + ' bulan' + (Number(r.discount_minor) > 0 ? ' · voucher −' + fmtMoney(r.discount_minor, r.currency) : '') : orderLabel(r) },
        { label: 'Jumlah', num: true, render: (r) => fmtMoney(r.amount_minor, r.currency) },
        { label: 'Status', render: (r) => r.gateway === 'manual' ? badge(...PAY_STATE[invoiceState(r)]) : badge({ paid: 'Lunas', open: 'Menunggu bayar', void: 'Batal', refunded: 'Refund' }[r.status] || r.status, { paid: 'success', open: 'info', refunded: 'warning' }[r.status] || '') },
        { label: 'Dibuat', render: (r) => fmtDate(r.created_at, false) },
        { label: '', render: (r) => ['paid', 'refunded'].includes(r.status) ? receiptBtn(r.invoice_number) : r.gateway === 'manual' ? btn(r.status === 'open' && !r.proof_uploaded_at ? 'Bayar' : 'Detail', { icon: r.status === 'open' && !r.proof_uploaded_at ? 'qrcode' : 'receipt', class: 'sm ' + (r.status === 'open' && !r.proof_uploaded_at ? 'primary' : 'ghost'), onClick: () => openInvoice(r.invoice_number, reloadPage) })
          : r.status === 'open' && /^https:\/\//.test(r.checkout_url || '') ? h('a', { class: 'btn sm primary', href: r.checkout_url, rel: 'noopener' }, icon('credit-card'), h('span', { text: 'Lanjutkan bayar' })) : null },
      ], billing.invoices) : null)) : null,
    canManage ? billingProfileCard() : null,
    card('Anggota', 'Owner terakhir tidak dapat dikeluarkan.', membersTable),
    canManage ? card('Undang anggota', 'Buat token undangan untuk rekan tim.', inviteForm) : null,
    card('Gabung workspace lain', 'Punya token undangan? Tempel di sini.', acceptForm)));
}
