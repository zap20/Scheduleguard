<?php

declare(strict_types=1);

/**
 * AI-based schedule optimization engine (Objective 3).
 *
 * generateScheduleOptions() returns ranked, conflict-free candidate options
 * WITHOUT writing to the schedule table. Confirmation (Script 3) persists rows.
 *
 * Scoring heuristics (higher is better):
 *   - room utilization efficiency (minimize wasted capacity)
 *   - balanced faculty load
 *   - minimal gaps in the student day
 *   - same-subject offerings staggered so one faculty can pack regular min load
 */

require_once __DIR__ . '/Subject.php';
require_once __DIR__ . '/Schedule.php';
require_once __DIR__ . '/Room.php';
require_once __DIR__ . '/SystemSettings.php';

const OPTIMIZER_DAYS = [
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
    'Sunday',
];

/** Operating day window for AI placement (inclusive start, exclusive end). */
const OPTIMIZER_DAY_START_MINUTES = 7 * 60;  // 7:00 AM
const OPTIMIZER_DAY_END_MINUTES = 21 * 60;   // 9:00 PM

/** Noon break: at least 30 minutes, prefer a full hour. */
const OPTIMIZER_LUNCH_START_MINUTES = 12 * 60;
const OPTIMIZER_LUNCH_MIN_END_MINUTES = 12 * 60 + 30;
const OPTIMIZER_LUNCH_PREFERRED_END_MINUTES = 13 * 60;

/** Legacy labelled 90-minute examples spanning the day window. */
const OPTIMIZER_SLOTS = [
    ['07:00', '08:30'],
    ['08:30', '10:00'],
    ['10:00', '11:30'],
    ['13:00', '14:30'],
    ['14:30', '16:00'],
    ['16:00', '17:30'],
    ['17:30', '19:00'],
    ['19:00', '20:30'],
];

/**
 * Generate ranked conflict-free schedule options.
 *
 * @param array{
 *   departmentId:string,
 *   yearLevel:string,
 *   semester:string,
 *   subjects:list<array<string,mixed>>,
 *   faculty:list<array<string,mixed>>,
 *   rooms:list<array<string,mixed>>,
 *   blocks?:list<array<string,mixed>>,
 *   expectedHeadcount?:int,
 *   optionCount?:int,
 *   populationSize?:int,
 *   generations?:int,
 *   seed?:int|null
 * } $input
 * @return array{
 *   departmentId:string,
 *   yearLevel:string,
 *   semester:string,
 *   expectedHeadcount:int,
 *   options:list<array<string,mixed>>
 * }
 */
function generateScheduleOptions(array $input): array
{
    $departmentId = trim((string) ($input['departmentId'] ?? ''));
    $yearLevel = trim((string) ($input['yearLevel'] ?? ''));
    $semester = trim((string) ($input['semester'] ?? ''));
    $subjects = array_values($input['subjects'] ?? []);
    $faculty = array_values($input['faculty'] ?? []);
    $rooms = array_values($input['rooms'] ?? []);
    $blocks = array_values($input['blocks'] ?? []);
    $optionCount = max(1, (int) ($input['optionCount'] ?? 3));
    $greedy = !empty($input['greedy']);
    $populationSize = $greedy
        ? 1
        : max(20, (int) ($input['populationSize'] ?? 48));
    $generations = $greedy
        ? 1
        : max(10, (int) ($input['generations'] ?? 60));
    $seed = $input['seed'] ?? null;
    $dayCount = isset($input['dayCount']) && $input['dayCount'] !== null
        ? max(1, min(7, (int) $input['dayCount']))
        : null;
    $allowedDays = null;
    if (!empty($input['allowedDays']) && is_array($input['allowedDays'])) {
        $allowedDays = [];
        foreach ($input['allowedDays'] as $day) {
            $day = trim((string) $day);
            if ($day !== '') {
                $allowedDays[] = $day;
            }
        }
        if ($allowedDays === []) {
            $allowedDays = null;
        } else {
            $dayCount = count($allowedDays);
        }
    }
    $systemDays = systemAllowedScheduleDays();
    if ($allowedDays === null) {
        $allowedDays = $systemDays;
        if ($dayCount !== null && $dayCount > 0) {
            $allowedDays = array_slice($allowedDays, 0, min($dayCount, count($allowedDays)));
        }
        $dayCount = count($allowedDays);
    } else {
        $allowedDays = array_values(array_filter(
            $allowedDays,
            static function (string $day) use ($systemDays): bool {
                foreach ($systemDays as $canonical) {
                    if (strcasecmp($day, $canonical) === 0) {
                        return true;
                    }
                }
                return false;
            }
        ));
        if ($allowedDays === []) {
            $allowedDays = $systemDays;
        }
        $dayCount = count($allowedDays);
    }

    $reservedAssignments = array_values($input['reservedAssignments'] ?? []);
    $excludeSaturday = !empty($input['excludeSaturday']);
    if ($excludeSaturday) {
        if ($allowedDays === null) {
            $allowedDays = array_values(array_filter(
                $systemDays,
                static fn (string $d): bool => $d !== 'Saturday'
            ));
        } else {
            $allowedDays = array_values(array_filter(
                $allowedDays,
                static fn (string $d): bool => strcasecmp($d, 'Saturday') !== 0
            ));
        }
        if ($allowedDays === []) {
            throw new InvalidArgumentException('SDA blocks cannot use Saturday. Choose other meeting days.');
        }
        $dayCount = count($allowedDays);
    }

    if ($departmentId === '') {
        throw new InvalidArgumentException('departmentId is required.');
    }
    if (!in_array($yearLevel, SUBJECT_YEAR_LEVELS, true)) {
        throw new InvalidArgumentException('yearLevel must be one of: ' . implode(', ', SUBJECT_YEAR_LEVELS));
    }
    if (!in_array($semester, SUBJECT_SEMESTERS, true)) {
        throw new InvalidArgumentException('semester must be one of: ' . implode(', ', SUBJECT_SEMESTERS));
    }
    if ($subjects === []) {
        throw new InvalidArgumentException('At least one subject is required.');
    }
    // Expand major/minor lec+lab into discrete sessions (supports lab day-splits).
    $sessionUnits = [];
    $needsAnyRoom = false;
    foreach ($subjects as $subject) {
        foreach (expandSubjectIntoSessions($subject) as $session) {
            $sessionUnits[] = $session;
            if (($session['requiresRoom'] ?? true) !== false
                && strtoupper((string) ($session['preferredRoomType'] ?? '')) !== 'NONE'
            ) {
                $needsAnyRoom = true;
            }
        }
    }
    $subjects = optimizerPlaceWindowedSessionsFirst(
        optimizerPrioritizeSessionsForSpread($sessionUnits, $reservedAssignments)
    );

    if ($needsAnyRoom && $rooms === []) {
        throw new InvalidArgumentException('At least one room is required.');
    }

    $expectedHeadcount = isset($input['expectedHeadcount'])
        ? max(1, (int) $input['expectedHeadcount'])
        : max(1, optimizerEstimateHeadcount($faculty, $rooms, $blocks));
    $maxRoomCap = 0;
    foreach ($rooms as $room) {
        $maxRoomCap = max($maxRoomCap, (int) ($room['capacity'] ?? 0));
    }
    if ($maxRoomCap > 0 && $expectedHeadcount > $maxRoomCap) {
        $expectedHeadcount = $maxRoomCap;
    }

    if ($seed !== null) {
        mt_srand((int) $seed);
    }

    $durations = [];
    foreach ($subjects as $session) {
        $durations[max(30, (int) ($session['durationMinutes'] ?? 90))] = true;
        $collapse = (int) ($session['collapseDurationMinutes'] ?? 0);
        if ($collapse >= 30) {
            $durations[$collapse] = true;
        }
    }
    $slotCatalog = optimizerBuildSlotCatalog(
        $dayCount,
        $allowedDays,
        array_keys($durations) !== [] ? array_map('intval', array_keys($durations)) : [90],
        isset($input['dayStartMinutes']) && $input['dayStartMinutes'] !== null
            ? (int) $input['dayStartMinutes']
            : null
    );
    if ($slotCatalog === []) {
        throw new InvalidArgumentException('No time slots available for the requested day range.');
    }

    $elite = [];
    $repairLimit = $greedy ? 6 : 200;
    if ($greedy) {
        for ($try = 0; $try < 2 && $elite === []; $try++) {
            $chrome = optimizerRandomChromosome(
                $subjects,
                $faculty,
                $rooms,
                $slotCatalog,
                $expectedHeadcount,
                $reservedAssignments
            );
            $chrome = optimizerRepair(
                $chrome,
                $subjects,
                $faculty,
                $rooms,
                $slotCatalog,
                $expectedHeadcount,
                $reservedAssignments,
                3
            );
            $eval = optimizerEvaluate(
                $chrome,
                $subjects,
                $faculty,
                $rooms,
                $expectedHeadcount,
                $reservedAssignments
            );
            if ($eval['conflictFree'] && optimizerChromeHasValidRooms($chrome, $rooms, $subjects)) {
                $elite[optimizerSignature($chrome)] = ['chromosome' => $chrome, 'eval' => $eval];
            }
        }
        $ranked = array_values($elite);
    } else {
        $population = [];
        for ($i = 0; $i < $populationSize; $i++) {
            $population[] = optimizerRandomChromosome(
                $subjects,
                $faculty,
                $rooms,
                $slotCatalog,
                $expectedHeadcount,
                $reservedAssignments
            );
        }

        for ($gen = 0; $gen < $generations; $gen++) {
            $scored = [];
            foreach ($population as $chrome) {
                $eval = optimizerEvaluate(
                    $chrome,
                    $subjects,
                    $faculty,
                    $rooms,
                    $expectedHeadcount,
                    $reservedAssignments
                );
                $scored[] = ['chromosome' => $chrome, 'eval' => $eval];
            }

            usort($scored, static function (array $a, array $b): int {
                return $b['eval']['total'] <=> $a['eval']['total'];
            });

            foreach ($scored as $item) {
                if (!$item['eval']['conflictFree']
                    || !optimizerChromeHasValidRooms($item['chromosome'], $rooms, $subjects)
                ) {
                    continue;
                }
                $sig = optimizerSignature($item['chromosome']);
                if (!isset($elite[$sig])) {
                    $elite[$sig] = $item;
                }
            }

            $next = [];
            $keep = (int) max(4, floor($populationSize / 2));
            for ($i = 0; $i < $keep && $i < count($scored); $i++) {
                $next[] = $scored[$i]['chromosome'];
            }
            while (count($next) < $populationSize) {
                $p1 = $scored[mt_rand(0, min(count($scored), $keep) - 1)]['chromosome'];
                $p2 = $scored[mt_rand(0, min(count($scored), $keep) - 1)]['chromosome'];
                $child = optimizerCrossover($p1, $p2);
                if (mt_rand(0, 100) < 35) {
                    $child = optimizerMutate(
                        $child,
                        $faculty,
                        $rooms,
                        $slotCatalog,
                        $expectedHeadcount,
                        $reservedAssignments,
                        $subjects
                    );
                }
                $next[] = $child;
            }
            for ($i = 0; $i < 3; $i++) {
                $next[mt_rand(0, count($next) - 1)] = optimizerRandomChromosome(
                    $subjects,
                    $faculty,
                    $rooms,
                    $slotCatalog,
                    $expectedHeadcount,
                    $reservedAssignments
                );
            }
            $population = $next;
        }

        foreach ($population as $chrome) {
            $eval = optimizerEvaluate(
                $chrome,
                $subjects,
                $faculty,
                $rooms,
                $expectedHeadcount,
                $reservedAssignments
            );
            if (!$eval['conflictFree'] || !optimizerChromeHasValidRooms($chrome, $rooms, $subjects)) {
                continue;
            }
            $sig = optimizerSignature($chrome);
            if (!isset($elite[$sig]) || $eval['total'] > $elite[$sig]['eval']['total']) {
                $elite[$sig] = ['chromosome' => $chrome, 'eval' => $eval];
            }
        }

        $ranked = array_values($elite);
        usort($ranked, static function (array $a, array $b): int {
            return $b['eval']['total'] <=> $a['eval']['total'];
        });
    }

    $attempts = 0;
    while (count($ranked) < $optionCount && $attempts < $repairLimit) {
        $attempts++;
        $chrome = optimizerRandomChromosome(
            $subjects,
            $faculty,
            $rooms,
            $slotCatalog,
            $expectedHeadcount,
            $reservedAssignments
        );
        $chrome = optimizerRepair(
            $chrome,
            $subjects,
            $faculty,
            $rooms,
            $slotCatalog,
            $expectedHeadcount,
            $reservedAssignments
        );
        $eval = optimizerEvaluate(
            $chrome,
            $subjects,
            $faculty,
            $rooms,
            $expectedHeadcount,
            $reservedAssignments
        );
        if (!$eval['conflictFree'] || !optimizerChromeHasValidRooms($chrome, $rooms, $subjects)) {
            continue;
        }
        $sig = optimizerSignature($chrome);
        if (isset($elite[$sig])) {
            continue;
        }
        $elite[$sig] = ['chromosome' => $chrome, 'eval' => $eval];
        $ranked = array_values($elite);
        usort($ranked, static function (array $a, array $b): int {
            return $b['eval']['total'] <=> $a['eval']['total'];
        });
    }

    $options = [];
    $take = array_slice($ranked, 0, $optionCount);
    $rank = 1;
    foreach ($take as $item) {
        if (!optimizerChromeHasValidRooms($item['chromosome'], $rooms, $subjects)) {
            continue;
        }
        $assignments = [];
        foreach ($item['chromosome'] as $gene) {
            if (optimizerIsPlaceholderGene($gene)) {
                continue;
            }
            $sessionKey = (string) ($gene['sessionUid'] ?? $gene['subjectId']);
            $subject = optimizerFindByUid($subjects, $sessionKey);
            if ($subject === null) {
                $subject = optimizerFindByUid($subjects, (string) $gene['subjectId']);
            }
            $room = ($gene['roomId'] ?? '') !== ''
                ? optimizerFindByUid($rooms, (string) $gene['roomId'])
                : null;
            $facultyId = optimizerFacultyId($gene['facultyId'] ?? '');
            $fac = $facultyId !== '' ? optimizerFindByUid($faculty, $facultyId) : null;
            $realSubjectId = (string) ($gene['subjectId'] ?? ($subject['subjectId'] ?? $sessionKey));
            $requiresRoom = optimizerGeneRequiresRoom($gene, $subject);
            $assignments[] = [
                'subjectId' => $realSubjectId,
                'sessionUid' => $sessionKey,
                'sessionKind' => (string) ($subject['sessionKind'] ?? ($gene['sessionKind'] ?? '')),
                'subjectCode' => (string) ($subject['code'] ?? ''),
                'subjectTitle' => (string) ($subject['title'] ?? ''),
                'units' => isset($subject['units']) ? (float) $subject['units'] : null,
                'facultyId' => $facultyId,
                'facultyName' => $facultyId !== ''
                    ? (string) ($fac['fullName'] ?? $fac['name'] ?? '')
                    : 'TBF',
                'roomId' => $requiresRoom ? (string) ($gene['roomId'] ?? '') : '',
                'roomLabel' => $requiresRoom
                    ? (string) ($room['label'] ?? (($room['building'] ?? '') . ' / ' . ($room['name'] ?? '')))
                    : '',
                'roomCapacity' => isset($room['capacity']) ? (int) $room['capacity'] : null,
                'day' => (string) $gene['day'],
                'startTime' => (string) $gene['startTime'],
                'endTime' => (string) $gene['endTime'],
            ];
        }

        usort($assignments, static function (array $a, array $b): int {
            $dayOrder = array_flip(OPTIMIZER_DAYS);
            $da = $dayOrder[$a['day']] ?? 99;
            $db = $dayOrder[$b['day']] ?? 99;
            if ($da !== $db) {
                return $da <=> $db;
            }
            return strcmp($a['startTime'], $b['startTime']);
        });

        $options[] = [
            'rank' => $rank,
            'score' => round($item['eval']['total'], 4),
            'scoreBreakdown' => [
                'roomUtilization' => round($item['eval']['roomUtilization'], 4),
                'facultyBalance' => round($item['eval']['facultyBalance'], 4),
                'studentDayCompactness' => round($item['eval']['studentDayCompactness'], 4),
            ],
            'conflictFree' => true,
            'assignments' => $assignments,
        ];
        $rank++;
    }

    return [
        'departmentId' => $departmentId,
        'yearLevel' => $yearLevel,
        'semester' => $semester,
        'expectedHeadcount' => $expectedHeadcount,
        'options' => $options,
        'meta' => [
            'populationSize' => $populationSize,
            'generations' => $generations,
            'candidatesFound' => count($elite),
            'dayCount' => $dayCount,
            'allowedDays' => $allowedDays,
            'note' => 'Draft options only — confirm via Schedule Management to write schedule rows.',
        ],
    ];
}

