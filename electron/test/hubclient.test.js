'use strict';
// Real TLS: a stand-in main till behind the gateway, a client pinned to the CA, a replica copy through both.
const test = require('node:test');
const assert = require('node:assert');
const http = require('http');
const fs = require('fs');
const os = require('os');
const path = require('path');
const crypto = require('crypto');
const { execFileSync } = require('child_process');
const gateway = require('../src/gateway');
const hubclient = require('../src/hubclient');
const replica = require('../src/replica');

function pki() {
  const d = fs.mkdtempSync(path.join(os.tmpdir(), 'hc'));
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', d + '/k.pem', '-out', d + '/c.pem', '-days', '2', '-subj', '/CN=127.0.0.1', '-addext', 'subjectAltName=IP:127.0.0.1'], { stdio: 'ignore' });
  return { key: fs.readFileSync(d + '/k.pem'), cert: fs.readFileSync(d + '/c.pem') };
}

test('a backup till copies the database through the HTTPS gateway with a pinned CA and its device token', async () => {
  const db = Buffer.from('THE-RESTAURANT-DATABASE'); const sha = crypto.createHash('sha256').update(db).digest('hex');
  const seen = [];
  const php = http.createServer((req, res) => {
    seen.push({ url: req.url, token: req.headers['x-device-token'], ip: req.headers['x-hub-client-ip'] });
    if (req.headers['x-device-token'] !== 'dv_backup') { res.writeHead(401, { 'content-type': 'application/json' }); return res.end('{"ok":false}'); }
    if (req.url.endsWith('/manifest')) { res.setHeader('content-type', 'application/json'); return res.end(JSON.stringify({ ok: true, epoch: 3, bytes: db.length, generated_at: 'x', last_event_id: 1, terminal: 'T' })); }
    if (req.url.endsWith('/snapshot')) { res.writeHead(200, { 'x-replica-sha256': sha, 'content-type': 'application/octet-stream' }); return res.end(db); }
    res.setHeader('content-type', 'application/json'); res.end('{"ok":true,"ca":{"cert":"C","key":"K"}}');
  });
  await new Promise((r) => php.listen(0, '127.0.0.1', r));
  const tls = pki();
  const gw = await gateway.start({ phpPort: php.address().port, tls, httpsPort: 18444, httpPort: 18081, caPem: tls.cert.toString(), host: '127.0.0.1' });
  try {
    const c = hubclient.make({ base: 'https://127.0.0.1:18444', caPem: tls.cert, token: 'dv_backup' });
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'hcrep'));
    const r = replica.create({ dir, request: c.request, download: c.download });
    assert.deepStrictEqual(await r.once(), { changed: true });
    assert.strictEqual(fs.readFileSync(path.join(dir, 'pos.sqlite'), 'utf8'), 'THE-RESTAURANT-DATABASE');
    assert.strictEqual(r.status().epoch, 3);
    assert.ok(seen.every((s) => s.token === 'dv_backup' && s.ip === '127.0.0.1'));
    // a client that does not hold the pinned CA is refused by TLS itself
    const other = hubclient.make({ base: 'https://127.0.0.1:18444', caPem: pki().cert, token: 'dv_backup' });
    await assert.rejects(other.request('GET', '/api/hub/ping'));
    // a wrong token reaches PHP and is refused there
    const bad = hubclient.make({ base: 'https://127.0.0.1:18444', caPem: tls.cert, token: 'dv_nope' });
    assert.strictEqual((await bad.request('GET', '/api/hub/replica/manifest')).status, 401);
  } finally { await gw.close(); php.close(); }
});
