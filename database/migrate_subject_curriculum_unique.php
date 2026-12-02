<?php

declare(strict_types=1);

/**
 * Allow the same subject code in different curriculum tracks.
 *
 *   php database/migrate_subject_curriculum_unique.php
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$exists = static function (PDO $pdo, string $index): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = \'subject\'
           AND INDEX_NAME = :index'
    );
    $stmt->execute([':index' => $index]);
    return (int) $stmt->fetchColumn() > 0;
};

if ($exists($pdo, 'uq_subject_dept_code_year')) {
    $pdo->exec('ALTER TABLE subject DROP INDEX uq_subject_dept_code_year');
    echo "Dropped uq_subject_dept_code_year.\n";
} else {
    echo "uq_subject_dept_code_year already removed.\n";
}

if (!$exists($pdo, 'uq_subject_curriculum_code')) {
    try {
        $pdo->exec('ALTER TABLE subject ADD UNIQUE KEY uq_subject_curriculum_code (curriculumId, code)');
        echo "Added uq_subject_curriculum_code.\n";
    } catch (Throwable $e) {
        echo "Could not add uq_subject_curriculum_code: " . $e->getMessage() . "\n";
    }
} else {
    echo "uq_subject_curriculum_code already exists.\n";
}

echo "Subject curriculum uniqueness migration complete.\n";