/**
 * Build mock-ready inputs from the live database for a curriculum slice.
 *
 * @return array<string,mixed>
 */
function buildScheduleOptimizerInputFromDb(
    string $departmentId,
    string $yearLevel,
    string $semester,
    int $optionCount = 3,
    ?int $curriculumYear = null
): array {
    require_once dirname(__DIR__) . '/config/database.php';

    $subjects = fetchSubjects(
        $departmentId,
        $yearLevel,
        $semester,
        SUBJECT_STATUS_ACTIVE,
        '',
        $curriculumYear,
        null,
        true
    );

    // Faculty from the scheduling dept, plus owners of served minors (e.g. CICT teaching Criminology).
    $ownerDeptIds = [$departmentId];
    foreach ($subjects as $subject) {
        $owner = (string) ($subject['departmentId'] ?? '');
        if ($owner !== '' && !in_array($owner, $ownerDeptIds, true)) {
            $ownerDeptIds[] = $owner;
        }
    }
    $placeholders = [];
    $facultyParams = [];
    foreach ($ownerDeptIds as $i => $deptId) {
        $key = ':dept' . $i;
        $placeholders[] = $key;
        $facultyParams[$key] = $deptId;
    }
    $facultyStmt = db()->prepare(
        "SELECT uid, firstName, lastName, departmentId
         FROM userProfile
         WHERE role = 'Faculty' AND status = 'Active'
           AND (departmentId IN (" . implode(',', $placeholders) . ") OR departmentId IS NULL)
         ORDER BY lastName, firstName"
    );
    $facultyStmt->execute($facultyParams);
    $faculty = array_map(static function (array $row): array {
        return [
            'uid' => (string) $row['uid'],
            'fullName' => trim((string) $row['firstName'] . ' ' . (string) $row['lastName']),
            'departmentId' => $row['departmentId'] !== null ? (string) $row['departmentId'] : null,
        ];
    }, $facultyStmt->fetchAll());

    $roomsStmt = db()->query(
        'SELECT uid, name, building, capacity, roomType FROM room ORDER BY building, name'
    );
    $rooms = array_map(static function (array $row): array {
        return [
            'uid' => (string) $row['uid'],
            'name' => (string) $row['name'],
            'building' => (string) $row['building'],
            'capacity' => (int) $row['capacity'],
            'roomType' => strtoupper((string) ($row['roomType'] ?? 'LECTURE')),
            'label' => (string) $row['building'] . ' / ' . (string) $row['name'],
        ];
    }, $roomsStmt->fetchAll());

    $blockStmt = db()->prepare(
        "SELECT uid, studentId, departmentId, status
         FROM block
         WHERE departmentId = :departmentId AND status = 'Active'"
    );
    $blockStmt->execute([':departmentId' => $departmentId]);
    $blocks = $blockStmt->fetchAll();

    $studentStmt = db()->prepare(
        "SELECT COUNT(*) FROM userProfile
         WHERE role = 'Student' AND status = 'Active' AND departmentId = :departmentId"
    );
    $studentStmt->execute([':departmentId' => $departmentId]);
    $studentCount = (int) $studentStmt->fetchColumn();
    $blockedCount = count($blocks);
    $expectedHeadcount = max(1, $studentCount - $blockedCount);

    return [
        'departmentId' => $departmentId,
        'yearLevel' => $yearLevel,
        'semester' => $semester,
        'curriculumYear' => $curriculumYear,
        'subjects' => $subjects,
        'faculty' => $faculty,
        'rooms' => $rooms,
        'blocks' => $blocks,
        'expectedHeadcount' => $expectedHeadcount,
        'optionCount' => $optionCount,
        'reservedAssignments' => fetchTermScheduleReservations($departmentId),
    ];
}

/**
 * @param list<string>|null $allowedDays
 * @param list<int>|null $durationMinutesList
 * @return list<array{day:string,startTime:string,endTime:string,slotIndex:int,durationMinutes:int}>
 */
function optimizerBuildSlotCatalog(
    ?int $dayCount = null,
    ?array $allowedDays = null,
    ?array $durationMinutesList = null,
    ?int $dayStartMinutes = null
): array {
    $weekOrder = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    if ($allowedDays !== null && $allowedDays !== []) {
        $wanted = [];
        foreach ($allowedDays as $day) {
            foreach ($weekOrder as $canonical) {
                if (strcasecmp((string) $day, $canonical) === 0) {
                    $wanted[$canonical] = true;
                    break;
                }
            }
        }
        $days = [];
        foreach ($weekOrder as $canonical) {
            if (isset($wanted[$canonical])) {
                $days[] = $canonical;
            }
        }
    } else {
        $days = systemAllowedScheduleDays();
        if ($dayCount !== null && $dayCount > 0) {
            $days = array_slice($days, 0, min($dayCount, count($days)));
        }
    }

    $durations = [];
    if ($durationMinutesList !== null && $durationMinutesList !== []) {
        foreach ($durationMinutesList as $d) {
            $d = (int) $d;
            if ($d >= 30) {
                $durations[$d] = true;
            }
        }
    }
    if ($durations === []) {
        $durations[90] = true;
    }

    // Candidate starts every 30 minutes from the requested day start until 9:00 PM.
    $dayStart = OPTIMIZER_DAY_START_MINUTES;
    if ($dayStartMinutes !== null) {
        $dayStart = max(
            OPTIMIZER_DAY_START_MINUTES,
            min(OPTIMIZER_DAY_END_MINUTES - 30, (int) $dayStartMinutes)
        );
        $dayStart = intdiv($dayStart, 30) * 30;
    }
    $starts = [];
    for ($t = $dayStart; $t < OPTIMIZER_DAY_END_MINUTES; $t += 30) {
        $starts[] = optimizerMinutesToTime($t);
    }
    $dayEndMinutes = OPTIMIZER_DAY_END_MINUTES;

    $catalog = [];
    $i = 0;
    foreach ($days as $day) {
        foreach (array_keys($durations) as $duration) {
            foreach ($starts as $start) {
                $startMin = optimizerTimeToMinutes($start);
                $endMin = $startMin + (int) $duration;
                if ($endMin > $dayEndMinutes) {
                    continue;
                }
                if (optimizerSlotOverlapsLunch($startMin, $endMin, OPTIMIZER_LUNCH_MIN_END_MINUTES)) {
                    continue;
                }
                $catalog[] = [
                    'day' => $day,
                    'startTime' => $start,
                    'endTime' => optimizerMinutesToTime($endMin),
                    'slotIndex' => $i,
                    'durationMinutes' => (int) $duration,
                ];
                $i++;
            }
        }
    }
    return $catalog;
}

