// MensaOS POS — Out of Stock List behaviour
// The list is the out_of_stock table (api/out-of-stock); the classifier on
// the right is built from the catalog (api/catalog/categories). The Order
// Screen reads the same list, so what is marked here is what stops being
// sellable there. balance null = fully out of stock.

(function () {

  // Fallback colour for a category with none set in the catalog.
  const DEFAULT_COLOR = '#6B7280';

  let CLASSIFIER = [];   // [{ name, color, light, items: [{ id, name }] }]
  let OOS_LIST = [];     // [{ item_id, name, set_by, updated_at, balance }]
  const ITEM_ID_BY_NAME = new Map();

  const oosRows = document.getElementById('oosRows');
  const classifierBody = document.getElementById('classifierBody');
  const classifierBackBtn = document.getElementById('classifierBackBtn');
  const clearAllBtn = document.getElementById('clearAllBtn');

  function stamp(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    return d.toLocaleDateString('en-US') + ' ' + d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
  }

  function esc(t) {
    return String(t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }

  function toast(msg) { if (window.Toast) window.Toast.show(msg); else alert(msg); }

  async function api(method, url, body) {
    const opts = { method, headers: { Accept: 'application/json' } };
    if (body !== undefined) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    const res = await fetch(url, opts);
    if (res.status === 401) { window.location.href = '/'; throw new Error('unauthenticated'); }
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.ok === false) throw new Error(data.error || ('HTTP ' + res.status));
    return data;
  }

  function findEntry(name) {
    return OOS_LIST.find(o => o.name === name);
  }

  async function reloadList() {
    const data = await api('GET', 'api/out-of-stock');
    OOS_LIST = data.entries;
    renderTable();
    renderClassifierItemState();
  }

  // ---------------- Left table ----------------
  function renderTable() {
    if (!OOS_LIST.length) {
      oosRows.innerHTML = `<tr class="empty-row"><td colspan="5">No items currently out of stock.</td></tr>`;
      return;
    }
    oosRows.innerHTML = OOS_LIST.map(entry => `
      <tr>
        <td>${esc(entry.name)}</td>
        <td>${esc(entry.set_by || '')}</td>
        <td>${esc(stamp(entry.updated_at))}</td>
        <td class="balance-cell">${entry.balance != null ? esc(Number(entry.balance)) : 'Out of stock list'}</td>
        <td class="delete-cell"><button class="delete-btn" data-remove="${entry.item_id}">Delete</button></td>
      </tr>
    `).join('');

    oosRows.querySelectorAll('[data-remove]').forEach(btn => {
      btn.addEventListener('click', () => removeItem(Number(btn.dataset.remove)));
    });
  }

  async function removeItem(itemId) {
    try {
      await api('DELETE', `api/out-of-stock/${itemId}`);
      await reloadList();
    } catch (e) { toast('Could not update the list: ' + e.message); }
  }

  clearAllBtn.addEventListener('click', async () => {
    if (!OOS_LIST.length) return;
    if (!(await PosModal.confirm({ title: 'Clear the list?', message: 'Every item on the out of stock list becomes available again.', okLabel: 'Clear list', danger: true }))) return;
    try {
      await api('DELETE', 'api/out-of-stock');
      await reloadList();
    } catch (e) { toast('Could not clear the list: ' + e.message); }
  });

  // ---------------- Right classifier ----------------
  function flattenItems(nodes, out, seen) {
    nodes.forEach(n => {
      if (n.type === 'item') {
        if (!seen.has(n.id)) { seen.add(n.id); out.push({ id: n.id, name: n.name }); }
      } else {
        flattenItems(n.children, out, seen);
      }
    });
    return out;
  }

  function buildClassifier(tree) {
    const rootItems = tree.filter(n => n.type === 'item');
    const groups = tree.filter(n => n.type === 'category').map(cat => ({
      name: cat.name,
      color: cat.color || DEFAULT_COLOR,
      light: !!cat.light,
      items: flattenItems(cat.children, [], new Set()),
    }));
    if (rootItems.length) {
      groups.push({ name: 'Other', color: DEFAULT_COLOR, light: false, items: rootItems.map(i => ({ id: i.id, name: i.name })) });
    }
    CLASSIFIER = groups;
    ITEM_ID_BY_NAME.clear();
    groups.forEach(g => g.items.forEach(i => ITEM_ID_BY_NAME.set(i.name, i.id)));
  }

  function renderCategories() {
    classifierBackBtn.style.visibility = 'hidden';
    classifierBody.innerHTML = CLASSIFIER.map((cat, idx) => `
      <div class="cat-row ${cat.light ? 'is-light' : ''}" style="background:${esc(cat.color)};" data-cat="${idx}">
        ${esc(cat.name)}
      </div>
    `).join('');
    classifierBody.querySelectorAll('[data-cat]').forEach(row => {
      row.addEventListener('click', () => renderCategoryItems(Number(row.dataset.cat)));
    });
  }

  function renderCategoryItems(catIdx) {
    const cat = CLASSIFIER[catIdx];
    classifierBackBtn.style.visibility = 'visible';
    classifierBackBtn.onclick = renderCategories;
    classifierBody.innerHTML = `<div class="item-grid">` + cat.items.map(item => `
      <button class="item-tile ${findEntry(item.name) ? 'is-listed' : ''}" data-item="${esc(item.name)}">${esc(item.name)}</button>
    `).join('') + `</div>`;
    classifierBody.querySelectorAll('[data-item]').forEach(btn => {
      btn.addEventListener('click', () => openBalanceModal(btn.dataset.item));
    });
  }

  function renderClassifierItemState() {
    classifierBody.querySelectorAll('[data-item]').forEach(btn => {
      btn.classList.toggle('is-listed', !!findEntry(btn.dataset.item));
    });
  }

  // ---------------- Balance modal ----------------
  const overlay = document.getElementById('oosOverlay');
  const display = document.getElementById('oosDisplay');
  const modalItemName = document.getElementById('modalItemName');
  let activeItem = null;
  let entryValue = '';

  function openBalanceModal(name) {
    activeItem = name;
    const existing = findEntry(name);
    entryValue = existing && existing.balance != null ? String(Number(existing.balance)) : '';
    modalItemName.textContent = `Item: ${name}`;
    updateDisplay();
    overlay.classList.add('is-open');
  }
  function closeModal() {
    overlay.classList.remove('is-open');
    activeItem = null;
  }
  function updateDisplay() {
    display.textContent = entryValue === '' ? '0' : entryValue;
  }

  document.getElementById('oosKeypad').addEventListener('click', (e) => {
    const btn = e.target.closest('.oos-key');
    if (!btn) return;
    const key = btn.dataset.key;
    if (key === 'back') {
      entryValue = entryValue.slice(0, -1);
    } else if (key === '.' && entryValue.includes('.')) {
      // ignore duplicate decimal point
    } else if (entryValue.length < 7) {
      entryValue += key;
    }
    updateDisplay();
  });

  document.getElementById('oosOkBtn').addEventListener('click', () => {
    if (!activeItem) return closeModal();
    const num = parseFloat(entryValue);
    const name = activeItem;
    closeModal();
    if (!isNaN(num)) upsertEntry(name, num);
  });

  document.getElementById('markOutBtn').addEventListener('click', () => {
    if (!activeItem) return;
    const name = activeItem;
    closeModal();
    upsertEntry(name, null); // null balance = fully out of stock
  });

  document.getElementById('clearItemBtn').addEventListener('click', () => {
    if (!activeItem) return;
    const id = ITEM_ID_BY_NAME.get(activeItem);
    closeModal();
    if (id) removeItem(id);
  });

  document.getElementById('oosCancelBtn').addEventListener('click', closeModal);
  overlay.addEventListener('click', (e) => { if (e.target === overlay) closeModal(); });

  async function upsertEntry(name, balance) {
    const id = ITEM_ID_BY_NAME.get(name);
    if (!id) return;
    try {
      await api('PUT', `api/out-of-stock/${id}`, { balance });
      await reloadList();
    } catch (e) { toast('Could not save: ' + e.message); }
  }

  // ---------------- Init ----------------
  async function init() {
    try {
      const [tree] = await Promise.all([api('GET', 'api/catalog/categories'), reloadList()]);
      buildClassifier(tree.tree);
      renderCategories();
    } catch (e) {
      classifierBody.innerHTML = '<p style="padding:16px;color:#fff">The list could not be loaded. Reload the page to try again.</p>';
    }
  }
  init();
})();
