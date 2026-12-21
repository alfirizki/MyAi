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
