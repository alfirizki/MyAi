/* ---------------------------------------------------------------- admin: audit konten */

const caState = { tab: 'flags', userId: null, flagStatus: 'active' };
const CA_REASON = { delete: 'Dihapus pengguna', edit: 'Diedit pengguna', regenerate: 'Dibuat ulang', account_delete: 'Akun dihapus' };
const CA_FLAG = { open: ['Terbuka', 'warning'], escalated: ['Eskalasi', 'danger'], reviewed: ['Ditinjau', 'success'], dismissed: ['Diabaikan', ''] };

/** Teks dengan kata kunci disorot (<mark>), tanpa HTML dari data. */
function caHighlight(text, terms) {
  const node = h('span');
  const list = (terms || []).map((t) => String(t || '').trim()).filter((t) => t.length > 1);
  if (!list.length) { node.textContent = text; return node; }
  const re = new RegExp('(' + list.map((t) => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|') + ')', 'gi');
  String(text).split(re).forEach((part, i) => node.append(i % 2 ? h('mark', { text: part }) : document.createTextNode(part)));
  return node;
}

function caFlagBadge(status) {
  const [label, tone] = CA_FLAG[status] || [status, ''];
  return badge(label, tone);
}

async function adminContentAudit(ctx) {
  const st = await api('admin_caudit_status');
  if (!st.session) return caStartCard(ctx, st.settings);
  const guard = (fn) => (...args) => fn(...args).catch((error) => {
    if (error.data?.code === 'audit_session_required') { toast('Sesi audit berakhir. Buka sesi baru.', 'warning'); ctx.reload(); return; }
    reportError(error);
  });

  const body = h('div', { class: 'stack' });
  const tabs = [['flags', 'Penanda', 'flag'], ['users', 'Pengguna', 'users'], ['search', 'Pencarian', 'magnifying-glass'], ['api', 'Prompt API', 'code']];
  const seg = h('div', { class: 'seg ca-tabbar', role: 'tablist', 'aria-label': 'Bagian audit konten' });
  const render = guard(async () => {
    seg.querySelectorAll('button').forEach((b) => { const on = b.dataset.tab === caState.tab; b.classList.toggle('is-active', on); b.setAttribute('aria-selected', String(on)); });
    body.replaceChildren(skeletonRows(4));
    const views = { flags: caFlagsView, users: caUsersView, search: caSearchView, api: caApiView };
    if (caState.tab === 'users' && caState.userId) return body.replaceChildren(await caUserView(caState.userId, open, guard));
    body.replaceChildren(await views[caState.tab](open, guard));
  });
  const open = (tab, userId = null) => { caState.tab = tab; caState.userId = userId; render(); };
  tabs.forEach(([key, label, ic]) => seg.append(h('button', { type: 'button', role: 'tab', class: 'ca-tab', 'data-tab': key, onclick: () => open(key) }, icon(ic), label)));

  const until = fmtDate(st.session.until);
  const bar = h('div', { class: 'callout info ca-session' }, icon('user-shield'),
    h('div', null, h('strong', { text: 'Sesi audit aktif sampai ' + until }), h('span', { text: 'Alasan: ' + st.session.reason + '. Setiap halaman yang Anda buka tercatat di audit log admin.' })),
    btn('Akhiri sesi', { icon: 'lock', class: 'sm', onClick: async () => { await api('admin_caudit_end'); caState.userId = null; ctx.reload(); } }));
  const overview = await api('admin_caudit_overview', { days: 30 }).catch(() => null);
  render();
  return [bar, overview ? caOverview(overview, st.settings, open) : null, h('div', { class: 'row wrap' }, seg), body];
}

function caStartCard(ctx, settings) {
  const reason = input('text', { maxLength: 300, required: true, placeholder: 'mis. Laporan #123: dugaan pembuatan halaman phishing', 'aria-label': 'Alasan audit' });
  const pass = passwordInput({ required: true, autocomplete: 'current-password', 'aria-label': 'Kata sandi admin' });
  const submit = btn('Buka sesi audit', { icon: 'unlock', class: 'primary', type: 'submit' });
  const form = h('form', { class: 'stack', novalidate: true },
    h('div', { class: 'settings-grid' }, field('Alasan audit', reason, 'Minimal 10 karakter. Dicatat di audit log bersama setiap akses.'), field('Kata sandi Anda', pass)),
    h('div', null, submit));
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(submit, async () => {
      await api('admin_caudit_start', { reason: reason.value.trim(), password: pass.input.value });
      toast('Sesi audit dibuka selama 60 menit.', 'success');
      ctx.reload();
    }).catch(reportError);
  });
  const s = settings || {};
  return [
    callout('warning', 'scale-balanced', 'Akses ke isi percakapan pengguna',
      'Gunakan hanya untuk menelusuri laporan atau dugaan pelanggaran (mis. kejahatan siber), sesuai Syarat & Ketentuan dan UU PDP. Sesi audit berlaku 60 menit; setiap pengguna, percakapan, pencarian, dan ekspor yang Anda buka tercatat di audit log beserta alasannya.'),
    card('Buka sesi audit', 'Konfirmasi kata sandi dan tuliskan alasan pemeriksaan.', form),
    card('Yang direkam', null, h('ul', { class: 'ca-list' },
      h('li', { text: 'Pesan chat tersimpan selama pengguna tidak menghapusnya.' }),
      h('li', { text: s.archive_days ? 'Percakapan yang dihapus/diedit pengguna disalin ke arsip audit selama ' + s.archive_days + ' hari.' : 'Arsip percakapan terhapus: nonaktif (Pengaturan sistem → Audit konten).' }),
      h('li', { text: s.store_api_prompts ? 'Isi prompt & jawaban API disimpan ' + s.api_log_days + ' hari.' : 'Isi prompt API: tidak disimpan (hanya metadata).' }),
      h('li', { text: 'Penanda otomatis memakai ' + s.keywords + ' kata kunci' + (s.custom_keywords ? ' (daftar sendiri)' : ' (daftar bawaan)') + (s.flag_alert ? '; notifikasi ke admin aktif.' : '.') })),
      btn('Atur', { icon: 'sliders', class: 'sm ghost', onClick: () => navigate('/dashboard/sistem') })),
  ];
}

