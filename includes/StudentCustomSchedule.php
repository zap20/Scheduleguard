<?php

declare(strict_types=1);

require_once __DIR__ . '/ClassBlock.php';
require_once __DIR__ . '/Enrollment.php';
require_once __DIR__ . '/Schedule.php';
require_once __DIR__ . '/ScheduleCommand.php';
require_once __DIR__ . '/StudentEvaluation.php';
require_once __DIR__ . '/ScheduleOptimizer.php';

const STUDENT_CUSTOM_BLOCK_PREFIX = 'Custom — ';

/** Schedules visible for irregular pick lists (draft blocks from Dean import included). */
const IRREGULAR_PICKABLE_SCHEDULE_STATUSES = ['draft', 'confirmed', 'conflict'];

function isPickableScheduleStatus(string $status): bool
{
    return in_array(strtolower(trim($status)), IRREGULAR_PICKABLE_SCHEDULE_STATUSES, true);
}

/**
 * Confirm draft/conflict rows so enrollment is allowed.
 *
 * @return array<string,mixed>|null
 */
function ensureScheduleConfirmedForEnrollment(string $scheduleId): ?array
{
    $row = fetchScheduleById($scheduleId);
    if ($row === null) {
        return null;
    }
    $status = strtolower((string) ($row['status'] ?? ''));
    if ($status === 'confirmed') {
        return $row;
    }
    if ($status === 'draft' || $status === 'conflict') {
        $result = attemptConfirmSchedule($scheduleId);
        if (!empty($result['confirmed'])) {
            return is_array($result['schedule'] ?? null) ? $result['schedule'] : fetchScheduleById($scheduleId);
        }

        return null;
    }

    return null;
}

function isStudentCustomBlockName(string $name): bool
{
    return str_starts_with(trim($name), STUDENT_CUSTOM_BLOCK_PREFIX);
}

/**
 * @return list<string>
 */
function splitMultiSubjectCommandText(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return [];
    }
    $parts = preg_split('/[\n,;]+/', $raw) ?: [];
    $out = [];
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part !== '') {
            $out[] = $part;
        }
    }

    return $out;
}

/**
 * Approved irregular students in a department.
 *
 * @return list<array<string,mixed>>
 */
function fetchApprovedIrregularStudents(string $departmentId): array
{
    $term = currentTermWindow();
    $stmt = db()->prepare(
        'SELECT u.uid, u.firstName, u.lastName, u.email, u.schoolId, u.yearLevel, u.studentType,
                ' . enrollmentEvalStatusSql('u') . ' AS enrollmentEvalStatus,
                (
                    SELECT COUNT(*) FROM enrollment e
                    INNER JOIN schedule s ON s.uid = e.scheduleId
                    WHERE e.studentId = u.uid
                      AND LOWER(e.status) IN (\'assigned\', \'distributed\')
                      AND s.academicYear = :enrollYear
                      AND s.semester = :enrollSemester
                ) AS meetingCount
         FROM userProfile u
         WHERE u.role = \'Student\'
           AND u.status = \'Active\'
           AND u.departmentId = :departmentId
           AND u.studentType = \'Irregular\'
           AND ' . enrollmentEvalStatusSql('u') . ' = \'Approved\'
         ORDER BY u.lastName ASC, u.firstName ASC'
    );
    $stmt->execute([
        ':departmentId' => $departmentId,
        ':enrollYear' => (int) $term['academicYear'],
        ':enrollSemester' => (string) $term['semester'],
    ]);

    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $studentId = (string) $row['uid'];
        if (!isStudentCleared($studentId)) {
            continue;
        }
        $meetingCount = (int) ($row['meetingCount'] ?? 0);
        $out[] = [
            'uid' => $studentId,
            'firstName' => (string) $row['firstName'],
            'lastName' => (string) $row['lastName'],
            'fullName' => trim((string) $row['firstName'] . ' ' . (string) $row['lastName']),
            'email' => (string) $row['email'],
            'schoolId' => (string) ($row['schoolId'] ?? ''),
            'yearLevel' => (string) ($row['yearLevel'] ?? ''),
            'studentType' => (string) ($row['studentType'] ?? ''),
            'enrollmentEvalStatus' => (string) ($row['enrollmentEvalStatus'] ?? ENROLLMENT_EVAL_PENDING),
            'meetingCount' => $meetingCount,
            'hasSchedule' => $meetingCount > 0,
        ];
    }

    return $out;
}

