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
  const [listData, workspaceData, quotaData, skillData] = await Promise.all([
    api('list', {}),
    api('workspace_list').catch(() => ({ workspaces: [], current_uuid: null })),
    api('token_status').catch(() => null),
    api('skill_list').catch(() => ({ skills: [] })),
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
    docFormat: '',
    docFormatExplicit: false,
    skills: skillData.skills || [],
    researchLive: Boolean(skillData.research_live),
    imageReady: Boolean(skillData.image_ready),
    skill: null,
    streamOk: true,
  };
  const skillByCode = (code) => ui.skills.find((item) => item.code === code) || null;

  /* ---------- sidebar */
  const wsButton = h('button', { type: 'button', class: 'ws-switch', 'aria-haspopup': 'menu', 'aria-expanded': 'false' });
  const convScroll = h('nav', { class: 'conv-scroll', 'aria-label': 'Riwayat percakapan' });
  const searchInput = input('search', { placeholder: 'Cari percakapan…', 'aria-label': 'Cari percakapan', autocomplete: 'off' });
  const quotaBox = h('div', { class: 'quota', role: 'status', 'aria-live': 'polite' });
  const userChip = h('button', { type: 'button', class: 'user-chip', 'aria-haspopup': 'menu', 'aria-expanded': 'false' },
    avatar(state.user.email),
    h('span', { class: 'uc-text' }, h('strong', { text: state.user.email }), h('small', { text: state.user.role === 'admin' ? 'Administrator' : 'Pengguna' })),
    icon('ellipsis-vertical'));
  const sidebar = h('aside', { class: 'sidebar', id: 'chat-sidebar' },
    h('div', { class: 'sidebar-top' },
      h('div', { class: 'sidebar-brand' },
        h('div', { class: 'logo' }, h('span', { class: 'logo-mark' }, icon('wand-magic-sparkles')), 'Chat AI'),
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
  const top = h('header', { class: 'chat-top' }, menuToggle, titleEl, h('div', { class: 'spacer' }),
    h('span', { class: 'model-pill', title: 'Model AI dipilih otomatis oleh admin' }, icon('microchip'), h('span', { class: 'pill-text', text: 'Model otomatis' })),
    convMenuBtn);
  const messagesInner = h('div', { class: 'messages-inner' });
  const messages = h('div', { class: 'messages', role: 'log', 'aria-live': 'polite', 'aria-label': 'Pesan' }, messagesInner);

  /* ---------- composer */
  const textarea = h('textarea', { rows: 1, placeholder: 'Tulis pesan untuk asisten AI…', 'aria-label': 'Pesan' });
  const fileInput = input('file', { multiple: true, accept: ATTACHMENT_ACCEPT, hidden: true, 'aria-label': 'Pilih lampiran' });
  const attachBtn = iconBtn('paperclip', 'Lampirkan file', () => fileInput.click());
  const fmtBtn = h('button', { type: 'button', class: 'fmt-btn', 'aria-haspopup': 'menu', title: 'Format keluaran' });
  const skillBtn = h('button', { type: 'button', class: 'fmt-btn skill-btn', 'aria-haspopup': 'menu', title: 'Pilih skill AI' });
  skillBtn.hidden = !ui.skills.length;
  const sendBtn = h('button', { type: 'submit', class: 'btn primary send', 'aria-label': 'Kirim pesan', title: 'Kirim (Enter)' }, icon('arrow-up'));
  const fileList = h('ul', { class: 'composer-files', 'aria-label': 'Lampiran dipilih', hidden: true });
  const statusEl = h('div', { class: 'composer-status', role: 'status', hidden: true });
  const composer = h('form', { class: 'composer' }, fileList, textarea,
    h('div', { class: 'composer-tools' }, fileInput, attachBtn, skillBtn, fmtBtn, h('div', { class: 'spacer' }), sendBtn));
  const composerArea = h('div', { class: 'composer-area' }, h('div', { class: 'composer-inner' }, statusEl, composer,
    h('div', { class: 'composer-foot' },
      h('span', { class: 'cf-hint', text: 'Enter untuk kirim · Shift+Enter baris baru · tempel atau seret file' }),
      h('span', { text: 'AI dapat keliru — periksa informasi penting.' }))));

  const main = h('main', { class: 'chat-main' }, top, messages, composerArea);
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
      { head: { title: state.user.email, sub: state.user.role === 'admin' ? 'Administrator' : 'Pengguna' } },
      { sep: true },
      { label: 'Pengaturan akun', icon: 'user-gear', onClick: () => navigate('/?view=akun') },
      { label: 'Kelola workspace', icon: 'users', onClick: () => navigate('/?view=workspace') },
      state.user.role === 'admin' ? { label: 'Dashboard admin', icon: 'gauge-high', onClick: () => navigate('/dashboard') } : null,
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
    let sub = 'Bulan berjalan (UTC)';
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
    if (q.blocked || (q.known && q.pct >= 100)) setStatus('warn', 'Kuota token bulan ini telah habis. Hubungi admin untuk menambah batas.');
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
      { sep: true },
      { label: 'Hapus', icon: 'trash-can', danger: true, onClick: () => deleteConv(conv) },
    ];
  }
  function convRow(conv) {
    const uuid = String(conv.uuid || '').toLowerCase();
    const active = uuid && uuid === ui.currentUuid;
    const row = h('div', { class: 'conv' + (active ? ' is-active' : '') });
    const open = h('button', { type: 'button', class: 'conv-open', title: conv.title, 'aria-current': active ? 'page' : null },
      icon(Number(conv.pinned) ? 'thumbtack' : Number(conv.archived) ? 'box-archive' : 'message'), h('span', { text: conv.title || 'Tanpa judul' }));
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
  function renderConvs() {
    const q = ui.search.trim().toLowerCase();
    const items = ui.convs.filter((conv) => !q || String(conv.title || '').toLowerCase().includes(q));
    const pinned = items.filter((c) => Number(c.pinned) && !Number(c.archived));
    const recent = items.filter((c) => !Number(c.pinned) && !Number(c.archived));
    const archived = items.filter((c) => Number(c.archived));
    convScroll.replaceChildren();
    if (!items.length) {
      convScroll.append(h('div', { class: 'sidebar-empty' }, q ? 'Tidak ada percakapan yang cocok dengan "' + ui.search + '".' : 'Belum ada percakapan. Mulai dengan menulis pesan.'));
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
          const more = await api('list', { offset: ui.nextOffset });
          const known = new Set(ui.convs.map((c) => c.uuid));
          ui.convs.push(...(more.conversations || []).filter((c) => !known.has(c.uuid)));
          ui.hasMore = Boolean(more.has_more);
          ui.nextOffset = more.next_offset ?? null;
          renderConvs();
        },
      })));
    }
  }
  searchInput.addEventListener('input', debounce(() => { ui.search = searchInput.value; renderConvs(); }, 120));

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
    body.append(h('div', { class: 'msg-name' }, isUser ? 'Anda' : 'Asisten', extra.skill ? skillBadge(extra.skill) : null));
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
    if (content) body.append(h('div', { class: 'msg-actions' }, iconBtn('copy', 'Salin pesan', () => copyText(content, 'Pesan disalin.'), 'sm')));
    return h('article', { class: 'msg ' + (isUser ? 'user' : 'assistant') }, h('div', { class: 'msg-avatar', 'aria-hidden': 'true' }, icon('wand-magic-sparkles')), body);
  }
  function typingEl() {
    return h('article', { class: 'msg assistant', role: 'status' }, h('div', { class: 'msg-avatar', 'aria-hidden': 'true' }, icon('wand-magic-sparkles')),
      h('div', { class: 'msg-body' }, h('div', { class: 'msg-name', text: 'Asisten' }),
        h('div', { class: 'row' }, h('span', { class: 'typing', 'aria-hidden': 'true' }, h('i'), h('i'), h('i')), h('span', { class: 'typing-label', text: ui.skill?.capability === 'image' ? 'Membuat gambar…' : ui.skill?.capability === 'research' ? 'Mencari sumber…' : ui.attachments.length || ui.docFormat ? 'Memproses…' : 'Sedang mengetik…' }))));
  }
  function scrollBottom(force = false) {
    const near = messages.scrollHeight - messages.scrollTop - messages.clientHeight < 160;
    if (force || near) requestAnimationFrame(() => { messages.scrollTop = messages.scrollHeight; });
  }
  function welcome() {
    const suggestions = [
      ['file-powerpoint', 'Buat presentasi 5 slide tentang perkembangan AI', 'ppt'],
      ['file-excel', 'Buat tabel anggaran bulanan sederhana dalam Excel', 'office', 'xlsx'],
      ['file-pdf', 'Ringkas dokumen PDF yang saya lampirkan', 'file', '', true],
      ['lightbulb', 'Jelaskan perbedaan machine learning dan deep learning', ''],
    ];
    const skillCards = ui.skills.length ? h('div', { class: 'skill-cards' }, ui.skills.map((skill) => {
      const card = h('button', { type: 'button', class: 'skill-card' }, h('span', { class: 'sk-icon' }, icon(skill.icon || 'wand-magic-sparkles')),
        h('span', { class: 'sk-text' }, h('strong', { text: skill.name }), h('small', { text: skill.description || '' })));
      card.addEventListener('click', () => { setSkill(skill.code); textarea.focus(); });
      return card;
    })) : null;
    return h('div', { class: 'welcome' },
      h('span', { class: 'logo-mark' }, icon('wand-magic-sparkles')),
      h('h2', { text: 'Apa yang bisa saya bantu hari ini?' }),
      h('p', { text: 'Pilih skill di bawah, tanyakan apa saja, lampirkan dokumen atau gambar (termasuk OCR), atau minta file DOCX, XLSX, PPTX, PDF, HTML, dan TXT.' }),
      skillCards,
      h('div', { class: 'suggestions' }, suggestions.map(([ic, text, skillCode, fmt, needFile]) => {
        const chip = h('button', { type: 'button', class: 'chip' }, icon(ic), h('span', { text }));
        chip.addEventListener('click', () => {
          textarea.value = text;
          setSkill(skillByCode(skillCode) ? skillCode : null);
          if (fmt) setDocFormat(fmt, true);
          else if (!skillByCode(skillCode) && skillCode === 'ppt') setDocFormat('pptx', true);
          autosize();
          updateSend();
          textarea.focus();
          if (needFile) fileInput.click();
        });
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
    if (!uuid) {
      messagesInner.replaceChildren(welcome());
      document.title = 'Chat AI';
      return;
    }
    messagesInner.replaceChildren(skeletonRows(4));
    try {
      const result = await api('messages', { uuid });
      if (token !== loadToken) return;
      const byMessage = new Map();
      for (const att of result.attachments || []) {
        const key = String(att.message_id);
        if (!byMessage.has(key)) byMessage.set(key, []);
        byMessage.get(key).push(att);
      }
      const docs = new Map((result.documents || []).map((file) => [String(file.message_id), file]));
      messagesInner.replaceChildren(...(result.messages || []).map((m) => messageEl(m.role, m.content, byMessage.get(String(m.id)) || [], docs.get(String(m.id)), { skill: m.skill, sources: m.sources })));
      if (!result.messages?.length) messagesInner.replaceChildren(welcome());
      document.title = (conv?.title || 'Percakapan') + ' · Chat AI';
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
    fmtBtn.disabled = !enabled;
    skillBtn.disabled = !enabled;
    textarea.placeholder = enabled ? (ui.skill?.placeholder || 'Tulis pesan untuk asisten AI…') : 'Pilih percakapan lain atau mulai percakapan baru';
    updateSend();
  }
  function formatsForSkill() {
    if (!ui.skill) return DOC_FORMATS;
    if (ui.skill.capability === 'image') return [];
    const allowed = new Set(ui.skill.allowed_formats || []);
    return DOC_FORMATS.filter(([value]) => value === '' || !allowed.size || allowed.has(value));
  }
  function setDocFormat(value, explicit = false) {
    ui.docFormat = value;
    ui.docFormatExplicit = explicit;
    const fmt = DOC_FORMATS.find(([v]) => v === value) || DOC_FORMATS[0];
    fmtBtn.classList.toggle('is-set', Boolean(value));
    fmtBtn.replaceChildren(icon(fmt[2]), h('span', { text: value ? value.toUpperCase() : 'Chat' }), icon('chevron-down'));
    fmtBtn.setAttribute('aria-label', 'Format keluaran: ' + fmt[1]);
    fmtBtn.hidden = ui.skill?.capability === 'image';
  }
  function setSkill(code) {
    ui.skill = code ? skillByCode(code) : null;
    const skill = ui.skill;
    skillBtn.classList.toggle('is-set', Boolean(skill));
    skillBtn.replaceChildren(icon(skill?.icon || 'wand-magic-sparkles'), h('span', { text: skill ? skill.name : 'Skill' }), icon('chevron-down'));
    skillBtn.setAttribute('aria-label', 'Skill AI: ' + (skill ? skill.name : 'tanpa skill'));
    setDocFormat(skill?.default_format || '', false);
    if (!textarea.disabled) textarea.placeholder = skill?.placeholder || 'Tulis pesan untuk asisten AI…';
    clearStatus();
    if (skill?.capability === 'research' && !ui.researchLive) setStatus('warning', 'Pencarian web belum dikonfigurasi admin — jawaban riset memakai pengetahuan model tanpa sumber terkini.');
    if (skill?.capability === 'image' && !ui.imageReady) setStatus('warning', 'Model gambar belum dikonfigurasi admin.');
  }
  fmtBtn.addEventListener('click', () => openMenu(fmtBtn, [
    { heading: ui.skill ? 'Format · ' + ui.skill.name : 'Format jawaban' },
    ...formatsForSkill().map(([value, label, ic]) => ({ label, icon: ic, checked: ui.docFormat === value, onClick: () => setDocFormat(value, true) })),
  ], { placement: 'top', align: 'start' }));
  skillBtn.addEventListener('click', () => openMenu(skillBtn, [
    { heading: 'Skill AI' },
    { label: 'Tanpa skill (chat umum)', icon: 'comment', checked: !ui.skill, onClick: () => setSkill(null) },
    ...ui.skills.map((skill) => ({ label: skill.name, hint: skill.capability === 'image' ? 'gambar' : skill.capability === 'research' ? 'web' : (skill.default_format || '').toUpperCase(), icon: skill.icon || 'wand-magic-sparkles', checked: ui.skill?.code === skill.code, onClick: () => { setSkill(skill.code); textarea.focus(); } })),
  ], { placement: 'top', align: 'start' }));
  setSkill(null);

  const readyAttachments = () => ui.attachments.filter((item) => item.state === 'ready');
  const uploadsPending = () => ui.attachments.some((item) => item.state === 'uploading');
  function updateSend() {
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
      const ic = item.state === 'uploading' ? 'spinner' : item.state === 'error' ? 'circle-exclamation' : IMAGE_EXTENSIONS.has(ext) ? 'image' : docMeta(item.file.name).icon;
      const statusText = item.state === 'uploading' ? 'Mengunggah…' : item.state === 'ready' ? fmtBytes(item.file.size) + ' · siap' : item.error;
      const remove = iconBtn('xmark', 'Hapus lampiran ' + item.file.name, () => {
        ui.attachments = ui.attachments.filter((candidate) => candidate !== item);
        if (item.thumb) URL.revokeObjectURL(item.thumb);
        renderFiles();
      }, 'sm');
      remove.disabled = ui.pending || item.state === 'uploading';
      const previewable = item.state !== 'error' && (IMAGE_EXTENSIONS.has(ext) || ext === '.pdf');
      let lead = icon(ic);
      if (previewable && item.state === 'ready' && IMAGE_EXTENSIONS.has(ext) && ext !== '.avif') {
        if (!item.thumb) item.thumb = URL.createObjectURL(item.file);
        lead = h('img', { class: 'fc-thumb', alt: '' });
        lead.src = item.thumb;
      }
      const text = h('span', { class: 'fc-text' }, h('strong', { text: item.file.name }), h('small', { text: statusText }));
      const opener = previewable
        ? h('button', { type: 'button', class: 'fc-open', title: 'Pratinjau ' + item.file.name, onclick: () => previewLocalFile(item.file) }, lead, text)
        : h('span', { class: 'fc-open' }, lead, text);
      return h('li', { class: 'file-chip is-' + item.state }, opener, remove);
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
  textarea.addEventListener('input', () => { autosize(); updateSend(); });
  textarea.addEventListener('keydown', (event) => {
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

  composer.addEventListener('submit', async (event) => {
    event.preventDefault();
    const content = textarea.value.trim();
    const outgoing = readyAttachments();
    if (ui.pending || uploadsPending() || (!content && !outgoing.length) || textarea.disabled) return;
    ui.pending = true;
    clearStatus();
    const wasNew = !ui.currentUuid;
    messagesInner.querySelector('.welcome')?.remove();
    const sent = messageEl('user', content, outgoing.map((item) => item.server));
    const typing = typingEl();
    messagesInner.append(sent, typing);
    scrollBottom(true);
    textarea.value = '';
    autosize();
    ui.attachments = ui.attachments.filter((item) => item.state === 'error');
    renderFiles();
    const usedSkill = ui.skill;
    const adoptConversation = (id, rawUuid) => {
      if (!isUuid(rawUuid)) return;
      const uuid = rawUuid.toLowerCase();
      if (!wasNew || ui.currentUuid === uuid) return;
      const title = Array.from(content || outgoing[0]?.server?.name || 'Percakapan dengan lampiran').slice(0, 60).join('');
      ui.convs.unshift({ id: Number(id), uuid, title, pinned: 0, archived: 0 });
      ui.currentUuid = uuid;
      setConversationUrl(uuid);
      titleEl.textContent = title;
      convMenuBtn.hidden = false;
      renderConvs();
    };
    let live = null;
    try {
      const payload = { text: content, attachment_ids: outgoing.map((item) => item.server.id) };
      if (ui.docFormatExplicit || !usedSkill) payload.document_format = ui.docFormat;
      if (usedSkill) payload.skill = usedSkill.code;
      if (ui.currentUuid) payload.uuid = ui.currentUuid;
      let result = null;
      if (ui.streamOk) {
        let text = '';
        let sources = null;
        let frame = 0;
        let gotEvent = false;
        const paint = () => {
          frame = 0;
          if (!live) { live = messageEl('assistant', '', [], null, { skill: usedSkill?.code }); live.classList.add('is-streaming'); typing.replaceWith(live); }
          live.querySelector('.msg-content').replaceChildren(renderMarkdown(text));
          scrollBottom();
        };
        try {
          result = await chatStream(payload, (type, data) => {
            gotEvent = true;
            if (type === 'meta') adoptConversation(data.id, data.uuid);
            else if (type === 'delta') { text += data.t || ''; if (!frame) frame = requestAnimationFrame(paint); }
            else if (type === 'status') { const label = typing.querySelector('.typing-label'); if (label) label.textContent = data.text || 'Memproses…'; if (live) { const name = live.querySelector('.msg-name'); (name.querySelector('.stream-status') || name.appendChild(h('small', { class: 'stream-status' }))).textContent = ' · ' + (data.text || ''); } }
            else if (type === 'sources') sources = data.sources;
          });
          if (frame) cancelAnimationFrame(frame);
          if (sources && !result.sources) result.sources = sources;
        } catch (error) {
          if (frame) cancelAnimationFrame(frame);
          // Endpoint streaming tidak tersedia / diblokir proxy (sebelum ada data) → pakai chat biasa.
          if (!gotEvent && !error.status && !error.streamBroken && !(error instanceof TypeError) && !(error instanceof DOMException)) {
            ui.streamOk = false;
            result = null;
          } else throw error;
        }
      }
      if (!result) result = await api('chat', payload);
      if (result.quota) { ui.quota = normalizeQuota(result.quota); renderQuota(); }
      const finalEl = messageEl('assistant', result.answer, [], result.document, { skill: result.skill || usedSkill?.code, sources: result.sources });
      (live || typing).replaceWith(finalEl);
      live = null;
      scrollBottom();
      adoptConversation(result.id, result.uuid);
      notifyAnswer('Jawaban siap · ' + (titleEl.textContent || 'Chat AI'), result.answer, conversationUrl(ui.currentUuid));
      if (ui.docFormatExplicit) setDocFormat(usedSkill?.default_format || '');
    } catch (error) {
      typing.remove();
      if (live) {
        live.classList.remove('is-streaming');
        live.querySelector('.msg-body').append(h('div', { class: 'msg-error' }, icon('circle-exclamation'), 'Jawaban terputus. Muat ulang percakapan untuk melihat versi tersimpan.'));
        setStatus('error', error.message);
        return;
      }
      ui.attachments = [...outgoing, ...ui.attachments];
      renderFiles();
      if (!textarea.value) {
        sent.remove();
        textarea.value = content;
        autosize();
      } else sent.querySelector('.msg-body').append(h('div', { class: 'msg-error' }, icon('circle-exclamation'), 'Gagal dikirim.'));
      setStatus('error', error.message + ' Jika koneksi terputus, periksa riwayat sebelum mengirim ulang — jawaban mungkin sudah tersimpan.');
      if (wasNew && !messagesInner.childElementCount) messagesInner.replaceChildren(welcome());
    } finally {
      ui.pending = false;
      renderFiles();
      refreshQuota();
      textarea.focus();
    }
  });

  renderWorkspace();
  renderQuota();
  renderConvs();
  updateSend();

  return { root, openFromUrl };
}
