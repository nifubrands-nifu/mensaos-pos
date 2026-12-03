'use strict';
const { app, BrowserWindow, Menu, ipcMain, dialog, session, shell, screen } = require('electron');
const path = require('path');
const fs = require('fs');
const os = require('os');
const crypto = require('crypto');
const http = require('http');
const https = require('https');

const { layout } = require('./paths');
const cfgStore = require('./config');
const { PhpServer, artisanSync } = require('./php');
const pki = require('./pki');
const gateway = require('./gateway');
const replicaLib = require('./replica');
const hubclient = require('./hubclient');

const HTTPS_PORT = 8443;
const HTTP_PORT = 8080;
let L, cfg, php, gw, win, replicaCtl, stopReplica;

// The product was renamed from "Mentor POS" to "MensaOS POS". Electron derives the data folder from the product name, so an
// installed till would open empty. Keep using the old folder when it already exists; a fresh install uses the new name.
try {
  const legacy = path.join(app.getPath('appData'), 'Mentor POS');
  if (fs.existsSync(legacy)) app.setPath('userData', legacy);
} catch (e) { /* first run: use the default */ }

if (!app.requestSingleInstanceLock()) { app.quit(); }
app.on('second-instance', () => { if (win) { if (win.isMinimized()) win.restore(); win.focus(); } });

const lanAddresses = () => Object.values(os.networkInterfaces()).flat().filter((i) => i && i.family === 'IPv4' && !i.internal).map((i) => i.address);
const { createSplash } = require('./splash');
let splash = null;
const save = () => cfgStore.save(L.config, cfg);

function createWindow() {
  win = new BrowserWindow({
    width: 1280, height: 800, show: false, fullscreen: !!cfg.kiosk, kiosk: !!cfg.kiosk, autoHideMenuBar: !cfg.kiosk, backgroundColor: '#ffffff',
    webPreferences: { preload: path.join(__dirname, 'preload.js'), contextIsolation: true, nodeIntegration: false, sandbox: true },
  });
  // the till window appears when it has something to show; the splash then goes away
  win.once('ready-to-show', () => { win.show(); splash && splash.close(); });
  // Anything that is not the till (links to the web) opens in the normal browser, never inside the till window.
  win.webContents.setWindowOpenHandler(({ url }) => { shell.openExternal(url); return { action: 'deny' }; });
  return win;
}
const ui = (name, query) => win.loadFile(path.join(__dirname, '..', 'ui', name), query ? { query } : undefined);
const isClientLike = () => cfg.role === 'client' || cfg.role === 'backup';

// ---------- primary: PHP + HTTPS gateway for phones ----------
function ensurePki() {
  const hosts = ['127.0.0.1', 'localhost', ...lanAddresses()];
  const caFile = path.join(L.pki, 'ca.json'); const srvFile = path.join(L.pki, 'server.json');
  let ca; try { ca = JSON.parse(fs.readFileSync(caFile, 'utf8')); } catch (e) { ca = pki.makeCa(); fs.writeFileSync(caFile, JSON.stringify(ca), { mode: 0o600 }); }
  let srv; try { srv = JSON.parse(fs.readFileSync(srvFile, 'utf8')); } catch (e) { srv = null; }
  if (!srv || !pki.sameHosts(srv.cert, hosts)) { srv = pki.makeServerCert(ca, hosts); fs.writeFileSync(srvFile, JSON.stringify(srv), { mode: 0o600 }); }   // the till got a new address: new certificate, same CA, phones need nothing
  return { ca, srv };
}

async function startPrimary() {
  const { ca, srv } = ensurePki();
  const lan = lanAddresses()[0];
  cfg.hubUrl = lan ? `https://${lan}:${HTTPS_PORT}` : '';
  php = new PhpServer(L, cfg, console);
  php.onGiveUp = () => dialog.showErrorBox('MensaOS POS', 'The till server keeps stopping. Please restart the computer or call support.');
  const port = await php.start();
  try { gw = await gateway.start({ phpPort: port, tls: srv, httpsPort: HTTPS_PORT, httpPort: HTTP_PORT, caPem: ca.cert }); }
  catch (e) { console.error('Phones cannot connect: ' + e.message); }      // the till itself still works if the network port is taken
  return port;
}

