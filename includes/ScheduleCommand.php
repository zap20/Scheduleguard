<?php

declare(strict_types=1);

/**
 * Natural-language schedule command parsing + block save helpers (Dean).
 */

require_once __DIR__ . '/Subject.php';
require_once __DIR__ . '/Curriculum.php';
require_once __DIR__ . '/Term.php';
require_once __DIR__ . '/Schedule.php';
require_once __DIR__ . '/ScheduleOptimizer.php';
require_once __DIR__ . '/ClassBlock.php';

const STUDENT_TYPE_REGULAR = 'regular';
const STUDENT_TYPE_IRREGULAR = 'irregular';

/** Max class-section blocks per command, across all program tracks. */
const SCHEDULE_COMMAND_MAX_BLOCKS = 48;

function clampScheduleCommandBlockCount(int $count): int
{
    return max(1, min(SCHEDULE_COMMAND_MAX_BLOCKS, $count));
}

/**
 * The block count in a command is the total. Share it across program tracks
 * (e.g. 10 over BSIT and BSIT-BA = 5 + 5; an odd one goes to the first track).
 *
 * @return list<int>
 */
function splitScheduleCommandBlocks(int $total, int $trackCount): array
{
    $trackCount = max(1, $trackCount);
    $base = intdiv($total, $trackCount);
    $extra = $total % $trackCount;
    $out = [];
    for ($i = 0; $i < $trackCount; $i++) {
        $out[] = $base + ($i < $extra ? 1 : 0);
    }

    return $out;
}

/**
 * Parse a plain-language schedule generation command.
 *
 * @return array{
 *   rawCommand:string,
 *   yearLevel:?string,
 *   studentType:string,
 *   curriculumYear:?int,
 *   semester:?string,
 *   scheduleSemester:?string,
 *   blockCount:int,
 *   dayCount:?int,
 *   days:?list<string>,
 *   departmentId:string,
 *   missing:list<string>,
 *   confirmSummary:string,
 *   ready:bool
 * }
 */
function parseScheduleCommand(string $rawCommand, string $departmentId): array
{
    $raw = trim($rawCommand);
    if ($raw === '') {
        throw new InvalidArgumentException('Command text is required.');
    }
    if ($departmentId === '') {
        throw new InvalidArgumentException('Dean has no assigned department.');
    }

    // Normalize glued tokens: "regular2026" → "regular 2026"
    $raw = preg_replace('/\b(regular|irregular)(20\d{2})\b/i', '$1 $2', $raw) ?? $raw;
    $raw = preg_replace('/\b(20\d{2})(curriculum)\b/i', '$1 $2', $raw) ?? $raw;

    if (isSubjectScheduleCommandText($raw)) {
        return parseSubjectScheduleCommand($raw, $departmentId);
    }

    $lower = strtolower($raw);

    $yearLevel = parseYearLevelFromCommand($lower);
    $studentType = parseStudentTypeFromCommand($lower);
    $curriculumYear = parseCurriculumYearFromCommand($lower);
    $curriculumMajor = parseCurriculumMajorFromCommand($lower);
    $curriculumSemester = parseCurriculumSemesterFromCommand($lower);
    $blockCount = parseBlockCountFromCommand($lower);
    $days = parseDaysFromCommand($lower);
    $dayCount = $days !== null ? count($days) : parseDayCountFromCommand($lower);
    $start = parseScheduleCommandStartTime($lower);
    $excludeSaturday = parseSdaNoSaturdayFromCommand($lower);
    if ($excludeSaturday) {
        if (is_array($days) && $days !== []) {
            $days = array_values(array_filter(
                $days,
                static fn (string $d): bool => strcasecmp($d, 'Saturday') !== 0
            ));
            $dayCount = count($days) > 0 ? count($days) : $dayCount;
        }
    }
    $semesterFromCommand = $curriculumSemester !== null;
    $scheduleSemester = $curriculumSemester !== null
        ? scheduleSemesterFromCurriculum($curriculumSemester)
        : null;

    $missing = [];
    if ($yearLevel === null) {
        $missing[] = 'yearLevel';
    }
    // curriculumYear + semester are optional in text — defaulted in applyScheduleCommandSemesterDefault().
    if ($scheduleSemester === null) {
        $missing[] = 'semester';
    }

    $parts = [];
    $parts[] = $yearLevel ?? '(year level?)';
    $parts[] = ucfirst($studentType);
    $parts[] = ($curriculumYear !== null ? (string) $curriculumYear : '(curriculum year?)') . ' curriculum';
    if ($curriculumMajor !== null) {
        $parts[] = $curriculumMajor;
    }
    if ($curriculumSemester !== null) {
        $parts[] = $curriculumSemester;
    } else {
        $parts[] = '(semester?)';
    }
    $parts[] = $blockCount . ($blockCount === 1 ? ' block' : ' blocks');
    $parts[] = formatScheduleCommandDaysLabel($days, $dayCount);
    if ($start !== null) {
        $parts[] = 'from ' . $start['label'];
    }
    if ($excludeSaturday) {
        $parts[] = 'SDA (no Saturday)';
    }

    $confirmSummary = 'Generating: ' . implode(', ', $parts) . ' — confirm?';

    return [
        'rawCommand' => $raw,
        'commandKind' => 'block',
        'yearLevel' => $yearLevel,
        'studentType' => $studentType,
        'curriculumYear' => $curriculumYear,
        'curriculumMajor' => $curriculumMajor,
        'semester' => $curriculumSemester,
        'scheduleSemester' => $scheduleSemester,
        'semesterFromCommand' => $semesterFromCommand,
        'blockCount' => $blockCount,
        'dayCount' => $dayCount,
        'days' => $days,
        'excludeSaturday' => $excludeSaturday,
        'startTimeMinutes' => $start['minutes'] ?? null,
        'startTime' => $start['hhmm'] ?? null,
        'startTimeLabel' => $start['label'] ?? null,
        'departmentId' => $departmentId,
        'missing' => $missing,
        'confirmSummary' => $confirmSummary,
        'ready' => $yearLevel !== null && $curriculumYear !== null && $scheduleSemester !== null,
    ];
}

/**
 * Compact irregular-subject command: "1 IT225", "1st IT 225", "IT225 Mon Sat".
 */
function isSubjectScheduleCommandText(string $raw): bool
{
    $raw = trim($raw);
    if ($raw === '') {
        return false;
    }
    if (preg_match('/\b(blocks?|curriculum)\b/i', $raw) === 1) {
        return false;
    }

    return parseSubjectScheduleCommandParts($raw) !== null;
}

/**
 * @return array{yearLevel:?string,subjectCode:string,rest:string}|null
 */
function parseSubjectScheduleCommandParts(string $raw): ?array
{
    $raw = trim(preg_replace('/\s+/', ' ', $raw) ?? $raw);
    $code = '[A-Za-z]{1,12}\\s*\\d{1,4}[A-Za-z]*';
    $year = '(?:(\\d)|((?:1st|2nd|3rd|4th|first|second|third|fourth)(?:\\s*year)?))';
    if (preg_match('/^' . $year . '\\s+(' . $code . ')(?:\\s+(.+))?$/i', $raw, $m) === 1) {
        $yearToken = trim((string) (($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '')));
        $yearLevel = parseCompactYearLevelToken($yearToken);
        $subjectCode = normalizeSubjectCode((string) ($m[3] ?? ''));
        if ($yearLevel === null || $subjectCode === '') {
            return null;
        }

        return [
            'yearLevel' => $yearLevel,
            'subjectCode' => $subjectCode,
            'rest' => trim((string) ($m[4] ?? '')),
        ];
    }
    if (preg_match('/^(' . $code . ')(?:\\s+(.+))?$/i', $raw, $m) === 1) {
        $subjectCode = normalizeSubjectCode((string) $m[1]);
        if ($subjectCode === '') {
            return null;
        }

        return [
            'yearLevel' => null,
            'subjectCode' => $subjectCode,
            'rest' => trim((string) ($m[2] ?? '')),
        ];
    }

    return null;
}

