<?php
/* GET /api/request_history.php — complete view-request history for analytics users */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/analytics_filters.php';
requirePermission('view_dashboard');

try {
    $filters = parseAnalyticsFilters($_GET, 'active', true);
} catch (InvalidArgumentException $e) {
    jsonResponse(['ok'=>false, 'msg'=>$e->getMessage()], 422);
}

$canViewAll = can('archive_research') || can('grant_program_head')
    || ($_SESSION['base_role'] ?? '') === 'crp';
$conditions = ['1=1'];
$params = [];
appendAnalyticsWorkConditions($filters, $conditions, $params);
appendAnalyticsCatalogConditions($filters, $conditions, $params);
appendAnalyticsRequestDateConditions($filters, $conditions, $params);
if (!$canViewAll) {
    $conditions[] = '(rw.CA_id_no = ? OR rw.TA_id_no = ?)';
    array_push($params, $_SESSION['id_no'] ?? '', $_SESSION['id_no'] ?? '');
}

$sql = "SELECT r.request_id, r.req_status::text AS req_status,
               r.request_date, r.decided_date, r.purpose, r.decision_note, r.access_expires,
               rw.research_title,
               COALESCE(sender_student.name, sender_faculty.name, sender_admin.name, sender.email) AS requester,
               sender.email AS requester_email,
               COALESCE(receiver_faculty.name, receiver_admin.name, receiver_student.name, receiver.email, 'Not assigned') AS sent_to,
               receiver.email AS sent_to_email,
               COALESCE(decider_faculty.name, decider_admin.name, decider_student.name, decider.email) AS decider,
               decider.email AS decider_email
        FROM request r
        JOIN research_work rw ON rw.research_id = r.research_id
        JOIN program p ON p.prog_id = rw.prog_id
        JOIN department d ON d.dept_id = p.dept_id
        JOIN college c ON c.college_id = d.college_id
        JOIN app_user sender ON sender.user_id = r.sender_id
        LEFT JOIN student sender_student ON sender_student.user_id = sender.user_id
        LEFT JOIN faculty sender_faculty ON sender_faculty.user_id = sender.user_id
        LEFT JOIN admin_head sender_admin ON sender_admin.user_id = sender.user_id
        LEFT JOIN app_user receiver ON receiver.user_id = r.receiver_id
        LEFT JOIN faculty receiver_faculty ON receiver_faculty.user_id = receiver.user_id
        LEFT JOIN admin_head receiver_admin ON receiver_admin.user_id = receiver.user_id
        LEFT JOIN student receiver_student ON receiver_student.user_id = receiver.user_id
        LEFT JOIN app_user decider ON decider.user_id = r.decided_by
        LEFT JOIN faculty decider_faculty ON decider_faculty.user_id = decider.user_id
        LEFT JOIN admin_head decider_admin ON decider_admin.user_id = decider.user_id
        LEFT JOIN student decider_student ON decider_student.user_id = decider.user_id
        WHERE " . implode(' AND ', $conditions) . "
        ORDER BY r.request_date DESC, r.request_id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$formatDate = static fn($value) => $value ? date('M j, Y · g:i A', strtotime($value)) : null;

jsonResponse([
    'ok' => true,
    'results' => array_map(fn($r) => [
        'id' => (int) $r['request_id'],
        'title' => $r['research_title'],
        'purpose' => $r['purpose'],
        'requester' => $r['requester'],
        'requesterEmail' => $r['requester_email'],
        'sentTo' => $r['sent_to'],
        'sentToEmail' => $r['sent_to_email'],
        'status' => $r['req_status'],
        'requestedAt' => $formatDate($r['request_date']),
        'decider' => $r['decider'],
        'deciderEmail' => $r['decider_email'],
        'decidedAt' => $formatDate($r['decided_date']),
        'decisionNote' => $r['decision_note'],
        'accessExpires' => $formatDate($r['access_expires']),
    ], $stmt->fetchAll()),
]);
