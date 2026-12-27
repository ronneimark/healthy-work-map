<?php
/* People: Administrators add people, change roles, send set-password links, and turn accounts off. */
define('GL_ADMIN', 1);
require __DIR__ . '/auth.php';
$me = require_login('admin');
$msg = ''; $err = ''; $newLink = null;
$action = $_POST['action'] ?? '';
if ($action) check_csrf();
$d = load_users();
$email = norm_email($_POST['email'] ?? '');
$target = $d['users'][$email] ?? null;
$activeAdmins = count(array_filter($d['users'], fn($u) => $u['role'] === 'admin' && empty($u['disabled'])));
$mailto = function ($email, $name, $url, $purpose) {
  $subject = $purpose === 'invite' ? 'Your account for the Workplace Record map' : 'Set a new password for the Workplace Record map';
  $body = "Hi $name,\n\n" . ($purpose === 'invite' ? 'You have been added to the update page for the Workplace Record map. ' : '')
    . "Open this link to choose your password (it works once and expires in " . LINK_DAYS . " days):\n\n$url\n\nAfterwards, sign in at the same page with this email address.";
  return 'mailto:' . rawurlencode($email) . '?subject=' . rawurlencode($subject) . '&body=' . rawurlencode($body);
};

if ($action === 'add') {
  $name = trim($_POST['name'] ?? ''); $role = $_POST['role'] ?? 'team';
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'Enter a valid email address.';
  elseif ($name === '') $err = 'Enter the person\'s name.';
  elseif (!isset(ROLES[$role])) $err = 'Choose a role.';
  elseif ($target) $err = "$email already has an account. Use \"New link\" below if they need to set a password.";
  else {
    update_users(function (&$d) use ($email, $name, $role, $me) {
      $d['users'][$email] = ['name' => $name, 'role' => $role, 'hash' => '', 'created' => date('c'), 'added_by' => $me['email'], 'disabled' => false];
    });
    $newLink = ['email' => $email, 'name' => $name, 'url' => make_link($email, 'invite'), 'purpose' => 'invite'];
    log_activity($me['email'], "added $name ($email) as " . ROLES[$role]);
    $msg = "$name was added. Send them the link below so they can choose their password.";
  }
} elseif ($target) {
  $self = $email === $me['email'];
  $lastAdmin = $target['role'] === 'admin' && empty($target['disabled']) && $activeAdmins <= 1;
  if ($action === 'link') {
    $purpose = $target['hash'] ? 'reset' : 'invite';
    $newLink = ['email' => $email, 'name' => $target['name'], 'url' => make_link($email, $purpose), 'purpose' => $purpose];
    log_activity($me['email'], "made a set-password link for {$target['name']} ($email)");
    $msg = 'New link made for ' . $target['name'] . '. Any earlier link for them no longer works.' . ($target['hash'] ? ' Their current password keeps working until they use it.' : '');
  } elseif ($action === 'role' && isset(ROLES[$_POST['role'] ?? ''])) {
    $role = $_POST['role'];
    if ($self) $err = 'You can\'t change your own role. Another Administrator can.';
    elseif ($lastAdmin && $role !== 'admin') $err = 'There must always be at least one active Administrator.';
    else { update_users(function (&$d) use ($email, $role) { $d['users'][$email]['role'] = $role; }); log_activity($me['email'], "made {$target['name']} ($email) " . ROLES[$role]); $msg = $target['name'] . ' is now ' . ROLES[$role] . '.'; }
  } elseif ($action === 'disable' || $action === 'enable') {
    $off = $action === 'disable';
    if ($self) $err = 'You can\'t turn off your own account.';
    elseif ($off && $lastAdmin) $err = 'There must always be at least one active Administrator.';
    else {
      update_users(function (&$d) use ($email, $off) {
        $d['users'][$email]['disabled'] = $off;
        if ($off) foreach ($d['links'] as $k => $l) if ($l['email'] === $email) unset($d['links'][$k]);
      });
      log_activity($me['email'], ($off ? 'turned off' : 'turned back on') . " the account of {$target['name']} ($email)");
      $msg = $target['name'] . ($off ? '\'s account is turned off and signed out everywhere.' : '\'s account is turned back on.');
    }
  } elseif ($action === 'remove') {
    if ($self) $err = 'You can\'t remove your own account.';
    elseif ($lastAdmin) $err = 'There must always be at least one active Administrator.';
    else {
      update_users(function (&$d) use ($email) { unset($d['users'][$email]); foreach ($d['links'] as $k => $l) if ($l['email'] === $email) unset($d['links'][$k]); });
      log_activity($me['email'], "removed the account of {$target['name']} ($email)");
      $msg = $target['name'] . ' was removed.';
    }
  }
}
$d = load_users();
$pending = []; foreach ($d['links'] as $l) $pending[$l['email']] = $l['expires'];
uasort($d['users'], fn($a, $b) => strcasecmp($a['name'], $b['name']));
$when = fn($iso) => $iso ? date('n/j/Y g:i a', strtotime($iso)) : '—';

