// MensaOS POS — sign-in extras: send an unconnected till to first-run setup. Signing in is by PIN only.
(function () {
  // A till that has never been connected to the server must be set up first.
  fetch('api/install/status', { headers: { Accept: 'application/json' } }).then(r => r.json()).then(s => {
    if (s && s.ok && s.configured === false) window.location.replace('setup');
  }).catch(() => { /* offline or static preview: stay on the sign-in page */ });
})();
