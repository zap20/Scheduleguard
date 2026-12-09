<?php

declare(strict_types=1);

/**
 * HR review of Not visited marks.
 *
 * GET  /api/attendance/hr-review.php[?departmentId=]
 *      → { records: [...] } marks waiting for review (status NotVisited, review Pending)
 * POST /api/attendance/hr-review.php  { uids: [...], decision: "Approve"|"Decline", note? }
 *      Approve keeps Not visited (not counted); Decline turns it into Absent.
 * RBAC: HR.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/AttendanceHr.php';

$user = requireRoles(['HR']);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $departmentId = trim((string) ($_GET['departmentId'] ?? ''));
    $records = fetchPendingNotVisited($departmentId !== '' ? $departmentId : null);
    jsonSuccess(['records' => $records, 'count' => count($records)]);
}

if ($method !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$body = requestBody();
$uids = $body['uids'] ?? [];
if (!is_array($uids) || $uids === []) {
    jsonError('Choose at least one mark.', 422);
}
$uids = array_values(array_filter(array_map(static fn ($u): string => trim((string) $u), $uids)));
$decision = (string) ($body['decision'] ?? '');
$note = isset($body['note']) ? (string) $body['note'] : null;

try {
    $result = hrReviewNotVisited($uids, $decision, $note, $user['uid']);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 422);
}

jsonSuccess($result);
