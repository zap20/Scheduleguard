<?php

declare(strict_types=1);

/**
 * Department enrollments (Program Head + faculty evaluators with assign block).
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/Enrollment.php';
require_once dirname(__DIR__, 2) . '/includes/EnrollmentPermissions.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$user = requireEnrollmentActor(ENROLLMENT_PERM_ASSIGN_BLOCK);
$departmentId = requireEnrollmentDepartment($user['uid']);
$status = isset($_GET['status']) ? trim((string) $_GET['status']) : '';

jsonSuccess([
    'term' => currentTermWindow(),
    'enrollments' => fetchDepartmentEnrollments(
        $departmentId,
        $status !== '' ? $status : null
    ),
]);
