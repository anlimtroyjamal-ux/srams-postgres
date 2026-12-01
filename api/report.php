<?php
/* GET /api/report.php?scope=all|program|agenda|requests — filtered CSV download */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/analytics_filters.php';
requirePermission('view_dashboard');

$scope = $_GET['scope'] ?? 'all';
if (!in_array($scope, ['all', 'program', 'agenda', 'requests'], true)) {
    jsonResponse(['ok'=>false, 'msg'=>'Choose a valid report scope.'], 422);
}
try {
    $filters = parseAnalyticsFilters($_GET, 'all', true);
} catch (InvalidArgumentException $e) {
    jsonResponse(['ok'=>false, 'msg'=>$e->getMessage()], 422);
}

$canViewAll = can('archive_research') || can('grant_program_head')
    || ($_SESSION['base_role'] ?? '') === 'crp';
$idNo = $_SESSION['id_no'] ?? '';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="srams_' . $scope . '_' . date('Ymd') . '.csv"');
$out = fopen('php://output', 'w');

switch ($scope) {

case 'program':
    fputcsv($out, ['Program', 'Research outputs', 'Restricted', 'Total views']);
    $joinConditions = ['rw.prog_id = p.prog_id'];
    $joinParams = [];
    appendAnalyticsWorkConditions($filters, $joinConditions, $joinParams);
    if (!$canViewAll) {
        $joinConditions[] = '(rw.CA_id_no = ? OR rw.TA_id_no = ?)';
        array_push($joinParams, $idNo, $idNo);
    }

    $catalogConditions = [];
    $catalogParams = [];
    appendAnalyticsCatalogConditions($filters, $catalogConditions, $catalogParams);
    $sql = "SELECT p.prog_code, p.prog_name, COUNT(rw.research_id) AS n,
                   COUNT(rw.research_id) FILTER (WHERE rw.access_status='restricted') AS r,
                   COALESCE(SUM(rw.view_count),0) AS v
            FROM program p
            JOIN department d ON d.dept_id = p.dept_id
            JOIN college c ON c.college_id = d.college_id
            LEFT JOIN research_work rw ON " . implode(' AND ', $joinConditions);
    if ($catalogConditions) $sql .= ' WHERE ' . implode(' AND ', $catalogConditions);
    $sql .= ' GROUP BY p.prog_id, p.prog_code, p.prog_name ORDER BY n DESC, p.prog_code';
    $st = $pdo->prepare($sql);
    $st->execute(array_merge($joinParams, $catalogParams));
    foreach ($st->fetchAll() as $row) {
        fputcsv($out, [$row['prog_code'] . ' — ' . $row['prog_name'], $row['n'], (int) $row['r'], $row['v']]);
    }
    break;

case 'agenda':
    fputcsv($out, ['Research agenda', 'Archive status', 'Approval status', 'Tagged outputs']);
    $workConditions = ['1=1'];
    $workParams = [];
    appendAnalyticsWorkConditions($filters, $workConditions, $workParams);
    appendAnalyticsCatalogConditions($filters, $workConditions, $workParams);
    if (!$canViewAll) {
        $workConditions[] = '(rw.CA_id_no = ? OR rw.TA_id_no = ?)';
        array_push($workParams, $idNo, $idNo);
    }
    $matchingWorks = "SELECT rw.research_id
                      FROM research_work rw
                      JOIN program p ON p.prog_id = rw.prog_id
                      JOIN department d ON d.dept_id = p.dept_id
                      JOIN college c ON c.college_id = d.college_id
                      WHERE " . implode(' AND ', $workConditions);
    $sql = "SELECT ra.agenda_title, ra.agenda_status, ra.approval_status,
                   COUNT(DISTINCT matching.research_id) AS n
            FROM research_agenda ra
            LEFT JOIN research_agenda_tag rt ON rt.agenda_id = ra.agenda_id
            LEFT JOIN (" . $matchingWorks . ") matching ON matching.research_id = rt.research_id
            GROUP BY ra.agenda_id, ra.agenda_title, ra.agenda_status, ra.approval_status
            ORDER BY n DESC, ra.agenda_title";
    $st = $pdo->prepare($sql);
    $st->execute($workParams);
    foreach ($st->fetchAll() as $row) {
        fputcsv($out, [$row['agenda_title'], $row['agenda_status'], $row['approval_status'], $row['n']]);
    }
    break;

case 'requests':
    fputcsv($out, [
        'Request ID', 'Research output', 'Purpose', 'Requested by', 'Requester email',
        'Sent to', 'Recipient email', 'Decision', 'Requested',
        'Decided by', 'Decision maker email', 'Decided',
        'Decision note', 'Access expires',
    ]);
    $conditions = ['1=1'];
    $params = [];
    appendAnalyticsWorkConditions($filters, $conditions, $params);
    appendAnalyticsCatalogConditions($filters, $conditions, $params);
    appendAnalyticsRequestDateConditions($filters, $conditions, $params);
    if (!$canViewAll) {
        $conditions[] = '(rw.CA_id_no = ? OR rw.TA_id_no = ?)';
        array_push($params, $idNo, $idNo);
    }
    $sql = "SELECT r.request_id, rw.research_title, r.purpose,
                   COALESCE(sender_student.name, sender_faculty.name, sender_admin.name, sender.email) AS requester,
                   sender.email AS requester_email,
                   COALESCE(receiver_faculty.name, receiver_admin.name, receiver_student.name, receiver.email, 'Not assigned') AS sent_to,
                   receiver.email AS recipient_email,
                   r.req_status::text AS req_status, r.request_date,
                   COALESCE(decider_faculty.name, decider_admin.name, decider_student.name, decider.email) AS decider,
                   decider.email AS decider_email, r.decided_date, r.decision_note, r.access_expires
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
            WHERE " . implode(' AND ', $conditions) . '
            ORDER BY r.request_date DESC, r.request_id DESC';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    foreach ($st->fetchAll() as $row) {
        fputcsv($out, [
            $row['request_id'], $row['research_title'], $row['purpose'], $row['requester'], $row['requester_email'],
            $row['sent_to'], $row['recipient_email'], $row['req_status'], $row['request_date'],
            $row['decider'],
            $row['decider_email'], $row['decided_date'], $row['decision_note'], $row['access_expires'],
        ]);
    }
    break;

