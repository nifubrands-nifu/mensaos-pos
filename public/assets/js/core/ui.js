// Small shared helpers for the Phase 9b pages: escaping, toasts, API calls with idempotency keys, and a form dialog.
(function () {
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = m => { if (window.Toast) window.Toast.show(m); else alert(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);

  async function api(method, url, body) {
    const k = key();
    for (let attempt = 0; attempt < 3; attempt++) {
      let res;
      try {
        res = await fetch(url, {
          method,
          headers: Object.assign({ Accept: 'application/json', 'Idempotency-Key': k }, body ? { 'Content-Type': 'application/json' } : {}),
          body: body ? JSON.stringify(body) : undefined,
        });
      } catch (e) { await new Promise(r => setTimeout(r, 500 * (attempt + 1))); continue; }
      if (res.status === 401) { window.location.href = '/'; return { ok: false }; }
      const data = await res.json().catch(() => ({}));
      data.http = res.status;
      if (!data.ok && !data.error && data.errors) data.error = Object.values(data.errors)[0][0];
      return data;
    }
    return { ok: false, error: 'The connection was lost. Check before trying again.' };
  }

  // fields: {name, label, type (text|number|password|select|textarea|date|datetime-local), options:[[v,l]], value, required}
  function ask(title, intro, fields, okLabel) {
    return new Promise(resolve => {
      const ov = document.createElement('div');
      ov.className = 'modal-overlay';
      ov.innerHTML = `<form class="modal-card"><h3>${esc(title)}</h3>${intro || ''}
        ${fields.map(f => f.type === 'select'
          ? `<label>${esc(f.label)}<select name="${f.name}">${f.options.map(o => `<option value="${esc(o[0])}" ${String(o[0]) === String(f.value) ? 'selected' : ''}>${esc(o[1])}</option>`).join('')}</select></label>`
          : f.type === 'textarea'
            ? `<label>${esc(f.label)}<textarea name="${f.name}" rows="4">${esc(f.value || '')}</textarea></label>`
            : `<label>${esc(f.label)}<input name="${f.name}" type="${f.type || 'text'}" ${f.type === 'number' ? 'step="0.01" min="0"' : ''} autocomplete="off" value="${esc(f.value == null ? '' : f.value)}"></label>`).join('')}
        <div class="pl-row"><button class="pl-btn primary" type="submit">${esc(okLabel || 'Save')}</button><button class="pl-btn" type="button" data-x>Cancel</button></div></form>`;
      document.body.appendChild(ov);
      const done = v => { ov.remove(); resolve(v); };
      ov.querySelector('[data-x]').addEventListener('click', () => done(null));
      ov.querySelector('form').addEventListener('submit', e => {
        e.preventDefault();
        const out = {};
        new FormData(e.target).forEach((v, k) => { out[k] = String(v).trim(); });
        done(out);
      });
      const first = ov.querySelector('input,select,textarea'); if (first) first.focus();
    });
  }

  // Runs a call; if the server asks for a confirming PIN, asks for it once and retries with authorizer_pin.
  async function confirmed(method, url, body) {
    let r = await api(method, url, body);
    if (r.authorization_required) {
      const p = await ask('Confirmation needed', `<p>${esc(r.error || 'Someone with permission must confirm.')}</p>`, [{ name: 'pin', label: 'PIN', type: 'password' }], 'Confirm');
      if (!p) return null;
      r = await api(method, url, Object.assign({}, body, { authorizer_pin: p.pin }));
    }
    return r;
  }

  const when = iso => iso ? new Date(iso).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'short' }) : '';
  window.UI = { esc, toast, api, ask, confirmed, key, when };
})();
