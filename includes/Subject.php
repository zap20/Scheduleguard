<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/Department.php';
require_once __DIR__ . '/Term.php';

const SUBJECT_STATUS_ACTIVE = 'Active';
const SUBJECT_STATUS_ARCHIVED = 'Archived';

const SUBJECT_YEAR_LEVELS = ['1st Year', '2nd Year', '3rd Year', '4th Year'];
const SUBJECT_SEMESTERS = ['1st Semester', '2nd Semester', 'Summer'];
const SUBJECT_ROOM_TYPES = ['LAB', 'LECTURE'];
const SUBJECT_TYPES = ['MAJOR', 'MINOR'];

/** Earliest and latest times a subject's allowed window may use (matches the scheduler's day). */
const SUBJECT_WINDOW_MIN = '07:00';
const SUBJECT_WINDOW_MAX = '21:00';

/** "07:00:00" / "7:00" → "07:00"; anything else → null. */
function subjectWindowTime(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }
    if (!preg_match('/^(\d{1,2}):(\d{2})/', trim((string) $value), $m)) {
        return null;
    }
    $h = (int) $m[1];
    $min = (int) $m[2];
    if ($h > 23 || $min > 59) {
        return null;
    }
    return sprintf('%02d:%02d', $h, $min);
}

/**
 * The subject's allowed time window in minutes after midnight, or null when it may run any time.
 *
 * @param array<string,mixed> $subject
 * @return array{start:int,end:int}|null
 */
function subjectTimeWindowMinutes(array $subject): ?array
{
    $start = subjectWindowTime($subject['timeWindowStart'] ?? null);
    $end = subjectWindowTime($subject['timeWindowEnd'] ?? null);
    if ($start === null || $end === null) {
        return null;
    }
    [$sh, $sm] = array_map('intval', explode(':', $start));
    [$eh, $em] = array_map('intval', explode(':', $end));
    $s = $sh * 60 + $sm;
    $e = $eh * 60 + $em;
    return $e > $s ? ['start' => $s, 'end' => $e] : null;
}

/** "7:00 AM – 6:00 PM" for messages. */
function subjectTimeWindowLabel(array $subject): string
{
    $w = subjectTimeWindowMinutes($subject);
    if ($w === null) {
        return '';
    }
    $fmt = static function (int $mins): string {
        $h = intdiv($mins, 60);
        return sprintf('%d:%02d %s', (($h + 11) % 12) + 1, $mins % 60, $h < 12 ? 'AM' : 'PM');
    };
    return $fmt($w['start']) . ' – ' . $fmt($w['end']);
}

/**
 * Reads timeWindowEnabled / timeWindowStart / timeWindowEnd from subject input.
 *
 * @param array<string,mixed> $input
 * @return array{0:?string,1:?string}
 */
function validateSubjectTimeWindow(array $input): array
{
    $enabled = array_key_exists('timeWindowEnabled', $input)
        ? subjectFlagEnabled($input['timeWindowEnabled'], false)
        : (($input['timeWindowStart'] ?? null) !== null && ($input['timeWindowStart'] ?? '') !== '');
    if (!$enabled) {
        return [null, null];
    }
    $start = subjectWindowTime($input['timeWindowStart'] ?? null);
    $end = subjectWindowTime($input['timeWindowEnd'] ?? null);
    if ($start === null || $end === null) {
        throw new InvalidArgumentException('Set both a start and an end time for the allowed time range.');
    }
    if ($start < SUBJECT_WINDOW_MIN || $end > SUBJECT_WINDOW_MAX) {
        throw new InvalidArgumentException('The allowed time range must be between 7:00 AM and 9:00 PM.');
    }
    if ($end <= $start) {
        throw new InvalidArgumentException('The allowed time range must end after it starts.');
    }
    $probe = ['timeWindowStart' => $start, 'timeWindowEnd' => $end];
    $w = subjectTimeWindowMinutes($probe);
    if ($w === null || $w['end'] - $w['start'] < 60) {
        throw new InvalidArgumentException('The allowed time range must be at least 1 hour long.');
    }
    return [$start, $end];
}

/**
 * The same subject code appears once per curriculum (e.g. PE 2 in BSIT and BSIT-BA).
 * An allowed time range is a rule for the subject itself, so copy it to every
 * copy of that code owned by the same department.
 */
function syncSubjectTimeWindowByCode(string $departmentId, string $code, ?string $start, ?string $end): void
{
    db()->prepare(
        'UPDATE subject SET timeWindowStart = :start, timeWindowEnd = :end
         WHERE departmentId = :departmentId AND UPPER(TRIM(code)) = :code'
    )->execute([
        ':start' => $start,
        ':end' => $end,
        ':departmentId' => $departmentId,
        ':code' => strtoupper(trim($code)),
    ]);
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function mapSubjectRow(array $row): array
{
    $preferred = strtoupper((string) ($row['preferredRoomType'] ?? 'LECTURE'));
    if (!in_array($preferred, SUBJECT_ROOM_TYPES, true)) {
        $preferred = 'LECTURE';
    }

    $subjectType = strtoupper((string) ($row['subjectType'] ?? 'MAJOR'));
    if (!in_array($subjectType, SUBJECT_TYPES, true)) {
        $subjectType = 'MAJOR';
    }

    $lectureHours = (float) ($row['lectureHours'] ?? 0);
    $labHours = (float) ($row['labHours'] ?? 0);
    $labSessionCount = max(1, (int) ($row['labSessionCount'] ?? 1));
    $gymOnly = subjectFlagEnabled($row['gymOnly'] ?? 0, false);
    $campusOnly = subjectFlagEnabled($row['campusOnly'] ?? 0, false);
    $requiresRoom = subjectFlagEnabled($row['requiresRoom'] ?? 1, true);
    if ($gymOnly) {
        $campusOnly = false;
    }
    if ($gymOnly || $campusOnly) {
        $requiresRoom = true;
    }
    if (!$requiresRoom) {
        $gymOnly = false;
        $campusOnly = false;
    }

    $servingDepartmentId = $row['servingDepartmentId'] ?? null;
    if ($servingDepartmentId !== null && $servingDepartmentId !== '') {
        $servingDepartmentId = (string) $servingDepartmentId;
    } else {
        $servingDepartmentId = null;
    }

    return [
        'uid' => (string) $row['uid'],
        'departmentId' => (string) $row['departmentId'],
        'departmentName' => (string) ($row['departmentName'] ?? ''),
        'servingDepartmentId' => $servingDepartmentId,
        'servingDepartmentName' => (string) ($row['servingDepartmentName'] ?? ''),
        'code' => (string) $row['code'],
        'title' => (string) $row['title'],
        'yearLevel' => (string) $row['yearLevel'],
        'semester' => (string) $row['semester'],
        'curriculumYear' => (int) ($row['curriculumYear'] ?? 0),
        'curriculumId' => isset($row['curriculumId']) && $row['curriculumId'] !== null && $row['curriculumId'] !== ''
            ? (string) $row['curriculumId']
            : null,
        'curriculumMajorName' => (string) ($row['curriculumMajorName'] ?? ''),
        'curriculumIsActive' => (int) ($row['curriculumIsActive'] ?? 0) === 1,
        'subjectType' => $subjectType,
        'units' => (float) $row['units'],
        'lectureHours' => $lectureHours,
        'labHours' => $labHours,
        'labSessionCount' => $labSessionCount,
        'preferredRoomType' => $preferred,
        'gymOnly' => $gymOnly,
        'campusOnly' => $campusOnly,
        'requiresRoom' => $requiresRoom,
        'timeWindowStart' => subjectWindowTime($row['timeWindowStart'] ?? null),
        'timeWindowEnd' => subjectWindowTime($row['timeWindowEnd'] ?? null),
        'status' => (string) $row['status'],
        'createdAt' => (string) $row['createdAt'],
        'sessionSummary' => subjectSessionSummary($lectureHours, $labHours, $gymOnly, $requiresRoom, $campusOnly),
    ];
}

/**
 * Human-readable lec/lab breakdown for tables.
 * Lab hours are stored as totals; schedule generation may split a lab into 2 days.
 */
function subjectSessionSummary(
    float $lectureHours,
    float $labHours,
    bool $gymOnly = false,
    bool $requiresRoom = true,
    bool $campusOnly = false
): string {
    $parts = [];
    if ($lectureHours > 0) {
        $parts[] = 'Lec ' . formatSubjectHours($lectureHours);
    }
    if ($labHours > 0) {
        $parts[] = 'Lab ' . formatSubjectHours($labHours);
    }
    if (!$requiresRoom) {
        $parts[] = 'No room';
    } elseif ($gymOnly) {
        $parts[] = 'Gym';
    } elseif ($campusOnly) {
        $parts[] = 'Campus';
    }
    return $parts === [] ? '—' : implode(' · ', $parts);
}

function formatSubjectHours(float $hours): string
{
    $totalMinutes = (int) round($hours * 60);
    $h = intdiv($totalMinutes, 60);
    $m = $totalMinutes % 60;
    if ($h > 0 && $m > 0) {
        return $h . 'h ' . $m . 'm';
    }
    if ($h > 0) {
        return $h . 'h';
    }
    return $m . 'm';
}

function subjectFlagEnabled(mixed $value, bool $default = false): bool
{
    if ($value === null || $value === '') {
        return $default;
    }
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return ((int) $value) === 1;
    }
    $v = strtolower(trim((string) $value));
    if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
        return true;
    }
    if (in_array($v, ['0', 'false', 'no', 'off'], true)) {
        return false;
    }

    return $default;
}

