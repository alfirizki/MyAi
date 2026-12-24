/*! Chat AI UI — dibangun 2026-12-23T03:49:08Z dari frontend/src/. Jangan edit langsung. */
(() => {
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
/* ---------------------------------------------------------------- toast */

let toastHost = null;
function toast(message, type = 'info', title = '') {
  if (!toastHost || !toastHost.isConnected) {
    toastHost = h('div', { class: 'toasts', role: 'status', 'aria-live': 'polite' });
    document.body.append(toastHost);
  }
  const icons = { info: 'circle-info', success: 'circle-check', error: 'circle-exclamation', warning: 'triangle-exclamation' };
  const node = h('div', { class: 'toast ' + type },
    icon(icons[type] || icons.info),
    h('div', { class: 'toast-text' }, title ? h('strong', { text: title }) : null, h('span', { text: message })));
  const close = () => {
    node.classList.add('is-leaving');
    setTimeout(() => node.remove(), 200);
  };
  node.append(iconBtn('xmark', 'Tutup notifikasi', close, 'sm'));
  toastHost.append(node);
  setTimeout(close, type === 'error' ? 7000 : 4200);
}

/* ---------------------------------------------------------------- modal */

const modalStack = [];
document.addEventListener('keydown', (event) => {
  if (event.key === 'Escape' && modalStack.length) {
    const top = modalStack[modalStack.length - 1];
    if (top.dismissible) top.close();
  }
});

/**
 * openModal({title, desc, icon, tone, body, actions, wide, dismissible, onClose})
 * actions: [{label, icon, class, onClick(ctx) → false untuk tetap terbuka, submit}]
 */
function openModal(opts) {
  const previousFocus = document.activeElement;
  const backdrop = h('div', { class: 'modal-backdrop' });
  const dialog = h('form', { class: 'modal' + (opts.wide ? ' wide' : ''), role: 'dialog', 'aria-modal': 'true', 'aria-label': opts.title, novalidate: true });
  const ctx = {
    dismissible: opts.dismissible !== false,
    root: dialog,
    close(result) {
      const index = modalStack.indexOf(ctx);
      if (index >= 0) modalStack.splice(index, 1);
      backdrop.remove();
      if (previousFocus && previousFocus.focus) previousFocus.focus();
      if (opts.onClose) opts.onClose(result);
    },
    setBody(...nodes) { body.replaceChildren(); appendKids(body, nodes); },
    setActions(actions) { renderActions(actions); },
  };
  const head = h('div', { class: 'modal-head' },
    opts.icon ? h('div', { class: 'modal-icon ' + (opts.tone || '') }, icon(opts.icon)) : null,
    h('div', null, h('h2', { text: opts.title }), opts.desc ? h('p', { text: opts.desc }) : null),
    ctx.dismissible ? iconBtn('xmark', 'Tutup', () => ctx.close()) : null);
  const body = h('div', { class: 'modal-body' });
  appendKids(body, [opts.body]);
  const foot = h('div', { class: 'modal-foot' });
  let submitAction = null;
  function renderActions(actions = []) {
    foot.replaceChildren();
    submitAction = null;
    for (const action of actions) {
      const button = btn(action.label, { icon: action.icon, class: action.class || '', type: action.submit ? 'submit' : 'button' });
      if (action.submit) submitAction = { action, button };
      else button.addEventListener('click', () => runBusy(button, async () => {
        const keep = action.onClick ? await action.onClick(ctx) : undefined;
        if (keep !== false) ctx.close(action.value);
      }));
      foot.append(button);
    }
    foot.hidden = !actions.length;
  }
  renderActions(opts.actions);
  dialog.addEventListener('submit', (event) => {
    event.preventDefault();
    if (!submitAction) return;
    const { action, button } = submitAction;
    runBusy(button, async () => {
      const keep = action.onClick ? await action.onClick(ctx) : undefined;
      if (keep !== false) ctx.close(action.value);
    });
  });
  dialog.append(head, body, foot);
  backdrop.append(dialog);
  backdrop.addEventListener('mousedown', (event) => {
    if (event.target === backdrop && ctx.dismissible) ctx.close();
  });
  document.body.append(backdrop);
  modalStack.push(ctx);
  requestAnimationFrame(() => {
    const focusable = dialog.querySelector('input:not([type=hidden]), select, textarea') || foot.querySelector('.btn.primary, .btn.danger') || dialog.querySelector('button');
    focusable?.focus();
  });
  return ctx;
}

function confirmDialog({ title, text, confirmLabel = 'Lanjutkan', danger = false, iconName }) {
  return new Promise((resolve) => {
    let answered = false;
    openModal({
      title, desc: text,
      icon: iconName || (danger ? 'triangle-exclamation' : 'circle-question'),
      tone: danger ? 'danger' : '',
      onClose: () => { if (!answered) resolve(false); },
      actions: [
        { label: 'Batal', class: 'ghost' },
        { label: confirmLabel, class: danger ? 'danger' : 'primary', submit: true, onClick: () => { answered = true; resolve(true); } },
      ],
    });
  });
}

function promptDialog({ title, label, value = '', placeholder = '', confirmLabel = 'Simpan', desc, maxLength = 120 }) {
  return new Promise((resolve) => {
    let answered = false;
    const inp = input('text', { value, placeholder, maxLength });
    openModal({
      title, desc, icon: 'pen',
      body: field(label, inp),
      onClose: () => { if (!answered) resolve(null); },
      actions: [
        { label: 'Batal', class: 'ghost' },
        { label: confirmLabel, class: 'primary', submit: true, onClick: () => {
          if (!inp.value.trim()) { toast('Isian tidak boleh kosong.', 'warning'); return false; }
          answered = true; resolve(inp.value.trim());
        } },
      ],
    });
    requestAnimationFrame(() => inp.select());
  });
}

/* ---------------------------------------------------------------- dropdown menu */

let activeMenu = null;
function closeMenu() {
  if (!activeMenu) return;
  const { node, anchor, onClose } = activeMenu;
  activeMenu = null;
  node.remove();
  anchor.setAttribute('aria-expanded', 'false');
  if (onClose) onClose();
}
document.addEventListener('mousedown', (event) => {
  if (activeMenu && !activeMenu.node.contains(event.target) && !activeMenu.anchor.contains(event.target)) closeMenu();
});
document.addEventListener('keydown', (event) => {
  if (!activeMenu) return;
  if (event.key === 'Escape') { const a = activeMenu.anchor; closeMenu(); a.focus(); }
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault();
    const items = [...activeMenu.node.querySelectorAll('.menu-item:not(:disabled)')];
    const index = items.indexOf(document.activeElement);
    const next = event.key === 'ArrowDown' ? (index + 1) % items.length : (index - 1 + items.length) % items.length;
    items[next]?.focus();
  }
});
window.addEventListener('resize', closeMenu);

/**
 * openMenu(anchor, items, {align, onClose})
 * item: {label, icon, onClick, danger, checked, hint, disabled} | {sep:true} | {heading} | {head: {title, sub}}
 */
function openMenu(anchor, items, opts = {}) {
  if (activeMenu && activeMenu.anchor === anchor) { closeMenu(); return; }
  closeMenu();
  const node = h('div', { class: 'menu', role: 'menu' });
  for (const item of items) {
    if (!item) continue;
    if (item.sep) { node.append(h('div', { class: 'menu-sep', role: 'separator' })); continue; }
    if (item.heading) { node.append(h('div', { class: 'menu-label', text: item.heading })); continue; }
    if (item.head) { node.append(h('div', { class: 'menu-head' }, h('strong', { text: item.head.title }), item.head.sub ? h('small', { text: item.head.sub }) : null)); continue; }
    const button = h('button', {
      type: 'button', role: 'menuitem', disabled: item.disabled,
      class: 'menu-item' + (item.danger ? ' danger' : '') + (item.checked ? ' is-checked' : ''),
    }, icon(item.checked ? 'check' : (item.icon || 'circle')), h('span', { text: item.label }), item.hint ? h('small', { text: item.hint }) : null);
    button.addEventListener('click', async () => {
      closeMenu();
      try { await item.onClick?.(); } catch (error) { reportError(error); }
    });
    node.append(button);
  }
  document.body.append(node);
  const rect = anchor.getBoundingClientRect();
  const menuRect = node.getBoundingClientRect();
  let top = opts.placement === 'top' ? rect.top - menuRect.height - 6 : rect.bottom + 6;
  if (top + menuRect.height > window.innerHeight - 8) top = Math.max(8, rect.top - menuRect.height - 6);
  if (top < 8) top = 8;
  let left = opts.align === 'start' ? rect.left : rect.right - menuRect.width;
  left = Math.min(Math.max(8, left), window.innerWidth - menuRect.width - 8);
  node.style.top = top + 'px';
  node.style.left = left + 'px';
  anchor.setAttribute('aria-expanded', 'true');
  activeMenu = { node, anchor, onClose: opts.onClose };
  requestAnimationFrame(() => node.querySelector('.menu-item')?.focus({ preventScroll: true }));
}

/* ---------------------------------------------------------------- markdown (aman, berbasis DOM) */

const INLINE_RE = /(`+)([^`]|[^`][\s\S]*?[^`])\1(?!`)|\*\*(?=\S)([\s\S]*?\S)\*\*|__(?=\S)([\s\S]*?\S)__|~~(?=\S)([\s\S]*?\S)~~|\*(?=[^\s*])([^*\n]*?[^\s*])\*|\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)|(https?:\/\/[^\s<>()]+[^\s<>().,;:!?'"\]])/g;

function renderInline(text, target) {
  // Regex baru per panggilan: fungsi ini rekursif, lastIndex tidak boleh dibagi.
  const re = new RegExp(INLINE_RE.source, 'g');
  let last = 0;
  let match;
  while ((match = re.exec(text))) {
    if (match.index > last) target.append(document.createTextNode(text.slice(last, match.index)));
    if (match[2] !== undefined) target.append(h('code', { text: match[2].trim() }));
    else if (match[3] !== undefined || match[4] !== undefined) target.append(renderInline(match[3] ?? match[4], h('strong')));
    else if (match[5] !== undefined) target.append(renderInline(match[5], h('del')));
    else if (match[6] !== undefined) target.append(renderInline(match[6], h('em')));
    else if (match[7] !== undefined) target.append(h('a', { href: match[8], target: '_blank', rel: 'noopener noreferrer nofollow' }, renderInline(match[7], document.createDocumentFragment())));
    else if (match[9] !== undefined) target.append(h('a', { href: match[9], target: '_blank', rel: 'noopener noreferrer nofollow', text: match[9] }));
    last = re.lastIndex;
  }
  if (last < text.length) target.append(document.createTextNode(text.slice(last)));
  return target;
}

function codeBlock(code, lang) {
  return h('div', { class: 'code-block' },
    h('div', { class: 'code-head' }, h('span', { text: lang || 'kode' }),
      (() => {
        const copy = h('button', { type: 'button', class: 'icon-btn' }, icon('copy'), h('span', { text: 'Salin' }));
        copy.addEventListener('click', () => copyText(code, 'Kode disalin.'));
        return copy;
      })()),
    h('pre', null, h('code', { text: code })));
}

/** Blok ```docspec (spesifikasi JSON dokumen) tidak ditampilkan saat jawaban sedang ditulis. */
function hideDocspec(text) {
  return String(text || '').replace(/```\s*docspec[\s\S]*?(```|$)/g, (m) => {
    const kb = Math.max(1, Math.round(m.length / 1024));
    return '\n> ⚙️ *Menyusun spesifikasi dokumen… (' + kb + ' KB)*\n';
  });
}

function renderMarkdown(source) {
  const root = h('div', { class: 'md' });
  const lines = String(source || '').replace(/\r\n?/g, '\n').split('\n');
  let i = 0;
  const isTableSep = (line) => /^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)*\|?\s*$/.test(line);
  const splitRow = (line) => line.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map((cell) => cell.trim());
  while (i < lines.length) {
    const line = lines[i];
    if (!line.trim()) { i++; continue; }
    const fence = line.match(/^\s*(```|~~~)\s*([\w+#.-]*)\s*$/);
    if (fence) {
      const buf = [];
      i++;
      while (i < lines.length && !lines[i].trim().startsWith(fence[1])) buf.push(lines[i++]);
      i++;
      root.append(codeBlock(buf.join('\n'), fence[2]));
      continue;
    }
    const heading = line.match(/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/);
    if (heading) {
      const level = Math.min(heading[1].length + 1, 4);
      root.append(renderInline(heading[2], h('h' + level)));
      i++; continue;
    }
    if (/^\s{0,3}([-*_])(\s*\1){2,}\s*$/.test(line)) { root.append(h('hr')); i++; continue; }
    if (/^\s*>/.test(line)) {
      const buf = [];
      while (i < lines.length && /^\s*>/.test(lines[i])) buf.push(lines[i++].replace(/^\s*>\s?/, ''));
      const quote = h('blockquote');
      quote.append(...renderMarkdown(buf.join('\n')).childNodes);
      root.append(quote);
      continue;
    }
    if (line.includes('|') && i + 1 < lines.length && isTableSep(lines[i + 1])) {
      const header = splitRow(line);
      i += 2;
      const body = [];
      while (i < lines.length && lines[i].includes('|') && lines[i].trim()) body.push(splitRow(lines[i++]));
      root.append(h('table', null,
        h('thead', null, h('tr', null, header.map((cell) => renderInline(cell, h('th'))))),
        h('tbody', null, body.map((row) => h('tr', null, header.map((_, idx) => renderInline(row[idx] || '', h('td'))))))));
      continue;
    }
    const listMatch = line.match(/^(\s*)([-*+]|\d+[.)])\s+/);
    if (listMatch) {
      const ordered = /\d/.test(listMatch[2]);
      const list = h(ordered ? 'ol' : 'ul');
      if (ordered) { const start = parseInt(listMatch[2], 10); if (start > 1) list.setAttribute('start', String(start)); }
      let current = null;
      while (i < lines.length) {
        const l = lines[i];
        const m = l.match(/^(\s*)([-*+]|\d+[.)])\s+(.*)$/);
        if (m && (/\d/.test(m[2]) === ordered) && m[1].length <= listMatch[1].length + 1) {
          current = h('li');
          const task = m[3].match(/^\[( |x|X)\]\s+(.*)$/);
          if (task) current.append(task[1] === ' ' ? '☐ ' : '☑ ');
          renderInline(task ? task[2] : m[3], current);
          list.append(current);
          i++;
        } else if (current && l.trim() && /^\s{2,}/.test(l)) {
          const nested = l.match(/^\s+([-*+]|\d+[.)])\s+/);
          if (nested) {
            const buf = [];
            while (i < lines.length && /^\s{2,}/.test(lines[i]) && lines[i].trim()) buf.push(lines[i++].replace(/^\s{2,4}/, ''));
            current.append(...renderMarkdown(buf.join('\n')).childNodes);
          } else { current.append(h('br')); renderInline(l.trim(), current); i++; }
        } else break;
      }
      root.append(list);
      continue;
    }
    const buf = [];
    while (i < lines.length && lines[i].trim() && !/^\s*(```|~~~|#{1,6}\s|>|([-*+]|\d+[.)])\s+)/.test(lines[i]) && !(lines[i].includes('|') && i + 1 < lines.length && isTableSep(lines[i + 1]))) buf.push(lines[i++]);
    if (!buf.length) { buf.push(lines[i++]); }
    const p = h('p');
    buf.forEach((text, idx) => { if (idx) p.append(h('br')); renderInline(text, p); });
    root.append(p);
  }
  return root;
}
/* ---------------------------------------------------------------- auth screens */

const SVG_NS = 'http://www.w3.org/2000/svg';
/** Elemen SVG kecil (tanpa innerHTML/inline style, aman untuk CSP). */
function svgEl(tag, attrs = {}, ...children) {
  const node = document.createElementNS(SVG_NS, tag);
  for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, v);
  node.append(...children);
  return node;
}
/** Logo jaringan saraf, sama dengan halaman publik. */
function brandMark() {
  return h('span', { class: 'logo-mark brand-net', 'aria-hidden': 'true' },
    svgEl('svg', { viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.8', 'stroke-linecap': 'round' },
      svgEl('circle', { cx: 12, cy: 5, r: 2 }), svgEl('circle', { cx: 5, cy: 17, r: 2 }), svgEl('circle', { cx: 19, cy: 17, r: 2 }),
      svgEl('circle', { cx: 12, cy: 12, r: 2.4, fill: 'currentColor' }), svgEl('path', { d: 'M12 7v2.6M10 13.4 6.6 15.8M14 13.4l3.4 2.4' })));
}
function heroNet() {
  const lines = ['M30 60 L150 30 L290 70 L430 20 L560 80', 'M30 60 L110 220 L40 380 L150 470', 'M560 80 L490 240 L580 400 L460 490',
    'M150 30 L110 220 L300 260', 'M430 20 L490 240 L300 260', 'M40 380 L300 260 L580 400'];
  const nodes = [[30, 60], [150, 30], [430, 20], [560, 80], [110, 220], [490, 240], [40, 380], [580, 400], [150, 470], [460, 490], [300, 260]];
  return svgEl('svg', { class: 'auth-net', viewBox: '0 0 600 520', preserveAspectRatio: 'xMidYMid slice', 'aria-hidden': 'true' },
    svgEl('g', { class: 'net-lines' }, ...lines.map((d) => svgEl('path', { d }))),
    svgEl('g', { class: 'net-nodes' }, ...nodes.map(([cx, cy]) => svgEl('circle', { cx, cy, r: 3 }))));
}
function heroDemo() {
  return h('div', { class: 'auth-demo', 'aria-hidden': 'true' },
    h('div', { class: 'auth-demo-bar' }, h('i'), h('i'), h('i'), h('b', { text: 'Percakapan baru' })),
    h('div', { class: 'auth-demo-body' },
      h('div', { class: 'ad-msg user ad1', text: 'Ringkas laporan kuartal ini jadi 5 poin untuk direksi' }),
      h('div', { class: 'ad-think' },
        h('span', { class: 'ad2' }, h('span', { class: 'ad-bars' }, h('i'), h('i'), h('i')), 'Menganalisis dokumen…'),
        h('span', { class: 'ad3' }, icon('check'), ' Selesai · 5 poin')),
      h('div', { class: 'ad-msg ai' },
        h('p', { class: 'ad4' }, h('strong', { text: 'Ringkasan Q1' })),
        h('p', { class: 'ad5', text: '1. Pendapatan naik 18% · 2. Margin stabil · 3. Kas sehat …' }))));
}

function authShell(content) {
  const hero = h('aside', { class: 'auth-hero' },
    h('div', { class: 'auth-grid-bg', 'aria-hidden': 'true' }), h('div', { class: 'auth-scan', 'aria-hidden': 'true' }), heroNet(),
    h('a', { class: 'logo', href: '/', title: 'Beranda' }, brandMark(), appName()),
    h('div', { class: 'auth-hero-copy' },
      h('p', { class: 'auth-eyebrow' }, h('span', { class: 'ad-dot' }), 'Asisten AI · API kompatibel OpenAI'),
      h('h1', null, 'Asisten AI yang menyelesaikan ', h('span', { class: 'nowrap' }, 'pekerjaan.', h('span', { class: 'auth-caret', 'aria-hidden': 'true' }))),
      h('p', { class: 'lead', text: 'Tanya, analisis dokumen, riset bersumber, dan tulis kode dalam satu percakapan berbahasa Indonesia.' }),
      heroDemo()),
    h('div', { class: 'hero-features' },
      heroFeature('01', 'Analisis dokumen & OCR', 'PDF, Office, dan gambar, termasuk hasil scan.'),
      heroFeature('02', 'Riset bersumber', 'Jawaban dengan rujukan web yang bisa diperiksa.'),
      heroFeature('03', 'API untuk developer', 'Pakai di VS Code, OpenCode, dan aplikasi Anda.'),
      heroFeature('04', 'Keamanan berlapis', '2FA, kontrol sesi perangkat, dan audit log.')),
    h('div', { class: 'hero-foot' }, '© ' + new Date().getFullYear() + ' ' + appName() + ' · ',
      h('a', { href: '/syarat' }, 'Syarat'), ' · ', h('a', { href: '/privasi' }, 'Privasi'), ' · ', h('a', { href: '/docs/api' }, 'Panduan API'), ' · ', h('a', { href: '/status' }, 'Status')));
  const panel = h('main', { class: 'auth-panel' },
    h('div', { class: 'auth-panel-top' }, h('a', { class: 'auth-back', href: '/' }, icon('arrow-left'), 'Beranda'), themeToggleButton()),
    content);
  appRoot.replaceChildren(h('div', { class: 'auth-page' }, hero, panel));
}

function heroFeature(no, title, text) {
  return h('div', { class: 'hero-feature' }, h('span', { class: 'hero-no', text: no }), h('div', null, h('strong', { text: title }), h('span', { text })));
}

function authCardBase(title, subtitle) {
  return h('div', { class: 'auth-card' },
    h('a', { class: 'logo mobile-logo', href: '/' }, brandMark(), appName()),
    h('h2', { text: title }), h('p', { text: subtitle }));
}

/**
 * Anti-robot: honeypot tersembunyi + Cloudflare Turnstile (bila admin mengisi Site key).
 * Mengembalikan { node, payload(), reset() } untuk ditempel di form.
 */
let turnstileLoading = null;
function loadTurnstile() {
  if (window.turnstile) return Promise.resolve(window.turnstile);
  if (!turnstileLoading) {
    turnstileLoading = new Promise((resolve, reject) => {
      const s = document.createElement('script');
      s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
      s.async = true;
      s.onload = () => resolve(window.turnstile);
      s.onerror = () => { turnstileLoading = null; reject(Error('Verifikasi anti-robot gagal dimuat. Periksa koneksi lalu muat ulang halaman.')); };
      document.head.append(s);
    });
  }
  return turnstileLoading;
}
function botGuard(action) {
  const trap = h('input', { type: 'text', name: 'website', tabIndex: -1, autocomplete: 'off', 'aria-hidden': 'true' });
  const box = h('div', { class: 'captcha-box' });
  const node = h('div', { class: 'stack xs' }, h('div', { class: 'hp-field', 'aria-hidden': 'true' }, trap), box);
  let token = '';
  let widget = null;
  const key = state.app?.captcha_site_key;
  if (key) {
    box.append(h('small', { class: 'muted', text: 'Memuat verifikasi anti-robot…' }));
    loadTurnstile().then((ts) => {
      box.replaceChildren();
      widget = ts.render(box, { sitekey: key, action, language: 'id', callback: (t) => { token = t; }, 'expired-callback': () => { token = ''; }, 'error-callback': () => { token = ''; } });
    }).catch((error) => box.replaceChildren(callout('warning', 'robot', 'Verifikasi anti-robot', error.message)));
  }
  return {
    node,
    payload: () => {
      if (key && !token) throw Error('Selesaikan verifikasi anti-robot terlebih dahulu.');
      return { website: trap.value, ...(key ? { captcha: token } : {}) };
    },
    reset: () => { token = ''; if (widget !== null && window.turnstile) window.turnstile.reset(widget); },
  };
}

function showAuth(mode = 'login') {
  const registrationOpen = state.app?.registration_open !== false;
  if (mode === 'register' && !registrationOpen) mode = 'login';
  // Tab Masuk/Daftar mengikuti URL (/auth, /auth/daftar) agar bisa dibagikan & dibuka ulang. Halaman lain tidak diubah
  // (mis. sesi berakhir saat membuka percakapan: setelah masuk, pengguna kembali ke URL itu).
  if (mode !== 'forgot' && isAuthPath(normalizedPath())) {
    const target = mode === 'register' ? AUTH_PATHS.register : AUTH_PATHS.login;
    if (normalizedPath() !== target) history.replaceState(null, '', target + location.search + location.hash);
  }
  const cardEl = authCardBase(mode === 'register' ? 'Buat akun baru' : mode === 'forgot' ? 'Lupa kata sandi' : 'Selamat datang kembali',
    mode === 'register' ? 'Daftar gratis dan mulai percakapan pertama Anda.' : mode === 'forgot' ? 'Kami akan mengirim tautan reset satu kali ke email Anda.' : 'Masuk untuk melanjutkan percakapan Anda.');

  if (mode !== 'forgot') {
    const tabs = h('div', { class: 'tabs', role: 'tablist' },
      h('button', { type: 'button', role: 'tab', class: 'tab' + (mode === 'login' ? ' is-active' : ''), 'aria-selected': String(mode === 'login'), onclick: () => showAuth('login') }, icon('right-to-bracket'), 'Masuk'),
      registrationOpen ? h('button', { type: 'button', role: 'tab', class: 'tab' + (mode === 'register' ? ' is-active' : ''), 'aria-selected': String(mode === 'register'), onclick: () => showAuth('register') }, icon('user-plus'), 'Daftar') : null);
    cardEl.append(tabs);
    if (!registrationOpen) cardEl.append(callout('info', 'user-lock', 'Registrasi ditutup', 'Pendaftaran akun baru sedang tidak dibuka. Hubungi admin untuk mendapatkan akses.'));
  }

  const email = input('email', { autocomplete: 'email', placeholder: 'nama@perusahaan.com', required: true });
  const form = h('form', { class: 'form-grid', novalidate: true });

  if (mode === 'forgot') {
    const submit = btn('Kirim tautan reset', { icon: 'paper-plane', class: 'primary lg block', type: 'submit' });
    const note = h('div');
    const guard = botGuard('password_reset');
    form.append(field('Email', email), guard.node, note, submit,
      h('button', { type: 'button', class: 'link-btn', onclick: () => showAuth('login') }, '← Kembali ke halaman masuk'));
    mailStatus().then((status) => {
      if (status.status !== 'configured') {
        note.replaceChildren(callout('warning', 'envelope-circle-check', 'Layanan email belum dikonfigurasi', 'Reset mandiri belum dapat dikirim. Hubungi admin untuk reset kata sandi.'));
        submit.disabled = true;
      }
    });
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      runBusy(submit, async () => {
        if (!email.value.trim()) throw Error('Masukkan email Anda.');
        let result;
        try { result = await api('password_reset_request', { email: email.value.trim(), ...guard.payload() }); } finally { guard.reset(); }
        note.replaceChildren(callout('success', 'circle-check', 'Permintaan diterima', result.message || 'Jika email terdaftar, tautan reset telah dikirim.'));
      });
    });
    cardEl.append(form);
    return authShell(cardEl);
  }

  const pwWrap = passwordInput({ autocomplete: mode === 'register' ? 'new-password' : 'current-password', placeholder: 'Minimal ' + MIN_PASSWORD + ' karakter', required: true });
  const submit = btn(mode === 'register' ? 'Buat akun' : 'Masuk', { icon: mode === 'register' ? 'user-plus' : 'right-to-bracket', class: 'primary lg block', type: 'submit' });
  form.append(field('Email', email));
  if (mode === 'register') {
    form.append(field('Kata sandi', pwWrap, 'Gunakan minimal ' + MIN_PASSWORD + ' karakter; kombinasi huruf besar, angka, dan simbol lebih kuat.'), pwMeter(pwWrap.input));
    const consent = h('input', { type: 'checkbox', required: true });
    form.append(h('label', { class: 'row small muted' }, consent, h('span', null, 'Saya menyetujui ',
      h('a', { href: '/syarat', target: '_blank', rel: 'noopener' }, 'Syarat & Ketentuan'), ', ',
      h('a', { href: '/privasi', target: '_blank', rel: 'noopener' }, 'Kebijakan Privasi'), ', dan ',
      h('a', { href: '/refund', target: '_blank', rel: 'noopener' }, 'Kebijakan Refund'), '.')));
    form.consent = consent;
  } else {
    const forgot = h('button', { type: 'button', class: 'link-btn', onclick: () => showAuth('forgot') }, 'Lupa kata sandi?');
    form.append(field('Kata sandi', pwWrap), h('div', { class: 'auth-meta' }, h('span'), forgot));
  }
  const guard = botGuard(mode === 'register' ? 'register' : 'login');
  form.append(guard.node, submit);
  if (state.app?.google_login && (mode === 'login' || registrationOpen)) {
    form.append(h('div', { class: 'auth-divider' }, h('span', { text: 'atau' })),
      h('a', { class: 'btn lg block google-btn', href: '/auth/google' },
        h('img', { src: '/icons/google-g.svg', alt: '', width: 18, height: 18 }),
        h('span', { text: mode === 'register' ? 'Daftar dengan Google' : 'Masuk dengan Google' })));
  }
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(submit, async () => {
      if (!email.value.trim() || !pwWrap.input.value) throw Error('Email dan kata sandi wajib diisi.');
      if (mode === 'register') {
        if (pwWrap.input.value.length < MIN_PASSWORD) throw Error('Kata sandi minimal ' + MIN_PASSWORD + ' karakter.');
        if (!form.consent.checked) throw Error('Setujui ketentuan layanan untuk melanjutkan.');
        let reg;
        try { reg = await api('register', { email: email.value.trim(), password: pwWrap.input.value, ref: storedReferral(), ...guard.payload() }); } finally { guard.reset(); }
        if (reg.verification_required) return showVerifyPending(reg.email, true);
        toast('Akun berhasil dibuat. Selamat datang!', 'success');
        return start();
      }
      let result;
      try {
        result = await api('login', { email: email.value.trim(), password: pwWrap.input.value, ...guard.payload() });
      } catch (error) {
        if (error.data?.code === 'email_unverified') return showVerifyPending(error.data.email || email.value.trim(), false);
        throw error;
      } finally { guard.reset(); }
      if (result.two_factor_required) return showTwoFactor();
      await start();
    });
  });
  cardEl.append(form, h('div', { class: 'auth-foot' }, icon('lock'), 'Koneksi terenkripsi · sesi dilindungi CSRF & cookie aman'));
  authShell(cardEl);
  requestAnimationFrame(() => email.focus());
}

function showTwoFactor() {
  const cardEl = authCardBase('Verifikasi dua langkah', 'Masukkan 6 digit kode dari aplikasi Authenticator, atau salah satu recovery code.');
  const code = input('text', { autocomplete: 'one-time-code', inputMode: 'numeric', class: 'code-input', placeholder: '000000', maxLength: 32 });
  const submit = btn('Verifikasi', { icon: 'shield-halved', class: 'primary lg block', type: 'submit' });
  const form = h('form', { class: 'form-grid' }, field('Kode verifikasi', code), submit,
    h('button', { type: 'button', class: 'link-btn', onclick: () => showAuth('login') }, '← Gunakan akun lain'));
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(submit, async () => {
      await api('totp_challenge', { code: code.value.trim() });
      await start();
    });
  });
  cardEl.append(form);
  authShell(cardEl);
  requestAnimationFrame(() => code.focus());
}

/** Pendaftaran manual: akun aktif setelah tautan verifikasi di email dibuka. */
function showVerifyPending(email, justRegistered) {
  const cardEl = authCardBase(justRegistered ? 'Cek email Anda' : 'Verifikasi email dulu',
    'Kami mengirim tautan verifikasi ke ' + email + '. Buka tautan itu untuk mengaktifkan akun, lalu masuk.');
  const resend = btn('Kirim ulang tautan', { icon: 'paper-plane', class: 'block', onClick: async () => {
    const r = await api('email_verify_resend', { email });
    toast(r.message, 'success');
    resend.disabled = true;
    setTimeout(() => { resend.disabled = false; }, 60000);
  } });
  cardEl.append(
    h('div', { class: 'verify-pending' }, icon('envelope-open-text'), h('strong', { text: email })),
    callout('info', 'circle-info', null, 'Tidak menerima email? Periksa folder spam/promosi. Tautan berlaku terbatas; kirim ulang bila kedaluwarsa. Daftar dengan Google tidak memerlukan verifikasi.'),
    resend,
    btn('Kembali ke halaman masuk', { icon: 'arrow-left', class: 'ghost block', onClick: () => showAuth('login') }));
  authShell(cardEl);
}

function showEmailToken(kind, token) {
  if (kind === 'verify') {
    const cardEl = authCardBase('Verifikasi email', 'Konfirmasi tautan verifikasi satu kali untuk akun Anda.');
    cardEl.append(btn('Verifikasi email sekarang', {
      icon: 'envelope-circle-check', class: 'primary lg block', onClick: async () => {
        await api('email_verify', { token });
        history.replaceState(null, '', location.pathname);
        toast('Email berhasil diverifikasi. Akun Anda aktif — silakan masuk.', 'success');
        start();
      },
    }));
    return authShell(cardEl);
  }
  const cardEl = authCardBase('Atur kata sandi baru', 'Tautan ini hanya berlaku satu kali. Semua sesi lama akan dibatalkan.');
  const pw = passwordInput({ autocomplete: 'new-password', placeholder: 'Minimal ' + MIN_PASSWORD + ' karakter' });
  const confirm = passwordInput({ autocomplete: 'new-password' });
  const submit = btn('Simpan kata sandi', { icon: 'key', class: 'primary lg block', type: 'submit' });
  const form = h('form', { class: 'form-grid' }, field('Kata sandi baru', pw), pwMeter(pw.input), field('Ulangi kata sandi', confirm), submit);
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(submit, async () => {
      if (pw.input.value.length < MIN_PASSWORD) throw Error('Kata sandi minimal ' + MIN_PASSWORD + ' karakter.');
      if (pw.input.value !== confirm.input.value) throw Error('Konfirmasi kata sandi tidak sama.');
      await api('password_reset', { token, new_password: pw.input.value });
      history.replaceState(null, '', location.pathname);
      toast('Kata sandi berhasil direset. Silakan masuk.', 'success');
      start();
    });
  });
  cardEl.append(form);
  authShell(cardEl);
}

async function logout() {
  try { await api('logout'); } catch { /* sesi mungkin sudah habis */ }
  state.user = null;
  state.adminData = null;
  chatUI = null;
  adminUI = null;
  history.replaceState(null, '', '/');
  await start();
}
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
    const sources = sourcesList(extra.sources, extra.queries);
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
        { id: m.id, skill: m.skill, sources: m.sources, queries: m.queries, research_error: m.research_error, feedback: m.feedback, stopped: m.stopped, model: m.model, created_at: m.created_at })));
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
    let queries = null;
    let frame = 0;
    let gotEvent = false;
    const paint = () => {
      frame = 0;
      if (!state$.live) { state$.live = messageEl('assistant', '', [], null, { skill: state$.meta?.skill || skillCode }); state$.live.classList.add('is-streaming'); typing.replaceWith(state$.live); }
      state$.live.querySelector('.msg-content').replaceChildren(renderMarkdown(hideDocspec(state$.text)));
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
            } else if (type === 'sources') { sources = data.sources; queries = data.queries; }
          }, ctrl.signal);
          if (frame) cancelAnimationFrame(frame);
          if (sources && !result.sources) result.sources = sources;
          if (queries && !result.queries) result.queries = queries;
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
      id: result.message_id, skill: result.skill || skillCode, sources: result.sources, queries: result.queries, research_error: result.research_error, stopped: result.stopped, model: result.model, created_at: result.created_at || new Date(),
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
/* ---------------------------------------------------------------- page shell (non-admin) */

function pageShell(title, backLabel, backPath) {
  const body = h('div', { class: 'page-body' });
  const page = h('div', { class: 'page' },
    h('header', { class: 'page-top' },
      iconBtn('arrow-left', backLabel, () => navigate(backPath)),
      h('h1', { text: title }), h('div', { class: 'spacer' }), themeToggleButton()),
    body);
  appRoot.replaceChildren(page);
  return body;
}

/* ---------------------------------------------------------------- account settings */

const ACCOUNT_TABS = [
  ['profil', 'Profil', 'user'],
  ['keamanan', 'Keamanan', 'shield-halved'],
  ['sesi', 'Sesi & perangkat', 'laptop'],
  ['personal', 'Personalisasi AI', 'brain'],
  ['template', 'Template prompt', 'bookmark'],
  ['privasi', 'Privasi & data', 'user-shield'],
];