function parseCompactYearLevelToken(string $token): ?string
{
    $token = strtolower(trim($token));
    $token = preg_replace('/\s*year$/', '', $token) ?? $token;
    $map = [
        '1' => '1st Year',
        '1st' => '1st Year',
        'first' => '1st Year',
        '2' => '2nd Year',
        '2nd' => '2nd Year',
        'second' => '2nd Year',
        '3' => '3rd Year',
        '3rd' => '3rd Year',
        'third' => '3rd Year',
        '4' => '4th Year',
        '4th' => '4th Year',
        'fourth' => '4th Year',
    ];

    return $map[$token] ?? null;
}

function parseSubjectScheduleCommand(string $rawCommand, string $departmentId): array
{
    $raw = trim($rawCommand);
    $parts = parseSubjectScheduleCommandParts($raw);
    if ($parts === null) {
        throw new InvalidArgumentException('Could not parse subject command. Example: 1 IT225');
    }

    $rest = strtolower($parts['rest']);
    $studentType = parseStudentTypeFromCommand($rest !== '' ? $rest : 'irregular');
    if ($rest === '' || preg_match('/\b(regular|irregular)\b/', $rest) !== 1) {
        $studentType = STUDENT_TYPE_IRREGULAR;
    }
    $days = $rest !== '' ? parseDaysFromCommand($rest) : null;
    $dayCount = $days !== null ? count($days) : ($rest !== '' ? parseDayCountFromCommand($rest) : null);
    $excludeSaturday = $rest !== '' && parseSdaNoSaturdayFromCommand($rest);
    if ($excludeSaturday && is_array($days) && $days !== []) {
        $days = array_values(array_filter(
            $days,
            static fn (string $d): bool => strcasecmp($d, 'Saturday') !== 0
        ));
        $dayCount = count($days) > 0 ? count($days) : $dayCount;
    }
    $curriculumYear = $rest !== '' ? parseCurriculumYearFromCommand($rest) : null;
    $curriculumSemester = $rest !== '' ? parseCurriculumSemesterFromCommand($rest) : null;
    $start = $rest !== '' ? parseScheduleCommandStartTime($rest) : null;
    $semesterFromCommand = $curriculumSemester !== null;
    $scheduleSemester = $curriculumSemester !== null
        ? scheduleSemesterFromCurriculum($curriculumSemester)
        : null;

    $missing = [];
    if ($parts['yearLevel'] === null) {
        $missing[] = 'yearLevel';
    }
    if ($scheduleSemester === null) {
        $missing[] = 'semester';
    }
    $missing[] = 'subject';

    $confirmSummary = sprintf(
        'Generating irregular offering: %s %s — confirm?',
        $parts['yearLevel'] ?? '(year?)',
        $parts['subjectCode']
    );

    return [
        'rawCommand' => $raw,
        'commandKind' => 'subject',
        'yearLevel' => $parts['yearLevel'],
        'studentType' => $studentType,
        'curriculumYear' => $curriculumYear,
        'semester' => $curriculumSemester,
        'scheduleSemester' => $scheduleSemester,
        'semesterFromCommand' => $semesterFromCommand,
        'blockCount' => 1,
        'dayCount' => $dayCount,
        'days' => $days,
        'excludeSaturday' => $excludeSaturday,
        'startTimeMinutes' => $start['minutes'] ?? null,
        'startTime' => $start['hhmm'] ?? null,
        'startTimeLabel' => $start['label'] ?? null,
        'departmentId' => $departmentId,
        'subjectCode' => $parts['subjectCode'],
        'subjectId' => null,
        'subjectTitle' => '',
        'lectureHours' => 0.0,
        'labHours' => 0.0,
        'sessionSummary' => '',
        'offeringName' => $parts['subjectCode'],
        'missing' => $missing,
        'confirmSummary' => $confirmSummary,
        'ready' => false,
    ];
}

/**
 * @param list<array<string,mixed>> $subjects
 */
function findSubjectForScheduleCommand(
    string $departmentId,
    string $code,
    ?string $yearLevel,
    ?string $semester,
    ?int $curriculumYear
): ?array {
    $code = normalizeSubjectCode($code);
    if ($code === '' || $departmentId === '') {
        return null;
    }

    $collect = static function (?string $yl, ?string $sem, ?int $year) use ($departmentId, $code): array {
        $rows = fetchSubjects(
            $departmentId,
            $yl,
            $sem,
            SUBJECT_STATUS_ACTIVE,
            '',
            $year,
            null,
            true
        );
        $hits = [];
        foreach ($rows as $row) {
            if (strcasecmp(normalizeSubjectCode((string) $row['code']), $code) === 0) {
                $hits[] = $row;
            }
        }

        return $hits;
    };

    $attempts = [
        [$yearLevel, $semester, $curriculumYear],
        [null, $semester, $curriculumYear],
        [$yearLevel, $semester, null],
        [null, $semester, null],
        [$yearLevel, null, $curriculumYear],
        [null, null, $curriculumYear],
        [null, null, null],
    ];
    $seen = [];
    foreach ($attempts as $attempt) {
        $key = implode('|', [(string) $attempt[0], (string) $attempt[1], (string) $attempt[2]]);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $hits = $collect($attempt[0], $attempt[1], $attempt[2]);
        if ($hits !== []) {
            return $hits[0];
        }
    }

    return null;
}

/**
 * @param array<string,mixed> $parsed
 * @return array<string,mixed>
 */
function resolveSubjectScheduleCommand(array $parsed): array
{
    $parsed = applySystemAllowedDaysToParsed($parsed);
    $code = normalizeSubjectCode((string) ($parsed['subjectCode'] ?? ''));
    $parsed['subjectCode'] = $code;
    $subject = findSubjectForScheduleCommand(
        (string) ($parsed['departmentId'] ?? ''),
        $code,
        isset($parsed['yearLevel']) ? (string) $parsed['yearLevel'] : null,
        isset($parsed['semester']) ? (string) $parsed['semester'] : null,
        isset($parsed['curriculumYear']) ? (int) $parsed['curriculumYear'] : null
    );

    if ($subject === null) {
        $parsed['subjectId'] = null;
        $parsed['subjectTitle'] = '';
        $parsed['lectureHours'] = 0.0;
        $parsed['labHours'] = 0.0;
        $parsed['sessionSummary'] = '';
        $missing = is_array($parsed['missing'] ?? null) ? $parsed['missing'] : [];
        if (!in_array('subject', $missing, true)) {
            $missing[] = 'subject';
        }
        $parsed['missing'] = $missing;
        $parsed['ready'] = false;
        $parsed['confirmSummary'] = sprintf(
            'No active subject "%s" found for this department/semester. Check the code and curriculum.',
            $code !== '' ? $code : '(none)'
        );

        return $parsed;
    }

    if (empty($parsed['yearLevel']) && !empty($subject['yearLevel'])) {
        $parsed['yearLevel'] = (string) $subject['yearLevel'];
    }
    if (empty($parsed['curriculumYear']) && !empty($subject['curriculumYear'])) {
        $parsed['curriculumYear'] = (int) $subject['curriculumYear'];
    }

    $parsed['subjectId'] = (string) $subject['uid'];
    $parsed['subjectCode'] = (string) $subject['code'];
    $parsed['subjectTitle'] = (string) ($subject['title'] ?? '');
    $parsed['lectureHours'] = (float) ($subject['lectureHours'] ?? 0);
    $parsed['labHours'] = (float) ($subject['labHours'] ?? 0);
    $parsed['sessionSummary'] = (string) ($subject['sessionSummary'] ?? subjectSessionSummary(
        (float) $parsed['lectureHours'],
        (float) $parsed['labHours']
    ));
    $parsed['studentType'] = STUDENT_TYPE_IRREGULAR;
    $parsed['blockCount'] = 1;

    if ($parsed['lectureHours'] <= 0 && $parsed['labHours'] <= 0) {
        $parsed['missing'] = ['subjectHours'];
        $parsed['ready'] = false;
        $parsed['confirmSummary'] = sprintf(
            'Subject %s has no lecture/lab hours. Set hours on Subjects, then parse again.',
            (string) $parsed['subjectCode']
        );

        return $parsed;
    }

    $term = currentTermWindow();
    $prefix = classBlockNamePrefixForSlot(
        (string) $parsed['departmentId'],
        (string) $parsed['yearLevel'],
        (int) $term['academicYear'],
        (string) ($parsed['scheduleSemester'] ?? $term['semester'])
    );
    $parsed['offeringName'] = trim($prefix . ' ' . $parsed['subjectCode']);

    $missing = [];
    if (empty($parsed['yearLevel'])) {
        $missing[] = 'yearLevel';
    }
    $parsed['missing'] = $missing;
    $parsed['ready'] = $missing === []
        && !empty($parsed['scheduleSemester'])
        && !empty($parsed['curriculumYear'])
        && !empty($parsed['subjectId']);

    $hoursLabel = $parsed['sessionSummary'] !== '' ? $parsed['sessionSummary'] : 'hours not set';
    $parts = [
        (string) $parsed['yearLevel'],
        'Irregular',
        $parsed['subjectCode'],
        $hoursLabel,
        (string) ($parsed['semester'] ?? ''),
        formatScheduleCommandDaysLabel(
            is_array($parsed['days'] ?? null) ? $parsed['days'] : null,
            isset($parsed['dayCount']) && $parsed['dayCount'] !== null ? (int) $parsed['dayCount'] : null
        ),
    ];
    if (!empty($parsed['startTimeLabel'])) {
        $parts[] = 'from ' . $parsed['startTimeLabel'];
    }
    if (!empty($parsed['excludeSaturday'])) {
        $parts[] = 'SDA (no Saturday)';
    }
    $parsed['confirmSummary'] = 'Generating subject offering: '
        . implode(', ', array_values(array_filter($parts, static fn ($p): bool => trim((string) $p) !== '')))
        . ' — confirm?';

    return $parsed;
}

