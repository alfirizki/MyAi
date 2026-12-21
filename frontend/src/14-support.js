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
