<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';

/**
 * Grace window after class start.
 * Arrive within grace → 0 late minutes.
 * Arrive after grace → late minutes count from class start (includes the grace window).
 * Example: 07:00 start, scan 07:15 → 0; scan 07:35 → 35 late minutes.
 */
function attendanceGraceMinutes(): int
{
    $raw = getenv('ATTENDANCE_GRACE_MINUTES');
    if ($raw === false || $raw === '') {
        $raw = $_ENV['ATTENDANCE_GRACE_MINUTES'] ?? '20';
    }
    $minutes = (int) $raw;
    return max(0, min(180, $minutes));
}

/**
 * Early-out grace before class end. A time-out scan inside this window
 * (e.g. 16:45 or later for a 17:00 end) is on time; earlier is EarlyOut.
 */
function attendanceEarlyOutGraceMinutes(): int
{
    $raw = getenv('ATTENDANCE_EARLY_OUT_GRACE_MINUTES');
    if ($raw === false || $raw === '') {
        $raw = $_ENV['ATTENDANCE_EARLY_OUT_GRACE_MINUTES'] ?? '15';
    }
    return max(0, min(180, (int) $raw));
}

/**
 * Auto-marking absences on sync starts on this date; earlier days are not filled in.
 */
function attendanceAutoAbsentSince(): string
{
    $raw = getenv('ATTENDANCE_AUTO_ABSENT_SINCE');
    if ($raw === false || $raw === '') {
        $raw = $_ENV['ATTENDANCE_AUTO_ABSENT_SINCE'] ?? '2026-12-08';
    }
    return (string) $raw;
}

/**
 * Time-out scans started on this date. Older time-in records have no time out
 * and are not flagged as "missing time out".
 */
function attendanceTimeOutSince(): string
{
    $raw = getenv('ATTENDANCE_TIME_OUT_SINCE');
    if ($raw === false || $raw === '') {
        $raw = $_ENV['ATTENDANCE_TIME_OUT_SINCE'] ?? '2026-12-08';
    }
    return (string) $raw;
}

/** "HH:MM" or "HH:MM:SS" → seconds since midnight on 1970-01-01, or null. */
function attendanceClockTs(string $time): ?int
{
    $t = substr(trim($time), 0, 8);
    if (strlen($t) === 5) {
        $t .= ':00';
    }
    $ts = strtotime('1970-01-01 ' . $t);
    return $ts === false ? null : $ts;
}

/**
 * Status for a time-out scan: EarlyOut when it is more than the early-out
 * grace before the class end time, otherwise Present.
 */
function attendanceOutStatus(string $endTime, string $scanTimestamp, ?int $graceMinutes = null): string
{
    $grace = $graceMinutes ?? attendanceEarlyOutGraceMinutes();
    $endTs = attendanceClockTs($endTime);
    $scanTs = attendanceClockTs(date('H:i:s', strtotime($scanTimestamp) ?: time()));
    if ($endTs === null || $scanTs === null) {
        return 'Present';
    }
    return $scanTs < $endTs - ($grace * 60) ? 'EarlyOut' : 'Present';
}

/**
 * Scheduled class length in minutes from startTime/endTime (HH:MM or HH:MM:SS).
 */
function scheduleDurationMinutes(string $startTime, string $endTime): int
{
    $start = substr(trim($startTime), 0, 8);
    $end = substr(trim($endTime), 0, 8);
    if (strlen($start) === 5) {
        $start .= ':00';
    }
    if (strlen($end) === 5) {
        $end .= ':00';
    }

    $startTs = strtotime('1970-01-01 ' . $start);
    $endTs = strtotime('1970-01-01 ' . $end);
    if ($startTs === false || $endTs === false || $endTs <= $startTs) {
        return 0;
    }

    return (int) (($endTs - $startTs) / 60);
}

/**
 * Maximum countable minutes for a class slot (full scheduled duration).
 */
function scheduleBillableMinutes(string $startTime, string $endTime, ?int $graceMinutes = null): int
{
    unset($graceMinutes); // Grace only zeros late when arrival is inside the window.
    return scheduleDurationMinutes($startTime, $endTime);
}

