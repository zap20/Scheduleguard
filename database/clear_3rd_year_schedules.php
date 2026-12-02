<?php

declare(strict_types=1);

/**
 * Remove 3rd Year class blocks and their meetings (plus related enrollment /
 * attendance). Other year levels are left alone.
 *
 *   php database/clear_3rd_year_schedules.php
 *   php database/clear_3rd_year_schedules.php --dry-run
 */

require dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$dry = in_array('--dry-run', $argv ?? [], true);

echo "3rd Year class blocks:\n";
$blocks = $pdo->query(
    "SELECT uid, name, academicYear, semester, blockNumber
     FROM classBlock
     WHERE yearLevel = '3rd Year'
     ORDER BY academicYear, semester, name"
)->fetchAll();
if ($blocks === []) {
    echo "  (none)\n";
} else {
    foreach ($blocks as $row) {
        echo '  - ' . $row['name'] . ' (AY' . $row['academicYear'] . ' Sem ' . $row['semester'] . ")\n";
    }
}

$blockCount = count($blocks);
$scheduleCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM schedule s
     LEFT JOIN classBlock cb ON cb.uid = s.classBlockId
     WHERE s.yearLevel = '3rd Year' OR cb.yearLevel = '3rd Year'"
)->fetchColumn();
$memberCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM classBlockMember m
     INNER JOIN classBlock cb ON cb.uid = m.classBlockId
     WHERE cb.yearLevel = '3rd Year'"
)->fetchColumn();

echo "Blocks: {$blockCount}\n";
echo "Schedules: {$scheduleCount}\n";
echo "Block members: {$memberCount}\n";

if ($dry) {
    echo "Dry run — nothing deleted.\n";
    exit(0);
}

if ($blockCount === 0 && $scheduleCount === 0) {
    echo "Nothing to delete.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $pdo->exec(
        "DELETE a FROM attendanceRecord a
         INNER JOIN schedule s ON s.uid = a.scheduleId
         LEFT JOIN classBlock cb ON cb.uid = s.classBlockId
         WHERE s.yearLevel = '3rd Year' OR cb.yearLevel = '3rd Year'"
    );
    $pdo->exec(
        "DELETE e FROM enrollment e
         INNER JOIN schedule s ON s.uid = e.scheduleId
         LEFT JOIN classBlock cb ON cb.uid = s.classBlockId
         WHERE s.yearLevel = '3rd Year' OR cb.yearLevel = '3rd Year'"
    );
    $pdo->exec(
        "DELETE s FROM schedule s
         LEFT JOIN classBlock cb ON cb.uid = s.classBlockId
         WHERE s.yearLevel = '3rd Year' OR cb.yearLevel = '3rd Year'"
    );
    $pdo->exec(
        "DELETE m FROM classBlockMember m
         INNER JOIN classBlock cb ON cb.uid = m.classBlockId
         WHERE cb.yearLevel = '3rd Year'"
    );
    $pdo->exec("DELETE FROM classBlock WHERE yearLevel = '3rd Year'");
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$leftBlocks = (int) $pdo->query(
    "SELECT COUNT(*) FROM classBlock WHERE yearLevel = '3rd Year'"
)->fetchColumn();
$leftSched = (int) $pdo->query(
    "SELECT COUNT(*) FROM schedule WHERE yearLevel = '3rd Year'"
)->fetchColumn();

echo "Deleted. Remaining 3rd Year blocks: {$leftBlocks}, schedules: {$leftSched}\n";
echo "OK\n";
