// MensaOS POS — barcode scanner (keyboard wedge). USB and Bluetooth scanners type the code very fast and finish with Enter.
// A burst of 4+ characters, each under 50 ms apart, ending in Enter is a scan; it is announced as a "pos:scan" event
// and nothing is typed into the page. Typing by hand is never that fast, so ordinary typing is left alone, and
// scanning while a text box has focus types into the box as usual.
(function () {
  if (window.__posScannerInstalled) return;
  window.__posScannerInstalled = true;
  var MAX_GAP = 50, MIN_LEN = 4, buf = '', last = 0, reported = 0;

  function inField(el) { return el && /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName) || (el && el.isContentEditable); }

  document.addEventListener('keydown', function (e) {
    if (e.ctrlKey || e.altKey || e.metaKey) return;
    var now = Date.now();
    if (e.key === 'Enter') {
      var code = buf; buf = '';
      if (code.length >= MIN_LEN && now - last <= MAX_GAP * 2 && !inField(document.activeElement)) {
        e.preventDefault();
        document.dispatchEvent(new CustomEvent('pos:scan', { detail: { code: code } }));
        if (now - reported > 60000) { reported = now; fetch('/api/scanner/seen', { method: 'POST' }).catch(function () {}); }
      }
      return;
    }
    if (e.key.length !== 1) return;
    if (now - last > MAX_GAP) buf = '';
    buf += e.key; last = now;
  }, true);

  // Order screen helper: look the code up and hand the item to the page.
  window.PosScanner = {
    onScan: function (handler) {
      document.addEventListener('pos:scan', function (ev) {
        var code = ev.detail.code;
        fetch('/api/catalog/barcode/' + encodeURIComponent(code)).then(function (r) { return r.json(); }).then(function (b) {
          handler(b && b.ok ? { ok: true, item: b.item, code: code } : { ok: false, code: code, error: (b && b.error) || 'No item has that barcode.' });
        }).catch(function () { handler({ ok: false, code: code, error: 'The till could not look that barcode up.' }); });
      });
    }
  };
})();
