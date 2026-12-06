<?php
/* GET /api/search.php?q=&program=&year=&agenda=&restricted_only=1
   Traditional keyword search with filters. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('search_keyword');

$q              = trim($_GET['q'] ?? '');
$program        = trim($_GET['program'] ?? '');
$year           = trim($_GET['year'] ?? '');
$agenda         = trim($_GET['agenda'] ?? '');
$author         = trim($_GET['author'] ?? '');
$keyword        = trim($_GET['keyword'] ?? '');
$access         = trim($_GET['access'] ?? '');
$restrictedOnly = !empty($_GET['restricted_only']);

$sql = "SELECT rw.research_id, rw.research_title, rw.abstract, rw.keywords, rw.year_completed,
               rw.access_status::text AS access_status, p.prog_code, p.prog_name,
               STRING_AGG(DISTINCT ra.agenda_title, ', ') AS agenda,
               STRING_AGG(DISTINCT au.author_name, ' · ') AS authors
        FROM research_work rw
        JOIN program p                   ON p.prog_id = rw.prog_id
        LEFT JOIN file fl                ON fl.file_id = rw.file_id
        LEFT JOIN research_agenda_tag rt ON rt.research_id = rw.research_id
        LEFT JOIN research_agenda ra     ON ra.agenda_id = rt.agenda_id
        LEFT JOIN research_author au     ON au.research_id = rw.research_id
        WHERE rw.work_status = 'active'";
$params = [];

if ($q !== '') {
    // OCR text is included so scanned manuscripts are searchable too.
    $sql .= " AND (rw.research_title ILIKE ? OR rw.abstract ILIKE ? OR rw.keywords ILIKE ?
                   OR au.author_name ILIKE ? OR fl.ocr_text ILIKE ?)";
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like);
}

if ($program !== '') { $sql .= " AND p.prog_code = ?";         $params[] = $program; }
if ($year    !== '') { $sql .= " AND rw.year_completed = ?";   $params[] = (int) $year; }
if ($author !== '') {
    $authorId = filter_var($author, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$authorId) jsonResponse(['ok'=>false, 'msg'=>'Choose a valid author filter.'], 422);
    $sql .= " AND EXISTS (SELECT 1 FROM research_author author_filter
                          WHERE author_filter.research_id = rw.research_id
                            AND author_filter.author_user_id = ?)";
    $params[] = $authorId;
}
if ($keyword !== '') {
    $sql .= " AND EXISTS (SELECT 1
                          FROM regexp_split_to_table(COALESCE(rw.keywords, ''), ',') AS keyword_filter(tag)
                          WHERE lower(btrim(keyword_filter.tag)) = lower(?))";
    $params[] = $keyword;
}
if ($access !== '') {
    if (!in_array($access, ['public','restricted'], true)) {
        jsonResponse(['ok'=>false, 'msg'=>'Choose a valid access filter.'], 422);
    }
    $sql .= " AND rw.access_status = ?::access_stat_t";
    $params[] = $access;
}

// Activity Diagram Alignment: Filter specifically for restricted works
if ($restrictedOnly) {
    $sql .= " AND rw.access_status = 'restricted'";
}

$sql .= " GROUP BY rw.research_id, p.prog_code, p.prog_name";

// Filter by agenda using HAVING to account for GROUP BY aggregation
if ($agenda !== '') {
    $sql .= " HAVING BOOL_OR(ra.agenda_title = ?)";
    $params[] = $agenda;
}

$sql .= " ORDER BY rw.year_completed DESC, rw.research_title ASC LIMIT 60";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

// Log search telemetry
$pdo->prepare("INSERT INTO search_log (user_id, query_text, search_type, result_count)
               VALUES (?,?, 'keyword', ?)")
    ->execute([$_SESSION['user_id'] ?? null, $q, count($rows)]);

jsonResponse([
    'ok'      => true,
    'count'   => count($rows),
    'results' => array_map(fn($r) => [
        'id'         => (int) $r['research_id'],
        'title'      => $r['research_title'],
        'abstract'   => $r['abstract'],
        'keywords'   => array_values(array_filter(array_map('trim', explode(',', (string) ($r['keywords'] ?? ''))), fn($tag) => $tag !== '')),
        'authors'    => $r['authors'] ?? '',
        'program'    => $r['prog_code'],
        'programName'=> $r['prog_name'],
        'year'       => (string) $r['year_completed'],
        'agenda'     => $r['agenda'] ?? '',
        'restricted' => $r['access_status'] === 'restricted',
        'canOpen'    => canOpenFullText($pdo, (int) $r['research_id'], $r['access_status']),
    ], $rows),
]);
