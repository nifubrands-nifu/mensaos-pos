<?php
/**
 * Seeds staff_permissions for the two starter roles used elsewhere
 * in this project (manager/server), so schema_v2.sql has something
 * meaningful to check against from day one. A "role" is just a
 * convenient bundle assigned here — nothing in the Phase 1 API
 * should check staff.role directly; it should check staff_permissions.
 *
 * Run after schema_v2.sql and after staff have been seeded (see
 * database/seed.php for the staff rows themselves):
 *   php database/seed_v2_permissions.php
 *
 * Not enforced yet: F_EFA (fractional qty) and F_VPSD (view wages)
 * are deliberately left off the manager bundle below — assign them
 * per-employee once §9/§2's specific policies are decided, rather
 * than defaulting everyone with the manager role into them.
 */

$config = require __DIR__ . '/../api/config.php';
$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['name']);

try {
    $pdo = new PDO($dsn, $config['user'], $config['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    fwrite(STDERR, "Could not connect to the database: {$e->getMessage()}\n");
    exit(1);
}

// Manager: everything except the two deliberately-excluded codes above.
$MANAGER_PERMISSIONS = ['F_CHO', 'F_COW', 'F_CMP', 'F_AOT', 'F_OMO', 'F_CGC', 'F_DP', 'F_CCB', 'F_IDGC', 'F_IDCN', 'F_ID', 'F_IPS'];

// Server: can open/take orders and the everyday discount path, not
// override/void/cross-waiter/pricing-schedule actions. Tune freely —
// this is a starting point, not a policy handed down by the guide.
$SERVER_PERMISSIONS = ['F_CHO', 'F_ID'];

$staffRows = $pdo->query("SELECT id, role FROM staff WHERE is_active = 1")->fetchAll();
if (!$staffRows) {
    echo "No staff rows found — run database/seed.php first.\n";
    exit(0);
}

$insert = $pdo->prepare('INSERT IGNORE INTO staff_permissions (staff_id, permission_code) VALUES (?, ?)');
$count = 0;

foreach ($staffRows as $staff) {
    $codes = $staff['role'] === 'manager' ? $MANAGER_PERMISSIONS : $SERVER_PERMISSIONS;
    foreach ($codes as $code) {
        $insert->execute([$staff['id'], $code]);
        $count++;
    }
}

echo "Seeded {$count} staff_permissions rows across " . count($staffRows) . " staff.\n";
echo "Review the bundles in this file — they're a reasonable starting point, not a spec from the guide.\n";
