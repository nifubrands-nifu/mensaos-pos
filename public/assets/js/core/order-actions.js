// MensaOS POS — the order buttons shared by All Tables, By Waiter, Tabs and Take-out.
// Pick an order on the screen, then use: Open, Pay order, Guest bill, Delete (void) or Transfer.
// The server decides who may do what; when it wants someone with more rights it asks for their PIN.
//
//   OrderActions.init({ reload })                         wire the buttons (#actOpen #actPay #actBill #actVoid #actTransfer)
//   OrderActions.select({ order_id, label, type, total }) set (or null to clear) the picked order
//   OrderActions.bindGrid(el, { type, reload })           make .order-card[data-order] cards pickable (tap picks, double tap opens)
//   OrderActions.run('open'|'pay'|'bill'|'void'|'transfer')
(function () {
  if (window.OrderActions) return;
  const toast = m => { if (window.Toast) window.Toast.show(m); };
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);
  const BTN = { open: 'actOpen', pay: 'actPay', bill: 'actBill', void: 'actVoid', transfer: 'actTransfer' };
  let current = null, reload = () => window.location.reload(), busy = false;

  const style = document.createElement('style');
  style.textContent = `
    .action-icon.is-off{opacity:.38;cursor:pointer}
    .action-icon.is-off:hover{color:var(--navy-900)}
    .order-card.is-selected{outline:4px solid var(--gold-500,#FD6E88);outline-offset:2px;position:relative;z-index:1}
    .order-card[data-order]{touch-action:manipulation}`;
  document.head.appendChild(style);

  async function api(method, url, body) {
    for (let attempt = 0; attempt < 3; attempt++) {
      let res;
      try {
        res = await fetch(url, {
          method,
          headers: Object.assign({ Accept: 'application/json' }, body ? { 'Content-Type': 'application/json' } : {}, method !== 'GET' ? { 'Idempotency-Key': key() } : {}),
          body: body ? JSON.stringify(body) : undefined,
        });
      } catch (e) { await new Promise(r => setTimeout(r, 400 * (attempt + 1))); continue; }
      if (res.status === 401) { window.location.href = '/'; return { ok: false, redirected: true }; }
      const data = await res.json().catch(() => ({}));
      data.http = res.status;
      return data;
    }
    return { ok: false, error: 'The connection was lost. Nothing was changed: look at the order before trying again.' };
  }

  function select(sel) {
    current = sel && sel.order_id ? sel : null;
    Object.values(BTN).forEach(id => { const b = document.getElementById(id); if (b) b.classList.toggle('is-off', !current); });
    document.querySelectorAll('.order-card.is-selected').forEach(c => c.classList.remove('is-selected'));
    if (current) { const c = document.querySelector(`.order-card[data-order="${current.order_id}"]`); if (c) c.classList.add('is-selected'); }
    document.dispatchEvent(new CustomEvent('orderactions:select', { detail: current }));
  }

  const name = () => (current.type === 'tab' ? 'tab ' : current.type === 'take_out' ? 'take-out ' : current.type === 'table' ? 'table ' : 'order ') + current.label;

  // A change on the picked order: read the current revision, send it, ask for a PIN once if the server wants one.
  async function change(path, body, verb) {
    if (!current || busy) return null;
    busy = true;
    const id = current.order_id;
    try {
      const cur = await api('GET', `api/orders/${id}`);
      if (cur.redirected) return null;
      if (!cur.ok) { toast(cur.error || 'The order could not be read.'); return null; }
      const payload = Object.assign({}, body, { revision: cur.order.revision });
      let res = await api('POST', `api/orders/${id}/${path}`, payload);
      if (res.authorization_required) {
        const pin = await PosModal.pin({ message: res.error || 'Someone with permission must confirm. Enter their PIN.' });
        if (!pin) return null;
        res = await api('POST', `api/orders/${id}/${path}`, Object.assign({}, payload, { authorizer_pin: pin }));
      }
      if (!res.ok) {
        toast(res.code === 'REVISION_CONFLICT' ? 'Someone changed this order a moment ago. Look again and retry.' : (res.error || verb + ' did not work.'));
        await reload();
        return null;
      }
      return res;
    } finally { busy = false; }
  }

  const url = extra => `order-screen?order=${current.order_id}${current.type === 'table' ? '&table=' + encodeURIComponent(current.label) : ''}${extra || ''}`;

  const actions = {
    open() { window.location.href = url(); },

    pay() { window.location.href = url('&pay=1'); },   // the order screen opens the payment screen by itself

    async bill() {
      const detail = current.total ? ` Total ${current.total}.` : '';
      if (!(await PosModal.confirm({ title: `Print the bill for ${name()}?`, message: `The bill goes to the receipt printer and the order is locked for new items until it is paid or the bill is voided.${detail}`, okLabel: 'Print bill' }))) return;
      const res = await change('guest-bill', {}, 'Printing the bill');
      if (!res) return;
      toast(res.print_job && res.print_job.status === 'printed' ? 'Bill printed.' : 'Bill sent to the printer. It prints as soon as the printer answers.');
      if (window.DocViewer && res.print_job && current) await DocViewer.openIf('bill', current.order_id, { jobId: res.print_job.id, title: 'Bill' });
      await reload();
    },

    async void() {
      const reason = await PosModal.text({
        title: `Void ${name()}?`, message: 'This cancels the whole order and stops the kitchen. It cannot be undone, and an order that was paid must be refunded first. Needs permission: if you do not have it, a manager can confirm with their PIN.',
        label: 'Reason', required: true, requiredMessage: 'A reason is required.', okLabel: 'Void order', cancelLabel: 'Keep order',
        presets: ['Guest left', 'Ordered by mistake', 'Duplicate order', 'Wrong table', 'Manager decision'], maxLength: 200,
      });
      if (reason === null) return;
      const res = await change('void', { reason }, 'Voiding the order');
      if (!res) return;
      toast(`${name()[0].toUpperCase()}${name().slice(1)} voided.`);
      select(null);
      await reload();
    },

    async transfer() {
      const id = current.order_id, type = current.type;
      const t = await api('GET', `api/orders/${id}/transfer-targets`);
      if (!t.ok) return toast(t.error || 'Could not load where this order can go.');
      const kinds = [];
      if (type === 'table') kinds.push({ value: 'table', label: 'Another table', sub: 'Move it to a free table' }, { value: 'tab', label: 'A tab', sub: 'Turn it into a named tab' });
      if (type === 'tab') kinds.push({ value: 'to-table', label: 'A table', sub: 'Seat it at a free table' });
      kinds.push({ value: 'merge', label: 'Combine with another order', sub: 'Join its items to an open table or tab' }, { value: 'waiter', label: 'Another waiter', sub: 'Hand it to a colleague who is clocked in' });
      const kind = await PosModal.choose({ title: `Transfer ${name()}`, message: 'Where should it go?', options: kinds });
      if (kind === null) return;

      let res = null, done = '';
      if (kind === 'table' || kind === 'to-table') {
        const free = (t.tables || []).filter(x => x.free && !x.in_group);
        const pick = await PosModal.choose({ title: kind === 'table' ? 'Move to table' : 'Seat at table', message: 'Only free tables are listed.', empty: 'There is no free table.', options: free.map(x => ({ value: x.id, label: x.label })) });
        if (pick === null) return;
        const label = (free.find(x => x.id === pick) || {}).label;
        res = kind === 'table' ? await change('transfer/table', { table_id: pick }, 'The move') : await change('convert', { to: 'table', table_id: pick }, 'The move');
        done = `Now on table ${label}.`;
      } else if (kind === 'tab') {
        const tabName = await PosModal.text({ title: 'Name the tab', label: 'Tab name', required: true, okLabel: 'Make it a tab', maxLength: 60, placeholder: 'e.g. the guest’s name' });
        if (!tabName) return;
        res = await change('convert', { to: 'tab', tab_name: tabName }, 'The change');
        done = `Now the tab "${tabName}".`;
      } else if (kind === 'merge') {
        const label = o => o.type === 'table' ? 'Table ' + (o.table_label || o.id) : o.type === 'tab' ? 'Tab ' + (o.tab_name || o.id) : 'Order ' + o.id;
        const pick = await PosModal.choose({ title: 'Combine with', message: 'Its items move onto the order you pick.', empty: 'There is no other open order to combine with.', options: (t.orders || []).map(o => ({ value: o.id, label: label(o), sub: o.waiter })) });
        if (pick === null) return;
        const dest = (t.orders || []).find(o => o.id === pick);
        res = await change('merge', { dest_order_id: pick }, 'Combining');
        done = `Combined into ${label(dest)}.`;
      } else if (kind === 'waiter') {
        const others = (t.waiters || []).filter(w => w.id !== (current.waiter_id || 0));
        const pick = await PosModal.choose({ title: 'Give to', message: 'Only waiters who are clocked in are listed.', empty: 'No other waiter is clocked in.', options: others.map(w => ({ value: w.id, label: w.name })) });
        if (pick === null) return;
        res = await change('transfer/waiter', { waiter_id: pick }, 'The transfer');
        done = `Now with ${(others.find(w => w.id === pick) || {}).name}.`;
      }
      if (!res) return;
      toast(done);
      select(null);
      await reload();
    },
  };

  function run(what) {
    if (!current) { toast('Tap an order first, then choose what to do with it.'); return; }
    if (actions[what]) return actions[what]();
  }

  function init(o) {
    o = o || {};
    if (o.reload) reload = o.reload;
    Object.entries(BTN).forEach(([what, id]) => {
      const b = document.getElementById(id);
      if (b) { b.addEventListener('click', () => run(what)); b.classList.add('is-off'); }
    });
  }

  // For the card screens: one tap picks a card, a double tap opens it.
  function bindGrid(grid, o) {
    o = o || {};
    if (o.reload) reload = o.reload;
    const describe = card => ({
      order_id: Number(card.dataset.order), type: o.type || 'table', waiter_id: Number(card.dataset.waiter) || null,
      label: (card.querySelector('.tno') || {}).textContent || card.dataset.table || card.dataset.order,
      total: (card.querySelector('.order-card__total') || {}).textContent || '',
    });
    grid.addEventListener('click', e => {
      const card = e.target.closest('.order-card[data-order]');
      if (!card || !card.dataset.order) return;
      const same = current && current.order_id === Number(card.dataset.order);
      select(same ? null : describe(card));
    });
    grid.addEventListener('dblclick', e => {
      const card = e.target.closest('.order-card[data-order]');
      if (!card || !card.dataset.order) return;
      select(describe(card)); actions.open();
    });
    // Cards are redrawn when you change waiter or page: keep the pick highlighted if its card is still there.
    new MutationObserver(() => { if (current) { const c = grid.querySelector(`.order-card[data-order="${current.order_id}"]`); if (c) c.classList.add('is-selected'); } })
      .observe(grid, { childList: true });
  }

  window.OrderActions = { init, select, run, bindGrid, get current() { return current; } };
})();
