<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ScheduleCommand.php';

$cases = [
    'create me a schedule for regular 1st year, refer to the 2026 curriculum.',
    '3rd year regular 2026 curriculum, 3 blocks 2 days schedule',
    '3rd year regular 2026 curriculum, 3 blocks M T',
    '1st year regular 2026, 2 blocks Mon Tue',
    '2nd year 2026 curriculum MW',
];

foreach ($cases as $cmd) {
    $parsed = parseScheduleCommand($cmd, 'dept-comp');
    $parsed = applyScheduleCommandSemesterDefault($parsed, null);
    echo $cmd . PHP_EOL;
    echo '  → ' . $parsed['confirmSummary'] . PHP_EOL;
    echo '  days=' . json_encode($parsed['days']) .
        ' dayCount=' . ($parsed['dayCount'] ?? 'full') .
        ' blocks=' . $parsed['blockCount'] . PHP_EOL . PHP_EOL;
}

$mt = parseScheduleCommand('3rd year regular 2026 curriculum, 3 blocks M T', 'dept-comp');
if (($mt['days'] ?? []) !== ['Monday', 'Tuesday'] || (int) $mt['blockCount'] !== 3) {
    fwrite(STDERR, 'FAIL: expected Mon/Tue + 3 blocks, got ' . json_encode($mt['days']) . PHP_EOL);
    exit(1);
}

$named = parseScheduleCommand('1st year regular 2026, 2 blocks Mon Tue', 'dept-comp');
if (($named['days'] ?? []) !== ['Monday', 'Tuesday']) {
    fwrite(STDERR, 'FAIL: Mon Tue parse' . PHP_EOL);
    exit(1);
}

$mw = parseScheduleCommand('2nd year 2026 curriculum MW', 'dept-comp');
if (($mw['days'] ?? []) !== ['Monday', 'Wednesday']) {
    fwrite(STDERR, 'FAIL: MW parse' . PHP_EOL);
    exit(1);
}

echo "PASS day-token parser smoke.\n";

$plain3rd = parseScheduleCommand('3rd year regular, 13 blocks tue wed thu', 'dept-comp');
if (($plain3rd['curriculumMajor'] ?? null) !== null) {
    fwrite(STDERR, 'FAIL: unnamed 3rd year should not parse a major token' . PHP_EOL);
    exit(1);
}
if (resolveScheduleCommandMajor((string) $plain3rd['yearLevel'], $plain3rd['curriculumMajor'] ?? null) !== 'BSIT') {
    fwrite(STDERR, 'FAIL: unnamed 3rd year should default to BSIT' . PHP_EOL);
    exit(1);
}
if ((int) $plain3rd['blockCount'] !== 13) {
    fwrite(STDERR, 'FAIL: expected 13 blocks, got ' . $plain3rd['blockCount'] . PHP_EOL);
    exit(1);
}
if (($plain3rd['days'] ?? []) !== ['Tuesday', 'Wednesday', 'Thursday']) {
    fwrite(STDERR, 'FAIL: expected Tue/Wed/Thu, got ' . json_encode($plain3rd['days']) . PHP_EOL);
    exit(1);
}

$ba3rd = parseScheduleCommand('3rd year regular, 13 blocks tue wed thu BSIT BA', 'dept-comp');
if (($ba3rd['curriculumMajor'] ?? null) !== 'BSIT-BA') {
    fwrite(STDERR, 'FAIL: BSIT BA should parse as BSIT-BA, got ' . json_encode($ba3rd['curriculumMajor']) . PHP_EOL);
    exit(1);
}

$bsit3rd = parseScheduleCommand('3rd year regular, 13 blocks tue wed thu BSIT', 'dept-comp');
if (($bsit3rd['curriculumMajor'] ?? null) !== 'BSIT') {
    fwrite(STDERR, 'FAIL: explicit BSIT should stay BSIT' . PHP_EOL);
    exit(1);
}

$firstYear = parseScheduleCommand('1st year regular, 8 blocks', 'dept-comp');
if (resolveScheduleCommandMajor((string) $firstYear['yearLevel'], $firstYear['curriculumMajor'] ?? null) !== null) {
    fwrite(STDERR, 'FAIL: unnamed 1st year should not default to a single major' . PHP_EOL);
    exit(1);
}

echo "PASS 3rd-year major selection.\n";

$fourth = parseScheduleCommand('4th year regular, 8 blocks starts 1pm', 'dept-comp');
if (($fourth['startTime'] ?? null) !== '13:00') {
    fwrite(STDERR, 'FAIL: 4th year starts 1pm should be 13:00, got ' . json_encode($fourth['startTime']) . PHP_EOL);
    exit(1);
}
if (resolveScheduleCommandMajor((string) $fourth['yearLevel'], $fourth['curriculumMajor'] ?? null) !== 'BSIT') {
    fwrite(STDERR, 'FAIL: unnamed 4th year should default to BSIT (no BA)' . PHP_EOL);
    exit(1);
}
$ba4th = parseScheduleCommand('4th year regular, 8 blocks starts 1pm BSIT BA', 'dept-comp');
if (($ba4th['curriculumMajor'] ?? null) !== 'BSIT-BA') {
    fwrite(STDERR, 'FAIL: 4th year BSIT BA should parse as BSIT-BA' . PHP_EOL);
    exit(1);
}
$up = parseScheduleCommand('4th year regular, 8 blocks 5pm up', 'dept-comp');
if (($up['startTimeMinutes'] ?? null) !== 17 * 60) {
    fwrite(STDERR, 'FAIL: 5pm up should be 17:00, got ' . json_encode($up['startTime']) . PHP_EOL);
    exit(1);
}
$from = parseScheduleCommand('4th year regular, 8 blocks from 13:00', 'dept-comp');
if (($from['startTime'] ?? null) !== '13:00') {
    fwrite(STDERR, 'FAIL: from 13:00' . PHP_EOL);
    exit(1);
}
$plainFirst = parseScheduleCommand('1st year regular, 8 blocks', 'dept-comp');
if (($plainFirst['startTime'] ?? null) !== null) {
    fwrite(STDERR, 'FAIL: unnamed start time should stay empty' . PHP_EOL);
    exit(1);
}

echo "PASS start-time parser.\n";
