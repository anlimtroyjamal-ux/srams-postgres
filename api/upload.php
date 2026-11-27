<?php
/* POST /api/upload.php
   Universal Schema-Compliant Script for SRAMS */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('upload_research');
requireMethod('POST');

/** Stores an uploaded manuscript and creates its metadata row. */
function processUploadedFile(PDO $pdo, ?array $fileArr): int {
    if (!$fileArr || ($fileArr['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Please attach a manuscript file.');
    }

    $fileName = basename($fileArr['name']);
    $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    $fileType = (new finfo(FILEINFO_MIME_TYPE))->file($fileArr['tmp_name']) ?: 'application/octet-stream';
    $fileSize = (int) $fileArr['size'];
    $fileSizeKb = max(1, (int) round($fileSize / 1024));
    $pageCount   = 1;
    $isScanned   = in_array($ext, ['jpg', 'jpeg', 'png'], true);
    $ocrStatus   = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true) ? 'pending' : 'not_needed';

    if (!in_array($ext, ['pdf', 'docx', 'jpg', 'jpeg', 'png'], true)) {
        throw new RuntimeException('Upload a PDF, DOCX, JPG, or PNG manuscript.');
    }
    $expectedMime = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
    ];
    if (isset($expectedMime[$ext]) && $fileType !== $expectedMime[$ext]) {
        throw new RuntimeException('The uploaded file contents do not match its extension.');
    }
    if ($fileSize > MAX_UPLOAD_MB * 1024 * 1024) {
        throw new RuntimeException('The manuscript exceeds the ' . MAX_UPLOAD_MB . ' MB upload limit.');
    }

    $uploadDir = UPLOAD_DIR;
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Unable to create the uploads directory.');
    }

    $storageName = uniqid('manuscript_', true) . '.' . ($ext ?: 'pdf');
    if (!move_uploaded_file($fileArr['tmp_name'], $uploadDir . $storageName)) {
        throw new RuntimeException('Unable to save the uploaded manuscript.');
    }

    $stmt = $pdo->prepare(
        "INSERT INTO file (
            file_name, file_type, file_path, file_size_kb, page_count, is_scanned, ocr_status
        ) VALUES (?, ?, ?, ?, ?, ?, ?)
        RETURNING file_id"
    );
    $stmt->execute([
        $fileName,
        $fileType,
        $storageName,
        $fileSizeKb,
        $pageCount,
        $isScanned ? 'true' : 'false',
        $ocrStatus
    ]);

    return (int) $stmt->fetchColumn();
}

// ---------------- STAGE 1: ASYNC FILE ATTACHMENT ONLY ----------------
if (isset($_FILES['manuscript']) && !isset($_POST['title']) && !isset($_POST['research_title'])) {
    try {
        $fileId = processUploadedFile($pdo, $_FILES['manuscript']);
        jsonResponse([
            'ok'               => true,
            'file_id'          => $fileId,
            'id'               => $fileId,
            'uploaded_file_id' => $fileId,
            'msg'              => 'Manuscript file attached'
        ]);
    } catch (Exception $e) {
        jsonResponse(['ok' => false, 'msg' => 'File save error: ' . $e->getMessage()], 422);
    }
}

// ---------------- STAGE 2: FORM SUBMISSION ----------------
$in = input();
if (empty($in['title']) && !empty($_POST['title'])) {
    $in = array_merge($_POST, $in);
}

$title = trim($in['title'] ?? $in['research_title'] ?? '');
if ($title === '') {
    jsonResponse(['ok' => false, 'msg' => 'Research title is required.'], 422);
}

// Extract existing file_id if present
$fileId = (int) (
    $in['file_id']
    ?? $in['id']
    ?? $in['uploaded_file_id']
    ?? $_POST['file_id']
    ?? $_POST['id']
    ?? $_POST['uploaded_file_id']
    ?? 0
);

if ($fileId <= 0) {
    foreach (['file', 'manuscript'] as $field) {
        if (isset($_FILES[$field])) {
            try {
                $fileId = processUploadedFile($pdo, $_FILES[$field]);
            } catch (Throwable $e) {
                jsonResponse(['ok' => false, 'msg' => 'File save error: ' . $e->getMessage()], 422);
            }
            break;
        }
    }
}

