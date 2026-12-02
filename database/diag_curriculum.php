<?php
require_once dirname(__DIR__) . '/config/database.php';
$pdo = db();
echo "Departments:\n";
foreach ($pdo->query('SELECT uid, name FROM department ORDER BY name') as $r) {
    echo "  {$r['uid']} | {$r['name']}\n";
}
echo "\nCurricula:\n";
foreach ($pdo->query('SELECT uid, departmentId, majorName, curriculumYear, isActive FROM curriculum ORDER BY majorName, curriculumYear DESC') as $r) {
    echo "  {$r['uid']} | {$r['majorName']} | {$r['curriculumYear']} | active={$r['isActive']} | dept={$r['departmentId']}\n";
}
echo "\nSubject counts by curriculumId:\n";
foreach ($pdo->query('SELECT curriculumId, COUNT(*) c FROM subject GROUP BY curriculumId') as $r) {
    echo "  {$r['curriculumId']} | {$r['c']}\n";
}