/**
 * @return array<string,mixed>|null
 */
function fetchStudentCustomBlock(string $studentId, int $academicYear, string $semester): ?array
{
    $studentStmt = db()->prepare(
        'SELECT schoolId FROM userProfile WHERE uid = :uid LIMIT 1'
    );
    $studentStmt->execute([':uid' => $studentId]);
    $schoolId = trim((string) ($studentStmt->fetchColumn() ?: ''));
    if ($schoolId === '') {
        return null;
    }

    $baseName = STUDENT_CUSTOM_BLOCK_PREFIX . $schoolId;
    $stmt = db()->prepare(
        'SELECT cb.uid
         FROM classBlock cb
         INNER JOIN classBlockMember m ON m.classBlockId = cb.uid AND m.studentId = :studentId
         WHERE cb.academicYear = :academicYear
           AND cb.semester = :semester
           AND cb.name LIKE :namePattern
         ORDER BY cb.createdAt DESC
         LIMIT 1'
    );
    $stmt->execute([
        ':studentId' => $studentId,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
        ':namePattern' => $baseName . '%',
    ]);
    $blockId = $stmt->fetchColumn();
    if (!$blockId) {
        return null;
    }

    return fetchClassBlockById((string) $blockId);
}

/**
 * @return array<string,mixed>
 */
function ensureStudentCustomBlock(string $studentId, string $assignedBy): array
{
    $studentStmt = db()->prepare(
        'SELECT uid, role, status, departmentId, yearLevel, studentType, schoolId
         FROM userProfile WHERE uid = :uid LIMIT 1'
    );
    $studentStmt->execute([':uid' => $studentId]);
    $student = $studentStmt->fetch();
    if (!$student || ($student['role'] ?? '') !== 'Student') {
        throw new InvalidArgumentException('Student not found.');
    }
    if (strcasecmp((string) ($student['studentType'] ?? ''), 'Irregular') !== 0) {
        throw new InvalidArgumentException('Custom schedules are only for Irregular students.');
    }

    $term = currentTermWindow();
    $existing = fetchStudentCustomBlock(
        $studentId,
        (int) $term['academicYear'],
        (string) $term['semester']
    );
    if ($existing !== null) {
        return $existing;
    }

    $schoolId = trim((string) ($student['schoolId'] ?? ''));
    $label = $schoolId !== '' ? $schoolId : substr($studentId, 0, 8);
    $nameOverride = STUDENT_CUSTOM_BLOCK_PREFIX . $label;

    $slot = ensureNextClassBlock(
        (string) $student['departmentId'],
        (string) $student['yearLevel'],
        (int) $term['academicYear'],
        (string) $term['semester'],
        $assignedBy,
        STUDENT_TYPE_IRREGULAR,
        $nameOverride
    );

    $block = fetchClassBlockById((string) $slot['uid']);
    if ($block === null) {
        throw new RuntimeException('Failed to create custom class block.');
    }

    return $block;
}

/**
 * All class blocks with confirmed meetings (regular + irregular, excluding custom).
 *
 * @return list<array<string,mixed>>
 */
