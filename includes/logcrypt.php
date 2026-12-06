<?php
/**
 * LogCrypt: append-only, keyed hash chaining for activity_log rows.
 *
 * Set SRAMS_LOGCRYPT_KEY to a random secret in shared/production deployments.
 * Local development creates a private fallback key under .runtime/, which is
 * blocked by scripts/router.php and excluded from version control.
 */

function logCryptKey(): string
{
    static $key = null;
    if ($key !== null) return $key;

    $configured = getenv('SRAMS_LOGCRYPT_KEY');
    if ($configured !== false && $configured !== '') {
        if (strlen($configured) < 32) {
            throw new RuntimeException('SRAMS_LOGCRYPT_KEY must contain at least 32 characters.');
        }
        return $key = $configured;
    }

    $runtimeDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.runtime';
    if (!is_dir($runtimeDir) && !mkdir($runtimeDir, 0700, true) && !is_dir($runtimeDir)) {
        throw new RuntimeException('Unable to create the private LogCrypt key directory.');
    }
    $keyPath = $runtimeDir . DIRECTORY_SEPARATOR . 'logcrypt.key';
    if (!is_file($keyPath)) {
        $handle = @fopen($keyPath, 'x');
        if ($handle !== false) {
            $generated = bin2hex(random_bytes(32));
            fwrite($handle, $generated);
            fflush($handle);
            fclose($handle);
            @chmod($keyPath, 0600);
        }
    }

    $stored = false;
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $stored = @file_get_contents($keyPath);
        if ($stored !== false && preg_match('/^[a-f0-9]{64}$/D', trim($stored))) break;
        usleep(10000);
    }
    if ($stored === false || !preg_match('/^[a-f0-9]{64}$/D', trim($stored))) {
        throw new RuntimeException('The private LogCrypt key is missing or invalid.');
    }
    return $key = trim($stored);
}

function logCryptUtcTimestamp(string $value): string
{
    return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d\TH:i:s.u\Z');
}

function logCryptCanonicalIp(?string $value): ?string
{
    if ($value === null || trim($value) === '') return null;
    $value = trim($value);
    $address = preg_replace('/\/\d+$/', '', $value);
    $packed = @inet_pton($address);
    if ($packed === false) return $value;
    $slash = strrpos($value, '/');
    $mask = $slash === false ? (strlen($packed) === 4 ? '32' : '128') : substr($value, $slash + 1);
    return inet_ntop($packed) . '/' . $mask;
}

function logCryptActivityPayload(array $row): string
{
    $payload = [
        'log_id' => (int) $row['log_id'],
        'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
        'action' => (string) $row['action'],
        'entity_type' => $row['entity_type'] === null ? null : (string) $row['entity_type'],
        'entity_id' => $row['entity_id'] === null ? null : (int) $row['entity_id'],
        'details' => $row['details'] === null ? null : (string) $row['details'],
        'ip_address' => logCryptCanonicalIp($row['ip_address'] === null ? null : (string) $row['ip_address']),
        'log_date' => logCryptUtcTimestamp((string) $row['log_date']),
    ];
    return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function logCryptActivityHash(string $previousHash, array $row): string
{
    return hash_hmac('sha256', $previousHash . "\n" . logCryptActivityPayload($row), logCryptKey());
}

/** Seal pre-LogCrypt rows while the state row is locked by the caller. */
function logCryptBackfillLocked(PDO $pdo, string &$previousHash): void
{
    $rows = $pdo->query(
        "SELECT log_id, user_id, action, entity_type, entity_id, details,
                ip_address::text AS ip_address, log_date, log_prev_hash, log_hash
           FROM activity_log
          WHERE log_hash IS NULL OR log_prev_hash IS NULL
          ORDER BY log_id"
    )->fetchAll();
    if (!$rows) return;

    $hasLaterSealedRow = $pdo->query(
        "SELECT EXISTS (
            SELECT 1 FROM activity_log sealed
             WHERE sealed.log_hash IS NOT NULL
               AND sealed.log_id > (SELECT MIN(legacy.log_id) FROM activity_log legacy
                                     WHERE legacy.log_hash IS NULL OR legacy.log_prev_hash IS NULL)
        )"
    )->fetchColumn();
    if (in_array($hasLaterSealedRow, [true, 1, '1', 't', 'true'], true)) {
        throw new RuntimeException('LogCrypt found legacy audit rows after sealed rows; manual integrity review is required.');
    }

    $update = $pdo->prepare(
        'UPDATE activity_log SET log_prev_hash = ?, log_hash = ? WHERE log_id = ? AND log_hash IS NULL'
    );
    foreach ($rows as $row) {
        if ($row['log_hash'] !== null || $row['log_prev_hash'] !== null) {
            throw new RuntimeException('LogCrypt found a partially sealed audit row.');
        }
        $hash = logCryptActivityHash($previousHash, $row);
        $update->execute([$previousHash, $hash, (int) $row['log_id']]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('LogCrypt could not seal an existing audit row.');
        }
        $previousHash = $hash;
    }
    $pdo->prepare('UPDATE logcrypt_state SET latest_hash = ? WHERE singleton_id = 1')
        ->execute([$previousHash]);
}

