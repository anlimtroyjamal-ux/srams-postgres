<?php
/* ============================================================
   GET /file.php?id=123
   The only route to a manuscript. /uploads is blocked by .htaccess,
   so every download passes the access check below.
   ============================================================ */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/helpers.php';
requirePermission('view_research');

$id = (int) ($_GET['id'] ?? 0);
$stmt = $pdo->prepare(
    "SELECT rw.access_status, rw.work_status, f.file_path, f.file_name, f.file_type
     FROM research_work rw
     JOIN file f ON f.file_id = rw.file_id
     WHERE rw.research_id = ?"
);
$stmt->execute([$id]);
$row = $stmt->fetch();

if (!$row || $row['work_status'] !== 'active') { http_response_code(404); die('File not found.'); }

if (!canOpenFullText($pdo, $id, $row['access_status'])) {
    logActivity($pdo, 'blocked_file_access', 'research_work', $id);
    http_response_code(403);
    die('403 — This work is restricted. Submit a view request to the adviser.');
}

$abs = UPLOAD_DIR . $row['file_path'];
if (!is_file($abs)) { http_response_code(404); die('File missing on disk.'); }

logActivity($pdo, 'open_file', 'research_work', $id);

header('Content-Type: ' . $row['file_type']);
header('Content-Length: ' . filesize($abs));
header('Content-Disposition: inline; filename="' . basename($row['file_name']) . '"');
header('X-Content-Type-Options: nosniff');
readfile($abs);
