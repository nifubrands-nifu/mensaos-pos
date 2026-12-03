<?php
declare(strict_types=1);

/**
 * Included at the top of every API endpoint. Starts the session,
 * forces JSON responses, and provides small helpers so individual
 * endpoints stay short and consistent.
 */

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    // 'secure' => true, // enable once served over HTTPS
]);
session_start();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/db.php';

/** Decode the raw JSON request body into an associative array. */
function json_input(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/** Send a JSON response and stop execution. */
function json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

/**
 * Guards an endpoint behind a logged-in session. Returns the current
 * staff member's basic info, or short-circuits with a 401 JSON error.
 */
function require_login(): array
{
    if (empty($_SESSION['staff_id'])) {
        json_response(['ok' => false, 'error' => 'Not authenticated.'], 401);
    }
    return [
        'id' => $_SESSION['staff_id'],
        'name' => $_SESSION['staff_name'],
        'role' => $_SESSION['staff_role'],
    ];
}

/** Reject anything but the given HTTP method (e.g. 'POST'). */
function require_method(string $method): void
{
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
    }
}

/** Views a role is allowed to switch the Orders section into. */
function allowed_views(string $role): array
{
    $map = require __DIR__ . '/permissions.php';
    return $map[$role] ?? [];
}

/**
 * Guards an endpoint behind a specific Orders-section view mode,
 * on top of require_login(). Returns the staff array on success.
 */
function require_view(string $view): array
{
    $staff = require_login();
    if (!in_array($view, allowed_views($staff['role']), true)) {
        json_response(['ok' => false, 'error' => "Your role doesn't have access to this view."], 403);
    }
    return $staff;
}

/**
 * Whether the signed-in staff member holds a given Appendix A
 * permission code (e.g. 'F_CHO', 'F_CGC'). Requires
 * database/migration_001_add_v2_tables.sql to have been run; if the
 * staff_permissions table doesn't exist yet, this fails open (true)
 * rather than locking everyone out of an action the schema simply
 * hasn't caught up to yet on this install.
 */
function has_permission(int $staffId, string $code): bool
{
    try {
        $db = get_db();
        $stmt = $db->prepare('SELECT 1 FROM staff_permissions WHERE staff_id = ? AND permission_code = ?');
        $stmt->execute([$staffId, $code]);
        return (bool) $stmt->fetch();
    } catch (PDOException $e) {
        return true; // migration not run on this install yet — don't hard-block on it
    }
}

/**
 * Guards an endpoint behind a specific Appendix A permission code,
 * on top of require_login(). Returns the staff array on success.
 */
function require_permission(string $code): array
{
    $staff = require_login();
    if (!has_permission((int) $staff['id'], $code)) {
        json_response(['ok' => false, 'error' => "You don't have permission to do that ({$code})."], 403);
    }
    return $staff;
}
