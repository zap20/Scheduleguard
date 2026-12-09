<?php

declare(strict_types=1);

/**
 * Checker mobile → server attendance sync helpers.
 * Writes only into attendanceRecord (same table as the web app).
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/Term.php';
require_once __DIR__ . '/Attendance.php';

/** Statuses a checker can pick for a time-in scan. Out scans get theirs from the server. */
const ATTENDANCE_SYNC_STATUSES = ['Present', 'Late', 'WrongRoom', 'NoSchedule', 'Absent', 'NotVisited'];

/** Statuses that record no time in by the faculty member (one-tap marks). */
const ATTENDANCE_NO_SHOW_STATUSES = ['Absent', 'NotVisited'];

/**
 * @param array<string,mixed> $raw
 * @return array<string,mixed>
 */
function normalizeAttendanceSyncPayload(array $raw): array
{
    $deviceMeta = isset($raw['device_meta']) || isset($raw['deviceMeta'])
        ? trim((string) ($raw['device_meta'] ?? $raw['deviceMeta'] ?? ''))
        : null;
    // Reason the checker gave (required for NotVisited). The phone sends it as
    // device_meta {"reason": "..."}; a top-level "remarks" also works.
    $remarks = trim((string) ($raw['remarks'] ?? ''));
    if ($remarks === '' && $deviceMeta !== null && $deviceMeta !== '') {
        $meta = json_decode($deviceMeta, true);
        if (is_array($meta) && isset($meta['reason'])) {
            $remarks = trim((string) $meta['reason']);
        }
    }
    // How a no-show mark was sent: device_meta {"mode": "single"|"bulk", "batch": "<id>"}.
    // Older phones only sent "scan": weekly_schedule_mark (single) or mark_missed_absent (bulk).
    $markMode = null;
    $markBatchId = null;
    // The phone saves every record locally first; "offline": true means it had no
    // connection at that moment. Missing (older app) counts as not offline.
    $capturedOffline = false;
    if ($deviceMeta !== null && $deviceMeta !== '') {
        $meta = json_decode($deviceMeta, true);
        if (is_array($meta)) {
            $capturedOffline = ($meta['offline'] ?? false) === true;
            $mode = strtolower(trim((string) ($meta['mode'] ?? '')));
            $scan = (string) ($meta['scan'] ?? '');
            if ($mode === 'bulk' || ($mode === '' && strpos($scan, 'mark_missed') === 0)) {
                $markMode = 'Bulk';
            } elseif ($mode === 'single' || ($mode === '' && $scan === 'weekly_schedule_mark')) {
                $markMode = 'Single';
            }
            $batch = trim((string) ($meta['batch'] ?? ''));
            if ($markMode === 'Bulk' && $batch !== '') {
                $markBatchId = substr($batch, 0, 36);
            }
        }
    }
    if (function_exists('mb_substr')) {
        $remarks = mb_substr($remarks, 0, 255);
    } else {
        $remarks = substr($remarks, 0, 255);
    }

    return [
        'remarks' => $remarks,
        'mark_mode' => $markMode,
        'mark_batch_id' => $markBatchId,
        'captured_offline' => $capturedOffline,
        'local_id' => trim((string) ($raw['local_id'] ?? $raw['localId'] ?? '')),
        'faculty_id' => trim((string) ($raw['faculty_id'] ?? $raw['facultyId'] ?? '')),
        'class_block_id' => trim((string) ($raw['class_block_id'] ?? $raw['classBlockId'] ?? '')),
        'schedule_id' => trim((string) ($raw['schedule_id'] ?? $raw['scheduleId'] ?? '')),
        'checker_id' => trim((string) ($raw['checker_id'] ?? $raw['checkerId'] ?? '')),
        'status' => trim((string) ($raw['status'] ?? '')),
        'scan_type' => strcasecmp(trim((string) ($raw['scan_type'] ?? $raw['scanType'] ?? 'In')), 'Out') === 0
            ? 'Out'
            : 'In',
        'recorded_at' => trim((string) ($raw['recorded_at'] ?? $raw['recordedAt'] ?? '')),
        'device_meta' => $deviceMeta,
    ];
}

