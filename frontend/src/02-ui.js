/* ---------------------------------------------------------------- toast */

let toastHost = null;
function toast(message, type = 'info', title = '') {
  if (!toastHost || !toastHost.isConnected) {
    toastHost = h('div', { class: 'toasts', role: 'status', 'aria-live': 'polite' });
    document.body.append(toastHost);
  }
  const icons = { info: 'circle-info', success: 'circle-check', error: 'circle-exclamation', warning: 'triangle-exclamation' };
  const node = h('div', { class: 'toast ' + type },
    icon(icons[type] || icons.info),
    h('div', { class: 'toast-text' }, title ? h('strong', { text: title }) : null, h('span', { text: message })));
  const close = () => {
    node.classList.add('is-leaving');
    setTimeout(() => node.remove(), 200);
  };
  node.append(iconBtn('xmark', 'Tutup notifikasi', close, 'sm'));
  toastHost.append(node);
  setTimeout(close, type === 'error' ? 7000 : 4200);
}

/* ---------------------------------------------------------------- modal */

const modalStack = [];
document.addEventListener('keydown', (event) => {
  if (event.key === 'Escape' && modalStack.length) {
    const top = modalStack[modalStack.length - 1];
    if (top.dismissible) top.close();
  }
});

/**
 * openModal({title, desc, icon, tone, body, actions, wide, dismissible, onClose})
 * actions: [{label, icon, class, onClick(ctx) → false untuk tetap terbuka, submit}]
 */
function openModal(opts) {
  const previousFocus = document.activeElement;
  const backdrop = h('div', { class: 'modal-backdrop' });
  const dialog = h('form', { class: 'modal' + (opts.wide ? ' wide' : ''), role: 'dialog', 'aria-modal': 'true', 'aria-label': opts.title, novalidate: true });
  const ctx = {
    dismissible: opts.dismissible !== false,
    root: dialog,
    close(result) {
      const index = modalStack.indexOf(ctx);
      if (index >= 0) modalStack.splice(index, 1);
      backdrop.remove();
      if (previousFocus && previousFocus.focus) previousFocus.focus();
      if (opts.onClose) opts.onClose(result);
    },
    setBody(...nodes) { body.replaceChildren(); appendKids(body, nodes); },
    setActions(actions) { renderActions(actions); },
  };
  const head = h('div', { class: 'modal-head' },
    opts.icon ? h('div', { class: 'modal-icon ' + (opts.tone || '') }, icon(opts.icon)) : null,
    h('div', null, h('h2', { text: opts.title }), opts.desc ? h('p', { text: opts.desc }) : null),
    ctx.dismissible ? iconBtn('xmark', 'Tutup', () => ctx.close()) : null);
  const body = h('div', { class: 'modal-body' });
  appendKids(body, [opts.body]);
  const foot = h('div', { class: 'modal-foot' });
  let submitAction = null;
  function renderActions(actions = []) {
    foot.replaceChildren();
    submitAction = null;
    for (const action of actions) {
      const button = btn(action.label, { icon: action.icon, class: action.class || '', type: action.submit ? 'submit' : 'button' });
      if (action.submit) submitAction = { action, button };
      else button.addEventListener('click', () => runBusy(button, async () => {
        const keep = action.onClick ? await action.onClick(ctx) : undefined;
        if (keep !== false) ctx.close(action.value);
      }));
      foot.append(button);
    }
    foot.hidden = !actions.length;
  }
  renderActions(opts.actions);
  dialog.addEventListener('submit', (event) => {
    event.preventDefault();
    if (!submitAction) return;
    const { action, button } = submitAction;
    runBusy(button, async () => {
      const keep = action.onClick ? await action.onClick(ctx) : undefined;
      if (keep !== false) ctx.close(action.value);
    });
  });
  dialog.append(head, body, foot);
  backdrop.append(dialog);
  backdrop.addEventListener('mousedown', (event) => {
    if (event.target === backdrop && ctx.dismissible) ctx.close();
  });
  document.body.append(backdrop);
  modalStack.push(ctx);
  requestAnimationFrame(() => {
    const focusable = dialog.querySelector('input:not([type=hidden]), select, textarea') || foot.querySelector('.btn.primary, .btn.danger') || dialog.querySelector('button');
    focusable?.focus();
  });
  return ctx;
}

function confirmDialog({ title, text, confirmLabel = 'Lanjutkan', danger = false, iconName }) {
  return new Promise((resolve) => {
    let answered = false;
    openModal({
      title, desc: text,
      icon: iconName || (danger ? 'triangle-exclamation' : 'circle-question'),
      tone: danger ? 'danger' : '',
      onClose: () => { if (!answered) resolve(false); },
      actions: [
        { label: 'Batal', class: 'ghost' },
        { label: confirmLabel, class: danger ? 'danger' : 'primary', submit: true, onClick: () => { answered = true; resolve(true); } },
      ],
    });
  });
}

