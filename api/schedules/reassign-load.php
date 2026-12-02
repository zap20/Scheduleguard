<?php

declare(strict_types=1);

/**
 * Move one faculty meeting to another faculty.
 * Body: { "scheduleId": "...", "facultyId": "..." }
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/FacultyLoad.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Dean']);
$body = requestBody();
$scheduleId = trim((string) ($body['scheduleId'] ?? $body['uid'] ?? ''));
$facultyId = trim((string) ($body['facultyId'] ?? $body['toFacultyId'] ?? ''));

if ($scheduleId === '') {
    jsonError('scheduleId is required.', 422);
}
if ($facultyId === '') {
    jsonError('Select a faculty to receive this meeting.', 422);
}

try {
    $result = reassignFacultyLoadOfferingByScheduleId($scheduleId, $facultyId);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
}

logAudit(
    $user['uid'],
    'ASSIGN',
    'faculty_load',
    sprintf(
        'Reassigned %s (%s) %s %s from %s to %s.',
        (string) $result['subjectCode'],
        (string) $result['blockName'],
        (string) $result['day'],
        (string) $result['startTime'],
        (string) $result['fromFacultyName'],
        (string) $result['toFacultyName']
    ),
    $scheduleId
);

jsonSuccess(['result' => $result]);