function phpJson(port, method, p, body) {
  return new Promise((resolve, reject) => {
    const data = body ? JSON.stringify(body) : null;
    const req = http.request({ host: '127.0.0.1', port, path: p, method, headers: { 'content-type': 'application/json', accept: 'application/json', ...(data ? { 'content-length': Buffer.byteLength(data) } : {}) } }, (res) => {
      let b = ''; res.on('data', (c) => (b += c)); res.on('end', () => { try { resolve({ status: res.statusCode, body: JSON.parse(b) }); } catch (e) { resolve({ status: res.statusCode, body: { ok: false, error: b.slice(0, 200) } }); } });
    });
    req.on('error', reject); data && req.write(data); req.end();
  });
}

async function openTill() {
  win.setMenuBarVisibility(!cfg.kiosk);
  if (isClientLike()) return win.loadURL(cfg.primaryUrl);
  const st = await phpJson(php.port, 'GET', '/api/install/status');
  if (!st.body.activated) return ui('setup.html');
  return win.loadURL(`http://127.0.0.1:${php.port}/`);
}

// ---------- client till: trust the restaurant CA that was pinned at pairing ----------
function pinCa() {
  if (!isClientLike() || !cfg.caPem) return;
  const want = cfg.caSha256;
  const hosts = () => [cfg.primaryUrl, cfg.backupUrl].filter(Boolean).map((u) => new URL(u).hostname);
  session.defaultSession.setCertificateVerifyProc((req, cb) => {
    if (hosts().includes(req.hostname)) {
      // the chain must end at the CA we pinned at pairing
      const chain = []; for (let c = req.certificate; c; c = c.issuerCert) chain.push(c);
      return cb(chain.some((c) => c.fingerprint === 'sha256/' + want) ? 0 : -2);
    }
    cb(-3);                                                       // everything else: the normal browser decision
  });
}
const fingerprintPem = (pem) => crypto.createHash('sha256').update(Buffer.from(pem.replace(/-----[^-]+-----|\s/g, ''), 'base64')).digest('base64');

function fetchText(url) {
  return new Promise((resolve, reject) => http.get(url, { timeout: 8000 }, (r) => { let b = ''; r.on('data', (c) => (b += c)); r.on('end', () => resolve(b)); }).on('error', reject));
}

