/* =========================================================================
 * Chat AI — UI frontend (vanilla JS, tanpa dependensi)
 * Patuh CSP: script-src 'self', style-src 'self', img-src 'self'.
 *  - Tidak memakai innerHTML untuk konten dinamis.
 *  - Tidak memakai atribut style (hanya CSSOM element.style.*).
 *  - Gambar/PDF hasil AI dimuat sebagai blob: (img-src & frame-src mengizinkan blob:).
 * ========================================================================= */
'use strict';

/* ---------------------------------------------------------------- config */

/**
 * Endpoint opsional yang belum dipakai UI lama. Backend sudah punya kolom
 * `pinned`/`archived` dan migrasi "expiring snapshot shares", tetapi nama
 * action-nya belum terverifikasi. Sesuaikan nama di sini bila berbeda —
 * jika server menjawab 404 "Tidak ditemukan.", UI menampilkan pesan
 * "belum tersedia" tanpa merusak fitur lain.
 */
const OPTIONAL_ACTIONS = Object.freeze({
  conversationUpdate: 'conversation_update', // {uuid, title?, pinned?, archived?}
  shareCreate: 'conversation_share_create',  // {uuid, ttl_seconds} -> {share:{url|token, expires_at}}
  shareRevoke: 'conversation_share_revoke',  // {uuid}
  accountExport: 'account_export',           // {} -> JSON / file
  accountDelete: 'account_delete',           // {current_password}
});

const ATTACHMENT_MAX_FILES = 5;
const ATTACHMENT_MAX_BYTES = 10 * 1024 * 1024;
const ATTACHMENT_MAX_TOTAL_BYTES = 25 * 1024 * 1024;
const ATTACHMENT_ACCEPT = '.pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.webp,.bmp,.avif';
const ATTACHMENT_EXTENSIONS = new Set(ATTACHMENT_ACCEPT.split(','));
const IMAGE_EXTENSIONS = new Set(['.jpg', '.jpeg', '.png', '.gif', '.webp', '.bmp', '.avif']);
const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const MIN_PASSWORD = 12;

const DOC_FORMATS = [
  ['', 'Chat biasa', 'comment'],
  ['txt', 'Dokumen TXT', 'file-lines'],
  ['docx', 'Dokumen Word (DOCX)', 'file-word'],
  ['xlsx', 'Spreadsheet (XLSX)', 'file-excel'],
  ['pptx', 'Presentasi (PPTX)', 'file-powerpoint'],
  ['pdf', 'Dokumen PDF', 'file-pdf'],
  ['html', 'Halaman HTML (pratinjau)', 'file-code'],
];

const ADMIN_ROUTES = Object.freeze({
  '/dashboard': 'overview',
  '/dashboard/pengguna': 'users',
  '/dashboard/laporan-token': 'report',
  '/dashboard/provider': 'providers',
  '/dashboard/model': 'models',
  '/dashboard/billing': 'billing',
  '/dashboard/pembayaran': 'payments',
  '/dashboard/audit': 'audit',
  '/dashboard/sistem': 'system',
  '/dashboard/skill': 'skills',
  '/dashboard/api': 'api',
  '/dashboard/pembaruan': 'update',
  '/dashboard/toko': 'store',
  '/dashboard/tiket': 'tickets',
  '/dashboard/audit-konten': 'content',
  '/dashboard/pengaturan-akun': 'account',
  '/dashboard/pengumuman': 'announcements',
  '/dashboard/template-email': 'emails',
});

/* ---------------------------------------------------------------- state */

const state = {
  csrf: '',
  user: null,
  mail: null,       // hasil mail_status (cache)
  adminData: null,  // hasil admin_list (cache)
  app: null,        // {name, registration_open} dari session
};

const appRoot = document.querySelector('#app');

/* ---------------------------------------------------------------- DOM helpers */

const PROP_KEYS = new Set(['value', 'checked', 'disabled', 'hidden', 'selected', 'multiple', 'readOnly', 'required', 'rows', 'type', 'accept', 'min', 'max', 'step', 'placeholder', 'autocomplete', 'inputMode', 'maxLength', 'tabIndex', 'id', 'name', 'htmlFor', 'title', 'href', 'download', 'open']);

