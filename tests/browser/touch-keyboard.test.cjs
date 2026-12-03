'use strict';
// Drives the real on-screen keyboard in Chromium on a plain page with assorted inputs.
const { chromium } = require('playwright');
const path = require('path');
const assert = require('assert');

(async () => {
  const b = await chromium.launch();
  const page = await b.newPage({ viewport: { width: 1024, height: 700 }, hasTouch: true });
  await page.setContent(`<body><form id="f"><input id="t" type="text" aria-label="Name"><input id="n" type="number"><input id="r" type="text" readonly><input id="x" type="text" data-no-osk><input id="k" type="text" inputmode="none"><input id="c" type="checkbox"><textarea id="a"></textarea><button type="button" id="btn">Other</button><div style="height:1200px"></div></form></body>`);
  await page.addScriptTag({ path: path.join(__dirname, '..', '..', 'public', 'assets', 'js', 'touch-keyboard.js') });
  const shown = () => page.evaluate(() => { const p = document.querySelector('.osk'); return !!p && !p.hidden; });
  const key = (k) => page.click(`.osk [data-k="${k}"]`);
  let events = 0, enters = 0;
  await page.exposeFunction('count', (w) => { w === 'input' ? events++ : enters++; });
  await page.evaluate(() => { const t = document.getElementById('t'); t.addEventListener('input', () => window.count('input')); t.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); window.count('enter'); } }); });

  assert.strictEqual(await shown(), false, 'hidden at the start');
  await page.focus('#t');
  assert.strictEqual(await shown(), true, 'a text box brings the keyboard up by itself');
  assert.strictEqual(await page.getAttribute('#t', 'inputmode'), 'none', 'the tablet keyboard is suppressed');
  await key('h'); await key('i');
  assert.strictEqual(await page.inputValue('#t'), 'hi');
  await key('⇧'); await key('a');
  assert.strictEqual(await page.inputValue('#t'), 'hiA', 'shift capitalises one letter');
  await key('a');
  assert.strictEqual(await page.inputValue('#t'), 'hiAa');
  await key('space'); await key('123'); await key('#'); await key('ABC');
  assert.strictEqual(await page.inputValue('#t'), 'hiAa #');
  await key('⌫');
  assert.strictEqual(await page.inputValue('#t'), 'hiAa ');
  assert.ok(events >= 6, 'the page hears every key as an input event: ' + events);
  await key('↵');
  assert.strictEqual(enters, 1, 'Enter reaches the page handler');
  assert.strictEqual(await shown(), true);

  await page.focus('#n');
  assert.ok(await page.$('.osk--num'), 'a number box gets the number pad');
  await key('1'); await key('2'); await key('.'); await key('5');
  assert.strictEqual(await page.inputValue('#n'), '12.5');
  await key('⌫');                       // "12." is not yet a number, so the box shows nothing until the next digit
  await key('7');
  assert.strictEqual(await page.inputValue('#n'), '12.7');
  await key('C');
  assert.strictEqual(await page.inputValue('#n'), '');

  await page.focus('#a');
  await key('z'); await key('↵'); await key('y');
  assert.strictEqual(await page.inputValue('#a'), 'z\ny', 'Enter in a text area is a new line');

  await page.click('.osk [data-k="hide"]');
  assert.strictEqual(await shown(), false, 'Hide closes it');
  await page.tap('#t');
  assert.strictEqual(await shown(), true, 'tapping the box again brings it back');

  for (const id of ['r', 'x', 'k']) {
    await page.focus('#' + id);
    assert.strictEqual(await shown(), false, id + ' must not show the keyboard');
  }
  await page.focus('#c');
  assert.strictEqual(await shown(), false, 'a checkbox does not');

  await page.focus('#t');
  const pad = await page.evaluate(() => document.body.style.paddingBottom);
  assert.ok(parseInt(pad, 10) > 100, 'the page makes room so the box is not covered: ' + pad);

  await b.close();
  console.log('touch keyboard: all checks passed');
})().catch((e) => { console.error(e); process.exit(1); });
