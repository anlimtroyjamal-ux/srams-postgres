<?php
/* GET  /api/agenda.php  → research agenda tags
   POST /api/agenda.php action=create|update|approve|deny|archive|restore */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requireLogin();
purgeExpiredDeniedAgendaTags($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!can('view_agenda') && !can('manage_agenda') && !can('review_agenda')) {
        jsonResponse(['ok'=>false,'msg'=>'Your role does not have this permission'], 403);
    }

    $rows = $pdo->query(
        "SELECT ra.agenda_id, ra.agenda_title, ra.agenda_desc, ra.agenda_status::text AS agenda_status,
                ra.approval_status, ra.reviewed_at, submitter.name AS submitted_by, ra.upload_date,
                COUNT(rt.research_id) AS tagged,
                COALESCE(ra.upload_date <= NOW() - INTERVAL '10 years', FALSE) AS archive_eligible
         FROM research_agenda ra
         LEFT JOIN research_agenda_tag rt ON rt.agenda_id = ra.agenda_id
         LEFT JOIN admin_head submitter ON submitter.admin_id_no = ra.admin_id_no
         GROUP BY ra.agenda_id, ra.agenda_title, ra.agenda_desc, ra.agenda_status,
                  ra.approval_status, ra.reviewed_at, submitter.name, ra.upload_date
         ORDER BY (ra.approval_status='pending') DESC, (ra.agenda_status='active') DESC, ra.agenda_title"
    )->fetchAll();

    jsonResponse([
        'ok'       => true,
        'editable' => can('manage_agenda'),
        'canReview' => can('review_agenda'),
        'canArchive' => can('archive_agenda'),
        'results'  => array_map(fn($r) => [
            'id'     => (int) $r['agenda_id'],
            'name'   => $r['agenda_title'],
            'desc'   => $r['agenda_desc'] ?? '',
            'count'  => (int) $r['tagged'],
            'active' => $r['agenda_status'] === 'active',
            'approvalStatus' => $r['approval_status'],
            'reviewedAt' => $r['reviewed_at'],
            'submittedBy' => $r['submitted_by'] ?? '',
            'createdAt' => $r['upload_date'],
            'archiveEligible' => filter_var($r['archive_eligible'], FILTER_VALIDATE_BOOLEAN),
        ], $rows),
    ]);
}

requireMethod('POST');
$in     = input();
$action = $in['action'] ?? '';

