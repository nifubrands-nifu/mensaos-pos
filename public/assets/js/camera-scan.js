// MensaOS POS — scan a QR code or barcode with the device camera. A hit is announced as the same "pos:scan" event a
// hand scanner raises (scanner.js), so the sell screen adds the item exactly as before. The camera needs a secure
// address (https or localhost) and a browser that can read codes (BarcodeDetector: Chrome/Edge on Android, ChromeOS, macOS).
// Where it cannot, the window still takes a typed code and says so. QR codes that hold a link use the last part of the link.
(function () {
  'use strict';
  if (window.PosCameraScan) return;

  const style = document.createElement('style');
  style.textContent = `
  .cs-ov{position:fixed;inset:0;background:rgba(10,20,30,.78);z-index:2147482000;display:grid;place-items:center;padding:12px}
  .cs-card{background:#fff;border-radius:12px;width:min(560px,100%);padding:14px;display:grid;gap:10px}
  .cs-card h2{margin:0;font-size:18px}
  .cs-vid{position:relative;background:#000;border-radius:8px;overflow:hidden;aspect-ratio:4/3}
  .cs-vid video{width:100%;height:100%;object-fit:cover}
  .cs-frame{position:absolute;inset:18% 18%;border:3px solid #7fa86c;border-radius:10px;box-shadow:0 0 0 999px rgba(0,0,0,.25)}
  .cs-msg{font-size:14px;min-height:20px;color:#374151}.cs-msg.bad{color:#B42318}.cs-msg.good{color:#14602F;font-weight:700}
  .cs-row{display:flex;gap:8px}.cs-row input{flex:1;padding:10px;border:1px solid #cbd5e1;border-radius:6px;font-size:16px;min-width:0}
  .cs-btn{border:1px solid #cbd5e1;background:#fff;border-radius:6px;padding:10px 16px;font-weight:700;font-size:14px;cursor:pointer}
  .cs-btn.primary{background:#1d2733;color:#fff;border-color:#1d2733}`;
  document.head.appendChild(style);

  const FORMATS = ['qr_code', 'ean_13', 'ean_8', 'code_128', 'code_39', 'upc_a', 'upc_e', 'itf', 'codabar'];

  /** A link inside a QR code becomes its last path part (or a code=/sku= value); anything else is used as it is. */
  function normalise(raw) {
    const t = String(raw || '').trim();
    if (/^https?:\/\//i.test(t)) {
      try {
        const u = new URL(t);
        const q = u.searchParams.get('code') || u.searchParams.get('sku') || u.searchParams.get('barcode');
        if (q) return q.trim();
        const parts = u.pathname.split('/').filter(Boolean);
        if (parts.length) return decodeURIComponent(parts[parts.length - 1]);
      } catch (e) { /* keep the text */ }
    }
    return t;
  }

  function announce(code) {
    document.dispatchEvent(new CustomEvent('pos:scan', { detail: { code } }));
  }

  function open() {
    const ov = document.createElement('div');
    ov.className = 'cs-ov';
    ov.innerHTML = `<div class="cs-card" role="dialog" aria-modal="true" aria-label="Scan a code">
      <h2>Scan a QR code or barcode</h2>
      <div class="cs-vid"><video playsinline muted></video><div class="cs-frame"></div></div>
      <div class="cs-msg" aria-live="polite">Starting the camera…</div>
      <div class="cs-row"><input type="text" data-code placeholder="Or type the code" autocomplete="off" aria-label="Code"><button type="button" class="cs-btn" data-add>Add</button></div>
      <div class="cs-row" style="justify-content:flex-end"><button type="button" class="cs-btn primary" data-done>Done</button></div></div>`;
    document.body.appendChild(ov);
    const video = ov.querySelector('video'), msg = ov.querySelector('.cs-msg'), box = ov.querySelector('[data-code]');
    let stream = null, stopped = false, detector = null, lastCode = '', lastAt = 0, timer = null;
    const say = (t, cls) => { msg.textContent = t; msg.className = 'cs-msg' + (cls ? ' ' + cls : ''); };

    function close() {
      stopped = true; clearTimeout(timer);
      if (stream) stream.getTracks().forEach(t => t.stop());
      document.removeEventListener('keydown', onKey, true);
      ov.remove();
    }
    function onKey(e) { if (e.key === 'Escape') { e.stopPropagation(); close(); } }
    document.addEventListener('keydown', onKey, true);
    ov.querySelector('[data-done]').addEventListener('click', close);
    ov.addEventListener('click', e => { if (e.target === ov) close(); });
    const typed = () => { const c = normalise(box.value); if (!c) return; box.value = ''; announce(c); say('Added ' + c, 'good'); };
    ov.querySelector('[data-add]').addEventListener('click', typed);
    box.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); typed(); } });

    async function loop() {
      if (stopped) return;
      try {
        const found = await detector.detect(video);
        if (found && found.length) {
          const code = normalise(found[0].rawValue), now = Date.now();
          // keep scanning for more items, but the same code held in front of the camera counts once
          if (code && (code !== lastCode || now - lastAt > 2500)) {
            lastCode = code; lastAt = now;
            announce(code);
            say('Scanned ' + code, 'good');
            if (navigator.vibrate) navigator.vibrate(60);
          }
        }
      } catch (e) { /* a frame that cannot be read is skipped */ }
      timer = setTimeout(loop, 250);
    }

    (async () => {
      if (!window.BarcodeDetector) { say('This screen cannot read codes with the camera. Use a barcode scanner, or type the code below.', 'bad'); return; }
      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || (window.isSecureContext === false)) { say('The camera needs a secure address (https). Type the code below instead.', 'bad'); return; }
      try {
        let formats = FORMATS;
        if (BarcodeDetector.getSupportedFormats) { const ok = await BarcodeDetector.getSupportedFormats(); formats = FORMATS.filter(f => ok.includes(f)); }
        detector = new BarcodeDetector({ formats: formats.length ? formats : undefined });
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false });
        if (stopped) { stream.getTracks().forEach(t => t.stop()); return; }
        video.srcObject = stream; await video.play();
        say('Hold the code inside the frame. Scan as many as you need, then press Done.');
        loop();
      } catch (e) {
        say(e && e.name === 'NotAllowedError' ? 'Camera permission was refused. Allow it in the browser, or type the code below.' : 'The camera could not be started. Type the code below instead.', 'bad');
      }
    })();
  }

  window.PosCameraScan = { open, normalise };
})();