function subjectIsGymOnly(array $subject): bool
{
    return subjectFlagEnabled($subject['gymOnly'] ?? false, false);
}

function subjectIsCampusOnly(array $subject): bool
{
    return !subjectIsGymOnly($subject)
        && subjectFlagEnabled($subject['campusOnly'] ?? false, false);
}

function subjectRequiresRoom(array $subject): bool
{
    if (subjectIsGymOnly($subject) || subjectIsCampusOnly($subject)) {
        return true;
    }

    return subjectFlagEnabled($subject['requiresRoom'] ?? true, true);
}

function subjectSelectSql(): string
{
    require_once __DIR__ . '/Curriculum.php';
    $hasCurriculum = curriculumTableExists() && subjectHasCurriculumIdColumn();
    $curriculumIdSql = $hasCurriculum ? 's.curriculumId' : 'NULL';
    $curriculumJoin = $hasCurriculum
        ? 'LEFT JOIN curriculum c ON c.uid = s.curriculumId'
        : '';
    $curriculumMetaSql = $hasCurriculum
        ? 'c.majorName AS curriculumMajorName,
                COALESCE(c.isActive, 0) AS curriculumIsActive,'
        : 'NULL AS curriculumMajorName,
                0 AS curriculumIsActive,';

    return 'SELECT
                s.uid,
                s.departmentId,
                s.servingDepartmentId,
                s.code,
                s.title,
                s.yearLevel,
                s.semester,
                s.curriculumYear,
                ' . $curriculumIdSql . ' AS curriculumId,
                ' . $curriculumMetaSql . '
                s.subjectType,
                s.units,
                s.lectureHours,
                s.labHours,
                s.labSessionCount,
                s.preferredRoomType,
                s.gymOnly,
                s.campusOnly,
                s.requiresRoom,
                s.timeWindowStart,
                s.timeWindowEnd,
                s.status,
                s.createdAt,
                d.name AS departmentName,
                sd.name AS servingDepartmentName
            FROM subject s
            INNER JOIN department d ON d.uid = s.departmentId
            ' . $curriculumJoin . '
            LEFT JOIN department sd ON sd.uid = s.servingDepartmentId';
}

function fetchSubjectById(string $subjectId): ?array
{
    $stmt = db()->prepare(subjectSelectSql() . ' WHERE s.uid = :uid LIMIT 1');
    $stmt->execute([':uid' => $subjectId]);
    $row = $stmt->fetch();
    return $row ? mapSubjectRow($row) : null;
}

/**
 * Collapse duplicate catalog rows that share the same owner department + code
 * (e.g. BSIT and BSIT-BA both listing GE 114). Keeps the active/newest copy.
 *
 * @param list<array<string,mixed>> $subjects
 * @return list<array<string,mixed>>
 */
function dedupeSubjectsByCode(array $subjects): array
{
    $best = [];
    $order = [];

    foreach ($subjects as $row) {
        $dept = (string) ($row['departmentId'] ?? '');
        $code = strtoupper(trim((string) ($row['code'] ?? '')));
        if ($code === '') {
            $order[] = '__empty__' . count($order);
            $best[end($order)] = $row;
            continue;
        }

        $key = $dept . '|' . $code;
        if (!isset($best[$key])) {
            $best[$key] = $row;
            $order[] = $key;
            continue;
        }

        $existing = $best[$key];
        $existingRank = subjectCatalogRank($existing);
        $newRank = subjectCatalogRank($row);
        if ($newRank > $existingRank) {
            $best[$key] = $row;
            continue;
        }
        if ($newRank === $existingRank) {
            $existingAt = (string) ($existing['createdAt'] ?? '');
            $newAt = (string) ($row['createdAt'] ?? '');
            if ($newAt > $existingAt) {
                $best[$key] = $row;
            }
        }
    }

    $deduped = [];
    foreach ($order as $key) {
        if (isset($best[$key])) {
            $deduped[] = $best[$key];
        }
    }
    return $deduped;
}

/**
 * @param array<string,mixed> $row
 */
function subjectCatalogRank(array $row): int
{
    $rank = (int) ($row['curriculumYear'] ?? 0);
    if (!empty($row['curriculumIsActive'])) {
        $rank += 100000;
    }
    return $rank;
}

/**
 * One row per owner-department + code for schedule generation.
 * Merges gym-only / no-room flags from every BSIT / BSIT-BA copy of that code.
 *
 * @param list<array<string,mixed>> $subjects
 * @return list<array<string,mixed>>
 */
function dedupeSubjectsForScheduling(array $subjects): array
{
    $grouped = [];
    $order = [];
    foreach ($subjects as $row) {
        $code = strtoupper(trim((string) ($row['code'] ?? '')));
        if ($code === '') {
            $order[] = '__empty__' . count($order);
            $grouped[end($order)] = [$row];
            continue;
        }
        $key = $code;
        if (!isset($grouped[$key])) {
            $grouped[$key] = [];
            $order[] = $key;
        }
        $grouped[$key][] = $row;
    }

    $out = [];
    foreach ($order as $key) {
        $copies = $grouped[$key] ?? [];
        if ($copies === []) {
            continue;
        }
        usort($copies, static function (array $a, array $b): int {
            return subjectSchedulingRank($b) <=> subjectSchedulingRank($a);
        });
        $best = $copies[0];
        foreach ($copies as $copy) {
            if (subjectIsGymOnly($copy)) {
                $best['gymOnly'] = true;
                $best['requiresRoom'] = true;
            } elseif (subjectIsCampusOnly($copy) && empty($best['gymOnly'])) {
                $best['campusOnly'] = true;
                $best['requiresRoom'] = true;
            }
            if (!subjectRequiresRoom($copy) && empty($best['gymOnly']) && empty($best['campusOnly'])) {
                $best['requiresRoom'] = false;
                $best['gymOnly'] = false;
                $best['campusOnly'] = false;
            }
        }
        $best['sessionSummary'] = subjectSessionSummary(
            (float) ($best['lectureHours'] ?? 0),
            (float) ($best['labHours'] ?? 0),
            subjectIsGymOnly($best),
            subjectRequiresRoom($best)
        );
        $out[] = $best;
    }

    return $out;
}

function subjectSchedulingRank(array $row): int
{
    $rank = subjectCatalogRank($row);
    if (trim((string) ($row['title'] ?? '')) !== '') {
        $rank += 50;
    }
    if (subjectIsGymOnly($row)) {
        $rank += 20;
    }
    if (!subjectRequiresRoom($row)) {
        $rank += 10;
    }

    return $rank;
}

/**
 * @param bool $forScheduling When true, include this department's majors plus
 *                            subjects that Serve this department only (never
 *                            subjects that Serve a different department).
 * @return list<array<string,mixed>>
 */
