<?php
/* GET  /api/accounts.php  → the account list for the signed-in role
   POST /api/accounts.php  action=create_faculty|grant|revoke|toggle|set_status|delete */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/login_cooldown.php';
requireLogin();

/** Which roles may the signed-in user hand out or take back? */
function grantable(): array {
    $g = [];
    if (can('grant_admin'))            $g[] = 'librarian';
    if (can('grant_crp'))              $g[] = 'crp';
    if (can('grant_program_head'))     $g[] = 'program_head';
    if (can('grant_class_adviser'))    $g[] = 'class_adviser';
    if (can('grant_technical_adviser')) $g[] = 'technical_adviser';
    return $g;
}

function accountRoleRank(string $role): int {
    return [
        'student' => 1,
        'faculty' => 2,
        'class_adviser' => 3,
        'technical_adviser' => 3,
        'program_head' => 4,
        'crp' => 4,
        'librarian' => 5,
    ][$role] ?? 0;
}

/* ---------------- LIST ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $g = grantable();
    if (!$g && !can('toggle_student')) {
        jsonResponse(['ok'=>false,'msg'=>'Your role does not have this permission'], 403);
    }

    $rows = [];

    // Only the librarian manages university-wide admin and program-head roles.
    if (can('grant_admin')) {
        $rows = array_merge($rows, $pdo->query(
            "SELECT u.user_id, a.name, u.email, u.user_role::text AS user_role, a.acc_status,
                    NULL AS stud_status, FALSE AS is_ca, FALSE AS is_ta, NULL AS sec_code,
                    a.prog_id, p.prog_code
             FROM admin_head a
             JOIN app_user u ON u.user_id = a.user_id
             LEFT JOIN program p ON p.prog_id = a.prog_id"
        )->fetchAll());
    }

    // Faculty: everyone who can grant an adviser role needs to see them.
    if (can('grant_class_adviser') || can('grant_technical_adviser') || can('create_faculty') || can('grant_program_head') || can('grant_crp')) {
        $facultySql =
            "SELECT u.user_id, f.name, u.email, u.user_role::text AS user_role, f.acc_status,
                    NULL AS stud_status, f.is_class_adviser AS is_ca,
                    f.is_technical_adviser AS is_ta, NULL AS sec_code, 1 AS is_faculty,
                    f.prog_id, p.prog_code
             FROM faculty f
             JOIN app_user u ON u.user_id = f.user_id
             LEFT JOIN program p ON p.prog_id = f.prog_id";
        $params = [];
        if (($_SESSION['base_role'] ?? '') === 'program_head') {
            $facultySql .= " WHERE f.prog_id = ?";
            $params[] = $_SESSION['prog_id'];
        }
        $facultySql .= " ORDER BY f.name";
        $facultyStmt = $pdo->prepare($facultySql);
        $facultyStmt->execute($params);
        $rows = array_merge($rows, $facultyStmt->fetchAll());
    }

    // Students: a class adviser sees only their own sections.
    if (can('toggle_student') || can('change_student_status') || can('grant_admin')) {
        $sql = "SELECT u.user_id, s.name, u.email, u.user_role::text AS user_role, s.acc_status,
                       s.stud_status, FALSE AS is_ca, FALSE AS is_ta, sec.sec_code, 0 AS is_faculty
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

    // A program head can also have a faculty profile. Keep one dashboard row
    // per login account and combine the profile details used for role display.
    $accountsByUser = [];
    foreach ($rows as $row) {
        $userId = (int) $row['user_id'];
        if (!isset($accountsByUser[$userId])) {
            $accountsByUser[$userId] = $row;
            continue;
        }

        $existing =& $accountsByUser[$userId];
        foreach (['is_ca', 'is_ta', 'is_faculty'] as $flag) {
            $existing[$flag] = filter_var($existing[$flag] ?? false, FILTER_VALIDATE_BOOLEAN)
                || filter_var($row[$flag] ?? false, FILTER_VALIDATE_BOOLEAN);
        }
        foreach (['prog_id', 'prog_code', 'sec_code', 'stud_status'] as $detail) {
            if (($existing[$detail] ?? null) === null && ($row[$detail] ?? null) !== null) {
                $existing[$detail] = $row[$detail];
            }
        }
        unset($existing);
    }
    $rows = array_values($accountsByUser);

    $actorRoleRank = max(
        accountRoleRank($_SESSION['role'] ?? 'student'),
        accountRoleRank($_SESSION['base_role'] ?? 'student')
    );
    $actorUserId = (int) ($_SESSION['user_id'] ?? 0);

    jsonResponse([
        'ok'              => true,
        'grantable'       => $g,
        'canToggle'       => can('toggle_student'),
        'canStatus'       => can('change_student_status'),
        'canFacultyStatus'=> (can('grant_program_head') || can('create_faculty')),
        'canCreate'       => can('create_faculty'),
        'canImport'       => can('upload_class_list'),
        'canFilterProgram'=> can('grant_admin'),
        'canDeleteAccount'=> can('grant_admin'),
        'programId'       => $_SESSION['prog_id'] ?? null,
        'isProgramHead'   => ($_SESSION['base_role'] ?? '') === 'program_head',
        'results'         => array_values(array_filter(array_map(function ($r) use ($g, $actorRoleRank, $actorUserId) {
            $held = [];
            if ($r['user_role'] === 'librarian')    $held[] = 'librarian';
            if ($r['user_role'] === 'program_head') $held[] = 'program_head';
            if ($r['user_role'] === 'crp')          $held[] = 'crp';
            if (filter_var($r['is_ca'], FILTER_VALIDATE_BOOLEAN)) $held[] = 'class_adviser';
            if (filter_var($r['is_ta'], FILTER_VALIDATE_BOOLEAN)) $held[] = 'technical_adviser';

            $labels = ['librarian'=>'Librarian (Admin)','program_head'=>'Program Head',
                       'crp'=>'CRP (Center for Research and Publications)',
                       'class_adviser'=>'Class Adviser','technical_adviser'=>'Technical Adviser',
                       'faculty'=>'Faculty','student'=>'Student'];
            $shown = $held ? implode(', ', array_map(fn($k) => $labels[$k], $held))
                           : ($labels[$r['user_role']] ?? $r['user_role']);

            $targetRoles = array_merge([$r['user_role']], $held);
            $targetRoleRank = max(array_map('accountRoleRank', $targetRoles));
            $isSelf = (int) $r['user_id'] === $actorUserId;
            $manageableRoleKeys = (!$isSelf && $actorRoleRank >= $targetRoleRank)
                ? array_values(array_filter($g, fn($roleKey) =>
                    accountRoleRank($roleKey) >= $targetRoleRank
                    && ($roleKey !== 'crp' || in_array($r['user_role'], ['faculty','crp'], true))))
                : [];

            return [
                'id'       => (int) $r['user_id'],
                'name'     => $r['name'] . ($r['sec_code'] ? ' (' . $r['sec_code'] . ')' : ''),
                'email'    => $r['email'],
                'roles'    => $shown,
                'roleKeys' => $held,
                'baseRole' => $r['user_role'],
                'isSelf' => $isSelf,
                'manageableRoleKeys' => $manageableRoleKeys,
                'programId' => isset($r['prog_id']) ? (int) $r['prog_id'] : null,
                'programCode' => $r['prog_code'] ?? null,
                'accountStatus' => $r['acc_status'],
                'isFaculty' => filter_var($r['is_faculty'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'canResetPassword' => can('grant_admin')
                    && (int) $r['user_id'] !== (int) ($_SESSION['user_id'] ?? 0),
                'active'   => $r['acc_status'] === 'active',
                'studentStatus' => $r['stud_status'],
            ];
        }, $rows), fn($account) => count($account['manageableRoleKeys']) > 0)),
    ]);
}

/* ---------------- MUTATE ---------------- */
requireMethod('POST');
$in     = input();
$action = $in['action'] ?? '';

