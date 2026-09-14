<?php
/* GET /api/stats.php — figures for the analytics dashboard */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('view_dashboard');

$q = fn(string $sql) => $pdo->query($sql)->fetchColumn();

$total   = (int) $q("SELECT COUNT(*) FROM research_work WHERE work_status='active'");
$newMon  = (int) $q("SELECT COUNT(*) FROM research_work
                     WHERE work_status='active' AND upload_date >= date_trunc('month', NOW())");
$week    = (int) $q("SELECT COUNT(*) FROM search_log WHERE search_date >= NOW() - INTERVAL '7 days'");
$prev    = (int) $q("SELECT COUNT(*) FROM search_log
                     WHERE search_date >= NOW() - INTERVAL '14 days'
                       AND search_date <  NOW() - INTERVAL '7 days'");
$pending = (int) $q("SELECT COUNT(*) FROM request WHERE req_status='pending'");
$stale   = (int) $q("SELECT COUNT(*) FROM request
                     WHERE req_status='pending' AND request_date < NOW() - INTERVAL '3 days'");
$sem     = (int) $q("SELECT COUNT(*) FROM research_work WHERE upload_date >= NOW() - INTERVAL '5 months'");

$delta = $prev > 0 ? (int) round((($week - $prev) / $prev) * 100) : 0;

$byProgram = $pdo->query(
    "SELECT p.prog_code, COUNT(rw.research_id) AS n
     FROM program p
     LEFT JOIN research_work rw ON rw.prog_id = p.prog_id AND rw.work_status='active'
     GROUP BY p.prog_id, p.prog_code ORDER BY n DESC LIMIT 6")->fetchAll();

$trend = $pdo->query(
    "SELECT date_trunc('week', search_date) AS wk, COUNT(*) AS n
     FROM search_log WHERE search_date >= NOW() - INTERVAL '8 weeks'
     GROUP BY wk ORDER BY wk")->fetchAll();

$topViewed = $pdo->query(
    "SELECT rw.research_title, p.prog_code, rw.view_count
     FROM research_work rw JOIN program p ON p.prog_id = rw.prog_id
     WHERE rw.work_status='active' AND rw.view_count > 0
     ORDER BY rw.view_count DESC LIMIT 5")->fetchAll();

$byAgenda = $pdo->query(
    "SELECT ra.agenda_title, COUNT(rt.research_id) AS n
     FROM research_agenda ra
     LEFT JOIN research_agenda_tag rt ON rt.agenda_id = ra.agenda_id
     WHERE ra.agenda_status='active'
     GROUP BY ra.agenda_id, ra.agenda_title ORDER BY n DESC")->fetchAll();

jsonResponse([
    'ok' => true,
    'stats' => [
        'total' => $total, 'newThisMonth' => $newMon,
        'searchesWeek' => $week, 'searchDelta' => $delta,
        'pending' => $pending, 'stalePending' => $stale, 'semester' => $sem,
    ],
    'byProgram' => array_map(fn($r) => ['label'=>$r['prog_code'],'value'=>(int)$r['n']], $byProgram),
    'byAgenda'  => array_map(fn($r) => ['label'=>$r['agenda_title'],'value'=>(int)$r['n']], $byAgenda),
    'trend'     => array_map(fn($r) => (int) $r['n'], $trend),
    'topViewed' => array_map(fn($r) => [
        'title' => $r['research_title'], 'program' => $r['prog_code'],
        'views' => (int) $r['view_count'],
    ], $topViewed),
]);
