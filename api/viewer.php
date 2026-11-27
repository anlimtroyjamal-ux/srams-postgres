<?php
/* GET /api/viewer.php?id=123 — one research work, plus whether the
   signed-in user is allowed to open the full text. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('view_research');

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) jsonResponse(['ok' => false, 'msg' => 'Missing research id'], 422);

$stmt = $pdo->prepare(
    "SELECT rw.research_id, rw.research_title, rw.abstract, rw.keywords,
            rw.year_completed, rw.access_status::text AS access_status,
            p.prog_code, p.prog_name, p.prog_id,
            f.file_name, f.page_count, f.ocr_status,
            STRING_AGG(DISTINCT ra.agenda_title, ', ') FILTER (WHERE ra.agenda_title IS NOT NULL) AS agenda,
            STRING_AGG(DISTINCT rt.agenda_id::text, ',') FILTER (WHERE rt.agenda_id IS NOT NULL) AS agenda_ids,
            STRING_AGG(DISTINCT au.author_name, ', ') FILTER (WHERE au.author_name IS NOT NULL) AS authors
     FROM research_work rw
     JOIN program p                   ON p.prog_id = rw.prog_id
     LEFT JOIN file f                 ON f.file_id = rw.file_id
     LEFT JOIN research_agenda_tag rt ON rt.research_id = rw.research_id
     LEFT JOIN research_agenda ra     ON ra.agenda_id = rt.agenda_id
     LEFT JOIN research_author au     ON au.research_id = rw.research_id
     WHERE rw.research_id = ? AND rw.work_status = 'active'
     GROUP BY rw.research_id, p.prog_code, p.prog_name, p.prog_id,
              f.file_name, f.page_count, f.ocr_status"
);
$stmt->execute([$id]);
$r = $stmt->fetch();
if (!$r) jsonResponse(['ok' => false, 'msg' => 'Research output not found'], 404);

$canOpen = canOpenFullText($pdo, $id, $r['access_status']);
$filesStmt = $pdo->prepare(
    "SELECT f.file_id AS id, f.file_name AS name
     FROM research_work_file rwf JOIN file f ON f.file_id = rwf.file_id
     WHERE rwf.research_id = ? ORDER BY rwf.file_order, f.file_id"
);
$filesStmt->execute([$id]);
$files = $filesStmt->fetchAll();

// Count the view only when the abstract is actually shown to a reader.
$pdo->prepare("UPDATE research_work SET view_count = view_count + 1 WHERE research_id = ?")
    ->execute([$id]);
$pdo->prepare("INSERT INTO research_view (research_id, user_id) VALUES (?,?)")
    ->execute([$id, $_SESSION['user_id'] ?? null]);

// Record Activity Log
logActivity($pdo, 'view_research', 'research_work', $id, $r['research_title']);
jsonResponse(['ok' => true, 'result' => [
    'id'         => (int) $r['research_id'],
    'title'      => $r['research_title'],
    'abstract'   => $r['abstract'],
    'keywords'   => $r['keywords'] ?? '',
    'authors'    => $r['authors'] ?? '',
    'program'    => $r['prog_code'],
    'programName'=> $r['prog_name'],
    'progId'     => (int) $r['prog_id'],
    'year'       => (string) $r['year_completed'],
    'agenda'     => $r['agenda'] ?? '',
    'agendaIds'  => !empty($r['agenda_ids']) ? array_map('intval', explode(',', $r['agenda_ids'])) : [],
    'restricted' => $r['access_status'] === 'restricted',
    'canOpen'    => $canOpen,
    'pages'      => (int) ($r['page_count'] ?? 0),
    'fileName'   => $r['file_name'] ?? 'No file attached',
    'files'      => array_map(fn($f) => ['id' => (int) $f['id'], 'name' => $f['name']], $files),
    'ocrStatus'  => $r['ocr_status'] ?? 'not_needed',
]]);