function normalizeAttendanceTimestamp(string $recordedAt): ?string
{
    if ($recordedAt === '') {
        return null;
    }

    // Accept ISO-8601 (with Z or an offset, e.g. from the phone) and MySQL datetime.
    // Times with a zone are converted to the app timezone; times without one are
    // already local.
    try {
        $dt = new DateTimeImmutable(trim($recordedAt));
    } catch (Exception $e) {
        return null;
    }

    return $dt->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
}

function facultyExistsForSync(string $facultyId): bool
{
    $stmt = db()->prepare(
        "SELECT userId FROM faculty WHERE userId = :uid LIMIT 1"
    );
    $stmt->execute([':uid' => $facultyId]);
    return (bool) $stmt->fetchColumn();
}

function classBlockExistsForSync(string $classBlockId): bool
{
    $stmt = db()->prepare(
        'SELECT uid FROM classBlock WHERE uid = :uid LIMIT 1'
    );
    $stmt->execute([':uid' => $classBlockId]);
    return (bool) $stmt->fetchColumn();
}

/**
 * Map mobile faculty + class block to a schedule meeting (required by attendanceRecord).
 */
function resolveScheduleIdForSync(
    string $facultyId,
    string $classBlockId,
    string $recordedAtMysql
): ?string {
    $dayName = date('l', strtotime($recordedAtMysql) ?: time());

    $stmt = db()->prepare(
        'SELECT uid FROM schedule
         WHERE classBlockId = :classBlockId
           AND facultyId = :facultyId
           AND day = :day
         ORDER BY startTime ASC
         LIMIT 1'
    );
    $stmt->execute([
        ':classBlockId' => $classBlockId,
        ':facultyId' => $facultyId,
        ':day' => $dayName,
    ]);
    $uid = $stmt->fetchColumn();
    if ($uid) {
        return (string) $uid;
    }

    $stmt = db()->prepare(
        'SELECT uid FROM schedule
         WHERE classBlockId = :classBlockId
           AND facultyId = :facultyId
         ORDER BY
           CASE WHEN LOWER(status) = \'confirmed\' THEN 0 ELSE 1 END,
           startTime ASC
         LIMIT 1'
    );
    $stmt->execute([
        ':classBlockId' => $classBlockId,
        ':facultyId' => $facultyId,
    ]);
    $uid = $stmt->fetchColumn();
    return $uid ? (string) $uid : null;
}

/**
 * @return array{local_id:string,server_id:?string,status:string,message:?string}
 */
function attendanceSyncResult(
    string $localId,
    ?string $serverId,
    string $status,
    ?string $message = null,
    ?string $scanType = null,
    ?string $attendanceStatus = null
): array {
    $result = [
        'local_id' => $localId,
        'server_id' => $serverId,
        'status' => $status,
        'message' => $message,
    ];
    if ($scanType !== null) {
        $result['scan_type'] = $scanType;
        $result['attendance_status'] = $attendanceStatus;
    }
    return $result;
}

/**
 * The scan of this type already saved for one class meeting on one date, if any.
 */
function findScanForScheduleDate(string $scheduleId, string $scanType, string $timestampMysql): ?string
{
    $stmt = db()->prepare(
        'SELECT uid FROM attendanceRecord
         WHERE scheduleId = :scheduleId
           AND scanType = :scanType
           AND DATE(timestamp) = DATE(:ts)
         ORDER BY timestamp ASC
         LIMIT 1'
    );
    $stmt->execute([
        ':scheduleId' => $scheduleId,
        ':scanType' => $scanType,
        ':ts' => $timestampMysql,
    ]);
    $uid = $stmt->fetchColumn();
    return $uid ? (string) $uid : null;
}

/**
 * Auto-marked Absent row for this class on the scan's date, if any.
 */
function findAutoAbsentForScheduleDate(string $scheduleId, string $timestampMysql): ?string
{
    $stmt = db()->prepare(
        'SELECT uid FROM attendanceRecord
         WHERE scheduleId = :scheduleId
           AND isAutoAbsent = 1
           AND DATE(timestamp) = DATE(:ts)
         LIMIT 1'
    );
    $stmt->execute([':scheduleId' => $scheduleId, ':ts' => $timestampMysql]);
    $uid = $stmt->fetchColumn();
    return $uid ? (string) $uid : null;
}

/**
 * The faculty member was scanned for $scheduleId, so they were on campus. Any of
 * their earlier classes that day that has ended with no scan at all is marked
 * Absent (isAutoAbsent = 1). Later classes are left alone.
 *
 * @return int number of classes marked absent
 */
