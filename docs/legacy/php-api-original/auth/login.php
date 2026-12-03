<?php
require_once __DIR__ . '/../bootstrap.php';

require_method('POST');

$input = json_input();
$pin = trim((string)($input['pin'] ?? ''));

if ($pin === '' || !ctype_digit($pin)) {
    json_response(['ok' => false, 'error' => 'Enter a valid PIN.'], 400);
}

// Simple per-session lockout: 5 failed attempts -> 30s cooldown.
// Good enough for a single-terminal POS; a shared/networked deployment
// should key this by IP + terminal id instead of session alone.
$attempts = $_SESSION['login_attempts'] ?? 0;
$lockedUntil = $_SESSION['login_locked_until'] ?? 0;

if ($lockedUntil > time()) {
    json_response([
        'ok' => false,
        'error' => 'Too many attempts. Try again in ' . ($lockedUntil - time()) . 's.',
    ], 429);
}

$db = get_db();
$staffList = $db->query('SELECT id, name, role, pin_hash FROM staff WHERE is_active = 1')->fetchAll();

$matched = null;
foreach ($staffList as $staff) {
    if (password_verify($pin, $staff['pin_hash'])) {
        $matched = $staff;
        break;
    }
}

if (!$matched) {
    $attempts++;
    $_SESSION['login_attempts'] = $attempts;
    if ($attempts >= 5) {
        $_SESSION['login_locked_until'] = time() + 30;
        $_SESSION['login_attempts'] = 0;
    }
    json_response(['ok' => false, 'error' => 'Incorrect PIN.'], 401);
}

// Success — clear throttle state and rotate the session id so a PIN
// entered on a shared terminal can't be paired with a pre-existing
// session (session fixation).
session_regenerate_id(true);
$_SESSION['login_attempts'] = 0;
$_SESSION['login_locked_until'] = 0;
$_SESSION['staff_id'] = $matched['id'];
$_SESSION['staff_name'] = $matched['name'];
$_SESSION['staff_role'] = $matched['role'];

$db->prepare('UPDATE staff SET last_login_at = NOW() WHERE id = ?')->execute([$matched['id']]);

json_response([
    'ok' => true,
    'staff' => [
        'id' => $matched['id'],
        'name' => $matched['name'],
        'role' => $matched['role'],
    ],
]);