function fetchBlockOfferingCatalog(
    string $departmentId,
    ?string $yearLevel,
    int $academicYear,
    string $semester,
    ?string $blockTypeFilter = null
): array {
    $blocks = fetchClassBlocks($departmentId, $yearLevel, $academicYear, $semester);
    $out = [];
    foreach ($blocks as $block) {
        if (isStudentCustomBlockName((string) ($block['name'] ?? ''))) {
            continue;
        }
        $studentType = strtolower((string) ($block['studentType'] ?? 'regular'));
        $blockKind = $studentType === 'irregular' ? 'irregular' : 'regular';
        if ($blockTypeFilter !== null && $blockTypeFilter !== '' && $blockKind !== strtolower($blockTypeFilter)) {
            continue;
        }
        $schedules = fetchSchedulesForClassBlock((string) $block['uid']);
        $confirmed = array_values(array_filter(
            $schedules,
            static fn ($row) => isPickableScheduleStatus((string) ($row['status'] ?? ''))
        ));
        if ($confirmed === []) {
            continue;
        }
        $codes = [];
        foreach ($confirmed as $row) {
            $code = trim((string) ($row['subjectCode'] ?? ''));
            if ($code !== '' && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }
        $out[] = [
            'uid' => (string) $block['uid'],
            'name' => (string) $block['name'],
            'yearLevel' => (string) $block['yearLevel'],
            'studentType' => (string) $block['studentType'],
            'blockKind' => $blockKind,
            'scheduleCount' => count($confirmed),
            'memberCount' => (int) ($block['memberCount'] ?? 0),
            'subjectCodes' => $codes,
            'schedules' => array_map('mapOfferingScheduleRow', $confirmed),
        ];
    }

    return $out;
}

/** @deprecated use fetchBlockOfferingCatalog */
function fetchIrregularOfferingCatalog(
    string $departmentId,
    ?string $yearLevel,
    int $academicYear,
    string $semester
): array {
    return fetchBlockOfferingCatalog($departmentId, $yearLevel, $academicYear, $semester, 'irregular');
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function mapOfferingScheduleRow(array $row): array
{
    return [
        'uid' => (string) $row['uid'],
        'subjectCode' => (string) ($row['subjectCode'] ?? ''),
        'subjectName' => (string) ($row['subjectName'] ?? ''),
        'day' => (string) ($row['day'] ?? ''),
        'startTime' => (string) ($row['startTime'] ?? ''),
        'endTime' => (string) ($row['endTime'] ?? ''),
        'roomLabel' => (string) ($row['roomLabel'] ?? ''),
        'instructor' => (string) ($row['instructor'] ?? ''),
        'blockName' => (string) ($row['blockName'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
    ];
}

function normalizeSubjectCodeInput(string $raw): string
{
    return normalizeSubjectCode(trim($raw));
}

/**
 * Complete meeting sets for a subject code (one set per class block offering).
 *
 * @return list<array<string,mixed>>
 */
function findSubjectOfferingSetsByCode(
    string $departmentId,
    string $subjectCodeRaw,
    int $academicYear,
    string $semester
): array {
    $target = normalizeSubjectCodeInput($subjectCodeRaw);
    if ($target === '') {
        return [];
    }

    $stmt = db()->prepare(
        scheduleSelectSql() . '
         INNER JOIN classBlock cb ON cb.uid = s.classBlockId
         WHERE cb.departmentId = :departmentId
           AND s.academicYear = :academicYear
           AND s.semester = :semester
           AND LOWER(s.status) IN (\'draft\', \'confirmed\', \'conflict\')
           AND cb.name NOT LIKE :customPrefix
         ORDER BY cb.name ASC, s.day, s.startTime'
    );
    $stmt->execute([
        ':departmentId' => $departmentId,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
        ':customPrefix' => STUDENT_CUSTOM_BLOCK_PREFIX . '%',
    ]);

    $byBlock = [];
    foreach ($stmt->fetchAll() as $row) {
        $mapped = mapScheduleRow($row);
        $code = normalizeSubjectCodeInput((string) ($mapped['subjectCode'] ?? ''));
        if ($code !== $target) {
            continue;
        }
        $blockId = (string) ($mapped['classBlockId'] ?? '');
        if ($blockId === '') {
            continue;
        }
        if (!isset($byBlock[$blockId])) {
            $blockType = strtolower((string) ($mapped['studentType'] ?? 'regular'));
            $byBlock[$blockId] = [
                'classBlockId' => $blockId,
                'blockName' => (string) ($mapped['blockName'] ?? ''),
                'blockKind' => $blockType === 'irregular' ? 'irregular' : 'regular',
                'yearLevel' => (string) ($mapped['yearLevel'] ?? ''),
                'subjectCode' => (string) ($mapped['subjectCode'] ?? ''),
                'scheduleIds' => [],
                'schedules' => [],
            ];
        }
        $byBlock[$blockId]['scheduleIds'][] = (string) $mapped['uid'];
        $byBlock[$blockId]['schedules'][] = mapOfferingScheduleRow($mapped);
    }

    return array_values($byBlock);
}

/**
 * Subject offering sets that do not overlap the student's current schedule.
 *
 * @return list<array<string,mixed>>
 */
function findConflictFreeSubjectOptions(
    string $studentId,
    string $subjectCodeRaw,
    string $departmentId,
    int $academicYear,
    string $semester
): array {
    $subjectCode = normalizeSubjectCodeInput($subjectCodeRaw);
    if ($subjectCode === '') {
        throw new InvalidArgumentException('Enter a subject code like IT 322.');
    }

    $sets = findSubjectOfferingSetsByCode($departmentId, $subjectCode, $academicYear, $semester);
    $existingIds = array_map(
        static fn (array $row): string => (string) $row['scheduleId'],
        fetchDistributedStudentSchedule($studentId)
    );

    $options = [];
    foreach ($sets as $set) {
        $newIds = array_values(array_diff($set['scheduleIds'], $existingIds));
        if ($newIds === []) {
            continue;
        }
        $conflicts = checkStudentScheduleTimeConflicts($studentId, $newIds);
        $options[] = array_merge($set, [
            'scheduleIds' => $newIds,
            'scheduleCount' => count($newIds),
            'conflictFree' => $conflicts === [],
            'conflicts' => $conflicts,
            'hasDraft' => array_reduce(
                $set['schedules'] ?? [],
                static fn (bool $carry, array $row): bool => $carry
                    || strtolower((string) ($row['status'] ?? '')) === 'draft',
                false
            ),
        ]);
    }

    usort($options, static function (array $a, array $b): int {
        if ($a['conflictFree'] !== $b['conflictFree']) {
            return $a['conflictFree'] ? -1 : 1;
        }
        return strcmp((string) $a['blockName'], (string) $b['blockName']);
    });

    return [
        'subjectCode' => $subjectCode,
        'subjectCodeDisplay' => $sets[0]['subjectCode'] ?? $subjectCodeRaw,
        'options' => $options,
        'missing' => $sets === [] ? [$subjectCode] : [],
    ];
}

/**
 * @param list<string> $scheduleIds
 * @return array<string,mixed>
 */
function addSchedulesToStudent(string $studentId, array $scheduleIds, string $assignedBy): array
{
    return applyStudentCustomSchedule($studentId, $scheduleIds, $assignedBy, false);
}

/**
 * @param list<string> $scheduleIds
 * @return array<string,mixed>
 */
function removeSchedulesFromStudent(string $studentId, array $scheduleIds, string $assignedBy): array
{
    assertIrregularStudentReady($studentId);

    $scheduleIds = array_values(array_unique(array_filter(array_map('strval', $scheduleIds))));
    if ($scheduleIds === []) {
        throw new InvalidArgumentException('Select at least one meeting to remove.');
    }

    $term = currentTermWindow();
    $pdo = db();
    $removed = 0;
    foreach ($scheduleIds as $scheduleId) {
        $stmt = $pdo->prepare(
            'DELETE e FROM enrollment e
             INNER JOIN schedule s ON s.uid = e.scheduleId
             WHERE e.studentId = :studentId
               AND e.scheduleId = :scheduleId
               AND s.academicYear = :academicYear
               AND s.semester = :semester'
        );
        $stmt->execute([
            ':studentId' => $studentId,
            ':scheduleId' => $scheduleId,
            ':academicYear' => (int) $term['academicYear'],
            ':semester' => (string) $term['semester'],
        ]);
        $removed += $stmt->rowCount();
    }

    $studentStmt = db()->prepare(
        'SELECT firstName, lastName FROM userProfile WHERE uid = :uid LIMIT 1'
    );
    $studentStmt->execute([':uid' => $studentId]);
    $student = $studentStmt->fetch();

    return [
        'studentId' => $studentId,
        'studentName' => trim((string) ($student['firstName'] ?? '') . ' ' . (string) ($student['lastName'] ?? '')),
        'removedCount' => $removed,
        'schedule' => fetchDistributedStudentSchedule($studentId),
    ];
}

/**
 * Add all confirmed meetings from a regular (or any) class block.
 *
 * @return array<string,mixed>
 */
function applyRegularBlockBaseToStudent(
    string $studentId,
    string $classBlockId,
    string $assignedBy,
    bool $replaceExisting = false
): array {
    $block = fetchClassBlockById($classBlockId);
    if ($block === null) {
        throw new InvalidArgumentException('Class block not found.');
    }
    if (isStudentCustomBlockName((string) ($block['name'] ?? ''))) {
        throw new InvalidArgumentException('Choose a regular or subject offering block, not a custom block.');
    }

    $scheduleIds = findScheduleIdsFromOfferingBlocks([$classBlockId]);
    if ($scheduleIds === []) {
        throw new InvalidArgumentException('Selected block has no confirmed meetings.');
    }

    return applyStudentCustomSchedule($studentId, $scheduleIds, $assignedBy, $replaceExisting);
}

function assertIrregularStudentReady(string $studentId): void
{
    if (!isStudentEnrollmentApproved($studentId)) {
        throw new DomainException(
            'NOT_EVALUATED:Student must be Approved under Evaluation before changing their schedule.'
        );
    }
    $studentStmt = db()->prepare(
        'SELECT studentType FROM userProfile WHERE uid = :uid LIMIT 1'
    );
    $studentStmt->execute([':uid' => $studentId]);
    $studentType = (string) ($studentStmt->fetchColumn() ?: '');
    if (strcasecmp($studentType, 'Irregular') !== 0) {
        throw new InvalidArgumentException('Custom schedules are only for Irregular students.');
    }
    if (!isStudentCleared($studentId)) {
        $hold = getActiveBlock($studentId);
        throw new DomainException('NOT_CLEARED:' . ($hold['reason'] ?? 'Student has an active block.'));
    }
}

function findConfirmedScheduleIdsForSubjectCode(
    string $departmentId,
    string $yearLevel,
    string $subjectCode,
    int $academicYear,
    string $semester
): array {
    unset($yearLevel);
    $sets = findSubjectOfferingSetsByCode($departmentId, $subjectCode, $academicYear, $semester);
    if ($sets === []) {
        return [];
    }

    return $sets[0]['scheduleIds'];
}

/**
 * @return list<string>
 */
function findScheduleIdsFromOfferingBlocks(array $classBlockIds): array
{
    $ids = [];
    foreach ($classBlockIds as $blockId) {
        $blockId = trim((string) $blockId);
        if ($blockId === '') {
            continue;
        }
        foreach (fetchSchedulesForClassBlock($blockId) as $row) {
            if (!isPickableScheduleStatus((string) ($row['status'] ?? ''))) {
                continue;
            }
            $ids[] = (string) $row['uid'];
        }
    }

    return array_values(array_unique($ids));
}

/**
 * Generate and save a single-subject irregular offering when none exists.
 *
 * @return list<string> schedule IDs
 */
function generateSubjectOfferingSchedules(
    string $commandText,
    string $departmentId,
    string $yearLevel,
    string $createdBy
): array {
    set_time_limit(300);
    $parsed = parseScheduleCommand($commandText, $departmentId);
    $parsed = applyScheduleCommandSemesterDefault($parsed, null);
    if (!$parsed['ready']) {
        throw new InvalidArgumentException(
            'Command is incomplete for "' . $commandText . '": '
            . implode(', ', $parsed['missing'] ?? [])
        );
    }
    if (($parsed['commandKind'] ?? '') !== 'subject') {
        throw new InvalidArgumentException(
            'Use a subject command like "1 IT225" for each course (not a full block command).'
        );
    }

    $input = buildScheduleOptimizerInputFromDb(
        $parsed['departmentId'],
        (string) $parsed['yearLevel'],
        (string) $parsed['semester'],
        1,
        (int) $parsed['curriculumYear']
    );
    $subjectId = trim((string) ($parsed['subjectId'] ?? ''));
    $subject = $subjectId !== '' ? fetchSubjectById($subjectId) : null;
    if ($subject === null) {
        throw new InvalidArgumentException(
            sprintf('No active subject found for "%s".', $commandText)
        );
    }
    $input['subjects'] = [$subject];
    if ($input['rooms'] === []) {
        throw new InvalidArgumentException('No rooms available for scheduling.');
    }

    $plans = generateScheduleCommandPlans($input, $parsed, 1);
    if ($plans === []) {
        throw new InvalidArgumentException(
            'Could not generate a schedule for "' . $commandText . '".'
        );
    }

    $saved = saveGeneratedSchedulePlan($parsed, $plans[0], $createdBy);
    $blockId = (string) ($saved['blocks'][0]['classBlockId'] ?? '');
    if ($blockId === '') {
        throw new RuntimeException('Generated offering has no class block.');
    }

    return findScheduleIdsFromOfferingBlocks([$blockId]);
}

/**
 * Resolve schedule IDs from parse commands (one subject per line/comma).
 *
 * @return array{
 *   scheduleIds:list<string>,
 *   resolved:list<array<string,mixed>>,
 *   missing:list<string>,
 *   generated:list<string>
 * }
 */
function resolveScheduleIdsFromParseCommands(
    string $studentId,
    string $rawCommands,
    string $departmentId,
    string $assignedBy,
    bool $generateMissing
): array {
    $studentStmt = db()->prepare(
        'SELECT yearLevel FROM userProfile WHERE uid = :uid LIMIT 1'
    );
    $studentStmt->execute([':uid' => $studentId]);
    $yearLevel = trim((string) ($studentStmt->fetchColumn() ?: ''));
    if ($yearLevel === '') {
        throw new InvalidArgumentException('Student has no year level set.');
    }

    $term = currentTermWindow();
    $commands = splitMultiSubjectCommandText($rawCommands);
    if ($commands === []) {
        throw new InvalidArgumentException('Enter at least one subject code (e.g. IT 322).');
    }

    $scheduleIds = [];
    $resolved = [];
    $missing = [];
    $generated = [];

    foreach ($commands as $commandText) {
        $code = normalizeSubjectCodeInput($commandText);
        if ($code === '') {
            throw new InvalidArgumentException('Could not parse subject code: "' . $commandText . '"');
        }

        $lookup = findConflictFreeSubjectOptions(
            $studentId,
            $code,
            $departmentId,
            (int) $term['academicYear'],
            (string) $term['semester']
        );

        $picked = null;
        foreach ($lookup['options'] as $option) {
            if (!empty($option['conflictFree'])) {
                $picked = $option;
                break;
            }
        }

        if ($picked === null && $generateMissing) {
            $genCommand = $commandText;
            if (parseSubjectScheduleCommandParts($genCommand) === null) {
                $genCommand = '1 ' . $commandText;
            }
            $ids = generateSubjectOfferingSchedules(
                $genCommand,
                $departmentId,
                $yearLevel,
                $assignedBy
            );
            if ($ids !== []) {
                $generated[] = $code;
                foreach ($ids as $id) {
                    if (!in_array($id, $scheduleIds, true)) {
                        $scheduleIds[] = $id;
                    }
                }
                $resolved[] = [
                    'command' => $commandText,
                    'subjectCode' => $code,
                    'scheduleCount' => count($ids),
                    'scheduleIds' => $ids,
                    'generated' => true,
                ];
                continue;
            }
        }

        if ($picked === null) {
            $missing[] = $code;
            continue;
        }

        foreach ($picked['scheduleIds'] as $id) {
            if (!in_array($id, $scheduleIds, true)) {
                $scheduleIds[] = $id;
            }
        }
        $resolved[] = [
            'command' => $commandText,
            'subjectCode' => $code,
            'blockName' => $picked['blockName'],
            'blockKind' => $picked['blockKind'],
            'scheduleCount' => count($picked['scheduleIds']),
            'scheduleIds' => $picked['scheduleIds'],
            'conflictFree' => true,
        ];
    }

    return [
        'scheduleIds' => $scheduleIds,
        'resolved' => $resolved,
        'missing' => $missing,
        'generated' => $generated,
    ];
}

/**
 * @param list<string> $scheduleIds
 * @return list<array<string,mixed>>
 */
function checkStudentScheduleTimeConflicts(string $studentId, array $scheduleIds): array
{
    $scheduleIds = array_values(array_unique(array_filter(array_map('strval', $scheduleIds))));
    if ($scheduleIds === []) {
        return [];
    }

    $slots = [];
    foreach ($scheduleIds as $scheduleId) {
        $row = fetchScheduleById($scheduleId);
        if ($row === null) {
            continue;
        }
        $slots[] = [
            'scheduleId' => $scheduleId,
            'subjectCode' => (string) ($row['subjectCode'] ?? ''),
            'day' => strtolower((string) ($row['day'] ?? '')),
            'startTime' => normalizeScheduleTime((string) ($row['startTime'] ?? '')) ?? '',
            'endTime' => normalizeScheduleTime((string) ($row['endTime'] ?? '')) ?? '',
            'source' => 'new',
        ];
    }

    if ($studentId !== '') {
        $existing = fetchDistributedStudentSchedule($studentId);
        foreach ($existing as $row) {
            $slots[] = [
                'scheduleId' => (string) $row['scheduleId'],
                'subjectCode' => (string) ($row['subjectCode'] ?? ''),
                'day' => strtolower((string) ($row['day'] ?? '')),
                'startTime' => normalizeScheduleTime((string) ($row['startTime'] ?? '')) ?? '',
                'endTime' => normalizeScheduleTime((string) ($row['endTime'] ?? '')) ?? '',
                'source' => 'existing',
            ];
        }
    }

    $conflicts = [];
    $count = count($slots);
    for ($i = 0; $i < $count; $i++) {
        for ($j = $i + 1; $j < $count; $j++) {
            $a = $slots[$i];
            $b = $slots[$j];
            if ($a['day'] !== $b['day']) {
                continue;
            }
            if ($a['startTime'] >= $b['endTime'] || $a['endTime'] <= $b['startTime']) {
                continue;
            }
            $conflicts[] = [
                'day' => $a['day'],
                'a' => $a['subjectCode'] . ' (' . $a['source'] . ')',
                'b' => $b['subjectCode'] . ' (' . $b['source'] . ')',
            ];
        }
    }

    return $conflicts;
}

function clearStudentTermSchedule(string $studentId, int $academicYear, string $semester): void
{
    $pdo = db();

    $pdo->prepare(
        'DELETE e FROM enrollment e
         INNER JOIN schedule s ON s.uid = e.scheduleId
         WHERE e.studentId = :studentId
           AND s.academicYear = :academicYear
           AND s.semester = :semester'
    )->execute([
        ':studentId' => $studentId,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
    ]);

    $pdo->prepare(
        'DELETE m FROM classBlockMember m
         INNER JOIN classBlock cb ON cb.uid = m.classBlockId
         WHERE m.studentId = :studentId
           AND cb.academicYear = :academicYear
           AND cb.semester = :semester'
    )->execute([
        ':studentId' => $studentId,
        ':academicYear' => $academicYear,
        ':semester' => $semester,
    ]);
}

/**
 * @param list<string> $scheduleIds
 * @return array<string,mixed>
 */
function applyStudentCustomSchedule(
    string $studentId,
    array $scheduleIds,
    string $assignedBy,
    bool $replaceExisting = true
): array {
    assertIrregularStudentReady($studentId);

    $studentStmt = db()->prepare(
        'SELECT uid, role, status, departmentId, yearLevel, studentType, schoolId, firstName, lastName
         FROM userProfile WHERE uid = :uid LIMIT 1'
    );
    $studentStmt->execute([':uid' => $studentId]);
    $student = $studentStmt->fetch();
    if (!$student || ($student['role'] ?? '') !== 'Student') {
        throw new InvalidArgumentException('Student not found.');
    }

    $scheduleIds = array_values(array_unique(array_filter(array_map('strval', $scheduleIds))));
    if ($scheduleIds === []) {
        throw new InvalidArgumentException('Select at least one schedule meeting.');
    }

    $term = currentTermWindow();
    $validated = [];
    $confirmFailures = [];
    foreach ($scheduleIds as $scheduleId) {
        $row = ensureScheduleConfirmedForEnrollment($scheduleId);
        if ($row === null) {
            $raw = fetchScheduleById($scheduleId);
            $confirmFailures[] = (string) ($raw['subjectCode'] ?? $scheduleId);
            continue;
        }
        if ((int) ($row['academicYear'] ?? 0) !== (int) $term['academicYear']
            || (string) ($row['semester'] ?? '') !== (string) $term['semester']) {
            throw new InvalidArgumentException(
                'Schedule '
                . (string) ($row['subjectCode'] ?? '')
                . ' is outside the current term.'
            );
        }
        if ((string) $row['departmentId'] !== (string) $student['departmentId']) {
            throw new InvalidArgumentException('Schedule must belong to the same department as the student.');
        }
        $validated[] = (string) $row['uid'];
    }
    $validated = array_values(array_unique($validated));
    if ($confirmFailures !== []) {
        throw new InvalidArgumentException(
            'Could not confirm schedule slot(s): '
            . implode(', ', $confirmFailures)
            . '. Resolve room/faculty conflicts under Dean schedules first.'
        );
    }
    if ($validated === []) {
        throw new InvalidArgumentException('Select at least one schedule meeting.');
    }

    $conflicts = $replaceExisting
        ? checkStudentScheduleTimeConflicts('', $validated)
        : checkStudentScheduleTimeConflicts($studentId, $validated);
    if ($conflicts !== [] && $replaceExisting) {
        throw new InvalidArgumentException(
            'Selected meetings overlap: '
            . $conflicts[0]['a']
            . ' vs '
            . $conflicts[0]['b']
            . ' on '
            . $conflicts[0]['day']
            . '.'
        );
    }
    if ($conflicts !== [] && !$replaceExisting) {
        throw new InvalidArgumentException(
            'Schedule time conflict: '
            . $conflicts[0]['a']
            . ' vs '
            . $conflicts[0]['b']
            . ' on '
            . $conflicts[0]['day']
            . '.'
        );
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($replaceExisting) {
            clearStudentTermSchedule(
                $studentId,
                (int) $term['academicYear'],
                (string) $term['semester']
            );
        }

        $customBlock = ensureStudentCustomBlock($studentId, $assignedBy);

        $memberCheck = $pdo->prepare(
            'SELECT uid FROM classBlockMember
             WHERE classBlockId = :classBlockId AND studentId = :studentId LIMIT 1'
        );
        $memberCheck->execute([
            ':classBlockId' => (string) $customBlock['uid'],
            ':studentId' => $studentId,
        ]);
        if (!$memberCheck->fetchColumn()) {
            $memberUid = generateUid();
            $pdo->prepare(
                'INSERT INTO classBlockMember (uid, classBlockId, studentId, assignedBy, status, createdAt)
                 VALUES (:uid, :classBlockId, :studentId, :assignedBy, :status, NOW())'
            )->execute([
                ':uid' => $memberUid,
                ':classBlockId' => (string) $customBlock['uid'],
                ':studentId' => $studentId,
                ':assignedBy' => $assignedBy,
                ':status' => CLASS_BLOCK_MEMBER_ASSIGNED,
            ]);
        }

        $enrollments = [];
        $distributedCount = 0;
        foreach ($validated as $scheduleId) {
            try {
                $enrollment = createEnrollment($studentId, $scheduleId, $assignedBy);
                $enrollment = distributeEnrollment((string) $enrollment['uid']);
                $distributedCount++;
                $enrollments[] = $enrollment;
            } catch (InvalidArgumentException $e) {
                if (!str_contains($e->getMessage(), 'already enrolled')) {
                    throw $e;
                }
            }
        }

        if ($distributedCount > 0) {
            $pdo->prepare(
                "UPDATE classBlockMember
                 SET status = :status
                 WHERE classBlockId = :classBlockId AND studentId = :studentId"
            )->execute([
                ':status' => CLASS_BLOCK_MEMBER_DISTRIBUTED,
                ':classBlockId' => (string) $customBlock['uid'],
                ':studentId' => $studentId,
            ]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'studentId' => $studentId,
        'studentName' => trim((string) $student['firstName'] . ' ' . (string) $student['lastName']),
        'customBlock' => $customBlock,
        'scheduleCount' => count($validated),
        'enrollmentCount' => count($enrollments),
        'distributedCount' => $distributedCount,
        'conflicts' => $conflicts,
        'schedule' => fetchDistributedStudentSchedule($studentId),
    ];
}

/**
 * @return array<string,mixed>
 */
function fetchStudentCustomScheduleContext(string $studentId, string $departmentId): array
{
    $studentStmt = db()->prepare(
        'SELECT uid, firstName, lastName, email, schoolId, yearLevel, studentType,
                ' . enrollmentEvalStatusSql('userProfile') . ' AS enrollmentEvalStatus
         FROM userProfile
         WHERE uid = :uid AND departmentId = :departmentId AND role = \'Student\'
         LIMIT 1'
    );
    $studentStmt->execute([':uid' => $studentId, ':departmentId' => $departmentId]);
    $student = $studentStmt->fetch();
    if (!$student) {
        throw new InvalidArgumentException('Student not found in your department.');
    }

    $term = currentTermWindow();
    $customBlock = fetchStudentCustomBlock(
        $studentId,
        (int) $term['academicYear'],
        (string) $term['semester']
    );

    return [
        'term' => $term,
        'student' => [
            'uid' => (string) $student['uid'],
            'fullName' => trim((string) $student['firstName'] . ' ' . (string) $student['lastName']),
            'email' => (string) $student['email'],
            'schoolId' => (string) ($student['schoolId'] ?? ''),
            'yearLevel' => (string) ($student['yearLevel'] ?? ''),
            'studentType' => (string) ($student['studentType'] ?? ''),
            'enrollmentEvalStatus' => (string) ($student['enrollmentEvalStatus'] ?? ''),
        ],
        'customBlock' => $customBlock,
        'currentSchedule' => fetchDistributedStudentSchedule($studentId),
        'regularBlocks' => fetchBlockOfferingCatalog(
            $departmentId,
            null,
            (int) $term['academicYear'],
            (string) $term['semester'],
            'regular'
        ),
        'offerings' => fetchBlockOfferingCatalog(
            $departmentId,
            null,
            (int) $term['academicYear'],
            (string) $term['semester']
        ),
    ];
}
