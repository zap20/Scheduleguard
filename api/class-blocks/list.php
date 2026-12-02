<?php

declare(strict_types=1);

/**
 * List class section blocks (Dean + Program Head + faculty evaluators).
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/ClassBlock.php';
require_once dirname(__DIR__, 2) . '/includes/EnrollmentPermissions.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$user = requireEnrollmentActor(ENROLLMENT_PERM_ASSIGN_BLOCK);

$departmentId = isset($_GET['departmentId']) ? trim((string) $_GET['departmentId']) : '';
$yearLevel = isset($_GET['yearLevel']) ? trim((string) $_GET['yearLevel']) : '';

if (($user['role'] ?? '') === 'Dean') {
    if ($departmentId === '') {
        $own = userDepartmentId($user['uid']);
        if ($own !== null) {
            $departmentId = $own;
        }
    }
} else {
    $departmentId = requireEnrollmentDepartment($user['uid']);
}

$term = currentTermWindow();

jsonSuccess([
    'term' => $term,
    'yearLevels' => SUBJECT_YEAR_LEVELS,
    'blocks' => fetchClassBlocks(
        $departmentId !== '' ? $departmentId : null,
        $yearLevel !== '' ? $yearLevel : null,
        $term['academicYear'],
        $term['semester']
    ),
]);
