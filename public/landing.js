/* Landing page: interaksi (demo chat, tab fitur, filter model, kalkulator biaya, toggle harga), tautan email, service worker. */
(() => {
  'use strict';
  const forward = () => {
    if (/^#(verify|reset)=[a-f0-9]{64}$/.test(location.hash)) { location.replace('/masuk' + location.hash); return true; }
    return false;
  };
  if (forward()) return;
  // Kode referral (?ref=KODE) disimpan 30 hari agar ikut saat mendaftar (form email maupun Google).
  const ref = (new URLSearchParams(location.search).get('ref') || '').toUpperCase();
  if (/^[A-Z0-9]{4,16}$/.test(ref)) {
    try { localStorage.setItem('chatai-ref', ref); } catch { /* mode privat */ }
    document.cookie = 'chatai_ref=' + ref + '; Max-Age=2592000; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  }
  window.addEventListener('hashchange', forward);
  if ('serviceWorker' in navigator && location.protocol === 'https:') {
    window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
  }

  document.documentElement.classList.add('js');
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  let data = { skills: [], models: [], yearlyDiscount: 0 };
  try { data = Object.assign(data, JSON.parse($('#landing-data')?.textContent || '{}')); } catch { /* data opsional */ }
  const num = (n) => Number(n).toLocaleString('id-ID');
  const rp = (n) => {
    const v = Number(n) || 0;
    const digits = v > 0 && v < 100 ? (v < 1 ? 4 : 2) : 0;
    return 'Rp' + v.toLocaleString('id-ID', { minimumFractionDigits: 0, maximumFractionDigits: digits });
  };
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; };
  const ic = (name) => { const i = el('i', 'fa-solid fa-' + name); i.setAttribute('aria-hidden', 'true'); return i; };

  /* ---------- navigasi */
  const nav = $('#nav');
  const toggle = $('.nav-toggle');
  const links = $('#nav-links');
  toggle?.addEventListener('click', () => {
    const open = toggle.getAttribute('aria-expanded') !== 'true';
    toggle.setAttribute('aria-expanded', String(open));
    links.classList.toggle('is-open', open);
    toggle.firstElementChild.className = 'fa-solid fa-' + (open ? 'xmark' : 'bars');
  });
  links?.addEventListener('click', (e) => { if (e.target.closest('a') && toggle?.getAttribute('aria-expanded') === 'true') toggle.click(); });
  const toTop = $('#to-top');
  const onScroll = () => {
    nav?.classList.toggle('is-scrolled', window.scrollY > 8);
    if (toTop) toTop.hidden = window.scrollY < 900;
  };
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();
  toTop?.addEventListener('click', () => window.scrollTo({ top: 0, behavior: reduced ? 'auto' : 'smooth' }));

  if ('IntersectionObserver' in window) {
    const sections = $$('main section[id]');
    const spy = new IntersectionObserver((entries) => {
      for (const en of entries) {
        if (!en.isIntersecting) continue;
        for (const a of $$('.nav-links a[href^="#"]')) a.classList.toggle('is-active', a.getAttribute('href') === '#' + en.target.id);
      }
    }, { rootMargin: '-45% 0px -50% 0px' });
    sections.forEach((s) => spy.observe(s));

    /* ---------- muncul saat discroll + hitung naik */
    const reveal = new IntersectionObserver((entries) => {
      for (const en of entries) {
        if (!en.isIntersecting) continue;
        en.target.classList.add('in');
        reveal.unobserve(en.target);
        for (const dd of $$('[data-count]', en.target)) countUp(dd);
      }
    }, { rootMargin: '0px 0px -8% 0px' });
    $$('.reveal').forEach((n, i) => { n.style.transitionDelay = Math.min(i % 6, 5) * 60 + 'ms'; reveal.observe(n); });
  } else {
    $$('.reveal').forEach((n) => n.classList.add('in'));
  }
  function countUp(node) {
    const target = Number(node.dataset.count) || 0;
    if (reduced || target <= 1) { node.textContent = num(target); return; }
    const start = performance.now();
    const step = (t) => {
      const p = Math.min(1, (t - start) / 900);
      node.textContent = num(Math.round(target * (1 - Math.pow(1 - p, 3))));
      if (p < 1) requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
  }

  /* ---------- demo chat beranimasi (dari skill yang aktif) */
  const FILE = {
    pptx: ['file-powerpoint', 'pptx', 'Presentasi'], docx: ['file-word', 'docx', 'Dokumen Word'], xlsx: ['file-excel', 'xlsx', 'Lembar kerja Excel'],
    pdf: ['file-pdf', 'pdf', 'PDF'], html: ['code', 'html', 'Halaman HTML · pratinjau'], txt: ['file-lines', 'txt', 'Teks'],
  };
  const SAMPLE = {
    'ui-frontend': ['Buat landing page produk kopi dengan hero, fitur, harga, FAQ', 'Landing page "Kopi Senja"', 'Hero dengan CTA · 3 kartu fitur · tabel harga · FAQ accordion', 'html', 'kopi-senja.html'],
    ppt: ['Presentasi 8 slide strategi pemasaran Q1 untuk direksi', 'Strategi Pemasaran Q1', '1. Ringkasan kinerja · 2. Insight pelanggan · 3. Target & KPI …', 'pptx', 'strategi-q1.pptx'],
    office: ['Surat penawaran kerja sama resmi untuk PT Maju Jaya', 'Surat Penawaran Kerja Sama', 'Kepada Yth. Direktur PT Maju Jaya, dengan hormat …', 'docx', 'surat-penawaran.docx'],
    research: ['Tren pasar kendaraan listrik di Indonesia 2026', 'Tren Kendaraan Listrik 2026', 'Penjualan naik dua kali lipat [1], didorong insentif pajak [2] …', 'research', ''],
    image: ['Poster peluncuran produk kopi, gaya flat, warna hangat', 'Gambar siap', 'Poster 1024×1024 dengan palet oranye–cokelat', 'image', 'poster-kopi.png'],
    backend: ['Endpoint REST CodeIgniter 4 untuk CRUD produk dengan validasi', 'ProductController', 'Route, validasi, model, dan contoh respons JSON …', 'code', ''],
    file: ['Ringkas laporan-keuangan.pdf jadi 5 poin penting', 'Ringkasan laporan keuangan', '1. Pendapatan naik 18% · 2. Margin stabil · 3. Kas sehat …', 'xlsx', 'ringkasan-keuangan.xlsx'],
  };
  function scenario(s) {
    const known = SAMPLE[s.code];
    if (known) return { skill: s, user: known[0], title: known[1], body: known[2], kind: known[3], file: known[4] };
    const ph = String(s.placeholder || '').replace(/^contoh:\s*/i, '').replace(/[…\uFFFD]+$/, '').trim();
    const kind = s.capability === 'image' ? 'image' : s.capability === 'research' ? 'research' : s.format || 'text';
    return { skill: s, user: ph || 'Bantu saya dengan ' + s.name.toLowerCase(), title: s.name, body: 'Berikut hasilnya …', kind, file: s.format ? 'hasil.' + s.format : '' };
  }
  const demoBody = $('#demo-body');
  const dots = $$('.demo-dot');
  const scenes = data.skills.slice(0, 7).map(scenario);
  let current = 0;
  let timer = null;
  let token = 0;
  const wait = (ms) => new Promise((r) => setTimeout(r, reduced ? 0 : ms));
  async function play(index, { scroll = false } = {}) {
    if (!demoBody || !scenes[index]) return;
    const my = ++token;
    current = index;
    clearTimeout(timer);
    dots.forEach((d, i) => d.classList.toggle('is-active', i === index));
    const sc = scenes[index];
    if (scroll && window.innerWidth < 960) $('#demo')?.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
    const chip = el('div', 'demo-chip');
    chip.append(ic(sc.skill.icon || 'wand-magic-sparkles'), ' ' + sc.skill.name);
    const user = el('div', 'demo-msg user');
    demoBody.replaceChildren(chip, user);
    $('#demo-title').textContent = sc.title;
    if (reduced) user.textContent = sc.user;
    else {
      for (let i = 1; i <= sc.user.length; i += 2) {
        if (my !== token) return;
        user.textContent = sc.user.slice(0, i);
        await wait(18);
      }
      user.textContent = sc.user;
    }
    const typing = el('div', 'demo-typing');
    typing.append(el('i'), el('i'), el('i'));
    demoBody.append(typing);
    await wait(900);
    if (my !== token) return;
    const ai = el('div', 'demo-msg ai pop');
    const head = el('p'); head.append(el('strong', '', sc.title));
    ai.append(head, el('p', '', sc.body));
    if (sc.kind === 'research') {
      const src = el('div', 'demo-src');
      src.append(el('span', '', '[1] gaikindo.or.id'), el('span', '', '[2] kemenkeu.go.id'));
      ai.append(src);
    } else if (sc.kind === 'code') {
      ai.append(el('pre', 'demo-code', "$routes->resource('products');\nreturn $this->respond($product, 201);"));
    } else if (sc.file) {
      const f = sc.kind === 'image' ? ['image', 'png', 'Gambar PNG'] : FILE[sc.kind] || FILE.txt;
      const file = el('div', 'demo-file');
      const badge = el('span', 'ic ' + f[1]); badge.append(ic(f[0]));
      const meta = el('span'); meta.append(el('b', '', sc.file), el('small', '', f[2] + ' · siap diunduh'));
      file.append(badge, meta, ic('download'));
      ai.append(file);
    }
    typing.replaceWith(ai);
    if (scenes.length > 1) timer = setTimeout(() => play((current + 1) % scenes.length), reduced ? 8000 : 5200);
  }
  if (scenes.length) {
    const demo = $('#demo');
    let started = false;
    const start = () => { if (!started) { started = true; play(0); } };
    if ('IntersectionObserver' in window && demo) {
      const io = new IntersectionObserver((en) => { if (en[0].isIntersecting) { start(); io.disconnect(); } });
      io.observe(demo);
    } else start();
    demo?.addEventListener('mouseenter', () => clearTimeout(timer));
    demo?.addEventListener('mouseleave', () => { if (scenes.length > 1) { clearTimeout(timer); timer = setTimeout(() => play((current + 1) % scenes.length), 2500); } });
    $$('[data-demo]').forEach((b) => b.addEventListener('click', () => { started = true; play(Number(b.dataset.demo), { scroll: b.classList.contains('skill') }); if (b.classList.contains('skill')) $('#demo')?.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' }); }));
  }

  /* ---------- tab fitur (klik & tombol panah) */
  for (const box of $$('[data-tabs]')) {
    const tabs = $$('[role="tab"]', box);
    const select = (tab, focus) => {
      for (const t of tabs) {
        const on = t === tab;
        t.setAttribute('aria-selected', String(on));
        t.tabIndex = on ? 0 : -1;
        const panel = document.getElementById(t.getAttribute('aria-controls'));
        if (panel) { panel.hidden = !on; if (on) { panel.classList.remove('enter'); void panel.offsetWidth; panel.classList.add('enter'); } }
      }
      if (focus) tab.focus();
      tab.scrollIntoView({ block: 'nearest', inline: 'center', behavior: reduced ? 'auto' : 'smooth' });
    };
    tabs.forEach((t, i) => {
      t.addEventListener('click', () => select(t));
      t.addEventListener('keydown', (e) => {
        const k = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key];
        if (k) { e.preventDefault(); select(tabs[(i + k + tabs.length) % tabs.length], true); }
        if (e.key === 'Home') { e.preventDefault(); select(tabs[0], true); }
        if (e.key === 'End') { e.preventDefault(); select(tabs[tabs.length - 1], true); }
      });
    });
  }
  $$('.mock-bars i').forEach((b) => { b.style.height = (Number(b.dataset.h) || 10) + '%'; });

  /* ---------- daftar model: saring, cari, urutkan */
  const grid = $('#model-grid');
  if (grid) {
    const cards = $$('.model-card', grid);
    const search = $('#model-search');
    let filter = 'all';
    const apply = () => {
      const q = (search?.value || '').trim().toLowerCase();
      const list = cards.slice().sort((a, b) => {
        if (filter !== 'cheap') return Number(a.dataset.order) - Number(b.dataset.order);
        const pa = a.dataset.price === '' ? Infinity : Number(a.dataset.price);
        const pb = b.dataset.price === '' ? Infinity : Number(b.dataset.price);
        return pa - pb;
      });
      let shown = 0;
      for (const c of list) {
        const ok = (!q || c.dataset.name.includes(q)) && (filter !== 'vision' || c.dataset.vision === '1') && (filter !== 'cheap' || c.dataset.price !== '');
        c.hidden = !ok;
        if (ok) shown++;
        grid.insertBefore(c, $('#model-empty'));
      }
      $('#model-empty').hidden = shown > 0;
    };
    $$('.model-tools [data-filter]').forEach((b) => b.addEventListener('click', () => {
      filter = b.dataset.filter;
      $$('.model-tools [data-filter]').forEach((x) => x.classList.toggle('is-active', x === b));
      apply();
    }));
    search?.addEventListener('input', apply);
  }

  /* ---------- kalkulator biaya token */
  const calc = $('#calc-form');
  if (calc) {
    const byName = new Map(data.models.map((m) => [m.name, m]));
    const fields = ['in', 'out', 'n'].map((k) => [$('#calc-' + k), $('#calc-' + k + '-v')]);
    const paint = (range) => { const p = (range.value - range.min) / (range.max - range.min) * 100; range.style.setProperty('--p', p + '%'); };
    const update = () => {
      const m = byName.get($('#calc-model').value) || {};
      const [inT, outT, n] = fields.map(([r, o]) => { o.textContent = num(r.value); paint(r); return Number(r.value); });
      const one = (inT * (m.input || 0) + outT * (m.output || 0)) / 1e6;
      $('#calc-one').textContent = rp(one);
      $('#calc-month').textContent = rp(Math.round(one * n));
      $('#calc-tokens').textContent = num((inT + outT) * n);
    };
    calc.addEventListener('input', update);
    calc.addEventListener('submit', (e) => e.preventDefault());
    update();
  }

  /* ---------- harga bulanan / tahunan */
  const periodBtns = $$('.billing-toggle [data-period]');
  periodBtns.forEach((b) => b.addEventListener('click', () => {
    const year = b.dataset.period === 'year';
    periodBtns.forEach((x) => x.classList.toggle('is-active', x === b));
    for (const price of $$('.price[data-month]')) {
      const amount = $('.amount', price);
      if (!amount || !(Number(price.dataset.month) > 0)) continue;
      amount.textContent = rp(year ? Math.round(Number(price.dataset.year) / 12) : Number(price.dataset.month));
      price.classList.remove('flip'); void price.offsetWidth; price.classList.add('flip');
      const note = price.nextElementSibling;
      if (note?.dataset.yearNote) { note.hidden = !year; note.textContent = 'Ditagih ' + note.dataset.yearNote + ' per tahun'; }
    }
  }));
})();