function caOverview(o, settings, open) {
  const t = o.totals;
  const kpis = h('div', { class: 'kpis' },
    kpi('Pengguna aktif', fmtNum(t.users), o.days + ' hari terakhir', 'users'),
    kpi('Prompt chat', fmtNum(t.prompts), fmtNum(t.conversations) + ' percakapan aktif', 'comments'),
    kpi('Prompt API tersimpan', fmtNum(t.api_prompts), settings?.store_api_prompts ? 'Disimpan ' + settings.api_log_days + ' hari' : 'Penyimpanan nonaktif', 'code'),
    kpi('Penanda terbuka', fmtNum(t.flags_open + t.flags_escalated), fmtNum(t.flags_escalated) + ' eskalasi · ' + fmtNum(t.moderation_blocks) + ' diblokir moderasi', 'flag', t.flags_open + t.flags_escalated ? 'warn' : ''));
  const userList = (rows, valueFn, empty) => rows.length ? h('div', { class: 'ca-userlist' }, rows.map((r) =>
    h('button', { type: 'button', class: 'ca-userrow', onclick: () => open('users', r.id) }, avatar(r.email, 'sm'),
      h('span', { class: 'ca-u' }, h('strong', { text: r.email }), h('small', { text: 'Terakhir ' + relTime(r.last_at) })), valueFn(r)))) : emptyState('circle-check', empty);
  return h('div', { class: 'stack' }, kpis, h('div', { class: 'grid cols-2' },
    card('Pengguna dengan penanda', 'Penanda terbuka & eskalasi.', userList(o.flagged_users, (r) => badge(fmtNum(r.flags) + ' penanda', 'warning'), 'Tidak ada penanda terbuka')),
    card('Paling aktif (' + o.days + ' hari)', 'Jumlah prompt chat.', userList(o.top_users, (r) => h('span', { class: 'row nowrap' }, r.open_flags ? badge(String(r.open_flags), 'warning') : null, h('strong', { class: 'mono', text: fmtNum(r.prompts) })), 'Belum ada aktivitas'))));
}

