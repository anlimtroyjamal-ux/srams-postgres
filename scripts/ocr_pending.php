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
            if ($stdoutPath === false || $stderrPath === false) {
                throw new RuntimeException('Unable to create temporary OCR output files.');
            }

            $process = proc_open(
                [$pythonPath, $ocrScript, $absolutePath],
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
            if (!isset($result['page_count'], $result['is_scanned'], $result['text'])) {
                throw new RuntimeException('OCR processor returned an incomplete result.');
            }

            $update = $pdo->prepare(
                "UPDATE file
                    SET ocr_text = ?, ocr_status = 'done', page_count = ?, is_scanned = ?
                  WHERE file_id = ? AND ocr_status = 'pending'"
            );
            $update->execute([
                $result['text'],
                (int) $result['page_count'],
                $result['is_scanned'] ? 'true' : 'false',
                $fileId,
            ]);
            writeOcrLog("Indexed file_id=$fileId pages=" . (int) $result['page_count']);
        } catch (Throwable $error) {
            $failed = $pdo->prepare("UPDATE file SET ocr_status = 'failed' WHERE file_id = ? AND ocr_status = 'pending'");
            $failed->execute([$fileId]);
            writeOcrLog("Failed file_id=$fileId: " . str_replace(["\r", "\n"], ' ', $error->getMessage()));
        } finally {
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