/** h('div', {class, text, onclick, 'aria-label'}, ...children) */
function h(tag, props, ...children) {
  const node = document.createElement(tag);
  if (props) {
    for (const [key, value] of Object.entries(props)) {
      if (value === null || value === undefined || value === false) continue;
      if (key === 'style') throw Error('Atribut style tidak diizinkan (CSP).');
      if (key === 'class') node.className = value;
      else if (key === 'text') node.textContent = value;
      else if (key === 'dataset') Object.assign(node.dataset, value);
      else if (key.startsWith('on') && typeof value === 'function') node.addEventListener(key.slice(2), value);
      else if (PROP_KEYS.has(key)) node[key] = value;
      else node.setAttribute(key, value === true ? '' : String(value));
    }
  }
  appendKids(node, children);
  return node;
}

function appendKids(node, children) {
  for (const child of children.flat(Infinity)) {
    if (child === null || child === undefined || child === false) continue;
    node.append(child instanceof Node ? child : document.createTextNode(String(child)));
  }
  return node;
}

function icon(name, cls = '') {
  return h('i', { class: 'fa-solid fa-' + name + ' ui-icon ' + cls, 'aria-hidden': 'true' });
}

/** Tombol standar. opts: {icon, class, onClick, title, type, label (aria)} */
function btn(label, opts = {}) {
  const node = h('button', {
    type: opts.type || 'button',
    class: 'btn ' + (opts.class || ''),
    title: opts.title,
    'aria-label': opts.ariaLabel,
    disabled: opts.disabled,
  }, opts.icon ? icon(opts.icon) : null, label ? h('span', { text: label }) : null);
  if (opts.onClick) node.addEventListener('click', (event) => runBusy(node, () => opts.onClick(event)));
  return node;
}

function iconBtn(name, label, onClick, cls = '') {
  const node = h('button', { type: 'button', class: 'icon-btn ' + cls, 'aria-label': label, title: label }, icon(name));
  if (onClick) node.addEventListener('click', (event) => runBusy(node, () => onClick(event)));
  return node;
}

/** Menjalankan aksi async dengan status loading + error toast. */
async function runBusy(button, fn) {
  if (button.classList.contains('is-loading')) return;
  const wasDisabled = button.disabled;
  button.classList.add('is-loading');
  button.disabled = true;
  try {
    return await fn();
  } catch (error) {
    reportError(error);
  } finally {
    if (button.isConnected) {
      button.classList.remove('is-loading');
      button.disabled = wasDisabled;
    }
  }
}

function reportError(error) {
  if (!error) return;
  if (error.status === 401 && state.user) {
    state.user = null;
    toast('Sesi berakhir. Silakan masuk kembali.', 'warning');
    showAuth('login');
    return;
  }
  console.error(error);
  toast(error.message || String(error), 'error');
}

function field(label, input, hint) {
  return h('label', { class: 'field' }, h('span', { text: label }), input, hint ? h('small', { text: hint }) : null);
}

function input(type = 'text', props = {}) {
  return h('input', Object.assign({ type }, props));
}

