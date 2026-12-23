/* ---------------------------------------------------------------- admin */

let adminUI = null;

const ADMIN_PAGES = [
  { group: 'Ikhtisar' },
  { page: 'overview', label: 'Ringkasan', icon: 'chart-pie', desc: 'Kondisi layanan, pemakaian, dan kesiapan produksi.' },
  { group: 'Kelola' },
  { page: 'users', label: 'Pengguna & kuota', icon: 'users', desc: 'Akses, peran, dan batas token bulanan per pengguna.' },
  { page: 'providers', label: 'Provider', icon: 'server', desc: 'Endpoint OpenAI-compatible dan kunci API terenkripsi.' },
  { page: 'models', label: 'Model', icon: 'microchip', desc: 'Aktifkan model katalog dan tetapkan model utama.' },
  { page: 'api', label: 'API key', icon: 'key', desc: 'Layanan API OpenAI-compatible (/v1): kunci pelanggan, pemakaian, dan pencabutan.' },
  { page: 'skills', label: 'Skill AI', icon: 'wand-magic-sparkles', desc: 'Mode khusus: instruksi sistem, format keluaran, dan kapabilitas (gambar, riset web).' },
  { group: 'Analitik & bisnis' },
  { page: 'report', label: 'Laporan token', icon: 'chart-column', desc: 'Pemakaian token aktual per pengguna, provider, dan model (WIB).' },
  { page: 'store', label: 'Toko', icon: 'store', desc: 'Katalog paket token, penjualan bulan ini, dan saldo token tambahan per workspace.' },
  { page: 'announcements', label: 'Pengumuman', icon: 'bullhorn', desc: 'Pesan siaran ke pengguna: banner di aplikasi, pusat notifikasi, dan email opsional. Bisa dijadwalkan dan ditargetkan per paket.' },
  { page: 'tickets', label: 'Tiket bantuan', icon: 'life-ring', desc: 'Pertanyaan & keluhan pelanggan: balas, tutup, dan lacak status.' },
  { page: 'payments', label: 'Pembayaran', icon: 'qrcode', desc: 'Verifikasi bukti bayar QRIS / transfer bank lalu aktifkan paket pelanggan.' },
  { page: 'billing', label: 'Billing', icon: 'credit-card', desc: 'Paket, langganan workspace, invoice, dan event pembayaran.' },
  { group: 'Operasi' },
  { page: 'audit', label: 'Audit & operasi', icon: 'clipboard-list', desc: 'Health, backup & uji restore, verifikasi, metrics, migrasi, dan audit log admin.' },
  { page: 'content', label: 'Audit konten', icon: 'user-shield', desc: 'Isi chat & prompt API per pengguna dan keseluruhan, penanda indikasi kejahatan siber, arsip yang dihapus, dan ekspor bukti. Setiap akses tercatat.' },
  { page: 'update', label: 'Pembaruan', icon: 'cloud-arrow-down', desc: 'Versi baru dari GitHub: daftar perubahan, update sekali klik dengan backup database dan rollback.' },
  { page: 'emails', label: 'Template email', icon: 'envelope-open-text', desc: 'Subjek dan isi email otomatis (verifikasi, reset sandi, undangan, pembayaran, tiket, pengumuman) dengan pratinjau dan uji kirim.' },
  { page: 'system', label: 'Pengaturan sistem', icon: 'sliders', desc: 'Email SMTP, pembayaran, riset web, gambar, alert, metrics, dan registrasi.' },
  { page: 'account', label: 'Pengaturan akun', icon: 'user-gear', desc: 'Profil, keamanan, dan sesi akun admin Anda.' },
];

async function adminData(force = false) {
  if (!state.adminData || force) state.adminData = await api('admin_list');
  return state.adminData;
}

/** Halaman yang boleh dibuka pengguna ini (null = semua, untuk administrator). */
function adminAllowed(page) {
  const pages = state.user?.staff_pages;
  return state.user?.role === 'admin' || page === 'overview' || (Array.isArray(pages) && pages.includes(page));
}

/** Daftar menu sesuai peran; judul grup hanya tampil bila ada halaman yang boleh dibuka di bawahnya. */
function visibleAdminPages() {
  const out = [];
  let group = null;
  for (const item of ADMIN_PAGES) {
    if (item.group) { group = item; continue; }
    if (!adminAllowed(item.page)) continue;
    if (group) { out.push(group); group = null; }
    out.push(item);
  }
  return out;
}

/** Beranda dashboard untuk staf (bukan administrator). */
async function staffHome() {
  const d = await api('admin_staff_home');
  const tiles = [];
  if (d.tickets_open !== undefined) tiles.push(['Tiket terbuka', fmtNum(d.tickets_open), 'life-ring', 'tickets']);
  if (d.payments_pending !== undefined) tiles.push(['Bukti bayar menunggu', fmtNum(d.payments_pending), 'qrcode', 'payments']);
  if (d.flags_open !== undefined) tiles.push(['Penanda konten terbuka', fmtNum(d.flags_open), 'user-shield', 'content']);
  return [
    callout('info', 'id-badge', 'Anda masuk sebagai ' + d.role_label, 'Menu di samping hanya menampilkan bagian yang sesuai peran Anda. Hubungi administrator bila butuh akses lain.'),
    h('div', { class: 'grid cols-3' }, tiles.map(([label, value, ic, page]) => {
      const tile = kpi(label, value, 'Buka', ic);
      tile.classList.add('is-link');
      tile.addEventListener('click', () => navigate(adminPath(page)));
      return tile;
    })),
  ];
}

async function showAdmin(page) {
  if (!state.user?.staff) return navigate('/', true);
  if (!adminAllowed(page)) return navigate('/dashboard', true);
  if (!adminUI || !adminUI.root.isConnected) adminUI = mountAdmin();
  await adminUI.show(page);
}

function mountAdmin() {
  const nav = h('aside', { class: 'admin-nav', id: 'admin-nav' });
  const crumb = h('div', { class: 'crumb' });
  const content = h('div', { class: 'admin-content' });
  const menuToggle = iconBtn('bars', 'Buka menu', () => setNav(true), 'menu-toggle');
  const top = h('header', { class: 'admin-top' }, menuToggle, crumb, h('div', { class: 'spacer' }),
    btn('Buka chat', { icon: 'comments', class: 'sm', onClick: () => navigate('/') }), themeToggleButton());
  const backdrop = h('button', { type: 'button', class: 'backdrop', 'aria-label': 'Tutup menu', onclick: () => setNav(false) });
  const root = h('div', { class: 'admin-layout' }, nav, backdrop, h('div', { class: 'admin-main' }, top, h('main', null, content)));
  appRoot.replaceChildren(root);
  function setNav(open) { root.classList.toggle('is-nav-open', open); }

  let current = null;
  function renderNav() {
    const data = state.adminData;
    const counts = data && !data.limited ? { users: data.users.length, providers: data.providers.length, models: data.models.filter((m) => Number(m.active)).length + '/' + data.models.length } : {};
    const upd = state.updateStatus;
    if (state.ticketsOpen) counts.tickets = String(state.ticketsOpen);
    if (upd?.available) counts.update = upd.check?.behind ? String(upd.check.behind) : 'baru';
    nav.replaceChildren(
      h('div', { class: 'logo' }, h('span', { class: 'logo-mark' }, icon('wand-magic-sparkles')), h('div', null, appName(), h('small', { text: (state.user.role === 'admin' ? 'Pusat kendali admin' : 'Dashboard staf') + (appVersion() ? ' · ' + appVersion() : '') }))),
      ...visibleAdminPages().map((item) => item.group ? h('div', { class: 'nav-group', text: item.group }) :
        h('button', {
          type: 'button', class: 'nav-link' + (item.page === current ? ' is-active' : ''), 'aria-current': item.page === current ? 'page' : null,
          onclick: () => { setNav(false); navigate(adminPath(item.page)); },
        }, icon(item.icon), item.label, counts[item.page] !== undefined ? h('span', { class: 'nav-count' + (item.page === 'update' ? ' is-alert' : ''), text: String(counts[item.page]) }) : null)),
      h('div', { class: 'nav-bottom' },
        h('div', { class: 'user-chip' }, selfAvatar('sm'), h('span', { class: 'uc-text' }, h('strong', { text: state.user.email }), h('small', { text: state.user.role_label || 'Administrator' }))),
        btn('Keluar', { icon: 'right-from-bracket', class: 'ghost block', onClick: logout })));
  }

  async function show(page) {
    current = page;
    const meta = ADMIN_PAGES.find((item) => item.page === page) || ADMIN_PAGES[1];
    crumb.replaceChildren(h('span', { text: 'Admin' }), icon('chevron-right'), h('strong', { text: meta.label }));
    document.title = meta.label + ' · Admin · ' + appName();
    renderNav();
    content.replaceChildren(h('div', { class: 'section-title' }, h('div', null, h('h2', { text: meta.label }), h('p', { text: meta.desc }))), skeletonRows(6));
    const renderers = { overview: adminOverview, users: adminUsers, report: adminReport, providers: adminProviders, models: adminModels, billing: adminBilling, payments: adminPayments, audit: adminAudit, account: adminAccount, system: adminSystem, skills: adminSkills, api: adminApiKeys, update: adminUpdate, store: adminStore, tickets: adminTickets, content: adminContentAudit, announcements: adminAnnouncementsPage, emails: adminEmailTemplatesPage };
    if (state.user.role !== 'admin') renderers.overview = staffHome;
    try {
      await adminData();
      renderNav();
      const head = h('div', { class: 'section-title' }, h('div', null, h('h2', { text: meta.label }), h('p', { text: meta.desc })));
      const ctx = { head, reload: () => show(page), content };
      const nodes = await renderers[page](ctx);
      if (current !== page) return;
      if (page === 'account') return; // dirender langsung ke content
      content.replaceChildren(head, ...[nodes].flat().filter(Boolean));
      refreshUpdateNotice();
    } catch (error) {
      if (current !== page) return;
      content.replaceChildren(callout('danger', 'circle-exclamation', 'Gagal memuat halaman', error.message), h('div', null, btn('Coba lagi', { icon: 'rotate-right', onClick: () => show(page) })));
    }
  }
  /** Badge nav + banner "Pembaruan tersedia" di atas halaman admin (kecuali halaman Pembaruan). */
  function refreshUpdateNotice() {
    renderNav();
    content.querySelector(':scope > .update-banner')?.remove();
    const s = state.updateStatus;
    if (!s?.available || current === 'update' || s.job?.status === 'running') return;
    const head = content.querySelector(':scope > .section-title');
    if (head && !content.querySelector('.skeleton')) head.after(updateBanner(s));
  }
  if (state.user.role === 'admin') refreshUpdateStatus(true);
  return { root, show, refreshUpdateNotice };
}

