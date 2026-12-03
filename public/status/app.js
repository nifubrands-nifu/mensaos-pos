/* MensaOS Order Status Board: a wall screen for guests. Numbers and first names only; no controls, no sign-in. */
(function () {
  'use strict';
  var board = document.getElementById('board'), offline = document.getElementById('offline'), seen = null, fresh = {};
  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function clock() { document.getElementById('clock').textContent = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }); }
  function draw(d) {
    var kinds = [['collection', 'Collection'], ['delivery', 'Delivery']].filter(function (k) { return d.orders.some(function (o) { return o.kind === k[0]; }); });
    if (!kinds.length) { board.innerHTML = '<p class="welcome">Your order will appear here.</p>'; return; }
    board.innerHTML = kinds.map(function (k) {
      var steps = d.steps[k[0]];
      return '<section><div class="kind">' + k[1] + '</div><div class="cols" style="grid-template-columns:repeat(' + steps.length + ',1fr)">' + steps.map(function (s, i) {
        var last = i === steps.length - 1;
        var here = d.orders.filter(function (o) { return o.kind === k[0] && (o.finished ? last : o.current === s.code || (o.current == null && i === 0)); });
        return '<div class="col ' + (last ? 'last' : '') + '"><h2>' + esc(s.name) + '</h2>' + here.map(function (o) {
          return '<span class="chip ' + (o.finished ? 'done ' : '') + (last && fresh[o.order_id] ? 'fresh' : '') + '">' + esc(o.number) + (o.first_name ? '<small>' + esc(o.first_name) + '</small>' : '') + '</span>';
        }).join('') + '</div>';
      }).join('') + '</div></section>';
    }).join('');
  }
  function poll() {
    fetch('/api/station/status', { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) throw new Error('bad');
      offline.hidden = true;
      var lastIds = {};
      d.orders.forEach(function (o) { if (o.finished || o.current === (d.steps[o.kind][d.steps[o.kind].length - 1] || {}).code) lastIds[o.order_id] = true; });
      if (seen) Object.keys(lastIds).forEach(function (id) { if (!seen[id]) { fresh[id] = true; setTimeout(function () { delete fresh[id]; }, 12000); } });
      seen = lastIds; draw(d);
    }).catch(function () { offline.hidden = false; });
  }
  // keep the wall screen awake
  function wake() { try { navigator.wakeLock && navigator.wakeLock.request('screen').catch(function () {}); } catch (e) {} }
  document.addEventListener('visibilitychange', function () { if (!document.hidden) wake(); });
  document.addEventListener('dblclick', function () { document.documentElement.requestFullscreen && document.documentElement.requestFullscreen().catch(function () {}); });
  clock(); setInterval(clock, 15000); poll(); setInterval(poll, 2500); wake();
})();
