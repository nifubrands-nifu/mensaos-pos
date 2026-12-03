'use strict';
// A stand-in for the till's API v1, just enough to drive the waiter app in a real browser. Shares no code with the app.
const http = require('http');
const fs = require('fs');
const path = require('path');
const PUBLIC = path.join(__dirname, '..', '..', 'public');
const mime = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.png': 'image/png', '.webmanifest': 'application/manifest+json' };

function start(port = 0) {
  const st = { revision: 1, items: [], fired: false, payments: [], seen: [], conflictOnce: false, nextLine: 1, notes: [{ id: 1, kind: 'item.ready', title: 'Chips is ready', body: 'Table T1', data: { order_id: 1 }, read: false, at: new Date().toISOString() }] };
  const order = () => ({
    id: 1, status: 'open', revision: st.revision, guest_count: st.guests || 2, table: { id: 1, label: 'T1' }, tab_name: null, can_edit: true, permissions: { take_payment: true },
    items: st.items.map((i) => ({ id: i.line, name: i.name, qty: i.qty, state: st.fired ? 'queued' : 'new', line_total: (i.qty * 150).toFixed(2), modifiers: [], is_comment: false })),
    totals: { subtotal: (st.items.reduce((a, i) => a + i.qty * 150, 0)).toFixed(2), discount: '0.00', tax: '0.00', total: (st.items.reduce((a, i) => a + i.qty * 150, 0)).toFixed(2) },
    payment: (() => { const t = st.items.reduce((a, i) => a + i.qty * 150, 0), p = st.payments.reduce((a, x) => a + x.amount, 0); return { total: t.toFixed(2), paid: p.toFixed(2), balance: Math.max(0, t - p).toFixed(2), payments: st.payments.map((x) => ({ label: 'Cash', method: 'cash', status: 'succeeded', amount: x.amount.toFixed(2) })) }; })(),
  });
  const json = (res, code, o) => { res.writeHead(code, { 'content-type': 'application/json' }); res.end(JSON.stringify(o)); };
  const srv = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x'); let body = '';
    req.on('data', (c) => (body += c)); req.on('end', () => {
      const b = body ? JSON.parse(body) : {}; const p = u.pathname;
      if (!p.startsWith('/api')) {
        let f = p === '/waiter/' ? '/waiter/index.html' : p; const file = path.join(PUBLIC, f);
        if (!file.startsWith(PUBLIC) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) { res.writeHead(404); return res.end(); }
        res.writeHead(200, { 'content-type': mime[path.extname(file)] || 'application/octet-stream' }); return res.end(fs.readFileSync(file));
      }
      st.seen.push(req.method + ' ' + p);
      if (p === '/api/theme') return json(res, 200, { ok: true, css: {}, preset: 'classic', version: 1 });
      if (p === '/api/v1/auth/login') return b.pin === '2345' ? json(res, 200, { ok: true, token: 'pt_test', staff: { id: 2, name: 'James', role: 'server' }, permissions: [] }) : json(res, 401, { ok: false, error: 'Incorrect PIN.' });
      if (req.headers.authorization !== 'Bearer pt_test') return json(res, 401, { ok: false, code: 'TOKEN_INVALID', error: 'Please sign in again.' });
      if (p === '/api/v1/tables/floorplan') return json(res, 200, { ok: true, sections: [{ id: 1, name: 'Main', tables: [{ id: 1, label: 'T1', seats: 4, order: st.items.length || st.opened ? { id: 1, waiter: 'James', item_count: st.items.length, minutes_open: 3, subtotal: 0, issues: [] } : null }, { id: 2, label: 'T2', seats: 2, order: null }] }] });
      if (p === '/api/v1/orders/open') { st.opened = true; st.guests = b.guest_count; return json(res, 200, { ok: true, order_id: 1, revision: st.revision }); }
      if (p === '/api/v1/orders/1' && req.method === 'GET') return json(res, 200, { ok: true, order: order() });
      if (p === '/api/v1/catalog/menu') return json(res, 200, { ok: true, tree: [{ type: 'category', id: 7, name: 'Mains', color: '#2e7d32', light: false, children: [{ type: 'item', id: 11, name: 'Chips', price: '150.00', sizes: [], modifier_groups: [], image: null }] }, { type: 'item', id: 12, name: 'Soda', price: '150.00', sizes: [], modifier_groups: [] }] });
      if (p === '/api/v1/orders/1/items' && req.method === 'POST') {
        if (st.conflictOnce) { st.conflictOnce = false; st.revision++; return json(res, 409, { ok: false, code: 'REVISION_CONFLICT', error: 'changed', order: order() }); }
        if (b.revision !== st.revision) return json(res, 409, { ok: false, code: 'REVISION_CONFLICT', error: 'changed', order: order() });
        const key = req.headers['idempotency-key']; st.keys = st.keys || {};
        if (st.keys[key]) return json(res, 200, { ok: true, order: order() });
        st.keys[key] = 1; const ex = st.items.find((i) => i.id === b.item_id);
        ex ? ex.qty++ : st.items.push({ line: st.nextLine++, id: b.item_id, name: b.item_id === 11 ? 'Chips' : 'Soda', qty: 1 }); st.revision++; return json(res, 200, { ok: true, order: order() });
      }
      if (p === '/api/v1/orders/1/fire') { if (b.revision !== st.revision) return json(res, 409, { ok: false, code: 'REVISION_CONFLICT', order: order() }); st.fired = true; st.revision++; return json(res, 200, { ok: true, order: order() }); }
      if (p === '/api/v1/orders/1/payments' && req.method === 'GET') return json(res, 200, { ok: true, tenders: [{ plugin_id: 'cash', label: 'Cash', fields: [{ key: 'tendered', label: 'Cash given', type: 'number' }] }] });
      if (p === '/api/v1/orders/1/payments' && req.method === 'POST') { st.payments.push({ amount: +b.amount, fields: b.fields, key: req.headers['idempotency-key'] }); st.revision++; return json(res, 200, { ok: true, payment: { status: 'succeeded' }, order: order() }); }
      if (p === '/api/v1/notifications') return json(res, 200, { ok: true, notifications: st.notes, unread: st.notes.filter((n) => !n.read).length });
      if (p === '/api/v1/notifications/read') { st.notes.forEach((n) => (n.read = true)); return json(res, 200, { ok: true }); }
      if (p === '/api/v1/auth/logout') return json(res, 200, { ok: true });
      json(res, 404, { ok: false, error: 'no ' + p });
    });
  });
  return new Promise((resolve) => srv.listen(port, '127.0.0.1', () => resolve({ port: srv.address().port, st, close: () => new Promise((r) => srv.close(r)) })));
}
module.exports = { start };
