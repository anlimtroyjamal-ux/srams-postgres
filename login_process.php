<?php
/* ============================================================
   SRAMS — verifies the sign-in form and builds the session
   ============================================================ */
require_once __DIR__ . '/includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }

$email    = trim($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';

if ($email === '' || $password === '') { header('Location: index.php?error=empty'); exit; }

$stmt = $pdo->prepare("SELECT user_id, email, password, user_role::text AS user_role, must_change_pw
                       FROM app_user WHERE email = ? LIMIT 1");
$stmt->execute([$email]);
$u = $stmt->fetch();

// The same message for a wrong email and a wrong password, so the form does
// not reveal which accounts exist.
if (!$u || !password_verify($password, $u['password'])) {
    logActivity($pdo, 'login_failed', 'user', null, 'Attempt for ' . $email);
    header('Location: index.php?error=invalid');
    exit;
}

$role    = effectiveRole($pdo, (int) $u['user_id']);
$profile = loadProfile($pdo, (int) $u['user_id'], $u['user_role']);

// A deactivated profile cannot sign in even with the right password.
$statusStmt = $pdo->prepare(
    "SELECT COALESCE(a.acc_status, f.acc_status, s.acc_status, 'active')::text
     FROM app_user u
     LEFT JOIN admin_head a ON a.user_id = u.user_id
     LEFT JOIN faculty    f ON f.user_id = u.user_id
     LEFT JOIN student    s ON s.user_id = u.user_id
     WHERE u.user_id = ?"
);
$statusStmt->execute([$u['user_id']]);
if ($statusStmt->fetchColumn() !== 'active') {
    header('Location: index.php?error=inactive');
    exit;
}

session_regenerate_id(true);                    // blocks session fixation

$_SESSION['user_id']     = (int) $u['user_id'];
$_SESSION['email']       = $u['email'];
$_SESSION['base_role']   = $u['user_role'];
$_SESSION['role']        = $role;
$_SESSION['permissions'] = loadPermissions($pdo, $role);
$_SESSION['name']        = $profile['name'];
$_SESSION['id_no']       = $profile['id_no'];
$_SESSION['prog_id']     = $profile['prog_id'] ?? null;
$_SESSION['sec_id']      = $profile['sec_id'] ?? null;
$_SESSION['must_change'] = filter_var($u['must_change_pw'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

$pdo->prepare("UPDATE app_user SET last_login = NOW() WHERE user_id = ?")->execute([$u['user_id']]);
logActivity($pdo, 'login_success', 'user', (int) $u['user_id'], 'as ' . $role);

header('Location: dashboard.php');
exit;
