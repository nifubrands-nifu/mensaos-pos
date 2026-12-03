'use strict';
// The splash shown while the till starts (PHP, database, gateway). It stays up at least `minMs` so it never just flashes, and closes when the till window has something to show.
const path = require('path');

function createSplash({ BrowserWindow, version = '', minMs = 1500, now = Date.now, setTimer = setTimeout } = {}) {
  let w = null; let openedAt = 0; let closing = false;
  const alive = () => w && !w.isDestroyed();

  return {
    open() {
      if (alive()) return w;
      openedAt = now(); closing = false;
      w = new BrowserWindow({
        width: 520, height: 340, frame: false, resizable: false, movable: true, minimizable: false, maximizable: false, fullscreenable: false,
        center: true, skipTaskbar: true, alwaysOnTop: true, show: false, backgroundColor: '#072D59',
        webPreferences: { contextIsolation: true, nodeIntegration: false, sandbox: true },
      });
      w.once('ready-to-show', () => alive() && w.show());
      w.loadFile(path.join(__dirname, '..', 'ui', 'splash.html')).then(() => alive() && version && w.webContents.executeJavaScript(`setVersion(${JSON.stringify('v' + version)})`)).catch(() => {});
      return w;
    },
    status(text) {
      if (alive()) w.webContents.executeJavaScript(`setStatus(${JSON.stringify(String(text))})`).catch(() => {});
    },
    /** Close once it has been up for minMs; safe to call more than once or when it never opened. */
    close() {
      if (!alive() || closing) return;
      closing = true;
      const wait = Math.max(0, minMs - (now() - openedAt));
      setTimer(() => { if (alive()) w.close(); w = null; }, wait);
    },
  };
}

module.exports = { createSplash };
