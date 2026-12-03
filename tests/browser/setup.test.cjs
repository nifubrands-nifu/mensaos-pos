'use strict';
// First-run setup page and username sign-in in Chromium against a stand-in API.
const { chromium } = require('playwright');
const http = require('http'), fs = require('fs'), path = require('path'), assert = require('assert');
const ROOT = path.join(__dirname, '..', '..');
const seen = [];
let connected = false;
const srv = http.createServer((q, r) => {
  let b = ''; q.on('data', (c) => (b += c)); q.on('end', () => {
    const p = q.url.split('?')[0], j = (o, c = 200) => { r.writeHead(c, { 'content-type': 'application/json' }); r.end(JSON.stringify(o)); };
    const page = (f) => { r.writeHead(200, { 'content-type': 'text/html' }); r.end(fs.readFileSync(path.join(ROOT, 'resources/pages', f), 'utf8')); };
    if (p === '/setup') return page('setup.html');
    if (p === '/') return page('index.html');
    if (p === '/menu') { r.writeHead(200, { 'content-type': 'text/html' }); return r.end('<h1>menu</h1>'); }
    if (p === '/api/install/status') return j({ ok: true, activated: connected, configured: connected, default_cloud_url: 'http://localhost:8000' });
    if (p === '/api/install/connect') { const o = JSON.parse(b); seen.push(['connect', o]); if (o.password !== 'Mentoruser@47') return j({ ok: false, error: 'Wrong username or password.', code: 'BAD_LOGIN' }, 422); connected = true; return j({ ok: true, status: { activated: true, site: { name: 'Main site' } }, first_download: { pull: { ok: true } } }); }
    if (p === '/api/auth/login-password') { const o = JSON.parse(b); seen.push(['pw', o]); return o.password === 'Mentoruser@47' ? j({ ok: true, staff: { id: 1, name: 'Admin', role: 'manager' } }) : j({ ok: false, error: 'Wrong username or password.' }, 401); }
    if (p === '/api/csrf') return j({ ok: true });
    const f = path.join(ROOT, 'public', p);
    if (p.startsWith('/assets') && fs.existsSync(f) && fs.statSync(f).isFile()) { r.writeHead(200, { 'content-type': p.endsWith('.js') ? 'text/javascript' : p.endsWith('.css') ? 'text/css' : 'application/octet-stream' }); return r.end(fs.readFileSync(f)); }
    if (p === '/api/theme') return j({ ok: true, css: {}, preset: 'classic', version: 1 });
    if (p.startsWith('/api/notices')) return j({ ok: true, notices: [] });
    r.writeHead(404); r.end();
  });
}).listen(0, async () => {
  const base = 'http://localhost:' + srv.address().port;
  const b = await chromium.launch(); const page = await b.newPage({ viewport: { width: 1100, height: 800 } });
  try {
    // an unconnected till is sent from the sign-in page to setup
    await page.goto(base + '/');
    await page.waitForURL('**/setup');
    await page.waitForFunction(() => document.getElementById('url').value === 'http://localhost:8000');
    assert.strictEqual(await page.inputValue('#user'), 'Admin');
    // wrong password is shown, nothing connects
    await page.fill('#pass', 'nope'); await page.fill('#pin1', '4321'); await page.fill('#pin1b', '4321'); await page.click('#go1');
    await page.waitForFunction(() => document.getElementById('msg1').textContent.includes('Wrong username'));
    assert.ok(!connected);
    await page.fill('#pass', 'Mentoruser@47'); await page.fill('#pin1', '4321'); await page.fill('#pin1b', '4321'); await page.click('#go1');
    await page.waitForFunction(() => document.getElementById('msg1').textContent.startsWith('Connected to Main site'));
    const c = seen.filter((s) => s[0] === 'connect').pop()[1];
    assert.strictEqual(c.cloud_url, 'http://localhost:8000'); assert.strictEqual(c.username, 'Admin'); assert.strictEqual(c.terminal, 'POS-1');
    await page.waitForURL(base + '/');
    // after setup the sign-in page is PIN only: no username or password way in
    assert.strictEqual(await page.locator('#altToggle').count(), 0);
    assert.strictEqual(await page.locator('#pwUser').count(), 0);
    // an already connected till never shows setup
    await page.goto(base + '/setup');
    await page.waitForURL(base + '/');
    console.log('setup + PIN-only sign-in: all checks passed');
  } catch (e) { console.error(e); process.exitCode = 1; } finally { await b.close(); srv.close(); }
});
