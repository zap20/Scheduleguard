<?php

declare(strict_types=1);

/**
 * Dean deletes a class block and all linked meetings / student assignments.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/ClassBlock.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Dean']);
$body = requestBody();
$classBlockId = trim((string) ($body['classBlockId'] ?? $body['uid'] ?? ''));

if ($classBlockId === '') {
    jsonError('classBlockId is required.', 422);
}

$departmentId = userDepartmentId($user['uid']);

try {
    $result = deleteClassBlock(
        $classBlockId,
        $departmentId !== null && $departmentId !== '' ? $departmentId : null
    );
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
} catch (Throwable $e) {
    jsonError('Failed to delete class block: ' . $e->getMessage(), 500);
}

$block = $result['block'];
logAudit(
    $user['uid'],
    'DELETE',
    'class_block',
    sprintf(
        'Deleted class block "%s" (%s, AY%d Sem %s) — %d meeting(s), %d student(s) removed.',
        $block['name'],
        $block['yearLevel'],
        $block['academicYear'],
        $block['semester'],
        $result['scheduleCount'],
        $result['memberCount']
    ),
    $classBlockId
);

jsonSuccess([
    'deleted' => true,
    'blockName' => $block['name'],
    'scheduleCount' => $result['scheduleCount'],
    'memberCount' => $result['memberCount'],
]);