async function showAccountPage() {
  const body = pageShell('Pengaturan akun', 'Kembali ke chat', '/');
  const tab = new URL(location.href).searchParams.get('tab');
  await renderAccountSettings(body, ACCOUNT_TABS.some(([key]) => key === tab) ? tab : 'profil');
}

async function renderAccountSettings(container, initialTab = 'profil') {
  container.dataset.account = '1';
  const nav = h('nav', { class: 'settings-nav', 'aria-label': 'Bagian pengaturan' });
  const content = h('div', { class: 'stack lg' });
  container.replaceChildren(h('div', { class: 'settings-layout' }, nav, content));
  let active = initialTab;
  async function select(tab) {
    active = tab;
    nav.replaceChildren(...ACCOUNT_TABS.map(([key, label, ic]) => h('button', {
      type: 'button', class: 'nav-link' + (key === active ? ' is-active' : ''), 'aria-current': key === active ? 'page' : null,
      onclick: () => select(key),
    }, icon(ic), label)));
    content.replaceChildren(skeletonRows(5));
    const renderers = { profil: accountProfile, keamanan: accountSecurity, sesi: accountSessions, privasi: accountPrivacy, personal: accountPersonal, template: accountPrompts };
    try {
      const nodes = await renderers[tab]();
      if (active === tab) content.replaceChildren(...[nodes].flat());
    } catch (error) {
      content.replaceChildren(callout('danger', 'circle-exclamation', 'Gagal memuat', error.message));
    }
  }
  await select(active);
}

async function accountProfile() {
  const verified = Boolean(state.user?.email_verified_at);
  const mail = await mailStatus();
  const mailReady = mail.status === 'configured';
  const sendVerify = btn('Kirim tautan verifikasi', {
    icon: 'paper-plane', class: 'sm', disabled: verified || !mailReady,
    onClick: async () => {
      const result = await api('email_verify_request', { email: state.user.email });
      toast(result.message || 'Tautan verifikasi dikirim.', 'success');
    },
  });
  const themeSeg = h('div', { class: 'seg', role: 'radiogroup', 'aria-label': 'Tema' });
  function renderSeg() {
    const pref = getThemePref();
    themeSeg.replaceChildren(...[['light', 'Terang', 'sun'], ['dark', 'Gelap', 'moon'], ['system', 'Sistem', 'circle-half-stroke']].map(([value, label, ic]) =>
      h('button', { type: 'button', role: 'radio', 'aria-checked': String(pref === value), class: pref === value ? 'is-active' : '', onclick: () => { setTheme(value); renderSeg(); } }, icon(ic), ' ', label)));
  }
  renderSeg();
  return [
    h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'Profil' }), h('p', { text: 'Informasi akun dan preferensi tampilan.' }))),
    h('section', { class: 'card card-pad stack' }, h('div', { class: 'profile-card' }, selfAvatar('lg'),
      h('div', { class: 'p-text' }, h('strong', { class: 'truncate', text: state.user.email }),
        h('div', { class: 'row wrap' }, badge(state.user.role_label || (state.user.role === 'admin' ? 'Administrator' : 'Pengguna'), 'accent'), verified ? badge('Email terverifikasi', 'success') : badge('Email belum terverifikasi', 'warning')))),
      state.user.role === 'admin' ? null : h('small', { class: 'muted', text: 'Email akun tidak dapat diubah sendiri. Hubungi admin melalui Bantuan & tiket bila perlu mengganti email.' })),
    card('Foto profil', null, avatarEditor()),
    await profileDetailsCard().catch((error) => callout('danger', 'circle-exclamation', 'Data diri gagal dimuat', error.message)),
    card('Verifikasi email', 'Email terverifikasi diperlukan untuk reset kata sandi mandiri dan notifikasi.', h('div', { class: 'stack' },
      verified ? callout('success', 'circle-check', 'Email terverifikasi', 'Diverifikasi ' + fmtDate(state.user.email_verified_at) + '.')
        : mailReady ? callout('info', 'envelope', 'Belum terverifikasi', 'Kirim tautan verifikasi satu kali ke ' + state.user.email + '.')
          : callout('warning', 'envelope-circle-check', 'Layanan email belum dikonfigurasi', 'Pengiriman tautan verifikasi dinonaktifkan sampai SMTP/provider email diatur admin.'),
      verified ? null : h('div', null, sendVerify))),
    card('Tampilan', 'Tema disimpan di perangkat ini.', themeSeg),
    card('Aplikasi & notifikasi', 'Pasang ' + appName() + ' sebagai aplikasi (PWA) dan terima notifikasi saat jawaban siap ketika tab tidak aktif.', h('div', { class: 'stack' },
      notificationsSupported()
        ? switchEl(notificationsEnabled(), async (on) => { await setNotifications(on); toast(on ? 'Notifikasi diaktifkan di perangkat ini.' : 'Notifikasi dinonaktifkan.', 'success'); }, 'Notifikasi jawaban di perangkat ini')
        : callout('info', 'bell-slash', 'Notifikasi tidak didukung', 'Browser ini tidak mendukung notifikasi web.'),
      h('div', null, btn('Pasang aplikasi', { icon: 'download', class: 'sm', onClick: async () => { await installApp(); } })),
      h('small', { class: 'muted', text: 'iPhone/iPad: buka di Safari → Bagikan → “Tambahkan ke Layar Utama”.' }))),
  ];
}

async function accountSecurity() {
  const current = passwordInput({ autocomplete: 'current-password' });
  const next = passwordInput({ autocomplete: 'new-password', placeholder: 'Minimal ' + MIN_PASSWORD + ' karakter' });
  const confirm = passwordInput({ autocomplete: 'new-password' });
  const save = btn('Simpan kata sandi', { icon: 'floppy-disk', class: 'primary', type: 'submit' });
  const firstPassword = state.user?.has_password === false;
  const form = h('form', { class: 'form-grid' },
    firstPassword ? callout('info', 'key', 'Akun Anda masuk dengan Google', 'Buat kata sandi agar bisa juga masuk dengan email, mengaktifkan 2FA, dan mengekspor/menghapus akun.') : field('Kata sandi saat ini', current), h('div', { class: 'form-grid two' }, h('div', { class: 'stack' }, field('Kata sandi baru', next), pwMeter(next.input)), field('Ulangi kata sandi baru', confirm)), h('div', { class: 'form-actions' }, save, h('span', { class: 'hint', text: 'Perubahan akan mengeluarkan sesi lain pada akun ini.' })));
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(save, async () => {
      if (next.input.value.length < MIN_PASSWORD) throw Error('Kata sandi baru minimal ' + MIN_PASSWORD + ' karakter.');
      if (next.input.value !== confirm.input.value) throw Error('Konfirmasi kata sandi tidak sama.');
      await api('password_change', { current_password: current.input.value, new_password: next.input.value });
      [current, next, confirm].forEach((w) => { w.input.value = ''; });
      if (firstPassword) { state.user.has_password = true; toast('Kata sandi dibuat. Sekarang Anda juga bisa masuk dengan email.', 'success'); return; }
      toast('Kata sandi diubah. Sesi lain telah dibatalkan.', 'success');
    });
  });
  const totp = await api('totp_status');
  const totpBody = h('div', { class: 'stack' });
  if (totp.enabled) {
    totpBody.append(
      callout('success', 'shield-halved', '2FA aktif', 'Login memerlukan kode Authenticator. Recovery code tersisa: ' + totp.recovery_remaining + '.'),
      Number(totp.recovery_remaining) <= 2 ? callout('warning', 'triangle-exclamation', 'Recovery code hampir habis', 'Nonaktifkan lalu aktifkan ulang 2FA untuk mendapatkan recovery code baru.') : null,
      h('div', null, btn('Nonaktifkan 2FA', { icon: 'lock-open', class: 'danger-ghost', onClick: disableTotpDialog })));
  } else {
    totpBody.append(
      callout('warning', 'shield', '2FA belum aktif', 'Lindungi akun dengan kode dari Google Authenticator, Microsoft Authenticator, 1Password, atau aplikasi TOTP lain.'),
      h('div', null, btn('Aktifkan 2FA', { icon: 'qrcode', class: 'primary', onClick: setupTotpDialog })));
  }
  return [
    h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'Keamanan' }), h('p', { text: 'Kata sandi dan verifikasi dua langkah.' }))),
    card('Ganti kata sandi', null, form),
    card('Authenticator (2FA)', 'Verifikasi dua langkah berbasis TOTP.', totpBody, totp.enabled ? badge('Aktif', 'success') : badge('Nonaktif', 'warning')),
  ];
}

/** Menampilkan QR 2FA tanpa blob:/data: URL (CSP img-src 'self'). */
async function renderTotpQr(target) {
  const response = await apiBlob('totp_qr', {});
  const blob = await response.blob();
  if (/svg/.test(blob.type)) {
    const doc = new DOMParser().parseFromString(await blob.text(), 'image/svg+xml');
    const svg = doc.documentElement;
    if (svg?.nodeName.toLowerCase() !== 'svg') throw Error('QR tidak valid.');
    svg.querySelectorAll('script, foreignObject').forEach((n) => n.remove());
    for (const el of [svg, ...svg.querySelectorAll('*')]) for (const attr of [...el.attributes]) if (/^on|^style$|href/i.test(attr.name)) el.removeAttribute(attr.name);
    target.replaceChildren(document.importNode(svg, true));
    return;
  }
  const bitmap = await createImageBitmap(blob);
  const canvas = h('canvas', { width: bitmap.width, height: bitmap.height, role: 'img', 'aria-label': 'QR setup Authenticator' });
  canvas.getContext('2d').drawImage(bitmap, 0, 0);
  target.replaceChildren(canvas);
}

function setupTotpDialog() {
  const pw = passwordInput();
  const modal = openModal({
    title: 'Aktifkan verifikasi dua langkah', icon: 'shield-halved',
    desc: 'Langkah 1 dari 3 — konfirmasi kata sandi Anda.',
    body: field('Kata sandi saat ini', pw),
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Lanjut', class: 'primary', icon: 'arrow-right', submit: true, onClick: async (ctx) => { await stepQr(ctx); return false; } },
    ],
  });
  async function stepQr(ctx) {
    const data = await api('totp_begin', { current_password: pw.input.value });
    const qr = h('div', { class: 'qr-box' }, h('div', { class: 'spinner' }));
    const code = input('text', { autocomplete: 'one-time-code', inputMode: 'numeric', class: 'code-input', placeholder: '000000', maxLength: 6 });
    ctx.root.querySelector('.modal-head p').textContent = 'Langkah 2 dari 3 — pindai QR lalu masukkan kode 6 digit.';
    ctx.setBody(qr,
      h('div', { class: 'stack' }, h('span', { class: 'field-label', text: 'Tidak bisa memindai? Masukkan secret manual:' }),
        h('div', { class: 'secret-box' }, h('span', { text: data.secret }), iconBtn('copy', 'Salin secret', () => copyText(data.secret, 'Secret disalin.'), 'sm'))),
      field('Kode 6 digit dari aplikasi', code));
    ctx.setActions([
      { label: 'Batal', class: 'ghost' },
      { label: 'Verifikasi & aktifkan', class: 'primary', icon: 'check', submit: true, onClick: async (c) => { await stepCodes(c, code.value.trim()); return false; } },
    ]);
    renderTotpQr(qr).catch((error) => qr.replaceChildren(h('small', { class: 'muted', text: 'QR gagal dimuat (' + error.message + '). Gunakan secret manual.' })));
    requestAnimationFrame(() => code.focus());
  }
  async function stepCodes(ctx, codeValue) {
    const enabled = await api('totp_enable', { code: codeValue });
    const codes = enabled.recovery_codes || [];
    ctx.dismissible = false;
    ctx.root.querySelector('.modal-head p').textContent = 'Langkah 3 dari 3 — simpan recovery code.';
    ctx.setBody(callout('success', 'circle-check', '2FA aktif', 'Simpan recovery code ini sekarang. Masing-masing hanya dapat dipakai sekali dan tidak akan ditampilkan lagi.'),
      h('div', { class: 'recovery-grid' }, codes.map((c) => h('span', { text: c }))));
    ctx.setActions([
      { label: 'Salin', class: 'ghost', icon: 'copy', onClick: () => { copyText(codes.join('\n'), 'Recovery code disalin.'); return false; } },
      { label: 'Unduh .txt', class: 'ghost', icon: 'download', onClick: () => { downloadBlob(new Blob(['Recovery code ' + appName() + ' (' + state.user.email + ')\n\n' + codes.join('\n') + '\n'], { type: 'text/plain' }), 'chatai-recovery-codes.txt'); return false; } },
      { label: 'Saya sudah menyimpannya', class: 'primary', onClick: () => { rerenderAccount('keamanan'); } },
    ]);
  }
  return modal;
}

function disableTotpDialog() {
  const pw = passwordInput();
  const code = input('text', { autocomplete: 'one-time-code', placeholder: 'Kode 6 digit atau recovery code' });
  openModal({
    title: 'Nonaktifkan 2FA?', icon: 'lock-open', tone: 'danger',
    desc: 'Akun hanya akan dilindungi kata sandi. Anda akan diminta masuk ulang.',
    body: [field('Kata sandi saat ini', pw), field('Kode Authenticator atau recovery', code)],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Nonaktifkan', class: 'danger', submit: true, onClick: async () => {
        await api('totp_disable', { current_password: pw.input.value, code: code.value.trim() });
        toast('2FA dinonaktifkan. Silakan masuk kembali.', 'success');
        state.user = null;
        chatUI = null;
        adminUI = null;
        history.replaceState(null, '', '/');
        await start();
      } },
    ],
  });
}

async function accountSessions() {
  const [deviceData, historyData] = await Promise.all([api('session_devices'), api('login_history')]);
  const devices = deviceData.devices || [];
  const active = devices.filter((d) => !d.revoked_at);
  const list = h('div', { class: 'list-rows' }, devices.map((device) => {
    const info = parseDevice(device.device);
    const current = Number(device.is_current) === 1;
    return h('div', { class: 'list-row' },
      h('div', { class: 'lr-icon' }, icon(info.icon)),
      h('div', { class: 'lr-text' }, h('strong', { text: info.name, title: device.device }),
        h('small', { text: (current ? 'Sesi ini · ' : '') + 'Aktif ' + relTime(device.last_seen_at) + ' · masuk ' + fmtDate(device.created_at) })),
      device.revoked_at ? badge('Dicabut', '') : current ? badge('Saat ini', 'success') :
        btn('Cabut', { icon: 'link-slash', class: 'sm danger-ghost', onClick: async () => {
          await api('session_revoke', { id: Number(device.id) });
          toast('Sesi dicabut.', 'success');
          rerenderAccount('sesi');
        } }));
  }));
  const rows = (historyData.rows || []).slice(0, 30);
  const outcome = (o) => o === 'success' ? badge('Berhasil', 'success') : o === 'registered' ? badge('Pendaftaran', 'info') : badge('Gagal', 'danger');
  return [
    h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'Sesi & perangkat' }), h('p', { text: 'Cabut perangkat yang tidak Anda kenali. Sesi yang dicabut langsung kehilangan akses.' })),
      btn('Cabut semua sesi lain', { icon: 'shield-halved', disabled: active.length <= 1, onClick: async () => {
        if (!await confirmDialog({ title: 'Cabut semua sesi lain?', text: 'Semua perangkat selain yang sedang Anda pakai akan dikeluarkan.', confirmLabel: 'Cabut semua', danger: true })) return;
        await api('session_revoke_all', { except_current: true });
        toast('Semua sesi lain dicabut.', 'success');
        rerenderAccount('sesi');
      } })),
    card('Perangkat aktif', active.length + ' sesi aktif', devices.length ? list : emptyState('laptop', 'Tidak ada sesi', null)),
    card('Riwayat login', '30 aktivitas terakhir', rows.length ? table([
      { label: 'Hasil', render: (r) => outcome(r.outcome) },
      { label: 'Perangkat', render: (r) => h('span', { title: r.device, text: parseDevice(r.device).name }) },
      { label: 'Waktu', render: (r) => fmtDate(r.created_at) },
    ], rows) : emptyState('clock-rotate-left', 'Belum ada riwayat login', null)),
  ];
}

async function accountPrivacy() {
  const exportBtn = btn('Ekspor data saya', { icon: 'file-export', onClick: async () => {
    const response = await fetch('?action=' + OPTIONAL_ACTIONS.accountExport, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf }, body: '{}' });
    if (response.status === 404) throw Error('Fitur ekspor belum tersedia di server (action "' + OPTIONAL_ACTIONS.accountExport + '").');
    if (!response.ok) await parseApiResponse(response);
    const blob = await response.blob();
    const ext = /zip/.test(blob.type) ? 'zip' : 'json';
    downloadBlob(blob, 'chatai-ekspor-' + new Date().toISOString().slice(0, 10) + '.' + ext);
    toast('Ekspor data diunduh.', 'success');
  } });
  const deleteBtn = btn('Hapus akun', { icon: 'trash-can', class: 'danger', onClick: deleteAccountDialog });
  return [
    h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'Privasi & data' }), h('p', { text: 'Kendalikan data pribadi Anda sesuai prinsip UU PDP.' }))),
    card('Ekspor data', 'Unduh salinan profil, percakapan, pesan, dan metadata lampiran Anda dalam format yang dapat dibaca mesin.', h('div', { class: 'stack' }, h('div', null, exportBtn))),
    card('Retensi data', null, h('div', { class: 'stack small' },
      h('div', { class: 'list-row' }, h('div', { class: 'lr-icon' }, icon('comments')), h('div', { class: 'lr-text' }, h('strong', { text: 'Percakapan & pesan' }), h('small', { text: 'Disimpan sampai Anda menghapusnya.' }))),
      h('div', { class: 'list-row' }, h('div', { class: 'lr-icon' }, icon('paperclip')), h('div', { class: 'lr-text' }, h('strong', { text: 'Lampiran' }), h('small', { text: 'Disimpan privat; hanya pemilik yang dapat mengunduh.' }))),
      h('div', { class: 'list-row' }, h('div', { class: 'lr-icon' }, icon('clock-rotate-left')), h('div', { class: 'lr-text' }, h('strong', { text: 'Log keamanan' }), h('small', { text: 'Riwayat login & sesi disimpan untuk deteksi penyalahgunaan.' }))))),
    h('section', { class: 'card danger-zone' }, h('div', { class: 'card-head' }, h('div', null, h('h2', { text: 'Zona berbahaya' }), h('p', { text: 'Menghapus akun bersifat permanen: semua percakapan, lampiran, dan dokumen akan dihapus.' }))),
      h('div', { class: 'card-body' }, deleteBtn)),
  ];
}

function deleteAccountDialog() {
  const confirmEmail = input('email', { placeholder: state.user.email, autocomplete: 'off' });
  const pw = passwordInput();
  openModal({
    title: 'Hapus akun secara permanen?', icon: 'trash-can', tone: 'danger',
    desc: 'Tindakan ini tidak dapat dibatalkan.',
    body: [field('Ketik email Anda untuk konfirmasi', confirmEmail), field('Kata sandi saat ini', pw)],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Hapus akun saya', class: 'danger', submit: true, onClick: async () => {
        if (confirmEmail.value.trim().toLowerCase() !== state.user.email.toLowerCase()) throw Error('Email konfirmasi tidak cocok.');
        await apiOptional('accountDelete', { current_password: pw.input.value });
        toast('Akun dihapus.', 'success');
        state.user = null;
        history.replaceState(null, '', '/');
        await start();
      } },
    ],
  });
}

function rerenderAccount(tab) {
  const container = document.querySelector('[data-account]');
  if (container) renderAccountSettings(container, tab).catch(reportError);
}

/* ---------------------------------------------------------------- workspace */

const FEATURE_LABELS = {
  tokens: ['Token AI', 'coins'],
  chat: ['Chat', 'comments'],
  attachments: ['Lampiran', 'paperclip'],
  attachment_bytes: ['Total ukuran lampiran', 'hard-drive'],
  ocr: ['OCR dokumen', 'eye'],
  generated_documents: ['Dokumen dibuat', 'file-export'],
  members: ['Anggota workspace', 'users'],
  conversation_share: ['Bagikan percakapan', 'share-nodes'],
  image_generation: ['Pembuatan gambar', 'image'],
  web_research: ['Riset web', 'magnifying-glass-chart'],
  api_access: ['Akses API (request)', 'key'],
  model_choice: ['Pilih model AI', 'microchip'],
  storage_mb: ['Penyimpanan file', 'database'],
  file_retention_days: ['Masa simpan file', 'clock-rotate-left'],
  projects: ['Proyek & basis pengetahuan', 'folder-tree'],
  webhooks: ['Webhook API', 'satellite-dish'],
};
function featureText(f) {
  const [label] = FEATURE_LABELS[f.feature_key] || [f.feature_key];
  if (!Number(f.enabled)) return label;
  if (f.feature_key === 'file_retention_days' && (f.quota_limit === null || f.quota_limit === undefined)) return label + ' · selamanya';
  if (f.quota_limit === null || f.quota_limit === undefined) return label + (['conversation_share', 'chat', 'model_choice'].includes(f.feature_key) ? '' : ' · tanpa batas');
  const value = f.feature_key === 'attachment_bytes' ? fmtBytes(Number(f.quota_limit)) : f.feature_key === 'storage_mb' ? fmtBytes(Number(f.quota_limit) * 1048576)
    : f.feature_key === 'file_retention_days' ? fmtNum(f.quota_limit) + ' hari' : fmtNum(f.quota_limit);
  return label + ' · ' + value + (f.quota_period === 'month' && f.feature_key !== 'members' ? '/bulan' : '');
}
function planCard(plan, currentCode, footer = null) {
  const order = ['tokens', 'chat', 'attachments', 'attachment_bytes', 'ocr', 'generated_documents', 'image_generation', 'web_research', 'storage_mb', 'file_retention_days', 'projects', 'model_choice', 'api_access', 'webhooks', 'members', 'conversation_share'];
  const features = (plan.features || []).slice().sort((a, b) => order.indexOf(a.feature_key) - order.indexOf(b.feature_key));
  const price = Number(plan.price_minor) > 0 ? fmtMoney(plan.price_minor, plan.currency) : 'Gratis';
  return h('article', { class: 'plan' + (plan.code === currentCode ? ' is-current' : '') },
    h('div', { class: 'plan-name' }, h('strong', { text: plan.name }), plan.code === currentCode ? badge('Paket aktif', 'accent') : Number(plan.active ?? 1) ? null : badge('Nonaktif', '')),
    h('div', { class: 'price' }, price, plan.billing_interval === 'month' && Number(plan.price_minor) > 0 ? h('small', { text: ' /bulan' }) : null),
    h('p', { class: 'muted small', text: plan.description || '' }),
    features.length ? h('ul', null, features.map((f) => h('li', { class: Number(f.enabled) ? '' : 'off' }, icon(Number(f.enabled) ? 'check' : 'xmark'), h('span', { text: featureText(f) })))) : null,
    footer);
}

/** Tombol checkout per paket (bulanan/tahunan) → halaman pembayaran gateway. */
function checkoutButtons(plan, billing, currentCode, onChange) {
  if (!billing?.checkout_enabled || !(Number(plan.price_minor) > 0)) return null;
  const discount = Number(billing.yearly_discount_pct) || 0;
  const yearly = Math.round(Number(plan.price_minor) * 12 * (100 - Math.min(50, discount)) / 100);
  const go = async (months) => {
    const voucher = billing.voucher && voucherDiscount(billing.voucher, months === 12 ? yearly : Number(plan.price_minor), 'subscription') ? billing.voucher.code : undefined;
    const result = await voucherGuard(() => api('billing_checkout', { plan_code: plan.code, months, voucher }), onChange);
    if (voucher) setStoreVoucher(null);
    if (result.mode === 'manual') { paymentDialog(result.invoice, onChange); onChange?.(); return; }
    sessionStorage.setItem('chatai-checkout', result.order_id);
    location.href = result.redirect_url;
  };
  const renew = plan.code === currentCode;
  const v = billing.voucher;
  const d1 = v ? voucherDiscount(v, Number(plan.price_minor), 'subscription') : 0;
  const d12 = v ? voucherDiscount(v, yearly, 'subscription') : 0;
  return h('div', { class: 'plan-actions' },
    d1 || d12 ? h('small', { class: 'voucher-note ok' }, icon('ticket'), ' ' + v.code + ': ' + [d1 ? '1 bulan ' + fmtMoney(Number(plan.price_minor) - d1, plan.currency) : null, d12 ? '12 bulan ' + fmtMoney(yearly - d12, plan.currency) : null].filter(Boolean).join(' · ')) : null,
    btn((renew ? 'Perpanjang' : 'Pilih') + ' 1 bulan', { icon: billing.checkout_mode === 'manual' ? 'qrcode' : 'credit-card', class: 'sm ' + (renew ? '' : 'primary'), onClick: () => go(1) }),
    btn('12 bulan · ' + fmtMoney(yearly, plan.currency) + (discount ? ' (hemat ' + discount + '%)' : ''), { icon: 'calendar', class: 'sm ghost', onClick: () => go(12) }));
}

/** Kembali dari gateway: ?view=workspace&checkout=ORDER → cek status invoice. */
async function checkCheckoutReturn() {
  const url = new URL(location.href);
  const orderId = url.searchParams.get('checkout') || url.searchParams.get('order_id');
  if (!orderId || !/^[\w-]{6,80}$/.test(orderId)) return;
  url.searchParams.delete('checkout');
  ['order_id', 'status_code', 'transaction_status'].forEach((k) => url.searchParams.delete(k));
  history.replaceState(history.state, '', url.pathname + url.search);
  sessionStorage.removeItem('chatai-checkout');
  try {
    const { invoice } = await api('billing_invoice_status', { order_id: orderId });
    if (invoice.status === 'paid') toast('Pembayaran ' + invoice.invoice_number + ' berhasil. Paket sudah aktif.', 'success', 'Terima kasih!');
    else if (invoice.status === 'open') toast('Pembayaran ' + invoice.invoice_number + ' belum selesai. Paket aktif otomatis setelah pembayaran terkonfirmasi.', 'warning');
    else toast('Status pembayaran ' + invoice.invoice_number + ': ' + invoice.status + '.', 'info');
  } catch (error) { reportError(error); }
}

