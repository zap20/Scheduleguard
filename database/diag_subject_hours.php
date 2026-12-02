<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/Subject.php';

$codes = ['IT 121', 'IT 122', 'IT 123', 'GE 114', 'GE 115', 'GE 3', 'PE 111', 'NSTP 111'];
foreach ($codes as $code) {
    $stmt = db()->prepare(
        'SELECT code, title, yearLevel, semester, lectureHours, labHours, labSessionCount,
                preferredRoomType, gymOnly, requiresRoom, status
         FROM subject
         WHERE UPPER(code) = :code
         ORDER BY curriculumYear DESC, createdAt DESC'
    );
    $stmt->execute([':code' => strtoupper($code)]);
    $rows = $stmt->fetchAll();
    echo $code . ' rows=' . count($rows) . PHP_EOL;
    foreach ($rows as $row) {
        echo sprintf(
            "  %s | %s | lec=%s lab=%s split=%s gym=%s room=%s pref=%s | %s\n",
            $row['yearLevel'],
            $row['semester'],
            $row['lectureHours'],
            $row['labHours'],
            $row['labSessionCount'],
            $row['gymOnly'],
            $row['requiresRoom'],
            $row['preferredRoomType'],
            $row['title']
        );
        $mapped = mapSubjectRow($row + [
            'departmentId' => '',
            'departmentName' => '',
            'servingDepartmentName' => '',
            'curriculumYear' => 2026,
            'uid' => 'tmp',
            'createdAt' => '',
        ]);
        foreach (expandSubjectIntoSessions($mapped + ['uid' => 'tmp-' . $code]) as $s) {
            echo sprintf(
                "    session %s %s %dmin room=%s\n",
                $s['sessionKind'],
                $s['preferredRoomType'],
                $s['durationMinutes'],
                $s['requiresRoom'] ? 'yes' : 'no'
            );
        }
    }
}
