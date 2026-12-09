<?php

declare(strict_types=1);

/**
 * Faculty leave.
 *
 * GET    /api/leave/index.php[?facultyId=&dateFrom=&dateTo=&departmentId=]  → { leaves, types }
 *        HR, Dean, Program Head (own department) and Checker can read.
 * POST   /api/leave/index.php  { facultyId, dateFrom, dateTo, leaveType, note? }  (HR)
 * DELETE /api/leave/index.php?uid=…  (HR)
 *
 * Absences and Not visited marks on leave days count as On leave (nothing counted).
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/AttendanceHr.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $user = requireRoles(['HR', 'Dean', 'ProgramHead', 'Checker']);
    $departmentId = trim((string) ($_GET['departmentId'] ?? ''));
    if (in_array($user['role'], ['Dean', 'ProgramHead'], true)) {
        $departmentId = (string) (userDepartmentId($user['uid']) ?? '');
    }
    $leaves = fetchFacultyLeaves(
        trim((string) ($_GET['facultyId'] ?? '')) ?: null,
        trim((string) ($_GET['dateFrom'] ?? '')) ?: null,
        trim((string) ($_GET['dateTo'] ?? '')) ?: null,
        $departmentId !== '' ? $departmentId : null
    );
    jsonSuccess(['leaves' => $leaves, 'types' => FACULTY_LEAVE_TYPES]);
}

$user = requireRoles(['HR']);

if ($method === 'POST') {
    $body = requestBody();
    try {
        $leave = createFacultyLeave(
            trim((string) ($body['facultyId'] ?? '')),
            trim((string) ($body['dateFrom'] ?? '')),
            trim((string) ($body['dateTo'] ?? '')),
            trim((string) ($body['leaveType'] ?? '')),
            isset($body['note']) ? (string) $body['note'] : null,
            $user['uid']
        );
    } catch (InvalidArgumentException $e) {
        jsonError($e->getMessage(), 422);
    }
    jsonSuccess(['leave' => $leave], 201);
}

if ($method === 'DELETE') {
    $uid = trim((string) ($_GET['uid'] ?? ''));
    if ($uid === '') {
        jsonError('uid is required.', 422);
    }
    try {
        deleteFacultyLeave($uid, $user['uid']);
    } catch (RuntimeException $e) {
        jsonError($e->getMessage(), 404);
    }
    jsonSuccess(['deleted' => $uid]);
}

jsonError('Method not allowed.', 405);
