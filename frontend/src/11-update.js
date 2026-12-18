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
