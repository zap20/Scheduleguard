<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/Curriculum.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Dean', 'ProgramHead']);
$body = requestBody();

$departmentId = trim((string) ($body['departmentId'] ?? ''));
$scopedDept = resolveOwnedSubjectDepartmentScope($user, $departmentId);
if (($user['role'] ?? '') === 'ProgramHead' && $scopedDept === null) {
    jsonError('Program Head has no assigned department.', 403);
}
if ($scopedDept !== null && $scopedDept !== '') {
    $body['departmentId'] = $scopedDept;
}

try {
    $curriculum = createCurriculumRecord($body);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
} catch (RuntimeException $e) {
    jsonError($e->getMessage(), 500);
}

logAudit(
    $user['uid'],
    'CREATE',
    'curriculum',
    sprintf(
        'Created curriculum %s (%s).',
        $curriculum['majorName'],
        $curriculum['curriculumYear']
    ),
    $curriculum['uid']
);

jsonSuccess(['curriculum' => $curriculum], 201);