function optimizerTimeToMinutes(string $hhmm): int
{
    $parts = explode(':', $hhmm);
    return ((int) ($parts[0] ?? 0)) * 60 + ((int) ($parts[1] ?? 0));
}

function optimizerMinutesToTime(int $minutes): string
{
    $h = intdiv(max(0, $minutes), 60);
    $m = max(0, $minutes) % 60;
    return sprintf('%02d:%02d', $h, $m);
}

function optimizerIsPlaceholderGene(?array $gene): bool
{
    if ($gene === null) {
        return false;
    }
    if (!empty($gene['placeholder'])) {
        return true;
    }

    return (int) ($gene['durationMinutes'] ?? 1) === 0
        && (string) ($gene['startTime'] ?? '') === '00:00';
}

function optimizerSlotOverlapsLunch(int $startMin, int $endMin, int $lunchEnd): bool
{
    return $startMin < $lunchEnd && $endMin > OPTIMIZER_LUNCH_START_MINUTES;
}

function optimizerRoomPackLabel(array $room): string
{
    return trim(
        (string) ($room['building'] ?? '') . ' '
        . (string) ($room['name'] ?? '') . ' '
        . (string) ($room['label'] ?? '')
    );
}

/**
 * Fill CL1 / first MST before opening CL2 / the next MST (natural name order).
 *
 * @param list<array<string,mixed>> $rooms
 * @return list<array<string,mixed>>
 */
function optimizerSortRoomsForPacking(array $rooms): array
{
    $rank = ['LAB' => 0, 'MST' => 0, 'GYM' => 0, 'CAMPUS' => 0, 'JST' => 1, 'LECTURE' => 2];
    usort($rooms, static function (array $a, array $b) use ($rank): int {
        $fa = roomBuildingFamily($a);
        $fb = roomBuildingFamily($b);
        $ra = $rank[$fa] ?? 9;
        $rb = $rank[$fb] ?? 9;
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }
        if ($fa !== $fb) {
            return strnatcasecmp($fa, $fb);
        }

        return strnatcasecmp(optimizerRoomPackLabel($a), optimizerRoomPackLabel($b));
    });

    return array_values($rooms);
}

/**
 * @param list<array<string,mixed>> $slotCatalog
 * @return list<array<string,mixed>>
 */
function optimizerSlotsMatchingDuration(array $slotCatalog, int $duration, ?array $session = null): array
{
    return array_values(array_filter(
        $slotCatalog,
        static fn (array $s): bool => (int) ($s['durationMinutes'] ?? 0) === $duration
            && ($session === null || optimizerSlotInSessionWindow($s, $session))
    ));
}

/**
 * Sessions limited to a time range (e.g. PE 7:00 AM – 4:00 PM) have the fewest
 * usable slots, so they are placed before the free ones; otherwise the block's
 * other classes can fill the range first and the limited subject has nowhere to go.
 * Tighter ranges go first; the existing order is kept otherwise.
 *
 * @param list<array<string,mixed>> $sessions
 * @return list<array<string,mixed>>
 */
function optimizerPlaceWindowedSessionsFirst(array $sessions): array
{
    $indexed = [];
    foreach ($sessions as $i => $session) {
        $start = $session['windowStartMinutes'] ?? null;
        $end = $session['windowEndMinutes'] ?? null;
        $width = ($start !== null && $end !== null) ? ((int) $end - (int) $start) : PHP_INT_MAX;
        $indexed[] = ['i' => $i, 'width' => $width, 'session' => $session];
    }
    usort($indexed, static function (array $a, array $b): int {
        return ($a['width'] <=> $b['width']) ?: ($a['i'] <=> $b['i']);
    });

    return array_map(static fn (array $row): array => $row['session'], $indexed);
}

/**
 * True when a slot (or placed gene) sits inside the subject's allowed time range,
 * e.g. PE limited to 7:00 AM – 6:00 PM. Sessions without a range accept any slot.
 *
 * @param array<string,mixed> $slot  needs startTime / endTime
 * @param array<string,mixed> $session
 */
function optimizerSlotInSessionWindow(array $slot, array $session): bool
{
    $winStart = $session['windowStartMinutes'] ?? null;
    $winEnd = $session['windowEndMinutes'] ?? null;
    if ($winStart === null || $winEnd === null) {
        return true;
    }
    $start = optimizerTimeToMinutes(substr((string) ($slot['startTime'] ?? ''), 0, 5));
    $end = optimizerTimeToMinutes(substr((string) ($slot['endTime'] ?? ''), 0, 5));
    return $start >= (int) $winStart && $end <= (int) $winEnd;
}

function optimizerNormalizedSubjectCode(array $row): string
{
    $code = strtoupper(trim((string) ($row['subjectCode'] ?? $row['code'] ?? '')));
    if ($code === '' || !str_contains($code, '  ')) {
        return $code;
    }

    return preg_replace('/\s+/', ' ', $code) ?? $code;
}

/**
 * Index reserved meetings by day + subject so stagger checks stay O(same-subject).
 *
 * @param list<array<string,mixed>> $reserved
 * @return array{
 *   byDayCode: array<string, list<array<string,mixed>>>,
 *   byDayId: array<string, list<array<string,mixed>>>,
 *   byCode: array<string, list<array<string,mixed>>>,
 *   byId: array<string, list<array<string,mixed>>>
 * }
 */
function optimizerReservedSpreadIndex(array $reserved): array
{
    $count = count($reserved);
    $cacheKey = (string) $count;
    if ($count > 0) {
        $first = $reserved[0];
        $last = $reserved[$count - 1];
        $cacheKey .= ':' . ($first['subjectId'] ?? '') . ':' . ($first['day'] ?? '')
            . ':' . ($first['startTime'] ?? '') . ':' . ($last['subjectId'] ?? '')
            . ':' . ($last['day'] ?? '') . ':' . ($last['endTime'] ?? '');
    }
    static $cachedKey = '';
    static $cachedIndex = [
        'byDayCode' => [],
        'byDayId' => [],
        'byCode' => [],
        'byId' => [],
    ];
    if ($cachedKey === $cacheKey) {
        return $cachedIndex;
    }

    $cachedKey = $cacheKey;
    $cachedIndex = [
        'byDayCode' => [],
        'byDayId' => [],
        'byCode' => [],
        'byId' => [],
    ];
    foreach ($reserved as $row) {
        if (optimizerIsPlaceholderGene($row)) {
            continue;
        }
        if (!isset($row['startMin'])) {
            $row['startMin'] = optimizerMinutes((string) ($row['startTime'] ?? ''));
            $row['endMin'] = optimizerMinutes((string) ($row['endTime'] ?? ''));
        }
        $day = (string) ($row['day'] ?? '');
        $code = optimizerNormalizedSubjectCode($row);
        $id = (string) ($row['subjectId'] ?? '');
        if ($code !== '') {
            $cachedIndex['byCode'][$code][] = $row;
            if ($day !== '') {
                $cachedIndex['byDayCode'][$day . '|' . $code][] = $row;
            }
        }
        if ($id !== '') {
            $cachedIndex['byId'][$id][] = $row;
            if ($day !== '') {
                $cachedIndex['byDayId'][$day . '|' . $id][] = $row;
            }
        }
    }

    return $cachedIndex;
}

function optimizerFacultyPackTargetLoad(): float
{
    $target = 8.0;
    if (function_exists('fetchSystemSettings')) {
        try {
            $target = (float) (fetchSystemSettings()['regularMinLoad'] ?? 8.0);
        } catch (Throwable) {
            $target = 8.0;
        }
    }

    return max(1.0, $target);
}

/**
 * Same catalog subject across blocks/tracks (IT 322 may have several subject rows).
 *
 * @param array<string,mixed> $a
 * @param array<string,mixed> $b
 */
function optimizerSameSubjectOffering(array $a, array $b): bool
{
    $codeA = optimizerNormalizedSubjectCode($a);
    $codeB = optimizerNormalizedSubjectCode($b);
    if ($codeA !== '' && $codeB !== '' && $codeA === $codeB) {
        return true;
    }
    $idA = (string) ($a['subjectId'] ?? $a['uid'] ?? '');
    $idB = (string) ($b['subjectId'] ?? $b['uid'] ?? '');

    return $idA !== '' && $idB !== '' && $idA === $idB;
}

/**
 * @param list<array<string,mixed>> $reserved
 * @param array<string,mixed> $subject
 * @return list<array<string,mixed>>
 */
function optimizerReservedSameSubjectMeetings(array $reserved, array $subject): array
{
    $index = optimizerReservedSpreadIndex($reserved);
    $code = optimizerNormalizedSubjectCode($subject);
    if ($code !== '' && isset($index['byCode'][$code])) {
        return $index['byCode'][$code];
    }
    $id = (string) ($subject['subjectId'] ?? $subject['uid'] ?? '');
    if ($id !== '' && isset($index['byId'][$id])) {
        return $index['byId'][$id];
    }

    return [];
}

/**
 * @param array<string,mixed> $probe
 * @param list<array<string,mixed>> $reserved
 * @param array<string,mixed> $subject
 */
function optimizerSlotOverlapsSameSubjectReserved(array $probe, array $reserved, array $subject): bool
{
    $index = optimizerReservedSpreadIndex($reserved);
    $day = (string) ($probe['day'] ?? '');
    $code = optimizerNormalizedSubjectCode($subject);
    $candidates = [];
    if ($code !== '') {
        $candidates = $day !== ''
            ? ($index['byDayCode'][$day . '|' . $code] ?? [])
            : ($index['byCode'][$code] ?? []);
    } else {
        $id = (string) ($subject['subjectId'] ?? $subject['uid'] ?? '');
        if ($id !== '') {
            $candidates = $day !== ''
                ? ($index['byDayId'][$day . '|' . $id] ?? [])
                : ($index['byId'][$id] ?? []);
        }
    }
    foreach ($candidates as $other) {
        if (optimizerTimesOverlap($probe, $other)) {
            return true;
        }
    }

    return false;
}

/**
 * Place already-scheduled same-subject sessions first so later blocks can
 * claim a free window while the student day is still empty.
 *
 * @param list<array<string,mixed>> $sessions
 * @param list<array<string,mixed>> $reserved
 * @return list<array<string,mixed>>
 */
function optimizerPrioritizeSessionsForSpread(array $sessions, array $reserved): array
{
    if ($sessions === [] || $reserved === []) {
        return $sessions;
    }

    $counts = [];
    foreach ($reserved as $row) {
        if (optimizerIsPlaceholderGene($row)) {
            continue;
        }
        $code = optimizerNormalizedSubjectCode($row);
        if ($code !== '') {
            $counts[$code] = ($counts[$code] ?? 0) + 1;
            continue;
        }
        $id = (string) ($row['subjectId'] ?? '');
        if ($id !== '') {
            $counts['id:' . $id] = ($counts['id:' . $id] ?? 0) + 1;
        }
    }
    if ($counts === []) {
        return $sessions;
    }

    $indexed = [];
    foreach ($sessions as $i => $session) {
        $code = optimizerNormalizedSubjectCode($session);
        $id = (string) ($session['subjectId'] ?? $session['uid'] ?? '');
        $weight = $code !== '' ? ($counts[$code] ?? 0) : ($counts['id:' . $id] ?? 0);
        $indexed[] = [
            'i' => $i,
            'weight' => $weight,
            'dur' => (int) ($session['durationMinutes'] ?? 0),
            'session' => $session,
        ];
    }
    usort($indexed, static function (array $a, array $b): int {
        if ($a['weight'] !== $b['weight']) {
            return $b['weight'] <=> $a['weight'];
        }
        if ($a['dur'] !== $b['dur']) {
            return $b['dur'] <=> $a['dur'];
        }

        return $a['i'] <=> $b['i'];
    });

    return array_map(static fn (array $row): array => $row['session'], $indexed);
}