function autoMarkEarlierAbsences(
    string $facultyId,
    string $scheduleId,
    string $timestampMysql,
    string $checkerId
): int {
    $date = substr($timestampMysql, 0, 10);
    if ($date < attendanceAutoAbsentSince()) {
        return 0;
    }

    $sched = db()->prepare(
        'SELECT startTime, academicYear, semester FROM schedule WHERE uid = :uid LIMIT 1'
    );
    $sched->execute([':uid' => $scheduleId]);
    $scanned = $sched->fetch();
    if (!$scanned) {
        return 0;
    }

    $dayTs = strtotime($date);
    if ($dayTs === false) {
        return 0;
    }

    // On leave that day: the missed classes are leave, not absences.
    $onLeave = db()->prepare(
        'SELECT 1 FROM facultyLeave WHERE facultyId = :facultyId AND :d BETWEEN dateFrom AND dateTo LIMIT 1'
    );
    $onLeave->execute([':facultyId' => $facultyId, ':d' => $date]);
    if ($onLeave->fetchColumn()) {
        return 0;
    }

    $earlier = db()->prepare(
        "SELECT uid, startTime, endTime FROM schedule
         WHERE facultyId = :facultyId
           AND uid <> :scheduleId
           AND day = :day
           AND LOWER(status) = 'confirmed'
           AND academicYear = :academicYear
           AND semester = :semester
           AND endTime <= :scannedStart
         ORDER BY startTime ASC"
    );
    $earlier->execute([
        ':facultyId' => $facultyId,
        ':scheduleId' => $scheduleId,
        ':day' => date('l', $dayTs),
        ':academicYear' => $scanned['academicYear'],
        ':semester' => $scanned['semester'],
        ':scannedStart' => $scanned['startTime'],
    ]);

    $hasScan = db()->prepare(
        'SELECT 1 FROM attendanceRecord
         WHERE scheduleId = :scheduleId AND DATE(timestamp) = :date
         LIMIT 1'
    );
    $insert = db()->prepare(
        "INSERT INTO attendanceRecord
           (uid, scheduleId, checkerId, status, scanType, isOffline, isAutoAbsent, timestamp, syncedAt, clientLocalId, deviceMeta)
         VALUES
           (:uid, :scheduleId, :checkerId, 'Absent', 'In', 0, 1, :timestamp, NOW(), NULL, :deviceMeta)"
    );

    $now = date('Y-m-d H:i:s');
    $marked = 0;
    foreach ($earlier->fetchAll() as $class) {
        $end = $date . ' ' . substr((string) $class['endTime'], 0, 8);
        if ($end > $now) {
            continue; // not over yet
        }
        $hasScan->execute([':scheduleId' => $class['uid'], ':date' => $date]);
        if ($hasScan->fetchColumn()) {
            continue;
        }
        $insert->execute([
            ':uid' => generateUid(),
            ':scheduleId' => $class['uid'],
            ':checkerId' => $checkerId,
            ':timestamp' => $date . ' ' . substr((string) $class['startTime'], 0, 8),
            ':deviceMeta' => 'auto-absent: scanned later in class ' . $scheduleId,
        ]);
        $marked++;
    }

    return $marked;
}

/**
 * Process one mobile attendance payload into attendanceRecord.
 *
 * @param array<string,mixed> $raw
 * @return array{local_id:string,server_id:?string,status:string,message:?string}
 */
