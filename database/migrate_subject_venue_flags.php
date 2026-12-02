<?php

declare(strict_types=1);

/**
 * Subject venue flags: gym-only (PE) and optional no-room (OJT).
 * Also allow schedule.roomId to be empty for no-room subjects.
 *
 * Usage: php database/migrate_subject_venue_flags.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function columnExistsVenueMig(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = :table
           AND COLUMN_NAME = :column'
    );
    $stmt->execute([':table' => $table, ':column' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

$alters = [];
if (!columnExistsVenueMig($pdo, 'subject', 'gymOnly')) {
    $alters[] = 'ADD COLUMN gymOnly TINYINT(1) NOT NULL DEFAULT 0 AFTER preferredRoomType';
}
if (!columnExistsVenueMig($pdo, 'subject', 'requiresRoom')) {
    $alters[] = 'ADD COLUMN requiresRoom TINYINT(1) NOT NULL DEFAULT 1 AFTER gymOnly';
}

if ($alters !== []) {
    $pdo->exec('ALTER TABLE subject ' . implode(",\n  ", $alters));
    echo "Added subject.gymOnly / subject.requiresRoom.\n";
} else {
    echo "Subject venue columns already present.\n";
}

$nullable = $pdo->query(
    "SELECT IS_NULLABLE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'schedule'
       AND COLUMN_NAME = 'roomId'
     LIMIT 1"
)->fetchColumn();

if (is_string($nullable) && strtoupper($nullable) !== 'YES') {
    try {
        $pdo->exec('ALTER TABLE schedule DROP FOREIGN KEY fk_schedule_room');
    } catch (Throwable $e) {
        // Already dropped or named differently.
    }

    $pdo->exec(
        'ALTER TABLE schedule
         MODIFY roomId VARCHAR(36) NULL'
    );

    try {
        $pdo->exec(
            'ALTER TABLE schedule
             ADD CONSTRAINT fk_schedule_room
               FOREIGN KEY (roomId) REFERENCES room (uid)
               ON UPDATE CASCADE
               ON DELETE RESTRICT'
        );
    } catch (Throwable $e) {
        // Constraint may already exist after a partial run.
    }

    echo "schedule.roomId is now nullable for OJT / no-room subjects.\n";
} else {
    echo "schedule.roomId is already nullable.\n";
}

echo "Done.\n";
