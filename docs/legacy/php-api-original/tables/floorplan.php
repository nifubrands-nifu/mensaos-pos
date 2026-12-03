<?php
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../orders/_helpers.php';

$staff = require_view('floor_plan');

$db = get_db();

$sections = $db->query('SELECT id, name FROM sections ORDER BY sort_order ASC')->fetchAll();
$tables = $db->query('SELECT id, section_id, label, shape, pos_x, pos_y, seats FROM restaurant_tables')->fetchAll();

$openOrders = fetch_open_orders($db, ['order_type' => 'table']);
$orderByTable = [];
foreach ($openOrders as $order) {
    $orderByTable[$order['table_id']] = $order;
}

$tablesBySection = [];
foreach ($tables as $table) {
    $order = $orderByTable[$table['id']] ?? null;
    $tablesBySection[$table['section_id']][] = [
        'id' => $table['id'],
        'label' => $table['label'],
        'shape' => $table['shape'],
        'x' => (float) $table['pos_x'],
        'y' => (float) $table['pos_y'],
        'seats' => $table['seats'],
        'status' => $order ? $order['status'] : 'available',
        'order' => $order ? [
            'id' => $order['id'],
            'waiter' => $order['waiter_name'],
            'guest_count' => $order['guest_count'],
            'minutes_open' => $order['minutes_open'],
            'item_count' => count(array_filter($order['items'], fn($i) => !$i['is_modifier'])),
            'subtotal' => round($order['subtotal'], 2),
        ] : null,
    ];
}

$result = array_map(function ($section) use ($tablesBySection) {
    return [
        'id' => $section['id'],
        'name' => $section['name'],
        'tables' => $tablesBySection[$section['id']] ?? [],
    ];
}, $sections);

json_response(['ok' => true, 'sections' => $result]);
