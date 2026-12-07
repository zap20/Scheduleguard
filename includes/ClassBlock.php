<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/Term.php';
require_once __DIR__ . '/Subject.php';
require_once __DIR__ . '/Blocking.php';
require_once __DIR__ . '/Enrollment.php';
require_once __DIR__ . '/StudentEvaluation.php';

const CLASS_BLOCK_STATUS_OPEN = 'Open';
const CLASS_BLOCK_STATUS_CLOSED = 'Closed';
const CLASS_BLOCK_MEMBER_ASSIGNED = 'assigned';
const CLASS_BLOCK_MEMBER_DISTRIBUTED = 'distributed';

/** Target class size; cards turn orange above this count. */
const CLASS_BLOCK_SOFT_CAPACITY = 40;

/** Hard maximum students per class block. */
const CLASS_BLOCK_MAX_CAPACITY = 50;

function classBlockCapacityStatus(int $memberCount): string
{
    if ($memberCount >= CLASS_BLOCK_MAX_CAPACITY) {
        return 'max';
    }
    if ($memberCount > CLASS_BLOCK_SOFT_CAPACITY) {
        return 'over';
    }

    return 'ok';
}

function countClassBlockMembers(string $classBlockId): int
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM classBlockMember WHERE classBlockId = :classBlockId'
    );
    $stmt->execute([':classBlockId' => $classBlockId]);

    return (int) $stmt->fetchColumn();
}

/**
 * Students assigned to the block or enrolled in any of its schedule meetings.
 */
