<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/helpers.php';

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    echo 'Missing research id';
    exit;
}

$stmt = $pdo->prepare(
    "SELECT research_title, abstract, keywords, year_completed, access_status::text AS access_status, prog_id
     FROM research_work WHERE research_id = ? AND work_status = 'active'"
);
$stmt->execute([$id]);
$row = $stmt->fetch();
if (!$row) {
    http_response_code(404);
    echo 'Research output not found';
    exit;
}

$canOpen = canOpenFullText($pdo, $id, $row['access_status']);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?= htmlspecialchars($row['research_title'], ENT_QUOTES, 'UTF-8') ?></title>
  <style>
    body { font-family: Arial, sans-serif; max-width: 760px; margin: 32px auto; padding: 0 20px; color: #222; }
    h1 { font-size: 28px; margin-bottom: 12px; }
    .meta { color: #555; margin-bottom: 18px; }
    .abstract { white-space: pre-wrap; line-height: 1.6; }
    .badge { display:inline-block; padding: 6px 10px; border-radius: 999px; background:#f4f4f4; font-size: 12px; }
  </style>
</head>
<body>
  <div class="badge"><?= htmlspecialchars($row['access_status'], ENT_QUOTES, 'UTF-8') ?> research output</div>
  <h1><?= htmlspecialchars($row['research_title'], ENT_QUOTES, 'UTF-8') ?></h1>
  <div class="meta">Year: <?= htmlspecialchars((string) $row['year_completed'], ENT_QUOTES, 'UTF-8') ?> &nbsp;|&nbsp; Keywords: <?= htmlspecialchars((string) ($row['keywords'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
  <div class="abstract"><?= nl2br(htmlspecialchars((string) ($row['abstract'] ?? ''), ENT_QUOTES, 'UTF-8')) ?></div>
  <?php if (!$canOpen): ?>
    <p><strong>Full text access is restricted.</strong> Please submit a request through the archive.</p>
  <?php endif; ?>
</body>
</html>
