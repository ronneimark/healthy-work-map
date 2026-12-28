<?php
/* Individual sign-in for the admin pages.
 * Each person has their own account and password. Administrators add people; a new person (or someone who
 * forgot their password) gets a one-time link to set their own password. Accounts live in
 * admin/private/users.json (closed to the web); passwords are stored only as hashes.
 * Loaded by the admin pages only; never served directly (see .htaccess).
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }
require_once __DIR__ . '/config.php';

const ROLES = ['admin' => 'Administrator', 'team' => 'Team member'];
const ROLE_HELP = ['admin' => 'updates the data, sees the Data Axle and Mergent data, corrects business details and contacts, verifies for public, reviews Mergent, merges records, makes records inactive and manages people',
  'team' => 'updates the data, sees the Data Axle and Mergent data, corrects business details and contacts in map popups, and verifies for public'];
// The Updater level was replaced by Team member: anyone saved as an Updater is read as a Team member
function role_of($r) { return $r === 'updater' ? 'team' : $r; }
// Contact editors from config.php, with the old 'updater' read as 'team'
function contact_editor_roles() { return array_values(array_unique(array_map('role_of', CONTACT_EDITORS))); }
const LINK_DAYS = 7;          // set-password links expire after this many days
const MAX_FAILS = 5;          // failed sign-ins before a 15-minute pause
const MIN_PASSWORD = 10;

/* ---------- licensed data (Data Axle and Mergent) ----------
   Data Axle and Mergent license their data to UIC for internal research only, so it is shown only to people an
   Administrator has given access (People page) who have also accepted the notice below. Everyone else, including
   visitors to the map, sees only public information and what the team has verified from public sources. */
const LICENSED_NOTICE = 'Data Axle and Mergent (D&B) data on this site is licensed to the University of Illinois Chicago for internal research only. Do not copy, export, share or publish it, or show it to people who are not signed in with access. Anything shown to the public must first be confirmed from a public source with the Verify for public tool.';
function has_licensed($u) { return $u ? isset(ROLES[role_of($u['role'] ?? '')]) : false; }   // every Administrator and Team member
function can_see_licensed($u) { return has_licensed($u) && !empty($u['licensed_ack']); }   // ...and the notice accepted

