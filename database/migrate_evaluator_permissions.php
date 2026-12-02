<?php

declare(strict_types=1);

/**
 * Student admission type + faculty enrollment evaluator permissions.
 *
 * Usage: php database/migrate_evaluator_permissions.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
    );
    $stmt->execute([':t' => $table, ':c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

if (!columnExists($pdo, 'student', 'admissionType')) {
    $pdo->exec(
        "ALTER TABLE student
         ADD COLUMN admissionType ENUM('New', 'Transferee', 'Shifter') NOT NULL DEFAULT 'New'
           AFTER studentType"
    );
    echo "Added student.admissionType\n";
} else {
    echo "student.admissionType already exists\n";
}

$facultyColumns = [
    'evaluatorCanAddStudent',
    'evaluatorCanEvaluate',
    'evaluatorCanAssignBlock',
    'evaluatorCanAssignIrregular',
];

$previousFacultyColumn = 'employmentType';
foreach ($facultyColumns as $column) {
    if (!columnExists($pdo, 'faculty', $column)) {
        $pdo->exec(
            "ALTER TABLE faculty
             ADD COLUMN {$column} TINYINT(1) NOT NULL DEFAULT 0
             AFTER {$previousFacultyColumn}"
        );
        echo "Added faculty.{$column}\n";
    } else {
        echo "faculty.{$column} already exists\n";
    }
    $previousFacultyColumn = $column;
}

$pdo->exec(
    'CREATE OR REPLACE VIEW userProfile AS
     SELECT
       u.uid,
       du.departmentId,
       u.firstName,
       u.lastName,
       u.email,
       u.schoolId,
       u.role,
       u.phoneNumber,
       u.status,
       f.employmentType,
       f.evaluatorCanAddStudent,
       f.evaluatorCanEvaluate,
       f.evaluatorCanAssignBlock,
       f.evaluatorCanAssignIrregular,
       s.yearLevel,
       s.studentType,
       s.admissionType,
       s.enrollmentEvalStatus,
       s.enrollmentEvalBy,
       s.enrollmentEvalAt,
       s.enrollmentEvalNotes,
       u.passwordHash,
       u.apiToken,
       u.tokenExpiresAt,
       u.createdAt
     FROM `user` u
     LEFT JOIN departmentUser du ON du.userId = u.uid
     LEFT JOIN faculty f ON f.userId = u.uid
     LEFT JOIN student s ON s.userId = u.uid'
);
echo "Refreshed userProfile view\n";
echo "Done.\n";
