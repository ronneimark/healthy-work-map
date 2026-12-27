<?php
/* My account: change your name or password. */
define('GL_ADMIN', 1);
require __DIR__ . '/auth.php';
$me = require_login();
$msg = ''; $err = '';
$action = $_POST['action'] ?? '';
if ($action) check_csrf();
if ($action === 'name') {
  $name = trim($_POST['name'] ?? '');
  if ($name === '') $err = 'Enter your name.';
  else { update_users(function (&$d) use ($me, $name) { $d['users'][$me['email']]['name'] = $name; }); $me['name'] = $name; $msg = 'Name saved.'; }
} elseif ($action === 'password') {
  $u = load_users()['users'][$me['email']];
  if (!password_verify($_POST['current'] ?? '', $u['hash'])) { sleep(1); $err = 'Your current password is not right.'; }
  elseif ($e = password_problem($_POST['password'] ?? '', $_POST['password2'] ?? '')) $err = $e;
  else {
    $hash = password_hash($_POST['password'], PASSWORD_DEFAULT);
    update_users(function (&$d) use ($me, $hash) { $d['users'][$me['email']]['hash'] = $hash; $d['users'][$me['email']]['pw_changed'] = time(); });
    $_SESSION['since'] = time();   // stay signed in here; other devices are signed out
    log_activity($me['email'], 'changed their password');
    $msg = 'Password changed. Any other device signed in to your account has been signed out.';
  }
}
page_head('My account', $me);
if ($msg) echo '<p class="ok">' . h($msg) . '</p>';
if ($err) echo '<p class="err">' . h($err) . '</p>';
?>
<section class="card narrow">
  <p><b><?= h($me['email']) ?></b><br><span class="muted"><?= h(ROLES[$me['role']]) ?>: <?= h(ROLE_HELP[$me['role']]) ?></span></p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="name">
    <label>Name<input name="name" value="<?= h($me['name']) ?>" autocomplete="name" required></label>
    <button class="btn">Save name</button>
  </form>
</section>
<section class="card narrow">
  <h2>Change password</h2>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="password">
    <input type="email" value="<?= h($me['email']) ?>" autocomplete="username" hidden>
    <label>Current password<input type="password" name="current" autocomplete="current-password" required></label>
    <label>New password (<?= MIN_PASSWORD ?> characters or more)<input type="password" name="password" autocomplete="new-password" minlength="<?= MIN_PASSWORD ?>" required></label>
    <label>Type it again<input type="password" name="password2" autocomplete="new-password" required></label>
    <button class="btn primary">Change password</button>
  </form>
</section>
<?php page_foot();
