<?php

declare(strict_types=1);

/**
 * Program Head approves a student for class-block assignment this term.
 * Body: { studentId, notes?, studentType? (Regular | Irregular),
 *         firstName?, lastName?, schoolId?, yearLevel? }  — details are corrected in the same save.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/Enrollment.php';
require_once dirname(__DIR__, 2) . '/includes/StudentEvaluation.php';
require_once dirname(__DIR__, 2) . '/includes/EnrollmentPermissions.php';
require_once dirname(__DIR__, 2) . '/includes/Term.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$user = requireEnrollmentActor(ENROLLMENT_PERM_EVALUATE);
$departmentId = requireEnrollmentDepartment($user['uid']);
$body = requestBody();

$studentId = trim((string) ($body['studentId'] ?? ''));
$notes = trim((string) ($body['notes'] ?? ''));
$studentType = trim((string) ($body['studentType'] ?? ''));

if ($studentId === '') {
    jsonError('studentId is required.', 422);
}

$existing = fetchStudentEvaluationRow($studentId);
if ($existing === null) {
    jsonError('Student not found.', 404);
}
if ((string) ($existing['departmentId'] ?? '') !== $departmentId) {
    jsonError('Student is outside your department.', 403);
}

$details = [];
foreach (['firstName', 'lastName', 'schoolId', 'yearLevel'] as $field) {
    if (array_key_exists($field, $body)) {
        $details[$field] = (string) $body[$field];
    }
}

// Details and approval are saved together, or not at all.
$pdo = db();
$pdo->beginTransaction();
try {
    $detailChanges = $details ? updateStudentDetailsForEvaluation($studentId, $details) : [];
    $student = evaluateStudentForEnrollment(
        $studentId,
        $user['uid'],
        ENROLLMENT_EVAL_APPROVED,
        $notes,
        $studentType !== '' ? $studentType : null
    );
    $pdo->commit();
} catch (DomainException $e) {
    $pdo->rollBack();
    jsonError($e->getMessage(), 422);
} catch (InvalidArgumentException $e) {
    $pdo->rollBack();
    jsonError($e->getMessage(), 422);
} catch (Throwable $e) {
    $pdo->rollBack();
    jsonError($e instanceof RuntimeException ? $e->getMessage() : 'Approval failed.', 500);
}

$term = currentTermWindow();
logAudit(
    $user['uid'],
    'UPDATE',
    'student_evaluation',
    sprintf(
        'Approved %s (%s, %s) for %s enrollment.%s',
        $student['fullName'],
        $student['yearLevel'] !== '' ? $student['yearLevel'] : 'year unset',
        $student['studentType'] !== '' ? $student['studentType'] : 'Regular',
        $term['label'],
        $detailChanges ? ' Corrected: ' . implode('; ', $detailChanges) . '.' : ''
    ),
    $studentId
);

jsonSuccess([
    'student' => $student,
    'term' => $term,
]);
