<?php

declare(strict_types=1);

/**
 * Wipe existing students, then seed 2000 unique CICT students.
 *
 * Year split: 1000 / 500 / 350 / 150
 * At least 10 Irregular students per year.
 * First + last names are unique (no duplicate full names, including staff).
 *
 * Password for all: Password123!
 * Usage: php database/seed_students_2000.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$departmentId = 'dept-cict';
$dept = $pdo->prepare('SELECT uid FROM department WHERE uid = ? OR name = ? LIMIT 1');
$dept->execute([$departmentId, 'CICT']);
$found = $dept->fetchColumn();
if (!$found) {
    fwrite(STDERR, "CICT department not found. Run seed.sql first.\n");
    exit(1);
}
$departmentId = (string) $found;

$passwordHash = '$2y$12$EuTcOG/HaILb.m3MOInBMehesZPzyiIaDR8MxH7kvfuv01IKf7uh.';

$firstNames = [
    'Andres', 'Antonio', 'Carlos', 'Eduardo', 'Emilio', 'Fernando', 'Francisco', 'Gabriel',
    'Ignacio', 'Jose', 'Juan', 'Luis', 'Manuel', 'Mario', 'Miguel', 'Pablo', 'Pedro',
    'Rafael', 'Ramon', 'Ricardo', 'Roberto', 'Rodrigo', 'Salvador', 'Sergio', 'Vicente',
    'Angelo', 'Paolo', 'Marco', 'Nico', 'Enzo', 'Carlo', 'Christian', 'Patrick',
    'Andrei', 'Jerome', 'Kenneth', 'Lance', 'Nathaniel', 'Owen', 'Raphael',
    'Maria', 'Ana', 'Rosa', 'Carmen', 'Teresa', 'Isabel', 'Lucia', 'Sofia',
    'Andrea', 'Bianca', 'Camille', 'Danielle', 'Erika', 'Fatima', 'Isabelle',
    'Jasmine', 'Katrina', 'Lourdes', 'Maricel', 'Nicole', 'Patricia', 'Queenie',
    'Regina', 'Samantha', 'Trisha', 'Ysabel', 'Angelica', 'Bernadette', 'Clarissa',
    'Denise', 'Eloisa', 'Francesca', 'Gabriela', 'Helena', 'Janine', 'Kristine',
    'Aaron', 'Adam', 'Andrew', 'Benjamin', 'Brandon', 'Caleb', 'Daniel', 'David',
    'Ethan', 'Evan', 'Hunter', 'Jacob', 'Jason', 'Jeremy', 'Jonathan', 'Joseph',
    'Matthew', 'Michael', 'Nathan', 'Nicholas', 'Noah', 'Samuel', 'Tyler', 'William',
    'Zachary', 'Abigail', 'Amanda', 'Amy', 'Ashley', 'Chloe', 'Emily', 'Emma',
    'Jessica', 'Jennifer', 'Lauren', 'Lily', 'Madison', 'Megan', 'Natalie', 'Olivia',
    'Rachel', 'Sarah', 'Sophia', 'Stephanie', 'Victoria', 'Allison', 'Brooke', 'Claire',
    'Hailey', 'Isabella', 'Kayla', 'Liam', 'Mason', 'Elijah', 'Ava', 'Mia',
    'Charlotte', 'Amelia', 'Harper', 'Evelyn', 'Ella', 'Avery', 'Scarlett', 'Grace',
];

$lastNames = [
    'Santos', 'Reyes', 'Cruz', 'Bautista', 'Garcia', 'Mendoza', 'Torres', 'Flores',
    'Ramos', 'Lopez', 'Gonzales', 'Rivera', 'Aquino', 'Diaz', 'Castillo', 'Fernandez',
    'Morales', 'Navarro', 'Perez', 'Salazar', 'Domingo', 'Villanueva', 'Castro',
    'Jimenez', 'Pascual', 'Del Rosario', 'Aguilar', 'Lim', 'Tan', 'Sy', 'Ong',
    'Chua', 'Manalo', 'David', 'Soriano', 'Santiago', 'Tolentino', 'Alcantara',
    'Hernandez', 'Macaraeg', 'Buenaventura', 'Concepcion', 'Enriquez', 'Galang',
    'Ignacio', 'Lacson', 'Magno', 'Natividad', 'Ocampo', 'Ponce', 'Dela Cruz',
    'De Leon', 'Mercado', 'Villar', 'Espiritu', 'Francisco', 'Gutierrez', 'Javier',
    'Velasco', 'Romero', 'Ortega', 'Padilla', 'Quinto', 'Rosales', 'Sison',
    'Tiongson', 'Umali', 'Valdez', 'Yap', 'Abad', 'Bernardo', 'Corpuz', 'Dizon',
    'Evangelista', 'Fajardo', 'Gomez', 'Herrera', 'Ibarra', 'Jacinto', 'Kintanar',
    'Smith', 'Johnson', 'Williams', 'Brown', 'Jones', 'Miller', 'Davis', 'Wilson',
    'Anderson', 'Thomas', 'Moore', 'Jackson', 'Martin', 'Lee', 'Thompson', 'White',
    'Harris', 'Clark', 'Lewis', 'Robinson', 'Walker', 'Young', 'Allen', 'King',
    'Wright', 'Scott', 'Green', 'Baker', 'Adams', 'Nelson', 'Hill', 'Campbell',
    'Mitchell', 'Roberts', 'Carter', 'Phillips', 'Evans', 'Turner', 'Parker',
    'Collins', 'Edwards', 'Stewart', 'Morris', 'Rogers', 'Reed', 'Cook', 'Morgan',
    'Bell', 'Murphy', 'Bailey', 'Cooper', 'Richardson', 'Cox', 'Howard', 'Ward',
    'Peterson', 'Gray', 'Ramirez', 'Watson', 'Brooks', 'Kelly', 'Sanders', 'Price',
    'Bennett', 'Wood', 'Barnes', 'Ross', 'Henderson', 'Coleman', 'Jenkins', 'Perry',
];

$plan = [
    '1st Year' => ['total' => 1000, 'irregular' => 20],
    '2nd Year' => ['total' => 500, 'irregular' => 15],
    '3rd Year' => ['total' => 350, 'irregular' => 12],
    '4th Year' => ['total' => 150, 'irregular' => 10],
];

$target = 0;
foreach ($plan as $cfg) {
    $target += $cfg['total'];
}

$reservedNames = [];
$staffStmt = $pdo->query(
    "SELECT firstName, lastName FROM `user` WHERE role <> 'Student'"
);
foreach ($staffStmt->fetchAll() as $row) {
    $key = strtolower(trim((string) $row['firstName']) . ' ' . trim((string) $row['lastName']));
    if ($key !== ' ') {
        $reservedNames[$key] = true;
    }
}

$pairs = [];
foreach ($firstNames as $first) {
    foreach ($lastNames as $last) {
        $key = strtolower($first . ' ' . $last);
        if (isset($reservedNames[$key])) {
            continue;
        }
        $pairs[] = [$first, $last];
    }
}

mt_srand(20260830);
for ($i = count($pairs) - 1; $i > 0; $i--) {
    $j = mt_rand(0, $i);
    $tmp = $pairs[$i];
    $pairs[$i] = $pairs[$j];
    $pairs[$j] = $tmp;
}

if (count($pairs) < $target) {
    fwrite(STDERR, 'Not enough unique name pairs after excluding staff names.' . PHP_EOL);
    exit(1);
}
$pairs = array_slice($pairs, 0, $target);

$slots = [];
foreach ($plan as $yearLevel => $cfg) {
    for ($i = 0; $i < $cfg['total']; $i++) {
        $slots[] = [
            'yearLevel' => $yearLevel,
            'studentType' => 'Regular',
            'admissionType' => 'New',
        ];
    }
}

$offset = 0;
foreach ($plan as $yearLevel => $cfg) {
    $indices = range($offset, $offset + $cfg['total'] - 1);
    for ($i = count($indices) - 1; $i > 0; $i--) {
        $j = mt_rand(0, $i);
        $tmp = $indices[$i];
        $indices[$i] = $indices[$j];
        $indices[$j] = $tmp;
    }
    for ($i = 0; $i < $cfg['irregular']; $i++) {
        $idx = $indices[$i];
        $slots[$idx]['studentType'] = 'Irregular';
        $slots[$idx]['admissionType'] = $i % 3 === 0 ? 'Transferee' : ($i % 3 === 1 ? 'Shifter' : 'New');
    }
    $offset += $cfg['total'];
}

$beforeStudents = (int) $pdo->query("SELECT COUNT(*) FROM `user` WHERE role = 'Student'")->fetchColumn();
echo "Existing students: {$beforeStudents}\n";
echo "Wiping student records...\n";

$pdo->beginTransaction();
try {
    $pdo->exec(
        "DELETE e FROM enrollment e
         INNER JOIN `user` u ON u.uid = e.studentId
         WHERE u.role = 'Student'"
    );
    $pdo->exec(
        "DELETE m FROM classBlockMember m
         INNER JOIN `user` u ON u.uid = m.studentId
         WHERE u.role = 'Student'"
    );
    $pdo->exec(
        "DELETE b FROM `block` b
         INNER JOIN `user` u ON u.uid = b.studentId
         WHERE u.role = 'Student'"
    );
    $pdo->exec(
        "DELETE a FROM auditLog a
         INNER JOIN `user` u ON u.uid = a.userId
         WHERE u.role = 'Student'"
    );
    $pdo->exec(
        "DELETE a FROM auditLog a
         INNER JOIN `user` u ON u.uid = a.relatedRecordId
         WHERE u.role = 'Student'"
    );

    $customBlocks = $pdo->query(
        "SELECT uid FROM classBlock
         WHERE name LIKE 'Custom — %' OR name LIKE 'Custom - %'"
    )->fetchAll(PDO::FETCH_COLUMN);
    if ($customBlocks) {
        $in = implode(',', array_map(static fn ($id) => $pdo->quote((string) $id), $customBlocks));
        $pdo->exec("DELETE FROM classBlockMember WHERE classBlockId IN ({$in})");
        $pdo->exec("UPDATE schedule SET classBlockId = NULL WHERE classBlockId IN ({$in})");
        $pdo->exec("DELETE FROM classBlock WHERE uid IN ({$in})");
    }

    $pdo->exec(
        "DELETE du FROM departmentUser du
         INNER JOIN `user` u ON u.uid = du.userId
         WHERE u.role = 'Student'"
    );
    $pdo->exec('DELETE FROM student');
    $pdo->exec("DELETE FROM `user` WHERE role = 'Student'");

    $insertUser = $pdo->prepare(
        "INSERT INTO `user`
            (uid, firstName, lastName, email, schoolId, role, phoneNumber, status, passwordHash, createdAt)
         VALUES
            (:uid, :firstName, :lastName, :email, :schoolId, 'Student', NULL, 'Active', :passwordHash, NOW())"
    );
    $insertDept = $pdo->prepare(
        'INSERT INTO departmentUser (userId, departmentId, createdAt)
         VALUES (:uid, :departmentId, NOW())'
    );
    $insertStudent = $pdo->prepare(
        "INSERT INTO student (userId, yearLevel, studentType, admissionType, enrollmentEvalStatus, createdAt)
         VALUES (:uid, :yearLevel, :studentType, :admissionType, 'Pending', NOW())"
    );

    echo "Seeding {$target} unique students...\n";
    $year = (int) date('Y');
    for ($i = 0; $i < $target; $i++) {
        $n = str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT);
        $uid = 'user-cict-stu-' . $n;
        $email = sprintf('student.cict.%s@scheduleguard.test', $n);
        $schoolId = sprintf('%d-S%s', $year, $n);
        [$firstName, $lastName] = $pairs[$i];
        $slot = $slots[$i];

        $insertUser->execute([
            ':uid' => $uid,
            ':firstName' => $firstName,
            ':lastName' => $lastName,
            ':email' => $email,
            ':schoolId' => $schoolId,
            ':passwordHash' => $passwordHash,
        ]);
        $insertDept->execute([
            ':uid' => $uid,
            ':departmentId' => $departmentId,
        ]);
        $insertStudent->execute([
            ':uid' => $uid,
            ':yearLevel' => $slot['yearLevel'],
            ':studentType' => $slot['studentType'],
            ':admissionType' => $slot['admissionType'],
        ]);

        if (($i + 1) % 250 === 0) {
            echo '  ' . ($i + 1) . " created...\n";
        }
    }

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$total = (int) $pdo->query("SELECT COUNT(*) FROM `user` WHERE role = 'Student'")->fetchColumn();
$dupNames = (int) $pdo->query(
    "SELECT COUNT(*) FROM (
        SELECT 1
        FROM `user`
        WHERE role = 'Student'
        GROUP BY LOWER(firstName), LOWER(lastName)
        HAVING COUNT(*) > 1
     ) d"
)->fetchColumn();

echo "Total students now: {$total}\n";
echo "Duplicate full names: {$dupNames}\n";
echo "By year / type:\n";
$rows = $pdo->query(
    "SELECT yearLevel, studentType, COUNT(*) AS c
     FROM student
     GROUP BY yearLevel, studentType
     ORDER BY yearLevel, studentType"
)->fetchAll();
foreach ($rows as $row) {
    echo "  {$row['yearLevel']} {$row['studentType']}: {$row['c']}\n";
}
echo "Done. Password for all: Password123!\n";
