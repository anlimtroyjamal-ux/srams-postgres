<?php
/* ============================================================
   SRAMS — one shell for every role.
   The session decides which navigation and pages app.js renders,
   so the role cannot be changed from the browser.
   ============================================================ */
require_once __DIR__ . '/includes/auth.php';
requireLogin();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>SRAMS &middot; <?= htmlspecialchars($_SESSION['name']) ?></title>
<link rel="icon" href="hnuseal.png">
<link href="https://fonts.googleapis.com/css2?family=Spectral:wght@400;500;600;700&family=IBM+Plex+Sans:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/style.css?v=20261209-1">
</head>
<body>
<div class="app">
  <aside class="sidebar" id="sidebar">
    <div class="brand">
      <div class="brand-mark"><img src="hnuseal.png" alt="Holy Name University seal"></div>
      <div><strong>SRAMS</strong><span>HNU Research Archive</span></div>
    </div>
    <div class="role-chip">Signed in as<b id="roleName">&mdash;</b></div>
    <nav class="nav" id="navList" aria-label="Main navigation"></nav>
    <div class="sidebar-foot">
      <div class="avatar" id="avatarTxt"></div>
      <div class="who"><b id="whoName"></b><span id="whoRole"></span></div>
      <button class="out" onclick="confirmSignOut()" title="Sign out" aria-label="Sign out">
        <span aria-hidden="true">&#9099;</span><span>Sign out</span>
      </button>
    </div>
  </aside>
  <div class="scrim" id="scrim" onclick="closeSidebar()"></div>

  <main class="main">
    <button class="btn btn-ghost btn-sm menu-toggle" onclick="openSidebar()">&#9776; Menu</button>
    <?php if (!empty($_SESSION['must_change'])): ?>
      <div class="pw-banner">
        <b>Change your password.</b> You are signed in with a temporary password.
        Open <em>Account settings</em> and set a new one.
      </div>
    <?php endif; ?>
    <div id="pages"></div>
  </main>
</div>

<script>
/* Handed from PHP to JavaScript. The permission list is used only to
   show or hide controls; every endpoint checks it again on the server. */
const SESSION = {
  userId:       <?= json_encode($_SESSION['user_id']) ?>,
  role:        <?= json_encode($_SESSION['role']) ?>,
  baseRole:    <?= json_encode($_SESSION['base_role']) ?>,
  progId:      <?= json_encode($_SESSION['prog_id'] ?? null) ?>,
  name:        <?= json_encode($_SESSION['name']) ?>,
  idNo:        <?= json_encode($_SESSION['id_no']) ?>,
  permissions: <?= json_encode($_SESSION['permissions']) ?>
};
</script>
<script src="assets/qrcode-generator.js?v=20261107-2"></script>
<script src="assets/qrcode-generator-utf8.js?v=20261107-2"></script>
<script src="assets/qr-payload.js?v=20261107-3"></script>
<script src="assets/app.js?v=20261209-2"></script>
<script>initApp(SESSION.role);</script>
</body>
</html>