/** Insert one audit event and chain it atomically with all prior events. */
function logCryptRecordActivity(PDO $pdo, string $action, ?string $entityType,
                                ?int $entityId, ?string $details): void
{
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();

    try {
        $previousHash = (string) $pdo->query(
            'SELECT latest_hash FROM logcrypt_state WHERE singleton_id = 1 FOR UPDATE'
        )->fetchColumn();
        if (!preg_match('/^[a-f0-9]{64}$/D', $previousHash)) {
            throw new RuntimeException('The LogCrypt chain head is missing or invalid.');
        }
        logCryptBackfillLocked($pdo, $previousHash);

        $logId = (int) $pdo->query(
            "SELECT nextval(pg_get_serial_sequence('activity_log', 'log_id'))"
        )->fetchColumn();
        $timestamp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
        $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
        $ip = logCryptCanonicalIp($_SERVER['REMOTE_ADDR'] ?? null);
        $row = [
            'log_id' => $logId,
            'user_id' => $userId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'details' => $details,
            'ip_address' => $ip,
            'log_date' => $timestamp,
        ];
        $hash = logCryptActivityHash($previousHash, $row);
        $insert = $pdo->prepare(
            "INSERT INTO activity_log (
                log_id, user_id, action, entity_type, entity_id, details,
                ip_address, log_date, log_prev_hash, log_hash
             ) OVERRIDING SYSTEM VALUE
             VALUES (?, ?, ?, ?, ?, ?, ?::inet, ?::timestamptz, ?, ?)"
        );
        $insert->execute([
            $logId, $userId, $action, $entityType, $entityId, $details,
            $ip, $timestamp, $previousHash, $hash,
        ]);
        $pdo->prepare('UPDATE logcrypt_state SET latest_hash = ? WHERE singleton_id = 1')
            ->execute([$hash]);

        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** Verify every row, its predecessor, and the independently stored chain head. */
function logCryptVerifyActivity(PDO $pdo): array
{
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        $previousHash = (string) $pdo->query(
            'SELECT latest_hash FROM logcrypt_state WHERE singleton_id = 1 FOR UPDATE'
        )->fetchColumn();
        logCryptBackfillLocked($pdo, $previousHash);
        $rows = $pdo->query(
            "SELECT log_id, user_id, action, entity_type, entity_id, details,
                    ip_address::text AS ip_address, log_date, log_prev_hash, log_hash
               FROM activity_log ORDER BY log_id"
        )->fetchAll();

        $expectedPrevious = str_repeat('0', 64);
        $verified = 0;
        foreach ($rows as $row) {
            $expectedHash = logCryptActivityHash($expectedPrevious, $row);
            $previousMatches = is_string($row['log_prev_hash'])
                && hash_equals($expectedPrevious, trim($row['log_prev_hash']));
            $entryMatches = is_string($row['log_hash'])
                && hash_equals($expectedHash, trim($row['log_hash']));
            if (!$previousMatches || !$entryMatches) {
                if ($ownsTransaction) $pdo->commit();
                return [
                    'valid' => false,
                    'entries' => $verified,
                    'failedLogId' => (int) $row['log_id'],
                    'failedReason' => !$previousMatches ? 'previous_hash_mismatch' : 'entry_hash_mismatch',
                ];
            }
            $expectedPrevious = $expectedHash;
            $verified++;
        }

        $stateHash = (string) $pdo->query(
            'SELECT latest_hash FROM logcrypt_state WHERE singleton_id = 1'
        )->fetchColumn();
        $valid = hash_equals($expectedPrevious, trim($stateHash));
        if ($ownsTransaction) $pdo->commit();
        return [
            'valid' => $valid,
            'entries' => $verified,
            'failedLogId' => null,
            'failedReason' => $valid ? null : 'chain_head_mismatch',
        ];
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