switch ($action) {

case 'delete':
    requirePermission('grant_admin');
    required($in, ['user_id']);
    $target = filter_var($in['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$target) jsonResponse(['ok'=>false, 'msg'=>'Choose a valid account'], 422);
    if ($target === (int) ($_SESSION['user_id'] ?? 0)) {
        jsonResponse(['ok'=>false, 'msg'=>'You cannot delete your own account'], 400);
    }

    $accountStmt = $pdo->prepare(
        "SELECT u.email, u.user_role::text AS user_role,
                a.admin_id_no, a.acc_status AS admin_status,
                f.fac_id_no, s.stud_id_no
         FROM app_user u
         LEFT JOIN admin_head a ON a.user_id = u.user_id
         LEFT JOIN faculty f ON f.user_id = u.user_id
         LEFT JOIN student s ON s.user_id = u.user_id
         WHERE u.user_id = ?"
    );
    $accountStmt->execute([$target]);
    $account = $accountStmt->fetch();
    if (!$account) jsonResponse(['ok'=>false, 'msg'=>'Account not found'], 404);

    if ($account['user_role'] === 'librarian' && $account['admin_status'] === 'active') {
        $activeAdmins = (int) $pdo->query(
            "SELECT COUNT(*) FROM app_user u JOIN admin_head a ON a.user_id = u.user_id
             WHERE u.user_role = 'librarian' AND a.acc_status = 'active'"
        )->fetchColumn();
        if ($activeAdmins <= 1) {
            jsonResponse(['ok'=>false, 'msg'=>'The last active Librarian account cannot be deleted'], 409);
        }
    }

    try {
        $pdo->beginTransaction();
        // Keep LogCrypt activity rows immutable; analytics rows can drop the
        // account link while retaining aggregate history.
        foreach (['search_log', 'research_view'] as $table) {
            $pdo->prepare("UPDATE {$table} SET user_id = NULL WHERE user_id = ?")->execute([$target]);
        }
        foreach (['receiver_id', 'decided_by'] as $column) {
            $pdo->prepare("UPDATE request SET {$column} = NULL WHERE {$column} = ?")->execute([$target]);
        }
        foreach (['uploaded_by', 'updated_by', 'archived_by'] as $column) {
            $pdo->prepare("UPDATE research_work SET {$column} = NULL WHERE {$column} = ?")->execute([$target]);
        }
        if ($account['stud_id_no'] !== null) {
            // The printed author name remains on each work.
            $pdo->prepare('UPDATE research_author SET stud_id_no = NULL WHERE stud_id_no = ?')
                ->execute([$account['stud_id_no']]);
        }
        if ($account['admin_id_no'] !== null) {
            $pdo->prepare('UPDATE research_agenda SET admin_id_no = NULL WHERE admin_id_no = ?')
                ->execute([$account['admin_id_no']]);
        }

        $pdo->prepare('DELETE FROM app_user WHERE user_id = ?')->execute([$target]);
        logActivity($pdo, 'delete_account', 'user', $target, 'Deleted account ' . $account['email']);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() === '23503') {
            jsonResponse([
                'ok'=>false,
                'msg'=>'This account is still linked to research, advising, or request records. Reassign those records or deactivate the account instead.',
            ], 409);
        }
        jsonResponse(['ok'=>false, 'msg'=>'Could not delete this account'], 500);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonResponse(['ok'=>false, 'msg'=>'Could not delete this account'], 500);
    }

    jsonResponse(['ok'=>true, 'msg'=>'Account deleted successfully']);

case 'create_faculty':
    requirePermission('create_faculty');
    required($in, ['first_name','last_name','email','fac_id_no']);

    $firstName = trim((string) $in['first_name']);
    $middleInitial = trim((string) ($in['middle_initial'] ?? ''));
    $lastName = trim((string) $in['last_name']);
    $email = strtolower(trim((string) $in['email']));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !str_ends_with($email, '@hnu.edu.ph')) {
        jsonResponse(['ok'=>false, 'msg'=>'Use an institutional email ending in @hnu.edu.ph'], 422);
    }
    $firstNameLength = preg_match_all('/./us', $firstName);
    $middleInitialLength = preg_match_all('/./us', $middleInitial);
    $lastNameLength = preg_match_all('/./us', $lastName);
    if ($firstNameLength === false || $middleInitialLength === false || $lastNameLength === false) {
        jsonResponse(['ok'=>false, 'msg'=>'Names must be valid UTF-8 text'], 422);
    }
    if ($firstNameLength > 60 || $lastNameLength > 60 || $middleInitialLength > 2
        || ($middleInitial !== '' && !preg_match('/^\p{L}\.?$/u', $middleInitial))) {
        jsonResponse(['ok'=>false, 'msg'=>'Enter a first and last name, and use at most one letter for the optional middle initial'], 422);
    }
    $middleInitial = $middleInitial === '' ? '' : ' ' . rtrim($middleInitial, '.') . '.';
    $fullName = $lastName . ', ' . $firstName . $middleInitial;
    $fullNameLength = preg_match_all('/./us', $fullName);
    if ($fullNameLength === false || $fullNameLength > 120) {
        jsonResponse(['ok'=>false, 'msg'=>'The combined name is too long'], 422);
    }

    $programId = ($_SESSION['base_role'] ?? '') === 'program_head'
        ? (int) ($_SESSION['prog_id'] ?? 0)
        : (int) ($in['prog_id'] ?? 0);
    if ($programId <= 0) {
        jsonResponse(['ok'=>false,'msg'=>'Assign a program to this account before creating faculty accounts'], 422);
    }

    $temp = bin2hex(random_bytes(6));

    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare(
            "INSERT INTO app_user (email, user_role, password, must_change_pw)
             VALUES (?, 'faculty', ?, TRUE) RETURNING user_id");
        $st->execute([$email, password_hash($temp, PASSWORD_DEFAULT)]);
        $newUserId = (int) $st->fetchColumn();

        $pdo->prepare(
            "INSERT INTO faculty (fac_id_no, name, prog_id, user_id) VALUES (?,?,?,?)"
        )->execute([
            trim($in['fac_id_no']), $fullName,
            $programId,
            $newUserId,
        ]);
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        jsonResponse(['ok'=>false,'msg'=>'That email or faculty ID is already in use'], 409);
    }
    logActivity($pdo, 'create_faculty', 'user', $newUserId, $email);
    $emailSent = notifyUser(
        $pdo,
        $newUserId,
        'Your SRAMS faculty account is ready',
        "Hello " . $fullName . ",\n\n"
        . "A faculty account has been created for you.\n"
        . "Sign-in email: " . $email . "\n"
        . "Temporary password: {$temp}\n\n"
        . "Please sign in using the SRAMS site provided by your institution and change this temporary password immediately."
    );
    jsonResponse([
        'ok'=>true,
        'emailSent'=>$emailSent,
        'msg'=>$emailSent
            ? 'Faculty account created and sign-in details emailed.'
            : 'Faculty account created, but the email could not be sent. The temporary password is shown once below.',
        'temp_password'=>$emailSent ? null : $temp,
    ]);

case 'reset_password':
    requirePermission('grant_admin');
    required($in, ['user_id']);

    $target = (int) $in['user_id'];
    if ($target <= 0 || $target === (int) $_SESSION['user_id']) {
        jsonResponse(['ok'=>false,'msg'=>'Choose another valid account to reset'], 400);
    }

    $temp = bin2hex(random_bytes(12));
    try {
        $pdo->beginTransaction();
        $account = $pdo->prepare(
            "SELECT u.email, COALESCE(a.name, f.name, s.name, u.email) AS name
             FROM app_user u
             LEFT JOIN admin_head a ON a.user_id = u.user_id
             LEFT JOIN faculty f ON f.user_id = u.user_id
             LEFT JOIN student s ON s.user_id = u.user_id
             WHERE u.user_id = ? AND (a.user_id IS NOT NULL OR f.user_id IS NOT NULL OR s.user_id IS NOT NULL)
             FOR UPDATE OF u"
        );
        $account->execute([$target]);
        $user = $account->fetch();
        if (!$user) {
            $pdo->rollBack();
            jsonResponse(['ok'=>false,'msg'=>'Account not found'], 404);
        }

        $pdo->prepare(
            "UPDATE app_user SET password = ?, must_change_pw = TRUE WHERE user_id = ?"
        )->execute([password_hash($temp, PASSWORD_DEFAULT), $target]);
        clearLoginFailures($pdo, $user['email']);
        $pdo->prepare("DELETE FROM password_change_challenge WHERE user_id = ?")->execute([$target]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonResponse(['ok'=>false,'msg'=>'Could not reset this account password'], 500);
    }

    logActivity($pdo, 'reset_account_password', 'user', $target);
    $emailSent = notifyUser(
        $pdo,
        $target,
        'Your SRAMS password was reset',
        "Hello " . $user['name'] . ",\n\n"
        . "An administrator reset your SRAMS password.\n"
        . "Temporary password: {$temp}\n\n"
        . "At your next sign-in, use this temporary password and change it immediately."
    );
    jsonResponse([
        'ok'=>true,
        'emailSent'=>$emailSent,
        'msg'=>$emailSent
            ? 'Password reset; a temporary password was emailed and is shown once below.'
            : 'Password reset; email delivery failed, so the temporary password is shown once below.',
        'temp_password'=>$temp,
    ]);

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

    $targetRole = $pdo->prepare(
        "SELECT u.user_role::text AS base_role,
                (f.user_id IS NOT NULL) AS has_faculty_profile,
                COALESCE(f.is_class_adviser, FALSE) AS is_ca,
                COALESCE(f.is_technical_adviser, FALSE) AS is_ta
         FROM app_user u LEFT JOIN faculty f ON f.user_id = u.user_id
         WHERE u.user_id = ?"
    );
    $targetRole->execute([$target]);
    $targetInfo = $targetRole->fetch();
    if (!$targetInfo) jsonResponse(['ok'=>false,'msg'=>'User account not found'], 404);
    if ($roleKey === 'crp'
        && (($action === 'grant' && ($targetInfo['base_role'] !== 'faculty'
                                      || !filter_var($targetInfo['has_faculty_profile'], FILTER_VALIDATE_BOOLEAN)))
            || ($action === 'revoke' && $targetInfo['base_role'] !== 'crp'))) {
        jsonResponse(['ok'=>false,'msg'=>'CRP can only be granted to a faculty account or revoked from a CRP account'], 422);
    }

    $targetRoles = [$targetInfo['base_role']];
    if (filter_var($targetInfo['is_ca'], FILTER_VALIDATE_BOOLEAN)) $targetRoles[] = 'class_adviser';
    if (filter_var($targetInfo['is_ta'], FILTER_VALIDATE_BOOLEAN)) $targetRoles[] = 'technical_adviser';
    $targetRoleRank = max(array_map('accountRoleRank', $targetRoles));
    $actorRoleRank = max(
        accountRoleRank($_SESSION['role'] ?? 'student'),
        accountRoleRank($_SESSION['base_role'] ?? 'student')
    );
    if ($actorRoleRank < $targetRoleRank) {
        jsonResponse(['ok'=>false,'msg'=>'You cannot manage role assignments for a user with a higher role.'], 403);
    }
    if (accountRoleRank($roleKey) < $targetRoleRank) {
        jsonResponse(['ok'=>false,'msg'=>'You cannot grant or revoke a role below this user’s current role.'], 403);
    }

    if ($roleKey === 'class_adviser' || $roleKey === 'technical_adviser') {
        // Adviser roles are flags on the faculty row.
        $col = $roleKey === 'class_adviser' ? 'is_class_adviser' : 'is_technical_adviser';
        $sql = "UPDATE faculty SET $col = ? WHERE user_id = ?";
        $params = [$action === 'grant' ? 'true' : 'false', $target];
        if (($_SESSION['base_role'] ?? '') === 'program_head') {
            $sql .= " AND prog_id = ?";
            $params[] = $_SESSION['prog_id'];
        }
        $update = $pdo->prepare($sql);
        $update->execute($params);
        if ($update->rowCount() !== 1) {
            jsonResponse(['ok'=>false,'msg'=>'Faculty account not found in your program'], 404);
        }
    } else {
        // Librarian and program head are base roles on the user row.
        $newRole = $action === 'grant' ? $roleKey : 'faculty';
        $update = $pdo->prepare("UPDATE app_user SET user_role = ? WHERE user_id = ?");
        $update->execute([$newRole, $target]);
        if ($update->rowCount() !== 1) {
            jsonResponse(['ok'=>false,'msg'=>'User account not found'], 404);
        }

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
                $profilePrefix = $roleKey === 'crp' ? 'CRP-' : 'PH-';
                $pdo->prepare(
                    "INSERT INTO admin_head (admin_id_no, name, admin_email, prog_id, user_id)
                     VALUES (?,?,?,?,?)"
                )->execute([$profilePrefix . str_pad((string) $target, 4, '0', STR_PAD_LEFT),
                            $i['name'], $i['email'], $i['prog_id'], $target]);
            }
        }
    }
    logActivity($pdo, $action . '_role', 'user', $target, $roleKey);
    $verb = $action === 'grant' ? 'granted' : 'revoked';
    $emailSent = notifyUser(
        $pdo,
        $target,
        'SRAMS account role updated',
        "A system administrator has {$verb} the " . str_replace('_', ' ', $roleKey)
        . " role on your SRAMS account."
    );
    jsonResponse(['ok'=>true,
        'emailSent'=>$emailSent,
        'msg' => ucfirst($verb) . ' ' . str_replace('_',' ',$roleKey)
            . ($emailSent ? '; user notified.' : '; email notification could not be sent.')]);

