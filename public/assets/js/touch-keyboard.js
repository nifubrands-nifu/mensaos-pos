// MensaOS POS — one on-screen keyboard for every input (touch first). It appears by itself when a text, number, search,
// password or phone box is tapped, pushes the page up so the box stays visible, and never lets the tablet's own keyboard
// open. A physical keyboard still works. Turn off for a till with a keyboard: localStorage 'pos.osk' = 'off' or ?osk=off.
// An input opts out with data-no-osk; boxes that already have their own keypad (inputmode="none") and the product search are left alone.
(function () {
  'use strict';
  if (window.PosKeyboard) return;
  try { if (new URLSearchParams(location.search).get('osk') === 'off') localStorage.setItem('pos.osk', 'off'); if (new URLSearchParams(location.search).get('osk') === 'on') localStorage.removeItem('pos.osk'); } catch (e) { /* private mode */ }
  const off = () => { try { return localStorage.getItem('pos.osk') === 'off'; } catch (e) { return false; } };

  const TEXT_TYPES = ['text', 'search', 'email', 'url', 'password', 'number', 'tel', ''];
  const ROWS = [
    ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0'],
    ['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'],
    ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', '@'],
    ['⇧', 'z', 'x', 'c', 'v', 'b', 'n', 'm', '.', '⌫'],
    ['123', ',', 'space', '-', '↵'],
  ];
  const SYMS = [
    ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0'],
    ['!', '#', '$', '%', '&', '*', '(', ')', '/', '+'],
    ['=', '_', ':', ';', '"', "'", '?', '<', '>', '\\'],
    ['⇧', '[', ']', '{', '}', '|', '~', '^', '`', '⌫'],
    ['ABC', ',', 'space', '.', '↵'],
  ];
  const NUM = [['7', '8', '9', '⌫'], ['4', '5', '6', 'C'], ['1', '2', '3', '↵'], ['0', '.', '-', '+']];

  let el = null, target = null, shift = false, symbols = false, panel = null, pad = 0;

  const style = document.createElement('style');
  style.textContent = `
  .osk{position:fixed;left:0;right:0;bottom:0;z-index:2147483000;background:#1d2733;color:#fff;padding:8px 8px 10px;box-shadow:0 -6px 22px rgba(0,0,0,.35);user-select:none;-webkit-user-select:none;touch-action:manipulation;font-family:inherit}
  .osk[hidden]{display:none}
  .osk__top{display:flex;justify-content:space-between;align-items:center;padding:0 4px 6px;font-size:13px;opacity:.85}
  .osk__top button{background:transparent;border:0;color:#fff;font-size:15px;font-weight:700;padding:6px 14px;cursor:pointer}
  .osk__row{display:flex;gap:6px;margin-bottom:6px;justify-content:center}
  .osk__key{flex:1 1 0;max-width:92px;height:54px;border:0;border-radius:8px;background:#34475c;color:#fff;font-size:22px;font-weight:600;cursor:pointer;min-width:0}
  .osk__key:active{background:#4d6a88}
  .osk__key.fn{background:#26323f;font-size:18px}
  .osk__key.on{background:#7fa86c;color:#10200b}
  .osk__key.space{flex:5 1 0;max-width:none}
  .osk__key.go{background:#7fa86c;color:#10200b}
  .osk--num{max-width:420px;margin:0 auto;left:50%;right:auto;transform:translateX(-50%);border-radius:12px 12px 0 0;width:min(420px,100%)}
  .osk--num .osk__key{max-width:none;height:62px;font-size:26px}
  @media (max-width:760px){.osk__key{height:46px;font-size:19px}}`;
  document.head.appendChild(style);

  function eligible(n) {
    if (!n || off() || n.readOnly || n.disabled || n.hasAttribute('data-no-osk')) return false;
    if (n.getAttribute('inputmode') === 'none' && !n.hasAttribute('data-osk-managed')) return false;
    if (n.closest('.ps-overlay, .osk')) return false;
    if (n.tagName === 'TEXTAREA') return true;
    return n.tagName === 'INPUT' && TEXT_TYPES.includes((n.getAttribute('type') || '').toLowerCase());
  }
  const numericMode = n => n.tagName === 'INPUT' && (['number', 'tel'].includes(n.type) || ['numeric', 'decimal', 'tel'].includes(n.dataset.oskInputmode || n.getAttribute('inputmode') || ''));

  function ensure() {
    if (panel) return panel;
    panel = document.createElement('div');
    panel.className = 'osk';
    panel.hidden = true;
    panel.setAttribute('role', 'group');
    panel.setAttribute('aria-label', 'On-screen keyboard');
    panel.addEventListener('pointerdown', e => e.preventDefault());   // keep focus and the caret in the box
    panel.addEventListener('mousedown', e => e.preventDefault());
    panel.addEventListener('click', onKey);
    document.body.appendChild(panel);
    return panel;
  }

  function draw() {
    const num = numericMode(target);
    panel.classList.toggle('osk--num', num);
    const rows = num ? NUM : (symbols ? SYMS : ROWS);
    const label = target.getAttribute('aria-label') || target.getAttribute('placeholder') || '';
    panel.innerHTML = `<div class="osk__top"><span>${label.replace(/[<>&"]/g, '')}</span><button type="button" data-k="hide">Hide ⌄</button></div>` + rows.map(r => `<div class="osk__row">${r.map(k => {
      const fn = ['⇧', '⌫', '123', 'ABC', 'C'].includes(k);
      const t = k === 'space' ? '' : (!symbols && !num && shift && k.length === 1 ? k.toUpperCase() : k);
      return `<button type="button" class="osk__key${fn ? ' fn' : ''}${k === 'space' ? ' space' : ''}${k === '↵' ? ' go' : ''}${k === '⇧' && shift ? ' on' : ''}" data-k="${k.replace(/"/g, '&quot;')}" ${k === 'space' ? 'aria-label="Space"' : ''}>${t.replace(/&/g, '&amp;').replace(/</g, '&lt;')}</button>`;
    }).join('')}</div>`).join('');
  }

  let ours = false;   // a number box drops "12." as invalid, so what has been keyed is kept here until it is a number
  function setValue(v, caret) {
    const isNum = target.tagName === 'INPUT' && target.type === 'number';
    if (isNum) target._oskBuf = v;
    const proto = target.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(proto, 'value').set.call(target, v);
    try { if (caret != null) target.setSelectionRange(caret, caret); } catch (e) { /* number inputs have no caret */ }
    ours = true;
    target.dispatchEvent(new Event('input', { bubbles: true }));
    ours = false;
  }
  document.addEventListener('input', e => { if (!ours && e.target && e.target._oskBuf !== undefined) e.target._oskBuf = undefined; }, true);
  function edit(fn) {
    const v = target._oskBuf !== undefined ? target._oskBuf : target.value;
    let a = null, b = null;
    try { a = target.selectionStart; b = target.selectionEnd; } catch (e) { /* type=number */ }
    if (a == null) { a = b = v.length; }
    const r = fn(v, a, b);
    if (r) setValue(r[0], r[1]);
  }
  const ins = s => edit((v, a, b) => {
    const max = target.maxLength > 0 ? target.maxLength : 1e9;
    if (v.length - (b - a) + s.length > max) return null;
    return [v.slice(0, a) + s + v.slice(b), a + s.length];
  });

  function onKey(e) {
    const btn = e.target.closest('[data-k]');
    if (!btn || !target) return;
    const k = btn.dataset.k;
    if (k === 'hide') { hide(); target.blur(); return; }
    if (k === '⌫') edit((v, a, b) => a !== b ? [v.slice(0, a) + v.slice(b), a] : (a > 0 ? [v.slice(0, a - 1) + v.slice(a), a - 1] : null));
    else if (k === 'C') setValue('', 0);
    else if (k === '⇧') { shift = !shift; draw(); }
    else if (k === '123') { symbols = true; draw(); }
    else if (k === 'ABC') { symbols = false; draw(); }
    else if (k === 'space') ins(' ');
    else if (k === '↵') enter();
    else { ins(!symbols && shift && k.length === 1 ? k.toUpperCase() : k); if (shift) { shift = false; draw(); } }
    try { target.focus({ preventScroll: true }); } catch (x) { /* gone */ }
  }

  function enter() {
    if (target.tagName === 'TEXTAREA') { ins('\n'); return; }
    const ev = new KeyboardEvent('keydown', { key: 'Enter', code: 'Enter', keyCode: 13, which: 13, bubbles: true, cancelable: true });
    const notHandled = target.dispatchEvent(ev);
    target.dispatchEvent(new KeyboardEvent('keyup', { key: 'Enter', code: 'Enter', keyCode: 13, which: 13, bubbles: true }));
    if (notHandled && target.form) { try { target.form.requestSubmit(); } catch (x) { target.form.submit(); } }
    if (document.activeElement === target) { /* stays open for the next box the page focuses */ }
  }

  function show(n) {
    ensure();
    target = n;
    n._oskBuf = undefined;
    shift = false; symbols = false;
    if (!n.hasAttribute('data-osk-managed')) { n.setAttribute('data-osk-managed', n.getAttribute('inputmode') || ''); }
    n.setAttribute('inputmode', 'none');   // the tablet's own keyboard must not open
    draw();
    panel.hidden = false;
    pad = panel.offsetHeight;
    document.body.style.paddingBottom = pad + 'px';
    setTimeout(() => { try { n.scrollIntoView({ block: 'center', behavior: 'smooth' }); } catch (x) { /* old browser */ } }, 30);
  }
  function hide() {
    if (!panel || panel.hidden) return;
    panel.hidden = true;
    document.body.style.paddingBottom = '';
    target = null;
  }

  document.addEventListener('focusin', e => {
    const n = e.target;
    if (eligible(n)) { show(n); return; }
    if (panel && !panel.hidden && !panel.contains(n)) hide();
  });
  // Tapping a box that is already focused (after Hide) brings the keyboard back.
  document.addEventListener('pointerdown', e => {
    const n = e.target.closest && e.target.closest('input,textarea');
    if (n && eligible(n) && (!panel || panel.hidden)) setTimeout(() => show(n), 0);
    else if (panel && !panel.hidden && !panel.contains(e.target) && !(n && eligible(n))) {
      // tapping something that is not a box (a button, the page) closes it, unless the tap lands on a control that keeps focus in the box
      setTimeout(() => { if (!document.activeElement || !eligible(document.activeElement)) hide(); }, 0);
    }
  }, true);
  window.addEventListener('resize', () => { if (panel && !panel.hidden) { pad = panel.offsetHeight; document.body.style.paddingBottom = pad + 'px'; } });
  window.PosKeyboard = { show, hide, enabled: () => !off() };
})();