/* ---------- helpers */
function kpi(label, value, sub, iconName, tone = '') {
  return h('article', { class: 'card kpi' },
    h('div', { class: 'kpi-top' }, h('span', { text: label }), h('span', { class: 'kpi-icon ' + tone }, icon(iconName))),
    h('strong', { text: value }), sub ? h('small', { text: sub }) : null);
}
function healthTile(name, status, sub) {
  const s = String(status || 'unknown').toLowerCase();
  const tone = ['ok', 'healthy', 'up', 'valid', 'applied'].includes(s) ? 'ok' : ['degraded', 'warn', 'warning', 'unknown', 'unknown_applied'].includes(s) ? 'warn' : 'bad';
  const labels = { db: 'Database', storage: 'Penyimpanan', ocr: 'OCR', provider: 'Provider AI', mail: 'Email', queue: 'Antrian' };
  return h('div', { class: 'health ' + tone }, h('span', { class: 'dot', 'aria-hidden': 'true' }),
    h('div', { class: 'h-text' }, h('strong', { text: labels[name] || name }), h('small', { text: (tone === 'ok' ? 'Normal' : ({ warn: 'Perlu perhatian', warning: 'Perlu perhatian', degraded: 'Menurun', unknown: 'Belum dicek', unknown_applied: 'Tidak dikenal', error: 'Gangguan', down: 'Mati' }[s] || s)) + (sub ? ' · ' + sub : '') })));
}
function stackedBars(rows, labelKey) {
  const max = Math.max(1, ...rows.map((r) => Number(r.total_tokens) || 0));
  return h('div', { class: 'bars' }, rows.map((r) => {
    const prompt = h('i', { class: 'prompt' });
    const output = h('i', { class: 'output' });
    prompt.style.width = ((Number(r.prompt_tokens) || 0) / max * 100) + '%';
    output.style.width = ((Number(r.completion_tokens) || 0) / max * 100) + '%';
    return h('div', { class: 'bar-row' }, h('span', { class: 'bar-label', title: r[labelKey], text: r[labelKey] }),
      h('div', { class: 'bar-track', title: 'Prompt ' + fmtNum(r.prompt_tokens) + ' · Output ' + fmtNum(r.completion_tokens) }, prompt, output),
      h('span', { class: 'bar-value', text: fmtCompact(r.total_tokens) }));
  }));
}
function legend() {
  return h('div', { class: 'legend' }, h('span', null, h('i'), 'Prompt'), h('span', null, h('i', { class: 'output' }), 'Output'));
}
function groupRows(rows, key, labelFn) {
  const map = new Map();
  for (const row of rows) {
    const id = row[key];
    if (!map.has(id)) map.set(id, { label: labelFn(row), requests: 0, prompt_tokens: 0, completion_tokens: 0, total_tokens: 0 });
    const agg = map.get(id);
    agg.requests += Number(row.requests) || 0;
    agg.prompt_tokens += Number(row.prompt_tokens) || 0;
    agg.completion_tokens += Number(row.completion_tokens) || 0;
    agg.total_tokens += Number(row.total_tokens) || 0;
  }
  return [...map.values()].sort((a, b) => b.total_tokens - a.total_tokens);
}
const currentMonth = () => new Date(Date.now() + 7 * 3600e3).toISOString().slice(0, 7); // bulan WIB

/* ---------- overview */
async function adminOverview() {
  const data = state.adminData;
  const [report, health, mail, billing, lifecycle, audit] = await Promise.allSettled([
    api('token_report', { month: currentMonth() }), api('admin_health'), mailStatus(true), api('billing_status'), api('admin_backup_migration_status'), api('admin_audit', {}),
  ]);
  const val = (p) => (p.status === 'fulfilled' ? p.value : null);
  const rows = val(report)?.rows || [];
  const totalTokens = rows.reduce((s, r) => s + (Number(r.total_tokens) || 0), 0);
  const totalReq = rows.reduce((s, r) => s + (Number(r.requests) || 0), 0);
  const activeUsers = data.users.filter((u) => Number(u.active)).length;
  const activeModels = data.models.filter((m) => Number(m.active)).length;
  const defaultModel = data.models.find((m) => Number(m.is_default));
  const activeProviders = data.providers.filter((p) => Number(p.active)).length;
  const hv = val(health);

  const healthBlock = hv ? h('div', { class: 'stack' },
    h('div', { class: 'health-grid' }, Object.entries(hv.components || {}).map(([name, s]) => healthTile(name, s.status, s.checked_at ? relTime(s.checked_at) : ''))),
    (hv.alerts || []).length ? h('div', { class: 'stack' }, hv.alerts.map((a) => callout('warning', 'bell', null, typeof a === 'string' ? a : (a.message || JSON.stringify(a))))) : null,
    Number(hv.stale_inflight) > 0 ? callout('warning', 'lock', 'Ada ' + hv.stale_inflight + ' kunci kuota stale', 'Rekonsiliasi di halaman Audit & operasi agar pengguna tidak terblokir.') : null)
    : callout('danger', 'heart-crack', 'Health tidak tersedia', health.reason?.message);

  const byUser = groupRows(rows, 'user_id', (r) => r.email || 'User #' + r.user_id).slice(0, 6);
  const auditRows = (val(audit)?.rows || []).slice(0, 6);
  const usage = card('Pemakaian token bulan ini', 'Per pengguna · ' + currentMonth() + ' WIB', rows.length ? h('div', { class: 'stack' }, legend(), stackedBars(byUser, 'label')) : emptyState('chart-column', 'Belum ada pemakaian bulan ini', null),
    btn('Laporan lengkap', { class: 'sm ghost', icon: 'arrow-right', onClick: () => navigate('/dashboard/laporan-token') }));
  const activity = card('Aktivitas admin terbaru', 'Dari audit log immutable', auditRows.length ? h('div', { class: 'timeline' }, auditRows.map((r) =>
    h('div', { class: 'tl-item ok' }, h('span', { class: 'tl-dot' }), h('div', { class: 'tl-text' }, h('span', null, h('strong', { text: r.action.replace(/_/g, ' ') }), ' · ', (r.target_type || '-') + (r.target_id ? ' #' + r.target_id : '')),
      h('small', { text: 'Actor #' + (r.actor_user_id ?? '-') + ' · ' + relTime(r.created_at) }))))) : emptyState('clipboard', 'Belum ada aktivitas', null),
    btn('Lihat audit', { class: 'sm ghost', icon: 'arrow-right', onClick: () => navigate('/dashboard/audit') }));

  return [
    h('div', { class: 'kpis' },
      kpi('Pengguna aktif', fmtNum(activeUsers), data.users.length + ' akun terdaftar', 'users'),
      kpi('Token bulan ini', fmtCompact(totalTokens), fmtNum(totalReq) + ' request · ' + currentMonth(), 'coins', 'blue'),
      kpi('Model aktif', activeModels + ' / ' + data.models.length, defaultModel ? 'Utama: ' + defaultModel.name : 'Belum ada model utama', 'microchip', 'green'),
      kpi('Provider aktif', activeProviders + ' / ' + data.providers.length, data.providers.map((p) => p.name).join(', ') || 'Belum ada provider', 'server', 'amber')),
    !defaultModel ? callout('danger', 'triangle-exclamation', 'Model utama belum ditetapkan', 'Pengguna tidak dapat memulai percakapan sampai admin menetapkan model utama di halaman Model.') : null,
    card('Kesehatan layanan', hv ? 'Schema v' + hv.schema_version + ' · status provider terakhir tanpa panggilan baru' : null, healthBlock),
    h('div', { class: 'grid cols-2' }, usage, activity),
    await metricsCard(),
    (await serverReadiness()) || readinessBoard({ mail: val(mail), billing: val(billing), lifecycle: val(lifecycle), health: hv }),
  ];
}