/**
 * Greedy non-overlapping pack of one subject's offerings (same rule as faculty assign).
 *
 * @param list<array{load:float,meetings:list<array<string,mixed>>}> $offerings
 */
function optimizerPackOfferingsLoad(array $offerings): float
{
    usort($offerings, static function (array $a, array $b): int {
        return ($b['load'] <=> $a['load']);
    });
    $selected = [];
    $packed = 0.0;
    foreach ($offerings as $offering) {
        $ok = true;
        foreach ($selected as $taken) {
            foreach ($offering['meetings'] as $meet) {
                foreach ($taken['meetings'] as $busy) {
                    if (optimizerTimesOverlap($meet, $busy)) {
                        $ok = false;
                        break 3;
                    }
                }
            }
        }
        if (!$ok) {
            continue;
        }
        $selected[] = $offering;
        $packed += (float) $offering['load'];
    }

    return round($packed, 4);
}

/**
 * How much of each subject one faculty could take from a multi-block plan.
 *
 * @param list<array<string,mixed>> $blocks
 */
function optimizerPlanFacultyPackScore(array $blocks): float
{
    $byCode = [];
    foreach ($blocks as $blockIndex => $block) {
        $grouped = [];
        foreach (array_values($block['assignments'] ?? []) as $row) {
            if (optimizerIsPlaceholderGene($row)) {
                continue;
            }
            $code = optimizerNormalizedSubjectCode($row);
            if ($code === '') {
                $code = (string) ($row['subjectId'] ?? '');
            }
            if ($code === '') {
                continue;
            }
            $grouped[$code][] = $row;
        }
        foreach ($grouped as $code => $meetings) {
            $minutes = 0;
            foreach ($meetings as $meet) {
                $start = optimizerMinutes((string) ($meet['startTime'] ?? ''));
                $end = optimizerMinutes((string) ($meet['endTime'] ?? ''));
                $minutes += max(0, $end - $start);
            }
            $byCode[$code][] = [
                'load' => subjectTeachingLoadFromHours($minutes / 60.0, 0.0),
                'meetings' => $meetings,
                'blockIndex' => $blockIndex,
            ];
        }
    }

    $target = optimizerFacultyPackTargetLoad();
    $scores = [];
    foreach ($byCode as $offerings) {
        if (count($offerings) < 2) {
            continue;
        }
        $packed = optimizerPackOfferingsLoad($offerings);
        $scores[] = min(1.0, $packed / $target);
    }
    if ($scores === []) {
        return 1.0;
    }

    return array_sum($scores) / count($scores);
}

/**
 * Previous blocks of the same meeting: reuse that room in the next consecutive slot.
 * Block 1 CL1 07:00–08:30 → Block 2 prefers CL1 08:30–10:00 the same day.
 *
 * @param list<array<string,mixed>> $reserved
 * @param array<string,mixed> $subject
 * @return list<array{roomId:string,day:string,endTime:string}>
 */
function optimizerChainHintsForSession(array $reserved, array $subject): array
{
    $sessionUid = (string) ($subject['uid'] ?? '');
    $subjectId = (string) ($subject['subjectId'] ?? $subject['uid'] ?? '');
    $code = strtoupper(trim((string) ($subject['code'] ?? '')));
    $kind = strtoupper(trim((string) ($subject['sessionKind'] ?? '')));
    $best = [];
    foreach ($reserved as $row) {
        if (optimizerIsPlaceholderGene($row)) {
            continue;
        }
        $rowUid = (string) ($row['sessionUid'] ?? '');
        $rowId = (string) ($row['subjectId'] ?? '');
        $rowCode = strtoupper(trim((string) ($row['subjectCode'] ?? $row['code'] ?? '')));
        $rowKind = strtoupper(trim((string) ($row['sessionKind'] ?? '')));
        $match = $sessionUid !== '' && $rowUid === $sessionUid;
        if (!$match && $kind !== '' && $rowKind === $kind) {
            $match = ($rowId !== '' && ($rowId === $subjectId || $rowId === $sessionUid))
                || ($code !== '' && $rowCode === $code);
        }
        if (!$match) {
            continue;
        }
        $roomId = trim((string) ($row['roomId'] ?? ''));
        $day = (string) ($row['day'] ?? '');
        $endTime = (string) ($row['endTime'] ?? '');
        if ($roomId === '' || $day === '' || $endTime === '') {
            continue;
        }
        $key = $day . '|' . $roomId;
        $endMin = optimizerTimeToMinutes($endTime);
        if (!isset($best[$key]) || $endMin > $best[$key]['endMinutes']) {
            $best[$key] = [
                'roomId' => $roomId,
                'day' => $day,
                'endTime' => $endTime,
                'endMinutes' => $endMin,
            ];
        }
    }

    return array_values($best);
}

/**
 * @param list<array<string,mixed>> $slots
 * @param list<array{roomId:string,day:string,endTime:string}> $hints
 * @return list<array<string,mixed>>
 */
function optimizerSlotsAdjacentToChain(array $slots, array $hints): array
{
    if ($hints === []) {
        return [];
    }
    $adjacent = [];
    foreach ($slots as $slot) {
        foreach ($hints as $hint) {
            if (strcasecmp((string) $slot['day'], (string) $hint['day']) !== 0) {
                continue;
            }
            if ((string) $slot['startTime'] === (string) $hint['endTime']) {
                $adjacent[] = $slot;
                break;
            }
        }
    }

    return $adjacent;
}

/**
 * @param list<array<string,mixed>> $rooms
 * @param list<array{roomId:string,day:string,endTime:string}> $hints
 * @param array<string,mixed>|null $slot
 * @return list<array<string,mixed>>
 */
function optimizerPreferChainedRooms(array $rooms, array $hints, ?array $slot = null): array
{
    if ($hints === [] || $rooms === []) {
        return $rooms;
    }
    $want = [];
    foreach ($hints as $hint) {
        if ($slot !== null) {
            if (strcasecmp((string) $hint['day'], (string) ($slot['day'] ?? '')) !== 0) {
                continue;
            }
            if ((string) ($slot['startTime'] ?? '') !== (string) $hint['endTime']) {
                continue;
            }
        }
        $want[(string) $hint['roomId']] = true;
    }
    if ($want === []) {
        foreach ($hints as $hint) {
            $want[(string) $hint['roomId']] = true;
        }
    }
    $first = [];
    $rest = [];
    foreach ($rooms as $room) {
        if (isset($want[(string) ($room['uid'] ?? '')])) {
            $first[] = $room;
        } else {
            $rest[] = $room;
        }
    }

    return array_merge($first, $rest);
}

function optimizerPlaceholderGene(array $session): array
{
    return optimizerAttachSessionMeta($session, [
        'sessionUid' => (string) ($session['uid'] ?? ''),
        'subjectId' => (string) ($session['subjectId'] ?? $session['uid'] ?? ''),
        'facultyId' => '',
        'roomId' => '',
        'day' => 'Monday',
        'startTime' => '00:00',
        'endTime' => '00:00',
        'placeholder' => true,
        'requiresRoom' => false,
        'durationMinutes' => 0,
    ]);
}

/**
 * @param list<array<string,mixed>> $chrome
 */
function optimizerFindSplitMateIndex(array $chrome, array $session): ?int
{
    $subjectId = (string) ($session['subjectId'] ?? $session['uid'] ?? '');
    $kind = strtoupper(trim((string) ($session['sessionKind'] ?? '')));
    foreach ($chrome as $i => $gene) {
        if (optimizerIsPlaceholderGene($gene)) {
            continue;
        }
        if ((string) ($gene['subjectId'] ?? '') !== $subjectId) {
            continue;
        }
        $geneKind = strtoupper(trim((string) ($gene['sessionKind'] ?? '')));
        if ($kind !== '' && $geneKind !== $kind) {
            continue;
        }

        return (int) $i;
    }

    return null;
}

/**
 * Prefer chained next-slot (same room after the previous block), then same start
 * for split days, then a 1-hour lunch, then morning.
 *
 * @param list<array<string,mixed>> $slots
 * @param array<string, true> $preferAvoidDays
 * @param array{startTime:string}|null $timeAnchor
 * @param list<array{roomId:string,day:string,endTime:string}> $chainHints
 * @return list<array<string,mixed>>
 */
function optimizerSortSlotsForPlacement(
    array $slots,
    array $preferAvoidDays = [],
    ?array $timeAnchor = null,
    array $chainHints = [],
    array $reserved = [],
    array $subject = []
): array {
    $ordered = $slots;
    $dayOrder = array_flip(OPTIMIZER_DAYS);
    $sameSubjectDays = [];
    $overlapFlags = [];
    if ($subject !== []) {
        foreach (optimizerReservedSameSubjectMeetings($reserved, $subject) as $row) {
            $day = (string) ($row['day'] ?? '');
            if ($day !== '') {
                $sameSubjectDays[$day] = ($sameSubjectDays[$day] ?? 0) + 1;
            }
        }
        foreach ($ordered as $slot) {
            $key = (string) ($slot['day'] ?? '') . '|'
                . (string) ($slot['startTime'] ?? '') . '|'
                . (string) ($slot['endTime'] ?? '');
            $overlapFlags[$key] = optimizerSlotOverlapsSameSubjectReserved($slot, $reserved, $subject);
        }
    }

    usort($ordered, static function (array $a, array $b) use (
        $preferAvoidDays,
        $timeAnchor,
        $chainHints,
        $dayOrder,
        $overlapFlags,
        $sameSubjectDays
    ): int {
        $aUsed = isset($preferAvoidDays[(string) $a['day']]) ? 1 : 0;
        $bUsed = isset($preferAvoidDays[(string) $b['day']]) ? 1 : 0;
        if ($aUsed !== $bUsed) {
            return $aUsed <=> $bUsed;
        }

        $chainRank = static function (array $slot) use ($chainHints): int {
            $best = 2;
            foreach ($chainHints as $hint) {
                if (strcasecmp((string) $slot['day'], (string) $hint['day']) !== 0) {
                    continue;
                }
                if ((string) $slot['startTime'] === (string) $hint['endTime']) {
                    return 0;
                }
                $best = 1;
            }

            return $best;
        };
        $aChain = $chainRank($a);
        $bChain = $chainRank($b);
        if ($aChain !== $bChain) {
            return $aChain <=> $bChain;
        }

        if ($overlapFlags !== []) {
            $aKey = (string) ($a['day'] ?? '') . '|' . (string) ($a['startTime'] ?? '') . '|' . (string) ($a['endTime'] ?? '');
            $bKey = (string) ($b['day'] ?? '') . '|' . (string) ($b['startTime'] ?? '') . '|' . (string) ($b['endTime'] ?? '');
            $aOverlap = !empty($overlapFlags[$aKey]) ? 1 : 0;
            $bOverlap = !empty($overlapFlags[$bKey]) ? 1 : 0;
            if ($aOverlap !== $bOverlap) {
                return $aOverlap <=> $bOverlap;
            }
            $aDayLoad = $sameSubjectDays[(string) $a['day']] ?? 0;
            $bDayLoad = $sameSubjectDays[(string) $b['day']] ?? 0;
            if ($aDayLoad !== $bDayLoad) {
                return $aDayLoad <=> $bDayLoad;
            }
        }

        if ($timeAnchor !== null && isset($timeAnchor['startTime'])) {
            $aMatch = ((string) $a['startTime'] === (string) $timeAnchor['startTime']) ? 0 : 1;
            $bMatch = ((string) $b['startTime'] === (string) $timeAnchor['startTime']) ? 0 : 1;
            if ($aMatch !== $bMatch) {
                return $aMatch <=> $bMatch;
            }
        }

        $aStart = optimizerTimeToMinutes((string) $a['startTime']);
        $aEnd = optimizerTimeToMinutes((string) $a['endTime']);
        $bStart = optimizerTimeToMinutes((string) $b['startTime']);
        $bEnd = optimizerTimeToMinutes((string) $b['endTime']);
        $aLunch = optimizerSlotOverlapsLunch($aStart, $aEnd, OPTIMIZER_LUNCH_PREFERRED_END_MINUTES) ? 1 : 0;
        $bLunch = optimizerSlotOverlapsLunch($bStart, $bEnd, OPTIMIZER_LUNCH_PREFERRED_END_MINUTES) ? 1 : 0;
        if ($aLunch !== $bLunch) {
            return $aLunch <=> $bLunch;
        }

        if ($aStart !== $bStart) {
            return $aStart <=> $bStart;
        }

        return ($dayOrder[(string) $a['day']] ?? 99) <=> ($dayOrder[(string) $b['day']] ?? 99);
    });

    return $ordered;
}

