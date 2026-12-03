<?php
require_once __DIR__ . '/../bootstrap.php';

$staff = require_view('tabs');
require_method('POST');

$input = json_input();
$customerName = trim((string) ($input['customer_name'] ?? ''));
$customerPhone = trim((string) ($input['customer_phone'] ?? ''));
$guestCount = max(1, (int) ($input['guest_count'] ?? 1));

if ($customerName === '') {
    json_response(['ok' => false, 'error' => 'Customer name is required.'], 400);
}
if (mb_strlen($customerName) > 60) {
    json_response(['ok' => false, 'error' => 'Customer name is too long.'], 400);
}
if (mb_strlen($customerPhone) > 30) {
    json_response(['ok' => false, 'error' => 'Phone number is too long.'], 400);
}

$db = get_db();

// Take-out orders behave exactly like tabs — named rather than
// numbered, and owned by whoever is signed in, never a client-supplied
// waiter id.
$stmt = $db->prepare('
    INSERT INTO orders (order_type, table_id, tab_name, customer_phone, waiter_id, guest_count, status)
    VALUES ("take_out", NULL, ?, ?, ?, ?, "open")
');
$stmt->execute([$customerName, $customerPhone ?: null, $staff['id'], $guestCount]);

json_response(['ok' => true, 'order_id' => (int) $db->lastInsertId()]);
