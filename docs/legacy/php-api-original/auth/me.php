<?php
require_once __DIR__ . '/../bootstrap.php';

$staff = require_login();

json_response(['ok' => true, 'staff' => $staff]);
