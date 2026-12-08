<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/env.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/Response.php';
require_once __DIR__ . '/Audit.php';
require_once __DIR__ . '/Auth.php';

// Class times are local wall-clock times; keep PHP on the same clock as MySQL NOW().
$appTimezone = (string) env('APP_TIMEZONE', 'Asia/Manila');
if (!@date_default_timezone_set($appTimezone)) {
    date_default_timezone_set('Asia/Manila');
}

applyCorsHeaders();
startAppSession();
