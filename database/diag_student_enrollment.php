<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/Enrollment.php';

$term = currentTermWindow();
echo "Current term: " . json_encode($term) . PHP_EOL . PHP_EOL;

$pdo = db();

echo "Schedule status counts:\n";
foreach ($pdo->query('SELECT status, COUNT(*) c FROM schedule GROUP BY status ORDER BY status') as $row) {
    echo "  {$row['status']}: {$row['c']}\n";
}

echo "\nClass block members:\n";
$members = $pdo->query(
    'SELECT m.uid, m.studentId, m.status AS memberStatus, cb.name AS blockName,
            st.firstName, st.lastName, st.email
     FROM classBlockMember m
     INNER JOIN classBlock cb ON cb.uid = m.classBlockId
     INNER JOIN userProfile st ON st.uid = m.studentId
     ORDER BY m.createdAt DESC LIMIT 10'
)->fetchAll();
foreach ($members as $m) {
    echo "  {$m['firstName']} {$m['lastName']} ({$m['email']}) -> {$m['blockName']} member={$m['memberStatus']}\n";
}

echo "\nEnrollments by status:\n";
foreach ($pdo->query('SELECT status, COUNT(*) c FROM enrollment GROUP BY status') as $row) {
    echo "  {$row['status']}: {$row['c']}\n";
}

echo "\nStudents with block membership but no distributed enrollments:\n";
$rows = $pdo->query(
    "SELECT st.uid, st.email, st.firstName, st.lastName, cb.name AS blockName,
            (SELECT COUNT(*) FROM schedule s WHERE s.classBlockId = cb.uid) AS schedTotal,
            (SELECT COUNT(*) FROM schedule s WHERE s.classBlockId = cb.uid AND LOWER(s.status) = 'confirmed') AS schedConfirmed,
            (SELECT COUNT(*) FROM enrollment e INNER JOIN schedule s ON s.uid = e.scheduleId
             WHERE e.studentId = st.uid AND LOWER(e.status) = 'distributed') AS distributed
     FROM classBlockMember m
     INNER JOIN classBlock cb ON cb.uid = m.classBlockId
     INNER JOIN userProfile st ON st.uid = m.studentId
     ORDER BY m.createdAt DESC"
)->fetchAll();
foreach ($rows as $r) {
    echo "  {$r['firstName']} {$r['lastName']}: block={$r['blockName']} schedules={$r['schedConfirmed']}/{$r['schedTotal']} confirmed distributed={$r['distributed']}\n";
    $visible = fetchDistributedStudentSchedule((string) $r['uid']);
    echo "    student API would return: " . count($visible) . " meeting(s)\n";
}