function parseYearLevelFromCommand(string $lower): ?string
{
    $patterns = [
        '1st Year' => '/\b(?:1st|first)\s*-?\s*year\b|\byear\s*1\b|\b1st\s*yr\b/',
        '2nd Year' => '/\b(?:2nd|second)\s*-?\s*year\b|\byear\s*2\b|\b2nd\s*yr\b/',
        '3rd Year' => '/\b(?:3rd|third)\s*-?\s*year\b|\byear\s*3\b|\b3rd\s*yr\b/',
        '4th Year' => '/\b(?:4th|fourth)\s*-?\s*year\b|\byear\s*4\b|\b4th\s*yr\b/',
    ];
    foreach ($patterns as $label => $pattern) {
        if (preg_match($pattern, $lower) === 1) {
            return $label;
        }
    }
    return null;
}

function parseStudentTypeFromCommand(string $lower): string
{
    if (preg_match('/\birregular\b/', $lower) === 1) {
        return STUDENT_TYPE_IRREGULAR;
    }
    // Default regular when not stated (Deans usually mean the standard track).
    return STUDENT_TYPE_REGULAR;
}

function parseCurriculumYearFromCommand(string $lower): ?int
{
    // Prefer explicit "2026 curriculum" / "curriculum 2026" / "refer to the 2026"
    if (preg_match('/\b(20\d{2})\s*curriculum\b/', $lower, $m) === 1) {
        return (int) $m[1];
    }
    if (preg_match('/\bcurriculum\s*(?:of\s*|for\s*|year\s*)?(20\d{2})\b/', $lower, $m) === 1) {
        return (int) $m[1];
    }
    if (preg_match('/\brefer(?:ring)?\s+to\s+(?:the\s+)?(20\d{2})\b/', $lower, $m) === 1) {
        return (int) $m[1];
    }
    if (preg_match('/\b(20\d{2})\b/', $lower, $m) === 1) {
        return (int) $m[1];
    }
    return null;
}

function parseCurriculumMajorFromCommand(string $lower): ?string
{
    if (preg_match('/\bbsitba\b/', $lower) === 1
        || preg_match('/\bbsit\s*[- ]\s*ba\b/', $lower) === 1
        || preg_match('/\bbusiness\s+analytics\b/', $lower) === 1
        || preg_match('/\bba\b/', $lower) === 1
    ) {
        return 'BSIT-BA';
    }
    if (preg_match('/\bbsit\b/', $lower) === 1) {
        return 'BSIT';
    }

    return null;
}

/**
 * Named major wins. A command that names no major means the base program, BSIT
 * (BSIT-BA is only scheduled when asked for), at every year level.
 */
function resolveScheduleCommandMajor(string $yearLevel, ?string $namedMajor): ?string
{
    $named = trim((string) $namedMajor);

    return $named !== '' ? $named : 'BSIT';
}

function parseCurriculumSemesterFromCommand(string $lower): ?string
{
    if (preg_match('/\b(?:1st|first)\s*(?:sem(?:ester)?)\b/', $lower) === 1) {
        return '1st Semester';
    }
    if (preg_match('/\b(?:2nd|second)\s*(?:sem(?:ester)?)\b/', $lower) === 1) {
        return '2nd Semester';
    }
    if (preg_match('/\bsummer\b/', $lower) === 1) {
        return 'Summer';
    }
    return null;
}

/**
 * How many section blocks to create (default 1).
 * Examples: "3 block", "3 blocks", "create 2 blocks".
 */
function parseBlockCountFromCommand(string $lower): int
{
    if (preg_match('/\b(\d{1,2})\s*blocks?\b/', $lower, $m) === 1) {
        return clampScheduleCommandBlockCount((int) $m[1]);
    }
    $words = [
        'one' => 1,
        'two' => 2,
        'three' => 3,
        'four' => 4,
        'five' => 5,
        'six' => 6,
        'seven' => 7,
        'eight' => 8,
        'nine' => 9,
        'ten' => 10,
        'eleven' => 11,
        'twelve' => 12,
        'sixteen' => 16,
        'twenty' => 20,
        'twenty-four' => 24,
        'twenty four' => 24,
    ];
    foreach ($words as $word => $n) {
        if (preg_match('/\b' . preg_quote($word, '/') . '\s+blocks?\b/', $lower) === 1) {
            return clampScheduleCommandBlockCount($n);
        }
    }
    return 1;
}

/**
 * SDA / Seventh-day Adventist blocks meet Sunday–Friday (no Saturday).
 */
function parseSdaNoSaturdayFromCommand(string $lower): bool
{
    return preg_match(
        '/\b(?:sda|adventist|seventh[-\s]?day|no\s+saturday|without\s+saturday)\b/',
        $lower
    ) === 1;
}

/**
 * Limit class meetings to this many weekdays (Mon…), or null for full week.
 * Examples: "2 days", "2 day schedule", "within 3 days".
 * Ignored when specific days were already parsed (M T, Mon Tue, etc.).
 */
function parseDayCountFromCommand(string $lower): ?int
{
    if (preg_match('/\b(\d{1,2})\s*days?\b/', $lower, $m) === 1) {
        return max(1, min(7, (int) $m[1]));
    }
    $words = [
        'one' => 1,
        'two' => 2,
        'three' => 3,
        'four' => 4,
        'five' => 5,
        'six' => 6,
        'seven' => 7,
    ];
    foreach ($words as $word => $n) {
        if (preg_match('/\b' . $word . '\s+days?\b/', $lower) === 1) {
            return $n;
        }
    }
    return null;
}

/**
 * Parse "7 am", "1pm", "13:00", "1:30 PM" into minutes from midnight.
 */
function parseScheduleCommandTimeToken(string $token): ?int
{
    $token = strtolower(trim(preg_replace('/\s+/', ' ', $token) ?? ''));
    $token = preg_replace('/a\.?m\.?/', 'am', $token) ?? $token;
    $token = preg_replace('/p\.?m\.?/', 'pm', $token) ?? $token;
    if ($token === '') {
        return null;
    }

    if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $token, $m) === 1) {
        $hour = (int) $m[1];
        $minute = (int) $m[2];
        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return $hour * 60 + $minute;
    }

    if (preg_match('/^(\d{1,2})(?::(\d{2}))?\s*(am|pm)?$/', $token, $m) !== 1) {
        return null;
    }

    $hour = (int) $m[1];
    $minute = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
    $ampm = $m[3] ?? '';
    if ($ampm === 'pm' && $hour < 12) {
        $hour += 12;
    } elseif ($ampm === 'am' && $hour === 12) {
        $hour = 0;
    }

    if ($hour > 23 || $minute > 59) {
        return null;
    }

    return $hour * 60 + $minute;
}

