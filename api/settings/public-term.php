<?php

declare(strict_types=1);

// The active term label for the sign-in pages, which load before anyone signs in.
// Returns only the label, nothing else about the system.

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/SystemSettings.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$term = currentTermWindow();

jsonSuccess([
    'label' => formatTermLabel((int) $term['academicYear'], (string) $term['semester']),
]);
