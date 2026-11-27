<?php
/* POST /api/class_list.php (multipart): csv plus sec_id or subject_name/section_code
   CSV/Excel columns: stud_id_no, name, email                  */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/sections.php';
requirePermission('upload_class_list');
requireMethod('POST');

if (!isset($_FILES['csv']) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK) {
    jsonResponse(['ok'=>false,'msg'=>'Attach an Excel/CSV class list file'], 422);
}
$secId = (int) ($_POST['sec_id'] ?? 0);
$subjectName = trim((string) ($_POST['subject_name'] ?? ''));
$sectionCode = trim((string) ($_POST['section_code'] ?? ''));
$hasTypedSection = $subjectName !== '' || $sectionCode !== '';
if ($secId > 0 && $hasTypedSection) {
    jsonResponse(['ok'=>false,'msg'=>'Choose an existing section or enter a subject and section letter, not both.'], 422);
}
if ($hasTypedSection) {
    try {
        $secId = resolveAdviserSection($pdo, (int) $_SESSION['user_id'], $subjectName, $sectionCode);
    } catch (InvalidArgumentException | RuntimeException $e) {
        jsonResponse(['ok'=>false,'msg'=>$e->getMessage()], 422);
    } catch (Throwable $e) {
        jsonResponse(['ok'=>false,'msg'=>'Could not create or find that section.'], 500);
    }
}
if ($secId <= 0) jsonResponse(['ok'=>false,'msg'=>'Choose an existing section or enter a subject and section letter.'], 422);

// Activity Diagram RBAC Guard: Verify section belongs to logged-in Class Adviser (if not Program Head)
if (!can('grant_program_head')) {
    $checkSec = $pdo->prepare("SELECT 1 FROM section WHERE sec_id = ? AND CA_id_no = ?");
    $checkSec->execute([$secId, $_SESSION['id_no'] ?? '']);
    if (!$checkSec->fetchColumn()) {
        jsonResponse(['ok'=>false,'msg'=>'You are not assigned as the adviser for this section'], 403);
    }
}

$fh = fopen($_FILES['csv']['tmp_name'], 'r');
if (!$fh) jsonResponse(['ok'=>false,'msg'=>'Could not read the file'], 500);

// Remove UTF-8 BOM if saved directly from Excel
$bom = fread($fh, 3);
if ($bom !== "\xEF\xBB\xBF") {
    rewind($fh);
}

fgetcsv($fh);                                   // Discard the header row
$created = 0; $skipped = 0; $emailFailures = 0; $errors = [];

$insUser = $pdo->prepare(
    "INSERT INTO app_user (email, user_role, password, must_change_pw)
     VALUES (?, 'student', ?, TRUE) RETURNING user_id");
$insStud = $pdo->prepare(
    "INSERT INTO student (stud_id_no, name, sec_id, user_id) VALUES (?,?,?,?)");

$line = 1;
while (($row = fgetcsv($fh)) !== false) {
    $line++;
    if (count(array_filter($row)) === 0) continue;

    [$studNo, $name, $email] = array_pad(array_map('trim', $row), 3, '');
    if ($studNo === '' || $name === '' || $email === '') {
        $errors[] = "Line $line: missing student number, name, or email"; $skipped++; continue;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Line $line: invalid email"; $skipped++; continue;
    }

    // The student number is the temporary password; must_change_pw forces a
    // change on first sign-in.
    try {
        $pdo->beginTransaction();
        $insUser->execute([$email, password_hash($studNo, PASSWORD_DEFAULT)]);
        $userId = (int) $insUser->fetchColumn();
        $insStud->execute([$studNo, $name, $secId, $userId]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $skipped++;                              // Duplicate email or student number
        continue;
    }

    $created++;
    if (!notifyUser(
        $pdo,
        $userId,
        'Your SRAMS student account is ready',
        "Hello {$name},\n\n"
        . "A student account has been created for you.\n"
        . "Sign-in email: {$email}\n"
        . "Temporary password: {$studNo}\n\n"
        . "Please sign in using the SRAMS site provided by your institution and change this temporary password immediately."
    )) {
        $emailFailures++;
        $errors[] = "Line $line: account created, but the notification email could not be sent";
    }
}
fclose($fh);

logActivity($pdo, 'upload_class_list', 'section', $secId,
            "$created created, $skipped skipped");

jsonResponse([
    'ok'      => true,
    'created' => $created,
    'skipped' => $skipped,
    'emailFailures' => $emailFailures,
    'errors'  => array_slice($errors, 0, 10),
    'msg'     => "Class list uploaded — $created student accounts created"
                 . ($skipped ? ", $skipped skipped" : '')
                 . ($emailFailures ? "; $emailFailures notification email(s) failed" : ''),
]);
