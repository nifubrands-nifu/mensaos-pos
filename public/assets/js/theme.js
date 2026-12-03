/*
 * POS look and feel from the Back Office. Loaded in <head> of every page.
 * The last theme is kept on this device, so a till that starts with no network still looks right; the server's answer replaces it
 * as soon as it arrives. A theme only ever sets CSS variables on <html>, so a broken theme can never hide a button.
 */
(function () {
  'use strict';
  var KEY = 'pos.theme.v1';
  var set = [];

  function apply(t) {
    var root = document.documentElement;
    set.forEach(function (k) { root.style.removeProperty(k); });
    set = [];
    var css = (t && t.css) || {};
    Object.keys(css).forEach(function (k) {
      if (!/^--[a-z0-9-]+$/.test(k)) return;
      var v = String(css[k]);
      if (/[;{}<>]|url\(|expression/i.test(v)) return;   // values are colours, sizes and font names only
      root.style.setProperty(k, v);
      set.push(k);
    });
    root.setAttribute('data-theme', (t && t.preset) || 'classic');
    window.PosTheme = t || null;
    try { window.dispatchEvent(new Event('pos-theme')); } catch (e) { /* old browser */ }
  }

  try {
    var cached = JSON.parse(localStorage.getItem(KEY) || 'null');
    if (cached && cached.css) apply(cached);
  } catch (e) { /* private mode or bad data: use the defaults */ }

  if (!window.fetch) return;
  fetch('/api/theme', { cache: 'no-cache', credentials: 'same-origin' })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (t) {
      if (!t || !t.css) return;
      if (!window.PosTheme || window.PosTheme.version !== t.version) apply(t);
      try { localStorage.setItem(KEY, JSON.stringify(t)); } catch (e) { /* storage full */ }
    })
    .catch(function () { /* offline: keep the cached theme */ });
})();
