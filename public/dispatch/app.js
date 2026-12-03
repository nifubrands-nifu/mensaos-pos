/* MensaOS Dispatch: the pass. No sign-in to watch; serving and step confirmations carry the person's own code. */
(function () {
  'use strict';
  var API = '/api/station/';
  var app = document.getElementById('app');
  var S = { tab: 'ready', board: null, status: null, error: null, picked: {}, busy: false, known: null, mute: false, offset: 0, place: '' };
  // One dispatch screen per station: /dispatch/?place=BAR (or the picker in the header, remembered on this device) shows only what that station has ready.
  try { S.place = new URLSearchParams(location.search).get('place') || localStorage.getItem('dispatch.place') || ''; } catch (e) {}

  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function $(sel, root) { return (root || document).querySelector(sel); }
  function toast(t) { var e = document.createElement('div'); e.className = 'toast'; e.textContent = t; document.body.appendChild(e); setTimeout(function () { e.remove(); }, 2400); }
  function j(url, opt) {
    opt = opt || {};
    return fetch(API + url, { method: opt.body ? 'POST' : 'GET', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: opt.body ? JSON.stringify(opt.body) : undefined })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Bad answer.' }; }).then(function (b) { b.http = r.status; return b; }); })
      .catch(function () { return { ok: false, error: 'The till cannot be reached.', http: 0 }; });
  }
  function beep() {
    if (S.mute) return;
    try { var c = new (window.AudioContext || window.webkitAudioContext)(), o = c.createOscillator(), g = c.createGain(); o.frequency.value = 880; g.gain.value = .15; o.connect(g); g.connect(c.destination); o.start(); setTimeout(function () { o.stop(); c.close(); }, 180); } catch (e) {}
  }

  /* ---------- code pad (your POS PIN) ---------- */
  function codePad(title, hint, submit) {
    return new Promise(function (resolve) {
      var code = '', box = document.createElement('div'); box.className = 'modal';
      box.innerHTML = '<div class="box" role="dialog"><h3>' + esc(title) + '</h3><p class="lbl">' + esc(hint) + '</p><div class="dots"></div><div class="err"></div><div class="keys">' +
        ['1', '2', '3', '4', '5', '6', '7', '8', '9'].map(function (k) { return '<button data-k="' + k + '">' + k + '</button>'; }).join('') + '<button class="g" data-k="X">Cancel</button><button data-k="0">0</button><button class="g" data-k="OK">Go</button></div></div>';
      document.body.appendChild(box);
      function draw() { $('.dots', box).textContent = code ? '●'.repeat(code.length) : ' '; }
      function done(v) { document.removeEventListener('keydown', key); box.remove(); resolve(v); }
      function go() {
        if (S.busy) return; if (code.length < 4) { $('.err', box).textContent = 'Your code has at least 4 digits.'; return; }
        S.busy = true;
        Promise.resolve(submit(code)).then(function (err) { S.busy = false; if (!err) done(true); else { code = ''; draw(); $('.err', box).textContent = err; } });
      }
      function press(k) { if (k === 'X') return done(false); if (k === 'OK') return go(); if (k === 'B') code = code.slice(0, -1); else if (code.length < 8) code += k; draw(); }
      function key(e) { if (/^\d$/.test(e.key)) press(e.key); else if (e.key === 'Enter') press('OK'); else if (e.key === 'Backspace') press('B'); else if (e.key === 'Escape') press('X'); }
      box.addEventListener('click', function (e) { var k = e.target.getAttribute && e.target.getAttribute('data-k'); if (k) press(k); });
      document.addEventListener('keydown', key); draw();
    });
  }
  function act(path, body, title) {
    return codePad(title, 'Enter your code to dispatch', function (code) {
      return j(path, { body: Object.assign({}, body, { code: code }) }).then(function (r) { return r.ok ? null : (r.error || 'Not done.'); });
    }).then(function (ok) { if (ok) { toast('Done'); S.picked = {}; refresh(); } });
  }

  /* ---------- views ---------- */
  function mins(iso) { return iso ? Math.max(0, Math.floor((Date.now() + S.offset - Date.parse(iso)) / 60000)) : 0; }
  function waited(t) { var r = t.items.filter(function (i) { return i.status === 'ready' && i.ready_at; }).map(function (i) { return Date.parse(i.ready_at); }); return r.length ? Math.max(0, Math.floor((Date.now() + S.offset - Math.min.apply(null, r)) / 60000)) : 0; }

  function vReady() {
    if (!S.board) return '<div class="wrap"><div class="empty">' + (S.error ? esc(S.error) : 'Loading…') + '</div></div>';
    var list = S.board.dispatch || [];
    var auto = S.board.settings && S.board.settings.serve_mode === 'auto';
    return '<div class="wrap">' + (auto ? '<div class="empty" style="padding:0;font-size:14px">Auto-serve is on: ready items serve themselves after ' + esc(S.board.settings.auto_serve_seconds) + ' s. You can serve sooner here.</div>' : '') +
      (list.length ? list.map(card).join('') : '<div class="empty">Nothing is ready to go out.</div>') + '</div>';
  }
  function card(t) {
    var ready = t.items.filter(function (i) { return i.status === 'ready'; }), w = waited(t), cls = w >= 6 ? 'late' : w >= 3 ? 'warn' : '';
    var step = t.delco_step;
    return '<section class="card ' + cls + '"><div class="head"><div><b>' + esc(t.table || t.label || ('Order ' + t.order_id)) + (t.delco ? '<span class="tag">' + (t.delco === 'delivery' ? 'Delivery' : 'Collection') + '</span>' : '') + '</b><small>#' + esc(t.ticket_no) + (t.waiter ? ' · ' + esc(t.waiter) : '') + '</small></div><span class="timer">' + w + ' min</span></div>' +
      '<div class="lines">' + ready.map(function (i) { return '<label class="line"><input type="checkbox" data-pick="' + i.id + '"' + (S.picked[i.id] ? ' checked' : '') + '><span class="q">' + esc(i.qty) + '</span><span>' + esc(i.name) + (i.size ? ' · ' + esc(i.size) : '') + (i.chef ? '<small> ' + esc(i.chef) + '</small>' : '') + '</span></label>'; }).join('') + '</div>' +
      '<div class="foot">' + (step ? '<button class="btn" data-step-order="' + t.order_id + '" data-step="' + esc(step.code) + '" data-stepname="' + esc(step.name) + '">' + esc(step.name) + ' done</button>' : '') + '<button class="btn" data-serve-picked="' + t.id + '">Serve picked</button><button class="btn pink" data-serve="' + t.id + '">Serve all</button></div></section>';
  }
  function vDelco() {
    var d = S.status; if (!d) return '<div class="wrap"><div class="empty">Loading…</div></div>';
    var kinds = [['collection', 'Collection'], ['delivery', 'Delivery']].filter(function (k) { return d.orders.some(function (o) { return o.kind === k[0]; }); });
    if (!kinds.length) return '<div class="wrap"><div class="empty">No collection or delivery orders in progress.</div></div>';
    return '<div style="padding:16px">' + kinds.map(function (k) {
      var steps = d.steps[k[0]];
      return '<h3 class="lbl" style="font-size:14px;text-transform:uppercase;letter-spacing:.06em">' + k[1] + '</h3><div class="cols" style="grid-template-columns:repeat(' + steps.length + ',1fr);margin-bottom:18px">' + steps.map(function (s, i) {
        var here = d.orders.filter(function (o) { return o.kind === k[0] && (o.finished ? i === steps.length - 1 : o.current === s.code || (o.current == null && i === 0)); });
        return '<div class="col"><div class="h">' + esc(s.name) + '</div><div class="chips">' + here.map(function (o) { return '<span>#' + esc(o.number) + (o.first_name ? '<small>' + esc(o.first_name) + '</small>' : '') + '</span>'; }).join('') + '</div></div>';
      }).join('') + '</div>';
    }).join('') + '</div>';
  }
  function stationPicker() {
    var ps = (S.board && S.board.places) || [];
    if (!ps.length) return '';
    return '<select class="btn sm" data-place="1" aria-label="Station"><option value="">All stations</option>' + ps.map(function (p) { return '<option value="' + esc(p.code) + '"' + (p.code === S.place ? ' selected' : '') + '>' + esc(p.name) + '</option>'; }).join('') + '</select> ';
  }
  function render() {
    if (document.querySelector('.modal')) return;
    var n = S.board ? (S.board.dispatch || []).length : 0;
    app.innerHTML = (S.error && S.board ? '<div class="offline">' + esc(S.error) + ' Showing the last update.</div>' : '') +
      '<header class="top"><span class="brand">Mensa<i>OS</i> Dispatch</span><nav class="tabs"><button data-tab="ready" class="' + (S.tab === 'ready' ? 'on' : '') + '">Ready (' + n + ')</button><button data-tab="delco" class="' + (S.tab === 'delco' ? 'on' : '') + '">Collection &amp; delivery</button></nav><span class="sp"></span>' +
      '<button class="btn sm" data-mute="1">' + (S.mute ? 'Sound off' : 'Sound on') + '</button></header>' + (S.tab === 'ready' ? vReady() : vDelco());
  }

  function refresh() {
    return Promise.all([j('board' + (S.place ? '?place=' + encodeURIComponent(S.place) : '')), j('status')]).then(function (r) {
      var b = r[0], s = r[1];
      if (!b.ok) { S.error = b.error || 'The till cannot be reached.'; return render(); }
      S.error = null; S.board = b; if (s.ok) S.status = s; S.offset = new Date(b.server_time).getTime() - Date.now();
      var ids = (b.dispatch || []).map(function (t) { return t.id; });
      if (S.known && ids.some(function (id) { return S.known.indexOf(id) < 0; })) beep();
      S.known = ids; render();
    });
  }

  app.addEventListener('click', function (e) {
    var t = e.target.closest('button'), c = e.target.closest('[data-pick]');
    if (c) { S.picked[c.getAttribute('data-pick')] = c.checked; return; }
    if (!t) return;
    if (t.dataset.tab) { S.tab = t.dataset.tab; render(); return; }
    if (t.dataset.mute) { S.mute = !S.mute; render(); return; }
    if (t.dataset.serve) return act('tickets/' + t.dataset.serve + '/serve', {}, 'Serve this ticket');
    if (t.dataset.servePicked) {
      var ids = Object.keys(S.picked).filter(function (k) { return S.picked[k]; }).map(Number);
      if (!ids.length) return toast('Tick the items to serve first.');
      return act('items/serve', { item_ids: ids }, 'Serve the ticked items');
    }
    if (t.dataset.stepOrder) return act('orders/' + t.dataset.stepOrder + '/step', { step: t.dataset.step }, t.dataset.stepname + ' done');
  });

  app.addEventListener('change', function (e) {
    if (!e.target.dataset || !e.target.dataset.place) return;
    S.place = e.target.value; S.known = null; S.picked = {};
    try { localStorage.setItem('dispatch.place', S.place); } catch (x) {}
    refresh();
  });

  render(); refresh();
  setInterval(refresh, 3000);
  setInterval(function () { if (S.tab === 'ready' && !document.querySelector('.modal')) render(); }, 30000);
})();
