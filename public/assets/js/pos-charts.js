/* Back Office charts: small SVG charts with no libraries, so they work offline. Any element <div class="bo-chart" data-spec='{...}'> is drawn.
   spec: { type: 'bar' | 'hbar' | 'line' | 'donut', labels: [], sets: [{name, values, color}], fmt: 'money' | 'num' | 'pct', cur: 'KES' } */
(function () {
  var COLORS = ['#0e5266', '#14a9c4', '#c9951d', '#7650b0', '#b8426e', '#d2681c', '#23807a', '#5b6778'];
  var NS = 'http://www.w3.org/2000/svg';
  function el(n, a, t) { var e = document.createElementNS(NS, n); for (var k in a) e.setAttribute(k, a[k]); if (t != null) e.textContent = t; return e; }
  function fmtFor(spec) {
    var cur = spec.cur ? spec.cur + ' ' : '';
    return {
      money: function (n) { return cur + Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
      pct: function (n) { return Number(n).toLocaleString(undefined, { maximumFractionDigits: 1 }) + '%'; },
      num: function (n) { return Number(n).toLocaleString(undefined, { maximumFractionDigits: 2 }); }
    }[spec.fmt || 'num'];
  }
  function short(n) { var a = Math.abs(n); if (a >= 1e9) return +(n / 1e9).toFixed(1) + 'B'; if (a >= 1e6) return +(n / 1e6).toFixed(1) + 'M'; if (a >= 1e4) return +(n / 1e3).toFixed(1) + 'k'; return +n.toFixed(2) + ''; }
  function nice(max) { if (max <= 0) return 1; var p = Math.pow(10, Math.floor(Math.log10(max))), f = max / p; return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10) * p; }
  function clip(s, n) { s = String(s == null ? '' : s); return s.length > n ? s.slice(0, n - 1) + '…' : s; }
  function legend(box, spec, sets) {
    if (sets.length < 2 && spec.type !== 'donut') return;
    var d = document.createElement('div'); d.className = 'legend';
    var items = spec.type === 'donut' ? spec.labels.map(function (l, i) { return [l, COLORS[i % COLORS.length]]; }) : sets.map(function (s, i) { return [s.name, s.color || COLORS[i % COLORS.length]]; });
    items.forEach(function (x) { var s = document.createElement('span'); s.innerHTML = '<i style="background:' + x[1] + '"></i>'; s.appendChild(document.createTextNode(x[0])); d.appendChild(s); });
    box.appendChild(d);
  }
  function draw(box) {
    var spec; try { spec = JSON.parse(box.getAttribute('data-spec')); } catch (e) { return; }
    var labels = spec.labels || [], sets = spec.sets || [{ name: '', values: spec.values || [] }], f = fmtFor(spec);
    var any = sets.some(function (s) { return (s.values || []).some(function (v) { return Number(v) > 0; }); });
    box.innerHTML = '';
    if (!any) { var e = document.createElement('div'); e.className = 'empty'; e.textContent = 'No data yet'; box.appendChild(e); return; }
    var W = 640, H = 260, svg = el('svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': spec.title || 'chart' });
    if (spec.type === 'donut') {
      var vals = sets[0].values.map(Number), tot = vals.reduce(function (a, b) { return a + b; }, 0), cx = 130, cy = 130, R = 110, r = 66, ang = -Math.PI / 2;
      vals.forEach(function (v, i) {
        if (v <= 0) return; var a2 = ang + 2 * Math.PI * v / tot, large = a2 - ang > Math.PI ? 1 : 0;
        if (vals.filter(function (x) { return x > 0; }).length === 1) { svg.appendChild(el('circle', { cx: cx, cy: cy, r: (R + r) / 2, fill: 'none', stroke: COLORS[i % COLORS.length], 'stroke-width': R - r })); ang = a2; return; }
        var p = 'M' + (cx + R * Math.cos(ang)) + ' ' + (cy + R * Math.sin(ang)) + 'A' + R + ' ' + R + ' 0 ' + large + ' 1 ' + (cx + R * Math.cos(a2)) + ' ' + (cy + R * Math.sin(a2)) +
          'L' + (cx + r * Math.cos(a2)) + ' ' + (cy + r * Math.sin(a2)) + 'A' + r + ' ' + r + ' 0 ' + large + ' 0 ' + (cx + r * Math.cos(ang)) + ' ' + (cy + r * Math.sin(ang)) + 'Z';
        var path = el('path', { d: p, fill: COLORS[i % COLORS.length], stroke: '#fff', 'stroke-width': 2 }); path.appendChild(el('title', {}, labels[i] + ': ' + f(v) + ' (' + Math.round(100 * v / tot) + '%)')); svg.appendChild(path); ang = a2;
      });
      svg.appendChild(el('text', { x: cx, y: cy - 2, 'text-anchor': 'middle', 'font-size': 20, 'font-weight': 700, fill: '#14212f' }, short(tot)));
      svg.appendChild(el('text', { x: cx, y: cy + 16, 'text-anchor': 'middle', 'font-size': 11, fill: '#64748b' }, 'total'));
      vals.forEach(function (v, i) { var y = 30 + i * 24; if (y > H - 10) return; svg.appendChild(el('rect', { x: 290, y: y - 10, width: 12, height: 12, rx: 3, fill: COLORS[i % COLORS.length] }));
        svg.appendChild(el('text', { x: 310, y: y, 'font-size': 13, fill: '#14212f' }, clip(labels[i], 24) + '  ' + Math.round(100 * v / tot) + '%')); });
      box.appendChild(svg); return;
    }
    var max = 0; sets.forEach(function (s) { s.values.forEach(function (v) { max = Math.max(max, Number(v) || 0); }); }); var top = nice(max);
    if (spec.type === 'hbar') {
      var n = labels.length, rowH = Math.min(34, Math.max(20, 230 / n)), padL = 130, padR = 70, h = n * rowH + 20; svg.setAttribute('viewBox', '0 0 ' + W + ' ' + h);
      for (var t = 0; t <= 4; t++) { var x = padL + (W - padL - padR) * t / 4; svg.appendChild(el('line', { x1: x, x2: x, y1: 4, y2: h - 14, stroke: '#e3e9f0' })); svg.appendChild(el('text', { x: x, y: h - 2, 'text-anchor': 'middle', 'font-size': 10.5, fill: '#64748b' }, short(top * t / 4))); }
      labels.forEach(function (l, i) { var v = Number(sets[0].values[i]) || 0, w = (W - padL - padR) * v / top, y = 8 + i * rowH;
        svg.appendChild(el('text', { x: padL - 8, y: y + rowH / 2 + 3, 'text-anchor': 'end', 'font-size': 12, fill: '#14212f' }, clip(l, 20)));
        var rect = el('rect', { x: padL, y: y + 3, width: Math.max(w, 1), height: rowH - 8, rx: 4, fill: sets[0].color || COLORS[0] }); rect.appendChild(el('title', {}, l + ': ' + f(v))); svg.appendChild(rect);
        svg.appendChild(el('text', { x: padL + w + 6, y: y + rowH / 2 + 3, 'font-size': 11.5, fill: '#475569' }, short(v))); });
      box.appendChild(svg); legend(box, spec, sets); return;
    }
    var L = 50, R2 = 12, T = 14, B = 44, pw = W - L - R2, ph = H - T - B, n2 = labels.length;
    for (var g = 0; g <= 4; g++) { var yy = T + ph - ph * g / 4; svg.appendChild(el('line', { x1: L, x2: W - R2, y1: yy, y2: yy, stroke: '#e3e9f0' })); svg.appendChild(el('text', { x: L - 6, y: yy + 4, 'text-anchor': 'end', 'font-size': 10.5, fill: '#64748b' }, short(top * g / 4))); }
    var step = Math.ceil(n2 / 12);
    labels.forEach(function (l, i) { if (i % step) return; var x = spec.type === 'line' ? L + (n2 > 1 ? pw * i / (n2 - 1) : pw / 2) : L + pw * (i + .5) / n2; svg.appendChild(el('text', { x: x, y: H - B + 16, 'text-anchor': 'middle', 'font-size': 10.5, fill: '#64748b' }, clip(l, 9))); });
    if (spec.type === 'line') {
      sets.forEach(function (s, si) { var c = s.color || COLORS[si % COLORS.length], pts = s.values.map(function (v, i) { return [L + (n2 > 1 ? pw * i / (n2 - 1) : pw / 2), T + ph - ph * (Number(v) || 0) / top]; });
        if (sets.length === 1 && pts.length > 1) svg.appendChild(el('path', { d: 'M' + pts[0][0] + ' ' + (T + ph) + pts.map(function (p) { return 'L' + p[0] + ' ' + p[1]; }).join('') + 'L' + pts[pts.length - 1][0] + ' ' + (T + ph) + 'Z', fill: c, opacity: .12 }));
        svg.appendChild(el('path', { d: pts.map(function (p, i) { return (i ? 'L' : 'M') + p[0] + ' ' + p[1]; }).join(''), fill: 'none', stroke: c, 'stroke-width': 2.5, 'stroke-linejoin': 'round' }));
        pts.forEach(function (p, i) { var d = el('circle', { cx: p[0], cy: p[1], r: 3.5, fill: '#fff', stroke: c, 'stroke-width': 2 }); d.appendChild(el('title', {}, (s.name ? s.name + ' · ' : '') + labels[i] + ': ' + f(s.values[i]))); svg.appendChild(d); }); });
    } else {
      var k = sets.length, gw = pw / n2, bw = Math.min(40, gw * .7 / k);
      labels.forEach(function (l, i) { sets.forEach(function (s, si) { var v = Number(s.values[i]) || 0, h2 = ph * v / top, x = L + gw * i + (gw - bw * k) / 2 + bw * si;
        var rect = el('rect', { x: x, y: T + ph - h2, width: bw - 2, height: Math.max(h2, 0), rx: 3, fill: s.color || COLORS[si % COLORS.length] }); rect.appendChild(el('title', {}, (s.name ? s.name + ' · ' : '') + l + ': ' + f(v))); svg.appendChild(rect); }); });
    }
    box.appendChild(svg); legend(box, spec, sets);
  }
  function all() { document.querySelectorAll('.bo-chart[data-spec]').forEach(draw); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', all); else all();
  window.BoCharts = { draw: draw, all: all };
})();
