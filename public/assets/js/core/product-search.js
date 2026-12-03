// MensaOS POS — product search modal with an on-screen keyboard (touch first, a real keyboard works too).
//   ProductSearch.open({ items: [{id,name,price,outOfStock,category?}], currency: 'KSh', onPick(item) })
// Results update as you type. Tap a result to add it; Esc or Cancel closes.
(function () {
  if (window.ProductSearch) return;
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const ROWS = [
    ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '-', '=', '<back>'],
    ['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p', '[', ']'],
    ['`', 'a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', ';', "'", '\\'],
    ['<shift>', 'z', 'x', 'c', 'v', 'b', 'n', 'm', ',', '.', '/', '<enter>'],
    ['<space>'],
  ];
  const SHIFTED = { '1': '!', '2': '@', '3': '#', '4': '$', '5': '%', '6': '^', '7': '&', '8': '*', '9': '(', '0': ')', '-': '_', '=': '+', '[': '{', ']': '}', ';': ':', "'": '"', ',': '<', '.': '>', '/': '?', '`': '~', '\\': '|' };

  const style = document.createElement('style');
  style.textContent = `
  .ps-overlay{position:fixed;inset:0;z-index:10050;display:flex;align-items:center;justify-content:center;padding:12px;background:rgba(7,13,34,.62)}
  .ps-card{width:min(900px,100%);max-height:calc(100vh - 24px);display:flex;flex-direction:column;background:#3b3f3f;color:#fff;box-shadow:0 24px 60px rgba(0,0,0,.5);font-family:var(--font-body,Inter,system-ui,sans-serif)}
  .ps-title{text-align:center;padding:16px 12px 14px;font-size:15px;letter-spacing:.04em;text-transform:uppercase}
  .ps-results{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;padding:6px 20px 14px;min-height:150px;max-height:260px;overflow:auto;align-content:start}
  .ps-res{display:flex;justify-content:space-between;align-items:flex-start;gap:8px;min-height:62px;padding:10px 12px;background:#fff;color:#0B1633;border:0;border-radius:2px;text-align:left;cursor:pointer;font:inherit;touch-action:manipulation}
  .ps-res:active{background:#e6edc8}
  .ps-res b{display:block;font-size:14px}
  .ps-res small{display:block;font-size:12px;color:#555;margin-top:2px}
  .ps-res .pr{font-size:13px;font-variant-numeric:tabular-nums}
  .ps-res.oos{opacity:.5}
  .ps-none{grid-column:1/-1;text-align:center;color:#c8cccc;padding:40px 0;font-size:15px}
  .ps-kb{display:grid;gap:2px;background:#2a2d2d;padding:0}
  .ps-kb[hidden]{display:none}
  .ps-row{display:flex;gap:2px;justify-content:center}
  .ps-key{flex:1 1 0;min-width:0;height:54px;background:#fff;color:#0B1633;border:0;font-size:20px;cursor:pointer;touch-action:manipulation;font-family:inherit}
  .ps-key:active{background:#dfe6b4}
  .ps-key.fn{background:#8b8f8f;color:#fff;font-size:15px}
  .ps-key.wide{flex:1.7 1 0}
  .ps-key.space{flex:6 1 0}
  .ps-key.on{background:#dfe68a}
  .ps-bar{display:flex;align-items:center;gap:14px;background:#252828;height:66px;padding:0 0 0 0}
  .ps-bar>*{flex:0 0 auto}
  .ps-kbt{width:90px;height:100%;border:0;background:#dfe68a;color:#222;cursor:pointer;display:grid;place-items:center}
  .ps-input{flex:1 1 auto!important;height:44px;border:2px solid #dfe68a;background:#fff;color:#111;font-size:20px;padding:0 10px;outline:0;min-width:0}
  .ps-icon{width:44px;height:44px;border:0;background:transparent;color:#fff;font-size:26px;cursor:pointer}
  .ps-go{border:0;background:transparent;color:#fff;cursor:pointer;display:grid;gap:2px;justify-items:center;font-size:11px;letter-spacing:.06em;padding:0 20px}
  .ps-cancel{border:0;background:transparent;color:#fff;font-weight:700;font-size:17px;padding:0 28px;height:100%;cursor:pointer}
  @media (max-width:760px){.ps-results{grid-template-columns:repeat(2,1fr)}.ps-key{height:46px;font-size:17px}}`;
  document.head.appendChild(style);

  function open(opts) {
    opts = opts || {};
    const items = (opts.items || []).slice();
    const cur = opts.currency || (window.POS && window.POS.currency) || '';
    let shift = false, kbShown = true;
    const ov = document.createElement('div');
    ov.className = 'ps-overlay';
    ov.innerHTML = `<div class="ps-card" role="dialog" aria-modal="true" aria-label="Search product">
      <div class="ps-title">Search product</div>
      <div class="ps-results" id="psRes" aria-live="polite"></div>
      <div class="ps-kb" id="psKb"></div>
      <div class="ps-bar">
        <button type="button" class="ps-kbt" id="psKbt" title="Show or hide the keyboard" aria-label="Show or hide the keyboard"><svg width="46" height="34" viewBox="0 0 46 34" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="2" y="4" width="42" height="26" rx="3"/><path d="M8 11h3M15 11h3M22 11h3M29 11h3M36 11h3M8 17h3M15 17h3M22 17h3M29 17h3M36 17h3M13 24h20"/></svg></button>
        <input class="ps-input" id="psIn" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" aria-label="Product name" placeholder="Type a product name">
        <button type="button" class="ps-icon" id="psClear" title="Clear" aria-label="Clear">&#x2715;</button>
        <button type="button" class="ps-icon" id="psHide" title="Hide the keyboard" aria-label="Hide the keyboard">&#x2B07;</button>
        <button type="button" class="ps-go" id="psGo"><svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>SEARCH</button>
        <button type="button" class="ps-cancel" id="psCancel">Cancel</button>
      </div></div>`;
    document.body.appendChild(ov);
    const $ = id => ov.querySelector('#' + id);
    const input = $('psIn'), kb = $('psKb'), res = $('psRes');

    function drawKeys() {
      kb.innerHTML = ROWS.map((r, ri) => `<div class="ps-row" style="${ri === 1 ? 'padding:0 3%' : ri === 2 ? 'padding:0 1%' : ''}">${r.map(k => {
        if (k === '<back>') return '<button type="button" class="ps-key fn wide" data-k="back" aria-label="Backspace">&#x232B;</button>';
        if (k === '<shift>') return `<button type="button" class="ps-key fn wide${shift ? ' on' : ''}" data-k="shift">Shift</button>`;
        if (k === '<enter>') return '<button type="button" class="ps-key fn wide" data-k="enter">Enter</button>';
        if (k === '<space>') return '<button type="button" class="ps-key fn" style="flex:0 0 12%;visibility:hidden" tabindex="-1"></button><button type="button" class="ps-key space" data-k="space" aria-label="Space"></button><button type="button" class="ps-key fn wide" data-k="erase">Erase all</button>';
        const ch = shift ? (SHIFTED[k] || k.toUpperCase()) : k;
        return `<button type="button" class="ps-key" data-k="${esc(ch)}">${esc(ch)}</button>`;
      }).join('')}</div>`).join('');
    }

    const tokens = () => input.value.toLowerCase().split(/\s+/).filter(Boolean);
    function show() {
      const t = tokens();
      if (!t.length) { res.innerHTML = '<div class="ps-none">Start typing to find a product.</div>'; return; }
      const hits = items.filter(i => { const h = (i.name + ' ' + (i.category || '')).toLowerCase(); return t.every(x => h.includes(x)); })
        .sort((a, b) => (a.name.toLowerCase().startsWith(t[0]) ? 0 : 1) - (b.name.toLowerCase().startsWith(t[0]) ? 0 : 1) || a.name.localeCompare(b.name))
        .slice(0, 24);
      res.innerHTML = hits.length ? hits.map(i => `<button type="button" class="ps-res${i.outOfStock ? ' oos' : ''}" data-id="${i.id}"><span><b>${esc(i.name)}</b><small>${i.outOfStock ? 'Out of stock' : esc(i.category || i.name)}</small></span><span class="pr">${Number(i.price).toFixed(2)}</span></button>`).join('')
        : `<div class="ps-none">Nothing matches "${esc(input.value.trim())}".</div>`;
    }

    function close() { document.removeEventListener('keydown', onKey, true); ov.remove(); }
    function type(s) {
      const a = input.selectionStart == null ? input.value.length : input.selectionStart, b = input.selectionEnd == null ? a : input.selectionEnd;
      input.value = input.value.slice(0, a) + s + input.value.slice(b);
      input.setSelectionRange(a + s.length, a + s.length);
      if (shift) { shift = false; drawKeys(); }
      show();
    }
    function back() {
      const a = input.selectionStart, b = input.selectionEnd;
      if (a !== b) input.value = input.value.slice(0, a) + input.value.slice(b);
      else if (a > 0) { input.value = input.value.slice(0, a - 1) + input.value.slice(a); input.setSelectionRange(a - 1, a - 1); }
      show();
    }
    function pick(id) {
      const it = items.find(i => String(i.id) === String(id));
      if (!it) return;
      close();
      if (opts.onPick) opts.onPick(it);
    }
    function search() {
      show();
      const only = res.querySelectorAll('.ps-res');
      if (only.length === 1) pick(only[0].dataset.id);   // one match: Search adds it
    }
    function setKb(on) { kbShown = on; kb.hidden = !on; $('psHide').innerHTML = on ? '&#x2B07;' : '&#x2B06;'; if (!on) input.focus(); }

    kb.addEventListener('pointerdown', e => e.preventDefault());   // keep the caret in the box
    kb.addEventListener('click', e => {
      const b = e.target.closest('[data-k]'); if (!b) return;
      const k = b.dataset.k;
      if (k === 'back') back(); else if (k === 'shift') { shift = !shift; drawKeys(); }
      else if (k === 'enter') search(); else if (k === 'space') type(' ');
      else if (k === 'erase') { input.value = ''; show(); } else type(k);
      input.focus({ preventScroll: true });
    });
    res.addEventListener('click', e => { const b = e.target.closest('.ps-res'); if (b) pick(b.dataset.id); });
    input.addEventListener('input', show);
    input.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); search(); } });
    $('psKbt').addEventListener('click', () => setKb(!kbShown));
    $('psHide').addEventListener('click', () => setKb(!kbShown));
    $('psClear').addEventListener('click', () => { input.value = ''; show(); input.focus(); });
    $('psGo').addEventListener('click', search);
    $('psCancel').addEventListener('click', close);
    ov.addEventListener('click', e => { if (e.target === ov) close(); });
    function onKey(e) { if (e.key === 'Escape') { e.stopPropagation(); close(); } }
    document.addEventListener('keydown', onKey, true);

    // On a tablet the system keyboard would cover the results: use ours.
    input.setAttribute('inputmode', 'none');
    drawKeys(); show();
    if (opts.query) { input.value = opts.query; show(); }
    input.focus();
  }

  window.ProductSearch = { open };
})();
