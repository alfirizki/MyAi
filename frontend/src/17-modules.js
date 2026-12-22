/* ---------------------------------------------------------------- 1.24: personalisasi, template, proyek, notifikasi, suara, cookie, webhook */

const PROJECT_COLORS = ['indigo', 'blue', 'teal', 'green', 'amber', 'orange', 'rose', 'violet', 'slate'];
const KB_ACCEPT = '.pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.md,.csv,.jpg,.jpeg,.png,.webp';

/* ---------- akun: personalisasi AI */
async function accountPersonal() {
  const d = await api('me_profile');
  const about = h('textarea', { rows: 4, maxlength: 1500, placeholder: 'mis. Saya pemilik toko kue di Medan, mengelola 5 karyawan, sering membuat laporan penjualan.' });
  about.value = d.about || '';
  const style = h('textarea', { rows: 3, maxlength: 1500, placeholder: 'mis. Jawab singkat dengan poin-poin, bahasa santai, sertakan contoh angka.' });
  style.value = d.style || '';
  const memOn = switchEl(d.memory_enabled, null, 'Izinkan AI mengingat hal yang saya minta');
  const list = h('div', { class: 'stack sm' });
  const renderMem = (items) => {
    list.replaceChildren(items.length ? h('ul', { class: 'mem-list' }, items.map((m) => h('li', { class: 'mem-item' },
      icon(m.source === 'chat' ? 'comment-dots' : 'note-sticky'),
      h('span', { class: 'mem-text', text: m.content }),
      h('small', { class: 'muted', text: fmtDate(m.updated_at, false) }),
      iconBtn('pen', 'Ubah memori', async () => {
        const v = await promptDialog({ title: 'Ubah memori', label: 'Isi', value: m.content, maxLength: 500 });
        if (v && v !== m.content) renderMem((await api('memory_save', { id: m.id, content: v })).memories);
      }, 'sm'),
      iconBtn('trash-can', 'Hapus memori', async () => renderMem((await api('memory_delete', { id: m.id })).memories), 'sm danger'))))
      : emptyState('brain', 'Belum ada memori', 'Tulis "Ingat bahwa …" di chat, atau tambahkan manual di sini.'));
  };
  renderMem(d.memories || []);
  const off = d.enabled ? null : callout('warning', 'triangle-exclamation', 'Fitur dimatikan admin', 'Instruksi khusus dan memori tersimpan, tetapi tidak dipakai AI sampai admin mengaktifkannya kembali.');
  return [
    off,
    card('Instruksi khusus', 'Ditambahkan ke setiap percakapan baru agar jawaban AI sesuai dengan Anda.', h('div', { class: 'stack' },
      field('Apa yang perlu AI ketahui tentang Anda?', about, 'Maks. 1.500 karakter.'),
      field('Bagaimana AI sebaiknya menjawab?', style),
      memOn,
      h('div', null, btn('Simpan', { icon: 'floppy-disk', class: 'primary', onClick: async () => {
        await api('me_profile_save', { about: about.value, style: style.value, memory_enabled: memOn.querySelector('input').checked });
        toast('Personalisasi disimpan.', 'success');
      } })))),
    card('Memori', 'Fakta singkat yang diingat lintas percakapan. Anda dapat mengubah atau menghapusnya kapan saja.', h('div', { class: 'stack' },
      list,
      h('div', { class: 'row wrap' },
        btn('Tambah memori', { icon: 'plus', class: 'sm', onClick: async () => {
          const v = await promptDialog({ title: 'Tambah memori', label: 'Hal yang perlu diingat', placeholder: 'mis. Saya memakai mata uang Rupiah', maxLength: 500 });
          if (v) renderMem((await api('memory_save', { content: v })).memories);
        } }),
        btn('Hapus semua', { icon: 'trash-can', class: 'sm danger-ghost', onClick: async () => {
          if (!await confirmDialog({ title: 'Hapus semua memori?', text: 'AI tidak akan mengingat apa pun yang pernah Anda minta untuk diingat.', confirmLabel: 'Hapus semua', danger: true })) return;
          await api('memory_clear');
          renderMem([]);
          toast('Semua memori dihapus.', 'success');
        } })))),
  ];
}

