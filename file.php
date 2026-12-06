<?php
/* ============================================================
   GET /file.php?id=123
   The only route to a manuscript. /uploads is blocked by .htaccess,
   so every download passes the access check below.
   ============================================================ */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/integrity.php';
requirePermission('view_research');

$id = (int) ($_GET['id'] ?? 0);
$requestedFileId = (int) ($_GET['file_id'] ?? 0);
$pdo->beginTransaction();
$stmt = $pdo->prepare(
    "SELECT rw.access_status, rw.work_status, f.file_id, f.file_path, f.file_name,
            f.file_type, f.content_sha256
     FROM research_work rw
     JOIN research_work_file rwf ON rwf.research_id = rw.research_id
     JOIN file f ON f.file_id = rwf.file_id
     WHERE rw.research_id = ? AND (? = 0 OR f.file_id = ?)
     ORDER BY rwf.file_order, f.file_id LIMIT 1 FOR SHARE OF f"
);
$stmt->execute([$id, $requestedFileId, $requestedFileId]);
$row = $stmt->fetch();

if (!$row || $row['work_status'] !== 'active') {
    $pdo->rollBack();
    http_response_code(404);
    die('File not found.');
}

if (!canOpenFullText($pdo, $id, $row['access_status'])) {
    logActivity($pdo, 'blocked_file_access', 'research_work', $id);
    $pdo->commit();
    http_response_code(403);
    die('403 — This work is restricted. Submit a view request to the adviser.');
}

$abs = UPLOAD_DIR . $row['file_path'];
if (!is_file($abs)) {
    $pdo->rollBack();
    http_response_code(404);
    die('File missing on disk.');
}

$ledgerStatus = verifyFileIntegrityLedger($pdo);
$latestHashStmt = $pdo->prepare(
    'SELECT sha256 FROM file_integrity_ledger
      WHERE research_id = ? AND file_id = ? ORDER BY entry_id DESC LIMIT 1'
);
$latestHashStmt->execute([$id, (int) $row['file_id']]);
$ledgerHash = $latestHashStmt->fetchColumn();
$diskHash = hash_file('sha256', $abs);
$expectedHash = (string) ($row['content_sha256'] ?? '');
$integrityOk = $ledgerStatus['valid']
    && is_string($ledgerHash)
    && preg_match('/^[a-f0-9]{64}$/D', $expectedHash)
    && hash_equals(strtolower($expectedHash), strtolower($ledgerHash))
    && is_string($diskHash)
    && hash_equals(strtolower($ledgerHash), strtolower($diskHash));

if (!$integrityOk) {
    $reason = !$ledgerStatus['valid'] ? 'ledger_chain_invalid'
        : (!$ledgerHash ? 'baseline_missing' : 'file_hash_mismatch');
    logActivity($pdo, 'file_integrity_failure', 'file', (int) $row['file_id'], $reason);
    $pdo->commit();
    http_response_code(409);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-SRAMS-Integrity: failed');
    die('This archived file failed its integrity check and was not opened. Contact the archive administrator.');
}

logActivity($pdo, 'open_file', 'research_work', $id);
$pdo->commit();

header('Content-Type: ' . $row['file_type']);
header('Content-Length: ' . filesize($abs));
header('Content-Disposition: inline; filename="' . basename($row['file_name']) . '"');
header('X-Content-Type-Options: nosniff');
header('X-SRAMS-Integrity: verified');
readfile($abs);