/** Papan kesiapan produksi berdasarkan audit layanan + status live. */
function readinessBoard({ mail, billing, lifecycle, health }) {
  const mailOk = mail?.status === 'configured';
  const gatewayOk = billing && billing.gateway_status !== 'not-configured' && billing.checkout_enabled;
  const backups = lifecycle?.backup?.count || 0;
  const migBad = (lifecycle?.migration || []).filter((m) => m.state === 'checksum_mismatch' || m.check === false).length;
  const stale = Number(health?.stale_inflight) || 0;
  const S = (status, label, note) => ({ status, label, note });
  const cols = [
    ['P1 · Sebelum komersial', 'rocket', [
      S(stale ? 'partial' : 'done', 'Rekonsiliasi lock kuota stale', stale ? stale + ' lock stale menunggu rekonsiliasi' : 'Inspect & reconcile tersedia, 0 stale'),
      S('partial', 'Verifikasi end-to-end produksi', 'Login, chat, OCR, upload, unduh semua format, & mobile perlu diuji ulang'),
      S(backups ? 'done' : 'todo', 'Backup & restore teruji', backups + ' backup valid · restore via CLI'),
      S('done', 'Audit log admin', 'Immutable, dengan correlation ID'),
      S(health?.alerts ? 'partial' : 'todo', 'Observability & alerting', 'Health & alert dasar; metrics/tracing belum'),
      S(gatewayOk ? 'done' : 'partial', 'Billing & subscription', gatewayOk ? 'Gateway aktif' : 'Paket & entitlement ada; gateway belum dikonfigurasi'),
      S('todo', 'Redis / shared rate limit', 'Diperlukan bila lebih dari satu server'),
    ]],
    ['P2 · Penguatan layanan', 'shield-halved', [
      S(mailOk ? 'done' : 'partial', 'Verifikasi email', mailOk ? 'Email aktif' : 'Alur ada; SMTP belum dikonfigurasi'),
      S(mailOk ? 'done' : 'partial', 'Reset kata sandi via email', mailOk ? 'Email aktif' : 'Menunggu SMTP'),
      S('done', '2FA Authenticator', 'TOTP + recovery code'),
      S('done', 'Manajemen sesi & perangkat', 'Cabut per sesi / semua'),
      S('done', 'Workspace / multi-tenant', 'Role owner/admin/member, undangan'),
      S('partial', 'Ekspor & hapus data', 'UI siap; endpoint server perlu dikonfirmasi'),
      S(migBad ? 'partial' : 'done', 'Migration versioning', (lifecycle?.migration || []).length + ' migrasi tercatat' + (migBad ? ', ' + migBad + ' bermasalah' : '')),
      S('todo', 'Streaming token', 'Jawaban masih dikirim utuh'),
    ]],
    ['P3 · Peningkatan kualitas', 'wand-magic-sparkles', [
      S('done', 'Pencarian riwayat percakapan', 'Pencarian instan di sidebar'),
      S('partial', 'Pin, rename, arsip percakapan', 'UI siap; kolom DB tersedia'),
      S('partial', 'Bagikan percakapan (token aman)', 'UI siap; snapshot share di schema'),
      S('partial', 'Preview file sebelum unduh', 'Kartu dokumen + ikon format'),
      S('done', 'Markdown, tema gelap, drag & drop', 'UI baru'),
      S('todo', 'PWA & notifikasi', null),
      S('todo', 'Aplikasi mobile', 'UI sudah responsif'),
    ]],
  ];
  const all = cols.flatMap((c) => c[2]);
  const score = Math.round((all.filter((i) => i.status === 'done').length + all.filter((i) => i.status === 'partial').length * 0.5) / all.length * 100);
  const meter = h('div', { class: 'meter lg' }, h('i'));
  meter.firstChild.style.width = score + '%';
  return card('Kesiapan produksi', 'Berdasarkan hasil audit layanan, diperbarui dengan status live server.',
    h('div', { class: 'stack lg' },
      h('div', { class: 'progress-ring' }, h('strong', { text: score + '%' }), h('div', { class: 'spacer stack' }, meter, h('div', { class: 'legend' },
        h('span', null, icon('circle-check'), ' Tersedia'), h('span', null, icon('circle-half-stroke'), ' Sebagian'), h('span', null, icon('circle'), ' Belum')))),
      h('div', { class: 'readiness' }, cols.map(([title, ic, items]) => h('div', { class: 'ready-col' }, h('h3', null, icon(ic), title),
        h('ul', { class: 'ready-list' }, items.map((i) => h('li', { class: i.status }, icon(i.status === 'done' ? 'circle-check' : i.status === 'partial' ? 'circle-half-stroke' : 'circle'),
          h('div', null, i.label, i.note ? h('small', { text: i.note }) : null)))))))));
}

