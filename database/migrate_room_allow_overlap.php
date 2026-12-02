<?php

declare(strict_types=1);

/**
 * Per-room overlap flag for shared venues (GYM, Field, SEAIT, Campus).
 *
 * Usage: php database/migrate_room_allow_overlap.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$stmt = $pdo->prepare(
    'SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = :table
       AND COLUMN_NAME = :column'
);
$stmt->execute([':table' => 'room', ':column' => 'allowOverlap']);
$hasColumn = ((int) $stmt->fetchColumn()) > 0;

if (!$hasColumn) {
    $pdo->exec(
        'ALTER TABLE room
         ADD COLUMN allowOverlap TINYINT(1) NOT NULL DEFAULT 0 AFTER roomType'
    );
    echo "Added room.allowOverlap.\n";
} else {
    echo "room.allowOverlap already present.\n";
}

require_once dirname(__DIR__) . '/includes/Room.php';

$updated = 0;
foreach (fetchRooms() as $room) {
    $shouldAllow = roomLabelAllowsScheduleOverlap(
        (string) ($room['building'] ?? ''),
        (string) ($room['name'] ?? ''),
        (string) ($room['label'] ?? '')
    );
    if (!$shouldAllow || !empty($room['allowOverlap'])) {
        continue;
    }
    $stmt = $pdo->prepare('UPDATE room SET allowOverlap = 1 WHERE uid = :uid');
    $stmt->execute([':uid' => $room['uid']]);
    $updated++;
}

echo "Enabled overlap on {$updated} existing GYM / Field / SEAIT / Campus room(s).\n";
echo "Done.\n";
