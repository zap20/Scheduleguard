<?php

declare(strict_types=1);

/**
 * Role-specific dashboard payload for the post-login landing page.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/Dashboard.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

try {
    $user = requireRoles([]);
} catch (RuntimeException $e) {
    if (str_contains($e->getMessage(), 'Database connection failed')) {
        jsonError($e->getMessage(), 503);
    }
    throw $e;
}

$period = isset($_GET['period']) ? trim((string) $_GET['period']) : 'monthly';
$departmentId = isset($_GET['departmentId']) ? trim((string) $_GET['departmentId']) : '';

$payload = match ($user['role']) {
    'Faculty' => buildFacultyDashboard($user['uid']),
    'Student' => buildStudentDashboard($user['uid']),
    'Dean' => buildDeanDashboard($period, $user['uid']),
    'HR' => buildHrDashboard($departmentId !== '' ? $departmentId : null, $period),
    'ProgramHead' => buildProgramHeadDashboard($user['uid']),
    default => [
        'role' => $user['role'],
        'message' => 'No web dashboard widgets are configured for this role yet.',
    ],
};

jsonSuccess([
    'user' => [
        'uid' => $user['uid'],
        'firstName' => $user['firstName'],
        'lastName' => $user['lastName'],
        'email' => $user['email'],
        'role' => $user['role'],
    ],
    'dashboard' => $payload,
]);
