<?php

declare(strict_types=1);

/**
 * Student's own schedule view — only distributed enrollments on confirmed schedules.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/Enrollment.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Student']);
$term = currentTermWindow();

// The student's class block(s) this term; their own "Custom — …" block only holds extra subjects.
$blockStmt = db()->prepare(
    'SELECT cb.name FROM classBlockMember m
     INNER JOIN classBlock cb ON cb.uid = m.classBlockId
     WHERE m.studentId = :studentId
       AND cb.academicYear = :academicYear
       AND cb.semester = :semester
       AND cb.name NOT LIKE :customPrefix
     ORDER BY cb.name'
);
$blockStmt->execute([
    ':studentId' => $user['uid'],
    ':academicYear' => $term['academicYear'],
    ':semester' => $term['semester'],
    ':customPrefix' => 'Custom — %',
]);

$profileStmt = db()->prepare('SELECT yearLevel, studentType FROM userProfile WHERE uid = :uid LIMIT 1');
$profileStmt->execute([':uid' => $user['uid']]);
$profile = $profileStmt->fetch() ?: [];

jsonSuccess([
    'term' => $term,
    'classBlocks' => array_map('strval', $blockStmt->fetchAll(PDO::FETCH_COLUMN)),
    'yearLevel' => (string) ($profile['yearLevel'] ?? ''),
    'studentType' => (string) ($profile['studentType'] ?? ''),
    'schedules' => fetchDistributedStudentSchedule($user['uid']),
]);
