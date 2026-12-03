// Minimal toast helper: window.Toast.show(message, {ms})
(function () {
  let box;
  function ensure() {
    if (box) return box;
    box = document.createElement('div');
    box.setAttribute('role', 'status');
    box.style.cssText = 'position:fixed;left:50%;bottom:72px;transform:translateX(-50%);z-index:9999;display:flex;flex-direction:column;gap:8px;align-items:center;pointer-events:none';
    document.body.appendChild(box);
    return box;
  }
  window.Toast = {
    show(message, opts) {
      const ms = (opts && opts.ms) || 2800;
      const el = document.createElement('div');
      el.textContent = message;
      el.style.cssText = 'background:#0e1a2b;color:#F3F9FC;padding:10px 16px;border-radius:8px;font:500 13px Inter,sans-serif;box-shadow:0 4px 14px rgba(0,0,0,.25)';
      ensure().appendChild(el);
      setTimeout(() => el.remove(), ms);
    },
  };
})();
