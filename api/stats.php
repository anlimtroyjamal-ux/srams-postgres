<?php
/* GET /api/stats.php — filtered figures for the analytics dashboard */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/analytics_filters.php';
requirePermission('view_dashboard');

try {
    $filters = parseAnalyticsFilters($_GET, 'active');
} catch (InvalidArgumentException $e) {
    jsonResponse(['ok'=>false, 'msg'=>$e->getMessage()], 422);
}

// Librarians and program heads have archive-wide access. CRP has dashboard
// access by role and receives archive-wide analytics; advisers stay scoped to
// works they advise.
$canViewAll = can('archive_research') || can('grant_program_head')
    || ($_SESSION['base_role'] ?? '') === 'crp';
$idNo = $_SESSION['id_no'] ?? '';

$q = static function (string $sql, array $params = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
};

$workFrom = " FROM research_work rw
              JOIN program p ON p.prog_id = rw.prog_id
              JOIN department d ON d.dept_id = p.dept_id
              JOIN college c ON c.college_id = d.college_id";
$workConditions = ['1=1'];
$workParams = [];
appendAnalyticsWorkConditions($filters, $workConditions, $workParams);
appendAnalyticsCatalogConditions($filters, $workConditions, $workParams);
if (!$canViewAll) {
    $workConditions[] = '(rw.CA_id_no = ? OR rw.TA_id_no = ?)';
    array_push($workParams, $idNo, $idNo);
}
$workWhere = ' WHERE ' . implode(' AND ', $workConditions);

$total = (int) $q('SELECT COUNT(*)' . $workFrom . $workWhere, $workParams);
$monthConditions = $workConditions;
$monthConditions[] = "rw.upload_date >= date_trunc('month', NOW())";
$newMon = (int) $q('SELECT COUNT(*)' . $workFrom . ' WHERE ' . implode(' AND ', $monthConditions), $workParams);
$semesterConditions = $workConditions;
$semesterConditions[] = "rw.upload_date >= NOW() - INTERVAL '5 months'";
$sem = (int) $q('SELECT COUNT(*)' . $workFrom . ' WHERE ' . implode(' AND ', $semesterConditions), $workParams);

