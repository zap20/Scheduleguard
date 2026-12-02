<?php

declare(strict_types=1);

/**
 * Align BSIT / BSIT-BA 1st-semester subject codes with CICT-2025 (basis).
 *
 *   php database/sync_first_semester_codes_from_cict2025.php
 */

require_once dirname(__DIR__) . '/config/database.php';

const DEPT_CICT = 'dept-cict';
const CICT_2025_MAJOR = 'CICT';
const CICT_2025_YEAR = 2025;
const TARGET_MAJORS = ['BSIT', 'BSIT-BA'];
const TARGET_YEAR = 2026;
const FIRST_SEM = '1st Semester';

/**
 * Old generic code => CICT-2025 code (1st semester slots only).
 *
 * @var array<string,string>
 */
const CODE_MAP = [
    // 1st Year — 1st Semester
    'GE 1' => 'GE 114',
    'GE 2' => 'GE 115',
    'IT 101' => 'IT 121',
    'IT 102' => 'IT 122',
    'PE 1' => 'PE 111',
    'NSTP 1' => 'NSTP 111',
    // 2nd Year — 1st Semester
    'GE 7' => 'GE 119',
    'GE 8' => 'IT ELEC3',
    'IT 201' => 'IT 221',
    'IT 202' => 'IT 224',
    'IT 203' => 'IT 225',
    'IT 204' => 'IT ELEC2',
    'PE 3' => 'PE 211',
    // 3rd Year — 1st Semester
    'IT 301' => 'IT 321',
    'IT 302' => 'IT 322',
    'IT 303' => 'IT 323',
    'IT 304' => 'IT 227',
    'BA 301' => 'ITST 111',
    // 4th Year — 1st Semester
    'GE 10' => 'GE 116',
    'IT 401' => 'IT 400',
    'IT 402' => 'IT 421',
    'IT 311' => 'IT 411',
    'BA 304' => 'ITST 122',
    'BA 305' => 'IT 324',
];

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function findCurriculumId(PDO $pdo, string $major, int $year): ?string
{
    $stmt = $pdo->prepare(
        'SELECT uid FROM curriculum
         WHERE departmentId = :dept AND majorName = :major AND curriculumYear = :year
         LIMIT 1'
    );
    $stmt->execute([
        ':dept' => DEPT_CICT,
        ':major' => $major,
        ':year' => $year,
    ]);
    $id = $stmt->fetchColumn();
    return $id ? (string) $id : null;
}

function normalizeCode(string $code): string
{
    return strtoupper(trim(preg_replace('/\s+/', ' ', $code) ?? $code));
}

$cict2025Id = findCurriculumId($pdo, CICT_2025_MAJOR, CICT_2025_YEAR);
if ($cict2025Id === null) {
    fwrite(STDERR, "CICT-2025 curriculum not found.\n");
    exit(1);
}

$reference = $pdo->prepare(
    'SELECT code, yearLevel FROM subject
     WHERE curriculumId = :id AND semester = :sem AND status = \'Active\'
     ORDER BY yearLevel, code'
);
$reference->execute([':id' => $cict2025Id, ':sem' => FIRST_SEM]);
$cictCodes = [];
foreach ($reference->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $cictCodes[normalizeCode((string) $row['code'])] = (string) $row['yearLevel'];
}
echo 'CICT-2025 1st-semester reference codes: ' . count($cictCodes) . PHP_EOL;

$updated = 0;
$skipped = 0;
$missing = [];

foreach (TARGET_MAJORS as $major) {
    $curriculumId = findCurriculumId($pdo, $major, TARGET_YEAR);
    if ($curriculumId === null) {
        echo "Skip {$major}: curriculum not found.\n";
        continue;
    }
    echo "\n{$major} " . TARGET_YEAR . " ({$curriculumId}):\n";

    $subjects = $pdo->prepare(
        'SELECT uid, code, title, yearLevel FROM subject
         WHERE curriculumId = :id AND semester = :sem AND status = \'Active\''
    );
    $subjects->execute([':id' => $curriculumId, ':sem' => FIRST_SEM]);

    foreach ($subjects->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $oldCode = (string) $row['code'];
        $oldNorm = normalizeCode($oldCode);
        if (!isset(CODE_MAP[$oldCode]) && !isset(CODE_MAP[$oldNorm])) {
            echo "  keep {$oldCode} ({$row['yearLevel']}) — no mapping\n";
            continue;
        }
        $newCode = CODE_MAP[$oldCode] ?? CODE_MAP[$oldNorm];
        $newNorm = normalizeCode($newCode);

        if ($oldNorm === $newNorm) {
            echo "  ok   {$oldCode}\n";
            $skipped++;
            continue;
        }

        if (!isset($cictCodes[$newNorm])) {
            $missing[] = "{$major}: {$oldCode} → {$newCode} (not in CICT-2025 1st sem)";
            echo "  warn {$oldCode} → {$newCode} — target not in CICT-2025 reference\n";
        }

        $conflict = $pdo->prepare(
            'SELECT uid FROM subject
             WHERE curriculumId = :curriculumId AND UPPER(code) = :code AND uid <> :uid
             LIMIT 1'
        );
        $conflict->execute([
            ':curriculumId' => $curriculumId,
            ':code' => $newNorm,
            ':uid' => $row['uid'],
        ]);
        if ($conflict->fetchColumn()) {
            echo "  fail {$oldCode} → {$newCode} — code already used in this curriculum\n";
            continue;
        }

        $upd = $pdo->prepare('UPDATE subject SET code = :code WHERE uid = :uid');
        $upd->execute([':code' => $newCode, ':uid' => $row['uid']]);
        echo "  rename {$oldCode} → {$newCode} ({$row['title']})\n";
        $updated++;
    }
}

echo "\nUpdated {$updated} subject code(s); {$skipped} already matched.\n";
if ($missing !== []) {
    echo "Warnings:\n";
    foreach ($missing as $line) {
        echo "  - {$line}\n";
    }
}

echo "\n1st-semester codes not mapped (no CICT-2025 equivalent listed):\n";
echo "  - GE 3 (1st Year) — CICT-2025 uses IT 123 / IT 326 for other 1st-year slots\n";
echo "  - GE 8 (2nd Year) — CICT-2025 uses IT ELEC3 for the remaining slot\n";

echo "\nDone.\n";
