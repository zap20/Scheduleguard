<?php

declare(strict_types=1);

/**
 * Dean system settings: faculty min/max load and allowed schedule weekdays.
 *
 * Usage: php database/migrate_system_settings.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$stmt = $pdo->prepare(
    'SELECT COUNT(*) FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = :table'
);
$stmt->execute([':table' => 'systemSetting']);
$hasTable = ((int) $stmt->fetchColumn()) > 0;

if (!$hasTable) {
    $pdo->exec(
        'CREATE TABLE systemSetting (
           settingKey VARCHAR(64) NOT NULL,
           settingValue TEXT NOT NULL,
           updatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
           PRIMARY KEY (settingKey)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    echo "Created systemSetting.\n";
} else {
    echo "systemSetting already present.\n";
}

require_once dirname(__DIR__) . '/includes/SystemSettings.php';

$existing = $pdo->prepare('SELECT settingValue FROM systemSetting WHERE settingKey = :key LIMIT 1');
$existing->execute([':key' => SYSTEM_SETTING_KEY]);
if ($existing->fetchColumn() === false) {
    $defaults = defaultSystemSettings();
    $insert = $pdo->prepare(
        'INSERT INTO systemSetting (settingKey, settingValue, updatedAt)
         VALUES (:key, :value, NOW())'
    );
    $insert->execute([
        ':key' => SYSTEM_SETTING_KEY,
        ':value' => json_encode($defaults, JSON_UNESCAPED_UNICODE),
    ]);
    echo "Seeded default Dean settings.\n";
} else {
    echo "Dean settings row already present.\n";
}

echo "Done.\n";