function syncOneAttendanceRecord(array $raw, string $authCheckerId): array
{
    $row = normalizeAttendanceSyncPayload($raw);
    $localId = $row['local_id'];

    if ($localId === '') {
        return attendanceSyncResult('', null, 'error', 'local_id is required');
    }

    $existing = db()->prepare(
        'SELECT uid FROM attendanceRecord WHERE clientLocalId = :localId LIMIT 1'
    );
    $existing->execute([':localId' => $localId]);
    $existingUid = $existing->fetchColumn();
    if ($existingUid) {
        return attendanceSyncResult(
            $localId,
            (string) $existingUid,
            'duplicate',
            'Already synced'
        );
    }

    if ($row['faculty_id'] === '') {
        return attendanceSyncResult(
            $localId,
            null,
            'error',
            'faculty_id is required'
        );
    }

    if ($row['checker_id'] !== '' && $row['checker_id'] !== $authCheckerId) {
        return attendanceSyncResult(
            $localId,
            null,
            'error',
            'checker_id does not match authenticated Checker'
        );
    }

    if ($row['scan_type'] === 'In' && !in_array($row['status'], ATTENDANCE_SYNC_STATUSES, true)) {
        return attendanceSyncResult(
            $localId,
            null,
            'error',
            'Invalid status'
        );
    }

    if ($row['status'] === 'NotVisited' && mb_strlen($row['remarks']) < 5) {
        return attendanceSyncResult(
            $localId,
            null,
            'error',
            'A reason (at least 5 characters) is required for Not visited'
        );
    }

    $timestamp = normalizeAttendanceTimestamp((string) $row['recorded_at']);
    if ($timestamp === null) {
        return attendanceSyncResult(
            $localId,
            null,
            'error',
            'recorded_at is invalid'
        );
    }

    if (!facultyExistsForSync($row['faculty_id'])) {
        return attendanceSyncResult(
            $localId,
            null,
            'error',
            'faculty_id not found'
        );
    }

    // Prefer explicit schedule_id (mobile cache row is often one meeting).
    $scheduleId = $row['schedule_id'] !== '' ? $row['schedule_id'] : null;
    if ($scheduleId === null && $row['class_block_id'] !== '') {
        $asSchedule = db()->prepare(
            'SELECT uid FROM schedule WHERE uid = :uid LIMIT 1'
        );
        $asSchedule->execute([':uid' => $row['class_block_id']]);
        $hit = $asSchedule->fetchColumn();
        if ($hit) {
            $scheduleId = (string) $hit;
        }
    }

    if ($scheduleId !== null) {
        $sched = db()->prepare(
            'SELECT uid, facultyId, classBlockId FROM schedule WHERE uid = :uid LIMIT 1'
        );
        $sched->execute([':uid' => $scheduleId]);
        $schedRow = $sched->fetch();
        if (!$schedRow) {
            return attendanceSyncResult(
                $localId,
                null,
                'error',
                'schedule_id not found'
            );
        }
        if ((string) $schedRow['facultyId'] !== $row['faculty_id']) {
            return attendanceSyncResult(
                $localId,
                null,
                'error',
                'faculty_id does not match schedule'
            );
        }
        $scheduleId = (string) $schedRow['uid'];
    } else {
        if ($row['class_block_id'] === '' || !classBlockExistsForSync($row['class_block_id'])) {
            return attendanceSyncResult(
                $localId,
                null,
                'error',
                'class_block_id not found'
            );
        }
        $scheduleId = resolveScheduleIdForSync(
            $row['faculty_id'],
            $row['class_block_id'],
            $timestamp
        );
        if ($scheduleId === null) {
            return attendanceSyncResult(
                $localId,
                null,
                'error',
                'No schedule meeting for faculty_id + class_block_id'
            );
        }
    }

    // Time in / time out. A second "In" for the same class on the same day
    // (for example from another checker's phone) is the time out.
    $scanType = $row['scan_type'];
    $status = $row['status'];

    // A real scan replaces an absence the server marked automatically.
    $autoAbsentUid = findAutoAbsentForScheduleDate($scheduleId, $timestamp);
    if ($autoAbsentUid !== null) {
        db()->prepare('DELETE FROM attendanceRecord WHERE uid = :uid')
            ->execute([':uid' => $autoAbsentUid]);
    }

    $existingIn = findScanForScheduleDate($scheduleId, 'In', $timestamp);
    if ($existingIn !== null && $scanType === 'In'
        && !in_array($status, ATTENDANCE_NO_SHOW_STATUSES, true)) {
        // The faculty member arrived after being marked Absent / Not visited
        // (e.g. the checker came early): the real time in replaces the mark.
        $inStatus = db()->prepare('SELECT status FROM attendanceRecord WHERE uid = :uid');
        $inStatus->execute([':uid' => $existingIn]);
        if (in_array((string) $inStatus->fetchColumn(), ATTENDANCE_NO_SHOW_STATUSES, true)) {
            db()->prepare('DELETE FROM attendanceRecord WHERE uid = :uid')
                ->execute([':uid' => $existingIn]);
            $existingIn = null;
        }
    }
    if ($scanType === 'In' && in_array($status, ATTENDANCE_NO_SHOW_STATUSES, true) && $existingIn !== null) {
        // "Mark absent" / "Did not visit" must not overwrite a time in from another phone.
        return attendanceSyncResult(
            $localId,
            $existingIn,
            'duplicate',
            'This class already has a time in today',
            'In',
            null
        );
    }
    if ($scanType === 'In' && $existingIn !== null) {
        $scanType = 'Out';
    }
    if ($scanType === 'Out') {
        $existingOut = findScanForScheduleDate($scheduleId, 'Out', $timestamp);
        if ($existingOut !== null) {
            return attendanceSyncResult(
                $localId,
                $existingOut,
                'duplicate',
                'Time out already recorded for this class today',
                'Out',
                null
            );
        }
        $endStmt = db()->prepare('SELECT endTime FROM schedule WHERE uid = :uid LIMIT 1');
        $endStmt->execute([':uid' => $scheduleId]);
        $status = attendanceOutStatus((string) $endStmt->fetchColumn(), $timestamp);
    }

    $serverId = generateUid();
    $isNoShowMark = in_array($status, ATTENDANCE_NO_SHOW_STATUSES, true);
    $deviceMeta = $row['device_meta'];
    if ($deviceMeta === '') {
        $deviceMeta = null;
    }
    if ($deviceMeta !== null && strlen($deviceMeta) > 500) {
        $deviceMeta = substr($deviceMeta, 0, 500);
    }

    try {
        $stmt = db()->prepare(
            'INSERT INTO attendanceRecord
               (uid, scheduleId, checkerId, status, scanType, isOffline, isAutoAbsent, timestamp, syncedAt, clientLocalId, deviceMeta, remarks, markMode, markBatchId, reviewStatus)
             VALUES
               (:uid, :scheduleId, :checkerId, :status, :scanType, :isOffline, 0, :timestamp, NOW(), :clientLocalId, :deviceMeta, :remarks, :markMode, :markBatchId, :reviewStatus)'
        );
        $stmt->execute([
            ':uid' => $serverId,
            ':scheduleId' => $scheduleId,
            ':checkerId' => $authCheckerId,
            ':status' => $status,
            ':scanType' => $scanType,
            ':isOffline' => !empty($row['captured_offline']) ? 1 : 0,
            ':timestamp' => $timestamp,
            ':clientLocalId' => $localId,
            ':deviceMeta' => $deviceMeta,
            ':remarks' => $row['remarks'] !== '' ? $row['remarks'] : null,
            ':markMode' => $isNoShowMark ? $row['mark_mode'] : null,
            ':markBatchId' => $isNoShowMark ? $row['mark_batch_id'] : null,
            // Not visited waits for HR to approve (not counted) or decline (Absent).
            ':reviewStatus' => $status === 'NotVisited' ? 'Pending' : null,
        ]);
    } catch (PDOException $e) {
        // Race: another request inserted the same clientLocalId.
        $again = db()->prepare(
            'SELECT uid FROM attendanceRecord WHERE clientLocalId = :localId LIMIT 1'
        );
        $again->execute([':localId' => $localId]);
        $againUid = $again->fetchColumn();
        if ($againUid) {
            return attendanceSyncResult(
                $localId,
                (string) $againUid,
                'duplicate',
                'Already synced'
            );
        }

        return attendanceSyncResult(
            $localId,
            null,
            'error',
            'Insert failed'
        );
    }

    if (!in_array($status, ATTENDANCE_NO_SHOW_STATUSES, true)) {
        try {
            autoMarkEarlierAbsences($row['faculty_id'], $scheduleId, $timestamp, $authCheckerId);
        } catch (Throwable $e) {
            // Never fail the scan itself because of auto-marking.
            error_log('autoMarkEarlierAbsences: ' . $e->getMessage());
        }
    }

    return attendanceSyncResult($localId, $serverId, 'created', null, $scanType, $status);
}

