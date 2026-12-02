<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/Term.php';

const SYSTEM_SETTING_KEY = 'dean';

const SYSTEM_WEEKDAYS = [
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
    'Sunday',
];

function defaultSystemSettings(): array
{
    return [
        'regularMinLoad' => 8.0,
        'regularMaxLoad' => 9.0,
        'partTimeMinLoad' => 3.0,
        'partTimeMaxLoad' => 9.0,
        'allowedDays' => SYSTEM_WEEKDAYS,
    ];
}

function systemSettingsTableExists(): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }

    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = :table'
    );
    $stmt->execute([':table' => 'systemSetting']);
    $exists = ((int) $stmt->fetchColumn()) > 0;

    return $exists;
}

function normalizeSystemAllowedDays(mixed $days): array
{
    $wanted = [];
    if (is_array($days)) {
        foreach ($days as $day) {
            $raw = trim((string) $day);
            foreach (SYSTEM_WEEKDAYS as $canonical) {
                if (strcasecmp($raw, $canonical) === 0) {
                    $wanted[$canonical] = true;
                    break;
                }
            }
        }
    }

    $ordered = [];
    foreach (SYSTEM_WEEKDAYS as $canonical) {
        if (isset($wanted[$canonical])) {
            $ordered[] = $canonical;
        }
    }

    return $ordered !== [] ? $ordered : SYSTEM_WEEKDAYS;
}

function normalizeSystemSettings(array $input, ?array $base = null): array
{
    $settings = $base ?? defaultSystemSettings();

    $clampLoad = static function (mixed $value, float $fallback): float {
        if ($value === null || $value === '') {
            return $fallback;
        }
        $n = (float) $value;
        if (!is_finite($n)) {
            return $fallback;
        }

        return max(0.5, min(24.0, round($n, 2)));
    };

    if (array_key_exists('regularMinLoad', $input)) {
        $settings['regularMinLoad'] = $clampLoad($input['regularMinLoad'], 8.0);
    }
    if (array_key_exists('regularMaxLoad', $input)) {
        $settings['regularMaxLoad'] = $clampLoad($input['regularMaxLoad'], 9.0);
    }
    if (array_key_exists('partTimeMinLoad', $input)) {
        $settings['partTimeMinLoad'] = $clampLoad($input['partTimeMinLoad'], 3.0);
    }
    if (array_key_exists('partTimeMaxLoad', $input)) {
        $settings['partTimeMaxLoad'] = $clampLoad($input['partTimeMaxLoad'], 9.0);
    }
    if (array_key_exists('allowedDays', $input)) {
        $settings['allowedDays'] = normalizeSystemAllowedDays($input['allowedDays']);
    }

    if ($settings['regularMaxLoad'] + 1e-9 < $settings['regularMinLoad']) {
        throw new InvalidArgumentException('Regular maximum load must be at least the minimum.');
    }
    if ($settings['partTimeMaxLoad'] + 1e-9 < $settings['partTimeMinLoad']) {
        throw new InvalidArgumentException('Part-time maximum load must be at least the minimum.');
    }

    return $settings;
}

function fetchSystemSettings(): array
{
    $defaults = defaultSystemSettings();
    if (!systemSettingsTableExists()) {
        return $defaults;
    }

    $stmt = db()->prepare(
        'SELECT settingValue FROM systemSetting WHERE settingKey = :key LIMIT 1'
    );
    $stmt->execute([':key' => SYSTEM_SETTING_KEY]);
    $raw = $stmt->fetchColumn();
    if (!is_string($raw) || $raw === '') {
        return $defaults;
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return $defaults;
    }

    try {
        return normalizeSystemSettings($decoded, $defaults);
    } catch (InvalidArgumentException) {
        return $defaults;
    }
}

function saveSystemSettings(array $input): array
{
    if (!systemSettingsTableExists()) {
        throw new RuntimeException('System settings table is missing. Run database/migrate_system_settings.php.');
    }

    $settings = normalizeSystemSettings($input, fetchSystemSettings());
    $stmt = db()->prepare(
        'INSERT INTO systemSetting (settingKey, settingValue, updatedAt)
         VALUES (:key, :value, NOW())
         ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), updatedAt = NOW()'
    );
    $stmt->execute([
        ':key' => SYSTEM_SETTING_KEY,
        ':value' => json_encode($settings, JSON_UNESCAPED_UNICODE),
    ]);

    return $settings;
}

/**
 * Make a school year + semester the active term. Every new schedule, class block,
 * enrollment and import is recorded to it; other terms stay viewable.
 *
 * @return array{label:string,academicYear:int,semester:string,start:string,end:string}
 */
function saveActiveTerm(int $academicYear, string $semester): array
{
    $semester = trim($semester);
    if ($academicYear < 2000 || $academicYear > 2100) {
        throw new InvalidArgumentException('School year must be between 2000 and 2100.');
    }
    if (!in_array($semester, SCHEDULE_SEMESTERS, true)) {
        throw new InvalidArgumentException('Semester must be 1, 2, or Summer.');
    }
    if (!systemSettingsTableExists()) {
        throw new RuntimeException('System settings table is missing. Run database/migrate_system_settings.php.');
    }

    $stmt = db()->prepare(
        'INSERT INTO systemSetting (settingKey, settingValue, updatedAt)
         VALUES (:key, :value, NOW())
         ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), updatedAt = NOW()'
    );
    $stmt->execute([
        ':key' => ACTIVE_TERM_SETTING_KEY,
        ':value' => json_encode(
            ['academicYear' => $academicYear, 'semester' => $semester],
            JSON_UNESCAPED_UNICODE
        ),
    ]);

    storedActiveTerm(true);

    return currentTermWindow();
}

/**
 * @return list<string>
 */
function systemAllowedScheduleDays(): array
{
    return fetchSystemSettings()['allowedDays'];
}

/**
 * @param list<string>|null $days
 * @return list<string>
 */
function filterDaysToSystemAllowed(?array $days): array
{
    $allowed = systemAllowedScheduleDays();
    if ($days === null || $days === []) {
        return $allowed;
    }

    $wanted = [];
    foreach ($days as $day) {
        foreach ($allowed as $canonical) {
            if (strcasecmp((string) $day, $canonical) === 0) {
                $wanted[$canonical] = true;
                break;
            }
        }
    }

    $ordered = [];
    foreach ($allowed as $canonical) {
        if (isset($wanted[$canonical])) {
            $ordered[] = $canonical;
        }
    }

    return $ordered !== [] ? $ordered : $allowed;
}

/**
 * @param array<string,mixed> $parsed
 * @return array<string,mixed>
 */
function applySystemAllowedDaysToParsed(array $parsed): array
{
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

    $limited = filterDaysToSystemAllowed($days);
    $parsed['days'] = $limited;
    $parsed['dayCount'] = count($limited);

    return $parsed;
}
