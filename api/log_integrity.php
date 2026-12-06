<?php
/* GET /api/log_integrity.php — verify the LogCrypt activity-log chain. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('view_logs');

$verification = logCryptVerifyActivity($pdo);
jsonResponse([
    'ok' => true,
    'valid' => $verification['valid'],
    'entries' => $verification['entries'],
    'failedLogId' => $verification['failedLogId'],
    'failedReason' => $verification['failedReason'],
]);
