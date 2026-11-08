<?php
/* POST /api/password.php  action=request_code|confirm_code */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('change_password');
requireMethod('POST');

$in = input();
$userId = (int) $_SESSION['user_id'];
$action = $in['action'] ?? '';

if ($action === 'request_code') {
    required($in, ['current', 'new', 'confirm']);

    if ($in['new'] !== $in['confirm']) {
        jsonResponse(['ok'=>false, 'msg'=>'New passwords do not match'], 422);
    }
    if ($in['current'] === $in['new']) {
        jsonResponse(['ok'=>false, 'msg'=>'New password cannot be the same as your current password'], 422);
    }
    if (strlen($in['new']) < 8 || !preg_match('/\d/', $in['new'])) {
        jsonResponse(['ok'=>false, 'msg'=>'New password needs 8+ characters and a number'], 422);
    }

    $stmt = $pdo->prepare(
        "SELECT u.password, u.email FROM app_user u WHERE u.user_id = ?"
    );
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user || !password_verify($in['current'], $user['password'])) {
        jsonResponse(['ok'=>false, 'msg'=>'Current password is incorrect'], 401);
    }

    $pdo->beginTransaction();
    $recent = $pdo->prepare(
        "SELECT 1 FROM password_change_challenge
         WHERE user_id = ? AND created_at > NOW() - INTERVAL '1 minute'
         FOR UPDATE"
    );
    $recent->execute([$userId]);
    if ($recent->fetchColumn()) {
        $pdo->rollBack();
        jsonResponse(['ok'=>false, 'msg'=>'A code was sent recently. Please wait one minute before requesting another.'], 429);
    }

    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $codeHash = password_hash($code, PASSWORD_DEFAULT);
    $expiresAt = (new DateTimeImmutable('+10 minutes'))->format('Y-m-d H:i:sP');
    $save = $pdo->prepare(
        "INSERT INTO password_change_challenge
             (user_id, new_password_hash, verification_code_hash, attempts, created_at, expires_at)
         VALUES (?, ?, ?, 0, NOW(), ?)
         ON CONFLICT (user_id) DO UPDATE SET
             new_password_hash = EXCLUDED.new_password_hash,
             verification_code_hash = EXCLUDED.verification_code_hash,
             attempts = 0,
             created_at = NOW(),
             expires_at = EXCLUDED.expires_at"
    );
    $save->execute([
        $userId,
        password_hash($in['new'], PASSWORD_DEFAULT),
        $codeHash,
        $expiresAt,
    ]);
    $pdo->commit();

    $sent = sendMailMessage(
        $user['email'],
        'SRAMS password change verification code',
        "Your password change verification code is: {$code}\n\n"
        . "It expires in 10 minutes and can be used once. If you did not request this, "
        . "you can ignore this email; your password has not been changed."
    );
    if (!$sent) {
        $delete = $pdo->prepare(
            "DELETE FROM password_change_challenge
             WHERE user_id = ? AND verification_code_hash = ?"
        );
        $delete->execute([$userId, $codeHash]);
        jsonResponse([
            'ok'=>false,
            'msg'=>'Could not send the verification email. Your password was not changed. Check the server mail configuration and try again.',
        ], 503);
    }

    jsonResponse(['ok'=>true, 'msg'=>'Verification code sent to your account email. It expires in 10 minutes.']);
}

if ($action === 'confirm_code') {
    required($in, ['code']);
    $code = trim((string) $in['code']);
    if (!preg_match('/^\d{6}$/', $code)) {
        jsonResponse(['ok'=>false, 'msg'=>'Enter the 6-digit verification code'], 422);
    }

    $pdo->beginTransaction();
    $stmt = $pdo->prepare(
        "SELECT new_password_hash, verification_code_hash, attempts,
                CASE WHEN expires_at <= NOW() THEN 1 ELSE 0 END AS expired
         FROM password_change_challenge
         WHERE user_id = ?
         FOR UPDATE"
    );
    $stmt->execute([$userId]);
    $challenge = $stmt->fetch();
    if (!$challenge || filter_var($challenge['expired'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
        $pdo->prepare("DELETE FROM password_change_challenge WHERE user_id = ?")->execute([$userId]);
        $pdo->commit();
        jsonResponse(['ok'=>false, 'msg'=>'Verification code expired. Submit your password details again to request a new code.'], 422);
    }

    if ((int) $challenge['attempts'] >= 5) {
        $pdo->prepare("DELETE FROM password_change_challenge WHERE user_id = ?")->execute([$userId]);
        $pdo->commit();
        jsonResponse(['ok'=>false, 'msg'=>'Too many incorrect attempts. Submit your password details again to request a new code.'], 429);
    }

    if (!password_verify($code, $challenge['verification_code_hash'])) {
        $attempts = (int) $challenge['attempts'] + 1;
        if ($attempts >= 5) {
            $pdo->prepare("DELETE FROM password_change_challenge WHERE user_id = ?")->execute([$userId]);
            $pdo->commit();
            jsonResponse(['ok'=>false, 'msg'=>'Incorrect code. The code has been invalidated; request a new one.'], 422);
        }
        $pdo->prepare("UPDATE password_change_challenge SET attempts = ? WHERE user_id = ?")
            ->execute([$attempts, $userId]);
        $pdo->commit();
        jsonResponse(['ok'=>false, 'msg'=>'Incorrect code. Please try again.'], 422);
    }

    $pdo->prepare("UPDATE app_user SET password = ?, must_change_pw = FALSE WHERE user_id = ?")
        ->execute([$challenge['new_password_hash'], $userId]);
    $pdo->prepare("DELETE FROM password_change_challenge WHERE user_id = ?")->execute([$userId]);
    $pdo->commit();

    $_SESSION['must_change'] = 0;
    logActivity($pdo, 'change_password', 'app_user', $userId);
    $sent = notifyUser(
        $pdo,
        $userId,
        'SRAMS password changed',
        "Your SRAMS password was changed successfully. If you did not make this change, contact your system administrator immediately."
    );
    jsonResponse([
        'ok'=>true,
        'emailSent'=>$sent,
        'msg'=>$sent ? 'Password changed successfully.' : 'Password changed, but the security notification email could not be sent.',
    ]);
}

jsonResponse(['ok'=>false, 'msg'=>'Unknown password action'], 400);
