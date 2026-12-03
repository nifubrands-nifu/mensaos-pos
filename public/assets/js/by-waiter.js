// MensaOS POS — By Waiter: every waiter's open tables, live (see core/waiter-board.js).
// "+" goes to the floor plan, because a table order starts by choosing a table.
(function () {
  WaiterBoard.start({
    url: 'api/tables/by_waiter', listKey: 'orders', type: 'table', noun: 'tables', showSalesFigure: true,
    title: o => o.table_label || 'Order ' + o.order_id,
    addLabel: 'Open a table on the floor plan',
    onAdd: () => { window.location.href = 'dine-in'; },
  });
})();
