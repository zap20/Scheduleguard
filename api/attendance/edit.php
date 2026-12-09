<?php

declare(strict_types=1);

/**
 * HR edits one attendance record.
 *
 * GET  /api/attendance/edit.php?uid=…   → { history: [...] } every HR change, newest first
 * POST /api/attendance/edit.php  { uid, action: "excuse"|"restore", reason }
 *      excuse: Absent / Late / Early out / Not visited → Excused (not counted).
 *      restore: undo HR's change, back to the status before it.
 * A reason (at least 5 characters) is required. RBAC: HR.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/AttendanceHr.php';

$user = requireRoles(['HR']);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $uid = trim((string) ($_GET['uid'] ?? ''));
    if ($uid === '') {
        jsonError('uid is required.', 422);
    }
    jsonSuccess(['history' => fetchAttendanceEdits($uid)]);
}

if ($method !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$body = requestBody();
try {
    $result = hrEditAttendance(
        trim((string) ($body['uid'] ?? '')),
        (string) ($body['action'] ?? ''),
        (string) ($body['reason'] ?? ''),
        $user['uid']
    );
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
} catch (RuntimeException $e) {
    jsonError($e->getMessage(), 404);
}

jsonSuccess($result);
