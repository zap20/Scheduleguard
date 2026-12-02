<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/SystemSettings.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Dean']);
$body = requestBody();

try {
    $settings = saveSystemSettings($body);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
} catch (RuntimeException $e) {
    jsonError($e->getMessage(), 500);
}

logAudit(
    $user['uid'],
    'UPDATE',
    'systemSetting',
    sprintf(
        'Updated system settings (regular %s–%s, part-time %s–%s, days %s).',
        $settings['regularMinLoad'],
        $settings['regularMaxLoad'],
        $settings['partTimeMinLoad'],
        $settings['partTimeMaxLoad'],
        implode(', ', $settings['allowedDays'])
    ),
    SYSTEM_SETTING_KEY
);

jsonSuccess(['settings' => $settings]);
