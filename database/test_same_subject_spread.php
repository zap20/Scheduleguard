<?php

declare(strict_types=1);

/**
 * Same-subject offerings across blocks must be time-staggered so one faculty
 * can compose at least regular min load (8) of that subject.
 *
 *   php database/test_same_subject_spread.php
 */

require_once dirname(__DIR__) . '/includes/ScheduleOptimizer.php';

$subjects = [
    [
        'uid' => 'subj-it322-a',
        'code' => 'IT 322',
        'title' => 'Systems Integration and Architecture',
        'units' => 3.0,
        'yearLevel' => '3rd Year',
        'semester' => '1st Semester',
        'lectureHours' => 2.0,
        'labHours' => 3.0,
        'preferredRoomType' => 'LECTURE',
    ],
    [
        'uid' => 'subj-it323',
        'code' => 'IT 323',
        'title' => 'Applications Development',
        'units' => 3.0,
        'yearLevel' => '3rd Year',
        'semester' => '1st Semester',
        'lectureHours' => 3.0,
        'labHours' => 0.0,
        'preferredRoomType' => 'LECTURE',
    ],
];

$faculty = [
    ['uid' => 'fac-1', 'fullName' => 'Ana Reyes'],
];

$rooms = [
    ['uid' => 'mst-301', 'name' => '301', 'building' => 'MST', 'capacity' => 40, 'roomType' => 'LECTURE', 'label' => 'MST / 301'],
    ['uid' => 'mst-302', 'name' => '302', 'building' => 'MST', 'capacity' => 40, 'roomType' => 'LECTURE', 'label' => 'MST / 302'],
    ['uid' => 'mst-303', 'name' => '303', 'building' => 'MST', 'capacity' => 40, 'roomType' => 'LECTURE', 'label' => 'MST / 303'],
    ['uid' => 'cl-1', 'name' => 'CL1', 'building' => 'CICT', 'capacity' => 40, 'roomType' => 'LAB', 'label' => 'CICT / CL1'],
    ['uid' => 'cl-2', 'name' => 'CL2', 'building' => 'CICT', 'capacity' => 40, 'roomType' => 'LAB', 'label' => 'CICT / CL2'],
    ['uid' => 'cl-3', 'name' => 'CL3', 'building' => 'CICT', 'capacity' => 40, 'roomType' => 'LAB', 'label' => 'CICT / CL3'],
];

$reserved = [];
$blocks = [];
$blockCount = 6;

for ($b = 0; $b < $blockCount; $b++) {
    $result = generateScheduleOptions([
        'departmentId' => 'dept-comp',
        'yearLevel' => '3rd Year',
        'semester' => '1st Semester',
        'subjects' => $subjects,
        'faculty' => $faculty,
        'rooms' => $rooms,
        'expectedHeadcount' => 32,
        'optionCount' => 1,
        'greedy' => true,
        'seed' => 2000 + ($b * 17),
        'reservedAssignments' => $reserved,
        'allowedDays' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
    ]);
    $opt = $result['options'][0] ?? null;
    if ($opt === null) {
        fwrite(STDERR, "FAIL: block " . ($b + 1) . " produced no option\n");
        exit(1);
    }
    $assignments = array_values($opt['assignments'] ?? []);
    if ($assignments === []) {
        fwrite(STDERR, "FAIL: block " . ($b + 1) . " has no assignments\n");
        exit(1);
    }
    $blocks[] = $opt;
    foreach ($assignments as $row) {
        $reserved[] = $row;
    }
}

$packScore = optimizerPlanFacultyPackScore($blocks);
$offerings = [];
foreach ($blocks as $blockIndex => $block) {
    $meetings = [];
    foreach ($block['assignments'] as $row) {
        if (optimizerNormalizedSubjectCode($row) !== 'IT 322') {
            continue;
        }
        $meetings[] = $row;
        echo sprintf(
            "Block %d  IT 322  %-10s %s–%s  %s\n",
            $blockIndex + 1,
            $row['day'],
            $row['startTime'],
            $row['endTime'],
            $row['roomLabel']
        );
    }
    $minutes = 0;
    foreach ($meetings as $meet) {
        $minutes += max(0, optimizerMinutes((string) $meet['endTime']) - optimizerMinutes((string) $meet['startTime']));
    }
    $offerings[] = [
        'load' => subjectTeachingLoadFromHours($minutes / 60.0, 0.0),
        'meetings' => $meetings,
    ];
}

$packed = optimizerPackOfferingsLoad($offerings);
$target = optimizerFacultyPackTargetLoad();
echo sprintf(
    "\nIT 322 offerings=%d  packed load=%.2f  target=%.2f  plan pack score=%.3f\n",
    count($offerings),
    $packed,
    $target,
    $packScore
);

if ($packed + 1e-9 < $target) {
    fwrite(STDERR, "FAIL: same-subject offerings cannot compose {$target} load (packed {$packed})\n");
    exit(1);
}

echo "PASS: same-subject IT 322 meetings are staggered enough for one faculty to take {$target} load.\n";
