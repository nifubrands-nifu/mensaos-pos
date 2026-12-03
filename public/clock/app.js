(function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  var pin = '', busy = false, idle = null, person = null;

  function hm(m) { return Math.floor(m / 60) + 'h ' + String(m % 60).padStart(2, '0') + 'm'; }
  function ago(iso) { var m = Math.max(0, Math.round((Date.now() - new Date(iso)) / 60000)); return m < 60 ? m + ' min' : hm(m); }
  function tick() { var d = new Date(); $('time').textContent = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }); $('date').textContent = d.toLocaleDateString([], { weekday: 'long', day: 'numeric', month: 'long' }); }
  function say(t, cls) { var p = $('prompt'); p.textContent = t; p.className = 'prompt' + (cls ? ' ' + cls : ''); }
  function dots() { $('dots').innerHTML = '<i></i><i></i><i></i><i></i><i></i><i></i>'.split('</i>').filter(Boolean).slice(0, Math.max(4, pin.length)).map(function (_, i) { return '<i class="' + (i < pin.length ? 'f' : '') + '"></i>'; }).join(''); }

  function call(path, body, method) {
    return fetch('/api/attendance/' + path, { method: method || 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: method === 'GET' ? undefined : JSON.stringify(body || {}) })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { j.http = r.status; return j; }); })
      .catch(function () { return { ok: false, error: 'Cannot reach the main till. Check the Wi-Fi and try again.', http: 0 }; });
  }

  function reset(msg) {
    pin = ''; person = null; clearTimeout(idle); $('me').hidden = true; $('pad').hidden = false; dots(); say(msg || 'Enter your PIN', msg ? 'ok' : ''); loadBoard();
  }
  function later(sec) { clearTimeout(idle); idle = setTimeout(function () { reset(); }, sec * 1000); }

  function keys() {
    var h = '';
    ['1', '2', '3', '4', '5', '6', '7', '8', '9'].forEach(function (k) { h += '<button data-k="' + k + '">' + k + '</button>'; });
    $('keys').innerHTML = h + '<button class="ghost" data-k="C">Clear</button><button data-k="0">0</button><button class="ghost" data-k="OK">Go</button>';
    $('keys').addEventListener('click', function (e) { var k = e.target.getAttribute('data-k'); if (k) press(k); });
    document.addEventListener('keydown', function (e) { if (/^\d$/.test(e.key)) press(e.key); else if (e.key === 'Enter') press('OK'); else if (e.key === 'Backspace') press('B'); });
  }
  function press(k) {
    if (busy || $('pad').hidden) return;
    if (k === 'C') pin = ''; else if (k === 'B') pin = pin.slice(0, -1); else if (k === 'OK') return identify(); else if (pin.length < 8) pin += k;
    dots(); if (pin.length >= 6) identify();
  }

  function identify() {
    if (pin.length < 4) { say('Your PIN has at least 4 digits.', 'err'); return; }
    busy = true;
    call('status', { pin: pin }).then(function (j) {
      busy = false;
      if (!j.ok) { pin = ''; dots(); say(j.error || 'Incorrect PIN.', 'err'); return; }
      person = pin; show(j);
    });
  }

  function show(j, msg) {
    $('pad').hidden = true; var me = $('me'); me.hidden = false;
    var s = j.status === 'clocked_in';
    var st = j.on_break ? '<span class="state brk">On ' + (j.on_break.kind === 'rest' ? 'a rest' : 'a meal') + ' break · ' + ago(j.on_break.since) + '</span>' : (s ? '<span class="state in">Clocked in</span>' : '<span class="state out">Clocked out</span>');
    var since = s ? '<p class="mute">Since ' + new Date(j.since).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) + ' · ' + ago(j.since) + '</p>' : '';
    var open = j.open_orders ? '<p class="note">You have ' + j.open_orders + ' open order' + (j.open_orders === 1 ? '' : 's') + '.</p>' : '';
    var pend = j.pending_sync ? '<p class="note">' + j.pending_sync + ' clock event' + (j.pending_sync === 1 ? '' : 's') + ' waiting to reach the Back Office. They are saved safely here.</p>' : '';
    var a;
    if (!s) a = '<button class="btn p" data-a="in">Clock in</button>';
    else if (j.on_break) a = '<button class="btn p" data-a="bend">End break</button>';
    else a = '<div class="row"><button class="btn g" data-a="meal">Meal break</button><button class="btn g" data-a="rest">Rest break</button></div><button class="btn d" data-a="out">Clock out</button>';
    me.innerHTML = '<p class="who">' + esc(j.staff.name) + '</p>' + st + since + (msg ? '<p class="prompt ok">' + esc(msg) + '</p>' : '') + open + pend +
      '<div class="acts">' + a + '<button class="btn g" data-a="week">My week</button>' + (j.can_manage ? '<button class="btn g" data-a="manage">Manage attendance</button>' : '') + '<button class="btn g" data-a="done">Done</button></div><div id="extra"></div>';
    me.onclick = function (e) { var x = e.target.getAttribute('data-a'); if (x) act(x); };
    later(20);
  }
  function esc(t) { return String(t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  function act(a, confirm) {
    if (busy) return; if (a === 'done') return reset();
    if (a === 'manage') { clearTimeout(idle); return window.ClockManage.open(person, function () { reset(); }); }
    busy = true; later(20);
    var req = a === 'in' ? call('clock-in', { pin: person }) : a === 'out' ? call('clock-out', { pin: person, confirm: !!confirm }) : a === 'bend' ? call('break-end', { pin: person })
      : a === 'week' ? call('week', { pin: person }) : call('break-start', { pin: person, kind: a });
    req.then(function (j) {
      busy = false;
      if (j.code === 'OPEN_ORDERS_CONFIRM' && window.confirm(j.error)) return act('out', true);
      if (!j.ok) { if (j.staff) { show(j, j.error); } else { reset(j.error); $('prompt').className = 'prompt err'; } return; }
      if (a === 'week') { show(j); return week(j.week); }
      if (a === 'out') return reset(j.message);
      show(j, j.message);
    });
  }
  function week(w) {
    var rows = w.days.map(function (d) { return '<tr><td>' + d.date.slice(5) + '</td><td>' + d.in + '–' + (d.out || 'now') + '</td><td>' + (d.break_min ? d.break_min + 'm' : '') + '</td><td>' + hm(d.net_min) + '</td></tr>'; }).join('');
    $('extra').innerHTML = '<table><tr><th>Day</th><th>Shift</th><th>Break</th><th>Worked</th></tr>' + (rows || '<tr><td colspan="4">No shifts in the last 7 days.</td></tr>') + '<tr><th colspan="3">Total</th><th>' + hm(w.total_min) + '</th></tr></table>';
    later(40);
  }

  function loadBoard() {
    call('board', null, 'GET').then(function (j) {
      var l = j.here || []; $('count').textContent = j.ok ? '(' + l.length + ')' : '';
      $('here').innerHTML = j.ok ? (l.map(function (p) { return '<li><span>' + esc(p.name) + '</span><small class="' + (p.on_break ? 'b' : '') + '">' + (p.on_break ? 'on break' : 'since ' + new Date(p.since).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })) + '</small></li>'; }).join('') || '<li><small>Nobody is clocked in.</small></li>') : '<li><small>Cannot reach the main till.</small></li>';
    });
  }

  keys(); tick(); dots(); loadBoard();
  setInterval(tick, 15000); setInterval(function () { if (!busy) loadBoard(); }, 30000);
})();
