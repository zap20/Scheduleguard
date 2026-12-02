<?php

declare(strict_types=1);

/**
 * Remove a student from a class block so they can be rescheduled.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/ClassBlock.php';
require_once dirname(__DIR__, 2) . '/includes/EnrollmentPermissions.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$user = requireEnrollmentActor(ENROLLMENT_PERM_ASSIGN_BLOCK);
$departmentId = requireEnrollmentDepartment($user['uid']);
$body = requestBody();

$classBlockId = trim((string) ($body['classBlockId'] ?? ''));
$studentId = trim((string) ($body['studentId'] ?? ''));

if ($classBlockId === '' || $studentId === '') {
    jsonError('classBlockId and studentId are required.', 422);
}

$block = fetchClassBlockById($classBlockId);
if ($block === null) {
    jsonError('Class block not found.', 404);
}
if ($block['departmentId'] !== $departmentId) {
    jsonError('Class block is outside your department.', 403);
}

try {
    $result = removeStudentFromClassBlock($classBlockId, $studentId);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
}

logAudit(
    $user['uid'],
    'REMOVE',
    'class_block',
    sprintf(
        'Removed %s from class block "%s" (%d meeting enrollment(s) cleared).',
        $result['studentName'],
        $block['name'],
        $result['removedEnrollments']
    ),
    $studentId
);

jsonSuccess($result);
