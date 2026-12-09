<?php

declare(strict_types=1);

/**
 * How a checker's Absent / Not visited mark was sent, for HR review.
 *
 * - attendanceRecord.markMode: 'Single' (one class, tapped on the weekly schedule)
 *   or 'Bulk' (several missed classes marked at once from the checker home).
 *   NULL for real scans and server auto-absences.
 * - attendanceRecord.markBatchId: same id on every row sent in one bulk mark.
 *
 * Fills existing marks from deviceMeta. Safe to run more than once.
 * Usage: php database/migrate_attendance_mark_mode.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function markModeColumnExists(PDO $pdo, string $column): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendanceRecord' AND COLUMN_NAME = :c"
    );
    $stmt->execute([':c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

if (!markModeColumnExists($pdo, 'markMode')) {
    $pdo->exec("ALTER TABLE attendanceRecord ADD COLUMN markMode ENUM('Single', 'Bulk') NULL AFTER remarks");
    echo "Added attendanceRecord.markMode\n";
} else {
    echo "attendanceRecord.markMode already exists\n";
}

if (!markModeColumnExists($pdo, 'markBatchId')) {
    $pdo->exec(
        "ALTER TABLE attendanceRecord
         ADD COLUMN markBatchId VARCHAR(36) NULL AFTER markMode,
         ADD KEY idx_attendance_mark_batch (markBatchId)"
    );
    echo "Added attendanceRecord.markBatchId\n";
} else {
    echo "attendanceRecord.markBatchId already exists\n";
}

$single = $pdo->exec(
    "UPDATE attendanceRecord SET markMode = 'Single'
     WHERE markMode IS NULL AND isAutoAbsent = 0 AND status IN ('Absent', 'NotVisited')
       AND deviceMeta LIKE '%weekly_schedule_mark%'"
);
$bulk = $pdo->exec(
    "UPDATE attendanceRecord SET markMode = 'Bulk'
     WHERE markMode IS NULL AND isAutoAbsent = 0 AND status IN ('Absent', 'NotVisited')
       AND deviceMeta LIKE '%mark_missed%'"
);
echo "Filled existing marks: {$single} single, {$bulk} bulk\n";
