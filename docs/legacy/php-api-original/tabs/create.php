<?php
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../audit.php';

$staff = require_view('tabs'); // can they see the Tabs screen at all
require_method('POST');

if (!has_permission((int) $staff['id'], 'F_CHO')) { // can they actually open a new order (Appendix A)
    json_response(['ok' => false, 'error' => "You don't have permission to open a new tab (F_CHO)."], 403);
}

$input = json_input();
$tabName = trim((string) ($input['tab_name'] ?? ''));
$guestCount = max(1, (int) ($input['guest_count'] ?? 1));

if ($tabName === '') {
    json_response(['ok' => false, 'error' => 'Tab name is required.'], 400);
}
if (mb_strlen($tabName) > 60) {
    json_response(['ok' => false, 'error' => 'Tab name is too long.'], 400);
}

$db = get_db();

// A staff member can only open tabs under their own name — the
// waiter_id always comes from the session, never from client input.
$stmt = $db->prepare('
    INSERT INTO orders (order_type, table_id, tab_name, waiter_id, guest_count, status)
    VALUES ("tab", NULL, ?, ?, ?, "open")
');
$stmt->execute([$tabName, $staff['id'], $guestCount]);
$orderId = (int) $db->lastInsertId();

log_event('tab_created', $orderId, ['tab_name' => $tabName, 'guest_count' => $guestCount]);

json_response(['ok' => true, 'order_id' => $orderId]);
