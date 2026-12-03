// MensaOS POS — Reports. One screen for every report: pick what you want on the left, the period on top, and read the numbers as cards, charts and tables.
// The server builds each report (api/reports/run/{key}) in one shape: kpis, charts, tables, notes. This file only draws it.
(function () {
  const $ = id => document.getElementById(id);
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const P = new URLSearchParams(location.search);
  const state = { report: P.get('report') || 'overview', scope: P.get('scope') || '', from: P.get('from') || '', to: P.get('to') || '', by: P.get('by') || '', shift_id: P.get('shift_id') || '' };
  let CAT = null, DATA = null, charts = [], reqN = 0;
  const PALETTE = ['#2E6E68', '#FD6E88', '#293A57', '#2A6A9E', '#7A5C99', '#B5523B', '#5B8DB8', '#9A8F7A', '#D17B9E', '#4F7F52'];
  const sym = () => (DATA && DATA.currency) || (CAT && CAT.currency) || '';
  const nf = new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const money = v => v == null || v === '' ? '' : (v < 0 ? '−' : '') + (sym() ? sym() + ' ' : '') + nf.format(Math.abs(v));
  const num = v => v == null || v === '' ? '' : Number(v).toLocaleString('en-US', { maximumFractionDigits: 3 });
  const fmt = (v, type) => {
    if (v == null || v === '') return '';
    switch (type) {
      case 'money': case 'amount': return money(Number(v));
      case 'int': case 'qty': return num(v);
      case 'pct': return Number(v).toFixed(1) + '%';
      default: return String(v);
    }
  };

  async function api(url) {
    let res;
    try { res = await fetch(url, { headers: { Accept: 'application/json' } }); }
    catch (e) { return { ok: false, error: 'The connection was lost. Check it and try again.', code: 'OFFLINE' }; }
    if (res.status === 401) { location.href = '/'; return { ok: false }; }
    const data = await res.json().catch(() => ({}));
    if (res.status === 403 && !data.error) data.error = 'You do not have permission to open reports.';
    data.http = res.status;
    return data;
  }

  function sync() {
    const q = new URLSearchParams();
    for (const k of Object.keys(state)) if (state[k]) q.set(k, state[k]);
    history.replaceState(null, '', '?' + q.toString());
  }

  // ---------- navigation
  function drawNav() {
    const f = ($('rpFind').value || '').trim().toLowerCase();
    const scope = state.scope === 'shift' ? 0 : 1;
    let html = '', shown = 0;
    for (const g of CAT.groups) {
      const items = CAT.reports.filter(r => r.group === g.key && (!f || (r.title + ' ' + r.blurb).toLowerCase().includes(f)));
      if (!items.length) continue;
      html += `<div class="rp-grp">${esc(g.label)}</div>` + items.map(r => `<button class="rp-item" data-r="${r.key}" aria-current="${r.key === state.report}"><span>${esc(r.title)}</span><span class="code">${esc(scope ? r.codes.day : r.codes.shift)}</span></button>`).join('');
      shown += items.length;
    }
    $('rpList').innerHTML = html || '<p class="rp-none">No report matches that.</p>';
  }

  // ---------- controls
  function drawBar() {
    const rep = CAT.reports.find(r => r.key === state.report);
    const scopes = Object.entries(CAT.scopes);
    let h = `<div class="chips" role="group" aria-label="Period">${scopes.map(([k, l]) => `<button class="chip" data-s="${k}" aria-pressed="${state.scope === k}">${esc(l)}</button>`).join('')}</div>`;
    if (state.scope === 'range') {
      h += `<span class="no-print"><input type="date" id="rpFrom" value="${esc(state.from)}" aria-label="From"> – <input type="date" id="rpTo" value="${esc(state.to || state.from)}" aria-label="To"> <button class="btn" id="rpGo">Show</button></span>`;
    }
    if (state.scope === 'shift' && CAT.can_select_period && CAT.shifts.length) {
      h += `<select id="rpShift" aria-label="Till shift"><option value="">${CAT.my_shift ? 'My current shift' : 'Choose a shift…'}</option>${CAT.shifts.map(s => `<option value="${s.id}" ${String(state.shift_id) === String(s.id) ? 'selected' : ''}>${esc(s.label)}</option>`).join('')}</select>`;
    }
    if (rep && rep.options.length) {
      for (const o of rep.options) {
        const cur = (DATA && DATA.chosen && DATA.chosen[o.name]) || state.by || o.default;
        h += `<span class="seg" role="group" aria-label="${esc(o.label)}" title="${esc(o.label)}">${Object.entries(o.choices).map(([k, l]) => `<button data-by="${k}" aria-pressed="${cur === k}">${esc(l)}</button>`).join('')}</span>`;
      }
    }
    if (!CAT.can_select_period) h += `<span class="lock">This store shows only your current till shift.</span>`;
    h += `<span class="sp"></span><button class="btn" id="rpRefresh" title="Reload the figures">↻ Refresh</button><button class="btn" id="rpCsv">Download CSV</button><button class="btn primary" id="rpPrint">Print</button>`;
    $('rpBar').innerHTML = h;
  }

  // ---------- drawing a report
  function drawKpis(list) {
    if (!list.length) return '';
    return `<div class="kpis">${list.map(k => {
      const text = k.kind === 'text';
      const v = text ? esc(k.value) : esc(fmt(k.value, k.kind));
      return `<div class="kpi ${esc(k.tone || '')}"><div class="l">${esc(k.label)}</div><div class="v ${text ? 't' : ''}">${v}</div>${k.hint ? `<div class="h">${esc(k.hint)}</div>` : ''}</div>`;
    }).join('')}</div>`;
  }

  function drawTable(t, i) {
    const cols = t.columns;
    const many = t.rows.length > 12;
    return `<div class="tbl-card" data-t="${i}"><div class="tbl-top"><h3>${esc(t.title)} <small style="color:var(--ink-400);font-weight:500">${t.rows.length ? '· ' + t.rows.length + ' row' + (t.rows.length === 1 ? '' : 's') : ''}</small></h3>${many ? `<input type="search" placeholder="Filter rows…" data-f="${i}" aria-label="Filter ${esc(t.title)}">` : ''}</div>
      ${t.rows.length ? `<div class="tbl-wrap"><table class="t"><thead><tr>${cols.map((c, j) => `<th class="${c.type === 'text' || c.type === 'time' ? '' : 'n'}" data-c="${j}" scope="col">${esc(c.label)}</th>`).join('')}</tr></thead><tbody></tbody></table></div><button class="more" data-more="${i}" hidden></button>` : '<p class="tbl-note">Nothing to list.</p>'}
      ${t.note ? `<div class="tbl-note">${esc(t.note)}</div>` : ''}</div>`;
  }

  const view = {};   // table index -> {sort, dir, filter, all}
  function fillTable(i) {
    const t = DATA.tables[i], v = view[i] || (view[i] = { sort: -1, dir: 1, filter: '', all: false });
    const card = document.querySelector(`.tbl-card[data-t="${i}"]`);
    if (!card || !t.rows.length) return;
    let rows = t.rows.slice();
    if (v.filter) { const f = v.filter.toLowerCase(); rows = rows.filter(r => t.columns.some(c => String(r[c.key] == null ? '' : r[c.key]).toLowerCase().includes(f))); }
    if (v.sort >= 0) {
      const c = t.columns[v.sort], numeric = !(c.type === 'text' || c.type === 'time');
      rows.sort((a, b) => { const x = a[c.key], y = b[c.key]; return (numeric ? (Number(x) || 0) - (Number(y) || 0) : String(x == null ? '' : x).localeCompare(String(y == null ? '' : y), undefined, { numeric: true })) * v.dir; });
    }
    const limit = v.all ? rows.length : 60;
    const body = rows.slice(0, limit).map(r => `<tr>${t.columns.map(c => { const val = r[c.key], neg = (c.type === 'money' || c.type === 'amount') && Number(val) < 0; return `<td class="${c.type === 'text' || c.type === 'time' ? (String(val || '').length > 40 ? 'wrap' : '') : 'n'} ${neg ? 'neg' : ''}">${esc(fmt(val, c.type))}</td>`; }).join('')}</tr>`).join('');
    const tot = t.totals ? `<tr class="tot">${t.columns.map(c => `<td class="${c.type === 'text' || c.type === 'time' ? '' : 'n'}">${esc(fmt(t.totals[c.key], c.type))}</td>`).join('')}</tr>` : '';
    card.querySelector('tbody').innerHTML = body + (rows.length ? tot : `<tr><td colspan="${t.columns.length}" style="color:var(--ink-600)">No row matches that filter.</td></tr>`);
    card.querySelectorAll('th').forEach((th, j) => th.setAttribute('aria-sort', j === v.sort ? (v.dir > 0 ? 'ascending' : 'descending') : 'none'));
    const more = card.querySelector('.more');
    if (rows.length > 60 && !v.all) { more.hidden = false; more.textContent = `Show all ${rows.length} rows`; } else more.hidden = true;
  }

  // Charts are drawn by pos-charts.js (small SVG charts, no library), so the screen works offline and a chart problem can never stop the tables.
  function drawChart(c, box) {
    try {
      const type = c.type === 'doughnut' ? 'donut' : (c.type === 'hbar' ? 'hbar' : (c.type === 'line' ? 'line' : 'bar'));
      const spec = { title: c.title, type, labels: c.labels, fmt: c.money ? 'money' : 'num', cur: sym(),
        sets: c.series.map((s, i) => ({ name: s.name, values: s.data, color: PALETTE[i % PALETTE.length] })) };
      box.setAttribute('data-spec', JSON.stringify(spec));
      window.BoCharts.draw(box);
    } catch (e) { box.innerHTML = '<p class="tbl-note">This chart could not be drawn.</p>'; }
  }

  function summary(c) {
    const s = c.series[0]; if (!s) return c.title;
    return c.title + ': ' + c.labels.slice(0, 6).map((l, i) => `${l} ${s.data[i]}`).join(', ');
  }

  function draw() {
    for (const k in view) delete view[k];
    const r = DATA;
    if (r.empty && !r.kpis.some(k => Number(k.value) > 0)) { drawEmpty(); return; }
    $('rpBody').innerHTML = `<div class="print-only">MensaOS POS · ${esc(r.title)} · ${esc(r.scope.label)} · printed ${esc(r.generated_at)}</div>
      <div class="rp-head"><h2>${esc(r.title)}</h2><p>${esc(r.blurb)}</p>
      <div class="rp-meta"><span class="tag">${esc(r.scope.label)}</span><span class="tag code">${esc(r.code)}</span><span>Updated ${esc(r.generated_at)}</span></div></div>
      ${drawKpis(r.kpis)}
      ${r.charts.length ? `<div class="charts">${r.charts.map((c, i) => `<div class="chart"><h3>${esc(c.title)}</h3><div class="cv"><div class="bo-chart" data-ch="${i}" aria-label="${esc(summary(c))}"></div></div></div>`).join('')}</div>` : ''}
      ${r.tables.map(drawTable).join('')}
      ${r.notes.length ? `<div class="notes">${r.notes.map(n => `<p>${esc(n)}</p>`).join('')}</div>` : ''}`;
    r.charts.forEach((c, i) => drawChart(c, document.querySelector(`.bo-chart[data-ch="${i}"]`)));
    r.tables.forEach((t, i) => fillTable(i));
  }

  function drawEmpty() {
    const r = DATA;
    const alt = state.scope === 'today' ? ['week', 'Last 7 days'] : ['today', 'Today'];
    $('rpBody').innerHTML = `<div class="rp-head"><h2>${esc(r.title)}</h2><p>${esc(r.blurb)}</p><div class="rp-meta"><span class="tag">${esc(r.scope.label)}</span><span class="tag code">${esc(r.code)}</span></div></div>
      <div class="state"><div class="big">🗒️</div><h3>Nothing to show for this period</h3><p>No ${esc(r.title.toLowerCase())} figures for ${esc(r.scope.label)}. Nothing has been sold, or nothing of this kind has happened yet.</p>
      <div class="acts">${CAT.scopes[alt[0]] ? `<button class="btn primary" data-s="${alt[0]}">Try ${esc(alt[1])}</button>` : ''}<button class="btn" id="rpRefresh2">Refresh</button></div></div>`;
  }

  function drawError(r) {
    const code = r.code || '';
    let acts = `<button class="btn primary" id="rpRefresh2">Try again</button>`;
    if (code === 'NO_SHIFT' && CAT.scopes.today) acts = `<button class="btn primary" data-s="today">Show today instead</button> <a class="btn" href="till?do=open">Open a till shift</a>`;
    $('rpBody').innerHTML = `<div class="state"><div class="big">${code === 'OFFLINE' ? '📡' : '⚠️'}</div><h3>${code === 'NO_SHIFT' ? 'No till shift to report on' : 'This report could not be opened'}</h3><p>${esc(r.error || 'Something went wrong.')}</p><div class="acts">${acts}</div></div>`;
  }

  // ---------- loading
  async function run() {
    const n = ++reqN;
    drawBar(); drawNav(); sync();
    $('rpBody').innerHTML = '<div class="skel"><i></i><i></i><i></i></div>';
    const q = new URLSearchParams({ scope: state.scope });
    if (state.scope === 'range') { if (!state.from) { drawRangeHint(); return; } q.set('from', state.from); q.set('to', state.to || state.from); }
    if (state.scope === 'shift' && state.shift_id) q.set('shift_id', state.shift_id);
    if (state.by) q.set('by', state.by);
    const r = await api(`api/reports/run/${encodeURIComponent(state.report)}?${q}`);
    if (n !== reqN) return;           // a newer request replaced this one
    if (!r.ok) { DATA = null; drawError(r); return; }
    DATA = r.report;
    drawBar(); draw();
  }

  function drawRangeHint() {
    const today = new Date().toISOString().slice(0, 10);
    $('rpBody').innerHTML = `<div class="state"><div class="big">📅</div><h3>Choose the dates</h3><p>Pick a first and last day above, then press Show.</p></div>`;
    $('rpFrom') && !$('rpFrom').value && ($('rpFrom').value = today);
  }

  function csvUrl() {
    const q = new URLSearchParams({ scope: state.scope, format: 'csv' });
    if (state.scope === 'range') { q.set('from', state.from); q.set('to', state.to || state.from); }
    if (state.scope === 'shift' && state.shift_id) q.set('shift_id', state.shift_id);
    if (state.by) q.set('by', state.by);
    return `api/reports/run/${encodeURIComponent(state.report)}?${q}`;
  }

  // ---------- events
  document.addEventListener('click', e => {
    const t = e.target.closest('button, a, th'); if (!t) return;
    if (t.dataset.r) { state.report = t.dataset.r; state.by = ''; run(); }
    else if (t.dataset.s !== undefined && t.classList.contains('chip') || (t.dataset.s && t.classList.contains('btn'))) {
      state.scope = t.dataset.s; state.shift_id = ''; if (state.scope === 'range' && !state.from) { state.from = state.to = new Date().toISOString().slice(0, 10); }
      state.scope === 'range' ? (drawBar(), $('rpFrom') && $('rpFrom').focus(), run()) : run();
    }
    else if (t.dataset.by) { state.by = t.dataset.by; run(); }
    else if (t.id === 'rpGo') { state.from = $('rpFrom').value; state.to = $('rpTo').value || $('rpFrom').value; run(); }
    else if (t.id === 'rpRefresh' || t.id === 'rpRefresh2') run();
    else if (t.id === 'rpPrint') window.print();
    else if (t.id === 'rpCsv') { if (state.scope === 'range' && !state.from) return; location.href = csvUrl(); }
    else if (t.dataset.more !== undefined) { view[t.dataset.more].all = true; fillTable(+t.dataset.more); }
    else if (t.tagName === 'TH' && t.dataset.c !== undefined) {
      const i = +t.closest('.tbl-card').dataset.t, j = +t.dataset.c, v = view[i];
      v.dir = v.sort === j ? -v.dir : 1; v.sort = j; fillTable(i);
    }
  });
  document.addEventListener('input', e => {
    if (e.target.id === 'rpFind' && CAT) drawNav();
    else if (e.target.dataset && e.target.dataset.f !== undefined) { const i = +e.target.dataset.f; view[i].filter = e.target.value; fillTable(i); }
  });
  document.addEventListener('change', e => { if (e.target.id === 'rpShift') { state.shift_id = e.target.value; run(); } });

  (async function init() {
    const r = await api('api/reports/catalog');
    if (!r.ok) {
      $('rpBody').innerHTML = `<div class="state"><div class="big">🔒</div><h3>Reports are not available</h3><p>${esc(r.error || 'You need permission to open reports.')}</p><div class="acts"><a class="btn primary" href="menu">Back to the menu</a></div></div>`;
      return;
    }
    CAT = r;
    if (!state.scope || !CAT.scopes[state.scope]) state.scope = CAT.my_shift ? 'shift' : (CAT.scopes.today ? 'today' : 'shift');
    if (!CAT.reports.some(x => x.key === state.report)) state.report = 'overview';
    run();
  })();
})();
