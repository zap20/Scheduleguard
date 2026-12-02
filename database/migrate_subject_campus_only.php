<?php

declare(strict_types=1);

/**
 * Add subject.campusOnly (campus grounds: GYM / Field / SEAIT only).
 * Usage: php database/migrate_subject_campus_only.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$stmt = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subject' AND COLUMN_NAME = 'campusOnly'"
);
if ((int) $stmt->fetchColumn() === 0) {
    $pdo->exec('ALTER TABLE subject ADD COLUMN campusOnly TINYINT(1) NOT NULL DEFAULT 0 AFTER gymOnly');
    echo "Added subject.campusOnly.\n";
} else {
    echo "subject.campusOnly already present.\n";
}
