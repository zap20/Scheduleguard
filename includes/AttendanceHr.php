<?php

declare(strict_types=1);

require_once __DIR__ . '/Attendance.php';

/**
 * HR actions on attendance: review Not visited marks, excuse records, faculty leave.
 * Every change is kept in attendanceEdit and the audit log.
 */

const HR_MIN_REASON = 5;

function hrTextLength(string $text): int
{
    return function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
}

function hrClip(string $text, int $max = 255): string
{
    return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
}

/** @return array<string,mixed>|null */
function hrFetchAttendanceRaw(string $uid): ?array
{
    $stmt = db()->prepare(
        'SELECT ar.uid, ar.status, ar.scanType, ar.reviewStatus, ar.originalStatus, ar.timestamp,
                s.facultyId, sub.code AS subjectCode,
                CONCAT_WS(\' \', f.firstName, f.lastName) AS facultyName
         FROM attendanceRecord ar
         INNER JOIN schedule s ON s.uid = ar.scheduleId
         INNER JOIN subject sub ON sub.uid = s.subjectId
         LEFT JOIN `user` f ON f.uid = s.facultyId
         WHERE ar.uid = :uid LIMIT 1'
    );
    $stmt->execute([':uid' => $uid]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function hrLogEdit(string $attendanceId, string $action, string $oldStatus, string $newStatus, ?string $reason, string $hrUid): void
{
    db()->prepare(
        'INSERT INTO attendanceEdit (uid, attendanceId, action, oldStatus, newStatus, reason, editedBy, editedAt)
         VALUES (:uid, :attendanceId, :action, :oldStatus, :newStatus, :reason, :editedBy, NOW())'
    )->execute([
        ':uid' => generateUid(),
        ':attendanceId' => $attendanceId,
        ':action' => $action,
        ':oldStatus' => $oldStatus,
        ':newStatus' => $newStatus,
        ':reason' => $reason,
        ':editedBy' => $hrUid,
    ]);
}

/**
 * Not visited marks waiting for HR, newest first.
 *
 * @return list<array<string,mixed>>
 */
function fetchPendingNotVisited(?string $departmentId = null): array
{
    $sql = attendanceSelectSql() . " WHERE ar.status = 'NotVisited' AND ar.reviewStatus = 'Pending'";
    $params = [];
    if ($departmentId !== null && $departmentId !== '') {
        $sql .= ' AND s.departmentId = :departmentId';
        $params[':departmentId'] = $departmentId;
    }
    $sql .= ' ORDER BY ar.timestamp DESC, f.lastName ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return pairTimeInOutRows(array_map('mapAttendanceRow', $stmt->fetchAll()));
}

/**
 * Approve or decline Not visited marks. Approved stays Not visited (not counted);
 * declined becomes Absent. Only Pending marks change; others are skipped.
 *
 * @param list<string> $uids
 * @return array{changed:int, skipped:int}
 */
function hrReviewNotVisited(array $uids, string $decision, ?string $note, string $hrUid): array
{
    if (!in_array($decision, ['Approve', 'Decline'], true)) {
        throw new InvalidArgumentException('decision must be Approve or Decline.');
    }
    $note = $note !== null ? hrClip(trim($note)) : null;
    if ($note === '') {
        $note = null;
    }

    $changed = 0;
    $skipped = 0;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach (array_unique($uids) as $uid) {
            $row = hrFetchAttendanceRaw((string) $uid);
            if ($row === null || $row['status'] !== 'NotVisited' || $row['reviewStatus'] !== 'Pending') {
                $skipped++;
                continue;
            }
            if ($decision === 'Approve') {
                $pdo->prepare(
                    "UPDATE attendanceRecord
                     SET reviewStatus = 'Approved', reviewedBy = :hr, reviewedAt = NOW(), reviewNote = :note
                     WHERE uid = :uid"
                )->execute([':hr' => $hrUid, ':note' => $note, ':uid' => $uid]);
                hrLogEdit((string) $uid, 'Approve', 'NotVisited', 'NotVisited', $note, $hrUid);
            } else {
                $pdo->prepare(
                    "UPDATE attendanceRecord
                     SET status = 'Absent', reviewStatus = 'Declined', reviewedBy = :hr, reviewedAt = NOW(),
                         reviewNote = :note, originalStatus = COALESCE(originalStatus, 'NotVisited')
                     WHERE uid = :uid"
                )->execute([':hr' => $hrUid, ':note' => $note, ':uid' => $uid]);
                hrLogEdit((string) $uid, 'Decline', 'NotVisited', 'Absent', $note, $hrUid);
            }
            logAudit(
                $hrUid,
                $decision === 'Approve' ? 'approved' : 'declined',
                'attendance',
                sprintf(
                    'HR %s Not visited for %s (%s, %s)%s.',
                    $decision === 'Approve' ? 'approved' : 'declined (now Absent)',
                    (string) $row['facultyName'],
                    (string) $row['subjectCode'],
                    substr((string) $row['timestamp'], 0, 10),
                    $note !== null ? ': ' . $note : ''
                ),
                (string) $uid
            );
            $changed++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['changed' => $changed, 'skipped' => $skipped];
}

/** Statuses HR may excuse. */
const HR_EXCUSABLE_STATUSES = ['Absent', 'Late', 'EarlyOut', 'NotVisited'];

/**
 * Excuse a record (status → Excused) or undo an earlier HR change (back to the
 * original status). A reason is required; the change is kept in attendanceEdit.
 *
 * @return array{oldStatus:string, newStatus:string}
 */
function hrEditAttendance(string $uid, string $action, string $reason, string $hrUid): array
{
    $reason = hrClip(trim($reason));
    if (hrTextLength($reason) < HR_MIN_REASON) {
        throw new InvalidArgumentException('Write a reason of at least ' . HR_MIN_REASON . ' characters.');
    }
    $row = hrFetchAttendanceRaw($uid);
    if ($row === null) {
        throw new RuntimeException('Attendance record not found.');
    }
    $old = (string) $row['status'];

    if ($action === 'excuse') {
        if (!in_array($old, HR_EXCUSABLE_STATUSES, true)) {
            throw new InvalidArgumentException('Only Absent, Late, Early out or Not visited records can be excused.');
        }
        $new = 'Excused';
        db()->prepare(
            "UPDATE attendanceRecord
             SET status = 'Excused', originalStatus = COALESCE(originalStatus, :old),
                 editedBy = :hr, editedAt = NOW(), editReason = :reason,
                 reviewStatus = CASE WHEN reviewStatus = 'Pending' THEN 'Approved' ELSE reviewStatus END,
                 reviewedBy = CASE WHEN reviewStatus = 'Pending' THEN :hr2 ELSE reviewedBy END,
                 reviewedAt = CASE WHEN reviewStatus = 'Pending' THEN NOW() ELSE reviewedAt END
             WHERE uid = :uid"
        )->execute([':old' => $old, ':hr' => $hrUid, ':hr2' => $hrUid, ':reason' => $reason, ':uid' => $uid]);
    } elseif ($action === 'restore') {
        $original = (string) ($row['originalStatus'] ?? '');
        if ($original === '' || $original === $old) {
            throw new InvalidArgumentException('This record has no HR change to undo.');
        }
        $new = $original;
        db()->prepare(
            'UPDATE attendanceRecord
             SET status = :new, originalStatus = NULL, editedBy = :hr, editedAt = NOW(), editReason = :reason
             WHERE uid = :uid'
        )->execute([':new' => $new, ':hr' => $hrUid, ':reason' => $reason, ':uid' => $uid]);
        if ($new === 'NotVisited') {
            // Back in the review queue.
            db()->prepare(
                "UPDATE attendanceRecord SET reviewStatus = 'Pending', reviewedBy = NULL, reviewedAt = NULL, reviewNote = NULL
                 WHERE uid = :uid"
            )->execute([':uid' => $uid]);
        }
    } else {
        throw new InvalidArgumentException('action must be excuse or restore.');
    }

    hrLogEdit($uid, 'Edit', $old, $new, $reason, $hrUid);
    logAudit(
        $hrUid,
        'updated',
        'attendance',
        sprintf(
            'HR changed attendance for %s (%s, %s) from %s to %s: %s',
            (string) $row['facultyName'],
            (string) $row['subjectCode'],
            substr((string) $row['timestamp'], 0, 10),
            $old,
            $new,
            $reason
        ),
        $uid
    );
    return ['oldStatus' => $old, 'newStatus' => $new];
}

/**
 * Change history of one record, newest first.
 *
 * @return list<array<string,mixed>>
 */
function fetchAttendanceEdits(string $uid): array
{
    $stmt = db()->prepare(
        'SELECT e.action, e.oldStatus, e.newStatus, e.reason, e.editedAt,
                CONCAT_WS(\' \', u.firstName, u.lastName) AS editorName
         FROM attendanceEdit e
         LEFT JOIN `user` u ON u.uid = e.editedBy
         WHERE e.attendanceId = :uid
         ORDER BY e.editedAt DESC'
    );
    $stmt->execute([':uid' => $uid]);
    return array_map(static fn (array $r): array => [
        'action' => (string) $r['action'],
        'oldStatus' => (string) $r['oldStatus'],
        'newStatus' => (string) $r['newStatus'],
        'reason' => $r['reason'] !== null ? (string) $r['reason'] : null,
        'at' => (string) $r['editedAt'],
        'by' => trim((string) $r['editorName']),
    ], $stmt->fetchAll());
}

/**
 * @return list<array<string,mixed>>
 */
function fetchFacultyLeaves(?string $facultyId = null, ?string $dateFrom = null, ?string $dateTo = null, ?string $departmentId = null): array
{
    $sql = 'SELECT fl.uid, fl.facultyId, fl.dateFrom, fl.dateTo, fl.leaveType, fl.note, fl.createdAt,
                   f.firstName, f.lastName, f.departmentId, d.name AS departmentName,
                   CONCAT_WS(\' \', c.firstName, c.lastName) AS createdByName
            FROM facultyLeave fl
            INNER JOIN userProfile f ON f.uid = fl.facultyId
            LEFT JOIN department d ON d.uid = f.departmentId
            LEFT JOIN `user` c ON c.uid = fl.createdBy
            WHERE 1 = 1';
    $params = [];
    if ($facultyId !== null && $facultyId !== '') {
        $sql .= ' AND fl.facultyId = :facultyId';
        $params[':facultyId'] = $facultyId;
    }
    if ($departmentId !== null && $departmentId !== '') {
        $sql .= ' AND f.departmentId = :departmentId';
        $params[':departmentId'] = $departmentId;
    }
    // Leave that overlaps the range.
    if ($dateFrom !== null && $dateFrom !== '') {
        $sql .= ' AND fl.dateTo >= :dateFrom';
        $params[':dateFrom'] = $dateFrom;
    }
    if ($dateTo !== null && $dateTo !== '') {
        $sql .= ' AND fl.dateFrom <= :dateTo';
        $params[':dateTo'] = $dateTo;
    }
    $sql .= ' ORDER BY fl.dateFrom DESC, f.lastName ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return array_map(static fn (array $r): array => [
        'uid' => (string) $r['uid'],
        'facultyId' => (string) $r['facultyId'],
        'facultyName' => trim((string) $r['firstName'] . ' ' . (string) $r['lastName']),
        'departmentName' => (string) ($r['departmentName'] ?? ''),
        'dateFrom' => (string) $r['dateFrom'],
        'dateTo' => (string) $r['dateTo'],
        'leaveType' => (string) $r['leaveType'],
        'leaveLabel' => FACULTY_LEAVE_TYPES[(string) $r['leaveType']] ?? 'On leave',
        'note' => $r['note'] !== null ? (string) $r['note'] : null,
        'createdAt' => (string) $r['createdAt'],
        'createdBy' => trim((string) $r['createdByName']),
    ], $stmt->fetchAll());
}

/** @return array<string,mixed> the new leave */
function createFacultyLeave(string $facultyId, string $dateFrom, string $dateTo, string $leaveType, ?string $note, string $hrUid): array
{
    $isDate = static fn (string $d): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)
        && DateTimeImmutable::createFromFormat('Y-m-d', $d) !== false;
    if (!$isDate($dateFrom) || !$isDate($dateTo)) {
        throw new InvalidArgumentException('Dates must be YYYY-MM-DD.');
    }
    if ($dateTo < $dateFrom) {
        throw new InvalidArgumentException('The end date is before the start date.');
    }
    if (!isset(FACULTY_LEAVE_TYPES[$leaveType])) {
        throw new InvalidArgumentException('Choose a leave type.');
    }
    $stmt = db()->prepare("SELECT CONCAT_WS(' ', firstName, lastName) FROM `user` WHERE uid = :uid AND role = 'Faculty' LIMIT 1");
    $stmt->execute([':uid' => $facultyId]);
    $name = $stmt->fetchColumn();
    if ($name === false) {
        throw new InvalidArgumentException('Faculty member not found.');
    }
    $note = $note !== null ? hrClip(trim($note)) : null;
    if ($note === '') {
        $note = null;
    }
    $uid = generateUid();
    db()->prepare(
        'INSERT INTO facultyLeave (uid, facultyId, dateFrom, dateTo, leaveType, note, createdBy, createdAt)
         VALUES (:uid, :facultyId, :dateFrom, :dateTo, :leaveType, :note, :createdBy, NOW())'
    )->execute([
        ':uid' => $uid,
        ':facultyId' => $facultyId,
        ':dateFrom' => $dateFrom,
        ':dateTo' => $dateTo,
        ':leaveType' => $leaveType,
        ':note' => $note,
        ':createdBy' => $hrUid,
    ]);
    logAudit(
        $hrUid,
        'created',
        'attendance',
        sprintf('HR added %s for %s, %s to %s%s.', FACULTY_LEAVE_TYPES[$leaveType], (string) $name, $dateFrom, $dateTo, $note !== null ? ': ' . $note : ''),
        $facultyId
    );
    $all = fetchFacultyLeaves($facultyId);
    foreach ($all as $leave) {
        if ($leave['uid'] === $uid) {
            return $leave;
        }
    }
    return ['uid' => $uid];
}

function deleteFacultyLeave(string $uid, string $hrUid): void
{
    $stmt = db()->prepare(
        "SELECT fl.facultyId, fl.dateFrom, fl.dateTo, fl.leaveType, CONCAT_WS(' ', f.firstName, f.lastName) AS name
         FROM facultyLeave fl INNER JOIN `user` f ON f.uid = fl.facultyId WHERE fl.uid = :uid LIMIT 1"
    );
    $stmt->execute([':uid' => $uid]);
    $row = $stmt->fetch();
    if ($row === false) {
        throw new RuntimeException('Leave not found.');
    }
    db()->prepare('DELETE FROM facultyLeave WHERE uid = :uid')->execute([':uid' => $uid]);
    logAudit(
        $hrUid,
        'deleted',
        'attendance',
        sprintf('HR removed %s for %s, %s to %s.', FACULTY_LEAVE_TYPES[(string) $row['leaveType']] ?? 'leave', (string) $row['name'], (string) $row['dateFrom'], (string) $row['dateTo']),
        (string) $row['facultyId']
    );
}

/**
 * Leave per faculty member for each day of a date range: [facultyId][Y-m-d] => leaveType.
 *
 * @return array<string,array<string,string>>
 */
function facultyLeaveDays(string $dateFrom, string $dateTo): array
{
    $out = [];
    foreach (fetchFacultyLeaves(null, $dateFrom, $dateTo) as $leave) {
        $d = max($leave['dateFrom'], $dateFrom);
        $end = min($leave['dateTo'], $dateTo);
        while ($d <= $end) {
            $out[$leave['facultyId']][$d] ??= $leave['leaveType'];
            $d = date('Y-m-d', strtotime($d . ' +1 day'));
        }
    }
    return $out;
}
