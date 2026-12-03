'use strict';
// The camera scan window in Chromium with a fake camera and a stand-in BarcodeDetector.
const { chromium } = require('playwright');
const http = require('http'), fs = require('fs'), path = require('path'), assert = require('assert');
const JS = fs.readFileSync(path.join(__dirname, '..', '..', 'public', 'assets', 'js', 'camera-scan.js'), 'utf8');
const html = fs.readFileSync(path.join(__dirname, '..', '..', 'resources', 'pages', 'order-screen.html'), 'utf8');
assert.ok(html.includes('id="menuScanBtn"') && html.includes('camera-scan.js'), 'the sell screen has the Scan button and loads the scanner');

const srv = http.createServer((q, r) => { r.writeHead(200, { 'content-type': 'text/html' }); r.end('<html><body><p>x</p></body></html>'); }).listen(0, async () => {
  const b = await chromium.launch({ args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'] });
  const ctx = await b.newContext({ permissions: ['camera'] });
  try {
    // 1. a browser that can read codes
    const page = await ctx.newPage();
    await page.addInitScript(() => {
      window.__codes = ['https://shop.example/m/lemon-cake', 'https://shop.example/m/lemon-cake', '6001234567890'];
      window.BarcodeDetector = class { static async getSupportedFormats() { return ['qr_code', 'ean_13']; } async detect() { const c = window.__codes.shift(); return c ? [{ rawValue: c }] : []; } };
    });
    await page.goto('http://localhost:' + srv.address().port + '/');
    await page.addScriptTag({ content: JS });
    await page.evaluate(() => { window.__got = []; document.addEventListener('pos:scan', (e) => window.__got.push(e.detail.code)); PosCameraScan.open(); });
    await page.waitForFunction(() => window.__got.length >= 2, null, { timeout: 8000 });
    const got = await page.evaluate(() => window.__got);
    assert.deepStrictEqual(got, ['lemon-cake', '6001234567890'], 'a link uses its last part, and a repeat held in view counts once');
    // typed fallback
    await page.fill('[data-code]', 'SKU-77'); await page.click('[data-add]');
    assert.strictEqual((await page.evaluate(() => window.__got)).pop(), 'SKU-77');
    await page.click('[data-done]');
    assert.strictEqual(await page.$('.cs-ov'), null, 'Done closes it');
    const live = await page.evaluate(() => document.querySelectorAll('video').length);
    assert.strictEqual(live, 0);

    // 2. a browser that cannot read codes still offers typing and says so
    const p2 = await ctx.newPage();
    await p2.addInitScript(() => { delete window.BarcodeDetector; });
    await p2.goto('http://localhost:' + srv.address().port + '/');
    await p2.addScriptTag({ content: JS });
    await p2.evaluate(() => PosCameraScan.open());
    await p2.waitForSelector('.cs-msg.bad');
    assert.ok((await p2.textContent('.cs-msg')).includes('type the code'));
    await p2.evaluate(() => { window.__got = []; document.addEventListener('pos:scan', (e) => window.__got.push(e.detail.code)); });
    await p2.fill('[data-code]', '1234'); await p2.press('[data-code]', 'Enter');
    assert.deepStrictEqual(await p2.evaluate(() => window.__got), ['1234']);

    assert.strictEqual(await page.evaluate(() => PosCameraScan.normalise('https://x.test/a?code=ABC9')), 'ABC9');
    console.log('camera scan: all checks passed');
  } catch (e) { console.error(e); process.exitCode = 1; } finally { await b.close(); srv.close(); }
});
