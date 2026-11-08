<?php
/* ============================================================
   SRAMS — shared helpers
   ============================================================ */

/** JSON body, falling back to form-encoded POST. */
function input(): array {
    $json = json_decode(file_get_contents('php://input'), true);
    return is_array($json) ? $json : $_POST;
}

function requireMethod(string $method): void {
    if ($_SERVER['REQUEST_METHOD'] !== strtoupper($method)) {
        jsonResponse(['ok' => false, 'msg' => 'Method not allowed'], 405);
    }
}

function required(array $in, array $fields): void {
    foreach ($fields as $f) {
        if (!isset($in[$f]) || trim((string) $in[$f]) === '') {
            jsonResponse(['ok' => false,
                'msg' => ucfirst(str_replace('_', ' ', $f)) . ' is required'], 422);
        }
    }
}

/** Is the signed-in faculty member the CA or TA on this research work? */
function isAdviserOf(PDO $pdo, int $researchId): bool {
    if (empty($_SESSION['id_no'])) return false;
    $stmt = $pdo->prepare(
        "SELECT 1 FROM research_work
         WHERE research_id = ? AND (CA_id_no = ? OR TA_id_no = ?) LIMIT 1"
    );
    $stmt->execute([$researchId, $_SESSION['id_no'], $_SESSION['id_no']]);
    return (bool) $stmt->fetchColumn();
}

/** Does this user hold an approved, unexpired request for the work? */
function hasApprovedAccess(PDO $pdo, int $researchId): bool {
    if (empty($_SESSION['user_id'])) return false;
    $stmt = $pdo->prepare(
        "SELECT 1 FROM request
         WHERE research_id = ? AND sender_id = ? AND req_status = 'accepted'
           AND (access_expires IS NULL OR access_expires > NOW()) LIMIT 1"
    );
    $stmt->execute([$researchId, $_SESSION['user_id']]);
    return (bool) $stmt->fetchColumn();
}

/** One rule for who may open a full text, used by viewer.php and file.php. */
function canOpenFullText(PDO $pdo, int $researchId, string $accessStatus): bool {
    if ($accessStatus === 'public')     return true;
    if (can('archive_research'))        return true;   // librarian and program head
    if (isAdviserOf($pdo, $researchId)) return true;
    return hasApprovedAccess($pdo, $researchId);
}

function syncAgendaTags(PDO $pdo, int $researchId, array $agendaIds): void {
    $pdo->prepare("DELETE FROM research_agenda_tag WHERE research_id = ?")->execute([$researchId]);
    if (!$agendaIds) return;
    $ins = $pdo->prepare(
        "INSERT INTO research_agenda_tag (research_id, agenda_id) VALUES (?,?)
         ON CONFLICT DO NOTHING");
    foreach ($agendaIds as $a) if ((int) $a) $ins->execute([$researchId, (int) $a]);
}

function syncAuthors(PDO $pdo, int $researchId, string $authorCsv): void {
    $pdo->prepare("DELETE FROM research_author WHERE research_id = ?")->execute([$researchId]);
    $names = array_filter(array_map('trim', explode(',', $authorCsv)));
    $ins = $pdo->prepare(
        "INSERT INTO research_author (research_id, author_order, author_name) VALUES (?,?,?)");
    $i = 1;
    foreach ($names as $n) $ins->execute([$researchId, $i++, $n]);
}

/** Safe, unique destination inside /uploads/<year>/. */
function makeUploadPath(string $originalName, int $year): array {
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $dir = UPLOAD_DIR . $year . '/';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    return [$dir . $name, $year . '/' . $name];
}

/** "4 days ago" style label for request lists. */
function timeAgo(string $ts): string {
    $s = time() - strtotime($ts);
    if ($s < 120)   return 'just now';
    if ($s < 3600)  return floor($s / 60) . ' minutes ago';
    if ($s < 86400)  return floor($s / 3600) . ' hours ago';
    return floor($s / 86400) . ' days ago';
}

/** Send a plain-text email through the server's configured PHP mail transport. */
function sendMailMessage(string $to, string $subject, string $message): bool {
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $headers = [
        'MIME-Version: 1.0',
        'Content-type: text/plain; charset=UTF-8',
        'From: ' . MAIL_FROM_NAME . ' <' . MAIL_FROM . '>',
        'Reply-To: ' . MAIL_FROM,
    ];

    $subjectHeader = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    return @mail($to, $subjectHeader, $message, implode("\r\n", $headers));
}

/** Send a notification to the email address belonging to an application user. */
function notifyUser(PDO $pdo, int $userId, string $subject, string $message): bool {
    $stmt = $pdo->prepare("SELECT email FROM app_user WHERE user_id = ?");
    $stmt->execute([$userId]);
    $email = $stmt->fetchColumn();
    return is_string($email) && sendMailMessage($email, $subject, $message);
}