function passwordInput(props = {}) {
  const inp = input('password', Object.assign({ autocomplete: 'current-password' }, props));
  const toggle = iconBtn('eye', 'Tampilkan kata sandi', () => {
    const show = inp.type === 'password';
    inp.type = show ? 'text' : 'password';
    toggle.replaceChildren(icon(show ? 'eye-slash' : 'eye'));
    toggle.setAttribute('aria-label', show ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi');
  }, 'sm');
  const wrap = h('div', { class: 'input-wrap has-action' }, inp, toggle);
  wrap.input = inp;
  return wrap;
}

function selectEl(options, value, props = {}) {
  const node = h('select', props);
  for (const opt of options) {
    const [val, label] = Array.isArray(opt) ? opt : [opt, opt];
    node.append(h('option', { value: String(val), text: label, selected: String(val) === String(value) }));
  }
  return node;
}

function switchEl(checked, onChange, label, props = {}) {
  const inp = h('input', { type: 'checkbox', checked: Boolean(checked), disabled: props.disabled, 'aria-label': props.ariaLabel || label });
  const node = h('label', { class: 'switch', title: props.title }, inp, h('span', { class: 'track' }), label ? h('span', { text: label }) : null);
  if (onChange) inp.addEventListener('change', async () => {
    inp.disabled = true;
    try { await onChange(inp.checked); } catch (error) { inp.checked = !inp.checked; reportError(error); }
    finally { if (!props.disabled) inp.disabled = false; }
  });
  node.input = inp;
  return node;
}

function badge(text, tone = '', plain = false) {
  return h('span', { class: 'badge ' + tone + (plain ? ' plain' : ''), text });
}

function callout(tone, iconName, title, text) {
  return h('div', { class: 'callout ' + tone }, icon(iconName), h('div', null, title ? h('strong', { text: title }) : null, text ? h('span', { text }) : null));
}

function emptyState(iconName, title, text, action) {
  return h('div', { class: 'empty-state' }, icon(iconName), h('strong', { text: title }), text ? h('span', { text }) : null, action || null);
}

function card(title, desc, body, headExtra) {
  return h('section', { class: 'card' },
    title ? h('div', { class: 'card-head' }, h('div', null, h('h2', { text: title }), desc ? h('p', { text: desc }) : null), headExtra || null) : null,
    h('div', { class: 'card-body' }, body));
}

function skeletonRows(count = 3) {
  return h('div', { class: 'stack' }, Array.from({ length: count }, () => h('div', { class: 'skeleton' })));
}

function table(columns, rows, opts = {}) {
  const thead = h('thead', null, h('tr', null, columns.map((col) => h('th', { class: col.num ? 'num' : '', text: col.label }))));
  const tbody = h('tbody', null, rows.map((row) => h('tr', null, columns.map((col) => {
    const value = col.render ? col.render(row) : row[col.key];
    return h('td', { class: col.num ? 'num' : '' }, value === null || value === undefined || value === '' ? '—' : value);
  }))));
  const tbl = h('table', { class: 'table' }, thead, tbody);
  if (opts.footer) tbl.append(h('tfoot', null, h('tr', null, opts.footer.map((cell, i) => h('td', { class: columns[i]?.num ? 'num' : '' }, cell)))));
  return h('div', { class: 'table-wrap' }, tbl);
}

/* ---------------------------------------------------------------- format */

const nf = new Intl.NumberFormat('id-ID');
function fmtNum(value) {
  if (value === null || value === undefined || value === '') return 'Tidak tersedia';
  const n = Number(value);
  return Number.isFinite(n) ? nf.format(n) : String(value);
}
function fmtCompact(value) {
  const n = Number(value) || 0;
  return new Intl.NumberFormat('id-ID', { notation: 'compact', maximumFractionDigits: 1 }).format(n);
}
function fmtBytes(bytes) {
  if (!Number.isFinite(bytes) || bytes < 1) return '0 B';
  const units = ['B', 'KiB', 'MiB', 'GiB'];
  const level = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
  return (bytes / 1024 ** level).toLocaleString('id-ID', { maximumFractionDigits: level ? 1 : 0 }) + ' ' + units[level];
}
function toDate(value) {
  if (value === null || value === undefined || value === '') return null;
  if (typeof value === 'number' || /^\d+$/.test(String(value))) return new Date(Number(value) * 1000);
  // "2026-12-10 03:42:32" dianggap UTC
  const text = String(value);
  const iso = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/.test(text) ? text.replace(' ', 'T') + 'Z' : text;
  const date = new Date(iso);
  return Number.isNaN(date.getTime()) ? null : date;
}
/** Semua waktu aplikasi ditampilkan dalam WIB (GMT+7), apa pun zona waktu perangkat. */
const APP_TZ = 'Asia/Jakarta';
function fmtDate(value, withTime = true) {
  const date = toDate(value);
  if (!date) return '—';
  return withTime
    ? date.toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: APP_TZ }) + ' WIB'
    : date.toLocaleDateString('id-ID', { dateStyle: 'medium', timeZone: APP_TZ });
}
/** UTC dari server ⇄ nilai <input type="datetime-local"> dalam WIB. */
function utcToWibInput(utc) {
  const d = toDate(utc);
  if (!d) return '';
  return new Date(d.getTime() + 7 * 3600e3).toISOString().slice(0, 16);
}
function wibInputToUtc(local) {
  if (!local) return '';
  const d = new Date(local + ':00+07:00');
  return Number.isNaN(d.getTime()) ? '' : d.toISOString();
}
function relTime(value) {
  const date = toDate(value);
  if (!date) return '—';
  const diff = (date.getTime() - Date.now()) / 1000;
  const rtf = new Intl.RelativeTimeFormat('id-ID', { numeric: 'auto' });
  const steps = [[60, 'second'], [3600, 'minute'], [86400, 'hour'], [604800, 'day'], [2629800, 'week'], [31557600, 'month'], [Infinity, 'year']];
  const div = { second: 1, minute: 60, hour: 3600, day: 86400, week: 604800, month: 2629800, year: 31557600 };
  for (const [limit, unit] of steps) if (Math.abs(diff) < limit) return rtf.format(Math.round(diff / div[unit]), unit);
  return fmtDate(value);
}
/** Rupiah dari micro-rupiah (saldo & biaya API); desimal hanya untuk nominal kecil. */
function fmtMicros(micros) {
  const rp = (Number(micros) || 0) / 1e6;
  const small = Math.abs(rp) < 100 && rp % 1 !== 0;
  return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: small ? 2 : 0, maximumFractionDigits: small ? 4 : 0 }).format(rp);
}
function fmtPrice(perMillion) {
  return perMillion === null || perMillion === undefined ? '—' : new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 2 }).format(perMillion);
}
function fmtMoney(minor, currency = 'IDR') {
  const n = Number(minor) || 0;
  const digits = currency === 'IDR' ? 0 : 2;
  const amount = currency === 'IDR' ? n : n / 100;
  try { return new Intl.NumberFormat('id-ID', { style: 'currency', currency, maximumFractionDigits: digits }).format(amount); }
  catch { return currency + ' ' + nf.format(amount); }
}
function initials(email) {
  const name = String(email || '?').split('@')[0].replace(/[^a-z0-9]+/gi, ' ').trim();
  const parts = name.split(' ').filter(Boolean);
  return ((parts[0]?.[0] || '?') + (parts[1]?.[0] || '')).toUpperCase();
}
/** Avatar: foto profil bila ada (url), selain itu inisial email berwarna. */
function avatar(email, size = '', url = null) {
  let hash = 0;
  for (const ch of String(email)) hash = (hash * 31 + ch.charCodeAt(0)) >>> 0;
  const node = h('span', { class: 'avatar ' + size + ' c' + (hash % 5), 'aria-hidden': 'true', text: initials(email) });
  if (url) {
    const img = h('img', { src: url, alt: '', decoding: 'async' }); // dimuat di luar DOM, jadi tanpa loading=lazy
    img.addEventListener('load', () => { node.textContent = ''; node.append(img); node.classList.add('has-img'); }, { once: true });
  }
  return node;
}
function parseDevice(ua) {
  const text = String(ua || '');
  if (!text) return { name: 'Perangkat tidak dikenal', icon: 'question' };
  if (/^curl\//i.test(text)) return { name: 'cURL (skrip/CLI)', icon: 'terminal' };
  const browser = /Edg\//.test(text) ? 'Edge' : /OPR\//.test(text) ? 'Opera' : /Firefox\//.test(text) ? 'Firefox' : /Chrome\//.test(text) ? 'Chrome' : /Safari\//.test(text) ? 'Safari' : 'Browser';
  const os = /Windows/.test(text) ? 'Windows' : /Android/.test(text) ? 'Android' : /iPhone|iPad/.test(text) ? 'iOS' : /Mac OS X/.test(text) ? 'macOS' : /Linux/.test(text) ? 'Linux' : 'OS tidak dikenal';
  const mobile = /Android|iPhone|iPad|Mobile/.test(text);
  return { name: browser + ' · ' + os, icon: mobile ? 'mobile-screen' : 'desktop' };
}
function passwordScore(value) {
  if (!value) return 0;
  let score = value.length >= MIN_PASSWORD ? 1 : 0;
  if (score && /[a-z]/.test(value) && /[A-Z]/.test(value)) score++;
  if (score && /\d/.test(value)) score++;
  if (score && /[^A-Za-z0-9]/.test(value) && value.length >= 14) score++;
  return Math.max(value.length ? 1 : 0, score);
}
function pwMeter(inputEl) {
  const meter = h('div', { class: 'pw-meter', dataset: { score: '0' }, 'aria-hidden': 'true' }, h('i'), h('i'), h('i'), h('i'));
  inputEl.addEventListener('input', () => { meter.dataset.score = String(passwordScore(inputEl.value)); });
  return meter;
}
function debounce(fn, ms = 200) {
  let timer;
  return (...args) => { clearTimeout(timer); timer = setTimeout(() => fn(...args), ms); };
}
async function copyText(text, message = 'Disalin ke clipboard.') {
  try {
    await navigator.clipboard.writeText(text);
    toast(message, 'success');
  } catch {
    toast('Tidak dapat menyalin otomatis. Salin secara manual.', 'warning');
  }
}
function downloadBlob(blob, filename) {
  const url = URL.createObjectURL(blob);
  const link = h('a', { href: url, download: filename });
  document.body.append(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1500);
}

/* ---------------------------------------------------------------- API */

async function parseApiResponse(response) {
  const raw = await response.text();
  let result;
  try {
    result = JSON.parse(raw);
  } catch {
    // JSON bisa terselip setelah keluaran lain (mis. pesan error PHP bila display_errors aktif).
    const tail = raw.lastIndexOf('{"error"');
    try { if (tail >= 0) result = JSON.parse(raw.slice(tail)); } catch { /* lanjut ke pesan umum */ }
  }
  if (!result || typeof result !== 'object') {
    const status = response.status + (response.statusText ? ' ' + response.statusText : '');
    // Cuplikan teks halaman (tanpa tag) membantu admin melihat penyebabnya.
    const snippet = raw.replace(/<style[\s\S]*?<\/style>|<script[\s\S]*?<\/script>/gi, ' ').replace(/<[^>]+>/g, ' ')
      .replace(/\s+/g, ' ').trim().slice(0, 160);
    throw Error('Respons server bukan JSON (HTTP ' + status + '). Permintaan mungkin diblokir oleh server perantara.' + (snippet ? ' Isi: "' + snippet + '"' : ''));
  }
  if (response.status === 428 && result.profile_required && state.user) {
    // Profil wajib belum diisi: tampilkan formulir profil.
    state.user.profile_required = true;
    setTimeout(() => renderRoute(), 0);
  }
  if (!response.ok) {
    // `message`: format error bawaan framework (bila error lolos dari penangkap API).
    const error = Error(result.error || (typeof result.message === 'string' && result.message) || 'Terjadi kesalahan (HTTP ' + response.status + ').');
    error.status = response.status;
    error.data = result;
    throw error;
  }
  return result;
}

async function api(action, data) {
  const get = action === 'session' || action === 'mail_status' || action === 'region_list';
  const response = await fetch('?action=' + encodeURIComponent(action), {
    method: get ? 'GET' : 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf },
    body: get ? undefined : JSON.stringify(data || {}),
  });
  const result = await parseApiResponse(response);
  if (result && typeof result.csrf === 'string' && result.csrf) state.csrf = result.csrf;
  return result;
}