page_head('People', $me);
if ($msg) echo '<p class="ok">' . h($msg) . '</p>';
if ($err) echo '<p class="err">' . h($err) . '</p>';
if ($newLink): ?>
<section class="card">
  <h2>Set-password link for <?= h($newLink['name']) ?></h2>
  <p class="muted">Send this to <?= h($newLink['email']) ?> yourself. It works once and expires in <?= LINK_DAYS ?> days. It won't be shown again, but you can always make a new one.</p>
  <div class="linkbox"><input id="newlink" value="<?= h($newLink['url']) ?>" readonly onclick="this.select()">
    <button type="button" class="btn" onclick="navigator.clipboard.writeText(document.getElementById('newlink').value).then(()=>{this.textContent='Copied'})">Copy</button></div>
  <a class="btn" href="<?= h($mailto($newLink['email'], $newLink['name'], $newLink['url'], $newLink['purpose'])) ?>">Open an email with the link</a>
</section>
<?php endif; ?>

<section class="card">
  <h2>Add a person</h2>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <div class="grid2">
      <label>Name<input name="name" required></label>
      <label>Email (they sign in with it)<input type="email" name="email" required></label>
      <label>Role<select name="role"><?php foreach (ROLES as $k => $v) echo '<option value="' . $k . '"' . ($k === 'team' ? ' selected' : '') . '>' . h($v) . ': ' . h(ROLE_HELP[$k]) . '</option>'; ?></select></label>
    </div>
    <p class="small" style="margin:4px 0 10px">Everyone you add sees the Data Axle and Mergent data, so add only people covered by UIC's licenses for these sources (usually UIC faculty, staff and students). They accept a notice on how it may be used when they first sign in.</p>
    <button class="btn primary">Add and make a set-password link</button>
  </form>
</section>

<section class="card">
  <h2>People (<?= count($d['users']) ?>)</h2>
  <table><thead><tr><th>Name</th><th>Role</th><th>Use notice</th><th>Status</th><th>Last sign-in</th><th></th></tr></thead><tbody>
  <?php foreach ($d['users'] as $em => $u): $self = $em === $me['email'];
    $status = !empty($u['disabled']) ? '<span class="tag off">Turned off</span>'
      : (!$u['hash'] ? '<span class="tag">Hasn\'t set a password yet</span>' . (isset($pending[$em]) ? '<br><span class="small">link expires ' . h(date('n/j', $pending[$em])) . '</span>' : '<br><span class="small">link expired</span>')
      : 'Active' . (isset($pending[$em]) ? '<br><span class="small">reset link out, expires ' . h(date('n/j', $pending[$em])) . '</span>' : '')); ?>
    <tr>
      <td><b><?= h($u['name']) ?></b><?= $self ? ' <span class="small">(you)</span>' : '' ?><br><span class="small"><?= h($em) ?></span></td>
      <td><?php if ($self): echo h(ROLES[$u['role']]); else: ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="role"><input type="hidden" name="email" value="<?= h($em) ?>">
          <select name="role" onchange="this.form.submit()" aria-label="Role for <?= h($u['name']) ?>"><?php foreach (ROLES as $k => $v) echo '<option value="' . $k . '"' . ($k === $u['role'] ? ' selected' : '') . '>' . h($v) . '</option>'; ?></select></form>
      <?php endif; ?></td>
      <td class="small"><?= !empty($u['licensed_ack']) ? 'Accepted ' . h(date('n/j/Y', strtotime($u['licensed_ack']))) : 'Not yet (asked at next sign-in)' ?></td>
      <td><?= $status ?></td>
      <td class="small"><?= h($when($u['last_login'] ?? '')) ?></td>
      <td class="nowrap"><?php if (!$self): ?>
        <?php if (empty($u['disabled'])): ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="link"><input type="hidden" name="email" value="<?= h($em) ?>"><button class="btn small" title="Make a one-time link to set a password"><?= $u['hash'] ? 'Password reset link' : 'New invite link' ?></button></form>
        <?php endif; ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="<?= empty($u['disabled']) ? 'disable' : 'enable' ?>"><input type="hidden" name="email" value="<?= h($em) ?>"><button class="btn small"><?= empty($u['disabled']) ? 'Turn off' : 'Turn on' ?></button></form>
        <form method="post" class="inline" data-confirm="Remove <?= h($u['name']) ?>? This can't be undone."><?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="email" value="<?= h($em) ?>"><button class="btn small danger">Remove</button></form>
      <?php else: ?><a href="account.php">My account</a><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table>
  <p class="muted">Team members update the data, see the Data Axle and Mergent data on the map and directory, and use Verify for public. Administrators can also review Mergent listings, merge records and manage people. Everyone accepts the use notice for the licensed data once, at their first sign-in. Turning an account off signs that person out right away and keeps a record of them; removing deletes the account.</p>
</section>

<section class="card">
  <details class="grp"><summary>Recent activity</summary>
  <table><thead><tr><th>When</th><th>Who</th><th>What</th></tr></thead><tbody>
  <?php foreach (recent_activity() as $a) { if (!$a) continue; $n = $d['users'][$a['who']]['name'] ?? $a['who'];
    echo '<tr><td class="nowrap small">' . h($when($a['at'])) . '</td><td>' . h($n) . '</td><td>' . h($a['what']) . '</td></tr>'; } ?>
  </tbody></table></details>
</section>
<?php page_foot();
