<?php
/* POST /api/student.php — create one student account */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/sections.php';
requirePermission('upload_class_list');
requireMethod('POST');

$in = input();
required($in, ['student_id', 'name', 'email']);

$sectionId = (int) ($in['section_id'] ?? 0);
$subjectName = trim((string) ($in['subject_name'] ?? ''));
$sectionCode = trim((string) ($in['section_code'] ?? ''));
$hasTypedSection = $subjectName !== '' || $sectionCode !== '';
$studentId = trim((string) $in['student_id']);
$name = trim((string) $in['name']);
$email = trim((string) $in['email']);
$characterCount = static function (string $value): int {
    $count = preg_match_all('/./us', $value);
    return $count === false ? strlen($value) : $count;
};

if ($sectionId > 0 && $hasTypedSection) {
    jsonResponse(['ok'=>false, 'msg'=>'Choose an existing section or enter a subject and section letter, not both.'], 422);
}
if ($hasTypedSection) {
    try {
        $sectionId = resolveAdviserSection($pdo, (int) $_SESSION['user_id'], $subjectName, $sectionCode);
    } catch (InvalidArgumentException | RuntimeException $e) {
        jsonResponse(['ok'=>false, 'msg'=>$e->getMessage()], 422);
    } catch (Throwable $e) {
        jsonResponse(['ok'=>false, 'msg'=>'Could not create or find that section.'], 500);
    }
}
if ($sectionId <= 0) jsonResponse(['ok'=>false, 'msg'=>'Choose an existing section or enter a subject and section letter.'], 422);
if ($characterCount($studentId) > 20) jsonResponse(['ok'=>false, 'msg'=>'Student ID must be 20 characters or fewer.'], 422);
if ($characterCount($name) > 120) jsonResponse(['ok'=>false, 'msg'=>'Student name must be 120 characters or fewer.'], 422);
if ($characterCount($email) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonResponse(['ok'=>false, 'msg'=>'Enter a valid email address of 120 characters or fewer.'], 422);
}

// Program heads can manage all sections. Class advisers can only add students
// to sections assigned to their adviser ID.
$sectionSql = 'SELECT 1 FROM section WHERE sec_id = ?';
$sectionParams = [$sectionId];
if (!can('grant_program_head')) {
    $sectionSql .= ' AND CA_id_no = ?';
    $sectionParams[] = $_SESSION['id_no'] ?? '';
}
$section = $pdo->prepare($sectionSql);
$section->execute($sectionParams);
if (!$section->fetchColumn()) {
    jsonResponse(['ok'=>false, 'msg'=>'You are not assigned to that section.'], 403);
}

// Match the established class-list rule: student number is a temporary
// password and the user must change it at first sign-in.
$temporaryPassword = $studentId;
try {
    $pdo->beginTransaction();
    $createUser = $pdo->prepare(
        "INSERT INTO app_user (email, user_role, password, must_change_pw)
         VALUES (?, 'student', ?, TRUE) RETURNING user_id"
    );
    $createUser->execute([$email, password_hash($temporaryPassword, PASSWORD_DEFAULT)]);
    $userId = (int) $createUser->fetchColumn();
    $pdo->prepare(
        'INSERT INTO student (stud_id_no, name, sec_id, user_id) VALUES (?,?,?,?)'
    )->execute([$studentId, $name, $sectionId, $userId]);
    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    jsonResponse(['ok'=>false, 'msg'=>'That email or student ID is already in use.'], 409);
}

logActivity($pdo, 'create_student', 'user', $userId, 'section=' . $sectionId);
$emailSent = notifyUser(
    $pdo,
    $userId,
    'Your SRAMS student account is ready',
    "Hello {$name},\n\n"
    . "A student account has been created for you.\n"
    . "Sign-in email: {$email}\n"
    . "Temporary password: {$temporaryPassword}\n\n"
    . "Please sign in using the SRAMS site provided by your institution and change this temporary password immediately."
);

jsonResponse([
    'ok' => true,
    'emailSent' => $emailSent,
    'msg' => $emailSent
        ? 'Student account created and sign-in details emailed.'
        : 'Student account created, but email could not be sent. The temporary password is shown once below.',
    'temp_password' => $emailSent ? null : $temporaryPassword,
]);
