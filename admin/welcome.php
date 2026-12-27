<?php
/* One-time link page: a new person sets their password, or someone who forgot theirs sets a new one. */
define('GL_ADMIN', 1);
require __DIR__ . '/auth.php';
start_session();
$token = $_GET['t'] ?? '';
$link = find_link($token);
$user = $link ? (load_users()['users'][$link['email']] ?? null) : null;
if (!$link || !$user || !empty($user['disabled'])) {
  page_head('Link not valid');
  echo '<p class="err">This link has expired or has already been used. Ask one of the map\'s Administrators for a new one.</p><p><a href="update.php">Go to sign in</a></p>';
  page_foot(); exit;
}
$err = '';
if (($_POST['action'] ?? '') === 'set_password') {
  check_csrf();
  if ($e = password_problem($_POST['password'] ?? '', $_POST['password2'] ?? '')) $err = $e;
  else {
    $hash = password_hash($_POST['password'], PASSWORD_DEFAULT);
    $email = $link['email'];
    $th = hash('sha256', $token);
    update_users(function (&$d) use ($email, $hash, $th) {
      $d['users'][$email]['hash'] = $hash;
      $d['users'][$email]['pw_changed'] = time();   // signs out any other session with the old password
      unset($d['links'][$th]);
    });
    log_activity($email, $link['purpose'] === 'invite' ? 'set their password and joined' : 'set a new password from a reset link');
    sign_in_as($email);
    header('Location: update.php'); exit;
  }
}
page_head($link['purpose'] === 'invite' ? 'Welcome' : 'Set a new password');
?>
<p><?= $link['purpose'] === 'invite'
  ? 'Hello ' . h($user['name']) . '. You have been added as ' . 'an ' . h(ROLES[$user['role']]) . ' (' . h(ROLE_HELP[$user['role']]) . '). Choose your password to finish.'
  : 'Hello ' . h($user['name']) . '. Choose a new password. Your old one will stop working.' ?></p>
<?php if ($err) echo '<p class="err">' . h($err) . '</p>'; ?>
<form method="post" class="card narrow"><?= csrf_field() ?><input type="hidden" name="action" value="set_password">
  <label>Email (used to sign in)<input type="email" value="<?= h($link['email']) ?>" autocomplete="username" readonly></label>
  <label>Password (<?= MIN_PASSWORD ?> characters or more)<input type="password" name="password" autocomplete="new-password" minlength="<?= MIN_PASSWORD ?>" required autofocus></label>
  <label>Type it again<input type="password" name="password2" autocomplete="new-password" required></label>
  <button class="btn primary">Save password and sign in</button>
</form>
<p class="muted">This link works once and expires <?= h(date('n/j/Y', $link['expires'])) ?>.</p>
<?php page_foot();
