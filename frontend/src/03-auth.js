/* ---------------------------------------------------------------- auth screens */

function authShell(content) {
  const hero = h('aside', { class: 'auth-hero' },
    h('a', { class: 'logo', href: '/', title: 'Beranda' }, h('span', { class: 'logo-mark' }, icon('wand-magic-sparkles')), appName()),
    h('div', null,
      h('h1', { text: 'Asisten AI untuk tim Anda — aman, terukur, siap kerja.' }),
      h('p', { class: 'lead', text: 'Ajukan pertanyaan, analisis dokumen, dan hasilkan file kerja dalam satu percakapan.' })),
    h('div', { class: 'hero-features' },
      heroFeature('file-circle-check', 'Analisis dokumen & OCR', 'PDF, Office, dan gambar — termasuk PDF hasil scan, Bahasa Indonesia & Inggris.'),
      heroFeature('wand-magic-sparkles', 'Skill AI spesialis', 'UI frontend, presentasi, Office, riset web, gambar, backend, dan analisis file.'),
      heroFeature('file-export', 'Hasilkan file siap pakai', 'Buat TXT, PDF, DOCX, XLSX, PPTX, atau HTML langsung dari chat.'),
      heroFeature('shield-halved', 'Keamanan berlapis', 'Enkripsi kunci provider, 2FA Authenticator, dan kontrol sesi perangkat.')),
    h('div', { class: 'hero-foot', text: '© ' + new Date().getFullYear() + ' ' + appName() + ' · Data Anda privat dan hanya dapat diakses pemiliknya.' }));
  const panel = h('main', { class: 'auth-panel' }, themeToggleButton(), content);
  appRoot.replaceChildren(h('div', { class: 'auth-page' }, hero, panel));
}

function heroFeature(iconName, title, text) {
  return h('div', { class: 'hero-feature' }, icon(iconName), h('div', null, h('strong', { text: title }), h('span', { text })));
}

function authCardBase(title, subtitle) {
  return h('div', { class: 'auth-card' },
    h('div', { class: 'logo mobile-logo' }, h('span', { class: 'logo-mark' }, icon('wand-magic-sparkles')), appName()),
    h('h2', { text: title }), h('p', { text: subtitle }));
}

function showAuth(mode = 'login') {
  const registrationOpen = state.app?.registration_open !== false;
  if (mode === 'register' && !registrationOpen) mode = 'login';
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
    form.append(field('Email', email), note, submit,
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
        const result = await api('password_reset_request', { email: email.value.trim() });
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
    form.append(h('label', { class: 'row small muted' }, consent, h('span', { text: 'Saya menyetujui ketentuan layanan dan kebijakan privasi.' })));
    form.consent = consent;
  } else {
    const forgot = h('button', { type: 'button', class: 'link-btn', onclick: () => showAuth('forgot') }, 'Lupa kata sandi?');
    form.append(field('Kata sandi', pwWrap), h('div', { class: 'auth-meta' }, h('span'), forgot));
  }
  form.append(submit);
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
        await api('register', { email: email.value.trim(), password: pwWrap.input.value });
        toast('Akun berhasil dibuat. Selamat datang!', 'success');
        return start();
      }
      const result = await api('login', { email: email.value.trim(), password: pwWrap.input.value });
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

function showEmailToken(kind, token) {
  if (kind === 'verify') {
    const cardEl = authCardBase('Verifikasi email', 'Konfirmasi tautan verifikasi satu kali untuk akun Anda.');
    cardEl.append(btn('Verifikasi email sekarang', {
      icon: 'envelope-circle-check', class: 'primary lg block', onClick: async () => {
        await api('email_verify', { token });
        history.replaceState(null, '', location.pathname);
        toast('Email berhasil diverifikasi.', 'success');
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
