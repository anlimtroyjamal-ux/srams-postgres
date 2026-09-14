<?php
require_once __DIR__ . '/includes/auth.php';
if (isLoggedIn()) logActivity($pdo, 'logout', 'user', $_SESSION['user_id']);
$_SESSION = [];
session_destroy();
header('Location: index.php');
exit;
