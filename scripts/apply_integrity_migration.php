<?php
/** Apply the SRAMS integrity schema migration using the configured PDO connection. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
$migration = __DIR__ . '/../database/migrations/20261204_file_integrity_logcrypt.sql';
$sql = file_get_contents($migration);
if ($sql === false) {
    fwrite(STDERR, "Could not read the integrity migration.\n");
    exit(1);
}

try {
    $pdo->exec($sql);
    echo "File-integrity and LogCrypt migration applied.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Migration failed: " . str_replace(["\r", "\n"], ' ', $error->getMessage()) . "\n");
    exit(1);
}
