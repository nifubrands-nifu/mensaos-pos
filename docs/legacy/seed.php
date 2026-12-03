<?php
/**
 * One-time demo data seed. Run from the project root after schema.sql:
 *   php database/seed.php
 *
 * PINs are hashed with password_hash() here rather than being baked
 * into schema.sql as raw bcrypt strings — keeps the SQL file honest
 * (structure only) and makes it obvious this is the one place PINs
 * are chosen for the demo.
 */

$config = require __DIR__ . '/../api/config.php';

$dsn = sprintf(
    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
    $config['host'],
    $config['port'],
    $config['name']
);

try {
    $pdo = new PDO($dsn, $config['user'], $config['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, "Could not connect to the database: {$e->getMessage()}\n");
    fwrite(STDERR, "Check api/config.php (or your DB_* environment variables) and that schema.sql has been run.\n");
    exit(1);
}

$existing = (int) $pdo->query('SELECT COUNT(*) FROM staff')->fetchColumn();
if ($existing > 0) {
    echo "staff table already has {$existing} row(s) — skipping seed. ";
    echo "Truncate the table first if you want to reseed.\n";
    exit(0);
}

$staff = [
    ['name' => 'Kerry',  'role' => 'manager', 'pin' => '1234'],
    ['name' => 'James',  'role' => 'server',  'pin' => '2345'],
    ['name' => 'Eugene', 'role' => 'server',  'pin' => '3456'],
    ['name' => 'Lily',   'role' => 'server',  'pin' => '4567'],
];

$staffIds = [];
$stmt = $pdo->prepare('INSERT INTO staff (name, role, pin_hash, clocked_in_at) VALUES (?, ?, ?, NOW())');
foreach ($staff as $s) {
    $stmt->execute([$s['name'], $s['role'], password_hash($s['pin'], PASSWORD_BCRYPT)]);
    $staffIds[$s['name']] = (int) $pdo->lastInsertId();
    echo "Created {$s['name']} ({$s['role']}) — demo PIN {$s['pin']}\n";
}

// ------------------------------------------------------------
// Sections + tables (mirrors the Dine-in floor plan demo layout)
// ------------------------------------------------------------
$sections = [
    'Bar'             => ['sort' => 1, 'tables' => [
        ['label' => '1',  'shape' => 'square', 'x' => 12, 'y' => 16, 'seats' => 2],
        ['label' => '2',  'shape' => 'square', 'x' => 24, 'y' => 16, 'seats' => 2],
        ['label' => '3',  'shape' => 'square', 'x' => 36, 'y' => 16, 'seats' => 2],
        ['label' => '4',  'shape' => 'square', 'x' => 48, 'y' => 16, 'seats' => 4],
        ['label' => '5',  'shape' => 'square', 'x' => 60, 'y' => 16, 'seats' => 2],
        ['label' => '6',  'shape' => 'square', 'x' => 54, 'y' => 82, 'seats' => 2],
        ['label' => '7',  'shape' => 'square', 'x' => 72, 'y' => 16, 'seats' => 4],
        ['label' => '8',  'shape' => 'square', 'x' => 45, 'y' => 82, 'seats' => 2],
        ['label' => '9',  'shape' => 'square', 'x' => 36, 'y' => 82, 'seats' => 2],
        ['label' => '10', 'shape' => 'square', 'x' => 27, 'y' => 82, 'seats' => 2],
        ['label' => '11', 'shape' => 'circle', 'x' => 28, 'y' => 52, 'seats' => 4],
        ['label' => '12', 'shape' => 'circle', 'x' => 52, 'y' => 52, 'seats' => 4],
        ['label' => '13', 'shape' => 'circle', 'x' => 76, 'y' => 50, 'seats' => 2],
        ['label' => '14', 'shape' => 'square', 'x' => 84, 'y' => 16, 'seats' => 2],
    ]],
    'Terrace'         => ['sort' => 2, 'tables' => [
        ['label' => '21', 'shape' => 'square', 'x' => 20, 'y' => 25, 'seats' => 2],
        ['label' => '22', 'shape' => 'square', 'x' => 40, 'y' => 25, 'seats' => 2],
        ['label' => '23', 'shape' => 'square', 'x' => 60, 'y' => 25, 'seats' => 2],
        ['label' => '24', 'shape' => 'square', 'x' => 80, 'y' => 25, 'seats' => 2],
        ['label' => '25', 'shape' => 'circle', 'x' => 30, 'y' => 65, 'seats' => 4],
        ['label' => '26', 'shape' => 'circle', 'x' => 60, 'y' => 65, 'seats' => 4],
    ]],
    'Main Restaurant' => ['sort' => 3, 'tables' => [
        ['label' => '31', 'shape' => 'square', 'x' => 14, 'y' => 20, 'seats' => 2],
        ['label' => '32', 'shape' => 'square', 'x' => 30, 'y' => 20, 'seats' => 2],
        ['label' => '33', 'shape' => 'square', 'x' => 46, 'y' => 20, 'seats' => 2],
        ['label' => '34', 'shape' => 'square', 'x' => 62, 'y' => 20, 'seats' => 4],
        ['label' => '35', 'shape' => 'square', 'x' => 78, 'y' => 20, 'seats' => 2],
        ['label' => '36', 'shape' => 'circle', 'x' => 22, 'y' => 55, 'seats' => 6],
        ['label' => '37', 'shape' => 'circle', 'x' => 48, 'y' => 55, 'seats' => 4],
        ['label' => '38', 'shape' => 'circle', 'x' => 74, 'y' => 55, 'seats' => 4],
        ['label' => '39', 'shape' => 'square', 'x' => 35, 'y' => 85, 'seats' => 2],
        ['label' => '40', 'shape' => 'square', 'x' => 55, 'y' => 85, 'seats' => 2],
    ]],
];

$sectionIds = [];
$tableIds = []; // label => id (labels are unique across the demo layout)
$sectionStmt = $pdo->prepare('INSERT INTO sections (name, sort_order) VALUES (?, ?)');
$tableStmt = $pdo->prepare('INSERT INTO restaurant_tables (section_id, label, shape, pos_x, pos_y, seats) VALUES (?, ?, ?, ?, ?, ?)');

foreach ($sections as $name => $data) {
    $sectionStmt->execute([$name, $data['sort']]);
    $sectionId = (int) $pdo->lastInsertId();
    $sectionIds[$name] = $sectionId;
    foreach ($data['tables'] as $t) {
        $tableStmt->execute([$sectionId, $t['label'], $t['shape'], $t['x'], $t['y'], $t['seats']]);
        $tableIds[$t['label']] = (int) $pdo->lastInsertId();
    }
}
echo "Seeded " . count($sections) . " sections and " . count($tableIds) . " tables.\n";

// ------------------------------------------------------------
// A few open orders so Floor Plan / All Tables / By Waiter / Tabs
// have something to show immediately.
// ------------------------------------------------------------
$orderStmt = $pdo->prepare('
    INSERT INTO orders (order_type, table_id, tab_name, waiter_id, guest_count, opened_at)
    VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE))
');
$itemStmt = $pdo->prepare('
    INSERT INTO order_items (order_id, name, course, guest_number, qty, unit_price, is_modifier)
    VALUES (?, ?, ?, ?, ?, ?, ?)
');

function seed_order(PDO $pdo, $orderStmt, $itemStmt, string $type, ?int $tableId, ?string $tabName, int $waiterId, int $guests, int $minutesAgo, array $items): void
{
    $orderStmt->execute([$type, $tableId, $tabName, $waiterId, $guests, $minutesAgo]);
    $orderId = (int) $pdo->lastInsertId();
    foreach ($items as $item) {
        $itemStmt->execute([
            $orderId, $item['name'], $item['course'] ?? null, $item['guest'] ?? 1,
            $item['qty'] ?? 1, $item['price'] ?? 0, $item['is_modifier'] ?? 0,
        ]);
    }
}

// Table orders
seed_order($pdo, $orderStmt, $itemStmt, 'table', $tableIds['3'], null, $staffIds['Lily'], 2, 5, [
    ['name' => 'Clam Chowder', 'guest' => 1, 'qty' => 1, 'price' => 12.00],
    ['name' => 'Lemon Cake',   'guest' => 2, 'qty' => 1, 'price' => 6.00],
]);
seed_order($pdo, $orderStmt, $itemStmt, 'table', $tableIds['9'], null, $staffIds['Lily'], 1, 28, [
    ['name' => 'Margherita', 'guest' => 1, 'qty' => 1, 'price' => 11.00],
]);
seed_order($pdo, $orderStmt, $itemStmt, 'table', $tableIds['7'], null, $staffIds['Lily'], 2, 42, [
    ['name' => 'BBQ Pizza',  'guest' => 1, 'qty' => 1, 'price' => 13.00],
    ['name' => 'Craft Ale',  'guest' => 2, 'qty' => 2, 'price' => 4.00],
]);
seed_order($pdo, $orderStmt, $itemStmt, 'table', $tableIds['22'], null, $staffIds['Eugene'], 3, 10, [
    ['name' => 'Coleslaw',       'guest' => 1, 'qty' => 1, 'price' => 2.00],
    ['name' => 'Grilled Chops',  'guest' => 2, 'qty' => 1, 'price' => 15.00],
]);
seed_order($pdo, $orderStmt, $itemStmt, 'table', $tableIds['34'], null, $staffIds['James'], 2, 2, []); // just opened, no items yet -> "idle"

// Tabs (no table_id, named)
seed_order($pdo, $orderStmt, $itemStmt, 'tab', null, 'kevin', $staffIds['James'], 1, 6, [
    ['name' => 'Kidney Pie',       'guest' => 1, 'qty' => 1, 'price' => 9.00],
    ['name' => 'Ale',              'guest' => 1, 'qty' => 2, 'price' => 4.00],
    ['name' => 'Blackberry Wine',  'guest' => 1, 'qty' => 4, 'price' => 5.75],
]);
seed_order($pdo, $orderStmt, $itemStmt, 'tab', null, 'michael', $staffIds['James'], 2, 15, [
    ['name' => '4-Cheese Pizza',  'guest' => 1, 'qty' => 1, 'price' => 13.00],
    ['name' => 'Ale',             'guest' => 1, 'qty' => 1, 'price' => 4.00],
    ['name' => 'BBQ Pizza',       'guest' => 2, 'qty' => 2, 'price' => 13.00],
]);

echo "Seeded 5 table orders and 2 tabs.\n";

echo "\nDone. These PINs are for local development only — change them ";
echo "(or delete these rows) before this touches anything real.\n";
