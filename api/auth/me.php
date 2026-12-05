<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/EnrollmentPermissions.php';
require_once dirname(__DIR__, 2) . '/includes/Term.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$auth = requireRoles([]);

$stmt = db()->prepare(
    'SELECT uid, departmentId, firstName, lastName, email, role, phoneNumber, status, createdAt
     FROM userProfile
     WHERE uid = :uid
     LIMIT 1'
);
$stmt->execute([':uid' => $auth['uid']]);
$user = $stmt->fetch();

if (!$user) {
    jsonError('User not found.', 404);
}

$profile = enrollmentActorProfile($auth);

// Shown in every page header: department and active term.
$profile['departmentName'] = null;
if (!empty($profile['departmentId'])) {
    $deptStmt = db()->prepare('SELECT name FROM department WHERE uid = :uid LIMIT 1');
    $deptStmt->execute([':uid' => $profile['departmentId']]);
    $deptName = $deptStmt->fetchColumn();
    $profile['departmentName'] = $deptName === false ? null : (string) $deptName;
}
try {
    $profile['termLabel'] = currentTermWindow()['label'] ?? null;
} catch (Throwable $e) {
    $profile['termLabel'] = null;
}

jsonSuccess([
    'user' => $profile,
    'role' => $user['role'],
]);
