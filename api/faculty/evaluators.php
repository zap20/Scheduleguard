<?php

declare(strict_types=1);

/**
 * Program Head: list faculty and toggle enrollment evaluator permissions.
 * GET  — list faculty in department
 * PATCH — body: { facultyId, evaluatorCanAddStudent?, evaluatorCanEvaluate?, evaluatorCanAssignBlock?, evaluatorCanAssignIrregular? }
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/UserManagement.php';
require_once dirname(__DIR__, 2) . '/includes/EnrollmentPermissions.php';

$user = requireRoles(['ProgramHead']);
$departmentId = requireEnrollmentDepartment($user['uid']);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    jsonSuccess([
        'faculty' => fetchDepartmentFacultyEvaluators($departmentId),
    ]);
}

if (!in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
    jsonError('Method not allowed.', 405);
}

$body = requestBody();
$facultyId = trim((string) ($body['facultyId'] ?? $body['uid'] ?? ''));
if ($facultyId === '') {
    jsonError('facultyId is required.', 422);
}

$target = fetchManagedUserById($facultyId);
if ($target === null || ($target['role'] ?? '') !== 'Faculty') {
    jsonError('Faculty user not found.', 404);
}
if ((string) ($target['departmentId'] ?? '') !== $departmentId) {
    jsonError('Faculty is outside your department.', 403);
}

$flags = fetchFacultyEvaluatorFlags($facultyId);
if (array_key_exists('evaluatorCanAddStudent', $body)) {
    $flags['evaluatorCanAddStudent'] = !empty($body['evaluatorCanAddStudent']);
}
if (array_key_exists('evaluatorCanEvaluate', $body)) {
    $flags['evaluatorCanEvaluate'] = !empty($body['evaluatorCanEvaluate']);
}
if (array_key_exists('evaluatorCanAssignBlock', $body)) {
    $flags['evaluatorCanAssignBlock'] = !empty($body['evaluatorCanAssignBlock']);
}
if (array_key_exists('evaluatorCanAssignIrregular', $body)) {
    $flags['evaluatorCanAssignIrregular'] = !empty($body['evaluatorCanAssignIrregular']);
}

updateFacultyEvaluatorFlags($facultyId, $flags);

logAudit(
    $user['uid'],
    'UPDATE',
    'faculty_evaluator',
    sprintf(
        'Updated evaluator permissions for %s — add=%s evaluate=%s assign=%s irregular=%s.',
        $target['fullName'],
        $flags['evaluatorCanAddStudent'] ? 'yes' : 'no',
        $flags['evaluatorCanEvaluate'] ? 'yes' : 'no',
        $flags['evaluatorCanAssignBlock'] ? 'yes' : 'no',
        $flags['evaluatorCanAssignIrregular'] ? 'yes' : 'no'
    ),
    $facultyId
);

jsonSuccess([
    'faculty' => array_merge(
        [
            'uid' => $facultyId,
            'fullName' => $target['fullName'],
            'email' => $target['email'],
        ],
        $flags
    ),
]);
