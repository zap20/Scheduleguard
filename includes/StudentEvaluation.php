<?php

declare(strict_types=1);

require_once __DIR__ . '/Blocking.php';
require_once __DIR__ . '/Term.php';
require_once __DIR__ . '/UserManagement.php';

const ENROLLMENT_EVAL_PENDING = 'Pending';
const ENROLLMENT_EVAL_APPROVED = 'Approved';
const ENROLLMENT_EVAL_REJECTED = 'Rejected';

/** Stored with each evaluation, e.g. "2025-2". */
function currentEvaluationTermKey(): string
{
    $term = currentTermWindow();

    return (int) $term['academicYear'] . '-' . (string) $term['semester'];
}

/**
 * SQL for a student's evaluation status in the current term. An approval from
 * another semester reads as Pending.
 *
 * @param string $alias table or view alias holding uid and enrollmentEvalStatus
 */
function enrollmentEvalStatusSql(string $alias): string
{
    return "CASE WHEN (SELECT st.enrollmentEvalTerm FROM student st WHERE st.userId = {$alias}.uid) = "
        . db()->quote(currentEvaluationTermKey())
        . " THEN COALESCE(NULLIF({$alias}.enrollmentEvalStatus, ''), 'Pending') ELSE 'Pending' END";
}

/**
 * @return array<string,mixed>|null
 */
