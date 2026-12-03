// Shows the one-line message the previous screen left behind (for example "Sent to the kitchen.") and clears it.
(function () {
  let m = null;
  try { m = sessionStorage.getItem('posFlash'); if (m) sessionStorage.removeItem('posFlash'); } catch (e) { return; }
  if (!m) return;
  window.addEventListener('load', function () {
    if (window.Toast && window.Toast.show) window.Toast.show(m);
  });
})();
