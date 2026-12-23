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
