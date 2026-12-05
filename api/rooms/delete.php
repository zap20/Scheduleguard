<?php

declare(strict_types=1);

/**
 * Delete an unused room. Body: { "roomId": "..." }
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/Room.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Dean']);
$body = requestBody();
$roomId = trim((string) ($body['roomId'] ?? ''));
if ($roomId === '') {
    jsonError('roomId is required.', 422);
}

try {
    $room = deleteRoom($roomId);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
}

logAudit(
    $user['uid'],
    'DELETE',
    'room',
    sprintf('Deleted room %s %s.', (string) $room['building'], (string) $room['name']),
    $roomId
);

jsonSuccess(['roomId' => $roomId]);