/* ---------- akun: template prompt */
async function accountPrompts() {
  const list = h('div');
  const render = (items) => list.replaceChildren(items.length ? table([
    { label: 'Judul', render: (p) => h('div', { class: 'stack xs' }, h('strong', { text: p.title }), h('small', { class: 'muted truncate', text: p.body.slice(0, 120) })) },
    { label: 'Dipakai', num: true, render: (p) => fmtNum(p.uses) },
    { label: '', render: (p) => h('div', { class: 'row nowrap' },
      iconBtn('pen', 'Ubah template', () => promptEditor(p, render), 'sm'),
      iconBtn('trash-can', 'Hapus template', async () => {
        if (!await confirmDialog({ title: 'Hapus template?', text: '"' + p.title + '" akan dihapus.', confirmLabel: 'Hapus', danger: true })) return;
        render((await api('prompt_delete', { id: p.id })).prompts);
      }, 'sm danger')) },
  ], items) : emptyState('bookmark', 'Belum ada template', 'Simpan perintah yang sering dipakai, lalu sisipkan dari tombol Template di kotak pesan atau ketik "/" di awal pesan.'));
  render((await api('prompt_list')).prompts || []);
  return card('Template prompt', 'Perintah siap pakai untuk pekerjaan berulang. Gunakan [kurung siku] sebagai bagian yang diisi.', h('div', { class: 'stack' },
    list, h('div', null, btn('Template baru', { icon: 'plus', class: 'primary sm', onClick: () => promptEditor(null, render) }))));
}

function promptEditor(item, onSaved, presetBody = '') {
  const title = input('text', { maxlength: 120, value: item?.title || '', placeholder: 'mis. Ringkas notulen rapat' });
  const body = h('textarea', { rows: 8, maxlength: 8000, placeholder: 'Ringkas notulen berikut menjadi keputusan, penanggung jawab, dan tenggat:\n\n[tempel notulen]' });
  body.value = item?.body || presetBody;
  openModal({
    title: item ? 'Ubah template' : 'Template baru', icon: 'bookmark', wide: true,
    body: h('div', { class: 'stack' }, field('Judul', title), field('Isi prompt', body, 'Bagian [dalam kurung siku] akan tersorot saat template disisipkan.')),
    actions: [{ label: 'Batal', class: 'ghost' }, { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
      const r = await api('prompt_save', { id: item?.id || 0, title: title.value, body: body.value });
      toast('Template disimpan.', 'success');
      onSaved?.(r.prompts || []);
    } }],
  });
}

/** Menu template di composer. onPick(body) menyisipkan isi. */
async function openPromptMenu(anchor, onPick) {
  const { prompts = [] } = await api('prompt_list');
  openMenu(anchor, [
    { heading: 'Template prompt' },
    ...(prompts.length ? prompts.slice(0, 12).map((p) => ({ label: p.title, icon: 'bookmark', hint: p.uses ? p.uses + '×' : '', onClick: () => {
      api('prompt_use', { id: p.id }).catch(() => {});
      onPick(p.body);
    } })) : [{ label: 'Belum ada template', icon: 'circle-info', onClick: () => {} }]),
    { sep: true },
    { label: 'Template baru', icon: 'plus', onClick: () => promptEditor(null) },
    { label: 'Kelola template', icon: 'gear', onClick: () => navigate('/?view=akun&tab=template') },
  ], { placement: 'top', align: 'start' });
}

/** Sisipkan isi template lalu pilih placeholder [..] pertama. */
function insertTemplate(textarea, body) {
  const before = textarea.value;
  textarea.value = before.trim() && before.trim() !== '/' ? before.replace(/\s*$/, '\n\n') + body : body;
  textarea.dispatchEvent(new Event('input'));
  textarea.focus();
  const m = /\[[^\]\n]{1,80}\]/.exec(textarea.value);
  if (m) textarea.setSelectionRange(m.index, m.index + m[0].length);
  else textarea.setSelectionRange(textarea.value.length, textarea.value.length);
}

