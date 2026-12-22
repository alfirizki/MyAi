/* Tema halaman publik: dipasang sebelum CSS dirender agar tidak berkedip. Kunci sama dengan aplikasi (chatai-theme). */
(() => {
  let pref = 'system';
  try { pref = localStorage.getItem('chatai-theme') || 'system'; } catch { /* mode privat */ }
  const dark = pref === 'dark' || (pref !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);
  document.documentElement.dataset.theme = dark ? 'dark' : 'light';
})();