async function showWorkspacePage() {
  const body = pageShell('Workspace', 'Kembali ke chat', '/');
  body.replaceChildren(skeletonRows(6));
  await checkCheckoutReturn();
  const [data, wsList] = await Promise.all([api('workspace_members'), api('workspace_list')]);
  const canManage = ['owner', 'admin'].includes(data.workspace.role);
  let billing = null;
  if (canManage) billing = await api('billing_workspace_status').catch(() => null);

  const membersTable = table([
    { label: 'Anggota', render: (m) => h('div', { class: 'cell-user' }, avatar(m.email, 'sm', m.avatar_url), h('span', { class: 'truncate', text: m.email }), Number(m.id) === Number(state.user.id) ? badge('Anda', 'accent', true) : null) },
    { label: 'Peran', render: (m) => {
      if (!canManage || Number(m.id) === Number(state.user.id)) return badge(m.role, m.role === 'owner' ? 'accent' : '', true);
      const sel = selectEl([['owner', 'Owner'], ['admin', 'Admin'], ['member', 'Member']], m.role, { class: 'role-select', 'aria-label': 'Peran ' + m.email });
      sel.addEventListener('change', async () => {
        try {
          await api('workspace_member_update', { user_id: Number(m.id), role: sel.value });
          toast('Peran ' + m.email + ' diubah menjadi ' + sel.value + '.', 'success');
          m.role = sel.value;
        } catch (error) { sel.value = m.role; reportError(error); }
      });
      return sel;
    } },
    { label: 'Bergabung', render: (m) => fmtDate(m.created_at, false) },
    { label: '', render: (m) => canManage && Number(m.id) !== Number(state.user.id) ? iconBtn('user-minus', 'Keluarkan ' + m.email, async () => {
      if (!await confirmDialog({ title: 'Keluarkan anggota?', text: m.email + ' akan kehilangan akses ke workspace ini.', confirmLabel: 'Keluarkan', danger: true })) return;
      await api('workspace_member_update', { user_id: Number(m.id), remove: true });
      toast('Anggota dikeluarkan.', 'success');
      showWorkspacePage().catch(reportError);
    }, 'sm') : null },
  ], data.members || []);

  const inviteEmail = input('email', { placeholder: 'rekan@perusahaan.com' });
  const inviteRole = selectEl([['member', 'Member'], ['admin', 'Admin']], 'member');
  const inviteBtn = btn('Buat undangan', { icon: 'user-plus', class: 'primary', type: 'submit' });
  const inviteForm = h('form', { class: 'form-grid' }, h('div', { class: 'form-grid two' }, field('Email', inviteEmail), field('Peran', inviteRole)), h('div', null, inviteBtn));
  inviteForm.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(inviteBtn, async () => {
      const result = await api('workspace_invite_create', { email: inviteEmail.value.trim(), role: inviteRole.value, ttl_seconds: 86400 });
      const tokenValue = result.invite?.token || '';
      openModal({
        title: 'Undangan dibuat', icon: 'envelope-open-text',
        desc: 'Token satu kali, berlaku 24 jam. Kirim melalui kanal yang aman — token tidak akan ditampilkan lagi.',
        body: h('div', { class: 'secret-box' }, h('span', { text: tokenValue }), iconBtn('copy', 'Salin token', () => copyText(tokenValue, 'Token undangan disalin.'), 'sm')),
        actions: [{ label: 'Selesai', class: 'primary' }],
      });
      inviteEmail.value = '';
    });
  });

  const acceptToken = input('text', { placeholder: 'Tempel token undangan', autocomplete: 'off' });
  const acceptBtn = btn('Gabung', { icon: 'right-to-bracket', type: 'submit' });
  const acceptForm = h('form', { class: 'row' }, h('div', { class: 'spacer' }, acceptToken), acceptBtn);
  acceptForm.addEventListener('submit', (event) => {
    event.preventDefault();
    runBusy(acceptBtn, async () => {
      await api('workspace_invite_accept', { token: acceptToken.value.trim() });
      toast('Berhasil bergabung ke workspace.', 'success');
      chatUI = null;
      showWorkspacePage().catch(reportError);
    });
  });

  const sub = billing?.subscription;
  const reloadPage = () => { showWorkspacePage().catch(reportError); };
  body.replaceChildren(h('div', { class: 'stack lg' },
    h('div', { class: 'section-title' },
      h('div', null, h('h2', { text: data.workspace.name }), h('p', null, 'Peran Anda: ', badge(data.workspace.role, 'accent', true), ' · ', String((data.members || []).length), ' anggota · ', String((wsList.workspaces || []).length), ' workspace tersedia')),
      btn('Workspace baru', { icon: 'plus', onClick: async () => {
        const name = await promptDialog({ title: 'Workspace baru', label: 'Nama workspace', placeholder: 'mis. Tim Pemasaran', confirmLabel: 'Buat workspace' });
        if (!name) return;
        await api('workspace_create', { name });
        toast('Workspace dibuat. Pilih dari menu workspace di sidebar chat.', 'success');
        chatUI = null;
      } })),
    canManage && billing ? card('Paket langganan', sub ? 'Status: ' + sub.status + (sub.current_period_end ? ' · periode berakhir ' + fmtDate(sub.current_period_end, false) : '') : 'Workspace belum memiliki paket.', h('div', { class: 'stack' },
      !billing.checkout_enabled ? callout('info', 'credit-card', 'Checkout belum aktif', 'Gateway pembayaran: ' + billing.gateway_status + '. Hubungi admin untuk perubahan paket.') : null,
      billing.checkout_mode === 'manual' ? callout('info', 'qrcode', 'Bayar dengan QRIS atau transfer bank', 'Pilih paket → bayar via QRIS (DANA, GoPay, OVO, m-banking) atau transfer → unggah bukti. Paket aktif setelah diverifikasi admin.') : null,
      h('div', { class: 'plan-grid' }, (billing.plans || []).map((plan) => planCard(plan, sub?.plan_code, checkoutButtons(plan, billing, sub?.plan_code, reloadPage)))),
      (billing.invoices || []).length ? table([
        { label: 'Invoice', render: (r) => h('code', { class: 'mono', text: r.invoice_number }) },
        { label: 'Pesanan', render: (r) => r.kind === 'subscription' ? (r.months || 1) + ' bulan' + (Number(r.discount_minor) > 0 ? ' · voucher −' + fmtMoney(r.discount_minor, r.currency) : '') : orderLabel(r) },
        { label: 'Jumlah', num: true, render: (r) => fmtMoney(r.amount_minor, r.currency) },
        { label: 'Status', render: (r) => r.gateway === 'manual' ? badge(...PAY_STATE[invoiceState(r)]) : badge({ paid: 'Lunas', open: 'Menunggu bayar', void: 'Batal', refunded: 'Refund' }[r.status] || r.status, { paid: 'success', open: 'info', refunded: 'warning' }[r.status] || '') },
        { label: 'Dibuat', render: (r) => fmtDate(r.created_at, false) },
        { label: '', render: (r) => ['paid', 'refunded'].includes(r.status) ? receiptBtn(r.invoice_number) : r.gateway === 'manual' ? btn(r.status === 'open' && !r.proof_uploaded_at ? 'Bayar' : 'Detail', { icon: r.status === 'open' && !r.proof_uploaded_at ? 'qrcode' : 'receipt', class: 'sm ' + (r.status === 'open' && !r.proof_uploaded_at ? 'primary' : 'ghost'), onClick: () => openInvoice(r.invoice_number, reloadPage) })
          : r.status === 'open' && /^https:\/\//.test(r.checkout_url || '') ? h('a', { class: 'btn sm primary', href: r.checkout_url, rel: 'noopener' }, icon('credit-card'), h('span', { text: 'Lanjutkan bayar' })) : null },
      ], billing.invoices) : null)) : null,
    canManage ? billingProfileCard() : null,
    card('Anggota', 'Owner terakhir tidak dapat dikeluarkan.', membersTable),
    canManage ? card('Undang anggota', 'Buat token undangan untuk rekan tim.', inviteForm) : null,
    card('Gabung workspace lain', 'Punya token undangan? Tempel di sini.', acceptForm)));
}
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
function sourcesList(sources, queries) {
  if (!Array.isArray(sources) || !sources.length) return null;
  const safe = sources.filter((s) => /^https?:\/\//i.test(String(s.url || '')));
  if (!safe.length) return null;
  return h('details', { class: 'sources', open: true },
    h('summary', null, icon('globe'), h('span', { text: safe.length + ' sumber web' })),
    h('ol', null, safe.map((s) => {
      let host = '';
      try { host = new URL(s.url).hostname.replace(/^www\./, ''); } catch { host = ''; }
      return h('li', null, h('a', { href: s.url, target: '_blank', rel: 'noopener noreferrer nofollow' }, h('strong', { text: String(s.title || s.url) }), h('small', { text: host + (s.date ? ' · ' + s.date : '') })));
    })),
    Array.isArray(queries) && queries.length ? h('p', { class: 'sources-queries' }, icon('magnifying-glass'), h('span', { text: 'Dicari: ' + queries.slice(0, 10).map(String).join(' · ') })) : null);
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
/* ---------------------------------------------------------------- admin: pengaturan sistem, skill, operasi produksi */

/** Hasil verifikasi/self-test sebagai daftar cek. */
function checkList(checks) {
  const tone = (st) => (st === 'pass' || st === 'ok' ? 'ok' : st === 'warn' ? 'warn' : st === 'skip' ? 'skip' : 'fail');
  const ic = { ok: 'circle-check', warn: 'triangle-exclamation', skip: 'circle-minus', fail: 'circle-xmark' };
  return h('div', { class: 'check-list' }, (checks || []).map((c) => h('div', { class: 'check-row ' + tone(c.status) },
    icon(ic[tone(c.status)]),
    h('div', null, h('strong', { text: c.label }), h('small', { text: (c.note || '') + (c.ms ? ' · ' + c.ms + ' ms' : '') })))));
}

/* ---------- pengaturan sistem */
const RESEARCH_LABELS = {
  none: 'Nonaktif', searxng: 'SearXNG (Google + Bing + DuckDuckGo, gratis)', wikipedia: 'Wikipedia (gratis, tanpa API key)',
  serper: 'Google — Serper.dev', serpapi_google: 'Google — SerpApi', serpapi_bing: 'Bing — SerpApi', tavily: 'Tavily', brave: 'Brave Search',
};
async function adminSystem(ctx) {
  const data = await api('admin_settings');
  const byKey = new Map(data.settings.map((s) => [s.key, s]));
  const controls = new Map();
  const clears = new Set();

  function control(key, opts = {}) {
    const s = byKey.get(key);
    if (!s) return null;
    let node;
    let get;
    if (s.type === 'bool') {
      node = switchEl(Boolean(s.value), null, s.label);
      get = () => node.input.checked;
    } else if (s.type === 'select') {
      const labels = opts.labels || {};
      node = selectEl((s.options || []).map((o) => [o, labels[o] || o || '(tanpa)']), s.value);
      get = () => node.value;
    } else if (s.type === 'textarea') {
      node = h('textarea', { class: 'settings-textarea', rows: opts.rows || 3, placeholder: opts.placeholder || '', spellcheck: 'false' });
      node.value = s.value ?? '';
      get = () => node.value.trim();
    } else if (s.type === 'secret') {
      const inp = passwordInput({ autocomplete: 'new-password', placeholder: s.has_value ? '•••••••• (tersimpan — kosongkan bila tidak diubah)' : 'Belum diisi' });
      const clear = s.has_value ? btn('Hapus', { class: 'sm ghost', icon: 'trash', onClick: () => { clears.add(key); clear.disabled = true; inp.input.placeholder = 'Akan dihapus saat disimpan'; } }) : null;
      node = h('div', { class: 'copy-field' }, inp, clear);
      get = () => inp.input.value;
    } else {
      node = input(s.type === 'int' ? 'number' : (/email/.test(key) ? 'email' : 'text'), { value: s.value ?? '', placeholder: opts.placeholder || '' });
      get = () => (s.type === 'int' ? Number(node.value || 0) : node.value.trim());
    }
    controls.set(key, { get, initial: s.type === 'secret' ? '' : s.value, type: s.type, node });
    if (s.type === 'bool') return h('div', { class: 'field' + (opts.span ? ' span-2' : '') }, node, opts.hint ? h('small', { text: opts.hint }) : null);
    const wrapped = field(s.label, node, opts.hint);
    if (opts.span) wrapped.classList.add('span-2');
    return wrapped;
  }

  function section(title, desc, keys, extra) {
    const save = btn('Simpan', { icon: 'floppy-disk', class: 'primary', onClick: () => saveKeys(keys.map((k) => (Array.isArray(k) ? k[0] : k))) });
    return card(title, desc, h('div', { class: 'stack' },
      h('div', { class: 'settings-grid' }, keys.map((k) => (Array.isArray(k) ? control(k[0], k[1]) : control(k)))),
      extra || null,
      h('div', { class: 'form-actions' }, save, ...(extra?.actions || []))));
  }

  async function saveKeys(keys) {
    const values = {};
    const clear = [];
    for (const key of keys) {
      const c = controls.get(key);
      if (!c) continue;
      const value = c.get();
      if (c.type === 'secret') { if (value) values[key] = value; if (clears.has(key)) clear.push(key); continue; }
      if (String(value) !== String(c.initial ?? '')) values[key] = value;
    }
    if (!Object.keys(values).length && !clear.length) { toast('Tidak ada perubahan.', 'info'); return; }
    await api('admin_settings_save', { values, clear });
    toast('Pengaturan disimpan.', 'success');
    if ('app.name' in values) {
      const ses = await api('session');
      state.app = ses.app || state.app;
      if (ses.csrf) state.csrf = ses.csrf;
      adminUI = null;
      return renderRoute();
    }
    state.mail = null;
    ctx.reload();
  }

  const mail = data.mail || {};
  const testTo = input('email', { placeholder: state.user.email });
  const testMail = btn('Kirim email uji', { icon: 'paper-plane', onClick: async () => {
    const result = await api('admin_test_email', { to: testTo.value.trim() });
    toast(result.message, 'success');
  } });
  const mailExtra = h('div', { class: 'stack' },
    mail.status === 'configured' ? callout('success', 'circle-check', 'SMTP aktif', 'Sumber konfigurasi: ' + (mail.source === 'settings' ? 'pengaturan ini' : '.env')) : callout('warning', 'envelope', 'SMTP belum dikonfigurasi', 'Verifikasi email, reset kata sandi, undangan, dan alert email belum terkirim.'),
    h('div', { class: 'copy-field' }, testTo, testMail));

  // Unggah gambar QR DANA → baca isinya di server → isi kolom QRIS statis.
  const qrisFile = input('file', { accept: 'image/png,image/jpeg,image/webp', hidden: true, 'aria-label': 'Gambar QRIS' });
  const qrisInfo = h('div');
  const qrisBtn = btn('Unggah gambar QRIS DANA', { icon: 'qrcode', onClick: () => qrisFile.click() });
  qrisFile.addEventListener('change', () => runBusy(qrisBtn, async () => {
    const file = qrisFile.files?.[0];
    qrisFile.value = '';
    if (!file) return;
    const result = await uploadForm('admin_qris_decode', {}, 'image', file);
    const c = controls.get('billing.qris_payload');
    if (c) c.node.value = result.payload;
    qrisInfo.replaceChildren(callout('success', 'circle-check', 'QRIS terbaca: ' + (result.merchant || 'merchant'), (result.city ? result.city + ' · ' : '') + 'Klik Simpan untuk memakai QRIS ini. Nominal akan diisi otomatis per invoice.'));
  }));
  const current = byKey.get('billing.qris_payload')?.value;
  const manualExtra = h('div', { class: 'stack' },
    callout('info', 'circle-info', 'Cara kerja', 'Pelanggan memilih paket → mendapat invoice dengan QRIS ber-nominal (dibuat dari QRIS statis DANA Anda) dan/atau rekening bank → mengunggah bukti → Anda verifikasi di Dashboard → Pembayaran. Di aplikasi DANA: Profil → DANA Bisnis / QRIS Saya → simpan gambar QR.'),
    h('div', { class: 'row wrap' }, qrisFile, qrisBtn, current ? badge('QRIS tersimpan', 'success') : badge('QRIS belum diisi', '')),
    qrisInfo);

  // QRIS otomatis DANA: URL notifikasi, buat kunci RSA, uji koneksi.
  const danaNotify = data.notify_url_dana;
  const danaOut = h('div', { class: 'stack' });
  const showPublic = (pem) => danaOut.replaceChildren(callout('success', 'key', 'Kunci publik merchant', 'Unggah kunci ini di dashboard DANA (Developer → Merchant Public Key), lalu klik Simpan bila ada perubahan lain.'),
    h('pre', { class: 'mono key-pem', text: pem }), btn('Salin kunci publik', { icon: 'copy', class: 'sm', onClick: () => copyText(pem, 'Kunci publik disalin.') }));
  const keygenBtn = btn('Buat pasangan kunci', { icon: 'key', onClick: async () => {
    const has = byKey.get('billing.dana_private_key')?.has_value;
    if (has && !(await confirmDialog({ title: 'Ganti kunci DANA?', text: 'Kunci lama tidak berlaku lagi. Anda harus mengunggah kunci publik baru ke dashboard DANA sebelum QRIS bisa dibuat lagi.', confirmLabel: 'Buat kunci baru', danger: true }))) return;
    const r = await api('admin_dana_keygen', { replace: has ? 1 : 0 });
    const c = controls.get('billing.dana_merchant_public_key');
    if (c) c.node.value = r.public_key;
    const priv = byKey.get('billing.dana_private_key');
    if (priv) priv.has_value = true;
    showPublic(r.public_key);
    toast('Kunci DANA dibuat. Kunci privat tersimpan terenkripsi.', 'success');
  } });
  const danaTestBtn = btn('Uji koneksi DANA', { icon: 'plug', onClick: async () => {
    danaOut.replaceChildren(h('small', { class: 'muted', text: 'Menghubungi DANA…' }));
    try {
      const r = await api('admin_dana_test');
      danaOut.replaceChildren(callout(r.ok ? 'success' : 'danger', r.ok ? 'circle-check' : 'circle-xmark',
        (r.ok ? 'Terhubung ke DANA ' : 'DANA menolak permintaan ') + '(' + r.env + ', ' + r.ms + ' ms)',
        r.ok ? 'Tanda tangan, Client ID, dan Merchant ID diterima. QRIS otomatis siap dipakai.' : (r.message || 'Tanpa pesan') + ' — kode ' + r.code + '. Periksa Client ID, Merchant ID, dan kunci publik yang diunggah ke DANA.'));
    } catch (error) {
      danaOut.replaceChildren(callout('danger', 'circle-xmark', 'Uji gagal', error.message));
    }
  } });
  const danaPub = byKey.get('billing.dana_merchant_public_key')?.value;
  const danaExtra = h('div', { class: 'stack' },
    callout('info', 'circle-info', 'Cara kerja', 'Setiap invoice mendapat QRIS dinamis dari API DANA dengan nominal pas. Pelanggan membayar dari aplikasi apa saja yang mendukung QRIS, DANA mengirim notifikasi, dan invoice langsung lunas — tanpa unggah bukti. Transfer bank (mis. BCA) tetap memakai bukti bayar. Panduan lengkap: docs/DANA.md.'),
    h('small', { class: 'muted', text: 'URL notifikasi (Finish Notify) — isi di dashboard DANA:' }),
    h('div', { class: 'copy-field' }, h('code', { text: danaNotify }), btn('Salin', { icon: 'copy', class: 'sm', onClick: () => copyText(danaNotify, 'URL notifikasi disalin.') })),
    h('div', { class: 'row wrap' }, keygenBtn, danaTestBtn, danaPub ? btn('Lihat kunci publik', { icon: 'eye', class: 'ghost', onClick: () => showPublic(danaPub) }) : null),
    danaOut);

  const modOut = h('div');
  const moderationExtra = h('div', { class: 'stack' }, modOut);
  moderationExtra.actions = [btn('Lihat permintaan yang ditolak', { icon: 'shield-halved', onClick: async () => {
    const { events } = await api('admin_moderation_events');
    modOut.replaceChildren(events.length ? table([
      { label: 'Waktu', render: (r) => h('small', { text: fmtDate(r.created_at) }) },
      { label: 'Pengguna', render: (r) => h('small', { text: r.email || '—' }) },
      { label: 'Sumber', render: (r) => badge(r.source === 'api' ? 'API' : 'Chat', '', true) },
      { label: 'Kategori', render: (r) => h('small', { text: r.category }) },
      { label: 'Cuplikan', render: (r) => h('small', { class: 'muted', text: r.excerpt || '' }) },
    ], events) : h('p', { class: 'muted', text: 'Belum ada permintaan yang ditolak.' }));
  } })];

  const googleUri = data.google_redirect_uri;
  const googleExtra = h('div', { class: 'stack' },
    callout('info', 'circle-info', 'Cara mengaktifkan', 'Google Cloud Console → APIs & Services → Credentials → Create credentials → OAuth client ID (Web application). Tambahkan Authorized redirect URI di bawah, lalu salin Client ID & Secret ke sini. Isi juga OAuth consent screen (nama aplikasi, email dukungan, domain).'),
    h('div', { class: 'copy-field' }, h('code', { text: googleUri }), btn('Salin', { icon: 'copy', class: 'sm', onClick: () => copyText(googleUri, 'Redirect URI disalin.') })),
    h('small', { class: 'muted', text: 'Akun dengan email yang sama otomatis ditautkan (email Google sudah terverifikasi). Pengguna dengan 2FA tetap diminta kode Authenticator.' }));

  const notifyUrl = data.notify_url_midtrans;
  const midtransExtra = h('div', { class: 'stack' },
    callout('info', 'circle-info', 'URL notifikasi Midtrans', 'Isi di Dashboard Midtrans → Settings → Configuration → Payment Notification URL.'),
    h('div', { class: 'copy-field' }, h('code', { text: notifyUrl }), btn('Salin', { icon: 'copy', class: 'sm', onClick: () => copyText(notifyUrl, 'URL disalin.') })));

  const alertBtn = btn('Kirim alert uji', { icon: 'bell', onClick: async () => {
    const result = await api('admin_alert_test');
    toast(result.sent ? 'Alert terkirim via ' + result.channels.join(', ') + '.' : 'Alert tidak terkirim: ' + result.reason, result.sent ? 'success' : 'warning');
  } });
  const alertExtra = h('div', { class: 'stack' }, callout('info', 'bell', 'Alert otomatis', 'Cron "php spark chatai:alert" tiap 5 menit mengirim alert saat health menurun, error rate ≥ 5%, provider gagal, atau uji restore > 35 hari.'));
  alertExtra.actions = [alertBtn];

  const ip = data.ip_info || {};
  const hosts = data.hosts || {};
  const netExtra = h('div', { class: 'stack' }, ipDiagnosis(ip, { reload: ctx.reload, settings: { get: (k) => byKey.get(k)?.value } }),
    callout('info', 'globe', 'Domain', 'Utama: ' + (hosts.base || '—') + ' · Tambahan: ' + ((hosts.extra || []).join(', ') || 'belum ada') + '. Tambah domain lewat .env: app.extraHostnames = \'ai.domainlain.com\' lalu daftarkan juga redirect URI Google untuk domain itu.'));

  const remoteOut = h('div');
  const remoteTest = btn('Uji salinan backup', { icon: 'cloud-arrow-up', onClick: async () => {
    const r = await api('admin_backup_remote_test');
    remoteOut.replaceChildren(callout(r.ok ? 'success' : 'danger', r.ok ? 'circle-check' : 'circle-xmark', r.ok ? 'Berhasil' : 'Gagal', r.detail));
  } });
  const remoteExtra = h('div', { class: 'stack' }, callout('info', 'cloud', 'Kapan disalin', 'Setiap backup dari cron "php spark chatai:backup" atau tombol Buat backup langsung disalin. Telegram memakai bot & chat ID di bagian Alert (maks. 49 MB). Untuk R2/S3, buat bucket privat dan kunci yang hanya boleh menulis ke bucket itu.'), remoteOut);
  remoteExtra.actions = [remoteTest];

  const testProvider = selectEl(Object.entries(RESEARCH_LABELS).filter(([k]) => k !== 'none'), byKey.get('research.provider')?.value !== 'none' ? byKey.get('research.provider')?.value : 'wikipedia');
  const testQuery = input('text', { value: 'berita teknologi terbaru', 'aria-label': 'Kata kunci uji' });
  const testOut = h('div', { class: 'stack' });
  const testBtn = btn('Uji pencarian', { icon: 'magnifying-glass', onClick: async () => {
    testOut.replaceChildren(h('small', { class: 'muted', text: 'Mencari…' }));
    try {
      const r = await api('admin_research_test', { provider: testProvider.value, query: testQuery.value });
      testOut.replaceChildren(
        callout(r.count ? 'success' : 'warning', r.count ? 'circle-check' : 'triangle-exclamation', r.label + ': ' + r.count + ' hasil · ' + r.ms + ' ms', r.count ? 'Mesin pencari berfungsi. Simpan pengaturan bila belum.' : 'Tidak ada hasil untuk kata kunci ini.'),
        h('ol', { class: 'research-results' }, r.sources.map((src) => h('li', null,
          h('a', { href: src.url, target: '_blank', rel: 'noopener noreferrer', text: src.title }),
          h('small', { class: 'muted', text: src.snippet || src.url })))));
    } catch (error) {
      testOut.replaceChildren(callout('danger', 'circle-xmark', 'Uji gagal', error.message));
    }
  } });
  const researchExtra = h('div', { class: 'stack' },
    callout('info', 'circle-info', 'Pilihan mesin pencari',
      'Gratis tanpa API key: SearXNG self-host (mengambil hasil Google, Bing, DuckDuckGo) dan Wikipedia. Hasil Google: Serper.dev atau SerpApi. Hasil Bing: SerpApi. API resmi Bing sudah ditutup Microsoft dan Google Custom Search tidak menerima pengguna baru, jadi keduanya tidak tersedia langsung. Simpan dulu, lalu uji di bawah.'),
    h('div', { class: 'row wrap research-test' }, testProvider, testQuery, testBtn),
    testOut);

  const metricsExtra = h('div', { class: 'stack' }, callout('info', 'chart-line', 'Endpoint Prometheus', 'GET ' + location.origin + '/metrics dengan header "Authorization: Bearer <token>". Kosong = endpoint nonaktif (404).'));

  const cards = [
    section('Aplikasi', 'Nama aplikasi tampil di judul halaman, landing page, menu, email, PWA, dokumen, dan kwitansi. Versi terpasang: ' + (appVersion() || '—') + '.', [
      ['app.name', { placeholder: 'Chat AI', hint: 'Maks. 40 karakter. Kosongkan untuk memakai nama bawaan.' }],
      ['app.tagline', { span: true, placeholder: 'Asisten AI untuk dokumen, riset, kode & gambar', hint: 'Judul besar dan deskripsi landing page (maks. 160 karakter).' }],
      ['app.registration_open', { hint: 'Nonaktifkan untuk layanan undangan saja; pengguna lama tetap bisa masuk.' }], 'app.support_email']),
    section('Login Google', 'Tombol "Masuk dengan Google" tampil di halaman masuk & daftar setelah Client ID dan Secret diisi.', [['auth.google_client_id', { span: true, placeholder: '1234567890-abc.apps.googleusercontent.com' }], ['auth.google_client_secret', { span: true }]], googleExtra),
    section('Email (SMTP)', 'Menimpa konfigurasi .env bila diisi. Password disimpan terenkripsi.', ['mail.host', 'mail.port', ['mail.crypto', { labels: { tls: 'STARTTLS (587)', ssl: 'SSL/TLS (465)', '': 'Tanpa enkripsi' } }], 'mail.user', 'mail.pass', 'mail.from_email', 'mail.from_name'], mailExtra),
    section('QRIS otomatis (API DANA)', 'Pembayaran QRIS terverifikasi otomatis lewat DANA Payment Gateway. Butuh akun DANA Bisnis yang sudah terdaftar sebagai merchant API. Metode pembayaran harus "Manual".', [
      'billing.dana_enabled', ['billing.dana_env', { labels: { sandbox: 'Sandbox (uji coba)', production: 'Produksi' } }],
      'billing.dana_merchant_id', 'billing.dana_client_id', 'billing.dana_store_id', ['billing.dana_mcc', { hint: 'Diberikan DANA saat onboarding.' }],
      ['billing.dana_qr_minutes', { hint: '5–1440 menit. QR kedaluwarsa dibuat ulang otomatis.' }],
      ['billing.dana_private_key', { span: true, hint: 'Klik "Buat pasangan kunci" atau tempel kunci privat PEM milik Anda.' }],
      ['billing.dana_merchant_public_key', { span: true, rows: 3, hint: 'Pasangan dari kunci privat; unggah ke dashboard DANA.' }],
      ['billing.dana_public_key', { span: true, rows: 3, placeholder: '-----BEGIN PUBLIC KEY-----', hint: 'Salin dari dashboard DANA. Wajib untuk menerima notifikasi pembayaran.' }]], danaExtra),
    section('Pembayaran', 'QRIS statis dan transfer bank (mis. BCA) dengan verifikasi bukti bayar oleh admin.', [
      ['billing.gateway', { labels: { manual: 'Manual — QRIS & transfer bank', midtrans: 'Midtrans (otomatis)', none: 'Nonaktif' } }], 'billing.yearly_discount_pct',
      ['billing.qris_payload', { span: true, rows: 3, placeholder: '000201010211…6304XXXX' }],
      ['billing.bank_accounts', { span: true, rows: 3, placeholder: 'BCA | 1234567890 | PT Nama Usaha', hint: 'Transfer manual ke BCA: satu baris "BCA | nomor rekening | atas nama". Bisa tambah bank lain di baris berikutnya.' }],
      'billing.unique_code', 'billing.payment_hours',
      ['billing.manual_instructions', { span: true, rows: 2, placeholder: 'mis. Verifikasi pukul 08.00–21.00 WIB.' }]], manualExtra),
    section('Kwitansi & pengingat', 'Kwitansi PDF bisa diunduh pelanggan untuk setiap invoice lunas. Pengingat dikirim lewat email (SMTP) oleh cron harian chatai:retention.', [
      ['billing.business_name', { placeholder: 'PT Nama Usaha', hint: 'Kosong = nama aplikasi.' }], ['billing.reminder_days', { hint: '1–14 hari.' }],
      ['billing.business_address', { span: true, rows: 2, placeholder: 'Jl. Contoh No. 1, Jakarta · 0812-xxxx · halo@contoh.id' }],
      ['billing.reminders', { span: true, hint: 'Paket langganan & token Toko akan berakhir, paket masuk masa tenggang/berakhir, dan kuota token bulanan 90%.' }]]),
    section('Midtrans (opsional)', 'Checkout otomatis via Midtrans Snap — dipakai bila metode pembayaran = Midtrans.', ['billing.midtrans_production', 'billing.midtrans_server_key', 'billing.midtrans_client_key'], midtransExtra),
    section('Jaringan, IP & domain', 'Menentukan IP asli pengunjung untuk batas percobaan login, rate limit, IP per API key, dan audit log. Di belakang Cloudflare Tunnel atau Nginx, IP asli dibaca dari header proxy; header hanya dipercaya dari jaringan lokal, rentang IP Cloudflare, atau daftar di bawah.', [
      ['security.proxy_mode', { labels: { auto: 'Otomatis (Cloudflare lalu X-Forwarded-For)', cloudflare: 'Cloudflare saja (CF-Connecting-IP)', forwarded: 'Proxy biasa (X-Forwarded-For)', none: 'Tanpa proxy (server langsung terbuka)' }, hint: 'Pilih "Tanpa proxy" bila server diakses langsung tanpa Cloudflare/Nginx di depannya.' }],
      ['security.trusted_proxies', { rows: 2, placeholder: 'mis. 203.0.113.10 atau 10.8.0.0/16', hint: 'Jaringan lokal & rentang Cloudflare sudah otomatis tepercaya.' }]], netExtra),
    section('Keamanan: anti-robot', 'Formulir daftar, masuk, dan lupa kata sandi selalu memakai honeypot dan menolak email sekali pakai. Tambahkan Cloudflare Turnstile (gratis) untuk perlindungan lebih kuat: dash.cloudflare.com → Turnstile → Add widget (domain situs Anda), lalu salin Site key & Secret key.', [
      ['security.turnstile_site_key', { span: true, placeholder: '0x4AAAAAAA…' }], ['security.turnstile_secret', { span: true }],
      ['security.blocked_email_domains', { span: true, rows: 2, placeholder: 'contoh-spam.com, domain-lain.net', hint: 'Pisahkan dengan koma atau baris baru.' }]]),
    section('Moderasi konten', 'Pesan chat dan permintaan API diperiksa sebelum dikirim ke model. Daftar bawaan selalu menolak konten seksual anak; tambahkan kata/frasa lain di bawah. Permintaan yang ditolak dicatat.', [
      'moderation.enabled', 'moderation.provider_check',
      ['moderation.blocklist', { span: true, rows: 3, placeholder: 'satu kata/frasa per baris', hint: 'Dicocokkan sebagai kata utuh, tidak peka huruf besar/kecil.' }],
      ['moderation.model', { hint: 'Contoh OpenAI: omni-moderation-latest (gratis). Provider harus punya endpoint /moderations.' }], ['moderation.provider_id', { hint: '0 = provider model utama.' }]], moderationExtra),
    section('Audit konten', 'Untuk menelusuri dugaan penyalahgunaan (mis. kejahatan siber) di Dashboard → Audit konten. Prompt yang cocok dengan kata kunci hanya ditandai, tidak diblokir. Pastikan Kebijakan Privasi menyebutkan pemantauan ini.', [
      ['audit.keywords', { span: true, rows: 4, placeholder: 'kosongkan untuk memakai daftar bawaan (ransomware, phishing, carding, keylogger, bypass otp, …)', hint: 'Satu kata/frasa per baris, dicocokkan sebagai kata utuh. Bila diisi, daftar bawaan tidak dipakai.' }],
      ['audit.archive_days', { hint: 'Percakapan yang dihapus atau diedit pengguna disalin ke arsip audit selama jumlah hari ini.' }], ['audit.flag_days', { hint: 'Penanda berstatus Ditinjau/Diabaikan dihapus setelah ini; yang Terbuka/Eskalasi disimpan.' }],
      'audit.flag_alert', ['api.store_prompts', { hint: 'Disimpan selama masa simpan riwayat API.' }]]),
    section('Referral / afiliasi', 'Pengguna mendapat tautan ?ref=KODE (menu akun → Ajak teman). Komisi diberikan saat pembayaran teman yang diajak lunas, dan ditarik kembali bila invoice itu direfund.', [
      'referral.enabled', ['referral.reward_type', { labels: { credit: 'Saldo API (persen dari pembayaran)', tokens: 'Token bonus (jumlah tetap, 90 hari)' } }],
      'referral.percent', ['referral.max_reward', { hint: '0 = tanpa batas.' }], 'referral.tokens', 'referral.first_only']),
    section('Pajak (PPN) & faktur', 'Bila aktif, kwitansi menjadi Faktur/Kwitansi berisi DPP dan PPN. Harga dianggap sudah termasuk PPN, jadi nominal yang dibayar tidak berubah. Pelanggan mengisi nama/NPWP/alamat di halaman Workspace.', [
      'billing.tax_enabled', 'billing.tax_rate', ['billing.seller_npwp', { placeholder: '15 atau 16 digit', hint: 'Tampil di kepala faktur. Faktur Pajak resmi (e-Faktur/Coretax) tetap dibuat di sistem DJP.' }]]),
    section('Privasi & fitur AI', 'Banner persetujuan cookie tampil sekali di landing page dan aplikasi; pilihan pengunjung disimpan di perangkatnya. Aplikasi hanya memakai cookie sesi & keamanan (wajib); cookie lain (mis. analitik) hanya boleh dimuat setelah pengunjung menyetujui.', [
      'privacy.cookie_banner', ['privacy.cookie_text', { span: true, placeholder: 'Kosong = teks bawaan' }],
      ['ai.memory_enabled', { hint: 'Pengguna dapat mengisi instruksi khusus dan memori di Akun → Personalisasi AI.' }], ['ai.voice_enabled', { hint: 'Memakai fitur suara bawaan browser; audio tidak dikirim ke server aplikasi.' }],
      ['api.low_balance_rp', { hint: 'Ambang peristiwa webhook credit.low (maks. sekali per 24 jam per workspace).' }]]),
    section('Halaman legal', 'Tampil di /syarat, /privasi, dan /refund, ditautkan dari landing page dan formulir daftar. Kosongkan untuk memakai teks bawaan. Format: ## Judul, - daftar, **tebal**, [teks](/tautan). Placeholder: {app}, {usaha}, {email}, {alamat}, {situs}.', [
      ['legal.terms', { span: true, rows: 6, placeholder: 'Kosong = teks bawaan (lihat /syarat)' }],
      ['legal.privacy', { span: true, rows: 6, placeholder: 'Kosong = teks bawaan (lihat /privasi)' }],
      ['legal.refund', { span: true, rows: 6, placeholder: 'Kosong = teks bawaan (lihat /refund)' }]],
      h('div', { class: 'row wrap' }, ...[['syarat', 'Syarat'], ['privasi', 'Privasi'], ['refund', 'Refund']].map(([slug, label]) => h('a', { class: 'btn sm ghost', href: '/' + slug, target: '_blank', rel: 'noopener' }, icon('arrow-up-right-from-square'), ' Lihat ' + label)))),
    section('Status layanan', 'Halaman publik /status menampilkan kondisi layanan. Kondisi komponen dihitung otomatis; pengumuman di bawah tampil selama status tidak "Normal".', [
      ['status.level', { labels: { none: 'Normal (otomatis)', minor: 'Gangguan sebagian', major: 'Gangguan besar', maintenance: 'Pemeliharaan' } }],
      ['status.notice', { span: true, rows: 3, placeholder: 'mis. Pemeliharaan server 23.00–23.30 WIB; chat mungkin lambat.' }]],
      h('div', { class: 'row wrap' }, h('a', { class: 'btn sm ghost', href: '/status', target: '_blank', rel: 'noopener' }, icon('arrow-up-right-from-square'), ' Lihat halaman status'))),
    section('Riset web', 'Mesin pencari untuk pertanyaan yang butuh info terkini dan skill Riset (dengan sitasi). Alurnya: AI menyusun kata kunci → mencari di beberapa kueri → sumber diurutkan (relevansi, situs tepercaya, kebaruan) → isi halaman teratas dibaca. Bila mesin utama gagal, mesin cadangan dan Wikipedia dipakai otomatis.', [
      ['research.provider', { labels: RESEARCH_LABELS }], ['research.fallback', { labels: RESEARCH_LABELS, hint: 'Saran: Wikipedia (gratis, tanpa API key) sebagai cadangan.' }],
      ['research.url', { placeholder: 'https://search.contoh.id', hint: 'Instance SearXNG milik sendiri dengan format JSON aktif.' }],
      ['research.searxng_engines', { placeholder: 'kosong = engine bawaan instance (disarankan)', hint: 'Kosongkan agar hasilnya sama dengan saat SearXNG dibuka di browser. Isi (mis. bing,wikipedia) hanya bila ingin memaksa engine tertentu.' }],
      ['research.searxng_auth', { hint: 'Isi bila SearXNG dilindungi Basic Auth di Nginx/Caddy (lihat docs/SEARXNG.md). Kosongkan bila tidak.' }],
      ['research.key_serper', { hint: 'serper.dev → API key. Kuota gratis saat daftar.' }], ['research.key_serpapi', { hint: 'serpapi.com → API key. Satu kunci untuk Google & Bing; paket gratis bulanan.' }],
      ['research.key', { hint: 'app.tavily.com → API key. Kredit gratis bulanan.' }], ['research.key_brave', { hint: 'api-dashboard.search.brave.com' }],
      ['research.country', { placeholder: 'id', hint: 'Kode negara 2 huruf untuk hasil lokal (id = Indonesia).' }], 'research.max_results',
      ['research.smart_query', { hint: 'AI menyusun 1–3 kata kunci dari percakapan, mis. "berapa umurnya?" → nama orang yang dibahas sebelumnya. Memakai ±300 token model chat per pencarian.' }],
      ['research.deep_enabled', { hint: 'Dipicu kata seperti "riset mendalam", "kajian", "laporan riset", "analisis mendalam", "studi literatur". AI merencanakan sub-pertanyaan, mencari beberapa putaran, menilai celah informasi, lalu menulis laporan bersitasi. Lebih lama (±30–75 detik) dan memakai ±2.000 token tambahan.' }],
      ['research.deep_rounds', { hint: '1 = satu putaran pencarian; 2 (disarankan) = ditambah pencarian lanjutan untuk celah informasi; 3 = paling lengkap.' }],
      ['research.read_pages', { hint: 'Isi halaman teratas dibaca agar jawaban tidak hanya berdasar cuplikan pendek. 0–5; makin banyak makin akurat tapi lebih lambat (±1–3 detik per halaman).' }]], researchExtra),
    section('Pembuatan dokumen', 'Untuk Excel, Word, dan PowerPoint, AI menyerahkan spesifikasi JSON (posisi tabel, rumus, gaya sel, format bersyarat, validasi, grafik, tata letak slide). Server merakit file, lalu memeriksanya: rumus dihitung untuk mencari #REF!/#DIV/0!, slide yang terlalu padat, dan tabel yang terlalu lebar. Masalah yang ditemukan dikirim balik ke AI untuk diperbaiki. Bila AI tidak menyerahkan JSON yang valid, mesin Markdown lama dipakai.', [
      ['office.spec_engine', { hint: 'Matikan untuk kembali ke mesin Markdown lama (lebih hemat token, kurang fleksibel).' }],
      ['office.spec_repairs', { hint: 'Setiap putaran memakai satu permintaan AI tambahan (±2.000–8.000 token). 0 = periksa saja tanpa memperbaiki; 2 disarankan.' }],
      ['office.max_tokens', { hint: 'Spesifikasi JSON lebih panjang dari Markdown. 12.000 cukup untuk workbook/deck berukuran sedang; turunkan bila model Anda punya batas output kecil.' }]]),
    section('Pembuatan gambar', 'Dipakai skill Gambar (endpoint /images/generations, OpenAI-compatible).', [['image.model', { span: true, placeholder: 'gpt-image-1' }], ['image.provider_id', { hint: 'ID provider dari halaman Provider; 0 = provider model utama.' }], 'image.size']),
    section('Layanan API', 'Endpoint OpenAI-compatible ' + location.origin + '/v1 untuk pelanggan. Akses per workspace diatur lewat fitur paket "Akses API".', [
      'api.enabled', ['api.billing_mode', { labels: { quota: 'Kuota paket (token termasuk langganan)', credit: 'Bayar per token (saldo prabayar)' }, hint: 'Bayar per token: atur harga tiap model di halaman Model, pelanggan top up saldo lewat QRIS/transfer.' }],
      ['api.rpm', { hint: 'Pengguna dapat menurunkan per kunci, tidak menaikkan.' }], 'api.concurrency', 'api.max_keys',
      ['billing.markup_percent', { hint: 'Harga jual = modal × (1 + markup). Contoh 20: modal Rp500 → jual Rp600 per 1 jt token. Terapkan ke semua model lewat tombol di halaman Model.' }],
      ['billing.markup_auto', { hint: 'Modal provider Tokenku (tokenku.cloud) diambil otomatis saat sinkron provider.' }], ['api.max_output_tokens', { hint: 'max_tokens dari klien dipangkas ke nilai ini.' }], 'api.topup_min', 'api.topup_max',
      ['api.log_days', { hint: 'Riwayat permintaan per kunci untuk pelanggan; dibersihkan cron harian chatai:retention.' }],
      ['api.accept_legacy_keys', { hint: data.legacy_keys ? data.legacy_keys + ' kunci lama (mai-…) masih aktif. Bila dimatikan, kunci itu langsung ditolak (HTTP 401) dan pemiliknya perlu membuat kunci baru.' : 'Tidak ada kunci lama (mai-…) yang aktif; aman dimatikan.' }]]),
    section('Pembaruan aplikasi', 'Notifikasi & update dari GitHub (Dashboard → Pembaruan). Repo dan branch diatur di .env (chatai.updateRepo, chatai.updateBranch).', [
      ['update.github_token', { span: true, hint: 'Wajib untuk repo privat. GitHub → Settings → Developer settings → Fine-grained token: pilih repo ini saja, izin Contents: Read-only.' }], 'update.auto_check']),
      section('Alert', 'Notifikasi operasional ke tim: gangguan sistem, bukti bayar, tiket, dan pembaruan.', [['alerts.webhook_url', { span: true }], ['alerts.email', { span: true }],
        ['alerts.telegram_bot_token', { span: true, hint: 'Buat bot lewat @BotFather, kirim satu pesan ke bot (atau tambahkan ke grup), lalu ambil chat ID dari @userinfobot.' }], ['alerts.telegram_chat_id', { placeholder: 'mis. 123456789 atau -100…' }],
        ['alerts.events', { labels: { all: 'Semua', ops: 'Gangguan sistem saja', business: 'Pembayaran, tiket & pembaruan saja' }, hint: 'Berlaku untuk Telegram & WhatsApp.' }],
        ['alerts.whatsapp_token', { span: true, hint: 'fonnte.com → hubungkan nomor WhatsApp pengirim → salin token perangkat.' }], ['alerts.whatsapp_target', { span: true, placeholder: '08123456789' }]], alertExtra),
      section('Metrics', 'Observability untuk Prometheus/Grafana.', [['metrics.token', { span: true }]], metricsExtra),
    section('Backup ke luar server', 'Salinan otomatis setiap backup database, supaya data tetap aman bila server rusak.', [
      ['backup.remote', { labels: { none: 'Nonaktif (hanya di server ini)', s3: 'Bucket S3 / Cloudflare R2 / Backblaze B2', telegram: 'Kirim ke Telegram (bot Alert)' } }],
      ['backup.s3_endpoint', { span: true, placeholder: 'https://<id-akun>.r2.cloudflarestorage.com' }], ['backup.s3_bucket', { placeholder: 'backup-chatai' }],
      ['backup.s3_region', { placeholder: 'auto', hint: 'R2: auto. AWS: mis. ap-southeast-1.' }], ['backup.s3_prefix', { placeholder: 'chatai-backup/' }],
      ['backup.s3_access_key'], ['backup.s3_secret_key', { span: true }]], remoteExtra),
  ];
  return settingsTabs(cards, byKey);
}

/* Tab Pengaturan sistem: [id, label, ikon, judul kartu]. Kartu yang belum terdaftar masuk tab "Lainnya". */
const SETTINGS_TABS = [
  ['umum', 'Umum', 'sliders', ['Aplikasi', 'Privasi & fitur AI', 'Status layanan', 'Halaman legal']],
  ['ai', 'AI & Riset web', 'wand-magic-sparkles', ['Riset web', 'Pembuatan dokumen', 'Pembuatan gambar', 'Moderasi konten', 'Audit konten']],
  ['bayar', 'Pembayaran', 'credit-card', ['Pembayaran', 'QRIS otomatis (API DANA)', 'Midtrans (opsional)', 'Kwitansi & pengingat', 'Pajak (PPN) & faktur', 'Referral / afiliasi']],
  ['keamanan', 'Login & keamanan', 'shield-halved', ['Login Google', 'Keamanan: anti-robot', 'Jaringan, IP & domain']],
  ['notif', 'Email & notifikasi', 'bell', ['Email (SMTP)', 'Alert']],
  ['api', 'Layanan API', 'code', ['Layanan API']],
  ['sistem', 'Sistem & backup', 'server', ['Pembaruan aplikasi', 'Backup ke luar server', 'Metrics']],
];

/** Kartu pengaturan → tab + pencarian lintas tab. Tab terakhir diingat selama sesi browser. */
function settingsTabs(cards, byKey) {
  const titleOf = (c) => c.querySelector('.card-head h2')?.textContent || '';
  const tabOf = new Map();
  for (const c of cards) {
    const t = SETTINGS_TABS.find((x) => x[3].includes(titleOf(c)));
    tabOf.set(c, t ? t[0] : 'lain');
  }
  const tabs = [...SETTINGS_TABS];
  if ([...tabOf.values()].includes('lain')) tabs.push(['lain', 'Lainnya', 'ellipsis', []]);
  const labelOf = Object.fromEntries(tabs.map((t) => [t[0], t[1]]));

  // Ringkasan status di tiap tab (titik hijau/abu): membantu melihat apa yang sudah/belum diatur.
  const val = (k) => byKey.get(k)?.value;
  const has = (k) => Boolean(byKey.get(k)?.has_value || (val(k) && val(k) !== 'none'));
  const status = {
    ai: has('research.provider') ? ['ok', 'Riset web aktif'] : ['off', 'Mesin pencari belum diatur'],
    bayar: val('billing.gateway') && val('billing.gateway') !== 'none' ? ['ok', 'Pembayaran aktif'] : ['off', 'Pembayaran nonaktif'],
    notif: has('mail.host') ? ['ok', 'SMTP diatur'] : ['off', 'SMTP dari .env / belum diatur'],
  };

  const KEY = 'chatai.sysTab';
  let active = sessionStorage.getItem(KEY);
  if (!tabs.some((t) => t[0] === active)) active = 'umum';

  const search = input('search', { placeholder: 'Cari pengaturan… (mis. SMTP, QRIS, SearXNG, Telegram)', 'aria-label': 'Cari pengaturan', class: 'sys-search-input' });
  const info = h('small', { class: 'muted sys-search-info' });
  const bar = h('div', { class: 'sys-tabs', role: 'tablist' });
  const jump = h('div', { class: 'sys-jump' });
  const body = h('div', { class: 'sys-body stack' });
  const empty = callout('info', 'magnifying-glass', 'Tidak ditemukan', 'Coba kata lain, mis. "email", "bank", "token", atau "backup".');

  // Tanda "belum disimpan" saat isian diubah.
  for (const c of cards) {
    const mark = () => {
      if (c.classList.contains('is-dirty')) return;
      c.classList.add('is-dirty');
      c.querySelector('.card-head > div')?.append(h('span', { class: 'badge warning dirty-badge', text: 'Belum disimpan' }));
    };
    c.addEventListener('input', mark);
    c.addEventListener('change', (e) => { if (!e.target.matches('input[type="search"], input[type="file"]')) mark(); });
  }
  window.onbeforeunload = () => (cards.some((c) => c.isConnected && c.classList.contains('is-dirty')) ? true : undefined);

  function renderBar() {
    bar.replaceChildren(...tabs.map(([id, label, ic]) => {
      const st = status[id];
      const b = h('button', { type: 'button', role: 'tab', class: 'sys-tab' + (id === active && !search.value.trim() ? ' is-active' : ''), 'aria-selected': String(id === active), title: st ? st[1] : label },
        icon(ic), h('span', { text: label }), st ? h('i', { class: 'tab-dot ' + st[0], 'aria-hidden': 'true' }) : null,
        h('small', { class: 'tab-count', text: String(cards.filter((c) => tabOf.get(c) === id).length) }));
      b.addEventListener('click', () => { active = id; sessionStorage.setItem(KEY, id); search.value = ''; render(); window.scrollTo({ top: 0, behavior: 'smooth' }); });
      return b;
    }));
  }

  function render() {
    const q = search.value.trim().toLowerCase();
    renderBar();
    cards.forEach((c) => c.querySelectorAll('.is-match').forEach((n) => n.classList.remove('is-match')));
    for (const c of cards) c.querySelector('.sys-tab-tag')?.remove();
    let shown;
    if (q) {
      const words = q.split(/\s+/);
      shown = cards.filter((c) => {
        const text = (c.textContent + ' ' + [...c.querySelectorAll('input, textarea')].map((n) => n.placeholder || '').join(' ')).toLowerCase();
        return words.every((w) => text.includes(w));
      });
      for (const c of shown) {
        c.querySelectorAll('.field').forEach((f) => { if (words.some((w) => f.textContent.toLowerCase().includes(w))) f.classList.add('is-match'); });
        c.querySelector('.card-head > div')?.prepend(h('span', { class: 'badge sys-tab-tag', text: labelOf[tabOf.get(c)] }));
      }
      info.textContent = shown.length ? shown.length + ' bagian cocok' : '';
      jump.replaceChildren();
    } else {
      const order = (tabs.find((t) => t[0] === active) || [])[3] || [];
      const pos = (c) => { const i = order.indexOf(titleOf(c)); return i < 0 ? 99 : i; };
      shown = cards.filter((c) => tabOf.get(c) === active).sort((a, b) => pos(a) - pos(b));
      info.textContent = '';
      // Lompat cepat ke bagian di dalam tab.
      jump.replaceChildren(...(shown.length > 1 ? shown.map((c) => h('button', { type: 'button', class: 'chip', text: titleOf(c), onclick: () => c.scrollIntoView({ behavior: 'smooth', block: 'start' }) })) : []));
    }
    body.replaceChildren(...(shown.length ? shown : [empty]));
    bar.querySelector('.is-active')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  }
  let timer;
  search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(render, 120); });
  search.addEventListener('keydown', (e) => { if (e.key === 'Escape') { search.value = ''; render(); } });
  render();
  return h('div', { class: 'sys-shell' },
    h('div', { class: 'sys-nav' }, h('div', { class: 'sys-search' }, icon('magnifying-glass'), search, info), bar, jump),
    body);
}