// ---------- IPC from the setup screens ----------
ipcMain.handle('setup:role', async (_e, role) => {
  cfg.role = ['client', 'backup'].includes(role) ? role : 'primary'; save();
  if (cfg.role === 'primary') { await boot(); } else { ui('client.html', { backup: cfg.role === 'backup' ? '1' : '' }); }
  return { ok: true };
});
ipcMain.handle('setup:activate', async (_e, { cloudUrl, code, terminal }) => {
  const r = await phpJson(php.port, 'POST', '/api/install/activate', { cloud_url: cloudUrl, code, terminal: terminal || undefined });
  if (r.body.ok) setTimeout(() => win.loadURL(`http://127.0.0.1:${php.port}/`), 800);
  return r.body;
});
// A client till names the primary by its LAN address, fetches the CA over plain http (shown by fingerprint), then pairs.
ipcMain.handle('client:pair', async (_e, { host, code, name, backup }) => {
  try {
    host = String(host).trim().replace(/^https?:\/\//, '').replace(/:\d+$/, '');
    if (!/^[A-Za-z0-9.-]+$/.test(host)) return { ok: false, error: 'That does not look like the main till address.' };
    const caPem = await fetchText(`http://${host}:${HTTP_PORT}/ca.crt`);
    if (!/BEGIN CERTIFICATE/.test(caPem)) return { ok: false, error: 'The main till did not answer. Check the address and that it is switched on.' };
    cfg.caPem = caPem; cfg.caSha256 = fingerprintPem(caPem); cfg.primaryUrl = `https://${host}:${HTTPS_PORT}`; cfg.role = backup ? 'backup' : 'client';
    pinCa(); injectToken();
    const body = JSON.stringify({ code, name: name || os.hostname() });
    const out = await new Promise((resolve, reject) => {
      const rq = https.request(`${cfg.primaryUrl}/api/hub/pair`, { method: 'POST', ca: caPem, headers: { 'content-type': 'application/json', accept: 'application/json', 'content-length': Buffer.byteLength(body) } }, (res) => { let b = ''; res.on('data', (c) => (b += c)); res.on('end', () => { try { resolve(JSON.parse(b)); } catch (e) { reject(e); } }); });
      rq.on('error', reject); rq.end(body);
    });
    if (!out.ok) return out;
    cfg.deviceToken = out.token; save();
    setTimeout(() => boot(), 500);                                // menu, watchers and (for a backup till) the copier start now
    return { ok: true };
  } catch (e) { return { ok: false, error: 'Could not pair: ' + e.message }; }
});
ipcMain.handle('client:token', () => (cfg && isClientLike() ? cfg.deviceToken || '' : ''));

// Every request from a client till to the main till carries its device token, set here so not even the first page load goes without it.
function injectToken() {
  session.defaultSession.webRequest.onBeforeSendHeaders((d, cb) => {
    if (isClientLike() && cfg.deviceToken && [cfg.primaryUrl, cfg.backupUrl].some((u) => u && d.url.startsWith(u))) d.requestHeaders['X-Device-Token'] = cfg.deviceToken;
    cb({ requestHeaders: d.requestHeaders });
  });
}

// ---------- primary-only actions ----------
async function showPairing(kind) {
  const r = artisanSync(L, cfg, ['hub:pair', kind, '--json']);
  if (r.code !== 0) return dialog.showErrorBox('Pairing', r.out.slice(-300));
  const { code } = JSON.parse(r.out.trim().split('\n').pop());
  const base = cfg.hubUrl;
  let qrSvg = '';
  try { const qr = require('qrcode-generator')(0, 'M'); qr.addData(`${base}/pair?code=${code}&kind=${kind}`); qr.make(); qrSvg = qr.createSvgTag({ cellSize: 6, margin: 2, scalable: true }); } catch (e) { /* shown as text */ }
  const w = new BrowserWindow({ width: 560, height: 720, parent: win, modal: true, autoHideMenuBar: true, webPreferences: { contextIsolation: true, sandbox: true } });
  const caUrl = base ? `http://${new URL(base).hostname}:${HTTP_PORT}/ca.crt` : '';
  const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  w.loadURL('data:text/html;charset=utf-8,' + encodeURIComponent(`<meta charset=utf-8><body style="font:16px system-ui;text-align:center;padding:24px"><h2>Connect a ${esc(kind)}</h2>
  <p>1. On the phone, open <b>${esc(caUrl)}</b> once and install the certificate (first time only).</p>
  <p>2. Scan this code with the camera, or open <b>${esc(base)}/pair</b> and type the code.</p>
  <div style="width:300px;margin:auto">${qrSvg}</div><h1 style="letter-spacing:4px">${esc(code)}</h1><p>The code works once and expires in 10 minutes.</p>`));
}

// The customer display: the POS's own /customer-display page, full screen on the second monitor when there is one.
let display;
function toggleCustomerDisplay() {
  if (display && !display.isDestroyed()) { display.close(); return; }
  const screens = screen.getAllDisplays();
  const mine = screen.getDisplayMatching(win.getBounds());
  const other = screens.find((d) => d.id !== mine.id);
  const b = (other || mine).bounds;
  const base = isClientLike() ? cfg.primaryUrl : `http://127.0.0.1:${php.port}`;
  display = new BrowserWindow({ x: b.x, y: b.y, width: other ? b.width : 900, height: other ? b.height : 600, fullscreen: !!other, frame: !other, autoHideMenuBar: true, webPreferences: { contextIsolation: true, sandbox: true } });
  display.loadURL(base + '/customer-display');
}

function buildMenu() {
  const primary = cfg.role !== 'client';
  const items = [{ label: 'Till', submenu: [
    { label: 'Reload', accelerator: 'F5', click: () => win.reload() },
    { label: 'Customer display (second screen)', accelerator: 'F10', click: toggleCustomerDisplay },
    ...(primary ? [
      { label: 'Connect a waiter phone…', click: () => showPairing('waiter') }, { label: 'Connect another till…', click: () => showPairing('terminal') },
      { label: 'Connect a kitchen screen…', click: () => showPairing('kitchen') },
      { label: 'Connect a clock-in screen…', click: () => showPairing('clock') },
      { label: 'Connect a dispatch screen…', click: () => showPairing('dispatch') },
      { label: 'Connect an order status board…', click: () => showPairing('board') },
      { label: 'Connect a backup till…', click: () => showPairing('backup') },
      { label: 'Connect stock or owner app…', submenu: [{ label: 'Stock count app', click: () => showPairing('stock') }, { label: 'Owner app', click: () => showPairing('owner') }] },
      { type: 'separator' },
      { label: 'Back up now', click: () => { const r = artisanSync(L, cfg, ['pos:backup']); dialog.showMessageBox(win, { message: r.out.trim() || 'Done' }); } },
      { label: 'Open backup folder', click: () => shell.openPath(L.backups) },
      { label: 'Restore a backup…', click: restoreFlow },
    ] : [
      ...(cfg.role === 'backup' ? [{ label: 'Copy of the main till…', click: showReplicaStatus }, { label: 'Promote to main till…', click: promote }] : []),
      { label: 'Forget the main till (pair again)…', click: () => { delete cfg.primaryUrl; delete cfg.deviceToken; delete cfg.role; save(); app.relaunch(); app.exit(0); } }]),
    { type: 'separator' }, { role: 'quit' },
  ] }];
  Menu.setApplicationMenu(Menu.buildFromTemplate(items));
}

async function restoreFlow() {
  const pick = await dialog.showOpenDialog(win, { defaultPath: L.backups, filters: [{ name: 'Till backup', extensions: ['sqlite'] }], properties: ['openFile'] });
  if (pick.canceled) return;
  const ok = await dialog.showMessageBox(win, { type: 'warning', buttons: ['Restore', 'Cancel'], defaultId: 1, message: 'Replace today\'s data with ' + path.basename(pick.filePaths[0]) + '?', detail: 'Sales made after that backup will be lost. A copy of the current data is kept first.' });
  if (ok.response !== 0) return;
  php.stop(); gw && (await gw.close());
  const r = artisanSync(L, cfg, ['pos:restore', pick.filePaths[0], '--force']);
  await dialog.showMessageBox(win, { message: r.out.trim() });
  app.relaunch(); app.exit(0);
}

// ---------- backup till: keeps a copy of the main till, can take over ----------
function startBackup() {
  const client = () => hubclient.make({ base: cfg.primaryUrl, caPem: cfg.caPem, token: cfg.deviceToken });
  const c = client();
  const lan = lanAddresses()[0];
  replicaCtl = replicaLib.create({ dir: path.join(L.data, 'replica'), request: c.request, download: c.download, myUrl: lan ? `https://${lan}:${HTTPS_PORT}` : null, log: (m) => console.log('[replica] ' + m) });
  stopReplica = replicaCtl.start(5 * 60 * 1000, (err) => { replicaError = err ? String(err.message || err) : null; });
}
let replicaError = null;

function showReplicaStatus() {
  const s = replicaCtl.status();
  const msg = !s.have ? 'No copy yet.' : `Last copy ${s.ageMin === 0 ? 'just now' : s.ageMin + ' minute(s) ago'}.`;
  dialog.showMessageBox(win, { message: msg, detail: (replicaError ? 'Problem: ' + replicaError + '\n\n' : '') + 'The copy is refreshed every 5 minutes while the main till is on. Sales made after the last copy would be lost if this till took over; the cloud still has most of them.' });
}

async function promote() {
  const s = replicaCtl.status();
  if (!s.have) return dialog.showErrorBox('Promote', 'There is no copy of the main till on this computer yet, so it cannot take over.');
  const ok = await dialog.showMessageBox(win, { type: 'warning', buttons: ['Make this the main till', 'Cancel'], defaultId: 1, cancelId: 1, message: 'Make this till the main till?',
    detail: `Only do this if the main till is broken or gone. This till will use the copy from ${s.ageMin} minute(s) ago; sales made on the main till after that are not in it.\n\nThe old main till will be refused by the cloud from now on. Other tills and phones follow automatically.` });
  if (ok.response !== 0) return;
  stopReplica && stopReplica();
  try {
    replicaCtl.installInto({ dbFile: L.db, pkiDir: L.pki });
    for (const k of ['primaryUrl', 'deviceToken', 'caPem', 'caSha256', 'backupUrl']) delete cfg[k];
    cfg.role = 'primary'; cfg.promotedAt = new Date().toISOString(); save();
    const r = artisanSync(L, cfg, ['hub:promote']);
    if (r.code !== 0) throw new Error(r.out.slice(-300));
  } catch (e) { return dialog.showErrorBox('Promote failed', String(e.message || e)); }
  app.relaunch(); app.exit(0);
}

// A client or backup till follows the main till: it learns the backup's address from the main till, and if the main till stops
// answering it asks the backup whether it has taken over (higher epoch) and moves there.
let knownEpoch = 0;
function watchPrimary() {
  const probe = (base) => hubclient.make({ base, caPem: cfg.caPem, token: cfg.deviceToken, timeout: 4000 }).request('GET', '/api/hub/ping').then((r) => (r.status === 200 && r.json) || null).catch(() => null);
  setInterval(async () => {
    const p = await probe(cfg.primaryUrl);
    if (p) { knownEpoch = Math.max(knownEpoch, p.epoch || 0); if (p.backup_url && p.backup_url !== cfg.backupUrl) { cfg.backupUrl = p.backup_url; save(); } return; }
    if (!cfg.backupUrl) return;
    const b = await probe(cfg.backupUrl);
    if (b && b.role === 'primary' && (b.epoch || 0) > knownEpoch) {
      cfg.primaryUrl = cfg.backupUrl; delete cfg.backupUrl; knownEpoch = b.epoch; save();
      if (cfg.role === 'backup') { /* a backup that followed another backup's takeover keeps copying from the new main till */ stopReplica && stopReplica(); startBackup(); }
      win.loadURL(cfg.primaryUrl);
    }
  }, 30000).unref();
}

// The main till learns, through the cloud, that a backup took over while it was away. It must not trade as if nothing happened.
function watchFenced() {
  let told = false;
  setInterval(async () => {
    try {
      const r = await phpJson(php.port, 'GET', '/api/install/status');
      if (r.body.fenced && !told) {
        told = true;
        const c = await dialog.showMessageBox(win, { type: 'error', buttons: ['Set this till up again as another till', 'Keep open (do not sell)'], defaultId: 0, message: 'This till has been replaced', detail: 'A backup till took over as the main till. Sales made here are no longer sent to the cloud. Set this till up again as another till of the new main till.' });
        if (c.response === 0) { delete cfg.role; save(); app.relaunch(); app.exit(0); }
      }
    } catch (e) { /* PHP is restarting */ }
  }, 30000).unref();
}

async function boot() {
  buildMenu();
  if (!cfg.role) return ui('role.html');
  try {
    splash && splash.status(cfg.role === 'primary' ? 'Starting the till…' : 'Connecting to the main till…');
    if (cfg.role === 'primary') { await startPrimary(); watchFenced(); } else { pinCa(); injectToken(); watchPrimary(); cfg.role === 'backup' && startBackup(); }
    save();
    await openTill();
  } catch (e) {
    splash && splash.close();
    dialog.showErrorBox('MensaOS POS could not start', String(e.message || e));
  }
}

app.whenReady().then(async () => {
  L = layout(app, app.isPackaged, process.resourcesPath);
  cfg = cfgStore.load(L.config);
  splash = createSplash({ BrowserWindow, version: app.getVersion() });
  splash.open();
  createWindow();
  // Show the device token to pages of a client till before any script runs (see preload.js).
  if (app.isPackaged) { try { require('electron-updater').autoUpdater.checkForUpdatesAndNotify(); } catch (e) { /* offline: try next start */ } }   // installs on the next quit, never in the middle of a service
  await boot();
});
app.on('window-all-closed', () => app.quit());
app.on('before-quit', () => { php && php.stop(); gw && gw.close(); stopReplica && stopReplica(); });
