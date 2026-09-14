<?php
/* POST /api/password.php  { current, new, confirm } */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('change_password');
requireMethod('POST');

$in = input();
required($in, ['current','new','confirm']);

if ($in['new'] !== $in['confirm']) {
    jsonResponse(['ok'=>false,'msg'=>'New passwords do not match'], 422);
}
if (strlen($in['new']) < 8 || !preg_match('/\d/', $in['new'])) {
    jsonResponse(['ok'=>false,'msg'=>'New password needs 8+ characters and a number'], 422);
}

$stmt = $pdo->prepare("SELECT password FROM app_user WHERE user_id = ?");
$stmt->execute([$_SESSION['user_id']]);
if (!password_verify($in['current'], $stmt->fetchColumn())) {
    jsonResponse(['ok'=>false,'msg'=>'Current password is incorrect'], 401);
}

$pdo->prepare("UPDATE app_user SET password = ?, must_change_pw = FALSE WHERE user_id = ?")
    ->execute([password_hash($in['new'], PASSWORD_DEFAULT), $_SESSION['user_id']]);

$_SESSION['must_change'] = 0;
logActivity($pdo, 'change_password', 'user', $_SESSION['user_id']);
jsonResponse(['ok'=>true,'msg'=>'Password changed']);