function countClassBlockPopulation(string $classBlockId): int
{
    $stmt = db()->prepare(
        'SELECT COUNT(DISTINCT src.studentId)
         FROM (
            SELECT m.studentId
            FROM classBlockMember m
            WHERE m.classBlockId = :classBlockId
            UNION
            SELECT e.studentId
            FROM enrollment e
            INNER JOIN schedule s ON s.uid = e.scheduleId
            WHERE s.classBlockId = :classBlockIdJoin
              AND LOWER(e.status) IN (\'assigned\', \'distributed\')
         ) src'
    );
    $stmt->execute([
        ':classBlockId' => $classBlockId,
        ':classBlockIdJoin' => $classBlockId,
    ]);

    return (int) $stmt->fetchColumn();
}

function assertClassBlockHasCapacity(string $classBlockId): void
{
    $count = countClassBlockMembers($classBlockId);
    if ($count >= CLASS_BLOCK_MAX_CAPACITY) {
        throw new InvalidArgumentException(
            sprintf('Class block is full (%d/%d students).', $count, CLASS_BLOCK_MAX_CAPACITY)
        );
    }
}

/**
 * Token after "Block" in names like "BSIT 1 Block 1B32A" → "1B32A".
 */
function classBlockLabelToken(string $name): string
{
    $name = trim($name);
    if (preg_match('/\bBlock\s+(\S+)\s*$/i', $name, $m) === 1) {
        return strtoupper(trim($m[1]));
    }

    return strtoupper($name);
}

/**
 * Name suffix is not used for SDA. SDA preferred = the block has meetings and none on Saturday.
 */
function isSdaClassBlockName(string $name): bool
{
    unset($name);

    return false;
}

/**
 * Blocks with a weekly grid and no Saturday meetings are preferred for SDA students.
 */
function classBlockIsSdaPreferred(int $scheduleCount, int $saturdayCount): bool
{
    return $scheduleCount > 0 && $saturdayCount <= 0;
}

/**
 * Visible sequence: 30A → 30, 1B32A → 32, Block 34 → 34.
 * Encoded import IDs (30A → 3001) are ignored when a name is present.
 */
function classBlockSequenceNumber(string $name, ?int $blockNumber = null): int
{
    $token = classBlockLabelToken($name);
    if ($token !== '' && preg_match('/(\d+)[A-Z]?$/i', $token, $m) === 1) {
        return max(1, (int) $m[1]);
    }
    if ($blockNumber !== null && $blockNumber > 0 && $blockNumber < 1000) {
        return $blockNumber;
    }

    return $blockNumber !== null && $blockNumber > 0 ? $blockNumber : 1;
}

/**
 * Course/year prefix: "BSIT 1 Block 1B32A" → "BSIT 1".
 */
function classBlockCoursePrefixFromName(string $name, string $yearLevelFallback = ''): string
{
    $name = trim($name);
    if (preg_match('/^(.*)\s+Block\s+\S+$/i', $name, $m) === 1) {
        $prefix = trim($m[1]);
        if ($prefix !== '') {
            return $prefix;
        }
    }

    return $yearLevelFallback !== '' ? $yearLevelFallback : $name;
}

function formatClassBlockDisplayName(string $prefix, int $sequence, bool $sda = false): string
{
    $prefix = trim($prefix);
    if ($prefix === '') {
        $prefix = 'Block';
    }

    return $prefix . ' Block ' . $sequence . ($sda ? 'A' : '');
}

/**
 * Reuse the course label already used on this year/term (e.g. "BSIT 1").
 */
function classBlockNamePrefixForSlot(
    string $departmentId,
    string $yearLevel,
    int $academicYear,
    string $semester
): string {
    $stmt = db()->prepare(
        'SELECT name FROM classBlock
         WHERE departmentId = :departmentId
           AND yearLevel = :yearLevel
           AND academicYear = :academicYear
           AND semester = :semester
         ORDER BY createdAt DESC, blockNumber DESC'
    );
    $stmt->execute([
        ':departmentId' => $departmentId,
        ':yearLevel' => $yearLevel,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
    ]);
    foreach ($stmt->fetchAll() as $row) {
        $prefix = classBlockCoursePrefixFromName((string) ($row['name'] ?? ''), '');
        if ($prefix !== '' && !preg_match('/^\d+(st|nd|rd|th)\s+Year$/i', $prefix)) {
            return $prefix;
        }
        if ($prefix !== '') {
            return $prefix;
        }
    }

    return $yearLevel;
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function mapClassBlockRow(array $row): array
{
    return [
        'uid' => (string) $row['uid'],
        'departmentId' => (string) $row['departmentId'],
        'departmentName' => (string) ($row['departmentName'] ?? ''),
        'yearLevel' => (string) $row['yearLevel'],
        'blockNumber' => (int) $row['blockNumber'],
        'name' => (string) $row['name'],
        'academicYear' => (int) $row['academicYear'],
        'semester' => (string) $row['semester'],
        'studentType' => (string) ($row['studentType'] ?? ''),
        'createdBy' => (string) $row['createdBy'],
        'createdByName' => trim(
            (string) ($row['creatorFirstName'] ?? '') . ' ' . (string) ($row['creatorLastName'] ?? '')
        ),
        'status' => (string) $row['status'],
        'memberCount' => isset($row['memberCount']) ? (int) $row['memberCount'] : 0,
        'populationCount' => isset($row['memberCount']) ? (int) $row['memberCount'] : 0,
        'capacitySoft' => CLASS_BLOCK_SOFT_CAPACITY,
        'capacityMax' => CLASS_BLOCK_MAX_CAPACITY,
        'capacityStatus' => classBlockCapacityStatus(
            isset($row['memberCount']) ? (int) $row['memberCount'] : 0
        ),
        'scheduleCount' => isset($row['scheduleCount']) ? (int) $row['scheduleCount'] : 0,
        'totalMinutes' => isset($row['totalMinutes']) ? (int) $row['totalMinutes'] : 0,
        'totalHours' => round((isset($row['totalMinutes']) ? (int) $row['totalMinutes'] : 0) / 60, 1),
        'createdAt' => (string) $row['createdAt'],
        'termLabel' => formatTermLabel((int) $row['academicYear'], (string) $row['semester']),
        'label' => (string) $row['name'],
        'isSda' => classBlockIsSdaPreferred(
            isset($row['scheduleCount']) ? (int) $row['scheduleCount'] : 0,
            isset($row['saturdayCount']) ? (int) $row['saturdayCount'] : 0
        ),
        'hasSaturday' => (isset($row['saturdayCount']) ? (int) $row['saturdayCount'] : 0) > 0,
        'blockLabel' => classBlockLabelToken((string) $row['name']),
        'sequenceNumber' => classBlockSequenceNumber(
            (string) $row['name'],
            isset($row['blockNumber']) ? (int) $row['blockNumber'] : null
        ),
    ];
}

function classBlockSelectSql(): string
{
    return 'SELECT
                cb.uid,
                cb.departmentId,
                cb.yearLevel,
                cb.blockNumber,
                cb.name,
                cb.academicYear,
                cb.semester,
                cb.studentType,
                cb.createdBy,
                cb.status,
                cb.createdAt,
                d.name AS departmentName,
                u.firstName AS creatorFirstName,
                u.lastName AS creatorLastName,
                (
                    (SELECT COUNT(*) FROM classBlockMember m WHERE m.classBlockId = cb.uid)
                    +
                    (SELECT COUNT(DISTINCT e.studentId)
                     FROM enrollment e
                     INNER JOIN schedule s ON s.uid = e.scheduleId
                     WHERE s.classBlockId = cb.uid
                       AND LOWER(e.status) IN (\'assigned\', \'distributed\')
                       AND NOT EXISTS (
                            SELECT 1 FROM classBlockMember m2
                            WHERE m2.classBlockId = cb.uid AND m2.studentId = e.studentId
                       )
                    )
                ) AS memberCount,
                (SELECT COUNT(*) FROM schedule s WHERE s.classBlockId = cb.uid) AS scheduleCount,
                (SELECT COUNT(*) FROM schedule s
                 WHERE s.classBlockId = cb.uid AND LOWER(s.day) = \'saturday\') AS saturdayCount,
                (SELECT COALESCE(SUM(GREATEST(0, TIMESTAMPDIFF(MINUTE, s.startTime, s.endTime))), 0)
                 FROM schedule s WHERE s.classBlockId = cb.uid) AS totalMinutes
            FROM classBlock cb
            INNER JOIN department d ON d.uid = cb.departmentId
            INNER JOIN `user` u ON u.uid = cb.createdBy';
}

/**
 * @return array<string,mixed>|null
 */
function fetchClassBlockById(string $classBlockId): ?array
{
    $stmt = db()->prepare(classBlockSelectSql() . ' WHERE cb.uid = :uid LIMIT 1');
    $stmt->execute([':uid' => $classBlockId]);
    $row = $stmt->fetch();
    return $row ? mapClassBlockRow($row) : null;
}

/**
 * @return list<array<string,mixed>>
 */
/**
 * A student's own "Custom — …" block. It only groups an irregular student's
 * single subjects, which meet in other blocks, so it never has a timetable of
 * its own and is not a real section.
 */
function isStudentCustomClassBlock(array $block): bool
{
    return str_starts_with((string) ($block['name'] ?? ''), 'Custom — ');
}

function fetchClassBlocks(
    ?string $departmentId = null,
    ?string $yearLevel = null,
    ?int $academicYear = null,
    ?string $semester = null
): array {
    $sql = classBlockSelectSql() . ' WHERE 1 = 1';
    $params = [];

    if ($departmentId !== null && $departmentId !== '') {
        $sql .= ' AND cb.departmentId = :departmentId';
        $params[':departmentId'] = $departmentId;
    }
    if ($yearLevel !== null && $yearLevel !== '') {
        $sql .= ' AND cb.yearLevel = :yearLevel';
        $params[':yearLevel'] = $yearLevel;
    }
    if ($academicYear !== null) {
        $sql .= ' AND cb.academicYear = :academicYear';
        $params[':academicYear'] = $academicYear;
    }
    if ($semester !== null && $semester !== '') {
        $sql .= ' AND cb.semester = :semester';
        $params[':semester'] = $semester;
    }

    $sql .= ' ORDER BY cb.yearLevel ASC, cb.name ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return array_map('mapClassBlockRow', $stmt->fetchAll());
}

/**
 * Next regular sequence after names like "BSIT 1 Block 1B32A" (32 → 33),
 * skipping encoded import IDs (30A stored as 3001).
 */
function nextClassBlockNumber(
    string $departmentId,
    string $yearLevel,
    int $academicYear,
    string $semester
): int {
    $stmt = db()->prepare(
        'SELECT blockNumber, name FROM classBlock
         WHERE departmentId = :departmentId
           AND yearLevel = :yearLevel
           AND academicYear = :academicYear
           AND semester = :semester'
    );
    $stmt->execute([
        ':departmentId' => $departmentId,
        ':yearLevel' => $yearLevel,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
    ]);
    $used = [];
    $maxSeq = 0;
    foreach ($stmt->fetchAll() as $row) {
        $num = (int) ($row['blockNumber'] ?? 0);
        if ($num > 0) {
            $used[$num] = true;
        }
        $seq = classBlockSequenceNumber((string) ($row['name'] ?? ''), $num > 0 ? $num : null);
        if ($seq > $maxSeq) {
            $maxSeq = $seq;
        }
    }
    $next = $maxSeq + 1;
    while (isset($used[$next])) {
        $next++;
    }

    return $next;
}

/**
 * Next Block N for a course prefix such as "BSIT-BA 3", independent of BSIT 3.
 */
function nextClassBlockSequenceForPrefix(
    string $departmentId,
    string $yearLevel,
    int $academicYear,
    string $semester,
    string $prefix
): int {
    $prefix = trim($prefix);
    if ($prefix === '') {
        return nextClassBlockNumber($departmentId, $yearLevel, $academicYear, $semester);
    }

    $stmt = db()->prepare(
        'SELECT blockNumber, name FROM classBlock
         WHERE departmentId = :departmentId
           AND yearLevel = :yearLevel
           AND academicYear = :academicYear
           AND semester = :semester'
    );
    $stmt->execute([
        ':departmentId' => $departmentId,
        ':yearLevel' => $yearLevel,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
    ]);
    $maxSeq = 0;
    foreach ($stmt->fetchAll() as $row) {
        $rowPrefix = classBlockCoursePrefixFromName((string) ($row['name'] ?? ''), '');
        if (strcasecmp($rowPrefix, $prefix) !== 0) {
            continue;
        }
        $seq = classBlockSequenceNumber(
            (string) ($row['name'] ?? ''),
            isset($row['blockNumber']) ? (int) $row['blockNumber'] : null
        );
        if ($seq > $maxSeq) {
            $maxSeq = $seq;
        }
    }

    return $maxSeq + 1;
}

/**
 * Dean creates a class section block (before schedules / student assignment).
 *
 * @param array<string,mixed> $input
 * @return array<string,mixed>
 */
function createClassBlock(array $input, string $createdBy): array
{
    $departmentId = trim((string) ($input['departmentId'] ?? ''));
    $yearLevel = trim((string) ($input['yearLevel'] ?? ''));
    $studentType = strtolower(trim((string) ($input['studentType'] ?? 'regular')));
    if ($studentType === '') {
        $studentType = 'regular';
    }

    $yearRaw = $input['academicYear'] ?? null;
    $yearInt = $yearRaw === null || $yearRaw === '' ? null : (int) $yearRaw;
    $semesterRaw = isset($input['semester']) ? trim((string) $input['semester']) : null;
    $term = normalizeTermFields($yearInt, $semesterRaw);

    if ($departmentId === '') {
        throw new InvalidArgumentException('departmentId is required.');
    }
    if (!in_array($yearLevel, SUBJECT_YEAR_LEVELS, true)) {
        throw new InvalidArgumentException('yearLevel must be one of: ' . implode(', ', SUBJECT_YEAR_LEVELS));
    }

    $deptStmt = db()->prepare('SELECT uid FROM department WHERE uid = :uid LIMIT 1');
    $deptStmt->execute([':uid' => $departmentId]);
    if (!$deptStmt->fetchColumn()) {
        throw new InvalidArgumentException('departmentId not found.');
    }

    $sda = !empty($input['isSda']) || !empty($input['sda']);

    $blockNumberRaw = $input['blockNumber'] ?? null;
    if ($blockNumberRaw === null || $blockNumberRaw === '') {
        $blockNumber = nextClassBlockNumber(
            $departmentId,
            $yearLevel,
            $term['academicYear'],
            $term['semester']
        );
    } else {
        $blockNumber = (int) $blockNumberRaw;
        if ($blockNumber < 1) {
            throw new InvalidArgumentException('blockNumber must be >= 1.');
        }
    }

    $prefix = classBlockNamePrefixForSlot(
        $departmentId,
        $yearLevel,
        $term['academicYear'],
        $term['semester']
    );
    $name = trim((string) ($input['name'] ?? ''));
    if ($name === '') {
        $name = formatClassBlockDisplayName($prefix, $blockNumber, $sda);
    }

    $dup = db()->prepare(
        'SELECT uid FROM classBlock
         WHERE departmentId = :departmentId
           AND yearLevel = :yearLevel
           AND academicYear = :academicYear
           AND semester = :semester
           AND blockNumber = :blockNumber
         LIMIT 1'
    );
    $dup->execute([
        ':departmentId' => $departmentId,
        ':yearLevel' => $yearLevel,
        ':academicYear' => $term['academicYear'],
        ':semester' => $term['semester'],
        ':blockNumber' => $blockNumber,
    ]);
    if ($dup->fetchColumn()) {
        throw new InvalidArgumentException(
            sprintf('%s Block %d already exists for this term.', $yearLevel, $blockNumber)
        );
    }

    $uid = generateUid();
    $stmt = db()->prepare(
        'INSERT INTO classBlock
            (uid, departmentId, yearLevel, blockNumber, name, academicYear, semester, studentType, createdBy, status, createdAt)
         VALUES
            (:uid, :departmentId, :yearLevel, :blockNumber, :name, :academicYear, :semester, :studentType, :createdBy, :status, NOW())'
    );
    $stmt->execute([
        ':uid' => $uid,
        ':departmentId' => $departmentId,
        ':yearLevel' => $yearLevel,
        ':blockNumber' => $blockNumber,
        ':name' => $name,
        ':academicYear' => $term['academicYear'],
        ':semester' => $term['semester'],
        ':studentType' => $studentType,
        ':createdBy' => $createdBy,
        ':status' => CLASS_BLOCK_STATUS_OPEN,
    ]);

    $block = fetchClassBlockById($uid);
    if ($block === null) {
        throw new RuntimeException('Failed to load created class block.');
    }
    return $block;
}

/**
 * Remove a class block, its meetings, and student assignments for the term slot.
 *
 * @return array{block:array<string,mixed>,scheduleCount:int,memberCount:int}
 */
function deleteClassBlock(string $classBlockId, ?string $viewerDepartmentId = null): array
{
    $classBlockId = trim($classBlockId);
    if ($classBlockId === '') {
        throw new InvalidArgumentException('classBlockId is required.');
    }

    $block = fetchClassBlockById($classBlockId);
    if ($block === null) {
        throw new InvalidArgumentException('Class block not found.');
    }

    if ($viewerDepartmentId !== null && $viewerDepartmentId !== ''
        && (string) $block['departmentId'] !== $viewerDepartmentId) {
        throw new InvalidArgumentException('Class block is outside your department.');
    }

    $pdo = db();

    $countSchedules = $pdo->prepare('SELECT COUNT(*) FROM schedule WHERE classBlockId = :classBlockId');
    $countSchedules->execute([':classBlockId' => $classBlockId]);
    $scheduleCount = (int) $countSchedules->fetchColumn();

    $countMembers = $pdo->prepare('SELECT COUNT(*) FROM classBlockMember WHERE classBlockId = :classBlockId');
    $countMembers->execute([':classBlockId' => $classBlockId]);
    $memberCount = (int) $countMembers->fetchColumn();

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM schedule WHERE classBlockId = :classBlockId')
            ->execute([':classBlockId' => $classBlockId]);
        $pdo->prepare('DELETE FROM classBlockMember WHERE classBlockId = :classBlockId')
            ->execute([':classBlockId' => $classBlockId]);
        $pdo->prepare('DELETE FROM classBlock WHERE uid = :uid')
            ->execute([':uid' => $classBlockId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'block' => $block,
        'scheduleCount' => $scheduleCount,
        'memberCount' => $memberCount,
    ];
}

/**
 * @return array<string,mixed>|null
 */
function findClassBlockByName(
    string $departmentId,
    string $yearLevel,
    int $academicYear,
    string $semester,
    string $name
): ?array {
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    $stmt = db()->prepare(
        classBlockSelectSql() . '
         WHERE cb.departmentId = :departmentId
           AND cb.yearLevel = :yearLevel
           AND cb.academicYear = :academicYear
           AND cb.semester = :semester
           AND cb.name = :name
         LIMIT 1'
    );
    $stmt->execute([
        ':departmentId' => $departmentId,
        ':yearLevel' => $yearLevel,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
        ':name' => $name,
    ]);
    $row = $stmt->fetch();

    return $row ? mapClassBlockRow($row) : null;
}

/**
 * @return array<string,mixed>|null
 */
function findClassBlockBySlot(
    string $departmentId,
    string $yearLevel,
    int $academicYear,
    string $semester,
    int $blockNumber
): ?array {
    $stmt = db()->prepare(
        classBlockSelectSql() . '
         WHERE cb.departmentId = :departmentId
           AND cb.yearLevel = :yearLevel
           AND cb.academicYear = :academicYear
           AND cb.semester = :semester
           AND cb.blockNumber = :blockNumber
         LIMIT 1'
    );
    $stmt->execute([
        ':departmentId' => $departmentId,
        ':yearLevel' => $yearLevel,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
        ':blockNumber' => $blockNumber,
    ]);
    $row = $stmt->fetch();
    return $row ? mapClassBlockRow($row) : null;
}

/**
 * Reuse an existing term slot or create one for a student-block workbook import.
 *
 * @return array<string,mixed>
 */
function ensureImportedClassBlock(
    string $departmentId,
    string $yearLevel,
    int $blockNumber,
    string $name,
    int $academicYear,
    string $semester,
    string $createdBy,
    string $studentType = 'regular'
): array {
    $name = trim($name);
    if ($name !== '') {
        $byName = findClassBlockByName(
            $departmentId,
            $yearLevel,
            $academicYear,
            $semester,
            $name
        );
        if ($byName !== null) {
            return $byName;
        }
    }

    $existing = findClassBlockBySlot(
        $departmentId,
        $yearLevel,
        $academicYear,
        $semester,
        $blockNumber
    );
    if ($existing !== null) {
        return $existing;
    }

    try {
        return createClassBlock([
            'departmentId' => $departmentId,
            'yearLevel' => $yearLevel,
            'blockNumber' => $blockNumber,
            'name' => $name,
            'academicYear' => $academicYear,
            'semester' => $semester,
            'studentType' => $studentType,
        ], $createdBy);
    } catch (InvalidArgumentException $e) {
        if (!str_contains($e->getMessage(), 'already exists')) {
            throw $e;
        }
        $again = findClassBlockBySlot(
            $departmentId,
            $yearLevel,
            $academicYear,
            $semester,
            $blockNumber
        );
        if ($again === null) {
            throw $e;
        }
        return $again;
    }
}

/**
 * Empty Open regular (non-SDA) block that can receive a generated schedule.
 *
 * @return array{uid:string,blockNumber:int,name:string}|null
 */
function fetchReusableEmptyRegularClassBlock(
    string $departmentId,
    string $yearLevel,
    int $academicYear,
    string $semester
): ?array {
    $stmt = db()->prepare(
        "SELECT cb.uid, cb.blockNumber, cb.name
         FROM classBlock cb
         WHERE cb.departmentId = :departmentId
           AND cb.yearLevel = :yearLevel
           AND cb.academicYear = :academicYear
           AND cb.semester = :semester
           AND LOWER(cb.status) = 'open'
           AND NOT EXISTS (
                SELECT 1 FROM schedule s WHERE s.classBlockId = cb.uid
           )
         ORDER BY cb.blockNumber ASC"
    );
    $stmt->execute([
        ':departmentId' => $departmentId,
        ':yearLevel' => $yearLevel,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
    ]);
    foreach ($stmt->fetchAll() as $row) {
        return [
            'uid' => (string) $row['uid'],
            'blockNumber' => (int) $row['blockNumber'],
            'name' => (string) $row['name'],
        ];
    }

    return null;
}

/**
 * Preview the next block slot without creating a row.
 * Matches ensureNextClassBlock reuse rules (empty Open regular blocks first).
 *
 * @return array{blockNumber:int,blockName:string,classBlockId:?string}
 */
function peekNextClassBlockSlot(
    string $departmentId,
    string $yearLevel,
    int $academicYear,
    string $semester
): array {
    $existing = fetchReusableEmptyRegularClassBlock(
        $departmentId,
        $yearLevel,
        $academicYear,
        $semester
    );
    if ($existing !== null) {
        return [
            'blockNumber' => classBlockSequenceNumber(
                $existing['name'],
                $existing['blockNumber']
            ),
            'blockName' => $existing['name'],
            'classBlockId' => $existing['uid'],
        ];
    }
    $next = nextClassBlockNumber($departmentId, $yearLevel, $academicYear, $semester);
    $prefix = classBlockNamePrefixForSlot($departmentId, $yearLevel, $academicYear, $semester);

    return [
        'blockNumber' => $next,
        'blockName' => formatClassBlockDisplayName($prefix, $next, false),
        'classBlockId' => null,
    ];
}

function uniqueClassBlockOfferingName(
    string $departmentId,
    string $yearLevel,
    int $academicYear,
    string $semester,
    string $baseName
): string {
    $baseName = trim($baseName);
    if ($baseName === '') {
        $baseName = 'Subject offering';
    }
    $candidate = $baseName;
    $n = 2;
    while (findClassBlockByName($departmentId, $yearLevel, $academicYear, $semester, $candidate) !== null) {
        $candidate = $baseName . '-' . $n;
        $n++;
        if ($n > 50) {
            $candidate = $baseName . '-' . substr(generateUid(), 0, 8);
            break;
        }
    }

    return $candidate;
}

/**
 * Create (or reuse) the next class block slot — used by schedule command save.
 * Reuses an Open Dean-created regular block that still has no schedules attached.
 *
 * @return array{uid:string,blockNumber:int,blockName:string,name:string}
 */
function ensureNextClassBlock(
    string $departmentId,
    string $yearLevel,
    int $academicYear,
    string $semester,
    string $createdBy,
    ?string $studentType = 'regular',
    ?string $nameOverride = null
): array {
    $nameOverride = $nameOverride !== null ? trim($nameOverride) : '';
    if ($nameOverride === '') {
        $existing = fetchReusableEmptyRegularClassBlock(
            $departmentId,
            $yearLevel,
            $academicYear,
            $semester
        );
        if ($existing !== null) {
            return [
                'uid' => $existing['uid'],
                'blockNumber' => $existing['blockNumber'],
                'blockName' => $existing['name'],
                'name' => $existing['name'],
            ];
        }
    }

    $number = nextClassBlockNumber($departmentId, $yearLevel, $academicYear, $semester);
    $name = $nameOverride !== ''
        ? uniqueClassBlockOfferingName(
            $departmentId,
            $yearLevel,
            $academicYear,
            $semester,
            $nameOverride
        )
        : '';
    $block = createClassBlock([
        'departmentId' => $departmentId,
        'yearLevel' => $yearLevel,
        'blockNumber' => $number,
        'name' => $name !== '' ? $name : null,
        'academicYear' => $academicYear,
        'semester' => $semester,
        'studentType' => $studentType ?? 'regular',
    ], $createdBy);

    return [
        'uid' => (string) $block['uid'],
        'blockNumber' => (int) $block['blockNumber'],
        'blockName' => (string) $block['name'],
        'name' => (string) $block['name'],
    ];
}

/**
 * Claim N class-block slots (reuse empty Open blocks first, then create).
 * Soft-locks claimed empties as "Claiming" so the next lookup cannot reuse them.
 *
 * @return list<array{uid:string,blockNumber:int,blockName:string,name:string}>
 */
function claimClassBlocksBatch(
    string $departmentId,
    string $yearLevel,
    int $academicYear,
    string $semester,
    string $createdBy,
    int $count,
    ?string $studentType = 'regular',
    ?string $nameOverride = null
): array {
    $count = max(1, min(24, $count));
    $claimed = [];
    $baseName = $nameOverride !== null ? trim($nameOverride) : '';

    for ($i = 0; $i < $count; $i++) {
        $oneName = $baseName === ''
            ? null
            : ($i === 0 ? $baseName : ($baseName . '-' . ($i + 1)));
        $slot = ensureNextClassBlock(
            $departmentId,
            $yearLevel,
            $academicYear,
            $semester,
            $createdBy,
            $studentType,
            $oneName
        );
        $claimed[] = $slot;
        $lock = db()->prepare(
            "UPDATE classBlock SET status = 'Claiming' WHERE uid = :uid"
        );
        $lock->execute([':uid' => $slot['uid']]);
    }

    foreach ($claimed as $slot) {
        $unlock = db()->prepare(
            "UPDATE classBlock SET status = 'Open' WHERE uid = :uid AND status = 'Claiming'"
        );
        $unlock->execute([':uid' => $slot['uid']]);
    }

    return $claimed;
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function mapClassBlockMemberRow(array $row): array
{
    return [
        'uid' => (string) ($row['uid'] ?? $row['studentId'] ?? ''),
        'classBlockId' => (string) ($row['classBlockId'] ?? ''),
        'classBlockName' => (string) ($row['classBlockName'] ?? ''),
        'studentId' => (string) $row['studentId'],
        'studentName' => trim((string) $row['studentFirstName'] . ' ' . (string) $row['studentLastName']),
        'studentEmail' => (string) ($row['studentEmail'] ?? ''),
        'schoolId' => (string) ($row['schoolId'] ?? ''),
        'assignedBy' => (string) ($row['assignedBy'] ?? ''),
        'assignedByName' => trim((string) ($row['assignedByName'] ?? '')) !== ''
            ? trim((string) $row['assignedByName'])
            : trim((string) ($row['assignerFirstName'] ?? '') . ' ' . (string) ($row['assignerLastName'] ?? '')),
        'status' => (string) $row['status'],
        'studentType' => strcasecmp(trim((string) ($row['studentType'] ?? '')), 'irregular') === 0
            ? 'Irregular'
            : 'Regular',
        'yearLevel' => (string) ($row['yearLevel'] ?? ''),
        'createdAt' => (string) ($row['createdAt'] ?? ''),
        'isMember' => !isset($row['isMember']) || (int) $row['isMember'] === 1,
    ];
}

/**
 * @return list<array<string,mixed>>
 */
function fetchClassBlockMembers(string $classBlockId): array
{
    $sql = 'SELECT
                m.uid,
                m.classBlockId,
                m.studentId,
                m.assignedBy,
                m.status,
                m.createdAt,
                cb.name AS classBlockName,
                st.firstName AS studentFirstName,
                st.lastName AS studentLastName,
                st.email AS studentEmail,
                st.schoolId,
                stu.studentType,
                stu.yearLevel,
                a.firstName AS assignerFirstName,
                a.lastName AS assignerLastName
            FROM classBlockMember m
            INNER JOIN classBlock cb ON cb.uid = m.classBlockId
            INNER JOIN `user` st ON st.uid = m.studentId
            LEFT JOIN student stu ON stu.userId = st.uid
            INNER JOIN `user` a ON a.uid = m.assignedBy
            WHERE m.classBlockId = :classBlockId
            ORDER BY st.lastName ASC, st.firstName ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute([':classBlockId' => $classBlockId]);
    return array_map('mapClassBlockMemberRow', $stmt->fetchAll());
}

/**
 * Members plus students enrolled in this block's meetings (irregulars included).
 *
 * @return list<array<string,mixed>>
 */
function fetchClassBlockRoster(string $classBlockId): array
{
    $sql = 'SELECT
                u.uid AS studentId,
                u.firstName AS studentFirstName,
                u.lastName AS studentLastName,
                u.email AS studentEmail,
                u.schoolId,
                stu.studentType,
                stu.yearLevel,
                COALESCE(m.status, \'enrolled\') AS status,
                COALESCE(
                    NULLIF(m.assignedBy, \'\'),
                    (
                        SELECT e2.assignedBy
                        FROM enrollment e2
                        INNER JOIN schedule s2 ON s2.uid = e2.scheduleId
                        WHERE e2.studentId = u.uid
                          AND s2.classBlockId = :idAssignById
                          AND e2.assignedBy IS NOT NULL
                          AND e2.assignedBy <> \'\'
                        ORDER BY e2.createdAt DESC
                        LIMIT 1
                    ),
                    \'\'
                ) AS assignedBy,
                COALESCE(
                    NULLIF(TRIM(CONCAT(COALESCE(a.firstName, \'\'), \' \', COALESCE(a.lastName, \'\'))), \'\'),
                    (
                        SELECT TRIM(CONCAT(COALESCE(eu.firstName, \'\'), \' \', COALESCE(eu.lastName, \'\')))
                        FROM enrollment e3
                        INNER JOIN schedule s3 ON s3.uid = e3.scheduleId
                        INNER JOIN `user` eu ON eu.uid = e3.assignedBy
                        WHERE e3.studentId = u.uid
                          AND s3.classBlockId = :idAssignBy
                        ORDER BY e3.createdAt DESC
                        LIMIT 1
                    )
                ) AS assignedByName,
                a.firstName AS assignerFirstName,
                a.lastName AS assignerLastName,
                CASE WHEN m.uid IS NULL THEN 0 ELSE 1 END AS isMember,
                cb.name AS classBlockName,
                COALESCE(m.uid, u.uid) AS uid,
                COALESCE(m.classBlockId, cb.uid) AS classBlockId,
                m.createdAt
            FROM (
                SELECT studentId FROM classBlockMember WHERE classBlockId = :idMembers
                UNION
                SELECT e.studentId
                FROM enrollment e
                INNER JOIN schedule sch ON sch.uid = e.scheduleId
                WHERE sch.classBlockId = :idEnroll
                  AND LOWER(e.status) IN (\'assigned\', \'distributed\')
            ) src
            INNER JOIN `user` u ON u.uid = src.studentId
            LEFT JOIN student stu ON stu.userId = u.uid
            LEFT JOIN classBlock cb ON cb.uid = :idBlock
            LEFT JOIN classBlockMember m ON m.classBlockId = :idJoin AND m.studentId = u.uid
            LEFT JOIN `user` a ON a.uid = m.assignedBy
            ORDER BY CASE WHEN LOWER(COALESCE(NULLIF(stu.studentType, \'\'), \'Regular\')) = \'irregular\' THEN 1 ELSE 0 END,
                     u.lastName ASC, u.firstName ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute([
        ':idMembers' => $classBlockId,
        ':idEnroll' => $classBlockId,
        ':idBlock' => $classBlockId,
        ':idJoin' => $classBlockId,
        ':idAssignById' => $classBlockId,
        ':idAssignBy' => $classBlockId,
    ]);

    return array_map('mapClassBlockMemberRow', $stmt->fetchAll());
}

function classBlockStudentTypeOf(array $block): string
{
    $blockStudentType = trim((string) ($block['studentType'] ?? ''));
    if ($blockStudentType === '') {
        return 'Regular';
    }

    return strcasecmp($blockStudentType, 'irregular') === 0 ? 'Irregular' : 'Regular';
}

function studentInOtherClassBlockThisTerm(
    string $studentId,
    int $academicYear,
    string $semester,
    string $exceptClassBlockId
): bool {
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM classBlockMember m
         INNER JOIN classBlock cb ON cb.uid = m.classBlockId
         WHERE m.studentId = :studentId
           AND cb.academicYear = :academicYear
           AND cb.semester = :semester
           AND m.classBlockId <> :exceptBlock
           AND cb.name NOT LIKE :customPrefix'
    );
    $stmt->execute([
        ':studentId' => $studentId,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
        ':exceptBlock' => $exceptClassBlockId,
        // A student's own "Custom — …" block only holds their single subjects.
        ':customPrefix' => 'Custom — %',
    ]);

    return (int) $stmt->fetchColumn() > 0;
}

/**
 * Why a student's current subjects stop them joining a block: the same subject
 * already taken elsewhere, or a meeting that overlaps in time. Null when clear.
 * Meetings that already belong to this block are ignored.
 */
function classBlockClashForStudent(
    string $classBlockId,
    string $studentId,
    int $academicYear,
    string $semester
): ?string {
    $pdo = db();
    $blockStmt = $pdo->prepare(
        "SELECT s.uid, s.subjectId, s.day, s.startTime, s.endTime, sub.code
         FROM schedule s
         LEFT JOIN subject sub ON sub.uid = s.subjectId
         WHERE s.classBlockId = :classBlockId
           AND LOWER(s.status) = 'confirmed'
           AND s.academicYear = :academicYear
           AND s.semester = :semester"
    );
    $blockStmt->execute([
        ':classBlockId' => $classBlockId,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
    ]);
    $blockRows = $blockStmt->fetchAll();
    if ($blockRows === []) {
        return null;
    }

    $mineStmt = $pdo->prepare(
        "SELECT s.uid, s.subjectId, s.day, s.startTime, s.endTime, sub.code,
                COALESCE(cb.name, s.blockName) AS blockLabel
         FROM enrollment e
         INNER JOIN schedule s ON s.uid = e.scheduleId
         LEFT JOIN subject sub ON sub.uid = s.subjectId
         LEFT JOIN classBlock cb ON cb.uid = s.classBlockId
         WHERE e.studentId = :studentId
           AND LOWER(e.status) IN ('assigned', 'distributed')
           AND s.academicYear = :academicYear
           AND s.semester = :semester
           AND (s.classBlockId IS NULL OR s.classBlockId <> :classBlockId)"
    );
    $mineStmt->execute([
        ':studentId' => $studentId,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
        ':classBlockId' => $classBlockId,
    ]);
    $mine = $mineStmt->fetchAll();

    foreach ($blockRows as $b) {
        foreach ($mine as $m) {
            $code = (string) ($b['code'] ?? 'A subject');
            $from = trim((string) ($m['blockLabel'] ?? ''));
            if ((string) $b['subjectId'] === (string) $m['subjectId']) {
                return sprintf(
                    "%s is already on this student's schedule%s. Remove it first, then add the block.",
                    $code,
                    $from !== '' ? ' from ' . $from : ''
                );
            }
            if (strcasecmp((string) $b['day'], (string) $m['day']) === 0
                && (string) $b['startTime'] < (string) $m['endTime']
                && (string) $b['endTime'] > (string) $m['startTime']
            ) {
                return sprintf(
                    "Time clash on %s: this block's %s (%s–%s) overlaps %s (%s–%s) already on the student's schedule.",
                    (string) $b['day'],
                    $code,
                    substr((string) $b['startTime'], 0, 5),
                    substr((string) $b['endTime'], 0, 5),
                    (string) ($m['code'] ?? 'another subject'),
                    substr((string) $m['startTime'], 0, 5),
                    substr((string) $m['endTime'], 0, 5)
                );
            }
        }
    }

    return null;
}

function studentAlreadyPlacedThisTerm(
    string $studentId,
    int $academicYear,
    string $semester,
    ?string $exceptClassBlockId = null
): bool {
    $memberSql = 'SELECT COUNT(*) FROM classBlockMember m
         INNER JOIN classBlock cb ON cb.uid = m.classBlockId
         WHERE m.studentId = :studentId
           AND cb.academicYear = :memberYear
           AND cb.semester = :memberSemester';
    $memberParams = [
        ':studentId' => $studentId,
        ':memberYear' => $academicYear,
        ':memberSemester' => $semester,
    ];
    if ($exceptClassBlockId !== null && $exceptClassBlockId !== '') {
        $memberSql .= ' AND m.classBlockId <> :exceptBlock';
        $memberParams[':exceptBlock'] = $exceptClassBlockId;
    }
    $memberStmt = db()->prepare($memberSql);
    $memberStmt->execute($memberParams);
    if ((int) $memberStmt->fetchColumn() > 0) {
        return true;
    }

    $enrollStmt = db()->prepare(
        'SELECT COUNT(*) FROM enrollment e
         INNER JOIN schedule s ON s.uid = e.scheduleId
         WHERE e.studentId = :studentId
           AND LOWER(e.status) IN (\'assigned\', \'distributed\')
           AND s.academicYear = :enrollYear
           AND s.semester = :enrollSemester'
    );
    $enrollStmt->execute([
        ':studentId' => $studentId,
        ':enrollYear' => $academicYear,
        ':enrollSemester' => $semester,
    ]);

    return (int) $enrollStmt->fetchColumn() > 0;
}

/**
 * Cleared, Approved students matching this block's year (Regular and Irregular)
 * who are not already in a class block or enrolled for the same term.
 *
 * @return list<array<string,mixed>>
 */
function fetchStudentsAvailableForClassBlock(string $classBlockId, string $departmentId): array
{
    $block = fetchClassBlockById($classBlockId);
    if ($block === null) {
        throw new InvalidArgumentException('Class block not found.');
    }
    if ($block['departmentId'] !== $departmentId) {
        throw new InvalidArgumentException('Class block is outside your department.');
    }

    $yearLevel = trim((string) ($block['yearLevel'] ?? ''));
    if ($yearLevel === '') {
        throw new InvalidArgumentException('Class block has no year level.');
    }
    $academicYear = (int) ($block['academicYear'] ?? 0);
    $semester = (string) ($block['semester'] ?? '');

    $sql = 'SELECT u.uid, u.firstName, u.lastName, u.email, u.schoolId, u.departmentId,
                   u.yearLevel, u.studentType, ' . enrollmentEvalStatusSql('u') . ' AS enrollmentEvalStatus
            FROM userProfile u
            WHERE u.role = \'Student\'
              AND u.status = \'Active\'
              AND u.departmentId = :departmentId
              AND LOWER(TRIM(u.yearLevel)) = LOWER(:yearLevel)
              AND ' . enrollmentEvalStatusSql('u') . ' = \'Approved\'
              AND NOT EXISTS (
                    SELECT 1 FROM classBlockMember m
                    INNER JOIN classBlock cb ON cb.uid = m.classBlockId
                    WHERE m.studentId = u.uid
                      AND cb.academicYear = :memberYear
                      AND cb.semester = :memberSemester
              )
              AND NOT EXISTS (
                    SELECT 1 FROM enrollment e
                    INNER JOIN schedule s ON s.uid = e.scheduleId
                    WHERE e.studentId = u.uid
                      AND LOWER(e.status) IN (\'assigned\', \'distributed\')
                      AND s.academicYear = :enrollYear
                      AND s.semester = :enrollSemester
              )
            ORDER BY u.lastName ASC, u.firstName ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute([
        ':departmentId' => $departmentId,
        ':yearLevel' => $yearLevel,
        ':memberYear' => $academicYear,
        ':memberSemester' => $semester,
        ':enrollYear' => $academicYear,
        ':enrollSemester' => $semester,
    ]);

    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $studentId = (string) $row['uid'];
        if (!isStudentCleared($studentId)) {
            continue;
        }
        $out[] = [
            'uid' => $studentId,
            'firstName' => (string) $row['firstName'],
            'lastName' => (string) $row['lastName'],
            'email' => (string) $row['email'],
            'schoolId' => (string) ($row['schoolId'] ?? ''),
            'departmentId' => (string) $row['departmentId'],
            'yearLevel' => (string) ($row['yearLevel'] ?? ''),
            'studentType' => (string) ($row['studentType'] ?? ''),
            'enrollmentEvalStatus' => (string) ($row['enrollmentEvalStatus'] ?? ENROLLMENT_EVAL_PENDING),
            'fullName' => trim((string) $row['firstName'] . ' ' . (string) $row['lastName']),
        ];
    }
    return $out;
}

/**
 * Attempt to confirm draft/conflict schedules linked to a class block (current term slot).
 *
 * @return array{confirmedCount:int,conflictCount:int,skippedCount:int}
 */
function confirmClassBlockSchedules(string $classBlockId): array
{
    $block = fetchClassBlockById($classBlockId);
    if ($block === null) {
        throw new InvalidArgumentException('Class block not found.');
    }

    $stmt = db()->prepare(
        "SELECT uid FROM schedule
         WHERE classBlockId = :classBlockId
           AND academicYear = :academicYear
           AND semester = :semester
           AND LOWER(status) IN ('draft', 'conflict')
         ORDER BY day, startTime"
    );
    $stmt->execute([
        ':classBlockId' => $classBlockId,
        ':academicYear' => $block['academicYear'],
        ':semester' => $block['semester'],
    ]);

    $confirmedCount = 0;
    $conflictCount = 0;
    foreach ($stmt->fetchAll() as $row) {
        $result = attemptConfirmSchedule((string) $row['uid']);
        if (!empty($result['confirmed'])) {
            $confirmedCount++;
        } else {
            $conflictCount++;
        }
    }

    return [
        'confirmedCount' => $confirmedCount,
        'conflictCount' => $conflictCount,
        'skippedCount' => 0,
    ];
}

/**
 * Enroll + distribute a student into every confirmed schedule on their class block.
 *
 * @return array{
 *   enrollments:list<array<string,mixed>>,
 *   enrollmentCount:int,
 *   distributedCount:int
 * }
 */
function syncStudentClassBlockEnrollments(
    string $classBlockId,
    string $studentId,
    string $assignedBy
): array {
    $block = fetchClassBlockById($classBlockId);
    if ($block === null) {
        throw new InvalidArgumentException('Class block not found.');
    }

    confirmClassBlockSchedules($classBlockId);

    $schedStmt = db()->prepare(
        "SELECT uid FROM schedule
         WHERE classBlockId = :classBlockId
           AND LOWER(status) = 'confirmed'
           AND academicYear = :academicYear
           AND semester = :semester"
    );
    $schedStmt->execute([
        ':classBlockId' => $classBlockId,
        ':academicYear' => $block['academicYear'],
        ':semester' => $block['semester'],
    ]);
    $scheduleIds = array_map(static fn ($r) => (string) $r['uid'], $schedStmt->fetchAll());

    $enrollments = [];
    $distributedCount = 0;
    foreach ($scheduleIds as $scheduleId) {
        try {
            $enrollment = createEnrollment($studentId, $scheduleId, $assignedBy);
            $enrollment = distributeEnrollment((string) $enrollment['uid']);
            $distributedCount++;
            $enrollments[] = $enrollment;
        } catch (InvalidArgumentException $e) {
            if (!str_contains($e->getMessage(), 'already enrolled')) {
                throw $e;
            }
            $existing = db()->prepare(
                'SELECT uid FROM enrollment WHERE studentId = :studentId AND scheduleId = :scheduleId LIMIT 1'
            );
            $existing->execute([':studentId' => $studentId, ':scheduleId' => $scheduleId]);
            $enrollmentId = $existing->fetchColumn();
            if ($enrollmentId) {
                $enrollment = distributeEnrollment((string) $enrollmentId);
                if (strtolower((string) ($enrollment['status'] ?? '')) === ENROLLMENT_STATUS_DISTRIBUTED) {
                    $distributedCount++;
                }
                $enrollments[] = $enrollment;
            }
        }
    }

    if ($distributedCount > 0) {
        $memberUpdate = db()->prepare(
            "UPDATE classBlockMember
             SET status = :status
             WHERE classBlockId = :classBlockId AND studentId = :studentId"
        );
        $memberUpdate->execute([
            ':status' => CLASS_BLOCK_MEMBER_DISTRIBUTED,
            ':classBlockId' => $classBlockId,
            ':studentId' => $studentId,
        ]);
    }

    return [
        'enrollments' => $enrollments,
        'enrollmentCount' => count($enrollments),
        'distributedCount' => $distributedCount,
    ];
}

/**
 * Remove a student from a class block and clear this block's enrollments
 * so they can be assigned a different schedule.
 *
 * @return array{studentId:string,studentName:string,removedEnrollments:int,removedMember:bool}
 */
function removeStudentFromClassBlock(string $classBlockId, string $studentId): array
{
    $block = fetchClassBlockById($classBlockId);
    if ($block === null) {
        throw new InvalidArgumentException('Class block not found.');
    }

    $studentStmt = db()->prepare(
        'SELECT firstName, lastName FROM `user` WHERE uid = :uid AND role = \'Student\' LIMIT 1'
    );
    $studentStmt->execute([':uid' => $studentId]);
    $student = $studentStmt->fetch();
    if (!$student) {
        throw new InvalidArgumentException('Student not found.');
    }
    $studentName = trim((string) $student['firstName'] . ' ' . (string) $student['lastName']);

    $delEnroll = db()->prepare(
        'DELETE e FROM enrollment e
         INNER JOIN schedule s ON s.uid = e.scheduleId
         WHERE e.studentId = :studentId
           AND s.classBlockId = :classBlockId'
    );
    $delEnroll->execute([
        ':studentId' => $studentId,
        ':classBlockId' => $classBlockId,
    ]);
    $removedEnrollments = $delEnroll->rowCount();

    $delMember = db()->prepare(
        'DELETE FROM classBlockMember
         WHERE classBlockId = :classBlockId AND studentId = :studentId'
    );
    $delMember->execute([
        ':classBlockId' => $classBlockId,
        ':studentId' => $studentId,
    ]);
    $removedMember = $delMember->rowCount() > 0;

    if ($removedEnrollments === 0 && !$removedMember) {
        throw new InvalidArgumentException('This student is not in this class block.');
    }

    return [
        'studentId' => $studentId,
        'studentName' => $studentName,
        'removedEnrollments' => $removedEnrollments,
        'removedMember' => $removedMember,
    ];
}

/**
 * Program Head adds a cleared student to a class block.
 * Also enrolls them into every confirmed schedule already linked to the block.
 *
 * @return array{
 *   member:array<string,mixed>,
 *   enrollments:list<array<string,mixed>>,
 *   enrollmentCount:int,
 *   distributedCount:int
 * }
 */
function assignStudentToClassBlock(string $classBlockId, string $studentId, string $assignedBy): array
{
    $block = fetchClassBlockById($classBlockId);
    if ($block === null) {
        throw new InvalidArgumentException('Class block not found.');
    }
    if (strcasecmp($block['status'], CLASS_BLOCK_STATUS_CLOSED) === 0) {
        throw new InvalidArgumentException('Class block is closed.');
    }

    if (!isStudentCleared($studentId)) {
        $hold = getActiveBlock($studentId);
        $reason = $hold['reason'] ?? 'Student has an active block.';
        throw new DomainException('NOT_CLEARED:' . $reason);
    }
    if (!isStudentEnrollmentApproved($studentId)) {
        throw new DomainException(
            'NOT_EVALUATED:Program Head must evaluate and Approve this student before assigning a class block.'
        );
    }

    $studentStmt = db()->prepare(
        'SELECT uid, role, status, departmentId, yearLevel, studentType
         FROM userProfile WHERE uid = :uid LIMIT 1'
    );
    $studentStmt->execute([':uid' => $studentId]);
    $student = $studentStmt->fetch();
    if (!$student || ($student['role'] ?? '') !== 'Student') {
        throw new InvalidArgumentException('Student not found.');
    }
    if (($student['status'] ?? '') !== 'Active') {
        throw new InvalidArgumentException('Student account is not active.');
    }
    if ((string) $student['departmentId'] !== (string) $block['departmentId']) {
        throw new InvalidArgumentException('Student and class block must belong to the same department.');
    }
    $blockYear = trim((string) ($block['yearLevel'] ?? ''));
    $studentYear = trim((string) ($student['yearLevel'] ?? ''));
    if ($blockYear !== '' && strcasecmp($studentYear, $blockYear) !== 0) {
        throw new InvalidArgumentException(
            sprintf('Only %s students can join this block (student is %s).', $blockYear, $studentYear !== '' ? $studentYear : 'unset')
        );
    }
    $termYear = (int) ($block['academicYear'] ?? 0);
    $termSemester = (string) ($block['semester'] ?? '');
    $isIrregular = strcasecmp(trim((string) ($student['studentType'] ?? '')), 'Irregular') === 0;
    if ($isIrregular) {
        // Irregular students may join one regular block on top of single subjects
        // they already take, as long as nothing clashes or repeats.
        if (studentInOtherClassBlockThisTerm($studentId, $termYear, $termSemester, $classBlockId)) {
            throw new InvalidArgumentException('This student is already in another class block this term.');
        }
        $clash = classBlockClashForStudent($classBlockId, $studentId, $termYear, $termSemester);
        if ($clash !== null) {
            throw new InvalidArgumentException($clash);
        }
    } elseif (studentAlreadyPlacedThisTerm($studentId, $termYear, $termSemester, $classBlockId)) {
        throw new InvalidArgumentException(
            'This student already has a class block or schedule for this term.'
        );
    }

    $dup = db()->prepare(
        'SELECT uid FROM classBlockMember WHERE classBlockId = :classBlockId AND studentId = :studentId LIMIT 1'
    );
    $dup->execute([':classBlockId' => $classBlockId, ':studentId' => $studentId]);
    if ($dup->fetchColumn()) {
        $sync = syncStudentClassBlockEnrollments($classBlockId, $studentId, $assignedBy);
        $members = fetchClassBlockMembers($classBlockId);
        $member = null;
        foreach ($members as $row) {
            if ($row['studentId'] === $studentId) {
                $member = $row;
                break;
            }
        }
        if ($member === null) {
            throw new RuntimeException('Failed to load class block member.');
        }

        return [
            'member' => $member,
            'enrollments' => $sync['enrollments'],
            'enrollmentCount' => $sync['enrollmentCount'],
            'distributedCount' => $sync['distributedCount'],
            'resynced' => true,
        ];
    }

    confirmClassBlockSchedules($classBlockId);
    assertClassBlockHasCapacity($classBlockId);

    $memberUid = generateUid();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare(
            'INSERT INTO classBlockMember (uid, classBlockId, studentId, assignedBy, status, createdAt)
             VALUES (:uid, :classBlockId, :studentId, :assignedBy, :status, NOW())'
        );
        $ins->execute([
            ':uid' => $memberUid,
            ':classBlockId' => $classBlockId,
            ':studentId' => $studentId,
            ':assignedBy' => $assignedBy,
            ':status' => CLASS_BLOCK_MEMBER_ASSIGNED,
        ]);

        $schedStmt = $pdo->prepare(
            "SELECT uid FROM schedule
             WHERE classBlockId = :classBlockId
               AND LOWER(status) = 'confirmed'
               AND academicYear = :academicYear
               AND semester = :semester"
        );
        $schedStmt->execute([
            ':classBlockId' => $classBlockId,
            ':academicYear' => $block['academicYear'],
            ':semester' => $block['semester'],
        ]);
        $scheduleIds = array_map(static fn ($r) => (string) $r['uid'], $schedStmt->fetchAll());
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $enrollments = [];
    $distributedCount = 0;
    foreach ($scheduleIds as $scheduleId) {
        try {
            $enrollment = createEnrollment($studentId, $scheduleId, $assignedBy);
            $enrollment = distributeEnrollment((string) $enrollment['uid']);
            $distributedCount++;
            $enrollments[] = $enrollment;
        } catch (InvalidArgumentException $e) {
            // Already enrolled in that meeting — skip.
            if (!str_contains($e->getMessage(), 'already enrolled')) {
                throw $e;
            }
        }
    }

    if ($distributedCount > 0) {
        $memberUpdate = db()->prepare(
            "UPDATE classBlockMember SET status = :status WHERE uid = :uid"
        );
        $memberUpdate->execute([
            ':status' => CLASS_BLOCK_MEMBER_DISTRIBUTED,
            ':uid' => $memberUid,
        ]);
    }

    $members = fetchClassBlockMembers($classBlockId);
    $member = null;
    foreach ($members as $row) {
        if ($row['uid'] === $memberUid) {
            $member = $row;
            break;
        }
    }
    if ($member === null) {
        throw new RuntimeException('Failed to load class block member.');
    }

    return [
        'member' => $member,
        'enrollments' => $enrollments,
        'enrollmentCount' => count($enrollments),
        'distributedCount' => $distributedCount,
    ];
}

/**
 * Subject offerings in a class block with enrolled student counts.
 *
 * @return list<array<string,mixed>>
 */
function fetchClassBlockSubjectPopulation(string $classBlockId): array
{
    $stmt = db()->prepare(
        'SELECT
            sub.uid AS subjectId,
            sub.code AS subjectCode,
            sub.title AS subjectTitle,
            sub.units,
            sub.lectureHours,
            sub.labHours,
            sub.subjectType,
            COUNT(DISTINCT s.uid) AS meetingCount,
            COUNT(DISTINCT e.studentId) AS enrolledCount,
            MAX(f.firstName) AS facultyFirstName,
            MAX(f.lastName) AS facultyLastName,
            MAX(s.facultyId) AS facultyId,
            MIN(LOWER(s.status)) AS scheduleStatusSort,
            MAX(s.status) AS scheduleStatus
         FROM schedule s
         INNER JOIN subject sub ON sub.uid = s.subjectId
         LEFT JOIN enrollment e ON e.scheduleId = s.uid
             AND LOWER(e.status) IN (\'assigned\', \'distributed\')
         LEFT JOIN `user` f ON f.uid = s.facultyId
         WHERE s.classBlockId = :classBlockId
         GROUP BY sub.uid, sub.code, sub.title, sub.units, sub.lectureHours, sub.labHours, sub.subjectType
         ORDER BY sub.code ASC'
    );
    $stmt->execute([':classBlockId' => $classBlockId]);
    $rows = $stmt->fetchAll();

    $meetingsStmt = db()->prepare(
        'SELECT s.subjectId, s.day, s.startTime, s.endTime, s.status, s.roomId,
                r.name AS roomName, r.building AS roomBuilding,
                f.firstName AS facultyFirstName, f.lastName AS facultyLastName, s.facultyId
         FROM schedule s
         LEFT JOIN room r ON r.uid = s.roomId
         LEFT JOIN `user` f ON f.uid = s.facultyId
         WHERE s.classBlockId = :classBlockId
         ORDER BY FIELD(s.day, \'Monday\',\'Tuesday\',\'Wednesday\',\'Thursday\',\'Friday\',\'Saturday\',\'Sunday\'),
                  s.startTime ASC'
    );
    $meetingsStmt->execute([':classBlockId' => $classBlockId]);
    $meetingsBySubject = [];
    foreach ($meetingsStmt->fetchAll() as $meetingRow) {
        $subjectId = (string) ($meetingRow['subjectId'] ?? '');
        if ($subjectId === '') {
            continue;
        }
        if (!isset($meetingsBySubject[$subjectId])) {
            $meetingsBySubject[$subjectId] = [];
        }
        $meetingsBySubject[$subjectId][] = [
            'day' => (string) ($meetingRow['day'] ?? ''),
            'startTime' => substr((string) ($meetingRow['startTime'] ?? ''), 0, 5),
            'endTime' => substr((string) ($meetingRow['endTime'] ?? ''), 0, 5),
            'roomLabel' => trim((string) ($meetingRow['roomId'] ?? '')) === ''
                ? ''
                : formatRoomDisplayLabel(
                    isset($meetingRow['roomBuilding']) ? (string) $meetingRow['roomBuilding'] : null,
                    isset($meetingRow['roomName']) ? (string) $meetingRow['roomName'] : null
                ),
            'status' => (string) ($meetingRow['status'] ?? ''),
            'instructor' => scheduleInstructorLabel(
                isset($meetingRow['facultyId']) && $meetingRow['facultyId'] !== null
                    ? (string) $meetingRow['facultyId']
                    : null,
                isset($meetingRow['facultyFirstName']) ? (string) $meetingRow['facultyFirstName'] : null,
                isset($meetingRow['facultyLastName']) ? (string) $meetingRow['facultyLastName'] : null
            ),
        ];
    }

    $subjects = [];
    foreach ($rows as $row) {
        $lectureHours = (float) ($row['lectureHours'] ?? 0);
        $labHours = (float) ($row['labHours'] ?? 0);
        $subjectId = (string) ($row['subjectId'] ?? '');
        $enrolledCount = (int) ($row['enrolledCount'] ?? 0);
        $subjects[] = [
            'subjectId' => $subjectId,
            'subjectCode' => (string) ($row['subjectCode'] ?? ''),
            'subjectTitle' => (string) ($row['subjectTitle'] ?? ''),
            'subjectType' => (string) ($row['subjectType'] ?? 'MAJOR'),
            'units' => (float) ($row['units'] ?? 0),
            'lectureHours' => $lectureHours,
            'labHours' => $labHours,
            'sessionSummary' => subjectSessionSummary($lectureHours, $labHours),
            'meetingCount' => (int) ($row['meetingCount'] ?? 0),
            'enrolledCount' => $enrolledCount,
            'population' => $enrolledCount,
            'instructor' => scheduleInstructorLabel(
                isset($row['facultyId']) && $row['facultyId'] !== null && (string) $row['facultyId'] !== ''
                    ? (string) $row['facultyId']
                    : null,
                isset($row['facultyFirstName']) ? (string) $row['facultyFirstName'] : null,
                isset($row['facultyLastName']) ? (string) $row['facultyLastName'] : null
            ),
            'scheduleStatus' => (string) ($row['scheduleStatus'] ?? ''),
            'meetings' => $meetingsBySubject[$subjectId] ?? [],
        ];
    }

    return $subjects;
}

/**
 * Class blocks for the current term with subject population summaries.
 *
 * @return list<array<string,mixed>>
 */
function fetchClassBlocksWithSubjectPopulation(
    ?string $departmentId = null,
    ?string $yearLevel = null,
    ?int $academicYear = null,
    ?string $semester = null,
    ?string $classBlockId = null
): array {
    $blocks = fetchClassBlocks($departmentId, $yearLevel, $academicYear, $semester);
    if ($classBlockId !== null && $classBlockId !== '') {
        $blocks = array_values(array_filter(
            $blocks,
            static fn(array $block): bool => (string) ($block['uid'] ?? '') === $classBlockId
        ));
    }

    foreach ($blocks as &$block) {
        $population = countClassBlockPopulation((string) $block['uid']);
        $block['populationCount'] = $population;
        $block['memberCount'] = $population;
        $block['capacityStatus'] = classBlockCapacityStatus($population);
        $subjects = fetchClassBlockSubjectPopulation((string) $block['uid']);
        $block['subjects'] = $subjects;
        $block['subjectCount'] = count($subjects);
    }
    unset($block);

    return $blocks;
}