switch ($action) {

case 'create':
    requirePermission('manage_agenda');
    required($in, ['name']);
    $name = trim((string) $in['name']);
    $description = trim((string) ($in['desc'] ?? ''));
    $nameLength = preg_match_all('/./us', $name);
    $descriptionLength = preg_match_all('/./us', $description);
    if ($nameLength === false || $descriptionLength === false) {
        jsonResponse(['ok'=>false,'msg'=>'Agenda title and description must be valid UTF-8 text'], 422);
    }
    if ($nameLength > 150 || $descriptionLength > 255) {
        jsonResponse(['ok'=>false,'msg'=>'Agenda title must be 150 characters or fewer and description 255 characters or fewer'], 422);
    }
    try {
        $st = $pdo->prepare(
            "INSERT INTO research_agenda (agenda_title, agenda_desc, admin_id_no, approval_status)
             VALUES (?,?,?,'pending') RETURNING agenda_id");
        $st->execute([$name, $description, $_SESSION['id_no'] ?? null]);
        $newId = (int) $st->fetchColumn();
    } catch (PDOException $e) {
        if ($e->getCode() === '23505') {
            jsonResponse(['ok'=>false,'msg'=>'That agenda tag already exists'], 409);
        }
        throw $e;
    }
    logActivity($pdo, 'create_agenda', 'research_agenda', $newId, $name);
    jsonResponse(['ok'=>true,'msg'=>'Research agenda submitted to CRP for approval']);

case 'update':
    requirePermission('manage_agenda');
    required($in, ['id','name']);
    $id = filter_var($in['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $name = trim((string) $in['name']);
    $description = trim((string) ($in['desc'] ?? ''));
    $nameLength = preg_match_all('/./us', $name);
    $descriptionLength = preg_match_all('/./us', $description);
    if (!$id || $name === '') {
        jsonResponse(['ok'=>false,'msg'=>'Select an agenda and enter a title'], 422);
    }
    if ($nameLength === false || $descriptionLength === false) {
        jsonResponse(['ok'=>false,'msg'=>'Agenda title and description must be valid UTF-8 text'], 422);
    }
    if ($nameLength > 150 || $descriptionLength > 255) {
        jsonResponse(['ok'=>false,'msg'=>'Agenda title must be 150 characters or fewer and description 255 characters or fewer'], 422);
    }
    try {
        $update = $pdo->prepare(
            "UPDATE research_agenda
             SET agenda_title = ?, agenda_desc = ?, approval_status = 'pending',
                 reviewed_by = NULL, reviewed_at = NULL
             WHERE agenda_id = ? AND agenda_status = 'active'"
        );
        $update->execute([$name, $description, $id]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23505') {
            jsonResponse(['ok'=>false,'msg'=>'That agenda tag already exists'], 409);
        }
        throw $e;
    }
    if ($update->rowCount() !== 1) {
        jsonResponse(['ok'=>false,'msg'=>'Research agenda not found'], 404);
    }
    logActivity($pdo, 'update_agenda', 'research_agenda', $id, $name . ' (resubmitted for CRP approval)');
    jsonResponse(['ok'=>true,'msg'=>'Research agenda updated and resubmitted to CRP for approval']);

case 'approve':
case 'deny':
    requirePermission('review_agenda');
    required($in, ['id']);
    $id = filter_var($in['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) jsonResponse(['ok'=>false,'msg'=>'Select a valid research agenda'], 422);
    $status = $action === 'approve' ? 'approved' : 'denied';
    $review = $pdo->prepare(
        "UPDATE research_agenda
         SET approval_status = ?, reviewed_by = ?, reviewed_at = NOW()
         WHERE agenda_id = ? AND agenda_status = 'active' AND approval_status = 'pending'"
    );
    $review->execute([$status, (int) $_SESSION['user_id'], $id]);
    if ($review->rowCount() !== 1) {
        jsonResponse(['ok'=>false,'msg'=>'This agenda tag is no longer awaiting review'], 409);
    }
    logActivity($pdo, $action . '_agenda', 'research_agenda', $id);
    jsonResponse(['ok'=>true,'msg'=>$action === 'approve'
        ? 'Research agenda approved and available for tagging'
        : 'Research agenda denied']);

case 'archive':
    requirePermission('archive_agenda');
    required($in, ['id']);
    $id = filter_var($in['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) jsonResponse(['ok'=>false,'msg'=>'Select a valid research agenda'], 422);
    $archive = $pdo->prepare(
        "UPDATE research_agenda
         SET agenda_status = 'archived'
         WHERE agenda_id = ? AND agenda_status = 'active' AND approval_status = 'approved'
           AND upload_date <= NOW() - INTERVAL '10 years'"
    );
    $archive->execute([$id]);
    if ($archive->rowCount() !== 1) {
        jsonResponse(['ok'=>false,'msg'=>'Only active research agendas older than 10 years can be archived'], 422);
    }
    logActivity($pdo, 'archive_agenda', 'research_agenda', $id);
    jsonResponse(['ok'=>true,'msg'=>'Research agenda archived successfully']);

case 'restore':
    requirePermission('archive_agenda');
    required($in, ['id']);
    $id = filter_var($in['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) jsonResponse(['ok'=>false,'msg'=>'Select a valid research agenda'], 422);
    $restore = $pdo->prepare("UPDATE research_agenda SET agenda_status='active' WHERE agenda_id = ? AND agenda_status = 'archived'");
    $restore->execute([$id]);
    if ($restore->rowCount() !== 1) {
        jsonResponse(['ok'=>false,'msg'=>'Archived research agenda not found'], 404);
    }
    logActivity($pdo, 'restore_agenda', 'research_agenda', $id);
    jsonResponse(['ok'=>true,'msg'=>'Research agenda restored successfully']);
}

jsonResponse(['ok'=>false,'msg'=>'Unknown action'], 400);