function fetchSubjects(
    ?string $departmentId = null,
    ?string $yearLevel = null,
    ?string $semester = null,
    ?string $status = SUBJECT_STATUS_ACTIVE,
    string $search = '',
    ?int $curriculumYear = null,
    ?string $subjectType = null,
    bool $forScheduling = false,
    ?string $servingDepartmentId = null,
    ?string $curriculumId = null
): array {
    $sql = subjectSelectSql() . ' WHERE 1 = 1';
    $params = [];

    if ($departmentId !== null && $departmentId !== '') {
        if ($forScheduling) {
            // Dean schedules only:
            // - majors owned by this department
            // - minors (any owner) whose Serves = this department
            // Never include a subject that Serves a different department.
            $sql .= ' AND (
                (s.departmentId = :departmentIdMajor AND s.subjectType = \'MAJOR\'
                    AND (s.servingDepartmentId IS NULL OR s.servingDepartmentId = :departmentIdMajorServe))
                OR s.servingDepartmentId = :departmentIdServing
            )';
            $params[':departmentIdMajor'] = $departmentId;
            $params[':departmentIdMajorServe'] = $departmentId;
            $params[':departmentIdServing'] = $departmentId;
        } else {
            $sql .= ' AND s.departmentId = :departmentId';
            $params[':departmentId'] = $departmentId;
        }
    }
    if ($servingDepartmentId !== null && $servingDepartmentId !== '') {
        if ($servingDepartmentId === 'none') {
            $sql .= ' AND s.servingDepartmentId IS NULL';
        } else {
            $sql .= ' AND s.servingDepartmentId = :servingDepartmentId';
            $params[':servingDepartmentId'] = $servingDepartmentId;
        }
    }
    if ($yearLevel !== null && $yearLevel !== '') {
        $sql .= ' AND s.yearLevel = :yearLevel';
        $params[':yearLevel'] = $yearLevel;
    }
    if ($semester !== null && $semester !== '') {
        $sql .= ' AND s.semester = :semester';
        $params[':semester'] = $semester;
    }
    if ($curriculumId !== null && $curriculumId !== '' && subjectHasCurriculumIdColumn()) {
        $sql .= ' AND s.curriculumId = :curriculumId';
        $params[':curriculumId'] = $curriculumId;
    } elseif ($curriculumYear !== null) {
        $sql .= ' AND s.curriculumYear = :curriculumYear';
        $params[':curriculumYear'] = $curriculumYear;
    }
    if ($subjectType !== null && $subjectType !== '') {
        $sql .= ' AND s.subjectType = :subjectType';
        $params[':subjectType'] = strtoupper($subjectType);
    }
    if ($status !== null && $status !== '') {
        $sql .= ' AND s.status = :status';
        $params[':status'] = $status;
    }
    if ($search !== '') {
        $sql .= ' AND (s.code LIKE :qCode OR s.title LIKE :qTitle)';
        $params[':qCode'] = '%' . $search . '%';
        $params[':qTitle'] = '%' . $search . '%';
    }

    $sql .= ' ORDER BY
                FIELD(s.yearLevel, \'1st Year\', \'2nd Year\', \'3rd Year\', \'4th Year\'),
                FIELD(s.semester, \'1st Semester\', \'2nd Semester\', \'Summer\'),
                FIELD(s.subjectType, \'MAJOR\', \'MINOR\'),
                s.curriculumYear DESC,
                s.code ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = array_map('mapSubjectRow', $stmt->fetchAll());
    if ($forScheduling) {
        return dedupeSubjectsForScheduling($rows);
    }

    return $rows;
}

/**
 * Catalog hours → meeting length. 30 / 60 / 90 / 120 / 150 / 180+ are all valid.
 */
function subjectDurationMinutes(float $hours): int
{
    if ($hours <= 0) {
        return 0;
    }
    $raw = (int) round($hours * 60);
    $rounded = (int) (round($raw / 30) * 30);

    return max(30, $rounded);
}

/**
 * Prefer two same-length meetings on different days when the block is 3h+.
 * Shorter work stays one meeting (60, 90, 120). Optimizer may collapse back
 * to one long block if a split will not fit.
 *
 * @return array{count:int,parts:list<int>,full:int}
 */
function subjectMeetingPlan(float $hours, int $forcedSplits = 1): array
{
    $full = subjectDurationMinutes($hours);
    if ($full <= 0) {
        $full = 90;
    }
    $split = $forcedSplits >= 2 || $full >= 180 ? 2 : 1;
    if ($split === 1) {
        return ['count' => 1, 'parts' => [$full], 'full' => $full];
    }

    $first = (int) (round(($full / 2) / 30) * 30);
    $first = max(30, $first);
    $second = $full - $first;
    if ($second < 30) {
        $first = (int) floor($full / 2 / 30) * 30;
        $first = max(30, $first);
        $second = max(30, $full - $first);
    }

    return ['count' => 2, 'parts' => [$first, $second], 'full' => $full];
}

/**
 * Expand a subject into lecture/lab schedule sessions (for the optimizer).
 *
 * Duration follows catalog lectureHours / labHours (30/60/90/120+ minutes).
 * Prefer split days for 3h+ (e.g. 90+90). Lecture → MST, lab → computer labs,
 * gym-only → GYM. requiresRoom=false (OJT) still gets a time block with no room.
 *
 * @param array<string,mixed> $subject
 * @return list<array<string,mixed>>
 */
function expandSubjectIntoSessions(array $subject): array
{
    $lectureHours = (float) ($subject['lectureHours'] ?? 0);
    $labHours = (float) ($subject['labHours'] ?? 0);
    $realId = (string) $subject['uid'];
    $code = (string) ($subject['code'] ?? '');
    $title = (string) ($subject['title'] ?? '');
    $units = isset($subject['units']) ? (float) $subject['units'] : null;
    $gymOnly = subjectIsGymOnly($subject);
    $requiresRoom = subjectRequiresRoom($subject);
    $window = subjectTimeWindowMinutes($subject);
    $venue = 'LECTURE';
    if (!$requiresRoom) {
        $venue = 'NONE';
    } elseif ($gymOnly) {
        $venue = 'GYM';
    } elseif (subjectIsCampusOnly($subject)) {
        $venue = 'CAMPUS';
    }

    $makeSession = static function (
        string $uidSuffix,
        string $sessionTitle,
        string $kind,
        string $preferred,
        int $durationMinutes,
        int $sessionIndex,
        int $sessionCount,
        int $collapseDurationMinutes = 0
    ) use ($realId, $code, $units, $lectureHours, $labHours, $requiresRoom, $window): array {
        $durationMinutes = max(30, $durationMinutes);
        $collapse = $collapseDurationMinutes > $durationMinutes
            ? $collapseDurationMinutes
            : $durationMinutes;

        return [
            'uid' => $realId . $uidSuffix,
            'subjectId' => $realId,
            'code' => $code,
            'title' => $sessionTitle,
            'units' => $units,
            'lectureHours' => $lectureHours,
            'labHours' => $labHours,
            'preferredRoomType' => $preferred,
            'requiresRoom' => $requiresRoom,
            'durationMinutes' => $durationMinutes,
            'collapseDurationMinutes' => $collapse,
            'allowCollapse' => $sessionCount >= 2 && $collapse > $durationMinutes,
            'sessionKind' => $kind,
            'sessionIndex' => $sessionIndex,
            'sessionCount' => $sessionCount,
            // Allowed time range (minutes after midnight); null = any time.
            'windowStartMinutes' => $window['start'] ?? null,
            'windowEndMinutes' => $window['end'] ?? null,
        ];
    };

    $appendPlan = static function (
        array $plan,
        string $kind,
        string $preferred,
        string $suffixBase,
        string $labelBase
    ) use ($makeSession): array {
        $out = [];
        $count = (int) $plan['count'];
        $parts = $plan['parts'];
        $full = (int) $plan['full'];
        for ($i = 1; $i <= $count; $i++) {
            $part = (int) ($parts[$i - 1] ?? $full);
            if ($count === 1) {
                $suffix = $suffixBase;
                $label = $labelBase;
            } else {
                $suffix = $suffixBase . $i;
                $label = $labelBase . ' ' . $i . '/' . $count;
            }
            $out[] = $makeSession(
                $suffix,
                $label,
                $kind,
                $preferred,
                $part,
                $i,
                $count,
                $full
            );
        }

        return $out;
    };

    if (!$requiresRoom) {
        $hours = $lectureHours + $labHours;
        if ($hours <= 0) {
            $hours = 1.5;
        }
        $plan = subjectMeetingPlan($hours, 1);
        $plan['count'] = 1;
        $plan['parts'] = [$plan['full']];

        return $appendPlan($plan, 'NONE', 'NONE', '#OFFSITE', $title);
    }

    if ($venue === 'GYM' || $venue === 'CAMPUS') {
        $hours = $lectureHours + $labHours;
        if ($hours <= 0) {
            $hours = 1.5;
        }

        return $appendPlan(
            subjectMeetingPlan($hours),
            $venue,
            $venue,
            '#' . $venue,
            $title
        );
    }

    if ($lectureHours <= 0 && $labHours <= 0) {
        $preferred = strtoupper((string) ($subject['preferredRoomType'] ?? 'LECTURE'));
        if ($preferred !== 'LAB' && $preferred !== 'LECTURE') {
            $preferred = 'LECTURE';
        }
        $kind = $preferred === 'LAB' ? 'LAB' : 'LECTURE';

        return [$makeSession('#MAIN', $title, $kind, $preferred, 90, 1, 1, 90)];
    }

    $sessions = [];
    if ($lectureHours > 0) {
        $sessions = array_merge(
            $sessions,
            $appendPlan(
                subjectMeetingPlan($lectureHours),
                'LECTURE',
                'LECTURE',
                '#LEC',
                $title . ' (Lecture)'
            )
        );
    }
    if ($labHours > 0) {
        $storedSplit = max(1, (int) ($subject['labSessionCount'] ?? 1));
        $sessions = array_merge(
            $sessions,
            $appendPlan(
                subjectMeetingPlan($labHours, $storedSplit),
                'LAB',
                'LAB',
                '#LAB',
                $title . ' (Lab)'
            )
        );
    }

    return $sessions;
}

/**
 * @param array<string,mixed> $input
 * @return array<string,mixed>
 */
function validateSubjectInput(array $input, bool $requireAll = true): array
{
    $departmentId = trim((string) ($input['departmentId'] ?? ''));
    $servingDepartmentId = trim((string) ($input['servingDepartmentId'] ?? ''));
    $servingDepartmentName = trim((string) ($input['servingDepartmentName'] ?? ''));
    $code = normalizeSubjectCode((string) ($input['code'] ?? ''));
    $title = trim((string) ($input['title'] ?? ''));
    $yearLevel = trim((string) ($input['yearLevel'] ?? ''));
    $semester = trim((string) ($input['semester'] ?? ''));
    $unitsRaw = $input['units'] ?? 3;
    $curriculumYearRaw = $input['curriculumYear'] ?? null;
    $curriculumYear = $curriculumYearRaw === null || $curriculumYearRaw === ''
        ? (int) date('Y')
        : (int) $curriculumYearRaw;
    $curriculumId = trim((string) ($input['curriculumId'] ?? ''));

    if ($curriculumId !== '') {
        require_once __DIR__ . '/Curriculum.php';
        if (!curriculumTableExists()) {
            throw new InvalidArgumentException('Curriculum tracks are not available yet.');
        }
        $curriculum = fetchCurriculumById($curriculumId);
        if ($curriculum === null) {
            throw new InvalidArgumentException('curriculumId not found.');
        }
        if ($departmentId !== '' && $departmentId !== $curriculum['departmentId']) {
            throw new InvalidArgumentException('curriculumId does not belong to the selected department.');
        }
        $departmentId = $departmentId !== '' ? $departmentId : $curriculum['departmentId'];
        $curriculumYear = (int) $curriculum['curriculumYear'];
    }

    $subjectType = strtoupper(trim((string) ($input['subjectType'] ?? 'MAJOR')));
    if ($subjectType === '') {
        $subjectType = 'MAJOR';
    }

    // Typed Serves name wins — resolve after subjectType so it is not overwritten.
    $departmentCreated = false;
    if ($servingDepartmentName !== '') {
        $dept = findOrCreateDepartmentByName($servingDepartmentName);
        $servingDepartmentId = $dept['uid'];
        $departmentCreated = !empty($dept['created']);
        $subjectType = 'MINOR';
    }

    $lectureHours = isset($input['lectureHours']) ? (float) $input['lectureHours'] : 0.0;
    $labHours = isset($input['labHours']) ? (float) $input['labHours'] : 0.0;
    $labSessionCount = isset($input['labSessionCount'])
        ? max(0, (int) $input['labSessionCount'])
        : 1;

    if ($requireAll) {
        $missing = [];
        foreach (
            [
                'departmentId' => $departmentId,
                'code' => $code,
                'yearLevel' => $yearLevel,
                'semester' => $semester,
            ] as $field => $value
        ) {
            if ($value === '') {
                $missing[] = $field;
            }
        }
        if ($missing !== []) {
            throw new InvalidArgumentException('Missing required fields: ' . implode(', ', $missing));
        }
    }

    if ($code !== '' && strlen($code) > 50) {
        throw new InvalidArgumentException('code must be 50 characters or fewer.');
    }
    if ($title !== '' && strlen($title) > 200) {
        throw new InvalidArgumentException('title must be 200 characters or fewer.');
    }
    if ($yearLevel !== '' && !in_array($yearLevel, SUBJECT_YEAR_LEVELS, true)) {
        throw new InvalidArgumentException('yearLevel must be one of: ' . implode(', ', SUBJECT_YEAR_LEVELS));
    }
    if ($semester !== '' && !in_array($semester, SUBJECT_SEMESTERS, true)) {
        throw new InvalidArgumentException('semester must be one of: ' . implode(', ', SUBJECT_SEMESTERS));
    }
    if ($curriculumYear < 2000 || $curriculumYear > 2100) {
        throw new InvalidArgumentException('curriculumYear must be between 2000 and 2100.');
    }
    if (!in_array($subjectType, SUBJECT_TYPES, true)) {
        throw new InvalidArgumentException('subjectType must be MAJOR or MINOR.');
    }

    $units = (float) $unitsRaw;
    if ($units <= 0 || $units > 30) {
        throw new InvalidArgumentException('units must be between 0.5 and 30.');
    }

    if ($lectureHours < 0 || $lectureHours > 12) {
        throw new InvalidArgumentException('lectureHours must be between 0 and 12.');
    }
    if ($labHours < 0 || $labHours > 12) {
        throw new InvalidArgumentException('labHours must be between 0 and 12.');
    }
    if ($lectureHours <= 0 && $labHours <= 0) {
        $hoursProvided = array_key_exists('lectureHours', $input)
            || array_key_exists('labHours', $input);
        if (!$hoursProvided) {
            $lectureHours = 1.5;
        }
    }

    $preferredRoomType = strtoupper(trim((string) ($input['preferredRoomType'] ?? '')));
    if ($preferredRoomType === '' || !in_array($preferredRoomType, SUBJECT_ROOM_TYPES, true)) {
        $preferredRoomType = $labHours > 0 && $lectureHours <= 0 ? 'LAB' : 'LECTURE';
    }

    $gymOnly = array_key_exists('gymOnly', $input)
        ? subjectFlagEnabled($input['gymOnly'], false)
        : false;
    $campusOnly = array_key_exists('campusOnly', $input)
        ? subjectFlagEnabled($input['campusOnly'], false)
        : false;
    $requiresRoom = array_key_exists('requiresRoom', $input)
        ? subjectFlagEnabled($input['requiresRoom'], true)
        : true;
    if ($gymOnly) {
        $campusOnly = false;
    }
    if ($gymOnly || $campusOnly) {
        $requiresRoom = true;
        $preferredRoomType = 'LECTURE';
    }
    if (!$requiresRoom) {
        $gymOnly = false;
        $campusOnly = false;
    }

    [$timeWindowStart, $timeWindowEnd] = validateSubjectTimeWindow($input);

    if ($departmentId !== '') {
        $stmt = db()->prepare('SELECT uid FROM department WHERE uid = :uid LIMIT 1');
        $stmt->execute([':uid' => $departmentId]);
        if (!$stmt->fetchColumn()) {
            throw new InvalidArgumentException('departmentId not found.');
        }
    }

    if ($subjectType === 'MAJOR') {
        $servingDepartmentId = '';
    } else {
        // Minors must name the program they serve (may be the same dept as owner).
        if ($servingDepartmentId === '') {
            throw new InvalidArgumentException(
                'Minor subjects require a Serving department (type a name such as CICT or Criminology).'
            );
        }
        $stmt = db()->prepare('SELECT uid FROM department WHERE uid = :uid LIMIT 1');
        $stmt->execute([':uid' => $servingDepartmentId]);
        if (!$stmt->fetchColumn()) {
            throw new InvalidArgumentException('servingDepartmentId not found.');
        }
    }

    return [
        'departmentId' => $departmentId,
        'servingDepartmentId' => $servingDepartmentId !== '' ? $servingDepartmentId : null,
        'code' => $code,
        'title' => $title,
        'yearLevel' => $yearLevel,
        'semester' => $semester,
        'curriculumYear' => $curriculumYear,
        'curriculumId' => $curriculumId !== '' ? $curriculumId : null,
        'subjectType' => $subjectType,
        'units' => $units,
        'lectureHours' => round($lectureHours, 2),
        'labHours' => round($labHours, 2),
        'labSessionCount' => $labSessionCount,
        'preferredRoomType' => $preferredRoomType,
        'gymOnly' => $gymOnly,
        'campusOnly' => $campusOnly,
        'requiresRoom' => $requiresRoom,
        'timeWindowStart' => $timeWindowStart,
        'timeWindowEnd' => $timeWindowEnd,
        'departmentCreated' => $departmentCreated,
    ];
}

function assertSubjectCodeAvailable(
    string $departmentId,
    string $code,
    int $curriculumYear,
    ?string $excludeUid = null,
    ?string $curriculumId = null
): void {
    if ($curriculumId !== null && $curriculumId !== '') {
        $sql = 'SELECT uid FROM subject
                WHERE curriculumId = :curriculumId
                  AND UPPER(code) = :code';
        $params = [
            ':curriculumId' => $curriculumId,
            ':code' => strtoupper($code),
        ];
    } else {
        $sql = 'SELECT uid FROM subject
                WHERE departmentId = :departmentId
                  AND UPPER(code) = :code
                  AND curriculumYear = :curriculumYear';
        $params = [
            ':departmentId' => $departmentId,
            ':code' => strtoupper($code),
            ':curriculumYear' => $curriculumYear,
        ];
    }
    if ($excludeUid) {
        $sql .= ' AND uid <> :uid';
        $params[':uid'] = $excludeUid;
    }
    $sql .= ' LIMIT 1';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    if ($stmt->fetchColumn()) {
        throw new InvalidArgumentException(
            'A subject with this code already exists in this curriculum.'
        );
    }
}

/**
 * @param array<string,mixed> $input
 * @return array<string,mixed>
 */
function createSubject(array $input): array
{
    $data = validateSubjectInput($input, true);
    assertSubjectCodeAvailable(
        $data['departmentId'],
        $data['code'],
        $data['curriculumYear'],
        null,
        $data['curriculumId']
    );

    $uid = generateUid();
    $stmt = db()->prepare(
        'INSERT INTO subject
            (uid, departmentId, servingDepartmentId, code, title, yearLevel, semester,
             curriculumYear, curriculumId, subjectType, units, lectureHours, labHours, labSessionCount,
             preferredRoomType, gymOnly, campusOnly, requiresRoom, timeWindowStart, timeWindowEnd, status, createdAt)
         VALUES
            (:uid, :departmentId, :servingDepartmentId, :code, :title, :yearLevel, :semester,
             :curriculumYear, :curriculumId, :subjectType, :units, :lectureHours, :labHours, :labSessionCount,
             :preferredRoomType, :gymOnly, :campusOnly, :requiresRoom, :timeWindowStart, :timeWindowEnd, :status, NOW())'
    );
    $stmt->execute([
        ':uid' => $uid,
        ':departmentId' => $data['departmentId'],
        ':servingDepartmentId' => $data['servingDepartmentId'],
        ':code' => $data['code'],
        ':title' => $data['title'],
        ':yearLevel' => $data['yearLevel'],
        ':semester' => $data['semester'],
        ':curriculumYear' => $data['curriculumYear'],
        ':curriculumId' => $data['curriculumId'],
        ':subjectType' => $data['subjectType'],
        ':units' => $data['units'],
        ':lectureHours' => $data['lectureHours'],
        ':labHours' => $data['labHours'],
        ':labSessionCount' => $data['labSessionCount'],
        ':preferredRoomType' => $data['preferredRoomType'],
        ':gymOnly' => $data['gymOnly'] ? 1 : 0,
        ':campusOnly' => $data['campusOnly'] ? 1 : 0,
        ':requiresRoom' => $data['requiresRoom'] ? 1 : 0,
        ':timeWindowStart' => $data['timeWindowStart'],
        ':timeWindowEnd' => $data['timeWindowEnd'],
        ':status' => SUBJECT_STATUS_ACTIVE,
    ]);

    if ($data['timeWindowStart'] !== null) {
        syncSubjectTimeWindowByCode($data['departmentId'], $data['code'], $data['timeWindowStart'], $data['timeWindowEnd']);
    }

    $subject = fetchSubjectById($uid);
    if ($subject === null) {
        throw new RuntimeException('Failed to load created subject.');
    }
    return $subject;
}

/**
 * @param array<string,mixed> $input
 * @return array<string,mixed>
 */
function updateSubject(string $subjectId, array $input): array
{
    $existing = fetchSubjectById($subjectId);
    if ($existing === null) {
        throw new InvalidArgumentException('Subject not found.');
    }

    $merged = [
        'departmentId' => array_key_exists('departmentId', $input)
            ? trim((string) $input['departmentId'])
            : $existing['departmentId'],
        'servingDepartmentId' => array_key_exists('servingDepartmentId', $input)
            ? ($input['servingDepartmentId'] === null || $input['servingDepartmentId'] === ''
                ? ''
                : trim((string) $input['servingDepartmentId']))
            : ($existing['servingDepartmentId'] ?? ''),
        'servingDepartmentName' => array_key_exists('servingDepartmentName', $input)
            ? trim((string) $input['servingDepartmentName'])
            : '',
        'code' => array_key_exists('code', $input)
            ? (string) $input['code']
            : $existing['code'],
        'title' => array_key_exists('title', $input)
            ? (string) $input['title']
            : $existing['title'],
        'yearLevel' => array_key_exists('yearLevel', $input)
            ? (string) $input['yearLevel']
            : $existing['yearLevel'],
        'semester' => array_key_exists('semester', $input)
            ? (string) $input['semester']
            : $existing['semester'],
        'curriculumYear' => array_key_exists('curriculumYear', $input)
            ? $input['curriculumYear']
            : $existing['curriculumYear'],
        'curriculumId' => array_key_exists('curriculumId', $input)
            ? trim((string) $input['curriculumId'])
            : ($existing['curriculumId'] ?? ''),
        'subjectType' => array_key_exists('subjectType', $input)
            ? $input['subjectType']
            : $existing['subjectType'],
        'units' => array_key_exists('units', $input)
            ? $input['units']
            : $existing['units'],
        'lectureHours' => array_key_exists('lectureHours', $input)
            ? $input['lectureHours']
            : $existing['lectureHours'],
        'labHours' => array_key_exists('labHours', $input)
            ? $input['labHours']
            : $existing['labHours'],
        'labSessionCount' => array_key_exists('labSessionCount', $input)
            ? $input['labSessionCount']
            : $existing['labSessionCount'],
        'preferredRoomType' => array_key_exists('preferredRoomType', $input)
            ? $input['preferredRoomType']
            : $existing['preferredRoomType'],
        'gymOnly' => array_key_exists('gymOnly', $input)
            ? $input['gymOnly']
            : ($existing['gymOnly'] ?? false),
        'campusOnly' => array_key_exists('campusOnly', $input)
            ? $input['campusOnly']
            : ($existing['campusOnly'] ?? false),
        'requiresRoom' => array_key_exists('requiresRoom', $input)
            ? $input['requiresRoom']
            : ($existing['requiresRoom'] ?? true),
        'timeWindowEnabled' => array_key_exists('timeWindowEnabled', $input)
            ? $input['timeWindowEnabled']
            : ($existing['timeWindowStart'] ?? null) !== null,
        'timeWindowStart' => array_key_exists('timeWindowStart', $input)
            ? $input['timeWindowStart']
            : ($existing['timeWindowStart'] ?? null),
        'timeWindowEnd' => array_key_exists('timeWindowEnd', $input)
            ? $input['timeWindowEnd']
            : ($existing['timeWindowEnd'] ?? null),
    ];

    $data = validateSubjectInput($merged, true);
    assertSubjectCodeAvailable(
        $data['departmentId'],
        $data['code'],
        $data['curriculumYear'],
        $subjectId,
        $data['curriculumId']
    );

    $stmt = db()->prepare(
        'UPDATE subject
         SET departmentId = :departmentId,
             servingDepartmentId = :servingDepartmentId,
             code = :code,
             title = :title,
             yearLevel = :yearLevel,
             semester = :semester,
             curriculumYear = :curriculumYear,
             curriculumId = :curriculumId,
             subjectType = :subjectType,
             units = :units,
             lectureHours = :lectureHours,
             labHours = :labHours,
             labSessionCount = :labSessionCount,
             preferredRoomType = :preferredRoomType,
             gymOnly = :gymOnly,
             campusOnly = :campusOnly,
             requiresRoom = :requiresRoom,
             timeWindowStart = :timeWindowStart,
             timeWindowEnd = :timeWindowEnd
         WHERE uid = :uid'
    );
    $stmt->execute([
        ':departmentId' => $data['departmentId'],
        ':servingDepartmentId' => $data['servingDepartmentId'],
        ':code' => $data['code'],
        ':title' => $data['title'],
        ':yearLevel' => $data['yearLevel'],
        ':semester' => $data['semester'],
        ':curriculumYear' => $data['curriculumYear'],
        ':curriculumId' => $data['curriculumId'],
        ':subjectType' => $data['subjectType'],
        ':units' => $data['units'],
        ':lectureHours' => $data['lectureHours'],
        ':labHours' => $data['labHours'],
        ':labSessionCount' => $data['labSessionCount'],
        ':preferredRoomType' => $data['preferredRoomType'],
        ':gymOnly' => $data['gymOnly'] ? 1 : 0,
        ':campusOnly' => $data['campusOnly'] ? 1 : 0,
        ':requiresRoom' => $data['requiresRoom'] ? 1 : 0,
        ':timeWindowStart' => $data['timeWindowStart'],
        ':timeWindowEnd' => $data['timeWindowEnd'],
        ':uid' => $subjectId,
    ]);

    if (array_key_exists('timeWindowEnabled', $input) || array_key_exists('timeWindowStart', $input)) {
        syncSubjectTimeWindowByCode($data['departmentId'], $data['code'], $data['timeWindowStart'], $data['timeWindowEnd']);
    }

    $subject = fetchSubjectById($subjectId);
    if ($subject === null) {
        throw new RuntimeException('Failed to load updated subject.');
    }
    return $subject;
}

/**
 * Soft-archive a subject (keeps FK history for past schedules).
 *
 * @return array<string,mixed>
 */
function archiveSubject(string $subjectId): array
{
    $existing = fetchSubjectById($subjectId);
    if ($existing === null) {
        throw new InvalidArgumentException('Subject not found.');
    }
    if ($existing['status'] === SUBJECT_STATUS_ARCHIVED) {
        return $existing;
    }

    $stmt = db()->prepare('UPDATE subject SET status = :status WHERE uid = :uid');
    $stmt->execute([
        ':status' => SUBJECT_STATUS_ARCHIVED,
        ':uid' => $subjectId,
    ]);

    $subject = fetchSubjectById($subjectId);
    if ($subject === null) {
        throw new RuntimeException('Failed to load archived subject.');
    }
    return $subject;
}

/**
 * @return string|null subject uid
 */
function findSubjectUidByCode(string $departmentId, string $code, ?int $curriculumYear = null): ?string
{
    $code = normalizeSubjectCode($code);
    if ($code === '' || $departmentId === '') {
        return null;
    }
    $sql = 'SELECT uid FROM subject
            WHERE departmentId = :departmentId
              AND UPPER(code) = :code';
    $params = [
        ':departmentId' => $departmentId,
        ':code' => $code,
    ];
    if ($curriculumYear !== null) {
        $sql .= ' AND curriculumYear = :curriculumYear';
        $params[':curriculumYear'] = $curriculumYear;
    }
    $sql .= ' ORDER BY curriculumYear DESC LIMIT 1';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $uid = $stmt->fetchColumn();
    return $uid ? (string) $uid : null;
}

/**
 * Find active subject by department + code, or create a stub curriculum row.
 * Used by schedule import / legacy bridges.
 *
 * @return array<string,mixed>
 */
function findOrCreateSubjectByCode(
    string $departmentId,
    string $code,
    string $title = '',
    string $yearLevel = '1st Year',
    string $semester = '1st Semester',
    float $units = 3.0,
    ?int $curriculumYear = null
): array {
    $code = normalizeSubjectCode($code);
    $curriculumYear = $curriculumYear ?? currentTermWindow()['academicYear'];
    $stmt = db()->prepare(
        'SELECT uid FROM subject
         WHERE departmentId = :departmentId
           AND UPPER(code) = :code
           AND curriculumYear = :curriculumYear
         LIMIT 1'
    );
    $stmt->execute([
        ':departmentId' => $departmentId,
        ':code' => $code,
        ':curriculumYear' => $curriculumYear,
    ]);
    $uid = $stmt->fetchColumn();
    if ($uid) {
        $subject = fetchSubjectById((string) $uid);
        if ($subject !== null) {
            return $subject;
        }
    }

    return createSubject([
        'departmentId' => $departmentId,
        'code' => $code,
        'title' => '',
        'yearLevel' => in_array($yearLevel, SUBJECT_YEAR_LEVELS, true) ? $yearLevel : '1st Year',
        'semester' => in_array($semester, SUBJECT_SEMESTERS, true) ? $semester : '1st Semester',
        'curriculumYear' => $curriculumYear,
        'units' => $units,
        'subjectType' => 'MAJOR',
        'lectureHours' => 0,
        'labHours' => 0,
        'labSessionCount' => 0,
    ]);
}

/**
 * Map operational schedule semester (1/2/Summer) to curriculum semester labels.
 */
function curriculumSemesterFromScheduleSemester(string $semester): string
{
    $s = strtolower(trim($semester));
    if ($s === '1' || $s === '1st' || $s === '1st semester') {
        return '1st Semester';
    }
    if ($s === '2' || $s === '2nd' || $s === '2nd semester') {
        return '2nd Semester';
    }
    if ($s === 'summer') {
        return 'Summer';
    }
    return '1st Semester';
}

function scheduleSemesterFromCurriculum(string $semester): string
{
    if ($semester === '2nd Semester') {
        return '2';
    }
    if ($semester === 'Summer') {
        return 'Summer';
    }
    return '1';
}

/**
 * After block import, set each subject's lecture/lab hours from LEC/LAB meeting totals.
 *
 * @param array<string,array{lectureHours:float,labHours:float,labSessionCount:int}> $hoursByCode
 */
function applySubjectCatalogHoursFromImport(
    string $departmentId,
    array $hoursByCode,
    int $curriculumYear
): int {
    $updated = 0;
    foreach ($hoursByCode as $code => $hours) {
        $code = strtoupper(trim((string) $code));
        $stmt = db()->prepare(
            'SELECT uid FROM subject
             WHERE departmentId = :departmentId
               AND UPPER(code) = :code
               AND curriculumYear = :curriculumYear
             LIMIT 1'
        );
        $stmt->execute([
            ':departmentId' => $departmentId,
            ':code' => $code,
            ':curriculumYear' => $curriculumYear,
        ]);
        $uid = $stmt->fetchColumn();
        if (!$uid) {
            $fallback = db()->prepare(
                'SELECT uid FROM subject
                 WHERE departmentId = :departmentId
                   AND UPPER(code) = :code
                 ORDER BY curriculumYear DESC
                 LIMIT 1'
            );
            $fallback->execute([
                ':departmentId' => $departmentId,
                ':code' => $code,
            ]);
            $uid = $fallback->fetchColumn();
        }
        if (!$uid) {
            continue;
        }

        $lec = (float) ($hours['lectureHours'] ?? 0);
        $lab = (float) ($hours['labHours'] ?? 0);
        $labSessions = (int) ($hours['labSessionCount'] ?? 0);
        updateSubject((string) $uid, [
            'lectureHours' => $lec,
            'labHours' => $lab,
            'labSessionCount' => $labSessions > 0 ? $labSessions : 0,
        ]);
        $updated++;
    }

    return $updated;
}

/**
 * Curriculum years for a department, newest first.
 *
 * @return list<array{curriculumYear:int,subjectCount:int,majorCount:int,minorCount:int,lastCreatedAt:?string}>
 */
function fetchCurriculumSummaries(?string $departmentId, ?string $status = SUBJECT_STATUS_ACTIVE): array
{
    require_once __DIR__ . '/Curriculum.php';
    if (curriculumTableExists()) {
        return fetchCurriculumRecords($departmentId, $status);
    }

    $sql = 'SELECT
                s.curriculumYear,
                COUNT(*) AS subjectCount,
                SUM(CASE WHEN s.subjectType = \'MAJOR\' THEN 1 ELSE 0 END) AS majorCount,
                SUM(CASE WHEN s.subjectType = \'MINOR\' THEN 1 ELSE 0 END) AS minorCount,
                MAX(s.createdAt) AS lastCreatedAt
            FROM subject s
            WHERE 1 = 1';
    $params = [];
    if ($departmentId !== null && $departmentId !== '') {
        $sql .= ' AND s.departmentId = :departmentId';
        $params[':departmentId'] = $departmentId;
    }
    if ($status !== null && $status !== '') {
        $sql .= ' AND s.status = :status';
        $params[':status'] = $status;
    }
    $sql .= ' GROUP BY s.curriculumYear ORDER BY s.curriculumYear DESC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = [];
    foreach ($stmt->fetchAll() as $row) {
        $rows[] = [
            'curriculumYear' => (int) $row['curriculumYear'],
            'subjectCount' => (int) $row['subjectCount'],
            'majorCount' => (int) $row['majorCount'],
            'minorCount' => (int) $row['minorCount'],
            'lastCreatedAt' => $row['lastCreatedAt'] !== null ? (string) $row['lastCreatedAt'] : null,
        ];
    }
    return $rows;
}

/**
 * Compare two curriculum years by subject code.
 *
 * @return array{
 *   fromYear:int,
 *   toYear:int,
 *   added:list<array<string,mixed>>,
 *   removed:list<array<string,mixed>>,
 *   changed:list<array{code:string,title:string,changes:list<string>}>
 * }
 */
function compareCurriculumYears(
    string $departmentId,
    int $fromYear,
    int $toYear,
    ?string $status = SUBJECT_STATUS_ACTIVE
): array {
    return compareCurriculumBySelection(
        fetchSubjects($departmentId, null, null, $status, '', $fromYear),
        fetchSubjects($departmentId, null, null, $status, '', $toYear),
        $fromYear,
        $toYear
    );
}

/**
 * @param list<array<string,mixed>> $older
 * @param list<array<string,mixed>> $newer
 * @return array{
 *   fromYear:int,
 *   toYear:int,
 *   added:list<array<string,mixed>>,
 *   removed:list<array<string,mixed>>,
 *   changed:list<array{code:string,title:string,changes:list<string>}>
 * }
 */
function compareCurriculumBySelection(
    array $older,
    array $newer,
    int $fromYear,
    int $toYear
): array {
    $byCode = static function (array $list): array {
        $map = [];
        foreach ($list as $row) {
            $map[strtoupper((string) $row['code'])] = $row;
        }
        return $map;
    };
    $oldMap = $byCode($older);
    $newMap = $byCode($newer);

    $added = [];
    $removed = [];
    $changed = [];

    foreach ($newMap as $code => $row) {
        if (!isset($oldMap[$code])) {
            $added[] = $row;
            continue;
        }
        $prev = $oldMap[$code];
        $diffs = [];
        foreach (['title', 'yearLevel', 'semester', 'units', 'lectureHours', 'labHours', 'subjectType'] as $field) {
            $a = (string) ($prev[$field] ?? '');
            $b = (string) ($row[$field] ?? '');
            if ($a !== $b) {
                $diffs[] = $field . ': ' . ($a !== '' ? $a : '—') . ' → ' . ($b !== '' ? $b : '—');
            }
        }
        if ($diffs !== []) {
            $changed[] = [
                'code' => (string) $row['code'],
                'title' => (string) ($row['title'] ?? ''),
                'changes' => $diffs,
            ];
        }
    }
    foreach ($oldMap as $code => $row) {
        if (!isset($newMap[$code])) {
            $removed[] = $row;
        }
    }

    return [
        'fromYear' => $fromYear,
        'toYear' => $toYear,
        'added' => $added,
        'removed' => $removed,
        'changed' => $changed,
    ];
}

/**
 * @return list<array<string,string>>
 */
function parseCurriculumCsv(string $path): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Unable to read CSV file.');
    }

    $first = fgets($handle);
    if ($first === false) {
        fclose($handle);
        throw new InvalidArgumentException('CSV file is empty. Use the curriculum template.');
    }
    $first = preg_replace('/^\xEF\xBB\xBF/', '', $first) ?? $first;
    $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
    rewind($handle);

    $header = null;
    $rows = [];
    $line = 0;

    while (($data = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
        $line++;
        if ($data === [null] || $data === false) {
            continue;
        }
        if (isset($data[0])) {
            $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $data[0]) ?? (string) $data[0];
        }
        if ($header === null) {
            $header = array_map(static fn($h) => strtolower(trim((string) $h)), $data);
            continue;
        }
        if (count(array_filter($data, static fn($v) => trim((string) $v) !== '')) === 0) {
            continue;
        }
        $assoc = [];
        foreach ($header as $i => $key) {
            $assoc[$key] = trim((string) ($data[$i] ?? ''));
        }
        $assoc['_rowNumber'] = (string) $line;
        $rows[] = $assoc;
    }
    fclose($handle);

    if ($header === null) {
        throw new InvalidArgumentException('CSV file is empty. Use the curriculum template.');
    }

    return $rows;
}

function curriculumCsvCell(array $row, array $keys): string
{
    foreach ($keys as $key) {
        if (isset($row[$key]) && trim((string) $row[$key]) !== '') {
            return trim((string) $row[$key]);
        }
    }
    return '';
}

function normalizeCurriculumYearLevel(string $value): string
{
    $v = strtolower(trim($value));
    $v = preg_replace('/\s+/', ' ', $v) ?? $v;
    if (in_array($v, ['1', '1st', 'first', '1st year', 'year 1'], true)) {
        return '1st Year';
    }
    if (in_array($v, ['2', '2nd', 'second', '2nd year', 'year 2'], true)) {
        return '2nd Year';
    }
    if (in_array($v, ['3', '3rd', 'third', '3rd year', 'year 3'], true)) {
        return '3rd Year';
    }
    if (in_array($v, ['4', '4th', 'fourth', '4th year', 'year 4'], true)) {
        return '4th Year';
    }
    return $value;
}

function normalizeCurriculumSemesterLabel(string $value): string
{
    $v = strtolower(trim($value));
    if (in_array($v, ['1', '1st', 'first', '1st semester', 'sem 1'], true)) {
        return '1st Semester';
    }
    if (in_array($v, ['2', '2nd', 'second', '2nd semester', 'sem 2'], true)) {
        return '2nd Semester';
    }
    if (in_array($v, ['summer', 'midyear', 'mid-year'], true)) {
        return 'Summer';
    }
    return $value;
}

/**
 * Import curriculum subjects from parsed CSV rows.
 * Existing codes are updated (title, hours, units) instead of skipped.
 *
 * @param list<array<string,string>> $rows
 * @return array{created:int,updated:int,skipped:int,failed:list<array{row:int,error:string,code:string}>}
 */
function importCurriculumSubjectsFromRows(
    array $rows,
    string $departmentId,
    ?int $curriculumYearOverride = null,
    ?string $curriculumId = null
): array {
    $curriculumYearFromTrack = null;
    if ($curriculumId !== null && $curriculumId !== '') {
        require_once __DIR__ . '/Curriculum.php';
        $curriculum = fetchCurriculumById($curriculumId);
        if ($curriculum === null) {
            throw new InvalidArgumentException('curriculumId not found.');
        }
        if ($curriculum['departmentId'] !== $departmentId) {
            throw new InvalidArgumentException('curriculumId does not belong to this department.');
        }
        $curriculumYearFromTrack = (int) $curriculum['curriculumYear'];
    }

    $created = 0;
    $updated = 0;
    $skipped = 0;
    $failed = [];

    foreach ($rows as $row) {
        $line = (int) ($row['_rowNumber'] ?? 0);
        $code = normalizeSubjectCode(
            curriculumCsvCell($row, ['code', 'subjectcode', 'subject_code', 'subject code'])
        );
        if ($code === '') {
            $failed[] = ['row' => $line, 'error' => 'code is required.', 'code' => ''];
            continue;
        }

        $yearRaw = curriculumCsvCell($row, ['curriculumyear', 'curriculum_year', 'curriculum year']);
        $curriculumYear = $curriculumYearFromTrack
            ?? $curriculumYearOverride
            ?? ($yearRaw !== '' ? (int) $yearRaw : (int) date('Y'));
        $title = curriculumCsvCell($row, ['title', 'name', 'subjectname', 'subject_name', 'subject title']);
        $yearLevel = normalizeCurriculumYearLevel(
            curriculumCsvCell($row, ['yearlevel', 'year_level', 'year level', 'yearlevelname'])
        );
        $semester = normalizeCurriculumSemesterLabel(
            curriculumCsvCell($row, ['semester', 'sem', 'term'])
        );
        $unitsCell = curriculumCsvCell($row, ['units', 'unit']);
        $lecCell = curriculumCsvCell($row, ['lecturehours', 'lecture_hours', 'lecture hours', 'lecture', 'lec']);
        $labCell = curriculumCsvCell($row, ['labhours', 'lab_hours', 'lab hours', 'lab']);
        $typeCell = strtoupper(curriculumCsvCell($row, ['subjecttype', 'subject_type', 'type']));
        $serves = curriculumCsvCell($row, [
            'servingdepartment',
            'serving_department',
            'serves',
            'serving department',
        ]);
        $gymCell = curriculumCsvCell($row, ['gymonly', 'gym_only', 'gym only', 'gym']);
        $needsRoomCell = curriculumCsvCell($row, [
            'requiresroom',
            'requires_room',
            'needsroom',
            'needs a room',
            'needs room',
        ]);

        $uid = null;
        if ($curriculumId !== null && $curriculumId !== '') {
            $stmt = db()->prepare(
                'SELECT uid FROM subject
                 WHERE curriculumId = :curriculumId AND UPPER(code) = :code
                 LIMIT 1'
            );
            $stmt->execute([
                ':curriculumId' => $curriculumId,
                ':code' => strtoupper($code),
            ]);
            $uid = $stmt->fetchColumn() ?: null;
        }
        if (!$uid) {
            $uid = findSubjectUidByCode($departmentId, $code, $curriculumYear)
                ?? findSubjectUidByCode($departmentId, $code, null);
        }

        try {
            if ($uid) {
                $patch = [];
                if ($title !== '') {
                    $patch['title'] = $title;
                }
                if ($yearLevel !== '' && in_array($yearLevel, SUBJECT_YEAR_LEVELS, true)) {
                    $patch['yearLevel'] = $yearLevel;
                }
                if ($semester !== '' && in_array($semester, SUBJECT_SEMESTERS, true)) {
                    $patch['semester'] = $semester;
                }
                if ($unitsCell !== '') {
                    $patch['units'] = (float) $unitsCell;
                }
                if ($lecCell !== '') {
                    $patch['lectureHours'] = (float) $lecCell;
                }
                if ($labCell !== '') {
                    $patch['labHours'] = (float) $labCell;
                }
                if ($typeCell !== '') {
                    $patch['subjectType'] = $typeCell;
                }
                if ($serves !== '') {
                    $patch['servingDepartmentName'] = $serves;
                }
                if ($gymCell !== '') {
                    $patch['gymOnly'] = subjectFlagEnabled($gymCell, false);
                }
                if ($needsRoomCell !== '') {
                    $patch['requiresRoom'] = subjectFlagEnabled($needsRoomCell, true);
                }
                if ($patch === []) {
                    $skipped++;
                    continue;
                }
                updateSubject($uid, $patch);
                $updated++;
                continue;
            }

            $input = [
                'departmentId' => $departmentId,
                'code' => $code,
                'title' => $title,
                'yearLevel' => $yearLevel,
                'semester' => $semester,
                'curriculumYear' => $curriculumYear,
                'curriculumId' => $curriculumId,
                'units' => $unitsCell !== '' ? (float) $unitsCell : 3.0,
                'lectureHours' => $lecCell !== '' ? (float) $lecCell : 0.0,
                'labHours' => $labCell !== '' ? (float) $labCell : 0.0,
                'subjectType' => $typeCell !== '' ? $typeCell : 'MAJOR',
                'servingDepartmentName' => $serves,
                'gymOnly' => $gymCell !== '' ? subjectFlagEnabled($gymCell, false) : false,
                'requiresRoom' => $needsRoomCell !== '' ? subjectFlagEnabled($needsRoomCell, true) : true,
            ];
            if ($input['subjectType'] === '' && $serves === '') {
                $input['subjectType'] = 'MAJOR';
            }
            createSubject($input);
            $created++;
        } catch (InvalidArgumentException $e) {
            $failed[] = ['row' => $line, 'error' => $e->getMessage(), 'code' => $code];
        } catch (Throwable $e) {
            $failed[] = ['row' => $line, 'error' => $e->getMessage(), 'code' => $code];
        }
    }

    return [
        'created' => $created,
        'updated' => $updated,
        'skipped' => $skipped,
        'failed' => $failed,
    ];
}

function csvEscapeCell(string $value): string
{
    if (strpbrk($value, ",\"\n\r") === false) {
        return $value;
    }
    return '"' . str_replace('"', '""', $value) . '"';
}

/**
 * CSV matching the curriculum import template.
 *
 * @param list<array<string,mixed>> $subjects
 */
function buildCurriculumExportCsv(array $subjects): string
{
    $headers = [
        'code',
        'title',
        'yearLevel',
        'semester',
        'curriculumYear',
        'units',
        'lectureHours',
        'labHours',
        'subjectType',
        'servingDepartment',
        'gymOnly',
        'requiresRoom',
    ];
    $lines = [implode(',', $headers)];
    foreach ($subjects as $row) {
        $lec = (float) ($row['lectureHours'] ?? 0);
        $lab = (float) ($row['labHours'] ?? 0);
        $units = (float) ($row['units'] ?? 0);
        $lines[] = implode(',', [
            csvEscapeCell((string) ($row['code'] ?? '')),
            csvEscapeCell((string) ($row['title'] ?? '')),
            csvEscapeCell((string) ($row['yearLevel'] ?? '')),
            csvEscapeCell((string) ($row['semester'] ?? '')),
            csvEscapeCell((string) ((int) ($row['curriculumYear'] ?? 0))),
            csvEscapeCell($units == (int) $units ? (string) (int) $units : (string) $units),
            csvEscapeCell($lec == (int) $lec ? (string) (int) $lec : (string) $lec),
            csvEscapeCell($lab == (int) $lab ? (string) (int) $lab : (string) $lab),
            csvEscapeCell((string) ($row['subjectType'] ?? 'MAJOR')),
            csvEscapeCell((string) ($row['servingDepartmentName'] ?? '')),
            csvEscapeCell(!empty($row['gymOnly']) ? '1' : '0'),
            csvEscapeCell(subjectRequiresRoom($row) ? '1' : '0'),
        ]);
    }
    return implode("\n", $lines) . "\n";
}
