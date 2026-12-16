<?php
/* ============================================================
   SRAMS — sign-in page
   ============================================================ */
session_start();
if (isset($_SESSION['user_id'])) { header('Location: dashboard.php'); exit; }

$errors = [
    'invalid'  => 'Incorrect email or password.',
    'inactive' => 'This account has been deactivated. Please contact the librarian.',
    'empty'    => 'Enter both your email and password.',
    'cooldown' => 'You can try signing in now.',
];
$errorCode = $_GET['error'] ?? '';
$error = is_string($errorCode) ? ($errors[$errorCode] ?? null) : null;
$email = $_GET['e'] ?? '';
if ($errorCode === 'invalid' || $errorCode === 'cooldown') {
    $email = $_SESSION['login_email'] ?? $email;
}

$cooldown = 0;
if ($errorCode === 'cooldown' && isset($_SESSION['login_email'])) {
    require_once __DIR__ . '/config/db.php';
    require_once __DIR__ . '/includes/login_cooldown.php';
    $cooldown = loginCooldownSeconds($pdo, $_SESSION['login_email']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sign in &middot; SRAMS</title>
<link rel="icon" href="hnuseal.png">
<link href="https://fonts.googleapis.com/css2?family=Spectral:wght@400;500;600;700&family=IBM+Plex+Sans:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/style.css?v=20261212-1">
</head>
<body>
<div class="login-wrap">
  <form class="login-panel" method="POST" action="login_process.php" autocomplete="on">
    <div class="brand">
      <div class="brand-mark"><img src="hnuseal.png" alt="Holy Name University seal"></div>
      <div><strong>SRAMS</strong><span>Student Research Archive Management System</span></div>
    </div>

    <?php if ($cooldown > 0): ?>
      <div class="login-error" id="cooldown-message" role="status">
        Too many incorrect sign-in attempts. Try again in
        <span id="login-cooldown" role="timer" aria-live="off" data-seconds="<?= $cooldown ?>"><?= sprintf('%d:%02d', intdiv($cooldown, 60), $cooldown % 60) ?></span>.
      </div>
      <script src="assets/login-cooldown.js" defer></script>
    <?php elseif ($error): ?>
      <div class="login-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <h1>Sign in to the archive</h1>
    <p class="sub">Holy Name University &middot; Research repository portal</p>

    <div class="field">
      <label for="email">Institutional email</label>
      <input id="email" name="email" type="email" required autofocus
             placeholder="name@hnu.edu.ph"
             value="<?= htmlspecialchars(is_string($email) ? $email : '') ?>">
    </div>
    <div class="field">
      <label for="password">Password</label>
      <input id="password" name="password" type="password" required>
    </div>

    <button type="submit" class="btn btn-primary" style="width:100%">Sign in</button>

    <div class="demo-note">
      Accounts are created by the librarian, your program head, or your class
      adviser. If you have not received your credentials, contact them first.
    </div>
  </form>

  <div class="login-art">
    <img class="seal-wm" src="hnuseal.png" alt="" aria-hidden="true">
    <div class="brand-mark crest"><img src="hnuseal.png" alt=""></div>
    <svg class="shelves" viewBox="0 0 600 800" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
      <g fill="none" stroke="#2E6B50" stroke-width="2">
        <line x1="0" y1="160" x2="600" y2="160"/><line x1="0" y1="320" x2="600" y2="320"/>
        <line x1="0" y1="480" x2="600" y2="480"/><line x1="0" y1="640" x2="600" y2="640"/>
      </g>
      <g fill="#2E6B50">
        <rect x="40" y="70" width="26" height="90" rx="2"/><rect x="72" y="86" width="20" height="74" rx="2"/>
        <rect x="98" y="60" width="30" height="100" rx="2"/><rect x="170" y="78" width="24" height="82" rx="2"/>
        <rect x="200" y="66" width="22" height="94" rx="2"/><rect x="300" y="82" width="28" height="78" rx="2"/>
        <rect x="334" y="70" width="20" height="90" rx="2"/><rect x="440" y="76" width="26" height="84" rx="2"/>
        <rect x="60" y="236" width="24" height="84" rx="2"/><rect x="90" y="222" width="28" height="98" rx="2"/>
        <rect x="190" y="240" width="22" height="80" rx="2"/><rect x="218" y="228" width="26" height="92" rx="2"/>
        <rect x="330" y="234" width="24" height="86" rx="2"/><rect x="360" y="220" width="20" height="100" rx="2"/>
        <rect x="470" y="238" width="28" height="82" rx="2"/>
        <rect x="50" y="392" width="26" height="88" rx="2"/><rect x="140" y="380" width="22" height="100" rx="2"/>
        <rect x="168" y="398" width="28" height="82" rx="2"/><rect x="280" y="386" width="24" height="94" rx="2"/>
        <rect x="400" y="394" width="26" height="86" rx="2"/><rect x="432" y="382" width="20" height="98" rx="2"/>
        <rect x="80" y="552" width="24" height="88" rx="2"/><rect x="110" y="540" width="28" height="100" rx="2"/>
        <rect x="240" y="556" width="22" height="84" rx="2"/><rect x="350" y="544" width="26" height="96" rx="2"/>
        <rect x="382" y="558" width="20" height="82" rx="2"/><rect x="490" y="548" width="28" height="92" rx="2"/>
      </g>
    </svg>
    <blockquote>&ldquo;Every study a student finishes deserves a shelf that never runs out of space.&rdquo;
      <cite>HNU Center for Research and Publications</cite>
    </blockquote>
  </div>
</div>
</body>
</html>
