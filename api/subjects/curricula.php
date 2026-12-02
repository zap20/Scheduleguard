<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/Curriculum.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Dean', 'ProgramHead']);

$departmentId = isset($_GET['departmentId']) ? trim((string) $_GET['departmentId']) : '';
$curriculumId = isset($_GET['curriculumId']) ? trim((string) $_GET['curriculumId']) : '';
$year = isset($_GET['curriculumYear']) ? (int) $_GET['curriculumYear'] : 0;
$compareFrom = isset($_GET['compareFrom']) ? (int) $_GET['compareFrom'] : 0;

$scopedDept = resolveOwnedSubjectDepartmentScope($user, $departmentId);
if (($user['role'] ?? '') === 'ProgramHead' && $scopedDept === null) {
    jsonError('Program Head has no assigned department.', 403);
}
$departmentId = $scopedDept ?? '';

require_once dirname(__DIR__, 2) . '/includes/Subject.php';

$summaries = fetchCurriculumRecords($departmentId !== '' ? $departmentId : null);
$selected = null;
try {
    $selected = resolveCurriculumSelection(
        $departmentId !== '' ? $departmentId : null,
        $curriculumId !== '' ? $curriculumId : null,
        $year > 0 ? $year : null
    );
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
}

if ($selected === null && $summaries !== []) {
    $selected = $summaries[0];
}

$subjects = [];
$compare = null;
if ($selected !== null) {
    $selectedId = (string) ($selected['uid'] ?? '');
    $selectedYear = (int) ($selected['curriculumYear'] ?? 0);
    if ($selectedId !== '') {
        $subjects = fetchSubjects(
            $departmentId !== '' ? $departmentId : null,
            null,
            null,
            SUBJECT_STATUS_ACTIVE,
            '',
            null,
            null,
            false,
            null,
            $selectedId
        );
    } elseif ($selectedYear > 0) {
        $subjects = fetchSubjects(
            $departmentId !== '' ? $departmentId : null,
            null,
            null,
            SUBJECT_STATUS_ACTIVE,
            '',
            $selectedYear
        );
    }

    $previous = $selectedId !== '' ? findPreviousCurriculumForCompare($selected, $summaries) : null;
    if ($compareFrom > 0 && $departmentId !== '') {
        $fromYear = $compareFrom;
        $compare = compareCurriculumYears($departmentId, $fromYear, $selectedYear);
        $compare['fromLabel'] = (string) $fromYear;
        $compare['toLabel'] = (string) $selectedYear;
    } elseif ($previous !== null && $departmentId !== '' && $selectedId !== '') {
        $older = fetchSubjects(
            $departmentId,
            null,
            null,
            SUBJECT_STATUS_ACTIVE,
            '',
            null,
            null,
            false,
            null,
            (string) $previous['uid']
        );
        $compare = compareCurriculumBySelection(
            $older,
            $subjects,
            (int) $previous['curriculumYear'],
            $selectedYear
        );
        $compare['fromLabel'] = (string) ($previous['majorName'] ?? '') . ' · ' . (string) $previous['curriculumYear'];
        $compare['toLabel'] = (string) ($selected['majorName'] ?? '') . ' · ' . (string) $selectedYear;
    }
}

jsonSuccess([
    'curricula' => $summaries,
    'curriculumId' => $selected !== null ? ($selected['uid'] ?? null) : null,
    'curriculumYear' => $selected !== null ? ((int) ($selected['curriculumYear'] ?? 0) ?: null) : null,
    'selectedCurriculum' => $selected,
    'subjects' => $subjects,
    'compare' => $compare,
    'filters' => [
        'departmentId' => $departmentId !== '' ? $departmentId : null,
    ],
]);
