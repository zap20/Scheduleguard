<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/includes/Term.php';
require_once dirname(__DIR__) . '/includes/StudentCustomSchedule.php';

$term = currentTermWindow();
$pdo = db();

echo "Term: {$term['academicYear']} {$term['semester']}\n\n";

$stmt = $pdo->prepare(
    "SELECT sub.code, s.status, s.classBlockId, cb.name AS blockName, cb.departmentId,
            s.day, s.startTime, s.endTime
     FROM schedule s
     INNER JOIN subject sub ON sub.uid = s.subjectId
     LEFT JOIN classBlock cb ON cb.uid = s.classBlockId
     WHERE s.academicYear = :ay AND s.semester = :sem
       AND (sub.code LIKE '%322%' OR REPLACE(sub.code, ' ', '') LIKE '%322%')
     ORDER BY sub.code, cb.name, s.day, s.startTime"
);
$stmt->execute([':ay' => $term['academicYear'], ':sem' => $term['semester']]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Raw IT*322 schedules: " . count($rows) . "\n";
foreach ($rows as $r) {
    echo sprintf(
        "  %s | %s | block=%s (%s) | classBlockId=%s | %s %s-%s\n",
        $r['code'],
        $r['status'],
        $r['blockName'] ?? 'NULL',
        $r['departmentId'] ?? '?',
        $r['classBlockId'] ?? 'NULL',
        $r['day'],
        substr((string) $r['startTime'], 0, 5),
        substr((string) $r['endTime'], 0, 5)
    );
}

$dept = $pdo->query("SELECT uid FROM department WHERE uid = 'dept-cict' OR name LIKE '%CICT%' LIMIT 1")->fetchColumn();
if (!$dept) {
    $dept = $pdo->query('SELECT uid FROM department LIMIT 1')->fetchColumn();
}
if ($dept) {
    echo "\nNormalized lookup 'IT 322' for dept {$dept}:\n";
    $sets = findSubjectOfferingSetsByCode((string) $dept, 'IT 322', (int) $term['academicYear'], (string) $term['semester']);
    echo "Sets found: " . count($sets) . "\n";
    foreach ($sets as $set) {
        echo "  Block: {$set['blockName']} ({$set['blockKind']}) meetings=" . count($set['scheduleIds']) . "\n";
    }

    $stmt2 = $pdo->prepare(
        "SELECT u.uid, u.firstName, u.lastName FROM userProfile u
         WHERE u.role = 'Student' AND u.studentType = 'Irregular' AND u.departmentId = :dept LIMIT 1"
    );
    $stmt2->execute([':dept' => $dept]);
    $student = $stmt2->fetch(PDO::FETCH_ASSOC);
    if ($student) {
        echo "\nConflict-free options for {$student['firstName']} {$student['lastName']}:\n";
        $opts = findConflictFreeSubjectOptions(
            (string) $student['uid'],
            'IT 322',
            (string) $dept,
            (int) $term['academicYear'],
            (string) $term['semester']
        );
        echo 'Total options: ' . count($opts['options']) . ', conflict-free: '
            . count(array_filter($opts['options'], static fn ($o) => !empty($o['conflictFree']))) . "\n";
        foreach ($opts['options'] as $opt) {
            if (empty($opt['conflictFree'])) {
                continue;
            }
            echo "  ✓ {$opt['blockName']} ({$opt['blockKind']}) " . count($opt['scheduleIds']) . " meetings\n";
        }
    }
}