/* ---------- users */
async function adminUsers(ctx) {
  const data = state.adminData;
  const report = await api('token_report', { month: currentMonth() }).catch(() => ({ rows: [] }));
  const usage = new Map();
  for (const r of report.rows || []) usage.set(Number(r.user_id), (usage.get(Number(r.user_id)) || 0) + (Number(r.total_tokens) || 0));
  let filter = 'all';
  let query = '';
  const search = input('search', { placeholder: 'Cari email…', 'aria-label': 'Cari pengguna' });
  const seg = h('div', { class: 'seg' });
  const holder = h('div');
  function renderSeg() {
    seg.replaceChildren(...[['all', 'Semua'], ['admin', 'Admin'], ['staff', 'Staf'], ['user', 'User'], ['inactive', 'Nonaktif']].map(([v, l]) =>
      h('button', { type: 'button', class: filter === v ? 'is-active' : '', onclick: () => { filter = v; renderSeg(); render(); } }, l)));
  }
  function render() {
    const list = data.users.filter((u) => (!query || u.email.toLowerCase().includes(query)) &&
      (filter === 'all' || (filter === 'inactive' ? !Number(u.active) : filter === 'staff' ? ['support', 'finance', 'moderator'].includes(u.role) && Number(u.active) : u.role === filter && Number(u.active))));
    holder.replaceChildren(list.length ? table([
      { label: 'Pengguna', render: (u) => h('div', { class: 'cell-user' }, avatar(u.email, 'sm', u.avatar_url),
        h('div', { class: 'stack xs cell-user-text' }, h('span', { class: 'truncate', text: u.email }), h('small', { class: 'muted truncate', text: u.profile || 'Profil belum lengkap' })),
        Number(u.id) === Number(state.user.id) ? badge('Anda', 'accent', true) : null,
        state.user.role === 'admin' ? iconBtn('envelope', 'Ganti email ' + u.email, () => adminEmailDialog(u, (email) => { u.email = email; render(); }), 'sm') : null) },
      { label: 'Peran', render: (u) => u.ctlRole },
      { label: 'Status', render: (u) => h('div', { class: 'stack xs' }, u.ctlActive,
        u.email_verified_at ? null : h('div', { class: 'row nowrap' }, badge(Number(u.verify_required) ? 'Menunggu verifikasi' : 'Email belum verifikasi', 'warning', true),
          state.user.role === 'admin' ? iconBtn('circle-check', 'Verifikasi manual ' + u.email, async () => {
            if (!await confirmDialog({ title: 'Verifikasi email manual?', text: 'Tandai ' + u.email + ' sebagai terverifikasi. Akun yang menunggu verifikasi langsung bisa masuk.', confirmLabel: 'Verifikasi' })) return;
            await api('admin_user_verify', { id: u.id });
            u.email_verified_at = new Date().toISOString();
            toast('Email ' + u.email + ' ditandai terverifikasi.', 'success');
            render();
          }, 'sm') : null)) },
      { label: 'Batas token/bulan', render: (u) => u.ctlQuota },
      { label: 'Pemakaian bulan ini', render: (u) => {
        const used = usage.get(Number(u.id)) || 0;
        const limit = Number(u.monthly_token_limit) || 0;
        if (!limit) return h('span', { class: 'small', text: fmtNum(used) });
        const pct = Math.min(100, used / limit * 100);
        const m = h('div', { class: 'meter' + (pct >= 90 ? ' danger' : pct >= 70 ? ' warn' : '') }, h('i'));
        m.firstChild.style.width = pct + '%';
        return h('div', { class: 'stack' }, h('span', { class: 'small', text: fmtCompact(used) + ' / ' + fmtCompact(limit) + ' (' + pct.toFixed(1) + '%)' }), m);
      } },
      { label: '', render: (u) => h('div', { class: 'row' }, u.ctlSave, Number(u.id) !== Number(state.user.id) ? iconBtn('key', 'Reset kata sandi ' + u.email, () => resetPasswordDialog(u), 'sm') : null) },
    ], list) : emptyState('user-slash', 'Tidak ada pengguna yang cocok', null));
  }
  for (const u of data.users) {
    const own = Number(u.id) === Number(state.user.id);
    const original = { role: u.role, active: Number(u.active), quota: u.monthly_token_limit ?? '' };
    u.ctlRole = selectEl([['user', 'Pengguna'], ['support', 'Staf dukungan'], ['finance', 'Staf keuangan'], ['moderator', 'Moderator'], ['admin', 'Admin']], u.role,
      { class: 'role-select', disabled: own || state.user.role !== 'admin', 'aria-label': 'Peran ' + u.email });
    u.ctlActive = switchEl(Number(u.active), null, null, { disabled: own, ariaLabel: 'Akun aktif ' + u.email });
    u.ctlQuota = input('number', { min: 0, step: 1000, inputMode: 'numeric', placeholder: 'Tak terbatas', value: u.monthly_token_limit ? String(u.monthly_token_limit) : '', class: 'quota-input', 'aria-label': 'Batas token ' + u.email });
    u.ctlSave = btn('Simpan', { icon: 'floppy-disk', class: 'sm primary', disabled: true, onClick: async () => {
      const role = u.ctlRole.value;
      const active = u.ctlActive.input.checked ? 1 : 0;
      const quotaRaw = u.ctlQuota.value.trim();
      if (quotaRaw !== '' && (!Number.isInteger(Number(quotaRaw)) || Number(quotaRaw) < 0)) throw Error('Batas token harus bilangan bulat ≥ 0.');
      if (!own && (role !== original.role || active !== original.active)) {
        if (role === 'admin' && original.role !== 'admin' && !await confirmDialog({ title: 'Jadikan admin?', text: u.email + ' akan mendapat akses penuh ke dashboard admin.', confirmLabel: 'Jadikan admin' })) return;
        if (['support', 'finance', 'moderator'].includes(role) && role !== original.role && !await confirmDialog({ title: 'Jadikan staf?', text: u.email + ' dapat membuka bagian dashboard: ' + ({ support: 'tiket bantuan, daftar pengguna, pengumuman', finance: 'pembayaran, billing, toko, laporan token', moderator: 'audit konten, pengumuman' }[role]) + '.', confirmLabel: 'Simpan peran' })) return;
        await api('user_update', { id: u.id, role, active });
        Object.assign(original, { role, active });
        u.role = role; u.active = active;
      }
      if (String(quotaRaw || '') !== String(original.quota || '')) {
        const res = await api('token_limit_set', { user_id: u.id, monthly_token_limit: quotaRaw === '' ? 0 : Number(quotaRaw) });
        const limit = res.quota?.monthly_token_limit ?? (quotaRaw === '' ? null : Number(quotaRaw));
        original.quota = limit || '';
        u.monthly_token_limit = limit || null;
      }
      toast('Perubahan untuk ' + u.email + ' tersimpan.', 'success');
      dirty();
      render();
    } });
    const dirty = () => {
      u.ctlSave.disabled = u.ctlRole.value === original.role && (u.ctlActive.input.checked ? 1 : 0) === original.active && String(u.ctlQuota.value.trim()) === String(original.quota || '');
    };
    u.ctlRole.addEventListener('change', dirty);
    u.ctlActive.input.addEventListener('change', dirty);
    u.ctlQuota.addEventListener('input', dirty);
  }
  search.addEventListener('input', debounce(() => { query = search.value.trim().toLowerCase(); render(); }, 120));
  renderSeg();
  render();
  return [
    callout('info', 'circle-info', null, 'Batas berlaku per bulan kalender WIB. Kosong/0 berarti tak terbatas. Batas bersifat lunak — satu permintaan dapat melampaui sisa token.'),
    h('section', { class: 'card card-pad stack' }, h('div', { class: 'toolbar' }, h('div', { class: 'input-wrap' }, icon('magnifying-glass'), search), seg, h('div', { class: 'spacer' }), h('span', { class: 'muted small', text: data.users.length + ' akun' })), holder),
  ];
}

function resetPasswordDialog(account) {
  const pw = passwordInput({ autocomplete: 'new-password', placeholder: 'Minimal ' + MIN_PASSWORD + ' karakter' });
  openModal({
    title: 'Reset kata sandi', icon: 'key',
    desc: 'Atur kata sandi baru untuk ' + account.email + '. Semua sesi pengguna tersebut akan dibatalkan.',
    body: [field('Kata sandi baru', pw), pwMeter(pw.input)],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Reset kata sandi', class: 'primary', submit: true, onClick: async () => {
        if (pw.input.value.length < MIN_PASSWORD) throw Error('Kata sandi minimal ' + MIN_PASSWORD + ' karakter.');
        await api('admin_password_reset', { id: account.id, new_password: pw.input.value });
        toast('Kata sandi ' + account.email + ' direset.', 'success');
      } },
    ],
  });
}

