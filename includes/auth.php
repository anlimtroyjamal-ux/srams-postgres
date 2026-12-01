<?php
/* ============================================================
   SRAMS — session, effective role, and permission checks
   ============================================================ */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';

/**
 * The base role lives on the user row. A faculty member who has been granted
 * an adviser role acts under that role instead, which is how the ERD ties
 * Class Adviser and Technical Adviser back to the Faculty table.
 */
function effectiveRole(PDO $pdo, int $userId): string {
    $stmt = $pdo->prepare(
        "SELECT u.user_role::text AS user_role,
                COALESCE(f.is_class_adviser, FALSE)     AS is_class_adviser,
                COALESCE(f.is_technical_adviser, FALSE) AS is_technical_adviser
         FROM app_user u LEFT JOIN faculty f ON f.user_id = u.user_id
         WHERE u.user_id = ?"
    );
    $stmt->execute([$userId]);
    $r = $stmt->fetch();
    if (!$r) return 'student';
    // CRP is a dedicated review role, even when the faculty member also has
    // adviser flags on their faculty profile.
    if ($r['user_role'] === 'crp') return 'crp';
    if (filter_var($r['is_class_adviser'], FILTER_VALIDATE_BOOLEAN))     return 'class_adviser';
    if (filter_var($r['is_technical_adviser'], FILTER_VALIDATE_BOOLEAN)) return 'technical_adviser';
    return $r['user_role'];
}

/** All permission keys for a role, read from role_permission. */
function loadPermissions(PDO $pdo, string $role): array {
    $stmt = $pdo->prepare("SELECT permission_key FROM role_permission WHERE user_role = ?::role_type");
    $stmt->execute([$role]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/** The profile row (admin_head, faculty, or student) for the signed-in user. */
function loadProfile(PDO $pdo, int $userId, string $baseRole): array {
    if (in_array($baseRole, ['librarian', 'program_head', 'crp'], true)) {
        $stmt = $pdo->prepare(
            "SELECT admin_id_no AS id_no, name, prog_id, NULL AS sec_id
             FROM admin_head WHERE user_id = ?");
    } elseif ($baseRole === 'student') {
        $stmt = $pdo->prepare(
            "SELECT stud_id_no AS id_no, name, NULL AS prog_id, sec_id
             FROM student WHERE user_id = ?");
    } else {
        $stmt = $pdo->prepare(
            "SELECT fac_id_no AS id_no, name, prog_id, NULL AS sec_id
             FROM faculty WHERE user_id = ?");
    }
    $stmt->execute([$userId]);
    return $stmt->fetch() ?: ['id_no' => null, 'name' => 'User', 'prog_id' => null, 'sec_id' => null];
}

function isApiRequest(): bool {
    return str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/');
}

function isLoggedIn(): bool { return isset($_SESSION['user_id']); }

function requireLogin(): void {
    if (!isLoggedIn()) {
        if (isApiRequest()) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'msg' => 'Session expired']);
            exit;
        }
        header('Location: index.php');
        exit;
    }

    // Account deletion must also invalidate any sessions that were already open.
    static $verifiedUserIds = [];
    $userId = (int) $_SESSION['user_id'];
    if (!isset($verifiedUserIds[$userId])) {
        global $pdo;
        $stmt = $pdo->prepare('SELECT 1 FROM app_user WHERE user_id = ?');
        $stmt->execute([$userId]);
        if (!$stmt->fetchColumn()) {
            $_SESSION = [];
            session_destroy();
            if (isApiRequest()) {
                http_response_code(401);
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'msg' => 'This account no longer exists']);
                exit;
            }
            header('Location: index.php');
            exit;
        }
        $verifiedUserIds[$userId] = true;
    }

    // Role permissions may be changed by a migration or another admin while
    // this session is open. Refresh them so newly granted permissions (such as
    // CRP assignment) appear without requiring a fresh login.
    $_SESSION['permissions'] = loadPermissions($GLOBALS['pdo'], (string) ($_SESSION['role'] ?? 'student'));
}

function can(string $key): bool {
    return in_array($key, $_SESSION['permissions'] ?? [], true);
}

function requirePermission(string $key): void {
    requireLogin();
    if (!can($key)) {
        if (isApiRequest()) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'msg' => 'Your role does not have this permission']);
            exit;
        }
        http_response_code(403);
        die('403 — You do not have permission to view this page.');
    }
}

/** Write one line to activity_log. Called after every state change. */
function logActivity(PDO $pdo, string $action, ?string $entityType = null,
                     ?int $entityId = null, ?string $details = null): void {
    $pdo->prepare(
        "INSERT INTO activity_log (user_id, action, entity_type, entity_id, details, ip_address)
         VALUES (?,?,?,?,?,?)"
    )->execute([
        $_SESSION['user_id'] ?? null, $action, $entityType, $entityId,
        $details, $_SERVER['REMOTE_ADDR'] ?? null,
    ]);
}

function jsonResponse($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}
