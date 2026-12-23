/* ---------------------------------------------------------------- auth screens */

const SVG_NS = 'http://www.w3.org/2000/svg';
/** Elemen SVG kecil (tanpa innerHTML/inline style, aman untuk CSP). */
function svgEl(tag, attrs = {}, ...children) {
  const node = document.createElementNS(SVG_NS, tag);
  for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, v);
  node.append(...children);
  return node;
}
/** Logo jaringan saraf, sama dengan halaman publik. */
function brandMark() {
  return h('span', { class: 'logo-mark brand-net', 'aria-hidden': 'true' },
    svgEl('svg', { viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.8', 'stroke-linecap': 'round' },
      svgEl('circle', { cx: 12, cy: 5, r: 2 }), svgEl('circle', { cx: 5, cy: 17, r: 2 }), svgEl('circle', { cx: 19, cy: 17, r: 2 }),
      svgEl('circle', { cx: 12, cy: 12, r: 2.4, fill: 'currentColor' }), svgEl('path', { d: 'M12 7v2.6M10 13.4 6.6 15.8M14 13.4l3.4 2.4' })));
}
function heroNet() {
  const lines = ['M30 60 L150 30 L290 70 L430 20 L560 80', 'M30 60 L110 220 L40 380 L150 470', 'M560 80 L490 240 L580 400 L460 490',
    'M150 30 L110 220 L300 260', 'M430 20 L490 240 L300 260', 'M40 380 L300 260 L580 400'];
  const nodes = [[30, 60], [150, 30], [430, 20], [560, 80], [110, 220], [490, 240], [40, 380], [580, 400], [150, 470], [460, 490], [300, 260]];
  return svgEl('svg', { class: 'auth-net', viewBox: '0 0 600 520', preserveAspectRatio: 'xMidYMid slice', 'aria-hidden': 'true' },
    svgEl('g', { class: 'net-lines' }, ...lines.map((d) => svgEl('path', { d }))),
    svgEl('g', { class: 'net-nodes' }, ...nodes.map(([cx, cy]) => svgEl('circle', { cx, cy, r: 3 }))));
}
function heroDemo() {
  return h('div', { class: 'auth-demo', 'aria-hidden': 'true' },
    h('div', { class: 'auth-demo-bar' }, h('i'), h('i'), h('i'), h('b', { text: 'Percakapan baru' })),
    h('div', { class: 'auth-demo-body' },
      h('div', { class: 'ad-msg user ad1', text: 'Ringkas laporan kuartal ini jadi 5 poin untuk direksi' }),
      h('div', { class: 'ad-think' },
        h('span', { class: 'ad2' }, h('span', { class: 'ad-bars' }, h('i'), h('i'), h('i')), 'Menganalisis dokumen…'),
        h('span', { class: 'ad3' }, icon('check'), ' Selesai · 5 poin')),
      h('div', { class: 'ad-msg ai' },
        h('p', { class: 'ad4' }, h('strong', { text: 'Ringkasan Q1' })),
        h('p', { class: 'ad5', text: '1. Pendapatan naik 18% · 2. Margin stabil · 3. Kas sehat …' }))));
}

function authShell(content) {
  const hero = h('aside', { class: 'auth-hero' },
    h('div', { class: 'auth-grid-bg', 'aria-hidden': 'true' }), h('div', { class: 'auth-scan', 'aria-hidden': 'true' }), heroNet(),
    h('a', { class: 'logo', href: '/', title: 'Beranda' }, brandMark(), appName()),
    h('div', { class: 'auth-hero-copy' },
      h('p', { class: 'auth-eyebrow' }, h('span', { class: 'ad-dot' }), 'Asisten AI · API kompatibel OpenAI'),
      h('h1', null, 'Asisten AI yang menyelesaikan ', h('span', { class: 'nowrap' }, 'pekerjaan.', h('span', { class: 'auth-caret', 'aria-hidden': 'true' }))),
      h('p', { class: 'lead', text: 'Tanya, analisis dokumen, riset bersumber, dan tulis kode dalam satu percakapan berbahasa Indonesia.' }),
      heroDemo()),
    h('div', { class: 'hero-features' },
      heroFeature('01', 'Analisis dokumen & OCR', 'PDF, Office, dan gambar, termasuk hasil scan.'),
      heroFeature('02', 'Riset bersumber', 'Jawaban dengan rujukan web yang bisa diperiksa.'),
      heroFeature('03', 'API untuk developer', 'Pakai di VS Code, OpenCode, dan aplikasi Anda.'),
      heroFeature('04', 'Keamanan berlapis', '2FA, kontrol sesi perangkat, dan audit log.')),
    h('div', { class: 'hero-foot' }, '© ' + new Date().getFullYear() + ' ' + appName() + ' · ',
      h('a', { href: '/syarat' }, 'Syarat'), ' · ', h('a', { href: '/privasi' }, 'Privasi'), ' · ', h('a', { href: '/docs/api' }, 'Panduan API'), ' · ', h('a', { href: '/status' }, 'Status')));
  const panel = h('main', { class: 'auth-panel' },
    h('div', { class: 'auth-panel-top' }, h('a', { class: 'auth-back', href: '/' }, icon('arrow-left'), 'Beranda'), themeToggleButton()),
    content);
  appRoot.replaceChildren(h('div', { class: 'auth-page' }, hero, panel));
}

function heroFeature(no, title, text) {
  return h('div', { class: 'hero-feature' }, h('span', { class: 'hero-no', text: no }), h('div', null, h('strong', { text: title }), h('span', { text })));
}

function authCardBase(title, subtitle) {
  return h('div', { class: 'auth-card' },
    h('a', { class: 'logo mobile-logo', href: '/' }, brandMark(), appName()),
    h('h2', { text: title }), h('p', { text: subtitle }));
}

/**
 * Anti-robot: honeypot tersembunyi + Cloudflare Turnstile (bila admin mengisi Site key).
 * Mengembalikan { node, payload(), reset() } untuk ditempel di form.
 */
let turnstileLoading = null;
function loadTurnstile() {
  if (window.turnstile) return Promise.resolve(window.turnstile);
  if (!turnstileLoading) {
    turnstileLoading = new Promise((resolve, reject) => {
      const s = document.createElement('script');
      s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
      s.async = true;
      s.onload = () => resolve(window.turnstile);
      s.onerror = () => { turnstileLoading = null; reject(Error('Verifikasi anti-robot gagal dimuat. Periksa koneksi lalu muat ulang halaman.')); };
      document.head.append(s);
    });
  }
  return turnstileLoading;
}
function botGuard(action) {
  const trap = h('input', { type: 'text', name: 'website', tabIndex: -1, autocomplete: 'off', 'aria-hidden': 'true' });
  const box = h('div', { class: 'captcha-box' });
  const node = h('div', { class: 'stack xs' }, h('div', { class: 'hp-field', 'aria-hidden': 'true' }, trap), box);
  let token = '';
  let widget = null;
  const key = state.app?.captcha_site_key;
  if (key) {
    box.append(h('small', { class: 'muted', text: 'Memuat verifikasi anti-robot…' }));
    loadTurnstile().then((ts) => {
      box.replaceChildren();
      widget = ts.render(box, { sitekey: key, action, language: 'id', callback: (t) => { token = t; }, 'expired-callback': () => { token = ''; }, 'error-callback': () => { token = ''; } });
    }).catch((error) => box.replaceChildren(callout('warning', 'robot', 'Verifikasi anti-robot', error.message)));
  }
  return {
    node,
    payload: () => {
      if (key && !token) throw Error('Selesaikan verifikasi anti-robot terlebih dahulu.');
      return { website: trap.value, ...(key ? { captcha: token } : {}) };
    },
    reset: () => { token = ''; if (widget !== null && window.turnstile) window.turnstile.reset(widget); },
  };
}

function showAuth(mode = 'login') {
  const registrationOpen = state.app?.registration_open !== false;
  if (mode === 'register' && !registrationOpen) mode = 'login';
  // Tab Masuk/Daftar mengikuti URL (/auth, /auth/daftar) agar bisa dibagikan & dibuka ulang. Halaman lain tidak diubah
  // (mis. sesi berakhir saat membuka percakapan: setelah masuk, pengguna kembali ke URL itu).
  if (mode !== 'forgot' && isAuthPath(normalizedPath())) {
    const target = mode === 'register' ? AUTH_PATHS.register : AUTH_PATHS.login;
    if (normalizedPath() !== target) history.replaceState(null, '', target + location.search + location.hash);
  }
  const cardEl = authCardBase(mode === 'register' ? 'Buat akun baru' : mode === 'forgot' ? 'Lupa kata sandi' : 'Selamat datang kembali',
    mode === 'register' ? 'Daftar gratis dan mulai percakapan pertama Anda.' : mode === 'forgot' ? 'Kami akan mengirim tautan reset satu kali ke email Anda.' : 'Masuk untuk melanjutkan percakapan Anda.');

  if (mode !== 'forgot') {
    const tabs = h('div', { class: 'tabs', role: 'tablist' },
      h('button', { type: 'button', role: 'tab', class: 'tab' + (mode === 'login' ? ' is-active' : ''), 'aria-selected': String(mode === 'login'), onclick: () => showAuth('login') }, icon('right-to-bracket'), 'Masuk'),
      registrationOpen ? h('button', { type: 'button', role: 'tab', class: 'tab' + (mode === 'register' ? ' is-active' : ''), 'aria-selected': String(mode === 'register'), onclick: () => showAuth('register') }, icon('user-plus'), 'Daftar') : null);
    cardEl.append(tabs);
    if (!registrationOpen) cardEl.append(callout('info', 'user-lock', 'Registrasi ditutup', 'Pendaftaran akun baru sedang tidak dibuka. Hubungi admin untuk mendapatkan akses.'));
  }

  const email = input('email', { autocomplete: 'email', placeholder: 'nama@perusahaan.com', required: true });
  const form = h('form', { class: 'form-grid', novalidate: true });

  if (mode === 'forgot') {
    const submit = btn('Kirim tautan reset', { icon: 'paper-plane', class: 'primary lg block', type: 'submit' });
    const note = h('div');
    const guard = botGuard('password_reset');
    form.append(field('Email', email), guard.node, note, submit,
      h('button', { type: 'button', class: 'link-btn', onclick: () => showAuth('login') }, '← Kembali ke halaman masuk'));
    mailStatus().then((status) => {
      if (status.status !== 'configured') {
        note.replaceChildren(callout('warning', 'envelope-circle-check', 'Layanan email belum dikonfigurasi', 'Reset mandiri belum dapat dikirim. Hubungi admin untuk reset kata sandi.'));
        submit.disabled = true;
      }
    });
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      runBusy(submit, async () => {
        if (!email.value.trim()) throw Error('Masukkan email Anda.');
        let result;
        try { result = await api('password_reset_request', { email: email.value.trim(), ...guard.payload() }); } finally { guard.reset(); }
        note.replaceChildren(callout('success', 'circle-check', 'Permintaan diterima', result.message || 'Jika email terdaftar, tautan reset telah dikirim.'));
      });
    });
    cardEl.append(form);
    return authShell(cardEl);
  }

  const pwWrap = passwordInput({ autocomplete: mode === 'register' ? 'new-password' : 'current-password', placeholder: 'Minimal ' + MIN_PASSWORD + ' karakter', required: true });
  const submit = btn(mode === 'register' ? 'Buat akun' : 'Masuk', { icon: mode === 'register' ? 'user-plus' : 'right-to-bracket', class: 'primary lg block', type: 'submit' });
  form.append(field('Email', email));
  if (mode === 'register') {
    form.append(field('Kata sandi', pwWrap, 'Gunakan minimal ' + MIN_PASSWORD + ' karakter; kombinasi huruf besar, angka, dan simbol lebih kuat.'), pwMeter(pwWrap.input));
    const consent = h('input', { type: 'checkbox', required: true });
    form.append(h('label', { class: 'row small muted' }, consent, h('span', null, 'Saya menyetujui ',
      h('a', { href: '/syarat', target: '_blank', rel: 'noopener' }, 'Syarat & Ketentuan'), ', ',
      h('a', { href: '/privasi', target: '_blank', rel: 'noopener' }, 'Kebijakan Privasi'), ', dan ',
      h('a', { href: '/refund', target: '_blank', rel: 'noopener' }, 'Kebijakan Refund'), '.')));
    form.consent = consent;
  } else {
    const forgot = h('button', { type: 'button', class: 'link-btn', onclick: () => showAuth('forgot') }, 'Lupa kata sandi?');
    form.append(field('Kata sandi', pwWrap), h('div', { class: 'auth-meta' }, h('span'), forgot));
  }
  const guard = botGuard(mode === 'register' ? 'register' : 'login');
  form.append(guard.node, submit);
  if (state.app?.google_login && (mode === 'login' || registrationOpen)) {
    form.append(h('div', { class: 'auth-divider' }, h('span', { text: 'atau' })),
      h('a', { class: 'btn lg block google-btn', href: '/auth/google' },
        h('img', { src: '/icons/google-g.svg', alt: '', width: 18, height: 18 }),
        h('span', { text: mode === 'register' ? 'Daftar dengan Google' : 'Masuk dengan Google' })));
  }
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(submit, async () => {
      if (!email.value.trim() || !pwWrap.input.value) throw Error('Email dan kata sandi wajib diisi.');
      if (mode === 'register') {
        if (pwWrap.input.value.length < MIN_PASSWORD) throw Error('Kata sandi minimal ' + MIN_PASSWORD + ' karakter.');
        if (!form.consent.checked) throw Error('Setujui ketentuan layanan untuk melanjutkan.');
        let reg;
        try { reg = await api('register', { email: email.value.trim(), password: pwWrap.input.value, ref: storedReferral(), ...guard.payload() }); } finally { guard.reset(); }
        if (reg.verification_required) return showVerifyPending(reg.email, true);
        toast('Akun berhasil dibuat. Selamat datang!', 'success');
        return start();
      }
      let result;
      try {
        result = await api('login', { email: email.value.trim(), password: pwWrap.input.value, ...guard.payload() });
      } catch (error) {
        if (error.data?.code === 'email_unverified') return showVerifyPending(error.data.email || email.value.trim(), false);
        throw error;
      } finally { guard.reset(); }
      if (result.two_factor_required) return showTwoFactor();
      await start();
    });
  });
  cardEl.append(form, h('div', { class: 'auth-foot' }, icon('lock'), 'Koneksi terenkripsi · sesi dilindungi CSRF & cookie aman'));
  authShell(cardEl);
  requestAnimationFrame(() => email.focus());
}

