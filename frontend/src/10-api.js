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
  const blocked = !data.enabled ? 'service' : !credit && !data.plan.enabled ? 'plan' : null;
  const defaultModel = (data.models.find((m) => m.is_default) || data.models[0] || { name: 'auto' }).name;
  const createBtn = btn('Buat API key', { icon: 'plus', class: 'primary', disabled: Boolean(blocked) || activeKeys.length >= data.limits.max_keys, onClick: () => createApiKeyDialog(data) });

  const planText = !data.plan.enabled ? 'Belum termasuk paket ini' + (credit ? ' · request dibayar dari saldo API' : '')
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
    { label: 'Batas', render: (k) => h('small', { text: [k.rpm_limit ? k.rpm_limit + '/menit' : null, k.monthly_token_limit ? fmtNum(k.monthly_token_limit) + ' token/bln' : null, k.allowed_models ? k.allowed_models.length + ' model' : null].filter(Boolean).join(' · ') || 'Bawaan' }) },
    { label: 'Terakhir dipakai', render: (k) => k.last_used_at ? relTime(k.last_used_at) : 'Belum pernah' },
    { label: 'Kedaluwarsa', render: (k) => k.expires_at ? fmtDate(k.expires_at, false) : 'Tidak' },
    { label: '', render: (k) => k.status !== 'active' ? null : btn('Cabut', { icon: 'ban', class: 'sm danger-ghost', onClick: async () => {
      if (!await confirmDialog({ title: 'Cabut API key "' + k.name + '"?', text: 'Aplikasi yang memakai kunci ' + k.prefix + '… langsung kehilangan akses. Tindakan ini tidak dapat dibatalkan.', confirmLabel: 'Cabut', danger: true })) return;
      await api('api_key_revoke', { id: k.id });
      toast('API key dicabut.', 'success');
      rerenderApiPage();
    } }) },
  ], keys) : emptyState('key', 'Belum ada API key', blocked ? null : 'Buat API key untuk memakai model AI dari aplikasi atau server Anda.');

  const endpoint = h('div', { class: 'stack' },
    h('div', { class: 'copy-field' }, h('code', { text: data.base_url }), btn('Salin', { icon: 'copy', class: 'sm', onClick: () => copyText(data.base_url, 'Base URL disalin.') })),
    h('div', { class: 'list-rows' },
      h('div', { class: 'list-row' }, h('div', { class: 'lr-icon' }, icon('plug')), h('div', { class: 'lr-text' }, h('strong', { text: 'Kompatibel OpenAI' }), h('small', { text: 'GET /models · POST /chat/completions (stream & non-stream, gambar untuk model vision). Pakai SDK OpenAI dengan base URL di atas.' }))),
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
    h('div', { class: 'grid cols-2' }, card('Endpoint', null, endpoint), card('Model tersedia', credit ? 'Harga dalam Rupiah per 1 juta token. Pakai nama model sebagai "model", atau "auto" untuk model utama.' : 'Pakai nama berikut sebagai "model", atau "auto" untuk model utama.', models)),
    card('Contoh pemakaian', 'Simpan kunci di variabel lingkungan MYAI_API_KEY.', exampleTabs(apiExamples(data.base_url, defaultModel)))));
}

function createApiKeyDialog(data) {
  const name = input('text', { maxLength: 80, required: true, placeholder: 'mis. Server produksi' });
  const expires = selectEl([['0', 'Tidak kedaluwarsa'], ['7', '7 hari'], ['30', '30 hari'], ['90', '90 hari'], ['180', '180 hari'], ['365', '1 tahun']], '90');
  const rpm = input('number', { min: 1, max: data.limits.rpm, placeholder: String(data.limits.rpm) });
  const tokens = input('number', { min: 1, placeholder: 'Tanpa batas khusus' });
  const modelSwitches = data.models.map((m) => ({ id: m.id, sw: switchEl(false, null, m.name) }));
  const modelBox = data.models.length > 1 ? field('Batasi ke model tertentu (opsional)', h('div', { class: 'switch-list' }, modelSwitches.map((x) => x.sw)), 'Kosongkan semua untuk mengizinkan semua model.') : null;
  openModal({
    title: 'Buat API key', icon: 'key',
    desc: 'Kunci terikat ke akun Anda dan workspace "' + data.workspace.name + '"; pemakaiannya dihitung ke kuota keduanya.',
    body: [field('Nama', name, 'Untuk mengenali kunci ini, mis. nama aplikasi atau server.'),
      h('div', { class: 'settings-grid' }, field('Masa berlaku', expires), field('Batas request per menit', rpm, 'Kosong = ' + data.limits.rpm + '/menit.'),
        (() => { const f = field('Batas token per bulan', tokens, 'Mencegah tagihan tak terduga bila kunci bocor.'); f.classList.add('span-2'); return f; })()),
      modelBox],
    actions: [
      { label: 'Batal', class: 'ghost' },
      { label: 'Buat kunci', icon: 'key', class: 'primary', submit: true, onClick: async (ctx) => {
        if (!name.value.trim()) throw Error('Nama API key wajib diisi.');
        const result = await api('api_key_create', {
          name: name.value.trim(), expires_days: Number(expires.value), rpm_limit: rpm.value ? Number(rpm.value) : 0,
          monthly_token_limit: tokens.value ? Number(tokens.value) : 0, allowed_models: modelSwitches.filter((x) => x.sw.input.checked).map((x) => x.id),
        });
        showNewKey(ctx, result.key, data);
        rerenderApiPage();
        return false;
      } },
    ],
  });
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
    card('Pendapatan per model', 'Bulan berjalan (UTC). Modal dihitung dari harga beli provider yang diisi di halaman Model.', byModel),
    card('Saldo workspace', 'Sesuaikan untuk bonus, kompensasi, atau refund. Setiap perubahan tercatat di riwayat saldo dan audit.', balances),
    card('Endpoint publik', 'Bagikan ke pelanggan bersama dokumentasi SDK OpenAI.', h('div', { class: 'copy-field' }, h('code', { text: data.base_url }), btn('Salin', { icon: 'copy', class: 'sm', onClick: () => copyText(data.base_url, 'Base URL disalin.') }))),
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
