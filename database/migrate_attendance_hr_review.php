<?php

declare(strict_types=1);

/**
 * HR review of attendance.
 *
 * - attendanceRecord.status gains 'Excused': HR excused an absence (valid reason,
 *   e.g. an urgent meeting). Not counted as absent.
 * - Not visited review: reviewStatus Pending / Approved / Declined, plus who, when
 *   and an optional note. Approved stays Not visited (not counted); Declined
 *   becomes Absent.
 * - HR edits: originalStatus (the status before the first HR change), editedBy,
 *   editedAt, editReason on the record, and every change in attendanceEdit.
 * - facultyLeave: a faculty member's leave from one date to another. Absences and
 *   Not visited marks on those days count as On leave.
 *
 * Safe to run more than once.
 * Usage: php database/migrate_attendance_hr_review.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function hrReviewColumnExists(PDO $pdo, string $column): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendanceRecord' AND COLUMN_NAME = :c"
    );
    $stmt->execute([':c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

$type = $pdo->query(
    "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendanceRecord' AND COLUMN_NAME = 'status'"
)->fetchColumn();
if (is_string($type) && stripos($type, "'Excused'") === false) {
    $pdo->exec(
        "ALTER TABLE attendanceRecord
         MODIFY COLUMN status ENUM('Present', 'Late', 'WrongRoom', 'NoSchedule', 'Absent', 'EarlyOut', 'NotVisited', 'Excused') NOT NULL"
    );
    echo "Added 'Excused' to attendanceRecord.status\n";
}

$columns = [
    'reviewStatus' => "ENUM('Pending', 'Approved', 'Declined') NULL AFTER markBatchId",
    'reviewedBy' => 'VARCHAR(36) NULL AFTER reviewStatus',
    'reviewedAt' => 'DATETIME NULL AFTER reviewedBy',
    'reviewNote' => 'VARCHAR(255) NULL AFTER reviewedAt',
    'originalStatus' => 'VARCHAR(20) NULL AFTER reviewNote',
    'editedBy' => 'VARCHAR(36) NULL AFTER originalStatus',
    'editedAt' => 'DATETIME NULL AFTER editedBy',
    'editReason' => 'VARCHAR(255) NULL AFTER editedAt',
];
foreach ($columns as $name => $definition) {
    if (!hrReviewColumnExists($pdo, $name)) {
        $pdo->exec("ALTER TABLE attendanceRecord ADD COLUMN {$name} {$definition}");
        echo "Added attendanceRecord.{$name}\n";
    }
}
$hasIndex = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendanceRecord' AND INDEX_NAME = 'idx_attendance_review'"
)->fetchColumn();
if ($hasIndex === 0) {
    $pdo->exec('CREATE INDEX idx_attendance_review ON attendanceRecord (reviewStatus)');
    echo "Added index idx_attendance_review
";
}

// Not visited marks already sent wait for HR.
$pending = $pdo->exec(
    "UPDATE attendanceRecord SET reviewStatus = 'Pending'
     WHERE status = 'NotVisited' AND reviewStatus IS NULL"
);
echo "Not visited marks waiting for HR review: {$pending}
";

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS attendanceEdit (
       uid VARCHAR(36) NOT NULL,
       attendanceId VARCHAR(36) NOT NULL,
       action ENUM('Edit', 'Approve', 'Decline') NOT NULL,
       oldStatus VARCHAR(20) NOT NULL,
       newStatus VARCHAR(20) NOT NULL,
       reason VARCHAR(255) NULL,
       editedBy VARCHAR(36) NOT NULL,
       editedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
       PRIMARY KEY (uid),
       KEY idx_attendance_edit_record (attendanceId),
       CONSTRAINT fk_attendance_edit_record
         FOREIGN KEY (attendanceId) REFERENCES attendanceRecord (uid)
         ON UPDATE CASCADE ON DELETE CASCADE,
       CONSTRAINT fk_attendance_edit_user
         FOREIGN KEY (editedBy) REFERENCES `user` (uid)
         ON UPDATE CASCADE ON DELETE RESTRICT
     ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
echo "attendanceEdit table ready
";

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS facultyLeave (
       uid VARCHAR(36) NOT NULL,
       facultyId VARCHAR(36) NOT NULL,
       dateFrom DATE NOT NULL,
       dateTo DATE NOT NULL,
       leaveType ENUM('Sick', 'Vacation', 'OfficialBusiness', 'Emergency', 'Other') NOT NULL,
       note VARCHAR(255) NULL,
       createdBy VARCHAR(36) NOT NULL,
       createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
       PRIMARY KEY (uid),
       KEY idx_faculty_leave_dates (facultyId, dateFrom, dateTo),
       CONSTRAINT fk_faculty_leave_faculty
         FOREIGN KEY (facultyId) REFERENCES `user` (uid)
         ON UPDATE CASCADE ON DELETE CASCADE,
       CONSTRAINT fk_faculty_leave_creator
         FOREIGN KEY (createdBy) REFERENCES `user` (uid)
         ON UPDATE CASCADE ON DELETE RESTRICT
     ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
echo "facultyLeave table ready
";