/* ---------- suara */
const Speech = (() => {
  const Rec = window.SpeechRecognition || window.webkitSpeechRecognition;
  let speaking = null;
  const enabled = () => state.app?.voice !== false;
  return {
    canListen: () => enabled() && Boolean(Rec),
    canSpeak: () => enabled() && 'speechSynthesis' in window,
    /** Mulai dikte; onText(teks, final). Mengembalikan fungsi berhenti. */
    listen(onText, onEnd) {
      const rec = new Rec();
      rec.lang = 'id-ID';
      rec.interimResults = true;
      rec.continuous = true;
      rec.onresult = (event) => {
        let interim = '';
        let final = '';
        for (let i = event.resultIndex; i < event.results.length; i++) {
          const t = event.results[i][0].transcript;
          if (event.results[i].isFinal) final += t; else interim += t;
        }
        onText(final, interim);
      };
      rec.onerror = (event) => {
        if (event.error === 'not-allowed' || event.error === 'service-not-allowed') toast('Izin mikrofon ditolak. Aktifkan mikrofon untuk situs ini di pengaturan browser.', 'warning');
        else if (event.error !== 'aborted' && event.error !== 'no-speech') toast('Input suara berhenti: ' + event.error, 'warning');
      };
      rec.onend = () => onEnd?.();
      rec.start();
      return () => { try { rec.stop(); } catch { /* sudah berhenti */ } };
    },
    /** Bacakan teks (Markdown disederhanakan). Panggil lagi untuk berhenti. */
    toggle(text, button) {
      const synth = window.speechSynthesis;
      if (speaking) {
        synth.cancel();
        const was = speaking;
        speaking = null;
        was.classList.remove('is-on');
        if (was === button) return;
      }
      const plain = String(text || '').replace(/```[\s\S]*?```/g, ' (kode) ').replace(/[#>*_`|~]+/g, ' ').replace(/\[([^\]]+)\]\([^)]+\)/g, '$1').replace(/\s+/g, ' ').trim().slice(0, 6000);
      if (!plain) return;
      const u = new SpeechSynthesisUtterance(plain);
      u.lang = 'id-ID';
      const voice = synth.getVoices().find((v) => /^id(-|_)/i.test(v.lang));
      if (voice) u.voice = voice;
      u.onend = u.onerror = () => { if (speaking === button) { speaking = null; button.classList.remove('is-on'); } };
      speaking = button;
      button.classList.add('is-on');
      synth.speak(u);
    },
  };
})();

/* ---------- notifikasi & pengumuman */
const NOTIF_ICONS = { announcement: 'bullhorn', ticket_reply: 'life-ring', ticket_new: 'life-ring', ticket_customer_reply: 'life-ring', payment_paid: 'circle-check',
  payment_rejected: 'circle-xmark', storage_warn: 'hard-drive', storage_retention: 'broom', webhook_disabled: 'satellite-dish' };

function notificationCenter() {
  const st = { unread: 0, items: [], banners: [], timer: null };
  const dot = h('span', { class: 'bell-dot', hidden: true });
  const bell = h('button', { type: 'button', class: 'icon-btn bell-btn', 'aria-label': 'Notifikasi', title: 'Notifikasi', 'aria-haspopup': 'dialog' }, icon('bell'), dot);
  const bannerHost = h('div', { class: 'announce-host' });
  const paint = () => {
    dot.hidden = !st.unread;
    dot.textContent = st.unread > 9 ? '9+' : st.unread ? String(st.unread) : '';
    bell.setAttribute('aria-label', st.unread ? 'Notifikasi (' + st.unread + ' belum dibaca)' : 'Notifikasi');
    bannerHost.replaceChildren(...st.banners.slice(0, 2).map((b) => h('div', { class: 'announce ' + b.level, role: 'status' },
      icon(b.level === 'danger' ? 'triangle-exclamation' : b.level === 'warning' ? 'circle-exclamation' : b.level === 'success' ? 'circle-check' : 'bullhorn'),
      h('div', { class: 'announce-text' }, h('strong', { text: b.title }), h('span', { text: b.body.length > 220 ? b.body.slice(0, 220) + '…' : b.body })),
      b.link ? h('a', { class: 'btn sm ghost', href: b.link, target: /^https:/.test(b.link) ? '_blank' : null, rel: 'noopener', text: 'Selengkapnya' }) : null,
      iconBtn('xmark', 'Tutup pengumuman', async () => {
        const r = await api('announcement_dismiss', { id: b.id });
        st.banners = st.banners.filter((x) => x.id !== b.id);
        st.unread = r.unread;
        paint();
      }, 'sm'))));
  };
  const load = async () => {
    try {
      const r = await api('notification_list');
      Object.assign(st, { unread: r.unread, items: r.items || [], banners: r.banners || [] });
      paint();
    } catch (error) { if (error.status === 401) stop(); }
  };
  const stop = () => { clearInterval(st.timer); st.timer = null; };
  bell.addEventListener('click', () => runBusy(bell, async () => {
    await load();
    const list = h('div', { class: 'notif-list' });
    const render = () => list.replaceChildren(...(st.items.length ? st.items.map((n) => {
      const row = h('button', { type: 'button', class: 'notif' + (n.read ? '' : ' is-unread') },
        h('span', { class: 'notif-ic ' + (n.level || 'info') }, icon(NOTIF_ICONS[n.type] || 'bell')),
        h('span', { class: 'notif-text' }, h('strong', { text: n.title }), n.body ? h('small', { text: n.body }) : null, h('small', { class: 'muted', text: fmtDate(n.created_at) })));
      row.addEventListener('click', async () => {
        if (!n.read) { const r = await api('notification_read', { keys: [n.key] }); n.read = true; st.unread = r.unread; paint(); render(); }
        if (n.link) { modal.close(); if (/^https:/.test(n.link)) window.open(n.link, '_blank', 'noopener'); else navigate(n.link); }
      });
      return row;
    }) : [emptyState('bell-slash', 'Belum ada notifikasi', 'Balasan tiket, pembayaran, dan pengumuman akan muncul di sini.')]));
    render();
    const modal = openModal({
      title: 'Notifikasi', icon: 'bell', body: list,
      actions: [{ label: 'Tandai semua dibaca', icon: 'check-double', class: 'ghost', onClick: async () => {
        const r = await api('notification_read', { all: true });
        st.items.forEach((n) => { n.read = true; });
        st.unread = r.unread;
        paint();
        render();
        return false;
      } }, { label: 'Tutup', class: 'primary' }],
    });
  }));
  load();
  st.timer = setInterval(() => { if (!bell.isConnected) return stop(); if (document.visibilityState === 'visible') load(); }, 60000);
  return { bell, bannerHost, reload: load };
}

/* ---------- cookie consent */
const COOKIE_KEY = 'chatai.cookie_consent';
function cookieConsent() {
  if (state.app && state.app.cookie_banner === false) return;
  try { if (localStorage.getItem(COOKIE_KEY)) return; } catch { return; }
  if (document.querySelector('.cookie-bar')) return;
  const text = state.app?.cookie_text || 'Kami memakai cookie yang diperlukan agar Anda tetap masuk dan aplikasi aman. Cookie opsional (mis. analitik) hanya dipakai bila Anda setuju.';
  const close = (value) => { try { localStorage.setItem(COOKIE_KEY, JSON.stringify({ v: value, at: new Date().toISOString() })); } catch { /* abaikan */ } bar.remove(); };
  const bar = h('div', { class: 'cookie-bar', role: 'dialog', 'aria-live': 'polite', 'aria-label': 'Persetujuan cookie' },
    icon('cookie-bite'), h('p', null, text, ' ', h('a', { href: '/privasi', target: '_blank', rel: 'noopener', text: 'Kebijakan privasi' })),
    h('div', { class: 'row nowrap' }, btn('Hanya yang diperlukan', { class: 'sm ghost', onClick: () => close('necessary') }), btn('Terima semua', { class: 'sm primary', onClick: () => close('all') })));
  document.body.append(bar);
}

/* ---------- proyek */
function projectEditor(project, onSaved) {
  const name = input('text', { maxlength: 120, value: project?.name || '', placeholder: 'mis. Laporan keuangan 2026' });
  const desc = input('text', { maxlength: 255, value: project?.description || '', placeholder: 'Deskripsi singkat (opsional)' });
  const instr = h('textarea', { rows: 5, maxlength: 6000, placeholder: 'Instruksi untuk semua percakapan di proyek ini, mis. "Gunakan data dari file yang dilampirkan, jawab sebagai analis keuangan."' });
  instr.value = project?.instructions || '';
  let color = project?.color || 'indigo';
  const swatches = h('div', { class: 'swatches', role: 'radiogroup', 'aria-label': 'Warna proyek' });
  const paint = () => swatches.replaceChildren(...PROJECT_COLORS.map((c) => {
    const b = h('button', { type: 'button', class: 'swatch pc-' + c + (c === color ? ' is-on' : ''), role: 'radio', 'aria-checked': String(c === color), 'aria-label': c });
    b.addEventListener('click', () => { color = c; paint(); });
    return b;
  }));
  paint();
  openModal({
    title: project ? 'Pengaturan proyek' : 'Proyek baru', icon: 'folder-tree', wide: true,
    desc: 'Proyek mengelompokkan percakapan dengan instruksi dan basis pengetahuan (file) bersama.',
    body: h('div', { class: 'stack' }, field('Nama proyek', name), field('Deskripsi', desc), field('Instruksi proyek', instr), field('Warna', swatches)),
    actions: [{ label: 'Batal', class: 'ghost' }, { label: project ? 'Simpan' : 'Buat proyek', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
      const r = await api('project_save', { uuid: project?.uuid || '', name: name.value, description: desc.value, instructions: instr.value, color });
      toast(project ? 'Proyek disimpan.' : 'Proyek "' + r.project.name + '" dibuat.', 'success');
      onSaved?.(r.project);
    } }],
  });
}

async function uploadKnowledge(projectUuid, file) {
  const data = new FormData();
  data.append('uuid', projectUuid);
  data.append('files[]', file, file.name);
  const response = await fetch('?action=project_file_upload', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': state.csrf }, body: data });
  return (await parseApiResponse(response)).file;
}

/** Modal basis pengetahuan proyek: unggah, daftar, hapus, dan uji pencarian. */
async function projectKnowledge(projectUuid, onChange) {
  const list = h('div', { class: 'stack sm' });
  const fileInput = input('file', { multiple: true, accept: KB_ACCEPT, hidden: true, 'aria-label': 'Pilih file pengetahuan' });
  const results = h('div', { class: 'stack sm' });
  const q = input('search', { placeholder: 'Uji: tulis pertanyaan untuk melihat kutipan yang dipakai AI', 'aria-label': 'Uji pencarian' });
  let data = await api('project_get', { uuid: projectUuid });
  const render = () => list.replaceChildren(data.files.length ? h('ul', { class: 'kb-list' }, data.files.map((f) => h('li', { class: 'kb-item' },
    icon(FILE_ICONS[(f.name.split('.').pop() || '').toLowerCase()] || 'file-lines'),
    h('div', { class: 'kb-main' }, h('strong', { class: 'truncate', text: f.name }), h('small', { class: 'muted', text: fmtBytes(f.size) + ' · ' + fmtNum(f.chars) + ' karakter · ' + f.chunks + ' bagian' + (f.ocr ? ' · OCR' : '') })),
    iconBtn('trash-can', 'Hapus ' + f.name, async () => {
      await api('project_file_delete', { uuid: projectUuid, file_id: f.id });
      data = await api('project_get', { uuid: projectUuid });
      render();
      onChange?.();
    }, 'sm danger'))))
    : emptyState('book-open', 'Belum ada file', 'Unggah PDF, Word, Excel, PowerPoint, TXT/MD/CSV. Isinya dicari otomatis saat Anda bertanya di proyek ini.'));
  render();
  fileInput.addEventListener('change', async () => {
    const files = [...fileInput.files];
    fileInput.value = '';
    for (const file of files) {
      toast('Mengunggah ' + file.name + '…', 'info');
      try {
        const f = await uploadKnowledge(projectUuid, file);
        toast(f.name + ' ditambahkan (' + f.chunks + ' bagian).', 'success');
      } catch (error) { reportError(error); }
    }
    data = await api('project_get', { uuid: projectUuid });
    render();
    onChange?.();
  });
  q.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter') return;
    event.preventDefault();
    runBusy(q, async () => {
      const r = await api('project_search', { uuid: projectUuid, q: q.value });
      results.replaceChildren(...(r.results.length ? r.results.map((x) => h('div', { class: 'kb-hit' }, h('small', { class: 'muted', text: x.file + ' · bagian ' + x.part }), h('p', { text: x.excerpt })))
        : [h('small', { class: 'muted', text: 'Tidak ada kutipan yang cocok.' })]));
    });
  });
  openModal({
    title: 'Basis pengetahuan · ' + data.project.name, icon: 'book-open', wide: true,
    desc: 'File hanya dipakai di proyek ini dan dihitung dalam kuota penyimpanan akun. File proyek tidak terhapus otomatis oleh masa simpan.',
    body: h('div', { class: 'stack' }, fileInput, list, h('div', null, btn('Unggah file', { icon: 'upload', class: 'primary sm', onClick: () => fileInput.click() })),
      h('hr'), field('Uji pencarian (Enter)', q), results),
    actions: [{ label: 'Selesai', class: 'primary' }],
  });
}