if ($fileId <= 0) {
    jsonResponse(['ok' => false, 'msg' => 'Please attach a manuscript file.'], 422);
}

// Session validation
$sessionNo = !empty($_SESSION['id_no']) ? $_SESSION['id_no'] : null;
$validIdNo = null;

if ($sessionNo !== null) {
    $checkFac = $pdo->prepare("SELECT fac_id_no FROM faculty WHERE fac_id_no = ?");
    $checkFac->execute([$sessionNo]);
    if ($checkFac->fetchColumn()) {
        $validIdNo = $sessionNo;
    }
}

$caId = null;
$taId = null;
$userRole = $_SESSION['role'] ?? '';

if ($userRole === 'technical_adviser') {
    $taId = $validIdNo;
} else {
    $caId = $validIdNo;
}

// Verify valid user_id FK
$uploadedBy = null;
if (!empty($_SESSION['user_id'])) {
    $checkUser = $pdo->prepare("SELECT user_id FROM app_user WHERE user_id = ?");
    $checkUser->execute([$_SESSION['user_id']]);
    if ($checkUser->fetchColumn()) {
        $uploadedBy = $_SESSION['user_id'];
    }
}

$accessRaw   = strtolower((string) ($in['access_status'] ?? $in['access_level'] ?? 'public'));
$accessLevel = str_contains($accessRaw, 'restricted') ? 'restricted' : 'public';

$progId   = (int) ($in['prog_id'] ?? $in['program'] ?? $in['program_id'] ?? 1);
$year     = (int) ($in['year'] ?? $in['year_completed'] ?? date('Y'));
$abstract = trim($in['abstract'] ?? '');
$keywords = trim($in['keywords'] ?? '');

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "INSERT INTO research_work (
            research_title, abstract, keywords, year_completed, access_status,
            work_status, prog_id, file_id, CA_id_no, TA_id_no, uploaded_by
        ) VALUES (?, ?, ?, ?, ?::access_stat_t, 'active', ?, ?, ?, ?, ?)
        RETURNING research_id"
    );

    $stmt->execute([
        $title,
        $abstract,
        $keywords,
        $year,
        $accessLevel,
        $progId,
        $fileId,
        $caId,
        $taId,
        $uploadedBy
    ]);

    $researchId = (int) $stmt->fetchColumn();

    // Sync Authors
    $authorsStr = trim((string) ($in['authors'] ?? $_POST['authors'] ?? ''));
    if ($authorsStr !== '') {
        $authorList = array_map('trim', explode(',', $authorsStr));
        $insAuth = $pdo->prepare("INSERT INTO research_author (research_id, author_order, author_name) VALUES (?, ?, ?)");
        $order = 1;
        foreach ($authorList as $authorName) {
            if ($authorName !== '') {
                $insAuth->execute([$researchId, $order++, $authorName]);
            }
        }
    }

    // Sync Agenda Tags
    $agenda = $in['agenda_ids'] ?? $in['agenda_id'] ?? $in['agenda'] ?? $_POST['agenda_ids'] ?? $_POST['agenda_id'] ?? $_POST['agenda'] ?? null;
    if (!empty($agenda)) {
        $agendaIds = is_array($agenda) ? $agenda : [$agenda];
        $insAgenda = $pdo->prepare("INSERT INTO research_agenda_tag (research_id, agenda_id) VALUES (?, ?)");
        foreach ($agendaIds as $aId) {
            if ((int)$aId > 0) {
                $insAgenda->execute([$researchId, (int)$aId]);
            }
        }
    }

    logActivity($pdo, 'upload_research', 'research_work', $researchId, $title);
    $pdo->commit();

    jsonResponse([
        'ok'  => true,
        'msg' => 'Research output published successfully',
        'id'  => $researchId,
    ]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    jsonResponse(['ok' => false, 'msg' => 'Database error: ' . $e->getMessage()], 422);
}