/* ---------- penanda */
async function caFlagsView(open, guard) {
  const statusSel = selectEl([['active', 'Terbuka & eskalasi'], ['open', 'Terbuka'], ['escalated', 'Eskalasi'], ['reviewed', 'Ditinjau'], ['dismissed', 'Diabaikan'], ['', 'Semua']], caState.flagStatus);
  const list = h('div', { class: 'stack' });
  let page = 1; let items = [];
  const load = guard(async (append = false) => {
    if (!append) { page = 1; items = []; list.replaceChildren(skeletonRows(3)); }
    const data = await api('admin_caudit_flags', { status: caState.flagStatus, page });
    items = items.concat(data.items);
    list.replaceChildren(items.length ? caFlagTable(items, open, () => load()) : emptyState('circle-check', 'Tidak ada penanda', 'Prompt yang cocok dengan kata kunci indikasi kejahatan siber muncul di sini.'),
      h('div', { class: 'row wrap' }, h('small', { class: 'muted', text: fmtNum(data.total) + ' penanda' }),
        data.has_more ? btn('Muat lebih banyak', { icon: 'chevron-down', class: 'sm ghost', onClick: () => { page++; return load(true); } }) : null));
  });
  statusSel.addEventListener('change', () => { caState.flagStatus = statusSel.value; load(); });
  const rescan = btn('Pindai ulang 90 hari', { icon: 'rotate', class: 'sm', onClick: async () => {
    const r = await api('admin_caudit_rescan', { days: 90 });
    toast(fmtNum(r.scanned) + ' prompt diperiksa, ' + fmtNum(r.new_flags) + ' penanda baru.', 'success');
    load();
  } });
  load();
  return card('Penanda prompt', 'Prompt chat & API yang cocok dengan kata kunci. Penanda tidak memblokir pengguna; tinjau isi percakapannya lalu tentukan tindakan.',
    h('div', { class: 'stack' }, h('div', { class: 'usage-controls' }, statusSel), list), rescan);
}

function caFlagTable(items, open, reload) {
  return table([
    { label: 'Waktu', render: (f) => h('span', { class: 'nowrap', text: fmtDate(f.created_at) }) },
    { label: 'Pengguna', render: (f) => h('button', { type: 'button', class: 'link-btn', text: f.email, onclick: () => open('users', f.user_id) }) },
    { label: 'Prompt', render: (f) => h('div', { class: 'ca-excerpt' }, h('div', { class: 'row wrap' }, badge(f.source === 'api' ? 'API' : 'Chat', '', true), ...f.keywords.split(', ').map((k) => badge(k, 'warning'))),
      caHighlight(f.excerpt, f.keywords.split(', ')), f.note ? h('small', { class: 'muted', text: 'Catatan: ' + f.note + (f.reviewer ? ' — ' + f.reviewer : '') }) : null) },
    { label: 'Status', render: (f) => caFlagBadge(f.status) },
    { label: '', render: (f) => h('div', { class: 'row nowrap' },
      f.conversation_id ? btn('Buka', { icon: 'eye', class: 'sm', onClick: () => caConversationDialog({ id: f.conversation_id }, f.keywords.split(', ')) }) : null,
      f.api_log_id ? btn('Lihat', { icon: 'eye', class: 'sm', onClick: () => caApiDialog(f.api_log_id, f.user_id, f.keywords.split(', ')) }) : null,
      iconBtn('ellipsis-vertical', 'Ubah status', (event) => openMenu(event.currentTarget, [
        ['Tandai ditinjau', 'check', () => caFlagUpdate(f, 'reviewed', reload)],
        ['Eskalasi', 'triangle-exclamation', () => caFlagUpdate(f, 'escalated', reload)],
        ['Abaikan (salah sasaran)', 'ban', () => caFlagUpdate(f, 'dismissed', reload)],
        ['Buka kembali', 'rotate-left', () => caFlagUpdate(f, 'open', reload)],
      ].map(([label, ic, onClick]) => ({ label, icon: ic, onClick }))))) },
  ], items);
}

async function caFlagUpdate(f, status, reload) {
  const note = await promptDialog({ title: CA_FLAG[status][0] + ' · ' + f.email, label: 'Catatan', value: f.note || CA_FLAG[status][0], placeholder: 'mis. sudah dikonfirmasi, akun dinonaktifkan', confirmLabel: 'Simpan', maxLength: 500 });
  if (note === null || note === undefined) return;
  await api('admin_caudit_flag_update', { id: f.id, status, note });
  toast('Status penanda diperbarui.', 'success');
  reload();
}

