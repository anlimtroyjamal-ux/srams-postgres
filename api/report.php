<?php
/* GET /api/report.php?scope=all|program|agenda|requests — CSV download */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('view_dashboard');

$scope = $_GET['scope'] ?? 'all';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="srams_' . $scope . '_' . date('Ymd') . '.csv"');
$out = fopen('php://output', 'w');

// Check if user is restricted to their advised works (Advisers vs. Admins/Program Heads)
$isAdmin = can('archive_research') || can('grant_program_head');
$idNo    = $_SESSION['id_no'] ?? '';

switch ($scope) {

case 'program':
    fputcsv($out, ['Program','Active outputs','Restricted','Total views']);
    $sql = "SELECT p.prog_code, COUNT(rw.research_id) AS n,
                   COUNT(*) FILTER (WHERE rw.access_status='restricted') AS r,
                   COALESCE(SUM(rw.view_count),0) AS v
            FROM program p
            LEFT JOIN research_work rw ON rw.prog_id = p.prog_id AND rw.work_status='active'";
    $params = [];
    if (!$isAdmin) {
        $sql .= " AND (rw.CA_id_no = ? OR rw.TA_id_no = ?)";
        $params = [$idNo, $idNo];
    }
    $sql .= " GROUP BY p.prog_id, p.prog_code ORDER BY n DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    foreach ($st->fetchAll() as $x) {
        fputcsv($out, [$x['prog_code'], $x['n'], (int) $x['r'], $x['v']]);
    }
    break;

case 'agenda':
    fputcsv($out, ['Research agenda','Status','Tagged outputs']);
    $sql = "SELECT ra.agenda_title, ra.agenda_status, COUNT(rt.research_id) AS n
            FROM research_agenda ra
            LEFT JOIN research_agenda_tag rt ON rt.agenda_id = ra.agenda_id
            LEFT JOIN research_work rw ON rw.research_id = rt.research_id";
    $params = [];
    if (!$isAdmin) {
        $sql .= " WHERE rw.CA_id_no = ? OR rw.TA_id_no = ?";
        $params = [$idNo, $idNo];
    }
    $sql .= " GROUP BY ra.agenda_id, ra.agenda_title, ra.agenda_status ORDER BY n DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    foreach ($st->fetchAll() as $x) {
        fputcsv($out, [$x['agenda_title'], $x['agenda_status'], $x['n']]);
    }
    break;

case 'requests':
    fputcsv($out, ['Research output','Requester','Email','Purpose','Status','Requested','Decided']);
    $sql = "SELECT rw.research_title, 
                   COALESCE(s.name, f.name, a.name, u.email) AS requester,
                   u.email, r.purpose, r.req_status,
                   r.request_date, r.decided_date
            FROM request r
            JOIN research_work rw ON rw.research_id = r.research_id
            JOIN app_user u           ON u.user_id = r.sender_id
            LEFT JOIN student s   ON s.user_id = u.user_id
            LEFT JOIN faculty f   ON f.user_id = u.user_id
            LEFT JOIN admin_head a ON a.user_id = u.user_id";
    $params = [];
    if (!$isAdmin) {
        $sql .= " WHERE rw.CA_id_no = ? OR rw.TA_id_no = ?";
        $params = [$idNo, $idNo];
    }
    $sql .= " ORDER BY r.request_date DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    foreach ($st->fetchAll() as $x) {
        fputcsv($out, [$x['research_title'], $x['requester'], $x['email'], $x['purpose'],
                       $x['req_status'], $x['request_date'], $x['decided_date']]);
    }
    break;

default:
    fputcsv($out, ['Title','Program','Year','Agenda','Access','Status','Views','Uploaded']);
    $sql = "SELECT rw.research_title, p.prog_code, rw.year_completed,
                   STRING_AGG(DISTINCT ra.agenda_title, ', ') AS agenda,
                   rw.access_status, rw.work_status, rw.view_count, rw.upload_date
            FROM research_work rw
            JOIN program p ON p.prog_id = rw.prog_id
            LEFT JOIN research_agenda_tag rt ON rt.research_id = rw.research_id
            LEFT JOIN research_agenda ra     ON ra.agenda_id = rt.agenda_id";
    $params = [];
    if (!$isAdmin) {
        $sql .= " WHERE rw.CA_id_no = ? OR rw.TA_id_no = ?";
        $params = [$idNo, $idNo];
    }
    $sql .= " GROUP BY rw.research_id, p.prog_code ORDER BY rw.upload_date DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    foreach ($st->fetchAll() as $x) {
        fputcsv($out, [$x['research_title'], $x['prog_code'], $x['year_completed'],
                       $x['agenda'], $x['access_status'], $x['work_status'],
                       $x['view_count'], date('Y-m-d', strtotime($x['upload_date']))]);
    }
}

fclose($out);
logActivity($pdo, 'generate_report', null, null, 'scope=' . $scope);