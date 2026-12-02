<?php

declare(strict_types=1);

/**
 * Faculty who are free at every meeting of an offering (for "assign to another faculty").
 * GET ?scheduleId=...
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/FacultyLoad.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Dean']);
$scheduleId = trim((string) ($_GET['scheduleId'] ?? ''));
if ($scheduleId === '') {
    jsonError('scheduleId is required.', 422);
}

try {
    $ids = availableFacultyIdsForOffering($scheduleId, userDepartmentId($user['uid']));
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
}

jsonSuccess(['facultyIds' => $ids]);
