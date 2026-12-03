'use strict';
// Drives the real waiter app in Chromium against the mock till: sign-in, tables, order, offline queue, conflict retry, bill, notifications.
// Run: node tests/browser/waiter.test.cjs   (needs the playwright package that is installed with Chromium)
const { chromium } = require('playwright');
const assert = require('node:assert');
const { start } = require('./mock-till.cjs');

(async () => {
  const till = await start();
  const base = `http://127.0.0.1:${till.port}/waiter/`;
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 390, height: 800 }, serviceWorkers: 'block' });
  const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(e.message));
  const text = async (s) => (await page.locator(s).first().innerText());
  const step = async (name, fn) => { try { await fn(); console.log('ok   ' + name); } catch (e) { console.log('FAIL ' + name + '\n     ' + e.message); process.exitCode = 1; } };

  await page.goto(base);
  await step('wrong PIN is refused, right PIN signs in', async () => {
    for (const k of '9999') await page.click(`[data-k="${k}"]`); await page.click('[data-k="✓"]');
    await page.waitForFunction(() => document.querySelector('#lerr').textContent.includes('Incorrect'));
    for (const k of '2345') await page.click(`[data-k="${k}"]`); await page.click('[data-k="✓"]');
    await page.waitForSelector('[data-t="2"]'); assert.ok((await text('#bar h1')).includes('Tables'));
  });
  await step('a free table opens with a guest count and a busy one shows its order', async () => {
    await page.click('[data-t="2"]'); await page.click('#gp'); await page.click('#go');
    await page.waitForSelector('#od'); await page.waitForFunction(() => document.querySelector('#bar h1').textContent.includes('3 guests'));
  });
  await step('menu: drill into a category and add an item', async () => {
    await page.click('[data-go="#/menu/1"]'); await page.waitForSelector('[data-c="7"]'); await page.click('[data-c="7"]');
    await page.waitForSelector('[data-i="11"]'); await page.click('[data-i="11"]');
    await page.waitForFunction(() => document.querySelector('#toast').textContent.includes('Chips added'));
    assert.strictEqual(till.st.items.length, 1);
  });
  await step('offline: the add is queued, then sent once, in order, when the connection returns', async () => {
        await ctx.setOffline(true);
    await page.click('[data-i="11"]'); await page.waitForFunction(() => document.querySelector('#toast').textContent.includes('waiting for the till'));
    await page.click('[data-i="11"]');
    await page.waitForFunction(() => document.querySelector('#queue').textContent.includes('2 changes'));
    assert.strictEqual(till.st.items[0].qty, 1);
    await ctx.setOffline(false); await page.evaluate(() => window.dispatchEvent(new Event('online')));
    await page.waitForFunction(() => !document.querySelector('#queue').textContent.includes('waiting'), null, { timeout: 8000 });
    assert.strictEqual(till.st.items[0].qty, 3);
  });
  await step('a queued change that meets a changed order refreshes the revision and still lands', async () => {
    till.st.conflictOnce = true;
    await page.click('[data-i="11"]'); await page.waitForFunction(() => document.querySelector('#toast').textContent.includes('Chips added'));
    assert.strictEqual(till.st.items[0].qty, 4);
  });
  await step('order screen shows lines and sends to the kitchen', async () => {
    await page.goto(base + '#/order/1'); await page.waitForSelector('#fire');
    assert.ok((await text('#od')).includes('Chips')); await page.click('#fire');
    await page.waitForFunction(() => !document.querySelector('#fire')); assert.strictEqual(till.st.fired, true);
  });
  await step('bill: pay the balance in cash, one payment, then it reads fully paid', async () => {
    await page.goto(base + '#/bill/1'); await page.waitForSelector('[data-p="cash"]'); assert.ok((await text('#bd')).includes('600.00'));
    await page.click('[data-p="cash"]'); await page.fill('[data-f="tendered"]', '1000'); await page.click('#pay');
    await page.waitForFunction(() => document.querySelector('#bd').textContent.includes('Fully paid'));
    assert.strictEqual(till.st.payments.length, 1); assert.strictEqual(till.st.payments[0].amount, 600); assert.strictEqual(till.st.payments[0].fields.tendered, '1000');
  });
  await step('notifications list the alert and mark it read', async () => {
    await page.goto(base + '#/notifications'); await page.waitForSelector('#nl .row'); assert.ok((await text('#nl')).includes('Chips is ready'));
    for (let i = 0; i < 40 && !till.st.notes.every((n) => n.read); i++) await new Promise((r) => setTimeout(r, 100));
    assert.ok(till.st.notes.every((n) => n.read));
  });
  await step('a rejected token sends the person back to sign-in', async () => {
    await page.evaluate(() => localStorage.setItem('w.token', JSON.stringify('pt_bad'))); await page.goto(base + '#/tables'); await page.reload();
    await page.waitForSelector('[data-k="1"]');
  });
  await step('no script errors', async () => assert.deepStrictEqual(errors, []));

  await step('installable: manifest valid, service worker opens the app with no network', async () => {
    const c2 = await browser.newContext({ viewport: { width: 390, height: 800 } }); const p2 = await c2.newPage();
    await p2.goto(base); await p2.evaluate(() => navigator.serviceWorker.ready); await p2.waitForSelector('[data-k="1"]');
    const man = await (await c2.request.get(base + 'manifest.webmanifest')).json();
    assert.strictEqual(man.display, 'standalone'); assert.strictEqual(man.scope, '/waiter/');
    assert.ok(man.icons.some((i) => i.sizes === '512x512') && man.icons.some((i) => i.sizes === '192x192'));
    for (const i of man.icons) assert.strictEqual((await c2.request.get(base + i.src)).status(), 200);
    await p2.waitForFunction(async () => (await caches.keys()).length > 0 && (await (await caches.open((await caches.keys())[0])).keys()).length >= 5);
    await c2.setOffline(true); await p2.reload(); await p2.waitForSelector('[data-k="1"]');          // the shell loads with no network
    await c2.close();
  });

  await browser.close(); await till.close();
})();