function promptDialog({ title, label, value = '', placeholder = '', confirmLabel = 'Simpan', desc, maxLength = 120 }) {
  return new Promise((resolve) => {
    let answered = false;
    const inp = input('text', { value, placeholder, maxLength });
    openModal({
      title, desc, icon: 'pen',
      body: field(label, inp),
      onClose: () => { if (!answered) resolve(null); },
      actions: [
        { label: 'Batal', class: 'ghost' },
        { label: confirmLabel, class: 'primary', submit: true, onClick: () => {
          if (!inp.value.trim()) { toast('Isian tidak boleh kosong.', 'warning'); return false; }
          answered = true; resolve(inp.value.trim());
        } },
      ],
    });
    requestAnimationFrame(() => inp.select());
  });
}

/* ---------------------------------------------------------------- dropdown menu */

let activeMenu = null;
function closeMenu() {
  if (!activeMenu) return;
  const { node, anchor, onClose } = activeMenu;
  activeMenu = null;
  node.remove();
  anchor.setAttribute('aria-expanded', 'false');
  if (onClose) onClose();
}
document.addEventListener('mousedown', (event) => {
  if (activeMenu && !activeMenu.node.contains(event.target) && !activeMenu.anchor.contains(event.target)) closeMenu();
});
document.addEventListener('keydown', (event) => {
  if (!activeMenu) return;
  if (event.key === 'Escape') { const a = activeMenu.anchor; closeMenu(); a.focus(); }
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault();
    const items = [...activeMenu.node.querySelectorAll('.menu-item:not(:disabled)')];
    const index = items.indexOf(document.activeElement);
    const next = event.key === 'ArrowDown' ? (index + 1) % items.length : (index - 1 + items.length) % items.length;
    items[next]?.focus();
  }
});
window.addEventListener('resize', closeMenu);

/**
 * openMenu(anchor, items, {align, onClose})
 * item: {label, icon, onClick, danger, checked, hint, disabled} | {sep:true} | {heading} | {head: {title, sub}}
 */
function openMenu(anchor, items, opts = {}) {
  if (activeMenu && activeMenu.anchor === anchor) { closeMenu(); return; }
  closeMenu();
  const node = h('div', { class: 'menu', role: 'menu' });
  for (const item of items) {
    if (!item) continue;
    if (item.sep) { node.append(h('div', { class: 'menu-sep', role: 'separator' })); continue; }
    if (item.heading) { node.append(h('div', { class: 'menu-label', text: item.heading })); continue; }
    if (item.head) { node.append(h('div', { class: 'menu-head' }, h('strong', { text: item.head.title }), item.head.sub ? h('small', { text: item.head.sub }) : null)); continue; }
    const button = h('button', {
      type: 'button', role: 'menuitem', disabled: item.disabled,
      class: 'menu-item' + (item.danger ? ' danger' : '') + (item.checked ? ' is-checked' : ''),
    }, icon(item.checked ? 'check' : (item.icon || 'circle')), h('span', { text: item.label }), item.hint ? h('small', { text: item.hint }) : null);
    button.addEventListener('click', async () => {
      closeMenu();
      try { await item.onClick?.(); } catch (error) { reportError(error); }
    });
    node.append(button);
  }
  document.body.append(node);
  const rect = anchor.getBoundingClientRect();
  const menuRect = node.getBoundingClientRect();
  let top = opts.placement === 'top' ? rect.top - menuRect.height - 6 : rect.bottom + 6;
  if (top + menuRect.height > window.innerHeight - 8) top = Math.max(8, rect.top - menuRect.height - 6);
  if (top < 8) top = 8;
  let left = opts.align === 'start' ? rect.left : rect.right - menuRect.width;
  left = Math.min(Math.max(8, left), window.innerWidth - menuRect.width - 8);
  node.style.top = top + 'px';
  node.style.left = left + 'px';
  anchor.setAttribute('aria-expanded', 'true');
  activeMenu = { node, anchor, onClose: opts.onClose };
  requestAnimationFrame(() => node.querySelector('.menu-item')?.focus({ preventScroll: true }));
}

/* ---------------------------------------------------------------- markdown (aman, berbasis DOM) */

