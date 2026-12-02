<?php

declare(strict_types=1);

require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/helpers.php';

const ENROLLMENT_PERM_ADD_STUDENT = 'addStudent';
const ENROLLMENT_PERM_EVALUATE = 'evaluate';
const ENROLLMENT_PERM_ASSIGN_BLOCK = 'assignBlock';
const ENROLLMENT_PERM_ASSIGN_IRREGULAR = 'assignIrregular';

const STUDENT_ADMISSION_TYPES = ['New', 'Transferee', 'Shifter'];

/**
 * @return array{
 *   evaluatorCanAddStudent:bool,
 *   evaluatorCanEvaluate:bool,
 *   evaluatorCanAssignBlock:bool,
 *   evaluatorCanAssignIrregular:bool
 * }
 */
function fetchFacultyEvaluatorFlags(string $userId): array
{
    $stmt = db()->prepare(
        'SELECT evaluatorCanAddStudent, evaluatorCanEvaluate, evaluatorCanAssignBlock,
                evaluatorCanAssignIrregular
         FROM faculty WHERE userId = :uid LIMIT 1'
    );
    $stmt->execute([':uid' => $userId]);
    $row = $stmt->fetch();
    if (!$row) {
        return [
            'evaluatorCanAddStudent' => false,
            'evaluatorCanEvaluate' => false,
            'evaluatorCanAssignBlock' => false,
            'evaluatorCanAssignIrregular' => false,
        ];
    }

    return [
        'evaluatorCanAddStudent' => !empty($row['evaluatorCanAddStudent']),
        'evaluatorCanEvaluate' => !empty($row['evaluatorCanEvaluate']),
        'evaluatorCanAssignBlock' => !empty($row['evaluatorCanAssignBlock']),
        'evaluatorCanAssignIrregular' => !empty($row['evaluatorCanAssignIrregular']),
    ];
}

function userCanEnrollmentAction(array $user, string $permission): bool
{
    $role = (string) ($user['role'] ?? '');
    if (in_array($role, ['ProgramHead', 'Dean'], true)) {
        return true;
    }
    if ($role !== 'Faculty') {
        return false;
    }

    $flags = fetchFacultyEvaluatorFlags((string) ($user['uid'] ?? ''));
    return match ($permission) {
        ENROLLMENT_PERM_ADD_STUDENT => $flags['evaluatorCanAddStudent'],
        ENROLLMENT_PERM_EVALUATE => $flags['evaluatorCanEvaluate'],
        ENROLLMENT_PERM_ASSIGN_BLOCK => $flags['evaluatorCanAssignBlock'],
        ENROLLMENT_PERM_ASSIGN_IRREGULAR => $flags['evaluatorCanAssignIrregular'],
        default => false,
    };
}

function fullEvaluatorFlags(): array
{
    return [
        'evaluatorCanAddStudent' => true,
        'evaluatorCanEvaluate' => true,
        'evaluatorCanAssignBlock' => true,
        'evaluatorCanAssignIrregular' => true,
    ];
}

function emptyEvaluatorFlags(): array
{
    return [
        'evaluatorCanAddStudent' => false,
        'evaluatorCanEvaluate' => false,
        'evaluatorCanAssignBlock' => false,
        'evaluatorCanAssignIrregular' => false,
    ];
}

/**
 * @return array<string,mixed>
 */
function enrollmentActorProfile(array $user): array
{
    $profile = publicUser($user);
    $profile['departmentId'] = userDepartmentId((string) ($user['uid'] ?? ''));
    if (($user['role'] ?? '') === 'Faculty') {
        $profile['evaluator'] = fetchFacultyEvaluatorFlags((string) $user['uid']);
    } elseif (in_array((string) ($user['role'] ?? ''), ['ProgramHead', 'Dean'], true)) {
        $profile['evaluator'] = fullEvaluatorFlags();
    } else {
        $profile['evaluator'] = emptyEvaluatorFlags();
    }

    return $profile;
}

function requireEnrollmentDepartment(string $userId): string
{
    $departmentId = userDepartmentId($userId);
    if ($departmentId === null || $departmentId === '') {
        jsonError('Account has no assigned department.', 403);
    }

    return $departmentId;
}

/**
 * Program Head, Dean, or faculty with the matching evaluator permission.
 *
 * @return array<string,mixed>
 */
function requireEnrollmentActor(string $permission): array
{
    $user = authenticate();
    if (($user['status'] ?? '') !== 'Active') {
        jsonError('Account is not active.', 403);
    }
    if (!userCanEnrollmentAction($user, $permission)) {
        jsonError('Forbidden: enrollment evaluator permission required.', 403, [
            'requiredPermission' => $permission,
            'currentRole' => $user['role'] ?? '',
        ]);
    }

    return $user;
}

/**
 * Dean may view any department; Program Head / Faculty must match block department.
 *
 * @param array<string,mixed> $user
 */
function assertEnrollmentBlockDepartment(array $user, string $blockDepartmentId): void
{
    if (($user['role'] ?? '') === 'Dean') {
        return;
    }
    $departmentId = requireEnrollmentDepartment((string) $user['uid']);
    if ($blockDepartmentId !== $departmentId) {
        jsonError('Class block is outside your department.', 403);
    }
}

function isDepartmentEnrollmentActor(array $user): bool
{
    return in_array((string) ($user['role'] ?? ''), ['ProgramHead', 'Faculty'], true);
}

function normalizeStudentAdmissionType(?string $raw): string
{
    $value = trim((string) ($raw ?? ''));
    if ($value === '') {
        return 'New';
    }
    foreach (STUDENT_ADMISSION_TYPES as $type) {
        if (strcasecmp($value, $type) === 0) {
            return $type;
        }
    }
    throw new InvalidArgumentException(
        'admissionType must be New, Transferee, or Shifter.'
    );
}

/**
 * @param array<string,mixed> $flags
 * @return array<string,bool>
 */
function normalizeFacultyEvaluatorFlags(array $flags): array
{
    return [
        'evaluatorCanAddStudent' => !empty($flags['evaluatorCanAddStudent']),
        'evaluatorCanEvaluate' => !empty($flags['evaluatorCanEvaluate']),
        'evaluatorCanAssignBlock' => !empty($flags['evaluatorCanAssignBlock']),
        'evaluatorCanAssignIrregular' => !empty($flags['evaluatorCanAssignIrregular']),
    ];
}

function updateFacultyEvaluatorFlags(string $facultyUserId, array $flags): void
{
    $normalized = normalizeFacultyEvaluatorFlags($flags);
    $stmt = db()->prepare(
        'UPDATE faculty
         SET evaluatorCanAddStudent = :addStudent,
             evaluatorCanEvaluate = :evaluate,
             evaluatorCanAssignBlock = :assignBlock,
             evaluatorCanAssignIrregular = :assignIrregular
         WHERE userId = :uid'
    );
    $stmt->execute([
        ':addStudent' => $normalized['evaluatorCanAddStudent'] ? 1 : 0,
        ':evaluate' => $normalized['evaluatorCanEvaluate'] ? 1 : 0,
        ':assignBlock' => $normalized['evaluatorCanAssignBlock'] ? 1 : 0,
        ':assignIrregular' => $normalized['evaluatorCanAssignIrregular'] ? 1 : 0,
        ':uid' => $facultyUserId,
    ]);
}
