<?php
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../orders/_helpers.php';

$staff = require_view('by_waiter');

$db = get_db();

$waiters = $db->query("
    SELECT DISTINCT s.id, s.name
    FROM staff s
    WHERE s.is_active = 1 AND (
        s.clocked_in_at IS NOT NULL
        OR s.id IN (SELECT DISTINCT waiter_id FROM orders WHERE status = 'open' AND order_type = 'table')
    )
    ORDER BY s.name ASC
")->fetchAll();

$openOrders = fetch_open_orders($db, ['order_type' => 'table']);
$ordersByWaiter = [];
foreach ($openOrders as $order) {
    $ordersByWaiter[$order['waiter_id']][] = [
        'order_id' => $order['id'],
        'table_label' => $order['table_label'],
        'opened_at' => $order['opened_at'],
        'minutes_open' => $order['minutes_open'],
        'status' => $order['status'],
        'items' => array_map(fn($i) => [
            'qty' => (int) $i['qty'],
            'name' => $i['name'],
            'is_modifier' => (bool) $i['is_modifier'],
        ], $order['items']),
        'total' => round($order['subtotal'], 2),
    ];
}

$result = array_map(function ($waiter) use ($ordersByWaiter) {
    return [
        'id' => $waiter['id'],
        'name' => $waiter['name'],
        'orders' => $ordersByWaiter[$waiter['id']] ?? [],
    ];
}, $waiters);

json_response(['ok' => true, 'waiters' => $result]);