function showTwoFactor() {
  const cardEl = authCardBase('Verifikasi dua langkah', 'Masukkan 6 digit kode dari aplikasi Authenticator, atau salah satu recovery code.');
  const code = input('text', { autocomplete: 'one-time-code', inputMode: 'numeric', class: 'code-input', placeholder: '000000', maxLength: 32 });
  const submit = btn('Verifikasi', { icon: 'shield-halved', class: 'primary lg block', type: 'submit' });
  const form = h('form', { class: 'form-grid' }, field('Kode verifikasi', code), submit,
    h('button', { type: 'button', class: 'link-btn', onclick: () => showAuth('login') }, '← Gunakan akun lain'));
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(submit, async () => {
      await api('totp_challenge', { code: code.value.trim() });
      await start();
    });
  });
  cardEl.append(form);
  authShell(cardEl);
  requestAnimationFrame(() => code.focus());
}

/** Pendaftaran manual: akun aktif setelah tautan verifikasi di email dibuka. */
function showVerifyPending(email, justRegistered) {
  const cardEl = authCardBase(justRegistered ? 'Cek email Anda' : 'Verifikasi email dulu',
    'Kami mengirim tautan verifikasi ke ' + email + '. Buka tautan itu untuk mengaktifkan akun, lalu masuk.');
  const resend = btn('Kirim ulang tautan', { icon: 'paper-plane', class: 'block', onClick: async () => {
    const r = await api('email_verify_resend', { email });
    toast(r.message, 'success');
    resend.disabled = true;
    setTimeout(() => { resend.disabled = false; }, 60000);
  } });
  cardEl.append(
    h('div', { class: 'verify-pending' }, icon('envelope-open-text'), h('strong', { text: email })),
    callout('info', 'circle-info', null, 'Tidak menerima email? Periksa folder spam/promosi. Tautan berlaku terbatas; kirim ulang bila kedaluwarsa. Daftar dengan Google tidak memerlukan verifikasi.'),
    resend,
    btn('Kembali ke halaman masuk', { icon: 'arrow-left', class: 'ghost block', onClick: () => showAuth('login') }));
  authShell(cardEl);
}