/**
 * @param list<array<string,mixed>> $chrome
 * @return array{startTime:string}|null
 */
function optimizerSubjectTimeAnchor(array $chrome, string $subjectId, ?string $sessionKind = null): ?array
{
    $wantKind = $sessionKind !== null ? strtoupper(trim($sessionKind)) : '';
    foreach ($chrome as $gene) {
        if ((string) ($gene['subjectId'] ?? '') !== $subjectId) {
            continue;
        }
        if ($wantKind !== '') {
            $kind = strtoupper(trim((string) ($gene['sessionKind'] ?? '')));
            if ($kind !== $wantKind) {
                continue;
            }
        }
        $start = trim((string) ($gene['startTime'] ?? ''));
        if ($start === '') {
            continue;
        }
        return ['startTime' => $start];
    }

    return null;
}

/**
 * Find a conflict-free room + time slot.
 * Used by parse/create schedule generation (command → optimizer).
 *
 * @param list<list<array<string,mixed>>> $slotLists  tried in order (deduped by day+time)
 * @param list<array<string,mixed>> $usableRooms
 * @param list<array<string,mixed>> $chrome
 * @param list<array<string,mixed>> $reserved
 * @return array<string,mixed>|null
 */
function optimizerFindFreeSlotAndRoom(
    array $slotLists,
    array $usableRooms,
    array $chrome,
    array $reserved,
    ?int $exceptIndex,
    string $sessionUid,
    string $subjectId,
    bool $allowEmptyRoom = false,
    array $chainHints = [],
    array $subject = []
): ?array {
    $identity = $subject !== [] ? $subject : ['subjectId' => $subjectId];
    $pick = static function (array $slot, string $roomId) use ($sessionUid, $subjectId): array {
        return [
            'sessionUid' => $sessionUid,
            'subjectId' => $subjectId,
            'facultyId' => '',
            'roomId' => $roomId,
            'day' => (string) $slot['day'],
            'startTime' => (string) $slot['startTime'],
            'endTime' => (string) $slot['endTime'],
        ];
    };

    $uniqueSlots = [];
    $seenSlots = [];
    foreach ($slotLists as $slots) {
        foreach ($slots as $slot) {
            $key = (string) ($slot['day'] ?? '') . '|'
                . (string) ($slot['startTime'] ?? '') . '|'
                . (string) ($slot['endTime'] ?? '');
            if (isset($seenSlots[$key])) {
                continue;
            }
            $seenSlots[$key] = true;
            $uniqueSlots[] = $slot;
        }
    }

    $sortedRooms = $usableRooms === []
        ? []
        : optimizerSortRoomsForPacking($usableRooms);

    foreach ([true, false] as $requireStagger) {
        foreach ($uniqueSlots as $slot) {
            $probe = [
                'day' => (string) $slot['day'],
                'startTime' => (string) $slot['startTime'],
                'endTime' => (string) $slot['endTime'],
                'roomId' => '',
                'facultyId' => '',
            ];
            if ($requireStagger && optimizerSlotOverlapsSameSubjectReserved($probe, $reserved, $identity)) {
                continue;
            }
            if (optimizerStudentSlotBusyExcept($probe, $chrome, $exceptIndex)) {
                continue;
            }
            if ($allowEmptyRoom || $sortedRooms === []) {
                if ($allowEmptyRoom) {
                    return $pick($slot, '');
                }
                continue;
            }
            $roomsToTry = optimizerPreferChainedRooms($sortedRooms, $chainHints, $slot);
            foreach ($roomsToTry as $room) {
                $roomId = (string) ($room['uid'] ?? '');
                $probe['roomId'] = $roomId;
                if (optimizerRoomBusyAt($roomId, $probe, $chrome, $reserved, $exceptIndex)) {
                    continue;
                }

                return $pick($slot, $roomId);
            }
        }
    }

    return null;
}

/**
 * Parse/create schedule: prefer morning + aligned lab times, else any free slot.
 *
 * @param list<array<string,mixed>> $slotsForDuration
 * @param list<array<string,mixed>> $slotCatalog
 * @param array<string, true> $preferAvoidDays
 * @param array{startTime:string,endTime:string}|null $timeAnchor
 * @return array<string,mixed>|null
 */
function optimizerPlaceSessionForCommand(
    array $subject,
    array $usableRooms,
    array $slotsForDuration,
    array $slotCatalog,
    array $chrome,
    array $reserved,
    array $preferAvoidDays,
    ?array $timeAnchor
): ?array {
    $realSubjectId = (string) ($subject['subjectId'] ?? $subject['uid']);
    $sessionUid = (string) $subject['uid'];
    $allowEmptyRoom = !optimizerGeneRequiresRoom($subject);
    $chainHints = optimizerChainHintsForSession($reserved, $subject);

    if ($usableRooms === [] && !$allowEmptyRoom) {
        return null;
    }

    $preferredLists = [];
    $adjacent = optimizerSlotsAdjacentToChain($slotsForDuration, $chainHints);
    if ($adjacent !== []) {
        $preferredLists[] = optimizerSortSlotsForPlacement(
            $adjacent,
            $preferAvoidDays,
            $timeAnchor,
            $chainHints,
            $reserved,
            $subject
        );
    }
    $preferredLists[] = optimizerSortSlotsForPlacement(
        $slotsForDuration,
        $preferAvoidDays,
        $timeAnchor,
        $chainHints,
        $reserved,
        $subject
    );

    $picked = optimizerFindFreeSlotAndRoom(
        $preferredLists,
        $usableRooms,
        $chrome,
        $reserved,
        null,
        $sessionUid,
        $realSubjectId,
        $allowEmptyRoom,
        $chainHints,
        $subject
    );

    return $picked !== null ? optimizerAttachSessionMeta($subject, $picked) : null;
}

/**
 * @param list<array<string,mixed>> $subjects
 * @param list<array<string,mixed>> $faculty
 * @param list<array<string,mixed>> $rooms
 * @param list<array<string,mixed>> $slotCatalog
 * @param list<array<string,mixed>> $reserved
 * @return list<array<string,mixed>>
 */
function optimizerRandomChromosome(
    array $subjects,
    array $faculty,
    array $rooms,
    array $slotCatalog,
    int $expectedHeadcount,
    array $reserved = []
): array {
    $chrome = [];
    $subjectDaysUsed = [];
    $subjectTimeAnchor = [];
    foreach ($subjects as $subject) {
        $duration = max(30, (int) ($subject['durationMinutes'] ?? 90));
        $slotsForDuration = optimizerSlotsMatchingDuration($slotCatalog, $duration, $subject);
        $usableRooms = optimizerRoomsForSubject($rooms, $subject, $expectedHeadcount);
        $realSubjectId = (string) ($subject['subjectId'] ?? $subject['uid']);
        $kind = strtoupper(trim((string) ($subject['sessionKind'] ?? '')));
        $preferAvoidDays = $subjectDaysUsed[$realSubjectId][$kind] ?? [];
        $timeAnchor = $subjectTimeAnchor[$realSubjectId][$kind] ?? null;

        $picked = $slotsForDuration === []
            ? null
            : optimizerPlaceSessionForCommand(
                $subject,
                $usableRooms,
                $slotsForDuration,
                $slotCatalog,
                $chrome,
                $reserved,
                $preferAvoidDays,
                $timeAnchor
            );

        $isSecondSplit = (int) ($subject['sessionCount'] ?? 1) >= 2
            && (int) ($subject['sessionIndex'] ?? 1) >= 2
            && !empty($subject['allowCollapse']);

        if ($picked === null && $isSecondSplit) {
            $mateIdx = optimizerFindSplitMateIndex($chrome, $subject);
            $fullDuration = max($duration, (int) ($subject['collapseDurationMinutes'] ?? 0));
            $fullSlots = optimizerSlotsMatchingDuration($slotCatalog, $fullDuration, $subject);
            if ($mateIdx !== null && $fullSlots !== []) {
                $collapsed = $subject;
                $collapsed['durationMinutes'] = $fullDuration;
                $collapsed['sessionCount'] = 1;
                $collapsed['sessionIndex'] = 1;
                $collapsed['allowCollapse'] = false;
                $withoutMate = $chrome;
                array_splice($withoutMate, $mateIdx, 1);
                $fullPick = optimizerPlaceSessionForCommand(
                    $collapsed,
                    $usableRooms,
                    $fullSlots,
                    $slotCatalog,
                    $withoutMate,
                    $reserved,
                    [],
                    null
                );
                if ($fullPick !== null) {
                    $chrome[$mateIdx] = $fullPick;
                    $picked = optimizerPlaceholderGene($subject);
                }
            }
        }

        if ($picked === null) {
            // Never fall back to a time outside the subject's allowed range.
            $fallbackSlot = $slotsForDuration[0]
                ?? (optimizerSlotInSessionWindow($slotCatalog[0] ?? [], $subject) ? ($slotCatalog[0] ?? null) : null);
            if ($fallbackSlot === null) {
                $picked = optimizerPlaceholderGene($subject);
            } else {
                $picked = optimizerAttachSessionMeta($subject, [
                    'sessionUid' => (string) $subject['uid'],
                    'subjectId' => $realSubjectId,
                    'facultyId' => '',
                    'roomId' => '',
                    'day' => (string) $fallbackSlot['day'],
                    'startTime' => (string) $fallbackSlot['startTime'],
                    'endTime' => (string) $fallbackSlot['endTime'],
                ]);
            }
        }

        if (!optimizerIsPlaceholderGene($picked)) {
            $subjectDaysUsed[$realSubjectId][$kind][(string) $picked['day']] = true;
            if (($picked['roomId'] ?? '') !== '') {
                $subjectTimeAnchor[$realSubjectId][$kind] = [
                    'startTime' => (string) $picked['startTime'],
                ];
            }
        }
        $chrome[] = $picked;
    }
    return $chrome;
}

/**
 * Student block conflict: overlapping class times in the same chromosome.
 *
 * @param array<string,mixed> $probe
 * @param list<array<string,mixed>> $chrome
 */
function optimizerStudentSlotBusy(array $probe, array $chrome): bool
{
    foreach ($chrome as $gene) {
        if (optimizerTimesOverlap($probe, $gene)) {
            return true;
        }
    }
    return false;
}