function clampScheduleCommandDayStartMinutes(int $minutes): int
{
    $min = defined('OPTIMIZER_DAY_START_MINUTES') ? OPTIMIZER_DAY_START_MINUTES : 7 * 60;
    $max = (defined('OPTIMIZER_DAY_END_MINUTES') ? OPTIMIZER_DAY_END_MINUTES : 21 * 60) - 30;
    $minutes = max($min, min($max, $minutes));

    return intdiv($minutes, 30) * 30;
}

function formatScheduleCommandClock(int $minutes): string
{
    $h24 = intdiv($minutes, 60);
    $min = $minutes % 60;
    $suffix = $h24 >= 12 ? 'PM' : 'AM';
    $h12 = $h24 % 12 === 0 ? 12 : $h24 % 12;

    return $h12 . ':' . sprintf('%02d', $min) . ' ' . $suffix;
}

/**
 * Earliest class start from the command (e.g. "starts 1pm", "from 13:00", "1pm up").
 *
 * @return array{minutes:int,hhmm:string,label:string}|null
 */
function parseScheduleCommandStartTime(string $lower): ?array
{
    $timePat = '(\d{1,2}(?::\d{2})?\s*(?:a\.?m\.?|p\.?m\.?)|\d{1,2}:\d{2})';
    $patterns = [
        '/\b(?:starts?|starting)\s+(?:at\s+)?' . $timePat . '\b/i',
        '/\bfrom\s+' . $timePat . '(?:\s+up)?\b/i',
        '/\b' . $timePat . '\s+up\b/i',
        '/\bat\s+' . $timePat . '\b/i',
        '/\b(\d{1,2}(?::\d{2})?\s*(?:a\.?m\.?|p\.?m\.?))\b/i',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $lower, $m) !== 1) {
            continue;
        }
        $minutes = parseScheduleCommandTimeToken(trim($m[1]));
        if ($minutes === null) {
            continue;
        }
        $minutes = clampScheduleCommandDayStartMinutes($minutes);
        $hhmm = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);

        return [
            'minutes' => $minutes,
            'hhmm' => $hhmm,
            'label' => formatScheduleCommandClock($minutes),
        ];
    }

    return null;
}

/**
 * Explicit meeting days from the command.
 *
 * Accepts:
 *   - Full / short names: Monday, Mon, Tue, Wed, Thu, Fri, Sat, Sun
 *   - School letters: M T W TH F Sa Su (and R for Thursday)
 *   - Compact codes: MW, MWF, MT, TTH, …
 *
 * Examples:
 *   "fri" / "friday" → Friday
 *   "mon thu sat" → Monday, Thursday, Saturday (3 days)
 *   "M Sa" → Monday, Saturday
 *
 * @return list<string>|null  Canonical day names, or null if not specified
 */
function parseDaysFromCommand(string $lower): ?array
{
    // Compact school codes as a whole token (checked first).
    $codes = [
        'mtwthf' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
        'mtwth' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday'],
        'mwf' => ['Monday', 'Wednesday', 'Friday'],
        'tth' => ['Tuesday', 'Thursday'],
        'mw' => ['Monday', 'Wednesday'],
        'mt' => ['Monday', 'Tuesday'],
        'tf' => ['Tuesday', 'Friday'],
        'wf' => ['Wednesday', 'Friday'],
    ];
    foreach ($codes as $code => $days) {
        if (preg_match('/\b' . $code . '\b/', $lower) === 1) {
            return $days;
        }
    }

    $found = [];
    $working = $lower;

    // Longer aliases first so "thu"/"th" win over bare "t", and "sa"/"su" win over "s".
    $multi = [
        'Thursday' => '/\b(?:thursdays?|thurs|thur|thu|th)\b/',
        'Saturday' => '/\b(?:saturdays?|sats?|sat|sa)\b/',
        'Sunday' => '/\b(?:sundays?|suns?|sun|su)\b/',
        'Tuesday' => '/\b(?:tuesdays?|tues|tue|tu)\b/',
        'Wednesday' => '/\b(?:wednesdays?|weds|wed)\b/',
        'Monday' => '/\b(?:mondays?|mons|mon)\b/',
        'Friday' => '/\b(?:fridays?|fri)\b/',
    ];
    foreach ($multi as $day => $pattern) {
        if (preg_match($pattern, $working) === 1) {
            $found[$day] = true;
            $working = preg_replace($pattern, ' ', $working) ?? $working;
        }
    }

    // Remaining single-letter tokens: M T W R F (and S/U only in a letter list).
    if (preg_match_all('/(?<![a-z0-9])([mtwrfsu])(?![a-z])/i', $working, $matches)) {
        $letterMap = [
            'm' => 'Monday',
            't' => 'Tuesday',
            'w' => 'Wednesday',
            'r' => 'Thursday',
            'f' => 'Friday',
            's' => 'Saturday',
            'u' => 'Sunday',
        ];
        $letters = array_map('strtolower', $matches[1]);
        // Always accept M/T/W/R/F. Accept S/U when there is at least one other day
        // signal (another letter, or a multi-name day already found).
        $coreLetters = array_values(array_filter(
            $letters,
            static fn (string $l): bool => in_array($l, ['m', 't', 'w', 'r', 'f'], true)
        ));
        $allowWeekendLetters = $found !== [] || count($letters) >= 2 || count($coreLetters) >= 1;

        foreach ($letters as $letter) {
            if ($letter === 's' || $letter === 'u') {
                if (!$allowWeekendLetters) {
                    continue;
                }
            }
            if (isset($letterMap[$letter])) {
                $found[$letterMap[$letter]] = true;
            }
        }
    }

    if ($found === []) {
        return null;
    }

    $ordered = [];
    foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $day) {
        if (isset($found[$day])) {
            $ordered[] = $day;
        }
    }
    return $ordered;
}

/**
 * @param list<string>|null $days
 */
function formatScheduleCommandDaysLabel(?array $days, ?int $dayCount): string
{
    if ($days !== null && $days !== []) {
        $short = [
            'Monday' => 'Mon',
            'Tuesday' => 'Tue',
            'Wednesday' => 'Wed',
            'Thursday' => 'Thu',
            'Friday' => 'Fri',
            'Saturday' => 'Sat',
            'Sunday' => 'Sun',
        ];
        return implode('/', array_map(
            static fn (string $d): string => $short[$d] ?? $d,
            $days
        ));
    }
    if ($dayCount !== null) {
        return (int) $dayCount . ((int) $dayCount === 1 ? ' day' : ' days');
    }
    return 'full week';
}

/**
 * Apply semester + curriculum-year defaults when omitted from the command text.
 *
 * @param array<string,mixed> $parsed
 * @return array<string,mixed>
 */
