<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/Term.php';

const ROOM_TYPE_LAB = 'LAB';
const ROOM_TYPE_LECTURE = 'LECTURE';
const ROOM_TYPES = [ROOM_TYPE_LAB, ROOM_TYPE_LECTURE];

function roomHasAllowOverlapColumn(): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }

    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = :table
           AND COLUMN_NAME = :column'
    );
    $stmt->execute([':table' => 'room', ':column' => 'allowOverlap']);
    $exists = ((int) $stmt->fetchColumn()) > 0;

    return $exists;
}

function roomSelectSql(string $alias = ''): string
{
    $prefix = $alias === '' ? '' : $alias . '.';
    $cols = $prefix . 'uid, ' . $prefix . 'name, ' . $prefix . 'building, '
        . $prefix . 'capacity, ' . $prefix . 'roomType, ' . $prefix . 'createdAt';
    if (roomHasAllowOverlapColumn()) {
        $cols .= ', ' . $prefix . 'allowOverlap';
    }

    return $cols;
}

function roomFlagEnabled(mixed $value, bool $default = false): bool
{
    if ($value === null || $value === '') {
        return $default;
    }
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return ((int) $value) === 1;
    }
    $v = strtolower(trim((string) $value));
    if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
        return true;
    }
    if (in_array($v, ['0', 'false', 'no', 'off'], true)) {
        return false;
    }

    return $default;
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function mapRoomRow(array $row): array
{
    $building = (string) $row['building'];
    $name = (string) $row['name'];
    $type = strtoupper((string) ($row['roomType'] ?? ROOM_TYPE_LECTURE));
    if (!in_array($type, ROOM_TYPES, true)) {
        $type = ROOM_TYPE_LECTURE;
    }

    $allowOverlap = array_key_exists('allowOverlap', $row)
        ? roomFlagEnabled($row['allowOverlap'], false)
        : roomLabelAllowsScheduleOverlap($building, $name);

    return [
        'uid' => (string) $row['uid'],
        'name' => $name,
        'building' => $building,
        'capacity' => (int) $row['capacity'],
        'roomType' => $type,
        'allowOverlap' => $allowOverlap,
        'label' => $building . ' / ' . $name,
        'labelWithType' => $building . ' / ' . $name . ' (' . $type . ')',
        'createdAt' => (string) ($row['createdAt'] ?? ''),
    ];
}

/**
 * @return list<array<string,mixed>>
 */
function fetchRooms(?string $roomType = null, string $search = ''): array
{
    $sql = 'SELECT ' . roomSelectSql() . ' FROM room WHERE 1 = 1';
    $params = [];
    if ($roomType !== null && $roomType !== '') {
        $sql .= ' AND roomType = :roomType';
        $params[':roomType'] = strtoupper($roomType);
    }
    if ($search !== '') {
        $sql .= ' AND (name LIKE :qName OR building LIKE :qBuilding)';
        $params[':qName'] = '%' . $search . '%';
        $params[':qBuilding'] = '%' . $search . '%';
    }
    $sql .= ' ORDER BY roomType ASC, building ASC, name ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return array_map('mapRoomRow', $stmt->fetchAll());
}

/**
 * Rooms used by a department's current-term schedules (subject owner or serving dept).
 *
 * @return list<array<string,mixed>>
 */