/**
 * @param list<array<string,mixed>> $records
 * @return list<array{local_id:string,server_id:?string,status:string,message:?string}>
 */
function syncAttendanceRecordsBatch(array $records, string $authCheckerId): array
{
    $results = [];
    foreach ($records as $raw) {
        if (!is_array($raw)) {
            $results[] = attendanceSyncResult('', null, 'error', 'Invalid record payload');
            continue;
        }
        $results[] = syncOneAttendanceRecord($raw, $authCheckerId);
    }
    return $results;
}

/**
 * Read-only cache payload for Checker mobile (faculty + denormalized class blocks).
 *
 * @return array{faculty:list<array<string,mixed>>,classBlocks:list<array<string,mixed>>}
 */
function fetchCheckerMobileCaches(): array
{
    $facultyStmt = db()->query(
        "SELECT uid, firstName, lastName, email, schoolId, departmentId, status, employmentType
         FROM userProfile
         WHERE role = 'Faculty' AND status = 'Active'
         ORDER BY lastName ASC, firstName ASC"
    );
    $faculty = [];
    foreach ($facultyStmt->fetchAll() as $row) {
        $faculty[] = [
            'uid' => (string) $row['uid'],
            'firstName' => (string) $row['firstName'],
            'lastName' => (string) $row['lastName'],
            'email' => (string) $row['email'],
            'schoolId' => (string) ($row['schoolId'] ?? ''),
            'departmentId' => $row['departmentId'] !== null ? (string) $row['departmentId'] : null,
            'status' => (string) ($row['status'] ?? 'Active'),
            'employmentType' => (string) ($row['employmentType'] ?? 'Regular'),
        ];
    }

    // One cache row per schedule meeting that is tied to a class block + faculty.
    // Local app keys capture on class_block id; scheduleId is included for mapping.
    $term = currentTermWindow();
    $blockStmt = db()->prepare(
        "SELECT
            COALESCE(cb.uid, s.classBlockId) AS uid,
            s.uid AS scheduleId,
            s.facultyId,
            s.day,
            s.startTime,
            s.endTime,
            s.departmentId,
            s.yearLevel,
            s.academicYear,
            s.semester,
            s.status AS scheduleStatus,
            cb.name AS blockName,
            cb.status AS blockStatus,
            sub.code AS subjectCode,
            sub.title AS subjectName,
            s.roomId AS roomId,
            r.name AS roomName,
            r.building AS roomBuilding
         FROM schedule s
         LEFT JOIN classBlock cb ON cb.uid = s.classBlockId
         INNER JOIN subject sub ON sub.uid = s.subjectId
         INNER JOIN room r ON r.uid = s.roomId
         WHERE s.facultyId IS NOT NULL
           AND s.classBlockId IS NOT NULL
           AND LOWER(s.status) = 'confirmed'
           AND s.academicYear = :academicYear
           AND s.semester = :semester
         ORDER BY s.day ASC, s.startTime ASC"
    );
    $blockStmt->execute([
        ':academicYear' => $term['academicYear'],
        ':semester' => $term['semester'],
    ]);

    $classBlocks = [];
    foreach ($blockStmt->fetchAll() as $row) {
        $start = substr((string) $row['startTime'], 0, 5);
        $end = substr((string) $row['endTime'], 0, 5);
        // Unique local cache id per meeting so same classBlock multiple slots don't collide.
        $cacheId = (string) $row['scheduleId'];
        $classBlocks[] = [
            'uid' => $cacheId,
            'id' => $cacheId,
            'classBlockId' => (string) $row['uid'],
            'scheduleId' => (string) $row['scheduleId'],
            'facultyId' => (string) $row['facultyId'],
            'day' => (string) $row['day'],
            'startTime' => $start,
            'endTime' => $end,
            'scheduleTime' => $start . '–' . $end,
            'departmentId' => $row['departmentId'] !== null ? (string) $row['departmentId'] : null,
            'yearLevel' => $row['yearLevel'] !== null ? (string) $row['yearLevel'] : null,
            'academicYear' => $row['academicYear'] !== null ? (int) $row['academicYear'] : null,
            'semester' => $row['semester'] !== null ? (string) $row['semester'] : null,
            'status' => (string) ($row['blockStatus'] ?? $row['scheduleStatus'] ?? 'Open'),
            'blockName' => (string) ($row['blockName'] ?? ''),
            'name' => (string) ($row['blockName'] ?? ''),
            'subjectCode' => (string) ($row['subjectCode'] ?? ''),
            'subjectName' => (string) ($row['subjectName'] ?? ''),
            'roomId' => (string) $row['roomId'],
            'roomName' => (string) ($row['roomName'] ?? ''),
            'roomBuilding' => (string) ($row['roomBuilding'] ?? ''),
        ];
    }

    return [
        'faculty' => $faculty,
        'classBlocks' => $classBlocks,
    ];
}
