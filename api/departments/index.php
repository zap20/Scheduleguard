<?php

declare(strict_types=1);

/**
 * Department list for attendance filter dropdowns.
 * RBAC: HR, Dean (and ProgramHead for future schedule tools).
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

requireRoles(['HR', 'Dean', 'ProgramHead', 'Checker']);

// ?active=1 → only Active departments (Manage departments can switch one off).
$activeOnly = ($_GET['active'] ?? '') === '1';
$stmt = db()->query(
    'SELECT uid, name, status
     FROM department'
    . ($activeOnly ? " WHERE status = 'Active'" : '')
    . ' ORDER BY name ASC'
);

jsonSuccess([
    'departments' => $stmt->fetchAll(),
]);
