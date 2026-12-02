<?php

declare(strict_types=1);

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function mapCurriculumRow(array $row): array
{
    return [
        'uid' => (string) $row['uid'],
        'departmentId' => (string) $row['departmentId'],
        'departmentName' => (string) ($row['departmentName'] ?? ''),
        'majorName' => (string) $row['majorName'],
        'curriculumYear' => (int) $row['curriculumYear'],
        'isActive' => (int) ($row['isActive'] ?? 0) === 1,
        'subjectCount' => (int) ($row['subjectCount'] ?? 0),
        'majorCount' => (int) ($row['majorCount'] ?? 0),
        'minorCount' => (int) ($row['minorCount'] ?? 0),
        'lastCreatedAt' => isset($row['lastCreatedAt']) && $row['lastCreatedAt'] !== null
            ? (string) $row['lastCreatedAt']
            : null,
        'createdAt' => (string) ($row['createdAt'] ?? ''),
    ];
}

function curriculumTableExists(): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }
    $stmt = db()->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'curriculum'"
    );
    $exists = (int) $stmt->fetchColumn() > 0;
    return $exists;
}

function subjectHasCurriculumIdColumn(): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }
    $stmt = db()->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'subject'
           AND COLUMN_NAME = 'curriculumId'"
    );
    $exists = (int) $stmt->fetchColumn() > 0;
    return $exists;
}

function normalizeCurriculumMajorName(string $majorName): string
{
    $majorName = trim($majorName);
    if ($majorName === '') {
        throw new InvalidArgumentException('Major / program name is required (e.g. BSIT, BSIT-BA).');
    }
    if (strlen($majorName) > 100) {
        throw new InvalidArgumentException('Major / program name must be at most 100 characters.');
    }
    return $majorName;
}

function validateCurriculumYear(mixed $yearRaw): int
{
    $year = (int) $yearRaw;
    if ($year < 2000 || $year > 2100) {
        throw new InvalidArgumentException('curriculumYear must be between 2000 and 2100.');
    }
    return $year;
}

/**
 * @return list<array<string,mixed>>
 */
