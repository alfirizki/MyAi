/* ---------------------------------------------------------------- streaming, pratinjau file, PWA & notifikasi */

/**
 * Kirim chat via SSE (action chat_stream). onEvent(type, data) dipanggil untuk meta/delta/status/sources.
 * Mengembalikan hasil akhir (event "done"). Error validasi sebelum stream → JSON biasa (dilempar seperti api()).
 * Bila stream terputus sebelum "done", error.streamBroken = true (jawaban mungkin sudah tersimpan).
 */
async function chatStream(payload, onEvent, signal) {
  const response = await fetch('?action=chat_stream', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf, Accept: 'text/event-stream' },
    body: JSON.stringify(payload),
    signal,
  });
  const type = response.headers.get('Content-Type') || '';
  if (!response.ok || !type.includes('text/event-stream') || !response.body) {
    const result = await parseApiResponse(response);
    if (result && typeof result.csrf === 'string' && result.csrf) state.csrf = result.csrf;
    // Server lama tanpa SSE → anggap sebagai hasil chat biasa.
    if (result && typeof result.answer === 'string') return result;
    throw Error('Respons streaming tidak valid.');
  }
  const reader = response.body.getReader();
  const decoder = new TextDecoder();
  let buffer = '';
  let done = null;
  const handle = (block) => {
    let event = 'message';
    const data = [];
    for (const line of block.split('\n')) {
      if (line.startsWith('event:')) event = line.slice(6).trim();
      else if (line.startsWith('data:')) data.push(line.slice(5).replace(/^ /, ''));
    }
    if (!data.length) return;
    let parsed;
    try { parsed = JSON.parse(data.join('\n')); } catch { return; }
    if (event === 'done') done = parsed;
    else if (event === 'error') {
      const error = Error(parsed.error || 'Terjadi kesalahan.');
      error.status = parsed.status || 500;
      error.data = parsed;
      throw error;
    } else onEvent(event, parsed);
  };
  for (;;) {
    const { value, done: finished } = await reader.read();
    if (finished) break;
    buffer += decoder.decode(value, { stream: true }).replace(/\r\n/g, '\n');
    let index;
    while ((index = buffer.indexOf('\n\n')) >= 0) {
      const block = buffer.slice(0, index);
      buffer = buffer.slice(index + 2);
      handle(block);
    }
  }
  if (buffer.trim()) handle(buffer);
  if (!done) {
    const error = Error('Koneksi streaming terputus sebelum jawaban selesai.');
    error.streamBroken = true;
    throw error;
  }
  return done;
}

/* ---------- dokumen & gambar hasil AI */

const DOC_EXT_RE = /^[\w-]+\.(txt|docx|xlsx|pptx|pdf|html|png|jpg|webp)$/;

async function documentBlob(messageId) {
  const response = await apiBlob('document_download', { message_id: messageId });
  return response.blob();
}

/** Gambar hasil skill Gambar, dimuat sebagai blob (img-src mengizinkan blob:). */
function generatedImage(documentFile, onOpen) {
  const frame = h('button', { type: 'button', class: 'gen-image is-loading', 'aria-label': 'Perbesar gambar' }, h('span', { class: 'spinner' }));
  documentBlob(documentFile.message_id).then((blob) => {
    const url = URL.createObjectURL(blob);
    const img = h('img', { alt: 'Gambar hasil AI', loading: 'lazy' });
    img.src = url;
    frame.replaceChildren(img);
    frame.classList.remove('is-loading');
    frame.addEventListener('click', () => onOpen(blob));
  }).catch(() => {
    frame.classList.remove('is-loading');
    frame.replaceChildren(icon('image'), h('small', { text: 'Gambar tidak dapat dimuat.' }));
  });
  return frame;
}

/** Ambil isi blok kode pertama berbahasa tertentu dari Markdown. */
function codeFenceContent(markdown, lang) {
  const match = String(markdown || '').match(new RegExp('```' + lang + '[^\\n]*\\n([\\s\\S]*?)```', 'i'));
  return match ? match[1] : '';
}

