<?php

declare(strict_types=1);

/**
 * Move a faculty offering to another faculty: every meeting of that subject
 * and block moves together.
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
        'Reassigned %s (%s), %d meeting(s), from %s to %s.',
        (string) $result['subjectCode'],
        (string) $result['blockName'],
        (int) $result['updatedMeetings'],
        (string) $result['fromFacultyName'],
        (string) $result['toFacultyName']
    ),
    $scheduleId
);

jsonSuccess(['result' => $result]);
