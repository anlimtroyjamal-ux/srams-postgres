<?php
/* GET  /api/requests.php  → view requests this adviser may decide
   POST /api/requests.php  { research_id, purpose }        submit
   POST /api/requests.php  { request_id, decision, note }  decide */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requireLogin();

/* ---------------- LIST ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!can('accept_view_request') && !can('reject_view_request')) {
        jsonResponse(['ok'=>false,'msg'=>'Your role does not have this permission'], 403);
    }
    $stmt = $pdo->prepare(
        "SELECT r.request_id, r.purpose, r.req_status::text AS req_status, r.request_date,
                rw.research_title,
                COALESCE(s.name, f.name, a.name, u.email) AS requester,
                sec.sec_code
         FROM request r
         JOIN research_work rw ON rw.research_id = r.research_id
         JOIN app_user u           ON u.user_id = r.sender_id
         LEFT JOIN student s   ON s.user_id = u.user_id
         LEFT JOIN section sec ON sec.sec_id = s.sec_id
         LEFT JOIN faculty f   ON f.user_id = u.user_id
         LEFT JOIN admin_head a ON a.user_id = u.user_id
         WHERE rw.CA_id_no = ? OR rw.TA_id_no = ?
         ORDER BY (r.req_status='pending') DESC, r.request_date DESC
         LIMIT 100"
    );
    $stmt->execute([$_SESSION['id_no'], $_SESSION['id_no']]);

    jsonResponse(['ok'=>true, 'results' => array_map(fn($r) => [
        'id'      => (int) $r['request_id'],
        'who'     => $r['requester'] . ($r['sec_code'] ? ' (' . $r['sec_code'] . ')' : ''),
        'what'    => $r['research_title'],
        'why'     => $r['purpose'],
        'when'    => timeAgo($r['request_date']),
        'decided' => $r['req_status'] === 'pending' ? null : ucfirst($r['req_status']),
    ], $stmt->fetchAll())]);
}

/* ---------------- SUBMIT ---------------- */
requireMethod('POST');
$in = input();

if (isset($in['research_id'])) {
    requirePermission('request_view');
    required($in, ['purpose']);
    $researchId = (int) $in['research_id'];

    // One open request per work per person.
    $dup = $pdo->prepare(
        "SELECT 1 FROM request WHERE research_id = ? AND sender_id = ?
           AND req_status = 'pending' LIMIT 1");
    $dup->execute([$researchId, $_SESSION['user_id']]);
    if ($dup->fetchColumn()) {
        jsonResponse(['ok'=>false,'msg'=>'You already have a pending request for this work'], 409);
    }

    // Route it to the adviser on the work so it lands in the right inbox.
    $rcv = $pdo->prepare(
        "SELECT COALESCE(fc.user_id, ft.user_id) AS receiver
         FROM research_work rw
         LEFT JOIN faculty fc ON fc.fac_id_no = rw.CA_id_no
         LEFT JOIN faculty ft ON ft.fac_id_no = rw.TA_id_no
         WHERE rw.research_id = ?");
    $rcv->execute([$researchId]);
    $receiverId = $rcv->fetchColumn() ?: null;

    $pdo->prepare(
        "INSERT INTO request (research_id, sender_id, receiver_id, purpose) VALUES (?,?,?,?)"
    )->execute([$researchId, $_SESSION['user_id'], $receiverId, trim($in['purpose'])]);

    logActivity($pdo, 'request_view', 'research_work', $researchId);
    jsonResponse(['ok'=>true,'msg'=>'View request sent to the adviser']);
}

/* ---------------- DECIDE ---------------- */
if (isset($in['request_id'], $in['decision'])) {
    $decision = $in['decision'] === 'accepted' ? 'accepted' : 'rejected';
    requirePermission($decision === 'accepted' ? 'accept_view_request' : 'reject_view_request');
    $requestId = (int) $in['request_id'];

    // Confirm this adviser owns the work behind the request.
    $own = $pdo->prepare(
        "SELECT 1 FROM request r
         JOIN research_work rw ON rw.research_id = r.research_id
         WHERE r.request_id = ? AND (rw.CA_id_no = ? OR rw.TA_id_no = ?) LIMIT 1");
    $own->execute([$requestId, $_SESSION['id_no'], $_SESSION['id_no']]);
    if (!$own->fetchColumn()) {
        jsonResponse(['ok'=>false,'msg'=>'This request is not yours to decide'], 403);
    }

    $expires = $decision === 'accepted'
        ? date('Y-m-d H:i:s', strtotime('+' . ACCESS_DAYS . ' days')) : null;

    $pdo->prepare(
        "UPDATE request
         SET req_status = ?, decided_by = ?, decided_date = NOW(),
             decision_note = ?, access_expires = ?
         WHERE request_id = ? AND req_status = 'pending'"
    )->execute([$decision, $_SESSION['user_id'], trim($in['note'] ?? ''), $expires, $requestId]);

    logActivity($pdo, $decision . '_request', 'request', $requestId);
    jsonResponse(['ok'=>true, 'msg' => $decision === 'accepted'
        ? 'Request accepted — access valid for ' . ACCESS_DAYS . ' days'
        : 'Request rejected']);
}

jsonResponse(['ok'=>false,'msg'=>'Bad request'], 400);
