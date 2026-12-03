// MensaOS POS — Plugins screen. Lists plugin folders, installs, configures, tests and enables them.
// Secrets are never sent back by the server: a secret field shows "saved" and a blank box keeps it.

(function () {
  const list = document.getElementById('plList');
  const problemsEl = document.getElementById('plProblems');
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = m => { if (window.Toast) window.Toast.show(m); else alert(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);

  async function api(method, url, body) {
    const res = await fetch(url, {
      method,
      headers: Object.assign({ Accept: 'application/json', 'Idempotency-Key': key() }, body ? { 'Content-Type': 'application/json' } : {}),
      body: body ? JSON.stringify(body) : undefined,
    });
    if (res.status === 401) { window.location.href = '/'; throw new Error('unauthenticated'); }
    if (res.status === 403) { toast('Only a manager can manage plugins.'); throw new Error('forbidden'); }
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.ok === false) throw new Error(data.error || data.message || ('HTTP ' + res.status));
    return data;
  }

  const health = p => {
    if (!p.installed) return '<span class="badge warn">Not installed</span>';
    if (p.present === false) return '<span class="badge err">Folder missing</span>';
    if (p.health === 'ok') return '<span class="badge on">Working</span>';
    if (p.health === 'error') return '<span class="badge err">Problem</span>';
    return '<span class="badge">Not tested</span>';
  };

  function fieldHTML(f) {
    const label = esc(f.label) + (f.required ? ' *' : '');
    if (f.type === 'select') {
      return `<label>${label}<select data-key="${esc(f.key)}">${(f.options || []).map(o => `<option ${String(f.value) === String(o) ? 'selected' : ''}>${esc(o)}</option>`).join('')}</select></label>`;
    }
    if (f.type === 'boolean') {
      return `<label>${label}<select data-key="${esc(f.key)}"><option value="1" ${f.value ? 'selected' : ''}>Yes</option><option value="0" ${f.value ? '' : 'selected'}>No</option></select></label>`;
    }
    if (f.type === 'secret') {
      return `<label>${label}<input type="password" autocomplete="new-password" data-key="${esc(f.key)}" placeholder="${f.is_set ? 'Saved. Leave empty to keep it.' : ''}"></label>`;
    }
    return `<label>${label}<input type="${f.type === 'number' ? 'number' : 'text'}" data-key="${esc(f.key)}" value="${esc(f.value)}"></label>`;
  }

  function card(p) {
    const el = document.createElement('section');
    el.className = 'pl-card';
    el.dataset.id = p.id;
    if (!p.installed) {
      el.innerHTML = `<div class="pl-head"><div><h2>${esc(p.name)}</h2><small>v${esc(p.version)} · ${esc(p.type)}</small></div>${health(p)}</div>
        <small>${esc(p.description || '')}</small>
        <div class="pl-row"><button class="pl-btn primary" data-do="install">Install</button></div>`;
      return el;
    }
    const hasFields = (p.fields || []).length > 0;
    el.innerHTML = `
      <div class="pl-head"><div><h2>${esc(p.name)}</h2><small>v${esc(p.version)} · ${esc(p.type)}${p.enabled ? '' : ' · switched off'}</small></div>
        <div class="pl-row">${p.enabled ? '<span class="badge on">On</span>' : '<span class="badge">Off</span>'}${health(p)}</div></div>
      <small>${esc(p.description || '')}</small>
      ${p.health_message ? `<div class="pl-msg ${p.health === 'error' ? 'bad' : 'good'}">${esc(p.health_message)}</div>` : ''}
      ${hasFields ? `<div class="pl-form">${p.fields.map(fieldHTML).join('')}</div>` : '<small>No settings needed.</small>'}
      ${(p.capabilities || []).includes('webhook') || p.webhook_url ? `<div><small>Callback address (give it to the provider if asked):</small><div class="pl-url">${esc(p.webhook_url)}</div></div>` : ''}
      <div class="pl-row">
        ${hasFields ? '<button class="pl-btn primary" data-do="save">Save settings</button>' : ''}
        <button class="pl-btn" data-do="test">Test connection</button>
        ${(p.actions || []).map(a => `<button class="pl-btn" data-do="action" data-action="${esc(a.id)}">${esc(a.label)}</button>`).join('')}
        <button class="pl-btn" data-do="toggle">${p.enabled ? 'Switch off' : 'Switch on'}</button>
      </div>`;
    return el;
  }

  function collect(el) {
    const out = {};
    el.querySelectorAll('[data-key]').forEach(i => { out[i.dataset.key] = i.value; });
    return out;
  }

  async function run(el, fn) {
    const btns = el.querySelectorAll('button');
    btns.forEach(b => { b.disabled = true; });
    try { await fn(); } catch (e) { if (!['unauthenticated', 'forbidden'].includes(e.message)) toast(e.message); }
    btns.forEach(b => { b.disabled = false; });
  }

  let PLUGINS = [];
  function replace(p) {
    const i = PLUGINS.findIndex(x => x.id === p.id);
    if (i >= 0) PLUGINS[i] = p; else PLUGINS.push(p);
    const old = list.querySelector(`[data-id="${CSS.escape(p.id)}"]`);
    const fresh = card(p);
    if (old) old.replaceWith(fresh); else list.appendChild(fresh);
  }

  list.addEventListener('click', e => {
    const b = e.target.closest('button[data-do]');
    if (!b) return;
    const el = b.closest('.pl-card');
    const id = el.dataset.id;
    const plugin = PLUGINS.find(x => x.id === id);
    run(el, async () => {
      switch (b.dataset.do) {
        case 'install': {
          const d = await api('POST', `api/plugins/${id}/install`, {});
          replace(d.plugin); toast(`${d.plugin.name} installed. Enter its settings, then switch it on.`); break;
        }
        case 'save': {
          const d = await api('POST', `api/plugins/${id}/configure`, { settings: collect(el) });
          replace(d.plugin); toast(d.changed && d.changed.length ? 'Settings saved.' : 'Nothing changed.'); break;
        }
        case 'test': {
          // Test what is on screen: save first so the test uses the same values.
          if ((plugin.fields || []).length) await api('POST', `api/plugins/${id}/configure`, { settings: collect(el) });
          const d = await api('POST', `api/plugins/${id}/test`, {});
          replace(d.plugin); toast(d.test.message); break;
        }
        case 'action': {
          if ((plugin.fields || []).length) await api('POST', `api/plugins/${id}/configure`, { settings: collect(el) });
          const d = await api('POST', `api/plugins/${id}/actions/${b.dataset.action}`, {});
          replace(d.plugin); toast(d.action.message); break;
        }
        case 'toggle': {
          if (plugin.enabled && !(await PosModal.confirm({ title: `Switch off ${plugin.name}?`, message: 'Guests will not be able to pay with it until you switch it back on.', okLabel: 'Switch off', danger: true }))) break;
          const d = await api('POST', `api/plugins/${id}/enable`, { enabled: !plugin.enabled });
          replace(d.plugin); break;
        }
      }
    });
  });

  async function load() {
    try {
      const d = await api('GET', 'api/plugins');
      PLUGINS = d.plugins;
      list.innerHTML = '';
      PLUGINS.forEach(p => list.appendChild(card(p)));
      if (!PLUGINS.length) list.innerHTML = '<p style="color:#fff">No plugin folders found in <code>plugins/</code>.</p>';
      const probs = d.problems || [];
      problemsEl.style.display = probs.length ? 'block' : 'none';
      problemsEl.innerHTML = probs.map(p => esc(typeof p === 'string' ? p : (p.folder ? p.folder + ': ' : '') + (p.message || JSON.stringify(p)))).join('<br>');
    } catch (e) {
      list.innerHTML = `<p style="color:#fff">The plugins could not be loaded${e.message === 'forbidden' ? ': only a manager can open this page' : ''}.</p>`;
    }
  }
  load();
})();
