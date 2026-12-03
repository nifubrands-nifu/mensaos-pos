'use strict';
// The Templates screen in Chromium against a stand-in API: tabs, live preview from the form, save, reset, unsaved-change warning.
const { chromium } = require('playwright');
const http = require('http'), fs = require('fs'), path = require('path'), assert = require('assert');
const ROOT = path.join(__dirname, '..', '..');
const mk = (kind, label, sw) => ({ kind, label, customised: false, switches: sw, defaults: {}, settings: { title: label.toUpperCase(), big_title: true, header: ['{business}'], footer: ['Thank you'], show: Object.fromEntries(Object.keys(sw).map((k) => [k, true])) } });
const T = [mk('receipt', 'Receipt', { waiter: 'Served by', tax: 'Tax line' }), mk('kitchen', 'Kitchen ticket', { notes: 'Item notes' })];
const seen = [];
const srv = http.createServer((q, r) => {
  let b = ''; q.on('data', (c) => (b += c)); q.on('end', () => {
    const p = q.url.split('?')[0], j = (o, c = 200) => { r.writeHead(c, { 'content-type': 'application/json' }); r.end(JSON.stringify(o)); };
    if (p === '/templates') { r.writeHead(200, { 'content-type': 'text/html' }); return r.end(fs.readFileSync(path.join(ROOT, 'resources/pages/templates.html'), 'utf8')); }
    if (p === '/api/print-templates' && q.method === 'GET') return j({ ok: true, templates: T, tokens: ['business', 'phone'], note: 'Logos are stored in the printer itself.' });
    let m = p.match(/^\/api\/print-templates\/(\w+)\/preview$/);
    if (m) { const s = JSON.parse(b).settings; seen.push(['preview', m[1], s]); return j({ ok: true, text: s.title + '\n' + s.footer.join('\n') + '\nwaiter:' + (s.show.waiter ? 'on' : 'off') }); }
    m = p.match(/^\/api\/print-templates\/(\w+)$/);
    if (m && q.method === 'PUT') { const s = JSON.parse(b).settings; seen.push(['save', m[1], s]); const t = T.find((x) => x.kind === m[1]); t.settings = Object.assign({}, t.settings, s); return j({ ok: true, settings: t.settings }); }
    if (m && q.method === 'DELETE') { seen.push(['reset', m[1]]); const t = T.find((x) => x.kind === m[1]); t.settings.title = t.label.toUpperCase(); return j({ ok: true, settings: t.settings }); }
    const f = path.join(ROOT, 'public', p);
    if (p.startsWith('/assets') && fs.existsSync(f) && fs.statSync(f).isFile()) { r.writeHead(200, { 'content-type': p.endsWith('.js') ? 'text/javascript' : 'text/css' }); return r.end(fs.readFileSync(f)); }
    if (p === '/api/theme') return j({ ok: true, css: {}, preset: 'classic', version: 1 });
    r.writeHead(404); r.end();
  });
}).listen(0, async () => {
  const base = 'http://localhost:' + srv.address().port;
  const b = await chromium.launch(); const page = await b.newPage({ viewport: { width: 1100, height: 800 } });
  page.on('dialog', (d) => d.accept());
  try {
    await page.goto(base + '/templates');
    await page.waitForSelector('#paper');
    await page.waitForFunction(() => document.getElementById('paper').textContent.includes('RECEIPT'));
    // typing changes the preview and marks it unsaved
    await page.fill('#f-title', 'MY CAFE');
    await page.waitForFunction(() => document.getElementById('paper').textContent.includes('MY CAFE'));
    assert.ok(await page.isVisible('#dirty'), 'unsaved marker');
    await page.uncheck('[data-sw="waiter"]');
    await page.waitForFunction(() => document.getElementById('paper').textContent.includes('waiter:off'));
    assert.ok(!seen.some((s) => s[0] === 'save'), 'nothing saved by previewing');
    await page.click('#save');
    await page.waitForFunction(() => document.getElementById('msg').textContent.startsWith('Saved'));
    const sv = seen.find((s) => s[0] === 'save');
    assert.strictEqual(sv[2].title, 'MY CAFE'); assert.strictEqual(sv[2].show.waiter, false);
    assert.ok(!(await page.isVisible('#dirty')));
    // another tab
    await page.click('[data-kind="kitchen"]');
    await page.waitForFunction(() => document.getElementById('paper').textContent.includes('KITCHEN TICKET'));
    // reset on a customised template
    await page.click('[data-kind="receipt"]');
    await page.waitForFunction(() => document.getElementById('f-title').value === 'MY CAFE');
    await page.click('#reset');
    await page.click('[data-ok]');
    await page.waitForFunction(() => document.getElementById('f-title').value === 'RECEIPT');
    assert.ok(seen.some((s) => s[0] === 'reset'));
    console.log('templates screen: all checks passed');
  } catch (e) { console.error(e); process.exitCode = 1; } finally { await b.close(); srv.close(); }
});