function fetchStudentEvaluationRow(string $studentId): ?array
{
    $stmt = db()->prepare(
        'SELECT u.uid, u.firstName, u.lastName, u.email, u.schoolId, u.departmentId,
                u.yearLevel, u.studentType, u.status, u.role,
                ' . enrollmentEvalStatusSql('u') . ' AS enrollmentEvalStatus, u.enrollmentEvalBy, u.enrollmentEvalAt, u.enrollmentEvalNotes,
                e.firstName AS evalFirstName, e.lastName AS evalLastName
         FROM userProfile u
         LEFT JOIN `user` e ON e.uid = u.enrollmentEvalBy
         WHERE u.uid = :uid
         LIMIT 1'
    );
    $stmt->execute([':uid' => $studentId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    return mapStudentEvaluationRow($row);
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function mapStudentEvaluationRow(array $row): array
{
    $status = trim((string) ($row['enrollmentEvalStatus'] ?? ''));
    if ($status === '') {
        $status = ENROLLMENT_EVAL_PENDING;
    }
    $evalBy = isset($row['enrollmentEvalBy']) && $row['enrollmentEvalBy'] !== null
        ? (string) $row['enrollmentEvalBy']
        : '';
    $evalName = trim(
        (string) ($row['evalFirstName'] ?? '') . ' ' . (string) ($row['evalLastName'] ?? '')
    );
    // Who and when belong to the evaluation of this term only.
    if ($status === ENROLLMENT_EVAL_PENDING) {
        $evalBy = '';
        $evalName = '';
        $row['enrollmentEvalAt'] = null;
        $row['enrollmentEvalNotes'] = '';
    }

    return [
        'uid' => (string) $row['uid'],
        'firstName' => (string) $row['firstName'],
        'lastName' => (string) $row['lastName'],
        'fullName' => trim((string) $row['firstName'] . ' ' . (string) $row['lastName']),
        'email' => (string) $row['email'],
        'schoolId' => (string) ($row['schoolId'] ?? ''),
        'departmentId' => (string) ($row['departmentId'] ?? ''),
        'yearLevel' => (string) ($row['yearLevel'] ?? ''),
        'studentType' => (string) ($row['studentType'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'cleared' => isStudentCleared((string) $row['uid']),
        'enrollmentEvalStatus' => $status,
        'enrollmentEvalBy' => $evalBy,
        'enrollmentEvalByName' => $evalName,
        'enrollmentEvalAt' => isset($row['enrollmentEvalAt']) && $row['enrollmentEvalAt'] !== null
            ? (string) $row['enrollmentEvalAt']
            : null,
        'enrollmentEvalNotes' => (string) ($row['enrollmentEvalNotes'] ?? ''),
        'meetingCount' => (int) ($row['meetingCount'] ?? 0),
        'hasSchedule' => (int) ($row['meetingCount'] ?? 0) > 0,
    ];
}

function isStudentEnrollmentApproved(string $studentId): bool
{
    $row = fetchStudentEvaluationRow($studentId);
    if ($row === null) {
        return false;
    }

    return strcasecmp((string) $row['enrollmentEvalStatus'], ENROLLMENT_EVAL_APPROVED) === 0;
}

/**
 * Cleared students in department waiting for / already evaluated (optional filters).
 *
 * @return list<array<string,mixed>>
 */
function fetchStudentEvaluationQueue(
    string $departmentId,
    ?string $yearLevel = null,
    ?string $studentType = null,
    ?string $evalStatus = null
): array {
    $term = currentTermWindow();
    $sql = 'SELECT u.uid, u.firstName, u.lastName, u.email, u.schoolId, u.departmentId,
                   u.yearLevel, u.studentType, u.status, u.role,
                   ' . enrollmentEvalStatusSql('u') . ' AS enrollmentEvalStatus,
                   u.enrollmentEvalBy, u.enrollmentEvalAt, u.enrollmentEvalNotes,
                   e.firstName AS evalFirstName, e.lastName AS evalLastName,
                   (
                       SELECT COUNT(*) FROM enrollment en
                       INNER JOIN schedule s ON s.uid = en.scheduleId
                       WHERE en.studentId = u.uid
                         AND LOWER(en.status) IN (\'assigned\', \'distributed\')
                         AND s.academicYear = :enrollYear
                         AND s.semester = :enrollSemester
                   ) AS meetingCount
            FROM userProfile u
            LEFT JOIN `user` e ON e.uid = u.enrollmentEvalBy
            WHERE u.role = \'Student\'
              AND u.status = \'Active\'
              AND u.departmentId = :departmentId';
    $params = [
        ':departmentId' => $departmentId,
        ':enrollYear' => (int) $term['academicYear'],
        ':enrollSemester' => (string) $term['semester'],
    ];

    if ($yearLevel !== null && $yearLevel !== '') {
        $sql .= ' AND u.yearLevel = :yearLevel';
        $params[':yearLevel'] = $yearLevel;
    }
    if ($studentType !== null && $studentType !== '') {
        $norm = strcasecmp($studentType, 'irregular') === 0 ? 'Irregular' : 'Regular';
        $sql .= ' AND u.studentType = :studentType';
        $params[':studentType'] = $norm;
    }
    if ($evalStatus !== null && $evalStatus !== '') {
        $sql .= ' AND ' . enrollmentEvalStatusSql('u') . ' = :evalStatus';
        $params[':evalStatus'] = $evalStatus;
    }

    $sql .= ' ORDER BY
                FIELD(' . enrollmentEvalStatusSql('u') . ', \'Pending\', \'Rejected\', \'Approved\'),
                u.lastName ASC, u.firstName ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $mapped = mapStudentEvaluationRow($row);
        if (!$mapped['cleared']) {
            continue;
        }
        $out[] = $mapped;
    }

    return $out;
}

/**
 * @return array<string,mixed>
 */
function evaluateStudentForEnrollment(
    string $studentId,
    string $evaluatedBy,
    string $status = ENROLLMENT_EVAL_APPROVED,
    string $notes = '',
    ?string $studentType = null
): array {
    // Evaluation is approve-only (no Reject path in the Program Head UI).
    $status = ENROLLMENT_EVAL_APPROVED;
    $notes = trim($notes);
    if (strlen($notes) > 500) {
        throw new InvalidArgumentException('Notes must be at most 500 characters.');
    }

    $student = fetchStudentEvaluationRow($studentId);
    if ($student === null || ($student['status'] ?? '') !== 'Active') {
        throw new InvalidArgumentException('Student not found.');
    }
    if (!$student['cleared']) {
        throw new DomainException('Student is not cleared (active blocking hold). Clear blocking first.');
    }

    // The evaluator may set Regular / Irregular for the semester while approving.
    $typeSql = '';
    $params = [
        ':status' => $status,
        ':by' => $evaluatedBy,
        ':term' => currentEvaluationTermKey(),
        ':notes' => $notes !== '' ? $notes : null,
        ':uid' => $studentId,
    ];
    if ($studentType !== null && trim($studentType) !== '') {
        if (strcasecmp(trim($studentType), 'Regular') === 0) {
            $params[':studentType'] = 'Regular';
        } elseif (strcasecmp(trim($studentType), 'Irregular') === 0) {
            $params[':studentType'] = 'Irregular';
        } else {
            throw new InvalidArgumentException('Student type must be Regular or Irregular.');
        }
        $typeSql = ', studentType = :studentType';
    }

    $stmt = db()->prepare(
        'UPDATE student
         SET enrollmentEvalStatus = :status,
             enrollmentEvalBy = :by,
             enrollmentEvalAt = NOW(),
             enrollmentEvalTerm = :term,
             enrollmentEvalNotes = :notes' . $typeSql . '
         WHERE userId = :uid'
    );
    $stmt->execute($params);

    $updated = fetchStudentEvaluationRow($studentId);
    if ($updated === null) {
        throw new RuntimeException('Failed to load evaluation after save.');
    }

    return $updated;
}


/**
 * Corrects a student's name, school ID and year level while evaluating them.
 * Only fields present in $input are checked and saved; unchanged values are skipped.
 *
 * @param array<string,mixed> $input firstName, lastName, schoolId, yearLevel
 * @return list<string> Human-readable list of what changed (for the audit log).
 */
function updateStudentDetailsForEvaluation(string $studentId, array $input): array
{
    $current = fetchStudentEvaluationRow($studentId);
    if ($current === null) {
        throw new InvalidArgumentException('Student not found.');
    }

    $changes = [];
    $userSets = [];
    $userParams = [':uid' => $studentId];

    $first = array_key_exists('firstName', $input) ? trim((string) $input['firstName']) : (string) $current['firstName'];
    $last = array_key_exists('lastName', $input) ? trim((string) $input['lastName']) : (string) $current['lastName'];
    if ($first === '' || $last === '') {
        throw new InvalidArgumentException('First name and last name are required.');
    }
    if (mb_strlen($first) > 100 || mb_strlen($last) > 100) {
        throw new InvalidArgumentException('Names must be at most 100 characters.');
    }
    if ($first !== (string) $current['firstName'] || $last !== (string) $current['lastName']) {
        assertFullNameAvailable($first, $last, $studentId);
        $userSets[] = 'firstName = :firstName';
        $userSets[] = 'lastName = :lastName';
        $userParams[':firstName'] = $first;
        $userParams[':lastName'] = $last;
        $changes[] = sprintf('name %s %s → %s %s', $current['firstName'], $current['lastName'], $first, $last);
    }

    if (array_key_exists('schoolId', $input)) {
        $schoolId = strtoupper(trim((string) $input['schoolId']));
        // Student IDs look like 2026-S0007; older ones like 2020-001.
        if (preg_match('/^\d{4}-[A-Z0-9]{3,12}$/', $schoolId) !== 1) {
            throw new InvalidArgumentException('School ID must look like 2026-S0007 (year, dash, then letters/digits).');
        }
        if ($schoolId !== strtoupper((string) $current['schoolId'])) {
            assertSchoolIdAvailable($schoolId, 'Student', $studentId);
            $userSets[] = 'schoolId = :schoolId';
            $userParams[':schoolId'] = $schoolId;
            $changes[] = sprintf('school ID %s → %s', $current['schoolId'], $schoolId);
        }
    }

    if ($userSets) {
        $stmt = db()->prepare('UPDATE `user` SET ' . implode(', ', $userSets) . ' WHERE uid = :uid');
        $stmt->execute($userParams);
    }

    if (array_key_exists('yearLevel', $input)) {
        $yearLevel = normalizeUserYearLevel((string) $input['yearLevel'], true);
        if ($yearLevel !== (string) $current['yearLevel']) {
            $stmt = db()->prepare('UPDATE student SET yearLevel = :yearLevel WHERE userId = :uid');
            $stmt->execute([':yearLevel' => $yearLevel, ':uid' => $studentId]);
            $changes[] = sprintf('year level %s → %s', $current['yearLevel'] ?: 'unset', $yearLevel);
        }
    }

    return $changes;
}
