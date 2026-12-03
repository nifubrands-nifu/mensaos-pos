// Barcodes: set an item's code, then print labels. Labels are drawn here as Code 128 (set B) SVG, so any browser printer works.
// A job is only "printed" when a person confirms the labels came out; the POS cannot see the printer.
(function () {
  const { esc, api, ask, toast } = UI;
  const main = document.getElementById('main');
  let q = '';

  // Code 128 patterns: bar/space widths for symbol values 0..106 (106 = stop, 7 elements).
  const P = '212222 222122 222221 121223 121322 131222 122213 122312 132212 221213 221312 231212 112232 122132 122231 113222 123122 123221 223211 221132 221231 213212 223112 312131 311222 321122 321221 312212 322112 322211 212123 212321 232121 111323 131123 131321 112313 132113 132311 211313 231113 231311 112133 112331 132131 113123 113321 133121 313121 211331 231131 213113 213311 213131 311123 311321 331121 312113 312311 332111 314111 221411 431111 111224 111422 121124 121421 141122 141221 112214 112412 122114 122411 142112 142211 241211 221114 413111 241112 134111 111242 121142 121241 114212 124112 124211 411212 421112 421211 212141 214121 412121 111143 111341 131141 114113 114311 411113 411311 113141 114131 311141 411131 211412 211214 211232 2331112'.split(' ');

  function code128(text) {
    const vals = [104];
    for (const ch of text) {
      const v = ch.charCodeAt(0) - 32;
      if (v < 0 || v > 94) throw new Error('Unsupported character in barcode');
      vals.push(v);
    }
    let sum = 104;
    for (let i = 1; i < vals.length; i++) sum += i * vals[i];
    vals.push(sum % 103, 106);
    return vals.map(v => P[v]).join('');
  }

  function svg(text, height) {
    const widths = code128(text);
    const quiet = 10;
    let x = quiet, bars = '', bar = true;
    for (const w of widths) {
      const n = Number(w);
      if (bar) bars += `<rect x="${x}" y="0" width="${n}" height="${height}"/>`;
      x += n; bar = !bar;
    }
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${x + quiet} ${height}" width="${x + quiet}" height="${height}" fill="#000">${bars}</svg>`;
  }

  async function load() {
    const d = await api('GET', 'api/barcodes' + (q ? '?q=' + encodeURIComponent(q) : ''));
    if (!d.ok) { main.innerHTML = `<p style="color:#fff">${esc(d.error || 'Could not load.')}</p>`; return; }
    main._items = d.items;
    main.innerHTML = `<section class="pl-card wide"><div class="pl-row"><input id="q" placeholder="Search item name, code or barcode" value="${esc(q)}" style="flex:1"><button class="pl-btn" data-do="find">Search</button></div>
      <table class="tbl"><tr><th>Item</th><th>Code</th><th>Barcode</th><th></th></tr>${d.items.map(i => `
      <tr><td>${esc(i.name)}</td><td>${esc(i.sku || '')}</td><td>${i.barcode ? esc(i.barcode) : '<small>not set</small>'}</td>
      <td><button class="pl-btn" data-do="set" data-id="${i.id}">${i.barcode ? 'Change' : 'Set'}</button>${i.barcode ? ` <button class="pl-btn primary" data-do="print" data-id="${i.id}">Print labels</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="4">No items found.</td></tr>'}</table></section>
      <section class="pl-card wide"><h2>Recent label jobs</h2><table class="tbl"><tr><th>Item</th><th>Barcode</th><th class="n">Labels</th><th>Status</th><th></th></tr>${d.jobs.map(j => `
      <tr><td>${esc(j.label_name)}</td><td>${esc(j.barcode)}</td><td class="n">${j.qty}</td><td>${esc(j.status === 'pending' ? 'waiting for your confirmation' : j.status)}</td>
      <td>${j.status === 'pending' ? `<button class="pl-btn" data-do="ok" data-id="${j.id}">They came out</button> <button class="pl-btn" data-do="bad" data-id="${j.id}">Failed</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="5">No label jobs yet.</td></tr>'}</table></section>`;
  }

  function printLabels(item, qty) {
    const w = window.open('', '_blank');
    if (!w) { toast('Allow pop-ups to print the labels.'); return false; }
    const label = `<div class="l"><div class="n">${esc(item.name)}</div>${svg(item.barcode, 60)}<div class="c">${esc(item.barcode)}</div></div>`;
    w.document.write(`<!doctype html><title>Labels</title><style>body{margin:0;font-family:Arial,sans-serif}.l{width:50mm;height:30mm;padding:2mm;box-sizing:border-box;page-break-after:always;text-align:center;overflow:hidden}
      .n{font-size:9pt;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.c{font-size:8pt;letter-spacing:1px}svg{width:100%;height:16mm}</style>${label.repeat(qty)}`);
    w.document.close();
    w.focus();
    setTimeout(() => w.print(), 300);
    return true;
  }

  main.addEventListener('click', async e => {
    const b = e.target.closest('[data-do]');
    if (!b) return;
    const item = (main._items || []).find(x => x.id === Number(b.dataset.id));
    switch (b.dataset.do) {
      case 'find': q = document.getElementById('q').value.trim(); load(); break;
      case 'set': {
        const v = await ask(`Barcode for ${item.name}`, '<small>Scan it into the box, or type it. EAN-13 codes are checked.</small>', [{ name: 'barcode', label: 'Barcode (empty removes it)', value: item.barcode }]);
        if (!v) return;
        const r = await api('PUT', `api/barcodes/items/${item.id}`, { barcode: v.barcode });
        toast(r.ok ? 'Saved.' : (r.error || 'Not saved.'));
        load(); break;
      }
      case 'print': {
        const v = await ask(`Print labels: ${item.name}`, '<small>Type the quantity twice to confirm it.</small>', [{ name: 'qty', label: 'How many labels', type: 'number' }, { name: 'confirm_qty', label: 'Type it again', type: 'number' }], 'Queue and print');
        if (!v) return;
        const r = await api('POST', 'api/barcodes/print', { item_id: item.id, qty: Number(v.qty), confirm_qty: Number(v.confirm_qty) });
        if (!r.ok) { toast(r.error || 'Not queued.'); return; }
        try { printLabels(item, r.job.qty); } catch (err) { toast('This barcode has a character the label cannot draw.'); }
        load(); break;
      }
      case 'ok': case 'bad': {
        const r = await api('POST', `api/barcodes/jobs/${b.dataset.id}/confirm`, { outcome: b.dataset.do === 'ok' ? 'confirmed' : 'failed' });
        toast(r.ok ? 'Recorded.' : (r.error || 'Not recorded.'));
        load(); break;
      }
    }
  });
  main.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.id === 'q') { q = e.target.value.trim(); load(); } });
  load();
})();
