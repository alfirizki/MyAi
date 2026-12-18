/* Landing page: teruskan tautan email (#verify=… / #reset=…) ke aplikasi, daftarkan service worker. */
(() => {
  'use strict';
  const forward = () => {
    if (/^#(verify|reset)=[a-f0-9]{64}$/.test(location.hash)) { location.replace('/masuk' + location.hash); return true; }
    return false;
  };
  if (forward()) return;
  window.addEventListener('hashchange', forward);
  if ('serviceWorker' in navigator && location.protocol === 'https:') {
    window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
  }
})();