// Search logs are platform-wide activity and do not carry a program relation.
$week = (int) $q("SELECT COUNT(*) FROM search_log WHERE search_date >= NOW() - INTERVAL '7 days'");
$prev = (int) $q("SELECT COUNT(*) FROM search_log WHERE search_date >= NOW() - INTERVAL '14 days'
                    AND search_date < NOW() - INTERVAL '7 days'");
$delta = $prev > 0 ? (int) round((($week - $prev) / $prev) * 100) : 0;

$requestConditions = ["r.req_status = 'pending'"];
$requestParams = [];
appendAnalyticsWorkConditions($filters, $requestConditions, $requestParams);
appendAnalyticsCatalogConditions($filters, $requestConditions, $requestParams);
if (!$canViewAll) {
    $requestConditions[] = '(rw.CA_id_no = ? OR rw.TA_id_no = ?)';
    array_push($requestParams, $idNo, $idNo);
}
$requestFrom = " FROM request r
                 JOIN research_work rw ON rw.research_id = r.research_id
                 JOIN program p ON p.prog_id = rw.prog_id
                 JOIN department d ON d.dept_id = p.dept_id
                 JOIN college c ON c.college_id = d.college_id";
$requestWhere = ' WHERE ' . implode(' AND ', $requestConditions);
$pending = (int) $q('SELECT COUNT(*)' . $requestFrom . $requestWhere, $requestParams);
$staleConditions = $requestConditions;
$staleConditions[] = "r.request_date < NOW() - INTERVAL '3 days'";
$stale = (int) $q('SELECT COUNT(*)' . $requestFrom . ' WHERE ' . implode(' AND ', $staleConditions), $requestParams);

// College/program totals include zero-output programs so users can compare
// the complete catalog while keeping the selected filters in effect.
$programJoinConditions = [];
$programJoinParams = [];
appendAnalyticsWorkConditions($filters, $programJoinConditions, $programJoinParams);
if (!$canViewAll) {
    $programJoinConditions[] = '(rw.CA_id_no = ? OR rw.TA_id_no = ?)';
    array_push($programJoinParams, $idNo, $idNo);
}
$programConditions = [];
$programParams = [];
appendAnalyticsCatalogConditions($filters, $programConditions, $programParams);

$progSql = "SELECT p.prog_id, p.prog_code, p.prog_name, c.college_name,
                   COUNT(rw.research_id) AS n
            FROM program p
            JOIN department d ON d.dept_id = p.dept_id
            JOIN college c ON c.college_id = d.college_id
            LEFT JOIN research_work rw ON rw.prog_id = p.prog_id";
if ($programJoinConditions) $progSql .= ' AND ' . implode(' AND ', $programJoinConditions);
if ($programConditions) $progSql .= ' WHERE ' . implode(' AND ', $programConditions);
$progSql .= ' GROUP BY p.prog_id, p.prog_code, p.prog_name, c.college_name
              ORDER BY c.college_name, p.prog_code';
$stProg = $pdo->prepare($progSql);
$stProg->execute(array_merge($programJoinParams, $programParams));
$byProgram = $stProg->fetchAll();

$trend = $pdo->query(
    "SELECT date_trunc('week', search_date) AS wk, COUNT(*) AS n
     FROM search_log WHERE search_date >= NOW() - INTERVAL '8 weeks'
     GROUP BY wk ORDER BY wk"
)->fetchAll();

$topConditions = ['rw.view_count > 0'];
$topParams = [];
appendAnalyticsWorkConditions($filters, $topConditions, $topParams);
appendAnalyticsCatalogConditions($filters, $topConditions, $topParams);
if (!$canViewAll) {
    $topConditions[] = '(rw.CA_id_no = ? OR rw.TA_id_no = ?)';
    array_push($topParams, $idNo, $idNo);
}
$topSql = 'SELECT rw.research_title, p.prog_code, p.prog_name, rw.view_count'
    . $workFrom . ' WHERE ' . implode(' AND ', $topConditions)
    . ' ORDER BY rw.view_count DESC LIMIT 5';
$stTop = $pdo->prepare($topSql);
$stTop->execute($topParams);
$topViewed = $stTop->fetchAll();

$agendaWorkConditions = ['1=1'];
$agendaWorkParams = [];
appendAnalyticsWorkConditions($filters, $agendaWorkConditions, $agendaWorkParams);
appendAnalyticsCatalogConditions($filters, $agendaWorkConditions, $agendaWorkParams);
if (!$canViewAll) {
    $agendaWorkConditions[] = '(rw.CA_id_no = ? OR rw.TA_id_no = ?)';
    array_push($agendaWorkParams, $idNo, $idNo);
}
$filteredWorksSql = "SELECT rw.research_id
                     FROM research_work rw
                     JOIN program p ON p.prog_id = rw.prog_id
                     JOIN department d ON d.dept_id = p.dept_id
                     JOIN college c ON c.college_id = d.college_id
                     WHERE " . implode(' AND ', $agendaWorkConditions);
$agendaSql = "SELECT ra.agenda_title, COUNT(DISTINCT matching.research_id) AS n
              FROM research_agenda ra
              LEFT JOIN research_agenda_tag rt ON rt.agenda_id = ra.agenda_id
              LEFT JOIN (" . $filteredWorksSql . ") matching ON matching.research_id = rt.research_id
              WHERE ra.agenda_status='active' AND ra.approval_status='approved'
              GROUP BY ra.agenda_id, ra.agenda_title ORDER BY n DESC";
$stAgenda = $pdo->prepare($agendaSql);
$stAgenda->execute($agendaWorkParams);
$byAgenda = $stAgenda->fetchAll();

jsonResponse([
    'ok' => true,
    'stats' => [
        'total' => $total,
        'newThisMonth' => $newMon,
        'searchesWeek' => $week,
        'searchDelta' => $delta,
        'pending' => $pending,
        'stalePending' => $stale,
        'semester' => $sem,
    ],
    'byProgram' => array_map(fn($r) => [
        'code' => $r['prog_code'],
        'name' => $r['prog_name'],
        'college' => $r['college_name'],
        'value' => (int) $r['n'],
    ], $byProgram),
    'byAgenda' => array_map(fn($r) => ['label'=>$r['agenda_title'], 'value'=>(int)$r['n']], $byAgenda),
    'trend' => array_map(fn($r) => (int) $r['n'], $trend),
    'topViewed' => array_map(fn($r) => [
        'title' => $r['research_title'],
        'program' => $r['prog_code'],
        'programName' => $r['prog_name'],
        'views' => (int) $r['view_count'],
    ], $topViewed),
]);
