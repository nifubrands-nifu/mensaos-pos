'use strict';
// Runs the Laravel POS: migrate on start, then the PHP server on 127.0.0.1 (never the network), restarted if it dies,
// plus Laravel's scheduler once a minute (sync, printing, backups).
const { spawn, spawnSync } = require('child_process');
const http = require('http');
const net = require('net');
const path = require('path');

function freePort() {
  return new Promise((resolve, reject) => {
    const s = net.createServer();
    s.once('error', reject);
    s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => resolve(p)); });
  });
}

// Till settings from the Admin portal ("Till settings (.env)"): a file named mensaos-till.env dropped next to the app data, or beside the
// installer, points this till at its own MensaOS address so the setup screen is filled in and syncing starts by itself.
const TILL_KEYS = ['POS_SYNC_URL', 'POS_SETUP_URL', 'POS_SYNC_AUTO', 'POS_TERMINAL_CODE'];
function tillEnv(L) {
  const out = {};
  const dirs = [L.data, path.dirname(process.execPath), process.env.PORTABLE_EXECUTABLE_DIR].filter(Boolean);
  for (const d of dirs) {
    try {
      const txt = require('fs').readFileSync(path.join(d, 'mensaos-till.env'), 'utf8');
      for (const line of txt.split(/\r?\n/)) {
        const m = /^\s*([A-Z_]+)\s*=\s*(.*?)\s*$/.exec(line);
        if (m && TILL_KEYS.includes(m[1]) && !(m[1] in out)) out[m[1]] = m[2].replace(/^["']|["']$/g, '');
      }
    } catch (e) { /* no file here */ }
  }
  return out;
}

// php.ini options that must be absolute paths are given on the command line, so the install folder can be anywhere.
function phpArgs(L) {
  const dir = path.dirname(L.php);
  const a = ['-c', L.phpIni, '-d', 'extension_dir=' + path.join(dir, 'ext')];
  const ca = path.join(dir, 'cacert.pem');
  if (require('fs').existsSync(ca)) a.push('-d', 'curl.cainfo=' + ca, '-d', 'openssl.cafile=' + ca);
  return a;
}

function phpEnv(L, cfg, extra = {}) {
  return {
    ...tillEnv(L),
    ...process.env,
    APP_ENV: 'production', APP_DEBUG: 'false', APP_KEY: cfg.appKey, APP_URL: 'http://127.0.0.1',
    DB_CONNECTION: 'sqlite', DB_DATABASE: L.db, SESSION_DRIVER: 'database', SESSION_LIFETIME: '5256000', CACHE_STORE: 'database', QUEUE_CONNECTION: 'sync',
    LARAVEL_STORAGE_PATH: L.storage, APP_SERVICES_CACHE: path.join(L.cache, 'services.php'), APP_PACKAGES_CACHE: path.join(L.cache, 'packages.php'),
    APP_CONFIG_CACHE: path.join(L.cache, 'config.php'), APP_ROUTES_CACHE: path.join(L.cache, 'routes.php'), APP_EVENTS_CACHE: path.join(L.cache, 'events.php'),
    POS_SPOOLER: process.platform === 'win32' ? 'windows' : '', LOG_CHANNEL: 'single', POS_BACKUP_DIR: L.backups, POS_PKI_DIR: L.pki, POS_HUB_URL: cfg.hubUrl || '', PHP_CLI_SERVER_WORKERS: '4',
    ...extra,
  };
}

function artisanSync(L, cfg, args, extra = {}) {
  const r = spawnSync(L.php, [...phpArgs(L), 'artisan', ...args], { cwd: L.app, env: phpEnv(L, cfg, extra), encoding: 'utf8', timeout: 120000 });
  return { code: r.status, out: (r.stdout || '') + (r.stderr || '') };
}

function waitUp(port, ms = 30000) {
  const end = Date.now() + ms;
  return new Promise((resolve, reject) => {
    const tick = () => {
      http.get({ host: '127.0.0.1', port, path: '/up', timeout: 1500 }, (res) => { res.resume(); res.statusCode === 200 ? resolve() : retry(); }).on('error', retry).on('timeout', function () { this.destroy(); });
    };
    const retry = () => (Date.now() > end ? reject(new Error('The POS server did not start.')) : setTimeout(tick, 300));
    tick();
  });
}

class PhpServer {
  constructor(L, cfg, log = console) { this.L = L; this.cfg = cfg; this.log = log; this.stopping = false; this.fails = 0; }

  async start() {
    const m = artisanSync(this.L, this.cfg, ['migrate', '--force']);
    if (m.code !== 0) throw new Error('Database update failed:\n' + m.out.slice(-800));
    this.port = await freePort();
    this.spawn();
    await waitUp(this.port);
    this.timer = setInterval(() => { spawn(this.L.php, [...phpArgs(this.L), 'artisan', 'schedule:run'], { cwd: this.L.app, env: phpEnv(this.L, this.cfg), stdio: 'ignore', windowsHide: true }).on('error', () => {}); }, 60000);
    return this.port;
  }

  spawn() {
    const router = path.join(this.L.app, 'vendor', 'laravel', 'framework', 'src', 'Illuminate', 'Foundation', 'resources', 'server.php');
    this.child = spawn(this.L.php, [...phpArgs(this.L), '-S', `127.0.0.1:${this.port}`, '-t', path.join(this.L.app, 'public'), router], { cwd: path.join(this.L.app, 'public'), env: phpEnv(this.L, this.cfg), windowsHide: true, stdio: ['ignore', 'ignore', 'pipe'] });
    this.child.stderr.on('data', (d) => this.log.error && this.log.error('[php] ' + String(d).trim()));
    this.child.on('exit', (code) => {
      if (this.stopping) return;
      this.fails += 1;                                          // a server that keeps dying is reported, not restarted forever
      this.log.error && this.log.error('PHP stopped with code ' + code);
      if (this.fails > 5) { this.onGiveUp && this.onGiveUp(); return; }
      setTimeout(() => !this.stopping && this.spawn(), Math.min(5000, 500 * this.fails));
    });
    setTimeout(() => { this.fails = 0; }, 60000).unref();
  }

  stop() { this.stopping = true; clearInterval(this.timer); try { this.child && this.child.kill(); } catch (e) { /* gone */ } }
}

module.exports = { PhpServer, artisanSync, freePort, phpEnv };