function applyScheduleCommandSemesterDefault(array $parsed, ?string $semesterOverride = null): array
{
    $semesterWasMissing = empty($parsed['semesterFromCommand']);
    $curriculumWasMissing = empty($parsed['curriculumYear']);

    if ($semesterOverride !== null && $semesterOverride !== '') {
        $override = trim($semesterOverride);
        if (in_array($override, SUBJECT_SEMESTERS, true)) {
            $parsed['semester'] = $override;
            $parsed['scheduleSemester'] = scheduleSemesterFromCurriculum($override);
        } elseif (in_array($override, SCHEDULE_SEMESTERS, true)) {
            $parsed['scheduleSemester'] = $override;
            $parsed['semester'] = curriculumSemesterFromScheduleSemester($override);
        } else {
            throw new InvalidArgumentException('Invalid semester.');
        }
    } elseif (($parsed['scheduleSemester'] ?? null) === null) {
        $term = currentTermWindow();
        $parsed['scheduleSemester'] = $term['semester'];
        $parsed['semester'] = curriculumSemesterFromScheduleSemester($term['semester']);
    }

    $activeTerm = currentTermWindow();
    if ((string) ($parsed['scheduleSemester'] ?? '') !== $activeTerm['semester']) {
        throw new InvalidArgumentException(sprintf(
            'This command is for semester %s, but the active term is %s. '
            . 'Change the active term in System settings to schedule another semester.',
            (string) ($parsed['scheduleSemester'] ?? '?'),
            $activeTerm['label']
        ));
    }

    if (empty($parsed['curriculumYear'])) {
        $parsed['curriculumYear'] = resolveDefaultCurriculumYear(
            (string) ($parsed['departmentId'] ?? ''),
            isset($parsed['yearLevel']) ? (string) $parsed['yearLevel'] : null,
            isset($parsed['semester']) ? (string) $parsed['semester'] : null
        );
    }

    $parsed['needsSemesterConfirm'] = $semesterWasMissing;
    $parsed['needsCurriculumYearConfirm'] = $curriculumWasMissing;

    if (($parsed['commandKind'] ?? '') === 'subject') {
        return resolveSubjectScheduleCommand($parsed);
    }

    $missing = [];
    if (empty($parsed['yearLevel'])) {
        $missing[] = 'yearLevel';
    }
    $parsed['needsSemesterConfirm'] = $semesterWasMissing;
    $parsed['needsCurriculumYearConfirm'] = $curriculumWasMissing;
    $parsed['missing'] = $missing;
    $parsed['ready'] = $missing === []
        && !empty($parsed['scheduleSemester'])
        && !empty($parsed['curriculumYear']);

    $blockCount = clampScheduleCommandBlockCount((int) ($parsed['blockCount'] ?? 1));
    $dayCount = $parsed['dayCount'] ?? null;
    $days = $parsed['days'] ?? null;
    if (is_array($days) && $days !== []) {
        $dayCount = count($days);
    }
    $parsed['blockCount'] = $blockCount;
    $parsed['dayCount'] = $dayCount;
    $parsed['days'] = is_array($days) && $days !== [] ? array_values($days) : null;
    $parsed['excludeSaturday'] = !empty($parsed['excludeSaturday']);
    if ($parsed['excludeSaturday'] && is_array($parsed['days']) && $parsed['days'] !== []) {
        $parsed['days'] = array_values(array_filter(
            $parsed['days'],
            static fn (string $d): bool => strcasecmp($d, 'Saturday') !== 0
        ));
        $parsed['dayCount'] = count($parsed['days']);
    }
    $parsed = applySystemAllowedDaysToParsed($parsed);

    if (isset($parsed['startTimeMinutes']) && $parsed['startTimeMinutes'] !== null && $parsed['startTimeMinutes'] !== '') {
        $startMin = clampScheduleCommandDayStartMinutes((int) $parsed['startTimeMinutes']);
        $parsed['startTimeMinutes'] = $startMin;
        $parsed['startTime'] = sprintf('%02d:%02d', intdiv($startMin, 60), $startMin % 60);
        $parsed['startTimeLabel'] = formatScheduleCommandClock($startMin);
    } else {
        $parsed['startTimeMinutes'] = $parsed['startTimeMinutes'] ?? null;
        $parsed['startTime'] = $parsed['startTime'] ?? null;
        $parsed['startTimeLabel'] = $parsed['startTimeLabel'] ?? null;
    }

    $parsed = attachScheduleCommandCurricula($parsed);
    $groups = [];
    if ($parsed['ready']) {
        $groups = buildScheduleCommandCurriculumGroups($parsed, ['subjects' => []]);
    }
    $split = splitScheduleCommandBlocks($blockCount, count($groups));
    $parsed['curriculumGroupMeta'] = array_map(
        static function (array $group, int $blocks): array {
            return [
                'blockCount' => $blocks,
                'majorName' => (string) ($group['majorName'] ?? ''),
                'prefix' => (string) ($group['prefix'] ?? ''),
                'subjectCount' => count($group['subjects'] ?? []),
                'curriculumIds' => array_values($group['curriculumIds'] ?? []),
            ];
        },
        $groups,
        $groups === [] ? [] : $split
    );
    // Tracks that receive no block (e.g. "1 block" with two majors) are not listed.
    $parsed['curriculumGroupMeta'] = array_values(array_filter(
        $parsed['curriculumGroupMeta'],
        static fn (array $meta): bool => $meta['blockCount'] > 0
    ));
    $parsed['splitByMajor'] = count($parsed['curriculumGroupMeta']) > 1;
    $parsed['totalBlockCount'] = $blockCount;

    $parts = [
        $parsed['yearLevel'] ?? '(year level?)',
        ucfirst((string) ($parsed['studentType'] ?? STUDENT_TYPE_REGULAR)),
        ((string) $parsed['curriculumYear']) . ' curriculum',
    ];
    $majors = array_values($parsed['curriculumMajors'] ?? []);
    if ($majors === [] && !empty($parsed['curriculumMajor'])) {
        $majors = [trim((string) $parsed['curriculumMajor'])];
    }
    if ($majors !== [] && count($groups) <= 1) {
        $parts[] = implode(' + ', $majors);
    }
    if (!empty($parsed['semester'])) {
        $parts[] = (string) $parsed['semester'];
    }
    $parts[] = scheduleCommandBlocksPhrase($blockCount, $groups);
    $parts[] = formatScheduleCommandDaysLabel(
        is_array($parsed['days']) ? $parsed['days'] : null,
        $parsed['dayCount'] !== null ? (int) $parsed['dayCount'] : null
    );
    if (!empty($parsed['startTimeLabel'])) {
        $parts[] = 'from ' . $parsed['startTimeLabel'];
    }
    if ($parsed['excludeSaturday']) {
        $parts[] = 'SDA (no Saturday)';
    }
    $parsed['confirmSummary'] = 'Generating: ' . implode(', ', $parts) . ' — confirm?';

    return $parsed;
}

function classBlockYearToken(string $yearLevel): string
{
    if (preg_match('/^(\d)/', $yearLevel, $m) === 1) {
        return $m[1];
    }

    return $yearLevel;
}

/**
 * Attach BSIT / BSIT-BA (or a named major) so generation uses those subject lists.
 *
 * @param array<string,mixed> $parsed
 * @return array<string,mixed>
 */
function attachScheduleCommandCurricula(array $parsed): array
{
    $departmentId = (string) ($parsed['departmentId'] ?? '');
    $year = isset($parsed['curriculumYear']) ? (int) $parsed['curriculumYear'] : 0;
    $yearLevel = (string) ($parsed['yearLevel'] ?? '');
    $namedMajor = trim((string) ($parsed['curriculumMajor'] ?? ''));
    $major = resolveScheduleCommandMajor($yearLevel, $namedMajor !== '' ? $namedMajor : null);
    if ($major !== null) {
        $parsed['curriculumMajor'] = $major;
        $parsed['curriculumMajorDefaulted'] = $namedMajor === '' && $major !== '';
    }
    $curricula = fetchCurriculaForScheduleCommand(
        $departmentId,
        $year > 0 ? $year : null,
        $major !== null && $major !== '' ? $major : null
    );
    // Departments without a BSIT track keep all of their curricula.
    if ($curricula === [] && $namedMajor === '') {
        $curricula = fetchCurriculaForScheduleCommand($departmentId, $year > 0 ? $year : null, null);
        unset($parsed['curriculumMajor'], $parsed['curriculumMajorDefaulted']);
    }
    $parsed['curricula'] = $curricula;
    $parsed['curriculumIds'] = array_values(array_map(
        static fn (array $c): string => (string) ($c['uid'] ?? ''),
        $curricula
    ));
    $parsed['curriculumMajors'] = array_values(array_filter(array_map(
        static fn (array $c): string => trim((string) ($c['majorName'] ?? '')),
        $curricula
    )));

    return $parsed;
}

/**
 * Subject lists per program track. Shared 1st-year catalogs (same codes) are merged.
 *
 * @return list<array{majorName:string,prefix:string,curriculumIds:list<string>,subjects:list<array<string,mixed>>}>
 */