/** Diagnosis IP asli: header proxy yang diterima server, kesimpulan, dan perbaikan sekali klik. */
function ipDiagnosis(ip, ctx) {
  const hd = ip.headers || {};
  const hasCf = Boolean(hd['CF-Connecting-IP']);
  const hasXff = Boolean(hd['X-Forwarded-For']);
  const viaCloudflare = Boolean(hd['CF-Ray'] || hd['CDN-Loop'] || hasCf);
  const save = async (values, msg) => { await api('admin_settings_save', { values }); toast(msg, 'success'); ctx.reload(); };
  const existing = (ctx.settings?.get?.('security.trusted_proxies') || '').trim();
  let verdict;
  if (ip.via === 'cf-connecting-ip' || ip.via === 'x-forwarded-for') {
    verdict = callout('success', 'circle-check', 'IP asli terbaca: ' + ip.ip, 'Diambil dari header ' + (ip.via === 'cf-connecting-ip' ? 'CF-Connecting-IP (Cloudflare)' : 'X-Forwarded-For') + '; koneksi datang dari proxy tepercaya ' + ip.remote + '. Tidak perlu tindakan.');
  } else if (ip.mode === 'none' && (hasCf || hasXff)) {
    verdict = h('div', { class: 'stack xs' }, callout('warning', 'triangle-exclamation', 'Header IP diterima, tetapi mode "Tanpa proxy" aktif', 'Server menerima ' + (hasCf ? 'CF-Connecting-IP' : 'X-Forwarded-For') + ' namun mengabaikannya, sehingga semua pengunjung tercatat sebagai ' + ip.remote + '.'),
      h('div', null, btn('Pakai mode Otomatis', { icon: 'wand-magic-sparkles', class: 'primary sm', onClick: () => save({ 'security.proxy_mode': 'auto' }, 'Mode IP: Otomatis.') })));
  } else if ((hasCf || hasXff) && !ip.trusted) {
    verdict = h('div', { class: 'stack xs' }, callout('warning', 'triangle-exclamation', 'Header IP ada, tetapi pengirimnya belum dipercaya', 'Koneksi datang dari ' + ip.remote + ' (bukan jaringan lokal atau IP Cloudflare). Bila itu server cloudflared/proxy milik Anda, percayai IP tersebut. Jangan lakukan ini bila Anda tidak mengenal IP itu.'),
      h('div', null, btn('Percayai ' + ip.remote, { icon: 'shield-halved', class: 'primary sm', onClick: () => save({ 'security.trusted_proxies': [existing, ip.remote].filter(Boolean).join('\n') }, ip.remote + ' ditambahkan sebagai proxy tepercaya.') })));
  } else if (viaCloudflare && !hasCf) {
    verdict = callout('danger', 'circle-xmark', 'Lewat Cloudflare, tetapi CF-Connecting-IP hilang', 'CF-Ray terlihat, jadi request melewati Cloudflare, namun header IP asli tidak sampai. Penyebab umum: (1) Cloudflare → domain → Rules → Settings → Managed Transforms → "Remove visitor IP headers" aktif; matikan. (2) Nginx/Apache menghapus header (cari "CF-Connecting-IP" di konfigurasi).');
  } else if (ip.private || ip.remote === '127.0.0.1' || ip.remote === '::1') {
    verdict = callout('warning', 'triangle-exclamation', 'Tidak ada header IP dari proxy', 'Koneksi datang dari ' + ip.remote + ' tanpa CF-Ray maupun CF-Connecting-IP. Kemungkinan halaman ini dibuka tidak lewat domain Cloudflare (mis. lewat IP server atau localhost). Buka dashboard lewat domain publik Anda lalu tekan Periksa ulang. Bila tetap begini, periksa apakah web server meneruskan header ke PHP.');
  } else if (ip.cloudflare_edge) {
    verdict = callout('warning', 'triangle-exclamation', 'Koneksi dari IP Cloudflare tanpa header IP', 'Cloudflare biasanya selalu mengirim CF-Connecting-IP. Periksa Managed Transforms "Remove visitor IP headers" di Cloudflare.');
  } else {
    verdict = callout('success', 'circle-check', 'Server diakses langsung: ' + ip.ip, 'Tidak ada proxy di depan server; IP koneksi adalah IP pengunjung. Tidak perlu tindakan.');
  }
  const rows = Object.entries(hd).map(([k, v]) => ({ k, v }));
  return h('div', { class: 'stack' }, verdict,
    h('details', { class: 'usage-table', open: ip.via === 'remote' ? true : undefined }, h('summary', { text: 'Detail yang diterima server' }),
      table([
        { label: 'Data', render: (r) => h('code', { class: 'mono', text: r.k }) },
        { label: 'Nilai', render: (r) => r.v ? h('code', { class: 'mono', text: r.v }) : h('small', { class: 'muted', text: 'tidak ada' }) },
      ], [{ k: 'IP koneksi (REMOTE_ADDR)', v: ip.remote + (ip.cloudflare_edge ? ' · IP Cloudflare' : ip.trusted ? ' · proxy tepercaya' : ' · bukan proxy') },
        { k: 'Mode', v: ip.mode }, { k: 'IP yang dipakai aplikasi', v: ip.ip + ' (dari ' + ip.via + ')' }, ...rows])),
    h('div', null, btn('Periksa ulang', { icon: 'rotate', class: 'sm ghost', onClick: () => ctx.reload() })));
}

/* ---------- skill AI */
async function adminSkills(ctx) {
  const data = await api('admin_skill_list');
  const capLabel = { chat: 'Chat', image: 'Gambar', research: 'Riset web' };
  const warnings = [];
  if (!data.research_live) warnings.push(callout('warning', 'magnifying-glass-chart', 'Riset web belum aktif', 'Atur mesin pencari di Pengaturan sistem agar skill Riset memakai sumber terkini.'));
  if (!data.image_model) warnings.push(callout('warning', 'image', 'Model gambar belum diatur', 'Skill Gambar membutuhkan "Model gambar" di Pengaturan sistem.'));
  const addBtn = btn('Skill baru', { icon: 'plus', class: 'primary sm', onClick: () => skillDialog(null, data, ctx) });
  return [
    ...warnings,
    card('Daftar skill', 'Skill aktif dipilih otomatis dari isi pesan pengguna berdasarkan kata kunci pemicu, dan tampil di landing page.', table([
      { label: 'Skill', render: (s) => h('div', { class: 'row' }, icon(s.icon || 'wand-magic-sparkles'), h('div', { class: 'stack xs' }, h('strong', { text: s.name }), h('small', { class: 'muted', text: s.code }))) },
      { label: 'Kapabilitas', render: (s) => badge(capLabel[s.capability] || s.capability, s.capability === 'chat' ? '' : 'accent', true) },
      { label: 'Format default', render: (s) => s.default_format ? h('code', { class: 'mono', text: s.default_format.toUpperCase() }) : '—' },
      { label: 'Fitur paket', render: (s) => s.plan_feature ? h('code', { class: 'mono', text: s.plan_feature }) : '—' },
      { label: 'Dipakai bulan ini', num: true, render: (s) => fmtNum(s.used_month) },
      { label: 'Aktif', render: (s) => switchEl(Number(s.active), async (on) => {
        await api('admin_skill_save', { id: s.id, name: s.name, icon: s.icon, description: s.description, system_prompt: s.system_prompt, placeholder: s.placeholder || '', keywords: s.keywords || '', default_format: s.default_format || '', active: on });
        toast('Skill ' + s.name + (on ? ' diaktifkan.' : ' dinonaktifkan.'), 'success');
      }, null, { ariaLabel: 'Aktifkan ' + s.name }) },
      { label: '', render: (s) => btn('Ubah', { icon: 'pen', class: 'sm ghost', onClick: () => skillDialog(s, data, ctx) }) },
    ], data.skills), addBtn),
  ];
}

function skillDialog(skill, data, ctx) {
  const name = input('text', { value: skill?.name || '', maxLength: 80, required: true });
  const code = input('text', { value: skill?.code || '', maxLength: 40, placeholder: 'mis. legal-draft', disabled: Boolean(skill) });
  const iconInput = input('text', { value: skill?.icon || 'wand-magic-sparkles', maxLength: 40 });
  const desc = input('text', { value: skill?.description || '', maxLength: 255 });
  const placeholder = input('text', { value: skill?.placeholder || '', maxLength: 160 });
  const keywords = h('textarea', { class: 'settings-textarea', rows: 3, maxLength: 600, placeholder: 'presentasi, slide, powerpoint, pptx' });
  keywords.value = skill?.keywords || '';
  const allowed = skill ? String(skill.allowed_formats || '').split(',').filter(Boolean) : data.formats;
  const fmt = selectEl([['', 'Tanpa (chat)'], ...data.formats.filter((f) => !skill || !allowed.length || allowed.includes(f)).map((f) => [f, f.toUpperCase()])], skill?.default_format || '');
  const prompt = h('textarea', { class: 'code-input', rows: 10, maxLength: 8000, required: true });
  prompt.value = skill?.system_prompt || '';
  const active = switchEl(skill ? Number(skill.active) : true, null, 'Aktif');
  const isDefault = skill && ['ui-frontend', 'ppt', 'office', 'research', 'image', 'backend', 'file'].includes(skill.code);
  openModal({
    title: skill ? 'Ubah skill · ' + skill.name : 'Skill baru', icon: 'wand-magic-sparkles', wide: true,
    body: h('div', { class: 'stack' },
      h('div', { class: 'settings-grid' }, field('Nama', name), field('Kode', code, skill ? 'Kode tidak dapat diubah.' : 'Huruf kecil, angka, tanda minus.'),
        field('Ikon (Font Awesome solid)', iconInput, 'mis. palette, server, file-word'), field('Format default', fmt),
        (() => { const f = field('Deskripsi', desc); f.classList.add('span-2'); return f; })(),
        (() => { const f = field('Placeholder kolom pesan', placeholder); f.classList.add('span-2'); return f; })(),
        (() => { const f = field('Kata kunci pemicu otomatis', keywords, 'Pisahkan dengan koma. Skill dipilih otomatis bila pesan pengguna memuat salah satu frasa ini (tanpa membedakan huruf besar/kecil, mengenali imbuhan seperti "buatkan").'); f.classList.add('span-2'); return f; })()),
      field(skill?.capability === 'image' ? 'Gaya tambahan untuk prompt gambar' : 'Instruksi sistem', prompt, 'Ditambahkan ke instruksi sistem setiap percakapan dengan skill ini.'),
      active),
    actions: [
      isDefault ? { label: 'Kembalikan bawaan', icon: 'rotate-left', class: 'ghost', onClick: async () => {
        if (!await confirmDialog({ title: 'Kembalikan ke bawaan?', text: 'Nama, deskripsi, instruksi, format, dan kata kunci skill dikembalikan ke nilai awal.', confirmLabel: 'Kembalikan' })) return false;
        await api('admin_skill_save', { id: skill.id, reset: true });
        toast('Skill dikembalikan ke bawaan.', 'success');
        ctx.reload();
      } } : null,
      { label: 'Batal' },
      { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
        await api('admin_skill_save', { id: skill?.id || 0, code: code.value.trim(), name: name.value.trim(), icon: iconInput.value.trim(), description: desc.value.trim(),
          placeholder: placeholder.value.trim(), keywords: keywords.value.trim(), default_format: fmt.value, system_prompt: prompt.value.trim(), active: active.input.checked });
        toast('Skill disimpan.', 'success');
        ctx.reload();
      } },
    ].filter(Boolean),
  });
}

/* ---------- operasi produksi (dipakai di halaman Audit & operasi) */
function opsPanel(ctx) {
  const out = h('div', { class: 'stack' });
  const withProvider = switchEl(false, null, 'Sertakan panggilan provider AI (memakai token)');
  const actions = h('div', { class: 'form-actions' },
    btn('Buat backup', { icon: 'database', onClick: async () => {
      const result = await api('admin_backup_create');
      toast('Backup ' + result.backup.id + ' dibuat (' + fmtBytes(Number(result.backup.size)) + ', ' + result.backup.engine + ').', 'success');
      ctx.reload();
    } }),
    btn('Uji restore', { icon: 'rotate', onClick: async () => {
      const result = await api('admin_restore_test');
      out.replaceChildren(callout(result.ok ? 'success' : 'danger', result.ok ? 'circle-check' : 'circle-xmark', 'Uji restore ' + (result.ok ? 'berhasil' : 'gagal') + ' · ' + result.backup_id,
        (result.mode === 'import' ? 'Diimpor ke database uji "' + (result.database || '') + '"' : 'Verifikasi struktur (atur chatai.restoreTestDatabase untuk impor penuh)') + (result.note ? ' · ' + result.note : '')));
      if (result.ok) toast('Uji restore berhasil.', 'success');
    } }),
    btn('Jalankan verifikasi', { icon: 'list-check', class: 'primary', onClick: async () => {
      out.replaceChildren(skeletonRows(4));
      const result = await api('admin_verify', { provider: withProvider.input.checked });
      out.replaceChildren(
        callout(result.ok ? (result.warnings ? 'warning' : 'success') : 'danger', result.ok ? 'list-check' : 'circle-xmark',
          result.ok ? 'Verifikasi lulus' + (result.warnings ? ' dengan ' + result.warnings + ' peringatan' : '') : result.failed + ' pemeriksaan gagal', 'Dijalankan ' + fmtDate(result.ran_at)),
        checkList(result.checks));
    } }));
  return card('Verifikasi & pemulihan', 'Self-test end-to-end (DB, storage, OCR, PDF, keamanan lampiran, semua format dokumen, migrasi, cron, backup, email, PWA, HTTPS, SSRF) serta backup & uji restore.',
    h('div', { class: 'stack' }, withProvider, actions, out));
}

function sparkline(series, key) {
  const values = (series || []).map((p) => Number(p[key]) || 0);
  const max = Math.max(1, ...values);
  return h('div', { class: 'spark' }, values.map((v) => { const bar = h('i'); bar.style.height = Math.max(4, v / max * 100) + '%'; bar.title = fmtNum(v); return bar; }));
}

async function metricsCard() {
  const m = await api('admin_metrics', { minutes: 60 }).catch(() => null);
  if (!m) return null;
  return card('Metrics 60 menit', 'Request API, error, latensi, dan panggilan provider.', h('div', { class: 'stack' },
    h('div', { class: 'kpis' },
      kpi('Request', fmtNum(m.requests), m.errors_4xx + ' error 4xx', 'arrow-right-arrow-left'),
      kpi('Error rate 5xx', m.error_rate + '%', m.errors_5xx + ' error', 'triangle-exclamation', m.error_rate >= 5 ? 'amber' : 'green'),
      kpi('Latensi rata-rata', fmtNum(m.avg_ms) + ' ms', 'maks ' + fmtNum(m.max_ms) + ' ms · ' + m.slow + ' lambat', 'gauge', 'blue'),
      kpi('Provider AI', fmtNum(m.provider.calls) + ' panggilan', m.provider.errors + ' gagal · ' + fmtNum(m.provider.avg_ms) + ' ms', 'server', m.provider.errors ? 'amber' : '')),
    (m.series || []).length ? sparkline(m.series, 'n') : null,
    (m.top || []).length ? table([
      { label: 'Aksi', render: (r) => h('code', { class: 'mono', text: r.action }) },
      { label: 'Request', num: true, render: (r) => fmtNum(r.requests ?? r.n) },
      { label: 'Rata-rata', num: true, render: (r) => fmtNum(r.avg_ms) + ' ms' },
      { label: 'Error', num: true, render: (r) => fmtNum(r.errors ?? 0) },
    ], m.top.slice(0, 8)) : null));
}

/** Papan kesiapan dari server (admin_readiness); null bila endpoint tidak ada. */
async function serverReadiness() {
  const r = await api('admin_readiness').catch(() => null);
  if (!r || !Array.isArray(r.columns)) return null;
  const meter = h('div', { class: 'meter lg' }, h('i'));
  meter.firstChild.style.width = r.score + '%';
  return card('Kesiapan produksi', 'Dihitung langsung dari kondisi server · ' + fmtDate(r.computed_at),
    h('div', { class: 'stack lg' },
      h('div', { class: 'progress-ring' }, h('strong', { text: r.score + '%' }), h('div', { class: 'spacer stack' }, meter, h('div', { class: 'legend' },
        h('span', null, icon('circle-check'), ' Tersedia'), h('span', null, icon('circle-half-stroke'), ' Sebagian'), h('span', null, icon('circle'), ' Belum')))),
      h('div', { class: 'readiness' }, r.columns.map((col) => h('div', { class: 'ready-col' }, h('h3', null, icon(col.icon || 'list'), col.title),
        h('ul', { class: 'ready-list' }, col.items.map((i) => {
          const li = h('li', { class: i.status + (i.route ? ' readiness-item is-link' : '') }, icon(i.status === 'done' ? 'circle-check' : i.status === 'partial' ? 'circle-half-stroke' : 'circle'),
            h('div', null, i.label, i.note ? h('small', { text: i.note }) : null));
          if (i.route) { li.tabIndex = 0; li.setAttribute('role', 'link'); li.addEventListener('click', () => navigate(i.route)); li.addEventListener('keydown', (e) => { if (e.key === 'Enter') navigate(i.route); }); }
          return li;
        })))))));
}
/* ================================================================
 * Pembayaran manual: QRIS (DANA/merchant, nominal otomatis) dan transfer bank.
 * Pelanggan: dialog bayar + unggah bukti. Admin: verifikasi bukti → paket aktif.
 * ================================================================ */

async function uploadForm(action, fields, fileField, file) {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) data.append(key, value);
  data.append(fileField, file, file.name);
  const response = await fetch('?action=' + action, {
    method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': state.csrf }, body: data,
  });
  const result = await parseApiResponse(response);
  if (result && typeof result.csrf === 'string' && result.csrf) state.csrf = result.csrf;
  return result;
}

/** Label pesanan: paket langganan, paket token, atau top up saldo API. */
function orderLabel(r) {
  if (r.kind === 'topup') return 'Top up saldo API';
  if (r.kind === 'tokens') return (r.pack?.name || r.pack || 'Paket token') + ' · ' + fmtCompact(r.tokens) + ' token';
  return (r.plan?.name || r.plan || 'Paket') + ' · ' + (r.months || 1) + ' bulan';
}

/** Unduh kwitansi PDF invoice lunas (admin = dari dashboard). */
async function downloadReceipt(number, admin = false) {
  const response = await apiBlob(admin ? 'admin_payment_receipt' : 'billing_receipt', { invoice_number: number });
  downloadBlob(await response.blob(), 'kwitansi-' + number + '.pdf');
}
function receiptBtn(number, admin = false) {
  return btn('Kwitansi', { icon: 'file-pdf', class: 'sm ghost', onClick: () => downloadReceipt(number, admin) });
}
/** Label pesanan + baris voucher kecil. */
function orderCell(r) {
  return h('div', { class: 'stack xs' }, h('span', { text: orderLabel(r) }),
    r.voucher || Number(r.discount_minor) > 0 ? h('small', { class: 'muted voucher-note' }, icon('ticket'), ' ' + (r.voucher || 'Voucher') + ' · hemat ' + fmtMoney(Number(r.discount_minor) || 0, r.currency)) : null);
}

const PAY_STATE = {
  awaiting_payment: ['Menunggu pembayaran', 'info'],
  review: ['Bukti sedang diverifikasi', 'warning'],
  paid: ['Lunas', 'success'],
  refunded: ['Direfund', 'warning'],
  closed: ['Dibatalkan / kedaluwarsa', ''],
};

function payMethodLabel(m) {
  return { qris: 'QRIS', qris_dana: 'QRIS DANA (otomatis)', transfer: 'Transfer' }[m] || m;
}

function invoiceState(r) {
  if (r.status === 'paid') return 'paid';
  if (r.status === 'refunded') return 'refunded';
  if (r.status !== 'open') return 'closed';
  return r.proof_uploaded_at ? 'review' : 'awaiting_payment';
}

/** Dialog pembayaran manual untuk satu invoice. onChange dipanggil setelah bukti terkirim / invoice dibatalkan. */
function paymentDialog(inv, onChange) {
  const urls = [];
  let method = inv.qris ? 'qris' : 'transfer';
  const amountText = String(inv.amount_minor);
  const [stateLabel, stateTone] = PAY_STATE[inv.state] || [inv.state, ''];

  const amount = h('div', { class: 'pay-amount' },
    h('small', { text: 'Total bayar' }),
    h('div', { class: 'pay-amount-row' },
      h('strong', { text: fmtMoney(inv.amount_minor, inv.currency) }),
      btn('Salin nominal', { icon: 'copy', class: 'sm ghost', onClick: () => copyText(amountText, 'Nominal ' + amountText + ' disalin.') })),
    inv.discount_minor ? h('small', { class: 'muted voucher-note' }, icon('ticket'), ' Harga ' + fmtMoney(inv.subtotal_minor, inv.currency) + ' − voucher ' + (inv.voucher || '') + ' ' + fmtMoney(inv.discount_minor, inv.currency)) : null,
    inv.unique_code ? h('small', { class: 'muted', text: 'Termasuk kode unik ' + fmtMoney(inv.unique_code, inv.currency) + ' — bayar tepat sampai 3 digit terakhir agar cepat terverifikasi.' }) : null,
    h('div', { class: 'row wrap' }, badge(stateLabel, stateTone), inv.kind !== 'subscription' || inv.plan ? badge(orderLabel(inv), 'accent', true) : null,
      inv.state === 'awaiting_payment' ? h('small', { class: 'muted', text: 'Bayar sebelum ' + fmtDate(inv.due_at) }) : null));

  const notes = [];
  if (inv.state === 'review') notes.push(callout('info', 'hourglass-half', 'Bukti bayar sedang diverifikasi', inv.kind === 'topup' ? 'Admin akan memeriksa pembayaran Anda. Saldo API bertambah otomatis setelah dikonfirmasi.' : inv.kind === 'tokens' ? 'Admin akan memeriksa pembayaran Anda. Token masuk otomatis setelah dikonfirmasi.' : 'Admin akan memeriksa pembayaran Anda. Paket aktif otomatis setelah dikonfirmasi.'));
  if (inv.state === 'paid') notes.push(callout('success', 'circle-check', 'Pembayaran diterima', inv.kind === 'topup' ? 'Terima kasih! Saldo API sudah ditambahkan.' : inv.kind === 'tokens' ? 'Terima kasih! ' + fmtNum(inv.tokens) + ' token sudah ditambahkan ke workspace.' : 'Terima kasih! Paket workspace sudah aktif.'));
  if (inv.state === 'closed') notes.push(callout('warning', 'ban', 'Invoice tidak aktif', 'Invoice ini dibatalkan atau kedaluwarsa. Pilih paket lagi untuk membuat invoice baru.'));
  if (inv.state === 'awaiting_payment' && inv.review_note) notes.push(callout('danger', 'triangle-exclamation', 'Bukti sebelumnya ditolak', inv.review_note));

  /* --- QRIS */
  const qrImg = h('img', { class: 'qris-img', alt: 'Kode QRIS untuk ' + fmtMoney(inv.amount_minor, inv.currency), width: 260, height: 260 });
  const qrBox = h('div', { class: 'qris-box' }, h('div', { class: 'qris-frame' }, qrImg, h('span', { class: 'qris-loading', text: 'Memuat QRIS…' })));
  let qrBlob = null;
  const auto = !!inv.qris?.auto;
  const qrUntil = h('small', { class: 'muted' });
  let poll = null;
  const qrPane = inv.qris ? h('div', { class: 'pay-pane' },
    qrBox,
    h('div', { class: 'stack sm' },
      h('strong', { text: inv.qris.merchant || 'QRIS' }),
      auto ? badge('Terverifikasi otomatis', 'success') : null,
      h('ol', { class: 'pay-steps' },
        h('li', { text: 'Buka DANA, GoPay, OVO, ShopeePay, atau m-banking.' }),
        h('li', { text: 'Pilih Scan / Bayar QRIS, lalu pindai kode ini.' }),
        h('li', { text: 'Nominal sudah terisi otomatis — periksa lalu bayar.' }),
        auto ? h('li', { text: 'Selesai. Halaman ini otomatis berubah menjadi Lunas — tidak perlu unggah bukti.' }) : h('li', { text: 'Simpan tangkapan layar bukti bayar dan unggah di bawah.' })),
      auto ? qrUntil : null,
      h('div', { class: 'row wrap' },
        btn('Unduh QRIS', { icon: 'download', class: 'sm ghost', onClick: () => { if (qrBlob) downloadBlob(qrBlob, 'qris-' + inv.invoice_number + '.png'); } }),
        auto ? btn('Saya sudah bayar', { icon: 'rotate', class: 'sm ghost', onClick: () => checkPaid(true) }) : null))) : null;
  let loadingQr = false;
  function loadQr() {
    if (loadingQr) return;
    loadingQr = true;
    qrBox.classList.remove('is-ready');
    apiBlob('billing_qris', { invoice_number: inv.invoice_number }).then((r) => r.blob()).then((blob) => {
      qrBlob = blob;
      const url = URL.createObjectURL(blob);
      urls.push(url);
      qrImg.src = url;
      qrBox.classList.add('is-ready');
      if (auto) checkPaid(false);
    }).catch((error) => {
      if (/lunas/i.test(error.message)) { checkPaid(true); return; }
      qrBox.replaceChildren(callout('danger', 'circle-exclamation', 'QRIS gagal dimuat', error.message));
    }).finally(() => { loadingQr = false; });
  }
  /** QRIS DANA: cek status berkala sampai lunas; QR yang kedaluwarsa dimuat ulang. */
  let checking = false;
  async function checkPaid(manual) {
    if (checking) return;
    checking = true;
    try {
      const { invoice } = await api('billing_invoice', { invoice_number: inv.invoice_number });
      if (invoice.state === 'paid') {
        clearInterval(poll);
        toast('Pembayaran QRIS diterima. Terima kasih!', 'success');
        modal.close();
        onChange?.(invoice);
        paymentDialog(invoice, onChange);
        return;
      }
      if (invoice.state !== 'awaiting_payment') { clearInterval(poll); modal.close(); onChange?.(invoice); return; }
      const until = invoice.qris?.valid_until;
      if (until) qrUntil.textContent = 'Kode QR berlaku hingga ' + fmtDate(until);
      if (until && Date.parse(until.replace(' ', 'T') + 'Z') < Date.now() + 30000) loadQr();
      if (manual) toast('Pembayaran belum diterima. Jika sudah bayar, tunggu sebentar lalu coba lagi.', 'info');
    } catch (error) {
      if (manual) toast(error.message, 'danger');
    } finally { checking = false; }
  }
  if (qrPane && inv.state === 'awaiting_payment') {
    loadQr();
    if (auto) poll = setInterval(() => { if (!document.hidden) checkPaid(false); }, 5000);
  } else if (qrPane) qrBox.replaceChildren(h('p', { class: 'muted', text: 'QRIS hanya ditampilkan untuk invoice yang belum dibayar.' }));

  /* --- transfer bank */
  const bankPane = inv.banks?.length ? h('div', { class: 'pay-pane bank-list' }, inv.banks.map((b) => h('div', { class: 'bank-row' },
    h('div', { class: 'bank-logo', 'aria-hidden': 'true' }, icon('building-columns')),
    h('div', { class: 'stack xs' }, h('strong', { text: b.bank }), h('code', { class: 'mono', text: b.number }), b.name ? h('small', { class: 'muted', text: 'a.n. ' + b.name }) : null),
    btn('Salin', { icon: 'copy', class: 'sm ghost', onClick: () => copyText(b.number.replace(/\s+/g, ''), 'Nomor rekening ' + b.bank + ' disalin.') })))) : null;

  const panes = h('div', { class: 'pay-panes' });
  const seg = h('div', { class: 'seg', role: 'tablist' });
  function show(which) {
    method = which;
    panes.replaceChildren(which === 'qris' ? qrPane : bankPane);
    seg.replaceChildren(...[['qris', 'QRIS', qrPane], ['transfer', 'Transfer bank', bankPane]].filter(([, , pane]) => pane).map(([key, label]) =>
      h('button', { type: 'button', role: 'tab', 'aria-selected': String(method === key), class: method === key ? 'is-active' : '', onclick: () => { show(key); if (methodSel) methodSel.value = key; } }, label)));
  }

  /* --- unggah bukti */
  let methodSel = null;
  let uploadCard = null;
  const proofMethods = [...(qrPane && !auto ? [['qris', 'QRIS']] : []), ...(bankPane ? [['transfer', 'Transfer bank']] : [])];
  if (inv.state === 'awaiting_payment' && proofMethods.length) {
    methodSel = selectEl(proofMethods, proofMethods.some(([k]) => k === method) ? method : proofMethods[0][0]);
    const fileInp = input('file', { accept: 'image/jpeg,image/png,image/webp,application/pdf', 'aria-label': 'File bukti bayar' });
    const note = input('text', { maxLength: 255, placeholder: 'mis. dibayar dari DANA a.n. Budi' });
    const send = btn('Kirim bukti bayar', { icon: 'paper-plane', class: 'primary', onClick: async () => {
      const file = fileInp.files?.[0];
      if (!file) { toast('Pilih file bukti bayar terlebih dahulu.', 'warning'); return; }
      if (file.size > 5 * 1024 * 1024) { toast('Ukuran maksimal 5 MB.', 'warning'); return; }
      const result = await uploadForm('billing_proof_upload', { invoice_number: inv.invoice_number, method: methodSel.value, note: note.value.trim() }, 'proof', file);
      toast('Bukti bayar terkirim. Kami akan memverifikasi secepatnya.', 'success');
      modal.close();
      onChange?.(result.invoice);
    } });
    uploadCard = h('div', { class: 'pay-upload stack' },
      h('h3', { text: auto ? 'Sudah transfer bank? Unggah bukti' : 'Sudah bayar? Unggah bukti' }),
      h('div', { class: 'settings-grid' }, field('Metode', methodSel), field('Catatan (opsional)', note), h('div', { class: 'span-2' }, field('Bukti bayar (JPG/PNG/PDF, maks. 5 MB)', fileInp))),
      h('div', { class: 'form-actions' }, send));
  }

  if (qrPane || bankPane) show(method);
  const body = h('div', { class: 'stack' },
    amount, ...notes,
    inv.state === 'awaiting_payment' && (qrPane || bankPane) ? h('div', { class: 'stack' }, qrPane && bankPane ? seg : null, panes) : null,
    inv.state === 'awaiting_payment' && !qrPane && !bankPane ? callout('warning', 'circle-exclamation', 'Metode pembayaran belum diatur', 'Hubungi admin.') : null,
    inv.instructions ? h('p', { class: 'pay-instructions', text: inv.instructions }) : null,
    uploadCard);

  const actions = [];
  if (inv.state === 'awaiting_payment') actions.push({ label: 'Batalkan invoice', class: 'ghost danger-text', onClick: async () => {
    if (!(await confirmDialog({ title: 'Batalkan invoice?', text: 'Invoice ' + inv.invoice_number + ' tidak dapat dipakai lagi. Anda bisa membuat invoice baru kapan saja.', confirmLabel: 'Batalkan invoice', danger: true }))) return false;
    await api('billing_invoice_cancel', { invoice_number: inv.invoice_number });
    toast('Invoice dibatalkan.', 'success');
    onChange?.(null);
    return true;
  } });
  if (inv.state === 'paid') actions.push({ label: 'Unduh kwitansi', icon: 'file-pdf', onClick: async () => { await downloadReceipt(inv.invoice_number); return false; } });
  actions.push({ label: 'Tutup', class: 'ghost' });
  const modal = openModal({
    title: 'Invoice ' + inv.invoice_number, desc: 'Bayar via QRIS (DANA & e-wallet lain) atau transfer bank.', icon: 'qrcode', wide: true, body, actions,
    onClose: () => { clearInterval(poll); urls.forEach((url) => URL.revokeObjectURL(url)); },
  });
  return modal;
}

