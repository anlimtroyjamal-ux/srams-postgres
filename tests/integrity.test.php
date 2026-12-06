<?php
/** PostgreSQL integration checks for file integrity records and LogCrypt. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/integrity.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function expectDatabaseRejection(PDO $pdo, string $savepoint, callable $operation, string $message): void
{
    $pdo->exec("SAVEPOINT $savepoint");
    $rejected = false;
    try {
        $operation();
    } catch (PDOException $error) {
        $rejected = true;
    }
    $pdo->exec("ROLLBACK TO SAVEPOINT $savepoint");
    $pdo->exec("RELEASE SAVEPOINT $savepoint");
    check($rejected, $message);
}

function testStoredFileBaselines(PDO $pdo): int
{
    $uploadRoot = realpath(UPLOAD_DIR);
    check($uploadRoot !== false, 'Uploads directory is missing.');
    $rows = $pdo->query(
        "SELECT rw.research_id, rwf.file_id, f.file_path, f.content_sha256,
                (SELECT ledger.sha256 FROM file_integrity_ledger ledger
                  WHERE ledger.research_id = rwf.research_id AND ledger.file_id = rwf.file_id
                  ORDER BY ledger.entry_id DESC LIMIT 1) AS ledger_sha256
           FROM research_work_file rwf
           JOIN research_work rw ON rw.research_id = rwf.research_id
           JOIN file f ON f.file_id = rwf.file_id
          ORDER BY rw.research_id, rwf.file_id"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $path = realpath($uploadRoot . DIRECTORY_SEPARATOR . $row['file_path']);
        check($path !== false && str_starts_with($path, $uploadRoot . DIRECTORY_SEPARATOR) && is_file($path),
            'A linked file is missing or outside the uploads directory.');
        $diskHash = hash_file('sha256', $path);
        check(is_string($diskHash), 'Could not hash a linked archive file.');
        check(is_string($row['content_sha256']) && hash_equals($row['content_sha256'], $diskHash),
            'A linked file differs from its stored SHA-256 hash.');
        check(is_string($row['ledger_sha256']) && hash_equals($row['ledger_sha256'], $diskHash),
            'A linked file differs from its latest ledger record.');
    }

    return count($rows);
}

$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$pdo->beginTransaction();
try {
    $fileCount = testStoredFileBaselines($pdo);
    $logsBefore = logCryptVerifyActivity($pdo);
    check($logsBefore['valid'], 'Existing LogCrypt activity history did not verify.');
    $ledgerBefore = verifyFileIntegrityLedger($pdo);
    check($ledgerBefore['valid'], 'Existing file-integrity ledger did not verify.');

    logCryptRecordActivity($pdo, 'integrity_test_probe', 'test', null, 'transaction rollback probe');
    $logsAfterAppend = logCryptVerifyActivity($pdo);
    if (!$logsAfterAppend['valid']) {
        $debugStmt = $pdo->prepare(
            "SELECT log_id, user_id, action, entity_type, entity_id, details,
                    ip_address::text AS ip_address, log_date, log_prev_hash, log_hash
               FROM activity_log WHERE log_id = ?"
        );
        $debugStmt->execute([$logsAfterAppend['failedLogId']]);
        $debugRow = $debugStmt->fetch(PDO::FETCH_ASSOC);
        throw new RuntimeException('LogCrypt verification failed after append: log='
            . ($logsAfterAppend['failedLogId'] ?? 'head')
            . ', reason=' . ($logsAfterAppend['failedReason'] ?? 'unknown')
            . ', expected=' . logCryptActivityHash((string) $debugRow['log_prev_hash'], $debugRow)
            . ', stored=' . $debugRow['log_hash']
            . ', payload=' . logCryptActivityPayload($debugRow));
    }
    $logId = (int) $pdo->query('SELECT MAX(log_id) FROM activity_log')->fetchColumn();
    expectDatabaseRejection(
        $pdo,
        'log_immutable',
        static fn() => $pdo->prepare('UPDATE activity_log SET details = ? WHERE log_id = ?')
            ->execute(['tampered', $logId]),
        'The database allowed an activity-log update.'
    );

    recordFileIntegrityEvent($pdo, 2100000000, 2100000000, null, 'baseline', hash('sha256', 'integrity-test'));
    $ledgerAfterAppend = verifyFileIntegrityLedger($pdo);
    check($ledgerAfterAppend['valid'], 'File-integrity verification failed after appending a test entry.');
    $entryId = (int) $pdo->query('SELECT MAX(entry_id) FROM file_integrity_ledger')->fetchColumn();
    expectDatabaseRejection(
        $pdo,
        'file_ledger_immutable',
        static fn() => $pdo->prepare('UPDATE file_integrity_ledger SET sha256 = ? WHERE entry_id = ?')
            ->execute([str_repeat('f', 64), $entryId]),
        'The database allowed a file-ledger update.'
    );

    $pdo->exec('SAVEPOINT corrupt_log_head');
    $pdo->exec("UPDATE logcrypt_state SET latest_hash = repeat('f', 64) WHERE singleton_id = 1");
    check(!logCryptVerifyActivity($pdo)['valid'], 'LogCrypt did not detect an altered chain head.');
    $pdo->exec('ROLLBACK TO SAVEPOINT corrupt_log_head');
    $pdo->exec('RELEASE SAVEPOINT corrupt_log_head');

    $pdo->exec('SAVEPOINT corrupt_file_head');
    $pdo->exec("UPDATE file_integrity_state SET latest_hash = repeat('f', 64) WHERE singleton_id = 1");
    check(!verifyFileIntegrityLedger($pdo)['valid'], 'The file ledger did not detect an altered chain head.');
    $pdo->exec('ROLLBACK TO SAVEPOINT corrupt_file_head');
    $pdo->exec('RELEASE SAVEPOINT corrupt_file_head');

    $pdo->rollBack();
    echo "Integrity checks passed: $fileCount stored file baselines; both chains verify, reject edits, and detect altered heads.\n";
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "Integrity checks failed: " . str_replace(["\r", "\n"], ' ', $error->getMessage()) . "\n");
    exit(1);
}
