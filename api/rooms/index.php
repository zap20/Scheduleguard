<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/Room.php';
require_once dirname(__DIR__, 2) . '/includes/Term.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed.', 405);
}

$user = requireRoles(['Dean', 'ProgramHead', 'HR', 'Checker']);

$roomType = isset($_GET['roomType']) ? trim((string) $_GET['roomType']) : '';
$search = isset($_GET['q']) ? trim((string) $_GET['q']) : '';

if ($roomType !== '' && !in_array(strtoupper($roomType), ROOM_TYPES, true)) {
    jsonError('roomType must be LAB or LECTURE.', 422);
}

$rooms = fetchRooms(
    $roomType !== '' ? strtoupper($roomType) : null,
    $search
);

// ?usage=1 adds this term's booked meetings and hours (total and per day) to each room.
$term = null;
if (($_GET['usage'] ?? '') === '1') {
    $term = currentTermWindow();
    $stmt = db()->prepare(
        'SELECT roomId, LEFT(day, 3) AS dayKey, COUNT(*) AS meetings,
                SUM(TIME_TO_SEC(TIMEDIFF(endTime, startTime))) / 3600 AS hours
         FROM schedule
         WHERE academicYear = :academicYear
           AND semester = :semester
           AND roomId IS NOT NULL
           AND LOWER(status) IN (\'confirmed\', \'conflict\', \'draft\')
         GROUP BY roomId, LEFT(day, 3)'
    );
    $stmt->execute([
        ':academicYear' => $term['academicYear'],
        ':semester' => $term['semester'],
    ]);
    $usage = [];
    foreach ($stmt->fetchAll() as $row) {
        $id = (string) $row['roomId'];
        if (!isset($usage[$id])) {
            $usage[$id] = ['meetings' => 0, 'hours' => 0.0, 'days' => []];
        }
        $hours = round((float) $row['hours'], 1);
        $usage[$id]['meetings'] += (int) $row['meetings'];
        $usage[$id]['hours'] = round($usage[$id]['hours'] + $hours, 1);
        $usage[$id]['days'][ucfirst(strtolower((string) $row['dayKey']))] = $hours;
    }
    // Meetings in every term; a room can only be deleted when this is zero.
    $allTime = [];
    foreach (db()->query('SELECT roomId, COUNT(*) AS c FROM schedule WHERE roomId IS NOT NULL GROUP BY roomId') as $row) {
        $allTime[(string) $row['roomId']] = (int) $row['c'];
    }
    foreach ($rooms as &$room) {
        $room['totalMeetings'] = $allTime[(string) $room['uid']] ?? 0;
        $room['usage'] = $usage[(string) $room['uid']]
            ?? ['meetings' => 0, 'hours' => 0, 'days' => []];
    }
    unset($room);
}

jsonSuccess([
    'term' => $term,
    'rooms' => $rooms,
    'meta' => [
        'roomTypes' => ROOM_TYPES,
    ],
]);