function private_dir() {
  $dir = __DIR__ . '/private/';
  if (!is_dir($dir)) mkdir($dir, 0700, true);
  if (!is_file($dir . '.htaccess')) file_put_contents($dir . '.htaccess', "Require all denied\n");
  return $dir;
}
function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/* ---------- account store (read-modify-write under a file lock) ---------- */
function users_path() { return private_dir() . 'users.json'; }
function load_users() {
  $p = users_path();
  $d = is_file($p) ? json_decode(file_get_contents($p), true) : null;
  $d = is_array($d) ? $d + ['users' => [], 'links' => [], 'fails' => []] : ['users' => [], 'links' => [], 'fails' => []];
  foreach ($d['users'] as &$u) if (is_array($u)) { $u['role'] = role_of($u['role'] ?? 'team'); unset($u['licensed']); }   // Updaters are now Team members
  unset($u);
  return $d;
}
function update_users(callable $fn) {
  $fp = fopen(users_path() . '.lock', 'c');
  flock($fp, LOCK_EX);
  $d = load_users();
  $result = $fn($d);
  $now = time();
  $d['links'] = array_filter($d['links'], fn($l) => $l['expires'] > $now);
  $d['fails'] = array_filter($d['fails'], fn($f) => $f['until'] > $now || $f['last'] > $now - 900);
  $tmp = users_path() . '.tmp';
  file_put_contents($tmp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  chmod($tmp, 0600);
  rename($tmp, users_path());
  flock($fp, LOCK_UN); fclose($fp);
  return $result;
}
function norm_email($e) { return strtolower(trim((string) $e)); }

/* ---------- activity log ---------- */
function log_activity($who, $what) {
  $line = json_encode(['at' => date('c'), 'who' => $who, 'what' => $what], JSON_UNESCAPED_UNICODE) . "\n";
  file_put_contents(private_dir() . 'activity.log', $line, FILE_APPEND | LOCK_EX);
}
function recent_activity($n = 60) {
  $p = private_dir() . 'activity.log';
  if (!is_file($p)) return [];
  $lines = array_slice(file($p, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), -$n);
  return array_reverse(array_map(fn($l) => json_decode($l, true), $lines));
}

/* ---------- one-time set-password links ---------- */
function make_link($email, $purpose) {
  $token = bin2hex(random_bytes(24));
  update_users(function (&$d) use ($token, $email, $purpose) {
    foreach ($d['links'] as $k => $l) if ($l['email'] === $email) unset($d['links'][$k]);   // only the newest link works
    $d['links'][hash('sha256', $token)] = ['email' => $email, 'purpose' => $purpose, 'expires' => time() + LINK_DAYS * 86400];
  });
  $scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
  $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
  return "$scheme://{$_SERVER['HTTP_HOST']}$dir/welcome.php?t=$token";
}
function find_link($token) {
  if (!preg_match('/^[0-9a-f]{48}$/', (string) $token)) return null;
  $l = load_users()['links'][hash('sha256', $token)] ?? null;
  return $l && $l['expires'] > time() ? $l : null;
}
function password_problem($p, $p2) {
  if (strlen($p) < MIN_PASSWORD) return 'Use at least ' . MIN_PASSWORD . ' characters.';
  if ($p !== $p2) return 'The two passwords do not match.';
  return '';
}

/* ---------- session ---------- */
function start_session() {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  session_name('gl_admin');
  session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
  session_start();
  if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
function csrf_field() { return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'; }
function check_csrf() {
  if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(400); exit('This form expired. Go back and reload the page.'); }
}
function sign_in_as($email) {
  session_regenerate_id(true);
  $_SESSION['user'] = $email;
  $_SESSION['since'] = time();
  update_users(function (&$d) use ($email) { $d['users'][$email]['last_login'] = date('c'); });
}

/* The signed-in person (with 'email'), or null. Never shows a page; used by api.php.
   Starts a session only when the browser already has one, so map visitors don't get a cookie. */
function current_user() {
  if (session_status() !== PHP_SESSION_ACTIVE) {
    if (empty($_COOKIE['gl_admin'])) return null;
    start_session();
  }
  if (empty($_SESSION['user'])) return null;
  $u = load_users()['users'][$_SESSION['user']] ?? null;
  if (!$u || !empty($u['disabled']) || ($u['pw_changed'] ?? 0) > ($_SESSION['since'] ?? 0)) return null;
  $u['email'] = $_SESSION['user'];
  unset($u['hash']);
  return $u;
}

/* Returns the signed-in person, or shows the first-run or sign-in page and stops. */
function require_login($role = null, $licensed = false) {
  start_session();
  $action = $_POST['action'] ?? '';
  $back = ['map' => '../map.html', 'list' => '../list.html'][$_GET['next'] ?? ''] ?? null;   // came from the map's Sign in button
  if ($action === 'logout') { check_csrf(); $_SESSION = []; session_destroy(); header('Location: ' . ($back ?? 'update.php')); exit; }
  $d = load_users();

  // First visit: create the first Administrator
  if (!$d['users']) {
    $err = '';
    $legacy = is_file(private_dir() . 'auth.json');   // the old shared password, if it was ever set
    if ($action === 'first_admin') {
      check_csrf();
      $email = norm_email($_POST['email'] ?? ''); $name = trim($_POST['name'] ?? '');
      if (!hash_equals(SETUP_CODE, strtoupper(trim($_POST['setup_code'] ?? '')))) { sleep(2); $err = 'That setup code is not right. It is in admin/config.php.'; }
      elseif ($email !== norm_email(FIRST_ADMIN_EMAIL)) $err = 'The first account must use ' . FIRST_ADMIN_EMAIL . ' (set in admin/config.php).';
      elseif ($name === '') $err = 'Enter your name.';
      elseif ($e = password_problem($_POST['password'] ?? '', $_POST['password2'] ?? '')) $err = $e;
      else {
        $hash = password_hash($_POST['password'], PASSWORD_DEFAULT);
        update_users(function (&$d) use ($email, $name, $hash) {
          $d['users'][$email] = ['name' => $name, 'role' => 'admin', 'hash' => $hash, 'created' => date('c'), 'added_by' => '(first account)', 'disabled' => false];
        });
        if ($legacy) unlink(private_dir() . 'auth.json');    // the old shared password stops working
        log_activity($email, 'created the first Administrator account');
        sign_in_as($email);
        header('Location: users.php'); exit;
      }
    }
    page_head('Create the first account');
    echo '<p>This is the first visit. Create the first Administrator account for ' . h(FIRST_ADMIN_EMAIL) . '; you can then add other people from the People page.</p>';
    if ($err) echo '<p class="err">' . h($err) . '</p>'; ?>
    <form method="post" class="card narrow"><?= csrf_field() ?><input type="hidden" name="action" value="first_admin">
      <label>Setup code (from admin/config.php)<input name="setup_code" autocomplete="off" required></label>
      <label>Your name<input name="name" value="<?= h($_POST['name'] ?? '') ?>" autocomplete="name" required></label>
      <label>Your email (used to sign in)<input type="email" name="email" value="<?= h(FIRST_ADMIN_EMAIL) ?>" autocomplete="username" readonly></label>
      <label>Password (<?= MIN_PASSWORD ?> characters or more)<input type="password" name="password" autocomplete="new-password" minlength="<?= MIN_PASSWORD ?>" required></label>
      <label>Type it again<input type="password" name="password2" autocomplete="new-password" required></label>
      <button class="btn primary">Create my account</button>
    </form>
    <?php page_foot(); exit;
  }

  // Signed in already?
  $me = isset($_SESSION['user']) ? ($d['users'][$_SESSION['user']] ?? null) : null;
  if ($me && empty($me['disabled']) && ($me['pw_changed'] ?? 0) <= ($_SESSION['since'] ?? 0)) {
    $me['email'] = $_SESSION['user'];
    if ($role === 'admin' && $me['role'] !== 'admin') { http_response_code(403); page_head('Not allowed', $me); echo '<p class="err">Only Administrators can open this page.</p>'; page_foot(); exit; }
    // people with access to the licensed data accept the notice once, before anything else
    if (has_licensed($me) && empty($me['licensed_ack'])) {
      if ($action === 'licensed_ack') {
        check_csrf();
        update_users(function (&$d) use ($me) { $d['users'][$me['email']]['licensed_ack'] = date('c'); });
        log_activity($me['email'], 'accepted the notice on Data Axle and Mergent data');
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'update.php')); exit;
      }
      page_head('Licensed data', $me); ?>
      <div class="card narrow" style="max-width:640px"><h2>Before you continue</h2>
        <p><?= h(LICENSED_NOTICE) ?></p>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="licensed_ack"><button class="btn primary">I understand</button></form></div>
      <?php page_foot(); exit;
    }
    if ($licensed && !can_see_licensed($me)) { http_response_code(403); page_head('Not allowed', $me); echo '<p class="err">This page uses Data Axle and Mergent data, which only people given access can see. An Administrator can give you access on the People page.</p>'; page_foot(); exit; }
    return $me;
  }
  if (isset($_SESSION['user'])) { $_SESSION = []; session_regenerate_id(true); $_SESSION['csrf'] = bin2hex(random_bytes(16)); }

  // Sign-in form
  $err = '';
  if ($action === 'login') {
    check_csrf();
    $email = norm_email($_POST['email'] ?? '');
    $key = hash('sha256', $email . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
    $f = $d['fails'][$key] ?? ['n' => 0, 'until' => 0, 'last' => 0];
    $u = $d['users'][$email] ?? null;
    if ($f['until'] > time()) $err = 'Too many tries. Wait ' . ceil(($f['until'] - time()) / 60) . ' minutes and try again.';
    elseif ($u && empty($u['disabled']) && !empty($u['hash']) && password_verify($_POST['password'] ?? '', $u['hash'])) {
      update_users(function (&$d) use ($key) { unset($d['fails'][$key]); });
      sign_in_as($email);
      $home = role_of($u['role'] ?? '') === 'admin' ? 'sources.php' : 'update.php';   // (Administrators start on Data Updates' list of every source)
      $next = $_GET['next'] ?? $home;
      if ($next === 'update.php' && !isset($_GET['next'])) $next = $home;
      header('Location: ' . ($back ?? (preg_match('/^(update|sources|users|account|contacts|mergent|merge|verify)\.php$/', $next) && ($next !== 'sources.php' || $home === 'sources.php') ? $next : $home))); exit;
    } else {
      sleep(1);
      update_users(function (&$d) use ($key) {
        $f = $d['fails'][$key] ?? ['n' => 0, 'until' => 0, 'last' => 0];
        $f['n']++; $f['last'] = time();
        if ($f['n'] >= MAX_FAILS) { $f['until'] = time() + 900; $f['n'] = 0; }
        $d['fails'][$key] = $f;
      });
      $err = 'That email and password don\'t match an active account.';
    }
  }
  page_head('Sign in');
  if ($err) echo '<p class="err">' . h($err) . '</p>'; ?>
  <form method="post" class="card narrow"><?= csrf_field() ?><input type="hidden" name="action" value="login">
    <label>Email<input type="email" name="email" value="<?= h($_POST['email'] ?? '') ?>" autocomplete="username" required autofocus></label>
    <label>Password<input type="password" name="password" autocomplete="current-password" required></label>
    <button class="btn primary">Sign in</button>
  </form>
  <p class="muted">Forgot your password, or need an account? Ask one of the map's Administrators for a set-password link.</p>
  <?php page_foot(); exit;
}

/* ---------- layout shared by the admin pages ---------- */
function page_head($title, $me = null) {
  $here = basename($_SERVER['SCRIPT_NAME']); ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer"><title><?= h($title) ?> · Workplace Record</title>
<style>
:root{--navy:#1a1a2e;--blue:#001E62;--link:#1a5fb4;--amber:#f2a900;--teal:#0f766e}
*{box-sizing:border-box}body{margin:0;font:15px/1.45 'Source Sans 3','Segoe UI',Arial,sans-serif;color:var(--navy);background:#f4f5f8}
header{background:var(--blue);color:#fff;padding:12px 20px;display:flex;align-items:center;gap:8px 18px;flex-wrap:wrap}
header h1{font-size:19px;margin:0;flex:1 1 320px}header a{color:#fff}
header nav{display:flex;gap:4px;flex-wrap:wrap;align-items:center}header nav a{padding:5px 10px;border-radius:6px;text-decoration:none}
header nav a[aria-current]{background:rgba(255,255,255,.18);font-weight:700}header nav a:hover{text-decoration:underline}
header form{display:inline}header .who{font-size:13px;opacity:.85;margin-left:6px}
.linkbtn{background:none;border:0;color:#fff;font:inherit;text-decoration:underline;cursor:pointer;padding:5px 6px}
main{max-width:1100px;margin:0 auto;padding:16px}
.card{background:#fff;border:1px solid #d9dce3;border-radius:10px;padding:16px 18px;margin:0 0 16px}
.narrow{max-width:440px}h2{font-size:18px;margin:0 0 8px}
label{display:block;font-weight:600;margin:0 0 12px}label input,label select{display:block;width:100%;padding:8px;margin-top:4px;font:inherit;border:1px solid #aab;border-radius:6px;background:#fff}
.btn{font:700 14px inherit;padding:9px 16px;border-radius:8px;border:1px solid #8890a6;background:#fff;color:var(--navy);cursor:pointer;box-shadow:0 2px 0 #8890a6}
.btn:active{transform:translateY(1px);box-shadow:0 1px 0 #8890a6}.btn.primary{background:var(--amber);border-color:#b07b00;box-shadow:0 2px 0 #b07b00}
.btn.small{font-size:12px;padding:4px 10px}.btn:disabled{opacity:.6;cursor:wait}.btn.danger{border-color:#a12a2a;color:#a12a2a;box-shadow:0 2px 0 #a12a2a}
.row{display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin-top:12px}.publish{border-top:1px solid #ddd;padding-top:14px;margin-top:18px}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin:8px 0}
.stats div{background:#f4f5f8;border-radius:8px;padding:10px}.stats b{display:block;font-size:20px}.stats span{font-size:13px;color:#555}
.muted{color:#5a6070;font-size:13px}.small{font-size:12px;color:#555}.nowrap{white-space:nowrap}
.ok{background:#e3f4ef;border:1px solid var(--teal);padding:10px 14px;border-radius:8px}.err{background:#fff3cd;border:1px solid #7a5c00;padding:10px 14px;border-radius:8px}
details.grp{margin:12px 0;border:1px solid #e1e3ea;border-radius:8px;padding:8px 12px}details.grp summary{font-weight:700;cursor:pointer}
table{border-collapse:collapse;width:100%;margin:6px 0 10px;font-size:14px}th,td{text-align:left;padding:5px 8px;border-bottom:1px solid #eceef3;vertical-align:top}th{font-size:12px;text-transform:uppercase;color:#555}
td input,td select{padding:4px 6px;font:inherit;border:1px solid #aab;border-radius:4px}form.inline{display:inline}.log{margin:0 0 8px;padding-left:18px;color:#444}
.grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:0 14px}
.linkbox{display:flex;gap:8px;margin:8px 0}.linkbox input{flex:1;padding:8px;font:13px monospace;border:1px solid #aab;border-radius:6px}
.tag{display:inline-block;font-size:12px;padding:1px 7px;border-radius:10px;background:#e8ebf3}.tag.off{background:#f3e3e3;color:#7a1f1f}
code{background:#eef;padding:1px 4px;border-radius:3px}tr.rejected td{color:#999}tr.accepted td{background:#eef8f5}tr.accepted .decision{color:#0b5a54;font-weight:700}tr.failed .decision{color:#a12a2a;font-weight:700}.btn.small.accept{border-color:#0f766e;color:#0b5a54;box-shadow:0 2px 0 #0f766e}.btn.small.reject{border-color:#a12a2a;color:#a12a2a;box-shadow:0 2px 0 #a12a2a}a.btn{text-decoration:none;display:inline-block}
</style></head><body>
<header><h1>Workplace Record · <?= h($title) ?></h1>
<nav>
  <a href="../map.html">Map</a>
  <?php if ($me): ?>
  <?php if ($me['role'] !== 'admin'): ?><a href="update.php" <?= $here === 'update.php' ? 'aria-current="page"' : '' ?>>Data Updates</a><?php endif; ?>
  <a href="contacts.php" <?= $here === 'contacts.php' ? 'aria-current="page"' : '' ?>>Contacts</a>
  <?php if (has_licensed($me)): ?><a href="news.php" <?= $here === 'news.php' ? 'aria-current="page"' : '' ?>>News stories</a><?php endif; ?>
  <?php if (can_see_licensed($me)): ?><a href="verify.php" <?= $here === 'verify.php' ? 'aria-current="page"' : '' ?>>Verify for public</a><?php endif; ?>
  <?php if ($me['role'] === 'admin' && can_see_licensed($me)): ?><a href="mergent.php" <?= $here === 'mergent.php' ? 'aria-current="page"' : '' ?>>Mergent review</a><a href="food.php" <?= $here === 'food.php' ? 'aria-current="page"' : '' ?>>Food inspection review</a><a href="merge.php" <?= $here === 'merge.php' ? 'aria-current="page"' : '' ?>>Merge records</a><?php endif; ?>
  <?php if ($me['role'] === 'admin'): ?><a href="sources.php" <?= $here === 'sources.php' || $here === 'update.php' ? 'aria-current="page"' : '' ?>>Data Updates</a><a href="users.php" <?= $here === 'users.php' ? 'aria-current="page"' : '' ?>>People</a><?php endif; ?>
  <a href="account.php" <?= $here === 'account.php' ? 'aria-current="page"' : '' ?>>My account</a>
  <form method="post" action="update.php"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button class="linkbtn">Sign out</button></form>
  <span class="who"><?= h($me['name']) ?></span>
  <?php endif; ?>
</nav></header><main>
<?php }
function page_foot() { ?>
<style>
.gl-confirm-note { display: inline-block; margin: 0 6px; padding: 3px 8px; border-radius: 6px; background: #fff4d6; border: 1px solid #e0b84a; color: #5a4300; font-size: 13px; font-weight: 600; }
button.gl-armed { outline: 3px solid #e0b84a; outline-offset: 1px; }
</style>
<script>
/* Confirming on the page itself, not with a browser pop-up (some browsers and app windows block pop-ups and quietly answer
   "no", so the button seemed to do nothing). The first click shows the question next to the button and changes it to
   "Click again to confirm"; a second click within 10 seconds goes ahead. Forms ask first when they carry data-confirm. */
(function () {
  window.glConfirm = function (btn, question) {
    if (btn.dataset.glArmed === '1') { disarm(btn); return true; }
    document.querySelectorAll('button.gl-armed').forEach(disarm);
    btn.dataset.glArmed = '1'; btn.dataset.glLabel = btn.innerHTML; btn.classList.add('gl-armed');
    btn.textContent = 'Click again to confirm';
    var note = document.createElement('span'); note.className = 'gl-confirm-note'; note.setAttribute('role', 'alert'); note.textContent = question;
    btn.insertAdjacentElement('afterend', note); btn._glNote = note;
    btn._glTimer = setTimeout(function () { disarm(btn); }, 10000);
    return false;
  };
  function disarm(btn) {
    if (btn.dataset.glArmed !== '1') return;
    clearTimeout(btn._glTimer); btn.dataset.glArmed = ''; btn.classList.remove('gl-armed'); btn.innerHTML = btn.dataset.glLabel;
    if (btn._glNote) btn._glNote.remove(); btn._glNote = null;
  }
  window.glDisarm = disarm;
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') document.querySelectorAll('button.gl-armed').forEach(disarm); });
  document.addEventListener('submit', function (e) {
    var f = e.target; if (!f.dataset || !f.dataset.confirm) return;
    var btn = e.submitter || f.querySelector('button'); if (!btn) return;
    if (!window.glConfirm(btn, f.dataset.confirm)) e.preventDefault();
  }, true);
})();
</script>
</main></body></html>
<?php }
