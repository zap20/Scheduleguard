<?php

declare(strict_types=1);

/**
 * Manage departments (HR).
 *   GET   → every department with status and counts
 *   POST  {name}              → add a department (starts Active)
 *   PATCH {uid, name?, status?} → rename, or switch Active / Inactive
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/Department.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$user = requireRoles(['HR']);

if ($method === 'GET') {
    jsonSuccess(['departments' => fetchDepartmentsWithCounts()]);
}

$body = requestBody();

if ($method === 'POST') {
    try {
        $dept = createDepartment((string) ($body['name'] ?? ''));
    } catch (InvalidArgumentException $e) {
        jsonError($e->getMessage(), 422);
    }
    logAudit($user['uid'], 'CREATE', 'department', sprintf('Added department %s.', $dept['name']), $dept['uid']);
    jsonSuccess(['department' => $dept], 201);
}

if ($method === 'PATCH' || $method === 'PUT') {
    $uid = trim((string) ($body['uid'] ?? ''));
    if ($uid === '') {
        jsonError('uid is required.', 422);
    }
    $changes = array_intersect_key($body, ['name' => true, 'status' => true]);
    if (!$changes) {
        jsonError('Nothing to change: send name or status.', 422);
    }
    try {
        $result = updateDepartment($uid, $changes);
    } catch (InvalidArgumentException $e) {
        $message = $e->getMessage();
        jsonError($message, $message === 'Department not found.' ? 404 : 422);
    }

    $before = $result['before'];
    $after = $result['after'];
    $parts = [];
    if ($before['name'] !== $after['name']) {
        $parts[] = sprintf('renamed %s to %s', $before['name'], $after['name']);
    }
    if ($before['status'] !== $after['status']) {
        $parts[] = sprintf('set %s to %s', $after['name'], $after['status']);
    }
    if ($parts) {
        logAudit($user['uid'], 'UPDATE', 'department', ucfirst(implode('; ', $parts)) . '.', $uid);
    }
    jsonSuccess(['department' => $after]);
}

jsonError('Method not allowed.', 405);
