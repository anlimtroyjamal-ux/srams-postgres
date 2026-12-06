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

/** The uploader or a recorded author may always open their own work. */
function isUploaderOrAuthor(PDO $pdo, int $researchId): bool {
    if (empty($_SESSION['user_id'])) return false;
    $stmt = $pdo->prepare(
        "SELECT 1
         FROM research_work rw
         WHERE rw.research_id = ? AND rw.uploaded_by = ?
         UNION ALL
         SELECT 1
         FROM research_author ra
         WHERE ra.research_id = ? AND (
             ra.author_user_id = ? OR
             ra.stud_id_no = ?
         )
         LIMIT 1"
    );
    $stmt->execute([
        $researchId,
        (int) $_SESSION['user_id'],
        $researchId,
        (int) $_SESSION['user_id'],
        $_SESSION['id_no'] ?? null,
    ]);
    return (bool) $stmt->fetchColumn();
}

/** One rule for who may open a full text, used by viewer.php and file.php. */
function canOpenFullText(PDO $pdo, int $researchId, string $accessStatus): bool {
    if ($accessStatus === 'public')     return true;
    if (can('archive_research'))        return true;   // librarian and program head
    if (isAdviserOf($pdo, $researchId)) return true;
    if (isUploaderOrAuthor($pdo, $researchId)) return true;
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

/** Validate selected agenda tags against the approved upload catalog. */
function approvedAgendaIds(PDO $pdo, mixed $rawAgendaIds): array {
    if ($rawAgendaIds === null || $rawAgendaIds === '' || $rawAgendaIds === []) return [];
    $values = is_array($rawAgendaIds) ? $rawAgendaIds : [$rawAgendaIds];
    $ids = [];
    foreach ($values as $value) {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) throw new InvalidArgumentException('Choose valid research agenda tags.');
        $ids[] = (int) $id;
    }
    $ids = array_values(array_unique($ids));
    if (!$ids) return [];

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM research_agenda
         WHERE agenda_id IN ($placeholders)
           AND agenda_status = 'active' AND approval_status = 'approved'"
    );
    $stmt->execute($ids);
    if ((int) $stmt->fetchColumn() !== count($ids)) {
        throw new InvalidArgumentException('One or more selected agenda tags are not approved for use. Refresh the page and choose approved tags.');
    }
    return $ids;
}