/**
 * Lecture → MST (then JST / other lecture halls). Lab → computer labs.
 * Gym-only subjects → GYM. Never mix types; never fall back to the full pool.
 *
 * @param list<array<string,mixed>> $rooms
 * @param array<string,mixed> $subject
 * @return list<array<string,mixed>>
 */
function optimizerRoomsForSubject(array $rooms, array $subject, int $expectedHeadcount): array
{
    if (!optimizerGeneRequiresRoom($subject)) {
        return [];
    }

    $preferred = strtoupper((string) ($subject['preferredRoomType'] ?? 'LECTURE'));
    if ($preferred === 'NONE') {
        return [];
    }

    $match = static function (array $room) use ($preferred): bool {
        $family = roomBuildingFamily($room);
        if ($preferred === 'GYM') {
            return $family === 'GYM';
        }
        if ($preferred === 'CAMPUS') {
            return $family === 'GYM' || $family === 'CAMPUS';
        }
        if ($preferred === 'LAB') {
            return $family === 'LAB';
        }
        return in_array($family, ['MST', 'JST', 'LECTURE'], true);
    };

    $typed = array_values(array_filter($rooms, $match));
    if ($typed === []) {
        return [];
    }

    $byCapacity = array_values(array_filter(
        $typed,
        static fn (array $r): bool => (int) ($r['capacity'] ?? 0) >= $expectedHeadcount
    ));
    $pool = $byCapacity !== [] ? $byCapacity : $typed;

    return optimizerSortRoomsForPacking($pool);
}

function optimizerGeneRequiresRoom(?array $gene, ?array $subject = null): bool
{
    if (optimizerIsPlaceholderGene($gene)) {
        return false;
    }
    $row = $gene ?? [];
    if (array_key_exists('requiresRoom', $row)) {
        return ($row['requiresRoom'] ?? true) !== false
            && strtoupper((string) ($row['preferredRoomType'] ?? '')) !== 'NONE';
    }
    if ($subject !== null && array_key_exists('requiresRoom', $subject)) {
        return ($subject['requiresRoom'] ?? true) !== false
            && strtoupper((string) ($subject['preferredRoomType'] ?? '')) !== 'NONE';
    }
    $kind = strtoupper((string) ($row['sessionKind'] ?? $row['preferredRoomType'] ?? ''));
    return $kind !== 'NONE';
}

/**
 * @param array<string,mixed> $subject
 * @param array<string,mixed> $gene
 * @return array<string,mixed>
 */
function optimizerAttachSessionMeta(array $subject, array $gene): array
{
    $gene['preferredRoomType'] = (string) ($subject['preferredRoomType'] ?? ($gene['preferredRoomType'] ?? 'LECTURE'));
    $gene['sessionKind'] = (string) ($subject['sessionKind'] ?? ($gene['sessionKind'] ?? ''));
    $gene['code'] = (string) ($subject['code'] ?? ($gene['code'] ?? ''));
    $gene['sessionIndex'] = (int) ($subject['sessionIndex'] ?? ($gene['sessionIndex'] ?? 1));
    $gene['sessionCount'] = (int) ($subject['sessionCount'] ?? ($gene['sessionCount'] ?? 1));
    if (!empty($gene['placeholder'])) {
        $gene['requiresRoom'] = false;
        $gene['durationMinutes'] = 0;
        return $gene;
    }
    $gene['requiresRoom'] = optimizerGeneRequiresRoom($subject);
    $gene['durationMinutes'] = max(
        30,
        (int) ($subject['durationMinutes'] ?? ($gene['durationMinutes'] ?? 90))
    );
    $gene['startMin'] = optimizerTimeToMinutes((string) ($gene['startTime'] ?? ''));
    $gene['endMin'] = optimizerTimeToMinutes((string) ($gene['endTime'] ?? ''));
    $gene['placeholder'] = false;
    return $gene;
}

function optimizerSubjectForGene(array $subjects, array $gene): ?array
{
    $sessionUid = (string) ($gene['sessionUid'] ?? '');
    if ($sessionUid !== '') {
        $found = optimizerFindByUid($subjects, $sessionUid);
        if ($found !== null) {
            return $found;
        }
    }
    return optimizerFindByUid($subjects, (string) ($gene['subjectId'] ?? ''));
}

/**
 * @param list<array<string,mixed>> $a
 * @param list<array<string,mixed>> $b
 * @return list<array<string,mixed>>
 */
function optimizerCrossover(array $a, array $b): array
{
    $child = [];
    $n = count($a);
    for ($i = 0; $i < $n; $i++) {
        $child[] = mt_rand(0, 1) === 0 ? $a[$i] : $b[$i];
    }
    return $child;
}

/**
 * @param list<array<string,mixed>> $chrome
 * @param list<array<string,mixed>> $faculty
 * @param list<array<string,mixed>> $rooms
 * @param list<array<string,mixed>> $slotCatalog
 * @param list<array<string,mixed>> $reserved
 * @return list<array<string,mixed>>
 */
function optimizerMutate(
    array $chrome,
    array $faculty,
    array $rooms,
    array $slotCatalog,
    int $expectedHeadcount,
    array $reserved = [],
    array $subjects = []
): array {
    if ($chrome === []) {
        return $chrome;
    }

    $idx = mt_rand(0, count($chrome) - 1);
    if (optimizerIsPlaceholderGene($chrome[$idx])) {
        return $chrome;
    }
    $session = optimizerSubjectForGene($subjects, $chrome[$idx]) ?? $chrome[$idx];
    $usableRooms = optimizerRoomsForSubject($rooms, $session, $expectedHeadcount);
    $allowEmptyRoom = !optimizerGeneRequiresRoom($chrome[$idx], $session);
    $chainHints = optimizerChainHintsForSession($reserved, $session);

    if (mt_rand(0, 1) === 0) {
        $duration = max(30, (int) ($session['durationMinutes'] ?? $chrome[$idx]['durationMinutes'] ?? 90));
        $slots = optimizerSlotsMatchingDuration($slotCatalog, $duration, $session);
        if ($slots !== []) {
            $subjectId = (string) ($chrome[$idx]['subjectId'] ?? '');
            $sessionUid = (string) ($chrome[$idx]['sessionUid'] ?? $subjectId);
            $kind = (string) ($session['sessionKind'] ?? $chrome[$idx]['sessionKind'] ?? '');
            $timeAnchor = optimizerSubjectTimeAnchor($chrome, $subjectId, $kind);
            $adjacent = optimizerSlotsAdjacentToChain($slots, $chainHints);
            $preferredLists = [];
            if ($adjacent !== []) {
                $preferredLists[] = optimizerSortSlotsForPlacement($adjacent, [], $timeAnchor, $chainHints);
            }
            $preferredLists[] = optimizerSortSlotsForPlacement($slots, [], $timeAnchor, $chainHints);
            $placed = optimizerFindFreeSlotAndRoom(
                $preferredLists,
                $usableRooms,
                $chrome,
                $reserved,
                $idx,
                $sessionUid,
                $subjectId,
                $allowEmptyRoom,
                $chainHints
            );
            if ($placed !== null) {
                $chrome[$idx] = optimizerAttachSessionMeta($session, array_merge($chrome[$idx], $placed));
            }
        }
    }

    if ($allowEmptyRoom) {
        $chrome[$idx]['roomId'] = '';
        $chrome[$idx]['facultyId'] = '';
        return $chrome;
    }

    $freeRooms = [];
    foreach ($usableRooms as $room) {
        $probe = [
            'day' => (string) $chrome[$idx]['day'],
            'startTime' => (string) $chrome[$idx]['startTime'],
            'endTime' => (string) $chrome[$idx]['endTime'],
            'roomId' => (string) $room['uid'],
            'facultyId' => '',
        ];
        if (!optimizerRoomBusyAt((string) $room['uid'], $probe, $chrome, $reserved, $idx)
            && !optimizerConflictsWithReserved($probe, $reserved)
            && !optimizerStudentSlotBusyExcept($probe, $chrome, $idx)
        ) {
            $freeRooms[] = $room;
        }
    }
    $chrome[$idx]['roomId'] = $freeRooms === []
        ? ''
        : (string) $freeRooms[0]['uid'];
    $chrome[$idx]['facultyId'] = '';
    return $chrome;
}

/**
 * @param array<string,mixed> $probe
 * @param list<array<string,mixed>> $chrome
 */
function optimizerStudentSlotBusyExcept(array $probe, array $chrome, ?int $exceptIndex): bool
{
    foreach ($chrome as $i => $gene) {
        if ($exceptIndex !== null && $i === $exceptIndex) {
            continue;
        }
        if (optimizerIsPlaceholderGene($gene)) {
            continue;
        }
        if (optimizerTimesOverlap($probe, $gene)) {
            return true;
        }
    }
    return false;
}

/**
 * Greedy repair pass: reassign conflicting genes to free slots/resources.
 *
 * @param list<array<string,mixed>> $chrome
 * @param list<array<string,mixed>> $subjects
 * @param list<array<string,mixed>> $faculty
 * @param list<array<string,mixed>> $rooms
 * @param list<array<string,mixed>> $slotCatalog
 * @param list<array<string,mixed>> $reserved
 * @return list<array<string,mixed>>
 */
function optimizerRepair(
    array $chrome,
    array $subjects,
    array $faculty,
    array $rooms,
    array $slotCatalog,
    int $expectedHeadcount,
    array $reserved = [],
    int $maxPasses = 8
): array {
    $maxPasses = max(1, min(8, $maxPasses));
    for ($pass = 0; $pass < $maxPasses; $pass++) {
        $eval = optimizerEvaluate($chrome, $subjects, $faculty, $rooms, $expectedHeadcount, $reserved);
        if ($eval['conflictFree']) {
            return $chrome;
        }
        foreach ($eval['conflictIndexes'] as $idx) {
            if (optimizerIsPlaceholderGene($chrome[$idx] ?? null)) {
                continue;
            }
            $session = optimizerSubjectForGene($subjects, $chrome[$idx]) ?? $chrome[$idx];
            $usableRooms = optimizerRoomsForSubject($rooms, $session, $expectedHeadcount);
            $allowEmptyRoom = !optimizerGeneRequiresRoom($chrome[$idx], $session);
            $duration = max(30, (int) ($session['durationMinutes'] ?? $chrome[$idx]['durationMinutes'] ?? 90));
            $slots = optimizerSlotsMatchingDuration($slotCatalog, $duration, $session);
            if ($slots === []) {
                continue;
            }
            $subjectId = (string) ($chrome[$idx]['subjectId'] ?? '');
            $sessionUid = (string) ($chrome[$idx]['sessionUid'] ?? $subjectId);
            $kind = (string) ($session['sessionKind'] ?? $chrome[$idx]['sessionKind'] ?? '');
            $timeAnchor = optimizerSubjectTimeAnchor($chrome, $subjectId, $kind);
            $chainHints = optimizerChainHintsForSession($reserved, $session);
            $adjacent = optimizerSlotsAdjacentToChain($slots, $chainHints);
            $preferredLists = [];
            if ($adjacent !== []) {
                $preferredLists[] = optimizerSortSlotsForPlacement(
                    $adjacent,
                    [],
                    $timeAnchor,
                    $chainHints,
                    $reserved,
                    $session
                );
            }
            $preferredLists[] = optimizerSortSlotsForPlacement(
                $slots,
                [],
                $timeAnchor,
                $chainHints,
                $reserved,
                $session
            );

            $placed = optimizerFindFreeSlotAndRoom(
                $preferredLists,
                $usableRooms,
                $chrome,
                $reserved,
                $idx,
                $sessionUid,
                $subjectId,
                $allowEmptyRoom,
                $chainHints,
                $session
            );
            if ($placed === null) {
                continue;
            }

            $trial = $chrome;
            $trial[$idx] = optimizerAttachSessionMeta($session, array_merge($trial[$idx], $placed));
            $trialEval = optimizerEvaluate(
                $trial,
                $subjects,
                $faculty,
                $rooms,
                $expectedHeadcount,
                $reserved
            );
            if (count($trialEval['conflictIndexes']) < count($eval['conflictIndexes'])) {
                $chrome = $trial;
                break 2;
            }
        }
    }
    return $chrome;
}

