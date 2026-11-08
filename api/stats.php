<?php
/* GET /api/stats.php — figures for the analytics dashboard */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('view_dashboard');

$isAdmin = can('archive_research') || can('grant_program_head');
$idNo    = $_SESSION['id_no'] ?? '';

// Helper for prepared scalar queries
$q = function(string $sql, array $params = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
};

$advWhere  = $isAdmin ? "" : " AND (rw.CA_id_no = :id OR rw.TA_id_no = :id)";
$advParams = $isAdmin ? [] : [':id' => $idNo];

$total   = (int) $q("SELECT COUNT(*) FROM research_work rw WHERE work_status='active'" . $advWhere, $advParams);
$newMon  = (int) $q("SELECT COUNT(*) FROM research_work rw WHERE work_status='active' AND upload_date >= date_trunc('month', NOW())" . $advWhere, $advParams);
$sem     = (int) $q("SELECT COUNT(*) FROM research_work rw WHERE upload_date >= NOW() - INTERVAL '5 months'" . $advWhere, $advParams);

$week    = (int) $q("SELECT COUNT(*) FROM search_log WHERE search_date >= NOW() - INTERVAL '7 days'");
$prev    = (int) $q("SELECT COUNT(*) FROM search_log WHERE search_date >= NOW() - INTERVAL '14 days' AND search_date < NOW() - INTERVAL '7 days'");

// Calculate percentage growth safely
$delta   = $prev > 0 ? (int) round((($week - $prev) / $prev) * 100) : 0;

$reqWhere  = $isAdmin ? "" : " JOIN research_work rw ON rw.research_id = r.research_id WHERE (rw.CA_id_no = :id OR rw.TA_id_no = :id) AND ";
$reqPrefix = $isAdmin ? " WHERE " : "";

$pending = (int) $q("SELECT COUNT(*) FROM request r " . ($isAdmin ? "WHERE r.req_status='pending'" : "JOIN research_work rw ON rw.research_id = r.research_id WHERE (rw.CA_id_no = :id OR rw.TA_id_no = :id) AND r.req_status='pending'"), $advParams);
$stale   = (int) $q("SELECT COUNT(*) FROM request r " . ($isAdmin ? "WHERE r.req_status='pending' AND r.request_date < NOW() - INTERVAL '3 days'" : "JOIN research_work rw ON rw.research_id = r.research_id WHERE (rw.CA_id_no = :id OR rw.TA_id_no = :id) AND r.req_status='pending' AND r.request_date < NOW() - INTERVAL '3 days'"), $advParams);

// Breakdown by Academic Program
$progSql = "SELECT p.prog_code, COUNT(rw.research_id) AS n
            FROM program p
            LEFT JOIN research_work rw ON rw.prog_id = p.prog_id AND rw.work_status='active'";
if (!$isAdmin) {
    $progSql .= " AND (rw.CA_id_no = :id OR rw.TA_id_no = :id)";
}
$progSql .= " GROUP BY p.prog_id, p.prog_code ORDER BY n DESC LIMIT 6";
$stProg = $pdo->prepare($progSql);
$stProg->execute($advParams);
$byProgram = $stProg->fetchAll();

// Search trend over 8 weeks
$trend = $pdo->query(
    "SELECT date_trunc('week', search_date) AS wk, COUNT(*) AS n
     FROM search_log WHERE search_date >= NOW() - INTERVAL '8 weeks'
     GROUP BY wk ORDER BY wk")->fetchAll();

// Top 5 viewed research manuscripts
$topSql = "SELECT rw.research_title, p.prog_code, rw.view_count
           FROM research_work rw JOIN program p ON p.prog_id = rw.prog_id
           WHERE rw.work_status='active' AND rw.view_count > 0";
if (!$isAdmin) {
    $topSql .= " AND (rw.CA_id_no = :id OR rw.TA_id_no = :id)";
}
$topSql .= " ORDER BY rw.view_count DESC LIMIT 5";
$stTop = $pdo->prepare($topSql);
$stTop->execute($advParams);
$topViewed = $stTop->fetchAll();

// Breakdown by Research Agenda Tag
$agendaSql = "SELECT ra.agenda_title, COUNT(rt.research_id) AS n
              FROM research_agenda ra
              LEFT JOIN research_agenda_tag rt ON rt.agenda_id = ra.agenda_id
              LEFT JOIN research_work rw ON rw.research_id = rt.research_id AND rw.work_status='active'";
if (!$isAdmin) {
    $agendaSql .= " AND (rw.CA_id_no = :id OR rw.TA_id_no = :id)";
}
$agendaSql .= " WHERE ra.agenda_status='active'
               GROUP BY ra.agenda_id, ra.agenda_title ORDER BY n DESC";
$stAgenda = $pdo->prepare($agendaSql);
$stAgenda->execute($advParams);
$byAgenda = $stAgenda->fetchAll();

jsonResponse([
    'ok' => true,
    'stats' => [
        'total'        => $total, 
        'newThisMonth' => $newMon,
        'searchesWeek' => $week, 
        'searchDelta'  => $delta,
        'pending'      => $pending, 
        'stalePending' => $stale, 
        'semester'     => $sem,
    ],
    'byProgram' => array_map(fn($r) => ['label'=>$r['prog_code'],'value'=>(int)$r['n']], $byProgram),
    'byAgenda'  => array_map(fn($r) => ['label'=>$r['agenda_title'],'value'=>(int)$r['n']], $byAgenda),
    'trend'     => array_map(fn($r) => (int) $r['n'], $trend),
    'topViewed' => array_map(fn($r) => [
        'title'   => $r['research_title'], 
        'program' => $r['prog_code'],
        'views'   => (int) $r['view_count'],
    ], $topViewed),
]);