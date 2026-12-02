<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/SystemSettings.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Dean']);
$body = requestBody();

$academicYear = (int) ($body['academicYear'] ?? 0);
$semester = trim((string) ($body['semester'] ?? ''));

$before = currentTermWindow();

try {
    $term = saveActiveTerm($academicYear, $semester);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
} catch (RuntimeException $e) {
    jsonError($e->getMessage(), 500);
}

logAudit(
    $user['uid'],
    'UPDATE',
    'systemSetting',
    sprintf('Changed active term from %s to %s.', $before['label'], $term['label']),
    ACTIVE_TERM_SETTING_KEY
);

jsonSuccess(['activeTerm' => $term]);
