<?php
require_once __DIR__ . '/../bootstrap.php';

$staff = require_login();

json_response([
    'ok' => true,
    'role' => $staff['role'],
    'views' => allowed_views($staff['role']),
]);