case 'toggle':
    requirePermission('toggle_student');
    $target = (int) $in['user_id'];
    $status = !empty($in['active']) ? 'active' : 'inactive';
    $update = $pdo->prepare("UPDATE student SET acc_status = ? WHERE user_id = ?");
    $update->execute([$status, $target]);
    if ($update->rowCount() !== 1) {
        jsonResponse(['ok'=>false,'msg'=>'Student account not found'], 404);
    }
    logActivity($pdo, 'set_account_' . $status, 'user', $target);
    $emailSent = notifyUser(
        $pdo,
        $target,
        'SRAMS student account status updated',
        'Your SRAMS account has been ' . ($status === 'active' ? 'activated.' : 'deactivated.')
    );
    jsonResponse([
        'ok'=>true,
        'emailSent'=>$emailSent,
        'msg'=>($status === 'active' ? 'Account activated' : 'Account deactivated')
            . ($emailSent ? '; user notified.' : '; email notification could not be sent.'),
    ]);

case 'set_status':
    $target = (int) ($in['user_id'] ?? 0);
    $status = trim((string) ($in['status'] ?? ''));

    // 1. If updating a student's enrollment status
    if (can('change_student_status') && in_array($status, ['enrolled','graduated','on_leave','dropped'], true)) {
        $update = $pdo->prepare("UPDATE student SET stud_status = ? WHERE user_id = ?");
        $update->execute([$status, $target]);
        if ($update->rowCount() !== 1) {
            jsonResponse(['ok'=>false,'msg'=>'Student account not found'], 404);
        }
        logActivity($pdo, 'change_student_status', 'user', $target, $status);
        $emailSent = notifyUser(
            $pdo,
            $target,
            'SRAMS student status updated',
            'Your student status has been changed to ' . str_replace('_', ' ', $status) . '.'
        );
        jsonResponse([
            'ok'=>true,
            'emailSent'=>$emailSent,
            'msg'=>'Student status changed to ' . str_replace('_',' ',$status)
                . ($emailSent ? '; user notified.' : '; email notification could not be sent.'),
        ]);
    }

    // 2. If updating a faculty account status (Active, Inactive, Retired) - matches Activity Diagram
    if ((can('grant_program_head') || can('create_faculty')) && in_array($status, ['active','inactive','retired'], true)) {
        $eligibleFrom = $status === 'active' ? ['inactive', 'retired'] : ['active'];
        $placeholders = implode(',', array_fill(0, count($eligibleFrom), '?'));
        $sql = "UPDATE faculty SET acc_status = ?
                WHERE user_id = ? AND acc_status IN ($placeholders)";
        $params = array_merge([$status, $target], $eligibleFrom);
        if (($_SESSION['base_role'] ?? '') === 'program_head') {
            $sql .= " AND prog_id = ?";
            $params[] = $_SESSION['prog_id'];
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        if ($st->rowCount() !== 1) {
            jsonResponse(['ok'=>false, 'msg'=>'That faculty member is not eligible or is outside your program'], 422);
        }
        logActivity($pdo, 'set_faculty_status', 'user', $target, $status);
        $emailSent = notifyUser(
            $pdo,
            $target,
            'SRAMS faculty account status updated',
            'Your faculty account status has been changed to ' . ucfirst($status) . '.'
        );
        jsonResponse([
            'ok'=>true,
            'emailSent'=>$emailSent,
            'msg'=>'Faculty account status updated to ' . ucfirst($status)
                . ($emailSent ? '; user notified.' : '; email notification could not be sent.'),
        ]);
    }

    jsonResponse(['ok'=>false, 'msg'=>'Invalid or unauthorized status update'], 422);

}

jsonResponse(['ok'=>false,'msg'=>'Unknown action'], 400);