/* ---------- report */
async function adminReport() {
  const data = state.adminData;
  const month = input('month', { value: currentMonth() });
  const userF = selectEl([['', 'Semua pengguna'], ...data.users.map((u) => [u.id, u.email])], '');
  const provF = selectEl([['', 'Semua provider'], ...data.providers.map((p) => [p.id, p.name])], '');
  const modelF = selectEl([['', 'Semua model'], ...data.models.map((m) => [m.id, m.name])], '');
  const submit = btn('Tampilkan', { icon: 'filter', class: 'primary', type: 'submit' });
  const form = h('form', { class: 'grid cols-4' }, field('Bulan (WIB)', month), field('Pengguna', userF), field('Provider', provF), field('Model', modelF), h('div', { class: 'form-actions' }, submit));
  const output = h('div', { class: 'stack lg' });
  let lastResult = null;
  const exportBtn = btn('Ekspor CSV', { icon: 'file-csv', disabled: true, onClick: () => {
    const header = ['Pengguna', 'Provider', 'Model', 'Request', 'Tersedia', 'Tidak tersedia', 'Pending', 'Prompt', 'Output', 'Total'];
    const esc = (v) => '"' + String(v ?? '').replace(/"/g, '""') + '"';
    const lines = [header.map(esc).join(',')].concat(lastResult.rows.map((r) => [r.email, r.provider_name, r.upstream, r.requests, r.available_requests, r.unavailable_requests, r.pending_requests, r.prompt_tokens, r.completion_tokens, r.total_tokens].map(esc).join(',')));
    downloadBlob(new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv' }), 'laporan-token-' + lastResult.month + '.csv');
  } });
  async function load() {
    const filters = { month: month.value };
    if (userF.value) filters.user_id = Number(userF.value);
    if (provF.value) filters.provider_id = Number(provF.value);
    if (modelF.value) filters.model_id = Number(modelF.value);
    output.replaceChildren(skeletonRows(4));
    const result = await api('token_report', filters);
    lastResult = result;
    exportBtn.disabled = !result.rows.length;
    const rows = result.rows || [];
    const sum = (k) => rows.reduce((s, r) => s + (Number(r[k]) || 0), 0);
    const unavailable = sum('unavailable_requests');
    if (!rows.length) { output.replaceChildren(emptyState('chart-column', 'Belum ada pemakaian untuk filter ini', result.month + ' · ' + result.timezone)); return; }
    output.replaceChildren(
      h('div', { class: 'kpis' },
        kpi('Request', fmtNum(sum('requests')), sum('pending_requests') + ' pending · ' + unavailable + ' tanpa usage', 'arrow-right-arrow-left'),
        kpi('Token prompt', fmtCompact(sum('prompt_tokens')), fmtNum(sum('prompt_tokens')), 'arrow-up-from-bracket', 'blue'),
        kpi('Token output', fmtCompact(sum('completion_tokens')), fmtNum(sum('completion_tokens')), 'arrow-down', 'green'),
        kpi('Total token', fmtCompact(sum('total_tokens')), result.month + ' · ' + result.timezone, 'coins', 'amber')),
      unavailable ? callout('warning', 'triangle-exclamation', null, unavailable + ' request tidak memiliki data usage dari provider. "Tidak tersedia" bukan berarti nol.') : null,
      h('div', { class: 'grid cols-2' },
        card('Per model', null, h('div', { class: 'stack' }, legend(), stackedBars(groupRows(rows, 'model_id', (r) => r.upstream || 'Model #' + r.model_id).slice(0, 8), 'label'))),
        card('Per pengguna', null, h('div', { class: 'stack' }, legend(), stackedBars(groupRows(rows, 'user_id', (r) => r.email || 'User #' + r.user_id).slice(0, 8), 'label')))),
      card('Rincian', result.note || null, table([
        { label: 'Pengguna', render: (r) => r.email || 'User #' + r.user_id },
        { label: 'Provider', render: (r) => r.provider_name || 'Provider #' + r.provider_id },
        { label: 'Model', render: (r) => h('code', { class: 'mono', text: r.upstream || 'Model #' + r.model_id }) },
        { label: 'Request', num: true, render: (r) => fmtNum(r.requests) },
        { label: 'Tanpa usage', num: true, render: (r) => fmtNum(r.unavailable_requests) },
        { label: 'Prompt', num: true, render: (r) => fmtNum(r.prompt_tokens) },
        { label: 'Output', num: true, render: (r) => fmtNum(r.completion_tokens) },
        { label: 'Total', num: true, render: (r) => h('strong', { text: fmtNum(r.total_tokens) }) },
      ], rows, { footer: ['Total', '', '', fmtNum(sum('requests')), fmtNum(unavailable), fmtNum(sum('prompt_tokens')), fmtNum(sum('completion_tokens')), fmtNum(sum('total_tokens'))] }), exportBtn));
  }
  form.addEventListener('submit', (event) => { event.preventDefault(); runBusy(submit, load); });
  load().catch((error) => output.replaceChildren(callout('danger', 'circle-exclamation', 'Laporan belum tersedia', error.message)));
  return [h('section', { class: 'card card-pad' }, form), output];
}

/* ---------- providers */
async function adminProviders(ctx) {
  const data = state.adminData;
  const list = data.providers.length ? h('div', { class: 'grid cols-2' }, data.providers.map((p) => {
    const models = data.models.filter((m) => Number(m.provider_id) === Number(p.id));
    const lastSync = models.map((m) => m.synced_at).filter(Boolean).sort().pop();
    return h('article', { class: 'card provider-card' },
      h('div', { class: 'pc-head' }, h('div', { class: 'pc-icon' }, icon('server')),
        h('div', { class: 'spacer', }, h('strong', { text: p.name }), h('div', { class: 'mono muted truncate', text: p.url })),
        Number(p.active) ? badge('Aktif', 'success') : badge('Nonaktif', '')),
      h('div', { class: 'pc-stats' },
        h('div', null, h('strong', { text: String(models.length) }), 'model'),
        h('div', null, h('strong', { text: String(models.filter((m) => Number(m.active)).length) }), 'aktif'),
        h('div', null, h('strong', { text: lastSync ? relTime(lastSync) : '—' }), 'sinkron terakhir')),
      h('div', { class: 'form-actions' },
        btn('Edit', { icon: 'pen', class: 'sm', onClick: () => providerDialog(p, ctx) }),
        btn('Sinkronkan model', { icon: 'arrows-rotate', class: 'sm', onClick: async () => {
          const result = await api('provider_sync', { provider_id: p.id });
          toast(result.synced + ' model disinkronkan dari ' + p.name + '.', 'success');
          await adminData(true);
          ctx.reload();
        } }),
        h('div', { class: 'spacer' }),
        btn('Hapus', { icon: 'trash-can', class: 'sm ghost danger-text', onClick: async () => {
          const holdsDefault = models.some((m) => Number(m.is_default));
          if (holdsDefault) throw Error('Provider ini memegang model utama. Pilih model utama dari provider lain dulu di halaman Model.');
          const ok = await confirmDialog({
            title: 'Hapus provider ' + p.name + '?', danger: true, confirmLabel: 'Hapus provider',
            text: models.length + ' model dari provider ini ikut dihapus. Riwayat chat dan laporan token tetap tersimpan. Tindakan ini tidak dapat dibatalkan.',
          });
          if (!ok) return;
          await api('provider_delete', { id: p.id });
          toast('Provider ' + p.name + ' dihapus.', 'success');
          await adminData(true);
          ctx.reload();
        } })));
  })) : emptyState('server', 'Belum ada provider', 'Tambahkan endpoint OpenAI-compatible untuk mulai.');
  ctx.head.append(btn('Tambah provider', { icon: 'plus', class: 'primary', onClick: () => providerDialog(null, ctx) }));
  return [callout('info', 'lock', null, 'Kunci API dienkripsi di server dan tidak pernah dikirim kembali ke browser. URL harus HTTPS dan dilindungi SSRF protection.'), list];
}

function providerDialog(item, ctx) {
  const name = input('text', { value: item?.name || '', placeholder: 'mis. OpenAI, OpenRouter' });
  const url = input('url', { value: item?.url || '', placeholder: 'https://api.contoh.com/v1' });
  const key = passwordInput({ autocomplete: 'off', placeholder: item ? 'Kosongkan untuk mempertahankan kunci lama' : 'sk-…' });
  const active = switchEl(item ? Number(item.active) : 1, null, 'Provider aktif');
  openModal({
    title: item ? 'Edit ' + item.name : 'Tambah provider', icon: 'server',
    desc: 'Menyimpan akan otomatis menyinkronkan katalog model dari endpoint /models.',
    body: [field('Nama', name), field('URL dasar (HTTPS)', url, 'Endpoint OpenAI-compatible, biasanya diakhiri /v1.'), field('Kunci API', key), active],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: item ? 'Simpan & sinkronkan' : 'Tambah & sinkronkan', class: 'primary', icon: 'floppy-disk', submit: true, onClick: async () => {
        if (!name.value.trim() || !/^https:\/\//i.test(url.value.trim())) throw Error('Nama wajib diisi dan URL harus diawali https://');
        const result = await api('provider_save', { id: item?.id || 0, name: name.value.trim(), url: url.value.trim(), key: key.input.value, active: active.input.checked ? 1 : 0 });
        if (result.warning) toast(result.warning, 'warning'); else toast((result.synced ?? 0) + ' model disinkronkan.', 'success');
        await adminData(true);
        ctx.reload();
      } },
    ],
  });
}

/* ---------- models */
async function adminModels(ctx) {
  const data = state.adminData;
  let filter = 'all';
  let query = '';
  const search = input('search', { placeholder: 'Cari model…', 'aria-label': 'Cari model' });
  const seg = h('div', { class: 'seg' });
  const holder = h('div', { class: 'stack' });
  const def = data.models.find((m) => Number(m.is_default));
  function renderSeg() {
    const counts = { all: data.models.length, active: data.models.filter((m) => Number(m.active)).length };
    counts.inactive = counts.all - counts.active;
    seg.replaceChildren(...[['all', 'Semua'], ['active', 'Aktif'], ['inactive', 'Nonaktif']].map(([v, l]) =>
      h('button', { type: 'button', class: filter === v ? 'is-active' : '', onclick: () => { filter = v; renderSeg(); render(); } }, l + ' (' + counts[v] + ')')));
  }
  function render() {
    const models = data.models.filter((m) => (!query || (m.name + ' ' + m.upstream).toLowerCase().includes(query)) &&
      (filter === 'all' || (filter === 'active' ? Number(m.active) : !Number(m.active))))
      .sort((a, b) => Number(b.is_default) - Number(a.is_default) || Number(b.active) - Number(a.active) || a.name.localeCompare(b.name));
    if (!models.length) { holder.replaceChildren(emptyState('microchip', data.models.length ? 'Tidak ada model yang cocok' : 'Belum ada model', data.models.length ? null : 'Sinkronkan provider untuk mengambil katalog.')); return; }
    const groups = new Map();
    for (const m of models) { if (!groups.has(m.provider_id)) groups.set(m.provider_id, []); groups.get(m.provider_id).push(m); }
    holder.replaceChildren(...[...groups].map(([pid, items]) => {
      const provider = data.providers.find((p) => Number(p.id) === Number(pid));
      const providerActive = Number(provider?.active ?? items[0].provider_active);
      return h('section', { class: 'model-group' },
        h('div', { class: 'model-group-head' }, icon('server'), h('h3', { text: provider?.name || items[0].provider_name }), providerActive ? badge('Provider aktif', 'success') : badge('Provider nonaktif', 'danger'), h('div', { class: 'spacer' }), h('span', { class: 'muted small', text: items.length + ' model' })),
        items.map((m) => {
          const isDefault = Number(m.is_default) === 1;
          const star = iconBtn('star', isDefault ? 'Model utama' : 'Jadikan model utama', async () => {
            await api('model_default', { id: m.id });
            data.models.forEach((x) => { x.is_default = Number(x.id) === Number(m.id) ? 1 : 0; });
            toast(m.name + ' kini menjadi model utama.', 'success');
            ctx.reload();
          }, 'star-btn' + (isDefault ? ' is-on' : ''));
          star.disabled = isDefault || !Number(m.active) || !providerActive;
          const toggle = switchEl(Number(m.active), async (checked) => {
            if (!checked && isDefault) throw Error('Model utama tidak dapat dinonaktifkan. Tetapkan model utama lain terlebih dahulu.');
            await api('model_active', { id: m.id, active: checked ? 1 : 0 });
            m.active = checked ? 1 : 0;
            toast(m.name + (checked ? ' diaktifkan.' : ' dinonaktifkan.'), 'success');
            renderSeg();
            render();
          }, null, { ariaLabel: 'Aktifkan ' + m.name, disabled: isDefault });
          const pick = h('label', { class: 'm-opt', title: 'Tampilkan di pemilih model pengguna' },
            h('input', { type: 'checkbox', checked: Boolean(Number(m.user_selectable)), 'aria-label': 'Boleh dipilih pengguna: ' + m.name }), h('span', { text: 'Dapat dipilih' }));
          pick.querySelector('input').addEventListener('change', async (event) => {
            const el = event.currentTarget;
            try { await api('model_options', { id: m.id, user_selectable: el.checked }); m.user_selectable = el.checked ? 1 : 0; toast('Disimpan.', 'success'); } catch (error) { el.checked = !el.checked; reportError(error); }
          });
          const order = h('select', { class: 'm-fallback', 'aria-label': 'Urutan cadangan ' + m.name, title: 'Dipakai otomatis bila model yang dipilih gagal' },
            h('option', { value: '', text: 'Bukan cadangan' }), [1, 2, 3, 4, 5].map((n) => h('option', { value: String(n), text: 'Cadangan #' + n })));
          order.value = m.fallback_order ? String(m.fallback_order) : '';
          order.addEventListener('change', async () => {
            const prev = m.fallback_order;
            try { await api('model_options', { id: m.id, fallback_order: order.value ? Number(order.value) : null }); m.fallback_order = order.value ? Number(order.value) : null; toast('Urutan cadangan disimpan.', 'success'); } catch (error) { order.value = prev ? String(prev) : ''; reportError(error); }
          });
          const kind = h('select', { class: 'm-fallback', 'aria-label': 'Jenis model ' + m.name, title: 'Chat dipakai di chat & /v1/chat/completions; Embedding untuk /v1/embeddings; Gambar untuk /v1/images/generations' },
            [['chat', 'Chat'], ['embedding', 'Embedding'], ['image', 'Gambar']].map(([v, t]) => h('option', { value: v, text: t })));
          kind.value = m.kind || 'chat';
          kind.addEventListener('change', async () => {
            const prev = m.kind || 'chat';
            try { await api('model_options', { id: m.id, kind: kind.value }); m.kind = kind.value; if (kind.value !== 'chat') m.fallback_order = null; toast('Jenis model disimpan.', 'success'); render(); } catch (error) { kind.value = prev; reportError(error); }
          });
          if ((m.kind || 'chat') !== 'chat') { order.hidden = true; star.disabled = true; }
          return h('div', { class: 'model-row' + (isDefault ? ' is-default' : '') },
            h('div', { class: 'm-text' }, h('div', { class: 'm-name' }, h('span', { class: 'truncate', text: m.name }),
              iconBtn('pen', 'Ganti nama ' + m.name, () => modelRenameDialog(m, render), 'sm m-rename'), isDefault ? badge('Utama', 'accent') : null, Number(m.vision_enabled) ? badge('Vision', 'info', true) : null,
              m.kind === 'embedding' ? badge('Embedding', 'info', true) : m.kind === 'image' ? badge('Gambar', 'info', true) : null),
              h('code', { text: (m.name !== m.upstream ? 'ID provider: ' : '') + m.upstream + (m.synced_at ? ' · sinkron ' + relTime(m.synced_at) : '') })),
            Number(m.active) ? badge('Aktif', 'success') : badge('Nonaktif', ''),
            h('div', { class: 'row m-opts' }, kind, priceBtn(m), pick, order, star, toggle));
        }));
    }));
  }
  search.addEventListener('input', debounce(() => { query = search.value.trim().toLowerCase(); render(); }, 120));
  renderSeg();
  render();
  return [
    def ? callout('success', 'star', 'Model utama: ' + def.name, 'Dipakai bila pengguna memilih "Model otomatis". Centang "Dapat dipilih" agar model muncul di pemilih model pengguna, dan atur "Cadangan" untuk failover otomatis saat model gagal.')
      : callout('danger', 'triangle-exclamation', 'Belum ada model utama', 'Aktifkan satu model lalu klik ikon bintang untuk menjadikannya model utama.'),
    h('section', { class: 'card card-pad stack' }, h('div', { class: 'toolbar' }, h('div', { class: 'input-wrap' }, icon('magnifying-glass'), search), seg, h('div', { class: 'spacer' }),
      btn('Markup ' + (data.markup_percent ?? 20) + '%', { icon: 'percent', class: 'sm', onClick: () => markupDialog(data) })), holder),
  ];
}

/* ---------- harga jual = modal + markup */
function markupDialog(data) {
  const pct = input('number', { min: 0, max: 1000, step: 1, value: String(data.markup_percent ?? 20), 'aria-label': 'Markup persen' });
  const tariff = data.tariff_providers || [];
  const pull = h('input', { type: 'checkbox', checked: tariff.length > 0, disabled: tariff.length === 0 });
  const withCost = data.models.filter((m) => m.cost_input !== null || m.cost_output !== null || m.cost_request !== null).length;
  const ex = h('small', { class: 'muted' });
  const upd = () => { const p = Number(pct.value) || 0; ex.textContent = 'Contoh: modal Rp 500 / 1 jt token → jual ' + fmtPrice(Math.ceil(500 * (100 + p)) / 100) + '.'; };
  pct.addEventListener('input', upd); upd();
  openModal({
    title: 'Harga jual dari modal', icon: 'percent',
    desc: 'Harga jual setiap model = harga modal provider × (1 + markup). Model tanpa harga modal tidak diubah.',
    body: h('div', { class: 'form-grid' },
      field('Markup (%)', pct), ex,
      h('label', { class: 'row small' }, pull, h('span', null, tariff.length
        ? 'Ambil dulu modal terbaru dari katalog Tokenku (provider: ' + tariff.join(', ') + ')'
        : 'Ambil modal otomatis: tambahkan provider dengan URL https://tokenku.cloud/v1')),
      h('small', { class: 'muted', text: withCost + ' model sudah punya harga modal.' })),
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Terapkan', icon: 'check', class: 'primary', submit: true, onClick: async () => {
        const r = await api('models_reprice', { percent: Number(pct.value) || 0, fetch: pull.checked });
        state.adminData = null;
        (r.warnings || []).forEach((w) => toast(w, 'warning'));
        const got = Object.values(r.fetched || {}).reduce((n, f) => n + (f ? f.updated : 0), 0);
        toast((got ? got + ' modal diperbarui dari Tokenku. ' : '') + r.repriced + ' model diberi harga jual (markup ' + r.percent + '%).', 'success');
        if (adminUI) adminUI.show('models');
      } },
    ],
  });
}

