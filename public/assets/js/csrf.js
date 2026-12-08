// MensaOS POS — CSRF shim for Laravel.
//
// The POS pages are static HTML calling /api/* with fetch(). Laravel protects
// those POST routes with CSRF, so this script wraps window.fetch once and
// adds the X-XSRF-TOKEN header (read from the XSRF-TOKEN cookie Laravel sets)
// to every same-origin non-GET request. If the cookie isn't there yet (first
// visit), it primes it with GET /api/csrf first.
//
// It also sends the employee back to the PIN screen when the server reports
// that their attendance ended (clock-out) while a POS page was still open.
//
// Load it BEFORE any other script on every page.
(function () {
  if (window.__posCsrfInstalled) return;
  window.__posCsrfInstalled = true;

  const rawFetch = window.fetch.bind(window);

  // A phone or second till paired with the main till carries its device token on every request to it (see /api/hub/pair).
  function deviceToken() { try { return localStorage.getItem('posDeviceToken') || ''; } catch (e) { return ''; } }
  function nativeFetch(input, init) {
    const url = typeof input === 'string' ? input : (input && input.url) || '';
    const tok = deviceToken();
    if (!tok || !isSameOrigin(url)) return rawFetch(input, init);
    const headers = new Headers((init && init.headers) || (input && input.headers) || {});
    headers.set('X-Device-Token', tok);
    return rawFetch(input, Object.assign({}, init || {}, { headers }));
  }

  function readCookie(name) {
    const m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : null;
  }

  function isSameOrigin(url) {
    try { return new URL(url, window.location.href).origin === window.location.origin; }
    catch (e) { return false; }
  }

  function watchAttendance(res, url) {
    if (res.status === 401 && isSameOrigin(url) && url.indexOf('api/attendance/') === -1) {
      res.clone().json().then(function (body) {
        if (body && body.code === 'ATTENDANCE_REQUIRED') window.location.href = '/';
      }).catch(function () {});
    }
    return res;
  }

  window.fetch = async function (input, init) {
    const response = await sendWithCsrf(input, init);
    return watchAttendance(response, typeof input === 'string' ? input : (input && input.url) || '');
  };

  async function sendWithCsrf(input, init) {
    init = init || {};
    const method = String(init.method || (input && input.method) || 'GET').toUpperCase();
    const url = typeof input === 'string' ? input : (input && input.url) || '';

    if (['GET', 'HEAD', 'OPTIONS'].includes(method) || !isSameOrigin(url)) {
      return nativeFetch(input, init);
    }

    let token = readCookie('XSRF-TOKEN');
    if (!token) {
      try { await nativeFetch('/api/csrf', { credentials: 'same-origin' }); } catch (e) { /* offline demo mode */ }
      token = readCookie('XSRF-TOKEN');
    }

    const headers = new Headers(init.headers || (input && input.headers) || {});
    if (token) headers.set('X-XSRF-TOKEN', token);
    if (!headers.has('Accept')) headers.set('Accept', 'application/json');
    const send = (h) => nativeFetch(input, Object.assign({}, init, { headers: h, credentials: 'same-origin' }));
    let res = await send(headers);
    if (res.status === 419) {   // the page was open longer than the token: get a fresh one and repeat the request once, silently
      try { await nativeFetch('/api/csrf', { credentials: 'same-origin' }); } catch (e) { return res; }
      const fresh = readCookie('XSRF-TOKEN');
      if (fresh) { const h2 = new Headers(headers); h2.set('X-XSRF-TOKEN', fresh); res = await send(h2); }
    }
    return res;
  }

  // Keep the till syncing with the Back Office while any page is open (the server decides if a run is due). With the background scheduler
  // running the page asks every 30 seconds; without it every 8 seconds, so changes still arrive within seconds. A small light shows the state.
  var tickEvery = 30000, tickTimer = null, dot = null;
  var COLORS = { green: '#2e9e5b', amber: '#e0a21b', red: '#d64545' };
  var WORDS = { green: 'Connected: everything is sent', amber: 'Connected: sales waiting to be sent', red: 'Back Office not reachable: the till keeps selling and sends everything when it is back' };
  function light(r) {
    if (!r || !COLORS[r.light]) { if (dot) dot.style.display = 'none'; return; }
    if (!dot) {
      dot = document.createElement('div');
      dot.setAttribute('aria-live', 'polite');
      dot.style.cssText = 'position:fixed;left:8px;bottom:8px;z-index:2147483000;width:12px;height:12px;border-radius:50%;box-shadow:0 0 0 2px #fff,0 0 4px rgba(0,0,0,.4);cursor:default;opacity:.9';
      (document.body || document.documentElement).appendChild(dot);
    }
    dot.style.display = 'block';
    dot.style.background = COLORS[r.light];
    var n = r.queued > 0 ? ' (' + r.queued + ' waiting)' : '';
    dot.title = WORDS[r.light] + n + (r.since ? '. Last contact ' + new Date(r.since).toLocaleTimeString() : '');
  }
  function syncTick() {
    if (document.hidden && !window.__posKeepSyncing) return;
    rawFetch('/api/sync/tick', { method: 'POST', credentials: 'same-origin', headers: Object.assign({ Accept: 'application/json' }, deviceToken() ? { 'X-Device-Token': deviceToken() } : {}, readCookie('XSRF-TOKEN') ? { 'X-XSRF-TOKEN': readCookie('XSRF-TOKEN') } : {}) })
      .then(function (res) { return res.json(); })
      .then(function (r) {
        light(r);
        var want = r && r.scheduler === false ? 8000 : 30000;
        if (want !== tickEvery) { tickEvery = want; clearInterval(tickTimer); tickTimer = setInterval(syncTick, tickEvery); }
      }).catch(function () { light({ light: 'red', queued: 0 }); });
  }
  setTimeout(syncTick, 3000);
  tickTimer = setInterval(syncTick, tickEvery);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) syncTick(); });
})();