async function openInvoice(number, onChange) {
  const { invoice } = await api('billing_invoice', { invoice_number: number });
  paymentDialog(invoice, onChange);
}

/* ---------- admin: verifikasi pembayaran */
async function adminPayments(ctx) {
  let filter = 'review';
  const holder = h('div', { class: 'stack' });
  const seg = h('div', { class: 'seg' });
  const labels = [['review', 'Perlu verifikasi'], ['open', 'Belum bayar'], ['paid', 'Lunas · refund'], ['refunded', 'Direfund'], ['all', 'Semua manual']];
  let data = await api('admin_payment_list', { filter });

  async function load() {
    data = await api('admin_payment_list', { filter });
    render();
  }
  async function viewProof(r) {
    const blob = await (await apiBlob('admin_payment_proof', { id: r.id })).blob();
    const url = URL.createObjectURL(blob);
    const pdf = blob.type === 'application/pdf';
    openModal({
      title: 'Bukti bayar ' + r.invoice_number, desc: (r.customer || '') + ' · ' + fmtMoney(r.amount_minor, r.currency) + (r.pay_method ? ' · ' + payMethodLabel(r.pay_method) : ''),
      icon: 'receipt', wide: true,
      body: h('div', { class: 'stack' },
        r.payer_note ? callout('info', 'comment', 'Catatan pelanggan', r.payer_note) : null,
        pdf ? h('iframe', { class: 'proof-frame', src: url, title: 'Bukti bayar PDF' }) : h('img', { class: 'proof-img', src: url, alt: 'Bukti bayar ' + r.invoice_number })),
      actions: [
        { label: 'Unduh', icon: 'download', class: 'ghost', onClick: () => { downloadBlob(blob, 'bukti-' + r.invoice_number + (pdf ? '.pdf' : '.jpg')); return false; } },
        { label: 'Tutup', class: 'ghost' },
      ],
      onClose: () => URL.revokeObjectURL(url),
    });
  }
  async function confirmPay(r) {
    const ok = await confirmDialog({
      title: 'Konfirmasi pembayaran?', iconName: 'circle-check',
      text: 'Pastikan dana ' + fmtMoney(r.amount_minor, r.currency) + ' sudah masuk (cek mutasi DANA/rekening). ' + (r.kind === 'topup' ? 'Saldo API ' + r.workspace + ' bertambah ' + fmtMoney(r.amount_minor, r.currency) + '.' : r.kind === 'tokens' ? fmtNum(r.tokens) + ' token (' + (r.pack || 'paket token') + ') untuk ' + r.workspace + ' akan langsung ditambahkan.' : 'Paket ' + (r.plan || '') + ' ' + r.months + ' bulan untuk ' + r.workspace + ' akan langsung aktif.'),
      confirmLabel: 'Ya, sudah diterima',
    });
    if (!ok) return;
    const result = await api('admin_payment_confirm', { id: r.id });
    toast(result.current_period_end ? 'Pembayaran dikonfirmasi. Paket aktif hingga ' + fmtDate(result.current_period_end, false) + '.'
      : result.tokens_balance !== null && result.tokens_balance !== undefined ? 'Pembayaran dikonfirmasi. Saldo token tambahan workspace sekarang ' + fmtNum(result.tokens_balance) + ' token.'
        : 'Pembayaran dikonfirmasi. Saldo API sekarang ' + fmtMicros(result.balance_micros) + '.', 'success');
    await load();
  }
  async function rejectPay(r) {
    const reason = await promptDialog({ title: 'Tolak bukti bayar', label: 'Alasan (dikirim ke pelanggan)', placeholder: 'mis. Nominal tidak sesuai / bukti tidak terbaca', confirmLabel: 'Tolak bukti', maxLength: 255 });
    if (!reason) return;
    await api('admin_payment_reject', { id: r.id, reason });
    toast('Bukti ditolak. Pelanggan dapat mengunggah ulang.', 'success');
    await load();
  }

  function render() {
    seg.replaceChildren(...labels.map(([value, label]) => h('button', { type: 'button', class: filter === value ? 'is-active' : '', onclick: () => { filter = value; load().catch(reportError); } },
      label + (value === 'review' && data.awaiting_review ? ' (' + data.awaiting_review + ')' : ''))));
    if (!data.invoices.length) {
      holder.replaceChildren(emptyState('receipt', filter === 'review' ? 'Tidak ada bukti bayar yang menunggu' : 'Belum ada invoice', filter === 'review' ? 'Bukti bayar baru dari pelanggan akan muncul di sini.' : null));
      return;
    }
    holder.replaceChildren(table([
      { label: 'Invoice', render: (r) => h('div', { class: 'stack xs' }, h('code', { class: 'mono', text: r.invoice_number }), h('small', { class: 'muted', text: r.customer || '—' })) },
      { label: 'Workspace · paket', render: (r) => h('div', { class: 'stack xs' }, h('strong', { text: r.workspace }), h('small', { class: 'muted', text: orderLabel(r) }), r.voucher ? h('small', { class: 'muted voucher-note' }, icon('ticket'), ' ' + r.voucher + ' · −' + fmtMoney(r.discount_minor || 0)) : null) },
      { label: 'Jumlah', num: true, render: (r) => h('div', { class: 'stack xs' }, h('strong', { text: fmtMoney(r.amount_minor, r.currency) }), r.unique_code ? h('small', { class: 'muted', text: 'kode unik ' + r.unique_code }) : null) },
      { label: 'Metode', render: (r) => r.pay_method ? badge(payMethodLabel(r.pay_method), r.pay_method === 'qris_dana' ? 'success' : 'accent', true) : '—' },
      { label: 'Status', render: (r) => { const [label, tone] = PAY_STATE[invoiceState(r)]; return h('div', { class: 'stack xs' }, badge(label, tone), r.status === 'refunded' ? h('small', { class: 'muted', text: fmtMoney(r.refund_minor || 0) + ' · ' + (r.refund_note || '') }) : r.gateway && r.gateway !== 'manual' ? h('small', { class: 'muted', text: r.gateway }) : r.proof_uploaded_at ? h('small', { class: 'muted', text: 'bukti ' + relTime(r.proof_uploaded_at) }) : r.review_note ? h('small', { class: 'muted', text: 'ditolak: ' + r.review_note }) : null); } },
      { label: '', render: (r) => h('div', { class: 'row end' },
        r.proof_mime ? btn('Bukti', { icon: 'eye', class: 'sm ghost', onClick: () => viewProof(r) }) : null,
        invoiceState(r) === 'review' ? btn('Tolak', { icon: 'xmark', class: 'sm ghost', onClick: () => rejectPay(r) }) : null,
        r.status === 'open' ? btn('Konfirmasi', { icon: 'check', class: 'sm primary', onClick: () => confirmPay(r) }) : null,
        r.status === 'paid' ? btn('Refund', { icon: 'rotate-left', class: 'sm ghost', onClick: () => refundDialog(r, load) }) : null,
        ['paid', 'refunded'].includes(r.status) ? receiptBtn(r.invoice_number, true) : null) },
    ], data.invoices));
  }
  render();
  return [
    !data.configured ? callout('warning', 'qrcode', 'Pembayaran manual belum aktif', 'Isi QRIS DANA dan/atau rekening bank di Pengaturan sistem → Pembayaran, dan pilih metode "Manual".') : null,
    callout('info', 'circle-info', 'Cara verifikasi', 'Cocokkan nominal (termasuk kode unik) dengan mutasi DANA Bisnis / rekening bank Anda, lalu klik Konfirmasi. "Belum bayar" juga dapat dikonfirmasi bila dana masuk tanpa bukti.'),
    card('Invoice pembayaran manual', 'Bukti bayar disimpan privat dan hanya dapat dilihat admin.', h('div', { class: 'stack' }, h('div', { class: 'toolbar' }, seg, h('div', { class: 'spacer' }), btn('Muat ulang', { icon: 'rotate', class: 'sm ghost', onClick: load })), holder)),
  ].filter(Boolean);
}
/* ---------------------------------------------------------------- layanan API (/v1) */

const API_KEY_STATUS = { active: ['Aktif', 'success'], revoked: ['Dicabut', ''], expired: ['Kedaluwarsa', 'warning'] };

async function showApiPage() {
  const body = pageShell('API & developer', 'Kembali ke chat', '/');
  body.dataset.apiPage = '1';
  await renderApiPage(body);
}

function rerenderApiPage() {
  const container = document.querySelector('[data-api-page]');
  if (container) renderApiPage(container).catch(reportError);
}

function apiUsageText(k, credit = false) {
  return fmtNum(k.requests_month) + ' request · ' + fmtNum(k.tokens_month) + ' token' + (credit ? ' · ' + fmtMicros(k.cost_month_micros) : '');
}

const LEDGER_KIND = { topup: ['Top up', 'success'], adjustment: ['Penyesuaian', 'info'], refund: ['Refund', 'warning'] };

function topupDialog(bill) {
  const presets = [25000, 50000, 100000, 250000, 500000, 1000000].filter((v) => v >= bill.topup_min && v <= bill.topup_max);
  const amount = input('number', { min: bill.topup_min, max: bill.topup_max, step: 1000, value: String(presets[2] || presets[0] || bill.topup_min), required: true, 'aria-label': 'Nominal top up' });
  const chips = h('div', { class: 'chip-list' }, presets.map((v) => h('button', { type: 'button', class: 'chip', onclick: () => { amount.value = String(v); amount.focus(); } }, fmtMoney(v))));
  openModal({
    title: 'Top up saldo API', icon: 'wallet',
    desc: 'Saldo dipakai untuk membayar token API sesuai harga per model. Bayar dengan QRIS atau transfer; saldo masuk setelah pembayaran diverifikasi.',
    body: [chips, field('Nominal (Rp)', amount, 'Minimal ' + fmtMoney(bill.topup_min) + ', maksimal ' + fmtMoney(bill.topup_max) + ' per invoice. Kode unik ikut menjadi saldo.')],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Buat invoice', icon: 'receipt', class: 'primary', submit: true, onClick: async () => {
        const value = Math.round(Number(amount.value));
        if (!(value >= bill.topup_min && value <= bill.topup_max)) throw Error('Nominal harus antara ' + fmtMoney(bill.topup_min) + ' dan ' + fmtMoney(bill.topup_max) + '.');
        const result = await api('credit_topup', { amount: value });
        if (result.redirect_url && /^https:\/\//.test(result.redirect_url)) { location.href = result.redirect_url; return; }
        if (result.invoice) paymentDialog(result.invoice, rerenderApiPage);
        rerenderApiPage();
      } },
    ],
  });
}

function billingCard(bill) {
  const low = bill.balance_micros <= 0;
  const head = h('div', { class: 'balance-head' },
    h('div', { class: 'stack xs' }, h('small', { class: 'muted', text: 'Saldo API workspace' }), h('strong', { class: 'balance-value' + (low ? ' is-low' : ''), text: fmtMicros(bill.balance_micros) }),
      h('small', { class: 'muted', text: 'Bulan ini: ' + fmtNum(bill.month.requests) + ' request · ' + fmtNum(bill.month.tokens) + ' token · ' + fmtMicros(bill.month.cost_micros) })),
    bill.can_topup ? btn('Top up saldo', { icon: 'wallet', class: 'primary', onClick: () => topupDialog(bill) }) : h('small', { class: 'muted', text: 'Hanya owner/admin workspace yang dapat top up.' }));
  const pending = bill.pending_topups.length ? h('div', { class: 'list-rows' }, bill.pending_topups.map((inv) => h('div', { class: 'list-row' },
    h('div', { class: 'lr-icon' }, icon('receipt')),
    h('div', { class: 'lr-text' }, h('strong', { text: 'Top up ' + fmtMoney(inv.amount_minor) }), h('small', { text: inv.invoice_number + ' · ' + (inv.proof_uploaded_at ? 'bukti sedang diverifikasi' : 'menunggu pembayaran hingga ' + fmtDate(inv.due_at)) })),
    inv.gateway === 'manual' ? btn(inv.proof_uploaded_at ? 'Detail' : 'Bayar', { icon: inv.proof_uploaded_at ? 'receipt' : 'qrcode', class: 'sm ' + (inv.proof_uploaded_at ? 'ghost' : 'primary'), onClick: () => openInvoice(inv.invoice_number, rerenderApiPage) })
      : /^https:\/\//.test(inv.checkout_url || '') ? h('a', { class: 'btn sm primary', href: inv.checkout_url, rel: 'noopener' }, icon('credit-card'), h('span', { text: 'Lanjutkan bayar' })) : null))) : null;
  const ledger = bill.ledger.length ? table([
    { label: 'Waktu', render: (l) => fmtDate(l.created_at) },
    { label: 'Jenis', render: (l) => badge(...(LEDGER_KIND[l.kind] || [l.kind, ''])) },
    { label: 'Jumlah', num: true, render: (l) => h('strong', { class: l.amount_micros < 0 ? 'neg' : 'pos', text: (l.amount_micros > 0 ? '+' : '') + fmtMicros(l.amount_micros) }) },
    { label: 'Saldo', num: true, render: (l) => fmtMicros(l.balance_after) },
    { label: 'Catatan', render: (l) => h('small', { text: l.note || '—' }) },
  ], bill.ledger) : null;
  return card('Saldo & tagihan', 'Bayar per token: setiap request memotong saldo sesuai harga model. Perkiraan biaya maksimum ditahan selama request berjalan, sisanya dikembalikan.',
    h('div', { class: 'stack' }, head,
      low ? callout('warning', 'triangle-exclamation', 'Saldo habis', 'Request API ditolak (HTTP 429, insufficient_balance) sampai saldo diisi ulang.') : null,
      pending, ledger ? h('div', { class: 'stack xs' }, h('strong', { text: 'Riwayat saldo' }), ledger) : null));
}

function priceTable(models) {
  return table([
    { label: 'Model', render: (m) => h('div', { class: 'row' }, h('code', { class: 'mono', text: m.name }), m.is_default ? badge('default', 'info') : null, m.vision ? badge('vision', '', true) : null) },
    { label: 'Input / 1 jt token', num: true, render: (m) => fmtPrice(m.input_per_million) },
    { label: 'Output / 1 jt token', num: true, render: (m) => fmtPrice(m.output_per_million) },
  ], models);
}

function apiExamples(baseUrl, model) {
  const curl = 'curl ' + baseUrl + '/chat/completions \\\n'
    + '  -H "Authorization: Bearer $MYAI_API_KEY" \\\n'
    + '  -H "Content-Type: application/json" \\\n'
    + "  -d '{\n    \"model\": \"" + model + "\",\n    \"messages\": [{\"role\": \"user\", \"content\": \"Halo!\"}]\n  }'";
  const python = 'from openai import OpenAI\n\n'
    + 'client = OpenAI(base_url="' + baseUrl + '", api_key="MYAI_API_KEY")\n\n'
    + 'resp = client.chat.completions.create(\n    model="' + model + '",\n    messages=[{"role": "user", "content": "Halo!"}],\n)\n'
    + 'print(resp.choices[0].message.content)';
  const js = "import OpenAI from 'openai';\n\n"
    + "const client = new OpenAI({ baseURL: '" + baseUrl + "', apiKey: process.env.MYAI_API_KEY });\n\n"
    + "const stream = await client.chat.completions.create({\n  model: '" + model + "',\n  messages: [{ role: 'user', content: 'Halo!' }],\n  stream: true,\n});\n"
    + "for await (const chunk of stream) process.stdout.write(chunk.choices[0]?.delta?.content || '');";
  return [['cURL', curl, 'bash'], ['Python (openai)', python, 'python'], ['JavaScript (openai)', js, 'javascript']];
}

function exampleTabs(examples) {
  const tabs = h('div', { class: 'seg', role: 'tablist' });
  const pane = h('div');
  const select = (i) => {
    tabs.querySelectorAll('button').forEach((b, j) => { b.classList.toggle('is-active', i === j); b.setAttribute('aria-selected', String(i === j)); });
    pane.replaceChildren(codeBlock(examples[i][1], examples[i][2]));
  };
  examples.forEach(([label], i) => tabs.append(h('button', { type: 'button', role: 'tab', onclick: () => select(i) }, label)));
  select(0);
  return h('div', { class: 'stack' }, tabs, pane);
}

async function renderApiPage(container) {
  container.replaceChildren(skeletonRows(6));
  const data = await api('api_key_list');
  const keys = data.keys || [];
  const activeKeys = keys.filter((k) => k.status === 'active');
  const bill = data.billing;
  const credit = bill.mode === 'credit';
  const blocked = !data.enabled ? 'service' : !data.plan.enabled ? 'plan' : null;
  const defaultModel = (data.models.find((m) => m.is_default) || data.models[0] || { name: 'auto' }).name;
  const createBtn = btn('Buat API key', { icon: 'plus', class: 'primary', disabled: Boolean(blocked) || activeKeys.length >= data.limits.max_keys, onClick: () => apiKeyDialog(data) });

  const planText = !data.plan.enabled ? 'Belum termasuk paket ini'
    : data.plan.limit === null ? fmtNum(data.plan.used) + ' request bulan ini · tanpa batas paket'
    : fmtNum(data.plan.used) + ' / ' + fmtNum(data.plan.limit) + ' request bulan ini';
  const notices = [];
  if (blocked === 'service') notices.push(callout('warning', 'triangle-exclamation', 'Layanan API dinonaktifkan', 'Admin sedang menonaktifkan layanan API. API key yang ada tidak dapat dipakai sementara.'));
  if (blocked === 'plan') {
    notices.push(h('div', { class: 'stack' }, callout('info', 'lock', 'Akses API belum termasuk paket workspace "' + data.workspace.name + '"', 'Tingkatkan paket workspace untuk membuat API key dan memakai endpoint /v1.'),
      h('div', null, btn('Lihat paket', { icon: 'arrow-up-right-dots', onClick: () => navigate('/?view=workspace') }))));
  }

  const keyTable = keys.length ? table([
    { label: 'Nama', render: (k) => h('div', { class: 'stack xs' }, h('strong', { text: k.name }), h('code', { class: 'mono', text: k.prefix + '…' })) },
    { label: 'Workspace', render: (k) => k.workspace || '—' },
    { label: 'Status', render: (k) => badge(...(API_KEY_STATUS[k.status] || [k.status, ''])) },
    { label: 'Bulan ini', render: (k) => h('small', { text: apiUsageText(k, credit) }) },
    { label: 'Batas', render: (k) => h('small', { text: apiKeyLimitsText(k) }) },
    { label: 'Terakhir dipakai', render: (k) => k.last_used_at ? relTime(k.last_used_at) : 'Belum pernah' },
    { label: 'Kedaluwarsa', render: (k) => k.expires_at ? fmtDate(k.expires_at, false) : 'Tidak' },
    { label: '', render: (k) => k.status !== 'active' ? null : h('div', { class: 'row nowrap' }, btn('Ubah', { icon: 'pen', class: 'sm ghost', onClick: () => apiKeyDialog(data, k) }), btn('Cabut', { icon: 'ban', class: 'sm danger-ghost', onClick: async () => {
      if (!await confirmDialog({ title: 'Cabut API key "' + k.name + '"?', text: 'Aplikasi yang memakai kunci ' + k.prefix + '… langsung kehilangan akses. Tindakan ini tidak dapat dibatalkan.', confirmLabel: 'Cabut', danger: true })) return;
      await api('api_key_revoke', { id: k.id });
      toast('API key dicabut.', 'success');
      rerenderApiPage();
    } })) },
  ], keys) : emptyState('key', 'Belum ada API key', blocked ? null : 'Buat API key untuk memakai model AI dari aplikasi atau server Anda.');

  const endpoint = h('div', { class: 'stack' },
    h('div', { class: 'copy-field' }, h('code', { text: data.base_url }), btn('Salin', { icon: 'copy', class: 'sm', onClick: () => copyText(data.base_url, 'Base URL disalin.') })),
    h('div', { class: 'list-rows' },
      h('div', { class: 'list-row' }, h('div', { class: 'lr-icon' }, icon('plug')), h('div', { class: 'lr-text' }, h('strong', { text: 'Kompatibel OpenAI' }), h('small', { text: 'GET /models · POST /chat/completions · /responses · /completions · /embeddings · /images/generations (stream & non-stream, gambar untuk model vision, function calling). Pakai SDK OpenAI dengan base URL di atas.' }))),
      h('div', { class: 'list-row' }, h('div', { class: 'lr-icon' }, icon('gauge-high')), h('div', { class: 'lr-text' }, h('strong', { text: 'Batas' }), h('small', { text: data.limits.rpm + ' request/menit per key · ' + data.limits.concurrency + ' request paralel · maks ' + fmtNum(data.limits.max_output_tokens) + ' token keluaran · maks ' + data.limits.max_keys + ' key aktif' }))),
      credit ? h('div', { class: 'list-row' }, h('div', { class: 'lr-icon' }, icon('wallet')), h('div', { class: 'lr-text' }, h('strong', { text: 'Bayar per token' }), h('small', { text: 'Biaya = token input × harga input + token output × harga output (per 1 juta token), dipotong dari saldo workspace ' + data.workspace.name + '. Biaya tiap request ada di usage.cost_idr dan header X-MyAI-Cost-IDR.' })))
        : h('div', { class: 'list-row' }, h('div', { class: 'lr-icon' }, icon('chart-simple')), h('div', { class: 'lr-text' }, h('strong', { text: 'Paket workspace ' + data.workspace.name }), h('small', { text: planText + '. Token API memakai kuota token yang sama dengan chat.' })))));

  const models = data.models.length && credit ? priceTable(data.models) : data.models.length ? h('div', { class: 'chip-list' }, data.models.map((m) => h('span', { class: 'chip static' }, icon(m.vision ? 'eye' : 'microchip'), h('code', { text: m.name }), m.is_default ? badge('default', 'info') : null)))
    : emptyState('microchip', 'Belum ada model aktif', null);

  container.replaceChildren(h('div', { class: 'stack lg api-page' },
    h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'API key' }), h('p', { text: 'Akses model AI dari aplikasi Anda lewat API yang kompatibel dengan OpenAI. Simpan API key seperti kata sandi — jangan taruh di kode frontend atau repositori publik.' })), createBtn),
    ...notices,
    credit ? billingCard(bill) : null,
    card('API key Anda', activeKeys.length + ' aktif dari maks ' + data.limits.max_keys, keyTable),
    keys.length ? apiUsageCard(keys, credit) : null,
    keys.length ? apiLogCard(keys, credit) : null,
    h('div', { class: 'grid cols-2' }, card('Endpoint', null, endpoint), card('Model tersedia', credit ? 'Harga dalam Rupiah per 1 juta token. Pakai nama model sebagai "model", atau "auto" untuk model utama.' : 'Pakai nama berikut sebagai "model", atau "auto" untuk model utama.', models)),
    card('Contoh pemakaian', 'Simpan kunci di variabel lingkungan MYAI_API_KEY.', exampleTabs(apiExamples(data.base_url, defaultModel))),
    await webhookSection().catch((error) => callout('danger', 'circle-exclamation', 'Webhook gagal dimuat', error.message))));
}

function apiKeyLimitsText(k) {
  return [k.rpm_limit ? k.rpm_limit + '/menit' : null, k.monthly_token_limit ? fmtNum(k.monthly_token_limit) + ' token/bln' : null,
    k.monthly_cost_limit ? fmtMicros(k.monthly_cost_limit) + '/bln' : null, k.allowed_models ? k.allowed_models.length + ' model' : null,
    k.allowed_ips ? k.allowed_ips.length + ' IP' : null].filter(Boolean).join(' · ') || 'Bawaan';
}

/** Buat kunci baru (k = null) atau ubah batas kunci yang ada. */
function apiKeyDialog(data, k = null) {
  const credit = data.billing?.mode === 'credit';
  const name = input('text', { maxLength: 80, required: true, placeholder: 'mis. Server produksi', value: k?.name || '' });
  const expires = k ? null : selectEl([['0', 'Tidak kedaluwarsa'], ['7', '7 hari'], ['30', '30 hari'], ['90', '90 hari'], ['180', '180 hari'], ['365', '1 tahun']], '90');
  const rpm = input('number', { min: 1, max: data.limits.rpm, placeholder: String(data.limits.rpm), value: k?.rpm_limit ? String(k.rpm_limit) : '' });
  const tokens = input('number', { min: 1, placeholder: 'Tanpa batas khusus', value: k?.monthly_token_limit ? String(k.monthly_token_limit) : '' });
  const cost = input('number', { min: 0, step: 'any', placeholder: 'Tanpa batas khusus', value: k?.monthly_cost_limit ? String(k.monthly_cost_limit / 1e6) : '' });
  const ips = h('textarea', { class: 'settings-textarea mono', rows: 2, spellcheck: 'false', placeholder: 'mis. 203.0.113.7, 198.51.100.0/24' });
  ips.value = (k?.allowed_ips || []).join('\n');
  const picked = new Set(k?.allowed_models || []);
  const modelSwitches = data.models.map((m) => ({ id: m.id, sw: switchEl(picked.has(m.id), null, m.name) }));
  const modelBox = data.models.length > 1 ? field('Batasi ke model tertentu (opsional)', h('div', { class: 'switch-list' }, modelSwitches.map((x) => x.sw)), 'Kosongkan semua untuk mengizinkan semua model.') : null;
  const span = (f) => { f.classList.add('span-2'); return f; };
  openModal({
    title: k ? 'Ubah API key' : 'Buat API key', icon: 'key',
    desc: k ? 'Perubahan berlaku untuk request berikutnya. Kunci rahasianya tetap sama (' + k.prefix + '…).' : 'Kunci terikat ke akun Anda dan workspace "' + data.workspace.name + '"; pemakaiannya dihitung ke kuota keduanya.',
    body: [field('Nama', name, 'Untuk mengenali kunci ini, mis. nama aplikasi atau server.'),
      h('div', { class: 'settings-grid' }, expires ? field('Masa berlaku', expires) : null, field('Batas request per menit', rpm, 'Kosong = ' + data.limits.rpm + '/menit.'),
        field('Batas token per bulan', tokens, 'Mencegah tagihan tak terduga bila kunci bocor.'),
        credit ? field('Batas biaya per bulan (Rp)', cost, 'Request ditolak setelah biaya bulan ini mencapai batas.') : null,
        span(field('Hanya izinkan IP berikut (opsional)', ips, 'Satu per baris atau dipisah koma; boleh CIDR. Kosong = semua IP. Cocok untuk kunci server.'))),
      modelBox],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: k ? 'Simpan' : 'Buat kunci', icon: k ? 'floppy-disk' : 'key', class: 'primary', submit: true, onClick: async (ctx) => {
        if (!name.value.trim()) throw Error('Nama API key wajib diisi.');
        const payload = {
          name: name.value.trim(), rpm_limit: rpm.value ? Number(rpm.value) : 0, monthly_token_limit: tokens.value ? Number(tokens.value) : 0,
          monthly_cost_limit: credit && cost.value ? Number(cost.value) : 0, allowed_ips: ips.value,
          allowed_models: modelSwitches.filter((x) => x.sw.input.checked).map((x) => x.id),
        };
        if (k) {
          await api('api_key_update', { id: k.id, ...payload });
          toast('API key diperbarui.', 'success');
          rerenderApiPage();
          return;
        }
        const result = await api('api_key_create', { ...payload, expires_days: Number(expires.value) });
        showNewKey(ctx, result.key, data);
        rerenderApiPage();
        return false;
      } },
    ],
  });
}

const USAGE_METRICS = { cost_micros: ['Biaya', (v) => fmtMicros(v)], tokens: ['Token', (v) => fmtNum(v)], requests: ['Request', (v) => fmtNum(v)] };

/** Grafik batang harian (satu seri) dengan tooltip; tabel per hari tersedia di bawahnya. */
function usageBarChart(series, metric) {
  const [label, fmt] = USAGE_METRICS[metric];
  const W = 720, H = 200, L = 4, R = 4, T = 10, B = 4;
  const values = series.map((d) => d[metric]);
  const rawMax = Math.max(0, ...values);
  const step = (() => { if (!rawMax) return 1; const p = 10 ** Math.floor(Math.log10(rawMax / 3)); return [1, 2, 2.5, 5, 10].map((m) => m * p).find((x) => x * 3 >= rawMax); })();
  const max = step * 3;
  const plotW = W - L - R, plotH = H - T - B;
  const slot = plotW / series.length;
  const barW = Math.max(2, Math.min(28, slot - 2));
  const y = (v) => T + plotH - (v / max) * plotH;
  const svg = svgEl('svg', { viewBox: '0 0 ' + W + ' ' + H, preserveAspectRatio: 'none', class: 'usage-svg', role: 'img', 'aria-label': label + ' per hari, ' + series.length + ' hari terakhir' });
  for (let i = 0; i <= 3; i++) {
    const gy = y(step * i);
    svg.append(svgEl('line', { x1: L, x2: W - R, y1: gy, y2: gy, class: i ? 'grid' : 'axis' }));
  }
  const tip = h('div', { class: 'usage-tip', role: 'status', hidden: true });
  const pctY = (v) => (y(v) / H * 100) + '%';
  const ylabels = h('div', { class: 'usage-ylabels', 'aria-hidden': 'true' }, [3, 2, 1, 0].map((i) => { const n = h('span', { text: fmt(step * i) }); n.style.top = pctY(step * i); return n; }));
  const xlabels = h('div', { class: 'usage-xlabels', 'aria-hidden': 'true' });
  const plot = h('div', { class: 'usage-plot' }, svg, ylabels, xlabels, tip);
  const wrap = h('div', { class: 'usage-chart' }, plot);
  const labelEvery = Math.max(1, Math.ceil(series.length / 8));
  series.forEach((d, i) => {
    const x = L + i * slot + (slot - barW) / 2;
    const v = d[metric];
    if (v > 0) {
      const top = y(v), bottom = T + plotH, r = Math.min(4, barW / 2, bottom - top);
      svg.append(svgEl('path', { class: 'bar', d: 'M' + x + ' ' + bottom + 'V' + (top + r) + 'Q' + x + ' ' + top + ' ' + (x + r) + ' ' + top + 'H' + (x + barW - r) + 'Q' + (x + barW) + ' ' + top + ' ' + (x + barW) + ' ' + (top + r) + 'V' + bottom + 'Z' }));
    }
    const fromEnd = series.length - 1 - i;
    if (fromEnd % labelEvery === 0) {
      const lab = h('span', { class: (fromEnd / labelEvery) % 2 ? 'alt' : '', text: d.date.slice(8) + '/' + d.date.slice(5, 7) });
      lab.style.left = ((x + barW / 2) / W * 100) + '%';
      xlabels.append(lab);
    }
    const hit = svgEl('rect', { x: L + i * slot, y: T, width: slot, height: plotH, class: 'hit', tabindex: '0', 'aria-label': fmtDate(d.date, false) + ': ' + fmt(v) });
    const show = () => {
      tip.replaceChildren(h('strong', { text: fmtDate(d.date, false) }), h('span', { text: fmtNum(d.requests) + ' request' + (d.errors ? ' · ' + fmtNum(d.errors) + ' gagal' : '') }),
        h('span', { text: fmtNum(d.tokens) + ' token · ' + fmtMicros(d.cost_micros) }));
      tip.hidden = false;
      const pct = (L + i * slot + slot / 2) / W * 100;
      tip.style.left = Math.min(82, Math.max(18, pct)) + '%';
      wrap.querySelectorAll('.hit.is-on').forEach((n) => n.classList.remove('is-on'));
      hit.classList.add('is-on');
    };
    const hide = () => { tip.hidden = true; hit.classList.remove('is-on'); };
    hit.addEventListener('mouseenter', show); hit.addEventListener('focus', show);
    hit.addEventListener('mouseleave', hide); hit.addEventListener('blur', hide);
    svg.append(hit);
  });
  return wrap;
}

