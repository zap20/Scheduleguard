<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/SystemSettings.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

requireRoles(['Dean']);

jsonSuccess([
    'settings' => fetchSystemSettings(),
    'activeTerm' => currentTermWindow(),
    'semesters' => SCHEDULE_SEMESTERS,
    'weekdays' => SYSTEM_WEEKDAYS,
]);
