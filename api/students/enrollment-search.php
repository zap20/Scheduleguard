<?php

declare(strict_types=1);

/**
 * Find students by name or student number for the enrollment page.
 * GET ?q=...  or  ?studentId=...  Each row says whether a block or a subject can be added, and why not.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/ClassBlock.php';
require_once dirname(__DIR__, 2) . '/includes/EnrollmentPermissions.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$user = requireEnrollmentActor(ENROLLMENT_PERM_ASSIGN_BLOCK);
$departmentId = requireEnrollmentDepartment($user['uid']);
$q = trim((string) ($_GET['q'] ?? ''));
$studentId = trim((string) ($_GET['studentId'] ?? ''));
if ($studentId === '' && strlen($q) < 2) {
    jsonSuccess(['students' => [], 'more' => false]);
}

$term = currentTermWindow();
$like = '%' . addcslashes($q, '\\%_') . '%';
$limit = 25;

$stmt = db()->prepare(
    'SELECT u.uid, u.firstName, u.lastName, u.email, u.schoolId, u.yearLevel, u.studentType,
            ' . enrollmentEvalStatusSql('u') . ' AS evalStatus,
            (
                SELECT cb.name FROM classBlockMember m
                INNER JOIN classBlock cb ON cb.uid = m.classBlockId
                WHERE m.studentId = u.uid AND cb.academicYear = :memberYear AND cb.semester = :memberSemester
                  AND cb.name NOT LIKE :customPrefix
                LIMIT 1
            ) AS blockName,
            (
                SELECT COUNT(*) FROM enrollment e
                INNER JOIN schedule s ON s.uid = e.scheduleId
                WHERE e.studentId = u.uid
                  AND LOWER(e.status) IN (\'assigned\', \'distributed\')
                  AND s.academicYear = :enrollYear
                  AND s.semester = :enrollSemester
            ) AS meetingCount
     FROM userProfile u
     WHERE u.role = \'Student\'
       AND u.status = \'Active\'
       AND u.departmentId = :departmentId
       AND ' . ($studentId !== '' ? 'u.uid = :studentId' : '(
            CONCAT(u.firstName, \' \', u.lastName) LIKE :q1
            OR CONCAT(u.lastName, \', \', u.firstName) LIKE :q2
            OR u.schoolId LIKE :q3
       )') . '
     ORDER BY u.lastName ASC, u.firstName ASC
     LIMIT ' . ($limit + 1)
);
$stmt->execute([
    ':memberYear' => $term['academicYear'],
    ':customPrefix' => 'Custom — %',
    ':memberSemester' => $term['semester'],
    ':enrollYear' => $term['academicYear'],
    ':enrollSemester' => $term['semester'],
    ':departmentId' => $departmentId,
] + ($studentId !== ''
    ? [':studentId' => $studentId]
    : [':q1' => $like, ':q2' => $like, ':q3' => $like]));
$rows = $stmt->fetchAll();
$more = count($rows) > $limit;
$rows = array_slice($rows, 0, $limit);

$mayAssignSubjects = userCanEnrollmentAction($user, ENROLLMENT_PERM_ASSIGN_IRREGULAR);

$students = array_map(static function (array $row) use ($mayAssignSubjects): array {
    $cleared = isStudentCleared((string) $row['uid']);
    $approved = (string) $row['evalStatus'] === ENROLLMENT_EVAL_APPROVED;
    $irregular = strcasecmp((string) $row['studentType'], 'Irregular') === 0;
    $blockName = (string) ($row['blockName'] ?? '');
    $meetings = (int) $row['meetingCount'];

    $common = !$cleared ? 'On a blocking hold' : (!$approved ? 'Not evaluated this semester' : '');
    $blockReason = $common;
    if ($blockReason === '' && $blockName !== '') {
        $blockReason = 'Already in a block';
    } elseif ($blockReason === '' && $meetings > 0 && !$irregular) {
        // Irregular students may join a block on top of their single subjects.
        $blockReason = 'Already has a schedule';
    }
    $subjectReason = $common;
    if (!$irregular) {
        $subjectReason = 'Single subjects are for Irregular students';
    } elseif (!$mayAssignSubjects) {
        $subjectReason = 'You do not have irregular schedule permission';
    }

    return [
        'uid' => (string) $row['uid'],
        'fullName' => trim($row['firstName'] . ' ' . $row['lastName']),
        'schoolId' => (string) ($row['schoolId'] ?? ''),
        'email' => (string) $row['email'],
        'yearLevel' => (string) ($row['yearLevel'] ?? ''),
        'studentType' => (string) ($row['studentType'] ?? ''),
        'approved' => $approved,
        'cleared' => $cleared,
        'blockName' => $blockName,
        'meetingCount' => $meetings,
        'blockReason' => $blockReason,
        'subjectReason' => $subjectReason,
    ];
}, $rows);

jsonSuccess(['students' => $students, 'more' => $more]);
