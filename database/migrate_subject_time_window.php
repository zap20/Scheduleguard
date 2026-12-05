<?php

declare(strict_types=1);

/**
 * Add subject.timeWindowStart / timeWindowEnd: an optional time range
 * (e.g. PE only 07:00–18:00) that generated and manual schedules must stay inside.
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
foreach ([
    'timeWindowStart' => 'ALTER TABLE subject ADD COLUMN timeWindowStart TIME NULL AFTER requiresRoom',
    'timeWindowEnd' => 'ALTER TABLE subject ADD COLUMN timeWindowEnd TIME NULL AFTER timeWindowStart',
] as $column => $sql) {
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subject' AND COLUMN_NAME = :col"
    );
    $stmt->execute([':col' => $column]);
    if ((int) $stmt->fetchColumn() === 0) {
        $pdo->exec($sql);
        echo "Added subject.$column.\n";
    } else {
        echo "subject.$column already present.\n";
    }
}
