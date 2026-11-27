<?php
/* ============================================================
   SRAMS — PostgreSQL connection
   Edit the constants below to match your server.
   ============================================================ */

define('DB_HOST', '127.0.0.1');
define('DB_PORT', '15432');
define('DB_NAME', 'srams_db');
define('DB_USER', 'postgres');
define('DB_PASS', 'anlim123456');

define('UPLOAD_DIR',    __DIR__ . '/../uploads/');
define('MAX_UPLOAD_MB', 25);
define('ACCESS_DAYS',   7);        // how long an approved view request stays valid

define('SEMANTIC_MODEL_NAME', 'sentence-transformers/all-MiniLM-L6-v2');
define('SEMANTIC_SERVICE_URL', 'http://127.0.0.1:8000/embed');

define('MAIL_FROM', 'noreply@hnu.edu.ph');
define('MAIL_FROM_NAME', 'SRAMS');

try {
    $pdo = new PDO(
        "pgsql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME,
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    $pdo->exec("SET client_encoding TO 'UTF8'");
} catch (PDOException $e) {
    http_response_code(500);
    die('Database connection failed: ' . $e->getMessage());
}