/** Untuk endpoint opsional: 404 "Tidak ditemukan." → pesan fitur belum tersedia. */
async function apiOptional(key, data) {
  const action = OPTIONAL_ACTIONS[key];
  try {
    return await api(action, data);
  } catch (error) {
    if (error.status === 404 && /^Tidak ditemukan\.?$/.test(error.message)) {
      const unavailable = Error('Fitur ini belum tersedia di server (action "' + action + '").');
      unavailable.unavailable = true;
      throw unavailable;
    }
    throw error;
  }
}

async function apiBlob(action, data) {
  const response = await fetch('?action=' + encodeURIComponent(action), {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf },
    body: JSON.stringify(data || {}),
  });
  if (!response.ok) await parseApiResponse(response);
  return response;
}

async function uploadAttachment(file) {
  const data = new FormData();
  data.append('files[]', file, file.name);
  const response = await fetch('?action=attachment_upload', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'X-CSRF-Token': state.csrf },
    body: data,
  });
  const result = await parseApiResponse(response);
  if (!Array.isArray(result.attachments) || result.attachments.length !== 1) throw Error('Respons upload lampiran tidak valid.');
  return result.attachments[0];
}

/** Status OCR latar belakang lampiran: { id: ringkasan }. */
async function attachmentStatus(ids) {
  const response = await fetch('?action=attachment_status&ids=' + encodeURIComponent(ids.join(',')), {
    credentials: 'same-origin', headers: { 'X-CSRF-Token': state.csrf },
  });
  const result = await parseApiResponse(response);
  return Object.fromEntries((result.attachments || []).map((a) => [a.id, a]));
}