function buildScheduleCommandCurriculumGroups(array $parsed, array $baseInput): array
{
    $yearLevel = (string) ($parsed['yearLevel'] ?? '');
    $semester = (string) ($parsed['semester'] ?? '');
    $departmentId = (string) ($parsed['departmentId'] ?? '');
    $curriculumYear = (int) ($parsed['curriculumYear'] ?? 0);
    $curricula = array_values($parsed['curricula'] ?? []);

    if ($curricula === []) {
        return [[
            'majorName' => trim((string) ($parsed['curriculumMajor'] ?? '')),
            'prefix' => $yearLevel !== '' ? $yearLevel : 'Block',
            'curriculumIds' => [],
            'subjects' => array_values($baseInput['subjects'] ?? []),
        ]];
    }

    $sets = [];
    foreach ($curricula as $curriculum) {
        $id = (string) ($curriculum['uid'] ?? '');
        if ($id === '') {
            continue;
        }
        $subjects = fetchSubjects(
            $departmentId,
            $yearLevel !== '' ? $yearLevel : null,
            $semester !== '' ? $semester : null,
            SUBJECT_STATUS_ACTIVE,
            '',
            $curriculumYear > 0 ? $curriculumYear : null,
            null,
            true,
            null,
            $id
        );
        $sets[] = [
            'majorName' => (string) ($curriculum['majorName'] ?? ''),
            'curriculumIds' => [$id],
            'subjects' => $subjects,
            'codes' => subjectCodeSet($subjects),
        ];
    }

    $sets = array_values(array_filter(
        $sets,
        static fn (array $set): bool => ($set['subjects'] ?? []) !== []
    ));
    if ($sets === []) {
        return [];
    }

    if (count($sets) > 1) {
        $wanted = resolveScheduleCommandMajor(
            $yearLevel,
            isset($parsed['curriculumMajor']) ? (string) $parsed['curriculumMajor'] : null
        ) ?? 'BSIT';
        $filtered = array_values(array_filter(
            $sets,
            static fn (array $set): bool => strcasecmp((string) ($set['majorName'] ?? ''), $wanted) === 0
        ));
        if ($filtered !== []) {
            $sets = $filtered;
        }
    }

    $shared = true;
    $firstCodes = $sets[0]['codes'];
    foreach ($sets as $set) {
        if ($set['codes'] !== $firstCodes) {
            $shared = false;
            break;
        }
    }

    if ($shared) {
        $merged = [];
        $ids = [];
        $names = [];
        foreach ($sets as $set) {
            foreach ($set['subjects'] as $row) {
                $merged[] = $row;
            }
            foreach ($set['curriculumIds'] as $id) {
                $ids[] = $id;
            }
            if ($set['majorName'] !== '') {
                $names[] = $set['majorName'];
            }
        }
        $majorLabel = implode(' + ', array_values(array_unique($names)));
        $prefix = count($names) === 1
            ? classBlockPrefixForMajor($names[0], $yearLevel)
            : $yearLevel;

        return [[
            'majorName' => $majorLabel,
            'prefix' => $prefix,
            'curriculumIds' => $ids,
            'subjects' => dedupeSubjectsForScheduling($merged),
        ]];
    }

    $groups = [];
    foreach ($sets as $set) {
        $groups[] = [
            'majorName' => $set['majorName'],
            'prefix' => classBlockPrefixForMajor($set['majorName'], $yearLevel),
            'curriculumIds' => $set['curriculumIds'],
            'subjects' => dedupeSubjectsForScheduling($set['subjects']),
        ];
    }

    return $groups;
}

/**
 * @param list<array<string,mixed>> $subjects
 * @return list<string>
 */
function subjectCodeSet(array $subjects): array
{
    $codes = [];
    foreach ($subjects as $row) {
        $code = strtoupper(trim((string) ($row['code'] ?? '')));
        if ($code !== '') {
            $codes[$code] = $code;
        }
    }
    $list = array_values($codes);
    sort($list);

    return $list;
}

/**
 * @param list<array<string,mixed>> $groups
 */