function apiUsageCard(keys, credit) {
  const state$ = { days: 30, metric: credit ? 'cost_micros' : 'tokens', key: '' };
  const body = h('div', { class: 'stack' });
  const keySel = selectEl([['', 'Semua API key'], ...keys.map((k) => [k.id, k.name + ' (' + k.prefix + '…)'])], '');
  const seg = (opts, current, onPick) => {
    const node = h('div', { class: 'seg', role: 'tablist' });
    opts.forEach(([val, text]) => node.append(h('button', { type: 'button', role: 'tab', class: val === current ? 'is-active' : '', 'aria-selected': String(val === current), onclick: () => {
      node.querySelectorAll('button').forEach((b) => { const on = b.textContent === text; b.classList.toggle('is-active', on); b.setAttribute('aria-selected', String(on)); });
      onPick(val);
    } }, text)));
    return node;
  };
  const metricOpts = (credit ? ['cost_micros', 'tokens', 'requests'] : ['tokens', 'requests']).map((m) => [m, USAGE_METRICS[m][0]]);
  const load = async () => {
    body.replaceChildren(skeletonRows(3));
    const data = await api('api_usage_daily', { days: state$.days, key: state$.key });
    const total = data.series.reduce((a, d) => ({ requests: a.requests + d.requests, errors: a.errors + d.errors, tokens: a.tokens + d.tokens, cost_micros: a.cost_micros + d.cost_micros }), { requests: 0, errors: 0, tokens: 0, cost_micros: 0 });
    const summary = h('div', { class: 'usage-summary' },
      ...[['Request', fmtNum(total.requests)], ['Gagal', fmtNum(total.errors) + (total.requests ? ' (' + Math.round(total.errors / total.requests * 100) + '%)' : '')], ['Token', fmtNum(total.tokens)], credit ? ['Biaya', fmtMicros(total.cost_micros)] : null]
        .filter(Boolean).map(([k, v]) => h('div', null, h('small', { text: k }), h('strong', { text: v }))));
    const daysTable = h('details', { class: 'usage-table' }, h('summary', { text: 'Lihat sebagai tabel per hari' }), table([
      { label: 'Tanggal', render: (d) => fmtDate(d.date, false) },
      { label: 'Request', num: true, render: (d) => fmtNum(d.requests) },
      { label: 'Gagal', num: true, render: (d) => fmtNum(d.errors) },
      { label: 'Token', num: true, render: (d) => fmtNum(d.tokens) },
      credit ? { label: 'Biaya', num: true, render: (d) => fmtMicros(d.cost_micros) } : null,
    ].filter(Boolean), data.series.slice().reverse().filter((d) => d.requests)));
    const models = data.models.length ? table([
      { label: 'Model', render: (m) => h('code', { class: 'mono', text: m.model }) },
      { label: 'Request', num: true, render: (m) => fmtNum(m.requests) + (m.errors ? ' · ' + fmtNum(m.errors) + ' gagal' : '') },
      { label: 'Token in / out', num: true, render: (m) => fmtNum(m.prompt_tokens) + ' / ' + fmtNum(m.completion_tokens) },
      credit ? { label: 'Biaya', num: true, render: (m) => fmtMicros(m.cost_micros) } : null,
    ].filter(Boolean), data.models) : null;
    body.replaceChildren(summary,
      total.requests ? usageBarChart(data.series, state$.metric) : emptyState('chart-column', 'Belum ada request pada periode ini', 'Grafik terisi setelah API key dipakai.'),
      total.requests ? daysTable : null, models ? h('div', { class: 'stack xs' }, h('strong', { text: 'Per model' }), models) : null);
  };
  keySel.addEventListener('change', () => { state$.key = keySel.value; load().catch(reportError); });
  const controls = h('div', { class: 'usage-controls' },
    seg([[7, '7 hari'], [30, '30 hari'], [90, '90 hari']], 30, (v) => { state$.days = v; load().catch(reportError); }),
    seg(metricOpts, state$.metric, (v) => { state$.metric = v; load().catch(reportError); }), keySel);
  load().catch(reportError);
  return card('Pemakaian harian', 'Dari riwayat permintaan API (tanggal WIB). Arahkan kursor ke batang untuk detail.', h('div', { class: 'stack' }, controls, body));
}

const LOG_ENDPOINT = { chat: 'chat/completions', completions: 'completions', responses: 'responses', embeddings: 'embeddings', images: 'images', unknown: '—' };

function apiLogTable(items, opts = {}) {
  return table([
    { label: 'Waktu', render: (l) => h('div', { class: 'stack xs' }, h('span', { text: fmtDate(l.created_at) }), h('small', { class: 'muted mono', text: l.request_id ? l.request_id.slice(0, 12) : '' })) },
    opts.admin ? { label: 'Pengguna', render: (l) => h('small', { text: l.email || '—' }) } : null,
    { label: 'Kunci', render: (l) => h('div', { class: 'stack xs' }, h('span', { text: l.key.name }), h('small', { class: 'muted mono nowrap', text: l.key.prefix.slice(0, 12) + '…' })) },
    { label: 'Endpoint', render: (l) => h('div', { class: 'stack xs' }, h('code', { class: 'mono', text: LOG_ENDPOINT[l.endpoint] || l.endpoint }), l.model ? h('small', { class: 'muted', text: l.model + (l.stream ? ' · stream' : '') }) : null) },
    { label: 'Status', render: (l) => l.status < 400 ? badge(String(l.status), 'success') : h('div', { class: 'stack xs log-error' }, badge(l.status + (l.error_code ? ' · ' + l.error_code : ''), l.status >= 500 ? 'danger' : 'warning'), l.error_message ? h('small', { text: l.error_message }) : null) },
    { label: 'Token in / out', num: true, render: (l) => l.prompt_tokens || l.completion_tokens ? fmtNum(l.prompt_tokens) + ' / ' + fmtNum(l.completion_tokens) : '—' },
    opts.credit ? { label: 'Biaya', num: true, render: (l) => l.cost_micros ? fmtMicros(l.cost_micros) : '—' } : null,
    { label: 'Durasi', num: true, render: (l) => h('span', { class: 'nowrap', text: l.duration_ms >= 1000 ? (l.duration_ms / 1000).toFixed(1) + ' dtk' : l.duration_ms + ' ms' }) },
    { label: 'IP', render: (l) => h('small', { class: 'mono', text: l.ip || '—' }) },
  ].filter(Boolean), items);
}

function apiLogCard(keys, credit, admin = false) {
  const filters = { key: '', status: '', page: 1 };
  const list = h('div', { class: 'stack' });
  const keySel = keys ? selectEl([['', 'Semua API key'], ...keys.map((k) => [k.id, k.name + ' (' + k.prefix + '…)'])], '') : null;
  const statusSel = selectEl([['', 'Semua status'], ['ok', 'Berhasil'], ['error', 'Gagal saja']], '');
  let items = [];
  const load = async (append = false) => {
    if (!append) { filters.page = 1; items = []; list.replaceChildren(skeletonRows(4)); }
    const data = await api(admin ? 'admin_api_logs' : 'api_logs', { key: filters.key, status: filters.status, page: filters.page });
    items = items.concat(data.items);
    const more = data.has_more ? btn('Muat lebih banyak', { icon: 'chevron-down', class: 'sm ghost', onClick: () => { filters.page++; return load(true); } }) : null;
    list.replaceChildren(items.length ? apiLogTable(items, { credit, admin }) : emptyState('list', 'Belum ada request', filters.status || filters.key ? 'Tidak ada request yang cocok dengan filter.' : 'Setiap request ke /v1 tercatat di sini, termasuk yang gagal.'),
      h('div', { class: 'row wrap' }, h('small', { class: 'muted', text: fmtNum(data.total) + ' request · disimpan ' + data.retention_days + ' hari' }), more));
  };
  if (keySel) keySel.addEventListener('change', () => { filters.key = keySel.value; load().catch(reportError); });
  statusSel.addEventListener('change', () => { filters.status = statusSel.value; load().catch(reportError); });
  load().catch(reportError);
  return card(admin ? 'Riwayat permintaan API (semua pengguna)' : 'Riwayat permintaan', admin ? 'Untuk menelusuri keluhan pelanggan: cari berdasarkan status dan kode referensi (Request ID).' : 'Setiap request ke /v1 beserta model, token, biaya, durasi, dan pesan galat. Kode referensi sama dengan header X-Request-ID.',
    h('div', { class: 'stack' }, h('div', { class: 'usage-controls' }, keySel, statusSel), list),
    btn('Muat ulang', { icon: 'rotate', class: 'sm ghost', onClick: () => load() }));
}

function showNewKey(ctx, key, data) {
  const field$ = input('text', { value: key, readonly: true, class: 'mono', 'aria-label': 'API key baru' });
  field$.addEventListener('focus', () => field$.select());
  ctx.setBody(
    callout('warning', 'triangle-exclamation', 'Salin sekarang', 'Demi keamanan, API key ini hanya ditampilkan sekali. Bila hilang, cabut lalu buat kunci baru.'),
    h('div', { class: 'copy-field' }, field$, btn('Salin', { icon: 'copy', class: 'primary', onClick: () => copyText(key, 'API key disalin.') })),
    codeBlock('export MYAI_API_KEY="' + key + '"\ncurl ' + data.base_url + '/models -H "Authorization: Bearer $MYAI_API_KEY"', 'bash'));
  ctx.setActions([{ label: 'Saya sudah menyimpannya', icon: 'check', class: 'primary' }]);
  ctx.dismissible = false;
  requestAnimationFrame(() => field$.select());
}

function creditAdjustDialog(w, ctx) {
  const amount = input('number', { step: 'any', required: true, placeholder: 'mis. 50000 atau -10000', 'aria-label': 'Nominal penyesuaian' });
  const kind = selectEl([['adjustment', 'Penyesuaian / bonus'], ['refund', 'Refund']], 'adjustment');
  const note = input('text', { maxLength: 255, required: true, placeholder: 'Alasan (tampil di riwayat saldo pelanggan)' });
  openModal({
    title: 'Sesuaikan saldo · ' + w.name, icon: 'wallet', desc: 'Saldo saat ini ' + fmtMicros(w.balance_micros) + '. Nominal negatif mengurangi saldo.',
    body: [h('div', { class: 'settings-grid' }, field('Nominal (Rp)', amount), field('Jenis', kind)), field('Catatan', note)],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
        const result = await api('admin_credit_adjust', { workspace_uuid: w.uuid, amount: Number(amount.value), kind: kind.value, note: note.value.trim() });
        toast('Saldo ' + w.name + ' sekarang ' + fmtMicros(result.balance_micros) + '.', 'success');
        ctx.reload();
      } },
    ],
  });
}

/* ---------- admin: semua API key */
async function adminApiKeys(ctx) {
  const data = await api('admin_api_keys');
  const keys = data.keys || [];
  const active = keys.filter((k) => k.status === 'active').length;
  const credit = data.mode === 'credit';
  const t = data.totals;
  const margin = (r) => r.upstream_micros === null ? null : r.revenue_micros - r.upstream_micros;
  const unpriced = data.by_model.filter((r) => !r.priced && r.requests);
  const byModel = data.by_model.length ? table([
    { label: 'Model', render: (r) => h('div', { class: 'row' }, h('code', { class: 'mono', text: r.model }), r.priced ? null : badge('tanpa harga', 'warning')) },
    { label: 'Request', num: true, render: (r) => fmtNum(r.requests) },
    { label: 'Token in / out', num: true, render: (r) => fmtNum(r.prompt_tokens) + ' / ' + fmtNum(r.completion_tokens) },
    { label: 'Pendapatan', num: true, render: (r) => h('strong', { text: fmtMicros(r.revenue_micros) }) },
    { label: 'Modal', num: true, render: (r) => r.upstream_micros === null ? h('small', { class: 'muted', text: 'belum diisi' }) : fmtMicros(r.upstream_micros) },
    { label: 'Margin', num: true, render: (r) => { const m = margin(r); return m === null ? '—' : h('span', { class: m < 0 ? 'neg' : 'pos', text: fmtMicros(m) + (r.revenue_micros ? ' (' + Math.round(m / r.revenue_micros * 100) + '%)' : '') }); } },
  ], data.by_model) : emptyState('chart-column', 'Belum ada pemakaian API bulan ini', null);
  const balances = data.balances.length ? table([
    { label: 'Workspace', render: (w) => h('div', { class: 'stack xs' }, h('strong', { text: w.name }), h('small', { class: 'muted', text: w.owner || '—' })) },
    { label: 'Saldo', num: true, render: (w) => h('strong', { class: w.balance_micros < 0 ? 'neg' : '', text: fmtMicros(w.balance_micros) }) },
    { label: '', render: (w) => btn('Sesuaikan', { icon: 'sliders', class: 'sm ghost', onClick: () => creditAdjustDialog(w, ctx) }) },
  ], data.balances) : emptyState('wallet', 'Belum ada saldo workspace', 'Saldo muncul setelah pelanggan top up atau admin menambahkan saldo.');
  return [
    data.enabled ? null : callout('warning', 'triangle-exclamation', 'Layanan API nonaktif', 'Aktifkan di Pengaturan sistem → Layanan API.'),
    credit ? callout('info', 'wallet', 'Mode bayar per token (saldo prabayar)', 'Request API memotong saldo workspace sesuai harga model. Model tanpa harga tidak tersedia lewat API. Atur harga di halaman Model → Harga.')
      : callout('info', 'chart-simple', 'Mode kuota paket', 'API memakai kuota token & fitur paket "Akses API". Ubah ke bayar per token di Pengaturan sistem → Layanan API → Cara penagihan.'),
    unpriced.length ? callout('warning', 'triangle-exclamation', 'Ada model terpakai tanpa harga', unpriced.map((r) => r.model).join(', ') + ' — pemakaiannya tercatat Rp 0.') : null,
    h('div', { class: 'kpis' },
      kpi('API key aktif', fmtNum(active), fmtNum(keys.length) + ' total', 'key'),
      kpi('Request API bulan ini', fmtNum(t.requests), fmtNum(t.tokens) + ' token · ' + fmtNum(t.failed) + ' gagal', 'arrow-right-arrow-left'),
      kpi('Pendapatan API bulan ini', fmtMicros(t.revenue_micros), 'harga jual × token', 'sack-dollar'),
      kpi('Top up bulan ini', fmtMicros(t.topup_micros), 'saldo pelanggan ' + fmtMicros(t.balance_micros), 'wallet')),
    card('Pendapatan per model', 'Bulan berjalan (WIB). Modal dihitung dari harga beli provider yang diisi di halaman Model.', byModel),
    card('Saldo workspace', 'Sesuaikan untuk bonus, kompensasi, atau refund. Setiap perubahan tercatat di riwayat saldo dan audit.', balances),
    card('Endpoint publik', 'Bagikan ke pelanggan bersama dokumentasi SDK OpenAI.', h('div', { class: 'copy-field' }, h('code', { text: data.base_url }), btn('Salin', { icon: 'copy', class: 'sm', onClick: () => copyText(data.base_url, 'Base URL disalin.') }))),
    apiLogCard(null, credit, true),
    card('Semua API key', 'Kunci dibuat pengguna dari menu API & developer. Admin dapat mencabut kunci yang disalahgunakan.', keys.length ? table([
      { label: 'Nama', render: (k) => h('div', { class: 'stack xs' }, h('strong', { text: k.name }), h('code', { class: 'mono', text: k.prefix + '…' })) },
      { label: 'Pemilik', render: (k) => h('div', { class: 'stack xs' }, h('span', { text: k.email }), h('small', { class: 'muted', text: k.workspace })) },
      { label: 'Status', render: (k) => badge(...(API_KEY_STATUS[k.status] || [k.status, ''])) },
      { label: 'Bulan ini', render: (k) => h('small', { text: apiUsageText(k, data.mode === 'credit') }) },
      { label: 'Terakhir dipakai', render: (k) => k.last_used_at ? relTime(k.last_used_at) : '—' },
      { label: '', render: (k) => k.status !== 'active' ? null : btn('Cabut', { icon: 'ban', class: 'sm danger-ghost', onClick: async () => {
        if (!await confirmDialog({ title: 'Cabut API key milik ' + k.email + '?', text: 'Kunci "' + k.name + '" (' + k.prefix + '…) langsung berhenti bekerja.', confirmLabel: 'Cabut', danger: true })) return;
        await api('admin_api_key_revoke', { id: k.id });
        toast('API key dicabut.', 'success');
        ctx.reload();
      } }) },
    ], keys) : emptyState('key', 'Belum ada API key', 'Pengguna dengan paket yang mencakup akses API dapat membuat kunci dari menu API & developer.')),
  ];
}
/* ---------------------------------------------------------------- pembaruan aplikasi (GitHub) */

const UPDATE_JOB = { running: ['Sedang berjalan', 'info'], succeeded: ['Berhasil', 'success'], failed: ['Gagal', 'danger'], rolled_back: ['Dibatalkan & dikembalikan', 'warning'] };
const shortSha = (sha) => (sha ? String(sha).slice(0, 7) : '—');

/** Ambil status pembaruan (cek otomatis bila sudah lama) lalu perbarui badge nav & banner. */
async function refreshUpdateStatus(auto = true) {
  try {
    state.updateStatus = await api('admin_update_status', { auto });
  } catch (error) {
    return null;
  }
  if (adminUI) adminUI.refreshUpdateNotice();
  return state.updateStatus;
}

function updateBanner(status) {
  const c = status.check || {};
  const n = c.behind;
  const node = h('div', { class: 'update-banner', role: 'status' },
    h('span', { class: 'ub-icon' }, icon('cloud-arrow-down')),
    h('div', { class: 'ub-text' },
      h('strong', { text: 'Pembaruan tersedia' + (c.latest?.version ? ' · v' + c.latest.version : '') + (n ? ' · ' + n + ' commit baru' : '') }),
      h('small', { text: (c.latest?.title || '') + (c.latest?.date ? ' · ' + relTime(c.latest.date) : '') })),
    btn('Lihat & update', { icon: 'arrow-right', class: 'sm primary', onClick: () => navigate(adminPath('update')) }));
  return node;
}

function commitRow(c) {
  return h('div', { class: 'list-row commit-row' },
    h('div', { class: 'lr-icon' }, icon('code-commit')),
    h('div', { class: 'lr-text' },
      h('strong', { text: c.title || '(tanpa judul)' }),
      h('small', null, h('a', { href: c.url, target: '_blank', rel: 'noopener noreferrer', class: 'mono', text: shortSha(c.sha) }), ' · ' + (c.author || '—') + (c.date ? ' · ' + relTime(c.date) : ''))));
}

function updateApplyDialog(status, onStarted) {
  const pw = passwordInput({ required: true });
  const c = status.check || {};
  const notes = [
    'Mode pemeliharaan aktif selama proses (admin tetap bisa masuk).',
    'Database di-backup otomatis; file lama disimpan sebagai snapshot rollback.',
    '.env, folder writable/ (upload, backup, log), dan vendor/ tidak disentuh.',
    status.method === 'git' ? 'Instalasi git: git fetch lalu merge --ff-only.' : 'Paket zip commit ' + shortSha(c.latest?.sha) + ' diunduh dari GitHub dan diverifikasi.',
    c.migrations ? 'Pembaruan ini berisi migrasi database — dijalankan otomatis.' : 'Migrasi database dijalankan otomatis bila ada.',
    c.composer ? 'Dependensi berubah — composer install dijalankan otomatis.' : null,
    'Bila gagal, file dikembalikan otomatis ke versi sebelumnya.',
  ].filter(Boolean);
  openModal({
    title: 'Update ke ' + (c.latest?.version ? 'v' + c.latest.version : shortSha(c.latest?.sha)), icon: 'cloud-arrow-down',
    desc: c.latest?.title || '',
    body: [h('ul', { class: 'check-list' }, notes.map((t) => h('li', null, icon('check'), h('span', { text: t })))),
      field('Kata sandi admin', pw, 'Konfirmasi untuk menjalankan pembaruan.')],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Update sekarang', icon: 'cloud-arrow-down', class: 'primary', submit: true, onClick: async () => {
        const r = await api('admin_update_apply', { current_password: pw.input.value });
        toast(r.background ? 'Pembaruan dimulai. Pantau kemajuannya di halaman ini.' : 'Pembaruan diproses.', 'info');
        onStarted();
      } },
    ],
  });
}

function rollbackDialog(snap, onDone) {
  const pw = passwordInput({ required: true });
  openModal({
    title: 'Kembalikan ke ' + shortSha(snap.from) + '?', icon: 'clock-rotate-left', tone: 'danger',
    desc: 'File aplikasi dikembalikan ke kondisi sebelum update ' + fmtDate(snap.created_at) + '. Database TIDAK diubah — bila update tersebut menjalankan migrasi, pulihkan juga backup databasenya lewat CLI (php spark chatai:restore).',
    body: field('Kata sandi admin', pw),
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Kembalikan', icon: 'clock-rotate-left', class: 'danger', submit: true, onClick: async () => {
        const r = await api('admin_update_rollback', { snapshot: snap.id, current_password: pw.input.value });
        toast('File dikembalikan ke ' + shortSha(r.sha) + '. Muat ulang halaman.', 'success');
        onDone(r.status);
      } },
    ],
  });
}

async function adminUpdate(ctx) {
  const wrap = h('div', { class: 'stack update-page' });
  let timer = null;
  let lastJobStatus = null;

  async function load(auto) {
    const status = await api('admin_update_status', { auto });
    state.updateStatus = status;
    render(status);
    adminUI?.refreshUpdateNotice();
    schedule(status);
  }
  function schedule(status) {
    clearTimeout(timer);
    if (status.job?.status === 'running') timer = setTimeout(() => { if (wrap.isConnected) load(false).catch(() => schedule(status)); }, 2000);
  }

  function render(s) {
    const c = s.check || null;
    const job = s.job;
    if (lastJobStatus === 'running' && job && job.status !== 'running') {
      toast(job.status === 'succeeded' ? 'Pembaruan selesai.' : 'Pembaruan tidak berhasil: ' + (job.error || ''), job.status === 'succeeded' ? 'success' : 'error');
    }
    lastJobStatus = job?.status || null;
    const running = job?.status === 'running';

    const statusBadge = running ? badge('Sedang memperbarui', 'info')
      : c?.failed ? badge('Cek gagal', 'danger')
        : !c ? badge('Belum dicek', '')
          : s.available ? badge(c.behind ? c.behind + ' pembaruan' : 'Pembaruan tersedia', 'warning') : badge('Versi terbaru', 'success');
    const checkBtn = btn('Cek sekarang', { icon: 'arrows-rotate', class: 'sm', disabled: running, onClick: async () => {
      const r = await api('admin_update_check');
      state.updateStatus = r; render(r); adminUI?.refreshUpdateNotice();
      toast(r.available ? 'Pembaruan tersedia.' : 'Aplikasi sudah versi terbaru.', r.available ? 'info' : 'success');
    } });
    const applyBtn = s.available && s.web_enabled ? btn('Update sekarang', { icon: 'cloud-arrow-down', class: 'primary', disabled: running, onClick: () => updateApplyDialog(s, () => load(false)) }) : null;

    const versionBox = (label, sha, title, sub, version) => h('div', { class: 'version-box' },
      h('small', { class: 'muted', text: label }),
      h('div', { class: 'row' }, version ? h('strong', { class: 'version-tag', text: 'v' + version }) : null, icon('code-commit'), h('code', { class: 'mono', text: shortSha(sha) })),
      title ? h('strong', { text: title }) : null, sub ? h('small', { class: 'muted', text: sub }) : null);
    const installed = s.installed || {};
    const versions = h('div', { class: 'grid cols-2 version-grid' },
      versionBox('Terpasang', installed.sha, installed.sha ? (installed.title || (c?.latest?.sha === installed.sha ? c.latest.title : '')) : 'Belum diketahui',
        installed.installed_at ? 'Dipasang ' + relTime(installed.installed_at) : s.method === 'git' ? 'Dibaca dari .git' : 'Instalasi manual', installed.version),
      versionBox('Terbaru di GitHub', c?.latest?.sha, c?.latest?.title, c?.latest?.date ? relTime(c.latest.date) : null, c?.latest?.version));

    const notices = [];
    if (c?.failed) notices.push(callout('danger', 'circle-exclamation', 'Cek pembaruan gagal', c.error));
    else if (c?.error) notices.push(callout('warning', 'triangle-exclamation', 'Riwayat tidak bisa dibandingkan', c.error));
    if (c?.diverged) notices.push(callout('warning', 'code-branch', 'Versi terpasang bercabang', 'Server memiliki commit yang tidak ada di branch ' + s.branch + '. Update otomatis tidak dijalankan agar perubahan tidak hilang.'));
    if (!installed.sha && c?.latest?.sha && !c.failed) {
      notices.push(h('div', { class: 'stack' }, callout('info', 'circle-info', 'Versi terpasang belum tercatat', 'Aplikasi dipasang manual (zip). Klik "Update sekarang" untuk memasang versi terbaru secara utuh, atau tandai bila file di server sudah sama dengan commit terbaru.'),
        h('div', null, btn('Tandai ' + shortSha(c.latest.sha) + ' sebagai terpasang', { icon: 'check', class: 'sm', onClick: async () => {
          if (!await confirmDialog({ title: 'Tandai ' + shortSha(c.latest.sha) + ' sebagai versi terpasang?', text: 'Lakukan ini hanya bila file di server memang sama dengan commit terbaru. Notifikasi pembaruan akan dihitung dari commit ini.', confirmLabel: 'Tandai' })) return;
          const r = await api('admin_update_mark', { sha: c.latest.sha });
          state.updateStatus = r; render(r); adminUI?.refreshUpdateNotice();
        } }))));
    }
    if (s.available && c?.migrations) notices.push(callout('info', 'database', 'Ada migrasi database', 'Dijalankan otomatis setelah file diperbarui, sesudah backup database dibuat.'));
    if (s.available && c?.composer) notices.push(callout('info', 'box', 'Dependensi berubah', 'composer install dijalankan otomatis (composer harus tersedia di server).'));
    if (s.available && !s.web_enabled) notices.push(callout('info', 'terminal', 'Update dari dashboard dinonaktifkan', 'Jalankan di server: php spark chatai:update --yes'));

    const statusCard = card('Versi aplikasi', 'Repo ' + s.repo + ' · branch ' + s.branch + ' · mode ' + (s.method === 'git' ? 'git' : 'zip') + (c?.checked_at ? ' · dicek ' + relTime(c.checked_at) : ''),
      h('div', { class: 'stack' }, versions, ...notices, h('div', { class: 'form-actions' }, applyBtn, checkBtn)), statusBadge);

    let jobCard = null;
    if (job) {
      const recent = running || (job.finished_at && Date.now() - (toDate(job.finished_at)?.getTime() || 0) < 86400000);
      if (recent) {
        jobCard = card('Proses pembaruan', shortSha(job.from) + ' → ' + shortSha(job.to) + ' · dimulai ' + fmtDate(job.started_at),
          h('div', { class: 'stack' },
            h('ol', { class: 'job-steps' }, (job.steps || []).map((st) => h('li', { class: st.ok ? '' : 'is-bad' }, icon(st.ok ? 'circle-check' : 'circle-xmark'), h('span', { text: st.text }), h('small', { class: 'muted', text: fmtDate(st.at) }))),
              running ? h('li', { class: 'is-running' }, h('span', { class: 'spinner sm' }), h('span', { text: 'Memproses…' })) : null),
            job.error ? callout(job.status === 'rolled_back' ? 'warning' : 'danger', 'triangle-exclamation', job.status === 'rolled_back' ? 'Pembaruan dibatalkan, file dikembalikan' : 'Pembaruan gagal', job.error) : null,
            job.status === 'succeeded' ? h('div', { class: 'stack' }, callout('success', 'circle-check', 'Aplikasi sudah diperbarui', 'Muat ulang halaman agar tampilan memakai versi terbaru.'),
              h('div', null, btn('Muat ulang halaman', { icon: 'rotate-right', class: 'primary', onClick: () => location.reload() }))) : null),
          badge(...(UPDATE_JOB[job.status] || [job.status, ''])));
      }
    }

    const notes = s.available ? (c?.notes || []) : [];
    const releaseNotes = notes.length ? card('Catatan rilis', 'Yang baru sejak v' + (installed.version || '?') + ' (dari CHANGELOG.md).',
      h('div', { class: 'stack release-notes' }, notes.map((r) => h('section', null,
        h('div', { class: 'row' }, h('strong', { class: 'version-tag', text: 'v' + r.version }), r.date ? h('small', { class: 'muted', text: fmtDate(r.date + ' 00:00:00', false) }) : null),
        h('ul', null, r.items.map((t) => h('li', { text: t }))))))) : null;
    const commits = c?.commits || [];
    const changelog = s.available || commits.length ? card(s.available ? 'Perubahan baru' : 'Commit terakhir', s.available ? 'Commit yang akan dipasang, terbaru di atas.' : 'Riwayat terbaru di GitHub.',
      commits.length ? h('div', { class: 'list-rows' }, commits.slice(0, 30).map(commitRow)) : emptyState('code-commit', 'Daftar perubahan tidak tersedia')) : null;

    const pre = card('Pemeriksaan sebelum update', 'Semua yang wajib harus hijau agar update bisa dijalankan dari dashboard.',
      h('div', { class: 'list-rows' }, s.preflight.map((p) => h('div', { class: 'list-row' },
        h('div', { class: 'lr-icon ' + (p.ok ? 'ok' : p.blocking ? 'bad' : 'warn') }, icon(p.ok ? 'circle-check' : p.blocking ? 'circle-xmark' : 'circle-exclamation')),
        h('div', { class: 'lr-text' }, h('strong', { text: p.label }), h('small', { text: p.detail }))))));

    const snaps = s.snapshots.length ? card('Rollback', 'Snapshot file sebelum update (3 terakhir disimpan).', table([
      { label: 'Dibuat', render: (x) => fmtDate(x.created_at) },
      { label: 'Versi', render: (x) => h('code', { class: 'mono', text: shortSha(x.from) + ' → ' + shortSha(x.to) }) },
      { label: 'Ukuran', num: true, render: (x) => fmtBytes(x.size) },
      { label: '', render: (x) => btn('Kembalikan', { icon: 'clock-rotate-left', class: 'sm danger-ghost', disabled: running, onClick: () => rollbackDialog(x, (r) => { state.updateStatus = r; render(r); adminUI?.refreshUpdateNotice(); }) }) },
    ], s.snapshots)) : null;

    const hist = s.history.length ? card('Riwayat pembaruan', null, table([
      { label: 'Waktu', render: (e) => fmtDate(e.created_at) },
      { label: 'Operasi', render: (e) => e.operation === 'update' ? 'Update' : 'Rollback' },
      { label: 'Status', render: (e) => badge(...({ started: ['Mulai', 'info'], succeeded: ['Berhasil', 'success'], failed: ['Gagal', 'danger'] }[e.status] || [e.status, ''])) },
      { label: 'Detail', render: (e) => h('small', { text: e.details.error ? e.details.error : (e.details.from || e.details.to ? shortSha(e.details.from) + ' → ' + shortSha(e.details.to) : '') }) },
    ], s.history)) : null;

    const help = callout('info', 'circle-info', 'Cara kerja', 'Dashboard mengecek GitHub otomatis tiap 6 jam (atur token repo privat di Pengaturan sistem → Pembaruan aplikasi). Tambahkan cron "php spark chatai:update --check" untuk notifikasi email/webhook walau dashboard tidak dibuka.');

    wrap.replaceChildren(...[statusCard, jobCard, releaseNotes, changelog, h('div', { class: 'grid cols-2' }, pre, h('div', { class: 'stack' }, snaps, hist, help))].filter(Boolean));
  }

  await load(true);
  return wrap;
}
/* ---------------------------------------------------------------- toko: paket langganan & paket token */

const GRANT_STATE = { active: ['Aktif', 'success'], used: ['Habis terpakai', ''], expired: ['Kedaluwarsa', 'warning'], deduct: ['Dikurangi admin', 'danger'] };
const fmtTokens = (n) => fmtCompact(n) + ' token';
const VOUCHER_KEY = 'chatai-voucher';
let storeVoucher = null;
try { storeVoucher = JSON.parse(sessionStorage.getItem(VOUCHER_KEY) || 'null'); } catch { storeVoucher = null; }
function setStoreVoucher(v) {
  storeVoucher = v;
  if (v) sessionStorage.setItem(VOUCHER_KEY, JSON.stringify(v)); else sessionStorage.removeItem(VOUCHER_KEY);
}

/** Perkiraan potongan voucher (server tetap menghitung ulang saat invoice dibuat). */
function voucherDiscount(v, amount, kind) {
  if (!v || (v.applies_to !== 'all' && v.applies_to !== kind) || amount < (v.min_amount || 0)) return 0;
  let d = v.type === 'percent' ? Math.floor(amount * Math.min(100, v.value) / 100) : v.value;
  if (v.type === 'percent' && v.max_discount) d = Math.min(d, v.max_discount);
  return Math.max(0, Math.min(d, amount - 1000));
}

/** Voucher ditolak server (kuota habis, kedaluwarsa, dsb.) → lepas dari Toko agar harga kembali normal. */
async function voucherGuard(fn, onChange) {
  try { return await fn(); } catch (error) {
    if (error.data?.field === 'voucher' && storeVoucher) { setStoreVoucher(null); onChange?.(); }
    throw error;
  }
}

function voucherBar(onChange) {
  if (storeVoucher) {
    const v = storeVoucher;
    return h('div', { class: 'voucher-bar is-applied' },
      h('span', { class: 'voucher-icon' }, icon('ticket')),
      h('div', { class: 'stack xs grow' },
        h('div', { class: 'row wrap' }, h('strong', { class: 'mono', text: v.code }), badge(v.label, 'success')),
        h('small', { class: 'muted', text: [v.description, v.min_amount ? 'min. pembelian ' + fmtMoney(v.min_amount) : null, v.ends_at ? 'berlaku s.d. ' + fmtDate(v.ends_at) : null].filter(Boolean).join(' · ') || 'Harga di bawah sudah termasuk potongan.' })),
      btn('Hapus', { icon: 'xmark', class: 'sm ghost', onClick: () => { setStoreVoucher(null); onChange(); } }));
  }
  const code = input('text', { maxLength: 32, placeholder: 'Punya kode voucher?', 'aria-label': 'Kode voucher', autocomplete: 'off', class: 'mono' });
  const apply = async () => {
    const value = code.value.trim();
    if (!value) { toast('Masukkan kode voucher.', 'warning'); return; }
    const r = await api('store_voucher_check', { code: value });
    setStoreVoucher(r.voucher);
    toast('Voucher ' + r.voucher.code + ' dipakai: ' + r.voucher.label + '.', 'success');
    onChange();
  };
  code.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); applyBtn.click(); } });
  const applyBtn = btn('Pakai', { icon: 'ticket', class: 'sm', onClick: apply });
  return h('div', { class: 'voucher-bar' }, h('span', { class: 'voucher-icon' }, icon('ticket')), code, applyBtn);
}

