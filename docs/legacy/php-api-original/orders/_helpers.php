<?php
declare(strict_types=1);

/**
 * Thresholds (minutes since an order opened) used to derive a table's
 * traffic-light status. Not specified in the brief — tune to taste.
 */
const TABLE_FLAG_MINUTES   = 20;
const TABLE_URGENT_MINUTES = 35;

/**
 * Fetches every open order, each with its items and a computed
 * `minutes_open` / `status`. Optionally filtered by waiter or order
 * type. Shared by the Floor Plan, All Tables, By Waiter, and Tabs
 * endpoints so they can never disagree about what "open" means.
 */
function fetch_open_orders(PDO $db, array $opts = []): array
{
    $sql = "
        SELECT o.id, o.order_type, o.table_id, o.tab_name, o.customer_phone, o.guest_count,
               o.discount_pct, o.surcharge_pct, o.opened_at,
               TIMESTAMPDIFF(MINUTE, o.opened_at, NOW()) AS minutes_open,
               s.id AS waiter_id, s.name AS waiter_name,
               rt.label AS table_label, rt.section_id
        FROM orders o
        JOIN staff s ON s.id = o.waiter_id
        LEFT JOIN restaurant_tables rt ON rt.id = o.table_id
        WHERE o.status = 'open'
    ";
    $params = [];

    if (!empty($opts['waiter_id'])) {
        $sql .= ' AND o.waiter_id = ?';
        $params[] = $opts['waiter_id'];
    }
    if (!empty($opts['order_type'])) {
        $sql .= ' AND o.order_type = ?';
        $params[] = $opts['order_type'];
    }

    $sql .= ' ORDER BY o.opened_at ASC';

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $orders = $stmt->fetchAll();

    if (!$orders) {
        return [];
    }

    $ids = array_column($orders, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $itemStmt = $db->prepare("
        SELECT * FROM order_items
        WHERE order_id IN ($placeholders)
        ORDER BY guest_number ASC, id ASC
    ");
    $itemStmt->execute($ids);
    $itemsByOrder = [];
    foreach ($itemStmt->fetchAll() as $item) {
        $itemsByOrder[$item['order_id']][] = $item;
    }

    foreach ($orders as &$order) {
        $order['items'] = $itemsByOrder[$order['id']] ?? [];
        $order['subtotal'] = array_reduce($order['items'], function ($sum, $i) {
            return $sum + ($i['is_modifier'] ? 0 : $i['qty'] * $i['unit_price']);
        }, 0.0);
        $order['status'] = order_status($order);
    }
    unset($order);

    return $orders;
}

/** Traffic-light status for a single open order, per TABLE_*_MINUTES. */
function order_status(array $order): string
{
    if (empty($order['items'])) {
        return 'idle'; // opened but nothing ordered yet
    }
    if ($order['minutes_open'] >= TABLE_URGENT_MINUTES) {
        return 'urgent';
    }
    if ($order['minutes_open'] >= TABLE_FLAG_MINUTES) {
        return 'flagged';
    }
    return 'occupied';
}
