<?php
require_once __DIR__ . '/logcrypt.php';

function integrityUtcTimestamp(string $value): string
{
    return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d\TH:i:s.u\Z');
}

function integrityFilePayload(array $row): string
{
    $payload = [
        'entry_id' => (int) $row['entry_id'],
        'event_type' => (string) $row['event_type'],
        'file_id' => (int) $row['file_id'],
        'research_id' => (int) $row['research_id'],
        'sha256' => strtolower(trim((string) $row['sha256'])),
        'uploader_id' => $row['uploader_id'] === null ? null : (int) $row['uploader_id'],
        'recorded_at' => integrityUtcTimestamp((string) $row['recorded_at']),
    ];
    return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/** Append one immutable hash entry to the SRAMS file-integrity chain. */
function recordFileIntegrityEvent(PDO $pdo, int $researchId, int $fileId,
                                  ?int $uploaderId, string $eventType, string $sha256): void
{
    if (!in_array($eventType, ['uploaded', 'ocr_derivative', 'baseline'], true)) {
        throw new InvalidArgumentException('Unknown file integrity event.');
    }
    $sha256 = strtolower(trim($sha256));
    if (!preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
        throw new InvalidArgumentException('A valid SHA-256 file digest is required.');
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        $previousHash = (string) $pdo->query(
            'SELECT latest_hash FROM file_integrity_state WHERE singleton_id = 1 FOR UPDATE'
        )->fetchColumn();
        if (!preg_match('/^[a-f0-9]{64}$/D', $previousHash)) {
            throw new RuntimeException('The file-integrity chain head is missing or invalid.');
        }
        $recordedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');
        $entryId = (int) $pdo->query(
            "SELECT nextval(pg_get_serial_sequence('file_integrity_ledger', 'entry_id'))"
        )->fetchColumn();
        $row = [
            'entry_id' => $entryId,
            'event_type' => $eventType,
            'file_id' => $fileId,
            'research_id' => $researchId,
            'sha256' => $sha256,
            'uploader_id' => $uploaderId,
            'recorded_at' => $recordedAt,
        ];
        $payload = integrityFilePayload($row);
        $entryHash = hash('sha256', $previousHash . "\n" . $payload);
        $signature = hash_hmac('sha256', $previousHash . "\n" . $entryHash, logCryptKey());
        $insert = $pdo->prepare(
            "INSERT INTO file_integrity_ledger (
                entry_id, research_id, file_id, event_type, sha256, uploader_id,
                recorded_at, previous_hash, entry_hash, entry_hmac
             ) OVERRIDING SYSTEM VALUE
             VALUES (?, ?, ?, ?, ?, ?, ?::timestamptz, ?, ?, ?)"
        );
        $insert->execute([
            $entryId, $researchId, $fileId, $eventType, $sha256, $uploaderId,
            $recordedAt, $previousHash, $entryHash, $signature,
        ]);
        $pdo->prepare('UPDATE file_integrity_state SET latest_hash = ? WHERE singleton_id = 1')
            ->execute([$entryHash]);
        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** Verify the entire file ledger before trusting any one file's baseline. */
function verifyFileIntegrityLedger(PDO $pdo): array
{
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        $head = trim((string) $pdo->query(
            'SELECT latest_hash FROM file_integrity_state WHERE singleton_id = 1 FOR SHARE'
        )->fetchColumn());
        $previousHash = str_repeat('0', 64);
        $rows = $pdo->query(
            "SELECT entry_id, research_id, file_id, event_type, sha256, uploader_id,
                    recorded_at, previous_hash, entry_hash, entry_hmac
               FROM file_integrity_ledger ORDER BY entry_id"
        )->fetchAll();
        $verified = 0;
        foreach ($rows as $row) {
            $payload = integrityFilePayload($row);
            $entryHash = hash('sha256', $previousHash . "\n" . $payload);
            $signature = hash_hmac('sha256', $previousHash . "\n" . $entryHash, logCryptKey());
            if (!hash_equals($previousHash, trim((string) $row['previous_hash']))
                || !hash_equals($entryHash, trim((string) $row['entry_hash']))
                || !hash_equals($signature, trim((string) $row['entry_hmac']))) {
                if ($ownsTransaction) $pdo->commit();
                return ['valid' => false, 'entries' => $verified, 'failedEntryId' => (int) $row['entry_id']];
            }
            $previousHash = $entryHash;
            $verified++;
        }
        $valid = hash_equals($previousHash, $head);
        if ($ownsTransaction) $pdo->commit();
        return ['valid' => $valid, 'entries' => $verified, 'failedEntryId' => null];
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
