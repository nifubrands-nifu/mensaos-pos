/* Splash screen: the logo on the brand colour while the till opens, once per window (so moving between screens stays instant).
   It cannot get stuck: it goes when the page has loaded, and in any case after 3.5 seconds. Any error here is swallowed. */
(function () {
  try {
    if (sessionStorage.getItem('pos.splash')) return;
    sessionStorage.setItem('pos.splash', '1');
  } catch (e) { /* no storage: show it, it still removes itself */ }
  try {
    var st = document.createElement('style');
    st.textContent = '#pos-splash{position:fixed;inset:0;z-index:2147483647;background:#072D59;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:22px;transition:opacity .35s ease}' +
      '#pos-splash.out{opacity:0;pointer-events:none}#pos-splash img{width:132px;height:132px;object-fit:contain}' +
      '#pos-splash b{color:#fff;font:600 20px/1 system-ui,Segoe UI,sans-serif;letter-spacing:.06em}' +
      '#pos-splash i{display:block;width:150px;height:4px;border-radius:2px;background:rgba(255,255,255,.2);overflow:hidden}' +
      '#pos-splash i:after{content:"";display:block;width:45%;height:100%;background:#fff;border-radius:2px;animation:pos-sp 1.1s ease-in-out infinite}' +
      '@keyframes pos-sp{0%{margin-left:-45%}100%{margin-left:100%}}';
    var el = document.createElement('div');
    el.id = 'pos-splash';
    el.innerHTML = '<img src="/assets/brand/icon-512.png" alt=""><b>MensaOS POS</b><i></i>';
    var root = document.documentElement;
    root.appendChild(st);
    root.appendChild(el);
    var t0 = Date.now(), gone = false;
    function hide() {
      if (gone) return; gone = true;
      el.className = 'out';
      setTimeout(function () { try { el.remove(); st.remove(); } catch (e) {} }, 450);
    }
    function soon() { setTimeout(hide, Math.max(0, 700 - (Date.now() - t0))); }
    if (document.readyState === 'complete') soon(); else window.addEventListener('load', soon);
    setTimeout(hide, 3500);
  } catch (e) { /* never block the till */ }
})();
