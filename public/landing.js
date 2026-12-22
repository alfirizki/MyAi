/* Halaman publik: tema terang/gelap, navigasi, tab contoh kode, filter model, kalkulator biaya, toggle harga, referral, service worker. */
(() => {
  'use strict';
  const forward = () => {
    if (/^#(verify|reset)=[a-f0-9]{64}$/.test(location.hash)) { location.replace('/auth' + location.hash); return true; }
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

  // Persetujuan cookie (kunci sama dengan aplikasi).
  const cookieBar = document.getElementById('cookie-bar');
  if (cookieBar) {
    let seen = false;
    try { seen = Boolean(localStorage.getItem('chatai.cookie_consent')); } catch { seen = true; }
    if (!seen) cookieBar.hidden = false;
    cookieBar.addEventListener('click', (event) => {
      const choice = event.target.closest('[data-consent]')?.dataset.consent;
      if (!choice) return;
      try { localStorage.setItem('chatai.cookie_consent', JSON.stringify({ v: choice, at: new Date().toISOString() })); } catch { /* mode privat */ }
      cookieBar.remove();
    });
  }
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  let data = { models: [], yearlyDiscount: 0 };
  try { data = Object.assign(data, JSON.parse($('#landing-data')?.textContent || '{}')); } catch { /* data opsional */ }
  const num = (n) => Number(n).toLocaleString('id-ID');
  const rp = (n) => {
    const v = Number(n) || 0;
    const digits = v > 0 && v < 100 ? (v < 1 ? 4 : 2) : 0;
    return 'Rp' + v.toLocaleString('id-ID', { minimumFractionDigits: 0, maximumFractionDigits: digits });
  };
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; };

  /* ---------- tema terang / gelap (kunci sama dengan aplikasi) */
  const THEME_KEY = 'chatai-theme';
  const mq = window.matchMedia('(prefers-color-scheme: dark)');
  const prefTheme = () => { try { return localStorage.getItem(THEME_KEY) || 'system'; } catch { return 'system'; } };
  const applyTheme = () => {
    const pref = prefTheme();
    const dark = pref === 'dark' || (pref !== 'light' && mq.matches);
    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
    $('#theme-toggle')?.setAttribute('aria-label', dark ? 'Ganti ke mode terang' : 'Ganti ke mode gelap');
  };
  mq.addEventListener?.('change', applyTheme);
  applyTheme();
  $('#theme-toggle')?.addEventListener('click', () => {
    const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    try { localStorage.setItem(THEME_KEY, next); } catch { /* mode privat */ }
    applyTheme();
  });

  /* ---------- navigasi */
  const nav = $('#nav');
  const toggle = $('.nav-toggle');
  const links = $('#nav-links');
  toggle?.addEventListener('click', () => {
    const open = toggle.getAttribute('aria-expanded') !== 'true';
    toggle.setAttribute('aria-expanded', String(open));
    links.classList.toggle('is-open', open);
    toggle.firstElementChild.className = 'fa-solid fa-' + (open ? 'xmark' : 'bars');
    toggle.setAttribute('aria-label', open ? 'Tutup menu' : 'Buka menu');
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

  /* ---------- tab contoh kode API */
  const codeTabs = $$('.code-tabs [data-code]');
  const selectCode = (tab) => {
    for (const x of codeTabs) {
      const on = x === tab;
      x.setAttribute('aria-selected', String(on));
      x.tabIndex = on ? 0 : -1;
      const panel = $('[data-code-panel="' + x.dataset.code + '"]');
      if (panel) panel.hidden = !on;
    }
  };
  codeTabs.forEach((t, i) => {
    t.tabIndex = i === 0 ? 0 : -1;
    t.addEventListener('click', () => selectCode(t));
    t.addEventListener('keydown', (e) => {
      const k = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
      if (k) { e.preventDefault(); const n = codeTabs[(i + k + codeTabs.length) % codeTabs.length]; selectCode(n); n.focus(); }
    });
  });

  /* ---------- tombol salin (panduan API) */
  for (const b of $$('.g-copy')) {
    b.addEventListener('click', async () => {
      const text = b.dataset.copy ?? b.closest('.g-code')?.querySelector('pre')?.innerText ?? '';
      try { await navigator.clipboard.writeText(text); } catch { return; }
      const html = b.innerHTML;
      b.classList.add('done');
      b.textContent = 'Tersalin';
      setTimeout(() => { b.classList.remove('done'); b.innerHTML = html; }, 1600);
    });
  }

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