/**
 * Count late / absent minutes for one attendance row using schedule times + grace.
 *
 * Rules:
 * - Present: 0 countable minutes
 * - WrongRoom / NoSchedule: checker warning notices only (0 countable minutes)
 * - Late within grace (start → start+grace): 0 late minutes
 * - Late after grace: minutes from class start to scan (e.g. 07:35 → 35), capped at class end
 * - Absent: full class duration (start → end)
 * - EarlyOut (time-out scan): minutes from the scan to class end
 *   (e.g. 16:20 for a 17:00 end → 40). Inside the 15-minute grace it is Present.
 *
 * @return array{lateMinutes:int,absentMinutes:int,earlyOutMinutes:int,graceMinutes:int,slotMinutes:int,billableMinutes:int}
 */
function attendanceCountedMinutes(
    string $status,
    string $startTime,
    string $endTime,
    string $scanTimestamp,
    ?int $graceMinutes = null
): array {
    $grace = $graceMinutes ?? attendanceGraceMinutes();
    $slotMinutes = scheduleDurationMinutes($startTime, $endTime);
    $result = [
        'lateMinutes' => 0,
        'absentMinutes' => 0,
        'earlyOutMinutes' => 0,
        'graceMinutes' => $grace,
        'slotMinutes' => $slotMinutes,
        'billableMinutes' => $slotMinutes,
    ];

    if ($slotMinutes <= 0) {
        return $result;
    }

    // Checker warning notices — not attendance outcomes. NotVisited: the checker
    // did not visit, so nothing is counted either way.
    if ($status === 'WrongRoom' || $status === 'NoSchedule' || $status === 'NotVisited') {
        return $result;
    }

    if ($status === 'Absent') {
        $result['absentMinutes'] = $slotMinutes;
        return $result;
    }

    if ($status === 'EarlyOut') {
        $endTs = attendanceClockTs($endTime);
        $scanTs = attendanceClockTs(date('H:i:s', strtotime($scanTimestamp) ?: time()));
        if ($endTs !== null && $scanTs !== null && $scanTs < $endTs) {
            $result['earlyOutMinutes'] = min($slotMinutes, (int) (($endTs - $scanTs) / 60));
        }
        return $result;
    }

    if ($status !== 'Late') {
        return $result;
    }

    $start = substr(trim($startTime), 0, 8);
    $end = substr(trim($endTime), 0, 8);
    if (strlen($start) === 5) {
        $start .= ':00';
    }
    if (strlen($end) === 5) {
        $end .= ':00';
    }

    $scanTime = date('H:i:s', strtotime($scanTimestamp) ?: time());
    $startTs = strtotime('1970-01-01 ' . $start);
    $endTs = strtotime('1970-01-01 ' . $end);
    $scanTs = strtotime('1970-01-01 ' . $scanTime);
    if ($startTs === false || $endTs === false || $scanTs === false) {
        return $result;
    }

    $graceEndTs = $startTs + ($grace * 60);
    if ($scanTs <= $graceEndTs) {
        // Inside grace — forgiven (0 late minutes).
        return $result;
    }

    // Past grace: count from class start (includes the 20 grace minutes).
    $lateUntil = min($scanTs, $endTs);
    $result['lateMinutes'] = max(0, (int) (($lateUntil - $startTs) / 60));
    return $result;
}

/**
 * Format minutes as decimal hours (e.g. 90 → 1.5).
 */
function minutesToHours(int $minutes): float
{
    return round($minutes / 60, 2);
}

/** Statuses that mean the faculty member did not hold the class (marks, not scans). */
const ATTENDANCE_NO_SHOW_MARKS = ['Absent', 'NotVisited'];

/** HR leave types → labels. */
const FACULTY_LEAVE_TYPES = [
    'Sick' => 'Sick leave',
    'Vacation' => 'Vacation leave',
    'OfficialBusiness' => 'Official business',
    'Emergency' => 'Emergency leave',
    'Other' => 'Other leave',
];

/**
 * SQL that is true when the faculty member of schedule $s is on leave on the
 * date of attendance row $ar.
 */
