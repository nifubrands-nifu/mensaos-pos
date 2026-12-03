/* Control and change attendance (the manager panel of the clock station). The PIN goes with every call; the server checks each right. */
(function () {
  'use strict';
  var box, pin, done, state = { date: '', att: 'all', pos: '', data: null };
  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function hm(m) { return Math.floor(m / 60) + 'h ' + String(m % 60).padStart(2, '0') + 'm'; }
  function t(iso) { return iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '–'; }
  function post(path, body) {
    body = body || {}; body.pin = pin;
    return fetch('/api/attendance/control/' + path, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { j.http = r.status; return j; }); })
      .catch(function () { return { ok: false, error: 'Cannot reach the main till.' }; });
  }
  function msg(text, err) { var m = box.querySelector('.msg'); if (m) { m.textContent = text || ''; m.className = 'msg' + (err ? ' err' : ''); m.hidden = !text; } }
  function local(iso) { var d = new Date(iso); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 16); }

  function load() {
    post('day', { date: state.date, attendance: state.att, position: state.pos || null }).then(function (j) {
      if (!j.ok) { draw(null); msg(j.error || 'Cannot open attendance.', true); return; }
      state.data = j; state.date = j.date; draw(j);
    });
  }
  function draw(j) {
    var h = '<div class="bar"><h2>Attendance</h2><button data-x="prev">‹</button><input type="date" data-x="date" value="' + esc(state.date) + '"><button data-x="next">›</button>' +
      ['all', 'open', 'closed'].map(function (k) { return '<button data-x="att" data-v="' + k + '" class="' + (state.att === k ? 'on' : '') + '">' + { all: 'All', open: 'Open', closed: 'Closed' }[k] + '</button>'; }).join('') +
      (j ? '<select data-x="pos"><option value="">All positions</option>' + j.positions.map(function (p) { return '<option ' + (state.pos === p ? 'selected' : '') + '>' + esc(p) + '</option>'; }).join('') + '</select>' : '') +
      (j && j.can.force ? '<button data-x="add">Add attendance</button>' : '') + (j && j.can.report ? '<button data-x="report">Report</button>' : '') + '<button data-x="close" class="p">Close</button></div><div class="msg" hidden></div>';
    if (j) {
      h += '<table><tr><th>Employee</th><th>Actual</th><th>Accepted</th><th>Credited</th><th>Schedule</th><th>Note</th><th></th></tr>';
      h += j.rows.map(function (r) {
        var cls = r.open ? 'opn' : (r.problem ? 'prb' : (r.accepted ? 'acc' : ''));
        var act = r.attendances.map(function (a) { return '<div>' + t(a.in) + (a.beyond_day ? '*' : '') + ' – ' + (a.out ? t(a.out) : '—') + (a.manual ? ' <small>manual</small>' : '') + '</div>'; }).join('') || '<small>No attendance</small>';
        var acc = r.attendances.map(function (a) { return '<div>' + (a.rule ? (a.rule === 'none' ? 'Not accepted' : t(a.accepted_in) + ' – ' + t(a.accepted_out)) : '<small>Not accepted yet</small>') + '</div>'; }).join('');
        var btn = r.attendances.map(function (a) {
          var b = '';
          if (j.can.edit && !a.open) b += '<button data-x="acc" data-id="' + a.id + '">Accept</button><button data-x="edit" data-id="' + a.id + '">Edit</button><button data-x="del" data-id="' + a.id + '">Delete</button>';
          if (j.can.edit && a.open) b += '<button data-x="edit" data-id="' + a.id + '">Edit</button>';
          return b ? '<div>' + b + '</div>' : '';
        }).join('') + (r.open && j.can.force ? '<div><button data-x="force" data-staff="' + r.staff_id + '">Close open attendance</button></div>' : '');
        return '<tr class="' + cls + '"><td><b>' + esc(r.name) + '</b><br><small>' + esc(r.position || '') + ' · ' + hm(r.worked_minutes) + '</small></td><td>' + act + '</td><td>' + acc + '</td><td>' + (r.credited_minutes ? hm(r.credited_minutes) : '–') + '</td><td>' +
          (r.schedule.map(function (s) { return s.in + ' – ' + s.out; }).join('<br>') || '<small>No scheduled shifts</small>') + '</td><td class="prb">' + esc(r.notes.join(', ')) + '</td><td>' + btn + '</td></tr>';
      }).join('') || '<tr><td colspan="7"><small>No attendance on this day.</small></td></tr>';
      h += '</table>';
    }
    box.innerHTML = h + '<div id="mgrx"></div>';
  }
  function ask(title, fields, ok) {
    var d = document.createElement('dialog');
    d.innerHTML = '<h3>' + esc(title) + '</h3>' + fields.map(function (f) { return '<label>' + esc(f.l) + '</label>' + (f.select ? '<select name="' + f.n + '">' + f.select.map(function (o) { return '<option value="' + esc(o[0]) + '">' + esc(o[1]) + '</option>'; }).join('') + '</select>' : '<input name="' + f.n + '" type="' + (f.type || 'text') + '" value="' + esc(f.v || '') + '">'); }).join('') + '<p><button data-d="ok" class="p">OK</button> <button data-d="no">Cancel</button></p>';
    box.appendChild(d); d.showModal();
    d.onclick = function (e) { var k = e.target.getAttribute('data-d'); if (!k) return; if (k === 'ok') { var v = {}; fields.forEach(function (f) { v[f.n] = d.querySelector('[name=' + f.n + ']').value; }); d.close(); d.remove(); ok(v); } else { d.close(); d.remove(); } };
  }
  function result(p, okText) { p.then(function (j) { if (j.ok) { msg(okText); load(); } else if (j.code === 'FORBIDDEN' && j.required && j.required[0] === 'ATTENDANCE_FORCE') { msg(j.error, true); } else msg(j.error || (j.errors && Object.values(j.errors)[0][0]) || 'That did not work.', true); }); }

  function onClick(e) {
    var x = e.target.getAttribute('data-x'); if (!x) return;
    var id = +e.target.getAttribute('data-id'), staff = +e.target.getAttribute('data-staff');
    var shift = function (n) { var d = new Date(state.date + 'T12:00:00'); d.setDate(d.getDate() + n); state.date = d.toISOString().slice(0, 10); load(); };
    if (x === 'close') { box.hidden = true; box.innerHTML = ''; done && done(); }
    else if (x === 'prev') shift(-1); else if (x === 'next') shift(1);
    else if (x === 'att') { state.att = e.target.getAttribute('data-v'); load(); }
    else if (x === 'acc') ask('Accept attendance', [{ n: 'rule', l: 'Acceptance rule', select: [['schedule', 'On schedule'], ['time', 'By time'], ['none', 'Do not accept']] }], function (v) { result(post('accept', { session_id: id, rule: v.rule }), 'Accepted.'); });
    else if (x === 'edit') { var a = null; state.data.rows.forEach(function (r) { r.attendances.forEach(function (s) { if (s.id === id) a = s; }); });
      ask('Edit attendance', [{ n: 'start', l: 'Clock-in', type: 'datetime-local', v: local(a.in) }, { n: 'end', l: 'Clock-out', type: 'datetime-local', v: a.out ? local(a.out) : '' }, { n: 'reason', l: 'Reason' }], function (v) { result(post('edit', { session_id: id, start: v.start, end: v.end || null, reason: v.reason }), 'Changed.'); }); }
    else if (x === 'del') ask('Delete attendance', [{ n: 'reason', l: 'Reason' }], function (v) { result(post('delete', { session_id: id, reason: v.reason }), 'Deleted.'); });
    else if (x === 'force') { if (window.confirm('Close this open attendance now?')) result(post('force', { staff_id: staff }), 'Clocked out.'); }
    else if (x === 'add') ask('Add attendance', [{ n: 'staff_id', l: 'Employee', select: state.data.rows.map(function (r) { return [r.staff_id, r.name]; }) }, { n: 'start', l: 'Start', type: 'datetime-local', v: state.date + 'T09:00' }, { n: 'end', l: 'End', type: 'datetime-local', v: state.date + 'T17:00' }, { n: 'comment', l: 'Comment' }], function (v) { result(post('add', { staff_id: +v.staff_id, start: v.start, end: v.end, comment: v.comment }), 'Added.'); });
    else if (x === 'report') post('report', { from: state.date, to: state.date, unclosed: true }).then(function (j) {
      if (!j.ok) return msg(j.error || 'Cannot run the report.', true);
      var w = window.open('', '_blank'); if (!w) return msg('Allow pop-ups to print the report.', true);
      w.document.write('<title>Employee attendance</title><body style="font-family:sans-serif"><h2>Employee attendance ' + esc(j.from) + (j.to !== j.from ? ' – ' + esc(j.to) : '') + '</h2><table border=1 cellpadding=6 style="border-collapse:collapse"><tr><th>Employee</th><th>Date</th><th>In</th><th>Out</th><th>Worked</th><th>Credited</th><th>Rule</th><th>Comment</th></tr>' +
        j.rows.map(function (r) { return '<tr><td>' + esc(r.name) + '</td><td>' + r.date + '</td><td>' + r.in + '</td><td>' + (r.out || '—') + '</td><td>' + hm(r.worked_min) + '</td><td>' + (r.credited_min == null ? '' : hm(r.credited_min)) + '</td><td>' + esc(r.rule || '') + '</td><td>' + esc(r.comment || '') + '</td></tr>'; }).join('') +
        '<tr><th colspan=4>Total</th><th>' + hm(j.total_worked_min) + '</th><th>' + hm(j.total_credited_min) + '</th><td colspan=2></td></tr></table><p>* clock time outside the period</p>');
      w.document.close();
    });
  }
  function onChange(e) { var x = e.target.getAttribute('data-x'); if (x === 'date') { state.date = e.target.value; load(); } else if (x === 'pos') { state.pos = e.target.value; load(); } }

  window.ClockManage = { open: function (p, cb) {
    box = document.getElementById('mgr'); pin = p; done = cb; state.date = new Date().toISOString().slice(0, 10); state.att = 'all'; state.pos = '';
    box.hidden = false; box.onclick = onClick; box.onchange = onChange; box.innerHTML = '<div class="msg">Loading…</div>'; load();
  } };
})();