/* ---------- nama model kustom */
function modelRenameDialog(m, onDone) {
  const name = input('text', { value: m.name, maxLength: 64, placeholder: m.upstream, 'aria-label': 'Nama model' });
  openModal({
    title: 'Nama model', icon: 'pen',
    desc: 'Nama ini yang dilihat pelanggan: pemilih model di chat, riwayat jawaban, landing page, dan ID model di API /v1. ID asli dari provider tidak ditampilkan ke pelanggan.',
    body: h('div', { class: 'form-grid' },
      field('Nama tampilan', name, 'Contoh: "Jhon Pro", "Jhon Cepat", "jhon-vision". Unik, maks. 64 karakter.'),
      h('small', { class: 'muted' }, 'ID provider: ', h('code', { text: m.upstream })),
      callout('warning', 'triangle-exclamation', 'Pengguna API', 'Mengganti nama juga mengganti ID model di API. Aplikasi pelanggan yang memakai nama lama perlu diperbarui (atau pakai "auto").')),
    actions: [
      { label: 'Pakai ID provider', class: 'ghost', onClick: async () => { await save(''); } },
      { label: 'Batal', class: 'ghost' },
      { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: () => save(name.value) },
    ],
  });
  async function save(value) {
    const r = await api('model_options', { id: m.id, name: value.trim() });
    m.name = r.name;
    toast('Nama model disimpan: ' + m.name, 'success');
    onDone();
  }
}

