<?php

declare(strict_types=1);

/**
 * Create a department student (Program Head or faculty enrollment evaluator).
 * Body: firstName, lastName, email, schoolId, password, yearLevel, studentType, admissionType
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/UserManagement.php';
require_once dirname(__DIR__, 2) . '/includes/EnrollmentPermissions.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$user = requireEnrollmentActor(ENROLLMENT_PERM_ADD_STUDENT);
$departmentId = requireEnrollmentDepartment($user['uid']);
$body = requestBody();

try {
    $student = createDepartmentStudent($body, $departmentId);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
}

logAudit(
    $user['uid'],
    'CREATE',
    'student_admission',
    sprintf(
        'Created student %s (%s) — %s / %s / %s.',
        $student['fullName'],
        $student['email'],
        $student['yearLevel'] ?? '',
        $student['studentType'] ?? '',
        $student['admissionType'] ?? 'New'
    ),
    $student['uid']
);

jsonSuccess(['student' => $student], 201);
