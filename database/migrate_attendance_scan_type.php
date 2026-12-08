<?php

declare(strict_types=1);

/**
 * Time in / time out scans.
 *
 * - attendanceRecord.scanType: 'In' (arrival) or 'Out' (leaving). Existing rows are 'In'.
 * - attendanceRecord.status gains 'EarlyOut': an Out scan more than the early-out
 *   grace (15 min) before the class end time.
 *
 * Safe to run more than once.
 * Usage: php database/migrate_attendance_scan_type.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function scanTypeColumnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
    );
    $stmt->execute([':t' => $table, ':c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function scanTypeIndexExists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i'
    );
    $stmt->execute([':t' => $table, ':i' => $index]);
    return (int) $stmt->fetchColumn() > 0;
}

$type = $pdo->query(
    "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendanceRecord' AND COLUMN_NAME = 'status'"
)->fetchColumn();
if (is_string($type) && stripos($type, "'EarlyOut'") === false) {
    $pdo->exec(
        "ALTER TABLE attendanceRecord
         MODIFY COLUMN status ENUM('Present', 'Late', 'WrongRoom', 'NoSchedule', 'Absent', 'EarlyOut') NOT NULL"
    );
    echo "Added 'EarlyOut' to attendanceRecord.status\n";
} else {
    echo "attendanceRecord.status already has 'EarlyOut'\n";
}

if (!scanTypeColumnExists($pdo, 'attendanceRecord', 'scanType')) {
    $pdo->exec(
        "ALTER TABLE attendanceRecord
         ADD COLUMN scanType ENUM('In', 'Out') NOT NULL DEFAULT 'In' AFTER status"
    );
    echo "Added attendanceRecord.scanType (existing rows = In)\n";
} else {
    echo "attendanceRecord.scanType already exists\n";
}

if (!scanTypeIndexExists($pdo, 'attendanceRecord', 'idx_attendance_schedule_scan')) {
    $pdo->exec(
        'ALTER TABLE attendanceRecord
         ADD KEY idx_attendance_schedule_scan (scheduleId, scanType, timestamp)'
    );
    echo "Added index idx_attendance_schedule_scan\n";
} else {
    echo "idx_attendance_schedule_scan already exists\n";
}

echo "Done.\n";