/* ---------- pengguna */
async function caUsersView(open, guard) {
  const q = input('search', { placeholder: 'Cari email pengguna…', 'aria-label': 'Cari email pengguna' });
  const list = h('div', { class: 'stack' });
  let page = 1; let items = [];
  const load = guard(async (append = false) => {
    if (!append) { page = 1; items = []; list.replaceChildren(skeletonRows(4)); }
    const data = await api('admin_caudit_users', { q: q.value.trim(), page });
    items = items.concat(data.items);
    list.replaceChildren(items.length ? table([
      { label: 'Pengguna', render: (u) => h('div', { class: 'row nowrap' }, avatar(u.email, 'sm'), h('div', null, h('strong', { text: u.email }), h('small', { class: 'muted', text: (u.role === 'admin' ? 'Admin · ' : '') + (u.active ? 'Aktif' : 'Nonaktif') }))) },
      { label: 'Percakapan', num: true, render: (u) => fmtNum(u.conversations) },
      { label: 'Prompt chat', num: true, render: (u) => fmtNum(u.prompts) },
      { label: 'Request API', num: true, render: (u) => fmtNum(u.api_requests) },
      { label: 'Penanda', num: true, render: (u) => u.open_flags ? badge(String(u.open_flags), 'warning') : '0' },
      { label: 'Chat terakhir', render: (u) => u.last_chat ? relTime(u.last_chat) : '—' },
      { label: '', render: (u) => btn('Periksa', { icon: 'arrow-right', class: 'sm', onClick: () => open('users', u.id) }) },
    ], items) : emptyState('users', 'Tidak ada pengguna', 'Coba kata pencarian lain.'),
    data.has_more ? h('div', null, btn('Muat lebih banyak', { icon: 'chevron-down', class: 'sm ghost', onClick: () => { page++; return load(true); } })) : null);
  });
  q.addEventListener('input', debounce(() => load(), 350));
  load();
  return card('Semua pengguna', 'Diurutkan dari penanda terbanyak, lalu aktivitas chat terakhir.', h('div', { class: 'stack' }, h('div', { class: 'usage-controls' }, q), list));
}