/* ---------- harga per token per model */
function priceBtn(m) {
  if (m.kind === 'image') {
    const has = Number(m.price_request) > 0;
    return btn(has ? fmtPrice(Number(m.price_request)) + ' / gambar' : 'Harga', { icon: 'tag', class: 'sm ' + (has ? 'ghost' : 'ghost muted'), onClick: () => imagePriceDialog(m) });
  }
  const set = Number(m.price_input) > 0 || Number(m.price_output) > 0;
  return btn(set ? fmtPrice(Number(m.price_input)) + ' / ' + fmtPrice(Number(m.price_output)) : 'Harga', {
    icon: 'tag', class: 'sm ' + (set ? 'ghost' : 'ghost muted'), onClick: () => priceDialog(m) });
}
function imagePriceDialog(m) {
  const val = (v) => (v === null || v === undefined ? '' : String(Number(v)));
  const sell = input('number', { min: 0, step: 'any', value: val(m.price_request), placeholder: 'kosong', 'aria-label': 'Harga jual per gambar' });
  const cost = input('number', { min: 0, step: 'any', value: val(m.cost_request), placeholder: 'kosong', 'aria-label': 'Harga modal per gambar' });
  openModal({
    title: 'Harga gambar · ' + m.name, icon: 'image',
    desc: 'Rupiah per gambar untuk /v1/images/generations. Harga jual memotong saldo API pelanggan; harga modal untuk laporan margin.',
    body: h('div', { class: 'settings-grid' }, field('Jual per gambar', sell), field('Modal per gambar', cost, 'Mis. $0,04 × Rp 16.500 = Rp 660.')),
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Simpan harga', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
        await api('model_options', { id: m.id, price_request: sell.value, cost_request: cost.value });
        Object.assign(m, { price_request: sell.value || null, cost_request: cost.value || null });
        state.adminData = null;
        toast('Harga ' + m.name + ' disimpan.', 'success');
        if (adminUI) adminUI.show('models');
      } },
    ],
  });
}
function priceDialog(m) {
  const val = (v) => (v === null || v === undefined ? '' : String(Number(v)));
  const mk = (v, label) => input('number', { min: 0, step: 'any', value: val(v), placeholder: 'kosong', 'aria-label': label });
  const pin = mk(m.price_input, 'Harga jual input'); const pout = mk(m.price_output, 'Harga jual output');
  const cin = mk(m.cost_input, 'Harga modal input'); const cout = mk(m.cost_output, 'Harga modal output');
  const preview = h('small', { class: 'muted' });
  const update = () => {
    const sell = (Number(pin.value) || 0) * 1000 / 1e6 + (Number(pout.value) || 0) * 500 / 1e6;
    const cost = (Number(cin.value) || 0) * 1000 / 1e6 + (Number(cout.value) || 0) * 500 / 1e6;
    preview.textContent = 'Contoh 1.000 token input + 500 token output: jual ' + fmtMicros(sell * 1e6) + (cin.value || cout.value ? ' · modal ' + fmtMicros(cost * 1e6) + ' · margin ' + fmtMicros((sell - cost) * 1e6) : '');
  };
  [pin, pout, cin, cout].forEach((el) => el.addEventListener('input', update));
  update();
  openModal({
    title: 'Harga · ' + m.name, icon: 'tag',
    desc: 'Rupiah per 1 juta token. Harga jual dipakai untuk memotong saldo API pelanggan (mode bayar per token); harga modal hanya untuk laporan margin.',
    body: [h('div', { class: 'settings-grid' }, field('Jual · input', pin), field('Jual · output', pout), field('Modal · input', cin, 'Harga dari provider.'), field('Modal · output', cout)), preview,
      callout('info', 'circle-info', 'Contoh konversi', 'Provider menagih $0,15 / 1 jt token input dan kurs Rp 16.500 → modal input Rp 2.475. Jual misalnya Rp 4.000 untuk margin ±38%.')],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Simpan harga', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
        const body = { id: m.id, price_input: pin.value, price_output: pout.value, cost_input: cin.value, cost_output: cout.value };
        await api('model_options', body);
        Object.assign(m, { price_input: pin.value || null, price_output: pout.value || null, cost_input: cin.value || null, cost_output: cout.value || null });
        state.adminData = null;
        toast('Harga ' + m.name + ' disimpan.', 'success');
        if (adminUI) adminUI.show('models');
      } },
    ],
  });
}

/* ---------- billing */
async function adminBilling() {
  const status = await api('billing_status');
  const plans = status.plans || [];
  const subTone = (s) => ({ active: 'success', trialing: 'info', past_due: 'warning', grace: 'warning', canceled: 'danger', expired: 'danger' }[s] || '');
  const invTone = (s) => ({ paid: 'success', open: 'info', draft: '', void: '', uncollectible: 'danger', refunded: 'warning' }[s] || '');
  return [
    status.checkout_enabled && status.payment_processing
      ? callout('success', 'circle-check', 'Pembayaran aktif', 'Gateway: ' + status.gateway_status)
      : callout('warning', 'credit-card', 'Checkout & pembayaran belum aktif', 'Gateway: ' + status.gateway_status + '. Paket, entitlement, dan lifecycle langganan sudah berjalan; data invoice & event bersifat read-only.'),
    card('Paket', 'Entitlement diterapkan per workspace. Harga per bulan; tahunan memakai diskon di Pengaturan sistem.', h('div', { class: 'plan-grid' }, plans.map((p) => planCard(p, null,
      h('div', { class: 'plan-actions' }, btn('Ubah paket', { icon: 'pen', class: 'sm ghost', onClick: () => planDialog(p) })))))),
    card('Tetapkan paket workspace', 'Perubahan manual (mis. pembayaran offline, trial, kompensasi). Tercatat di audit log.', assignPlanForm(status)),
    card('Langganan workspace', null, (status.subscriptions || []).length ? table([
      { label: 'Workspace', key: 'workspace' },
      { label: 'Paket', render: (r) => badge(r.plan, 'accent', true) },
      { label: 'Status', render: (r) => badge(r.status, subTone(r.status)) },
      { label: 'Mulai', render: (r) => fmtDate(r.starts_at) },
      { label: 'Periode berakhir', render: (r) => r.current_period_end ? fmtDate(r.current_period_end) : 'Berkelanjutan' },
      { label: 'Trial / grace', render: (r) => r.trial_ends_at ? 'Trial s/d ' + fmtDate(r.trial_ends_at, false) : r.grace_ends_at ? 'Grace s/d ' + fmtDate(r.grace_ends_at, false) : '—' },
    ], status.subscriptions) : emptyState('file-contract', 'Belum ada langganan', null)),
    h('div', { class: 'grid cols-2' },
      card('Invoice', null, (status.invoices || []).length ? table([
        { label: 'Nomor', render: (r) => h('code', { class: 'mono', text: r.invoice_number }) },
        { label: 'Jumlah', num: true, render: (r) => fmtMoney(r.amount_minor, r.currency) },
        { label: 'Status', render: (r) => badge(r.status, invTone(r.status)) },
        { label: 'Jatuh tempo', render: (r) => fmtDate(r.due_at, false) },
      ], status.invoices) : emptyState('file-invoice', 'Belum ada invoice', null)),
      card('Event pembayaran (webhook)', null, (status.events || []).length ? table([
        { label: 'Provider', key: 'provider' },
        { label: 'Event', render: (r) => h('code', { class: 'mono', text: r.event_type }) },
        { label: 'Status', render: (r) => badge(r.status, r.status === 'processed' ? 'success' : r.status === 'failed' ? 'danger' : '') },
        { label: 'Diterima', render: (r) => relTime(r.received_at) },
      ], status.events) : emptyState('bolt', 'Belum ada event', 'Event muncul setelah webhook gateway dikonfigurasi.'))),
  ];
}

function planDialog(plan) {
  const name = input('text', { value: plan.name, maxLength: 80 });
  const price = input('number', { value: Number(plan.price_minor) || 0, min: 0, step: 1000 });
  const desc = input('text', { value: plan.description || '', maxLength: 255 });
  const active = switchEl(Number(plan.active ?? 1), null, 'Paket aktif (tampil untuk dibeli)');
  const rows = (plan.features || []).map((f) => {
    const enabled = switchEl(Number(f.enabled), null, null, { ariaLabel: 'Aktifkan ' + f.feature_key });
    const limit = input('number', { value: f.quota_limit ?? '', min: 0, placeholder: 'tanpa batas' });
    return { f, enabled, limit };
  });
  openModal({
    title: 'Ubah paket · ' + plan.name, icon: 'credit-card', wide: true,
    body: h('div', { class: 'stack' },
      h('div', { class: 'settings-grid' }, field('Nama', name), field('Harga per bulan (Rp)', price, '0 = gratis'), (() => { const x = field('Deskripsi', desc); x.classList.add('span-2'); return x; })()),
      active,
      table([
        { label: 'Fitur', render: (r) => (FEATURE_LABELS[r.f.feature_key] || [r.f.feature_key])[0] },
        { label: 'Aktif', render: (r) => r.enabled },
        { label: 'Kuota', render: (r) => r.limit },
        { label: 'Periode', render: (r) => r.f.quota_period === 'month' ? 'per bulan' : r.f.quota_period || '—' },
      ], rows)),
    actions: [{ label: 'Batal' }, { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
      await api('admin_plan_save', {
        code: plan.code, name: name.value.trim(), description: desc.value.trim(), price_minor: Number(price.value) || 0, active: active.input.checked,
        features: rows.map((r) => ({ feature_key: r.f.feature_key, enabled: r.enabled.input.checked, quota_limit: r.limit.value === '' ? null : Number(r.limit.value), quota_period: r.f.quota_period })),
      });
      toast('Paket disimpan.', 'success');
      adminUI?.show('billing');
    } }],
  });
}

