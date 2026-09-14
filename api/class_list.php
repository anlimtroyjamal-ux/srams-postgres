<?php
/* POST /api/class_list.php  (multipart)  fields: csv, sec_id
   CSV columns: stud_id_no, name, email                          */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('upload_class_list');
requireMethod('POST');

if (!isset($_FILES['csv']) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK) {
    jsonResponse(['ok'=>false,'msg'=>'Attach a CSV class list'], 422);
}
$secId = (int) ($_POST['sec_id'] ?? 0);
if ($secId <= 0) jsonResponse(['ok'=>false,'msg'=>'Choose the section'], 422);

$fh = fopen($_FILES['csv']['tmp_name'], 'r');
if (!$fh) jsonResponse(['ok'=>false,'msg'=>'Could not read the file'], 500);

fgetcsv($fh);                                   // discard the header row
$created = 0; $skipped = 0; $errors = [];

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
        $insStud->execute([$studNo, $name, $secId, (int) $insUser->fetchColumn()]);
        $pdo->commit();
        $created++;
    } catch (PDOException $e) {
        $pdo->rollBack();
        $skipped++;                              // duplicate email or student number
    }
}
fclose($fh);

logActivity($pdo, 'upload_class_list', 'section', $secId,
            "$created created, $skipped skipped");

jsonResponse([
    'ok'      => true,
    'created' => $created,
    'skipped' => $skipped,
    'errors'  => array_slice($errors, 0, 10),
    'msg'     => "Class list uploaded — $created student accounts created"
                 . ($skipped ? ", $skipped skipped" : ''),
]);
