<?php

declare(strict_types=1);

/**
 * List schedules belonging to a class block (table view for enrollment actors).
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/ClassBlock.php';
require_once dirname(__DIR__, 2) . '/includes/Schedule.php';
require_once dirname(__DIR__, 2) . '/includes/Attendance.php';
require_once dirname(__DIR__, 2) . '/includes/EnrollmentPermissions.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$user = requireEnrollmentActor(ENROLLMENT_PERM_ASSIGN_BLOCK);
$classBlockId = isset($_GET['classBlockId']) ? trim((string) $_GET['classBlockId']) : '';
if ($classBlockId === '') {
    jsonError('classBlockId is required.', 422);
}

$block = fetchClassBlockById($classBlockId);
if ($block === null) {
    jsonError('Class block not found.', 404);
}

assertEnrollmentBlockDepartment($user, (string) $block['departmentId']);

$schedules = fetchSchedulesForClassBlock($classBlockId);
$totalMinutes = 0;
foreach ($schedules as $row) {
    $totalMinutes += scheduleDurationMinutes(
        (string) ($row['startTime'] ?? ''),
        (string) ($row['endTime'] ?? '')
    );
}

jsonSuccess([
    'block' => $block,
    'schedules' => $schedules,
    'totalMinutes' => $totalMinutes,
    'totalHours' => round($totalMinutes / 60, 1),
]);
