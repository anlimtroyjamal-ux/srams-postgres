<?php

function loginCooldownSeconds(PDO $pdo, string $email): int {
    $stmt = $pdo->prepare(
        "SELECT GREATEST(0, CEIL(EXTRACT(EPOCH FROM cooldown_until - clock_timestamp())))::bigint
         FROM login_attempt WHERE email_key = ?"
    );
    $stmt->execute([hash('sha256', $email)]);
    return (int) $stmt->fetchColumn();
}

/** Count an incorrect password if the cooldown is inactive. Return whether sign-in is paused. */
function recordLoginFailure(PDO $pdo, string $email): bool {
    $stmt = $pdo->prepare(
        "INSERT INTO login_attempt (email_key, failed_attempts)
         VALUES (?, 1)
         ON CONFLICT (email_key) DO UPDATE
         SET failed_attempts = login_attempt.failed_attempts + 1,
             cooldown_until = CASE WHEN login_attempt.failed_attempts >= 4
                 THEN clock_timestamp() + (login_attempt.failed_attempts - 3) * INTERVAL '1 minute'
             END
         WHERE login_attempt.cooldown_until IS NULL OR login_attempt.cooldown_until <= clock_timestamp()
         RETURNING failed_attempts"
    );
    $stmt->execute([hash('sha256', $email)]);
    $attempts = $stmt->fetchColumn();
    return $attempts === false || (int) $attempts >= 5;
}

function clearLoginFailures(PDO $pdo, string $email): void {
    $stmt = $pdo->prepare("DELETE FROM login_attempt WHERE email_key = ?");
    $stmt->execute([hash('sha256', $email)]);
}
