<?php

declare(strict_types=1);

/**
 * attendanceRecord.isOffline now means the checker's phone had no connection when
 * the record was saved (the phone sends deviceMeta "offline": true). Before, every
 * phone record was marked offline. Records that don't say so are cleared.
 *
 * Safe to run more than once.
 * Usage: php database/migrate_attendance_offline_flag.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$cleared = $pdo->exec(
    "UPDATE attendanceRecord SET isOffline = 0
     WHERE isOffline = 1
       AND (deviceMeta IS NULL OR deviceMeta NOT LIKE '%\"offline\":true%')"
);
echo "Cleared the offline flag on {$cleared} records that did not come from an offline phone\n";
