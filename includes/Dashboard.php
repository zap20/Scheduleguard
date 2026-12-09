<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/Blocking.php';
require_once __DIR__ . '/Enrollment.php';
require_once __DIR__ . '/ClassBlock.php';
require_once __DIR__ . '/Schedule.php';
require_once __DIR__ . '/Attendance.php';
require_once __DIR__ . '/Term.php';
require_once __DIR__ . '/FacultyLoad.php';
require_once __DIR__ . '/Department.php';
require_once __DIR__ . '/Auth.php';

/**
 * @return array<string,int>
 */
function countAttendanceByStatus(
    ?string $facultyId = null,
    ?string $dateFrom = null,
    ?string $dateTo = null,
    ?int $academicYear = null,
    ?string $semester = null
): array {
    $sql = 'SELECT ar.status, COUNT(*) AS cnt
            FROM attendanceRecord ar
            INNER JOIN schedule s ON s.uid = ar.scheduleId
            WHERE LOWER(s.status) = \'confirmed\'
              AND (ar.scanType = \'In\' OR ar.status = \'EarlyOut\')
              AND NOT (ar.status = \'Absent\' AND ' . attendanceOnLeaveSql() . ')';
    $params = [];

    if ($facultyId !== null && $facultyId !== '') {
        $sql .= ' AND s.facultyId = :facultyId';
        $params[':facultyId'] = $facultyId;
    }
    if ($dateFrom !== null && $dateFrom !== '') {
        $sql .= ' AND DATE(ar.timestamp) >= :dateFrom';
        $params[':dateFrom'] = $dateFrom;
    }
    if ($dateTo !== null && $dateTo !== '') {
        $sql .= ' AND DATE(ar.timestamp) <= :dateTo';
        $params[':dateTo'] = $dateTo;
    }
    if ($academicYear !== null) {
        $sql .= ' AND s.academicYear = :academicYear';
        $params[':academicYear'] = $academicYear;
    }
    if ($semester !== null && $semester !== '') {
        $sql .= ' AND s.semester = :semester';
        $params[':semester'] = $semester;
    }

    $sql .= ' GROUP BY ar.status';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    $counts = [
        'Present' => 0,
        'Late' => 0,
        'Absent' => 0,
    ];

    foreach ($stmt->fetchAll() as $row) {
        $status = (string) $row['status'];
        // WrongRoom / NoSchedule are checker warning notices, not attendance statuses.
        if (isset($counts[$status])) {
            $counts[$status] = (int) $row['cnt'];
        }
    }

    return $counts;
}

/**
 * @return array{labels: list<string>, values: list<int>, total:int}
 */
function attendanceStatusChartPayload(
    ?string $facultyId = null,
    ?string $dateFrom = null,
    ?string $dateTo = null,
    ?int $academicYear = null,
    ?string $semester = null
): array {
    $counts = countAttendanceByStatus($facultyId, $dateFrom, $dateTo, $academicYear, $semester);
    return [
        'labels' => array_keys($counts),
        'values' => array_values($counts),
        'total' => array_sum($counts),
    ];
}

/**
 * @return array<string,mixed>
 */
function buildFacultyDashboard(string $facultyId): array
{
    $schedules = fetchFacultyOwnSchedules($facultyId);
    $attendance = fetchFacultyAttendance($facultyId);
    $chart = attendanceStatusChartPayload($facultyId);

    $recent = array_slice($attendance, 0, 5);
    $items = array_map(static function (array $row): array {
        return [
            'subjectCode' => $row['subjectCode'],
            'subjectName' => $row['subjectName'],
            'blockName' => $row['blockName'] ?? '',
            'day' => $row['day'],
            'startTime' => $row['startTime'],
            'endTime' => $row['endTime'],
            'roomLabel' => $row['roomLabel'],
        ];
    }, $schedules);

    return [
        'role' => 'Faculty',
        'attendance' => [
            'total' => count($attendance),
            'byStatus' => $chart,
            'recent' => array_map(static function (array $row): array {
                return [
                    'subjectCode' => $row['schedule']['subjectCode'],
                    'subjectName' => $row['schedule']['subjectName'],
                    'status' => $row['status'],
                    'timestamp' => $row['timestamp'],
                ];
            }, $recent),
            'href' => 'attendance-faculty.html',
        ],
        'schedule' => [
            'total' => count($schedules),
            // Every weekly meeting, so the page can work out today's and the next class.
            'items' => $items,
            'preview' => array_slice($items, 0, 5),
            'href' => 'faculty-schedule.html',
        ],
    ];
}

/**
 * @return array<string,mixed>
 */
function buildStudentDashboard(string $studentId): array
{
    $cleared = isStudentCleared($studentId);
    $active = getActiveBlock($studentId);
    $schedules = fetchDistributedStudentSchedule($studentId);

    return [
        'role' => 'Student',
        'blocking' => [
            'cleared' => $cleared,
            'status' => $cleared ? 'Cleared' : 'Active',
            'reason' => $active['reason'] ?? null,
        ],
        'schedule' => [
            'total' => count($schedules),
            'preview' => array_map(static function (array $row): array {
                return [
                    'subjectCode' => $row['subjectCode'],
                    'subjectName' => $row['subjectName'],
                    'facultyName' => $row['facultyName'],
                    'instructor' => $row['instructor'] ?? $row['facultyName'],
                    'blockName' => $row['blockName'] ?? '',
                    'day' => $row['day'],
                    'startTime' => $row['startTime'],
                    'endTime' => $row['endTime'],
                    'roomLabel' => $row['roomLabel'],
                ];
            }, array_slice($schedules, 0, 5)),
            'href' => 'student-schedule.html',
        ],
    ];
}

/**
 * @return array<string,mixed>
 */
function buildDeanDashboard(string $period = 'monthly', ?string $userId = null): array
{
    $departmentId = $userId !== null && $userId !== '' ? userDepartmentId($userId) : null;
    $conflicts = fetchActionableScheduleConflicts($departmentId ?: null);
    $hiringDepartments = [];
    if ($departmentId !== null && $departmentId !== '') {
        $rec = computeDepartmentHiringRecommendation($departmentId);
        $deptNameStmt = db()->prepare('SELECT name FROM department WHERE uid = :uid LIMIT 1');
        $deptNameStmt->execute([':uid' => $departmentId]);
        $rec['departmentName'] = (string) ($deptNameStmt->fetchColumn() ?: 'Your department');
        $hiringDepartments = [$rec];
    }
    $hiring = buildHiringDashboardPayload($hiringDepartments, $departmentId, []);
    $window = resolveAttendancePeriod($period);
    $chart = attendanceStatusChartPayload(
        null,
        $window['dateFrom'],
        $window['dateTo'],
        $window['academicYear'],
        $window['semester']
    );
    $term = currentTermWindow();

    $statusCounts = db()->query(
        "SELECT LOWER(status) AS status, COUNT(*) AS cnt
         FROM schedule
         GROUP BY LOWER(status)"
    )->fetchAll();

    $scheduleBreakdown = [
        'draft' => 0,
        'conflict' => 0,
        'confirmed' => 0,
    ];
    foreach ($statusCounts as $row) {
        $key = (string) $row['status'];
        if (isset($scheduleBreakdown[$key])) {
            $scheduleBreakdown[$key] = (int) $row['cnt'];
        }
    }

    return [
        'role' => 'Dean',
        'shortcuts' => [
            ['href' => 'curriculum.html', 'label' => 'Subjects', 'tone' => 'primary'],
            ['href' => 'rooms.html', 'label' => 'LAB / LECTURE rooms', 'tone' => 'primary'],
            ['href' => 'gym-schedule.html', 'label' => 'GYM schedule', 'tone' => 'primary'],
            ['href' => 'student-schedule-dean.html', 'label' => 'Class blocks', 'tone' => 'primary'],
            ['href' => 'faculty-schedule-dean.html', 'label' => 'Faculty schedule', 'tone' => 'primary'],
            ['href' => 'tbf-schedule-dean.html', 'label' => 'TBF (unassigned)', 'tone' => 'primary'],
            ['href' => 'users.html', 'label' => 'User management', 'tone' => 'secondary'],
            ['href' => 'settings.html', 'label' => 'System settings', 'tone' => 'secondary'],
            ['href' => 'audit.html', 'label' => 'Audit trail', 'tone' => 'secondary'],
        ],
        'conflicts' => [
            'total' => count($conflicts),
            'items' => array_map(static function (array $row): array {
                $blockName = trim((string) ($row['blockName'] ?? ''));
                return [
                    'uid' => $row['uid'],
                    'subjectCode' => $row['subjectCode'],
                    'subjectName' => $row['subjectName'],
                    'facultyName' => $row['facultyName'],
                    'blockName' => $blockName,
                    'classBlockId' => (string) ($row['classBlockId'] ?? ''),
                    'day' => $row['day'],
                    'startTime' => $row['startTime'],
                    'endTime' => $row['endTime'],
                    'roomLabel' => $row['roomLabel'],
                ];
            }, array_slice($conflicts, 0, 8)),
            'href' => 'student-schedule-dean.html',
        ],
        'attendanceChart' => $chart,
        'scheduleBreakdown' => $scheduleBreakdown,
        'topAbsent' => fetchTopAbsentFaculty(
            $window['academicYear'],
            $window['semester'],
            null,
            10,
            $window['dateFrom'],
            $window['dateTo']
        ),
        'topPresent' => fetchTopPresentFaculty(
            $window['academicYear'],
            $window['semester'],
            null,
            10,
            $window['dateFrom'],
            $window['dateTo']
        ),
        'graceMinutes' => attendanceGraceMinutes(),
        'period' => $window,
        'term' => [
            'label' => formatTermLabel((int) $term['academicYear'], (string) $term['semester']),
            'academicYear' => (int) $term['academicYear'],
            'semester' => (string) $term['semester'],
        ],
        'hiring' => $hiring,
    ];
}

/**
 * @return array<string,mixed>
 */
function buildHrDashboard(?string $departmentId = null, string $period = 'monthly'): array
{
    $allDepartments = computeAllDepartmentsHiringRecommendations();
    $departmentOptions = array_map(static function (array $row): array {
        return [
            'uid' => (string) ($row['departmentId'] ?? ''),
            'name' => (string) ($row['departmentName'] ?? ''),
        ];
    }, $allDepartments);

    $filtered = $allDepartments;
    if ($departmentId !== null && $departmentId !== '') {
        $filtered = array_values(array_filter(
            $allDepartments,
            static fn(array $row): bool => (string) ($row['departmentId'] ?? '') === $departmentId
        ));
    }

    $hiring = buildHiringDashboardPayload(
        $filtered,
        $departmentId !== null && $departmentId !== '' ? $departmentId : null,
        $departmentOptions
    );

    $window = resolveAttendancePeriod($period);
    $chart = attendanceStatusChartPayload(
        null,
        $window['dateFrom'],
        $window['dateTo'],
        $window['academicYear'],
        $window['semester']
    );
    $term = currentTermWindow();

    return [
        'role' => 'HR',
        'attendanceChart' => $chart,
        'topAbsent' => fetchTopAbsentFaculty(
            $window['academicYear'],
            $window['semester'],
            null,
            10,
            $window['dateFrom'],
            $window['dateTo']
        ),
        'topPresent' => fetchTopPresentFaculty(
            $window['academicYear'],
            $window['semester'],
            null,
            10,
            $window['dateFrom'],
            $window['dateTo']
        ),
        'graceMinutes' => attendanceGraceMinutes(),
        'period' => $window,
        'term' => [
            'label' => formatTermLabel((int) $term['academicYear'], (string) $term['semester']),
            'academicYear' => (int) $term['academicYear'],
            'semester' => (string) $term['semester'],
        ],
        'hiring' => $hiring,
        'shortcuts' => [
            ['href' => 'attendance-hr.html', 'label' => 'Open attendance review', 'tone' => 'primary'],
            ['href' => 'gym-schedule.html', 'label' => 'GYM schedule', 'tone' => 'secondary'],
        ],
    ];
}

/**
 * Empty year-level counters used by the Program Head dashboard.
 *
 * @return array<string,mixed>
 */
function programHeadEmptyYearBucket(string $yearLevel): array
{
    return [
        'yearLevel' => $yearLevel,
        'students' => 0,
        'blocked' => 0,
        'notEvaluated' => 0,
        'approved' => 0,
        'notEnrolled' => 0,
        'readyToEnroll' => 0,
        'regularReady' => 0,
        'irregularReady' => 0,
        'enrolled' => 0,
        'blocks' => 0,
        'blocksWithoutSchedule' => 0,
        'overCapacity' => 0,
        'seatsRemaining' => 0,
        'suggestedNewBlocks' => 0,
    ];
}

/**
 * @return array<string,mixed>
 */
function buildProgramHeadDashboard(string $userId): array
{
    $departmentId = requireProgramHeadDepartment($userId);
    $term = currentTermWindow();
    $academicYear = (int) $term['academicYear'];
    $semester = (string) $term['semester'];

    $deptNameStmt = db()->prepare('SELECT name FROM department WHERE uid = :uid LIMIT 1');
    $deptNameStmt->execute([':uid' => $departmentId]);
    $departmentName = (string) ($deptNameStmt->fetchColumn() ?: 'Your department');

    $yearLevels = SUBJECT_YEAR_LEVELS;
    $byYear = [];
    foreach ($yearLevels as $yearLevel) {
        $byYear[$yearLevel] = programHeadEmptyYearBucket($yearLevel);
    }

    $studentStmt = db()->prepare(
        'SELECT
            COALESCE(u.yearLevel, \'\') AS yearLevel,
            COALESCE(NULLIF(u.studentType, \'\'), \'Regular\') AS studentType,
            ' . enrollmentEvalStatusSql('u') . ' AS evalStatus,
            CASE WHEN EXISTS (
                SELECT 1 FROM block b
                WHERE b.studentId = u.uid AND LOWER(b.status) = \'active\'
            ) THEN 1 ELSE 0 END AS blocked,
            CASE WHEN EXISTS (
                SELECT 1 FROM enrollment e
                INNER JOIN schedule s ON s.uid = e.scheduleId
                WHERE e.studentId = u.uid
                  AND LOWER(e.status) IN (\'assigned\', \'distributed\')
                  AND s.academicYear = :enrollYear
                  AND s.semester = :enrollSemester
            ) THEN 1 ELSE 0 END AS enrolled,
            CASE WHEN EXISTS (
                SELECT 1 FROM classBlockMember m
                INNER JOIN classBlock cb ON cb.uid = m.classBlockId
                WHERE m.studentId = u.uid
                  AND cb.departmentId = :memberDept
                  AND cb.academicYear = :memberYear
                  AND cb.semester = :memberSemester
            ) THEN 1 ELSE 0 END AS inBlock
         FROM userProfile u
         WHERE u.role = \'Student\'
           AND u.status = \'Active\'
           AND u.departmentId = :studentDept'
    );
    $studentStmt->execute([
        ':enrollYear' => $academicYear,
        ':enrollSemester' => $semester,
        ':memberDept' => $departmentId,
        ':memberYear' => $academicYear,
        ':memberSemester' => $semester,
        ':studentDept' => $departmentId,
    ]);

    $totals = [
        'students' => 0,
        'blocked' => 0,
        'cleared' => 0,
        'notEvaluated' => 0,
        'readyToEvaluate' => 0,
        'approved' => 0,
        'rejected' => 0,
        'notEnrolled' => 0,
        'readyToEnroll' => 0,
        'regularReady' => 0,
        'irregularReady' => 0,
        'enrolled' => 0,
        'inBlockUnenrolled' => 0,
    ];

    foreach ($studentStmt->fetchAll() as $row) {
        $yearLevel = (string) ($row['yearLevel'] ?? '');
        if (!isset($byYear[$yearLevel])) {
            $yearLevel = $yearLevels[0];
        }
        $studentType = strcasecmp((string) ($row['studentType'] ?? ''), 'irregular') === 0
            ? 'Irregular'
            : 'Regular';
        $evalStatus = (string) ($row['evalStatus'] ?? ENROLLMENT_EVAL_PENDING);
        $blocked = ((int) $row['blocked']) === 1;
        $enrolled = ((int) $row['enrolled']) === 1;
        $inBlock = ((int) $row['inBlock']) === 1;

        $totals['students']++;
        $byYear[$yearLevel]['students']++;

        if ($blocked) {
            $totals['blocked']++;
            $byYear[$yearLevel]['blocked']++;
        } else {
            $totals['cleared']++;
        }

        if (strcasecmp($evalStatus, ENROLLMENT_EVAL_APPROVED) === 0) {
            $totals['approved']++;
            $byYear[$yearLevel]['approved']++;
        } elseif (strcasecmp($evalStatus, ENROLLMENT_EVAL_REJECTED) === 0) {
            $totals['rejected']++;
        } else {
            $totals['notEvaluated']++;
            $byYear[$yearLevel]['notEvaluated']++;
            if (!$blocked) {
                $totals['readyToEvaluate']++;
            }
        }

        if ($enrolled) {
            $totals['enrolled']++;
            $byYear[$yearLevel]['enrolled']++;
        } else {
            $totals['notEnrolled']++;
            $byYear[$yearLevel]['notEnrolled']++;
            if ($inBlock) {
                $totals['inBlockUnenrolled']++;
            }
            if (!$blocked && strcasecmp($evalStatus, ENROLLMENT_EVAL_APPROVED) === 0) {
                $totals['readyToEnroll']++;
                $byYear[$yearLevel]['readyToEnroll']++;
                if ($studentType === 'Irregular') {
                    $totals['irregularReady']++;
                    $byYear[$yearLevel]['irregularReady']++;
                } else {
                    $totals['regularReady']++;
                    $byYear[$yearLevel]['regularReady']++;
                }
            }
        }
    }

    $blocks = fetchClassBlocks($departmentId, null, $academicYear, $semester);
    $blockStats = [
        'count' => count($blocks),
        'withSchedule' => 0,
        'withoutSchedule' => 0,
        'overCapacity' => 0,
        'full' => 0,
        'empty' => 0,
        'seatsRemaining' => 0,
        'population' => 0,
    ];
    $blocksWithoutSchedule = [];
    $noTimetableNames = [];
    $overCapacityBlocks = [];

    // A student's own "Custom — …" block is not a section: leave it out of every count.
    $blocks = array_values(array_filter(
        $blocks,
        static fn(array $block): bool => !isStudentCustomClassBlock($block)
    ));

    foreach ($blocks as $block) {
        $yearLevel = (string) ($block['yearLevel'] ?? '');
        if (!isset($byYear[$yearLevel])) {
            $byYear[$yearLevel] = programHeadEmptyYearBucket($yearLevel);
        }
        $population = countClassBlockPopulation((string) $block['uid']);
        $scheduleCount = (int) ($block['scheduleCount'] ?? 0);
        $studentType = strcasecmp((string) ($block['studentType'] ?? ''), 'irregular') === 0
            ? 'Irregular'
            : 'Regular';
        $remaining = max(0, CLASS_BLOCK_SOFT_CAPACITY - $population);

        $byYear[$yearLevel]['blocks']++;
        $blockStats['population'] += $population;

        if ($scheduleCount > 0) {
            $blockStats['withSchedule']++;
        } else {
            $blockStats['withoutSchedule']++;
            $byYear[$yearLevel]['blocksWithoutSchedule']++;
            $noTimetableNames[$yearLevel][] = (string) ($block['name'] ?? 'Block');
            if (count($blocksWithoutSchedule) < 8) {
                $blocksWithoutSchedule[] = [
                    'name' => (string) ($block['name'] ?? 'Block'),
                    'yearLevel' => $yearLevel,
                ];
            }
        }

        if ($population <= 0) {
            $blockStats['empty']++;
        }
        if ($population >= CLASS_BLOCK_MAX_CAPACITY) {
            $blockStats['full']++;
        }
        if ($population > CLASS_BLOCK_SOFT_CAPACITY) {
            $blockStats['overCapacity']++;
            $byYear[$yearLevel]['overCapacity']++;
            if (count($overCapacityBlocks) < 8) {
                $overCapacityBlocks[] = [
                    'name' => (string) ($block['name'] ?? 'Block'),
                    'yearLevel' => $yearLevel,
                    'population' => $population,
                    'capacity' => CLASS_BLOCK_SOFT_CAPACITY,
                ];
            }
        }

        if ($studentType === 'Regular') {
            $byYear[$yearLevel]['seatsRemaining'] += $remaining;
            $blockStats['seatsRemaining'] += $remaining;
        }
    }

    $suggestions = [];
    $suggestedNewBlocks = 0;
    foreach ($byYear as $yearLevel => &$bucket) {
        $overflow = max(0, (int) $bucket['regularReady'] - (int) $bucket['seatsRemaining']);
        $suggested = 0;
        if ((int) $bucket['regularReady'] > 0 && (int) $bucket['blocks'] === 0) {
            $suggested = max(1, (int) ceil($bucket['regularReady'] / CLASS_BLOCK_SOFT_CAPACITY));
        } elseif ($overflow > 0) {
            $suggested = (int) ceil($overflow / CLASS_BLOCK_SOFT_CAPACITY);
        }
        $bucket['suggestedNewBlocks'] = $suggested;
        $suggestedNewBlocks += $suggested;
        if ($suggested > 0) {
            $suggestions[] = [
                'tone' => 'warn',
                'text' => sprintf(
                    '%s needs %d new regular class block%s for %d approved student%s waiting (about %d open seat%s left). Ask the Dean to create them.',
                    $yearLevel,
                    $suggested,
                    $suggested === 1 ? '' : 's',
                    (int) $bucket['regularReady'],
                    (int) $bucket['regularReady'] === 1 ? '' : 's',
                    (int) $bucket['seatsRemaining'],
                    (int) $bucket['seatsRemaining'] === 1 ? '' : 's'
                ),
                'href' => 'enrollment.html',
            ];
        }
        if ((int) $bucket['blocksWithoutSchedule'] > 0) {
            $names = $noTimetableNames[$yearLevel] ?? [];
            $count = (int) $bucket['blocksWithoutSchedule'];
            $suggestions[] = [
                'tone' => 'warn',
                'text' => sprintf(
                    '%s has %d class block%s with no timetable yet%s. Students cannot be fully enrolled until the Dean generates %s schedule.',
                    $yearLevel,
                    $count,
                    $count === 1 ? '' : 's',
                    $names ? ' (' . implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? ', …' : '') . ')' : '',
                    $count === 1 ? 'its' : 'their'
                ),
                'href' => 'subjects.html?noTimetable=' . rawurlencode((string) $yearLevel),
            ];
        }
        if ((int) $bucket['irregularReady'] > 0) {
            $suggestions[] = [
                'tone' => 'info',
                'text' => sprintf(
                    '%s has %d approved irregular student%s waiting. Place them on Irregular schedule instead of opening a new regular block.',
                    $yearLevel,
                    (int) $bucket['irregularReady'],
                    (int) $bucket['irregularReady'] === 1 ? '' : 's'
                ),
                'href' => 'irregular-schedule.html',
            ];
        }
    }
    unset($bucket);

    if ($totals['readyToEvaluate'] > 0) {
        array_unshift($suggestions, [
            'tone' => 'warn',
            'text' => sprintf(
                '%d cleared student%s still need evaluation before they can be assigned to a class block.',
                $totals['readyToEvaluate'],
                $totals['readyToEvaluate'] === 1 ? '' : 's'
            ),
            'href' => 'evaluation.html',
        ]);
    }
    if ($suggestions === []) {
        $suggestions[] = [
            'tone' => 'ok',
            'text' => 'No new class blocks are needed right now. Evaluation and block capacity look on track for this term.',
            'href' => 'enrollment.html',
        ];
    }

    $blockHoldStmt = db()->prepare(
        'SELECT LOWER(b.status) AS status, COUNT(*) AS cnt
         FROM block b
         WHERE b.departmentId = :departmentId
         GROUP BY LOWER(b.status)'
    );
    $blockHoldStmt->execute([':departmentId' => $departmentId]);
    $blockingCounts = ['Active' => 0, 'Cleared' => 0];
    foreach ($blockHoldStmt->fetchAll() as $row) {
        $status = strtolower((string) $row['status']) === 'active' ? 'Active' : 'Cleared';
        $blockingCounts[$status] = (int) $row['cnt'];
    }

    $reasonStmt = db()->prepare(
        'SELECT b.reason, COUNT(*) AS cnt
         FROM block b
         WHERE b.departmentId = :departmentId
           AND LOWER(b.status) = \'active\'
         GROUP BY b.reason
         ORDER BY cnt DESC, b.reason ASC
         LIMIT 8'
    );
    $reasonStmt->execute([':departmentId' => $departmentId]);
    $blockingReasons = [];
    foreach ($reasonStmt->fetchAll() as $row) {
        $reason = trim((string) $row['reason']);
        $blockingReasons[] = [
            'reason' => $reason !== '' ? $reason : 'Unspecified',
            'count' => (int) $row['cnt'],
        ];
    }

    $scheduleStmt = db()->prepare(
        'SELECT
            SUM(CASE WHEN LOWER(s.status) = \'confirmed\' THEN 1 ELSE 0 END) AS confirmedCount,
            SUM(CASE WHEN LOWER(s.status) = \'conflict\' THEN 1 ELSE 0 END) AS conflictCount,
            SUM(CASE WHEN LOWER(s.status) = \'draft\' THEN 1 ELSE 0 END) AS draftCount,
            SUM(CASE WHEN s.facultyId IS NULL OR s.facultyId = \'\' THEN 1 ELSE 0 END) AS tbfCount,
            COUNT(*) AS meetingCount
         FROM schedule s
         WHERE s.departmentId = :departmentId
           AND s.academicYear = :academicYear
           AND s.semester = :semester'
    );
    $scheduleStmt->execute([
        ':departmentId' => $departmentId,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
    ]);
    $scheduleRow = $scheduleStmt->fetch() ?: [];

    $assigned = fetchDepartmentEnrollments($departmentId, ENROLLMENT_STATUS_ASSIGNED);
    $distributed = fetchDepartmentEnrollments($departmentId, ENROLLMENT_STATUS_DISTRIBUTED);

    return [
        'role' => 'ProgramHead',
        'department' => [
            'uid' => $departmentId,
            'name' => $departmentName,
        ],
        'term' => [
            'label' => formatTermLabel($academicYear, $semester),
            'academicYear' => $academicYear,
            'semester' => $semester,
        ],
        'pipeline' => [
            'students' => $totals['students'],
            'blocked' => $totals['blocked'],
            'cleared' => $totals['cleared'],
            'notEvaluated' => $totals['notEvaluated'],
            'readyToEvaluate' => $totals['readyToEvaluate'],
            'approved' => $totals['approved'],
            'rejected' => $totals['rejected'],
            'notEnrolled' => $totals['notEnrolled'],
            'readyToEnroll' => $totals['readyToEnroll'],
            'regularReady' => $totals['regularReady'],
            'irregularReady' => $totals['irregularReady'],
            'enrolled' => $totals['enrolled'],
            'inBlockUnenrolled' => $totals['inBlockUnenrolled'],
            'hrefEvaluation' => 'evaluation.html',
            'hrefEnrollment' => 'enrollment.html',
            'hrefBlocking' => 'blocking.html',
        ],
        'pipelineChart' => [
            'labels' => ['Blocked', 'Not evaluated', 'Ready to enroll', 'Enrolled'],
            'values' => [
                $totals['blocked'],
                $totals['readyToEvaluate'],
                $totals['readyToEnroll'],
                $totals['enrolled'],
            ],
        ],
        'yearLevels' => array_values($byYear),
        'yearChart' => [
            'labels' => array_values($yearLevels),
            'students' => array_map(static fn(string $y): int => (int) $byYear[$y]['students'], $yearLevels),
            'readyToEnroll' => array_map(static fn(string $y): int => (int) $byYear[$y]['readyToEnroll'], $yearLevels),
            'enrolled' => array_map(static fn(string $y): int => (int) $byYear[$y]['enrolled'], $yearLevels),
            'seatsRemaining' => array_map(static fn(string $y): int => (int) $byYear[$y]['seatsRemaining'], $yearLevels),
        ],
        'pendingEnrollments' => [
            'count' => $totals['readyToEnroll'],
            'href' => 'enrollment.html',
        ],
        'classBlocks' => [
            'count' => $blockStats['count'],
            'withSchedule' => $blockStats['withSchedule'],
            'withoutSchedule' => $blockStats['withoutSchedule'],
            'overCapacity' => $blockStats['overCapacity'],
            'full' => $blockStats['full'],
            'empty' => $blockStats['empty'],
            'seatsRemaining' => $blockStats['seatsRemaining'],
            'population' => $blockStats['population'],
            'capacitySoft' => CLASS_BLOCK_SOFT_CAPACITY,
            'suggestedNewBlocks' => $suggestedNewBlocks,
            'withoutSchedulePreview' => $blocksWithoutSchedule,
            'overCapacityPreview' => $overCapacityBlocks,
            'href' => 'enrollment.html',
        ],
        'schedules' => [
            'meetings' => (int) ($scheduleRow['meetingCount'] ?? 0),
            'confirmed' => (int) ($scheduleRow['confirmedCount'] ?? 0),
            'conflict' => (int) ($scheduleRow['conflictCount'] ?? 0),
            'draft' => (int) ($scheduleRow['draftCount'] ?? 0),
            'tbf' => (int) ($scheduleRow['tbfCount'] ?? 0),
            'href' => 'subjects.html',
        ],
        'blocking' => [
            'active' => $blockingCounts['Active'],
            'cleared' => $blockingCounts['Cleared'],
            'studentsBlocked' => $totals['blocked'],
            'reasons' => $blockingReasons,
            'href' => 'blocking.html',
        ],
        'blockingChart' => [
            'labels' => [$departmentName],
            'active' => [$blockingCounts['Active']],
            'cleared' => [$blockingCounts['Cleared']],
            'href' => 'blocking.html',
        ],
        'distribution' => [
            'assigned' => count($assigned),
            'distributed' => count($distributed),
            'href' => 'enrollment.html',
        ],
        'suggestions' => $suggestions,
    ];
}
