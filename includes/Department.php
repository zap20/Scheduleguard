<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/helpers.php';

/**
 * @return list<array{uid:string,name:string}>
 */
function fetchDepartments(): array
{
    $stmt = db()->query(
        'SELECT uid, name FROM department ORDER BY name ASC'
    );
    return array_map(static function (array $row): array {
        return [
            'uid' => (string) $row['uid'],
            'name' => (string) $row['name'],
        ];
    }, $stmt->fetchAll());
}

/**
 * Find a department by exact name (case-insensitive), or create it.
 *
 * @return array{uid:string,name:string,created:bool}
 */
function findOrCreateDepartmentByName(string $name): array
{
    $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
    if ($name === '') {
        throw new InvalidArgumentException('Department name is required.');
    }
    if (strlen($name) > 150) {
        throw new InvalidArgumentException('Department name must be 150 characters or fewer.');
    }

    $stmt = db()->prepare(
        'SELECT uid, name FROM department WHERE LOWER(name) = LOWER(:name) LIMIT 1'
    );
    $stmt->execute([':name' => $name]);
    $row = $stmt->fetch();
    if ($row) {
        return [
            'uid' => (string) $row['uid'],
            'name' => (string) $row['name'],
            'created' => false,
        ];
    }

    $uid = generateUid();
    // Preserve the user's casing for new departments.
    $insert = db()->prepare(
        'INSERT INTO department (uid, name, createdAt) VALUES (:uid, :name, NOW())'
    );
    try {
        $insert->execute([
            ':uid' => $uid,
            ':name' => $name,
        ]);
    } catch (PDOException $e) {
        // Race on unique name — re-fetch.
        $stmt->execute([':name' => $name]);
        $row = $stmt->fetch();
        if ($row) {
            return [
                'uid' => (string) $row['uid'],
                'name' => (string) $row['name'],
                'created' => false,
            ];
        }
        throw $e;
    }

    return [
        'uid' => $uid,
        'name' => $name,
        'created' => true,
    ];
}

/**
 * Departments (colleges): list with counts, create, rename and switch
 * Active / Inactive. Managed by HR on departments.html. Departments are never
 * deleted here, because users, subjects and schedules point at them; an
 * Inactive one keeps its records and is left out of department pickers.
 */

const DEPARTMENT_STATUSES = ['Active', 'Inactive'];

/**
 * @return list<array<string,mixed>>
 */
function fetchDepartmentsWithCounts(): array
{
    $rows = db()->query(
        "SELECT d.uid, d.name, d.status, d.createdAt,
                (SELECT COUNT(*) FROM departmentUser du
                   INNER JOIN `user` u ON u.uid = du.userId
                  WHERE du.departmentId = d.uid AND u.role = 'Faculty') AS facultyCount,
                (SELECT COUNT(*) FROM departmentUser du
                   INNER JOIN `user` u ON u.uid = du.userId
                  WHERE du.departmentId = d.uid AND u.role = 'Student') AS studentCount,
                (SELECT COUNT(*) FROM departmentUser du
                   INNER JOIN `user` u ON u.uid = du.userId
                  WHERE du.departmentId = d.uid AND u.role NOT IN ('Faculty', 'Student')) AS staffCount,
                (SELECT COUNT(*) FROM subject s WHERE s.departmentId = d.uid) AS subjectCount
         FROM department d
         ORDER BY d.name ASC"
    )->fetchAll();

    return array_map('mapDepartmentRow', $rows);
}

/**
 * @return array<string,mixed>
 */
function mapDepartmentRow(array $row): array
{
    return [
        'uid' => (string) $row['uid'],
        'name' => (string) $row['name'],
        'status' => (string) ($row['status'] ?? 'Active'),
        'createdAt' => (string) ($row['createdAt'] ?? ''),
        'facultyCount' => (int) ($row['facultyCount'] ?? 0),
        'studentCount' => (int) ($row['studentCount'] ?? 0),
        'staffCount' => (int) ($row['staffCount'] ?? 0),
        'subjectCount' => (int) ($row['subjectCount'] ?? 0),
    ];
}

/**
 * @return array<string,mixed>|null
 */
function fetchDepartmentById(string $uid): ?array
{
    foreach (fetchDepartmentsWithCounts() as $dept) {
        if ($dept['uid'] === $uid) {
            return $dept;
        }
    }

    return null;
}

function normalizeDepartmentName(string $name): string
{
    $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
    if ($name === '') {
        throw new InvalidArgumentException('Department name is required.');
    }
    if (mb_strlen($name) > 150) {
        throw new InvalidArgumentException('Department name must be 150 characters or fewer.');
    }

    return $name;
}

function assertDepartmentNameFree(string $name, ?string $exceptUid = null): void
{
    $stmt = db()->prepare(
        'SELECT uid FROM department WHERE LOWER(name) = LOWER(:name)'
        . ($exceptUid !== null ? ' AND uid <> :uid' : '')
        . ' LIMIT 1'
    );
    $params = [':name' => $name];
    if ($exceptUid !== null) {
        $params[':uid'] = $exceptUid;
    }
    $stmt->execute($params);
    if ($stmt->fetchColumn() !== false) {
        throw new InvalidArgumentException(sprintf('A department named "%s" already exists.', $name));
    }
}

/**
 * @return array<string,mixed>
 */
function createDepartment(string $name): array
{
    $name = normalizeDepartmentName($name);
    assertDepartmentNameFree($name);

    $uid = generateUid();
    $stmt = db()->prepare(
        "INSERT INTO department (uid, name, status, createdAt) VALUES (:uid, :name, 'Active', NOW())"
    );
    $stmt->execute([':uid' => $uid, ':name' => $name]);

    return fetchDepartmentById($uid) ?? ['uid' => $uid, 'name' => $name, 'status' => 'Active'];
}

/**
 * @param array<string,mixed> $changes name and/or status
 * @return array{before:array<string,mixed>,after:array<string,mixed>}
 */
function updateDepartment(string $uid, array $changes): array
{
    $before = fetchDepartmentById($uid);
    if ($before === null) {
        throw new InvalidArgumentException('Department not found.');
    }

    $name = $before['name'];
    if (array_key_exists('name', $changes)) {
        $name = normalizeDepartmentName((string) $changes['name']);
        if ($name !== $before['name']) {
            assertDepartmentNameFree($name, $uid);
        }
    }

    $status = $before['status'];
    if (array_key_exists('status', $changes)) {
        $status = trim((string) $changes['status']);
        if (!in_array($status, DEPARTMENT_STATUSES, true)) {
            throw new InvalidArgumentException('Status must be Active or Inactive.');
        }
    }

    $stmt = db()->prepare('UPDATE department SET name = :name, status = :status WHERE uid = :uid');
    $stmt->execute([':name' => $name, ':status' => $status, ':uid' => $uid]);

    return ['before' => $before, 'after' => fetchDepartmentById($uid) ?? $before];
}