/**
 * Index reservations by room for faster busy checks (large term schedules).
 *
 * @param list<array<string,mixed>> $reserved
 * @return array<string, list<array<string,mixed>>>
 */
function optimizerReservedByRoom(array $reserved): array
{
    $count = count($reserved);
    $cacheKey = (string) $count;
    if ($count > 0) {
        $first = $reserved[0];
        $last = $reserved[$count - 1];
        $cacheKey .= ':' . ($first['roomId'] ?? '') . ':' . ($first['day'] ?? '') . ':' . ($first['startTime'] ?? '')
            . ':' . ($last['roomId'] ?? '') . ':' . ($last['endTime'] ?? '');
    }
    static $cachedKey = '';
    static $cachedIndex = [];
    if ($cachedKey === $cacheKey) {
        return $cachedIndex;
    }

    $cachedKey = $cacheKey;
    $cachedIndex = [];
    foreach ($reserved as $other) {
        $roomId = trim((string) ($other['roomId'] ?? ''));
        if ($roomId === '') {
            continue;
        }
        if (!isset($other['startMin'])) {
            $other['startMin'] = optimizerMinutes((string) ($other['startTime'] ?? ''));
            $other['endMin'] = optimizerMinutes((string) ($other['endTime'] ?? ''));
        }
        $cachedIndex[$roomId][] = $other;
    }

    return $cachedIndex;
}

/**
 * @param array<string,mixed> $gene
 * @param list<array<string,mixed>> $reserved
 */
function optimizerConflictsWithReserved(array $gene, array $reserved): bool
{
    $roomId = trim((string) ($gene['roomId'] ?? ''));
    if ($roomId !== '' && !roomIdAllowsScheduleOverlap($roomId)) {
        foreach (optimizerReservedByRoom($reserved)[$roomId] ?? [] as $other) {
            if (optimizerTimesOverlap($gene, $other)) {
                return true;
            }
        }
    }

    if (trim((string) ($gene['facultyId'] ?? '')) === '') {
        return false;
    }

    foreach ($reserved as $other) {
        if (!optimizerTimesOverlap($gene, $other)) {
            continue;
        }
        if (optimizerSameFaculty($gene, $other)) {
            return true;
        }
    }
    return false;
}

/**
 * @param list<array<string,mixed>> $chrome
 * @param list<array<string,mixed>> $subjects
 * @param list<array<string,mixed>> $faculty
 * @param list<array<string,mixed>> $rooms
 * @param list<array<string,mixed>> $reserved
 * @return array{
 *   total:float,
 *   roomUtilization:float,
 *   facultyBalance:float,
 *   studentDayCompactness:float,
 *   conflictFree:bool,
 *   conflictIndexes:list<int>
 * }
 */
function optimizerEvaluate(
    array $chrome,
    array $subjects,
    array $faculty,
    array $rooms,
    int $expectedHeadcount,
    array $reserved = []
): array {
    $conflictIndexes = [];
    $n = count($chrome);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            if (!optimizerTimesOverlap($chrome[$i], $chrome[$j])) {
                continue;
            }
            // Same student block cannot attend two sessions at once.
            $conflictIndexes[$i] = $i;
            $conflictIndexes[$j] = $j;
            $sameRoom = $chrome[$i]['roomId'] === $chrome[$j]['roomId']
                && trim((string) $chrome[$i]['roomId']) !== '';
            $sameFac = optimizerSameFaculty($chrome[$i], $chrome[$j]);
            if ($sameRoom || $sameFac) {
                $conflictIndexes[$i] = $i;
                $conflictIndexes[$j] = $j;
            }
        }
        if (trim((string) ($chrome[$i]['roomId'] ?? '')) === ''
            && optimizerGeneRequiresRoom($chrome[$i], optimizerSubjectForGene($subjects, $chrome[$i]))
        ) {
            $conflictIndexes[$i] = $i;
        }
        if (optimizerConflictsWithReserved($chrome[$i], $reserved)) {
            $conflictIndexes[$i] = $i;
        }
        if (!optimizerIsPlaceholderGene($chrome[$i])) {
            $windowSession = optimizerSubjectForGene($subjects, $chrome[$i]);
            if ($windowSession !== null && !optimizerSlotInSessionWindow($chrome[$i], $windowSession)) {
                $conflictIndexes[$i] = $i;
            }
        }
    }
    $conflictIndexes = array_values($conflictIndexes);
    $conflictFree = $conflictIndexes === [];

    // Room utilization: prefer rooms close to expected headcount (less waste).
    $utilScores = [];
    foreach ($chrome as $gene) {
        if (optimizerIsPlaceholderGene($gene) || trim((string) ($gene['roomId'] ?? '')) === '') {
            continue;
        }
        $room = optimizerFindByUid($rooms, (string) $gene['roomId']);
        $cap = max(1, (int) ($room['capacity'] ?? 1));
        if ($cap < $expectedHeadcount) {
            $utilScores[] = 0.1;
            continue;
        }
        $waste = ($cap - $expectedHeadcount) / $cap;
        $utilScores[] = max(0.0, 1.0 - $waste);
    }
    $roomUtilization = $utilScores === [] ? 0.0 : array_sum($utilScores) / count($utilScores);

    // Faculty load balance: (lecture+lab hours) ÷ 3 per distinct subject.
    $loads = [];
    foreach ($faculty as $fac) {
        $loads[(string) $fac['uid']] = 0.0;
    }
    $subjectsByFaculty = [];
    foreach ($chrome as $gene) {
        $fid = optimizerFacultyId($gene['facultyId'] ?? '');
        if ($fid === '') {
            continue;
        }
        $sid = trim((string) ($gene['subjectId'] ?? ''));
        if ($sid === '') {
            continue;
        }
        $subjectsByFaculty[$fid][$sid] = true;
    }
    foreach ($subjectsByFaculty as $fid => $subjectSet) {
        $load = 0.0;
        foreach (array_keys($subjectSet) as $sid) {
            $subject = optimizerFindByUid($subjects, (string) $sid);
            if ($subject === null) {
                foreach ($subjects as $s) {
                    if ((string) ($s['subjectId'] ?? $s['uid'] ?? '') === (string) $sid) {
                        $subject = $s;
                        break;
                    }
                }
            }
            $lec = (float) ($subject['lectureHours'] ?? 0);
            $lab = (float) ($subject['labHours'] ?? 0);
            // Session rows may only carry duration; prefer real subject hours when present.
            if ($lec <= 0 && $lab <= 0 && isset($subject['subjectId'])) {
                $base = optimizerFindByUid($subjects, (string) $subject['subjectId']);
                if ($base !== null) {
                    $lec = (float) ($base['lectureHours'] ?? 0);
                    $lab = (float) ($base['labHours'] ?? 0);
                }
            }
            $load += subjectTeachingLoadFromHours($lec, $lab);
        }
        $loads[$fid] = $load;
    }
    $loadValues = array_values($loads);
    $mean = array_sum($loadValues) / max(1, count($loadValues));
    $variance = 0.0;
    foreach ($loadValues as $v) {
        $variance += ($v - $mean) ** 2;
    }
    $variance = $variance / max(1, count($loadValues));
    $facultyBalance = 1.0 / (1.0 + $variance);

    // Student-day compactness: minimize idle gaps; lunch 12:00–13:00 is not idle.
    $byDay = [];
    foreach ($chrome as $gene) {
        if (optimizerIsPlaceholderGene($gene)) {
            continue;
        }
        $byDay[$gene['day']][] = [
            'start' => optimizerTimeToMinutes((string) $gene['startTime']),
            'end' => optimizerTimeToMinutes((string) $gene['endTime']),
        ];
    }
    $gapPenalties = [];
    foreach ($byDay as $meetings) {
        usort($meetings, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        if (count($meetings) < 2) {
            $gapPenalties[] = 1.0;
            continue;
        }
        $gaps = [];
        for ($i = 1; $i < count($meetings); $i++) {
            $gap = $meetings[$i]['start'] - $meetings[$i - 1]['end'];
            $lunchHit = max(
                0,
                min($meetings[$i]['start'], OPTIMIZER_LUNCH_PREFERRED_END_MINUTES)
                - max($meetings[$i - 1]['end'], OPTIMIZER_LUNCH_START_MINUTES)
            );
            $idle = max(0, $gap - $lunchHit);
            $gaps[] = 1.0 / (1.0 + ($idle / 60.0));
        }
        $gapPenalties[] = array_sum($gaps) / count($gaps);
    }
    $studentDayCompactness = $gapPenalties === []
        ? 1.0
        : array_sum($gapPenalties) / count($gapPenalties);

    $total = 0.0;
    if ($conflictFree) {
        $total = (0.40 * $roomUtilization)
            + (0.30 * $facultyBalance)
            + (0.30 * $studentDayCompactness);
    } else {
        $total = -1.0 * count($conflictIndexes);
    }

    return [
        'total' => $total,
        'roomUtilization' => $roomUtilization,
        'facultyBalance' => $facultyBalance,
        'studentDayCompactness' => $studentDayCompactness,
        'conflictFree' => $conflictFree,
        'conflictIndexes' => $conflictIndexes,
    ];
}

/**
 * Normalize faculty id; empty string means TBF (unassigned).
 */
function optimizerFacultyId(mixed $value): string
{
    $raw = trim((string) ($value ?? ''));
    if ($raw === '' || strcasecmp($raw, 'TBF') === 0) {
        return '';
    }
    return $raw;
}

/**
 * Two meetings share a real instructor (TBF never conflicts with TBF/faculty).
 */
function optimizerSameFaculty(array $a, array $b): bool
{
    $fa = optimizerFacultyId($a['facultyId'] ?? '');
    $fb = optimizerFacultyId($b['facultyId'] ?? '');
    return $fa !== '' && $fa === $fb;
}

/**
 * @param list<array<string,mixed>> $chrome
 * @param list<array<string,mixed>> $reserved
 */
function optimizerFacultyBusyAt(
    string $facultyId,
    array $probe,
    array $chrome,
    array $reserved,
    ?int $skipIndex
): bool {
    $facultyId = optimizerFacultyId($facultyId);
    if ($facultyId === '') {
        return false;
    }
    foreach ($chrome as $i => $other) {
        if ($skipIndex !== null && $i === $skipIndex) {
            continue;
        }
        if (!optimizerTimesOverlap($probe, $other)) {
            continue;
        }
        if (optimizerFacultyId($other['facultyId'] ?? '') === $facultyId) {
            return true;
        }
    }
    foreach ($reserved as $other) {
        if (!optimizerTimesOverlap($probe, $other)) {
            continue;
        }
        if (optimizerFacultyId($other['facultyId'] ?? '') === $facultyId) {
            return true;
        }
    }
    return false;
}

/**
 * @param list<array<string,mixed>> $chrome
 * @param list<array<string,mixed>> $reserved
 */
