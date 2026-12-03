'use strict';
// The backup till's copier. Every few minutes it asks the main till for a manifest and, when the copy changed, downloads
// the snapshot, checks its sha256, and keeps it as replica/pos.sqlite. Nothing is ever half-written: it downloads to a
// temporary name and renames. All network access goes through `request` so the logic runs (and is tested) on plain Node.
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

function sha256File(file) {
  return new Promise((resolve, reject) => {
    const h = crypto.createHash('sha256');
    fs.createReadStream(file).on('data', (d) => h.update(d)).on('end', () => resolve(h.digest('hex'))).on('error', reject);
  });
}

/**
 * request(method, path, {json?}) -> Promise<{status, headers, json?}>            (JSON calls)
 * download(path, toFile)         -> Promise<{status, headers}>                    (streams the snapshot)
 */
function create({ dir, request, download, myUrl, log = () => {} }) {
  fs.mkdirSync(dir, { recursive: true });
  const stateFile = path.join(dir, 'replica.json');
  const readState = () => { try { return JSON.parse(fs.readFileSync(stateFile, 'utf8')); } catch (e) { return {}; } };
  const writeState = (s) => fs.writeFileSync(stateFile, JSON.stringify(s, null, 2));

  async function once() {
    const st = readState();
    const m = await request('GET', '/api/hub/replica/manifest');
    if (m.status !== 200 || !m.json || !m.json.ok) throw new Error('The main till refused the copy (' + m.status + ').');
    if (myUrl) { try { await request('POST', '/api/hub/replica/register', { json: { url: myUrl } }); } catch (e) { /* retried next time */ } }

    const tmp = path.join(dir, 'pos.sqlite.part');
    const dl = await download('/api/hub/replica/snapshot', tmp);
    if (dl.status !== 200) { fs.rmSync(tmp, { force: true }); throw new Error('The copy could not be downloaded (' + dl.status + ').'); }
    const got = await sha256File(tmp);
    const claimed = dl.headers['x-replica-sha256'];
    if (!claimed || got !== claimed) { fs.rmSync(tmp, { force: true }); throw new Error('The copy was damaged in transit and was thrown away.'); }
    if (st.sha256 === got) { fs.rmSync(tmp, { force: true }); writeState({ ...st, checkedAt: new Date().toISOString(), epoch: m.json.epoch }); return { changed: false }; }
    fs.renameSync(tmp, path.join(dir, 'pos.sqlite'));                     // atomic: the old copy stays until the new one is complete

    // The certificate authority travels with the copy so that, after a takeover, phones and tills still trust this machine.
    const pki = await request('GET', '/api/hub/replica/pki');
    if (pki.status === 200 && pki.json && pki.json.ca) fs.writeFileSync(path.join(dir, 'pki.json'), JSON.stringify(pki.json.ca), { mode: 0o600 });

    writeState({ sha256: got, epoch: m.json.epoch, bytes: m.json.bytes, generatedAt: m.json.generated_at, lastEventId: m.json.last_event_id, copiedAt: new Date().toISOString(), checkedAt: new Date().toISOString(), terminal: m.json.terminal });
    log('Copied the main till (' + m.json.bytes + ' bytes).');
    return { changed: true };
  }

  function start(everyMs = 5 * 60 * 1000, onResult = () => {}) {
    let stopped = false; let timer;
    const tick = async () => {
      try { onResult(null, await once()); } catch (e) { onResult(e); }
      if (!stopped) timer = setTimeout(tick, everyMs);
    };
    tick();
    return () => { stopped = true; clearTimeout(timer); };
  }

  /** What the menu shows: how fresh is the copy, and can we promote? */
  function status() {
    const s = readState();
    const have = fs.existsSync(path.join(dir, 'pos.sqlite'));
    const ageMin = s.copiedAt ? Math.round((Date.now() - new Date(s.copiedAt).getTime()) / 60000) : null;
    return { have, ageMin, epoch: s.epoch || null, bytes: s.bytes || null, hasPki: fs.existsSync(path.join(dir, 'pki.json')), checkedAt: s.checkedAt || null };
  }

  /** Puts the copy in place of this machine's database and makes the CA this machine's own. Returns where the old database went. */
  function installInto({ dbFile, pkiDir }) {
    const copy = path.join(dir, 'pos.sqlite');
    if (!fs.existsSync(copy)) throw new Error('There is no copy of the main till on this computer yet.');
    const before = dbFile + '.before-takeover-' + Date.now();
    if (fs.existsSync(dbFile)) fs.copyFileSync(dbFile, before);
    for (const ext of ['-wal', '-shm']) fs.rmSync(dbFile + ext, { force: true });
    fs.copyFileSync(copy, dbFile);
    const pki = path.join(dir, 'pki.json');
    if (fs.existsSync(pki)) { fs.mkdirSync(pkiDir, { recursive: true }); fs.copyFileSync(pki, path.join(pkiDir, 'ca.json')); fs.rmSync(path.join(pkiDir, 'server.json'), { force: true }); }   // a new server certificate for this machine's addresses, same CA
    return { before, withPki: fs.existsSync(pki) };
  }

  return { once, start, status, installInto, readState };
}

module.exports = { create, sha256File };