async function caUserView(userId, open, guard) {
  const d = await api('admin_caudit_user', { user_id: userId });
  const u = d.user;
  const back = btn('Semua pengguna', { icon: 'arrow-left', class: 'sm ghost', onClick: () => open('users') });
  const exportBtn = btn('Ekspor bukti (JSON)', { icon: 'file-export', class: 'sm', onClick: guard(async () => {
    const r = await api('admin_caudit_export', { user_id: userId });
    downloadBlob(new Blob([JSON.stringify(r.export, null, 2)], { type: 'application/json' }), 'audit-' + u.email.replace(/[^a-z0-9]+/gi, '-') + '-' + new Date().toISOString().slice(0, 10) + '.json');
    toast('Ekspor diunduh dan tercatat di audit log.', 'success');
  }) });
  const head = card(null, null, h('div', { class: 'ca-userhead' }, avatar(u.email),
    h('div', { class: 'ca-u' }, h('strong', { text: u.email }), h('small', { class: 'muted', text: u.deleted ? 'Akun sudah dihapus — data dari arsip audit' :
      [u.role === 'admin' ? 'Admin' : 'Pengguna', u.active ? 'aktif' : 'nonaktif', 'daftar ' + fmtDate(u.created_at, false), u.verified ? 'email terverifikasi' : 'email belum diverifikasi', u.totp ? '2FA aktif' : null].filter(Boolean).join(' · ') })),
    h('div', { class: 'row wrap' }, back, u.deleted ? null : btn('Kelola akun', { icon: 'user-gear', class: 'sm ghost', onClick: () => navigate('/dashboard/pengguna') }), exportBtn)));

  const flagsBox = h('div');
  guard(async () => {
    const f = await api('admin_caudit_flags', { user_id: userId, status: '' });
    flagsBox.replaceChildren(f.items.length ? caFlagTable(f.items, open, () => open('users', userId)) : emptyState('circle-check', 'Tidak ada penanda untuk pengguna ini'));
  })();

  const convs = d.conversations.length ? table([
    { label: 'Judul', render: (c) => h('div', null, h('strong', { text: c.title }), c.archived ? h('small', { class: 'muted', text: ' · diarsipkan pengguna' }) : null) },
    { label: 'Pesan', num: true, render: (c) => fmtNum(c.messages) },
    { label: 'Penanda', num: true, render: (c) => c.flags ? badge(String(c.flags), 'warning') : '0' },
    { label: 'Terakhir', render: (c) => h('span', { class: 'nowrap', text: fmtDate(c.updated_at) }) },
    { label: '', render: (c) => btn('Baca', { icon: 'eye', class: 'sm', onClick: () => caConversationDialog({ id: c.id }) }) },
  ], d.conversations) : emptyState('comments', 'Belum ada percakapan');

  const archive = d.archive.length ? table([
    { label: 'Judul', render: (a) => a.title },
    { label: 'Kejadian', render: (a) => badge(CA_REASON[a.reason] || a.reason, a.reason === 'delete' || a.reason === 'account_delete' ? 'warning' : '') },
    { label: 'Pesan', num: true, render: (a) => fmtNum(a.messages) },
    { label: 'Waktu', render: (a) => h('span', { class: 'nowrap', text: fmtDate(a.created_at) }) },
    { label: 'Dihapus permanen', render: (a) => fmtDate(a.purge_at, false) },
    { label: '', render: (a) => btn('Baca', { icon: 'eye', class: 'sm', onClick: () => caConversationDialog({ archive_id: a.id }) }) },
  ], d.archive) : emptyState('box-archive', 'Tidak ada arsip', 'Percakapan yang dihapus atau diedit pengguna akan tersimpan di sini.');

  const apiBox = h('div');
  const loadApi = guard(async () => {
    apiBox.replaceChildren(skeletonRows(2));
    apiBox.replaceChildren(await caApiList({ user_id: userId }, guard));
  });
  if (d.api_requests) loadApi(); else apiBox.replaceChildren(emptyState('code', 'Belum ada request API'));

  const security = h('div', { class: 'grid cols-2' },
    card('Login terakhir', null, d.logins.length ? table([
      { label: 'Waktu', render: (l) => h('span', { class: 'nowrap', text: fmtDate(l.created_at) }) },
      { label: 'Hasil', render: (l) => badge(l.outcome, l.outcome === 'success' ? 'success' : 'warning') },
      { label: 'IP', render: (l) => h('code', { class: 'mono', text: l.ip || '—' }) },
      { label: 'Perangkat', render: (l) => parseDevice(l.device || '').name },
    ], d.logins) : emptyState('right-to-bracket', 'Belum ada riwayat login')),
    card('Diblokir moderasi', 'Permintaan yang ditolak sebelum sampai ke model.', d.moderation.length ? table([
      { label: 'Waktu', render: (m) => h('span', { class: 'nowrap', text: fmtDate(m.created_at) }) },
      { label: 'Kategori', render: (m) => badge(m.category, 'danger') },
      { label: 'Cuplikan', render: (m) => h('span', { class: 'ca-excerpt', text: m.excerpt || '' }) },
    ], d.moderation) : emptyState('shield-halved', 'Tidak ada')));

  return h('div', { class: 'stack' }, head,
    card('Penanda', 'Semua status.', flagsBox),
    card('Percakapan (' + fmtNum(d.conversations.length) + ')', 'Isi lengkap dapat dibaca; percakapan yang dibuka tercatat di audit log.', convs),
    card('Arsip: dihapus / diedit pengguna', null, archive),
    card('Prompt API (' + fmtNum(d.api_requests) + ' request)', null, apiBox),
    security);
}

