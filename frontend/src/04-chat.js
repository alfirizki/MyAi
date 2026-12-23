/* ---------------------------------------------------------------- chat */

let chatUI = null;

async function showChat() {
  if (!chatUI || !chatUI.root.isConnected) chatUI = await mountChat();
  await chatUI.openFromUrl();
}

function docMeta(name) {
  const ext = (String(name).split('.').pop() || 'txt').toLowerCase();
  const icons = { docx: 'file-word', xlsx: 'file-excel', pptx: 'file-powerpoint', pdf: 'file-pdf', txt: 'file-lines', html: 'file-code', png: 'image', jpg: 'image', webp: 'image' };
  const labels = { docx: 'Dokumen Word', xlsx: 'Spreadsheet Excel', pptx: 'Presentasi PowerPoint', pdf: 'Dokumen PDF', txt: 'Teks biasa', html: 'Halaman HTML', png: 'Gambar PNG', jpg: 'Gambar JPG', webp: 'Gambar WebP' };
  return { ext, icon: icons[ext] || 'file', label: labels[ext] || 'Dokumen' };
}

async function mountChat() {
  const [listData, workspaceData, quotaData, skillData, projectData] = await Promise.all([
    api('list', {}),
    api('workspace_list').catch(() => ({ workspaces: [], current_uuid: null })),
    api('token_status').catch(() => null),
    api('skill_list').catch(() => ({ skills: [] })),
    api('project_list').catch(() => ({ projects: [], limit: 0 })),
  ]);

  const ui = {
    convs: listData.conversations || [],
    hasMore: Boolean(listData.has_more),
    nextOffset: listData.next_offset ?? null,
    workspaces: workspaceData,
    quota: normalizeQuota(quotaData),
    currentUuid: null,
    search: '',
    showArchived: false,
    pending: false,
    attachments: [],
    skills: skillData.skills || [],
    researchLive: Boolean(skillData.research_live),
    imageReady: Boolean(skillData.image_ready),
    skill: null,
    streamOk: true,
    models: skillData.models || [],
    modelChoice: skillData.model_choice !== false,
    modelId: null,
    abort: null,
    searchResults: null,
    projects: projectData.projects || [],
    projectLimit: projectData.limit,
    project: null,        // uuid proyek yang sedang dibuka (filter sidebar & percakapan baru)
    convProject: null,    // proyek percakapan yang sedang dibuka
    showProjects: localStorage.getItem('chatai.projects_open') !== '0',
  };
  const notif = notificationCenter();
  {
    const saved = Number(localStorage.getItem(MODEL_KEY) || 0);
    ui.modelId = ui.modelChoice && ui.models.some((m) => m.id === saved) ? saved : null;
  }
  const skillByCode = (code) => ui.skills.find((item) => item.code === code) || null;

  /* ---------- sidebar */
  const wsButton = h('button', { type: 'button', class: 'ws-switch', 'aria-haspopup': 'menu', 'aria-expanded': 'false' });
  const convScroll = h('nav', { class: 'conv-scroll', 'aria-label': 'Riwayat percakapan' });
  const searchInput = input('search', { placeholder: 'Cari percakapan…', 'aria-label': 'Cari percakapan', autocomplete: 'off' });
  const quotaBox = h('button', { type: 'button', class: 'quota', title: 'Buka Dasbor saya', 'aria-live': 'polite', onclick: () => navigate('/?view=dasbor') });
  const userChip = h('button', { type: 'button', class: 'user-chip', 'aria-haspopup': 'menu', 'aria-expanded': 'false' },
    selfAvatar(),
    h('span', { class: 'uc-text' }, h('strong', { text: state.user.email }), h('small', { text: state.user.role_label || (state.user.role === 'admin' ? 'Administrator' : 'Pengguna') })),
    icon('ellipsis-vertical'));
  const sidebar = h('aside', { class: 'sidebar', id: 'chat-sidebar' },
    h('div', { class: 'sidebar-top' },
      h('div', { class: 'sidebar-brand' },
        h('div', { class: 'logo' }, h('span', { class: 'logo-mark' }, icon('wand-magic-sparkles')), appName()),
        themeToggleButton()),
      wsButton,
      btn('Percakapan baru', { icon: 'pen-to-square', class: 'primary block new-chat', onClick: () => newConversation() })),
    h('div', { class: 'sidebar-search' }, h('div', { class: 'input-wrap' }, icon('magnifying-glass'), searchInput)),
    convScroll,
    h('div', { class: 'sidebar-bottom' }, quotaBox, userChip));

  /* ---------- main */
  const titleEl = h('div', { class: 'title truncate', text: 'Percakapan baru' });
  const convMenuBtn = iconBtn('ellipsis', 'Opsi percakapan', (event) => {
    const conv = findConv(ui.currentUuid);
    if (conv) openMenu(event.currentTarget, convMenuItems(conv));
  });
  const menuToggle = iconBtn('bars', 'Buka menu', () => setNav(true), 'menu-toggle');
  menuToggle.setAttribute('aria-controls', 'chat-sidebar');
  const modelBtn = h('button', { type: 'button', class: 'model-pill model-btn', 'aria-haspopup': 'menu', title: 'Pilih model AI' });
  modelBtn.addEventListener('click', () => {
    if (ui.models.length < 2) return;
    if (!ui.modelChoice) { modelUpgradePrompt(); return; }
    const def = ui.models.find((m) => m.is_default);
    openMenu(modelBtn, [
      { label: 'Otomatis' + (def ? ' (' + def.name + ')' : ''), icon: ui.modelId ? 'circle' : 'circle-check', onClick: () => setModel(null) },
      { sep: true },
      ...ui.models.map((m) => ({ label: m.name + (m.vision ? ' · gambar' : ''), icon: ui.modelId === m.id ? 'circle-check' : 'circle', onClick: () => setModel(m.id) })),
    ]);
  });
  function modelUpgradePrompt() {
    openModal({
      title: 'Pilih model di paket berbayar', icon: 'lock', desc: 'Paket workspace Anda memakai model otomatis yang dipilih admin.',
      body: h('div', { class: 'stack' },
        h('p', { class: 'muted', text: 'Tingkatkan paket untuk memilih sendiri model AI untuk setiap percakapan:' }),
        h('ul', { class: 'check-list' }, ui.models.map((m) => h('li', null, icon('microchip'), h('span', { text: m.name + (m.vision ? ' · bisa membaca gambar' : '') + (m.is_default ? ' · model otomatis' : '') }))))),
      actions: [{ label: 'Nanti', class: 'ghost' }, { label: 'Lihat paket', icon: 'crown', class: 'primary', onClick: () => navigate('/?view=toko&tab=plan') }],
    });
  }
  function setModel(id) {
    ui.modelId = id;
    if (id) localStorage.setItem(MODEL_KEY, String(id)); else localStorage.removeItem(MODEL_KEY);
    renderModel();
  }
  function renderModel() {
    const chosen = ui.models.find((m) => m.id === ui.modelId);
    const locked = !ui.modelChoice && ui.models.length > 1;
    modelBtn.replaceChildren(icon('microchip'), h('span', { class: 'pill-text', text: chosen ? chosen.name : 'Model otomatis' }), locked ? icon('lock', 'xs') : ui.models.length > 1 ? icon('chevron-down', 'xs') : null);
    modelBtn.classList.toggle('is-static', ui.models.length < 2);
    modelBtn.classList.toggle('is-locked', locked);
    modelBtn.title = ui.models.length < 2 ? 'Model AI dipilih otomatis oleh admin' : locked ? 'Pilih model tersedia di paket berbayar' : 'Pilih model AI';
  }
  const projectChip = h('button', { type: 'button', class: 'project-chip', hidden: true, title: 'Basis pengetahuan proyek' });
  projectChip.addEventListener('click', () => {
    const p = ui.convProject || ui.projects.find((x) => x.uuid === ui.project);
    if (p) runBusy(projectChip, () => projectKnowledge(p.uuid, reloadProjects));
  });
  const top = h('header', { class: 'chat-top' }, menuToggle, titleEl, projectChip, h('div', { class: 'spacer' }), modelBtn, notif.bell, convMenuBtn);
  function renderProjectChip() {
    const p = ui.convProject || (ui.currentUuid ? null : ui.projects.find((x) => x.uuid === ui.project));
    projectChip.hidden = !p;
    if (p) projectChip.replaceChildren(h('span', { class: 'pc-dot pc-' + (p.color || 'indigo') }), h('span', { class: 'truncate', text: p.name }), icon('book-open', 'xs'));
  }
  const messagesInner = h('div', { class: 'messages-inner' });
  const messages = h('div', { class: 'messages', role: 'log', 'aria-live': 'polite', 'aria-label': 'Pesan' }, messagesInner);
  const toBottom = h('button', { type: 'button', class: 'scroll-bottom', 'aria-label': 'Gulir ke pesan terbaru', title: 'Ke pesan terbaru', hidden: true }, icon('arrow-down'));
  toBottom.addEventListener('click', () => { messages.scrollTo({ top: messages.scrollHeight, behavior: 'smooth' }); });
  messages.addEventListener('scroll', () => { toBottom.hidden = messages.scrollHeight - messages.scrollTop - messages.clientHeight < 240; }, { passive: true });

  /* ---------- composer */
  const textarea = h('textarea', { rows: 1, placeholder: 'Tulis pesan untuk asisten AI…', 'aria-label': 'Pesan' });
  const fileInput = input('file', { multiple: true, accept: ATTACHMENT_ACCEPT, hidden: true, 'aria-label': 'Pilih lampiran' });
  const attachBtn = iconBtn('paperclip', 'Lampirkan file', () => fileInput.click());
  const templateBtn = iconBtn('bookmark', 'Template prompt (ketik / di awal pesan)', () => openPromptMenu(templateBtn, (body) => insertTemplate(textarea, body)));
  let stopListening = null;
  const micBtn = Speech.canListen() ? iconBtn('microphone', 'Dikte dengan suara', () => toggleMic()) : null;
  function toggleMic() {
    if (stopListening) { stopListening(); return; }
    const base = textarea.value.trim() ? textarea.value.replace(/\s*$/, ' ') : '';
    let finalText = '';
    micBtn.classList.add('is-on');
    micBtn.setAttribute('aria-pressed', 'true');
    stopListening = Speech.listen((fin, interim) => {
      finalText += fin;
      textarea.value = base + finalText + interim;
      autosize();
      updateSend();
    }, () => {
      stopListening = null;
      micBtn.classList.remove('is-on');
      micBtn.setAttribute('aria-pressed', 'false');
      textarea.value = (base + finalText).trimEnd();
      autosize();
      updateSend();
      textarea.focus();
    });
  }
  const sendBtn = h('button', { type: 'submit', class: 'btn primary send', 'aria-label': 'Kirim pesan', title: 'Kirim (Enter)' }, icon('arrow-up'));
  const stopBtn = h('button', { type: 'button', class: 'btn send stop', 'aria-label': 'Hentikan jawaban', title: 'Hentikan (Esc)', hidden: true }, icon('stop'));
  stopBtn.addEventListener('click', () => ui.abort?.abort());
  const fileList = h('ul', { class: 'composer-files', 'aria-label': 'Lampiran dipilih', hidden: true });
  const statusEl = h('div', { class: 'composer-status', role: 'status', hidden: true });
  const composer = h('form', { class: 'composer' }, fileList, textarea,
    h('div', { class: 'composer-tools' }, fileInput, attachBtn, templateBtn, micBtn, h('div', { class: 'spacer' }), stopBtn, sendBtn));
  const composerArea = h('div', { class: 'composer-area' }, h('div', { class: 'composer-inner' }, statusEl, composer,
    h('div', { class: 'composer-foot' },
      h('span', { class: 'cf-hint', text: 'Skill & format file dipilih otomatis dari pesan · Enter kirim · Shift+Enter baris baru' }),
      h('span', { text: 'AI dapat keliru — periksa informasi penting.' }))));

  const main = h('main', { class: 'chat-main' }, top, notif.bannerHost, messages, toBottom, composerArea);
  const backdrop = h('button', { type: 'button', class: 'backdrop', 'aria-label': 'Tutup menu', onclick: () => setNav(false) });
  const root = h('div', { class: 'chat-layout' }, sidebar, backdrop, main);
  appRoot.replaceChildren(root);

  function setNav(open) {
    root.classList.toggle('is-nav-open', open);
    menuToggle.setAttribute('aria-expanded', String(open));
  }

  /* ---------- workspace switcher */
  function renderWorkspace() {
    const list = ui.workspaces.workspaces || [];
    const current = list.find((item) => item.uuid === ui.workspaces.current_uuid) || list[0];
    wsButton.replaceChildren(
      h('span', { class: 'ws-mark', text: initials(current?.name || 'W').slice(0, 1) }),
      h('span', { class: 'ws-text' }, h('strong', { class: 'truncate', text: current?.name || 'Workspace' }), h('small', { text: current ? 'Peran: ' + current.role : 'Workspace pribadi' })),
      icon('chevron-down'));
  }
  wsButton.addEventListener('click', () => {
    const list = ui.workspaces.workspaces || [];
    openMenu(wsButton, [
      { heading: 'Workspace' },
      ...list.map((item) => ({
        label: item.name, hint: item.role, icon: 'building', checked: item.uuid === ui.workspaces.current_uuid,
        onClick: async () => {
          if (item.uuid === ui.workspaces.current_uuid) return;
          await api('workspace_switch', { workspace_uuid: item.uuid });
          toast('Beralih ke ' + item.name + '.', 'success');
          setConversationUrl(null, true);
          chatUI = null;
          await showChat();
        },
      })),
      { sep: true },
      { label: 'Kelola workspace', icon: 'users-gear', onClick: () => navigate('/?view=workspace') },
      { label: 'Buat workspace baru', icon: 'plus', onClick: async () => {
        const name = await promptDialog({ title: 'Workspace baru', label: 'Nama workspace', placeholder: 'mis. Tim Pemasaran', confirmLabel: 'Buat workspace' });
        if (!name) return;
        await api('workspace_create', { name });
        ui.workspaces = await api('workspace_list');
        renderWorkspace();
        toast('Workspace "' + name + '" dibuat.', 'success');
      } },
    ], { align: 'start' });
  });

  /* ---------- user menu */
  userChip.addEventListener('click', () => {
    const pref = getThemePref();
    openMenu(userChip, [
      { head: { title: state.user.email, sub: (state.user.role_label || (state.user.role === 'admin' ? 'Administrator' : 'Pengguna')) + ' · ' + appName() + (appVersion() ? ' ' + appVersion() : '') } },
      { sep: true },
      { label: 'Dasbor saya', icon: 'chart-pie', onClick: () => navigate('/?view=dasbor') },
      { label: 'Pengaturan akun', icon: 'user-gear', onClick: () => navigate('/?view=akun') },
      state.app?.memory !== false ? { label: 'Personalisasi AI & memori', icon: 'brain', onClick: () => navigate('/?view=akun&tab=personal') } : null,
      { label: 'Berkas saya', icon: 'folder-open', onClick: () => navigate('/?view=berkas') },
      { label: 'Toko · beli paket & token', icon: 'store', onClick: () => navigate('/?view=toko') },
      { label: 'Kelola workspace', icon: 'users', onClick: () => navigate('/?view=workspace') },
      { label: 'API & developer', icon: 'key', onClick: () => navigate('/?view=api') },
      { label: 'Bantuan & tiket', icon: 'life-ring', onClick: () => navigate('/?view=bantuan') },
      state.app?.referral ? { label: 'Ajak teman (referral)', icon: 'gift', onClick: () => navigate('/?view=referral') } : null,
      state.user.staff ? { label: state.user.role === 'admin' ? 'Dashboard admin' : 'Dashboard staf', icon: 'gauge-high', onClick: () => navigate('/dashboard') } : null,
      { sep: true },
      { heading: 'Tema' },
      { label: 'Terang', icon: 'sun', checked: pref === 'light', onClick: () => setTheme('light') },
      { label: 'Gelap', icon: 'moon', checked: pref === 'dark', onClick: () => setTheme('dark') },
      { label: 'Ikuti sistem', icon: 'circle-half-stroke', checked: pref === 'system', onClick: () => setTheme('system') },
      { sep: true },
      { label: 'Keluar', icon: 'right-from-bracket', danger: true, onClick: logout },
    ], { placement: 'top', align: 'start' });
  });

  /* ---------- quota */
  function renderQuota() {
    const q = ui.quota;
    const meter = h('div', { class: 'meter' }, h('i'));
    let value = 'Tidak tersedia';
    let sub = 'Bulan berjalan (WIB)';
    const ws = q.ws;
    const personal = q.known && !q.unlimited;
    if (!personal && ws && ws.limit !== null) {
      // Batas yang berlaku: kuota token paket workspace (+ token tambahan dari Toko).
      const left = ws.remaining + ws.wallet;
      value = fmtCompact(left) + ' tersisa';
      const pct = ws.used / Math.max(1, ws.limit) * 100;
      meter.firstChild.style.width = Math.min(100, pct) + '%';
      if (left <= 0 || pct >= 90) meter.classList.add('danger'); else if (pct >= 70) meter.classList.add('warn');
      sub = ws.remaining <= 0 && ws.wallet > 0 ? 'Kuota paket habis · memakai token tambahan'
        : 'Paket ' + fmtCompact(ws.used) + ' / ' + fmtCompact(ws.limit) + (ws.wallet > 0 ? ' · +' + fmtCompact(ws.wallet) + ' tambahan' : '')
          + (ws.resets_at ? ' · reset ' + fmtDate(ws.resets_at, false) : ws.period === 'cycle' ? ' · siklus mulai saat dipakai' : '');
      quotaBox.replaceChildren(h('div', { class: 'quota-head' }, h('span', null, icon('gauge-high'), ' Kuota token'), h('strong', { text: value })), meter, h('small', { text: sub }));
      if (left <= 0) setStatus('warn', 'Kuota token paket workspace bulan ini habis. Beli paket token di Toko atau tingkatkan paket.');
      return;
    }
    if (q.known && q.unlimited) {
      value = 'Tak terbatas';
      meter.hidden = true;
      if (q.used !== undefined && q.used !== null) sub = fmtNum(q.used) + ' token terpakai bulan ini';
    } else if (q.known) {
      const pct = Math.max(0, q.pct);
      value = pct.toLocaleString('id-ID', { maximumFractionDigits: 1 }) + '%';
      meter.firstChild.style.width = Math.min(100, pct) + '%';
      if (pct >= 90) meter.classList.add('danger'); else if (pct >= 70) meter.classList.add('warn');
      if (q.limit) sub = fmtCompact(q.used) + ' / ' + fmtCompact(q.limit) + ' token';
    } else meter.hidden = true;
    quotaBox.replaceChildren(h('div', { class: 'quota-head' }, h('span', null, icon('gauge-high'), ' Kuota token'), h('strong', { text: value })), meter, h('small', { text: sub }));
    if (q.blocked || (q.known && q.pct >= 100)) setStatus('warn', 'Kuota token akun bulan ini telah habis. Hubungi admin untuk menambah batas.');
  }
  async function refreshQuota(fromResult) {
    if (fromResult) ui.quota = normalizeQuota(fromResult);
    try { ui.quota = normalizeQuota(await api('token_status')); } catch { /* biarkan */ }
    renderQuota();
  }

  /* ---------- conversation list */
  function findConv(uuid) {
    return ui.convs.find((item) => String(item.uuid || '').toLowerCase() === uuid);
  }
  function convMenuItems(conv) {
    const pinned = Number(conv.pinned) === 1;
    const archived = Number(conv.archived) === 1;
    return [
      { label: 'Ganti nama', icon: 'pen', onClick: () => renameConv(conv) },
      { label: pinned ? 'Lepas sematan' : 'Sematkan', icon: 'thumbtack', onClick: () => updateConv(conv, { pinned: pinned ? 0 : 1 }, pinned ? 'Sematan dilepas.' : 'Percakapan disematkan.') },
      { label: archived ? 'Keluarkan dari arsip' : 'Arsipkan', icon: 'box-archive', onClick: () => updateConv(conv, { archived: archived ? 0 : 1 }, archived ? 'Percakapan dipulihkan.' : 'Percakapan diarsipkan.') },
      { label: 'Bagikan tautan', icon: 'share-nodes', onClick: () => shareConv(conv) },
      { label: 'Salin tautan pribadi', icon: 'link', onClick: () => copyText(location.origin + conversationUrl(conv.uuid), 'Tautan disalin (hanya dapat dibuka oleh Anda).') },
      { label: 'Ekspor Markdown', icon: 'file-arrow-down', onClick: () => exportConv(conv) },
      { label: conv.project_uuid ? 'Pindahkan / keluarkan dari proyek' : 'Pindahkan ke proyek', icon: 'folder-tree', onClick: () => moveConv(conv) },
      { sep: true },
      { label: 'Hapus', icon: 'trash-can', danger: true, onClick: () => deleteConv(conv) },
    ];
  }
  function convRow(conv) {
    const uuid = String(conv.uuid || '').toLowerCase();
    const active = uuid && uuid === ui.currentUuid;
    const row = h('div', { class: 'conv' + (active ? ' is-active' : '') });
    const open = h('button', { type: 'button', class: 'conv-open', title: conv.title, 'aria-current': active ? 'page' : null },
      conv.project_uuid && !ui.project ? h('span', { class: 'pc-dot sm pc-' + (conv.project_color || 'indigo'), title: conv.project_name || 'Proyek' })
        : icon(Number(conv.pinned) ? 'thumbtack' : Number(conv.archived) ? 'box-archive' : 'message'), h('span', { text: conv.title || 'Tanpa judul' }));
    open.addEventListener('click', () => {
      if (!isUuid(conv.uuid)) return toast('UUID percakapan tidak tersedia.', 'error');
      setNav(false);
      if (uuid === ui.currentUuid) return;
      setConversationUrl(uuid);
      openFromUrl().catch(reportError);
    });
    const more = iconBtn('ellipsis', 'Opsi untuk ' + (conv.title || 'percakapan'), (event) => {
      row.classList.add('menu-open');
      openMenu(event.currentTarget, convMenuItems(conv), { onClose: () => row.classList.remove('menu-open') });
    }, 'sm');
    row.append(open, more);
    return row;
  }
  /* ---------- proyek */
  async function reloadProjects() {
    const d = await api('project_list').catch(() => null);
    if (d) { ui.projects = d.projects || []; ui.projectLimit = d.limit; }
    if (ui.project && !ui.projects.some((p) => p.uuid === ui.project)) ui.project = null;
    renderConvs();
    renderProjectChip();
  }
  async function reloadList() {
    const data = await api('list', ui.project ? { project: ui.project } : {});
    ui.convs = data.conversations || [];
    ui.hasMore = Boolean(data.has_more);
    ui.nextOffset = data.next_offset ?? null;
    renderConvs();
  }
  async function openProject(uuid) {
    ui.project = uuid;
    await reloadList();
    if (ui.currentUuid) { setConversationUrl(null); await openFromUrl(); }
    else { renderProjectChip(); messagesInner.replaceChildren(welcome()); }
    setNav(false);
  }
  function projectMenu(p) {
    return [
      { label: 'Basis pengetahuan (file)', icon: 'book-open', onClick: () => projectKnowledge(p.uuid, reloadProjects) },
      { label: 'Pengaturan proyek', icon: 'gear', onClick: () => projectEditor(p, () => reloadProjects()) },
      { sep: true },
      { label: 'Hapus proyek', icon: 'trash-can', danger: true, onClick: async () => {
        const ok = await confirmDialog({ title: 'Hapus proyek "' + p.name + '"?', text: 'File basis pengetahuan proyek dihapus permanen. Percakapan di dalamnya tetap ada (dikeluarkan dari proyek).', confirmLabel: 'Hapus proyek', danger: true });
        if (!ok) return;
        await api('project_delete', { uuid: p.uuid });
        if (ui.project === p.uuid) { ui.project = null; await reloadList(); }
        ui.convs.forEach((c) => { if (c.project_uuid === p.uuid) c.project_uuid = null; });
        await reloadProjects();
        toast('Proyek dihapus.', 'success');
      } },
    ];
  }
  function projectsGroup() {
    const add = iconBtn('plus', 'Proyek baru', () => {
      if (ui.projectLimit !== null && ui.projectLimit !== undefined && ui.projects.length >= ui.projectLimit) {
        return storePrompt(ui.projectLimit === 0 ? 'Proyek belum termasuk paket workspace Anda.' : 'Batas ' + ui.projectLimit + ' proyek untuk paket Anda tercapai. Tingkatkan paket untuk menambah proyek.');
      }
      projectEditor(null, async (p) => { await reloadProjects(); await openProject(p.uuid); });
    }, 'sm');
    const toggle = h('button', { type: 'button', class: 'link-btn small', text: ui.showProjects ? 'Sembunyikan' : 'Tampilkan (' + ui.projects.length + ')' });
    toggle.addEventListener('click', () => { ui.showProjects = !ui.showProjects; localStorage.setItem('chatai.projects_open', ui.showProjects ? '1' : '0'); renderConvs(); });
    const rows = ui.projects.map((p) => {
      const active = ui.project === p.uuid;
      const row = h('div', { class: 'conv project-row' + (active ? ' is-active' : '') });
      const open = h('button', { type: 'button', class: 'conv-open', title: p.description || p.name, 'aria-current': active ? 'true' : null },
        h('span', { class: 'pc-dot pc-' + (p.color || 'indigo') }), h('span', { text: p.name }), h('small', { class: 'conv-count', text: p.conversations ? String(p.conversations) : '' }));
      open.addEventListener('click', () => openProject(active ? null : p.uuid).catch(reportError));
      const more = iconBtn('ellipsis', 'Opsi proyek ' + p.name, (event) => {
        row.classList.add('menu-open');
        openMenu(event.currentTarget, projectMenu(p), { onClose: () => row.classList.remove('menu-open') });
      }, 'sm');
      row.append(open, more);
      return row;
    });
    return h('div', { class: 'conv-group' }, h('div', { class: 'conv-group-title' }, icon('folder-tree'), 'Proyek', h('span', { class: 'spacer' }), ui.projects.length ? toggle : null, add),
      ui.showProjects ? rows : null,
      !ui.projects.length ? h('small', { class: 'sidebar-hint', text: 'Kelompokkan percakapan dengan instruksi & file bersama.' }) : null);
  }
  async function moveConv(conv) {
    if (!ui.projects.length) return toast('Buat proyek dulu dari tombol + di bagian Proyek.', 'info');
    const sel = selectEl([['', '— Tanpa proyek —'], ...ui.projects.map((p) => [p.uuid, p.name])], conv.project_uuid || '');
    openModal({
      title: 'Pindahkan ke proyek', icon: 'folder-tree', desc: conv.title,
      body: field('Proyek', sel, 'Percakapan memakai instruksi & basis pengetahuan proyek tujuan mulai pesan berikutnya.'),
      actions: [{ label: 'Batal', class: 'ghost' }, { label: 'Pindahkan', class: 'primary', submit: true, onClick: async () => {
        const r = await api('conversation_move', { conversation: conv.uuid, uuid: sel.value });
        conv.project_uuid = r.project?.uuid || null;
        conv.project_name = r.project?.name || null;
        conv.project_color = r.project?.color || null;
        if (String(conv.uuid).toLowerCase() === ui.currentUuid) { ui.convProject = r.project; renderProjectChip(); }
        if (ui.project && conv.project_uuid !== ui.project) ui.convs = ui.convs.filter((c) => c !== conv);
        await reloadProjects();
        toast(r.project ? 'Dipindahkan ke ' + r.project.name + '.' : 'Dikeluarkan dari proyek.', 'success');
      } }],
    });
  }

  function renderConvs() {
    const q = ui.search.trim().toLowerCase();
    const local = ui.convs.filter((conv) => !q || String(conv.title || '').toLowerCase().includes(q));
    const known = new Set(local.map((c) => c.uuid));
    const items = q && ui.searchResults ? [...local, ...ui.searchResults.filter((c) => !known.has(c.uuid))] : local;
    const pinned = items.filter((c) => Number(c.pinned) && !Number(c.archived));
    const recent = items.filter((c) => !Number(c.pinned) && !Number(c.archived));
    const archived = items.filter((c) => Number(c.archived));
    convScroll.replaceChildren(projectsGroup());
    const activeProject = ui.projects.find((p) => p.uuid === ui.project);
    if (activeProject) {
      convScroll.append(h('div', { class: 'project-filter' }, h('span', { class: 'pc-dot pc-' + activeProject.color }), h('strong', { class: 'truncate', text: activeProject.name }),
        iconBtn('book-open', 'Basis pengetahuan', () => projectKnowledge(activeProject.uuid, reloadProjects), 'sm'),
        iconBtn('xmark', 'Tampilkan semua percakapan', () => openProject(null), 'sm')));
    }
    if (!items.length) {
      convScroll.append(h('div', { class: 'sidebar-empty' }, q ? 'Tidak ada percakapan yang cocok dengan "' + ui.search + '".' : activeProject ? 'Belum ada percakapan di proyek ini. Tulis pesan untuk memulai.' : 'Belum ada percakapan. Mulai dengan menulis pesan.'));
    }
    if (pinned.length) convScroll.append(h('div', { class: 'conv-group' }, h('div', { class: 'conv-group-title' }, icon('thumbtack'), 'Disematkan'), pinned.map(convRow)));
    if (recent.length) convScroll.append(h('div', { class: 'conv-group' }, h('div', { class: 'conv-group-title' }, icon('clock-rotate-left'), 'Terbaru'), recent.map(convRow)));
    if (archived.length) {
      const toggle = h('button', { type: 'button', class: 'link-btn small', text: ui.showArchived ? 'Sembunyikan' : 'Tampilkan (' + archived.length + ')' });
      toggle.addEventListener('click', () => { ui.showArchived = !ui.showArchived; renderConvs(); });
      convScroll.append(h('div', { class: 'conv-group' }, h('div', { class: 'conv-group-title' }, icon('box-archive'), 'Arsip', toggle), ui.showArchived ? archived.map(convRow) : null));
    }
    if (ui.hasMore && !q) {
      convScroll.append(h('div', { class: 'conv-more' }, btn('Muat lebih banyak', {
        icon: 'angles-down', class: 'ghost sm', onClick: async () => {
          const more = await api('list', { offset: ui.nextOffset, ...(ui.project ? { project: ui.project } : {}) });
          const known = new Set(ui.convs.map((c) => c.uuid));
          ui.convs.push(...(more.conversations || []).filter((c) => !known.has(c.uuid)));
          ui.hasMore = Boolean(more.has_more);
          ui.nextOffset = more.next_offset ?? null;
          renderConvs();
        },
      })));
    }
  }
  let searchToken = 0;
  searchInput.addEventListener('input', debounce(async () => {
    ui.search = searchInput.value;
    ui.searchResults = null;
    renderConvs();
    const q = ui.search.trim();
    if (q.length < 2) return;
    const token = ++searchToken;
    try {
      const found = await api('list', { q, archived: 'all' });
      if (token !== searchToken) return;
      ui.searchResults = found.conversations || [];
      renderConvs();
    } catch { /* pencarian lokal tetap tampil */ }
  }, 250));

  async function exportConv(conv) {
    const result = await api('messages', { uuid: conv.uuid });
    const title = result.conversation?.title || conv.title || 'Percakapan';
    const lines = ['# ' + title, '', '_Diekspor ' + fmtDate(new Date()) + '_', ''];
    for (const m of result.messages || []) {
      lines.push('## ' + (m.role === 'user' ? 'Anda' : 'Asisten') + (m.created_at ? ' · ' + fmtDate(m.created_at) : ''), '', String(m.content || ''), '');
      if (m.stopped) lines.push('*(Dihentikan oleh pengguna)*', '');
      if (m.sources?.length) lines.push(...m.sources.map((src, i) => '[' + (i + 1) + '] ' + (src.title || src.url) + ' — ' + src.url), '');
    }
    const safe = title.replace(/[^\p{L}\p{N} _-]+/gu, '').trim().slice(0, 60) || 'percakapan';
    downloadBlob(new Blob([lines.join('\n')], { type: 'text/markdown;charset=utf-8' }), safe + '.md');
    toast('Percakapan diekspor.', 'success');
  }
  async function renameConv(conv) {
    const title = await promptDialog({ title: 'Ganti nama percakapan', label: 'Judul', value: conv.title || '', maxLength: 120 });
    if (!title || title === conv.title) return;
    await updateConv(conv, { title }, 'Judul diperbarui.');
  }
  async function updateConv(conv, changes, message) {
    await apiOptional('conversationUpdate', Object.assign({ uuid: conv.uuid }, changes));
    Object.assign(conv, changes);
    renderConvs();
    if (String(conv.uuid).toLowerCase() === ui.currentUuid) titleEl.textContent = conv.title;
    toast(message, 'success');
  }
  async function deleteConv(conv) {
    const ok = await confirmDialog({ title: 'Hapus percakapan?', text: '"' + (conv.title || 'Tanpa judul') + '" beserta pesan dan lampirannya akan dihapus permanen.', confirmLabel: 'Hapus', danger: true });
    if (!ok) return;
    await api('delete', isUuid(conv.uuid) ? { uuid: conv.uuid } : { id: conv.id });
    ui.convs = ui.convs.filter((item) => item !== conv);
    if (String(conv.uuid).toLowerCase() === ui.currentUuid) {
      setConversationUrl(null, true);
      await openFromUrl();
    } else renderConvs();
    toast('Percakapan dihapus.', 'success');
  }
  function shareConv(conv) {
    const ttl = selectEl([[3600, '1 jam'], [86400, '24 jam'], [604800, '7 hari'], [2592000, '30 hari']], 86400);
    const result = h('div');
    openModal({
      title: 'Bagikan percakapan', icon: 'share-nodes',
      desc: 'Membuat snapshot hanya-baca yang dapat dibuka siapa pun yang memiliki tautan, sampai kedaluwarsa.',
      body: [field('Masa berlaku tautan', ttl), callout('info', 'circle-info', null, 'Snapshot tidak ikut berubah saat percakapan dilanjutkan. Lampiran privat tidak ikut dibagikan.'), result],
      actions: [
        { label: 'Cabut tautan', class: 'danger-ghost', icon: 'link-slash', onClick: async () => {
          await apiOptional('shareRevoke', { uuid: conv.uuid });
          toast('Tautan berbagi dicabut.', 'success');
        } },
        { label: 'Buat tautan', class: 'primary', icon: 'link', submit: true, onClick: async () => {
          const res = await apiOptional('shareCreate', { uuid: conv.uuid, ttl_seconds: Number(ttl.value) });
          const share = res.share || res;
          const url = share.url || (share.token ? location.origin + '/?share=' + share.token : '');
          result.replaceChildren(h('div', { class: 'secret-box' }, h('span', { text: url || 'Tautan dibuat.' }), url ? iconBtn('copy', 'Salin tautan', () => copyText(url, 'Tautan berbagi disalin.'), 'sm') : null),
            share.expires_at ? h('small', { class: 'hint', text: 'Kedaluwarsa ' + fmtDate(share.expires_at) }) : null);
          return false;
        } },
      ],
    });
  }

  /* ---------- messages */
  function attachmentPills(attachments) {
    if (!attachments?.length) return null;
    return h('ul', { class: 'att-list', 'aria-label': 'Lampiran' }, attachments.map((att) =>
      h('li', { class: 'att-pill' }, icon(att.kind === 'image' ? 'image' : 'file-lines'), h('span', { class: 'truncate', text: String(att.name || 'Lampiran') }), h('small', { text: fmtBytes(Number(att.size) || 0) }))));
  }
  function docCard(documentFile, markdown) {
    const safeName = DOC_EXT_RE.test(documentFile.name) ? documentFile.name : 'dokumen.txt';
    const meta = docMeta(safeName);
    const dl = btn('Unduh', {
      icon: 'download', class: 'sm', onClick: async () => downloadBlob(await documentBlob(documentFile.message_id), safeName),
    });
    const preview = btn('Pratinjau', { icon: 'eye', class: 'sm ghost', onClick: () => openPreview({ ...documentFile, name: safeName, markdown }) });
    const size = Number(documentFile.size) ? ' · ' + fmtBytes(Number(documentFile.size)) : '';
    return h('div', { class: 'doc-card' }, h('div', { class: 'doc-icon ' + meta.ext }, icon(meta.icon)),
      h('div', { class: 'doc-text' }, h('strong', { class: 'truncate', text: safeName }), h('small', { text: meta.label + size })), h('div', { class: 'doc-actions' }, preview, dl));
  }
  function skillBadge(code) {
    const skill = skillByCode(code);
    if (!code) return null;
    return h('span', { class: 'skill-badge' }, icon(skill?.icon || 'wand-magic-sparkles'), h('span', { text: skill?.name || code }));
  }
  function messageEl(role, content, attachments = [], documentFile = null, extra = {}) {
    const isUser = role === 'user';
    const body = h('div', { class: 'msg-body' });
    const meta = [];
    if (!isUser && extra.model) meta.push(extra.model);
    if (extra.created_at) meta.push(fmtDate(extra.created_at));
    body.append(h('div', { class: 'msg-name' }, isUser ? 'Anda' : 'Asisten', extra.skill ? skillBadge(extra.skill) : null,
      meta.length ? h('small', { class: 'msg-meta', text: meta.join(' · ') }) : null));
    const contentEl = isUser ? h('div', { class: 'msg-content', text: content }) : h('div', { class: 'msg-content' }, renderMarkdown(content));
    body.append(contentEl);
    const pills = attachmentPills(attachments);
    if (pills) body.append(pills);
    if (documentFile) {
      if (documentFile.kind === 'image') body.append(generatedImage(documentFile, (blob) => openPreview({ ...documentFile }, blob)), docCard(documentFile, content));
      else body.append(docCard(documentFile, content));
    }
    const sources = sourcesList(extra.sources);
    if (sources) body.append(sources);
    else if (extra.research_error) body.append(h('div', { class: 'msg-research-note', role: 'note' }, icon('globe'), h('span', { text: extra.research_error + ' Jawaban dibuat tanpa sumber web terkini.' })));
    if (extra.stopped) body.append(h('div', { class: 'msg-stopped' }, icon('circle-stop'), 'Dihentikan oleh pengguna'));
    const article = h('article', { class: 'msg ' + (isUser ? 'user' : 'assistant') + (extra.stopped ? ' is-stopped' : '') }, h('div', { class: 'msg-avatar', 'aria-hidden': 'true' }, icon('wand-magic-sparkles')), body);
    if (extra.id) article.dataset.id = String(extra.id);
    if (content || extra.id) body.append(msgActions(article, isUser, content, extra));
    return article;
  }
  function msgActions(article, isUser, content, extra) {
    const bar = h('div', { class: 'msg-actions' });
    if (content) bar.append(iconBtn('copy', 'Salin pesan', () => copyText(content, 'Pesan disalin.'), 'sm'));
    if (!extra.id) return bar;
    if (isUser) {
      bar.append(iconBtn('bookmark', 'Simpan sebagai template', () => promptEditor(null, null, content), 'sm'));
      bar.append(iconBtn('pen', 'Edit pesan', () => startEdit(article, content), 'sm edit-btn'));
      return bar;
    }
    if (Speech.canSpeak() && content) {
      const speak = iconBtn('volume-high', 'Bacakan jawaban', () => Speech.toggle(content, speak), 'sm speak-btn');
      bar.append(speak);
    }
    const up = iconBtn('thumbs-up', 'Jawaban membantu', () => sendFeedback(1), 'sm fb-btn');
    const down = iconBtn('thumbs-down', 'Jawaban kurang membantu', () => sendFeedback(-1), 'sm fb-btn');
    let current = Number(extra.feedback) || 0;
    const paint = () => {
      up.classList.toggle('is-on', current === 1); up.setAttribute('aria-pressed', String(current === 1));
      down.classList.toggle('is-on', current === -1); down.setAttribute('aria-pressed', String(current === -1));
    };
    async function sendFeedback(value) {
      const next = current === value ? 0 : value;
      await api('message_feedback', { message_id: extra.id, value: next });
      current = next;
      paint();
      if (next) toast(next === 1 ? 'Terima kasih atas umpan baliknya.' : 'Terima kasih, masukan Anda membantu kami memperbaiki jawaban.', 'success');
    }
    paint();
    bar.append(up, down, iconBtn('rotate-right', 'Buat ulang jawaban', () => rerun(article, null), 'sm regen-btn'));
    return bar;
  }
  /** Tombol buat ulang hanya di jawaban terakhir; edit/buat ulang disembunyikan saat sedang menjawab. */
  function refreshActions() {
    const answers = messagesInner.querySelectorAll('.msg.assistant');
    const last = answers[answers.length - 1];
    for (const el of answers) { const b = el.querySelector('.regen-btn'); if (b) b.hidden = el !== last || ui.pending; }
    for (const b of messagesInner.querySelectorAll('.edit-btn')) b.hidden = ui.pending;
  }
  function startEdit(article, original) {
    if (ui.pending || article.classList.contains('is-editing')) return;
    const contentEl = article.querySelector('.msg-content');
    const area = h('textarea', { class: 'msg-edit', rows: 3, 'aria-label': 'Edit pesan', maxlength: 20000 });
    area.value = original;
    const cancel = btn('Batal', { class: 'ghost sm' });
    const save = btn('Simpan & kirim ulang', { icon: 'paper-plane', class: 'primary sm' });
    const later = article.nextElementSibling ? h('small', { class: 'msg-edit-hint' }, icon('circle-info'), 'Semua jawaban dan pesan setelah ini akan dihapus, lalu AI menjawab ulang dari pesan yang diedit.') : null;
    const form = h('div', { class: 'msg-edit-wrap' }, area, later, h('div', { class: 'row end' }, cancel, save));
    article.classList.add('is-editing');
    contentEl.hidden = true;
    contentEl.after(form);
    const close = () => { form.remove(); contentEl.hidden = false; article.classList.remove('is-editing'); };
    cancel.addEventListener('click', close);
    area.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') close();
      if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) { event.preventDefault(); save.click(); }
    });
    save.addEventListener('click', () => {
      const text = area.value.trim();
      if (!text) return toast('Pesan tidak boleh kosong.', 'warning');
      close();
      if (text === original) return;
      rerun(article, text);
    });
    area.focus();
    area.setSelectionRange(area.value.length, area.value.length);
  }
  function typingEl() {
    return h('article', { class: 'msg assistant', role: 'status' }, h('div', { class: 'msg-avatar', 'aria-hidden': 'true' }, icon('wand-magic-sparkles')),
      h('div', { class: 'msg-body' }, h('div', { class: 'msg-name', text: 'Asisten' }),
        h('div', { class: 'row' }, h('span', { class: 'typing', 'aria-hidden': 'true' }, h('i'), h('i'), h('i')), h('span', { class: 'typing-label', text: ui.attachments.length ? 'Memproses lampiran…' : 'Sedang mengetik…' }))));
  }
  function scrollBottom(force = false) {
    const near = messages.scrollHeight - messages.scrollTop - messages.clientHeight < 160;
    if (force || near) requestAnimationFrame(() => { messages.scrollTop = messages.scrollHeight; });
  }
  const SKILL_EXAMPLES = {
    'ui-frontend': 'Buatkan landing page produk kopi dengan hero, fitur, harga, dan FAQ',
    ppt: 'Buatkan presentasi 6 slide tentang strategi pemasaran digital',
    office: 'Buatkan surat penawaran kerja sama resmi untuk PT Maju Jaya',
    research: 'Cari berita terbaru tentang tren kendaraan listrik di Indonesia',
    image: 'Buatkan gambar logo kedai kopi bergaya minimalis warna cokelat',
    backend: 'Buatkan endpoint REST CodeIgniter 4 untuk CRUD produk dengan validasi',
    file: 'Ringkas file yang saya lampirkan menjadi poin-poin penting',
  };
  function useExample(text, needFile) {
    textarea.value = text;
    autosize();
    updateSend();
    textarea.focus();
    if (needFile) fileInput.click();
  }
  function welcome() {
    const visible = ui.skills.filter((skill) => (skill.capability !== 'image' || ui.imageReady));
    const skillCards = visible.length ? h('div', { class: 'skill-cards' }, visible.map((skill) => {
      const example = SKILL_EXAMPLES[skill.code] || String(skill.placeholder || '').replace(/^Contoh:\s*/i, '');
      const card = h('button', { type: 'button', class: 'skill-card', title: 'Contoh: ' + example }, h('span', { class: 'sk-icon' }, icon(skill.icon || 'wand-magic-sparkles')),
        h('span', { class: 'sk-text' }, h('strong', { text: skill.name }), h('small', { text: skill.description || '' })));
      card.addEventListener('click', () => useExample(example, skill.code === 'file'));
      return card;
    })) : null;
    const suggestions = [
      ['file-powerpoint', 'Buat presentasi 5 slide tentang perkembangan AI'],
      ['file-excel', 'Buat tabel anggaran bulanan sederhana dalam Excel'],
      ['file-pdf', 'Ringkas dokumen PDF yang saya lampirkan', true],
      ['lightbulb', 'Jelaskan perbedaan machine learning dan deep learning'],
    ];
    const proj = ui.projects.find((p) => p.uuid === ui.project);
    if (proj) {
      return h('div', { class: 'welcome' },
        h('span', { class: 'logo-mark pc-bg-' + proj.color }, icon('folder-tree')),
        h('h2', { text: proj.name }),
        h('p', { text: (proj.description ? proj.description + ' · ' : '') + 'Percakapan baru di proyek ini memakai instruksi proyek' + (proj.files ? ' dan ' + proj.files + ' file basis pengetahuan.' : '. Tambahkan file agar AI bisa menjawab dari dokumen Anda.') }),
        h('div', { class: 'row wrap center' },
          btn('Basis pengetahuan', { icon: 'book-open', class: 'sm', onClick: () => projectKnowledge(proj.uuid, reloadProjects) }),
          btn('Pengaturan proyek', { icon: 'gear', class: 'sm ghost', onClick: () => projectEditor(proj, () => reloadProjects()) })));
    }
    return h('div', { class: 'welcome' },
      h('span', { class: 'logo-mark' }, icon('wand-magic-sparkles')),
      h('h2', { text: 'Apa yang bisa saya bantu hari ini?' }),
      h('p', { text: 'Tulis saja kebutuhan Anda — skill dan format file (DOCX, XLSX, PPTX, PDF, HTML, TXT) dipilih otomatis dari pesan. Klik kartu di bawah untuk contoh.' }),
      skillCards,
      h('div', { class: 'suggestions' }, suggestions.map(([ic, text, needFile]) => {
        const chip = h('button', { type: 'button', class: 'chip' }, icon(ic), h('span', { text }));
        chip.addEventListener('click', () => useExample(text, needFile));
        return chip;
      })));
  }
  function notice(iconName, title, text) {
    return h('div', { class: 'notice-page' }, emptyState(iconName, title, text, btn('Mulai percakapan baru', { icon: 'plus', class: 'primary', onClick: () => newConversation() })));
  }

  async function newConversation() {
    setNav(false);
    setConversationUrl(null);
    await openFromUrl();
    textarea.focus();
  }

  let loadToken = 0;
  async function openFromUrl() {
    const token = ++loadToken;
    const uuid = uuidFromUrl();
    ui.currentUuid = uuid;
    renderConvs();
    clearStatus();
    const invalid = hasInvalidConversationUrl();
    const conv = uuid ? findConv(uuid) : null;
    titleEl.textContent = uuid ? (conv?.title || 'Percakapan') : 'Percakapan baru';
    convMenuBtn.hidden = !conv;
    setComposerEnabled(!invalid);
    if (invalid) {
      messagesInner.replaceChildren(notice('link-slash', 'Tautan percakapan tidak valid', 'Gunakan tautan UUID percakapan yang lengkap.'));
      setComposerEnabled(false);
      return;
    }
    ui.convProject = null;
    renderProjectChip();
    if (!uuid) {
      messagesInner.replaceChildren(welcome());
      document.title = appName();
      return;
    }
    messagesInner.replaceChildren(skeletonRows(4));
    try {
      const result = await api('messages', { uuid });
      if (token !== loadToken) return;
      ui.convProject = result.conversation?.project || null;
      renderProjectChip();
      const byMessage = new Map();
      for (const att of result.attachments || []) {
        const key = String(att.message_id);
        if (!byMessage.has(key)) byMessage.set(key, []);
        byMessage.get(key).push(att);
      }
      const docs = new Map((result.documents || []).map((file) => [String(file.message_id), file]));
      messagesInner.replaceChildren(...(result.messages || []).map((m) => messageEl(m.role, m.content, byMessage.get(String(m.id)) || [], docs.get(String(m.id)),
        { id: m.id, skill: m.skill, sources: m.sources, research_error: m.research_error, feedback: m.feedback, stopped: m.stopped, model: m.model, created_at: m.created_at })));
      if (!result.messages?.length) messagesInner.replaceChildren(welcome());
      refreshActions();
      document.title = (conv?.title || 'Percakapan') + ' · ' + appName();
      scrollBottom(true);
    } catch (error) {
      if (token !== loadToken) return;
      if (error.status !== 404) throw error;
      convMenuBtn.hidden = true;
      messagesInner.replaceChildren(notice('magnifying-glass', 'Percakapan tidak ditemukan', 'Tautan tidak tersedia atau bukan milik akun ini.'));
      setComposerEnabled(false);
    }
  }

  /* ---------- composer logic */
  function setStatus(kind, text) {
    statusEl.className = 'composer-status ' + kind;
    statusEl.replaceChildren(icon(kind === 'error' ? 'circle-exclamation' : 'triangle-exclamation'), h('span', { text }));
    statusEl.hidden = false;
  }
  function clearStatus() { statusEl.hidden = true; }
  function setComposerEnabled(enabled) {
    textarea.disabled = !enabled;
    attachBtn.disabled = !enabled;
    textarea.placeholder = enabled ? 'Tulis pesan untuk asisten AI…' : 'Pilih percakapan lain atau mulai percakapan baru';
    updateSend();
  }

  const readyAttachments = () => ui.attachments.filter((item) => item.state === 'ready');
  const uploadsPending = () => ui.attachments.some((item) => item.state === 'uploading');
  function updateSend() {
    sendBtn.hidden = Boolean(ui.abort);
    stopBtn.hidden = !ui.abort;
    sendBtn.disabled = textarea.disabled || ui.pending || uploadsPending() || (!textarea.value.trim() && !readyAttachments().length);
    attachBtn.disabled = textarea.disabled || ui.pending || ui.attachments.length >= ATTACHMENT_MAX_FILES;
  }
  function autosize() {
    textarea.style.height = 'auto';
    textarea.style.height = Math.min(textarea.scrollHeight, 220) + 'px';
  }
  function renderFiles() {
    fileList.hidden = !ui.attachments.length;
    fileList.replaceChildren(...ui.attachments.map((item) => {
      const ext = item.file.name.slice(item.file.name.lastIndexOf('.')).toLowerCase();
      const processing = item.state === 'ready' && item.server?.processing;
      const ic = item.state === 'uploading' || processing ? 'spinner' : item.state === 'error' ? 'circle-exclamation' : IMAGE_EXTENSIONS.has(ext) ? 'image' : docMeta(item.file.name).icon;
      // OCR berjalan di server (latar belakang); pesan tetap bisa dikirim, server menunggu teksnya siap.
      const statusText = item.state === 'uploading' ? 'Mengunggah…' : processing ? fmtBytes(item.file.size) + ' · membaca teks (OCR)…'
        : item.state === 'ready' ? fmtBytes(item.file.size) + ' · siap' + (item.server?.ocr ? ' (OCR)' : '') : item.error;
      const remove = iconBtn('xmark', 'Hapus lampiran ' + item.file.name, () => {
        ui.attachments = ui.attachments.filter((candidate) => candidate !== item);
        if (item.thumb) URL.revokeObjectURL(item.thumb);
        renderFiles();
      }, 'sm');
      remove.disabled = ui.pending || item.state === 'uploading';
      const previewable = item.state !== 'error' && (IMAGE_EXTENSIONS.has(ext) || ext === '.pdf');
      let lead = icon(ic);
      if (previewable && item.state === 'ready' && !processing && IMAGE_EXTENSIONS.has(ext) && ext !== '.avif') {
        if (!item.thumb) item.thumb = URL.createObjectURL(item.file);
        lead = h('img', { class: 'fc-thumb', alt: '' });
        lead.src = item.thumb;
      }
      const text = h('span', { class: 'fc-text' }, h('strong', { text: item.file.name }), h('small', { text: statusText }));
      const opener = previewable
        ? h('button', { type: 'button', class: 'fc-open', title: 'Pratinjau ' + item.file.name, onclick: () => previewLocalFile(item.file) }, lead, text)
        : h('span', { class: 'fc-open' }, lead, text);
      return h('li', { class: 'file-chip is-' + item.state + (processing ? ' is-processing' : '') }, opener, remove);
    }));
    updateSend();
  }
  async function queueFile(file) {
    const item = { file, state: 'uploading', server: null, error: '' };
    ui.attachments.push(item);
    renderFiles();
    try {
      item.server = await uploadAttachment(file);
      item.state = 'ready';
    } catch (error) {
      item.state = 'error';
      item.error = error.message;
    }
    renderFiles();
    if (item.server?.processing) pollProcessing();
  }
  // Pantau OCR latar belakang semua lampiran yang masih diproses (satu permintaan untuk semuanya).
  let pollTimer = 0;
  function pollProcessing() {
    if (pollTimer) return;
    const tick = async () => {
      pollTimer = 0;
      const open = ui.attachments.filter((item) => item.state === 'ready' && item.server?.processing);
      if (!open.length) return;
      try {
        const status = await attachmentStatus(open.map((item) => item.server.id));
        let changed = false;
        for (const item of open) {
          const s = status[item.server.id];
          if (s && !s.processing) { item.server = s; changed = true; }
        }
        if (changed) renderFiles();
      } catch { /* coba lagi pada putaran berikutnya */ }
      if (ui.attachments.some((item) => item.state === 'ready' && item.server?.processing)) pollTimer = setTimeout(tick, 2000);
    };
    pollTimer = setTimeout(tick, 1500);
  }
  function addFiles(files) {
    let total = ui.attachments.reduce((sum, item) => sum + item.file.size, 0);
    for (const file of files) {
      if (ui.attachments.length >= ATTACHMENT_MAX_FILES) { toast('Maksimal ' + ATTACHMENT_MAX_FILES + ' lampiran per pesan.', 'warning'); break; }
      const dot = file.name.lastIndexOf('.');
      const ext = dot >= 0 ? file.name.slice(dot).toLowerCase() : '';
      let error = '';
      if (!ATTACHMENT_EXTENSIONS.has(ext)) error = 'Format tidak didukung';
      else if (file.size < 1 || file.size > ATTACHMENT_MAX_BYTES) error = 'Ukuran wajib 1 B–10 MiB';
      else if (total + file.size > ATTACHMENT_MAX_TOTAL_BYTES) error = 'Total melewati 25 MiB';
      if (error) { ui.attachments.push({ file, state: 'error', server: null, error }); continue; }
      total += file.size;
      queueFile(file);
    }
    renderFiles();
  }
  fileInput.addEventListener('change', () => {
    const files = Array.from(fileInput.files || []);
    fileInput.value = '';
    addFiles(files);
  });
  textarea.addEventListener('input', () => {
    autosize();
    updateSend();
    if (textarea.value === '/') openPromptMenu(templateBtn, (body) => insertTemplate(textarea, body)).catch(reportError);
  });
  textarea.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && ui.abort) { event.preventDefault(); ui.abort.abort(); return; }
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
      event.preventDefault();
      composer.requestSubmit();
    }
  });
  textarea.addEventListener('paste', (event) => {
    const files = Array.from(event.clipboardData?.files || []);
    if (files.length && !textarea.disabled) { event.preventDefault(); addFiles(files.map((f) => f.name && f.name !== 'image.png' ? f : new File([f], 'tempelan-' + Date.now() + '.' + (f.type.split('/')[1] || 'png'), { type: f.type }))); }
  });
  let dragDepth = 0;
  main.addEventListener('dragenter', (event) => {
    if (!event.dataTransfer?.types?.includes('Files') || textarea.disabled) return;
    dragDepth++;
    composer.classList.add('is-drag');
  });
  main.addEventListener('dragleave', () => { dragDepth = Math.max(0, dragDepth - 1); if (!dragDepth) composer.classList.remove('is-drag'); });
  main.addEventListener('dragover', (event) => { if (event.dataTransfer?.types?.includes('Files')) event.preventDefault(); });
  main.addEventListener('drop', (event) => {
    if (!event.dataTransfer?.files?.length) return;
    event.preventDefault();
    dragDepth = 0;
    composer.classList.remove('is-drag');
    if (!textarea.disabled) addFiles(Array.from(event.dataTransfer.files));
  });

  /**
   * Inti streaming satu jawaban. Mengembalikan hasil akhir (atau hasil "dihentikan" bila pengguna menekan Stop).
   * hooks.onMeta(data) dipanggil saat server mengirim meta (uuid percakapan, id pesan pengguna).
   */
  async function streamAnswer(payload, typing, skillCode, hooks = {}) {
    const ctrl = new AbortController();
    const state$ = { live: null, text: '', meta: null };
    ui.abort = ui.streamOk ? ctrl : null;
    updateSend();
    let sources = null;
    let frame = 0;
    let gotEvent = false;
    const paint = () => {
      frame = 0;
      if (!state$.live) { state$.live = messageEl('assistant', '', [], null, { skill: state$.meta?.skill || skillCode }); state$.live.classList.add('is-streaming'); typing.replaceWith(state$.live); }
      state$.live.querySelector('.msg-content').replaceChildren(renderMarkdown(state$.text));
      scrollBottom();
    };
    try {
      let result = null;
      if (ui.streamOk) {
        try {
          result = await chatStream(payload, (type, data) => {
            gotEvent = true;
            if (type === 'meta') { state$.meta = data; hooks.onMeta?.(data); showDetected(typing, data); }
            else if (type === 'delta') { state$.text += data.t || ''; if (!frame) frame = requestAnimationFrame(paint); }
            else if (type === 'status') {
              const label = typing.querySelector('.typing-label');
              if (label) label.textContent = data.text || 'Memproses…';
              if (state$.live) { const name = state$.live.querySelector('.msg-name'); (name.querySelector('.stream-status') || name.appendChild(h('small', { class: 'stream-status' }))).textContent = ' · ' + (data.text || ''); }
            } else if (type === 'sources') sources = data.sources;
          }, ctrl.signal);
          if (frame) cancelAnimationFrame(frame);
          if (sources && !result.sources) result.sources = sources;
        } catch (error) {
          if (frame) cancelAnimationFrame(frame);
          if (ctrl.signal.aborted) {
            // Server menyimpan jawaban parsial; tampilkan segera lalu sinkronkan dari server.
            return { stopped: true, answer: state$.text.trimEnd(), sources,
              id: state$.meta?.id, uuid: state$.meta?.uuid, user_message_id: state$.meta?.user_message_id, live: state$.live };
          }
          // Endpoint streaming tidak tersedia / diblokir proxy (sebelum ada data) → pakai chat biasa.
          if (!gotEvent && !error.status && !error.streamBroken && !(error instanceof TypeError) && !(error instanceof DOMException)) {
            ui.streamOk = false;
            result = null;
          } else {
            error.live = state$.live;
            throw error;
          }
        }
      }
      if (!result) result = await api('chat', payload);
      result.live = state$.live;
      return result;
    } finally {
      ui.abort = null;
      updateSend();
    }
  }
  /** Tampilkan skill/format yang dipilih otomatis oleh server pada indikator mengetik. */
  function showDetected(typing, meta) {
    const label = typing.querySelector('.typing-label');
    if (!label || !meta) return;
    const fmt = meta.format ? String(meta.format).toUpperCase() : '';
    if (meta.capability === 'image') label.textContent = 'Membuat gambar…';
    else if (meta.capability === 'research') label.textContent = 'Mencari sumber web…';
    else if (fmt) label.textContent = 'Menyusun dokumen ' + fmt + '…';
    if (meta.skill && !typing.querySelector('.skill-badge')) {
      const badge = skillBadge(meta.skill);
      if (badge) { if (meta.skill_name) badge.lastChild.textContent = meta.skill_name; typing.querySelector('.msg-name').append(badge); }
    }
  }
  function basePayload(skill) {
    const payload = {};
    if (ui.modelId) payload.model_id = ui.modelId;
    if (skill) payload.skill = skill.code;
    return payload;
  }
  function finishAnswer(result, typing, skillCode) {
    if (result.quota) { ui.quota = normalizeQuota(result.quota); renderQuota(); }
    const finalEl = messageEl('assistant', result.answer, [], result.document, {
      id: result.message_id, skill: result.skill || skillCode, sources: result.sources, research_error: result.research_error, stopped: result.stopped, model: result.model, created_at: result.created_at || new Date(),
    });
    (result.live || typing).replaceWith(finalEl);
    if (typing.isConnected) typing.remove();
    scrollBottom();
    if (result.stopped) {
      // Ambil versi tersimpan (id pesan untuk umpan balik / buat ulang) setelah server selesai menyimpan.
      const uuid = ui.currentUuid;
      setTimeout(() => { if (!ui.pending && ui.currentUuid === uuid) openFromUrl().catch(() => {}); }, 1500);
    }
    return finalEl;
  }
  function markBroken(live, error) {
    live.classList.remove('is-streaming');
    live.querySelector('.msg-body').append(h('div', { class: 'msg-error' }, icon('circle-exclamation'), 'Koneksi terputus. Memuat versi tersimpan…'));
    setStatus('warn', 'Koneksi terputus saat menerima jawaban (' + error.message + '). Server tetap menyelesaikan dan menyimpan jawaban; percakapan dimuat ulang otomatis.');
    // Server tetap berjalan (ignore_user_abort) dan menyimpan jawaban; ambil versi tersimpan beberapa kali.
    const uuid = ui.currentUuid;
    [4000, 15000, 40000].forEach((ms) => setTimeout(() => { if (!ui.pending && uuid && ui.currentUuid === uuid) openFromUrl().catch(() => {}); }, ms));
  }

  /** Buat ulang jawaban terakhir (newText = null) atau edit pesan pengguna lalu kirim ulang. */
  async function rerun(article, newText) {
    if (ui.pending || !ui.currentUuid) return;
    let userEl = article;
    if (!newText) {
      userEl = article.previousElementSibling;
      while (userEl && !userEl.classList.contains('user')) userEl = userEl.previousElementSibling;
    }
    const userId = Number(userEl?.dataset.id || 0);
    if (!userEl || !userId) return toast('Pesan belum tersimpan. Muat ulang percakapan lalu coba lagi.', 'warning');
    ui.pending = true;
    refreshActions();
    clearStatus();
    // Simpan elemen sesudah pesan pengguna; dikembalikan bila gagal.
    const removed = [];
    for (let el = userEl.nextElementSibling; el; el = el.nextElementSibling) removed.push(el);
    removed.forEach((el) => el.remove());
    const contentEl = userEl.querySelector('.msg-content');
    const oldText = contentEl.textContent;
    if (newText) contentEl.textContent = newText;
    const typing = typingEl();
    messagesInner.append(typing);
    scrollBottom(true);
    const skillCode = null;
    const payload = { ...basePayload(null), uuid: ui.currentUuid };
    if (newText) { payload.edit_message_id = userId; payload.text = newText; } else payload.regenerate = true;
    try {
      const result = await streamAnswer(payload, typing, skillCode);
      finishAnswer(result, typing, skillCode);
      if (newText) {
        // Perbarui tombol salin/edit agar memakai teks baru.
        const fresh = messageEl('user', newText, [], null, { id: userId, created_at: new Date() });
        const pills = userEl.querySelector('.att-list');
        if (pills) fresh.querySelector('.msg-content').after(pills);
        userEl.replaceWith(fresh);
      }
      notifyAnswer('Jawaban siap · ' + (titleEl.textContent || appName()), result.answer, conversationUrl(ui.currentUuid));
    } catch (error) {
      typing.remove();
      if (error.live) { markBroken(error.live, error); return; }
      if (newText) contentEl.textContent = oldText;
      messagesInner.append(...removed);
      setStatus('error', error.message);
    } finally {
      ui.pending = false;
      refreshActions();
      refreshQuota();
    }
  }

  composer.addEventListener('submit', async (event) => {
    event.preventDefault();
    const content = textarea.value.trim();
    const outgoing = readyAttachments();
    if (ui.pending || uploadsPending() || (!content && !outgoing.length) || textarea.disabled) return;
    ui.pending = true;
    clearStatus();
    const wasNew = !ui.currentUuid;
    messagesInner.querySelector('.welcome')?.remove();
    const sent = messageEl('user', content, outgoing.map((item) => item.server), null, { created_at: new Date() });
    const typing = typingEl();
    messagesInner.append(sent, typing);
    refreshActions();
    scrollBottom(true);
    textarea.value = '';
    autosize();
    ui.attachments = ui.attachments.filter((item) => item.state === 'error');
    renderFiles();
    const usedSkill = null;
    const adoptConversation = (id, rawUuid, project = null) => {
      if (!isUuid(rawUuid)) return;
      const uuid = rawUuid.toLowerCase();
      if (!wasNew || ui.currentUuid === uuid) return;
      const title = Array.from(content || outgoing[0]?.server?.name || 'Percakapan dengan lampiran').slice(0, 60).join('');
      const proj = project || (ui.project ? ui.projects.find((p) => p.uuid === ui.project) : null);
      ui.convs.unshift({ id: Number(id), uuid, title, pinned: 0, archived: 0, project_uuid: proj?.uuid || null, project_name: proj?.name || null, project_color: proj?.color || null });
      ui.currentUuid = uuid;
      ui.convProject = proj || null;
      renderProjectChip();
      if (proj) { const p = ui.projects.find((x) => x.uuid === proj.uuid); if (p) p.conversations = (p.conversations || 0) + 1; }
      setConversationUrl(uuid);
      titleEl.textContent = title;
      convMenuBtn.hidden = false;
      renderConvs();
    };
    const adoptUserId = (id) => {
      if (!id || sent.dataset.id) return;
      const fresh = messageEl('user', content, outgoing.map((item) => item.server), null, { id, created_at: new Date() });
      sent.replaceWith(fresh);
      sentRef = fresh;
    };
    let sentRef = sent;
    try {
      const payload = { ...basePayload(usedSkill), text: content, attachment_ids: outgoing.map((item) => item.server.id) };
      if (ui.currentUuid) payload.uuid = ui.currentUuid;
      else if (ui.project) payload.project = ui.project;
      const result = await streamAnswer(payload, typing, usedSkill?.code, {
        onMeta: (data) => {
          adoptConversation(data.id, data.uuid, data.project);
          adoptUserId(data.user_message_id);
          if (data.memory_saved) toast('Diingat: ' + data.memory_saved, 'success', 'Memori');
        },
      });
      adoptConversation(result.id, result.uuid);
      adoptUserId(result.user_message_id);
      finishAnswer(result, typing, usedSkill?.code);
      if (!result.stopped) notifyAnswer('Jawaban siap · ' + (titleEl.textContent || appName()), result.answer, conversationUrl(ui.currentUuid));
    } catch (error) {
      typing.remove();
      if (error.live) { markBroken(error.live, error); return; }
      ui.attachments = [...outgoing, ...ui.attachments];
      renderFiles();
      if (!textarea.value) {
        sentRef.remove();
        textarea.value = content;
        autosize();
      } else sentRef.querySelector('.msg-body').append(h('div', { class: 'msg-error' }, icon('circle-exclamation'), 'Gagal dikirim.'));
      if (error.status === 402 && error.data?.store) { setStatus('warn', error.message); storePrompt(error.message); }
      else if (error.data?.feature === 'model_choice') { ui.modelChoice = false; setModel(null); setStatus('warn', error.message); }
      else setStatus('error', error.message + ' Jika koneksi terputus, periksa riwayat sebelum mengirim ulang — jawaban mungkin sudah tersimpan.');
      if (wasNew && !messagesInner.childElementCount) messagesInner.replaceChildren(welcome());
    } finally {
      ui.pending = false;
      refreshActions();
      renderFiles();
      refreshQuota();
      textarea.focus();
    }
  });

  renderWorkspace();
  renderModel();
  renderQuota();
  renderConvs();
  renderProjectChip();
  updateSend();

  return { root, openFromUrl };
}
