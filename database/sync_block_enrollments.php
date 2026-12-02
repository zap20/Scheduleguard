<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/ClassBlock.php';
require_once dirname(__DIR__) . '/includes/Enrollment.php';

$studentEmail = $argv[1] ?? 'student.cict.1746@scheduleguard.test';
$stmt = db()->prepare(
    'SELECT m.classBlockId, m.studentId, u.uid AS phUid
     FROM classBlockMember m
     INNER JOIN userProfile st ON st.uid = m.studentId
     INNER JOIN userProfile u ON u.role = \'ProgramHead\' AND u.departmentId = st.departmentId
     WHERE st.email = :email
     LIMIT 1'
);
$stmt->execute([':email' => $studentEmail]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    echo "No block membership for {$studentEmail}\n";
    exit(1);
}

$result = syncStudentClassBlockEnrollments(
    (string) $row['classBlockId'],
    (string) $row['studentId'],
    (string) $row['phUid']
);

echo "Synced {$studentEmail}: distributed={$result['distributedCount']} enrollments={$result['enrollmentCount']}\n";

$visible = fetchDistributedStudentSchedule((string) $row['studentId']);
echo "Student schedule API count: " . count($visible) . "\n";