/** Ajakan beli token saat kuota paket habis (dipanggil dari chat). */
function storePrompt(message) {
  openModal({
    title: 'Kuota token habis', icon: 'coins', tone: 'warning', desc: message,
    body: h('p', { class: 'muted', text: 'Beli paket token untuk lanjut sekarang — token tambahan dipakai setelah kuota paket bulanan habis dan tidak hangus saat bulan berganti (sampai masa berlakunya).' }),
    actions: [
      { label: 'Nanti', class: 'ghost' },
      { label: 'Buka Toko', icon: 'store', class: 'primary', onClick: () => navigate('/?view=toko') },
    ],
  });
}

async function buyPack(pack, onChange) {
  const voucher = voucherDiscount(storeVoucher, pack.price_minor, 'tokens') ? storeVoucher.code : undefined;
  const result = await voucherGuard(() => api('store_buy_tokens', { pack_code: pack.code, voucher }), onChange);
  if (voucher) setStoreVoucher(null);
  if (result.mode === 'manual') { paymentDialog(result.invoice, onChange); onChange?.(); return; }
  if (/^https:\/\//.test(result.redirect_url || '')) { sessionStorage.setItem('chatai-checkout', result.order_id); location.href = result.redirect_url; }
}

function packCard(pack, data, onChange, baselinePerK) {
  const perK = pack.price_minor / (pack.tokens / 1000);
  const save = baselinePerK && perK < baselinePerK ? Math.round((1 - perK / baselinePerK) * 100) : 0;
  const can = data.workspace.can_buy && data.checkout_enabled;
  return h('article', { class: 'pack' + (pack.highlight ? ' is-highlight' : '') },
    pack.highlight ? h('span', { class: 'pack-ribbon', text: 'Terlaris' }) : null,
    h('div', { class: 'pack-head' }, h('span', { class: 'pack-icon' }, icon('coins')), h('strong', { text: pack.name })),
    h('div', { class: 'pack-tokens' }, h('strong', { text: fmtCompact(pack.tokens) }), h('span', { text: ' token' })),
    (() => {
      const d = voucherDiscount(storeVoucher, pack.price_minor, 'tokens');
      return d ? h('div', { class: 'pack-price' }, h('s', { class: 'muted', text: fmtMoney(pack.price_minor, pack.currency) }), ' ', fmtMoney(pack.price_minor - d, pack.currency), ' ', badge('−' + fmtMoney(d), 'success'))
        : h('div', { class: 'pack-price', text: fmtMoney(pack.price_minor, pack.currency) });
    })(),
    h('small', { class: 'muted', text: fmtMoney(Math.round(perK), pack.currency) + ' per 1.000 token' + (save >= 1 ? ' · hemat ' + save + '%' : '') }),
    pack.description ? h('p', { class: 'muted small', text: pack.description }) : null,
    h('ul', null,
      h('li', null, icon('check'), h('span', { text: fmtNum(pack.tokens) + ' token untuk seluruh anggota workspace' })),
      h('li', null, icon('check'), h('span', { text: pack.valid_days ? 'Berlaku ' + pack.valid_days + ' hari sejak pembayaran dikonfirmasi' : 'Tidak kedaluwarsa' })),
      h('li', null, icon('check'), h('span', { text: 'Dipakai otomatis setelah kuota paket bulanan habis' }))),
    btn(can ? 'Beli sekarang' : 'Beli', { icon: data.checkout_mode === 'midtrans' ? 'credit-card' : 'qrcode', class: 'block ' + (pack.highlight ? 'primary' : ''), disabled: !can, onClick: () => buyPack(pack, onChange) }));
}

function tokenSummary(data) {
  const p = data.plan_tokens;
  const w = data.wallet;
  const planBox = h('div', { class: 'store-stat' },
    h('small', { class: 'muted', text: 'Kuota paket ' + (data.subscription?.plan_name || 'Free') + ' · bulan ini' }),
    p.limit === null ? h('strong', { text: 'Tanpa batas' }) : h('strong', { text: fmtCompact(p.remaining) + ' tersisa' }),
    p.limit === null ? h('small', { class: 'muted', text: fmtNum(p.used) + ' token terpakai' }) : (() => {
      const meter = h('div', { class: 'meter' + (p.used >= p.limit ? ' danger' : p.used / p.limit > 0.8 ? ' warn' : '') }, h('i'));
      meter.firstChild.style.width = Math.min(100, p.used / Math.max(1, p.limit) * 100) + '%';
      return h('div', { class: 'stack xs' }, meter, h('small', { class: 'muted', text: fmtNum(p.used) + ' / ' + fmtNum(p.limit) + ' token · ' + (p.resets_at ? 'reset ' + fmtDate(p.resets_at) : p.period === 'cycle' ? 'siklus dimulai saat pemakaian pertama' : 'reset tiap awal bulan (WIB)') }));
    })());
  const walletBox = h('div', { class: 'store-stat' },
    h('small', { class: 'muted', text: 'Token tambahan (dari Toko)' }),
    h('strong', { class: w.balance > 0 ? '' : 'muted', text: fmtNum(w.balance) + ' token' }),
    h('small', { class: 'muted', text: w.next_expiry ? fmtNum(w.next_expiry.tokens) + ' token berakhir ' + fmtDate(w.next_expiry.expires_at, false) : w.balance > 0 ? 'Tidak kedaluwarsa' : 'Beli paket token bila kuota bulanan kurang' }));
  const exhausted = p.limit !== null && p.remaining <= 0 && w.balance <= 0;
  return h('div', { class: 'stack' },
    exhausted ? callout('warning', 'triangle-exclamation', 'Token workspace habis', 'Chat dan API workspace ini berhenti sampai Anda membeli paket token atau kuota bulanan direset.') : null,
    h('div', { class: 'grid cols-2 store-stats' }, planBox, walletBox));
}

async function showStorePage() {
  const body = pageShell('Toko', 'Kembali ke chat', '/');
  body.replaceChildren(skeletonRows(6));
  await checkCheckoutReturn();
  let tab = new URL(location.href).searchParams.get('tab') || 'token';
  const render = async () => {
    const data = await api('store_overview');
    const reload = () => render().catch(reportError);
    const tabs = [['token', 'Paket token', 'coins'], ['plan', 'Paket langganan', 'crown']];
    if (data.api_credit) tabs.push(['api', 'Saldo API', 'key']);
    if (!tabs.some(([k]) => k === tab)) tab = 'token';
    const seg = h('div', { class: 'seg store-tabs', role: 'tablist' }, tabs.map(([k, label, ic]) => h('button', {
      type: 'button', role: 'tab', class: tab === k ? 'is-active' : '', 'aria-selected': String(tab === k),
      onclick: () => { tab = k; const u = new URL(location.href); u.searchParams.set('tab', k); history.replaceState(history.state, '', u.pathname + u.search); reload(); },
    }, icon(ic), label)));

    const notices = [];
    if (!data.workspace.can_buy) notices.push(callout('info', 'lock', 'Hanya owner/admin workspace yang dapat membeli', 'Anda anggota "' + data.workspace.name + '". Minta owner workspace membeli paket atau token, atau pindah ke workspace milik Anda.'));
    else if (!data.checkout_enabled) notices.push(callout('warning', 'credit-card', 'Pembayaran belum aktif', 'Admin belum mengatur QRIS / rekening bank. Pembelian dibuka setelah pembayaran diaktifkan.'));
    else if (data.checkout_mode === 'manual') notices.push(callout('info', 'qrcode', 'Bayar dengan QRIS atau transfer bank', 'Pilih paket → bayar via QRIS (DANA, GoPay, OVO, ShopeePay, m-banking) atau transfer → unggah bukti. Pesanan aktif setelah diverifikasi admin.'));

    let content;
    if (tab === 'plan') {
      const billing = data;
      content = h('div', { class: 'stack' },
        h('p', { class: 'muted', text: 'Paket langganan berlaku untuk workspace "' + data.workspace.name + '": kuota token bulanan, lampiran, anggota, dan fitur lainnya.' }),
        h('div', { class: 'plan-grid' }, data.plans.map((plan) => planCard(plan, data.subscription?.plan_code, data.workspace.can_buy ? checkoutButtons(plan, Object.assign({}, billing, { voucher: storeVoucher }), data.subscription?.plan_code, reload) : null))));
    } else if (tab === 'api') {
      content = card('Saldo API', 'Layanan API dibayar per token dari saldo rupiah workspace.', h('div', { class: 'stack' },
        h('div', { class: 'balance-head' }, h('div', { class: 'stack xs' }, h('small', { class: 'muted', text: 'Saldo API workspace' }), h('strong', { class: 'balance-value', text: fmtMicros(data.api_credit.balance_micros) })),
          btn('Top up di halaman API', { icon: 'wallet', class: 'primary', onClick: () => navigate('/?view=api') }))));
    } else {
      const baseline = data.packs.length ? Math.max(...data.packs.map((p) => p.price_minor / (p.tokens / 1000))) : 0;
      content = data.packs.length
        ? h('div', { class: 'pack-grid' }, data.packs.map((p) => packCard(p, data, reload, baseline)))
        : emptyState('coins', 'Belum ada paket token', 'Admin belum menambahkan paket token.');
    }

    const orders = data.orders.length ? card('Pesanan saya', 'Invoice workspace ini, terbaru di atas.', table([
      { label: 'Invoice', render: (r) => h('div', { class: 'stack xs' }, h('code', { class: 'mono', text: r.invoice_number }), h('small', { class: 'muted', text: fmtDate(r.created_at) })) },
      { label: 'Pesanan', render: (r) => orderCell(r) },
      { label: 'Jumlah', num: true, render: (r) => fmtMoney(r.amount_minor, r.currency) },
      { label: 'Status', render: (r) => r.gateway === 'manual' ? badge(...PAY_STATE[invoiceState(r)]) : badge({ paid: 'Lunas', open: 'Menunggu bayar', void: 'Batal', refunded: 'Refund' }[r.status] || r.status, { paid: 'success', open: 'info' }[r.status] || '') },
      { label: '', render: (r) => ['paid', 'refunded'].includes(r.status) ? receiptBtn(r.invoice_number) : r.gateway === 'manual' ? btn(r.status === 'open' && !r.proof_uploaded_at ? 'Bayar' : 'Detail', { icon: r.status === 'open' && !r.proof_uploaded_at ? 'qrcode' : 'receipt', class: 'sm ' + (r.status === 'open' && !r.proof_uploaded_at ? 'primary' : 'ghost'), onClick: () => openInvoice(r.invoice_number, reload) })
        : r.status === 'open' && /^https:\/\//.test(r.checkout_url || '') ? h('a', { class: 'btn sm primary', href: r.checkout_url, rel: 'noopener' }, icon('credit-card'), h('span', { text: 'Lanjutkan bayar' })) : null },
    ], data.orders)) : null;

    const historyCard = data.wallet.history.length ? card('Riwayat token tambahan', 'Token dipakai dari yang paling cepat kedaluwarsa.', table([
      { label: 'Tanggal', render: (g) => fmtDate(g.created_at, false) },
      { label: 'Sumber', render: (g) => h('div', { class: 'stack xs' }, h('span', { text: g.kind === 'purchase' ? (g.pack || 'Paket token') : 'Dari admin' }), g.note && g.kind !== 'purchase' ? h('small', { class: 'muted', text: g.note }) : null) },
      { label: 'Token', num: true, render: (g) => h('strong', { class: g.tokens < 0 ? 'neg' : '', text: (g.tokens > 0 ? '+' : '') + fmtNum(g.tokens) }) },
      { label: 'Sisa', num: true, render: (g) => g.tokens > 0 ? fmtNum(g.tokens_left) : '—' },
      { label: 'Berlaku s.d.', render: (g) => g.tokens < 0 ? '—' : g.expires_at ? fmtDate(g.expires_at, false) : 'Selamanya' },
      { label: 'Status', render: (g) => badge(...(GRANT_STATE[g.state] || [g.state, ''])) },
    ], data.wallet.history)) : null;

    body.replaceChildren(h('div', { class: 'stack lg store-page' },
      h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'Toko' }), h('p', null, 'Workspace ', h('strong', { text: data.workspace.name }), ' · paket ', badge(data.subscription?.plan_name || 'Free', 'accent', true)))),
      tokenSummary(data), ...notices, data.workspace.can_buy && data.checkout_enabled && tab !== 'api' ? voucherBar(reload) : null, seg, content, orders, historyCard));
  };
  await render();
}

/* ---------- admin: katalog & penjualan */

function packDialog(pack, ctx) {
  const v = (x) => (x === null || x === undefined ? '' : String(x));
  const name = input('text', { value: v(pack?.name), maxLength: 80, required: true, placeholder: 'mis. Paket Populer' });
  const code = input('text', { value: v(pack?.code), maxLength: 39, required: true, placeholder: 'token-1m', pattern: '[a-z0-9][a-z0-9-]+' });
  const tokens = input('number', { value: v(pack?.tokens), min: 1000, step: 1000, required: true, 'aria-label': 'Jumlah token' });
  const price = input('number', { value: v(pack?.price_minor), min: 1000, step: 500, required: true, 'aria-label': 'Harga (Rp)' });
  const days = input('number', { value: v(pack?.valid_days), min: 1, max: 3650, placeholder: 'kosong = tidak kedaluwarsa', 'aria-label': 'Masa berlaku (hari)' });
  const sort = input('number', { value: v(pack?.sort_order ?? 0), step: 1, 'aria-label': 'Urutan' });
  const desc = input('text', { value: v(pack?.description), maxLength: 255, placeholder: 'Keterangan singkat di kartu paket' });
  const highlight = switchEl(pack?.highlight, null, 'Tandai "Terlaris"');
  const active = switchEl(pack ? pack.active : true, null, 'Aktif (tampil di Toko)');
  const preview = h('small', { class: 'muted' });
  const upd = () => { const t = Number(tokens.value), p = Number(price.value); preview.textContent = t > 0 && p > 0 ? '≈ ' + fmtMoney(Math.round(p / (t / 1000))) + ' per 1.000 token' : ''; };
  tokens.addEventListener('input', upd); price.addEventListener('input', upd); upd();
  if (!pack) name.addEventListener('input', () => { if (!code.dataset.touched) code.value = name.value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 39); });
  code.addEventListener('input', () => { code.dataset.touched = '1'; });
  openModal({
    title: pack ? 'Ubah paket token' : 'Paket token baru', icon: 'coins',
    desc: 'Token paket dipakai setelah kuota token paket langganan bulan itu habis.',
    body: [h('div', { class: 'settings-grid' }, field('Nama', name), field('Kode', code, 'Huruf kecil, angka, tanda hubung.'), field('Jumlah token', tokens), field('Harga (Rp)', price), field('Masa berlaku (hari)', days, 'Kosong = tidak kedaluwarsa.'), field('Urutan', sort),
      (() => { const f = field('Deskripsi', desc); f.classList.add('span-2'); return f; })()), preview, h('div', { class: 'row wrap' }, highlight, active)],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
        await api('admin_token_pack_save', { id: pack?.id, name: name.value.trim(), code: code.value.trim(), tokens: Number(tokens.value), price_minor: Number(price.value),
          valid_days: days.value === '' ? null : Number(days.value), sort_order: Number(sort.value) || 0, description: desc.value.trim(), highlight: highlight.input.checked, active: active.input.checked });
        toast('Paket token disimpan.', 'success');
        ctx.reload();
      } },
    ],
  });
}

function tokenAdjustDialog(w, ctx) {
  const amount = input('number', { step: 1000, required: true, placeholder: 'mis. 100000 atau -50000', 'aria-label': 'Jumlah token' });
  const days = input('number', { min: 1, max: 3650, placeholder: 'kosong = tidak kedaluwarsa', 'aria-label': 'Masa berlaku (hari)' });
  const note = input('text', { maxLength: 255, required: true, placeholder: 'Alasan (tampil di riwayat pelanggan)' });
  openModal({
    title: 'Sesuaikan token · ' + w.name, icon: 'coins', desc: 'Saldo token tambahan saat ini ' + fmtNum(w.balance) + '. Angka negatif mengurangi saldo.',
    body: h('div', { class: 'settings-grid' }, field('Jumlah token', amount), field('Masa berlaku (hari)', days, 'Hanya untuk penambahan.'), (() => { const f = field('Catatan', note); f.classList.add('span-2'); return f; })()),
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
        const r = await api('admin_token_adjust', { workspace_uuid: w.uuid, tokens: Math.round(Number(amount.value)), valid_days: days.value === '' ? null : Number(days.value), note: note.value.trim() });
        toast('Saldo token ' + w.name + ' sekarang ' + fmtNum(r.balance) + '.', 'success');
        ctx.reload();
      } },
    ],
  });
}

const VOUCHER_STATE = { active: ['Aktif', 'success'], scheduled: ['Terjadwal', 'info'], ended: ['Berakhir', ''], exhausted: ['Kuota habis', 'warning'], inactive: ['Nonaktif', ''] };
const toLocalInput = utcToWibInput; // input tanggal memakai WIB
const fromLocalInput = wibInputToUtc;

function voucherDialog(v, ctx) {
  const val = (x) => (x === null || x === undefined ? '' : String(x));
  const code = input('text', { value: val(v?.code), maxLength: 32, required: true, placeholder: 'HEMAT20', class: 'mono', pattern: '[A-Za-z0-9][A-Za-z0-9_-]{2,31}' });
  code.addEventListener('input', () => { code.value = code.value.toUpperCase().replace(/[^A-Z0-9_-]/g, ''); });
  const type = selectEl([['percent', 'Persen (%)'], ['fixed', 'Nominal (Rp)']], v?.type || 'percent', { 'aria-label': 'Jenis diskon' });
  const value = input('number', { value: val(v?.value), min: 1, required: true, 'aria-label': 'Nilai diskon' });
  const maxDisc = input('number', { value: val(v?.max_discount), min: 0, step: 500, placeholder: 'tanpa batas', 'aria-label': 'Potongan maksimum (Rp)' });
  const minAmt = input('number', { value: val(v?.min_amount || ''), min: 0, step: 1000, placeholder: '0', 'aria-label': 'Minimal pembelian (Rp)' });
  const applies = selectEl([['all', 'Paket langganan & paket token'], ['subscription', 'Paket langganan saja'], ['tokens', 'Paket token saja']], v?.applies_to || 'all', { 'aria-label': 'Berlaku untuk' });
  const starts = input('datetime-local', { value: toLocalInput(v?.starts_at), 'aria-label': 'Mulai berlaku' });
  const ends = input('datetime-local', { value: toLocalInput(v?.ends_at), 'aria-label': 'Berakhir' });
  const maxUses = input('number', { value: val(v?.max_uses), min: 1, placeholder: 'tanpa batas', 'aria-label': 'Batas pemakaian total' });
  const perWs = input('number', { value: v ? val(v.max_per_workspace) : '1', min: 1, placeholder: 'tanpa batas', 'aria-label': 'Batas per workspace' });
  const desc = input('text', { value: val(v?.description), maxLength: 255, placeholder: 'mis. Promo akhir tahun' });
  const active = switchEl(v ? v.active : true, null, 'Aktif');
  const maxField = field('Potongan maksimum (Rp)', maxDisc, 'Untuk diskon persen.');
  const syncType = () => { maxField.hidden = type.value !== 'percent'; value.max = type.value === 'percent' ? 100 : ''; value.placeholder = type.value === 'percent' ? 'mis. 20' : 'mis. 10000'; };
  type.addEventListener('change', syncType); syncType();
  const span = (f) => { f.classList.add('span-2'); return f; };
  openModal({
    title: v ? 'Ubah voucher ' + v.code : 'Voucher baru', icon: 'ticket',
    desc: 'Satu pemakaian dihitung saat invoice dibuat; invoice yang batal/kedaluwarsa mengembalikan kuota. Total bayar setelah diskon minimal Rp 1.000.',
    body: [h('div', { class: 'settings-grid' },
      field('Kode', code, 'Huruf besar, angka, - atau _.'), field('Berlaku untuk', applies),
      field('Jenis diskon', type), field('Nilai', value), maxField, field('Minimal pembelian (Rp)', minAmt),
      field('Mulai berlaku', starts, 'Kosong = langsung.'), field('Berakhir', ends, 'Kosong = tanpa batas waktu.'),
      field('Batas pemakaian total', maxUses, 'Kosong = tanpa batas.'), field('Batas per workspace', perWs, 'Kosong = tanpa batas.'),
      span(field('Keterangan', desc))), active],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Simpan', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
        const num = (el) => (el.value === '' ? null : Number(el.value));
        await api('admin_voucher_save', { id: v?.id, code: code.value.trim(), type: type.value, value: Number(value.value), max_discount: type.value === 'percent' ? num(maxDisc) : null,
          min_amount: num(minAmt) || 0, applies_to: applies.value, starts_at: fromLocalInput(starts.value), ends_at: fromLocalInput(ends.value),
          max_uses: num(maxUses), max_per_workspace: num(perWs), description: desc.value.trim(), active: active.input.checked });
        toast('Voucher ' + code.value.trim() + ' disimpan.', 'success');
        ctx.reload();
      } },
    ],
  });
}

function voucherCard(vouchers, ctx) {
  const addBtn = btn('Voucher baru', { icon: 'plus', class: 'primary sm', onClick: () => voucherDialog(null, ctx) });
  return card('Voucher', 'Kode diskon dengan batas waktu dan batas pemakaian. Pelanggan memasukkan kode di halaman Toko.', vouchers.length ? table([
    { label: 'Kode', render: (v) => h('div', { class: 'stack xs' }, h('strong', { class: 'mono', text: v.code }), h('small', { class: 'muted', text: v.label + (v.min_amount ? ' · min. ' + fmtMoney(v.min_amount) : '') })) },
    { label: 'Masa berlaku', render: (v) => h('small', { text: (v.starts_at ? fmtDate(v.starts_at) : 'Sekarang') + ' → ' + (v.ends_at ? fmtDate(v.ends_at) : 'tanpa batas') }) },
    { label: 'Dipakai', num: true, render: (v) => h('div', { class: 'stack xs' }, h('strong', { text: fmtNum(v.used) + (v.max_uses ? ' / ' + fmtNum(v.max_uses) : '') }), h('small', { class: 'muted', text: (v.max_per_workspace ? 'maks. ' + v.max_per_workspace + '×/workspace' : 'tanpa batas/workspace') })) },
    { label: 'Lunas · diskon', num: true, render: (v) => h('div', { class: 'stack xs' }, h('span', { text: fmtNum(v.paid) + ' lunas' }), h('small', { class: 'muted', text: '−' + fmtMoney(v.discount_total) })) },
    { label: 'Status', render: (v) => badge(...(VOUCHER_STATE[v.state] || [v.state, ''])) },
    { label: '', render: (v) => h('div', { class: 'row end' },
      switchEl(v.active, async (on) => { await api('admin_voucher_save', Object.assign({}, v, { active: on })); toast(on ? 'Voucher diaktifkan.' : 'Voucher dinonaktifkan.', 'success'); ctx.reload(); }, null, { ariaLabel: 'Aktif: ' + v.code }),
      iconBtn('pen', 'Ubah ' + v.code, () => voucherDialog(v, ctx), 'sm'),
      iconBtn('trash', 'Hapus ' + v.code, async () => {
        if (!await confirmDialog({ title: 'Hapus voucher ' + v.code + '?', text: 'Voucher yang sudah dipakai tidak bisa dihapus — nonaktifkan saja.', confirmLabel: 'Hapus', danger: true })) return;
        await api('admin_voucher_delete', { id: v.id });
        toast('Voucher dihapus.', 'success');
        ctx.reload();
      }, 'sm')) },
  ], vouchers) : emptyState('ticket', 'Belum ada voucher', 'Buat kode promo, mis. diskon 20% untuk 100 pembeli pertama sampai akhir bulan.'), addBtn);
}

async function adminStore(ctx) {
  const data = await api('admin_store');
  const s = data.sales;
  const total = s.subscription.amount + s.tokens.amount + s.topup.amount;
  const kpis = h('div', { class: 'kpis' },
    kpi('Penjualan ' + data.month, fmtMoney(total), (s.subscription.count + s.tokens.count + s.topup.count) + ' pembayaran lunas', 'sack-dollar', 'ok'),
    kpi('Paket langganan', fmtMoney(s.subscription.amount), s.subscription.count + ' terjual', 'crown'),
    kpi('Paket token', fmtMoney(s.tokens.amount), s.tokens.count + ' terjual', 'coins', 'warn'),
    kpi('Top up saldo API', fmtMoney(s.topup.amount), s.topup.count + ' transaksi', 'wallet'));
  const review = data.awaiting_review ? h('div', { class: 'stack' }, callout('warning', 'hourglass-half', data.awaiting_review + ' bukti bayar menunggu verifikasi', 'Konfirmasi di halaman Pembayaran agar paket/token pelanggan aktif.'),
    h('div', null, btn('Buka Pembayaran', { icon: 'qrcode', class: 'sm primary', onClick: () => navigate(adminPath('payments')) }))) : null;
  const addBtn = btn('Paket token baru', { icon: 'plus', class: 'primary sm', onClick: () => packDialog(null, ctx) });
  const packs = card('Katalog paket token', 'Tampil di halaman Toko pelanggan. Token paket dipakai setelah kuota paket bulanan habis.', data.packs.length ? table([
    { label: 'Paket', render: (p) => h('div', { class: 'stack xs' }, h('div', { class: 'row' }, h('strong', { text: p.name }), p.highlight ? badge('Terlaris', 'warning') : null, p.active ? null : badge('Nonaktif', '')), h('small', { class: 'muted mono', text: p.code })) },
    { label: 'Token', num: true, render: (p) => fmtNum(p.tokens) },
    { label: 'Harga', num: true, render: (p) => h('div', { class: 'stack xs' }, h('strong', { text: fmtMoney(p.price_minor, p.currency) }), h('small', { class: 'muted', text: fmtMoney(Math.round(p.price_minor / (p.tokens / 1000))) + '/1rb' })) },
    { label: 'Berlaku', render: (p) => p.valid_days ? p.valid_days + ' hari' : 'Selamanya' },
    { label: 'Terjual', num: true, render: (p) => h('div', { class: 'stack xs' }, h('span', { text: fmtNum(p.sold) }), h('small', { class: 'muted', text: fmtMoney(p.revenue) })) },
    { label: '', render: (p) => h('div', { class: 'row end' },
      switchEl(p.active, async (on) => { await api('admin_token_pack_save', Object.assign({}, p, { active: on })); toast(on ? 'Paket diaktifkan.' : 'Paket dinonaktifkan.', 'success'); }, null, { ariaLabel: 'Aktif: ' + p.name }),
      iconBtn('pen', 'Ubah ' + p.name, () => packDialog(p, ctx), 'sm'),
      iconBtn('trash', 'Hapus ' + p.name, async () => {
        if (!await confirmDialog({ title: 'Hapus paket "' + p.name + '"?', text: 'Riwayat pembelian tetap tersimpan. Untuk menyembunyikan sementara, cukup nonaktifkan.', confirmLabel: 'Hapus', danger: true })) return;
        await api('admin_token_pack_delete', { id: p.id });
        toast('Paket dihapus.', 'success');
        ctx.reload();
      }, 'sm')) },
  ], data.packs) : emptyState('coins', 'Belum ada paket token', 'Tambahkan paket agar pelanggan bisa membeli token.'), addBtn);
  const wallets = data.wallets.filter((w) => w.total > 0 || w.balance > 0);
  const search = input('search', { placeholder: 'Cari workspace…', 'aria-label': 'Cari workspace' });
  const walletHolder = h('div');
  const renderWallets = () => {
    const q = search.value.trim().toLowerCase();
    const rows = (q ? data.wallets.filter((w) => (w.name + ' ' + (w.owner || '')).toLowerCase().includes(q)) : wallets).slice(0, 50);
    walletHolder.replaceChildren(rows.length ? table([
      { label: 'Workspace', render: (w) => h('div', { class: 'stack xs' }, h('strong', { text: w.name }), h('small', { class: 'muted', text: w.owner || '—' })) },
      { label: 'Saldo token', num: true, render: (w) => h('strong', { text: fmtNum(w.balance) }) },
      { label: 'Total dibeli/diberi', num: true, render: (w) => fmtNum(w.total) },
      { label: 'Kedaluwarsa terdekat', render: (w) => w.next_expiry ? fmtDate(w.next_expiry, false) : '—' },
      { label: '', render: (w) => btn('Sesuaikan', { icon: 'sliders', class: 'sm ghost', onClick: () => tokenAdjustDialog(w, ctx) }) },
    ], rows) : emptyState('coins', q ? 'Workspace tidak ditemukan' : 'Belum ada workspace dengan token tambahan', q ? null : 'Cari workspace untuk memberi token bonus.'));
  };
  search.addEventListener('input', renderWallets);
  renderWallets();
  const recent = data.recent.length ? card('Penjualan terbaru', null, table([
    { label: 'Waktu', render: (r) => fmtDate(r.paid_at) },
    { label: 'Workspace', render: (r) => r.workspace },
    { label: 'Pesanan', render: (r) => orderCell(r) },
    { label: 'Jumlah', num: true, render: (r) => fmtMoney(r.amount_minor, r.currency) },
    { label: 'Metode', render: (r) => badge(r.gateway === 'manual' ? 'QRIS/transfer' : 'Midtrans', '', true) },
    { label: '', render: (r) => receiptBtn(r.invoice_number, true) },
  ], data.recent)) : null;
  return [kpis, review, packs, voucherCard(data.vouchers || [], ctx), card('Saldo token workspace', 'Beri token bonus atau koreksi saldo pelanggan.', h('div', { class: 'stack' }, search, walletHolder)), recent];
}
/* ---------------------------------------------------------------- dasbor member: ringkasan workspace aktif */

const DASH_FEATURES = ['attachments', 'attachment_bytes', 'ocr', 'generated_documents', 'image_generation', 'web_research', 'api_access', 'members'];
const SUB_STATUS = { trialing: ['Masa uji coba', 'info'], active: ['Aktif', 'success'], past_due: ['Menunggu pembayaran', 'warning'], grace: ['Masa tenggang', 'warning'], canceled: ['Dibatalkan', ''], expired: ['Berakhir', ''] };

/** Grafik batang token harian: milik sendiri (aksen) di atas anggota lain (abu-abu), dengan tooltip & tabel. */
function dailyChart(days) {
  const max = Math.max(1, ...days.map((d) => d.tokens));
  const team = days.some((d) => d.tokens > d.mine);
  const tip = h('div', { class: 'daychart-tip', hidden: true, role: 'status' });
  const cols = days.map((d, i) => {
    const others = Math.max(0, d.tokens - d.mine);
    const mine = h('i', { class: 'mine' });
    const rest = h('i', { class: 'rest' });
    mine.style.height = (d.mine / max * 100) + '%';
    rest.style.height = (others / max * 100) + '%';
    const label = fmtDate(d.date + 'T00:00:00Z', false) + ': ' + fmtNum(d.tokens) + ' token · ' + fmtNum(d.requests) + ' request' + (team ? ' (saya ' + fmtNum(d.mine) + ')' : '');
    (others > 0 ? rest : mine).classList.add('top');
    const col = h('div', { class: 'daychart-col' + (d.tokens ? '' : ' is-empty'), tabindex: '0', 'aria-label': label },
      h('div', { class: 'daychart-stack' + (others > 0 && d.mine > 0 ? ' split' : '') }, mine, rest));
    const show = () => {
      tip.replaceChildren(h('strong', { text: fmtDate(d.date + 'T00:00:00Z', false) }),
        h('span', { text: fmtNum(d.tokens) + ' token · ' + fmtNum(d.requests) + ' request' }),
        team ? h('span', { class: 'muted', text: 'Saya ' + fmtNum(d.mine) + ' · anggota lain ' + fmtNum(others) }) : null);
      tip.hidden = false;
      tip.style.left = ((i + 0.5) / days.length * 100) + '%';
      tip.classList.toggle('to-left', i > days.length * 0.7);
      tip.classList.toggle('to-right', i < days.length * 0.3);
    };
    col.addEventListener('mouseenter', show);
    col.addEventListener('focus', show);
    col.addEventListener('mouseleave', () => { tip.hidden = true; });
    col.addEventListener('blur', () => { tip.hidden = true; });
    return col;
  });
  const axis = h('div', { class: 'daychart-axis' }, [0, Math.floor(days.length / 2), days.length - 1].map((i) => h('span', { text: fmtDate(days[i].date + 'T00:00:00Z', false) })));
  const table = h('details', { class: 'daychart-table' }, h('summary', { text: 'Lihat sebagai tabel' }),
    h('div', { class: 'table-wrap' }, h('table', { class: 'table' },
      h('thead', null, h('tr', null, h('th', { text: 'Tanggal (WIB)' }), h('th', { text: 'Token' }), team ? h('th', { text: 'Saya' }) : null, h('th', { text: 'Request' }))),
      h('tbody', null, days.slice().reverse().filter((d) => d.tokens || d.requests).map((d) => h('tr', null,
        h('td', { text: fmtDate(d.date + 'T00:00:00Z', false) }), h('td', { class: 'num', text: fmtNum(d.tokens) }), team ? h('td', { class: 'num', text: fmtNum(d.mine) }) : null, h('td', { class: 'num', text: fmtNum(d.requests) })))))));
  return h('div', { class: 'stack' },
    team ? h('div', { class: 'legend' }, h('span', null, h('i', { class: 'dl-mine' }), 'Saya'), h('span', null, h('i', { class: 'dl-rest' }), 'Anggota lain')) : null,
    h('div', { class: 'daychart', role: 'img', 'aria-label': 'Pemakaian token harian ' + days.length + ' hari terakhir, tertinggi ' + fmtNum(max) + ' token' },
      h('div', { class: 'daychart-max', text: fmtCompact(max) }), h('div', { class: 'daychart-cols' }, cols), tip),
    axis, days.some((d) => d.tokens || d.requests) ? table : null);
}

function usageRow(f) {
  const [label, ic] = FEATURE_LABELS[f.key] || [f.key, 'circle'];
  const fmt = f.key === 'attachment_bytes' ? fmtBytes : fmtNum;
  const unit = f.key === 'members' ? '' : '/bulan';
  let value;
  let meter = null;
  if (!f.enabled) value = h('span', { class: 'muted', text: 'Tidak termasuk paket' });
  else if (f.limit === null) value = h('span', null, fmt(f.used), h('small', { class: 'muted', text: ' · tanpa batas' }));
  else {
    const pct = f.used / Math.max(1, f.limit) * 100;
    meter = h('div', { class: 'meter' + (pct >= 100 ? ' danger' : pct >= 80 ? ' warn' : '') }, h('i'));
    meter.firstChild.style.width = Math.min(100, pct) + '%';
    value = h('span', null, fmt(f.used), h('small', { class: 'muted', text: ' / ' + fmt(f.limit) + unit }));
  }
  return h('div', { class: 'usage-row' + (f.enabled ? '' : ' is-off') },
    h('div', { class: 'usage-head' }, h('span', null, icon(ic), ' ', label), value), meter);
}

