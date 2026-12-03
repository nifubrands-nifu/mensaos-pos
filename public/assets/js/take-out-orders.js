// MensaOS POS — Take Out Orders: every waiter's open take-out orders, live (see core/waiter-board.js).
// A card shows the customer and the phone number the guest is called on; "+" opens the new take-out form.
(function () {
  const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  WaiterBoard.start({
    url: 'api/takeout/list', listKey: 'orders', type: 'take_out', noun: 'take-out orders',
    title: o => o.customer_name || 'Order ' + o.order_id,
    sub: o => o.customer_phone ? '☎ ' + esc(o.customer_phone) : '',
    addLabel: 'New take-out order',
    onAdd: () => { window.location.href = 'take-out-new'; },
  });
})();
