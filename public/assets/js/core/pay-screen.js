// MensaOS POS — touch payment screen: big payment-method tiles, an on-screen calculator, quick cash amounts,
// part payments and live change. It only collects the cashier's choice; the server decides whether anything is paid.
//
//   PayScreen.open({ title, subtitle, balance, total, paid, payments:[{label, amount}], tenders, preselect, money, whole })
//     -> Promise<null | { plugin_id, amount, fields }>
(function () {
  if (window.PayScreen) return;
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const round2 = n => Math.round((n + Number.EPSILON) * 100) / 100;

  const SVG = d => `<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">${d}</svg>`;
  const ICON = {
    cash: SVG('<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.6"/><path d="M6 9.5v.01M18 14.5v.01"/>'),
    phone: SVG('<rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/>'),
    card: SVG('<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/>'),
    wallet: SVG('<path d="M20 7H5a2 2 0 0 1 0-4h13v4Z"/><path d="M3 5v14a2 2 0 0 0 2 2h15V7"/><circle cx="16.5" cy="14" r="1.2"/>'),
  };
  const COLORS = { cash: '#1F7A4D', 'mpesa-daraja': '#3F9A2B', 'airtel-money': '#D4262F', pesapal: '#2F5FB5' };
  const look = t => ({
    c: COLORS[t.plugin_id] || (t.method === 'cash' ? '#1F7A4D' : t.method === 'mobile_money' ? '#0F7C8C' : t.method === 'card' ? '#2F5FB5' : '#6B4FA0'),
    icon: t.method === 'cash' ? ICON.cash : t.method === 'mobile_money' ? ICON.phone : t.method === 'card' ? ICON.card : ICON.wallet,
  });

  // "500+200" -> 700. Anything else that is not a plain sum is not a number.
  function evalExpr(s) {
    if (s == null || s === '') return NaN;
    const parts = String(s).split('+').filter(p => p !== '');
    if (!parts.length) return NaN;
    let sum = 0;
    for (const p of parts) { const n = Number(p); if (!isFinite(n) || n < 0) return NaN; sum += n; }
    return round2(sum);
  }

  const CSS = `
  .ps{position:fixed;inset:0;z-index:9000;display:flex;flex-direction:column;background:var(--navy-950,#070D22);color:var(--cream-050,#F3F9FC);font-family:var(--font-body,Inter,system-ui,sans-serif);animation:ps-in .16s ease-out}
  .ps *{box-sizing:border-box}
  .ps button{font:inherit;cursor:pointer;border:0;touch-action:manipulation;-webkit-tap-highlight-color:transparent;user-select:none}
  .ps-top{flex:0 0 auto;display:flex;align-items:center;gap:14px;padding:12px 20px;background:var(--navy-900,#072D59)}
  .ps-top h2{margin:0;font-family:var(--font-display,Georgia,serif);font-size:21px;font-weight:600}
  .ps-top small{color:rgba(219,242,252,.65);font-size:13.5px}
  .ps-x{margin-left:auto;height:44px;padding:0 18px;border-radius:10px;background:rgba(219,242,252,.12);color:#fff;font-weight:700}
  .ps-body{flex:1;min-height:0;display:grid;grid-template-columns:minmax(290px,360px) 1fr;gap:0}
  .ps-sum{background:var(--navy-800,#0A3A70);padding:18px 20px;overflow:auto;display:flex;flex-direction:column;gap:10px}
  .ps-row{display:flex;justify-content:space-between;gap:12px;font-size:15px;color:rgba(219,242,252,.8)}
  .ps-row b{font-family:var(--font-mono,monospace);font-weight:600;color:#fff}
  .ps-due{margin-top:4px;padding:14px 16px;border-radius:14px;background:var(--cream-050,#F3F9FC);color:var(--navy-950,#070D22)}
  .ps-due span{display:block;font-size:13px;font-weight:700;color:var(--ink-600,#4A5873)}
  .ps-due b{display:block;font-family:var(--font-mono,monospace);font-size:34px;font-weight:600;line-height:1.15}
  .ps-chg{padding:14px 16px;border-radius:14px;background:rgba(219,242,252,.08)}
  .ps-chg span{display:block;font-size:13px;font-weight:700;color:rgba(219,242,252,.7)}
  .ps-chg b{display:block;font-family:var(--font-mono,monospace);font-size:30px;font-weight:600;color:#8FE0A8}
  .ps-chg.short b{color:#FF9C90}
  .ps-main{padding:16px 20px;overflow:auto;display:flex;flex-direction:column;gap:14px;min-width:0}
  .ps-tenders{display:grid;grid-template-columns:repeat(auto-fit,minmax(132px,1fr));gap:10px}
  .ps-tender{position:relative;min-height:92px;padding:12px 10px;border-radius:14px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;background:color-mix(in srgb,var(--c) 18%,#0A3A70);color:#fff;font-weight:700;font-size:15px;box-shadow:inset 0 0 0 2px color-mix(in srgb,var(--c) 55%,transparent);transition:transform .06s}
  .ps-tender:active{transform:scale(.98)}
  .ps-tender svg{color:color-mix(in srgb,var(--c) 45%,#fff)}
  .ps-tender.on{background:var(--c);box-shadow:0 0 0 3px #fff;}
  .ps-tender.on svg{color:#fff}
  .ps-tender.on::after{content:"✓";position:absolute;top:6px;right:10px;font-size:16px}
  .ps-work{display:grid;grid-template-columns:minmax(230px,1fr) minmax(260px,330px);gap:16px;align-items:start}
  .ps-fields{display:grid;gap:10px}
  .ps-field{display:block;width:100%;text-align:left;padding:10px 14px;border-radius:12px;background:rgba(219,242,252,.07);color:#fff;box-shadow:inset 0 0 0 2px transparent}
  .ps-field.on{background:rgba(219,242,252,.14);box-shadow:inset 0 0 0 2px var(--c,#DBF2FC)}
  .ps-field small{display:block;font-size:12.5px;font-weight:700;color:rgba(219,242,252,.65)}
  .ps-field b{display:block;min-height:32px;font-family:var(--font-mono,monospace);font-size:26px;font-weight:600;overflow-wrap:anywhere}
  .ps-field b.ph{font-size:16px;color:rgba(219,242,252,.4);font-weight:500;font-family:inherit;padding-top:6px}
  .ps-field i{display:block;font-style:normal;font-size:12.5px;color:#C9D6B8}
  .ps-chips{display:flex;flex-wrap:wrap;gap:8px}
  .ps-chip{min-height:46px;padding:0 16px;border-radius:999px;background:rgba(219,242,252,.1);color:#fff;font-weight:700;font-size:15px;box-shadow:inset 0 0 0 1px rgba(219,242,252,.18)}
  .ps-chip:active{background:rgba(219,242,252,.25)}
  .ps-chip.sel{background:#fff;color:var(--navy-950,#070D22)}
  .ps-lbl{font-size:12.5px;font-weight:700;color:rgba(219,242,252,.6);margin:0 0 6px}
  .ps-pad{display:grid;grid-template-columns:repeat(4,1fr);gap:8px}
  .ps-key{height:64px;border-radius:12px;background:#fff;color:var(--navy-950,#070D22);font-size:25px;font-weight:600;box-shadow:0 3px 0 rgba(0,0,0,.28)}
  .ps-key:active{transform:translateY(2px);box-shadow:0 1px 0 rgba(0,0,0,.28)}
  .ps-key.fn{background:#D9DDEA;font-size:21px}
  .ps-key.op{background:var(--sage-500,#DBF2FC)}
  .ps-key[disabled]{opacity:.35}
  .ps-foot{flex:0 0 auto;display:flex;align-items:center;gap:14px;padding:12px 20px;background:var(--navy-900,#072D59)}
  .ps-err{flex:1;min-height:20px;font-size:14.5px;font-weight:600;color:#FFB4AA}
  .ps-pay{min-width:min(420px,60%);height:66px;padding:0 24px;border-radius:14px;background:var(--c,#1F7A4D);color:#fff;font-size:20px;font-weight:800;letter-spacing:.01em}
  .ps-pay[disabled]{background:#3A3F63;color:rgba(255,255,255,.55)}
  .ps-cancel{height:66px;padding:0 22px;border-radius:14px;background:rgba(219,242,252,.12);color:#fff;font-size:17px;font-weight:700}
  @keyframes ps-in{from{opacity:0}to{opacity:1}}
  @media (max-width:900px){.ps-body{grid-template-columns:1fr;overflow:auto}.ps-sum{flex-direction:row;flex-wrap:wrap}.ps-sum>*{flex:1 1 220px}.ps-work{grid-template-columns:1fr}}
  `;

  function open(o) {
    if (!document.getElementById('ps-style')) { const s = document.createElement('style'); s.id = 'ps-style'; s.textContent = CSS; document.head.appendChild(s); }
    const money = o.money || (v => Number(v).toFixed(2));
    const balance = round2(Number(o.balance));
    const tenders = o.tenders;
    const NOTES = o.notes || [50, 100, 200, 500, 1000];
    let redeemNote = '';
    let tender = tenders.find(t => t.plugin_id === o.preselect) || tenders[0];
    let buf = {};          // target -> typed text. 'amount' missing = the whole balance
    let fresh = {};        // target -> the next key replaces the value (it was pre-filled)
    let active = null;
    let error = '';

    const isNum = f => f.type === 'number';
    const isPhone = f => /phone/i.test(f.key);
    const keyed = f => 'f:' + f.key;
    const fieldOf = target => (tender.fields || []).find(f => keyed(f) === target);
    const change = () => !!tender.change;
    const receivedField = () => (tender.fields || []).find(f => isNum(f));

    function chooseDefault() {
      const r = change() ? receivedField() : null;
      if (r) return keyed(r);
      const first = (tender.fields || []).find(f => f.required) || (tender.fields || [])[0];
      return first ? keyed(first) : 'amount';
    }
    active = chooseDefault();
    if (o.received && change() && receivedField()) { buf[keyed(receivedField())] = String(o.received); fresh[keyed(receivedField())] = true; }

    const amountValue = () => (buf.amount === undefined ? balance : evalExpr(buf.amount));
    const receivedValue = () => {
      const r = receivedField();
      if (!r) return NaN;
      const raw = buf[keyed(r)];
      return raw === undefined || raw === '' ? amountValue() : evalExpr(raw);
    };

    function problem() {
      const a = amountValue();
      if (!isFinite(a) || a <= 0) return 'Enter the amount to pay.';
      if (a > balance + 0.001) return `That is more than the balance of ${money(balance)}.`;
      if (tender.whole_amount && Math.abs(a - Math.round(a)) > 0.001) return `${tender.label} takes whole amounts only.`;
      if (tender.min_amount && a < tender.min_amount) return `The smallest ${tender.label} payment is ${money(tender.min_amount)}.`;
      if (change()) {
        const r = receivedValue();
        if (!isFinite(r)) return 'Enter the cash received.';
        if (r + 0.001 < a) return `Short by ${money(a - r)}.`;
      }
      for (const f of tender.fields || []) {
        const v = (buf[keyed(f)] || '').trim();
        if (f.required && !v && !isNum(f)) return `${f.label} is required.`;
      }
      return '';
    }

    const root = document.createElement('div');
    root.className = 'ps';
    root.setAttribute('role', 'dialog'); root.setAttribute('aria-modal', 'true'); root.setAttribute('aria-label', 'Take payment');
    document.body.appendChild(root);

    let finish; const promise = new Promise(r => { finish = r; });
    const close = v => { document.removeEventListener('keydown', onKey, true); root.remove(); finish(v); };

    function display(target) {
      const raw = buf[target];
      if (target === 'amount') return raw === undefined ? String(balance.toFixed(2)) : raw;
      return raw || '';
    }

    function fieldBox(target, label, extra) {
      const val = display(target), cls = target === active ? ' on' : '';
      const sumNote = /\+/.test(val) && isFinite(evalExpr(val)) ? `<i>= ${money(evalExpr(val))}</i>` : '';
      return `<button type="button" class="ps-field${cls}" data-target="${esc(target)}"><small>${esc(label)}</small>${val ? `<b>${esc(val)}</b>` : `<b class="ph">${esc(extra || 'Tap to enter')}</b>`}${sumNote}</button>`;
    }

    function suggestions(a) {
      const out = [];
      for (const step of [10, 50, 100, 500, 1000]) {
        const v = Math.ceil(a / step - 1e-9) * step;
        if (v > a + 0.001 && !out.includes(v)) out.push(v);
        if (out.length === 4) break;
      }
      return out;
    }

    function render() {
      const look_ = look(tender);
      const a = amountValue(), p = problem();
      const r = receivedField();
      const recv = change() ? receivedValue() : NaN;
      const sumHTML = `
        <div class="ps-row"><span>Total</span><b>${money(o.total)}</b></div>
        ${(o.payments || []).map(x => `<div class="ps-row"><span>Paid by ${esc(x.label)}</span><b>− ${money(x.amount)}</b></div>`).join('')}
        <div class="ps-due"><span>Balance due</span><b>${money(balance)}</b></div>
        ${isFinite(a) && a > 0 && a < balance - 0.001 ? `<div class="ps-row"><span>After this payment</span><b>${money(balance - a)}</b></div>` : ''}
        ${change() && isFinite(recv) && isFinite(a) ? `<div class="ps-chg ${recv + 0.001 < a ? 'short' : ''}"><span>${recv + 0.001 < a ? 'Short by' : 'Change to give'}</span><b>${money(Math.abs(recv - a))}</b></div>` : ''}`;

      const fields = (tender.fields || []).map(f => fieldBox(keyed(f), f.label + (f.required || isNum(f) ? '' : ' (optional)'), f.placeholder)).join('');
      const checkBox = tender.redeem ? `<div><button type="button" class="ps-chip" data-check="1">Check ${esc(tender.redeem === 'points' ? 'points' : tender.redeem === 'coupon' ? 'coupon' : 'voucher')} value</button>${redeemNote ? `<p class="ps-hint" style="margin:6px 0 0;font-size:13px">${esc(redeemNote)}</p>` : ''}<p class="ps-hint" style="margin:6px 0 0;font-size:12px;opacity:.7">The value is taken from the bill automatically. If the bill is more, pay the rest by cash, M-Pesa or card.</p></div>` : '';
      const quick = change() && r ? `
        <div><p class="ps-lbl">Cash received</p><div class="ps-chips">
          <button type="button" class="ps-chip" data-recv="exact">Exact</button>
          ${suggestions(isFinite(a) ? a : balance).map(v => `<button type="button" class="ps-chip" data-recv="${v}">${money(v).replace(/\.00$/, '')}</button>`).join('')}
        </div><div class="ps-chips" style="margin-top:8px">${NOTES.map(v => `<button type="button" class="ps-chip" data-recv="${v}">${v}</button>`).join('')}</div></div>` : '';
      const hasPaid = (o.payments || []).length > 0;
      const hint = balance > 0 ? `<p class="ps-hint" style="margin:0;font-size:13px;opacity:.75">${hasPaid ? `Pay the rest (${money(balance)}) by any method, or part of it and continue.` : 'Paying with more than one method? Enter the amount for this method, take it, then pick the next method for what is left.'}</p>` : '';
      const split = balance > 0 ? `
        ${hint}
        <div><p class="ps-lbl">Amount for this payment</p><div class="ps-chips">
          <button type="button" class="ps-chip ${buf.amount === undefined ? 'sel' : ''}" data-split="1">Full balance</button>
          ${[2, 3, 4].map(n => `<button type="button" class="ps-chip" data-split="${n}">1/${n}</button>`).join('')}
        </div></div>` : '';
      const keys = ['7', '8', '9', '⌫', '4', '5', '6', '+', '1', '2', '3', 'C', '0', '00', '.', ''];
      const pad = keys.map(k => k === '' ? '<span></span>' : `<button type="button" class="ps-key ${'⌫C'.includes(k) && k ? 'fn' : k === '+' ? 'op' : ''}" data-k="${k}" ${isPadKeyDisabled(k) ? 'disabled' : ''}>${k}</button>`).join('');

      root.style.setProperty('--c', look_.c);
      root.innerHTML = `
        <div class="ps-top"><div><h2>${esc(o.title || 'Take payment')}</h2><small>${esc(o.subtitle || '')}</small></div><button type="button" class="ps-x" data-close>Close</button></div>
        <div class="ps-body">
          <aside class="ps-sum">${sumHTML}</aside>
          <section class="ps-main">
            <div><p class="ps-lbl">Pay by</p><div class="ps-tenders">${tenders.map(t => { const l = look(t); return `<button type="button" class="ps-tender ${t.plugin_id === tender.plugin_id ? 'on' : ''}" style="--c:${l.c}" data-tender="${esc(t.plugin_id)}">${l.icon}<span>${esc(t.label)}</span></button>`; }).join('')}</div></div>
            <div class="ps-work">
              <div class="ps-fields">${fieldBox('amount', 'Amount to pay now', '')}${fields}${checkBox}${quick}${split}</div>
              <div><div class="ps-pad">${pad}</div></div>
            </div>
          </section>
        </div>
        <div class="ps-foot"><div class="ps-err" data-err>${esc(error || (p && isFinite(a) ? p : ''))}</div>
          <button type="button" class="ps-cancel" data-close>Cancel</button>
          <button type="button" class="ps-pay" data-pay ${p ? 'disabled' : ''}>${esc(payLabel(a))}</button></div>`;
    }

    function payLabel(a) {
      const amt = isFinite(a) && a > 0 ? ' ' + money(a) : '';
      const left = isFinite(a) && a > 0 && a < balance - 0.001 ? ` · ${money(balance - a)} left` : '';
      return (tender.async ? `Request ${tender.label} payment${amt}` : `Take${amt} by ${tender.label}`) + left;
    }

    function isPadKeyDisabled(k) {
      if (k === '.') { const f = fieldOf(active); return !!f && !isNum(f); }
      if (k === '+') { const f = fieldOf(active); return !!f && !isNum(f) && !isPhone(f); }
      return false;
    }

    function press(k) {
      error = '';
      const f = fieldOf(active);
      const numeric = active === 'amount' || (f && isNum(f));
      const phone = f && isPhone(f);
      if (f && !numeric && !phone) return;           // free text fields use the keyboard dialog instead
      let t = fresh[active] ? '' : display(active) === '' ? '' : (buf[active] === undefined ? display(active) : buf[active]);
      if (k === 'C') t = '';
      else if (k === '⌫') t = fresh[active] ? '' : t.slice(0, -1);
      else if (k === '+') {
        if (phone) { if (t === '') t = '+'; }
        else if (t !== '' && !t.endsWith('+')) t += '+';
      } else {
        if (phone && k === '.') return;
        const term = t.split('+').pop();
        if (numeric && k === '.') { if (term.includes('.')) return; if (term === '') t += '0'; }
        else if (numeric && term.includes('.') && term.length - term.indexOf('.') > 2) return;
        if (numeric && term === '0' && k !== '.') t = t.slice(0, -1);
        t += k === '00' && term === '' ? '0' : k;
      }
      if (t.length > 24) return;
      fresh[active] = false;
      buf[active] = t;
      render();
    }

    function setActive(target) {
      active = target;
      if (target === 'amount' && buf.amount === undefined) fresh.amount = true;   // the first key replaces the balance
      render();
    }

    async function pay() {
      const p = problem();
      if (p) { error = p; render(); return; }
      const fields = {};
      for (const f of tender.fields || []) {
        let v = (buf[keyed(f)] || '').trim();
        if (isNum(f)) { const n = evalExpr(v); v = v === '' || !isFinite(n) ? '' : String(n); }
        if (v !== '') fields[f.key] = v;
      }
      close({ plugin_id: tender.plugin_id, amount: amountValue().toFixed(2), fields });
    }

    root.addEventListener('click', async e => {
      const b = e.target.closest('button'); if (!b) return;
      if (b.hasAttribute('data-close')) return close(null);
      if (b.hasAttribute('data-pay')) return pay();
      if (b.dataset.k !== undefined) return press(b.dataset.k);
      if (b.dataset.tender) {
        const t = tenders.find(x => x.plugin_id === b.dataset.tender);
        if (t && t !== tender) { redeemNote = ''; tender = t; buf = Object.assign({}, buf.amount !== undefined ? { amount: buf.amount } : {}); fresh = {}; error = ''; active = chooseDefault(); }
        return render();
      }
      if (b.dataset.check) {
        const ref = (buf['f:reference'] || '').trim();
        if (!ref) { error = 'Enter the number first.'; return render(); }
        try {
          const res = await fetch('/api/redeem/check?plugin_id=' + encodeURIComponent(tender.plugin_id) + '&ref=' + encodeURIComponent(ref) + '&balance=' + encodeURIComponent(balance.toFixed(2)), { headers: { Accept: 'application/json' } });
          const d = await res.json(); redeemNote = d.ok ? d.note : (d.error || 'Not found.');
        } catch (x) { redeemNote = 'Could not check right now.'; }
        error = ''; return render();
      }
      if (b.dataset.split) {
        const n = Number(b.dataset.split);
        if (n === 1) { delete buf.amount; } else {
          let share = Math.floor(balance / n * 100) / 100;
          if (tender.whole_amount) share = Math.ceil(balance / n);
          buf.amount = String(share);
        }
        fresh.amount = true; error = ''; active = chooseDefault() === 'amount' ? 'amount' : active; return render();
      }
      if (b.dataset.recv !== undefined) {
        const r = receivedField(); if (!r) return;
        if (b.dataset.recv === 'exact') delete buf[keyed(r)]; else buf[keyed(r)] = b.dataset.recv;
        fresh[keyed(r)] = true; active = keyed(r); error = ''; return render();
      }
      if (b.dataset.target) {
        const f = fieldOf(b.dataset.target);
        if (f && !isNum(f) && !isPhone(f)) {                  // email and other text: the on-screen keyboard dialog
          const v = await PosModal.text({ title: f.label, value: buf[b.dataset.target] || '', placeholder: f.placeholder || '', required: !!f.required, okLabel: 'Done' });
          if (v !== null) { buf[b.dataset.target] = v; error = ''; }
          return render();
        }
        return setActive(b.dataset.target);
      }
    });

    function onKey(e) {
      if (!root.isConnected || document.querySelector('.pm-overlay')) return;   // a pop-up on top owns the keyboard
      if (e.key === 'Escape') { e.preventDefault(); close(null); }
      else if (e.key === 'Enter') { e.preventDefault(); pay(); }
      else if (/^[0-9]$/.test(e.key) || e.key === '.' || e.key === '+') { e.preventDefault(); press(e.key); }
      else if (e.key === ',') { e.preventDefault(); press('.'); }
      else if (e.key === 'Backspace') { e.preventDefault(); press('⌫'); }
      else if (e.key === 'Delete') { e.preventDefault(); press('C'); }
    }
    document.addEventListener('keydown', onKey, true);
    // Starting on the cash-received box means the cashier can type straight away; the amount box starts on the full balance.
    if (active === 'amount') fresh.amount = true;
    render();
    return promise;
  }

  window.PayScreen = { open, evalExpr };
})();
