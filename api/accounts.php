<?php
/* GET  /api/accounts.php  → the account list for the signed-in role
   POST /api/accounts.php  action=create_faculty|grant|revoke|toggle|set_status */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requireLogin();

/** Which roles may the signed-in user hand out or take back? */
function grantable(): array {
    $g = [];
    if (can('grant_admin'))             $g[] = 'librarian';
    if (can('grant_program_head'))      $g[] = 'program_head';
    if (can('grant_class_adviser'))     $g[] = 'class_adviser';
    if (can('grant_technical_adviser')) $g[] = 'technical_adviser';
    return $g;
}

/* ---------------- LIST ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $g = grantable();
    if (!$g && !can('toggle_student')) {
        jsonResponse(['ok'=>false,'msg'=>'Your role does not have this permission'], 403);
    }

    $rows = [];

    // Admins and program heads appear only to whoever can grant those roles.
    if (can('grant_admin') || can('grant_program_head')) {
        $rows = array_merge($rows, $pdo->query(
            "SELECT u.user_id, a.name, u.email, u.user_role::text AS user_role, a.acc_status,
                    NULL AS stud_status, FALSE AS is_ca, FALSE AS is_ta, NULL AS sec_code
             FROM admin_head a JOIN app_user u ON u.user_id = a.user_id"
        )->fetchAll());
    }

    // Faculty: everyone who can grant an adviser role needs to see them.
    if (can('grant_class_adviser') || can('grant_technical_adviser') || can('create_faculty')) {
        $rows = array_merge($rows, $pdo->query(
            "SELECT u.user_id, f.name, u.email, u.user_role::text AS user_role, f.acc_status,
                    NULL AS stud_status, f.is_class_adviser AS is_ca,
                    f.is_technical_adviser AS is_ta, NULL AS sec_code
             FROM faculty f JOIN app_user u ON u.user_id = f.user_id"
        )->fetchAll());
    }

    // Students: a class adviser sees only their own sections.
    if (can('toggle_student') || can('change_student_status')) {
        $sql = "SELECT u.user_id, s.name, u.email, u.user_role::text AS user_role, s.acc_status,
                       s.stud_status, FALSE AS is_ca, FALSE AS is_ta, sec.sec_code
                FROM student s
                JOIN app_user u        ON u.user_id = s.user_id
                LEFT JOIN section sec ON sec.sec_id = s.sec_id";
        $params = [];
        if (!can('grant_program_head')) {           // a class adviser, not an admin
            $sql .= " WHERE sec.CA_id_no = ?";
            $params[] = $_SESSION['id_no'];
        }
        $sql .= " ORDER BY s.name LIMIT 300";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $rows = array_merge($rows, $st->fetchAll());
    }

    jsonResponse([
        'ok'        => true,
        'grantable' => $g,
        'canToggle' => can('toggle_student'),
        'canStatus' => can('change_student_status'),
        'canCreate' => can('create_faculty'),
        'canImport' => can('upload_class_list'),
        'results'   => array_map(function ($r) {
            $held = [];
            if ($r['user_role'] === 'librarian')    $held[] = 'librarian';
            if ($r['user_role'] === 'program_head') $held[] = 'program_head';
            if (filter_var($r['is_ca'], FILTER_VALIDATE_BOOLEAN)) $held[] = 'class_adviser';
            if (filter_var($r['is_ta'], FILTER_VALIDATE_BOOLEAN)) $held[] = 'technical_adviser';

            $labels = ['librarian'=>'Librarian (Admin)','program_head'=>'Program Head',
                       'class_adviser'=>'Class Adviser','technical_adviser'=>'Technical Adviser',
                       'faculty'=>'Faculty','student'=>'Student','crp'=>'CRP'];
            $shown = $held ? implode(', ', array_map(fn($k) => $labels[$k], $held))
                           : ($labels[$r['user_role']] ?? $r['user_role']);

            return [
                'id'       => (int) $r['user_id'],
                'name'     => $r['name'] . ($r['sec_code'] ? ' (' . $r['sec_code'] . ')' : ''),
                'email'    => $r['email'],
                'roles'    => $shown,
                'roleKeys' => $held,
                'baseRole' => $r['user_role'],
                'active'   => $r['acc_status'] === 'active',
                'studentStatus' => $r['stud_status'],
            ];
        }, $rows),
    ]);
}

/* ---------------- MUTATE ---------------- */
requireMethod('POST');
$in     = input();
$action = $in['action'] ?? '';

