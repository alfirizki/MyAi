/* ---------------------------------------------------------------- boot & router */

function bootScreen() {
  appRoot.replaceChildren(h('div', { class: 'boot' }, h('div', { class: 'boot-inner' }, h('div', { class: 'spinner' }), h('span', { text: 'Memuat Chat AI…' }))));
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
  if (!state.user) return showAuth(path === '/daftar' ? 'register' : 'login');
  if (path === '/masuk' || path === '/daftar') history.replaceState(null, '', '/');
  if (adminPage) {
    if (state.user.role !== 'admin') return navigate('/', true);
    chatUI = null;
    return showAdmin(adminPage);
  }
  adminUI = null;
  const view = viewFromUrl();
  if (view === 'akun') { chatUI = null; return showAccountPage(); }
  if (view === 'workspace') { chatUI = null; return showWorkspacePage(); }
  return showChat();
}

async function start() {
  bootScreen();
  const session = await api('session');
  state.csrf = session.csrf;
  state.user = session.user;
  state.app = session.app || null;
  const hash = new URL(location.href).hash;
  const verify = hash.match(/^#verify=([a-f0-9]{64})$/);
  const reset = hash.match(/^#reset=([a-f0-9]{64})$/);
  if (!state.user && verify) return showEmailToken('verify', verify[1]);
  if (!state.user && reset) return showEmailToken('reset', reset[1]);
  await renderRoute();
}

window.addEventListener('popstate', () => {
  if (!state.user) { if (['/masuk', '/daftar'].includes(normalizedPath())) showAuth(normalizedPath() === '/daftar' ? 'register' : 'login'); return; }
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
