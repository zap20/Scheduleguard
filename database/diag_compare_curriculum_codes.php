<?php
require_once dirname(__DIR__) . '/config/database.php';
$pdo = db();

$cur2025 = $pdo->query(
    "SELECT uid FROM curriculum WHERE majorName = 'CICT' AND curriculumYear = 2025 LIMIT 1"
)->fetchColumn();

echo "CICT 2025 curriculum: {$cur2025}\n\n";

if ($cur2025) {
    $rows = $pdo->prepare(
        'SELECT code, title, yearLevel, semester, units FROM subject
         WHERE curriculumId = :id AND status = \'Active\'
         ORDER BY FIELD(yearLevel, \'1st Year\', \'2nd Year\', \'3rd Year\', \'4th Year\'),
                  FIELD(semester, \'1st Semester\', \'2nd Semester\', \'Summer\'), code'
    );
    $rows->execute([':id' => $cur2025]);
    echo "CICT-2025 subjects (" . $rows->rowCount() . "):\n";
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        echo "  {$r['yearLevel']} | {$r['semester']} | {$r['code']} | {$r['title']} | {$r['units']}\n";
    }
}

foreach (['BSIT', 'BSIT-BA'] as $major) {
    $cid = $pdo->prepare(
        'SELECT uid FROM curriculum WHERE majorName = :m AND curriculumYear = 2026 LIMIT 1'
    );
    $cid->execute([':m' => $major]);
    $id = $cid->fetchColumn();
    if (!$id) continue;
    echo "\n{$major} 2026 ({$id}):\n";
    $s = $pdo->prepare(
        'SELECT code, title, yearLevel, semester FROM subject WHERE curriculumId = :id ORDER BY code'
    );
    $s->execute([':id' => $id]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        echo "  {$r['code']} | {$r['title']}\n";
    }
}