/* ---------- berkas: kuota */
function storageQuotaBox(quota) {
  if (!quota) return null;
  const limited = quota.limit !== null && quota.limit !== undefined;
  const pct = limited ? Math.min(100, quota.pct || 0) : 0;
  const meter = h('div', { class: 'meter lg' + (pct >= 90 ? ' danger' : pct >= 75 ? ' warn' : '') }, h('i'));
  meter.firstChild.style.width = pct + '%';
  return h('div', { class: 'card card-pad stack sm storage-box' },
    h('div', { class: 'row between' }, h('strong', null, icon('database'), ' Penyimpanan akun'),
      h('span', { class: 'muted', text: limited ? fmtBytes(quota.used) + ' dari ' + fmtBytes(quota.limit) + ' (' + (quota.pct || 0).toLocaleString('id-ID') + '%)' : fmtBytes(quota.used) + ' · tanpa batas' })),
    limited ? meter : null,
    h('small', { class: 'muted', text: quota.retention_days ? 'Masa simpan paket Anda: lampiran dan dokumen AI yang lebih tua dari ' + quota.retention_days + ' hari dihapus otomatis. File basis pengetahuan proyek tidak ikut dihapus.' : 'Berkas disimpan selama akun aktif.' }),
    limited && pct >= 90 ? callout('warning', 'triangle-exclamation', 'Penyimpanan hampir penuh', 'Hapus berkas lama atau tingkatkan paket agar lampiran dan dokumen baru tetap bisa disimpan.') : null);
}