/* ---------- pencarian */
async function caSearchView(open, guard) {
  const q = input('search', { placeholder: 'Kata atau frasa, mis. "sql injection"', required: true, 'aria-label': 'Kata pencarian' });
  const source = selectEl([['chat', 'Chat (prompt pengguna)'], ['chat_ai', 'Chat (termasuk jawaban AI)'], ['api', 'Prompt & jawaban API'], ['archive', 'Arsip terhapus/diedit']], 'chat');
  const from = input('date', { 'aria-label': 'Dari tanggal' });
  const to = input('date', { 'aria-label': 'Sampai tanggal' });
  const list = h('div', { class: 'stack' });
  const submit = btn('Cari', { icon: 'magnifying-glass', class: 'primary', type: 'submit' });
  let page = 1; let items = [];
  const run = guard(async (append = false) => {
    if (q.value.trim().length < 2) return toast('Masukkan minimal 2 karakter.', 'warning');
    if (!append) { page = 1; items = []; list.replaceChildren(skeletonRows(3)); }
    const src = source.value === 'chat_ai' ? 'chat' : source.value;
    const data = await api('admin_caudit_search', { q: q.value.trim(), source: src, include_ai: source.value === 'chat_ai', from: from.value, to: to.value, page });
    items = items.concat(data.items);
    const term = [q.value.trim()];
    list.replaceChildren(items.length ? h('div', { class: 'ca-results' }, items.map((r) => h('article', { class: 'ca-result' },
      h('div', { class: 'row wrap' }, badge(r.source === 'api' ? 'API' : r.source === 'archive' ? 'Arsip · ' + (CA_REASON[r.reason] || r.reason) : r.role === 'assistant' ? 'Jawaban AI' : 'Prompt', '', true),
        h('button', { type: 'button', class: 'link-btn', text: r.email, onclick: () => open('users', r.user_id) }), r.title ? h('small', { class: 'muted', text: r.title }) : null,
        h('small', { class: 'muted nowrap', text: fmtDate(r.created_at) }), h('span', { class: 'spacer' }),
        btn('Buka', { icon: 'eye', class: 'sm', onClick: () => r.source === 'api' ? caApiDialog(r.id, r.user_id, term) : caConversationDialog(r.source === 'archive' ? { archive_id: r.id } : { id: r.conversation_id }, term) })),
      h('div', { class: 'ca-excerpt' }, caHighlight(r.snippet, term))))) : emptyState('magnifying-glass', 'Tidak ditemukan', 'Tidak ada isi yang cocok.'),
    data.has_more ? h('div', null, btn('Muat lebih banyak', { icon: 'chevron-down', class: 'sm ghost', onClick: () => { page++; return run(true); } })) : null);
  });
  const form = h('form', { class: 'usage-controls', novalidate: true }, q, source, from, to, submit);
  form.addEventListener('submit', (event) => { event.preventDefault(); run(); });
  return card('Cari di semua isi', 'Mencari di seluruh pengguna. Setiap kata pencarian tercatat di audit log.', h('div', { class: 'stack' }, form, list));
}

/* ---------- prompt API */
async function caApiView(open, guard) {
  const onlyFlag = switchEl(false, () => reload(), 'Hanya yang ditandai');
  const box = h('div');
  const reload = guard(async () => { box.replaceChildren(skeletonRows(3)); box.replaceChildren(await caApiList({ flagged: onlyFlag.input.checked }, guard, open)); });
  reload();
  return card('Prompt API semua pengguna', 'Isi prompt & jawaban request /v1 (bila penyimpanan aktif di Pengaturan sistem → Audit konten).', h('div', { class: 'stack' }, h('div', { class: 'usage-controls' }, onlyFlag), box));
}

async function caApiList(filter, guard, open) {
  const wrap = h('div', { class: 'stack' });
  let page = 1; let items = [];
  const load = guard(async (append = false) => {
    const data = await api('admin_caudit_api_logs', { ...filter, page });
    items = append ? items.concat(data.items) : data.items;
    wrap.replaceChildren(
      data.stored ? null : callout('info', 'circle-info', 'Penyimpanan isi prompt API nonaktif', 'Hanya metadata yang tercatat. Aktifkan di Pengaturan sistem → Audit konten.'),
      items.length ? table([
        { label: 'Waktu', render: (r) => h('span', { class: 'nowrap', text: fmtDate(r.created_at) }) },
        open ? { label: 'Pengguna', render: (r) => h('button', { type: 'button', class: 'link-btn', text: r.email, onclick: () => open('users', r.user_id) }) } : null,
        { label: 'Endpoint', render: (r) => h('div', null, h('code', { class: 'mono', text: '/v1/' + r.endpoint }), h('small', { class: 'muted', text: ' ' + (r.model || '') + ' · ' + r.status })) },
        { label: 'Prompt', render: (r) => h('div', { class: 'ca-excerpt' }, r.flag ? h('div', { class: 'row wrap' }, ...r.flag.split(', ').map((k) => badge(k, 'warning'))) : null,
          r.prompt ? caHighlight(r.prompt.length > 260 ? r.prompt.slice(-260) : r.prompt, r.flag ? r.flag.split(', ') : []) : h('small', { class: 'muted', text: 'tidak disimpan' })) },
        { label: '', render: (r) => r.prompt || r.response ? btn('Lihat', { icon: 'eye', class: 'sm', onClick: () => caApiShow(r) }) : null },
      ].filter(Boolean), items) : emptyState('code', 'Belum ada request'),
      data.has_more ? h('div', null, btn('Muat lebih banyak', { icon: 'chevron-down', class: 'sm ghost', onClick: () => { page++; return load(true); } })) : null);
  });
  await load();
  return wrap;
}