/** Pecah jawaban Markdown menjadi slide (## Judul) untuk pratinjau PPTX. */
function slidesFromMarkdown(markdown) {
  const lines = String(markdown || '').split('\n');
  const slides = [];
  let current = null;
  let deckTitle = '';
  for (const raw of lines) {
    const line = raw.trimEnd();
    if (/^#\s+/.test(line) && !deckTitle) { deckTitle = line.replace(/^#\s+/, ''); continue; }
    if (/^##\s+/.test(line)) { current = { title: line.replace(/^##\s+/, ''), body: [] }; slides.push(current); continue; }
    if (/^>\s*Catatan:/i.test(line)) continue;
    if (current) current.body.push(line);
  }
  if (deckTitle) slides.unshift({ title: deckTitle, body: [], cover: true });
  return slides;
}

function previewSlides(markdown) {
  const slides = slidesFromMarkdown(markdown);
  if (!slides.length) return h('div', { class: 'preview-md' }, renderMarkdown(markdown));
  return h('div', { class: 'slide-grid' }, slides.map((slide, index) => h('article', { class: 'slide' + (slide.cover ? ' cover' : '') },
    h('span', { class: 'slide-no', text: String(index + 1) }),
    h('h3', { text: slide.title }),
    slide.body.join('\n').trim() ? h('div', { class: 'slide-body' }, renderMarkdown(slide.body.join('\n'))) : null)));
}

/**
 * Modal pratinjau dokumen. source: { message_id, name, kind, markdown? }.
 * PDF/gambar/TXT dari blob, HTML lewat /preview/doc/{id} (iframe ter-sandbox, CSP sendiri),
 * DOCX/XLSX/PPTX dirender dari Markdown jawaban (format aslinya tetap bisa diunduh).
 */
function openPreview(source, preloaded) {
  const name = DOC_EXT_RE.test(source.name || '') ? source.name : 'dokumen.txt';
  const ext = name.split('.').pop().toLowerCase();
  const body = h('div', { class: 'preview-body is-' + ext }, h('div', { class: 'preview-loading' }, h('span', { class: 'spinner' }), h('span', { text: 'Memuat pratinjau…' })));
  const urls = [];
  const modal = openModal({
    title: name, desc: docMeta(name).label, icon: docMeta(name).icon, wide: true, body,
    actions: [
      { label: 'Tutup' },
      { label: 'Unduh', icon: 'download', class: 'primary', onClick: async () => { downloadBlob(preloaded || await documentBlob(source.message_id), name); return false; } },
    ],
    onClose: () => urls.forEach((url) => URL.revokeObjectURL(url)),
  });
  modal.root.classList.add('preview-modal');
  (async () => {
    if (ext === 'html') {
      const frame = h('iframe', { class: 'preview-frame', title: 'Pratinjau ' + name, sandbox: 'allow-scripts allow-popups allow-forms allow-modals', referrerpolicy: 'no-referrer' });
      frame.src = '/preview/doc/' + encodeURIComponent(source.message_id);
      const toolbar = h('div', { class: 'preview-toolbar' },
        h('div', { class: 'seg', role: 'group', 'aria-label': 'Lebar pratinjau' }, [['Desktop', 'desktop', ''], ['Tablet', 'tablet-screen-button', 'tablet'], ['Ponsel', 'mobile-screen', 'mobile']].map(([label, ic, cls]) => {
          const b = btn(label, { icon: ic, class: 'sm ghost', onClick: () => { frame.className = 'preview-frame ' + cls; } });
          return b;
        })),
        source.markdown ? btn('Salin kode', { icon: 'copy', class: 'sm', onClick: () => copyText(codeFenceContent(source.markdown, 'html') || source.markdown, 'Kode HTML disalin.') }) : null);
      body.replaceChildren(toolbar, h('div', { class: 'preview-stage' }, frame));
      return;
    }
    if (['docx', 'xlsx', 'pptx'].includes(ext)) {
      if (!source.markdown) { body.replaceChildren(emptyState(docMeta(name).icon, 'Pratinjau tidak tersedia', 'Unduh file untuk membukanya di aplikasi Office.')); return; }
      body.replaceChildren(
        callout('info', 'circle-info', 'Pratinjau isi', 'Tampilan disederhanakan dari isi jawaban. Unduh untuk melihat format ' + ext.toUpperCase() + ' aslinya.'),
        ext === 'pptx' ? previewSlides(source.markdown) : h('div', { class: 'preview-md msg-content' }, renderMarkdown(source.markdown)));
      return;
    }
    const blob = preloaded || await documentBlob(source.message_id);
    if (ext === 'txt') {
      body.replaceChildren(h('pre', { class: 'preview-text', text: await blob.text() }));
      return;
    }
    const url = URL.createObjectURL(blob);
    urls.push(url);
    if (ext === 'pdf') {
      const frame = h('iframe', { class: 'preview-frame', title: 'Pratinjau ' + name });
      frame.src = url;
      body.replaceChildren(h('div', { class: 'preview-stage' }, frame));
    } else {
      const img = h('img', { class: 'preview-image', alt: name });
      img.src = url;
      body.replaceChildren(img);
    }
  })().catch((error) => body.replaceChildren(callout('danger', 'circle-exclamation', 'Gagal memuat pratinjau', error.message)));
  return modal;
}

/** Pratinjau lampiran lokal (sebelum dikirim) — hanya gambar & PDF. */
function previewLocalFile(file) {
  const ext = file.name.split('.').pop().toLowerCase();
  const url = URL.createObjectURL(file);
  let node;
  if (ext === 'pdf') { node = h('iframe', { class: 'preview-frame', title: file.name }); node.src = url; node = h('div', { class: 'preview-stage' }, node); }
  else { node = h('img', { class: 'preview-image', alt: file.name }); node.src = url; }
  const modal = openModal({ title: file.name, desc: fmtBytes(file.size), icon: ext === 'pdf' ? 'file-pdf' : 'image', wide: true, body: h('div', { class: 'preview-body' }, node), actions: [{ label: 'Tutup' }], onClose: () => URL.revokeObjectURL(url) });
  modal.root.classList.add('preview-modal');
}

/** Daftar sumber riset web. */
function sourcesList(sources) {
  if (!Array.isArray(sources) || !sources.length) return null;
  const safe = sources.filter((s) => /^https?:\/\//i.test(String(s.url || '')));
  if (!safe.length) return null;
  return h('details', { class: 'sources', open: true },
    h('summary', null, icon('globe'), h('span', { text: safe.length + ' sumber web' })),
    h('ol', null, safe.map((s) => {
      let host = '';
      try { host = new URL(s.url).hostname.replace(/^www\./, ''); } catch { host = ''; }
      return h('li', null, h('a', { href: s.url, target: '_blank', rel: 'noopener noreferrer nofollow' }, h('strong', { text: String(s.title || s.url) }), h('small', { text: host })));
    })));
}

/* ---------- PWA & notifikasi */

const NOTIFY_KEY = 'chatai-notify';
const MODEL_KEY = 'chatai-model';
function notificationsSupported() { return 'Notification' in window; }
function notificationsEnabled() {
  return notificationsSupported() && Notification.permission === 'granted' && localStorage.getItem(NOTIFY_KEY) === '1';
}
async function setNotifications(on) {
  if (!notificationsSupported()) throw Error('Browser ini tidak mendukung notifikasi.');
  if (on) {
    const permission = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
    if (permission !== 'granted') { localStorage.removeItem(NOTIFY_KEY); throw Error('Izin notifikasi ditolak di browser. Ubah izin situs untuk mengaktifkannya.'); }
    localStorage.setItem(NOTIFY_KEY, '1');
  } else localStorage.removeItem(NOTIFY_KEY);
}
/** Tampilkan notifikasi bila tab sedang tidak terlihat. */
async function notifyAnswer(title, text, url) {
  if (!notificationsEnabled() || document.visibilityState === 'visible') return;
  const options = { body: Array.from(String(text || '')).slice(0, 140).join(''), icon: '/icons/icon-192.png', badge: '/icons/icon-192.png', tag: 'chatai-answer', data: { url } };
  try {
    const registration = await navigator.serviceWorker?.getRegistration();
    if (registration) return registration.showNotification(title, options);
    const notification = new Notification(title, options);
    notification.onclick = () => { window.focus(); notification.close(); };
  } catch { /* abaikan */ }
}

let installPrompt = null;
window.addEventListener('beforeinstallprompt', (event) => { event.preventDefault(); installPrompt = event; });
window.addEventListener('appinstalled', () => { installPrompt = null; toast('Aplikasi terpasang.', 'success'); });
function canInstallApp() { return Boolean(installPrompt); }
async function installApp() {
  if (!installPrompt) throw Error('Gunakan menu browser: "Tambahkan ke layar utama" / "Pasang aplikasi".');
  installPrompt.prompt();
  await installPrompt.userChoice.catch(() => null);
  installPrompt = null;
}
if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost' || location.hostname === '127.0.0.1')) {
  window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
}
