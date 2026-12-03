'use strict';
const test = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const crypto = require('crypto');
const replica = require('../src/replica');

const tmp = () => fs.mkdtempSync(path.join(os.tmpdir(), 'rep'));
const sha = (b) => crypto.createHash('sha256').update(b).digest('hex');

function fake(db, { claimed } = {}) {
  const calls = [];
  const request = async (m, p, o) => {
    calls.push(m + ' ' + p);
    if (p.endsWith('/manifest')) return { status: 200, json: { ok: true, epoch: 1, bytes: db.length, generated_at: 'now', last_event_id: 7, terminal: 'FRONT-1' } };
    if (p.endsWith('/pki')) return { status: 200, json: { ok: true, ca: { cert: 'CERT', key: 'KEY' } } };
    if (p.endsWith('/register')) return { status: 200, json: { ok: true, sent: o.json.url } };
    return { status: 404 };
  };
  const download = async (p, to) => { fs.writeFileSync(to, db); return { status: 200, headers: { 'x-replica-sha256': claimed || sha(db) } }; };
  return { request, download, calls };
}

test('copies the database, verifies it, keeps the CA and tells the main till where it is', async () => {
  const dir = tmp(); const f = fake(Buffer.from('SQLITE-DATA'));
  const r = replica.create({ dir, request: f.request, download: f.download, myUrl: 'https://192.168.1.21:8443' });
  assert.deepStrictEqual(await r.once(), { changed: true });
  assert.strictEqual(fs.readFileSync(path.join(dir, 'pos.sqlite'), 'utf8'), 'SQLITE-DATA');
  assert.strictEqual(JSON.parse(fs.readFileSync(path.join(dir, 'pki.json'))).key, 'KEY');
  assert.ok(f.calls.includes('POST /api/hub/replica/register'));
  const s = r.status();
  assert.strictEqual(s.have, true); assert.strictEqual(s.epoch, 1); assert.strictEqual(s.hasPki, true);
  // an unchanged copy is not replaced
  assert.deepStrictEqual(await r.once(), { changed: false });
});

test('a damaged download is thrown away and the previous good copy stays', async () => {
  const dir = tmp();
  const good = fake(Buffer.from('GOOD'));
  await replica.create({ dir, request: good.request, download: good.download }).once();
  const bad = fake(Buffer.from('CORRUPT'), { claimed: sha(Buffer.from('SOMETHING-ELSE')) });
  await assert.rejects(replica.create({ dir, request: bad.request, download: bad.download }).once(), /damaged/);
  assert.strictEqual(fs.readFileSync(path.join(dir, 'pos.sqlite'), 'utf8'), 'GOOD');
  assert.strictEqual(fs.existsSync(path.join(dir, 'pos.sqlite.part')), false);
});

test('a refusal from the main till is reported, not swallowed', async () => {
  const dir = tmp();
  const r = replica.create({ dir, request: async () => ({ status: 403, json: { ok: false } }), download: async () => ({ status: 403, headers: {} }) });
  await assert.rejects(r.once(), /refused/);
});

test('takeover installs the copy and the CA, keeps the old database, drops the old server certificate', async () => {
  const dir = tmp(); const f = fake(Buffer.from('REPLICA'));
  const r = replica.create({ dir, request: f.request, download: f.download });
  await r.once();
  const home = tmp(); const dbFile = path.join(home, 'pos.sqlite'); const pkiDir = path.join(home, 'pki');
  fs.writeFileSync(dbFile, 'OLD-LOCAL'); fs.writeFileSync(dbFile + '-wal', 'x'); fs.mkdirSync(pkiDir); fs.writeFileSync(path.join(pkiDir, 'server.json'), 'old');
  const out = r.installInto({ dbFile, pkiDir });
  assert.strictEqual(fs.readFileSync(dbFile, 'utf8'), 'REPLICA');
  assert.strictEqual(fs.readFileSync(out.before, 'utf8'), 'OLD-LOCAL');
  assert.strictEqual(fs.existsSync(dbFile + '-wal'), false);
  assert.strictEqual(JSON.parse(fs.readFileSync(path.join(pkiDir, 'ca.json'))).cert, 'CERT');
  assert.strictEqual(fs.existsSync(path.join(pkiDir, 'server.json')), false);
  assert.throws(() => replica.create({ dir: tmp(), request: f.request, download: f.download }).installInto({ dbFile, pkiDir }), /no copy/);
});
