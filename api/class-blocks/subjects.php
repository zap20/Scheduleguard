<?php

declare(strict_types=1);

/**
 * Class block subjects with enrolled student population (Dean + Program Head).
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
$classBlockId = isset($_GET['classBlockId']) ? trim((string) $_GET['classBlockId']) : '';
$search = isset($_GET['q']) ? trim((string) $_GET['q']) : '';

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

$blocks = fetchClassBlocksWithSubjectPopulation(
    $departmentId !== '' ? $departmentId : null,
    $yearLevel !== '' ? $yearLevel : null,
    $term['academicYear'],
    $term['semester'],
    $classBlockId !== '' ? $classBlockId : null
);

if ($search !== '') {
    $needle = strtolower($search);
    foreach ($blocks as &$block) {
        $block['subjects'] = array_values(array_filter(
            $block['subjects'] ?? [],
            static function (array $subject) use ($needle): bool {
                $code = strtolower((string) ($subject['subjectCode'] ?? ''));
                $title = strtolower((string) ($subject['subjectTitle'] ?? ''));

                return str_contains($code, $needle) || str_contains($title, $needle);
            }
        ));
        $block['subjectCount'] = count($block['subjects']);
    }
    unset($block);
}

$subjectTotal = 0;
foreach ($blocks as $block) {
    $subjectTotal += (int) ($block['subjectCount'] ?? 0);
}

jsonSuccess([
    'term' => $term,
    'yearLevels' => SUBJECT_YEAR_LEVELS,
    'blocks' => $blocks,
    'meta' => [
        'blockCount' => count($blocks),
        'subjectOfferingCount' => $subjectTotal,
    ],
]);
