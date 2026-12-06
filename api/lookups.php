<?php
/* GET /api/lookups.php — dropdown data for the whole front end */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requireLogin();

// Filter sections based on role: Advisers see only their sections, Admins/PH see all
$secSql = "SELECT sec.sec_id AS id,
                  CASE WHEN c.course_name IS NULL THEN sec.sec_code
                       ELSE c.course_name || ' — ' || sec.sec_code END AS code
           FROM section sec LEFT JOIN course c ON c.course_id = sec.course_id";
$secParams = [];

if (!can('grant_program_head') && !can('archive_research')) {
    $secSql .= " WHERE sec.CA_id_no = ?";
    $secParams[] = $_SESSION['id_no'] ?? '';
}
$secSql .= " ORDER BY code";

$secStmt = $pdo->prepare($secSql);
$secStmt->execute($secParams);

jsonResponse([
    'ok' => true,
    'programs' => $pdo->query(
        "SELECT p.prog_id AS id, p.prog_code AS code, p.prog_name AS name,
                c.college_id AS college_id, c.college_name AS college
         FROM program p
         JOIN department d ON d.dept_id = p.dept_id
         JOIN college c ON c.college_id = d.college_id
         ORDER BY c.college_name, p.prog_code")->fetchAll(),
    'agenda' => $pdo->query(
        "SELECT agenda_id AS id, agenda_title AS name
         FROM research_agenda WHERE agenda_status='active' AND approval_status='approved' ORDER BY agenda_title")->fetchAll(),
    'years' => $pdo->query(
        "SELECT DISTINCT year_completed AS y FROM research_work
         WHERE work_status='active' ORDER BY y DESC")->fetchAll(PDO::FETCH_COLUMN),
    'popularKeywords' => $pdo->query(
        "SELECT MIN(btrim(parts.keyword)) AS name,
                COUNT(DISTINCT rw.research_id) AS uses
         FROM research_work rw
         CROSS JOIN LATERAL regexp_split_to_table(COALESCE(rw.keywords, ''), ',') AS parts(keyword)
         WHERE rw.work_status = 'active' AND btrim(parts.keyword) <> ''
         GROUP BY lower(btrim(parts.keyword))
         ORDER BY uses DESC, name ASC LIMIT 20")->fetchAll(),
    'authors' => $pdo->query(
        "SELECT u.user_id AS id,
                COALESCE(s.name, f.name, a.name, u.email) AS name,
                CASE WHEN s.user_id IS NOT NULL THEN 'Student'
                     WHEN f.user_id IS NOT NULL THEN 'Faculty'
                     ELSE 'Administrator' END AS type,
                COALESCE(sp.prog_code, fp.prog_code, ap.prog_code) AS program
         FROM app_user u
         LEFT JOIN student s ON s.user_id = u.user_id
         LEFT JOIN section sec ON sec.sec_id = s.sec_id
         LEFT JOIN course c ON c.course_id = sec.course_id
         LEFT JOIN program sp ON sp.prog_id = c.prog_id
         LEFT JOIN faculty f ON f.user_id = u.user_id
         LEFT JOIN program fp ON fp.prog_id = f.prog_id
         LEFT JOIN admin_head a ON a.user_id = u.user_id
         LEFT JOIN program ap ON ap.prog_id = a.prog_id
         WHERE (s.user_id IS NOT NULL AND s.acc_status = 'active' AND s.stud_status = 'enrolled')
            OR (f.user_id IS NOT NULL AND f.acc_status = 'active')
            OR (a.user_id IS NOT NULL AND a.acc_status = 'active')
         ORDER BY name, u.user_id")->fetchAll(),
    'sections' => $secStmt->fetchAll(),
]);
