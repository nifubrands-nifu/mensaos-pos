<?php
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../audit.php';

$staff = require_permission('F_CHO'); // "Open orders as waiter" (Appendix A)
require_method('POST');

$input = json_input();
$tableId = (int) ($input['table_id'] ?? 0);
$guestCount = max(1, (int) ($input['guest_count'] ?? 1));

if ($tableId <= 0) {
    json_response(['ok' => false, 'error' => 'A valid table_id is required.'], 400);
}

$db = get_db();

$table = $db->prepare('SELECT id, label FROM restaurant_tables WHERE id = ?');
$table->execute([$tableId]);
$tableRow = $table->fetch();
if (!$tableRow) {
    json_response(['ok' => false, 'error' => 'Table not found.'], 404);
}

$existing = $db->prepare("SELECT id FROM orders WHERE table_id = ? AND status = 'open'");
$existing->execute([$tableId]);
if ($existing->fetch()) {
    json_response(['ok' => false, 'error' => 'This table already has an open order.'], 409);
}

$stmt = $db->prepare('
    INSERT INTO orders (order_type, table_id, waiter_id, guest_count, status)
    VALUES ("table", ?, ?, ?, "open")
');
$stmt->execute([$tableId, $staff['id'], $guestCount]);
$orderId = (int) $db->lastInsertId();

log_event('order_opened', $orderId, [
    'table_id' => $tableId,
    'table_label' => $tableRow['label'],
    'guest_count' => $guestCount,
]);

json_response(['ok' => true, 'order_id' => $orderId]);
