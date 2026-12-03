// MensaOS POS: read any bill, receipt, KOT or ticket on screen. Printing is still done by the printers; this shows the same
// document as paper text, so nothing depends on a printer being attached or answering.
//
//   DocViewer.open(orderId, { jobId, kind, title, onClose })   jobId = a made document; kind = receipt|tax_receipt|delivery (drawn from the order)
(function () {
  if (window.DocViewer) return;
  const esc = s => String(s == null ? '' : s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const style = document.createElement('style');
  style.textContent = `
    .dv-back{position:fixed; inset:0; background:rgba(7,13,34,.62); z-index:9000; display:flex; align-items:center; justify-content:center; padding:16px;}
    .dv{background:#fff; border-radius:16px; width:min(760px,100%); max-height:92vh; display:flex; flex-direction:column; box-shadow:0 30px 80px -20px rgba(7,13,34,.6); overflow:hidden;}
    .dv-head{display:flex; align-items:center; justify-content:space-between; gap:12px; padding:14px 18px; background:#072D59; color:#DBF2FC;}
    .dv-head b{font:700 18px 'Space Grotesk',Inter,system-ui,sans-serif;}
    .dv-body{display:flex; gap:16px; padding:16px 18px; overflow:auto; background:#F3F9FC;}
    .dv-list{display:flex; flex-direction:column; gap:6px; min-width:170px;}
    .dv-list button{min-height:44px; text-align:left; border:1.5px solid #DDE7EF; background:#fff; border-radius:10px; padding:8px 12px; font:600 14px Inter,system-ui,sans-serif; color:#072D59; cursor:pointer;}
    .dv-list button small{display:block; font-weight:500; color:#4A5873;}
    .dv-list button.on{background:#DBF2FC; border-color:#072D59;}
    .dv-paper{flex:1; min-width:0; display:flex; justify-content:center;}
    .dv-paper pre{margin:0; background:#fff; border:1px solid #DDE7EF; padding:18px 20px; border-radius:6px; font:13.5px/1.45 'IBM Plex Mono',ui-monospace,Consolas,monospace; color:#0B1633; white-space:pre; overflow:auto; max-width:100%; box-shadow:0 6px 20px -12px rgba(7,45,89,.45);}
    .dv-foot{display:flex; gap:10px; justify-content:flex-end; padding:12px 18px; border-top:1px solid #DDE7EF; background:#fff;}
    .dv-foot button{min-height:48px; padding:0 22px; border-radius:10px; border:1.5px solid #072D59; background:#fff; color:#072D59; font:700 15px Inter,system-ui,sans-serif; cursor:pointer;}
    .dv-foot button.primary{background:#FD6E88; border-color:#FD6E88; color:#070D22;}
    .dv-empty{color:#4A5873; padding:30px; text-align:center;}
    @media (max-width:640px){.dv-body{flex-direction:column}.dv-list{flex-direction:row; flex-wrap:wrap}}
    @media print{body>*:not(.dv-back){display:none!important}.dv-back{position:static; background:none; padding:0}.dv{box-shadow:none; max-height:none}.dv-head,.dv-foot,.dv-list{display:none!important}.dv-body{background:#fff}.dv-paper pre{border:0; box-shadow:none}}`;
  document.head.appendChild(style);

  async function get(url) {
    try {
      const r = await fetch(url, { headers: { Accept: 'application/json' } });
      if (r.status === 401) { window.location.href = '/'; return { ok: false }; }
      const d = await r.json().catch(() => ({}));
      return d;
    } catch (e) { return { ok: false, error: 'No connection. Try again.' }; }
  }

  function open(orderId, opts) {
    opts = opts || {};
    const back = document.createElement('div');
    back.className = 'dv-back';
    back.innerHTML = `<div class="dv" role="dialog" aria-modal="true" aria-label="Documents"><div class="dv-head"><b id="dvTitle">${esc(opts.title || 'Documents')}</b><span id="dvSub"></span></div>
      <div class="dv-body"><div class="dv-list" id="dvList"></div><div class="dv-paper"><pre id="dvText">Loading…</pre></div></div>
      <div class="dv-foot"><button type="button" id="dvPrint">Print this screen</button><button type="button" class="primary" id="dvClose">Close</button></div></div>`;
    document.body.appendChild(back);
    const $ = id => back.querySelector('#' + id);
    const close = () => { back.remove(); document.removeEventListener('keydown', onKey); if (typeof opts.onClose === 'function') opts.onClose(); };
    const onKey = e => { if (e.key === 'Escape') close(); };
    document.addEventListener('keydown', onKey);
    $('dvClose').onclick = close;
    $('dvPrint').onclick = () => window.print();
    back.addEventListener('click', e => { if (e.target === back) close(); });

    const show = d => {
      if (!d || !d.ok) { $('dvText').textContent = (d && d.error) || 'That document could not be shown.'; return; }
      $('dvTitle').textContent = d.label || 'Document';
      $('dvSub').textContent = 'Order #' + (d.order_id || orderId);
      $('dvText').textContent = d.text;
      if (d.font) { $('dvText').style.fontFamily = `'${d.font.family}', 'MS Gothic', monospace`; $('dvText').style.fontSize = (d.font.size + 1.5) + 'px'; }
    };
    const pick = async (btn, job) => {
      back.querySelectorAll('#dvList button').forEach(b => b.classList.toggle('on', b === btn));
      $('dvText').textContent = 'Loading…';
      show(await get('api/print-jobs/' + job.id + '/view'));
    };
    (async () => {
      const list = await get('api/orders/' + orderId + '/documents');
      const docs = (list && list.ok) ? list.documents : [];
      const box = $('dvList');
      docs.forEach(j => {
        const b = document.createElement('button'); b.type = 'button';
        const at = j.at ? new Date(j.at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '';
        b.innerHTML = `${esc(j.label)}<small>${at} · ${j.status === 'printed' ? 'printed' : esc(j.status)}</small>`;
        b.onclick = () => pick(b, j);
        box.appendChild(b);
        j._btn = b;
      });
      if (opts.jobId) {
        const j = docs.find(x => Number(x.id) === Number(opts.jobId)) || docs[0];
        if (j) { await pick(j._btn, j); return; }
      }
      if (opts.kind) {
        show(await get('api/orders/' + orderId + '/preview/' + opts.kind));
        return;
      }
      if (docs[0]) { await pick(docs[0]._btn, docs[0]); return; }
      box.innerHTML = '';
      $('dvText').outerHTML = '<div class="dv-empty" id="dvText">Nothing has been printed for this order yet.</div>';
    })();
  }

  // Opens the viewer only when the restaurant turned the on-screen preview on for this kind (Templates screen): 'bill' or 'receipt'.
  // Resolves true when it opened. A kitchen order never goes through here.
  let prefs = null;
  async function openIf(which, orderId, opts) {
    try {
      if (!prefs) prefs = await get('api/print-preview-settings');
    } catch (e) { prefs = null; }
    if (prefs && prefs.ok && prefs[which]) { open(orderId, opts); return true; }
    return false;
  }

  window.DocViewer = { open, openIf, resetPrefs: () => { prefs = null; } };
})();
