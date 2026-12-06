<?php
/**
 * Establish initial integrity baselines for files already in the archive.
 * Run once after applying 20261204_file_integrity_logcrypt.sql.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/integrity.php';

$uploadRoot = realpath(UPLOAD_DIR);
if ($uploadRoot === false) {
    fwrite(STDERR, "The uploads directory is not available.\n");
    exit(1);
}

$files = $pdo->query(
    "SELECT rw.research_id, rw.uploaded_by, f.file_id, f.file_path
       FROM research_work rw
       JOIN research_work_file rwf ON rwf.research_id = rw.research_id
       JOIN file f ON f.file_id = rwf.file_id
      ORDER BY rw.research_id, f.file_id"
)->fetchAll(PDO::FETCH_ASSOC);

$existingEntry = $pdo->prepare(
    'SELECT sha256 FROM file_integrity_ledger
      WHERE research_id = ? AND file_id = ? ORDER BY entry_id DESC LIMIT 1'
);
$fileDetails = $pdo->prepare(
    'SELECT source_sha256, content_sha256, file_path FROM file WHERE file_id = ? FOR UPDATE'
);
$updateHashes = $pdo->prepare(
    'UPDATE file SET source_sha256 = ?, content_sha256 = ? WHERE file_id = ?'
);
$sealed = 0;
$skipped = 0;
$failed = 0;

foreach ($files as $file) {
    $researchId = (int) $file['research_id'];
    $fileId = (int) $file['file_id'];
    $pdo->beginTransaction();
    try {
        $pdo->prepare('SELECT pg_advisory_xact_lock(7310, ?)')->execute([$fileId]);
        $existingEntry->execute([$researchId, $fileId]);
        if ($existingEntry->fetchColumn() !== false) {
            $pdo->commit();
            $skipped++;
            continue;
        }

        $fileDetails->execute([$fileId]);
        $details = $fileDetails->fetch(PDO::FETCH_ASSOC);
        $path = $details
            ? realpath($uploadRoot . DIRECTORY_SEPARATOR . $details['file_path'])
            : false;
        if ($path === false || !str_starts_with($path, $uploadRoot . DIRECTORY_SEPARATOR) || !is_file($path)) {
            $pdo->rollBack();
            fwrite(STDERR, "Skipped missing or unsafe file_id=$fileId research_id=$researchId\n");
            $skipped++;
            continue;
        }

        $currentHash = hash_file('sha256', $path);
        if ($currentHash === false) {
            $pdo->rollBack();
            fwrite(STDERR, "Could not hash file_id=$fileId\n");
            $failed++;
            continue;
        }
        if (!empty($details['content_sha256'])
            && !hash_equals(strtolower($details['content_sha256']), strtolower($currentHash))) {
            $pdo->rollBack();
            fwrite(STDERR, "Stored hash differs from disk for file_id=$fileId; review required\n");
            $failed++;
            continue;
        }

        $sourceHash = $details['source_sha256'] ?: $currentHash;
        $updateHashes->execute([$sourceHash, $currentHash, $fileId]);
        recordFileIntegrityEvent(
            $pdo, $researchId, $fileId,
            $file['uploaded_by'] === null ? null : (int) $file['uploaded_by'],
            'baseline', $sourceHash
        );
        if (!hash_equals(strtolower($sourceHash), strtolower($currentHash))) {
            recordFileIntegrityEvent(
                $pdo, $researchId, $fileId,
                $file['uploaded_by'] === null ? null : (int) $file['uploaded_by'],
                'ocr_derivative', $currentHash
            );
        }
        $pdo->commit();
        $sealed++;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        fwrite(STDERR, "Failed file_id=$fileId: " . str_replace(["\r", "\n"], ' ', $error->getMessage()) . "\n");
        $failed++;
    }
}

echo "Integrity baseline complete: $sealed sealed, $skipped skipped, $failed failed.\n";
if ($sealed > 0 || $failed > 0) {
    logCryptRecordActivity(
        $pdo,
        'file_integrity_baseline',
        'file_integrity_ledger',
        null,
        "sealed=$sealed; skipped=$skipped; failed=$failed"
    );
}
if ($failed > 0) exit(1);
