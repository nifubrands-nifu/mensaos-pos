/* MensaOS KDS: one screen, no sign-in. Everything on it is read-only except actions that carry a person's own code. */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var S = { kr: { report: 'efficiency', from: '', to: '', data: null, busy: false }, shelf: null, shelfReport: null, tab: (location.hash === '#storage' ? 'storage' : 'live'), live: null, inv: null, orders: null, settings: null, reports: null, offset: 0, window: 30, error: null, unlock: null, voiceOn: false, mute: false, spoken: {}, seen: null, known: {}, busy: false };
  var app = $('#app');
  var API = '/api/station/kds/';
  // what each screen action means on the till: the same station API the in-POS screen uses, so the rules are in one place
  var MAP = { 'tickets/prepare': 'tickets/{id}/prepare', 'tickets/ready': 'tickets/{id}/ready', 'batches': 'batches', 'batches/take': 'batches/{id}/take', 'storages/temperature': 'storages/{id}/temperature', 'settings': 'settings', 'standards': 'standards', 'codes/own': 'codes/own', 'shift/start': 'shift/start', 'shift/end': 'shift/end', 'codes/assign': 'codes/assign', 'codes/role': 'codes/{id}/role', 'shelf/cook': 'shelf/cook', 'shelf/writeoff': 'shelf/writeoff', 'shelf/edit': 'shelf/edit', 'shelf/report': 'shelf/report' };
  function post(action, body) { body = Object.assign({}, body); var u = MAP[action].replace('{id}', body.id); delete body.id; return j(API + u, { method: 'POST', body: body }); }
  var mmss = function (s) { s = Math.max(0, Math.round(s)); return String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0'); };
  var hm = function (iso) { var d = new Date(iso); return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }); };
  var now = function () { return Date.now() + S.offset; };
  var LBL = { early: 'Early', on_time: 'On time', late: 'Late', very_late: 'Very late', very_very_late: 'Very very late' };
  var COLOR = { early: '#2a73b8', on_time: '#3FB37F', late: '#F08A24', very_late: '#C62828', very_very_late: '#7A0000' };

  function j(url, opt) {
    opt = opt || {};
    var h = { 'Accept': 'application/json', 'X-Screen': window.KDS.screen };
    if (opt.body) h['Content-Type'] = 'application/json';
    if (opt.unlock) h['X-Unlock'] = opt.unlock;
    return fetch(url, { method: opt.method || 'GET', headers: h, body: opt.body ? JSON.stringify(opt.body) : undefined }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Bad answer.' }; }).then(function (b) { b._status = r.status; return b; }); }).catch(function () { return { ok: false, code: 'OFFLINE', error: 'No connection.', _status: 0 }; });
  }
  function toast(t) { var e = document.createElement('div'); e.className = 'toast'; e.textContent = t; document.body.appendChild(e); setTimeout(function () { e.remove(); }, 2600); }

  /* ---------- the code pad: the stage changes only on a valid code ---------- */
  function codePad(title, submit, hint) {
    return new Promise(function (resolve) {
      var code = '', box = document.createElement('div');
      box.className = 'modal';
      box.innerHTML = '<div class="box" role="dialog" aria-label="Enter your code"><h3>' + esc(title) + '</h3><p class="lbl">' + esc(hint || 'Enter your personal code') + '</p><div class="dots" id="dots">&nbsp;</div><div class="err" id="err"></div><div class="pad">' +
        [1, 2, 3, 4, 5, 6, 7, 8, 9, '⌫', 0, 'OK'].map(function (k) { return '<button type="button" data-k="' + k + '"' + (k === 'OK' ? ' class="pk"' : '') + '>' + k + '</button>'; }).join('') + '</div><button class="btn" type="button" id="cx" style="width:100%">Cancel</button></div>';
      document.body.appendChild(box);
      function draw() { $('#dots', box).textContent = code ? '●'.repeat(code.length) : ' '; }
      function done(v) { document.removeEventListener('keydown', key); box.remove(); resolve(v); }
      function go() {
        if (code.length < 4) { $('#err', box).textContent = 'A code is 4 to 6 digits.'; return; }
        if (S.busy) return; S.busy = true;
        Promise.resolve(submit(code)).then(function (err) { S.busy = false; if (!err) done(true); else { code = ''; draw(); $('#err', box).textContent = err; } });
      }
      function press(k) { if (k === 'OK') return go(); if (k === '⌫') code = code.slice(0, -1); else if (code.length < 6) code += k; draw(); }
      function key(e) { if (/^\d$/.test(e.key)) press(e.key); else if (e.key === 'Backspace') press('⌫'); else if (e.key === 'Enter') press('OK'); else if (e.key === 'Escape') done(false); }
      box.addEventListener('click', function (e) { var b = e.target.closest('button[data-k]'); if (b) press(b.getAttribute('data-k')); });
      $('#cx', box).onclick = function () { done(false); };
      document.addEventListener('keydown', key);
    });
  }
  /* run one action with a code; keeps the pad open on a wrong code; asks for a reason when the POS says the ticket ran late */
  function act(action, body, title, after) {
    var reason = null;
    return codePad(title, function (code) {
      var b = Object.assign({}, body, { code: code }); if (reason) b.reason_code = reason;
      return post(action, b).then(function (r) {
        if (r.ok) { r._by = r.by; after && after(r); return null; }
        if (r.code === 'REASON_REQUIRED') return pickReason(r.reasons || {}).then(function (rc) { if (!rc) return 'A reason is needed for a late ticket.'; reason = rc; b.reason_code = rc; return post(action, b).then(function (r2) { if (r2.ok) { after && after(r2); return null; } return r2.error || 'Not done.'; }); });
        if (r.code === 'CODE_INVALID' || r.code === 'LOCKED' || r.code === 'CODE_LOCKED') return r.error;
        return r.error || 'Not done.';
      });
    }).then(function (ok) { if (ok) { toast('Done'); refresh(); } });
  }
  function pickReason(reasons) {
    return new Promise(function (resolve) {
      var m = document.createElement('div'); m.className = 'modal';
      m.innerHTML = '<div class="box"><h3>Why was it late?</h3>' + Object.keys(reasons).map(function (k) { return '<button class="btn" style="width:100%;margin-top:8px" data-r="' + k + '">' + esc(reasons[k]) + '</button>'; }).join('') + '</div>';
      document.body.appendChild(m);
      m.addEventListener('click', function (e) { var b = e.target.closest('[data-r]'); if (b) { m.remove(); resolve(b.getAttribute('data-r')); } else if (e.target === m) { m.remove(); resolve(null); } });
    });
  }

  /* ---------- voice (guide section 6): one voice at a time, a Start shift tap, critical interrupts ---------- */
  var queue = [];
  function say(text, prio) {
    if (!S.voiceOn || S.mute || !window.speechSynthesis) return;
    if (prio === 'critical') { speechSynthesis.cancel(); queue = []; }
    queue.push(text); if (!speechSynthesis.speaking) next();
  }
  function next() {
    if (!queue.length) return;
    var t = queue.length > 3 ? queue.length + ' alerts' : queue.shift(); if (queue.length > 3) queue = [];
    var u = new SpeechSynthesisUtterance(t); u.volume = ((S.live && S.live.board.kds.settings.voice.volume) || 70) / 100; u.onend = next; speechSynthesis.speak(u);
  }
  function alerts(tickets, cfg) {
    var wait = cfg.wait_target_sec || 120, rep = (cfg.voice.repeat_late_sec || 120) * 1000, t = now();
    var fresh = tickets.filter(function (x) { return !S.known[x.id]; });
    if (S.seen !== null && fresh.length) say(fresh.length > 1 ? fresh.length + ' new orders.' : 'New order, ' + fresh[0].label + '.', 'low');
    tickets.forEach(function (x) {
      S.known[x.id] = true; var st = tstate(x), k = x.id;
      var kind = x.stage === 'new' ? (st.waiting ? 'wait' : null) : (st.key === 'vlate' || st.key === 'vvlate' ? 'vlate' : st.key === 'late' ? 'late' : st.key === 'due' ? 'due' : null);
      if (!kind) return;
      var last = S.spoken[k + kind] || 0; if (last && (kind === 'due' || t - last < rep)) return;
      S.spoken[k + kind] = t;
      var n = x.label, txt = { wait: n + ' is waiting.', due: n + ' is almost due.', late: n + ' is running late.', vlate: n + ' is very late.' }[kind];
      say(txt, kind === 'vlate' ? 'critical' : 'high');
    });
    S.seen = true;
  }

  /* ---------- tickets: two clocks, server time only ---------- */
  function tstate(x) {
    var cfg = S.live.board.kds.settings, t = now(), fired = new Date(x.fired_at).getTime();
    if (x.stage === 'new') {
      var w = (t - fired) / 1000, tg = cfg.wait_target_sec || 120;
      return { key: w >= tg * 2 ? 'late' : w >= tg ? 'warn' : 'fresh', waiting: w >= tg, clock: '+' + mmss(w), label: w >= tg * 2 ? 'Order waiting' : w >= tg ? 'Waiting' : 'New', r: 0 };
    }
    var from = x.preparing_at ? new Date(x.preparing_at).getTime() : fired, el = (t - from) / 1000, tgt = x.target_sec || x.sopt_sec || 720, r = el / tgt;
    var key = r < .6 ? 'fresh' : r < .9 ? 'warn' : r < 1 ? 'due' : r < 1.25 ? 'late' : r < 1.5 ? 'vlate' : 'vvlate';
    var L = { fresh: 'Fresh', warn: 'Warning', due: 'Due', late: 'Late', vlate: 'Very late', vvlate: 'Very very late' };
    return { key: key, clock: (el <= tgt ? '−' + mmss(tgt - el) : '+' + mmss(el - tgt)) + ' of ' + mmss(tgt), label: L[key], r: r };
  }
  function ticket(x) {
    var st = tstate(x), icon = { fresh: '●', warn: '▲', due: '◔', late: '■', vlate: '■■', vvlate: '■■■' }[st.key] || '';
    var items = x.items.filter(function (i) { return i.status !== 'served'; }).map(function (i) {
      return '<li><b>' + esc(i.qty) + ' × ' + esc(i.name) + '</b>' + (i.size ? ' <small>' + esc(i.size) + '</small>' : '') + (i.modifiers.length ? '<small>' + esc(i.modifiers.join(', ')) + '</small>' : '') + (i.notes.length ? '<small>“' + esc(i.notes.join('; ')) + '”</small>' : '') + (i.status === 'ready' ? ' <span class="tag">READY</span>' : '') + '</li>';
    }).join('');
    var shiftOpen = !S.live || !S.live.board.kds.shift || S.live.board.kds.shift.open;
    var btn = !shiftOpen ? '<button class="btn sm" data-do="locked" title="Start the kitchen shift first">Waiting for shift</button>' : x.stage === 'new' ? '<button class="btn seal sm" data-do="prepare" data-id="' + x.id + '">Take it</button>' : '<button class="btn seal sm" data-do="ready" data-id="' + x.id + '">Ready</button>';
    return '<article class="tk ' + x.stage + ' st-' + st.key + '"><div class="hd"><div><b>' + esc(x.label) + '</b><div class="state">' + icon + ' ' + esc(st.label) + '</div></div><div class="tm">' + esc(st.clock) + '</div></div>' +
      '<div class="sub">#' + esc(x.ticket_no) + (x.guests ? ' · ' + x.guests + ' guests' : '') + (x.waiter ? ' · ' + esc(x.waiter) : '') + (x.vip ? ' <span class="tag">PRIORITY</span>' : '') + (x.stage === 'preparing' ? ' <span class="tag">PREPARING</span> ' + esc(x.preparing_by || '') : '') + '</div>' +
      '<ul>' + items + '</ul>' + (x.notes && x.notes.length ? '<div class="sub">' + esc(x.notes.join('; ')) + '</div>' : '') + '<div class="ft">' + btn + '</div></article>';
  }
  function sortTickets(a) {
    var rank = function (x) { var s = tstate(x); return { vvlate: 0, vlate: 1, late: 2, due: 3, warn: 4, fresh: 5 }[s.key]; };
    return a.slice().sort(function (p, q) { return (q.vip - p.vip) || (rank(p) - rank(q)) || (new Date(p.fired_at) - new Date(q.fired_at)); });
  }

  /* ---------- small charts ---------- */
  function bars(rows, o) {
    o = o || {}; var w = o.w || 520, h = o.h || 150, pad = 22, max = Math.max.apply(null, [1].concat(rows.map(function (r) { return r.v; }))), bw = (w - pad) / Math.max(1, rows.length);
    return '<svg class="svg" viewBox="0 0 ' + w + ' ' + (h + 20) + '" width="100%" role="img" aria-label="' + esc(o.label || 'chart') + '">' + rows.map(function (r, i) {
      var bh = r.v / max * h, x = pad + i * bw;
      return (r.shade ? '<rect x="' + x + '" y="0" width="' + (bw - 4) + '" height="' + h + '" fill="rgba(253,110,136,.12)"/>' : '') + '<rect x="' + (x + 2) + '" y="' + (h - bh) + '" width="' + Math.max(2, bw - 8) + '" height="' + bh + '" rx="3" fill="' + (r.c || '#DBF2FC') + '"><title>' + esc(r.t || r.l + ': ' + r.v) + '</title></rect><text x="' + (x + bw / 2 - 2) + '" y="' + (h + 14) + '" text-anchor="middle">' + esc(r.l) + '</text>';
    }).join('') + '</svg>';
  }
  function line(vals, o) {
    o = o || {}; var w = 520, h = 120, max = Math.max(o.max || 1, Math.max.apply(null, vals.concat([1]))), min = o.min != null ? o.min : 0, span = Math.max(.001, max - min);
    var pts = vals.map(function (v, i) { return (i / Math.max(1, vals.length - 1) * (w - 8) + 4).toFixed(1) + ',' + (h - (v - min) / span * (h - 8) - 4).toFixed(1); });
    var band = o.band ? '<rect x="0" y="' + (h - (o.band[1] - min) / span * (h - 8) - 4) + '" width="' + w + '" height="' + Math.max(2, (o.band[1] - o.band[0]) / span * (h - 8)) + '" fill="rgba(63,179,127,.18)"/>' : '';
    return '<svg class="svg" viewBox="0 0 ' + w + ' ' + h + '" width="100%" role="img" aria-label="' + esc(o.label || 'trend') + '">' + band + '<polyline fill="none" stroke="#DBF2FC" stroke-width="2" points="' + pts.join(' ') + '"/></svg>';
  }
  var dur = function (s) { s = Math.round(s); return s >= 3600 ? Math.floor(s / 3600) + 'h ' + Math.floor(s % 3600 / 60) + 'm' : s >= 60 ? Math.floor(s / 60) + 'm' : s + 's'; };

  /* ---------- views ---------- */
  function vLive() {
    if (!S.live) return '<div class="wrap">' + (S.error ? '<p class="err">' + esc(S.error) + '</p>' : '<p class="boot">Loading tickets…</p>') + '</div>';
    var b = S.live.board, p = S.live.panels, ts = sortTickets(b.tickets.filter(function (x) { return x.stage !== 'ready' && !x.bumped; })), dispatch = b.dispatch || [];
    var load = b.kds.load;
    return '<div class="wrap live"><div>' + shiftBar(b.kds.shift) + '<div class="row" style="margin-bottom:12px"><h2>Kitchen · ' + ts.length + ' open</h2><span class="lbl">' + dispatch.length + ' ready for dispatch</span></div>' +
      '<div class="tickets">' + (ts.map(ticket).join('') || '<div class="card">No tickets. New orders appear here the moment they are sent.</div>') + '</div></div>' +
      '<aside class="side"><div class="card"><div class="row"><h3>Load</h3><span class="chip lv-' + load.level + '">' + esc(load.level.toUpperCase()) + ' · ×' + load.multiplier + '</span></div><div class="bar"><i style="width:' + Math.min(100, load.kli) + '%;background:var(--seal)"></i></div><p class="lbl">Index ' + load.kli + (load.pending ? ' · moving to ' + esc(load.pending) + ' if it holds' : '') + '</p></div>' +
      '<div class="card"><div class="row"><h3>Heat map</h3><span class="seg">' + [15, 30, 60].map(function (m) { return '<button data-win="' + m + '" class="' + (S.window === m ? 'on' : '') + '">' + m + 'm</button>'; }).join('') + '</span></div><div class="heat" style="margin-top:8px">' +
      (p.heat.tiles.map(function (t) { return '<div class="q' + t.quartile + '"><b>' + esc(t.name) + '</b><br>' + t.count + ' ' + { up: '▲', down: '▼', flat: '▬' }[t.trend] + '</div>'; }).join('') || '<span class="lbl">Nothing fired in this window.</span>') + '</div></div>' +
      '<div class="card"><h3>Station load</h3>' + (p.stations.map(function (s) { return '<div class="row" style="margin-top:6px"><span>' + esc(s.name) + '</span><span class="lbl">' + s.open + ' of ' + s.capacity + '</span></div><div class="bar"><i style="width:' + Math.min(100, s.load_pct) + '%;background:' + (s.load_pct > 100 ? 'var(--late)' : s.load_pct > 75 ? 'var(--due)' : 'var(--seal)') + '"></i></div>'; }).join('') || '<span class="lbl">No stations set up.</span>') + '</div>' +
      '<div class="card"><h3>Next 60 minutes</h3>' + (p.reservations.map(function (r) { return '<div class="row" style="margin-top:6px"><span>' + hm(r.at) + ' · ' + r.guests + ' · ' + esc(r.name) + (r.tables ? ' · T' + esc(r.tables) : '') + '</span><span class="tag">' + esc(r.status) + '</span></div>' + (r.preorders ? '<span class="lbl">' + r.preorders + ' pre-ordered</span>' : ''); }).join('') || '<span class="lbl">No bookings in the next hour.</span>') + '</div></aside></div>';
  }
  function shiftBar(sh) {
    if (!sh) return '';
    if (!sh.open) return '<div class="shiftbar closed"><div><b>Kitchen shift not started.</b> Orders can arrive and show here, but nothing can be taken until a person starts the shift with their code.</div><button class="btn pink" data-shift="start">Start shift</button></div>';
    return '<div class="shiftbar"><div><b>Shift open</b> · started ' + hm(sh.started_at) + (sh.started_by ? ' by ' + esc(sh.started_by) : '') + '</div><button class="btn sm" data-shift="end">End shift</button></div>';
  }
  function vInventory() {
    var d = S.inv; if (!d) return '<div class="wrap"><p class="boot">Loading the inventory board…</p></div>';
    var k = d.kpis;
    var batches = d.batches.map(function (b) {
      var col = b.status === 'fresh' ? 'fresh' : b.status === 'expiring' ? 'expiring' : 'expired', left = b.seconds_left;
      return '<div class="batch"><div><b>' + esc(b.name) + '</b><div class="lbl">' + esc(b.batch_no) + ' · ' + esc(b.storage || '') + (b.chef ? ' · ' + esc(b.chef) : '') + '</div></div><div><div class="bar" title="' + b.life_left_pct + '% of shelf life left"><i class="' + col + '" style="width:' + b.life_left_pct + '%"></i></div><span class="lbl">' + (left > 0 ? dur(left) + ' left of ' + dur(b.shelf_life_sec) : 'expired ' + dur(-left) + ' ago') + ' · ' + b.remaining + ' of ' + b.qty + ' ' + esc(b.unit) + '</span></div><div><span class="badge ' + col + '">' + esc(b.status) + '</span> ' + (b.status !== 'expired' ? '<button class="btn sm" data-take="' + b.id + '" data-name="' + esc(b.name) + '" data-rem="' + b.remaining + '">Use / write off</button>' : '') + '</div></div>';
    }).join('');
    var days = d.flows.days.map(function (x) { return { l: x.date.slice(8), v: x.produced, t: x.date + ' made ' + x.produced + ', used ' + x.used + ', wasted ' + x.wasted, c: '#3FB37F' }; });
    var waste = d.flows.days.map(function (x) { return { l: x.date.slice(8), v: x.wasted, t: x.date + ' wasted ' + x.wasted, c: '#F08A24' }; });
    return '<div class="wrap"><div class="row" style="margin-bottom:12px"><h2>Inventory board</h2><button class="btn pink" data-make="1">Make a batch</button></div>' +
      '<div class="kpis"><div class="kpi"><span class="lbl">Fresh</span><b>' + k.fresh + '</b></div><div class="kpi"><span class="lbl">Expiring soon</span><b style="color:var(--warn)">' + k.expiring + '</b></div><div class="kpi"><span class="lbl">Expired (12h)</span><b style="color:#FF8A8A">' + k.expired + '</b></div><div class="kpi"><span class="lbl">Made today</span><b>' + k.made_today + '</b></div><div class="kpi"><span class="lbl">Written off today</span><b>' + k.waste_today + '</b></div></div>' +
      '<div class="grid"><div class="card" style="grid-column:1/-1"><h3>Shelf life · soonest to expire first</h3>' + (batches || '<span class="lbl">No batches yet. Make one to start tracking shelf life.</span>') + '</div>' +
      '<div class="card"><h3>Made, last 7 days</h3>' + bars(days, { label: 'Made per day' }) + '</div><div class="card"><h3>Written off, last 7 days</h3>' + bars(waste, { label: 'Waste per day' }) + '<p class="lbl">By reason: ' + (d.flows.waste_by_reason.map(function (r) { return esc(r.reason) + ' ' + r.qty; }).join(' · ') || 'none') + '</p></div>' +
      d.storages.map(function (s) { return '<div class="card"><div class="row"><h3>' + esc(s.name) + '</h3><span class="chip" style="' + (s.last_in_range === false ? 'background:var(--late);color:#fff' : '') + '">' + (s.last_c != null ? s.last_c + ' °C' : 'no reading') + '</span></div>' + (s.series.length ? line(s.series, { min: Math.min.apply(null, s.series.concat([s.min_c == null ? 0 : s.min_c])) - 1, max: Math.max.apply(null, s.series.concat([s.max_c == null ? 1 : s.max_c])) + 1, band: s.min_c != null && s.max_c != null ? [s.min_c, s.max_c] : null, label: s.name + ' temperature' }) : '') + '<span class="lbl">' + (s.min_c != null ? 'Limit ' + s.min_c + ' to ' + s.max_c + ' °C · ' : '') + s.batches + ' batches inside</span> <button class="btn sm" data-temp="' + s.id + '" data-name="' + esc(s.name) + '">Log temperature</button></div>'; }).join('') +
      '<div class="card" style="grid-column:1/-1"><h3>Movements</h3><ul class="feed">' + (d.movements.map(function (m) { return '<li><span class="tag" style="background:' + ({ produced: '#3FB37F', used: '#DBF2FC', wasted: '#F08A24' }[m.type] || '#DBF2FC') + '">' + esc(m.type.toUpperCase()) + '</span> ' + m.qty + ' ' + esc(m.unit) + ' ' + esc(m.name) + ' <span class="lbl">' + esc(m.batch_no) + (m.reason ? ' · ' + esc(m.reason) : '') + (m.by ? ' · ' + esc(m.by) : '') + ' · ' + hm(m.at) + '</span></li>'; }).join('') || '<li class="lbl">No movements yet.</li>') + '</ul></div></div></div>';
  }
  function vOrders() {
    var d = S.orders; if (!d) return '<div class="wrap"><p class="boot">Loading orders…</p></div>';
    return '<div class="wrap"><h2 style="margin-bottom:12px">Orders · last 24 hours</h2><div class="card" style="overflow:auto"><table><tr><th>Time</th><th>Ticket</th><th>Stage</th><th>Wait</th><th>Prep</th><th>Total</th><th>Standard</th><th>Class</th><th>Took it</th><th>Reason</th></tr>' + d.rows.map(function (r) {
      return '<tr><td>' + hm(r.fired_at) + '</td><td>#' + r.order_id + ' · ' + esc(r.label) + '</td><td>' + esc(r.stage) + '</td><td>' + (r.wait_sec != null ? mmss(r.wait_sec) : '–') + '</td><td>' + (r.prep_sec != null ? mmss(r.prep_sec) : '–') + '</td><td>' + (r.total_sec != null ? mmss(r.total_sec) : '–') + '</td><td>' + (r.sopt_sec ? mmss(r.sopt_sec) : '–') + '</td><td>' + (r.class ? '<span class="badge" style="background:' + COLOR[r.class] + ';color:#fff">' + LBL[r.class] + '</span>' : '–') + (r.bulk ? ' <span class="lbl">bulk bump</span>' : '') + '</td><td>' + esc(r.took || '–') + '</td><td>' + esc(r.reason || '') + '</td></tr>';
    }).join('') + '</table></div></div>';
  }

  var KR = { shift: 'Shift report', production: 'Production report', wastage: 'Wastage report', batch: 'Batch report', writeoffs: 'Write-offs', prep_times: 'Order prep times', prep_by_chef: 'Order prep by chef', efficiency: 'Kitchen efficiency' };
  function krCard() {
    var k = S.kr, d = k.data, today = new Date().toISOString().slice(0, 10), wk = new Date(Date.now() - 6 * 864e5).toISOString().slice(0, 10);
    var h = '<div class="card" style="grid-column:1/-1"><h3>Detailed kitchen reports</h3><div style="display:flex;gap:10px;flex-wrap:wrap;align-items:end"><div><label>Report</label><select id="kr-rep">' +
      Object.keys(KR).map(function (x) { return '<option value="' + x + '"' + (x === k.report ? ' selected' : '') + '>' + KR[x] + '</option>'; }).join('') + '</select></div>' +
      '<div><label>From</label><input id="kr-from" type="date" value="' + (k.from || wk) + '"></div><div><label>To</label><input id="kr-to" type="date" value="' + (k.to || today) + '"></div>' +
      '<button class="btn pink" data-kr="run">' + (k.busy ? 'Loading…' : 'Run') + '</button>' + (d && d.rows ? '<button class="btn sm" data-kr="csv">Download CSV</button>' : '') + '</div>';
    if (k.error) h += '<p class="lbl" style="color:#F08A24">' + esc(k.error) + '</p>';
    if (d) {
      h += '<h3 style="margin-top:14px">' + esc(d.title) + ' · ' + esc(d.from) + ' to ' + esc(d.to) + '</h3><div style="display:flex;gap:18px;flex-wrap:wrap;margin:6px 0">' + (d.tiles || []).map(function (t) { return '<div><div class="lbl">' + esc(t.label) + '</div><b style="font-size:20px">' + esc(t.value) + '</b></div>'; }).join('') + '</div>' + (d.note ? '<p class="lbl">' + esc(d.note) + '</p>' : '');
      h += d.rows.length ? '<div style="overflow:auto;max-height:420px"><table><tr>' + d.columns.map(function (c) { return '<th>' + esc(c.label) + '</th>'; }).join('') + '</tr>' + d.rows.map(function (r) { return '<tr>' + d.columns.map(function (c) { return '<td>' + esc(r[c.k] == null ? '' : String(r[c.k])) + '</td>'; }).join('') + '</tr>'; }).join('') + '</table></div>' : '<p class="lbl">Nothing recorded in this period.</p>';
    }
    return h + '</div>';
  }
  function krRun() {
    var k = S.kr; k.report = val('kr-rep') || k.report; k.from = val('kr-from'); k.to = val('kr-to'); k.busy = true; k.error = null; render();
    return j(API + 'data/kitchen-report?report=' + encodeURIComponent(k.report) + '&from=' + k.from + '&to=' + k.to, { unlock: S.unlock && S.unlock.token }).then(function (r) {
      k.busy = false; if (r.ok) { k.data = r; } else { k.error = r.error || 'Could not load the report.'; if (r.code === 'LOCKED') S.unlock = null; } render();
    });
  }
  function krCsv() {
    var d = S.kr.data; if (!d) return;
    var q = function (v) { v = v == null ? '' : String(v); return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
    var csv = [d.columns.map(function (c) { return q(c.label); }).join(',')].concat(d.rows.map(function (r) { return d.columns.map(function (c) { return q(r[c.k]); }).join(','); })).join('\n');
    var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv' })); a.download = 'kitchen-' + S.kr.report + '-' + d.from + '-to-' + d.to + '.csv'; document.body.appendChild(a); a.click(); a.remove();
  }
  function vReports() {
    if (!S.unlock) return '<div class="wrap"><div class="card"><h3>Reports</h3><p>Reports are for the head chef and people with the reports right.</p><button class="btn pink" data-unlock="1">Enter code</button></div></div>';
    var d = S.reports; if (!d) return '<div class="wrap"><p class="boot">Loading reports…</p></div>';
    var hour = d.by_hour.map(function (h) { return { l: h.hour + 'h', v: h.avg_wait_sec, shade: h.peak, t: h.hour + ':00 wait ' + dur(h.avg_wait_sec) + ', prep ' + dur(h.avg_prep_sec) + ', ' + h.tickets + ' tickets' }; });
    var stn = d.by_station.map(function (s) { return { l: s.station.slice(0, 8), v: s.avg_ratio_pct, c: s.avg_ratio_pct > 100 ? '#F08A24' : '#3FB37F', t: s.station + ': ' + s.avg_ratio_pct + '% of standard, ' + s.on_time_pct + '% on time' }; });
    var mix = d.class_mix.map(function (m) { return '<div style="flex:' + Math.max(m.pct, .5) + ';background:' + COLOR[m.class] + ';padding:6px 4px;text-align:center;font-size:12px;color:#fff" title="' + LBL[m.class] + ' ' + m.pct + '%">' + (m.pct >= 6 ? m.pct + '%' : '') + '</div>'; }).join('');
    return '<div class="wrap"><div class="row" style="margin-bottom:12px"><h2>Visual reports · last ' + d.days + ' days · ' + d.tickets + ' tickets</h2><span class="lbl">Open for ' + esc(S.unlock.by || '') + ' · detailed reports are below</span></div><div class="grid">' +
      '<div class="card"><h3>Wait (new to preparing) by hour</h3>' + bars(hour, { label: 'Average wait by hour' }) + '<p class="lbl">Shaded: peak hours. Seconds.</p></div><div class="card"><h3>Prep time as % of standard, by station</h3>' + bars(stn, { label: 'Prep vs standard' }) + '<p class="lbl">Under 100 is inside the standard.</p></div>' +
      '<div class="card"><h3>Ready-bump classes</h3><div style="display:flex;border-radius:8px;overflow:hidden">' + mix + '</div><p class="lbl">' + d.class_mix.map(function (m) { return LBL[m.class] + ' ' + m.count; }).join(' · ') + '</p></div>' +
      '<div class="card"><h3>Kitchen efficiency by load level</h3><table><tr><th>Level</th><th>Tickets</th><th>On time</th><th>Avg vs standard</th></tr>' + d.efficiency.map(function (e) { return '<tr><td>' + esc(e.level) + '</td><td>' + e.tickets + '</td><td>' + e.on_time_pct + '%</td><td>' + e.avg_ratio_pct + '%</td></tr>'; }).join('') + '</table></div>' +
      '<div class="card"><h3>Load level, last 12 hours</h3>' + (d.load.length ? line(d.load.map(function (x) { return x.kli; }), { max: 100, label: 'Load index' }) : '<span class="lbl">No samples yet.</span>') + '</div>' +
      '<div class="card"><h3>Wastage</h3>' + bars(d.waste.by_reason.map(function (w) { return { l: w.reason.slice(0, 8), v: w.qty, c: '#F08A24' }; }), { label: 'Waste by reason' }) + '<p class="lbl">' + d.waste.waste_pct_of_produced + '% of what was made</p></div>' +
      '<div class="card"><h3>Chef view, with load context</h3><p class="lbl">Shown to the chef and a manager only. Minimum ' + d.min_sample + ' tickets. Not a speed ranking.</p><table><tr><th>Chef</th><th>Tickets</th><th>Avg vs standard</th><th>Time in busy service</th></tr>' + (d.chefs.map(function (c) { return '<tr><td>' + esc(c.chef) + '</td><td>' + c.tickets + '</td><td>' + c.avg_ratio_pct + '%</td><td>' + c.busy_share_pct + '%</td></tr>'; }).join('') || '<tr><td colspan="4" class="lbl">Not enough tickets yet.</td></tr>') + '</table></div>' +
      krCard() + '<div class="card"><h3>Dishes with no standard (' + d.unstandardized.length + ')</h3><p class="lbl">' + (d.unstandardized.slice(0, 40).map(esc).join(' · ') || 'Every dish has a standard.') + '</p></div></div></div>';
  }
  function vSettings() {
    var d = S.settings; if (!d) return '<div class="wrap"><p class="boot">Loading settings…</p></div>';
    var s = d.settings;
    return '<div class="wrap"><h2 style="margin-bottom:12px">Settings</h2><p class="lbl">Anyone can read these. Saving needs a manager code (or POS PIN).</p><div class="grid">' +
      '<div class="card"><h3>Time standards</h3><label>SKT, the default prep time (minutes)</label><input id="f-skt" type="number" min="1" value="' + Math.round(s.skt_sec / 60) + '"><label>Expo buffer (seconds)</label><input id="f-buf" type="number" min="0" value="' + s.expo_buffer_sec + '"><label>Wait target before a new ticket turns warning (seconds)</label><input id="f-wait" type="number" min="30" value="' + s.wait_target_sec + '"></div>' +
      '<div class="card"><h3>Ready-bump bands (% of standard)</h3><label>Early under</label><input id="f-b1" type="number" value="' + s.bands.early + '"><label>On time up to</label><input id="f-b2" type="number" value="' + s.bands.on_time + '"><label>Late up to</label><input id="f-b3" type="number" value="' + s.bands.late + '"><label>Very late up to</label><input id="f-b4" type="number" value="' + s.bands.very_late + '"><label>Reason required from</label><select id="f-rr">' + ['late', 'very_late', 'very_very_late', 'never'].map(function (o) { return '<option value="' + o + '"' + (s.reason_required_from === o ? ' selected' : '') + '>' + o.replace(/_/g, ' ') + '</option>'; }).join('') + '</select></div>' +
      '<div class="card"><h3>Load and shelf life</h3><label>Expiring when under this % of shelf life is left</label><input id="f-exp" type="number" value="' + s.expiring_pct + '"><label>Voice repeat for late alerts (seconds)</label><input id="f-rep" type="number" value="' + s.voice.repeat_late_sec + '"><p class="lbl">Load levels at ' + s.kli.levels.join(' / ') + ', multipliers ×' + s.kli.multipliers.join(' ×') + '</p></div>' +
      '<div class="card"><h3>Dish groups (standard minutes)</h3>' + d.groups.map(function (g) { return '<div class="row" style="margin-top:6px"><span>' + esc(g.name) + '</span><span><input style="width:90px" data-grp="' + g.id + '" type="number" value="' + (g.sdpt_sec ? Math.round(g.sdpt_sec / 60) : '') + '" placeholder="SKT"></span></div>'; }).join('') + '</div>' +
      teamCard(d, s) +
      '<div class="card"><h3>My KDS code</h3><p class="lbl">Kitchen team only. Your own 4 to 6 digit code. Prove it is you with your POS PIN once.</p><label>POS PIN</label><input id="c-pin" type="password" inputmode="numeric" autocomplete="off"><label>New KDS code</label><input id="c-new" type="password" inputmode="numeric" autocomplete="off"><div style="margin-top:10px"><button class="btn seal" data-setcode="1">Set my code</button></div></div></div>' +
      '<div style="margin-top:14px"><button class="btn pink" data-save="1">Save settings</button></div></div>';
  }
  function teamCard(d, s) {
    var rows = (d.kitchen_staff || []).map(function (p) {
      return '<div class="row" style="margin-top:8px"><span><b>' + esc(p.name) + '</b> <span class="lbl">' + esc(p.department) + '</span> ' + (p.role === 'head' ? '<span class="tag" style="background:#FD6E88;color:#070D22">HEAD CHEF</span>' : p.has_code ? '<span class="tag">CHEF</span>' : '<span class="lbl">no code</span>') + (p.locked ? ' <span class="tag" style="background:#F08A24">LOCKED</span>' : '') + '</span><span>' +
        '<button class="btn sm seal" data-assign="' + p.id + '" data-name="' + esc(p.name) + '" data-role="' + (p.role || 'chef') + '">' + (p.has_code ? 'New code' : 'Give code') + '</button></span></div>';
    }).join('');
    return '<div class="card" style="grid-column:1/-1"><h3>Kitchen team</h3><p class="lbl">People the Back Office put in a kitchen department. A manager gives each one a KDS code and says who is the head chef (the head chef sees the reports and uses or writes off batches). Anyone with a code can start the shift, take tickets and make batches.</p>' +
      (rows || '<p class="lbl">Nobody yet. In the Back Office put people in the Kitchen department, then let this till sync (Tools, Sync).</p>') +
      '<label style="margin-top:12px">Departments counted as kitchen (comma separated)</label><input id="f-kdep" value="' + esc((s.kitchen_departments || ['Kitchen']).join(', ')) + '"></div>';
  }
  function assignCode(id, name, role) {
    form('KDS code for ' + name, '<label>New code (4 to 6 digits)</label><input name="new_code" type="password" inputmode="numeric" autocomplete="off"><label>Role</label><select name="role"><option value="chef"' + (role === 'head' ? '' : ' selected') + '>Chef</option><option value="head"' + (role === 'head' ? ' selected' : '') + '>Head chef</option></select>', 'Next: manager code').then(function (v) {
      if (!v) return;
      if (!/^\d{4,6}$/.test(v.new_code)) return toast('A KDS code is 4 to 6 digits.');
      act('codes/assign', { target_id: id, new_code: v.new_code, role: v.role }, 'Manager code or POS PIN');
    });
  }
  /* ---------- storage (shelf-life) control: one button per dish, countdown to the end of its storage life ---------- */
  function left(sec) { var neg = sec < 0; sec = Math.abs(Math.round(sec)); var h = Math.floor(sec / 3600), m = Math.floor(sec % 3600 / 60); return (neg ? '-' : '') + (h ? h + 'h ' : '') + String(m).padStart(h ? 2 : 1, '0') + 'm'; }
  function vStorage() {
    var d = S.shelf; if (!d) return '<div class="wrap"><p class="boot">Loading storage control…</p></div>';
    if (!d.dishes.length) return '<div class="wrap"><h2>Storage control</h2><p class="lbl">No dishes are under storage control yet. In the Back Office add Shelf-life dishes (Administration) and let this till sync.</p></div>';
    return '<div class="wrap"><div class="row"><h2 style="margin-bottom:12px">Storage control</h2><span><button class="btn sm" data-shelf="report">Report</button> <button class="btn sm pink" data-shelf="all">Write off all dishes</button></span></div>' +
      '<div style="display:grid;gap:10px;grid-template-columns:repeat(' + d.columns + ',minmax(0,1fr))">' + d.dishes.map(function (x) {
        var secs = x.seconds_left == null ? null : x.seconds_left - Math.round((Date.now() - S.shelfAt) / 1000);
        var bad = x.status === 'expired';
        return '<button class="card" data-dish="' + x.item_id + '" style="text-align:left;border:2px solid ' + (bad ? '#C62828' : (x.status === 'fresh' ? '#3FB37F' : '#334')) + ';background:' + (bad ? '#3a0f14' : '#0f2a22') + ';color:#fff">' +
          '<b style="font-size:1.1em">' + esc(x.name) + '</b><div class="lbl" style="font-size:1.4em;color:' + (bad ? '#ff8a96' : '#9be3bd') + '">' + (secs == null ? 'no batch' : left(secs)) + '</div>' +
          '<div>' + x.portions + ' ready' + (x.expired > 0 ? ' <span style="color:#ff8a96;font-weight:700">· ' + x.expired + ' expired</span>' : '') + '</div></button>';
      }).join('') + '</div></div>';
  }
  function dishAction(id) {
    var x = S.shelf.dishes.filter(function (d) { return d.item_id === id; })[0]; if (!x) return;
    var edit = x.last ? '<button class="btn" style="width:100%;margin-top:8px" data-a="edit">Correct last ' + (x.last.type === 'cook' ? 'cooking' : 'write-off') + ' (' + x.last.qty + ')</button>' : '';
    var m = document.createElement('div'); m.className = 'modal';
    m.innerHTML = '<div class="box"><h3>' + esc(x.full_name) + '</h3><p class="lbl">' + x.portions + ' ready' + (x.expired ? ', ' + x.expired + ' expired' : '') + '</p>' +
      '<button class="btn seal" style="width:100%;margin-top:8px" data-a="cook">Cook</button><button class="btn pink" style="width:100%;margin-top:8px" data-a="off">Write off</button>' + edit + '<button class="btn" style="width:100%;margin-top:8px" data-a="x">Close</button></div>';
    document.body.appendChild(m);
    m.addEventListener('click', function (e) {
      var a = e.target.closest('[data-a]'); if (!a && e.target !== m) return; m.remove(); a = a ? a.dataset.a : 'x';
      if (a === 'cook') form('Cook ' + x.name, '<label>How many dishes were cooked</label><input name="qty" type="number" step="any" min="0">', 'OK').then(function (v) { if (v && +v.qty > 0) act('shelf/cook', { item_id: id, qty: +v.qty }, 'Register cooking', function (r) { toast('Fresh until ' + hm(r.expires_at)); }); });
      if (a === 'off') form('Write off ' + x.name, '<label>How many dishes</label><input name="qty" type="number" step="any" min="0" value="' + (x.expired || '') + '"><label>Reason</label><input name="reason" value="Expired">', 'OK').then(function (v) { if (v && +v.qty > 0) act('shelf/writeoff', { item_id: id, qty: +v.qty, reason: v.reason }, 'Write off'); });
      if (a === 'edit') form('Correct ' + x.name, '<label>Correct number</label><input name="qty" type="number" step="any" min="0" value="' + x.last.qty + '">', 'OK').then(function (v) { if (v && v.qty !== '') act('shelf/edit', { event_id: x.last.event_id, qty: +v.qty }, 'Correct the number'); });
    });
  }
  function shelfReport() {
    var today = new Date().toISOString().slice(0, 10);
    form('Storage control report', '<label>From</label><input name="from" type="date" value="' + today + '"><label>To</label><input name="to" type="date" value="' + today + '">', 'Run').then(function (v) {
      if (!v) return;
      codePad('Open the report', function (code) { return j(API + 'shelf/report', { method: 'POST', body: { code: code, from: v.from, to: v.to } }).then(function (r) { if (r.ok) { S.shelfReport = r; return null; } return r.error || 'Not allowed.'; }); }).then(function (ok) { if (ok) { render(); showShelfReport(); } });
    });
  }
  function showShelfReport() {
    var r = S.shelfReport; if (!r) return;
    var T = { cook: 'Cooked', writeoff: 'Written off', writeoff_all: 'Written off (all)', sold_expired: 'Sold expired' };
    var m = document.createElement('div'); m.className = 'modal';
    m.innerHTML = '<div class="box" style="max-width:860px;max-height:85vh;overflow:auto"><h3>Storage control · ' + esc(r.from) + (r.to !== r.from ? ' – ' + esc(r.to) : '') + '</h3><p class="lbl">Cooked ' + r.totals.cooked + ' · written off ' + r.totals.written_off + ' · sold expired ' + r.totals.sold_expired + '</p><table><tr><th>Time</th><th>Event</th><th>Dish</th><th>Qty</th><th>By</th><th>Detail</th></tr>' +
      (r.events.map(function (e) { return '<tr><td>' + hm(e.at) + '</td><td>' + (T[e.type] || e.type) + '</td><td>' + esc(e.dish) + '</td><td>' + e.qty + '</td><td>' + esc(e.by || '') + '</td><td>' + (e.type === 'sold_expired' ? 'cooked ' + hm(e.cooked_at) + ', expired for ' + e.expired_for_min + ' min' : '') + '</td></tr>'; }).join('') || '<tr><td colspan="6" class="lbl">Nothing in this period.</td></tr>') + '</table>' +
      '<h3 style="margin-top:14px">Risky corrections</h3><table><tr><th>Dish</th><th>Prepared by</th><th>Was</th><th>Edited by</th><th>Now</th><th>Difference</th></tr>' +
      (r.risky.map(function (e) { return '<tr><td>' + esc(e.dish) + '</td><td>' + esc(e.prepared_by || '') + ' ' + hm(e.prepared_at) + '</td><td>' + e.old_qty + '</td><td>' + esc(e.edited_by || '') + ' ' + hm(e.edited_at) + '</td><td>' + e.new_qty + '</td><td>' + e.difference + '</td></tr>'; }).join('') || '<tr><td colspan="6" class="lbl">None.</td></tr>') + '</table><div class="row" style="margin-top:12px"><button class="btn" data-c="1">Close</button></div></div>';
    document.body.appendChild(m); m.addEventListener('click', function (e) { if (e.target === m || e.target.closest('[data-c]')) m.remove(); });
  }
  var VIEWS = { storage: vStorage, live: vLive, orders: vOrders, inventory: vInventory, reports: vReports, settings: vSettings };
  var TABS = [['live', 'Live'], ['orders', 'Orders'], ['inventory', 'Inventory'], ['storage', 'Storage'], ['reports', 'Reports'], ['settings', 'Settings']];

  /* a rebuild between a finger going down and coming up swallows the tap (the page re-renders every second), so wait until the finger is up */
  var down = false, again = false;
  document.addEventListener('pointerdown', function () { down = true; }, true);
  ['pointerup', 'pointercancel'].forEach(function (ev) { document.addEventListener(ev, function () { setTimeout(function () { down = false; if (again) { again = false; render(); } }, 60); }, true); });
  function render() {
    if (down) { again = true; return; }
    var load = S.live && S.live.board.kds.load;
    app.innerHTML = (S.error && S.tab === 'live' && S.live ? '<div class="offline">' + esc(S.error) + ' Showing the last known tickets.</div>' : '') +
      '<header class="top"><span class="brand">Mensa<i>OS</i> KDS</span><nav class="tabs">' + TABS.map(function (t) { return '<button data-tab="' + t[0] + '" class="' + (S.tab === t[0] ? 'on' : '') + '">' + t[1] + '</button>'; }).join('') + '</nav>' +
      (load ? '<span class="chip lv-' + load.level + '">' + esc(load.level) + ' load</span>' : '') + '<span class="chip">' + esc(window.KDS.screen) + '</span>' +
      (window.speechSynthesis ? (S.voiceOn ? '<button class="btn sm" data-mute="1">' + (S.mute ? 'Unmute voice' : 'Mute voice') + '</button>' : '<button class="btn sm seal" data-voice="1">Turn voice on</button>') : '') + '</header>' + VIEWS[S.tab]();
  }

  /* ---------- data ---------- */
  function refresh() {
    if (S.tab === 'live') return j(API + 'data/live?window=' + S.window).then(function (r) {
      if (!r.ok) { S.error = r.error || 'The POS cannot be reached.'; return render(); }
      S.error = null; S.live = r; S.offset = new Date(r.board.server_time).getTime() - Date.now(); alerts(r.board.tickets, r.board.kds.settings); render();
    });
    if (S.tab === 'inventory') return j(API + 'data/inventory').then(function (r) { if (r.ok) { S.inv = r; S.offset = new Date(r.server_time).getTime() - Date.now(); render(); } });
    if (S.tab === 'storage') return j(API + 'data/shelf').then(function (r) { if (r.ok) { S.shelf = r; S.shelfAt = Date.now(); S.offset = new Date(r.server_time).getTime() - Date.now(); if (!document.querySelector('.modal')) render(); } });
    if (S.tab === 'orders') return j(API + 'data/orders').then(function (r) { if (r.ok) { S.orders = r; render(); } });
    if (S.tab === 'settings') return j(API + 'data/settings').then(function (r) { if (r.ok) { var changed = JSON.stringify(r) !== JSON.stringify(S.settings); S.settings = r; if (changed && !typing()) render(); } });
    if (S.tab === 'reports' && S.unlock) return j(API + 'data/reports?days=14', { unlock: S.unlock.token }).then(function (r) { if (r.ok) { S.reports = r; } else if (r.code === 'LOCKED') { S.unlock = null; } if (!typing()) render(); });
    render();
  }

  /* ---------- clicks ---------- */
  /* a poll must never rebuild a page while a person is typing in it, or the keys they typed disappear */
  function typing() { var a = document.activeElement; return !!a && /^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName) && !!document.querySelector('.wrap') && document.querySelector('.wrap').contains(a); }
  function val(id) { var e = $('#' + id); return e ? e.value : ''; }
  app.addEventListener('click', function (e) {
    var t = e.target.closest('button'); if (!t) return;
    if (t.dataset.tab) { S.tab = t.dataset.tab; render(); refresh(); return; }
    if (t.dataset.kr === 'run') return krRun();
    if (t.dataset.kr === 'csv') return krCsv();
    if (t.dataset.shelf === 'report') return shelfReport();
    if (t.dataset.shelf === 'all') return act('shelf/writeoff', { all: true, reason: 'Written off' }, 'Write off all dishes', function () { toast('All dishes written off'); });
    if (t.dataset.dish) return dishAction(+t.dataset.dish);
    if (t.dataset.win) { S.window = +t.dataset.win; refresh(); return; }
    if (t.dataset.voice) { S.voiceOn = true; try { speechSynthesis.speak(new SpeechSynthesisUtterance('')); } catch (x) {} say('Voice alerts on.', 'low'); render(); return; }
    if (t.dataset.mute) { S.mute = !S.mute; if (S.mute && window.speechSynthesis) speechSynthesis.cancel(); render(); return; }
    if (t.dataset.do === 'prepare') return act('tickets/prepare', { id: +t.dataset.id }, 'Take this ticket');
    if (t.dataset.do === 'ready') return act('tickets/ready', { id: +t.dataset.id }, 'Mark ready');
    if (t.dataset.unlock) return codePad('Open reports', function (code) { return j(API + 'data/unlock', { method: 'POST', body: { code: code } }).then(function (r) { if (r.ok) { S.unlock = { token: r.token, by: r.by }; return null; } return r.error || 'Not allowed.'; }); }, 'Head chef code').then(function (ok) { ok && refresh(); });
    if (t.dataset.do === 'locked') { toast('Start the kitchen shift first.'); return; }
    if (t.dataset.shift === 'start') return act('shift/start', {}, 'Start the kitchen shift');
    if (t.dataset.shift === 'end') return act('shift/end', {}, 'End the kitchen shift');
    if (t.dataset.assign) return assignCode(+t.dataset.assign, t.dataset.name, t.dataset.role);
    if (t.dataset.make) return makeBatch();
    if (t.dataset.take) return takeBatch(+t.dataset.take, t.dataset.name, t.dataset.rem);
    if (t.dataset.temp) return logTemp(+t.dataset.temp, t.dataset.name);
    if (t.dataset.setcode) { var p = val('c-pin'), n = val('c-new'); return post('codes/own', { pin: p, new_code: n }).then(function (r) { toast(r.ok ? 'Your code is set.' : (r.error || 'Not done.')); }); }
    if (t.dataset.save) {
      var groups = Array.prototype.slice.call(document.querySelectorAll('[data-grp]'));
      var settings = { skt_sec: +val('f-skt') * 60, expo_buffer_sec: +val('f-buf'), wait_target_sec: +val('f-wait'), expiring_pct: +val('f-exp'), reason_required_from: val('f-rr'), bands: { early: +val('f-b1'), on_time: +val('f-b2'), late: +val('f-b3'), very_late: +val('f-b4') }, voice: { repeat_late_sec: +val('f-rep') }, kitchen_departments: val('f-kdep').split(',').map(function (x) { return x.trim(); }).filter(Boolean) };
      var codeFor = function (title, a, b) { return act(a, b, title); };
      return codePad('Save settings', function (code) {
        return post('settings', { code: code, settings: settings }).then(function (r) {
          if (!r.ok) return r.error || 'Not saved.';
          return groups.reduce(function (p, g) { return p.then(function () { var v = g.value === '' ? null : +g.value * 60; return post('standards', { code: code, entity: 'group', entity_id: +g.dataset.grp, value_sec: v }); }); }, Promise.resolve()).then(function () { return null; });
        });
      }, 'Manager code or POS PIN').then(function (ok) { if (ok) { toast('Saved'); refresh(); } });
    }
  });
  function form(title, fields, okText) {
    return new Promise(function (resolve) {
      var m = document.createElement('div'); m.className = 'modal';
      m.innerHTML = '<div class="box"><h3>' + esc(title) + '</h3>' + fields + '<div class="row" style="margin-top:14px"><button class="btn" data-c="1">Cancel</button><button class="btn seal" data-o="1">' + esc(okText || 'Continue') + '</button></div></div>';
      document.body.appendChild(m);
      m.addEventListener('click', function (e) { if (e.target.closest('[data-c]')) { m.remove(); resolve(null); } else if (e.target.closest('[data-o]')) { var out = {}; m.querySelectorAll('[name]').forEach(function (i) { out[i.name] = i.value; }); m.remove(); resolve(out); } });
    });
  }
  function makeBatch() {
    var items = (S.inv && S.inv.prep_items) || [];
    if (!items.length) return toast('No prep items are set up yet.');
    form('Make a batch', '<label>What</label><select name="prep_item_id">' + items.map(function (i) { return '<option value="' + i.id + '">' + esc(i.name) + ' (' + i.unit + ', fresh for ' + dur(i.shelf_life_min * 60) + ')</option>'; }).join('') + '</select><label>Quantity made</label><input name="qty" type="number" step="0.001" min="0.001" value="' + items[0].batch_qty + '"><label>Note</label><input name="note" maxlength="200">', 'Next: enter code').then(function (v) {
      if (!v) return; act('batches', { prep_item_id: +v.prep_item_id, qty: +v.qty, note: v.note }, 'Make a batch', function (r) { toast('Batch ' + r.batch_no + ' · label it with the expiry'); });
    });
  }
  function takeBatch(id, name, rem) {
    form(name, '<label>Quantity</label><input name="qty" type="number" step="0.001" max="' + rem + '" value="' + rem + '"><label>What happened</label><select name="type"><option value="used">Used</option><option value="wasted">Write off</option></select><label>Reason</label><input name="reason" maxlength="60" placeholder="service, overproduction, remake, trim…">', 'Next: enter code').then(function (v) {
      if (v) act('batches/take', { id: id, qty: +v.qty, type: v.type, reason: v.reason }, 'Needs the inventory right');
    });
  }
  function logTemp(id, name) {
    form(name, '<label>Temperature (°C)</label><input name="temp_c" type="number" step="0.1">', 'Next: enter code').then(function (v) {
      if (v && v.temp_c !== '') act('storages/temperature', { id: id, temp_c: +v.temp_c }, 'Log temperature', function (r) { if (r.in_range === false) toast('Out of range. A manager is alerted.'); });
    });
  }

  /* ---------- go ---------- */
  render(); refresh();
  setInterval(function () { refresh(); }, Math.max(2, window.KDS.poll || 4) * 1000);
  setInterval(function () { if (((S.tab === 'live' && S.live) || (S.tab === 'storage' && S.shelf)) && !document.querySelector('.modal')) render(); }, 1000);
})();