function fetchRoomsForDepartment(
    ?string $departmentId,
    ?string $roomType = null,
    string $search = ''
): array {
    if ($departmentId === null || $departmentId === '') {
        return fetchRooms($roomType, $search);
    }

    $term = currentTermWindow();
    $sql = 'SELECT DISTINCT ' . roomSelectSql('r') . '
            FROM room r
            INNER JOIN schedule s ON s.roomId = r.uid
            INNER JOIN subject sub ON sub.uid = s.subjectId
            WHERE LOWER(s.status) IN (\'draft\', \'confirmed\', \'conflict\')
              AND s.academicYear = :academicYear
              AND s.semester = :semester
              AND (
                  sub.departmentId = :departmentId
                  OR sub.servingDepartmentId = :departmentIdServe
              )';
    $params = [
        ':academicYear' => $term['academicYear'],
        ':semester' => $term['semester'],
        ':departmentId' => $departmentId,
        ':departmentIdServe' => $departmentId,
    ];

    if ($roomType !== null && $roomType !== '') {
        $sql .= ' AND r.roomType = :roomType';
        $params[':roomType'] = strtoupper($roomType);
    }
    if ($search !== '') {
        $sql .= ' AND (r.name LIKE :qName OR r.building LIKE :qBuilding)';
        $params[':qName'] = '%' . $search . '%';
        $params[':qBuilding'] = '%' . $search . '%';
    }

    $sql .= ' ORDER BY r.roomType ASC, r.building ASC, r.name ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    return array_map('mapRoomRow', $stmt->fetchAll());
}

function fetchRoomById(string $roomId): ?array
{
    $stmt = db()->prepare(
        'SELECT ' . roomSelectSql() . '
         FROM room WHERE uid = :uid LIMIT 1'
    );
    $stmt->execute([':uid' => $roomId]);
    $row = $stmt->fetch();
    return $row ? mapRoomRow($row) : null;
}

/**
 * @param array<string,mixed> $input
 * @return array{name:string,building:string,capacity:int,roomType:string}
 */
function validateRoomInput(array $input): array
{
    $name = trim((string) ($input['name'] ?? ''));
    $building = trim((string) ($input['building'] ?? ''));
    $capacity = (int) ($input['capacity'] ?? 0);
    $roomType = strtoupper(trim((string) ($input['roomType'] ?? ROOM_TYPE_LECTURE)));

    $missing = [];
    if ($name === '') {
        $missing[] = 'name';
    }
    if ($building === '') {
        $missing[] = 'building';
    }
    if ($missing !== []) {
        throw new InvalidArgumentException('Missing required fields: ' . implode(', ', $missing));
    }
    if (strlen($name) > 100) {
        throw new InvalidArgumentException('name must be 100 characters or fewer.');
    }
    if (strlen($building) > 100) {
        throw new InvalidArgumentException('building must be 100 characters or fewer.');
    }
    if ($capacity < 1 || $capacity > 5000) {
        throw new InvalidArgumentException('capacity must be between 1 and 5000.');
    }
    if (!in_array($roomType, ROOM_TYPES, true)) {
        throw new InvalidArgumentException('roomType must be LAB or LECTURE.');
    }

    return [
        'name' => $name,
        'building' => $building,
        'capacity' => $capacity,
        'roomType' => $roomType,
    ];
}

function assertRoomNameAvailable(string $building, string $name, ?string $excludeUid = null): void
{
    $sql = 'SELECT uid FROM room WHERE building = :building AND name = :name';
    $params = [':building' => $building, ':name' => $name];
    if ($excludeUid) {
        $sql .= ' AND uid <> :uid';
        $params[':uid'] = $excludeUid;
    }
    $sql .= ' LIMIT 1';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    if ($stmt->fetchColumn()) {
        throw new InvalidArgumentException('A room with this building and name already exists.');
    }
}

/**
 * @param array<string,mixed> $input
 * @return array<string,mixed>
 */
function createRoom(array $input): array
{
    $data = validateRoomInput($input);
    assertRoomNameAvailable($data['building'], $data['name']);
    $allowOverlap = array_key_exists('allowOverlap', $input)
        ? roomFlagEnabled($input['allowOverlap'], false)
        : roomLabelAllowsScheduleOverlap($data['building'], $data['name']);

    $uid = generateUid();
    if (roomHasAllowOverlapColumn()) {
        $stmt = db()->prepare(
            'INSERT INTO room (uid, name, building, capacity, roomType, allowOverlap, createdAt)
             VALUES (:uid, :name, :building, :capacity, :roomType, :allowOverlap, NOW())'
        );
        $stmt->execute([
            ':uid' => $uid,
            ':name' => $data['name'],
            ':building' => $data['building'],
            ':capacity' => $data['capacity'],
            ':roomType' => $data['roomType'],
            ':allowOverlap' => $allowOverlap ? 1 : 0,
        ]);
    } else {
        $stmt = db()->prepare(
            'INSERT INTO room (uid, name, building, capacity, roomType, createdAt)
             VALUES (:uid, :name, :building, :capacity, :roomType, NOW())'
        );
        $stmt->execute([
            ':uid' => $uid,
            ':name' => $data['name'],
            ':building' => $data['building'],
            ':capacity' => $data['capacity'],
            ':roomType' => $data['roomType'],
        ]);
    }

    $room = fetchRoomById($uid);
    if ($room === null) {
        throw new RuntimeException('Failed to load created room.');
    }
    return $room;
}

/**
 * @param array<string,mixed> $input
 * @return array<string,mixed>
 */
function updateRoom(string $roomId, array $input): array
{
    $existing = fetchRoomById($roomId);
    if ($existing === null) {
        throw new InvalidArgumentException('Room not found.');
    }

    $merged = [
        'name' => array_key_exists('name', $input) ? $input['name'] : $existing['name'],
        'building' => array_key_exists('building', $input) ? $input['building'] : $existing['building'],
        'capacity' => array_key_exists('capacity', $input) ? $input['capacity'] : $existing['capacity'],
        'roomType' => array_key_exists('roomType', $input) ? $input['roomType'] : $existing['roomType'],
    ];
    $data = validateRoomInput($merged);
    assertRoomNameAvailable($data['building'], $data['name'], $roomId);
    $allowOverlap = array_key_exists('allowOverlap', $input)
        ? roomFlagEnabled($input['allowOverlap'], false)
        : (bool) ($existing['allowOverlap'] ?? false);

    if (roomHasAllowOverlapColumn()) {
        $stmt = db()->prepare(
            'UPDATE room
             SET name = :name,
                 building = :building,
                 capacity = :capacity,
                 roomType = :roomType,
                 allowOverlap = :allowOverlap
             WHERE uid = :uid'
        );
        $stmt->execute([
            ':name' => $data['name'],
            ':building' => $data['building'],
            ':capacity' => $data['capacity'],
            ':roomType' => $data['roomType'],
            ':allowOverlap' => $allowOverlap ? 1 : 0,
            ':uid' => $roomId,
        ]);
    } else {
        $stmt = db()->prepare(
            'UPDATE room
             SET name = :name,
                 building = :building,
                 capacity = :capacity,
                 roomType = :roomType
             WHERE uid = :uid'
        );
        $stmt->execute([
            ':name' => $data['name'],
            ':building' => $data['building'],
            ':capacity' => $data['capacity'],
            ':roomType' => $data['roomType'],
            ':uid' => $roomId,
        ]);
    }

    $room = fetchRoomById($roomId);
    if ($room === null) {
        throw new RuntimeException('Failed to load updated room.');
    }
    return $room;
}

function inferRoomTypeFromLabel(string $label): string
{
    $upper = strtoupper(trim($label));
    // Computer labs only. MST/JST stay lecture even when the name contains "LAB"
    // (e.g. "MST 2ND FLOOR HRM LAB" is still an MST lecture hall).
    if (isComputerLabRoomLabel($label)) {
        return ROOM_TYPE_LAB;
    }
    if (preg_match('/^(MST|JST|GYM)\b/', $upper) === 1) {
        return ROOM_TYPE_LECTURE;
    }
    return ROOM_TYPE_LECTURE;
}

/**
 * CL, NETLAB, and SH Lab are computer labs (same family for import placement).
 */
function isComputerLabRoomLabel(string $label): bool
{
    $upper = strtoupper(trim(preg_replace('/[\s\/]+/', ' ', $label) ?? $label));
    $compact = preg_replace('/\s+/', '', $upper) ?? $upper;
    if ($upper === '') {
        return false;
    }
    if (str_contains($compact, 'NETLAB')) {
        return true;
    }
    if (preg_match('/\bSH\s*LAB\b/', $upper) === 1 || str_starts_with($compact, 'SHLAB')) {
        return true;
    }
    if (preg_match('/^(CL)\b/', $upper) === 1 || preg_match('/\bCL\s*\d/', $upper) === 1) {
        return true;
    }

    return false;
}

/**
 * Excel-style room text: "CL 01", "MST 301", "GYM".
 */
function formatRoomDisplayLabel(?string $building, ?string $name, ?string $fallback = null): string
{
    $building = trim((string) $building);
    $name = trim((string) $name);
    $fallback = trim((string) $fallback);

    if (preg_match('/^(CL|MST|JST)$/i', $building) === 1 && $name !== '') {
        return strtoupper($building) . ' ' . $name;
    }
    if (preg_match('/^SH$/i', $building) === 1 && preg_match('/^LAB\b/i', $name) === 1) {
        return 'SH ' . strtoupper($name);
    }
    if (isComputerLabRoomLabel(trim($building . ' ' . $name)) && $name !== '') {
        if (preg_match('/^SH\s*LAB/i', $name) === 1) {
            return strtoupper($name);
        }
    }
    if (preg_match('/^(GYM|FIELD|SEAIT)\d*$/i', $name) === 1) {
        return strtoupper($name);
    }
    if (preg_match('/^(GYM|FIELD|SEAIT)\d*$/i', $building) === 1
        && ($name === '' || strcasecmp($name, $building) === 0)
    ) {
        return strtoupper($building);
    }
    if ($building !== '' && $name !== '') {
        if (strcasecmp($building, $name) === 0) {
            return $name;
        }
        return $building . ' / ' . $name;
    }
    if ($name !== '') {
        return $name;
    }
    if ($building !== '') {
        return $building;
    }
    return $fallback !== '' ? $fallback : '';
}

function formatScheduleRoomOrNone(?string $building, ?string $name, ?string $roomId = null): string
{
    if ($roomId !== null && trim($roomId) === '') {
        return '';
    }
    $label = formatRoomDisplayLabel($building, $name);
    return $label;
}

/**
 * GYM-only venue (not Field / SEAIT).
 */
function isGymRoomLabel(string $building, string $name): bool
{
    foreach ([$building, $name] as $part) {
        $compact = strtoupper(trim(preg_replace('/\s+/', '', (string) $part) ?? ''));
        if ($compact !== '' && preg_match('/^GYM\d*$/', $compact) === 1) {
            return true;
        }
    }

    return false;
}

function roomIsGymVenue(?array $room): bool
{
    if ($room === null) {
        return false;
    }

    return isGymRoomLabel(
        (string) ($room['building'] ?? ''),
        (string) ($room['name'] ?? '')
    );
}

/**
 * Building "Campus" (GYM, Field, SEAIT, open campus) — on campus, not MST/CL.
 */
function isCampusBuildingName(string $building): bool
{
    return strcasecmp(trim($building), 'Campus') === 0;
}

function isCampusVenueLabel(string $building, string $name): bool
{
    if (isCampusBuildingName($building)) {
        return true;
    }
    foreach ([$building, $name] as $part) {
        $compact = strtoupper(trim(preg_replace('/\s+/', '', (string) $part) ?? ''));
        if ($compact !== '' && preg_match('/^(GYM|FIELD|SEAIT)\d*$/', $compact) === 1) {
            return true;
        }
    }

    return false;
}

function roomIsCampusVenue(?array $room): bool
{
    if ($room === null) {
        return false;
    }

    return isCampusVenueLabel(
        (string) ($room['building'] ?? ''),
        (string) ($room['name'] ?? '')
    );
}

/**
 * Venue family used when generating schedules: LAB, MST, JST, GYM, LECTURE.
 *
 * @param array<string,mixed> $room
 */
function roomBuildingFamily(array $room): string
{
    if (roomIsGymVenue($room)) {
        return 'GYM';
    }
    if (roomIsCampusVenue($room)) {
        return 'CAMPUS';
    }

    $building = strtoupper(trim((string) ($room['building'] ?? '')));
    $name = strtoupper(trim((string) ($room['name'] ?? '')));
    $label = trim($building . ' ' . $name);

    if (preg_match('/^(MST)\b/', $building) === 1 || preg_match('/^(MST)\b/', $label) === 1) {
        return 'MST';
    }
    if (preg_match('/^(JST)\b/', $building) === 1 || preg_match('/^(JST)\b/', $label) === 1) {
        return 'JST';
    }

    $type = strtoupper((string) ($room['roomType'] ?? ROOM_TYPE_LECTURE));
    if ($type === ROOM_TYPE_LAB || isComputerLabRoomLabel($label) || preg_match('/\bLAB\b/', $label) === 1) {
        return 'LAB';
    }

    return 'LECTURE';
}

function roomIsLabVenue(array $room): bool
{
    return roomBuildingFamily($room) === 'LAB';
}

function roomIsLectureVenue(array $room): bool
{
    return in_array(roomBuildingFamily($room), ['MST', 'JST', 'LECTURE'], true);
}

/**
 * @return list<array<string,mixed>>
 */
function fetchGymRooms(): array
{
    return array_values(array_filter(
        fetchRooms(),
        static fn(array $room): bool => roomIsGymVenue($room) || roomIsCampusVenue($room)
    ));
}

/**
 * All current-term meetings in GYM venues (GYM, GYM2, …).
 *
 * @return list<array<string,mixed>>
 */
function fetchGymSchedulesForTerm(
    ?int $academicYear = null,
    ?string $semester = null,
    ?string $departmentId = null
): array {
    $term = currentTermWindow();
    $academicYear = $academicYear ?? (int) $term['academicYear'];
    $semester = $semester ?? (string) $term['semester'];

    $gymRooms = fetchGymRooms();
    if ($gymRooms === []) {
        return [];
    }

    $roomIds = array_map(static fn(array $room): string => (string) $room['uid'], $gymRooms);
    $placeholders = implode(',', array_fill(0, count($roomIds), '?'));

    require_once __DIR__ . '/Schedule.php';

    $sql = scheduleSelectSql() . "
        WHERE s.academicYear = ?
          AND s.semester = ?
          AND s.roomId IN ($placeholders)
          AND LOWER(s.status) IN ('draft', 'confirmed', 'conflict')";
    $params = [$academicYear, $semester, ...$roomIds];

    if ($departmentId !== null && $departmentId !== '') {
        $sql .= ' AND s.departmentId = ?';
        $params[] = $departmentId;
    }

    $sql .= " ORDER BY FIELD(s.day, 'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'),
              s.startTime ASC, sub.code ASC";

    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    return array_map('mapScheduleRow', $stmt->fetchAll());
}

/**
 * GYM / Field / SEAIT (GYM9, Field2, …) may host overlapping PE/NSTP classes.
 */
function roomLabelAllowsScheduleOverlap(string $building, string $name, string $label = ''): bool
{
    $parts = [$building, $name, $label];
    foreach ($parts as $part) {
        $compact = strtoupper(trim(preg_replace('/\s+/', '', (string) $part) ?? ''));
        if ($compact !== '' && preg_match('/^(GYM|FIELD|SEAIT)\d*$/', $compact) === 1) {
            return true;
        }
        if ($compact !== '' && preg_match('/(?:^|[^A-Z])((?:GYM|FIELD|SEAIT)\d*)$/', $compact, $m) === 1) {
            return true;
        }
    }

    return isCampusBuildingName($building);
}

function roomAllowsScheduleOverlap(?array $room): bool
{
    if ($room === null) {
        return false;
    }

    if (array_key_exists('allowOverlap', $room)) {
        return roomFlagEnabled($room['allowOverlap'], false);
    }

    return roomLabelAllowsScheduleOverlap(
        (string) ($room['building'] ?? ''),
        (string) ($room['name'] ?? ''),
        (string) ($room['label'] ?? '')
    );
}

function roomIdAllowsScheduleOverlap(string $roomId): bool
{
    $roomId = trim($roomId);
    if ($roomId === '') {
        return false;
    }
    static $cache = [];
    if (array_key_exists($roomId, $cache)) {
        return $cache[$roomId];
    }
    $cache[$roomId] = roomAllowsScheduleOverlap(fetchRoomById($roomId));

    return $cache[$roomId];
}

/**
 * Delete a room that no schedule row (any term) points to.
 *
 * @return array<string,mixed> the deleted room
 */
function deleteRoom(string $roomId): array
{
    $room = fetchRoomById(trim($roomId));
    if ($room === null) {
        throw new InvalidArgumentException('Room not found.');
    }
    $stmt = db()->prepare('SELECT COUNT(*) FROM schedule WHERE roomId = :uid');
    $stmt->execute([':uid' => $room['uid']]);
    $meetings = (int) $stmt->fetchColumn();
    if ($meetings > 0) {
        throw new InvalidArgumentException(sprintf(
            'This room still has %d scheduled meeting(s) across all terms. Remove or move them first.',
            $meetings
        ));
    }
    db()->prepare('DELETE FROM room WHERE uid = :uid')->execute([':uid' => $room['uid']]);
    return $room;
}
