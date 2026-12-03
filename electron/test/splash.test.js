'use strict';
const test = require('node:test');
const assert = require('node:assert');
const { createSplash } = require('../src/splash');

function fake() {
  const made = [];
  class BW {
    constructor(o) { this.o = o; this.closed = false; this.webContents = { executeJavaScript: (js) => { (this.js ||= []).push(js); return Promise.resolve(); } }; made.push(this); }
    once() {} loadFile() { return Promise.resolve(); } isDestroyed() { return this.closed; } close() { this.closed = true; } show() {}
  }
  return { BW, made };
}

test('the splash stays up for the minimum time, then closes', () => {
  const { BW, made } = fake(); let t = 1000; const timers = [];
  const s = createSplash({ BrowserWindow: BW, minMs: 1500, now: () => t, setTimer: (fn, ms) => timers.push([fn, ms]) });
  s.open(); t = 1400; s.close();
  assert.strictEqual(timers[0][1], 1100, 'waits out the rest of the minimum');
  timers[0][0]();
  assert.ok(made[0].closed);
});

test('closing twice or before opening is harmless, and opening twice makes one window', () => {
  const { BW, made } = fake(); const timers = [];
  const s = createSplash({ BrowserWindow: BW, setTimer: (fn, ms) => timers.push([fn, ms]) });
  s.close(); s.open(); s.open(); s.close(); s.close();
  assert.strictEqual(made.length, 1);
  assert.strictEqual(timers.length, 1);
});

test('status text is passed safely', () => {
  const { BW, made } = fake();
  const s = createSplash({ BrowserWindow: BW }); s.open(); s.status('Starting "the" till');
  assert.ok(made[0].js.some((j) => j === 'setStatus("Starting \\"the\\" till")'));
});