function dashKpis(d) {
  const sub = d.subscription;
  const p = d.plan_tokens;
  const w = d.wallet;
  const [stLabel] = SUB_STATUS[sub.status] || [sub.status];
  const planSub = sub.plan_code === 'free' ? 'Paket gratis' : sub.period_end
    ? (sub.days_left < 0 ? 'Berakhir ' : (sub.status === 'grace' ? 'Tenggang s.d. ' : 'Berlaku s.d. ')) + fmtDate(sub.period_end, false) + (sub.days_left >= 0 ? ' · ' + sub.days_left + ' hari lagi' : '') : stLabel;
  const left = p.limit === null ? null : p.remaining + w.balance;
  return h('div', { class: 'kpis' },
    kpi('Paket', sub.plan_name, planSub, 'crown', sub.status === 'grace' || sub.status === 'past_due' ? 'amber' : ''),
    kpi('Token tersisa', left === null ? 'Tanpa batas' : fmtCompact(left), p.limit === null ? fmtNum(p.used) + ' token terpakai bulan ini' : 'Paket ' + fmtCompact(p.used) + ' / ' + fmtCompact(p.limit) + (w.balance ? ' · +' + fmtCompact(w.balance) + ' tambahan' : '') + (p.resets_at ? ' · reset ' + fmtDate(p.resets_at, false) : p.period === 'cycle' ? ' · siklus belum dimulai' : ''), 'coins', left !== null && left <= 0 ? 'amber' : 'green'),
    kpi('Pemakaian saya', fmtCompact(d.me.tokens) + ' token', fmtNum(d.me.messages) + ' pesan · ' + fmtNum(d.me.requests) + ' request bulan ini', 'chart-simple', 'blue'),
    kpi('Token tambahan', fmtCompact(w.balance), w.next_expiry ? fmtCompact(w.next_expiry.tokens) + ' berakhir ' + fmtDate(w.next_expiry.expires_at, false) : 'Dari paket token di Toko', 'wallet'));
}

function dashNotices(d) {
  const out = [];
  const p = d.plan_tokens;
  const sub = d.subscription;
  if (p.limit !== null && p.remaining <= 0 && d.wallet.balance <= 0) {
    out.push(callout('warning', 'triangle-exclamation', 'Token workspace habis', 'Chat dan API berhenti sampai Anda membeli paket token atau kuota direset awal bulan.'));
  } else if (p.limit !== null && p.remaining / Math.max(1, p.limit) < 0.15 && d.wallet.balance <= 0) {
    out.push(callout('info', 'gauge-high', 'Kuota token hampir habis', 'Sisa ' + fmtNum(p.remaining) + ' token bulan ini. Beli paket token agar chat tidak terhenti.'));
  }
  if (sub.status === 'grace' || sub.status === 'past_due') out.push(callout('warning', 'clock', 'Paket ' + sub.plan_name + ' dalam masa tenggang', 'Perpanjang sebelum ' + fmtDate(sub.period_end, false) + ' agar tidak kembali ke paket Free.'));
  else if (sub.plan_code !== 'free' && sub.days_left !== null && sub.days_left >= 0 && sub.days_left <= 7) out.push(callout('info', 'calendar', 'Paket berakhir ' + (sub.days_left === 0 ? 'hari ini' : sub.days_left + ' hari lagi'), 'Perpanjang paket ' + sub.plan_name + ' di halaman Workspace agar layanan tidak terputus.'));
  if (d.open_invoices) out.push(callout('info', 'qrcode', d.open_invoices + ' tagihan menunggu pembayaran', 'Selesaikan pembayaran lalu unggah bukti agar pesanan diproses.'));
  return out;
}

function recentCard(d) {
  const rows = d.recent.length ? h('div', { class: 'list-rows' }, d.recent.map((c) => h('a', { class: 'list-row link-row', href: conversationUrl(c.uuid), onclick: (e) => { e.preventDefault(); navigate(conversationUrl(c.uuid)); } },
    h('div', { class: 'lr-icon' }, icon(Number(c.pinned) ? 'thumbtack' : 'message')),
    h('div', { class: 'lr-text' }, h('strong', { text: c.title || 'Percakapan tanpa judul' }), h('small', { text: relTime(c.updated_at) })),
    icon('chevron-right'))))
    : emptyState('comments', 'Belum ada percakapan', 'Mulai chat pertama Anda.');
  return card('Percakapan terakhir', fmtNum(d.me.conversations) + ' percakapan di workspace ini', h('div', null, rows),
    btn('Chat baru', { icon: 'pen-to-square', class: 'sm', onClick: () => navigate('/') }));
}

function invoicesCard(d, reload) {
  if (!d.workspace.can_buy) {
    return card('Tagihan', 'Hanya owner/admin workspace yang mengelola pembayaran.', h('div', null,
      emptyState('lock', 'Dikelola owner workspace', 'Minta owner "' + d.workspace.name + '" untuk membeli paket atau token.')));
  }
  const rows = d.invoices.length ? h('div', { class: 'list-rows' }, d.invoices.map((r) => {
    const st = invoiceState(r);
    const [label, tone] = PAY_STATE[st] || [st, ''];
    const action = st === 'paid' ? receiptBtn(r.invoice_number)
      : r.status === 'open' && r.gateway === 'manual' ? btn(r.proof_uploaded_at ? 'Detail' : 'Bayar', { icon: r.proof_uploaded_at ? 'receipt' : 'qrcode', class: 'sm ' + (r.proof_uploaded_at ? 'ghost' : 'primary'), onClick: () => openInvoice(r.invoice_number, reload) })
        : null;
    return h('div', { class: 'list-row' },
      h('div', { class: 'lr-text' }, h('strong', { text: orderLabel(r) }), h('small', null, fmtMoney(r.amount_minor, r.currency) + ' · ' + fmtDate(r.created_at, false) + ' · ', badge(label, tone))),
      action);
  })) : emptyState('receipt', 'Belum ada tagihan', 'Pesanan paket dan token akan muncul di sini.');
  return card('Tagihan terbaru', '5 pesanan terakhir workspace', h('div', null, rows),
    btn('Semua', { icon: 'arrow-right', class: 'sm ghost', onClick: () => navigate('/?view=workspace') }));
}

function apiCard(d) {
  const a = d.api;
  const rows = [];
  const status = !a.service ? ['Layanan dinonaktifkan admin', 'warning'] : a.enabled ? [a.credit ? 'Aktif · bayar dari saldo' : 'Aktif', 'success'] : ['Tidak termasuk paket', ''];
  rows.push(h('div', { class: 'usage-head' }, h('span', null, icon('plug'), ' Status'), badge(status[0], status[1])));
  rows.push(h('div', { class: 'usage-head' }, h('span', null, icon('key'), ' API key aktif'), h('span', { text: fmtNum(a.keys) })));
  rows.push(h('div', { class: 'usage-head' }, h('span', null, icon('arrow-right-arrow-left'), ' Request bulan ini'),
    h('span', null, fmtNum(a.requests), a.enabled && a.limit !== null ? h('small', { class: 'muted', text: ' / ' + fmtNum(a.limit) }) : null)));
  if (a.credit) rows.push(h('div', { class: 'usage-head' }, h('span', null, icon('wallet'), ' Saldo API'), h('strong', { text: fmtMicros(a.credit.balance_micros) })));
  return card('API & developer', 'Akses model lewat endpoint /v1 kompatibel OpenAI.', h('div', { class: 'stack' }, rows),
    btn('Kelola', { icon: 'arrow-right', class: 'sm ghost', onClick: () => navigate('/?view=api') }));
}

async function showDashboardPage() {
  const body = pageShell('Dasbor', 'Kembali ke chat', '/');
  body.classList.add('dash-page');
  body.replaceChildren(skeletonRows(6));
  const render = async () => {
    const d = await api('member_dashboard');
    const reload = () => render().catch(reportError);
    const name = d.user.email.split('@')[0];
    const total = d.daily.reduce((s, x) => s + x.tokens, 0);
    const features = DASH_FEATURES.map((k) => d.features.find((f) => f.key === k)).filter(Boolean);
    body.replaceChildren(
      h('div', { class: 'section-title' },
        h('div', null, h('h2', { text: 'Halo, ' + name }),
          h('p', null, 'Workspace ', h('strong', { text: d.workspace.name }), ' · peran ' + d.workspace.role + ' · ' + fmtNum(d.workspace.members) + ' anggota')),
        h('div', { class: 'row wrap' },
          btn('Toko', { icon: 'store', onClick: () => navigate('/?view=toko') }),
          btn('Chat baru', { icon: 'pen-to-square', class: 'primary', onClick: () => navigate('/') }))),
      ...dashNotices(d),
      dashKpis(d),
      card('Pemakaian token 30 hari', fmtNum(total) + ' token di workspace ini · tanggal WIB', h('div', null, dailyChart(d.daily))),
      h('div', { class: 'grid cols-2' },
        card('Kuota paket periode ini', 'Paket ' + d.subscription.plan_name + ' · ' + periodText(d.period), h('div', { class: 'stack' }, features.map(usageRow)),
          btn('Lihat paket', { icon: 'arrow-up-right-dots', class: 'sm ghost', onClick: () => navigate('/?view=workspace') })),
        recentCard(d)),
      h('div', { class: 'grid cols-2' }, invoicesCard(d, reload), apiCard(d)));
  };
  await render();
}

/** Keterangan periode kuota (WIB): bulan kalender untuk paket berbayar, siklus sejak pemakaian pertama untuk Free. */
function periodText(period) {
  if (!period) return 'reset tiap awal bulan (WIB)';
  if (period.kind === 'cycle' && !period.started) return 'siklus 1 bulan dimulai saat pemakaian pertama';
  const range = fmtDate(period.start, false) + ' – ' + fmtDate(period.end, false);
  return (period.kind === 'cycle' ? 'siklus ' : 'bulan ') + range + ' · direset ' + fmtDate(period.end);
}
/* ---------------------------------------------------------------- bantuan (tiket), referral, profil penagihan, refund */

const TICKET_STATE = { open: ['Menunggu tim', 'warning'], answered: ['Dibalas', 'success'], closed: ['Selesai', ''] };
const REF_KEY = 'chatai-ref';

/** Simpan ?ref=KODE dari URL (SPA) — landing.js melakukan hal yang sama. */
function captureReferral() {
  const ref = (new URLSearchParams(location.search).get('ref') || '').toUpperCase();
  if (!/^[A-Z0-9]{4,16}$/.test(ref)) return;
  try { localStorage.setItem(REF_KEY, ref); } catch { /* mode privat */ }
  document.cookie = 'chatai_ref=' + ref + '; Max-Age=2592000; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
}
function storedReferral() {
  try { return localStorage.getItem(REF_KEY) || ''; } catch { return ''; }
}

function ticketBadge(t) {
  const [label, tone] = TICKET_STATE[t.status] || [t.status_label || t.status, ''];
  return badge(label, tone);
}

/** Utas pesan tiket. */
function ticketThread(t) {
  return h('div', { class: 'ticket-thread' }, t.messages.map((m) => h('article', { class: 'ticket-msg' + (m.staff ? ' is-staff' : '') },
    h('div', { class: 'ticket-msg-head' }, avatar(m.author, 'sm'), h('strong', { text: m.author }), m.staff ? badge('Tim', 'accent', true) : null, h('small', { class: 'muted', text: fmtDate(m.created_at) })),
    h('div', { class: 'ticket-msg-body', text: m.body }))));
}

function replyBox(placeholder, onSend, extra) {
  // div, bukan form: kotak ini juga dipakai di dalam modal (yang sudah berupa <form>).
  const text = h('textarea', { rows: 4, maxLength: 5000, placeholder, 'aria-label': 'Balasan' });
  const send = btn('Kirim balasan', { icon: 'paper-plane', class: 'primary', onClick: async () => {
    if (text.value.trim().length < 2) { toast('Tulis pesan dulu.', 'warning'); return; }
    await onSend(text.value.trim());
    text.value = '';
  } });
  return h('div', { class: 'stack reply-box' }, text, h('div', { class: 'row wrap end' }, extra || null, send));
}

function newTicketDialog(categories, onCreated, preset = {}) {
  const subject = input('text', { maxLength: 200, placeholder: 'Ringkas, mis. "Saldo belum bertambah setelah bayar"', value: preset.subject || '' });
  const category = selectEl(Object.entries(categories), preset.category || 'general');
  const invoice = input('text', { maxLength: 40, placeholder: 'INV-… (opsional)', class: 'mono', value: preset.invoice || '' });
  const body = h('textarea', { rows: 6, maxLength: 5000, placeholder: 'Jelaskan masalahnya: apa yang Anda lakukan, apa yang terjadi, dan apa yang Anda harapkan.' });
  openModal({
    title: 'Tiket baru', icon: 'life-ring', desc: 'Tim kami membalas lewat halaman ini dan email Anda.',
    body: h('div', { class: 'form-grid' }, field('Judul', subject), h('div', { class: 'form-grid two' }, field('Kategori', category), field('No. invoice', invoice, 'Isi bila terkait pembayaran / refund.')), field('Pesan', body)),
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Kirim tiket', icon: 'paper-plane', class: 'primary', submit: true, onClick: async () => {
        const r = await api('support_create', { subject: subject.value.trim(), category: category.value, invoice_number: invoice.value.trim(), body: body.value.trim() });
        toast('Tiket ' + r.ticket.number + ' dibuat.', 'success');
        onCreated(r.ticket);
      } },
    ],
  });
}

async function showSupportPage() {
  const body = pageShell('Bantuan', 'Kembali ke chat', '/');
  body.replaceChildren(skeletonRows(5));
  const params = new URLSearchParams(location.search);
  let openNumber = params.get('tiket');
  let data = await api('support_list');

  const listHolder = h('div', { class: 'stack' });
  const detail = h('div', { class: 'stack' });

  const open = async (number) => {
    openNumber = number;
    history.replaceState(null, '', '/?view=bantuan&tiket=' + encodeURIComponent(number));
    detail.replaceChildren(skeletonRows(3));
    const { ticket } = await api('support_get', { number });
    renderDetail(ticket);
    renderList();
  };
  const reload = async () => { data = await api('support_list'); renderList(); };

  function renderDetail(t) {
    detail.replaceChildren(card(t.subject, t.number + ' · ' + t.category_label + (t.invoice_number ? ' · ' + t.invoice_number : '') + ' · dibuat ' + fmtDate(t.created_at), h('div', { class: 'stack' },
      ticketThread(t),
      replyBox(t.status === 'closed' ? 'Tiket sudah selesai — kirim balasan untuk membukanya lagi.' : 'Tulis balasan…', async (text) => {
        const r = await api('support_reply', { number: t.number, body: text });
        renderDetail(r.ticket); await reload();
      }, t.status !== 'closed' ? btn('Tandai selesai', { icon: 'check', class: 'ghost', onClick: async () => {
        const r = await api('support_close', { number: t.number });
        toast('Tiket ditutup. Terima kasih!', 'success');
        renderDetail(r.ticket); await reload();
      } }) : null)), ticketBadge(t)));
  }

  function renderList() {
    if (!data.tickets.length) {
      listHolder.replaceChildren(emptyState('life-ring', 'Belum ada tiket', 'Ada kendala pembayaran, API, atau akun? Buat tiket dan tim kami akan membalas.'));
      return;
    }
    listHolder.replaceChildren(h('div', { class: 'ticket-list' }, data.tickets.map((t) => h('button', {
      type: 'button', class: 'ticket-item' + (t.number === openNumber ? ' is-active' : ''), onclick: () => open(t.number).catch(reportError),
    }, h('div', { class: 'row' }, h('strong', { class: 'truncate grow', text: t.subject }), ticketBadge(t)),
    h('small', { class: 'muted', text: t.number + ' · ' + t.category_label + ' · ' + relTime(t.last_reply_at) })))));
  }

  const create = () => newTicketDialog(data.categories, async (t) => { await reload(); await open(t.number); }, { invoice: params.get('invoice') || '', category: params.get('invoice') ? 'billing' : 'general' });
  body.replaceChildren(h('div', { class: 'stack lg' },
    h('div', { class: 'section-title' },
      h('div', null, h('h2', { text: 'Bantuan & tiket' }), h('p', null, 'Baca ', h('a', { href: '/syarat', text: 'Syarat' }), ', ', h('a', { href: '/refund', text: 'Kebijakan refund' }), ', atau cek ', h('a', { href: '/status', text: 'status layanan' }), ' sebelum membuat tiket.')),
      btn('Tiket baru', { icon: 'plus', class: 'primary', onClick: create })),
    h('div', { class: 'support-grid' }, card('Tiket saya', null, listHolder), detail)));
  renderList();
  if (openNumber) await open(openNumber).catch((e) => { openNumber = null; reportError(e); });
  else detail.replaceChildren(emptyState('comments', 'Pilih tiket', 'Percakapan dengan tim dukungan muncul di sini.'));
  if (params.get('invoice') && !openNumber) create();
}

/* ---------- referral */

async function showReferralPage() {
  const body = pageShell('Ajak teman', 'Kembali ke chat', '/');
  body.replaceChildren(skeletonRows(4));
  const d = await api('referral_overview');
  if (!d.enabled) {
    body.replaceChildren(emptyState('gift', 'Program referral belum aktif', 'Admin belum mengaktifkan program referral.'));
    return;
  }
  const reward = d.reward_type === 'tokens'
    ? fmtNum(d.tokens) + ' token bonus (berlaku 90 hari)'
    : d.percent + '% dari pembayaran sebagai saldo API' + (d.max_reward ? ' (maks. ' + fmtMoney(d.max_reward) + ')' : '');
  const linkBox = h('div', { class: 'secret-box' }, h('span', { class: 'mono', text: d.link }), iconBtn('copy', 'Salin tautan', () => copyText(d.link, 'Tautan referral disalin.'), 'sm'));
  body.replaceChildren(h('div', { class: 'stack lg' },
    h('div', { class: 'section-title' }, h('div', null, h('h2', { text: 'Ajak teman, dapat komisi' }),
      h('p', { text: 'Bagikan tautan Anda. Saat teman mendaftar lewat tautan itu lalu membayar, Anda mendapat ' + reward + (d.first_only ? ' untuk pembayaran pertamanya.' : ' untuk setiap pembayarannya.') }))),
    card('Tautan Anda', 'Kode: ' + d.code, h('div', { class: 'stack' }, linkBox,
      h('small', { class: 'muted', text: 'Komisi dibatalkan bila pembayaran teman direfund. Mendaftar dengan tautan sendiri tidak dihitung.' }))),
    h('div', { class: 'grid cols-3' },
      kpiTile('Teman mendaftar', fmtNum(d.signups), 'user-plus'),
      kpiTile('Pembayaran berkomisi', fmtNum(d.paid), 'receipt'),
      kpiTile('Total komisi', d.reward_type === 'tokens' ? fmtNum(d.tokens_earned) + ' token' : fmtMicros(d.credit_micros), 'gift')),
    d.rewards.length ? card('Riwayat komisi', null, table([
      { label: 'Tanggal', render: (r) => fmtDate(r.created_at) },
      { label: 'Komisi', num: true, render: (r) => r.status === 'tokens' ? fmtNum(r.amount) + ' token' : fmtMicros(r.amount) },
      { label: 'Status', render: (r) => badge({ credited: 'Masuk saldo', tokens: 'Token masuk', reversed: 'Dibatalkan (refund)' }[r.status] || r.status, r.status === 'reversed' ? 'danger' : 'success') },
    ], d.rewards)) : null));
}

function kpiTile(label, value, iconName) {
  return h('article', { class: 'card kpi' }, h('div', { class: 'kpi-top' }, h('span', { text: label }), h('span', { class: 'kpi-icon' }, icon(iconName))), h('strong', { text: value }));
}

/* ---------- profil penagihan (workspace) */

function billingProfileCard() {
  const holder = h('div', { class: 'stack' }, skeletonRows(2));
  api('workspace_billing_profile').then(({ profile, tax }) => {
    const name = input('text', { maxLength: 160, value: profile.name || '', placeholder: 'Nama perusahaan / perorangan' });
    const npwp = input('text', { maxLength: 40, value: profile.npwp || '', placeholder: '15 atau 16 digit', class: 'mono', inputMode: 'numeric' });
    const email = input('email', { maxLength: 190, value: profile.email || '', placeholder: 'finance@perusahaan.com (opsional)' });
    const address = h('textarea', { rows: 2, maxLength: 500, value: profile.address || '', placeholder: 'Alamat sesuai NPWP' });
    const save = btn('Simpan profil', { icon: 'floppy-disk', class: 'primary', type: 'submit' });
    const form = h('form', { class: 'form-grid' },
      h('div', { class: 'form-grid two' }, field('Nama di faktur', name), field('NPWP', npwp, 'Kosongkan bila tidak punya.')),
      h('div', { class: 'form-grid two' }, field('Alamat', address), field('Email penagihan', email)),
      h('div', null, save));
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      runBusy(save, async () => {
        await api('workspace_billing_profile_save', { name: name.value, npwp: npwp.value, address: address.value, email: email.value });
        toast('Profil penagihan disimpan. Berlaku untuk pembayaran berikutnya.', 'success');
      });
    });
    holder.replaceChildren(tax.enabled ? callout('info', 'file-invoice', 'PPN ' + tax.rate + '%', 'Harga sudah termasuk PPN; kwitansi menampilkan DPP dan PPN.') : null, form);
  }).catch((error) => holder.replaceChildren(callout('danger', 'circle-exclamation', 'Gagal memuat', error.message)));
  return card('Profil penagihan', 'Data pembeli pada faktur/kwitansi. Dibekukan pada invoice saat lunas.', holder);
}

/* ---------- admin: refund */

function refundDialog(r, onDone) {
  const amount = input('number', { min: 1, max: r.amount_minor, step: 1, value: r.amount_minor });
  const note = input('text', { maxLength: 255, placeholder: 'mis. Permintaan pelanggan, tiket TKT-…' });
  const reverse = switchEl(true, null, 'Tarik manfaat yang dibeli (saldo / token / masa paket) dan komisi referral');
  openModal({
    title: 'Refund ' + r.invoice_number, icon: 'rotate-left', tone: 'warning',
    desc: (r.customer || '') + ' · ' + r.workspace + ' · ' + fmtMoney(r.amount_minor, r.currency),
    body: h('div', { class: 'form-grid' },
      callout('warning', 'hand-holding-dollar', 'Uang dikembalikan manual', 'Sistem hanya mencatat refund dan menarik manfaat. Transfer uangnya ke pelanggan lewat bank/e-wallet Anda.'),
      h('div', { class: 'form-grid two' }, field('Nominal refund (Rp)', amount), field('Alasan', note)), reverse),
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Catat refund', icon: 'rotate-left', class: 'danger', submit: true, onClick: async () => {
        const res = await api('admin_invoice_refund', { id: r.id, amount: Number(amount.value), note: note.value.trim(), reverse: reverse.input.checked });
        const e = res.effects || {};
        toast('Refund dicatat.' + (e.credit_removed_micros ? ' Saldo ditarik ' + fmtMicros(e.credit_removed_micros) + '.' : '') + (e.tokens_removed ? ' Token ditarik ' + fmtNum(e.tokens_removed) + '.' : '') + (e.referral_reversed ? ' Komisi referral dibatalkan.' : ''), 'success');
        await onDone();
      } },
    ],
  });
}

/* ---------- admin: tiket */

async function adminTickets() {
  let status = 'open';
  let data = await api('admin_support_list', { status });
  state.ticketsOpen = data.counts.open || 0;
  const seg = h('div', { class: 'seg' });
  const holder = h('div', { class: 'stack' });
  const load = async () => { data = await api('admin_support_list', { status }); state.ticketsOpen = data.counts.open || 0; adminUI?.refreshUpdateNotice(); render(); };

  async function openTicket(number) {
    let { ticket } = await api('admin_support_get', { number });
    const thread = h('div');
    const statusSel = selectEl([['open', 'Menunggu tim'], ['answered', 'Dibalas'], ['closed', 'Selesai']], ticket.status, { 'aria-label': 'Status tiket' });
    const closeAfter = switchEl(false, null, 'Tutup setelah membalas');
    const draw = () => thread.replaceChildren(ticketThread(ticket));
    draw();
    statusSel.addEventListener('change', async () => {
      try { ticket = (await api('admin_support_status', { number, status: statusSel.value })).ticket; toast('Status diubah.', 'success'); load().catch(reportError); }
      catch (error) { statusSel.value = ticket.status; reportError(error); }
    });
    openModal({
      title: ticket.subject, icon: 'life-ring', wide: true,
      desc: ticket.number + ' · ' + (ticket.customer || '—') + ' · ' + ticket.category_label + (ticket.invoice_number ? ' · ' + ticket.invoice_number : ''),
      body: h('div', { class: 'stack' }, h('div', { class: 'row wrap' }, field('Status', statusSel)), thread,
        replyBox('Balasan untuk pelanggan (juga dikirim lewat email)…', async (text) => {
          ticket = (await api('admin_support_reply', { number, body: text, close: closeAfter.input.checked })).ticket;
          statusSel.value = ticket.status;
          draw();
          toast('Balasan terkirim.', 'success');
          load().catch(reportError);
        }, closeAfter)),
      actions: [{ label: 'Tutup', class: 'ghost' }],
    });
  }

  function render() {
    const labels = [['open', 'Menunggu tim'], ['answered', 'Dibalas'], ['closed', 'Selesai'], ['', 'Semua']];
    seg.replaceChildren(...labels.map(([value, label]) => h('button', { type: 'button', class: status === value ? 'is-active' : '', onclick: () => { status = value; load().catch(reportError); } },
      label + (value && data.counts[value] ? ' (' + data.counts[value] + ')' : ''))));
    if (!data.tickets.length) { holder.replaceChildren(emptyState('life-ring', 'Tidak ada tiket', status === 'open' ? 'Semua tiket sudah ditangani.' : null)); return; }
    holder.replaceChildren(table([
      { label: 'Tiket', render: (t) => h('div', { class: 'stack xs' }, h('strong', { text: t.subject }), h('small', { class: 'muted mono', text: t.number })) },
      { label: 'Pelanggan', render: (t) => t.customer },
      { label: 'Kategori', render: (t) => t.category_label + (t.invoice_number ? ' · ' + t.invoice_number : '') },
      { label: 'Status', render: (t) => ticketBadge(t) },
      { label: 'Aktivitas', render: (t) => relTime(t.last_reply_at) + (t.last_reply_staff ? ' · tim' : ' · pelanggan') },
      { label: '', render: (t) => btn('Buka', { icon: 'comments', class: 'sm', onClick: () => openTicket(t.number) }) },
    ], data.tickets));
  }
  render();
  return card('Tiket pelanggan', 'Pelanggan membuat tiket dari menu akun → Bantuan & tiket. Balasan Anda dikirim juga lewat email.',
    h('div', { class: 'stack' }, h('div', { class: 'toolbar' }, seg, h('div', { class: 'spacer' }), btn('Muat ulang', { icon: 'rotate', class: 'sm ghost', onClick: load })), holder));
}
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
  const toLocal = utcToWibInput; // input tanggal memakai WIB
  const toIso = wibInputToUtc;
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
/* ---------------------------------------------------------------- 1.25: profil wajib, foto profil, ganti email oleh admin */

let regionsPromise = null;
function loadRegions() {
  regionsPromise ??= api('region_list').catch((error) => { regionsPromise = null; throw error; });
  return regionsPromise;
}

/**
 * Formulir profil: jenis kelamin, negara, provinsi & kabupaten/kota.
 * Indonesia memakai daftar resmi (38 provinsi, 514 kab/kota); negara lain diisi bebas.
 * @returns {Promise<{node: HTMLElement, value: () => object}>}
 */
async function profileForm(user = {}) {
  const regions = await loadRegions();
  const genderName = 'gender-' + Math.random().toString(36).slice(2, 8);
  const genderBox = h('div', { class: 'seg gender-seg', role: 'radiogroup', 'aria-label': 'Jenis kelamin' });
  let gender = user.gender || '';
  const paintGender = () => genderBox.replaceChildren(...Object.entries(regions.genders).map(([value, label]) => {
    const b = h('button', { type: 'button', role: 'radio', name: genderName, 'aria-checked': String(gender === value), class: gender === value ? 'is-active' : '' },
      icon(value === 'male' ? 'mars' : 'venus'), ' ', label);
    b.addEventListener('click', () => { gender = value; paintGender(); });
    return b;
  }));
  paintGender();

  const country = selectEl([['', 'Pilih negara…'], ...regions.countries], user.country || 'ID', { 'aria-label': 'Negara tinggal', autocomplete: 'country' });
  const province = selectEl([['', 'Pilih provinsi…'], ...regions.provinces.map((p) => [p.code, p.name])], user.province_code || '', { 'aria-label': 'Provinsi' });
  const city = selectEl([['', 'Pilih kabupaten/kota…']], '', { 'aria-label': 'Kabupaten/kota', disabled: true });
  const provinceText = input('text', { maxlength: 100, value: user.country && user.country !== 'ID' ? user.province || '' : '', placeholder: 'mis. Selangor', autocomplete: 'address-level1' });
  const cityText = input('text', { maxlength: 120, value: user.country && user.country !== 'ID' ? user.city || '' : '', placeholder: 'mis. Shah Alam', autocomplete: 'address-level2' });

  const fillCities = (selected = '') => {
    const p = regions.provinces.find((x) => x.code === province.value);
    city.replaceChildren(...[['', p ? 'Pilih kabupaten/kota…' : 'Pilih provinsi dulu'], ...(p ? p.cities : [])].map(([v, l]) => h('option', { value: v, text: l })));
    city.disabled = !p;
    city.value = p && p.cities.some(([c]) => c === selected) ? selected : '';
  };
  fillCities(user.province_code ? user.city_code || '' : '');
  province.addEventListener('change', () => fillCities());

  const idFields = h('div', { class: 'grid cols-2 profile-grid' }, field('Provinsi', province), field('Kabupaten/kota', city));
  const otherFields = h('div', { class: 'grid cols-2 profile-grid' }, field('Provinsi/negara bagian', provinceText), field('Kota/kabupaten', cityText));
  const sync = () => { const isId = country.value === 'ID'; idFields.hidden = !isId; otherFields.hidden = isId || !country.value; };
  country.addEventListener('change', sync);
  sync();

  const node = h('div', { class: 'stack profile-form' },
    h('div', { class: 'field' }, h('span', { text: 'Jenis kelamin' }), genderBox),
    field('Negara tempat tinggal', country),
    idFields, otherFields);
  return {
    node,
    value: () => (country.value === 'ID'
      ? { gender, country: 'ID', province_code: province.value, city_code: city.value }
      : { gender, country: country.value, province: provinceText.value, city: cityText.value }),
  };
}

/** Layar wajib isi profil setelah mendaftar (email maupun Google). */
async function showProfileGate() {
  chatUI = null;
  adminUI = null;
  document.title = 'Lengkapi profil · ' + appName();
  const body = h('div', { class: 'stack' }, skeletonRows(3));
  appRoot.replaceChildren(h('div', { class: 'gate-page' }, h('div', { class: 'card card-pad gate-card stack' },
    h('div', { class: 'gate-head' }, h('span', { class: 'logo-mark' }, icon('id-card')),
      h('div', null, h('h1', { text: 'Lengkapi profil Anda' }), h('p', { class: 'muted', text: 'Satu langkah lagi sebelum memakai ' + appName() + '. Data ini wajib dan bisa diubah kapan saja di Pengaturan akun.' }))),
    body)));
  let form;
  try {
    form = await profileForm(state.user);
  } catch (error) {
    body.replaceChildren(callout('danger', 'circle-exclamation', 'Gagal memuat data wilayah', error.message), btn('Coba lagi', { icon: 'rotate-right', onClick: showProfileGate }));
    return;
  }
  const photo = avatarEditor({ compact: true });
  const save = btn('Simpan & lanjutkan', { icon: 'arrow-right', class: 'primary block', onClick: async () => {
    const r = await api('profile_update', form.value());
    state.user = { ...state.user, ...r.user };
    toast('Profil tersimpan. Selamat datang!', 'success');
    await renderRoute();
  } });
  body.replaceChildren(photo, form.node, save,
    h('div', { class: 'row between gate-foot' }, h('small', { class: 'muted', text: 'Masuk sebagai ' + state.user.email }), btn('Keluar', { icon: 'right-from-bracket', class: 'ghost sm', onClick: logout })));
}

/** Pengunggah foto profil (dipakai di layar wajib & Pengaturan akun). */
function avatarEditor({ compact = false } = {}) {
  const wrap = h('div', { class: 'avatar-editor' + (compact ? ' compact' : '') });
  const file = input('file', { accept: 'image/jpeg,image/png,image/webp', hidden: true, 'aria-label': 'Pilih foto profil' });
  const paint = () => {
    const has = Boolean(state.user.avatar_url);
    wrap.replaceChildren(file, avatar(state.user.email, 'xl', state.user.avatar_url),
      h('div', { class: 'stack xs' },
        compact ? h('strong', { text: 'Foto profil (opsional)' }) : null,
        h('small', { class: 'muted', text: 'JPG, PNG, atau WebP, maks. 5 MB. Dipotong persegi otomatis.' }),
        h('div', { class: 'row wrap' },
          btn(has ? 'Ganti foto' : 'Unggah foto', { icon: 'camera', class: 'sm', onClick: () => file.click() }),
          has ? btn('Hapus', { icon: 'trash-can', class: 'sm danger-ghost', onClick: async () => {
            const r = await api('avatar_delete');
            state.user = { ...state.user, ...r.user };
            paint();
            refreshUserAvatars();
          } }) : null)));
  };
  file.addEventListener('change', async () => {
    const f = file.files[0];
    file.value = '';
    if (!f) return;
    if (f.size > 5 * 1024 * 1024) return toast('Ukuran foto maksimal 5 MB.', 'error');
    const data = new FormData();
    data.append('avatar', f, f.name);
    try {
      wrap.classList.add('is-busy');
      const response = await fetch('?action=avatar_upload', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': state.csrf }, body: data });
      const r = await parseApiResponse(response);
      state.user = { ...state.user, ...r.user };
      toast('Foto profil diperbarui.', 'success');
      paint();
      refreshUserAvatars();
    } catch (error) { reportError(error); } finally { wrap.classList.remove('is-busy'); }
  });
  paint();
  return wrap;
}

/** Perbarui avatar milik sendiri yang sedang tampil (sidebar chat, nav admin). */
function refreshUserAvatars() {
  document.querySelectorAll('[data-self-avatar]').forEach((el) => {
    const size = ['sm', 'lg', 'xl'].find((s) => el.classList.contains(s)) || '';
    const fresh = avatar(state.user.email, size, state.user.avatar_url);
    fresh.dataset.selfAvatar = '1';
    el.replaceWith(fresh);
  });
}
function selfAvatar(size = '') {
  const node = avatar(state.user.email, size, state.user.avatar_url);
  node.dataset.selfAvatar = '1';
  return node;
}

/** Kartu "Data diri" di Pengaturan akun → Profil. */
async function profileDetailsCard() {
  const form = await profileForm(state.user);
  return card('Data diri', 'Wajib diisi. Dipakai untuk statistik layanan dan tidak ditampilkan ke pengguna lain.', h('div', { class: 'stack' },
    form.node,
    h('div', null, btn('Simpan data diri', { icon: 'floppy-disk', class: 'primary', onClick: async () => {
      const r = await api('profile_update', form.value());
      state.user = { ...state.user, ...r.user };
      toast('Data diri disimpan.', 'success');
    } }))));
}

/** Admin: ganti email pengguna (pengguna sendiri tidak dapat mengganti email). */
function adminEmailDialog(u, onDone) {
  const email = input('email', { value: u.email, maxlength: 190, autocomplete: 'off' });
  const pw = passwordInput({ autocomplete: 'current-password', placeholder: 'Kata sandi admin Anda' });
  openModal({
    title: 'Ganti email pengguna', icon: 'envelope', desc: 'Email lama: ' + u.email,
    body: [field('Email baru', email, 'Status verifikasi email diulang. Pemberitahuan dikirim ke email lama dan baru (bila email aktif).'), field('Konfirmasi kata sandi Anda', pw)],
    actions: [{ label: 'Batal', class: 'ghost' }, { label: 'Ganti email', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
      const r = await api('admin_user_email', { id: u.id, email: email.value, password: pw.input.value });
      toast('Email diganti menjadi ' + r.email + '.', 'success');
      onDone?.(r.email);
    } }],
  });
}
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
})();
