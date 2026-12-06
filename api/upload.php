<?php
/* POST /api/upload.php
   Universal Schema-Compliant Script for SRAMS */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/integrity.php';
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
    $sourceSha256 = hash_file('sha256', $fileArr['tmp_name']);
    if ($sourceSha256 === false) {
        throw new RuntimeException('Unable to calculate the manuscript integrity hash.');
    }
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
            file_name, file_type, file_path, file_size_kb, page_count, is_scanned, ocr_status,
            source_sha256, content_sha256
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        RETURNING file_id"
    );
    $stmt->execute([
        $fileName,
        $fileType,
        $storageName,
        $fileSizeKb,
        $pageCount,
        $isScanned ? 'true' : 'false',
        $ocrStatus,
        $sourceSha256,
        $sourceSha256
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
    jsonResponse(['ok' => false, 'msg' => 'Please enter a research title before uploading.'], 422);
}

$progId = filter_var(
    $in['prog_id'] ?? $in['program'] ?? $in['program_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if ($progId === false || $progId === null) {
    jsonResponse(['ok' => false, 'msg' => 'Please choose a program before uploading.'], 422);
}
$programCheck = $pdo->prepare('SELECT 1 FROM program WHERE prog_id = ?');
$programCheck->execute([$progId]);
if (!$programCheck->fetchColumn()) {
    jsonResponse(['ok' => false, 'msg' => 'Please choose a program from the available list.'], 422);
}

// Extract existing file_id if present, otherwise store every selected file.
$fileId = (int) (
    $in['file_id']
    ?? $in['id']
    ?? $in['uploaded_file_id']
    ?? $_POST['file_id']
    ?? $_POST['id']
    ?? $_POST['uploaded_file_id']
    ?? 0
);

$fileIds = [];

if ($fileId > 0) {
    $fileIds[] = $fileId;
}

if (isset($_FILES['files']) && is_array($_FILES['files']['name'] ?? null)) {
    foreach ($_FILES['files']['name'] as $index => $name) {
        $fileEntry = [
            'name' => $name,
            'type' => $_FILES['files']['type'][$index] ?? '',
            'tmp_name' => $_FILES['files']['tmp_name'][$index] ?? '',
            'error' => $_FILES['files']['error'][$index] ?? UPLOAD_ERR_NO_FILE,
            'size' => $_FILES['files']['size'][$index] ?? 0,
        ];
        try {
            $fileIds[] = processUploadedFile($pdo, $fileEntry);
        } catch (Throwable $e) {
            jsonResponse(['ok' => false, 'msg' => 'File save error: ' . $e->getMessage()], 422);
        }
    }
    $fileId = $fileIds[0] ?? 0;
}

if ($fileId <= 0) {
    foreach (['file', 'manuscript'] as $field) {
        if (isset($_FILES[$field])) {
            try {
                $fileId = processUploadedFile($pdo, $_FILES[$field]);
                $fileIds[] = $fileId;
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
$fileIds = array_values(array_unique(array_filter(array_map('intval', $fileIds), static fn($id) => $id > 0)));
$fileId = $fileIds[0] ?? $fileId;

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
$agendaRaw = $in['agenda_ids'] ?? $in['agenda_id'] ?? $in['agenda'] ?? $_POST['agenda_ids'] ?? $_POST['agenda_id'] ?? $_POST['agenda'] ?? [];
try {
    $approvedAgendaIds = approvedAgendaIds($pdo, $agendaRaw);
} catch (InvalidArgumentException $e) {
    jsonResponse(['ok' => false, 'msg' => $e->getMessage()], 422);
}

$year     = (int) ($in['year'] ?? $in['year_completed'] ?? date('Y'));
$abstract = trim($in['abstract'] ?? '');
$keywords = trim($in['keywords'] ?? '');

try {
    $pdo->beginTransaction();

    // Serialize final attachment against the OCR worker, which may replace a
    // scanned source with its searchable PDF while the upload is being linked.
    $lockFile = $pdo->prepare('SELECT pg_advisory_xact_lock(7310, ?)');
    $lockIds = $fileIds;
    sort($lockIds, SORT_NUMERIC);
    foreach ($lockIds as $lockId) $lockFile->execute([$lockId]);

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

    $insFile = $pdo->prepare(
        "INSERT INTO research_work_file (research_id, file_id, file_order) VALUES (?, ?, ?)"
    );
    foreach ($fileIds as $order => $attachedFileId) {
        $insFile->execute([$researchId, $attachedFileId, $order + 1]);
    }

    $integrityFiles = $pdo->prepare(
        'SELECT file_id, file_path, source_sha256, content_sha256
           FROM file WHERE file_id = ? FOR UPDATE'
    );
    $saveIntegrityHashes = $pdo->prepare(
        'UPDATE file SET source_sha256 = ?, content_sha256 = ? WHERE file_id = ?'
    );
    $uploadRoot = realpath(UPLOAD_DIR);
    foreach ($fileIds as $attachedFileId) {
        $integrityFiles->execute([$attachedFileId]);
        $fileRow = $integrityFiles->fetch();
        if (!$fileRow || $uploadRoot === false) {
            throw new RuntimeException('A selected manuscript file is unavailable for integrity recording.');
        }
        $storedPath = realpath($uploadRoot . DIRECTORY_SEPARATOR . $fileRow['file_path']);
        if ($storedPath === false
            || !str_starts_with($storedPath, $uploadRoot . DIRECTORY_SEPARATOR)
            || !is_file($storedPath)) {
            throw new RuntimeException('A selected manuscript file is missing from archive storage.');
        }
        $diskHash = hash_file('sha256', $storedPath);
        if ($diskHash === false) {
            throw new RuntimeException('Unable to calculate the manuscript integrity hash.');
        }

        $sourceHash = $fileRow['source_sha256'] ?: $diskHash;
        $contentHash = $fileRow['content_sha256'] ?: $diskHash;
        if (!hash_equals(strtolower($contentHash), strtolower($diskHash))) {
            throw new RuntimeException('A selected manuscript changed before it was added to the archive. Please upload it again.');
        }
        $saveIntegrityHashes->execute([$sourceHash, $contentHash, $attachedFileId]);
        recordFileIntegrityEvent($pdo, $researchId, $attachedFileId, $uploadedBy, 'uploaded', $sourceHash);
        if (!hash_equals(strtolower($sourceHash), strtolower($contentHash))) {
            recordFileIntegrityEvent($pdo, $researchId, $attachedFileId, $uploadedBy, 'ocr_derivative', $contentHash);
        }
    }

    // Sync Authors
    $authorIds = $in['author_user_ids'] ?? $_POST['author_user_ids'] ?? [];
    if (!is_array($authorIds)) $authorIds = [$authorIds];
    $authorLookup = $pdo->prepare(
        "SELECT u.user_id, s.stud_id_no,
                COALESCE(s.name, f.name, a.name, u.email) AS name
         FROM app_user u
         LEFT JOIN student s ON s.user_id = u.user_id
         LEFT JOIN faculty f ON f.user_id = u.user_id
         LEFT JOIN admin_head a ON a.user_id = u.user_id
         WHERE u.user_id = ? AND (
             (s.user_id IS NOT NULL AND s.acc_status = 'active' AND s.stud_status = 'enrolled')
             OR (f.user_id IS NOT NULL AND f.acc_status = 'active')
             OR (a.user_id IS NOT NULL AND a.acc_status = 'active')
         )"
    );
    $insAuth = $pdo->prepare(
        "INSERT INTO research_author (research_id, author_order, author_name, stud_id_no, author_user_id)
         VALUES (?, ?, ?, ?, ?)"
    );
    $order = 1;
    foreach (array_unique(array_map('intval', $authorIds)) as $authorId) {
        if ($authorId <= 0) continue;
        $authorLookup->execute([$authorId]);
        $author = $authorLookup->fetch();
        if (!$author) throw new RuntimeException('One of the selected authors is no longer an active user. Refresh the page and select them again.');
        $insAuth->execute([$researchId, $order++, $author['name'], $author['stud_id_no'], $author['user_id']]);
    }

    // Sync Agenda Tags
    if ($approvedAgendaIds) {
        $insAgenda = $pdo->prepare("INSERT INTO research_agenda_tag (research_id, agenda_id) VALUES (?, ?)");
        foreach ($approvedAgendaIds as $agendaId) {
            $insAgenda->execute([$researchId, $agendaId]);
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
