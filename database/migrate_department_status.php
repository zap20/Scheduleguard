<?php

declare(strict_types=1);

/**
 * Add department.status (Active / Inactive). Inactive departments are kept with
 * all their records but are left out of department pickers such as the HR
 * attendance cards. Managed on departments.html.
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'department' AND COLUMN_NAME = 'status'"
);
$stmt->execute();
if ((int) $stmt->fetchColumn() === 0) {
    $pdo->exec(
        "ALTER TABLE department
         ADD COLUMN status ENUM('Active','Inactive') NOT NULL DEFAULT 'Active' AFTER name"
    );
    echo "Added department.status (every department starts Active).\n";
} else {
    echo "department.status already present.\n";
}