/* ---------- API: webhook */
async function webhookSection() {
  const box = h('div', { class: 'stack' });
  const load = async () => {
    const d = await api('webhook_list');
    if (!d.enabled) {
      box.replaceChildren(callout('info', 'lock', 'Webhook tersedia di paket berbayar', 'Terima pemberitahuan otomatis (invoice lunas, saldo menipis, kunci API dibuat/dicabut) ke server Anda.'),
        h('div', null, btn('Lihat paket', { icon: 'crown', class: 'sm', onClick: () => navigate('/?view=toko&tab=plan') })));
      return;
    }
    const rows = d.webhooks.map((w) => h('div', { class: 'wh-row' },
      h('div', { class: 'wh-main' },
        h('div', { class: 'row nowrap' }, h('code', { class: 'mono truncate', text: w.url }), w.active ? badge('Aktif', 'success') : badge('Nonaktif', 'warning')),
        h('small', { class: 'muted', text: w.events.join(', ') + (w.description ? ' · ' + w.description : '') }),
        w.disabled_reason ? h('small', { class: 'text-danger', text: w.disabled_reason }) : w.last_delivery_at ? h('small', { class: 'muted', text: 'Terakhir: ' + fmtDate(w.last_delivery_at) + ' · ' + (w.last_error || ('HTTP ' + w.last_status)) }) : null),
      d.can_manage ? h('div', { class: 'row nowrap' },
        btn('Uji', { icon: 'paper-plane', class: 'sm ghost', onClick: async () => {
          const r = await api('webhook_test', { id: w.id });
          toast(r.ok ? 'Ping terkirim · HTTP ' + r.status + ' · ' + r.ms + ' ms' : 'Ping gagal: ' + r.error, r.ok ? 'success' : 'error');
          load();
        } }),
        iconBtn('clock-rotate-left', 'Riwayat pengiriman', () => webhookDeliveries(w)),
        iconBtn('pen', 'Ubah webhook', () => webhookEditor(w, d.events, load)),
        iconBtn('key', 'Buat rahasia baru', async () => {
          if (!await confirmDialog({ title: 'Buat rahasia baru?', text: 'Rahasia lama langsung tidak berlaku. Perbarui server Anda dengan rahasia baru.', confirmLabel: 'Buat baru' })) return;
          showSecret((await api('webhook_rotate', { id: w.id })).secret);
        }),
        iconBtn('trash-can', 'Hapus webhook', async () => {
          if (!await confirmDialog({ title: 'Hapus webhook?', text: w.url, confirmLabel: 'Hapus', danger: true })) return;
          await api('webhook_delete', { id: w.id });
          load();
        }, 'danger')) : null));
    box.replaceChildren(
      rows.length ? h('div', { class: 'wh-list' }, rows) : emptyState('satellite-dish', 'Belum ada webhook', 'Tambahkan URL HTTPS milik Anda untuk menerima peristiwa.'),
      d.can_manage ? h('div', null, btn('Tambah webhook', { icon: 'plus', class: 'primary sm', onClick: () => webhookEditor(null, d.events, load) })) : h('small', { class: 'muted', text: 'Hanya owner/admin workspace yang dapat mengelola webhook.' }),
      h('details', { class: 'usage-table' }, h('summary', { text: 'Cara memverifikasi tanda tangan' }),
        codeBlock([
          '// Header: X-Webhook-Signature: t=<unix>,v1=<hex>',
          '// v1 = HMAC_SHA256(rahasia, "<t>.<isi body mentah>")',
          "const [t, v1] = sig.split(',').map((p) => p.split('=')[1]);",
          "const expected = crypto.createHmac('sha256', secret).update(t + '.' + rawBody).digest('hex');",
          "const ok = crypto.timingSafeEqual(Buffer.from(v1), Buffer.from(expected)) && Math.abs(Date.now() / 1000 - t) < 300;",
        ].join('\n'), 'javascript')));
  };
  const showSecret = (secret) => openModal({
    title: 'Rahasia webhook', icon: 'key', desc: 'Salin sekarang — rahasia hanya ditampilkan sekali.',
    body: h('div', { class: 'secret-box' }, h('code', { class: 'mono', text: secret }), iconBtn('copy', 'Salin', () => copyText(secret, 'Rahasia disalin.'), 'sm')),
    actions: [{ label: 'Sudah saya simpan', class: 'primary' }],
  });
  function webhookEditor(w, events, done) {
    const url = input('url', { value: w?.url || '', placeholder: 'https://server-anda.com/webhook', maxlength: 500 });
    const desc = input('text', { value: w?.description || '', maxlength: 120, placeholder: 'Catatan (opsional)' });
    const checks = Object.entries(events).map(([key, label]) => {
      const c = h('input', { type: 'checkbox', value: key, checked: w ? w.events.includes(key) : key !== 'ping' });
      return h('label', { class: 'check' }, c, h('span', null, h('code', { text: key }), ' — ' + label));
    });
    const active = switchEl(w ? w.active : true, null, 'Aktif');
    openModal({
      title: w ? 'Ubah webhook' : 'Webhook baru', icon: 'satellite-dish', wide: true,
      body: h('div', { class: 'stack' }, field('URL tujuan (HTTPS)', url, 'Wajib HTTPS publik. Balas 2xx dalam 15 detik; kegagalan dicoba ulang hingga 6 kali.'), field('Deskripsi', desc),
        h('div', { class: 'field' }, h('span', { text: 'Event' }), h('div', { class: 'stack xs' }, checks)), active),
      actions: [{ label: 'Batal', class: 'ghost' }, { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
        const r = await api('webhook_save', { id: w?.id || 0, url: url.value, description: desc.value, active: active.querySelector('input').checked,
          events: checks.map((l) => l.querySelector('input')).filter((c) => c.checked).map((c) => c.value) });
        done();
        if (r.secret) showSecret(r.secret);
      } }],
    });
  }
  async function webhookDeliveries(w) {
    const d = await api('webhook_deliveries', { id: w.id });
    openModal({
      title: 'Riwayat pengiriman', icon: 'clock-rotate-left', wide: true, desc: w.url,
      body: d.deliveries.length ? table([
        { label: 'Waktu', render: (x) => fmtDate(x.created_at) },
        { label: 'Event', render: (x) => h('code', { text: x.event }) },
        { label: 'Status', render: (x) => badge(x.status === 'success' ? 'Terkirim' : x.status === 'failed' ? 'Gagal' : x.status === 'retry' ? 'Diulang' : 'Antre', x.status === 'success' ? 'success' : x.status === 'failed' ? 'danger' : 'warning') },
        { label: 'Respons', render: (x) => h('small', { class: 'muted', text: (x.response_code ? 'HTTP ' + x.response_code + ' · ' : '') + (x.duration_ms ? x.duration_ms + ' ms · ' : '') + (x.response || '').slice(0, 80) }) },
        { label: '', render: (x) => x.status === 'success' ? null : btn('Kirim ulang', { class: 'sm ghost', onClick: async () => { await api('webhook_redeliver', { id: w.id, delivery_id: x.id }); toast('Dijadwalkan ulang (dikirim cron dalam ±1 menit).', 'success'); } }) },
      ], d.deliveries) : emptyState('inbox', 'Belum ada pengiriman', 'Peristiwa akan muncul di sini.'),
      actions: [{ label: 'Tutup', class: 'primary' }],
    });
  }
  await load();
  return card('Webhook', 'Server Anda menerima POST JSON bertanda tangan HMAC-SHA256 setiap kali peristiwa terjadi di workspace ini.', box);
}