function scheduleCommandBlocksPhrase(int $total, array $groups): string
{
    $unit = $total === 1 ? 'block' : 'blocks';
    if (count($groups) <= 1) {
        return $total . ' ' . $unit;
    }

    $split = splitScheduleCommandBlocks($total, count($groups));
    $bits = [];
    foreach (array_values($groups) as $i => $group) {
        if ($split[$i] === 0) {
            continue;
        }
        $name = trim((string) ($group['majorName'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($group['prefix'] ?? 'track'));
        }
        $bits[] = $split[$i] . ' ' . $name;
    }

    return $total . ' ' . $unit . ' (' . implode(' + ', $bits) . ')';
}

function classBlockPrefixForMajor(string $majorName, string $yearLevel): string
{
    $major = trim($majorName);
    $year = classBlockYearToken($yearLevel);
    if ($major === '') {
        return $yearLevel !== '' ? $yearLevel : 'Block';
    }

    return $year !== '' ? ($major . ' ' . $year) : $major;
}

/**
 * Named majors (especially BSIT-BA) stay in the block title. Shared 1st/2nd year
 * catalogs keep the existing course prefix (e.g. BSIT 1).
 *
 * @param array<string,mixed> $group
 * @param array<string,mixed> $parsed
 */
function scheduleCommandBlockPrefix(array $group, array $parsed, string $sharedPrefix): string
{
    $named = trim((string) ($parsed['curriculumMajor'] ?? ''));
    $groupPrefix = trim((string) ($group['prefix'] ?? ''));
    $groupMajor = trim((string) ($group['majorName'] ?? ''));
    $yearLevel = (string) ($parsed['yearLevel'] ?? '');

    if ($named !== '') {
        return $groupPrefix !== '' ? $groupPrefix : classBlockPrefixForMajor($named, $yearLevel);
    }
    if ($groupMajor !== '' && !str_contains($groupMajor, '+')) {
        return $groupPrefix !== '' ? $groupPrefix : classBlockPrefixForMajor($groupMajor, $yearLevel);
    }
    if ($sharedPrefix !== '') {
        return $sharedPrefix;
    }

    return $groupPrefix !== '' ? $groupPrefix : ($yearLevel !== '' ? $yearLevel : 'Block');
}

/**
 * Prefer the newest curriculum year that has matching subjects; else current term year.
 */
function resolveDefaultCurriculumYear(
    string $departmentId,
    ?string $yearLevel,
    ?string $curriculumSemester
): int {
    require_once __DIR__ . '/Curriculum.php';
    $fromActive = resolveDefaultCurriculumYearFromActive($departmentId);
    if ($fromActive !== null) {
        return $fromActive;
    }

    $sql = 'SELECT curriculumYear FROM subject
            WHERE status = \'Active\'';
    $params = [];
    if ($departmentId !== '') {
        $sql .= ' AND departmentId = :departmentId';
        $params[':departmentId'] = $departmentId;
    }
    if ($yearLevel !== null && $yearLevel !== '') {
        $sql .= ' AND yearLevel = :yearLevel';
        $params[':yearLevel'] = $yearLevel;
    }
    if ($curriculumSemester !== null && $curriculumSemester !== '') {
        $sql .= ' AND semester = :semester';
        $params[':semester'] = $curriculumSemester;
    }
    $sql .= ' ORDER BY curriculumYear DESC LIMIT 1';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $found = $stmt->fetchColumn();
    if ($found !== false && $found !== null) {
        return (int) $found;
    }

    $term = currentTermWindow();
    return (int) $term['academicYear'];
}

/**
 * Next auto block name for year level / department / term.
 * Prefers the classBlock registry (Dean-created blocks).
 *
 * @return array{blockNumber:int,blockName:string}
 */
function nextScheduleBlockName(
    string $departmentId,
    string $yearLevel,
    int $academicYear,
    string $scheduleSemester
): array {
    $peek = peekNextClassBlockSlot($departmentId, $yearLevel, $academicYear, $scheduleSemester);
    return [
        'blockNumber' => $peek['blockNumber'],
        'blockName' => $peek['blockName'],
    ];
}

/**
 * Persist one optimizer option as draft/confirmed schedule rows under an auto block name.
 *
 * @param array<string,mixed> $parsedCommand
 * @param array<string,mixed> $option  one item from generateScheduleOptions()['options']
 * @param array{uid:string,blockNumber:int,blockName:string,name?:string}|null $preclaimedBlock
 * @return array{blockName:string,blockNumber:int,classBlockId:string,schedules:list<array<string,mixed>>,confirmedCount:int,conflictCount:int}
 */
function saveGeneratedScheduleOption(
    array $parsedCommand,
    array $option,
    string $createdBy,
    ?int $academicYear = null,
    ?array $preclaimedBlock = null
): array {
    $departmentId = (string) $parsedCommand['departmentId'];
    $yearLevel = (string) $parsedCommand['yearLevel'];
    $studentType = (string) ($parsedCommand['studentType'] ?? STUDENT_TYPE_REGULAR);
    $scheduleSemester = (string) $parsedCommand['scheduleSemester'];
    $term = normalizeTermFields($academicYear, $scheduleSemester);

    $assignments = array_values($option['assignments'] ?? []);
    if ($assignments === []) {
        throw new InvalidArgumentException('Selected option has no assignments.');
    }
    assertGeneratedAssignmentsHaveFreeRooms(
        $assignments,
        $term['academicYear'],
        $term['semester']
    );

    if ($preclaimedBlock !== null && !empty($preclaimedBlock['uid'])) {
        $block = [
            'uid' => (string) $preclaimedBlock['uid'],
            'blockNumber' => (int) $preclaimedBlock['blockNumber'],
            'blockName' => (string) ($preclaimedBlock['blockName'] ?? $preclaimedBlock['name'] ?? ''),
            'name' => (string) ($preclaimedBlock['name'] ?? $preclaimedBlock['blockName'] ?? ''),
        ];
    } else {
        $block = ensureNextClassBlock(
            $departmentId,
            $yearLevel,
            $term['academicYear'],
            $term['semester'],
            $createdBy,
            $studentType
        );
    }

    $pdo = db();
    $pdo->beginTransaction();
    $created = [];
    try {
        foreach ($assignments as $assignment) {
            $startTime = normalizeScheduleTime((string) $assignment['startTime']);
            $endTime = normalizeScheduleTime((string) $assignment['endTime']);
            if ($startTime === null || $endTime === null) {
                throw new InvalidArgumentException('Invalid time in selected option.');
            }
            $data = [
                // AI never assigns instructors — Dean picks faculty per subject later.
                'facultyId' => null,
                'roomId' => (string) $assignment['roomId'],
                'departmentId' => $departmentId,
                'subjectId' => (string) $assignment['subjectId'],
                'day' => (string) $assignment['day'],
                'startTime' => $startTime,
                'endTime' => $endTime,
                'academicYear' => $term['academicYear'],
                'semester' => $term['semester'],
                'yearLevel' => $yearLevel,
                'blockNumber' => $block['blockNumber'],
                'blockName' => $block['blockName'],
                'classBlockId' => $block['uid'],
                'studentType' => $studentType,
            ];
            $created[] = createDraftSchedule($data, $createdBy);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $confirmedCount = 0;
    $conflictCount = 0;
    $schedules = [];
    foreach ($created as $row) {
        $result = attemptConfirmSchedule((string) $row['uid']);
        $schedules[] = $result['schedule'];
        if (!empty($result['confirmed'])) {
            $confirmedCount++;
        } else {
            $conflictCount++;
        }
    }

    return [
        'blockName' => $block['blockName'],
        'blockNumber' => $block['blockNumber'],
        'classBlockId' => $block['uid'],
        'schedules' => $schedules,
        'confirmedCount' => $confirmedCount,
        'conflictCount' => $conflictCount,
    ];
}

/**
 * Build ranked multi-block plans from a parsed command + optimizer input.
 * Each plan contains blockCount internally conflict-free blocks that also
 * avoid room/faculty clashes with each other.
 *
 * @param array<string,mixed> $baseInput  from buildScheduleOptimizerInputFromDb()
 * @param array<string,mixed> $parsed
 * @return list<array<string,mixed>>
 */
/**
 * Human-readable reason when command generation yields no plans.
 *
 * @param array<string,mixed> $baseInput
 * @param array<string,mixed> $parsed
 */
function diagnoseScheduleCommandFailure(array $baseInput, array $parsed): string
{
    $input = $baseInput;
    $days = null;
    if (!empty($parsed['days']) && is_array($parsed['days'])) {
        $days = array_values(array_filter(
            $parsed['days'],
            static fn ($d): bool => is_string($d) && $d !== ''
        ));
        if ($days === []) {
            $days = null;
        }
    }
    $dayCount = $days !== null
        ? count($days)
        : (isset($parsed['dayCount']) && $parsed['dayCount'] !== null
            ? max(1, min(7, (int) $parsed['dayCount']))
            : null);
    $input['allowedDays'] = $days;
    $input['dayCount'] = $dayCount;
    $input['dayStartMinutes'] = isset($parsed['startTimeMinutes']) && $parsed['startTimeMinutes'] !== null
        ? (int) $parsed['startTimeMinutes']
        : null;
    if (($parsed['commandKind'] ?? '') !== 'subject') {
        $groups = buildScheduleCommandCurriculumGroups($parsed, $baseInput);
        foreach ($groups as $group) {
            if (($group['subjects'] ?? []) !== []) {
                $input['subjects'] = array_values($group['subjects']);
                break;
            }
        }
    }

    return diagnoseRoomAvailabilityByDay($input);
}

/**
 * Reject generated options that lack a room or stack subjects into one room/time.
 *
 * @param list<array<string,mixed>> $assignments
 */
function assertGeneratedAssignmentsHaveFreeRooms(
    array $assignments,
    int $academicYear,
    string $semester
): void {
    $n = count($assignments);
    for ($i = 0; $i < $n; $i++) {
        $roomId = trim((string) ($assignments[$i]['roomId'] ?? ''));
        if ($roomId !== '') {
            continue;
        }
        $kind = strtoupper((string) ($assignments[$i]['sessionKind'] ?? ''));
        $label = strtoupper(trim((string) ($assignments[$i]['roomLabel'] ?? '')));
        if ($kind === 'NONE' || $label === 'NO ROOM') {
            continue;
        }
        $day = (string) ($assignments[$i]['day'] ?? '');
        throw new InvalidArgumentException(
            ($day !== '' ? "No matching room available on {$day} for the needed slot(s). " : '')
            . 'Lecture uses MST rooms, lab uses lab rooms, gym-only subjects use GYM or Campus venues. Add a room or try another day.'
        );
    }

    for ($i = 0; $i < $n; $i++) {
        $roomId = trim((string) ($assignments[$i]['roomId'] ?? ''));
        if ($roomId === '') {
            continue;
        }
        for ($j = $i + 1; $j < $n; $j++) {
            $a = $assignments[$i];
            $b = $assignments[$j];
            if (strcasecmp((string) ($a['day'] ?? ''), (string) ($b['day'] ?? '')) !== 0) {
                continue;
            }
            if ((string) ($a['roomId'] ?? '') !== (string) ($b['roomId'] ?? '')) {
                continue;
            }
            if (roomIdAllowsScheduleOverlap((string) ($a['roomId'] ?? ''))) {
                continue;
            }
            $aStart = normalizeScheduleTime((string) ($a['startTime'] ?? ''));
            $aEnd = normalizeScheduleTime((string) ($a['endTime'] ?? ''));
            $bStart = normalizeScheduleTime((string) ($b['startTime'] ?? ''));
            $bEnd = normalizeScheduleTime((string) ($b['endTime'] ?? ''));
            if ($aStart === null || $aEnd === null || $bStart === null || $bEnd === null) {
                continue;
            }
            if ($aStart < $bEnd && $bStart < $aEnd) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Cannot place overlapping subjects in the same room on %s (%s–%s). '
                        . 'Try another day or create a new room.',
                        (string) $a['day'],
                        $aStart,
                        $aEnd
                    )
                );
            }
        }
    }

    // Re-check live DB for each slot (same rule as manual create).
    foreach ($assignments as $assignment) {
        assertRoomAvailableAt(
            (string) $assignment['roomId'],
            (string) $assignment['day'],
            (string) $assignment['startTime'],
            (string) $assignment['endTime'],
            $academicYear,
            $semester,
            null
        );
    }
}

