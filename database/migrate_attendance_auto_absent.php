<?php

declare(strict_types=1);

/**
 * Auto-marked absences.
 *
 * - attendanceRecord.isAutoAbsent = 1 for an Absent row the server created because
 *   the faculty member was scanned in a later class that day while an earlier,
 *   already-ended class of theirs had no scan. A real scan for that class
 *   replaces the auto row.
 *
 * - attendanceRecord.status gains 'NotVisited': the checker did not visit the class.
 *   It counts no minutes and stops the server from auto-marking that class absent.
 *
 * - attendanceRecord.remarks: the checker's reason (required for NotVisited).
 *
 * Safe to run more than once.
 * Usage: php database/migrate_attendance_auto_absent.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$type = $pdo->query(
    "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendanceRecord' AND COLUMN_NAME = 'status'"
)->fetchColumn();
if (is_string($type) && stripos($type, "'NotVisited'") === false) {
    $pdo->exec(
        "ALTER TABLE attendanceRecord
         MODIFY COLUMN status ENUM('Present', 'Late', 'WrongRoom', 'NoSchedule', 'Absent', 'EarlyOut', 'NotVisited') NOT NULL"
    );
    echo "Added 'NotVisited' to attendanceRecord.status
";
} else {
    echo "attendanceRecord.status already has 'NotVisited'
";
}

$stmt = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendanceRecord' AND COLUMN_NAME = 'isAutoAbsent'"
);
if ((int) $stmt->fetchColumn() === 0) {
    $pdo->exec(
        "ALTER TABLE attendanceRecord
         ADD COLUMN isAutoAbsent TINYINT(1) NOT NULL DEFAULT 0 AFTER isOffline"
    );
    echo "Added attendanceRecord.isAutoAbsent\n";
} else {
    echo "attendanceRecord.isAutoAbsent already exists\n";
}

$stmt = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendanceRecord' AND COLUMN_NAME = 'remarks'"
);
if ((int) $stmt->fetchColumn() === 0) {
    $pdo->exec(
        "ALTER TABLE attendanceRecord
         ADD COLUMN remarks VARCHAR(255) NULL AFTER deviceMeta"
    );
    echo "Added attendanceRecord.remarks
";
} else {
    echo "attendanceRecord.remarks already exists
";
}
