<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/env.php';
require_once dirname(__DIR__) . '/config/database.php';

const SCHEDULE_SEMESTERS = ['1', '2', 'Summer'];

/** systemSetting row that holds the term the Dean made active in System settings. */
const ACTIVE_TERM_SETTING_KEY = 'activeTerm';

/**
 * Term saved in System settings, or null when none was saved (then .env decides).
 * Read once per request; pass $refresh after saving.
 *
 * @return array{academicYear:int,semester:string}|null
 */
function storedActiveTerm(bool $refresh = false): ?array
{
    static $loaded = false;
    static $term = null;

    if ($refresh) {
        $loaded = false;
    }
    if ($loaded) {
        return $term;
    }
    $loaded = true;
    $term = null;

    try {
        $stmt = db()->prepare(
            'SELECT settingValue FROM systemSetting WHERE settingKey = :key LIMIT 1'
        );
        $stmt->execute([':key' => ACTIVE_TERM_SETTING_KEY]);
        $raw = $stmt->fetchColumn();
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($data)) {
            $year = (int) ($data['academicYear'] ?? 0);
            $sem = trim((string) ($data['semester'] ?? ''));
            if ($year >= 2000 && $year <= 2100 && in_array($sem, SCHEDULE_SEMESTERS, true)) {
                $term = ['academicYear' => $year, 'semester' => $sem];
            }
        }
    } catch (Throwable) {
        // No systemSetting table yet (or no database): fall back to .env.
        $term = null;
    }

    return $term;
}

/**
 * Active academic term (year + semester). Schedules and enrollment are scoped to this.
 * The Dean picks it in System settings; .env CURRENT_* values are the fallback.
 *
 * @return array{
 *   label:string,
 *   academicYear:int,
 *   semester:string,
 *   start:string,
 *   end:string
 * }
 */
function currentTermWindow(): array
{
    $stored = storedActiveTerm();
    if ($stored !== null) {
        $year = $stored['academicYear'];
        $semester = $stored['semester'];
        $label = '';
    } else {
        $semester = trim((string) env('CURRENT_SEMESTER', '1'));
        if (!in_array($semester, SCHEDULE_SEMESTERS, true)) {
            $semester = '1';
        }

        $year = (int) env('CURRENT_ACADEMIC_YEAR', (string) date('Y'));
        if ($year < 2000 || $year > 2100) {
            $year = (int) date('Y');
        }

        $label = trim((string) env('CURRENT_TERM', ''));
    }

    if ($label === '') {
        $label = sprintf('AY%d-%d Sem %s', $year, $year + 1, $semester);
    }

    return [
        'label' => $label,
        'academicYear' => $year,
        'semester' => $semester,
        'start' => (string) env('CURRENT_TERM_START', '2000-01-01'),
        'end' => (string) env('CURRENT_TERM_END', '2100-12-31'),
    ];
}

/**
 * Term for a record that is about to be saved. Leaving year/semester out means
 * the active term; naming any other term is refused so nothing is recorded
 * outside the term chosen in System settings.
 *
 * @return array{academicYear:int,semester:string,label:string}
 */
function normalizeTermFields(?int $academicYear, ?string $semester): array
{
    $current = currentTermWindow();
    $year = $academicYear ?? $current['academicYear'];
    $sem = $semester !== null && $semester !== '' ? trim($semester) : $current['semester'];

    if ($year < 2000 || $year > 2100) {
        throw new InvalidArgumentException('academicYear must be between 2000 and 2100.');
    }
    if (!in_array($sem, SCHEDULE_SEMESTERS, true)) {
        throw new InvalidArgumentException('semester must be 1, 2, or Summer.');
    }
    if ($year !== $current['academicYear'] || $sem !== $current['semester']) {
        throw new InvalidArgumentException(sprintf(
            'Records can only be saved to the active term (%s), not %s. '
            . 'Change the active term in System settings first.',
            formatTermLabel($current['academicYear'], $current['semester']),
            formatTermLabel($year, $sem)
        ));
    }

    return [
        'academicYear' => $year,
        'semester' => $sem,
        'label' => sprintf('AY%d-%d · Sem %s', $year, $year + 1, $sem),
    ];
}

function formatTermLabel(int $academicYear, string $semester): string
{
    return sprintf('AY%d-%d · Sem %s', $academicYear, $academicYear + 1, $semester);
}

/**
 * Attendance oversight period windows. Default is monthly.
 *
 * @return array{
 *   period:string,
 *   label:string,
 *   dateFrom:string,
 *   dateTo:string,
 *   academicYear:?int,
 *   semester:?string
 * }
 */
function resolveAttendancePeriod(string $period = 'monthly'): array
{
    $period = strtolower(trim($period));
    if (!in_array($period, ['daily', 'weekly', 'monthly', 'semester', 'year'], true)) {
        $period = 'monthly';
    }

    $today = new DateTimeImmutable('today');
    $term = currentTermWindow();

    if ($period === 'daily') {
        $from = $today;
        $to = $today;
        $label = 'Daily · ' . $today->format('M j, Y');
    } elseif ($period === 'weekly') {
        // ISO week: Monday–Sunday containing today.
        $from = $today->modify('monday this week');
        $to = $today->modify('sunday this week');
        $label = 'Weekly · ' . $from->format('M j') . ' – ' . $to->format('M j, Y');
    } elseif ($period === 'year') {
        $from = $today->setDate((int) $today->format('Y'), 1, 1);
        $to = $today->setDate((int) $today->format('Y'), 12, 31);
        $label = 'Year · ' . $today->format('Y');
    } elseif ($period === 'semester') {
        try {
            $from = new DateTimeImmutable($term['start']);
        } catch (Exception) {
            $from = $today->modify('first day of January this year');
        }
        try {
            $to = new DateTimeImmutable($term['end']);
        } catch (Exception) {
            $to = $today->modify('last day of December this year');
        }
        $label = 'Semester · ' . formatTermLabel($term['academicYear'], $term['semester']);
    } else {
        // monthly (default)
        $from = $today->modify('first day of this month');
        $to = $today->modify('last day of this month');
        $label = 'Monthly · ' . $today->format('F Y');
        $period = 'monthly';
    }

    return [
        'period' => $period,
        'label' => $label,
        'dateFrom' => $from->format('Y-m-d'),
        'dateTo' => $to->format('Y-m-d'),
        'academicYear' => $period === 'semester' ? $term['academicYear'] : null,
        'semester' => $period === 'semester' ? $term['semester'] : null,
    ];
}
