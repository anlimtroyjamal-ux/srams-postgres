<?php
/* POST /api/upload.php  (multipart/form-data)
   Creates the file row and the research_work row in one transaction. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('upload_research');
requireMethod('POST');

$title    = trim($_POST['title'] ?? '');
$authors  = trim($_POST['authors'] ?? '');
$progId   = (int) ($_POST['prog_id'] ?? 0);
$year     = (int) ($_POST['year'] ?? 0);
$abstract = trim($_POST['abstract'] ?? '');
$keywords = trim($_POST['keywords'] ?? '');
$access   = ($_POST['access_status'] ?? 'public') === 'restricted' ? 'restricted' : 'public';
$agendaIds = $_POST['agenda_ids'] ?? [];
if (!is_array($agendaIds)) $agendaIds = [$agendaIds];

if ($title === '')                jsonResponse(['ok'=>false,'msg'=>'Research title is required'], 422);
if ($progId <= 0)                 jsonResponse(['ok'=>false,'msg'=>'Program is required'], 422);
if ($year < 1990 || $year > 2100) jsonResponse(['ok'=>false,'msg'=>'Year completed is invalid'], 422);

if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
    jsonResponse(['ok'=>false,'msg'=>'Attach the manuscript file first'], 422);
}
$f = $_FILES['file'];
if ($f['size'] > MAX_UPLOAD_MB * 1024 * 1024) {
    jsonResponse(['ok'=>false,'msg'=>'File exceeds ' . MAX_UPLOAD_MB . ' MB'], 422);
}

// Read the real type from the file's own bytes, never from the extension.
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime  = finfo_file($finfo, $f['tmp_name']);
finfo_close($finfo);

$allowed = [
    'application/pdf' => 1,
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 1,
    'image/jpeg' => 1, 'image/png' => 1,
];
if (!isset($allowed[$mime])) {
    jsonResponse(['ok'=>false,'msg'=>'Only PDF, DOCX, JPG, or PNG files are accepted'], 422);
}

$isScan = in_array($mime, ['image/jpeg', 'image/png'], true);
[$absPath, $relPath] = makeUploadPath($f['name'], $year);
if (!move_uploaded_file($f['tmp_name'], $absPath)) {
    jsonResponse(['ok'=>false,'msg'=>'Could not save the file. Check the uploads folder permissions.'], 500);
}

try {
    $pdo->beginTransaction();

    $st = $pdo->prepare(
        "INSERT INTO file (file_name, file_type, file_path, file_size_kb, is_scanned, ocr_status)
         VALUES (?,?,?,?,?,?) RETURNING file_id"
    );
    $st->execute([
        $f['name'], $mime, $relPath, (int) round($f['size'] / 1024),
        $isScan ? 'true' : 'false', $isScan ? 'pending' : 'not_needed',
    ]);
    $fileId = (int) $st->fetchColumn();

    // The uploader is recorded as the adviser on the work, which is what
    // gives them the right to decide on view requests for it later.
    $caId = $_SESSION['role'] === 'class_adviser'     ? $_SESSION['id_no'] : null;
    $taId = $_SESSION['role'] === 'technical_adviser' ? $_SESSION['id_no'] : null;

    $st = $pdo->prepare(
        "INSERT INTO research_work
          (research_title, abstract, keywords, year_completed, file_id,
           CA_id_no, TA_id_no, prog_id, access_status, uploaded_by)
         VALUES (?,?,?,?,?,?,?,?,?,?) RETURNING research_id"
    );
    $st->execute([
        $title, $abstract, $keywords, $year, $fileId,
        $caId, $taId, $progId, $access, $_SESSION['user_id'],
    ]);
    $researchId = (int) $st->fetchColumn();

    syncAuthors($pdo, $researchId, $authors);
    syncAgendaTags($pdo, $researchId, $agendaIds);

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    @unlink($absPath);                       // never leave an orphan file behind
    jsonResponse(['ok'=>false,'msg'=>'Upload failed. Please try again.'], 500);
}

logActivity($pdo, 'upload_research', 'research_work', $researchId, $title);

jsonResponse([
    'ok'  => true,
    'id'  => $researchId,
    'msg' => $isScan ? 'Uploaded — the scan is queued for OCR'
                     : 'Research output uploaded and tagged',
]);
