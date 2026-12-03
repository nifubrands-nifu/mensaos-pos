'use strict';
// Runs on plain Node (no Electron): a fake "PHP" echoes the headers it receives; the gateway sits in front.
// Needs the openssl command to make a throw-away certificate.
const test = require('node:test');
const assert = require('node:assert');
const http = require('http');
const https = require('https');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');
const gateway = require('../src/gateway');

function cert() {
  const d = fs.mkdtempSync(path.join(os.tmpdir(), 'gw'));
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', d + '/k.pem', '-out', d + '/c.pem', '-days', '2', '-subj', '/CN=127.0.0.1', '-addext', 'subjectAltName=IP:127.0.0.1'], { stdio: 'ignore' });
  return { key: fs.readFileSync(d + '/k.pem'), cert: fs.readFileSync(d + '/c.pem') };
}
const get = (opts) => new Promise((resolve, reject) => { const m = opts.port === 18443 ? https : http; m.get({ host: '127.0.0.1', rejectUnauthorized: false, agent: false, ...opts }, (r) => { let b = ''; r.on('data', (c) => (b += c)); r.on('end', () => resolve({ status: r.statusCode, headers: r.headers, body: b })); }).on('error', reject); });

test('gateway tells PHP the real caller, discards a forged header, serves the CA over http', async () => {
  let seen;
  const php = http.createServer((req, res) => { seen = req.headers; res.setHeader('content-type', 'application/json'); res.end(JSON.stringify({ ok: true, path: req.url })); });
  await new Promise((r) => php.listen(0, '127.0.0.1', r));
  const gw = await gateway.start({ phpPort: php.address().port, tls: cert(), httpsPort: 18443, httpPort: 18080, caPem: 'CA-PEM-TEXT', host: '127.0.0.1' });
  try {
    const r = await get({ port: 18443, path: '/api/hub/ping?x=1', headers: { 'X-Hub-Client-Ip': '127.0.0.1', 'X-Forwarded-For': '9.9.9.9', 'X-Device-Token': 'dv_abc' } });
    assert.strictEqual(r.status, 200);
    assert.strictEqual(JSON.parse(r.body).path, '/api/hub/ping?x=1');
    assert.strictEqual(seen['x-hub-client-ip'], '127.0.0.1');          // set by the gateway from the socket (here the test client is local)
    assert.strictEqual(seen['x-forwarded-for'], undefined);
    assert.strictEqual(seen['x-device-token'], 'dv_abc');              // the device token passes through untouched
    assert.strictEqual(seen['x-forwarded-proto'], 'https');
    const ca = await get({ port: 18080, path: '/ca.crt' });
    assert.strictEqual(ca.body, 'CA-PEM-TEXT');
    assert.match(ca.headers['content-type'], /x509-ca-cert/);
    const red = await get({ port: 18080, path: '/pair?code=ABC', headers: { host: '192.168.1.20:8080' } });
    assert.strictEqual(red.status, 302);
    assert.strictEqual(red.headers.location, 'https://192.168.1.20:18443/pair?code=ABC');
    // only the CA is served over plain http; the API is not
    const api = await get({ port: 18080, path: '/api/catalog/menu' });
    assert.strictEqual(api.status, 302);
  } finally { await gw.close(); php.close(); }
});

test('gateway answers 502 JSON when PHP is down', async () => {
  const gw = await gateway.start({ phpPort: 1, tls: cert(), httpsPort: 18443, httpPort: 18080, caPem: 'x', host: '127.0.0.1' });
  try {
    const r = await get({ port: 18443, path: '/api/x' });
    assert.strictEqual(r.status, 502);
    assert.strictEqual(JSON.parse(r.body).code, 'HUB_DOWN');
  } finally { await gw.close(); }
});
