// MensaOS POS — touch-friendly modals that replace the browser's alert / confirm / prompt.
//   PosModal.confirm({title, message, okLabel, cancelLabel, danger})  -> Promise<boolean>
//   PosModal.alert({title, message, okLabel})                          -> Promise<void>
//   PosModal.number({title, message, label, value, unit, min, max, decimals, presets, allowEmpty, okLabel})
//                                                                      -> Promise<string|null>  (null = cancelled)
//   PosModal.text({title, message, label, value, placeholder, presets, multiline, required, maxLength, okLabel})
//                                                                      -> Promise<string|null>
//   PosModal.choose({title, message, options:[{value, label, sub, disabled}]}) -> Promise<value|null>
//   PosModal.pin({title, message})                                     -> Promise<string|null>
// Every function also accepts a plain string as the message. Enter confirms, Esc cancels, and the
// on-screen keypad / keyboard work by touch; a physical keyboard works too. window.alert is redirected here.
(function () {
  if (window.PosModal) return;
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  const CSS = `
  .pm-overlay{position:fixed;inset:0;z-index:10000;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(7,13,34,.62);backdrop-filter:blur(3px);animation:pm-fade .14s ease-out}
  .pm-card{width:min(440px,100%);max-height:calc(100vh - 32px);display:flex;flex-direction:column;background:var(--cream-050,#F3F9FC);border-radius:16px;box-shadow:0 24px 60px rgba(7,13,34,.45);overflow:hidden;animation:pm-pop .16s ease-out;font-family:var(--font-body,Inter,system-ui,sans-serif);color:var(--ink-900,#0B1633)}
  .pm-card.wide{width:min(640px,100%)}
  .pm-head{display:flex;align-items:center;gap:12px;padding:16px 20px;background:var(--navy-900,#072D59);color:var(--cream-050,#F3F9FC)}
  .pm-head h2{margin:0;font-size:18px;font-weight:700;letter-spacing:.01em;font-family:var(--font-display,Georgia,serif)}
  .pm-icon{flex:0 0 auto;width:34px;height:34px;border-radius:50%;display:grid;place-items:center;font-weight:800;font-size:18px;background:var(--sage-500,#DBF2FC);color:var(--navy-950,#070D22)}
  .pm-card.danger .pm-icon{background:#E5594B;color:#fff}
  .pm-card.warn .pm-icon{background:var(--gold-500,#FD6E88);color:var(--navy-950,#070D22)}
  .pm-body{padding:18px 20px 6px;overflow:auto;display:grid;gap:12px}
  .pm-msg{margin:0;font-size:15.5px;line-height:1.45;color:var(--ink-900,#0B1633);white-space:pre-line}
  .pm-label{font-size:12.5px;font-weight:700;color:var(--ink-600,#4A5873);letter-spacing:.02em;text-transform:uppercase}
  .pm-display{display:flex;align-items:baseline;justify-content:flex-end;gap:8px;min-height:68px;padding:10px 16px;background:#fff;border:2px solid var(--navy-900,#072D59);border-radius:12px;font-family:var(--font-mono,monospace);font-size:38px;font-weight:600;color:var(--navy-950,#070D22);overflow:hidden}
  .pm-display .unit{font-size:16px;color:var(--ink-400,#7A879E)}
  .pm-display.empty .val{color:var(--ink-400,#7A879E);font-size:24px}
  .pm-display.err{border-color:#D14335}
  .pm-err{min-height:18px;margin:-4px 0 0;font-size:13px;font-weight:600;color:#B42318}
  .pm-keys{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
  .pm-key,.pm-chip,.pm-btn{font:inherit;cursor:pointer;border:0;-webkit-tap-highlight-color:transparent;touch-action:manipulation;user-select:none}
  .pm-key{height:62px;border-radius:12px;background:#fff;color:var(--navy-950,#070D22);font-size:24px;font-weight:600;box-shadow:0 2px 0 rgba(7,13,34,.12),inset 0 0 0 1px rgba(7,13,34,.08);transition:transform .05s}
  .pm-key:active{transform:translateY(1px);background:var(--cream-100,#E4F1F8)}
  .pm-key.fn{background:var(--cream-100,#E4F1F8);font-size:20px}
  .pm-chips{display:flex;flex-wrap:wrap;gap:8px}
  .pm-chip{padding:10px 14px;border-radius:999px;background:#fff;color:var(--navy-900,#072D59);font-size:14px;font-weight:600;box-shadow:inset 0 0 0 1px rgba(7,13,34,.14)}
  .pm-chip:active{background:var(--sage-500,#DBF2FC)}
  .pm-input{width:100%;padding:14px 16px;border:2px solid var(--navy-900,#072D59);border-radius:12px;font:inherit;font-size:18px;background:#fff;color:var(--navy-950,#070D22);resize:none}
  .pm-input:focus{outline:3px solid rgba(219,242,252,.7);outline-offset:0}
  .pm-kbd{display:grid;gap:6px;padding:10px;background:var(--cream-100,#E4F1F8);border-radius:12px}
  .pm-kbd .row{display:flex;gap:5px;justify-content:center}
  .pm-kbd button{flex:1 1 0;min-width:0;height:46px;border:0;border-radius:8px;background:#fff;font:inherit;font-size:17px;font-weight:600;cursor:pointer;box-shadow:0 1px 0 rgba(7,13,34,.15);touch-action:manipulation}
  .pm-kbd button:active{background:var(--sage-500,#DBF2FC)}
  .pm-kbd button.space{flex:5}
  .pm-kbd button.fn{flex:1.6;background:var(--cream-050,#F3F9FC)}
  .pm-foot{display:flex;gap:10px;padding:14px 20px 18px}
  .pm-btn{flex:1;height:54px;border-radius:12px;font-size:16px;font-weight:700;background:#fff;color:var(--navy-900,#072D59);box-shadow:inset 0 0 0 2px rgba(7,13,34,.18)}
  .pm-btn:active{filter:brightness(.94)}
  .pm-btn.primary{background:var(--navy-900,#072D59);color:#fff;box-shadow:none;flex:1.4}
  .pm-btn.danger{background:#C53A2D;color:#fff;box-shadow:none;flex:1.4}
  .pm-btn:disabled{opacity:.45;cursor:default}
  .pm-toggle{justify-self:start;font:inherit;font-size:13px;font-weight:700;color:var(--navy-700,#0F4A86);background:none;border:0;padding:4px 0;cursor:pointer;text-decoration:underline}
  @keyframes pm-fade{from{opacity:0}to{opacity:1}}
  @keyframes pm-pop{from{transform:translateY(8px) scale(.98);opacity:0}to{transform:none;opacity:1}}
  @media (max-height:640px){.pm-key{height:50px;font-size:21px}.pm-display{min-height:54px;font-size:30px}}
  `;
  function ensureStyle() {
    if (document.getElementById('pm-style')) return;
    const s = document.createElement('style');
    s.id = 'pm-style'; s.textContent = CSS;
    document.head.appendChild(s);
  }

  const opts = o => (typeof o === 'string' ? { message: o } : (o || {}));
  const ICON = { info: 'i', danger: '!', warn: '!', ask: '?' };

  // Shared shell: builds the overlay, handles Esc / Enter / focus return, resolves once.
  function shell({ title, kind, wide, body, foot, onEnter }) {
    ensureStyle();
    const previous = document.activeElement;
    const ov = document.createElement('div');
    ov.className = 'pm-overlay';
    ov.setAttribute('role', 'dialog'); ov.setAttribute('aria-modal', 'true'); ov.setAttribute('aria-label', title);
    ov.innerHTML = `<div class="pm-card ${kind || ''} ${wide ? 'wide' : ''}"><div class="pm-head"><span class="pm-icon">${ICON[kind] || ICON.ask}</span><h2>${esc(title)}</h2></div>
      <div class="pm-body">${body}</div><div class="pm-foot">${foot}</div></div>`;
    document.body.appendChild(ov);
    let finish;
    const promise = new Promise(res => { finish = res; });
    const close = v => {
      document.removeEventListener('keydown', onKey, true);
      ov.remove();
      if (previous && previous.focus) { try { previous.focus(); } catch (e) { /* element gone */ } }
      finish(v);
    };
    function onKey(e) {
      if (!ov.isConnected) return;
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(ov._cancel); }
      else if (e.key === 'Enter' && onEnter && !(e.target && e.target.tagName === 'TEXTAREA' && !e.ctrlKey) && !(e.target && e.target.closest && e.target.closest('.pm-kbd,.pm-chips'))) {
        e.preventDefault(); e.stopPropagation(); onEnter();
      }
    }
    document.addEventListener('keydown', onKey, true);
    return { ov, close, promise, q: s => ov.querySelector(s), qa: s => ov.querySelectorAll(s) };
  }

  const buttons = (cancel, ok, danger) => `${cancel === false ? '' : `<button type="button" class="pm-btn" data-cancel>${esc(cancel || 'Cancel')}</button>`}<button type="button" class="pm-btn ${danger ? 'danger' : 'primary'}" data-ok>${esc(ok)}</button>`;

  function confirm(o) {
    o = opts(o);
    const s = shell({
      title: o.title || 'Please confirm', kind: o.danger ? 'danger' : 'ask',
      body: `<p class="pm-msg">${esc(o.message || '')}</p>`,
      foot: buttons(o.cancelLabel, o.okLabel || (o.danger ? 'Yes, delete' : 'Yes'), o.danger),
      onEnter: () => s.close(document.activeElement && document.activeElement.matches('[data-ok]')),
    });
    s.ov._cancel = false;
    s.q('[data-ok]').addEventListener('click', () => s.close(true));
    s.q('[data-cancel]').addEventListener('click', () => s.close(false));
    s.q('[data-cancel]').focus();   // the safe answer has focus, so a stray Enter never deletes anything
    return s.promise;
  }

  function alert(o) {
    o = opts(o);
    const s = shell({
      title: o.title || 'Notice', kind: o.kind || 'info',
      body: `<p class="pm-msg">${esc(o.message || '')}</p>`,
      foot: buttons(false, o.okLabel || 'OK'),
      onEnter: () => s.close(),
    });
    s.ov._cancel = undefined;
    s.q('[data-ok]').addEventListener('click', () => s.close());
    s.q('[data-ok]').focus();
    return s.promise;
  }

  function number(o) {
    o = opts(o);
    const decimals = o.decimals == null ? 2 : o.decimals;
    let text = o.value == null || o.value === '' ? '' : String(o.value);
    let fresh = text !== '';   // the first key replaces the starting value, like a till
    const keys = ['7', '8', '9', '4', '5', '6', '1', '2', '3', decimals > 0 ? '.' : 'C', '0', '⌫'];
    const s = shell({
      title: o.title || 'Enter a number', kind: 'ask',
      body: `${o.message ? `<p class="pm-msg">${esc(o.message)}</p>` : ''}${o.label ? `<div class="pm-label">${esc(o.label)}</div>` : ''}
        <div class="pm-display" data-display><span class="val"></span>${o.unit ? `<span class="unit">${esc(o.unit)}</span>` : ''}</div><p class="pm-err" data-err></p>
        ${o.presets && o.presets.length ? `<div class="pm-chips">${o.presets.map(p => `<button type="button" class="pm-chip" data-preset="${esc(p)}">${esc(p)}</button>`).join('')}</div>` : ''}
        <div class="pm-keys">${keys.map(k => `<button type="button" class="pm-key ${k === '⌫' || k === 'C' ? 'fn' : ''}" data-k="${k}">${k}</button>`).join('')}</div>`,
      foot: buttons(o.cancelLabel, o.okLabel || 'OK'),
      onEnter: () => submit(),
    });
    s.ov._cancel = null;
    const disp = s.q('[data-display]'), val = disp.querySelector('.val'), err = s.q('[data-err]');
    const draw = () => { val.textContent = text === '' ? (o.placeholder || '0') : text; disp.classList.toggle('empty', text === ''); };
    const fail = m => { err.textContent = m; disp.classList.add('err'); };
    function press(k) {
      err.textContent = ''; disp.classList.remove('err');
      if (k === '⌫') { text = fresh ? '' : text.slice(0, -1); }
      else if (k === 'C') { text = ''; }
      else if (k === '.') { if (fresh) text = ''; if (!text.includes('.')) text = (text === '' ? '0' : text) + '.'; }
      else {
        if (fresh) text = '';
        const dot = text.indexOf('.');
        if (dot >= 0 && text.length - dot - 1 >= decimals) { fresh = false; return draw(); }
        text = text === '0' ? k : text + k;
      }
      fresh = false; draw();
    }
    function submit() {
      if (text === '' || text === '.') { if (o.allowEmpty) return s.close(''); return fail('Enter a number.'); }
      const n = parseFloat(text);
      if (!isFinite(n)) return fail('Enter a number.');
      if (o.min != null && n < o.min) return fail(`Must be at least ${o.min}.`);
      if (o.max != null && n > o.max) return fail(`Must be at most ${o.max}.`);
      s.close(String(n));
    }
    s.qa('[data-k]').forEach(b => b.addEventListener('click', () => press(b.dataset.k)));
    s.qa('[data-preset]').forEach(b => b.addEventListener('click', () => { text = b.dataset.preset; fresh = false; err.textContent = ''; disp.classList.remove('err'); draw(); }));
    s.q('[data-ok]').addEventListener('click', submit);
    s.q('[data-cancel]').addEventListener('click', () => s.close(null));
    // A physical keyboard types straight into the display.
    const typed = e => {
      if (!s.ov.isConnected || e.ctrlKey || e.metaKey) return;
      if (/^[0-9]$/.test(e.key)) press(e.key);
      else if ((e.key === '.' || e.key === ',') && decimals > 0) press('.');
      else if (e.key === 'Backspace') press('⌫');
      else if (e.key === 'Delete') press('C');
      else return;
      e.preventDefault();
    };
    document.addEventListener('keydown', typed);
    s.promise.then(() => document.removeEventListener('keydown', typed));
    draw();
    return s.promise;
  }

  const KB = [['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'], ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l'], ['⇧', 'z', 'x', 'c', 'v', 'b', 'n', 'm', '⌫'], ['123', 'space', '.', ',']];
  const KB_NUM = [['1', '2', '3', '4', '5', '6', '7', '8', '9', '0'], ['-', '/', ':', ';', '(', ')', '&', '@', '"'], ['#', '.', ',', '?', '!', "'", '%', '+', '⌫'], ['ABC', 'space', '.', ',']];

  function text(o) {
    o = opts(o);
    const field = o.multiline
      ? `<textarea class="pm-input" rows="3" data-in data-no-osk maxlength="${o.maxLength || 250}" placeholder="${esc(o.placeholder || '')}">${esc(o.value || '')}</textarea>`
      : `<input class="pm-input" data-in data-no-osk type="text" autocomplete="off" maxlength="${o.maxLength || 250}" placeholder="${esc(o.placeholder || '')}" value="${esc(o.value || '')}">`;
    const s = shell({
      title: o.title || 'Enter text', kind: 'ask', wide: true,
      body: `${o.message ? `<p class="pm-msg">${esc(o.message)}</p>` : ''}${o.label ? `<div class="pm-label">${esc(o.label)}</div>` : ''}${field}<p class="pm-err" data-err></p>
        ${o.presets && o.presets.length ? `<div class="pm-chips">${o.presets.map(p => `<button type="button" class="pm-chip" data-preset="${esc(p)}">${esc(p)}</button>`).join('')}</div>` : ''}
        <button type="button" class="pm-toggle" data-kb-toggle>Show on-screen keyboard</button><div class="pm-kbd" data-kbd hidden></div>`,
      foot: buttons(o.cancelLabel, o.okLabel || 'OK'),
      onEnter: () => submit(),
    });
    s.ov._cancel = null;
    const input = s.q('[data-in]'), err = s.q('[data-err]'), kbd = s.q('[data-kbd]');
    let shift = false, numeric = false;
    const insert = str => {
      const a = input.selectionStart == null ? input.value.length : input.selectionStart, b = input.selectionEnd == null ? a : input.selectionEnd;
      if (input.value.length - (b - a) + str.length > (o.maxLength || 250)) return;
      input.value = input.value.slice(0, a) + str + input.value.slice(b);
      input.setSelectionRange(a + str.length, a + str.length);
    };
    const back = () => {
      const a = input.selectionStart, b = input.selectionEnd;
      if (a !== b) { input.value = input.value.slice(0, a) + input.value.slice(b); input.setSelectionRange(a, a); }
      else if (a > 0) { input.value = input.value.slice(0, a - 1) + input.value.slice(a); input.setSelectionRange(a - 1, a - 1); }
    };
    const drawKb = () => {
      kbd.innerHTML = (numeric ? KB_NUM : KB).map(r => `<div class="row">${r.map(k => {
        const fn = ['⇧', '⌫', '123', 'ABC'].includes(k);
        const label = k === 'space' ? 'space' : (!numeric && shift && k.length === 1 ? k.toUpperCase() : k);
        return `<button type="button" data-key="${esc(k)}" class="${k === 'space' ? 'space' : fn ? 'fn' : ''}">${esc(label)}</button>`;
      }).join('')}</div>`).join('');
    };
    kbd.addEventListener('mousedown', e => e.preventDefault());   // keep the caret in the field
    kbd.addEventListener('click', e => {
      const b = e.target.closest('[data-key]'); if (!b) return;
      const k = b.dataset.key;
      if (k === '⌫') back();
      else if (k === 'space') insert(' ');
      else if (k === '⇧') { shift = !shift; drawKb(); }
      else if (k === '123') { numeric = true; drawKb(); }
      else if (k === 'ABC') { numeric = false; drawKb(); }
      else { insert(!numeric && shift ? k.toUpperCase() : k); if (shift) { shift = false; drawKb(); } }
      input.focus();
    });
    s.q('[data-kb-toggle]').addEventListener('click', e => {
      kbd.hidden = !kbd.hidden; e.target.textContent = kbd.hidden ? 'Show on-screen keyboard' : 'Hide on-screen keyboard';
      if (!kbd.hidden) drawKb(); input.focus();
    });
    s.qa('[data-preset]').forEach(b => b.addEventListener('click', () => {
      const cur = input.value.trim();
      input.value = o.presetsReplace === false && cur ? cur + ', ' + b.dataset.preset : b.dataset.preset;
      err.textContent = ''; input.focus();
    }));
    function submit() {
      const v = input.value.trim();
      if (!v && o.required) { err.textContent = o.requiredMessage || 'This cannot be empty.'; input.focus(); return; }
      s.close(v);
    }
    s.q('[data-ok]').addEventListener('click', submit);
    s.q('[data-cancel]').addEventListener('click', () => s.close(null));
    kbd.hidden = false; drawKb(); s.q('[data-kb-toggle]').textContent = 'Hide on-screen keyboard';   // touch first: the keyboard is there at once
    input.setAttribute('inputmode', 'none');
    input.focus(); input.setSelectionRange(input.value.length, input.value.length);
    return s.promise;
  }

  function pin(o) {
    o = opts(o);
    let digits = '';
    const keys = ['1', '2', '3', '4', '5', '6', '7', '8', '9', 'C', '0', '⌫'];
    const s = shell({
      title: o.title || 'Confirmation needed', kind: 'warn',
      body: `<p class="pm-msg">${esc(o.message || 'Someone with permission must confirm. Enter their PIN.')}</p>
        <div class="pm-display" data-display style="justify-content:center;letter-spacing:.35em"><span class="val"></span></div>
        <div class="pm-keys">${keys.map(k => `<button type="button" class="pm-key ${k === '⌫' || k === 'C' ? 'fn' : ''}" data-k="${k}">${k}</button>`).join('')}</div>`,
      foot: buttons(o.cancelLabel, o.okLabel || 'Confirm'),
      onEnter: () => submit(),
    });
    s.ov._cancel = null;
    const disp = s.q('[data-display]'), val = disp.querySelector('.val');
    const draw = () => { val.textContent = '•'.repeat(digits.length) || ' '; };
    function press(k) {
      if (k === '⌫') digits = digits.slice(0, -1); else if (k === 'C') digits = ''; else if (digits.length < 12) digits += k;
      draw();
    }
    function submit() { if (digits) s.close(digits); else disp.classList.add('err'); }
    s.qa('[data-k]').forEach(b => b.addEventListener('click', () => press(b.dataset.k)));
    s.q('[data-ok]').addEventListener('click', submit);
    s.q('[data-cancel]').addEventListener('click', () => s.close(null));
    const typed = e => {
      if (!s.ov.isConnected) return;
      if (/^[0-9]$/.test(e.key)) press(e.key); else if (e.key === 'Backspace') press('⌫'); else return;
      e.preventDefault();
    };
    document.addEventListener('keydown', typed);
    s.promise.then(() => document.removeEventListener('keydown', typed));
    draw();
    return s.promise;
  }


  // PosModal.choose({title, message, options:[{value, label, sub, disabled}], cancelLabel}) -> Promise<value|null>
  function choose(o) {
    o = opts(o);
    const list = o.options || [];
    const s = shell({
      title: o.title || 'Choose', kind: 'ask', wide: list.length > 6,
      body: `${o.message ? `<p class="pm-msg">${esc(o.message)}</p>` : ''}
        ${list.length ? `<div class="pm-choices" style="display:grid;gap:8px;grid-template-columns:repeat(auto-fill,minmax(${list.length > 6 ? 130 : 200}px,1fr));max-height:52vh;overflow:auto;padding:2px">${list.map((x, i) => `<button type="button" class="pm-chip" data-i="${i}" ${x.disabled ? 'disabled' : ''} style="border-radius:12px;min-height:56px;text-align:left;display:grid;gap:2px;align-content:center;${x.disabled ? 'opacity:.45' : ''}"><span>${esc(x.label)}</span>${x.sub ? `<small style="font-weight:500;color:var(--ink-600,#4A5873)">${esc(x.sub)}</small>` : ''}</button>`).join('')}</div>` : `<p class="pm-msg">${esc(o.empty || 'Nothing to choose from.')}</p>`}`,
      foot: buttons(false, o.cancelLabel || 'Cancel').replace('pm-btn primary', 'pm-btn'),
      onEnter: () => {},
    });
    s.ov._cancel = null;
    s.qa('[data-i]').forEach(b => b.addEventListener('click', () => s.close(list[Number(b.dataset.i)].value)));
    s.q('[data-ok]').addEventListener('click', () => s.close(null));
    return s.promise;
  }

  window.PosModal = { confirm, alert, number, text, pin, choose };
  // Anything that still calls alert() gets the POS look (it no longer blocks, which none of the callers rely on).
  window.alert = msg => { alert({ message: msg == null ? '' : String(msg) }); };
})();