async function mailStatus(force = false) {
  if (!state.mail || force) {
    try { state.mail = await api('mail_status'); }
    catch { state.mail = { status: 'unknown' }; }
  }
  return state.mail;
}

/** Nama & versi aplikasi dari server (Pengaturan sistem → Aplikasi). */
function appName() { return state.app?.name || 'Chat AI'; }
function appVersion() { return state.app?.version ? 'v' + state.app.version : ''; }

/** Menormalkan bentuk kuota (token_status / result.quota). */
function normalizeQuota(value) {
  const q = normalizeQuotaBase(value);
  const w = value?.workspace;
  if (w) q.ws = { limit: w.limit === null || w.limit === undefined ? null : Number(w.limit), used: Number(w.used) || 0, remaining: w.remaining === null || w.remaining === undefined ? null : Number(w.remaining), wallet: Number(w.wallet) || 0 };
  return q;
}
function normalizeQuotaBase(value) {
  if (!value) return { known: false };
  if (value.state) {
    if (value.state === 'unlimited') return { known: true, unlimited: true };
    if (value.state === 'available' && Number.isFinite(Number(value.percentage))) return { known: true, pct: Number(value.percentage), blocked: Boolean(value.blocked) };
    return { known: false };
  }
  if (Object.prototype.hasOwnProperty.call(value, 'monthly_token_limit')) {
    const limit = Number(value.monthly_token_limit) || 0;
    if (!limit) return { known: true, unlimited: true, used: value.used_tokens, month: value.month };
    if (Number(value.unavailable_requests) > 0 || value.used_tokens === null || value.used_tokens === undefined) return { known: false, limit };
    const used = Number(value.used_tokens);
    return {
      known: true, limit, used,
      remaining: value.remaining_tokens ?? Math.max(0, limit - used),
      pct: Math.round((used / limit) * 1000) / 10,
      blocked: Boolean(value.blocked),
      month: value.month,
    };
  }
  return { known: false };
}