/* ---------- admin: pengumuman */
async function adminAnnouncementsPage() {
  const box = h('div', { class: 'stack' });
  const levelTone = { info: 'accent', success: 'success', warning: 'warning', danger: 'danger' };
  const render = (d) => {
    box.replaceChildren(
      h('div', null, btn('Pengumuman baru', { icon: 'plus', class: 'primary', onClick: () => editor(null, d) })),
      d.announcements.length ? table([
        { label: 'Judul', render: (a) => h('div', { class: 'stack xs' }, h('strong', { text: a.title }), h('small', { class: 'muted truncate', text: a.body.slice(0, 110) })) },
        { label: 'Audiens', render: (a) => d.audiences[a.audience] || a.audience },
        { label: 'Level', render: (a) => badge(a.level, levelTone[a.level] || '') },
        { label: 'Status', render: (a) => a.live ? badge('Tayang', 'success') : a.active ? badge('Terjadwal/berakhir', 'warning') : badge('Nonaktif', '') },
        { label: 'Dibaca', num: true, render: (a) => fmtNum(a.reads) },
        { label: 'Email', render: (a) => a.send_email ? (a.email_done ? fmtNum(a.email_sent) + ' terkirim' : 'mengirim… (' + fmtNum(a.email_sent) + ')') : '—' },
        { label: '', render: (a) => h('div', { class: 'row nowrap' }, iconBtn('pen', 'Ubah', () => editor(a, d), 'sm'),
          iconBtn('trash-can', 'Hapus', async () => { if (await confirmDialog({ title: 'Hapus pengumuman?', text: a.title, confirmLabel: 'Hapus', danger: true })) render(await api('admin_announcement_delete', { id: a.id })); }, 'sm danger')) },
      ], d.announcements) : emptyState('bullhorn', 'Belum ada pengumuman', 'Pengumuman tampil sebagai banner di aplikasi dan di pusat notifikasi pengguna.'));
  };
  const toLocal = (v) => { if (!v) return ''; const dt = new Date(String(v).replace(' ', 'T') + 'Z'); const p = (n) => String(n).padStart(2, '0'); return dt.getFullYear() + '-' + p(dt.getMonth() + 1) + '-' + p(dt.getDate()) + 'T' + p(dt.getHours()) + ':' + p(dt.getMinutes()); };
  const toIso = (v) => v ? new Date(v).toISOString() : '';
  function editor(a, d) {
    const title = input('text', { maxlength: 160, value: a?.title || '' });
    const body = h('textarea', { rows: 5, maxlength: 4000 });
    body.value = a?.body || '';
    const level = selectEl(d.levels.map((l) => [l, { info: 'Info', success: 'Sukses', warning: 'Peringatan', danger: 'Penting' }[l] || l]), a?.level || 'info');
    const audience = selectEl(Object.entries(d.audiences), a?.audience || 'all');
    const link = input('text', { maxlength: 255, value: a?.link || '', placeholder: '/?view=toko atau https://…' });
    const starts = input('datetime-local', { value: toLocal(a?.starts_at) });
    const ends = input('datetime-local', { value: toLocal(a?.ends_at) });
    const active = switchEl(a ? a.active : true, null, 'Aktif');
    const email = switchEl(a ? a.send_email : false, null, 'Kirim juga lewat email ke audiens', { disabled: Boolean(a?.send_email) || !d.mail });
    openModal({
      title: a ? 'Ubah pengumuman' : 'Pengumuman baru', icon: 'bullhorn', wide: true,
      body: h('div', { class: 'stack' }, field('Judul', title), field('Isi', body), h('div', { class: 'grid cols-2' }, field('Level', level), field('Audiens', audience)),
        field('Tautan (opsional)', link), h('div', { class: 'grid cols-2' }, field('Mulai tayang', starts, 'Kosong = sekarang.'), field('Berakhir', ends, 'Kosong = sampai dinonaktifkan.')), active, email,
        !d.mail ? h('small', { class: 'muted', text: 'Email belum dikonfigurasi, jadi pengumuman hanya tampil di aplikasi.' }) : h('small', { class: 'muted', text: 'Email dikirim bertahap oleh cron (±80 per menit) dan hanya sekali.' })),
      actions: [{ label: 'Batal', class: 'ghost' }, { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
        render(await api('admin_announcement_save', { id: a?.id || 0, title: title.value, body: body.value, level: level.value, audience: audience.value, link: link.value,
          starts_at: toIso(starts.value), ends_at: toIso(ends.value), active: active.querySelector('input').checked, send_email: email.querySelector('input').checked }));
        toast('Pengumuman disimpan.', 'success');
      } }],
    });
  }
  render(await api('admin_announcement_list'));
  return box;
}

