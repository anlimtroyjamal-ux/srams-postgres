<?php
/* ============================================================
   SRAMS — PostgreSQL connection
   Edit the constants below to match your server.
   ============================================================ */

define('DB_HOST', 'localhost');
define('DB_PORT', '5432');
define('DB_NAME', 'Student Research Archive Management System');
define('DB_USER', 'postgres');
define('DB_PASS', 'blackstop01');

define('UPLOAD_DIR',    __DIR__ . '/../uploads/');
define('MAX_UPLOAD_MB', 25);
define('ACCESS_DAYS',   7);        // how long an approved view request stays valid

try {
    $pdo = new PDO(
        "pgsql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname='" . DB_NAME . "'",
        DB_USER, DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    $pdo->exec("SET client_encoding TO 'UTF8'");
} catch (PDOException $e) {
    http_response_code(500);
    die('Database connection failed. Check config/db.php and make sure PostgreSQL is running.');
}
