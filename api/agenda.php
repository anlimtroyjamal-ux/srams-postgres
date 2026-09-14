<?php
/* GET  /api/agenda.php                          → research agenda tags
   POST /api/agenda.php action=create|update|archive|restore */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requireLogin();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!can('view_agenda') && !can('manage_agenda')) {
        jsonResponse(['ok'=>false,'msg'=>'Your role does not have this permission'], 403);
    }
    $rows = $pdo->query(
        "SELECT ra.agenda_id, ra.agenda_title, ra.agenda_desc, ra.agenda_status::text AS agenda_status,
                COUNT(rt.research_id) AS tagged
         FROM research_agenda ra
         LEFT JOIN research_agenda_tag rt ON rt.agenda_id = ra.agenda_id
         GROUP BY ra.agenda_id, ra.agenda_title, ra.agenda_desc, ra.agenda_status
         ORDER BY (ra.agenda_status='active') DESC, ra.agenda_title"
    )->fetchAll();

    jsonResponse([
        'ok'       => true,
        'editable' => can('manage_agenda'),
        'results'  => array_map(fn($r) => [
            'id'     => (int) $r['agenda_id'],
            'name'   => $r['agenda_title'],
            'desc'   => $r['agenda_desc'] ?? '',
            'count'  => (int) $r['tagged'],
            'active' => $r['agenda_status'] === 'active',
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
    try {
        $st = $pdo->prepare(
            "INSERT INTO research_agenda (agenda_title, agenda_desc, admin_id_no)
             VALUES (?,?,?) RETURNING agenda_id");
        $st->execute([trim($in['name']), trim($in['desc'] ?? ''), $_SESSION['id_no']]);
        $newId = (int) $st->fetchColumn();
    } catch (PDOException $e) {
        jsonResponse(['ok'=>false,'msg'=>'That agenda tag already exists'], 409);
    }
    logActivity($pdo, 'create_agenda', 'research_agenda', $newId, trim($in['name']));
    jsonResponse(['ok'=>true,'msg'=>'Research agenda tag saved']);

case 'update':
    requirePermission('manage_agenda');
    required($in, ['id','name']);
    $pdo->prepare("UPDATE research_agenda SET agenda_title = ?, agenda_desc = ? WHERE agenda_id = ?")
        ->execute([trim($in['name']), trim($in['desc'] ?? ''), (int) $in['id']]);
    logActivity($pdo, 'update_agenda', 'research_agenda', (int) $in['id'], trim($in['name']));
    jsonResponse(['ok'=>true,'msg'=>'Research agenda tag saved']);

case 'archive':
    requirePermission('archive_agenda');
    $pdo->prepare("UPDATE research_agenda SET agenda_status='archived' WHERE agenda_id = ?")
        ->execute([(int) $in['id']]);
    logActivity($pdo, 'archive_agenda', 'research_agenda', (int) $in['id']);
    jsonResponse(['ok'=>true,'msg'=>'Agenda tag archived']);

case 'restore':
    requirePermission('archive_agenda');
    $pdo->prepare("UPDATE research_agenda SET agenda_status='active' WHERE agenda_id = ?")
        ->execute([(int) $in['id']]);
    logActivity($pdo, 'restore_agenda', 'research_agenda', (int) $in['id']);
    jsonResponse(['ok'=>true,'msg'=>'Agenda tag restored']);
}

jsonResponse(['ok'=>false,'msg'=>'Unknown action'], 400);