/* ---------- admin: template email */
async function adminEmailTemplatesPage() {
  const box = h('div', { class: 'stack' });
  const render = (d) => {
    box.replaceChildren(
      d.mail?.sends ? null : callout('warning', 'triangle-exclamation', 'Email belum dikonfigurasi', 'Template tetap bisa disunting; email baru terkirim setelah SMTP diatur di Pengaturan sistem.'),
      table([
        { label: 'Template', render: (t) => h('div', { class: 'stack xs' }, h('strong', { text: t.label }), h('small', { class: 'muted', text: t.subject })) },
        { label: 'Status', render: (t) => t.customized ? badge('Diubah', 'accent') : badge('Bawaan', '') },
        { label: 'Diperbarui', render: (t) => t.updated_at ? fmtDate(t.updated_at) : '—' },
        { label: '', render: (t) => btn('Sunting', { icon: 'pen', class: 'sm', onClick: () => editor(t) }) },
      ], d.templates));
  };
  function editor(t) {
    const subject = input('text', { maxlength: 200, value: t.subject });
    const body = h('textarea', { rows: 12, maxlength: 10000, class: 'mono' });
    body.value = t.body;
    const preview = h('div', { class: 'email-preview' });
    const showPreview = async () => {
      const p = await api('admin_email_template_preview', { code: t.code, subject: subject.value, body: body.value });
      preview.replaceChildren(h('small', { class: 'muted', text: 'Subjek' }), h('strong', { text: p.subject }), h('pre', { text: p.body }));
    };
    const vars = h('div', { class: 'row wrap' }, t.vars.map((v) => {
      const chip = h('button', { type: 'button', class: 'chip sm', text: '{{' + v + '}}', title: 'Sisipkan' });
      chip.addEventListener('click', () => { const s = body.selectionStart; body.setRangeText('{{' + v + '}}', s, body.selectionEnd, 'end'); body.focus(); });
      return chip;
    }));
    body.addEventListener('input', debounce(() => showPreview().catch(() => {}), 500));
    subject.addEventListener('input', debounce(() => showPreview().catch(() => {}), 500));
    openModal({
      title: 'Template: ' + t.label, icon: 'envelope-open-text', wide: true,
      body: h('div', { class: 'stack' }, field('Subjek', subject), field('Isi (teks biasa)', body), h('div', { class: 'field' }, h('span', { text: 'Variabel' }), vars),
        t.code === 'layout' ? h('small', { class: 'muted', text: 'Bingkai membungkus semua email: {{content}} diganti isi email masing-masing.' }) : null,
        h('div', { class: 'field' }, h('span', { text: 'Pratinjau (data contoh)' }), preview)),
      actions: [
        { label: 'Kembalikan bawaan', class: 'danger-ghost', icon: 'rotate-left', onClick: async () => { render(await api('admin_email_template_reset', { code: t.code })); toast('Template bawaan dipulihkan.', 'success'); } },
        { label: 'Kirim uji ke saya', class: 'ghost', icon: 'paper-plane', onClick: async () => { const r = await api('admin_email_template_test', { code: t.code }); toast('Email uji (versi tersimpan) dikirim ke ' + r.to + '.', 'success'); return false; } },
        { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => { render(await api('admin_email_template_save', { code: t.code, subject: subject.value, body: body.value })); toast('Template disimpan.', 'success'); } },
      ],
    });
    showPreview().catch(() => {});
  }
  render(await api('admin_email_templates'));
  return box;
}