function optimizerRoomBusyAt(
    string $roomId,
    array $probe,
    array $chrome,
    array $reserved,
    ?int $skipIndex
): bool {
    $roomId = trim($roomId);
    if ($roomId === '') {
        return false;
    }
    if (roomIdAllowsScheduleOverlap($roomId)) {
        return false;
    }
    foreach ($chrome as $i => $other) {
        if ($skipIndex !== null && $i === $skipIndex) {
            continue;
        }
        if (!optimizerTimesOverlap($probe, $other)) {
            continue;
        }
        if ((string) ($other['roomId'] ?? '') === $roomId) {
            return true;
        }
    }
    foreach (optimizerReservedByRoom($reserved)[$roomId] ?? [] as $other) {
        if (!optimizerTimesOverlap($probe, $other)) {
            continue;
        }
        return true;
    }
    return false;
}

/**
 * Prefer a free instructor for this subject slot; otherwise TBF (empty).
 *
 * @param list<array<string,mixed>> $faculty
 * @param list<array<string,mixed>> $chrome
 * @param list<array<string,mixed>> $reserved
 */
function optimizerPickFacultyForSlot(
    array $faculty,
    array $probe,
    array $chrome,
    array $reserved,
    ?int $skipIndex
): string {
    $free = [];
    foreach ($faculty as $fac) {
        $uid = optimizerFacultyId($fac['uid'] ?? '');
        if ($uid === '') {
            continue;
        }
        if (!optimizerFacultyBusyAt($uid, $probe, $chrome, $reserved, $skipIndex)) {
            $free[] = $uid;
        }
    }
    if ($free === []) {
        return ''; // TBF — to be followed / assigned later
    }
    return $free[mt_rand(0, count($free) - 1)];
}

/**
 * @param array<string,mixed> $a
 * @param array<string,mixed> $b
 */
function optimizerTimesOverlap(array $a, array $b): bool
{
    if (!empty($a['placeholder']) || !empty($b['placeholder'])) {
        return false;
    }
    if ((string) ($a['day'] ?? '') !== (string) ($b['day'] ?? '')) {
        return false;
    }
    $aStart = (int) ($a['startMin'] ?? optimizerMinutes((string) ($a['startTime'] ?? '')));
    $aEnd = (int) ($a['endMin'] ?? optimizerMinutes((string) ($a['endTime'] ?? '')));
    $bStart = (int) ($b['startMin'] ?? optimizerMinutes((string) ($b['startTime'] ?? '')));
    $bEnd = (int) ($b['endMin'] ?? optimizerMinutes((string) ($b['endTime'] ?? '')));
    return $aStart < $bEnd && $bStart < $aEnd;
}

function optimizerMinutes(string $hhmm): int
{
    $parts = explode(':', $hhmm);
    return ((int) $parts[0] * 60) + (int) ($parts[1] ?? 0);
}

/**
 * @param list<array<string,mixed>> $chrome
 */
function optimizerSignature(array $chrome): string
{
    $parts = [];
    foreach ($chrome as $gene) {
        $parts[] = implode(':', [
            $gene['subjectId'],
            $gene['facultyId'],
            $gene['roomId'],
            $gene['day'],
            $gene['startTime'],
        ]);
    }
    sort($parts);
    return implode('|', $parts);
}

/**
 * @param list<array<string,mixed>> $rows
 * @return array<string,mixed>|null
 */
function optimizerFindByUid(array $rows, string $uid): ?array
{
    foreach ($rows as $row) {
        if ((string) ($row['uid'] ?? '') === $uid) {
            return $row;
        }
    }
    return null;
}

/**
 * Fallback headcount estimate when not provided.
 *
 * @param list<array<string,mixed>> $faculty
 * @param list<array<string,mixed>> $rooms
 * @param list<array<string,mixed>> $blocks
 */
function optimizerEstimateHeadcount(array $faculty, array $rooms, array $blocks): int
{
    $minCap = PHP_INT_MAX;
    foreach ($rooms as $room) {
        $cap = (int) ($room['capacity'] ?? 0);
        if ($cap > 0 && $cap < $minCap) {
            $minCap = $cap;
        }
    }
    if ($minCap === PHP_INT_MAX) {
        $minCap = 30;
    }
    // Blocked students reduce effective section demand slightly for capacity planning.
    $blocked = count($blocks);
    return max(1, (int) round($minCap * 0.7) - $blocked);
}

function optimizerRoomFamilyMatchesSession(array $room, array $session): bool
{
    $preferred = strtoupper(trim((string) ($session['preferredRoomType'] ?? 'LECTURE')));
    $family = roomBuildingFamily($room);
    if ($preferred === 'GYM') {
        return $family === 'GYM';
    }
    if ($preferred === 'CAMPUS') {
        return $family === 'GYM' || $family === 'CAMPUS';
    }
    if ($preferred === 'LAB') {
        return $family === 'LAB';
    }
    if ($preferred === 'NONE') {
        return true;
    }

    return in_array($family, ['MST', 'JST', 'LECTURE'], true);
}

/**
 * Reject chromosomes that still lack a room, use the wrong venue, or stack two meetings in one room.
 *
 * @param list<array<string,mixed>> $chrome
 * @param list<array<string,mixed>> $rooms
 * @param list<array<string,mixed>> $subjects
 */
function optimizerChromeHasValidRooms(array $chrome, array $rooms = [], array $subjects = []): bool
{
    $n = count($chrome);
    for ($i = 0; $i < $n; $i++) {
        if (optimizerIsPlaceholderGene($chrome[$i])) {
            continue;
        }
        $session = optimizerSubjectForGene($subjects, $chrome[$i]) ?? $chrome[$i];
        $expected = (int) ($session['durationMinutes'] ?? $chrome[$i]['durationMinutes'] ?? 0);
        if ($expected > 0) {
            $actual = optimizerTimeToMinutes((string) ($chrome[$i]['endTime'] ?? ''))
                - optimizerTimeToMinutes((string) ($chrome[$i]['startTime'] ?? ''));
            if ($actual !== $expected) {
                return false;
            }
        }
        if (trim((string) ($chrome[$i]['roomId'] ?? '')) === ''
            && optimizerGeneRequiresRoom($chrome[$i], $session)
        ) {
            return false;
        }
        $roomId = trim((string) ($chrome[$i]['roomId'] ?? ''));
        if ($roomId !== '' && $rooms !== [] && optimizerGeneRequiresRoom($chrome[$i], $session)) {
            $room = optimizerFindByUid($rooms, $roomId);
            if ($room === null || !optimizerRoomFamilyMatchesSession($room, $session)) {
                return false;
            }
        }
    }
    for ($i = 0; $i < $n; $i++) {
        if (optimizerIsPlaceholderGene($chrome[$i])) {
            continue;
        }
        $roomI = trim((string) ($chrome[$i]['roomId'] ?? ''));
        if ($roomI === '') {
            continue;
        }
        for ($j = $i + 1; $j < $n; $j++) {
            if (optimizerIsPlaceholderGene($chrome[$j])) {
                continue;
            }
            if (!optimizerTimesOverlap($chrome[$i], $chrome[$j])) {
                continue;
            }
            if ($roomI === trim((string) ($chrome[$j]['roomId'] ?? ''))) {
                return false;
            }
        }
    }
    return true;
}

/**
 * Explain why generation failed — analyze free room×time per requested day (7:00–21:00).
 *
 * @param array<string,mixed> $input same shape as generateScheduleOptions()
 */
function diagnoseRoomAvailabilityByDay(array $input): string
{
    $rooms = array_values($input['rooms'] ?? []);
    $subjects = array_values($input['subjects'] ?? []);
    $reserved = array_values($input['reservedAssignments'] ?? []);
    $expectedHeadcount = max(1, (int) ($input['expectedHeadcount'] ?? 1));

    if ($rooms === []) {
        return 'No rooms available for scheduling. Create a new room, then try again.';
    }

    $allowedDays = null;
    if (!empty($input['allowedDays']) && is_array($input['allowedDays'])) {
        $allowedDays = [];
        foreach ($input['allowedDays'] as $day) {
            $day = trim((string) $day);
            if ($day !== '') {
                $allowedDays[] = $day;
            }
        }
        if ($allowedDays === []) {
            $allowedDays = null;
        }
    }
    $dayCount = isset($input['dayCount']) && $input['dayCount'] !== null
        ? max(1, min(7, (int) $input['dayCount']))
        : null;

    $sessionCount = 0;
    $durations = [];
    foreach ($subjects as $subject) {
        foreach (expandSubjectIntoSessions($subject) as $session) {
            $sessionCount++;
            $durations[max(30, (int) ($session['durationMinutes'] ?? 90))] = true;
            $collapse = (int) ($session['collapseDurationMinutes'] ?? 0);
            if ($collapse >= 30) {
                $durations[$collapse] = true;
            }
        }
    }
    $durationList = array_keys($durations);
    if ($durationList === []) {
        $durationList = [90];
        $sessionCount = max(1, $sessionCount);
    }

    $slotCatalog = optimizerBuildSlotCatalog(
        $dayCount,
        $allowedDays,
        $durationList,
        isset($input['dayStartMinutes']) && $input['dayStartMinutes'] !== null
            ? (int) $input['dayStartMinutes']
            : null
    );
    $daysToCheck = $allowedDays;
    if ($daysToCheck === null || $daysToCheck === []) {
        $daysToCheck = [];
        foreach ($slotCatalog as $slot) {
            $d = (string) $slot['day'];
            if (!in_array($d, $daysToCheck, true)) {
                $daysToCheck[] = $d;
            }
        }
    }

    $usableRooms = array_values(array_filter(
        $rooms,
        static fn (array $r): bool => (int) ($r['capacity'] ?? 0) >= $expectedHeadcount
    ));
    if ($usableRooms === []) {
        $usableRooms = $rooms;
    }

    $unavailable = [];
    $freeByDay = [];
    foreach ($daysToCheck as $day) {
        $daySlots = array_values(array_filter(
            $slotCatalog,
            static fn (array $s): bool => strcasecmp((string) $s['day'], (string) $day) === 0
        ));
        $freeCount = 0;
        foreach ($daySlots as $slot) {
            foreach ($usableRooms as $room) {
                $probe = [
                    'day' => (string) $slot['day'],
                    'startTime' => (string) $slot['startTime'],
                    'endTime' => (string) $slot['endTime'],
                    'roomId' => (string) $room['uid'],
                    'facultyId' => '',
                ];
                if (optimizerRoomBusyAt((string) $room['uid'], $probe, [], $reserved, null)) {
                    continue;
                }
                $freeCount++;
            }
        }
        $freeByDay[(string) $day] = $freeCount;
        if ($daySlots === [] || $freeCount === 0) {
            $unavailable[] = (string) $day;
        }
    }

    if ($unavailable !== []) {
        return sprintf(
            'No room available on %s for the needed slot(s) between 7:00 AM and 9:00 PM. '
            . 'Try another day or create a new room.',
            implode(', ', $unavailable)
        );
    }

    $totalFree = array_sum($freeByDay);
    if ($allowedDays !== null && $allowedDays !== [] && $totalFree < $sessionCount) {
        $parts = [];
        foreach ($freeByDay as $day => $n) {
            $parts[] = sprintf('%s (%d free slot(s))', $day, $n);
        }
        return sprintf(
            'Not enough free rooms on %s to place %d session(s) without overlapping '
            . '(7:00 AM–9:00 PM). Try another day or create a new room.',
            implode(', ', $parts),
            $sessionCount
        );
    }

    if ($allowedDays !== null && $allowedDays !== []) {
        return sprintf(
            'Not enough free rooms on %s to place all subjects without overlapping '
            . '(7:00 AM–9:00 PM). Try another day or create a new room.',
            implode(', ', $allowedDays)
        );
    }

    return 'Could not build a conflict-free plan: not enough free rooms for the requested '
        . 'subjects/blocks/days (7:00 AM–9:00 PM). Add rooms, free existing bookings, '
        . 'use more weekdays, or fewer blocks.';
}
