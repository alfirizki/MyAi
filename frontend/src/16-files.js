/* ---------------------------------------------------------------- berkas saya (folder pribadi akun) */

const FILE_ICONS = { pdf: 'file-pdf', docx: 'file-word', doc: 'file-word', xlsx: 'file-excel', xls: 'file-excel', csv: 'file-csv', pptx: 'file-powerpoint', txt: 'file-lines', md: 'file-lines', html: 'file-code', json: 'file-code', png: 'file-image', jpg: 'file-image', jpeg: 'file-image', webp: 'file-image', gif: 'file-image' };
const FILE_TYPES = [['all', 'Semua'], ['upload', 'Diunggah'], ['document', 'Dokumen AI'], ['image', 'Gambar AI']];

async function downloadUserFile(f) {
  const response = await apiBlob('file_download', { type: f.type, id: f.id });
  downloadBlob(await response.blob(), f.name);
}

async function showFilesPage() {
  const body = pageShell('Berkas saya', 'Kembali ke chat', '/');
  const st = { type: 'all', q: '', page: 1, items: [], selected: new Map() };
  const usageBox = h('div', { class: 'files-usage' });
  const quotaHost = h('div');
  const list = h('div', { class: 'stack' });
  const bulk = h('div', { class: 'files-bulk', hidden: true });
  const seg = h('div', { class: 'seg', role: 'tablist', 'aria-label': 'Jenis berkas' });
  const search = input('search', { placeholder: 'Cari nama berkas atau judul percakapan…', 'aria-label': 'Cari berkas' });
  let folder = '';

  const renderUsage = (u) => usageBox.replaceChildren(
    ...[['Jumlah berkas', fmtNum(u.files), 'folder-open'], ['Total ukuran', fmtBytes(u.total), 'hard-drive'], ['Diunggah', fmtBytes(u.attachments), 'upload'], ['Dibuat AI', fmtBytes(u.documents), 'wand-magic-sparkles']]
      .map(([label, value, ic]) => h('div', { class: 'files-stat' }, h('span', { class: 'kpi-icon' }, icon(ic)), h('div', null, h('small', { text: label }), h('strong', { text: value })))));

  const renderBulk = () => {
    const n = st.selected.size;
    bulk.hidden = n === 0;
    bulk.replaceChildren(h('strong', { text: n + ' berkas dipilih' }), h('span', { class: 'spacer' }),
      btn('Unduh', { icon: 'download', class: 'sm', onClick: async () => { for (const f of st.selected.values()) await downloadUserFile(f); } }),
      btn('Hapus', { icon: 'trash', class: 'sm danger', onClick: () => removeFiles([...st.selected.values()]) }),
      btn('Batal', { class: 'sm ghost', onClick: () => { st.selected.clear(); renderList(); } }));
  };

  const renderList = (hasMore = false) => {
    renderBulk();
    if (!st.items.length) {
      list.replaceChildren(emptyState('folder-open', st.q || st.type !== 'all' ? 'Tidak ada berkas yang cocok' : 'Folder Anda masih kosong',
        st.q || st.type !== 'all' ? 'Coba kata pencarian atau jenis lain.' : 'Lampiran yang Anda unggah dan dokumen/gambar yang dibuat AI akan tersimpan di sini.'));
      return;
    }
    const allBox = h('input', { type: 'checkbox', 'aria-label': 'Pilih semua berkas di halaman ini', checked: st.items.every((f) => st.selected.has(f.key)) });
    allBox.addEventListener('change', () => { st.items.forEach((f) => allBox.checked ? st.selected.set(f.key, f) : st.selected.delete(f.key)); renderList(hasMore); });
    const rows = st.items.map((f) => {
      const box = h('input', { type: 'checkbox', 'aria-label': 'Pilih ' + f.name, checked: st.selected.has(f.key) });
      box.addEventListener('change', () => { box.checked ? st.selected.set(f.key, f) : st.selected.delete(f.key); renderBulk(); allBox.checked = st.items.every((x) => st.selected.has(x.key)); });
      return h('div', { class: 'file-row' + (st.selected.has(f.key) ? ' is-selected' : ''), role: 'listitem' },
        box,
        h('span', { class: 'file-ic ' + (f.kind === 'image' ? 'img' : f.ext) }, icon(FILE_ICONS[f.ext] || 'file')),
        h('div', { class: 'file-main' },
          h('strong', { class: 'file-name', text: f.name, title: f.name }),
          h('div', { class: 'file-meta' },
            badge(f.type === 'upload' ? 'Diunggah' : f.kind === 'image' ? 'Gambar AI' : 'Dokumen AI', f.type === 'upload' ? '' : 'success', true),
            h('span', { text: fmtBytes(f.size) }), h('span', { text: fmtDate(f.created_at) }),
            f.conversation ? h('button', { type: 'button', class: 'link-btn file-conv', title: 'Buka percakapan', text: f.conversation.title, onclick: () => navigate(conversationUrl(f.conversation.uuid)) })
              : h('span', { class: 'muted', text: 'belum terkirim' }))),
        h('div', { class: 'file-actions' },
          iconBtn('download', 'Unduh ' + f.name, () => downloadUserFile(f)),
          iconBtn('trash', 'Hapus ' + f.name, () => removeFiles([f]), 'danger')));
    });
    list.replaceChildren(
      h('div', { class: 'file-head' }, h('label', { class: 'row nowrap' }, allBox, h('span', { text: 'Pilih semua' })), h('small', { class: 'muted', text: 'Folder: ' + folder })),
      h('div', { class: 'file-list', role: 'list' }, rows),
      hasMore ? h('div', null, btn('Muat lebih banyak', { icon: 'chevron-down', class: 'sm ghost', onClick: () => { st.page++; return load(true); } })) : null);
  };

  const load = async (append = false) => {
    if (!append) { st.page = 1; list.replaceChildren(skeletonRows(5)); }
    const data = await api('files_list', { type: st.type, q: st.q, page: st.page });
    folder = data.folder;
    st.items = append ? st.items.concat(data.items) : data.items;
    renderUsage(data.usage);
    quotaHost.replaceChildren(storageQuotaBox(data.quota) || '');
    renderList(data.has_more);
  };

  async function removeFiles(files) {
    const many = files.length > 1;
    const ok = await confirmDialog({
      title: many ? 'Hapus ' + files.length + ' berkas?' : 'Hapus berkas?', danger: true, iconName: 'trash', confirmLabel: 'Hapus permanen',
      text: (many ? 'Berkas yang dipilih' : '"' + files[0].name + '"') + ' akan dihapus permanen dari folder akun Anda dan tidak bisa dipulihkan. Pesan di percakapan tetap ada, tetapi lampiran/dokumennya tidak bisa diunduh lagi.',
    });
    if (!ok) return;
    const result = await api('file_delete', { items: files.map((f) => ({ type: f.type, id: f.id })) });
    files.forEach((f) => st.selected.delete(f.key));
    toast(result.deleted + ' berkas dihapus · ' + fmtBytes(result.bytes) + ' dibebaskan.', 'success');
    await load();
  }

  FILE_TYPES.forEach(([val, label]) => seg.append(h('button', { type: 'button', role: 'tab', class: val === st.type ? 'is-active' : '', 'aria-selected': String(val === st.type), onclick: (event) => {
    seg.querySelectorAll('button').forEach((b) => { b.classList.toggle('is-active', b === event.currentTarget); b.setAttribute('aria-selected', String(b === event.currentTarget)); });
    st.type = val; st.selected.clear(); load().catch(reportError);
  } }, label)));
  search.addEventListener('input', debounce(() => { st.q = search.value.trim(); load().catch(reportError); }, 300));

  body.replaceChildren(h('div', { class: 'stack lg files-page' },
    h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'Berkas saya' }),
      h('p', { text: 'Folder pribadi akun Anda: lampiran yang Anda unggah serta dokumen dan gambar yang dibuat AI. Folder ini terpisah dari akun lain dan hanya bisa diakses oleh Anda.' }))),
    usageBox,
    quotaHost,
    card(null, null, h('div', { class: 'stack' }, h('div', { class: 'files-controls' }, seg, search), bulk, list))));
  await load();
}
