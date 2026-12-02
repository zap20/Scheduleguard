<?php

declare(strict_types=1);

/**
 * Seed BSIT and BSIT-BA curriculum subjects for CICT.
 *
 *   php database/seed_bsit_curricula.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/Subject.php';
require_once dirname(__DIR__) . '/includes/Curriculum.php';

const DEPT_CICT = 'dept-cict';
const CURRICULUM_YEAR = 2026;

/** @return list<array{code:string,title:string,yearLevel:string,semester:string,units:float,lectureHours:float,labHours:float}> */
function sharedLowerYears(): array
{
    return [
        // 1st Year — 1st Semester
        ['code' => 'GE 114', 'title' => 'Understanding the Self', 'yearLevel' => '1st Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'GE 115', 'title' => 'Mathematics in the Modern World', 'yearLevel' => '1st Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'GE 3', 'title' => 'Purposive Communication', 'yearLevel' => '1st Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 121', 'title' => 'Introduction to Computing', 'yearLevel' => '1st Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 122', 'title' => 'Computer Programming 1', 'yearLevel' => '1st Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'PE 111', 'title' => 'Physical Fitness, Gymnastics and Aerobics', 'yearLevel' => '1st Year', 'semester' => '1st Semester', 'units' => 2, 'lectureHours' => 2, 'labHours' => 0],
        ['code' => 'NSTP 111', 'title' => 'National Service Training Program 1', 'yearLevel' => '1st Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        // 1st Year — 2nd Semester
        ['code' => 'GE 4', 'title' => 'Art Appreciation', 'yearLevel' => '1st Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'GE 5', 'title' => 'Science, Technology and Society', 'yearLevel' => '1st Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'GE 6', 'title' => 'Ethics', 'yearLevel' => '1st Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 103', 'title' => 'Computer Programming 2', 'yearLevel' => '1st Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 104', 'title' => 'Discrete Mathematics', 'yearLevel' => '1st Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'PE 2', 'title' => 'Rhythmic Activities', 'yearLevel' => '1st Year', 'semester' => '2nd Semester', 'units' => 2, 'lectureHours' => 2, 'labHours' => 0],
        ['code' => 'NSTP 2', 'title' => 'National Service Training Program 2', 'yearLevel' => '1st Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        // 2nd Year — 1st Semester
        ['code' => 'GE 119', 'title' => 'Readings in Philippine History', 'yearLevel' => '2nd Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT ELEC3', 'title' => 'The Contemporary World', 'yearLevel' => '2nd Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 221', 'title' => 'Data Structures and Algorithms', 'yearLevel' => '2nd Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 224', 'title' => 'Object-Oriented Programming', 'yearLevel' => '2nd Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 225', 'title' => 'Fundamentals of Database Systems', 'yearLevel' => '2nd Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT ELEC2', 'title' => 'Computer Organization and Architecture', 'yearLevel' => '2nd Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'PE 211', 'title' => 'Individual/Dual Sports', 'yearLevel' => '2nd Year', 'semester' => '1st Semester', 'units' => 2, 'lectureHours' => 2, 'labHours' => 0],
        // 2nd Year — 2nd Semester
        ['code' => 'GE 9', 'title' => 'Life and Works of Rizal', 'yearLevel' => '2nd Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 205', 'title' => 'Information Management', 'yearLevel' => '2nd Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 206', 'title' => 'Data Communications and Networking 1', 'yearLevel' => '2nd Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 207', 'title' => 'Human-Computer Interaction', 'yearLevel' => '2nd Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 208', 'title' => 'Web Systems and Technologies 1', 'yearLevel' => '2nd Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'PE 4', 'title' => 'Team Sports', 'yearLevel' => '2nd Year', 'semester' => '2nd Semester', 'units' => 2, 'lectureHours' => 2, 'labHours' => 0],
    ];
}

/** @return list<array{code:string,title:string,yearLevel:string,semester:string,units:float,lectureHours:float,labHours:float}> */
function bsitUpperYears(): array
{
    return [
        ['code' => 'IT 321', 'title' => 'Systems Analysis and Design', 'yearLevel' => '3rd Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 322', 'title' => 'Data Communications and Networking 2', 'yearLevel' => '3rd Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 323', 'title' => 'Application Development and Emerging Technologies', 'yearLevel' => '3rd Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 227', 'title' => 'Platform Technologies (Operating Systems)', 'yearLevel' => '3rd Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 306', 'title' => 'Information Assurance and Security 1', 'yearLevel' => '3rd Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 307', 'title' => 'Systems Integration and Architecture 1', 'yearLevel' => '3rd Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 308', 'title' => 'Social and Professional Issues', 'yearLevel' => '3rd Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 309', 'title' => 'Methods of Research', 'yearLevel' => '3rd Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 400', 'title' => 'Capstone Project 1 (Proposal/Design)', 'yearLevel' => '4th Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 421', 'title' => 'Systems Integration and Architecture 2', 'yearLevel' => '4th Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'GE 116', 'title' => 'Environmental Science / Gender and Society', 'yearLevel' => '4th Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'ITST 122', 'title' => 'Business Intelligence and Data Visualization', 'yearLevel' => '4th Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 411', 'title' => 'Practicum (On-the-Job Training, 400–500 hrs)', 'yearLevel' => '4th Year', 'semester' => '1st Semester', 'units' => 6, 'lectureHours' => 6, 'labHours' => 0],
        ['code' => 'IT 404', 'title' => 'Capstone Project 2 (Implementation and Defense)', 'yearLevel' => '4th Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'BA 305', 'title' => 'Predictive Analytics and Modeling', 'yearLevel' => '4th Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'BA 306', 'title' => 'Enterprise Resource Planning (ERP) Systems', 'yearLevel' => '4th Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'GE 11', 'title' => 'Free Elective', 'yearLevel' => '4th Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
    ];
}

/** @return list<array{code:string,title:string,yearLevel:string,semester:string,units:float,lectureHours:float,labHours:float}> */
function bsitBaTrackSubjects(): array
{
    return [
        ['code' => 'ITST 111', 'title' => 'Fundamentals of Business Analytics', 'yearLevel' => '3rd Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'BA 302', 'title' => 'Statistical Analysis for Business', 'yearLevel' => '3rd Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'BA 303', 'title' => 'Data Warehousing and Data Mining', 'yearLevel' => '3rd Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
    ];
}

/** @return list<array{code:string,title:string,yearLevel:string,semester:string,units:float,lectureHours:float,labHours:float}> */
function bsitBaFourthYearVariant(): array
{
    return [
        ['code' => 'IT 400', 'title' => 'Capstone Project 1 (Proposal/Design)', 'yearLevel' => '4th Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 421', 'title' => 'Systems Integration and Architecture 2', 'yearLevel' => '4th Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'GE 116', 'title' => 'Environmental Science / Gender and Society', 'yearLevel' => '4th Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'ITST 122', 'title' => 'Business Intelligence and Data Visualization', 'yearLevel' => '4th Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 324', 'title' => 'Predictive Analytics and Modeling', 'yearLevel' => '4th Year', 'semester' => '1st Semester', 'units' => 3, 'lectureHours' => 2, 'labHours' => 3],
        ['code' => 'IT 404', 'title' => 'Capstone Project 2 (Implementation and Defense)', 'yearLevel' => '4th Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'BA 306', 'title' => 'Enterprise Resource Planning (ERP) Systems', 'yearLevel' => '4th Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'GE 11', 'title' => 'Free Elective', 'yearLevel' => '4th Year', 'semester' => '2nd Semester', 'units' => 3, 'lectureHours' => 3, 'labHours' => 0],
        ['code' => 'IT 311', 'title' => 'Practicum (On-the-Job Training, 400–500 hrs)', 'yearLevel' => '4th Year', 'semester' => '2nd Semester', 'units' => 6, 'lectureHours' => 6, 'labHours' => 0],
    ];
}

function findOrCreateCurriculum(string $majorName, bool $setActive): array
{
    $stmt = db()->prepare(
        'SELECT uid FROM curriculum
         WHERE departmentId = :departmentId AND majorName = :majorName AND curriculumYear = :curriculumYear
         LIMIT 1'
    );
    $stmt->execute([
        ':departmentId' => DEPT_CICT,
        ':majorName' => $majorName,
        ':curriculumYear' => CURRICULUM_YEAR,
    ]);
    $uid = $stmt->fetchColumn();
    if ($uid) {
        $curriculum = fetchCurriculumById((string) $uid);
        if ($curriculum === null) {
            throw new RuntimeException('Failed to load curriculum ' . $majorName);
        }
        if ($setActive) {
            $curriculum = activateCurriculumRecord((string) $uid, DEPT_CICT);
        }
        echo "Curriculum {$majorName} " . CURRICULUM_YEAR . " already exists ({$uid}).\n";
        return $curriculum;
    }

    $curriculum = createCurriculumRecord([
        'departmentId' => DEPT_CICT,
        'majorName' => $majorName,
        'curriculumYear' => CURRICULUM_YEAR,
        'setActive' => $setActive,
    ]);
    echo "Created curriculum {$majorName} " . CURRICULUM_YEAR . " ({$curriculum['uid']}).\n";
    return $curriculum;
}

/**
 * @param list<array<string,mixed>> $subjects
 */
function seedSubjectsForCurriculum(array $curriculum, array $subjects): void
{
    $curriculumId = (string) $curriculum['uid'];
    $created = 0;
    $updated = 0;
    $skipped = 0;

    foreach ($subjects as $row) {
        $code = (string) $row['code'];
        $stmt = db()->prepare(
            'SELECT uid FROM subject
             WHERE curriculumId = :curriculumId AND UPPER(code) = :code
             LIMIT 1'
        );
        $stmt->execute([
            ':curriculumId' => $curriculumId,
            ':code' => strtoupper($code),
        ]);
        $existingUid = $stmt->fetchColumn();

        $payload = [
            'departmentId' => DEPT_CICT,
            'curriculumId' => $curriculumId,
            'curriculumYear' => CURRICULUM_YEAR,
            'code' => $code,
            'title' => (string) $row['title'],
            'yearLevel' => (string) $row['yearLevel'],
            'semester' => (string) $row['semester'],
            'units' => (float) $row['units'],
            'lectureHours' => (float) $row['lectureHours'],
            'labHours' => (float) $row['labHours'],
            'subjectType' => 'MAJOR',
        ];

        try {
            if ($existingUid) {
                $payload['subjectId'] = (string) $existingUid;
                updateSubject((string) $existingUid, $payload);
                $updated++;
            } else {
                createSubject($payload);
                $created++;
            }
        } catch (Throwable $e) {
            echo "  ! {$code}: {$e->getMessage()}\n";
            $skipped++;
        }
    }

    echo "  Subjects: {$created} created, {$updated} updated, {$skipped} failed.\n";
}

if (!curriculumTableExists()) {
    fwrite(STDERR, "Run php database/migrate_curriculum_tracks.php first.\n");
    exit(1);
}

$dept = db()->prepare('SELECT uid FROM department WHERE uid = :uid LIMIT 1');
$dept->execute([':uid' => DEPT_CICT]);
if (!$dept->fetchColumn()) {
    fwrite(STDERR, "Department " . DEPT_CICT . " not found.\n");
    exit(1);
}

echo "Seeding BSIT and BSIT-BA curricula for CICT (" . CURRICULUM_YEAR . ")…\n\n";

$shared = sharedLowerYears();
$bsitThird = array_values(array_filter(bsitUpperYears(), static function (array $row): bool {
    return ($row['yearLevel'] ?? '') === '3rd Year';
}));
$bsitFourth = array_values(array_filter(bsitUpperYears(), static function (array $row): bool {
    return ($row['yearLevel'] ?? '') === '4th Year';
}));

$bsitSubjects = array_merge($shared, $bsitThird, $bsitFourth);

$bsitBaThird = array_merge(
    array_values(array_filter(bsitUpperYears(), static fn (array $row): bool => ($row['yearLevel'] ?? '') === '3rd Year')),
    bsitBaTrackSubjects()
);
$bsitBaSubjects = array_merge($shared, $bsitBaThird, bsitBaFourthYearVariant());

$bsit = findOrCreateCurriculum('BSIT', true);
seedSubjectsForCurriculum($bsit, $bsitSubjects);

echo "\n";

$bsitBa = findOrCreateCurriculum('BSIT-BA', true);
seedSubjectsForCurriculum($bsitBa, $bsitBaSubjects);

echo "\nDone.\n";
echo 'BSIT subjects: ' . count($bsitSubjects) . PHP_EOL;
echo 'BSIT-BA subjects: ' . count($bsitBaSubjects) . PHP_EOL;
