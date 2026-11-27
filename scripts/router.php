<?php

$requestPath = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$blockedPaths = [
    '/uploads',
    '/.runtime',
    '/.git',
    '/config',
    '/database',
    '/includes',
    '/scripts',
    '/tests',
    '/ai_service',
    '/README.md',
    '/package.json',
    '/package-lock.json',
    '/srams-postgres.zip',
];

foreach ($blockedPaths as $blockedPath) {
    if ($requestPath === $blockedPath || str_starts_with($requestPath, $blockedPath . '/')) {
        http_response_code(404);
        exit('Not found');
    }
}

return false;