function generateScheduleCommandPlans(array $baseInput, array $parsed, int $planCount = 3): array
{
    $totalBlocks = clampScheduleCommandBlockCount((int) ($parsed['blockCount'] ?? 1));
    $isSubject = ($parsed['commandKind'] ?? '') === 'subject';
    $groups = $isSubject
        ? [[
            'majorName' => '',
            'prefix' => '',
            'curriculumIds' => [],
            'subjects' => array_values($baseInput['subjects'] ?? []),
        ]]
        : buildScheduleCommandCurriculumGroups($parsed, $baseInput);
    $groups = array_values(array_filter(
        $groups,
        static fn (array $group): bool => ($group['subjects'] ?? []) !== []
    ));
    if ($groups === []) {
        return [];
    }
    $blockSplit = splitScheduleCommandBlocks($totalBlocks, count($groups));
    $usedTracks = count(array_filter($blockSplit));
    $expectedBlocks = $totalBlocks;
    $days = null;
    if (!empty($parsed['days']) && is_array($parsed['days'])) {
        $days = array_values(array_filter(
            $parsed['days'],
            static fn ($d): bool => is_string($d) && $d !== ''
        ));
        if ($days === []) {
            $days = null;
        }
    }
    $dayCount = $days !== null
        ? count($days)
        : (isset($parsed['dayCount']) && $parsed['dayCount'] !== null
            ? max(1, min(7, (int) $parsed['dayCount']))
            : null);

    $preview = nextScheduleBlockName(
        (string) $parsed['departmentId'],
        (string) $parsed['yearLevel'],
        currentTermWindow()['academicYear'],
        (string) $parsed['scheduleSemester']
    );
    $sharedPrefix = classBlockCoursePrefixFromName(
        (string) $preview['blockName'],
        (string) $parsed['yearLevel']
    );

    $plans = [];
    $targetPlans = max(1, min(5, $planCount));
    if ($expectedBlocks >= 8) {
        $targetPlans = 1;
    }
    $maxAttempts = $expectedBlocks >= 8 ? 1 : max($targetPlans, 2);
    for ($attempt = 0; $attempt < $maxAttempts && count($plans) < $targetPlans; $attempt++) {
        $p = $attempt;
        $reserved = array_values($baseInput['reservedAssignments'] ?? []);
        $blocks = [];
        $scores = [];
        $failed = false;
        $globalIndex = 0;

        foreach ($groups as $groupIndex => $group) {
            $prefix = scheduleCommandBlockPrefix($group, $parsed, $sharedPrefix);
            $startNumber = nextClassBlockSequenceForPrefix(
                (string) $parsed['departmentId'],
                (string) $parsed['yearLevel'],
                (int) currentTermWindow()['academicYear'],
                (string) $parsed['scheduleSemester'],
                $prefix
            );

            for ($b = 0; $b < $blockSplit[$groupIndex]; $b++) {
                $input = $baseInput;
                $input['subjects'] = array_values($group['subjects']);
                $input['optionCount'] = 1;
                $input['dayCount'] = $dayCount;
                $input['allowedDays'] = $days;
                $input['excludeSaturday'] = !empty($parsed['excludeSaturday']);
                $input['dayStartMinutes'] = isset($parsed['startTimeMinutes']) && $parsed['startTimeMinutes'] !== null
                    ? (int) $parsed['startTimeMinutes']
                    : null;
                $input['reservedAssignments'] = array_values($reserved);
                $input['seed'] = 1000 + ($p * 97) + ($globalIndex * 13) + ($groupIndex * 31);
                $input['greedy'] = true;

                try {
                    $result = generateScheduleOptions($input);
                } catch (InvalidArgumentException) {
                    $failed = true;
                    break 2;
                }
                if (($result['options'] ?? []) === []) {
                    $failed = true;
                    break 2;
                }

                $opt = $result['options'][0];
                $assignments = array_values($opt['assignments'] ?? []);
                $blockNumber = $startNumber + $b;
                if ($isSubject) {
                    $baseName = trim((string) ($parsed['offeringName'] ?? $parsed['subjectCode'] ?? 'Subject'));
                    $blockName = $b === 0 ? $baseName : ($baseName . '-' . ($b + 1));
                } else {
                    $blockName = formatClassBlockDisplayName($prefix, $blockNumber, false);
                }
                $opt['previewBlockNumber'] = $blockNumber;
                $opt['previewBlockName'] = $blockName;
                $opt['curriculumMajor'] = (string) ($group['majorName'] ?? '');
                $blocks[] = $opt;
                $scores[] = (float) ($opt['score'] ?? 0);

                foreach ($assignments as $assignment) {
                    $reserved[] = $assignment;
                }
                $globalIndex++;
            }
        }

        if ($failed || count($blocks) !== $expectedBlocks) {
            continue;
        }

        $avg = $scores === [] ? 0.0 : array_sum($scores) / count($scores);
        $packScore = optimizerPlanFacultyPackScore($blocks);
        $plans[] = [
            'rank' => count($plans) + 1,
            'score' => round($avg, 4),
            'facultyPackScore' => round($packScore, 4),
            'blockCount' => $expectedBlocks,
            'splitByMajor' => $usedTracks > 1,
            'dayCount' => $dayCount,
            'days' => $days,
            'daysLabel' => formatScheduleCommandDaysLabel($days, $dayCount),
            'previewBlockNames' => array_map(
                static fn (array $b): string => (string) $b['previewBlockName'],
                $blocks
            ),
            'blocks' => $blocks,
        ];
    }

    usort($plans, static function (array $a, array $b): int {
        $pack = ($b['facultyPackScore'] ?? 0.0) <=> ($a['facultyPackScore'] ?? 0.0);
        if ($pack !== 0) {
            return $pack;
        }

        return ($b['score'] ?? 0.0) <=> ($a['score'] ?? 0.0);
    });
    foreach ($plans as $i => $plan) {
        $plans[$i]['rank'] = $i + 1;
    }

    return $plans;
}

/**
 * Persist every block in a generated plan (consecutive Block N, N+1, …).
 *
 * @param array<string,mixed> $parsedCommand
 * @param array<string,mixed> $plan
 * @return array{
 *   blocks:list<array<string,mixed>>,
 *   blockNames:list<string>,
 *   confirmedCount:int,
 *   conflictCount:int
 * }
 */
function saveGeneratedSchedulePlan(
    array $parsedCommand,
    array $plan,
    string $createdBy,
    ?int $academicYear = null
): array {
    $blocks = array_values($plan['blocks'] ?? []);
    if ($blocks === []) {
        // Legacy: single option → wrap as one-block plan.
        if (!empty($plan['assignments'])) {
            $blocks = [$plan];
        } else {
            throw new InvalidArgumentException('Selected plan has no blocks.');
        }
    }

    $expected = count($blocks);
    $planCount = max(1, (int) ($plan['blockCount'] ?? $expected));
    if ($expected !== $planCount) {
        throw new InvalidArgumentException(
            sprintf(
                'Plan has %d block(s) but expected %d. Generate again, then save the full plan.',
                $expected,
                $planCount
            )
        );
    }

    $departmentId = (string) $parsedCommand['departmentId'];
    $yearLevel = (string) $parsedCommand['yearLevel'];
    $studentType = (string) ($parsedCommand['studentType'] ?? STUDENT_TYPE_REGULAR);
    $scheduleSemester = (string) $parsedCommand['scheduleSemester'];
    $term = normalizeTermFields($academicYear, $scheduleSemester);

    $claimed = [];
    foreach ($blocks as $idx => $blockOption) {
        $previewName = trim((string) ($blockOption['previewBlockName'] ?? ''));
        $claimed[] = ensureNextClassBlock(
            $departmentId,
            $yearLevel,
            $term['academicYear'],
            $term['semester'],
            $createdBy,
            $studentType,
            $previewName !== '' ? $previewName : null
        );
        unset($idx);
    }

    $saved = [];
    $confirmedCount = 0;
    $conflictCount = 0;
    $names = [];

    foreach ($blocks as $idx => $blockOption) {
        $one = saveGeneratedScheduleOption(
            $parsedCommand,
            $blockOption,
            $createdBy,
            $academicYear,
            $claimed[$idx] ?? null
        );
        $saved[] = $one;
        $names[] = $one['blockName'];
        $confirmedCount += (int) $one['confirmedCount'];
        $conflictCount += (int) $one['conflictCount'];
    }

    return [
        'blocks' => $saved,
        'blockNames' => $names,
        'confirmedCount' => $confirmedCount,
        'conflictCount' => $conflictCount,
    ];
}
