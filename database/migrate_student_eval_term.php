<?php

declare(strict_types=1);

/**
 * Add student.enrollmentEvalTerm so an approval only counts for the semester
 * it was given in. Existing approvals are dated from the audit trail.
 * Safe to re-run.
 *
 * Usage: php database/migrate_student_eval_term.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$stmt = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student' AND COLUMN_NAME = 'enrollmentEvalTerm'"
);
if ((int) $stmt->fetchColumn() === 0) {
    $pdo->exec('ALTER TABLE student ADD COLUMN enrollmentEvalTerm VARCHAR(20) NULL AFTER enrollmentEvalAt');
    echo "Added student.enrollmentEvalTerm.\n";
} else {
    echo "student.enrollmentEvalTerm already present.\n";
}

// Audit messages read "... for AY2025-2026 Sem 2 enrollment."; the latest one wins.
$terms = [];
$rows = $pdo->query(
    "SELECT relatedRecordId, message FROM auditLog
     WHERE module = 'student_evaluation' ORDER BY `timestamp` ASC"
);
foreach ($rows as $row) {
    if (preg_match('/for AY(\d{4})-\d{4} (Sem (\d)|Summer)/', (string) $row['message'], $m) === 1) {
        $terms[(string) $row['relatedRecordId']] = $m[1] . '-' . (isset($m[3]) ? $m[3] : 'Summer');
    }
}
$update = $pdo->prepare(
    'UPDATE student SET enrollmentEvalTerm = :term WHERE userId = :uid AND enrollmentEvalTerm IS NULL'
);
$filled = 0;
foreach ($terms as $uid => $term) {
    $update->execute([':term' => $term, ':uid' => $uid]);
    $filled += $update->rowCount();
}
echo "Dated {$filled} existing evaluation(s) from the audit trail.\n";