case 'all':
default:
    fputcsv($out, ['Title', 'Program', 'Year', 'Agenda', 'Access', 'Status', 'Views', 'Uploaded']);
    $conditions = ['1=1'];
    $params = [];
    appendAnalyticsWorkConditions($filters, $conditions, $params);
    appendAnalyticsCatalogConditions($filters, $conditions, $params);
    if (!$canViewAll) {
        $conditions[] = '(rw.CA_id_no = ? OR rw.TA_id_no = ?)';
        array_push($params, $idNo, $idNo);
    }
    $sql = "SELECT rw.research_title, p.prog_code, p.prog_name, rw.year_completed,
                   STRING_AGG(DISTINCT ra.agenda_title, ', ') AS agenda,
                   rw.access_status, rw.work_status, rw.view_count, rw.upload_date
            FROM research_work rw
            JOIN program p ON p.prog_id = rw.prog_id
            JOIN department d ON d.dept_id = p.dept_id
            JOIN college c ON c.college_id = d.college_id
            LEFT JOIN research_agenda_tag rt ON rt.research_id = rw.research_id
            LEFT JOIN research_agenda ra ON ra.agenda_id = rt.agenda_id
            WHERE " . implode(' AND ', $conditions) . '
            GROUP BY rw.research_id, p.prog_code, p.prog_name
            ORDER BY rw.upload_date DESC';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    foreach ($st->fetchAll() as $row) {
        fputcsv($out, [$row['research_title'], $row['prog_code'] . ' — ' . $row['prog_name'], $row['year_completed'],
                       $row['agenda'], $row['access_status'], $row['work_status'],
                       $row['view_count'], date('Y-m-d', strtotime($row['upload_date']))]);
    }
}

fclose($out);
logActivity($pdo, 'generate_report', null, null, 'scope=' . $scope);