function caApiShow(r, terms) {
  const t = terms || (r.flag ? r.flag.split(', ') : []);
  openModal({
    title: '/v1/' + r.endpoint + ' · ' + r.email, icon: 'code', wide: true,
    desc: fmtDate(r.created_at) + ' · ' + (r.model || '—') + ' · HTTP ' + r.status + ' · IP ' + (r.ip || '—') + ' · ' + r.key + ' · Request ID ' + (r.request_id || '—'),
    body: [h('h3', { class: 'ca-h', text: 'Prompt' }), h('pre', { class: 'ca-pre' }, caHighlight(r.prompt || '(tidak disimpan)', t)),
      h('h3', { class: 'ca-h', text: 'Jawaban' }), h('pre', { class: 'ca-pre' }, caHighlight(r.response || '(tidak ada / tidak disimpan)', t))],
    actions: [{ label: 'Tutup', class: 'ghost' }],
  });
}

async function caApiDialog(logId, userId, terms) {
  for (let page = 1; page <= 25; page++) {
    const data = await api('admin_caudit_api_logs', { user_id: userId, page });
    const hit = data.items.find((i) => i.id === logId);
    if (hit) return caApiShow(hit, terms);
    if (!data.has_more) break;
  }
  toast('Request tidak ditemukan (mungkin sudah melewati masa simpan).', 'warning');
}

async function caConversationDialog(ref, terms = []) {
  const ctx = openModal({ title: 'Memuat percakapan…', icon: 'comments', wide: true, body: skeletonRows(4), actions: [{ label: 'Tutup', class: 'ghost' }] });
  try {
    const d = await api('admin_caudit_conversation', ref);
    const c = d.conversation;
    ctx.root.querySelector('.modal-head h2').textContent = c.title;
    const meta = c.archived_reason
      ? 'Arsip: ' + (CA_REASON[c.archived_reason] || c.archived_reason) + ' pada ' + fmtDate(c.archived_at) + ' · dihapus permanen ' + fmtDate(c.purge_at, false)
      : 'Dibuat ' + fmtDate(c.created_at) + ' · terakhir ' + fmtDate(c.updated_at);
    ctx.setBody(h('p', { class: 'muted', text: c.email + ' · ' + meta }),
      h('div', { class: 'ca-thread' }, d.messages.map((m) => h('article', { class: 'ca-msg ' + m.role + (m.flag ? ' is-flagged' : '') },
        h('div', { class: 'ca-msg-head' }, h('strong', { text: m.role === 'user' ? 'Pengguna' : 'AI' + (m.model ? ' · ' + m.model : '') }),
          m.note ? badge(m.note, 'warning') : null, m.flag ? badge('Ditandai: ' + m.flag, 'warning') : null,
          h('small', { class: 'muted', text: m.created_at ? fmtDate(m.created_at) : '' })),
        h('div', { class: 'ca-msg-text' }, caHighlight(m.content || '(kosong)', [...terms, ...(m.flag ? m.flag.split(', ') : [])])),
        m.attachments.length ? h('div', { class: 'row wrap' }, m.attachments.map((a) => badge(a.name + ' · ' + fmtBytes(a.size), '', true))) : null))));
  } catch (error) {
    ctx.setBody(callout('danger', 'circle-exclamation', 'Gagal memuat', error.message));
  }
}