function assignPlanForm(status) {
  const ws = selectEl((status.workspaces || []).map((w) => [w.uuid, w.name]), '');
  const plan = selectEl((status.plans || []).map((p) => [p.code, p.name + (Number(p.active) ? '' : ' (nonaktif)')]), 'pro');
  const months = selectEl([[1, '1 bulan'], [3, '3 bulan'], [6, '6 bulan'], [12, '12 bulan'], [0, 'Tanpa batas waktu']], 1);
  const st = selectEl([['active', 'Aktif'], ['trialing', 'Trial'], ['canceled', 'Dibatalkan']], 'active');
  const submit = btn('Tetapkan', { icon: 'check', class: 'primary', type: 'submit' });
  const form = h('form', { class: 'grid cols-3' }, field('Workspace', ws), field('Paket', plan), field('Durasi', months), field('Status', st), h('div', { class: 'form-actions' }, submit));
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(submit, async () => {
      if (!ws.value) throw Error('Pilih workspace.');
      await api('admin_subscription_set', { workspace_uuid: ws.value, plan_code: plan.value, months: Number(months.value), status: st.value });
      toast('Paket workspace diperbarui.', 'success');
      adminUI?.show('billing');
    });
  });
  return form;
}

/* ---------- audit & operations */
async function adminAudit(ctx) {
  const [health, lifecycle] = await Promise.all([api('admin_health'), api('admin_backup_migration_status')]);
  const inflightOut = h('div');
  const migState = (m) => m.state === 'applied' ? badge('Diterapkan', 'success') : m.state === 'checksum_mismatch' ? badge('Checksum beda', 'danger') : m.state === 'unknown_applied' ? badge('Legacy', 'warning') : badge(m.state, '');
  const ops = [
    card('Kesehatan komponen', 'Schema v' + health.schema_version, h('div', { class: 'stack' },
      h('div', { class: 'health-grid' }, Object.entries(health.components || {}).map(([n, s]) => healthTile(n, s.status, s.checked_at ? relTime(s.checked_at) : ''))),
      (health.alerts || []).map((a) => callout('warning', 'bell', null, typeof a === 'string' ? a : (a.message || JSON.stringify(a)))))),
    card('Kunci kuota token (inflight)', 'Reservasi token yang tertahan dapat memblokir pengguna. Rekonsiliasi melepas kunci yang melewati batas waktu.', h('div', { class: 'stack' },
      Number(health.stale_inflight) ? callout('warning', 'lock', health.stale_inflight + ' kunci stale terdeteksi', null) : callout('success', 'lock-open', 'Tidak ada kunci stale', null),
      h('div', { class: 'form-actions' },
        btn('Periksa', { icon: 'magnifying-glass', onClick: async () => {
          const result = await api('admin_token_inflight', { mode: 'inspect' });
          inflightOut.replaceChildren(result.rows?.length ? table(Object.keys(result.rows[0]).map((k) => ({ label: k, key: k })), result.rows) : h('p', { class: 'muted small', text: 'Tidak ada kunci stale.' }));
        } }),
        btn('Rekonsiliasi', { icon: 'wrench', class: 'primary', onClick: async () => {
          if (!await confirmDialog({ title: 'Rekonsiliasi kunci stale?', text: 'Kunci reservasi yang kedaluwarsa akan dilepas dan pemakaian dicatat ulang.', confirmLabel: 'Rekonsiliasi' })) return;
          const result = await api('admin_token_inflight', { mode: 'reconcile' });
          toast((result.reconciled ?? 0) + ' kunci direkonsiliasi.', 'success');
          ctx.reload();
        } })),
      inflightOut)),
  ];
  const backups = lifecycle.backup || { recent: [], count: 0 };
  const lifecycleBlock = h('div', { class: 'grid cols-2' },
    card('Backup', backups.count + ' backup valid · retensi ' + backups.retention + ' · restore: ' + (lifecycle.restore_mode === 'cli_only' ? 'CLI saja' : lifecycle.restore_mode) + (lifecycle.maintenance ? ' · MAINTENANCE AKTIF' : ''),
      backups.recent.length ? table([
        { label: 'Waktu', render: (b) => h('span', { title: b.id, text: fmtDate(b.created_at) }) },
        { label: 'Ukuran', num: true, render: (b) => fmtBytes(Number(b.size)) },
        { label: 'Schema', render: (b) => h('code', { class: 'mono', text: String(b.schema_version) }) },
        { label: 'Status', render: (b) => badge(b.status === 'valid' ? 'Valid' : b.status, b.status === 'valid' ? 'success' : 'danger') },
      ], backups.recent) : emptyState('database', 'Belum ada backup', null)),
    card('Riwayat operasi', null, (lifecycle.events || []).length ? h('div', { class: 'timeline' }, lifecycle.events.slice(0, 8).map((e) =>
      h('div', { class: 'tl-item ' + (e.status === 'succeeded' ? 'ok' : e.status === 'failed' ? 'bad' : '') }, h('span', { class: 'tl-dot' }),
        h('div', { class: 'tl-text' }, h('span', null, h('strong', { text: e.operation }), ' · ' + e.status), h('small', { text: fmtDate(e.created_at) + (e.backup_id ? ' · ' + e.backup_id : '') }))))) : emptyState('clock', 'Belum ada operasi', null)));
  const migrations = card('Migrasi schema', (lifecycle.migration || []).length + ' versi tercatat', table([
    { label: 'Versi', render: (m) => h('code', { class: 'mono', text: String(m.version) }) },
    { label: 'Nama', key: 'name' },
    { label: 'Status', render: migState },
    { label: 'Checksum', render: (m) => m.check === true ? badge('Cocok', 'success', true) : m.check === false ? badge('Tidak cocok', 'danger', true) : h('span', { class: 'muted', text: '—' }) },
    { label: 'Diterapkan', render: (m) => fmtDate(m.applied_at) },
  ], (lifecycle.migration || []).slice().reverse()));

  /* audit log */
  const action = input('text', { placeholder: 'mis. provider_save' });
  const actor = input('number', { min: 1, placeholder: 'ID' });
  const target = input('text', { placeholder: 'user, provider, model…' });
  const from = input('date');
  const to = input('date');
  const submit = btn('Filter', { icon: 'filter', class: 'primary', type: 'submit' });
  const form = h('form', { class: 'grid cols-3' }, field('Aksi', action), field('Actor ID', actor), field('Tipe target', target), field('Dari', from), field('Sampai', to), h('div', { class: 'form-actions' }, submit,
    btn('Reset', { class: 'ghost', onClick: () => { [action, actor, target, from, to].forEach((i) => { i.value = ''; }); return loadAudit(); } })));
  const auditOut = h('div');
  async function loadAudit() {
    const filters = {};
    if (action.value) filters.action = action.value.trim();
    if (actor.value) filters.actor_user_id = Number(actor.value);
    if (target.value) filters.target_type = target.value.trim();
    if (from.value) filters.from = from.value;
    if (to.value) filters.to = to.value;
    auditOut.replaceChildren(skeletonRows(3));
    const result = await api('admin_audit', filters);
    const users = new Map((state.adminData?.users || []).map((u) => [Number(u.id), u.email]));
    auditOut.replaceChildren(result.rows?.length ? table([
      { label: 'Waktu', render: (r) => h('span', { title: r.created_at + ' UTC', text: fmtDate(r.created_at) }) },
      { label: 'Actor', render: (r) => r.actor_user_id ? (users.get(Number(r.actor_user_id)) || '#' + r.actor_user_id) : 'Sistem' },
      { label: 'Aksi', render: (r) => badge(r.action, 'accent', true) },
      { label: 'Target', render: (r) => (r.target_type || '-') + (r.target_id ? ' #' + r.target_id : '') },
      { label: 'Detail', render: (r) => {
        let pretty = r.details_json;
        try { const parsed = JSON.parse(r.details_json); if (Array.isArray(parsed) && !parsed.length) return '—'; pretty = JSON.stringify(parsed, null, 2); } catch { /* biarkan */ }
        return h('details', null, h('summary', { text: 'Lihat' }), h('pre', { text: pretty }));
      } },
      { label: 'Correlation ID', render: (r) => h('button', { type: 'button', class: 'link-btn mono', title: 'Salin', text: String(r.correlation_id || '').slice(0, 10) + '…', onclick: () => copyText(r.correlation_id, 'Correlation ID disalin.') }) },
    ], result.rows) : emptyState('clipboard-list', 'Audit tidak ditemukan', 'Ubah filter pencarian.'));
  }
  form.addEventListener('submit', (event) => { event.preventDefault(); runBusy(submit, loadAudit); });
  loadAudit().catch((error) => auditOut.replaceChildren(callout('danger', 'circle-exclamation', null, error.message)));
  return [
    h('div', { class: 'grid cols-2' }, ...ops),
    opsPanel(ctx),
    lifecycleBlock,
    migrations,
    card('Audit log admin', 'Immutable — setiap perubahan oleh admin tercatat dengan correlation ID.', h('div', { class: 'stack' }, form, auditOut)),
  ];
}

/* ---------- account (admin) */
async function adminAccount(ctx) {
  ctx.content.replaceChildren(ctx.head);
  const holder = h('div');
  ctx.content.append(holder);
  await renderAccountSettings(holder);
  return [];
}
