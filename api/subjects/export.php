<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/Subject.php';
require_once dirname(__DIR__, 2) . '/includes/Curriculum.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Dean', 'ProgramHead']);

$departmentId = isset($_GET['departmentId']) ? trim((string) $_GET['departmentId']) : '';

$scopedDept = resolveOwnedSubjectDepartmentScope($user, $departmentId);
if (($user['role'] ?? '') === 'ProgramHead' && $scopedDept === null) {
    jsonError('Program Head has no assigned department.', 403);
}
$departmentId = $scopedDept ?? '';

$curriculumId = isset($_GET['curriculumId']) ? trim((string) $_GET['curriculumId']) : '';
$year = isset($_GET['curriculumYear']) ? (int) $_GET['curriculumYear'] : 0;

$subjects = [];
$filename = 'curriculum.csv';

if ($curriculumId !== '') {
    $curriculum = fetchCurriculumById($curriculumId);
    if ($curriculum === null) {
        jsonError('Curriculum not found. Select a curriculum card, then download again.', 404);
    }
    if ($departmentId !== '' && $curriculum['departmentId'] !== $departmentId) {
        jsonError('Curriculum does not belong to this department.', 403);
    }
    $subjects = fetchSubjects(
        $departmentId !== '' ? $departmentId : (string) $curriculum['departmentId'],
        null,
        null,
        SUBJECT_STATUS_ACTIVE,
        '',
        null,
        null,
        false,
        null,
        $curriculumId
    );
    $filename = sprintf(
        'curriculum-%s-%d.csv',
        preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $curriculum['majorName']) ?: 'program',
        (int) $curriculum['curriculumYear']
    );
} else {
    if ($year <= 0) {
        $summaries = fetchCurriculumRecords($departmentId !== '' ? $departmentId : null);
        $year = (int) ($summaries[0]['curriculumYear'] ?? 0);
        if ($curriculumId === '' && $summaries !== []) {
            $selected = $summaries[0];
            $selectedId = trim((string) ($selected['uid'] ?? ''));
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
                $filename = sprintf(
                    'curriculum-%s-%d.csv',
                    preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($selected['majorName'] ?? 'program')) ?: 'program',
                    (int) ($selected['curriculumYear'] ?? $year)
                );
            }
        }
    }

    if ($subjects === [] && $year > 0) {
        $subjects = fetchSubjects(
            $departmentId !== '' ? $departmentId : null,
            null,
            null,
            SUBJECT_STATUS_ACTIVE,
            '',
            $year
        );
        $filename = sprintf('curriculum-%d.csv', $year);
    }

    if ($year <= 0 && $subjects === []) {
        jsonError('Select a curriculum to download.', 422);
    }
}

if ($subjects === []) {
    jsonError('No subjects in this curriculum.', 422);
}

$csv = buildCurriculumExportCsv($subjects);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');
echo "\xEF\xBB\xBF";
echo $csv;
exit;
