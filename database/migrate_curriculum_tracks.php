<?php

declare(strict_types=1);

/**
 * Curriculum tracks (major/program variants) + active curriculum per major.
 *
 *   php database/migrate_curriculum_tracks.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function migColumnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = :table
           AND COLUMN_NAME = :column'
    );
    $stmt->execute([':table' => $table, ':column' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function migTableExists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = :table'
    );
    $stmt->execute([':table' => $table]);
    return (int) $stmt->fetchColumn() > 0;
}

function migIndexExists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = :table
           AND INDEX_NAME = :index'
    );
    $stmt->execute([':table' => $table, ':index' => $index]);
    return (int) $stmt->fetchColumn() > 0;
}

if (!migTableExists($pdo, 'curriculum')) {
    $pdo->exec(
        "CREATE TABLE curriculum (
          uid VARCHAR(36) NOT NULL,
          departmentId VARCHAR(36) NOT NULL,
          majorName VARCHAR(100) NOT NULL,
          curriculumYear SMALLINT UNSIGNED NOT NULL,
          isActive TINYINT(1) NOT NULL DEFAULT 0,
          createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (uid),
          UNIQUE KEY uq_curriculum_dept_major_year (departmentId, majorName, curriculumYear),
          KEY idx_curriculum_department (departmentId),
          KEY idx_curriculum_active (departmentId, majorName, isActive),
          CONSTRAINT fk_curriculum_department
            FOREIGN KEY (departmentId) REFERENCES department (uid)
            ON UPDATE CASCADE
            ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    echo "Created curriculum table.\n";
} else {
    echo "curriculum table already exists.\n";
}

if (!migColumnExists($pdo, 'subject', 'curriculumId')) {
    $pdo->exec(
        "ALTER TABLE subject
         ADD COLUMN curriculumId VARCHAR(36) NULL AFTER curriculumYear,
         ADD KEY idx_subject_curriculum (curriculumId)"
    );
    echo "Added subject.curriculumId.\n";
} else {
    echo "subject.curriculumId already exists.\n";
}

$fkCurriculum = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'subject'
       AND CONSTRAINT_NAME = 'fk_subject_curriculum'
       AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
)->fetchColumn();

if ($fkCurriculum === 0 && migColumnExists($pdo, 'subject', 'curriculumId')) {
    try {
        $pdo->exec(
            'ALTER TABLE subject
             ADD CONSTRAINT fk_subject_curriculum
               FOREIGN KEY (curriculumId) REFERENCES curriculum (uid)
               ON UPDATE CASCADE
               ON DELETE RESTRICT'
        );
        echo "Added fk_subject_curriculum.\n";
    } catch (Throwable $e) {
        echo "Could not add fk_subject_curriculum yet: " . $e->getMessage() . "\n";
    }
}

// Backfill curriculum rows from existing subjects (one default major per dept/year).
$groups = $pdo->query(
    'SELECT s.departmentId, s.curriculumYear, d.name AS departmentName,
            COUNT(*) AS subjectCount, MAX(s.createdAt) AS lastCreatedAt
     FROM subject s
     INNER JOIN department d ON d.uid = s.departmentId
     GROUP BY s.departmentId, s.curriculumYear, d.name
     ORDER BY s.departmentId, s.curriculumYear'
)->fetchAll(PDO::FETCH_ASSOC);

$findCurriculum = $pdo->prepare(
    'SELECT uid FROM curriculum
     WHERE departmentId = :departmentId
       AND majorName = :majorName
       AND curriculumYear = :curriculumYear
     LIMIT 1'
);
$insertCurriculum = $pdo->prepare(
    'INSERT INTO curriculum (uid, departmentId, majorName, curriculumYear, isActive, createdAt)
     VALUES (:uid, :departmentId, :majorName, :curriculumYear, 0, :createdAt)'
);
$linkSubject = $pdo->prepare(
    'UPDATE subject
     SET curriculumId = :curriculumId
     WHERE departmentId = :departmentId
       AND curriculumYear = :curriculumYear
       AND (curriculumId IS NULL OR curriculumId = \'\')'
);

$createdCurricula = 0;
$linkedSubjects = 0;
$activeSet = [];

foreach ($groups as $group) {
    $departmentId = (string) $group['departmentId'];
    $year = (int) $group['curriculumYear'];
    $deptName = trim((string) $group['departmentName']);
    $majorName = $deptName !== '' ? $deptName : 'General';

    $findCurriculum->execute([
        ':departmentId' => $departmentId,
        ':majorName' => $majorName,
        ':curriculumYear' => $year,
    ]);
    $curriculumId = $findCurriculum->fetchColumn();
    if (!$curriculumId) {
        $curriculumId = sprintf('cur-%s', bin2hex(random_bytes(8)));
        $insertCurriculum->execute([
            ':uid' => $curriculumId,
            ':departmentId' => $departmentId,
            ':majorName' => $majorName,
            ':curriculumYear' => $year,
            ':createdAt' => $group['lastCreatedAt'] ?? date('Y-m-d H:i:s'),
        ]);
        $createdCurricula++;
    }

    $linkSubject->execute([
        ':curriculumId' => $curriculumId,
        ':departmentId' => $departmentId,
        ':curriculumYear' => $year,
    ]);
    $linkedSubjects += $linkSubject->rowCount();

    $activeKey = $departmentId . '|' . $majorName;
    if (!isset($activeSet[$activeKey]) || $year > $activeSet[$activeKey]['year']) {
        $activeSet[$activeKey] = [
            'year' => $year,
            'curriculumId' => (string) $curriculumId,
            'departmentId' => $departmentId,
            'majorName' => $majorName,
        ];
    }
}

echo "Backfill: {$createdCurricula} curriculum row(s) created; {$linkedSubjects} subject(s) linked.\n";

$deactivate = $pdo->prepare(
    'UPDATE curriculum SET isActive = 0 WHERE departmentId = :departmentId AND majorName = :majorName'
);
$activate = $pdo->prepare('UPDATE curriculum SET isActive = 1 WHERE uid = :uid');
foreach ($activeSet as $entry) {
    $deactivate->execute([
        ':departmentId' => $entry['departmentId'],
        ':majorName' => $entry['majorName'],
    ]);
    $activate->execute([':uid' => $entry['curriculumId']]);
}
echo 'Set newest curriculum active for ' . count($activeSet) . " department/major group(s).\n";

if (migIndexExists($pdo, 'subject', 'uq_subject_curriculum_code')) {
    echo "uq_subject_curriculum_code already exists.\n";
} else {
    try {
        $pdo->exec(
            'ALTER TABLE subject
             ADD UNIQUE KEY uq_subject_curriculum_code (curriculumId, code)'
        );
        echo "Added uq_subject_curriculum_code.\n";
    } catch (Throwable $e) {
        echo "Could not add uq_subject_curriculum_code: " . $e->getMessage() . "\n";
    }
}

echo "Curriculum tracks migration complete.\n";