function attendanceOnLeaveSql(string $ar = 'ar', string $s = 's'): string
{
    return "EXISTS (SELECT 1 FROM facultyLeave fl
                    WHERE fl.facultyId = {$s}.facultyId
                      AND DATE({$ar}.timestamp) BETWEEN fl.dateFrom AND fl.dateTo)";
}

/**
 * Shared read-only attendance queries (attendanceRecord ⋈ schedule ⋈ room ⋈ department ⋈ faculty).
 */
function attendanceSelectSql(): string
{
    return
        'SELECT
            ar.uid AS attendanceUid,
            ar.status AS attendanceStatus,
            ar.scanType,
            ar.isOffline,
            ar.isAutoAbsent,
            ar.remarks,
            ar.markMode,
            ar.markBatchId,
            ar.reviewStatus,
            ar.reviewedAt,
            ar.reviewNote,
            ar.originalStatus,
            ar.editedAt,
            ar.editReason,
            CONCAT_WS(\' \', rv.firstName, rv.lastName) AS reviewerName,
            CONCAT_WS(\' \', ed.firstName, ed.lastName) AS editorName,
            (SELECT fl.leaveType FROM facultyLeave fl
              WHERE fl.facultyId = s.facultyId
                AND DATE(ar.timestamp) BETWEEN fl.dateFrom AND fl.dateTo
              ORDER BY fl.createdAt DESC LIMIT 1) AS leaveType,
            ar.timestamp AS scanTimestamp,
            ar.syncedAt,
            ar.checkerId,
            s.uid AS scheduleUid,
            sub.code AS subjectCode,
            sub.title AS subjectName,
            s.day AS scheduleDay,
            s.startTime,
            s.endTime,
            s.status AS scheduleStatus,
            s.facultyId,
            r.uid AS roomUid,
            r.name AS roomName,
            r.building AS roomBuilding,
            d.uid AS departmentUid,
            d.name AS departmentName,
            f.firstName AS facultyFirstName,
            f.lastName AS facultyLastName,
            f.email AS facultyEmail,
            c.firstName AS checkerFirstName,
            c.lastName AS checkerLastName
         FROM attendanceRecord ar
         INNER JOIN schedule s ON s.uid = ar.scheduleId
         INNER JOIN subject sub ON sub.uid = s.subjectId
         INNER JOIN room r ON r.uid = s.roomId
         INNER JOIN department d ON d.uid = s.departmentId
         INNER JOIN `user` f ON f.uid = s.facultyId
         INNER JOIN `user` c ON c.uid = ar.checkerId
         LEFT JOIN `user` rv ON rv.uid = ar.reviewedBy
         LEFT JOIN `user` ed ON ed.uid = ar.editedBy';
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function mapAttendanceRow(array $row): array
{
    $status = (string) $row['attendanceStatus'];
    $startTime = (string) $row['startTime'];
    $endTime = (string) $row['endTime'];
    $timestamp = (string) $row['scanTimestamp'];
    // A no-show mark on a leave day counts as On leave: nothing is counted.
    $leaveType = isset($row['leaveType']) && $row['leaveType'] !== '' ? (string) $row['leaveType'] : null;
    $onLeave = $leaveType !== null && in_array($status, ATTENDANCE_NO_SHOW_MARKS, true);
    $counted = attendanceCountedMinutes($onLeave ? 'OnLeave' : $status, $startTime, $endTime, $timestamp);

    return [
        'uid' => (string) $row['attendanceUid'],
        'status' => $status,
        'scanType' => (string) ($row['scanType'] ?? 'In'),
        'isOffline' => (bool) $row['isOffline'],
        'autoAbsent' => (bool) ($row['isAutoAbsent'] ?? false),
        'remarks' => isset($row['remarks']) && $row['remarks'] !== '' ? (string) $row['remarks'] : null,
        // Single or Bulk for a checker's Absent / Not visited mark; null otherwise.
        'markMode' => isset($row['markMode']) && $row['markMode'] !== '' ? (string) $row['markMode'] : null,
        'markBatchId' => isset($row['markBatchId']) && $row['markBatchId'] !== '' ? (string) $row['markBatchId'] : null,
        // Leave type when this no-show falls on the faculty member's leave; null otherwise.
        'onLeave' => $onLeave ? $leaveType : null,
        'onLeaveLabel' => $onLeave ? (FACULTY_LEAVE_TYPES[$leaveType] ?? 'On leave') : null,
        // HR review of a Not visited mark (Pending / Approved / Declined).
        'review' => !empty($row['reviewStatus']) ? [
            'status' => (string) $row['reviewStatus'],
            'at' => $row['reviewedAt'] !== null ? (string) $row['reviewedAt'] : null,
            'by' => trim((string) ($row['reviewerName'] ?? '')) ?: null,
            'note' => isset($row['reviewNote']) && $row['reviewNote'] !== '' ? (string) $row['reviewNote'] : null,
        ] : null,
        // Last HR edit; originalStatus is what the record was before HR changed it.
        'edit' => !empty($row['editedAt']) ? [
            'originalStatus' => (string) ($row['originalStatus'] ?? ''),
            'at' => (string) $row['editedAt'],
            'by' => trim((string) ($row['editorName'] ?? '')) ?: null,
            'reason' => isset($row['editReason']) && $row['editReason'] !== '' ? (string) $row['editReason'] : null,
        ] : null,
        'timestamp' => $timestamp,
        'syncedAt' => $row['syncedAt'] !== null ? (string) $row['syncedAt'] : null,
        'counted' => [
            'graceMinutes' => $counted['graceMinutes'],
            'slotMinutes' => $counted['slotMinutes'],
            'billableMinutes' => $counted['billableMinutes'],
            'lateMinutes' => $counted['lateMinutes'],
            'absentMinutes' => $counted['absentMinutes'],
            'earlyOutMinutes' => $counted['earlyOutMinutes'],
            'lateHours' => minutesToHours($counted['lateMinutes']),
            'absentHours' => minutesToHours($counted['absentMinutes']),
            'earlyOutHours' => minutesToHours($counted['earlyOutMinutes']),
        ],
        'schedule' => [
            'uid' => (string) $row['scheduleUid'],
            'subjectCode' => (string) ($row['subjectCode'] ?? ''),
            'subjectName' => (string) $row['subjectName'],
            'day' => (string) $row['scheduleDay'],
            'startTime' => substr($startTime, 0, 5),
            'endTime' => substr($endTime, 0, 5),
            'status' => (string) $row['scheduleStatus'],
            'expectedLabel' => sprintf(
                '%s %s–%s',
                (string) $row['scheduleDay'],
                substr($startTime, 0, 5),
                substr($endTime, 0, 5)
            ),
        ],
        'room' => [
            'uid' => (string) $row['roomUid'],
            'name' => (string) $row['roomName'],
            'building' => (string) $row['roomBuilding'],
            'label' => (string) $row['roomBuilding'] . ' / ' . (string) $row['roomName'],
        ],
        'department' => [
            'uid' => (string) $row['departmentUid'],
            'name' => (string) $row['departmentName'],
        ],
        'faculty' => [
            'uid' => (string) $row['facultyId'],
            'firstName' => (string) $row['facultyFirstName'],
            'lastName' => (string) $row['facultyLastName'],
            'email' => (string) $row['facultyEmail'],
            'fullName' => trim((string) $row['facultyFirstName'] . ' ' . (string) $row['facultyLastName']),
        ],
        'checker' => [
            'uid' => (string) $row['checkerId'],
            'firstName' => (string) $row['checkerFirstName'],
            'lastName' => (string) $row['checkerLastName'],
            'fullName' => trim((string) $row['checkerFirstName'] . ' ' . (string) $row['checkerLastName']),
        ],
    ];
}

/**
 * Join each time-in row with its time-out scan (same class meeting, same date).
 *
 * Every row gets:
 * - timeIn / timeOut: scan timestamps (null when that scan is missing)
 * - outStatus: Present (on time) or EarlyOut, null with no time out
 * - missingTimeOut: a Present/Late time in whose class has ended with no time out
 *   (a warning; it is not counted as hours)
 * - counted.earlyOutMinutes from the time out
 *
 * A time out with no time in stays as its own row (timeIn null).
 * Rows keep their order (newest first).
 *
 * @param list<array<string,mixed>> $rows mapped rows
 * @return list<array<string,mixed>>
 */
function pairTimeInOutRows(array $rows): array
{
    $outs = [];
    foreach ($rows as $i => $row) {
        if (($row['scanType'] ?? 'In') === 'Out') {
            $key = $row['schedule']['uid'] . '|' . substr((string) $row['timestamp'], 0, 10);
            if (!isset($outs[$key])) {
                $outs[$key] = $i;
            }
        }
    }

    $since = attendanceTimeOutSince();
    $now = time();
    $usedOut = [];
    $result = [];
    foreach ($rows as $i => $row) {
        $isOut = ($row['scanType'] ?? 'In') === 'Out';
        if ($isOut) {
            continue; // added below, either joined or on its own
        }
        $date = substr((string) $row['timestamp'], 0, 10);
        $key = $row['schedule']['uid'] . '|' . $date;
        $out = isset($outs[$key]) ? $rows[$outs[$key]] : null;
        if ($out !== null) {
            $usedOut[$outs[$key]] = true;
        }

        $row['timeIn'] = $row['timestamp'];
        $row['timeOut'] = $out['timestamp'] ?? null;
        $row['outStatus'] = $out['status'] ?? null;
        $row['outChecker'] = $out['checker'] ?? null;
        $row['counted']['earlyOutMinutes'] = (int) ($out['counted']['earlyOutMinutes'] ?? 0);
        $row['counted']['earlyOutHours'] = minutesToHours($row['counted']['earlyOutMinutes']);

        $classEnd = strtotime($date . ' ' . ($row['schedule']['endTime'] ?? '23:59'));
        $row['missingTimeOut'] = $out === null
            && in_array($row['status'], ['Present', 'Late'], true)
            && $date >= $since
            && $classEnd !== false
            && $classEnd < $now;
        $result[] = $row;
    }

    foreach ($rows as $i => $row) {
        if (($row['scanType'] ?? 'In') !== 'Out' || isset($usedOut[$i])) {
            continue;
        }
        $row['timeIn'] = null;
        $row['timeOut'] = $row['timestamp'];
        $row['outStatus'] = $row['status'];
        $row['outChecker'] = $row['checker'];
        $row['missingTimeOut'] = false;
        $result[] = $row;
    }

    usort($result, static fn (array $a, array $b): int => strcmp((string) $b['timestamp'], (string) $a['timestamp']));
    return $result;
}

/**
 * Faculty: only attendance rows tied to schedules owned by this faculty member.
 *
 * @return list<array<string,mixed>>
 */
function fetchFacultyAttendance(string $facultyId): array
{
    // Only confirmed schedules are visible on the Faculty attendance view.
    $sql = attendanceSelectSql() . '
         WHERE s.facultyId = :facultyId
           AND LOWER(s.status) = \'confirmed\'
         ORDER BY ar.timestamp DESC';

    $stmt = db()->prepare($sql);
    $stmt->execute([':facultyId' => $facultyId]);

    return pairTimeInOutRows(array_map('mapAttendanceRow', $stmt->fetchAll()));
}

/**
 * Cross-faculty attendance for HR / Dean, with optional department + date filters.
 *
 * @return list<array<string,mixed>>
 */
function fetchAttendanceReview(?string $departmentId, ?string $dateFrom, ?string $dateTo): array
{
    $sql = attendanceSelectSql() . ' WHERE 1 = 1';
    $params = [];

    if ($departmentId !== null && $departmentId !== '') {
        $sql .= ' AND s.departmentId = :departmentId';
        $params[':departmentId'] = $departmentId;
    }

    if ($dateFrom !== null && $dateFrom !== '') {
        $sql .= ' AND DATE(ar.timestamp) >= :dateFrom';
        $params[':dateFrom'] = $dateFrom;
    }

    if ($dateTo !== null && $dateTo !== '') {
        $sql .= ' AND DATE(ar.timestamp) <= :dateTo';
        $params[':dateTo'] = $dateTo;
    }

    $sql .= ' ORDER BY ar.timestamp DESC, f.lastName ASC, f.firstName ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    return pairTimeInOutRows(array_map('mapAttendanceRow', $stmt->fetchAll()));
}

/**
 * Top faculty by counted absent/late hours for a semester.
 *
 * Hours use each schedule's startTime–endTime. Late within the grace window
 * (default 20 min) counts as 0; late after grace counts from class start
 * (scan 07:35 → 35 minutes). Absent uses the full class duration.
 * WrongRoom / NoSchedule are checker warnings and are excluded from hour totals.
 *
 * @return list<array<string,mixed>>
 */
function fetchTopAbsentFaculty(
    ?int $academicYear = null,
    ?string $semester = null,
    ?string $departmentId = null,
    int $limit = 10,
    ?string $dateFrom = null,
    ?string $dateTo = null
): array
{
    $limit = max(1, min(50, $limit));
    $grace = attendanceGraceMinutes();

    $sql = 'SELECT
                ar.status,
                ar.timestamp,
                s.startTime,
                s.endTime,
                f.uid AS facultyId,
                f.firstName,
                f.lastName,
                f.email,
                d.uid AS departmentUid,
                d.name AS departmentName
            FROM attendanceRecord ar
            INNER JOIN schedule s ON s.uid = ar.scheduleId
            INNER JOIN `user` f ON f.uid = s.facultyId
            INNER JOIN department d ON d.uid = s.departmentId
            WHERE ar.status IN (\'Absent\', \'Late\', \'EarlyOut\')
              AND NOT (ar.status = \'Absent\' AND ' . attendanceOnLeaveSql() . ')';

    $params = [];

    if ($academicYear !== null) {
        $sql .= ' AND s.academicYear = :academicYear';
        $params[':academicYear'] = $academicYear;
    }
    if ($semester !== null && $semester !== '') {
        $sql .= ' AND s.semester = :semester';
        $params[':semester'] = $semester;
    }
    if ($departmentId !== null && $departmentId !== '') {
        $sql .= ' AND s.departmentId = :departmentId';
        $params[':departmentId'] = $departmentId;
    }
    if ($dateFrom !== null && $dateFrom !== '') {
        $sql .= ' AND DATE(ar.timestamp) >= :dateFrom';
        $params[':dateFrom'] = $dateFrom;
    }
    if ($dateTo !== null && $dateTo !== '') {
        $sql .= ' AND DATE(ar.timestamp) <= :dateTo';
        $params[':dateTo'] = $dateTo;
    }

    $sql .= ' ORDER BY f.lastName ASC, f.firstName ASC, ar.timestamp ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    /** @var array<string,array<string,mixed>> $byFaculty */
    $byFaculty = [];
    foreach ($stmt->fetchAll() as $row) {
        $fid = (string) $row['facultyId'];
        if (!isset($byFaculty[$fid])) {
            $byFaculty[$fid] = [
                'facultyId' => $fid,
                'firstName' => (string) $row['firstName'],
                'lastName' => (string) $row['lastName'],
                'email' => (string) $row['email'],
                'departmentUid' => (string) $row['departmentUid'],
                'departmentName' => (string) $row['departmentName'],
                'absentCount' => 0,
                'noScheduleCount' => 0,
                'lateCount' => 0,
                'absentMinutes' => 0,
                'lateMinutes' => 0,
                'earlyOutCount' => 0,
                'earlyOutMinutes' => 0,
            ];
        }

        $status = (string) $row['status'];
        $counted = attendanceCountedMinutes(
            $status,
            (string) $row['startTime'],
            (string) $row['endTime'],
            (string) $row['timestamp'],
            $grace
        );

        if ($status === 'Absent') {
            $byFaculty[$fid]['absentCount']++;
            $byFaculty[$fid]['absentMinutes'] += $counted['absentMinutes'];
        } elseif ($status === 'Late') {
            $byFaculty[$fid]['lateCount']++;
            $byFaculty[$fid]['lateMinutes'] += $counted['lateMinutes'];
        } elseif ($status === 'EarlyOut') {
            $byFaculty[$fid]['earlyOutCount']++;
            $byFaculty[$fid]['earlyOutMinutes'] += $counted['earlyOutMinutes'];
        }
    }

    $ranked = array_values($byFaculty);
    $ranked = array_values(array_filter(
        $ranked,
        static fn (array $row): bool => ((int) $row['absentMinutes']) > 0
    ));
    usort($ranked, static function (array $a, array $b): int {
        if ($a['absentMinutes'] !== $b['absentMinutes']) {
            return $b['absentMinutes'] <=> $a['absentMinutes'];
        }
        if ($a['lateMinutes'] !== $b['lateMinutes']) {
            return $b['lateMinutes'] <=> $a['lateMinutes'];
        }
        return [$a['lastName'], $a['firstName']] <=> [$b['lastName'], $b['firstName']];
    });
    $ranked = array_slice($ranked, 0, $limit);

    $rows = [];
    $rank = 1;
    foreach ($ranked as $row) {
        $absentHours = minutesToHours((int) $row['absentMinutes']);
        $lateHours = minutesToHours((int) $row['lateMinutes']);
        $rows[] = [
            'rank' => $rank++,
            'faculty' => [
                'uid' => (string) $row['facultyId'],
                'firstName' => (string) $row['firstName'],
                'lastName' => (string) $row['lastName'],
                'email' => (string) $row['email'],
                'fullName' => trim((string) $row['firstName'] . ' ' . (string) $row['lastName']),
            ],
            'department' => [
                'uid' => (string) $row['departmentUid'],
                'name' => (string) $row['departmentName'],
            ],
            'absentCount' => (int) $row['absentCount'],
            'noScheduleCount' => (int) $row['noScheduleCount'],
            'lateCount' => (int) $row['lateCount'],
            'totalAbsent' => (int) $row['absentCount'] + (int) $row['noScheduleCount'],
            'absentMinutes' => (int) $row['absentMinutes'],
            'lateMinutes' => (int) $row['lateMinutes'],
            'absentHours' => $absentHours,
            'lateHours' => $lateHours,
            'earlyOutCount' => (int) $row['earlyOutCount'],
            'earlyOutMinutes' => (int) $row['earlyOutMinutes'],
            'earlyOutHours' => minutesToHours((int) $row['earlyOutMinutes']),
            'totalHours' => minutesToHours(
                (int) $row['absentMinutes'] + (int) $row['lateMinutes'] + (int) $row['earlyOutMinutes']
            ),
            'graceMinutes' => $grace,
        ];
    }

    return $rows;
}

/**
 * Top faculty by Present hours for a semester (Present status only).
 *
 * @return list<array<string,mixed>>
 */
function fetchTopPresentFaculty(
    ?int $academicYear = null,
    ?string $semester = null,
    ?string $departmentId = null,
    int $limit = 10,
    ?string $dateFrom = null,
    ?string $dateTo = null
): array
{
    $limit = max(1, min(50, $limit));

    $sql = 'SELECT
                ar.status,
                ar.timestamp,
                s.startTime,
                s.endTime,
                f.uid AS facultyId,
                f.firstName,
                f.lastName,
                f.email,
                d.uid AS departmentUid,
                d.name AS departmentName
            FROM attendanceRecord ar
            INNER JOIN schedule s ON s.uid = ar.scheduleId
            INNER JOIN `user` f ON f.uid = s.facultyId
            INNER JOIN department d ON d.uid = s.departmentId
            WHERE ar.status = \'Present\' AND ar.scanType = \'In\'';

    $params = [];

    if ($academicYear !== null) {
        $sql .= ' AND s.academicYear = :academicYear';
        $params[':academicYear'] = $academicYear;
    }
    if ($semester !== null && $semester !== '') {
        $sql .= ' AND s.semester = :semester';
        $params[':semester'] = $semester;
    }
    if ($departmentId !== null && $departmentId !== '') {
        $sql .= ' AND s.departmentId = :departmentId';
        $params[':departmentId'] = $departmentId;
    }
    if ($dateFrom !== null && $dateFrom !== '') {
        $sql .= ' AND DATE(ar.timestamp) >= :dateFrom';
        $params[':dateFrom'] = $dateFrom;
    }
    if ($dateTo !== null && $dateTo !== '') {
        $sql .= ' AND DATE(ar.timestamp) <= :dateTo';
        $params[':dateTo'] = $dateTo;
    }

    $sql .= ' ORDER BY f.lastName ASC, f.firstName ASC, ar.timestamp ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    /** @var array<string,array<string,mixed>> $byFaculty */
    $byFaculty = [];
    foreach ($stmt->fetchAll() as $row) {
        $fid = (string) $row['facultyId'];
        if (!isset($byFaculty[$fid])) {
            $byFaculty[$fid] = [
                'facultyId' => $fid,
                'firstName' => (string) $row['firstName'],
                'lastName' => (string) $row['lastName'],
                'email' => (string) $row['email'],
                'departmentUid' => (string) $row['departmentUid'],
                'departmentName' => (string) $row['departmentName'],
                'presentCount' => 0,
                'presentMinutes' => 0,
            ];
        }

        $slot = scheduleDurationMinutes((string) $row['startTime'], (string) $row['endTime']);
        $byFaculty[$fid]['presentCount']++;
        $byFaculty[$fid]['presentMinutes'] += $slot;
    }

    $ranked = array_values($byFaculty);
    usort($ranked, static function (array $a, array $b): int {
        if ($a['presentMinutes'] !== $b['presentMinutes']) {
            return $b['presentMinutes'] <=> $a['presentMinutes'];
        }
        if ($a['presentCount'] !== $b['presentCount']) {
            return $b['presentCount'] <=> $a['presentCount'];
        }
        return [$a['lastName'], $a['firstName']] <=> [$b['lastName'], $b['firstName']];
    });
    $ranked = array_slice($ranked, 0, $limit);

    $rows = [];
    $rank = 1;
    foreach ($ranked as $row) {
        $rows[] = [
            'rank' => $rank++,
            'faculty' => [
                'uid' => (string) $row['facultyId'],
                'firstName' => (string) $row['firstName'],
                'lastName' => (string) $row['lastName'],
                'email' => (string) $row['email'],
                'fullName' => trim((string) $row['firstName'] . ' ' . (string) $row['lastName']),
            ],
            'department' => [
                'uid' => (string) $row['departmentUid'],
                'name' => (string) $row['departmentName'],
            ],
            'presentCount' => (int) $row['presentCount'],
            'presentMinutes' => (int) $row['presentMinutes'],
            'presentHours' => minutesToHours((int) $row['presentMinutes']),
        ];
    }

    return $rows;
}

/**
 * Log that the viewer inspected another user's attendance (accountability).
 * One audit row per distinct faculty whose records appear in the result set.
 * If the result is empty, still log the view attempt with filters described.
 *
 * @param list<array<string,mixed>> $records
 */
function auditAttendanceViews(
    string $viewerId,
    string $viewerRole,
    string $purpose,
    array $records,
    ?string $departmentId,
    ?string $dateFrom,
    ?string $dateTo
): void {
    $filterParts = [];
    if ($departmentId) {
        $filterParts[] = 'department=' . $departmentId;
    }
    if ($dateFrom) {
        $filterParts[] = 'from=' . $dateFrom;
    }
    if ($dateTo) {
        $filterParts[] = 'to=' . $dateTo;
    }
    $filterLabel = $filterParts !== [] ? implode(', ', $filterParts) : 'no filters';

    $facultyIds = [];
    foreach ($records as $record) {
        $fid = (string) ($record['faculty']['uid'] ?? '');
        if ($fid !== '' && $fid !== $viewerId) {
            $facultyIds[$fid] = $record['faculty']['fullName'] ?? $fid;
        }
    }

    if ($facultyIds === []) {
        logAudit(
            $viewerId,
            'viewed',
            'attendance',
            sprintf(
                '%s viewed attendance data (%s) with %s; no other-faculty rows returned.',
                $viewerRole,
                $purpose,
                $filterLabel
            )
        );
        return;
    }

    foreach ($facultyIds as $facultyId => $facultyName) {
        logAudit(
            $viewerId,
            'viewed',
            'attendance',
            sprintf(
                '%s viewed attendance for %s (%s) with %s.',
                $viewerRole,
                $facultyName,
                $purpose,
                $filterLabel
            ),
            $facultyId
        );
    }
}