function fetchCurriculumRecords(?string $departmentId = null, ?string $status = 'Active'): array
{
    if (!curriculumTableExists()) {
        return array_map(
            static function (array $row): array {
                return [
                    'uid' => '',
                    'departmentId' => '',
                    'departmentName' => '',
                    'majorName' => 'General',
                    'curriculumYear' => (int) $row['curriculumYear'],
                    'isActive' => false,
                    'subjectCount' => (int) $row['subjectCount'],
                    'majorCount' => (int) $row['majorCount'],
                    'minorCount' => (int) $row['minorCount'],
                    'lastCreatedAt' => $row['lastCreatedAt'],
                    'createdAt' => null,
                ];
            },
            fetchLegacyCurriculumSummaries($departmentId, $status)
        );
    }

    $sql = 'SELECT
                c.uid,
                c.departmentId,
                d.name AS departmentName,
                c.majorName,
                c.curriculumYear,
                c.isActive,
                c.createdAt,
                COUNT(s.uid) AS subjectCount,
                SUM(CASE WHEN s.subjectType = \'MAJOR\' THEN 1 ELSE 0 END) AS majorCount,
                SUM(CASE WHEN s.subjectType = \'MINOR\' THEN 1 ELSE 0 END) AS minorCount,
                MAX(s.createdAt) AS lastCreatedAt
            FROM curriculum c
            INNER JOIN department d ON d.uid = c.departmentId
            LEFT JOIN subject s ON s.curriculumId = c.uid';
    $params = [];
    if ($status !== null && $status !== '') {
        $sql .= ' AND (s.uid IS NULL OR s.status = :status)';
        $params[':status'] = $status;
    }
    if ($departmentId !== null && $departmentId !== '') {
        $sql .= ' WHERE c.departmentId = :departmentId';
        $params[':departmentId'] = $departmentId;
    } else {
        $sql .= ' WHERE 1 = 1';
    }
    $sql .= ' GROUP BY c.uid, c.departmentId, d.name, c.majorName, c.curriculumYear, c.isActive, c.createdAt
              ORDER BY c.isActive DESC, c.curriculumYear DESC, c.majorName ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return array_map('mapCurriculumRow', $stmt->fetchAll());
}

/**
 * Legacy fallback when curriculum table is missing.
 *
 * @return list<array{curriculumYear:int,subjectCount:int,majorCount:int,minorCount:int,lastCreatedAt:?string}>
 */
function fetchLegacyCurriculumSummaries(?string $departmentId, ?string $status = 'Active'): array
{
    $sql = 'SELECT
                s.curriculumYear,
                COUNT(*) AS subjectCount,
                SUM(CASE WHEN s.subjectType = \'MAJOR\' THEN 1 ELSE 0 END) AS majorCount,
                SUM(CASE WHEN s.subjectType = \'MINOR\' THEN 1 ELSE 0 END) AS minorCount,
                MAX(s.createdAt) AS lastCreatedAt
            FROM subject s
            WHERE 1 = 1';
    $params = [];
    if ($departmentId !== null && $departmentId !== '') {
        $sql .= ' AND s.departmentId = :departmentId';
        $params[':departmentId'] = $departmentId;
    }
    if ($status !== null && $status !== '') {
        $sql .= ' AND s.status = :status';
        $params[':status'] = $status;
    }
    $sql .= ' GROUP BY s.curriculumYear ORDER BY s.curriculumYear DESC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = [];
    foreach ($stmt->fetchAll() as $row) {
        $rows[] = [
            'curriculumYear' => (int) $row['curriculumYear'],
            'subjectCount' => (int) $row['subjectCount'],
            'majorCount' => (int) $row['majorCount'],
            'minorCount' => (int) $row['minorCount'],
            'lastCreatedAt' => $row['lastCreatedAt'] !== null ? (string) $row['lastCreatedAt'] : null,
        ];
    }
    return $rows;
}

function fetchCurriculumById(string $curriculumId): ?array
{
    if (!curriculumTableExists() || $curriculumId === '') {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT c.uid, c.departmentId, d.name AS departmentName, c.majorName,
                c.curriculumYear, c.isActive, c.createdAt
         FROM curriculum c
         INNER JOIN department d ON d.uid = c.departmentId
         WHERE c.uid = :uid
         LIMIT 1'
    );
    $stmt->execute([':uid' => $curriculumId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $mapped = mapCurriculumRow($row);
    $mapped['subjectCount'] = 0;
    $mapped['majorCount'] = 0;
    $mapped['minorCount'] = 0;
    $mapped['lastCreatedAt'] = null;
    return $mapped;
}

function fetchActiveCurriculumForDepartment(string $departmentId, ?string $majorName = null): ?array
{
    if (!curriculumTableExists() || $departmentId === '') {
        return null;
    }
    $sql = 'SELECT c.uid, c.departmentId, d.name AS departmentName, c.majorName,
                   c.curriculumYear, c.isActive, c.createdAt
            FROM curriculum c
            INNER JOIN department d ON d.uid = c.departmentId
            WHERE c.departmentId = :departmentId AND c.isActive = 1';
    $params = [':departmentId' => $departmentId];
    if ($majorName !== null && $majorName !== '') {
        $sql .= ' AND c.majorName = :majorName';
        $params[':majorName'] = $majorName;
    }
    $sql .= ' ORDER BY c.curriculumYear DESC LIMIT 1';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch();
    return $row ? mapCurriculumRow($row) : null;
}

/**
 * Active (and year-matching) program tracks for schedule generation, e.g. BSIT + BSIT-BA.
 *
 * @return list<array<string,mixed>>
 */
function fetchCurriculaForScheduleCommand(
    string $departmentId,
    ?int $curriculumYear = null,
    ?string $majorName = null
): array {
    if (!curriculumTableExists() || $departmentId === '') {
        return [];
    }

    $sql = 'SELECT c.uid, c.departmentId, d.name AS departmentName, c.majorName,
                   c.curriculumYear, c.isActive, c.createdAt
            FROM curriculum c
            INNER JOIN department d ON d.uid = c.departmentId
            WHERE c.departmentId = :departmentId';
    $params = [':departmentId' => $departmentId];
    if ($curriculumYear !== null && $curriculumYear > 0) {
        $sql .= ' AND c.curriculumYear = :curriculumYear';
        $params[':curriculumYear'] = $curriculumYear;
    }
    if ($majorName !== null && $majorName !== '') {
        $sql .= ' AND c.majorName = :majorName';
        $params[':majorName'] = $majorName;
    } else {
        $sql .= ' AND c.isActive = 1';
    }
    $sql .= ' ORDER BY c.majorName ASC, c.curriculumYear DESC';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    return array_map('mapCurriculumRow', $stmt->fetchAll());
}

/**
 * @return array<string,mixed>
 */
function createCurriculumRecord(array $input): array
{
    if (!curriculumTableExists()) {
        throw new RuntimeException('Curriculum tracks are not available. Run php database/migrate_curriculum_tracks.php.');
    }

    $departmentId = trim((string) ($input['departmentId'] ?? ''));
    if ($departmentId === '') {
        throw new InvalidArgumentException('departmentId is required.');
    }
    $majorName = normalizeCurriculumMajorName((string) ($input['majorName'] ?? ''));
    $curriculumYear = validateCurriculumYear($input['curriculumYear'] ?? 0);
    $setActive = !empty($input['setActive']);

    $dup = db()->prepare(
        'SELECT uid FROM curriculum
         WHERE departmentId = :departmentId
           AND majorName = :majorName
           AND curriculumYear = :curriculumYear
         LIMIT 1'
    );
    $dup->execute([
        ':departmentId' => $departmentId,
        ':majorName' => $majorName,
        ':curriculumYear' => $curriculumYear,
    ]);
    if ($dup->fetchColumn()) {
        throw new InvalidArgumentException(
            'A curriculum for ' . $majorName . ' (' . $curriculumYear . ') already exists in this department.'
        );
    }

    $uid = generateUid();
    $stmt = db()->prepare(
        'INSERT INTO curriculum (uid, departmentId, majorName, curriculumYear, isActive, createdAt)
         VALUES (:uid, :departmentId, :majorName, :curriculumYear, :isActive, NOW())'
    );
    $stmt->execute([
        ':uid' => $uid,
        ':departmentId' => $departmentId,
        ':majorName' => $majorName,
        ':curriculumYear' => $curriculumYear,
        ':isActive' => $setActive ? 1 : 0,
    ]);

    if ($setActive) {
        activateCurriculumRecord($uid, $departmentId, $majorName);
    }

    $created = fetchCurriculumById($uid);
    if ($created === null) {
        throw new RuntimeException('Failed to load created curriculum.');
    }
    return $created;
}

function activateCurriculumRecord(
    string $curriculumId,
    ?string $expectedDepartmentId = null,
    ?string $majorName = null
): array {
    if (!curriculumTableExists()) {
        throw new RuntimeException('Curriculum tracks are not available. Run php database/migrate_curriculum_tracks.php.');
    }

    $curriculum = fetchCurriculumById($curriculumId);
    if ($curriculum === null) {
        throw new InvalidArgumentException('Curriculum not found.');
    }
    if ($expectedDepartmentId !== null && $expectedDepartmentId !== ''
        && $curriculum['departmentId'] !== $expectedDepartmentId) {
        throw new InvalidArgumentException('Curriculum does not belong to this department.');
    }

    $major = $majorName ?? $curriculum['majorName'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $deactivate = $pdo->prepare(
            'UPDATE curriculum SET isActive = 0
             WHERE departmentId = :departmentId AND majorName = :majorName'
        );
        $deactivate->execute([
            ':departmentId' => $curriculum['departmentId'],
            ':majorName' => $major,
        ]);
        $activate = $pdo->prepare('UPDATE curriculum SET isActive = 1 WHERE uid = :uid');
        $activate->execute([':uid' => $curriculumId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $updated = fetchCurriculumById($curriculumId);
    if ($updated === null) {
        throw new RuntimeException('Failed to load activated curriculum.');
    }
    return $updated;
}

function deactivateCurriculumRecord(
    string $curriculumId,
    ?string $expectedDepartmentId = null
): array {
    if (!curriculumTableExists()) {
        throw new RuntimeException('Curriculum tracks are not available. Run php database/migrate_curriculum_tracks.php.');
    }

    $curriculum = fetchCurriculumById($curriculumId);
    if ($curriculum === null) {
        throw new InvalidArgumentException('Curriculum not found.');
    }
    if ($expectedDepartmentId !== null && $expectedDepartmentId !== ''
        && $curriculum['departmentId'] !== $expectedDepartmentId) {
        throw new InvalidArgumentException('Curriculum does not belong to this department.');
    }

    $stmt = db()->prepare('UPDATE curriculum SET isActive = 0 WHERE uid = :uid');
    $stmt->execute([':uid' => $curriculumId]);

    $updated = fetchCurriculumById($curriculumId);
    if ($updated === null) {
        throw new RuntimeException('Failed to load deactivated curriculum.');
    }
    return $updated;
}

/**
 * @return array<string,mixed>
 */
function setCurriculumActiveState(
    string $curriculumId,
    bool $active,
    ?string $expectedDepartmentId = null
): array {
    if ($active) {
        return activateCurriculumRecord($curriculumId, $expectedDepartmentId);
    }

    return deactivateCurriculumRecord($curriculumId, $expectedDepartmentId);
}

function resolveCurriculumSelection(
    ?string $departmentId,
    ?string $curriculumId = null,
    ?int $curriculumYear = null
): ?array {
    if ($curriculumId !== null && $curriculumId !== '') {
        $row = fetchCurriculumById($curriculumId);
        if ($row === null) {
            throw new InvalidArgumentException('Curriculum not found.');
        }
        if ($departmentId !== null && $departmentId !== '' && $row['departmentId'] !== $departmentId) {
            throw new InvalidArgumentException('Curriculum does not belong to this department.');
        }
        return $row;
    }

    if (!curriculumTableExists() || $departmentId === null || $departmentId === '') {
        return null;
    }

    $active = fetchActiveCurriculumForDepartment($departmentId);
    if ($active !== null) {
        return $active;
    }

    if ($curriculumYear !== null && $curriculumYear > 0) {
        $stmt = db()->prepare(
            'SELECT c.uid, c.departmentId, d.name AS departmentName, c.majorName,
                    c.curriculumYear, c.isActive, c.createdAt
             FROM curriculum c
             INNER JOIN department d ON d.uid = c.departmentId
             WHERE c.departmentId = :departmentId AND c.curriculumYear = :curriculumYear
             ORDER BY c.createdAt DESC
             LIMIT 1'
        );
        $stmt->execute([
            ':departmentId' => $departmentId,
            ':curriculumYear' => $curriculumYear,
        ]);
        $row = $stmt->fetch();
        return $row ? mapCurriculumRow($row) : null;
    }

    $list = fetchCurriculumRecords($departmentId);
    return $list[0] ?? null;
}

function findPreviousCurriculumForCompare(array $curriculum, array $allCurricula): ?array
{
    $major = $curriculum['majorName'];
    $year = (int) $curriculum['curriculumYear'];
    $dept = $curriculum['departmentId'];
    $previous = null;
    foreach ($allCurricula as $row) {
        if ($row['departmentId'] !== $dept || $row['majorName'] !== $major) {
            continue;
        }
        $rowYear = (int) $row['curriculumYear'];
        if ($rowYear >= $year) {
            continue;
        }
        if ($previous === null || $rowYear > (int) $previous['curriculumYear']) {
            $previous = $row;
        }
    }
    return $previous;
}

function resolveDefaultCurriculumYearFromActive(string $departmentId, ?string $majorName = null): ?int
{
    if (!curriculumTableExists() || $departmentId === '') {
        return null;
    }
    $active = fetchActiveCurriculumForDepartment($departmentId, $majorName);
    return $active !== null ? (int) $active['curriculumYear'] : null;
}