switch ($action) {

case 'create_faculty':
    requirePermission('create_faculty');
    required($in, ['name','email','fac_id_no']);
    $temp = bin2hex(random_bytes(4));
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare(
            "INSERT INTO app_user (email, user_role, password, must_change_pw)
             VALUES (?, 'faculty', ?, TRUE) RETURNING user_id");
        $st->execute([trim($in['email']), password_hash($temp, PASSWORD_DEFAULT)]);
        $newUserId = (int) $st->fetchColumn();

        $pdo->prepare(
            "INSERT INTO faculty (fac_id_no, name, prog_id, user_id) VALUES (?,?,?,?)"
        )->execute([
            trim($in['fac_id_no']), trim($in['name']),
            !empty($in['prog_id']) ? (int) $in['prog_id'] : $_SESSION['prog_id'],
            $newUserId,
        ]);
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        jsonResponse(['ok'=>false,'msg'=>'That email or faculty ID is already in use'], 409);
    }
    logActivity($pdo, 'create_faculty', 'user', $newUserId, trim($in['email']));
    jsonResponse(['ok'=>true,'msg'=>'Faculty account created','temp_password'=>$temp]);

case 'grant':
case 'revoke':
    required($in, ['user_id','role_key']);
    $roleKey = $in['role_key'];
    if (!in_array($roleKey, grantable(), true)) {
        jsonResponse(['ok'=>false,'msg'=>'You cannot assign that role'], 403);
    }
    $target = (int) $in['user_id'];
    if ($target === (int) $_SESSION['user_id']) {
        jsonResponse(['ok'=>false,'msg'=>'You cannot change your own role'], 400);
    }

    if ($roleKey === 'class_adviser' || $roleKey === 'technical_adviser') {
        // Adviser roles are flags on the faculty row.
        $col = $roleKey === 'class_adviser' ? 'is_class_adviser' : 'is_technical_adviser';
        $pdo->prepare("UPDATE faculty SET $col = ? WHERE user_id = ?")
            ->execute([$action === 'grant' ? 'true' : 'false', $target]);
    } else {
        // Librarian and program head are base roles on the user row.
        $newRole = $action === 'grant' ? $roleKey : 'faculty';
        $pdo->prepare("UPDATE app_user SET user_role = ? WHERE user_id = ?")
            ->execute([$newRole, $target]);

        // Promoting someone needs an admin_head profile row to exist.
        if ($action === 'grant') {
            $has = $pdo->prepare("SELECT 1 FROM admin_head WHERE user_id = ?");
            $has->execute([$target]);
            if (!$has->fetchColumn()) {
                $info = $pdo->prepare(
                    "SELECT u.email, COALESCE(f.name, u.email) AS name, f.prog_id
                     FROM app_user u LEFT JOIN faculty f ON f.user_id = u.user_id
                     WHERE u.user_id = ?");
                $info->execute([$target]);
                $i = $info->fetch();
                $pdo->prepare(
                    "INSERT INTO admin_head (admin_id_no, name, admin_email, prog_id, user_id)
                     VALUES (?,?,?,?,?)"
                )->execute(['PH-' . str_pad((string) $target, 4, '0', STR_PAD_LEFT),
                            $i['name'], $i['email'], $i['prog_id'], $target]);
            }
        }
    }
    logActivity($pdo, $action . '_role', 'user', $target, $roleKey);
    jsonResponse(['ok'=>true,
        'msg' => ($action === 'grant' ? 'Granted ' : 'Revoked ') . str_replace('_',' ',$roleKey)]);

case 'toggle':
    requirePermission('toggle_student');
    $target = (int) $in['user_id'];
    $status = !empty($in['active']) ? 'active' : 'inactive';
    $pdo->prepare("UPDATE student SET acc_status = ? WHERE user_id = ?")->execute([$status, $target]);
    logActivity($pdo, 'set_account_' . $status, 'user', $target);
    jsonResponse(['ok'=>true,'msg'=> $status === 'active' ? 'Account activated' : 'Account deactivated']);

case 'set_status':
    requirePermission('change_student_status');
    $allowed = ['enrolled','graduated','on_leave','dropped'];
    if (!in_array($in['status'] ?? '', $allowed, true)) {
        jsonResponse(['ok'=>false,'msg'=>'Invalid student status'], 422);
    }
    $pdo->prepare("UPDATE student SET stud_status = ? WHERE user_id = ?")
        ->execute([$in['status'], (int) $in['user_id']]);
    logActivity($pdo, 'change_student_status', 'user', (int) $in['user_id'], $in['status']);
    jsonResponse(['ok'=>true,'msg'=>'Status changed to ' . str_replace('_',' ',$in['status'])]);
}

jsonResponse(['ok'=>false,'msg'=>'Unknown action'], 400);
