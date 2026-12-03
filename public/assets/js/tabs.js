// MensaOS POS — Tabs: every waiter's open tabs, live (see core/waiter-board.js).
// "+" names a new tab and opens it on the server straight away.
(function () {
  const key = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'k-' + Date.now() + Math.random().toString(16).slice(2);
  WaiterBoard.start({
    url: 'api/tabs/list', listKey: 'tabs', type: 'tab', noun: 'tabs',
    title: o => o.tab_name || 'Tab ' + o.order_id,
    addLabel: 'New tab',
    async onAdd() {
      const name = await PosModal.text({ title: 'New tab', label: 'Name this tab (leave blank for a quick service order)', placeholder: 'e.g. the guest’s name', required: false, okLabel: 'Open', maxLength: 60 });
      if (name === null || name === undefined || name === false) return;
      let d;
      try {
        const res = !name.trim() ? await fetch('api/orders/quick', { method: 'POST', headers: { Accept: 'application/json', 'Idempotency-Key': key() } }) : await fetch('api/tabs/create', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Idempotency-Key': key() }, body: JSON.stringify({ tab_name: name.trim(), guest_count: 1 }) });
        if (res.status === 401) { window.location.href = '/'; return; }
        d = await res.json().catch(() => ({}));
      } catch (e) { d = { error: 'No connection to the server. The tab was not opened.' }; }
      if (d.ok) window.location.href = `order-screen?order=${d.order_id}`;
      else if (window.Toast) window.Toast.show(d.error || 'Could not create this tab.');
    },
  });
})();
