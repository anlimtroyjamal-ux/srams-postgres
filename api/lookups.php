<?php
/* GET /api/lookups.php — dropdown data for the whole front end */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requireLogin();

// Filter sections based on role: Advisers see only their sections, Admins/PH see all
$secSql = "SELECT sec_id AS id, sec_code AS code FROM section";
$secParams = [];

if (!can('grant_program_head') && !can('archive_research')) {
    $secSql .= " WHERE CA_id_no = ?";
    $secParams[] = $_SESSION['id_no'] ?? '';
}
$secSql .= " ORDER BY sec_code";

$secStmt = $pdo->prepare($secSql);
$secStmt->execute($secParams);

jsonResponse([
    'ok' => true,
    'programs' => $pdo->query(
        "SELECT prog_id AS id, prog_code AS code, prog_name AS name
         FROM program ORDER BY prog_code")->fetchAll(),
    'agenda' => $pdo->query(
        "SELECT agenda_id AS id, agenda_title AS name
         FROM research_agenda WHERE agenda_status='active' ORDER BY agenda_title")->fetchAll(),
    'years' => $pdo->query(
        "SELECT DISTINCT year_completed AS y FROM research_work
         WHERE work_status='active' ORDER BY y DESC")->fetchAll(PDO::FETCH_COLUMN),
    'sections' => $secStmt->fetchAll(),
]);