<?php

declare(strict_types=1);

/**
 * This week's attendance per class meeting, for coloring the weekly schedule.
 *
 * GET /api/attendance/week.php
 * → { weekStart, weekEnd, today, classes: { <scheduleId>: { date, status, outStatus,
 *      missingTimeOut, timeIn, timeOut } } }
 *
 * status is the time-in status (Present / Late / Absent / WrongRoom / NoSchedule /
 * NotVisited / Excused), OnLeave when the faculty member is on leave that day, or
 * null with only a time out. Classes of faculty on leave are included with no scan. Classes with no scan this week are left out.
 * Dean and Program Head see their own department only, like the weekly schedule.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/AttendanceHr.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Checker', 'Dean', 'ProgramHead', 'HR']);

$departmentId = null;
if (in_array($user['role'], ['Dean', 'ProgramHead'], true)) {
    $departmentId = userDepartmentId($user['uid']);
}

$today = new DateTimeImmutable('today');
$weekStart = $today->modify('monday this week');
$weekEnd = $weekStart->modify('+6 days');

$rows = fetchAttendanceReview(
    $departmentId,
    $weekStart->format('Y-m-d'),
    $weekEnd->format('Y-m-d')
);

$classes = [];
foreach ($rows as $row) {
    $scheduleId = (string) $row['schedule']['uid'];
    $date = substr((string) ($row['timeIn'] ?? $row['timeOut'] ?? $row['timestamp']), 0, 10);
    // Several dates for one meeting can't happen in one week (one weekday each);
    // keep the newest if they somehow do. Rows come newest first.
    if (isset($classes[$scheduleId])) {
        continue;
    }
    $classes[$scheduleId] = [
        'date' => $date,
        'status' => $row['timeIn'] === null
            ? null
            : (!empty($row['onLeave']) ? 'OnLeave' : (string) $row['status']),
        'outStatus' => $row['outStatus'] ?? null,
        'missingTimeOut' => (bool) ($row['missingTimeOut'] ?? false),
        'timeIn' => $row['timeIn'] ?? null,
        'timeOut' => $row['timeOut'] ?? null,
    ];
}

// Faculty on leave this week: their classes on leave days show On leave.
$leaveDays = facultyLeaveDays($weekStart->format('Y-m-d'), $weekEnd->format('Y-m-d'));
if ($leaveDays !== []) {
    $ids = array_keys($leaveDays);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $sql = "SELECT uid, facultyId, day FROM schedule
            WHERE facultyId IN ($placeholders) AND LOWER(status) = 'confirmed'";
    $params = $ids;
    if ($departmentId !== null) {
        $sql .= ' AND departmentId = ?';
        $params[] = $departmentId;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $class) {
        $scheduleId = (string) $class['uid'];
        if (isset($classes[$scheduleId])) {
            continue; // a scan or mark already shows
        }
        $date = $weekStart->modify(strtolower((string) $class['day']) . ' this week')->format('Y-m-d');
        $type = $leaveDays[(string) $class['facultyId']][$date] ?? null;
        if ($type === null) {
            continue;
        }
        $classes[$scheduleId] = [
            'date' => $date,
            'status' => 'OnLeave',
            'leaveType' => $type,
            'outStatus' => null,
            'missingTimeOut' => false,
            'timeIn' => null,
            'timeOut' => null,
        ];
    }
}

jsonSuccess([
    'weekStart' => $weekStart->format('Y-m-d'),
    'weekEnd' => $weekEnd->format('Y-m-d'),
    'today' => $today->format('Y-m-d'),
    'classes' => (object) $classes,
]);