/* ---------------------------------------------------------------- theme */

const THEME_KEY = 'chatai-theme';
function getThemePref() {
  try { return localStorage.getItem(THEME_KEY) || 'system'; } catch { return 'system'; }
}
function applyTheme(pref = getThemePref()) {
  const dark = pref === 'dark' || (pref === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
  document.documentElement.dataset.theme = dark ? 'dark' : 'light';
}
function setTheme(pref) {
  try { localStorage.setItem(THEME_KEY, pref); } catch { /* abaikan */ }
  applyTheme(pref);
}
window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => applyTheme());
applyTheme();

function themeToggleButton() {
  const node = iconBtn(document.documentElement.dataset.theme === 'dark' ? 'sun' : 'moon', 'Ganti tema', () => {
    const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    setTheme(next);
    node.replaceChildren(icon(next === 'dark' ? 'sun' : 'moon'));
  }, 'theme-toggle');
  return node;
}

/* ---------------------------------------------------------------- routing */

/** Halaman masuk/daftar (URL lama /masuk & /daftar dialihkan server). */
const AUTH_PATHS = Object.freeze({ login: '/auth', register: '/auth/daftar' });
function isAuthPath(path) {
  return path === AUTH_PATHS.login || path === AUTH_PATHS.register || path === '/masuk' || path === '/daftar';
}
function normalizedPath() {
  const path = new URL(location.href).pathname.replace(/\/+$/, '');
  return path || '/';
}
function adminPageFromUrl() {
  return ADMIN_ROUTES[normalizedPath()] || null;
}
function adminPath(page) {
  return Object.keys(ADMIN_ROUTES).find((key) => ADMIN_ROUTES[key] === page) || '/dashboard';
}
function viewFromUrl() {
  const view = new URL(location.href).searchParams.get('view');
  return ['akun', 'workspace', 'api', 'toko', 'dasbor', 'bantuan', 'referral', 'berkas'].includes(view) ? view : null;
}
function uuidFromUrl() {
  const value = new URL(location.href).searchParams.get('conversation');
  return value && UUID_RE.test(value) ? value.toLowerCase() : null;
}
function hasInvalidConversationUrl() {
  const value = new URL(location.href).searchParams.get('conversation');
  return value !== null && !UUID_RE.test(value);
}
function isUuid(value) {
  return typeof value === 'string' && UUID_RE.test(value);
}
function conversationUrl(uuid) {
  return '/' + (uuid ? '?conversation=' + uuid : '');
}
function setConversationUrl(uuid, replace = false) {
  history[replace ? 'replaceState' : 'pushState']({ conversation: uuid || null }, '', conversationUrl(uuid));
}
function navigate(path, replace = false) {
  const url = new URL(path, location.origin);
  history[replace ? 'replaceState' : 'pushState']({ page: url.pathname }, '', url.pathname + url.search + url.hash);
  return renderRoute();
}
