<?php
/* GET  /api/outputs.php?q=&older_than_5_years=1  → the manage-outputs table
   POST /api/outputs.php action=update|restrict|unrestrict|archive|restore */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requireLogin();

/* ---------------- LIST ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!can('update_research') && !can('archive_research')) {
        jsonResponse(['ok'=>false,'msg'=>'Your role does not have this permission'], 403);
    }
    $q = trim($_GET['q'] ?? '');

    $sql = "SELECT rw.research_id, rw.research_title, rw.year_completed,
                   rw.access_status::text AS access_status, rw.work_status::text AS work_status,
                   p.prog_code, p.prog_name
            FROM research_work rw
            JOIN program p ON p.prog_id = rw.prog_id
            WHERE 1=1";
    $params = [];

    if ($q !== '') { 
        $sql .= " AND rw.research_title ILIKE ?"; 
        $params[] = '%'.$q.'%'; 
    }

    // Diagram Alignment: Filter studies > 5 years old for Librarian/Program Head Archiving
    if (!empty($_GET['older_than_5_years'])) {
        $fiveYearsAgo = (int)date('Y') - 5;
        $sql .= " AND rw.year_completed <= ?";
        $params[] = $fiveYearsAgo;
    }

    // An adviser manages only the works they advise. The librarian and program
    // head, who hold archive_research, see the whole repository.
    if (!can('archive_research')) {
        $sql .= " AND (rw.CA_id_no = ? OR rw.TA_id_no = ?)";
        $params[] = $_SESSION['id_no'] ?? '';
        $params[] = $_SESSION['id_no'] ?? '';
    }
    $sql .= " ORDER BY rw.upload_date DESC LIMIT 200";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    jsonResponse(['ok'=>true,
      'canUpdate' => can('update_research'),
      'canRestrict' => can('restrict_research'),
      'canArchive' => can('archive_research'),
      'canRestore' => can('restore_research'),
      'results' => array_map(fn($r) => [
        'id'         => (int) $r['research_id'],
        'title'      => $r['research_title'],
        'program'    => $r['prog_code'],
        'programName'=> $r['prog_name'],
        'year'       => (string) $r['year_completed'],
        'restricted' => $r['access_status'] === 'restricted',
        'archived'   => $r['work_status'] === 'archived',
      ], $stmt->fetchAll())]);
}

/* ---------------- MUTATE ---------------- */
requireMethod('POST');
$in     = input();
$action = $in['action'] ?? '';
$id     = (int) ($in['id'] ?? 0);
if ($id <= 0) jsonResponse(['ok'=>false,'msg'=>'Missing research id'], 422);

// Advisers may only act on their own works.
if (!can('archive_research') && !isAdviserOf($pdo, $id)) {
    jsonResponse(['ok'=>false,'msg'=>'You are not the adviser on this research work'], 403);
}

switch ($action) {

case 'update':
    requirePermission('update_research');
    required($in, ['title']);
    $normalizedAgendaIds = null;
    if (isset($in['agenda_ids'])) {
        try {
            $normalizedAgendaIds = approvedAgendaIds($pdo, (array) $in['agenda_ids']);
        } catch (InvalidArgumentException $e) {
            jsonResponse(['ok'=>false,'msg'=>$e->getMessage()], 422);
        }
    }
    $pdo->prepare(
        "UPDATE research_work
         SET research_title = ?, abstract = ?, keywords = ?, year_completed = ?,
             prog_id = COALESCE(?, prog_id), updated_by = ?
         WHERE research_id = ?"
    )->execute([
        trim($in['title']), trim($in['abstract'] ?? ''), trim($in['keywords'] ?? ''),
        (int) ($in['year'] ?? date('Y')),
        !empty($in['prog_id']) ? (int) $in['prog_id'] : null,
        $_SESSION['user_id'], $id,
    ]);
    if (isset($in['authors']))    syncAuthors($pdo, $id, (string) $in['authors']);
    if ($normalizedAgendaIds !== null) syncAgendaTags($pdo, $id, $normalizedAgendaIds);
    logActivity($pdo, 'update_research', 'research_work', $id, trim($in['title']));
    jsonResponse(['ok'=>true,'msg'=>'Research information updated']);

case 'restrict':
case 'unrestrict':
    requirePermission('restrict_research');
    $level = $action === 'restrict' ? 'restricted' : 'public';
    $pdo->prepare("UPDATE research_work SET access_status = ?, updated_by = ? WHERE research_id = ?")
        ->execute([$level, $_SESSION['user_id'], $id]);
    logActivity($pdo, $action . '_research', 'research_work', $id);
    jsonResponse(['ok'=>true,'msg'=> $action === 'restrict'
        ? 'Output restricted — view requests are now required'
        : 'Output is now public']);

case 'archive':
    requirePermission('archive_research');
    $pdo->prepare(
        "UPDATE research_work SET work_status='archived', archived_by=?, archived_at=NOW()
         WHERE research_id = ?"
    )->execute([$_SESSION['user_id'], $id]);
    logActivity($pdo, 'archive_research', 'research_work', $id);
    jsonResponse(['ok'=>true,'msg'=>'Research output archived']);

case 'restore':
    requirePermission('restore_research');
    $pdo->prepare(
        "UPDATE research_work SET work_status='active', archived_by=NULL, archived_at=NULL
         WHERE research_id = ?"
    )->execute([$id]);
    logActivity($pdo, 'restore_research', 'research_work', $id);
    jsonResponse(['ok'=>true,'msg'=>'Research output restored']);
}

jsonResponse(['ok'=>false,'msg'=>'Unknown action'], 400);
