<?php

declare(strict_types=1);

/**
 * Program Head: custom irregular schedule for a specific student.
 *
 * GET  ?students=1
 * GET  ?offerings=1&blockKind=regular|irregular
 * GET  ?studentId=
 * GET  ?lookupSubject=1&studentId=&code=IT322  — conflict-free subject options
 * POST { action, studentId, ... }
 *   action: add | remove | block | set | lookup
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/EnrollmentPermissions.php';
require_once dirname(__DIR__, 2) . '/includes/StudentCustomSchedule.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $user = requireEnrollmentActor(ENROLLMENT_PERM_ASSIGN_IRREGULAR);
    $departmentId = requireEnrollmentDepartment($user['uid']);
    $term = currentTermWindow();

    if (!empty($_GET['students'])) {
        jsonSuccess([
            'term' => $term,
            'students' => fetchApprovedIrregularStudents($departmentId),
        ]);
    }

    if (!empty($_GET['offerings'])) {
        $yearLevel = isset($_GET['yearLevel']) ? trim((string) $_GET['yearLevel']) : '';
        $blockKind = isset($_GET['blockKind']) ? trim((string) $_GET['blockKind']) : '';
        jsonSuccess([
            'term' => $term,
            'offerings' => fetchBlockOfferingCatalog(
                $departmentId,
                $yearLevel !== '' ? $yearLevel : null,
                (int) $term['academicYear'],
                (string) $term['semester'],
                $blockKind !== '' ? $blockKind : null
            ),
        ]);
    }

    $studentId = isset($_GET['studentId']) ? trim((string) $_GET['studentId']) : '';

    if (!empty($_GET['lookupSubject']) && $studentId !== '') {
        $code = trim((string) ($_GET['code'] ?? $_GET['subjectCode'] ?? ''));
        if ($code === '') {
            jsonError('code is required for subject lookup.', 422);
        }
        jsonSuccess(findConflictFreeSubjectOptions(
            $studentId,
            $code,
            $departmentId,
            (int) $term['academicYear'],
            (string) $term['semester']
        ));
    }

    if ($studentId === '') {
        jsonError('Provide studentId, offerings=1, or students=1.', 422);
    }

    jsonSuccess(fetchStudentCustomScheduleContext($studentId, $departmentId));
}

if ($method !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$user = requireEnrollmentActor(ENROLLMENT_PERM_ASSIGN_IRREGULAR);
$departmentId = requireEnrollmentDepartment($user['uid']);
$body = requestBody();

$studentId = trim((string) ($body['studentId'] ?? ''));
if ($studentId === '') {
    jsonError('studentId is required.', 422);
}

$action = strtolower(trim((string) ($body['action'] ?? 'add')));
$preview = !empty($body['preview']);
$replaceExisting = !empty($body['replaceExisting']);
$generateMissing = !empty($body['generateMissing']);
$term = currentTermWindow();

try {
    if ($action === 'lookup') {
        $code = trim((string) ($body['code'] ?? $body['command'] ?? $body['subjectCode'] ?? ''));
        if ($code === '') {
            jsonError('Subject code is required.', 422);
        }
        jsonSuccess(findConflictFreeSubjectOptions(
            $studentId,
            $code,
            $departmentId,
            (int) $term['academicYear'],
            (string) $term['semester']
        ));
    }

    if ($action === 'remove') {
        $scheduleIds = $body['scheduleIds'] ?? [];
        if (!is_array($scheduleIds) || $scheduleIds === []) {
            jsonError('scheduleIds is required for remove.', 422);
        }
        if ($preview) {
            jsonSuccess([
                'preview' => true,
                'action' => 'remove',
                'scheduleIds' => array_values(array_map('strval', $scheduleIds)),
            ]);
        }
        jsonSuccess(removeSchedulesFromStudent(
            $studentId,
            array_values(array_map('strval', $scheduleIds)),
            $user['uid']
        ));
    }

    if ($action === 'block') {
        $classBlockId = trim((string) ($body['classBlockId'] ?? ''));
        if ($classBlockId === '') {
            jsonError('classBlockId is required for block action.', 422);
        }
        $block = fetchClassBlockById($classBlockId);
        if ($block === null) {
            jsonError('Class block not found.', 404);
        }
        assertEnrollmentBlockDepartment($user, (string) $block['departmentId']);

        $scheduleIds = findScheduleIdsFromOfferingBlocks([$classBlockId]);
        if ($preview) {
            $conflicts = $replaceExisting
                ? checkStudentScheduleTimeConflicts('', $scheduleIds)
                : checkStudentScheduleTimeConflicts($studentId, $scheduleIds);
            jsonSuccess([
                'preview' => true,
                'action' => 'block',
                'classBlockId' => $classBlockId,
                'blockName' => $block['name'],
                'scheduleIds' => $scheduleIds,
                'scheduleCount' => count($scheduleIds),
                'conflicts' => $conflicts,
                'replaceExisting' => $replaceExisting,
            ]);
        }
        jsonSuccess(applyRegularBlockBaseToStudent(
            $studentId,
            $classBlockId,
            $user['uid'],
            $replaceExisting
        ));
    }

    $scheduleIds = [];
    $meta = [];
    $mode = strtolower(trim((string) ($body['mode'] ?? '')));

    if ($action === 'parse' || $mode === 'parse') {
        $raw = trim((string) ($body['command'] ?? $body['code'] ?? $body['subjectCode'] ?? ''));
        if ($raw !== '' && !empty($body['scheduleIds']) && is_array($body['scheduleIds'])) {
            $scheduleIds = array_values(array_map('strval', $body['scheduleIds']));
            $meta = ['scheduleIds' => $scheduleIds, 'picked' => true];
        } elseif ($raw !== '') {
            $lookup = findConflictFreeSubjectOptions(
                $studentId,
                $raw,
                $departmentId,
                (int) $term['academicYear'],
                (string) $term['semester']
            );
            $idx = (int) ($body['selectedOptionIndex'] ?? -1);
            $picked = null;
            if ($idx >= 0 && isset($lookup['options'][$idx])) {
                $picked = $lookup['options'][$idx];
            } else {
                foreach ($lookup['options'] as $option) {
                    if (!empty($option['conflictFree'])) {
                        $picked = $option;
                        break;
                    }
                }
            }
            if ($picked === null && $generateMissing) {
                $resolved = resolveScheduleIdsFromParseCommands(
                    $studentId,
                    $raw,
                    $departmentId,
                    $user['uid'],
                    true
                );
                $scheduleIds = $resolved['scheduleIds'];
                $meta = $resolved;
            } elseif ($picked !== null) {
                $scheduleIds = $picked['scheduleIds'];
                $meta = ['lookup' => $lookup, 'picked' => $picked];
            } else {
                jsonError(
                    'No conflict-free schedule found for '
                    . ($lookup['subjectCodeDisplay'] ?? $raw)
                    . '. Pick another block or adjust the current schedule.',
                    422,
                    ['lookup' => $lookup]
                );
            }
        } else {
            jsonError('Subject code is required (e.g. IT 322).', 422);
        }
    } elseif (!empty($body['scheduleIds']) && is_array($body['scheduleIds'])) {
        $scheduleIds = array_values(array_map('strval', $body['scheduleIds']));
        $meta = ['scheduleIds' => $scheduleIds];
    } elseif (!empty($body['classBlockIds']) && is_array($body['classBlockIds'])) {
        $scheduleIds = findScheduleIdsFromOfferingBlocks($body['classBlockIds']);
        $meta = ['classBlockIds' => array_values(array_map('strval', $body['classBlockIds']))];
    } else {
        jsonError('Provide scheduleIds, classBlockIds, or a subject code.', 422);
    }

    $conflicts = ($action === 'set' || $replaceExisting)
        ? checkStudentScheduleTimeConflicts('', $scheduleIds)
        : checkStudentScheduleTimeConflicts($studentId, $scheduleIds);

    if ($preview) {
        jsonSuccess([
            'preview' => true,
            'action' => $action === 'set' ? 'set' : 'add',
            'studentId' => $studentId,
            'scheduleIds' => $scheduleIds,
            'scheduleCount' => count($scheduleIds),
            'conflicts' => $conflicts,
            'meta' => $meta,
        ]);
    }

    if ($conflicts !== [] && ($action === 'set' || $replaceExisting)) {
        jsonError(
            'Selected meetings overlap: '
            . $conflicts[0]['a']
            . ' vs '
            . $conflicts[0]['b']
            . ' on '
            . $conflicts[0]['day']
            . '.',
            422,
            ['conflicts' => $conflicts]
        );
    }

    $useReplace = $action === 'set' || $replaceExisting;
    $result = applyStudentCustomSchedule(
        $studentId,
        $scheduleIds,
        $user['uid'],
        $useReplace
    );
    $result['action'] = $action;
    $result['meta'] = $meta;

    logAudit(
        $user['uid'],
        $useReplace ? 'SET' : 'ADD',
        'student_custom_schedule',
        sprintf(
            '%s irregular schedule for %s (%d meetings)',
            $useReplace ? 'Set' : 'Added to',
            $result['studentName'] ?? $studentId,
            (int) ($result['scheduleCount'] ?? 0)
        ),
        $studentId
    );

    jsonSuccess($result);
} catch (DomainException $e) {
    $msg = $e->getMessage();
    if (str_starts_with($msg, 'NOT_CLEARED:')) {
        jsonError(substr($msg, 12), 409);
    }
    if (str_starts_with($msg, 'NOT_EVALUATED:')) {
        jsonError(substr($msg, 14), 409);
    }
    jsonError($msg, 409);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
} catch (RuntimeException $e) {
    jsonError($e->getMessage(), 500);
}