function showEmailToken(kind, token) {
  if (kind === 'verify') {
    const cardEl = authCardBase('Verifikasi email', 'Konfirmasi tautan verifikasi satu kali untuk akun Anda.');
    cardEl.append(btn('Verifikasi email sekarang', {
      icon: 'envelope-circle-check', class: 'primary lg block', onClick: async () => {
        await api('email_verify', { token });
        history.replaceState(null, '', location.pathname);
        toast('Email berhasil diverifikasi. Akun Anda aktif — silakan masuk.', 'success');
        start();
      },
    }));
    return authShell(cardEl);
  }
  const cardEl = authCardBase('Atur kata sandi baru', 'Tautan ini hanya berlaku satu kali. Semua sesi lama akan dibatalkan.');
  const pw = passwordInput({ autocomplete: 'new-password', placeholder: 'Minimal ' + MIN_PASSWORD + ' karakter' });
  const confirm = passwordInput({ autocomplete: 'new-password' });
  const submit = btn('Simpan kata sandi', { icon: 'key', class: 'primary lg block', type: 'submit' });
  const form = h('form', { class: 'form-grid' }, field('Kata sandi baru', pw), pwMeter(pw.input), field('Ulangi kata sandi', confirm), submit);
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(submit, async () => {
      if (pw.input.value.length < MIN_PASSWORD) throw Error('Kata sandi minimal ' + MIN_PASSWORD + ' karakter.');
      if (pw.input.value !== confirm.input.value) throw Error('Konfirmasi kata sandi tidak sama.');
      await api('password_reset', { token, new_password: pw.input.value });
      history.replaceState(null, '', location.pathname);
      toast('Kata sandi berhasil direset. Silakan masuk.', 'success');
      start();
    });
  });
  cardEl.append(form);
  authShell(cardEl);
}

async function logout() {
  try { await api('logout'); } catch { /* sesi mungkin sudah habis */ }
  state.user = null;
  state.adminData = null;
  chatUI = null;
  adminUI = null;
  history.replaceState(null, '', '/');
  await start();
}
