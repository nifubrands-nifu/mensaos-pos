<?php
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../audit.php';

$staff = require_login();
require_method('POST');

$input = json_input();
$orderId = (int) ($input['order_id'] ?? 0);

if ($orderId <= 0) {
    json_response(['ok' => false, 'error' => 'A valid order_id is required.'], 400);
}

$db = get_db();

$stmt = $db->prepare("SELECT id, waiter_id, status FROM orders WHERE id = ?");
$stmt->execute([$orderId]);
$order = $stmt->fetch();

if (!$order) {
    json_response(['ok' => false, 'error' => 'Order not found.'], 404);
}
if ($order['status'] === 'closed') {
    json_response(['ok' => false, 'error' => 'Order is already closed.'], 409);
}

// Only the waiter who owns the order, or a manager, can close it out.
$isOwner = (int) $order['waiter_id'] === (int) $staff['id'];
$isManager = $staff['role'] === 'manager';
if (!$isOwner && !$isManager) {
    json_response(['ok' => false, 'error' => "You can't close another server's order."], 403);
}

$db->prepare("UPDATE orders SET status = 'closed', closed_at = NOW() WHERE id = ?")->execute([$orderId]);

// A manager closing someone else's order is exactly the kind of
// override Appendix B wants distinguishable from a waiter closing
// their own — recorded via authorizing_staff_id, not just the actor.
log_event(
    'order_closed',
    $orderId,
    ['previous_status' => $order['status'], 'closed_by_manager_override' => !$isOwner],
    !$isOwner ? $staff['id'] : null
);

json_response(['ok' => true]);