/** Discard denied agenda submissions after their 24-hour review window. */
function purgeExpiredDeniedAgendaTags(PDO $pdo): void {
    $pdo->beginTransaction();
    try {
        $expired = "SELECT agenda_id FROM research_agenda
                    WHERE approval_status = 'denied'
                      AND reviewed_at <= NOW() - INTERVAL '24 hours'";
        $pdo->exec("DELETE FROM research_agenda_tag WHERE agenda_id IN ($expired)");
        $pdo->exec("DELETE FROM research_agenda WHERE approval_status = 'denied'
                    AND reviewed_at <= NOW() - INTERVAL '24 hours'");
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function syncAuthors(PDO $pdo, int $researchId, string $authorCsv): void {
    $existingStmt = $pdo->prepare(
        "SELECT author_name, stud_id_no, author_user_id
         FROM research_author WHERE research_id = ?"
    );
    $existingStmt->execute([$researchId]);
    $existing = [];
    foreach ($existingStmt->fetchAll() as $author) $existing[$author['author_name']] = $author;

    $names = array_filter(array_map('trim', preg_split('/\s*·\s*/u', $authorCsv) ?: []));
    if (count($names) <= 1 && !str_contains($authorCsv, '·')) {
        $names = array_filter(array_map('trim', explode(',', $authorCsv)));
    }
    $pdo->prepare("DELETE FROM research_author WHERE research_id = ?")->execute([$researchId]);
    $ins = $pdo->prepare(
        "INSERT INTO research_author (research_id, author_order, author_name, stud_id_no, author_user_id)
         VALUES (?,?,?,?,?)");
    $i = 1;
    foreach ($names as $n) {
        $linked = $existing[$n] ?? null;
        $ins->execute([$researchId, $i++, $n, $linked['stud_id_no'] ?? null, $linked['author_user_id'] ?? null]);
    }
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

/** Read a mail setting from the web server process environment. */
function mailSetting(string $name, string $fallback = ''): string {
    $value = getenv($name);
    return $value === false ? $fallback : trim((string) $value);
}

/** Read one SMTP response, including any continuation lines. */
function smtpReadResponse($socket, array $acceptedCodes, ?string &$responseCode = null): bool {
    $response = '';
    do {
        $line = fgets($socket, 515);
        if ($line === false) {
            $responseCode = null;
            return false;
        }
        $response .= $line;
    } while (isset($line[3]) && $line[3] === '-');

    $code = substr($response, 0, 3);
    if (!ctype_digit($code)) {
        $responseCode = null;
        return false;
    }
    $responseCode = $code;
    if (preg_match('/\b[245]\.\d{1,3}\.\d{1,3}\b/', $response, $enhancedCode)) {
        $responseCode .= ' ' . $enhancedCode[0];
    }
    return in_array((int) $code, $acceptedCodes, true);
}

/** Send an SMTP command and validate its response code. */
function smtpCommand($socket, string $command, array $acceptedCodes, ?string &$responseCode = null): bool {
    if (fwrite($socket, $command . "\r\n") === false) {
        $responseCode = null;
        return false;
    }
    return smtpReadResponse($socket, $acceptedCodes, $responseCode);
}

/** Write all bytes even when the stream accepts only a partial write. */
function smtpWriteAll($socket, string $data): bool {
    while ($data !== '') {
        $written = fwrite($socket, $data);
        if ($written === false || $written === 0) return false;
        $data = substr($data, $written);
    }
    return true;
}

/** Send a plain-text message through an SMTP relay configured in the server environment. */
function sendSmtpMessage(string $to, string $subject, string $message, string $from, string $fromName): bool {
    $host = mailSetting('SRAMS_SMTP_HOST');
    $username = mailSetting('SRAMS_SMTP_USERNAME');
    $password = mailSetting('SRAMS_SMTP_PASSWORD');
    $secure = strtolower(mailSetting('SRAMS_SMTP_SECURE', 'tls'));
    $port = (int) mailSetting('SRAMS_SMTP_PORT', $secure === 'ssl' ? '465' : '587');
    $timeout = max(3, min(60, (int) mailSetting('SRAMS_SMTP_TIMEOUT', '15')));

    if ($host === '' || $port < 1 || $port > 65535 || !in_array($secure, ['tls', 'ssl', 'none'], true)) {
        error_log('SRAMS SMTP delivery failed: SMTP host, port, or security mode is not configured correctly.');
        return false;
    }
    if (($username === '') !== ($password === '')) {
        error_log('SRAMS SMTP delivery failed: configure both SMTP username and password, or leave both empty.');
        return false;
    }

    $contextOptions = [];
    $caFile = mailSetting('SRAMS_SMTP_CA_FILE');
    if ($caFile !== '') {
        if (!is_file($caFile)) {
            error_log('SRAMS SMTP delivery failed: the configured CA certificate bundle is missing.');
            return false;
        }
        $contextOptions['ssl'] = [
            'cafile' => $caFile,
            'verify_peer' => true,
            'verify_peer_name' => true,
        ];
    }

    $scheme = $secure === 'ssl' ? 'ssl://' : 'tcp://';
    $socket = @stream_socket_client(
        $scheme . $host . ':' . $port,
        $errorNumber,
        $errorMessage,
        $timeout,
        STREAM_CLIENT_CONNECT,
        stream_context_create($contextOptions)
    );
    if (!is_resource($socket)) {
        error_log('SRAMS SMTP delivery failed: could not connect to the configured SMTP server (socket error ' . (int) $errorNumber . ').');
        return false;
    }
    stream_set_timeout($socket, $timeout);

    $stage = 'server greeting or EHLO';
    $responseCode = null;
    $ok = smtpReadResponse($socket, [220], $responseCode)
        && smtpCommand($socket, 'EHLO localhost', [250], $responseCode);

    if ($ok && $secure === 'tls') {
        $stage = 'STARTTLS negotiation';
        $ok = smtpCommand($socket, 'STARTTLS', [220], $responseCode);
        if ($ok) {
            $crypto = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            $ok = $crypto === true;
            if (!$ok) $responseCode = 'TLS handshake';
            if ($ok) {
                $stage = 'post-TLS EHLO';
                $ok = smtpCommand($socket, 'EHLO localhost', [250], $responseCode);
            }
        }
    }

    if ($ok && $username !== '') {
        $stage = 'SMTP authentication';
        $ok = smtpCommand($socket, 'AUTH LOGIN', [334], $responseCode)
            && smtpCommand($socket, base64_encode($username), [334], $responseCode)
            && smtpCommand($socket, base64_encode($password), [235], $responseCode);
    }

    if ($ok) {
        $stage = 'sender address acceptance';
        $ok = smtpCommand($socket, 'MAIL FROM:<' . $from . '>', [250], $responseCode);
    }
    if ($ok) {
        $stage = 'recipient address acceptance';
        $ok = smtpCommand($socket, 'RCPT TO:<' . $to . '>', [250, 251], $responseCode);
    }
    if ($ok) {
        $stage = 'message submission';
        $ok = smtpCommand($socket, 'DATA', [354], $responseCode);
    }

    if ($ok) {
        $safeName = str_replace(["\r", "\n"], '', $fromName);
        $safeSubject = str_replace(["\r", "\n"], '', $subject);
        $encodedName = '=?UTF-8?B?' . base64_encode($safeName) . '?=';
        $encodedSubject = '=?UTF-8?B?' . base64_encode($safeSubject) . '?=';
        $body = str_replace(["\r\n", "\r"], "\n", $message);
        $body = str_replace("\n", "\r\n", $body);
        $body = preg_replace('/(?m)^\./', '..', $body) ?? $body;
        $payload = implode("\r\n", [
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'From: ' . $encodedName . ' <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . $encodedSubject,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            '',
            $body,
            '.'
        ]);
        $ok = smtpWriteAll($socket, $payload . "\r\n");
        if ($ok) {
            $ok = smtpReadResponse($socket, [250], $responseCode);
        } else {
            $responseCode = 'message write';
        }
    }

    if (!$ok) {
        $failure = $responseCode === null ? 'no server response' : 'response ' . $responseCode;
        error_log('SRAMS SMTP delivery failed during ' . $stage . ' (' . $failure . '). No credentials or message contents were logged.');
    }
    if ($ok) smtpCommand($socket, 'QUIT', [221]);
    fclose($socket);
    return $ok;
}

/** Send a plain-text email using configured SMTP, or PHP mail() as a fallback. */
function sendMailMessage(string $to, string $subject, string $message): bool {
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $from = mailSetting('SRAMS_MAIL_FROM', MAIL_FROM);
    $fromName = mailSetting('SRAMS_MAIL_FROM_NAME', MAIL_FROM_NAME);
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) return false;

    $transport = strtolower(mailSetting('SRAMS_MAIL_TRANSPORT'));
    if ($transport === '') {
        $transport = mailSetting('SRAMS_SMTP_HOST') !== '' ? 'smtp' : 'mail';
    }
    if ($transport === 'smtp') {
        return sendSmtpMessage($to, $subject, $message, $from, $fromName);
    }
    if ($transport !== 'mail') {
        error_log('SRAMS email delivery failed: the configured mail transport is unsupported.');
        return false;
    }

    $headers = [
        'MIME-Version: 1.0',
        'Content-type: text/plain; charset=UTF-8',
        'From: ' . str_replace(["\r", "\n"], '', $fromName) . ' <' . $from . '>',
        'Reply-To: ' . $from,
    ];

    $subjectHeader = '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], '', $subject)) . '?=';
    $sent = @mail($to, $subjectHeader, $message, implode("\r\n", $headers));
    if (!$sent) error_log('SRAMS email delivery failed through PHP mail(); SMTP environment settings were not active for this server process.');
    return $sent;
}

/** Send a notification to the email address belonging to an application user. */
function notifyUser(PDO $pdo, int $userId, string $subject, string $message): bool {
    $stmt = $pdo->prepare("SELECT email FROM app_user WHERE user_id = ?");
    $stmt->execute([$userId]);
    $email = $stmt->fetchColumn();
    return is_string($email) && sendMailMessage($email, $subject, $message);
}
