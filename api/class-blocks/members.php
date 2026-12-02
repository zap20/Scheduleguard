<?php

declare(strict_types=1);

/**
 * List students already in a class block + cleared students available to add.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/ClassBlock.php';
require_once dirname(__DIR__, 2) . '/includes/StudentEvaluation.php';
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

$available = [];
$evaluationQueue = [];
if (isDepartmentEnrollmentActor($user)) {
    $available = fetchStudentsAvailableForClassBlock($classBlockId, $block['departmentId']);
    $evaluationQueue = fetchStudentEvaluationQueue(
        $block['departmentId'],
        (string) ($block['yearLevel'] ?? ''),
        (string) ($block['studentType'] ?? 'Regular'),
        null
    );
    $memberIds = [];
    foreach (fetchClassBlockMembers($classBlockId) as $m) {
        $memberIds[(string) $m['studentId']] = true;
    }
    $evaluationQueue = array_values(array_filter(
        $evaluationQueue,
        static function (array $s) use ($memberIds): bool {
            return !isset($memberIds[(string) $s['uid']]);
        }
    ));
}

jsonSuccess([
    'block' => $block,
    'members' => fetchClassBlockMembers($classBlockId),
    'roster' => fetchClassBlockRoster($classBlockId),
    'availableStudents' => $available,
    'evaluationQueue' => $evaluationQueue,
]);
