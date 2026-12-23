/* ---------------------------------------------------------------- boot & router */

function bootScreen() {
  appRoot.replaceChildren(h('div', { class: 'boot' }, h('div', { class: 'boot-inner' }, h('div', { class: 'spinner' }), h('span', { text: 'Memuat…' }))));
}

function fatalScreen(error, retry) {
  appRoot.replaceChildren(h('div', { class: 'fatal' }, h('div', { class: 'card card-pad stack' },
    emptyState('plug-circle-exclamation', 'Gagal memuat', error.message),
    h('div', null, btn('Coba lagi', { icon: 'rotate-right', class: 'primary', onClick: retry })))));
}

async function renderRoute() {
  closeMenu();
  const adminPage = adminPageFromUrl();
  const path = normalizedPath();
  if (!state.user) return showAuth(path === AUTH_PATHS.register ? 'register' : 'login');
  if (isAuthPath(path)) history.replaceState(null, '', '/');
  if (state.user.profile_required) return showProfileGate();
  if (adminPage) {
    if (!state.user.staff) return navigate('/', true);
    chatUI = null;
    return showAdmin(adminPage);
  }
  adminUI = null;
  const view = viewFromUrl();
  if (view === 'akun') { chatUI = null; return showAccountPage(); }
  if (view === 'workspace') { chatUI = null; return showWorkspacePage(); }
  if (view === 'api') { chatUI = null; return showApiPage(); }
  if (view === 'toko') { chatUI = null; return showStorePage(); }
  if (view === 'dasbor') { chatUI = null; return showDashboardPage(); }
  if (view === 'bantuan') { chatUI = null; return showSupportPage(); }
  if (view === 'referral') { chatUI = null; return showReferralPage(); }
  if (view === 'berkas') { chatUI = null; return showFilesPage(); }
  return showChat();
}

async function start() {
  captureReferral();
  bootScreen();
  const session = await api('session');
  state.csrf = session.csrf;
  state.user = session.user;
  state.app = session.app || null;
  const hash = new URL(location.href).hash;
  const verify = hash.match(/^#verify=([a-f0-9]{64})$/);
  const reset = hash.match(/^#reset=([a-f0-9]{64})$/);
  cookieConsent();
  if (!state.user && verify) return showEmailToken('verify', verify[1]);
  if (!state.user && reset) return showEmailToken('reset', reset[1]);
  // Hasil kembali dari login Google (/auth/google/callback).
  const googleError = hash.match(/^#google_error=([^&]{1,400})$/);
  if (googleError || /^#google=2fa$/.test(hash) || hash === '#welcome') history.replaceState(null, '', location.pathname + location.search);
  if (!state.user && /^#google=2fa$/.test(hash)) return showTwoFactor();
  if (hash === '#welcome' && state.user) toast('Akun berhasil dibuat dengan Google. Selamat datang!', 'success');
  if (googleError && !state.user) {
    let message = 'Login Google gagal.';
    try { message = decodeURIComponent(googleError[1]); } catch { /* biarkan pesan umum */ }
    await renderRoute();
    toast(message, 'error');
    return;
  }
  await renderRoute();
  cookieConsent();
}

window.addEventListener('popstate', () => {
  if (!state.user) { if (isAuthPath(normalizedPath())) showAuth(normalizedPath() === AUTH_PATHS.register ? 'register' : 'login'); return; }
  renderRoute().catch((error) => fatalScreen(error, () => navigate('/', true)));
});

// Sesi kedaluwarsa (401) dari aksi mana pun → kembali ke halaman masuk.
window.addEventListener('unhandledrejection', (event) => {
  if (event.reason?.status === 401) { state.user = null; showAuth('login'); toast('Sesi berakhir. Silakan masuk kembali.', 'warning'); }
});

// Pintasan: Ctrl/Cmd+K → fokus pencarian percakapan, Ctrl/Cmd+Shift+O → percakapan baru
document.addEventListener('keydown', (event) => {
  const mod = event.ctrlKey || event.metaKey;
  if (mod && event.key.toLowerCase() === 'k') {
    const search = document.querySelector('.sidebar-search input');
    if (search) { event.preventDefault(); search.focus(); }
  }
  if (mod && event.shiftKey && event.key.toLowerCase() === 'o' && document.querySelector('.chat-layout')) {
    event.preventDefault();
    document.querySelector('.new-chat')?.click();
  }
});

start().catch((error) => fatalScreen(error, start));