const INLINE_RE = /(`+)([^`]|[^`][\s\S]*?[^`])\1(?!`)|\*\*(?=\S)([\s\S]*?\S)\*\*|__(?=\S)([\s\S]*?\S)__|~~(?=\S)([\s\S]*?\S)~~|\*(?=[^\s*])([^*\n]*?[^\s*])\*|\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)|(https?:\/\/[^\s<>()]+[^\s<>().,;:!?'"\]])/g;

function renderInline(text, target) {
  // Regex baru per panggilan: fungsi ini rekursif, lastIndex tidak boleh dibagi.
  const re = new RegExp(INLINE_RE.source, 'g');
  let last = 0;
  let match;
  while ((match = re.exec(text))) {
    if (match.index > last) target.append(document.createTextNode(text.slice(last, match.index)));
    if (match[2] !== undefined) target.append(h('code', { text: match[2].trim() }));
    else if (match[3] !== undefined || match[4] !== undefined) target.append(renderInline(match[3] ?? match[4], h('strong')));
    else if (match[5] !== undefined) target.append(renderInline(match[5], h('del')));
    else if (match[6] !== undefined) target.append(renderInline(match[6], h('em')));
    else if (match[7] !== undefined) target.append(h('a', { href: match[8], target: '_blank', rel: 'noopener noreferrer nofollow' }, renderInline(match[7], document.createDocumentFragment())));
    else if (match[9] !== undefined) target.append(h('a', { href: match[9], target: '_blank', rel: 'noopener noreferrer nofollow', text: match[9] }));
    last = re.lastIndex;
  }
  if (last < text.length) target.append(document.createTextNode(text.slice(last)));
  return target;
}

function codeBlock(code, lang) {
  return h('div', { class: 'code-block' },
    h('div', { class: 'code-head' }, h('span', { text: lang || 'kode' }),
      (() => {
        const copy = h('button', { type: 'button', class: 'icon-btn' }, icon('copy'), h('span', { text: 'Salin' }));
        copy.addEventListener('click', () => copyText(code, 'Kode disalin.'));
        return copy;
      })()),
    h('pre', null, h('code', { text: code })));
}

function renderMarkdown(source) {
  const root = h('div', { class: 'md' });
  const lines = String(source || '').replace(/\r\n?/g, '\n').split('\n');
  let i = 0;
  const isTableSep = (line) => /^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)*\|?\s*$/.test(line);
  const splitRow = (line) => line.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map((cell) => cell.trim());
  while (i < lines.length) {
    const line = lines[i];
    if (!line.trim()) { i++; continue; }
    const fence = line.match(/^\s*(```|~~~)\s*([\w+#.-]*)\s*$/);
    if (fence) {
      const buf = [];
      i++;
      while (i < lines.length && !lines[i].trim().startsWith(fence[1])) buf.push(lines[i++]);
      i++;
      root.append(codeBlock(buf.join('\n'), fence[2]));
      continue;
    }
    const heading = line.match(/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/);
    if (heading) {
      const level = Math.min(heading[1].length + 1, 4);
      root.append(renderInline(heading[2], h('h' + level)));
      i++; continue;
    }
    if (/^\s{0,3}([-*_])(\s*\1){2,}\s*$/.test(line)) { root.append(h('hr')); i++; continue; }
    if (/^\s*>/.test(line)) {
      const buf = [];
      while (i < lines.length && /^\s*>/.test(lines[i])) buf.push(lines[i++].replace(/^\s*>\s?/, ''));
      const quote = h('blockquote');
      quote.append(...renderMarkdown(buf.join('\n')).childNodes);
      root.append(quote);
      continue;
    }
    if (line.includes('|') && i + 1 < lines.length && isTableSep(lines[i + 1])) {
      const header = splitRow(line);
      i += 2;
      const body = [];
      while (i < lines.length && lines[i].includes('|') && lines[i].trim()) body.push(splitRow(lines[i++]));
      root.append(h('table', null,
        h('thead', null, h('tr', null, header.map((cell) => renderInline(cell, h('th'))))),
        h('tbody', null, body.map((row) => h('tr', null, header.map((_, idx) => renderInline(row[idx] || '', h('td'))))))));
      continue;
    }
    const listMatch = line.match(/^(\s*)([-*+]|\d+[.)])\s+/);
    if (listMatch) {
      const ordered = /\d/.test(listMatch[2]);
      const list = h(ordered ? 'ol' : 'ul');
      if (ordered) { const start = parseInt(listMatch[2], 10); if (start > 1) list.setAttribute('start', String(start)); }
      let current = null;
      while (i < lines.length) {
        const l = lines[i];
        const m = l.match(/^(\s*)([-*+]|\d+[.)])\s+(.*)$/);
        if (m && (/\d/.test(m[2]) === ordered) && m[1].length <= listMatch[1].length + 1) {
          current = h('li');
          const task = m[3].match(/^\[( |x|X)\]\s+(.*)$/);
          if (task) current.append(task[1] === ' ' ? '☐ ' : '☑ ');
          renderInline(task ? task[2] : m[3], current);
          list.append(current);
          i++;
        } else if (current && l.trim() && /^\s{2,}/.test(l)) {
          const nested = l.match(/^\s+([-*+]|\d+[.)])\s+/);
          if (nested) {
            const buf = [];
            while (i < lines.length && /^\s{2,}/.test(lines[i]) && lines[i].trim()) buf.push(lines[i++].replace(/^\s{2,4}/, ''));
            current.append(...renderMarkdown(buf.join('\n')).childNodes);
          } else { current.append(h('br')); renderInline(l.trim(), current); i++; }
        } else break;
      }
      root.append(list);
      continue;
    }
    const buf = [];
    while (i < lines.length && lines[i].trim() && !/^\s*(```|~~~|#{1,6}\s|>|([-*+]|\d+[.)])\s+)/.test(lines[i]) && !(lines[i].includes('|') && i + 1 < lines.length && isTableSep(lines[i + 1]))) buf.push(lines[i++]);
    if (!buf.length) { buf.push(lines[i++]); }
    const p = h('p');
    buf.forEach((text, idx) => { if (idx) p.append(h('br')); renderInline(text, p); });
    root.append(p);
  }
  return root;
}
