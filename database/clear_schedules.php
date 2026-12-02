<?php

declare(strict_types=1);

/**
 * Wipe schedules + class blocks only. Does NOT delete rooms or subjects.
 *
 *   php database/clear_schedules.php
 */

require dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$snap = static function (PDO $pdo, string $table): int {
    return (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
};

$beforeSched = $snap($pdo, 'schedule');
$beforeAtt = $snap($pdo, 'attendanceRecord');
$beforeEnr = $snap($pdo, 'enrollment');
$beforeBlocks = $snap($pdo, 'classBlock');
$beforeMembers = $snap($pdo, 'classBlockMember');
$beforeRooms = $snap($pdo, 'room');
$beforeSubjects = $snap($pdo, 'subject');

$pdo->beginTransaction();
try {
    $pdo->exec('DELETE FROM attendanceRecord');
    $pdo->exec('DELETE FROM enrollment');
    $pdo->exec('DELETE FROM schedule');
    $pdo->exec('DELETE FROM classBlockMember');
    $pdo->exec('DELETE FROM classBlock');
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

echo "Deleted schedules: {$beforeSched} → " . $snap($pdo, 'schedule') . PHP_EOL;
echo "Deleted attendance: {$beforeAtt} → " . $snap($pdo, 'attendanceRecord') . PHP_EOL;
echo "Deleted enrollment: {$beforeEnr} → " . $snap($pdo, 'enrollment') . PHP_EOL;
echo "Deleted class blocks: {$beforeBlocks} → " . $snap($pdo, 'classBlock') . PHP_EOL;
echo "Deleted block members: {$beforeMembers} → " . $snap($pdo, 'classBlockMember') . PHP_EOL;
echo 'Rooms kept: ' . $beforeRooms . ' → ' . $snap($pdo, 'room') . PHP_EOL;
echo 'Subjects kept: ' . $beforeSubjects . ' → ' . $snap($pdo, 'subject') . PHP_EOL;
echo "OK\n";
