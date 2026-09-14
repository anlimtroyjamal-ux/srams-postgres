<?php
/* GET /api/logs.php?filter=all|research|access|account */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('view_logs');

$groups = [
    'research' => ['upload_research','update_research','restore_research'],
    'access'   => ['restrict_research','unrestrict_research','archive_research',
                   'accepted_request','rejected_request','request_view',
                   'open_file','blocked_file_access'],
    'account'  => ['grant_role','revoke_role','create_faculty','upload_class_list',
                   'set_account_active','set_account_inactive','change_student_status',
                   'create_agenda','update_agenda','archive_agenda','restore_agenda',
                   'login_success','login_failed','logout','change_password'],
];
$filter = $_GET['filter'] ?? 'all';

$sql = "SELECT l.action, l.details, l.log_date,
               COALESCE(a.name, f.name, s.name, u.email, 'system') AS actor
        FROM activity_log l
        LEFT JOIN app_user u        ON u.user_id = l.user_id
        LEFT JOIN admin_head a  ON a.user_id = u.user_id
        LEFT JOIN faculty f     ON f.user_id = u.user_id
        LEFT JOIN student s     ON s.user_id = u.user_id";
$params = [];
if (isset($groups[$filter])) {
    $marks  = implode(',', array_fill(0, count($groups[$filter]), '?'));
    $sql   .= " WHERE l.action IN ($marks)";
    $params = $groups[$filter];
}
$sql .= " ORDER BY l.log_date DESC LIMIT 120";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$red  = ['restrict_research','archive_research','rejected_request',
         'login_failed','blocked_file_access','revoke_role'];
$gold = ['create_agenda','update_agenda','archive_agenda','upload_class_list','grant_role'];

jsonResponse(['ok'=>true, 'results' => array_map(fn($r) => [
    'time'  => date('M j · h:i A', strtotime($r['log_date'])),
    'dot'   => in_array($r['action'], $red, true) ? 'red'
             : (in_array($r['action'], $gold, true) ? 'gold' : ''),
    'actor' => $r['actor'],
    'text'  => str_replace('_', ' ', $r['action']) . ($r['details'] ? ' — ' . $r['details'] : ''),
], $stmt->fetchAll())]);
