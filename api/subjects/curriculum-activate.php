<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/Curriculum.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Dean', 'ProgramHead']);
$body = requestBody();

$curriculumId = trim((string) ($body['curriculumId'] ?? ''));
if ($curriculumId === '') {
    jsonError('curriculumId is required.', 422);
}

$statusRaw = strtolower(trim((string) ($body['status'] ?? '')));
if (array_key_exists('active', $body)) {
    $active = filter_var($body['active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($active === null) {
        jsonError('active must be true or false.', 422);
    }
} elseif ($statusRaw === 'inactive' || $statusRaw === '0') {
    $active = false;
} else {
    $active = true;
}

$departmentId = trim((string) ($body['departmentId'] ?? ''));
$scopedDept = resolveOwnedSubjectDepartmentScope($user, $departmentId);
if (($user['role'] ?? '') === 'ProgramHead' && $scopedDept === null) {
    jsonError('Program Head has no assigned department.', 403);
}

try {
    $curriculum = setCurriculumActiveState(
        $curriculumId,
        $active,
        $scopedDept !== null && $scopedDept !== '' ? $scopedDept : null
    );
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
} catch (RuntimeException $e) {
    jsonError($e->getMessage(), 500);
}

logAudit(
    $user['uid'],
    'UPDATE',
    'curriculum',
    sprintf(
        'Set curriculum %s (%s) to %s.',
        $curriculum['majorName'],
        $curriculum['curriculumYear'],
        $active ? 'Active' : 'Inactive'
    ),
    $curriculum['uid']
);

jsonSuccess(['curriculum' => $curriculum]);
