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
      return h('div', { class: 'stack xs' }, meter, h('small', { class: 'muted', text: fmtNum(p.used) + ' / ' + fmtNum(p.limit) + ' token · reset tiap awal bulan (UTC)' }));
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
const toLocalInput = (utc) => { if (!utc) return ''; const d = new Date(utc.replace(' ', 'T') + 'Z'); const p = (n) => String(n).padStart(2, '0'); return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes()); };
const fromLocalInput = (v) => (v ? new Date(v).toISOString() : '');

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
