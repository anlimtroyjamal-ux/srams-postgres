<?php
/**
 * Processes pending PDF and image OCR jobs. Run once to drain the queue, or
 * pass --watch to keep polling for newly uploaded manuscripts.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/integrity.php';

$projectRoot = realpath(__DIR__ . '/..');
$uploadRoot = realpath(UPLOAD_DIR);
$runtimeRoot = $projectRoot . DIRECTORY_SEPARATOR . '.runtime';
$pythonPath = getenv('SRAMS_OCR_PYTHON') ?: $projectRoot . DIRECTORY_SEPARATOR . '.venv' . DIRECTORY_SEPARATOR . 'Scripts' . DIRECTORY_SEPARATOR . 'python.exe';
$ocrScript = __DIR__ . DIRECTORY_SEPARATOR . 'ocr_document.py';
$stopFile = getenv('SRAMS_OCR_STOP_FILE') ?: $runtimeRoot . DIRECTORY_SEPARATOR . 'ocr-worker.stop';
$logFile = $runtimeRoot . DIRECTORY_SEPARATOR . 'ocr-worker.log';
$watch = in_array('--watch', $argv, true);
$retryFailed = in_array('--retry-failed', $argv, true);

function writeOcrLog(string $message): void
{
    global $logFile;
    file_put_contents($logFile, '[' . date(DATE_ATOM) . '] ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function processNextOcrJob(PDO $pdo): bool
{
    global $projectRoot, $uploadRoot, $pythonPath, $ocrScript;

    $pending = $pdo->query(
        "SELECT file_id, file_name, file_path
           FROM file
          WHERE ocr_status = 'pending'
            AND LOWER(file_path) ~ '\\.(pdf|png|jpe?g)$'
          ORDER BY upload_date, file_id
          LIMIT 10"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($pending as $row) {
        $fileId = (int) $row['file_id'];
        $lock = $pdo->prepare('SELECT pg_try_advisory_lock(7310, ?)');
        $lock->execute([$fileId]);
        $locked = $lock->fetchColumn();
        if (!($locked === true || $locked === 't' || $locked === '1')) {
            continue;
        }

        try {
            $absolutePath = realpath($uploadRoot . DIRECTORY_SEPARATOR . $row['file_path']);
            if ($absolutePath === false || !str_starts_with($absolutePath, $uploadRoot . DIRECTORY_SEPARATOR) || !is_file($absolutePath)) {
                throw new RuntimeException('The manuscript file is missing or outside the uploads directory.');
            }
            if (!is_file($pythonPath) || !is_file($ocrScript)) {
                throw new RuntimeException('The project OCR runtime is not installed.');
            }

            $stdoutPath = tempnam(sys_get_temp_dir(), 'srams-ocr-out-');
            $stderrPath = tempnam(sys_get_temp_dir(), 'srams-ocr-err-');
            $pdfOutputPath = tempnam(sys_get_temp_dir(), 'srams-ocr-pdf-');
            if ($stdoutPath === false || $stderrPath === false || $pdfOutputPath === false) {
                throw new RuntimeException('Unable to create temporary OCR output files.');
            }
            @unlink($pdfOutputPath);
            $pdfOutputPath .= '.pdf';
            $convertedPath = null;

            $process = proc_open(
                [$pythonPath, $ocrScript, $absolutePath, $pdfOutputPath],
                [0 => ['pipe', 'r'], 1 => ['file', $stdoutPath, 'w'], 2 => ['file', $stderrPath, 'w']],
                $pipes,
                $projectRoot,
                null,
                ['bypass_shell' => true]
            );
            if (!is_resource($process)) {
                @unlink($stdoutPath);
                @unlink($stderrPath);
                throw new RuntimeException('Unable to start the OCR processor.');
            }

            fclose($pipes[0]);
            $status = proc_get_status($process);
            $startedAt = microtime(true);
            while ($status['running']) {
                if (microtime(true) - $startedAt > 900) {
                    proc_terminate($process);
                    proc_close($process);
                    @unlink($stdoutPath);
                    @unlink($stderrPath);
                    @unlink($pdfOutputPath);
                    throw new RuntimeException('OCR exceeded the 15-minute processing limit.');
                }
                usleep(100000);
                $status = proc_get_status($process);
            }
            $exitCode = (int) $status['exitcode'];
            $closeCode = proc_close($process);
            $stdout = file_get_contents($stdoutPath) ?: '';
            $stderr = file_get_contents($stderrPath) ?: '';
            @unlink($stdoutPath);
            @unlink($stderrPath);
            if ($exitCode === -1) {
                $exitCode = $closeCode;
            }
            if ($exitCode !== 0) {
                throw new RuntimeException(trim($stderr) ?: 'OCR processor failed.');
            }

            $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            if (!isset($result['page_count'], $result['is_scanned'], $result['text'], $result['searchable_pdf'])) {
                throw new RuntimeException('OCR processor returned an incomplete result.');
            }

            if ($result['searchable_pdf']) {
                if (!is_file($pdfOutputPath)) {
                    throw new RuntimeException('OCR did not produce the expected searchable PDF.');
                }
                $convertedName = 'scanned_' . bin2hex(random_bytes(16)) . '.pdf';
                $convertedPath = $uploadRoot . DIRECTORY_SEPARATOR . $convertedName;
                if (!rename($pdfOutputPath, $convertedPath)) {
                    throw new RuntimeException('Unable to save the searchable PDF.');
                }
                $convertedSha256 = hash_file('sha256', $convertedPath);
                if ($convertedSha256 === false) {
                    throw new RuntimeException('Unable to calculate the searchable PDF integrity hash.');
                }
                $displayName = pathinfo($row['file_name'], PATHINFO_FILENAME) . '.pdf';
                $pdo->beginTransaction();
                $update = $pdo->prepare(
                    "UPDATE file
                        SET file_name = ?, file_type = 'application/pdf', file_path = ?,
                            ocr_text = ?, ocr_status = 'done', page_count = ?, is_scanned = TRUE,
                            content_sha256 = ?
                      WHERE file_id = ? AND ocr_status = 'pending'"
                );
                $update->execute([$displayName, $convertedName, $result['text'],
                                  (int) $result['page_count'], $convertedSha256, $fileId]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('The scanned file record could not be updated.');
                }
                $linked = $pdo->prepare(
                    'SELECT rwf.research_id, rw.uploaded_by
                       FROM research_work_file rwf
                       JOIN research_work rw ON rw.research_id = rwf.research_id
                      WHERE rwf.file_id = ? LIMIT 1'
                );
                $linked->execute([$fileId]);
                $research = $linked->fetch(PDO::FETCH_ASSOC);
                if ($research) {
                    recordFileIntegrityEvent(
                        $pdo,
                        (int) $research['research_id'],
                        $fileId,
                        $research['uploaded_by'] === null ? null : (int) $research['uploaded_by'],
                        'ocr_derivative',
                        $convertedSha256
                    );
                }
                $pdo->commit();
                @unlink($absolutePath);
                writeOcrLog("Created searchable PDF for file_id=$fileId pages=" . (int) $result['page_count']);
            } else {
                $update = $pdo->prepare(
                    "UPDATE file
                        SET ocr_text = ?, ocr_status = 'done', page_count = ?, is_scanned = FALSE
                      WHERE file_id = ? AND ocr_status = 'pending'"
                );
                $update->execute([$result['text'], (int) $result['page_count'], $fileId]);
                writeOcrLog("Indexed file_id=$fileId pages=" . (int) $result['page_count']);
            }
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (isset($convertedPath) && is_string($convertedPath) && is_file($convertedPath)) {
                @unlink($convertedPath);
            }
            $failed = $pdo->prepare("UPDATE file SET ocr_status = 'failed' WHERE file_id = ? AND ocr_status = 'pending'");
            $failed->execute([$fileId]);
            writeOcrLog("Failed file_id=$fileId: " . str_replace(["\r", "\n"], ' ', $error->getMessage()));
        } finally {
            if (isset($pdfOutputPath)) @unlink($pdfOutputPath);
            $unlock = $pdo->prepare('SELECT pg_advisory_unlock(7310, ?)');
            $unlock->execute([$fileId]);
        }
        return true;
    }

    return false;
}

if ($uploadRoot === false) {
    throw new RuntimeException('The uploads directory does not exist.');
}

if ($retryFailed) {
    $pdo->exec(
        "UPDATE file
            SET ocr_status = 'pending'
          WHERE ocr_status = 'failed'
            AND LOWER(file_path) ~ '\\.(pdf|png|jpe?g)$'"
    );
}

do {
    if (is_file($stopFile)) {
        break;
    }

    $processed = processNextOcrJob($pdo);
    if (!$watch && !$processed) {
        break;
    }
    if ($watch && !$processed) {
        sleep(5);
    }
} while ($watch);
