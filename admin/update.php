<?php
/* Greater Lawndale Healthy Work Map - data update page.
 * Download the latest City business licenses and review what changed; each accepted change goes onto the map at once.
 */
define('GL_ADMIN', 1);
require __DIR__ . '/lib.php';
set_time_limit(900);
ini_set('memory_limit', '1024M');

require __DIR__ . '/auth.php';
$me = require_login();
$who = $me['email'];
if (!is_dir(DATA_DIR . 'backup/')) mkdir(DATA_DIR . 'backup/', 0755, true);
if (!is_file(DATA_DIR . 'backup/.htaccess')) file_put_contents(DATA_DIR . 'backup/.htaccess', "Require all denied\n");
const STAGING_FILE = PRIVATE_DIR . 'staging.json';
private_dir();
$action = $_POST['action'] ?? '';
$flash = [];
$error = '';

/* ---------- signed-in actions ---------- */
function stage_run(&$error, $licenseFile = null) {
  try { $s = run_update($licenseFile); write_json(STAGING_FILE, $s); return $s; }
  catch (Throwable $e) { $error = $e->getMessage(); return null; }
}
/* Downloading from the City takes minutes, longer than the web server waits for a page, so the download runs on after the
 * page has answered: the page shows that it is running and reloads until it is done (private/staging_status.json:
 * {state: running|done|error, started, finished, by, msg, flash, seen}). Where PHP can't finish a page early, it runs as
 * before, while the page waits. */
const STAGE_STATUS = PRIVATE_DIR . 'staging_status.json';
const STAGE_MAX = 1200;   // a run still "running" after 20 minutes has stopped without finishing
function stage_status() { return is_file(STAGE_STATUS) ? (json_decode((string) file_get_contents(STAGE_STATUS), true) ?: []) : []; }
function stage_running() { $st = stage_status(); return ($st['state'] ?? '') === 'running' && time() - (int) ($st['started'] ?? 0) < STAGE_MAX ? $st : null; }
function stage_background(&$error, $who, $lf = null, $logMsg = '', $flash = '') {
  if ($run = stage_running()) { $error = 'A download is already running (started ' . date('g:i a', (int) $run['started']) . ' by ' . ($run['by'] ?? '') . '). This page shows the preview when it finishes.'; if ($lf && is_file($lf)) @unlink($lf); return null; }
  write_json(STAGE_STATUS, ['state' => 'running', 'started' => time(), 'by' => $who]);
  $early = function_exists('litespeed_finish_request') || function_exists('fastcgi_finish_request');
  if ($early) {
    ignore_user_abort(true);
    session_write_close();   // so the page that reloads isn't held up by this one
    header('Location: update.php', true, 303); header('Content-Length: 0'); header('Connection: close');
    while (ob_get_level()) ob_end_clean();
    flush();
    function_exists('litespeed_finish_request') ? litespeed_finish_request() : fastcgi_finish_request();
  }
  $err = ''; $s = stage_run($err, $lf);
  if ($lf && is_file($lf)) @unlink($lf);
  write_json(STAGE_STATUS, $s ? ['state' => 'done', 'started' => stage_status()['started'] ?? time(), 'finished' => time(), 'by' => $who, 'flash' => $flash, 'seen' => !$early]
    : ['state' => 'error', 'finished' => time(), 'by' => $who, 'msg' => $err, 'seen' => !$early]);
  if ($s && $logMsg) log_activity($who, $logMsg);
  if ($early) exit;
  if (!$s) $error = $err;
  return $s;
}
$staged = is_file(STAGING_FILE) ? json_decode(file_get_contents(STAGING_FILE), true) : null;
if ($action) check_csrf();
if ($action === 'preview') {
  // an optional license file (CSV from the City's data portal) to add to the download
  $lf = null; $up = $_FILES['licfile'] ?? null;
  if ($up && ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
    if ($up['error'] !== UPLOAD_ERR_OK) $error = 'The license file did not upload (it may be larger than the server allows). Nothing was changed.';
    elseif (!preg_match('/\.csv$/i', (string) $up['name'])) $error = 'The license file must be a .csv file.';
    else { $lf = PRIVATE_DIR . 'license_upload.csv'; if (!move_uploaded_file($up['tmp_name'], $lf)) { $error = 'The license file could not be saved on the server.'; $lf = null; } }
  }
  if (!$error) $staged = stage_background($error, $who, $lf, 'downloaded a preview update' . ($lf ? ' with a license file added (' . basename((string) $up['name']) . ')' : '')) ?? $staged;
  elseif ($lf && is_file($lf)) @unlink($lf);
} elseif ($action === 'save_codes') {
  $n = save_activity_codes($_POST['codes'] ?? []);
  if (!$n) $flash[] = 'No codes were saved. Each code needs 2 to 6 digits and a known 2-digit sector.';
  if ($n) { log_activity($who, "saved $n NAICS code(s) for business activities: " . implode(', ', array_keys(array_filter($_POST['codes'] ?? [], fn($c) => trim($c['code'] ?? '') !== ''))));
    $staged = stage_background($error, $who, null, '', "Saved $n NAICS code" . ($n > 1 ? 's' : '') . ' for business activities. The preview below includes them.') ?? $staged; }
} elseif ($action === 'merge_decision') {
  $ov = read_json('merge_overrides.json', ['merge' => [], 'keep_separate' => []]);
  $pair = [$_POST['a'] ?? '', $_POST['b'] ?? ''];
  if (preg_match('/^\d+-\d+$/', $pair[0]) && preg_match('/^\d+-\d+$/', $pair[1])) {
    $key = $_POST['decision'] === 'merge' ? 'merge' : 'keep_separate';
    $ov[$key][] = $pair;
    write_json(DATA_DIR . 'merge_overrides.json', $ov);
    log_activity($who, ($key === 'merge' ? 'merged ' : 'kept separate ') . $pair[0] . ' and ' . $pair[1]);
    $staged = stage_background($error, $who, null, '', $key === 'merge' ? 'Those two will be shown as one business.' : 'Those two will stay separate and won\'t be asked about again.') ?? $staged;
  }
} elseif ($action === 'decide') {
  // accept (apply to the live map now) or reject one or more changes from the preview
  $wantJson = ($_POST['ajax'] ?? '') === '1';
  $results = []; $err = '';
  if (!$staged) $err = 'There is no preview open. Download a preview first.';
  elseif (($staged['created'] ?? '') !== ($_POST['created'] ?? '')) $err = 'The preview changed since this page was loaded. Reload the page.';
  elseif (in_array($_POST['decision'] ?? '', ['accept', 'merge'], true) && strtotime($staged['created']) < time() - 86400) $err = 'This preview is more than a day old. Download a fresh one before accepting changes.';
  elseif (($_POST['decision'] ?? '') === 'merge' && (count((array) ($_POST['items'] ?? [])) !== 1 || !preg_match('/^(\d+|DA|MG)-\d+$/', (string) ($_POST['into'] ?? '')))) $err = 'Choose one business to merge into.';
  else {
    // "all": every change still to decide in one group of the preview ("added:all" = every new business; "added:wider" =
    // those outside Greater Lawndale, "added:gl" those in it, from pages loaded before the groups were combined)
    if (preg_match('/^(added|returned|renewed|retired):(all|gl|wider)$/', (string) ($_POST['all'] ?? ''), $am)) {
      $_POST['items'] = [];
      foreach ($staged['changes'][$am[1]] ?? [] as $x) if ($am[2] === 'all' || empty($x['wider']) === ($am[2] === 'gl')) $_POST['items'][] = "{$am[1]}|{$x['id']}";
    }
    if (($_POST['decision'] ?? '') === 'accept') {   // all at once: the map's files are read and written once
      $items = array_map(fn($k) => array_pad(explode('|', (string) $k, 2), 2, ''), (array) ($_POST['items'] ?? []));
      $names = []; foreach ($staged['changes'] as $t => $list) if (is_array($list)) foreach ($list as $x) if (isset($x['id'])) $names["$t|{$x['id']}"] = $x['name'] ?? '';
      $res = apply_changes($staged, $items, $who);
      merge_auto_safe();   // new records with the same name and address as one already there
      $ok = array_filter($res, fn($r) => $r['ok']);
      foreach ($res as $r) $results[] = ['key' => "{$r['type']}|{$r['id']}", 'ok' => $r['ok'], 'msg' => ($r['ok'] ? 'Accepted: ' : '') . $r['msg']];
      if (count($ok) === 1) { $r = reset($ok); log_activity($who, "accepted update change ({$r['type']}) for " . ($names["{$r['type']}|{$r['id']}"] ?? '') . " ({$r['id']}): {$r['msg']}"); }
      elseif ($ok) { $byType = array_count_values(array_column($ok, 'type')); log_activity($who, 'accepted ' . count($ok) . ' update changes (' . implode(', ', array_map(fn($t, $n) => "$n $t", array_keys($byType), $byType)) . ')'); }
      $_POST['items'] = [];
    }
    if (($_POST['decision'] ?? '') === 'reject' && count((array) ($_POST['items'] ?? [])) > 1) {
      foreach ((array) $_POST['items'] as $key) { [$type, $id] = array_pad(explode('|', (string) $key, 2), 2, '');
        try { reject_one_change($staged, $type, $id, $who); $results[] = ['key' => $key, 'ok' => true, 'msg' => 'Rejected: left as it is']; } catch (Throwable $e) { $results[] = ['key' => $key, 'ok' => false, 'msg' => $e->getMessage()]; } }
      log_activity($who, 'rejected ' . count(array_filter($results, fn($r) => $r['ok'])) . ' update changes');
      $_POST['items'] = [];
    }
    foreach ((array) ($_POST['items'] ?? []) as $key) {
      [$type, $id] = array_pad(explode('|', (string) $key, 2), 2, '');
      $nm = $id; foreach ($staged['changes'][$type] ?? [] as $x) if ($x['id'] === $id) $nm = $x['name'] . " ($id)";
      try {
        if ($_POST['decision'] === 'merge') {
          // accept it onto the map, then merge it into the business already there (undo it in Merge records)
          if (!in_array($type, ['added', 'returned'], true)) throw new RuntimeException('Only new businesses can be merged this way.');
          $into = (string) $_POST['into'];
          $m = apply_one_change($staged, $type, $id, $who);
          [$rec, $bad] = save_inactive($id, date('n/j/Y'), 'Merged when it was accepted from the license update', $me['name'], 'merged', '', $into);
          if ($bad) { $results[] = ['key' => $key, 'ok' => true, 'msg' => 'Accepted: ' . $m . ', but not merged: ' . implode('. ', $bad)]; log_activity($who, "accepted update change ($type) for $nm: $m (merge into $into failed)"); }
          else { $results[] = ['key' => $key, 'ok' => true, 'msg' => 'Accepted and merged into ' . $rec['dup_of']]; log_activity($who, "accepted update change ($type) for $nm and merged it into {$rec['dup_of']} ($into)"); }
        }
        elseif ($_POST['decision'] === 'accept') { $m = apply_one_change($staged, $type, $id, $who); $results[] = ['key' => $key, 'ok' => true, 'msg' => 'Accepted: ' . $m]; log_activity($who, "accepted update change ($type) for $nm: $m"); }
        else { reject_one_change($staged, $type, $id, $who); $results[] = ['key' => $key, 'ok' => true, 'msg' => 'Rejected: left as it is']; log_activity($who, "rejected update change ($type) for $nm"); }
      } catch (Throwable $e) { $results[] = ['key' => $key, 'ok' => false, 'msg' => $e->getMessage()]; }
    }
    $remaining = count(change_keys($staged));
    if ($remaining) write_json(STAGING_FILE, $staged);
    else unlink(STAGING_FILE);   // every change handled: the preview is finished
  }
  if ($wantJson) { header('Content-Type: application/json'); echo json_encode(['error' => $err, 'results' => count($results) > 2000 ? [] : $results, 'handled' => count(array_filter($results, fn($r) => $r['ok'])), 'remaining' => $remaining ?? null]); exit; }
  if ($err) $error = $err;
  else { $flash[] = count($results) . ' change(s) handled.'; if (!($remaining ?? 1)) $staged = null; }
} elseif ($action === 'naics_file') {
  // NAICS codes for the establishments on the map, from a file keyed by the City's license record ID
  $up = $_FILES['naicsfile'] ?? null;
  if ($me['role'] !== 'admin') $error = 'Only administrators can upload NAICS codes.';
  elseif (!$up || ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) $error = 'Choose a NAICS file (.csv) to upload.';
  elseif (!preg_match('/\.csv$/i', (string) $up['name'])) $error = 'The NAICS file must be a .csv file.';
  else {
    try {
      $rep = import_naics_file($up['tmp_name'], $who);
      $flash[] = "NAICS codes uploaded: {$rep['set']} establishments given a new code" . ($rep['same'] ? ", {$rep['same']} already had it" : '')
        . ($rep['converted'] ? "; {$rep['converted']} NAICS 2017 codes converted to 2022" . ($rep['flagged'] ? " ({$rep['flagged']} with a review note, where 2022 split the code)" : '') : '')
        . ($rep['no_info'] ? "; {$rep['no_info']} marked \"insufficient information\" left as they were" : '')
        . ($rep['not_on_map'] ? "; {$rep['not_on_map']} licenses in the file are not on the map now" : '') . '. Earlier codes are backed up (' . $rep['backup'] . ').';
      log_activity($who, "uploaded NAICS codes from {$up['name']}: {$rep['set']} establishments recoded");
    } catch (Throwable $e) { $error = $e->getMessage(); }
  }
} elseif ($action === 'naics2022') {
  if ($me['role'] !== 'admin') $error = 'Only Administrators can convert the data to NAICS 2022.';
  else {
    try {
      $rep = convert_to_naics_2022($who);
      log_activity($who, 'converted the data to NAICS 2022: ' . $rep['changed'] . ' businesses got new codes, ' . count($rep['flagged']) . ' need checking (backup ' . $rep['backup'] . ')');
      $flash[] = 'Converted to NAICS 2022. ' . $rep['changed'] . ' businesses got a new code, ' . $rep['same'] . ' kept the same code, and ' . count($rep['flagged']) . ' need checking (listed below). The 2017 files were saved in data/backup with the stamp ' . $rep['backup'] . '.';
      $staged = null;
    } catch (Throwable $e) { $error = $e->getMessage(); }
  }
} elseif ($action === 'restore') {
  if ($me['role'] !== 'admin') $error = 'Only Administrators can restore an earlier version.';
  else {
    try {
      [$set, $saved] = restore_backup($_POST['set'] ?? '', $who);
      $when = DateTime::createFromFormat('Ymd-His', $set['stamp']);
      log_activity($who, 'restored the version saved ' . $set['kind'] . ' on ' . $when->format('n/j/Y g:i a') . " (what was live is saved as $saved)");
      $flash[] = 'Restored the version saved ' . $set['kind'] . ' on ' . $when->format('n/j/Y g:i a') . '. What was live a moment ago was saved too (stamp ' . $saved . '), so this can be undone the same way.';
      $staged = null;
    } catch (Throwable $e) { $error = $e->getMessage(); }
  }
} elseif ($action === 'discard') {
  if (is_file(STAGING_FILE)) unlink(STAGING_FILE);
  $staged = null;
  log_activity($who, 'discarded a preview');
  $flash[] = 'Preview discarded. Nothing on the map changed.';
}

/* ---------- the panel under a new business: its license file details, and businesses it may be the same as ---------- */
function new_business_panel($ctx, $key) {
  $r = $ctx['rec'];
  $val = fn($f) => trim((string) ($r[$f] ?? ''));
  $o = '<div class="more">';
  // every field of the business record, as the City's license file has it
  $o .= '<h4>From the City\'s license file</h4><dl class="fields">';
  foreach ($r as $f => $v) { $v = trim((string) $v); if ($v === '' || $f === 'LOCATION') continue;
    $lab = preg_replace(['/\bNaics\b/i', '/\bSsa\b/i', '/\bIds\b/i', '/\bId\b/i'], ['NAICS', 'SSA', 'IDs', 'ID'], ucfirst(strtolower(str_replace('_', ' ', $f))));
    $o .= '<div><dt>' . h($lab) . '</dt><dd>' . h($v) . '</dd></div>'; }
  $o .= '</dl>';
  // each license, with its dates
  $L = $ctx['licenses'];
  $cols = ['LICENSE NUMBER' => 'License no.', 'LICENSE DESCRIPTION' => 'License', 'BUSINESS ACTIVITY' => 'Business activity', 'LICENSE STATUS' => 'Status',
    'APPLICATION TYPE' => 'Application', 'APPLICATION CREATED DATE' => 'Applied', 'PAYMENT DATE' => 'Paid', 'LICENSE APPROVED FOR ISSUANCE' => 'Approved',
    'DATE ISSUED' => 'Issued', 'LICENSE TERM START DATE' => 'Term starts', 'LICENSE TERM EXPIRATION DATE' => 'Term ends', 'LICENSE STATUS CHANGE DATE' => 'Status changed'];
  $table = function ($rows) use ($cols) {
    $t = '<div class="scroll"><table class="lic"><thead><tr>'; foreach ($cols as $c) $t .= '<th>' . h($c) . '</th>'; $t .= '</tr></thead><tbody>';
    foreach ($rows as $x) { $t .= '<tr>'; foreach ($cols as $f => $c) $t .= '<td>' . h(($x[$f] ?? '') . ($f === 'LICENSE DESCRIPTION' && !empty($x['LICENSE CODE']) ? ' (' . $x['LICENSE CODE'] . ')' : '')) . '</td>'; $t .= '</tr>'; }
    return $t . '</tbody></table></div>';
  };
  if ($L && $L['current']) {
    $o .= '<h4>Licenses (' . count($L['current']) . ')</h4>' . $table($L['current']);
    $cur = array_flip(array_map(fn($x) => $x['LICENSE ID'] ?? '', $L['current']));
    $earlier = array_values(array_filter($L['history'], fn($x) => !isset($cur[$x['LICENSE ID'] ?? ''])));
    usort($earlier, fn($a, $b) => us_to_ts($b['LICENSE TERM START DATE'] ?? '') <=> us_to_ts($a['LICENSE TERM START DATE'] ?? ''));
    if ($earlier) $o .= '<h4>Earlier terms of these licenses (' . count($earlier) . ')</h4>' . $table($earlier);
  } else {
    $o .= '<p class="muted">This preview was downloaded before the page kept each license\'s own dates. Download a fresh preview to see every license and its earlier terms. Licenses here: '
      . h($val('multiple_license_descriptions') ?: $val('PRIMARY LICENSE DESCRIPTION')) . '.</p>';
  }
  // other licensed businesses at the same address, and with the same name
  $where = ['map' => 'On the map', 'inactive' => 'Inactive', 'retired' => 'Retired', 'new' => 'Also new in this preview'];
  $list = function ($rows, $merge) use ($where, $key) {
    if (!$rows) return '<p class="muted">None.</p>';
    $t = '<div class="scroll"><table class="lic"><thead><tr><th>Business</th><th>Address</th><th>Licenses</th><th>Term ends</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($rows as $p) { $b = $p['rec']; $nm = trim(str_replace('"', '', $b['DOING BUSINESS AS NAME'] ?: $b['LEGAL NAME']));
      $legal = trim(str_replace('"', '', $b['LEGAL NAME'])); $act = '';
      if ($p['where'] === 'map' || $p['where'] === 'inactive') $act .= '<a class="btn small" href="../list.html?focus=' . h(urlencode($p['id'])) . '" target="_blank">Open</a> ';
      if ($merge && $p['where'] === 'map') $act .= '<button type="button" class="btn small" data-merge-into="' . h($p['id']) . '" data-into-name="' . h($nm) . '" data-key="' . h($key) . '">Accept and merge into this one</button>';
      $t .= '<tr><td>' . h($nm) . ($legal && strcasecmp($legal, $nm) ? '<br><small class="muted">' . h($legal) . '</small>' : '') . '<br><small class="muted">' . h($p['id']) . '</small></td><td>' . h($b['ADDRESS']) . '</td><td>' . h(($b['multiple_license_descriptions'] ?? '') ?: ($b['PRIMARY LICENSE DESCRIPTION'] ?? '')) . '</td><td>' . h($b['LICENSE TERM EXPIRATION DATE'] ?? '') . '</td><td>'
        . h($where[$p['where']]) . ($p['note'] ? '<br><small class="muted">' . h($p['note']) . '</small>' : '') . '</td><td class="nowrap">' . $act . '</td></tr>'; }
    return $t . '</tbody></table></div>';
  };
  $o .= '<h4>Other licensed businesses at this address (' . count($ctx['same_address']) . ')</h4>'
    . ($ctx['same_address'] ? '<p class="muted small">If this is the same business as one already on the map, "Accept and merge into this one" puts it on the map merged into that record, so it shows as one business. A merge can be undone in Merge records.</p>' : '')
    . $list($ctx['same_address'], true);
  $o .= '<h4>Licensed businesses with the same name elsewhere (' . count($ctx['same_name']) . ')</h4><p class="muted small">Same business name or legal name, ignoring Inc., LLC, Co. and punctuation, at other addresses.</p>' . $list($ctx['same_name'], false);
  return $o . '</div>';
}

/* ---------- page ---------- */
$meta = read_json('meta.json', []);
$retiredAll = read_json('retired.json', []);
$running = stage_running();
$st = stage_status();
if (!$running && empty($st['seen']) && in_array($st['state'] ?? '', ['done', 'error', 'running'], true)) {   // a run that ended since this page last looked
  if (($st['state'] ?? '') === 'done') $flash[] = ($st['flash'] ?? '') ?: 'The preview finished downloading (' . max(1, (int) round(((int) ($st['finished'] ?? 0) - (int) ($st['started'] ?? 0)) / 60)) . ' min). It is below.';
  elseif (($st['state'] ?? '') === 'error') $error = $error ?: (string) ($st['msg'] ?? 'The download did not finish.');
  else $error = $error ?: 'The last download stopped without finishing (the server may have ended it). Try again; if it keeps happening, tell the map team.';
  $st['seen'] = true; write_json(STAGE_STATUS, $st);
}
page_head('Data Updates: City business licenses', $me);
if (($me['role'] ?? '') === 'admin') echo '<p class="muted"><a href="sources.php">&larr; All the data sources (Data Updates)</a> &middot; This is the City business licenses card&rsquo;s review page: download a preview, then accept or reject each change.</p>';
if ($running) echo '<p class="ok" id="stage-run"><b>Downloading from the City&hellip;</b> started ' . h(date('g:i a', (int) $running['started'])) . ' by ' . h($running['by'] ?? '') . '. It usually takes a few minutes. You can leave this page; this page checks every 15 seconds and shows the preview when it is done.</p><script>setTimeout(() => location.replace(\'update.php\'), 15000);</script>';
foreach ($flash as $f) echo '<p class="ok">' . h($f) . '</p>';
if ($error) echo '<p class="err">' . h($error) . '</p>';
?>
<section class="card">
  <div class="stats">
    <div><b><?= h($meta['data_downloaded'] ?? '—') ?></b><span>Data on the map downloaded</span></div>
    <div><b><?= h($meta['last_update_run'] ?: 'never') ?></b><span>Last change applied from this page</span></div>
    <div><b><?= count(read_json('businesses.json', [])) ?></b><span>Businesses on the map</span></div>
    <div><b><?= count($retiredAll) ?></b><span>Retired so far</span></div>
  </div>
  <form method="post" enctype="multipart/form-data" class="row" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Starting the download…'">
    <?= csrf_field() ?><input type="hidden" name="action" value="preview">
    <button class="btn primary"<?= $running ? ' disabled' : '' ?>><?= $running ? 'Downloading&hellip;' : 'Download &amp; preview update' ?></button>
    <label class="muted">Add a license file (optional): <input type="file" name="licfile" accept=".csv,text/csv"> <span>a CSV of the City's Business Licenses, added to what is downloaded</span></label>
    <span class="muted">Nothing changes on the map until you accept a change. Businesses are retired when no license has been renewed within <?= GRACE_DAYS ?> days of expiring. Industry classifications already on the map are never changed by an update; only new businesses get a suggested code.</span>
  </form>
</section>

<?php if ($me['role'] === 'admin'): ?>
<section class="card">
  <h2>Upload NAICS codes</h2>
  <p>A CSV with the City's license record ID (the <b>ID</b> column of Business Licenses), <b>NAICS Code</b> and <b>NAICS Title</b>. Each establishment on the map gets the code of its primary license, or of another of its licenses when the file has none for the primary one. NAICS 2017 codes are converted to 2022; "009990" (insufficient information) leaves an establishment as it is. Corrections made in Edit details still come first, and later updates keep these codes.</p>
  <form method="post" enctype="multipart/form-data" class="row" data-confirm="Give the establishments in this file its NAICS codes now? businesses.json is backed up first.">
    <?= csrf_field() ?><input type="hidden" name="action" value="naics_file">
    <input type="file" name="naicsfile" accept=".csv,text/csv" required> <button class="btn primary">Upload NAICS codes</button>
  </form>
</section>
<?php endif; ?>

<?php $naicsReport = is_file(PRIVATE_DIR . 'naics2022_report.json') ? json_decode(file_get_contents(PRIVATE_DIR . 'naics2022_report.json'), true) : null; ?>
<?php if (naics_version() !== '2022' && $me['role'] === 'admin'): ?>
<section class="card">
  <h2>Convert to NAICS 2022</h2>
  <p>The map's industry codes are NAICS 2017. This converts every code to NAICS 2022 using the Census Bureau's official 2017-to-2022 table: the published businesses, retired businesses, the lookups the weekly update uses, and corrections made in Edit details. Most codes carry over one-to-one. Where NAICS 2022 split a 2017 code into several (mainly street peddlers and online sellers), the business gets the closest code and a review note, and is listed here afterwards so you can check it.</p>
  <p class="muted">Everything is backed up to data/backup first. Any unpublished preview is discarded. This only needs doing once.</p>
  <form method="post" data-confirm="Convert all industry codes to NAICS 2022 now?"><?= csrf_field() ?><input type="hidden" name="action" value="naics2022"><button class="btn primary">Convert to NAICS 2022</button></form>
</section>
<?php elseif ($naicsReport && $naicsReport['flagged']): ?>
<section class="card">
  <details class="grp"><summary>NAICS 2022: businesses to check (<?= count($naicsReport['flagged']) ?>)</summary>
  <p class="muted">Converted <?= h($naicsReport['date']) ?>. NAICS 2022 split these businesses' 2017 codes into several, so each got the closest code. Open one and use Edit details to pick a better code if needed.</p>
  <table><thead><tr><th>Business</th><th>2017 code</th><th>Now (2022)</th><th></th></tr></thead><tbody>
  <?php foreach ($naicsReport['flagged'] as $f): ?>
    <tr><td><?= h($f['name']) ?></td><td><?= h($f['from']) ?></td><td><?= h($f['to'] . ' ' . $f['title']) ?></td><td><a class="btn small" href="../list.html?focus=<?= h(urlencode($f['id'])) ?>" target="_blank">Open</a></td></tr>
  <?php endforeach; ?>
  </tbody></table></details>
</section>
<?php endif; ?>

<?php if ($staged):
  $c = $staged['changes'];
  $base = [
    ['retired', 'Will be retired', 'Removed from the map and kept in data/retired.json.', fn($x) => h($x['reason']) . ($x['expired'] ? ' · last expiration on the map ' . h($x['expired']) : '')],
    ['added', 'New businesses', 'Licensed locations that are not on the map now.', fn($x) => h($x['sector'])],
    ['returned', 'Back from retired', 'Previously retired, now licensed again.', fn($x) => h($x['sector'])],
    ['renewed', 'Renewed or new licenses', 'Already on the map, with a new license term or an added license.', fn($x) => 'term ' . h($x['term'])],
  ];
  // each kind of change once for the whole map area, Greater Lawndale included: usually accepted all at once; only the
  // first 200 are listed, and the buttons decide all of them
  $groups = [];
  foreach ($base as [$k, $t, $help, $detail]) $groups[] = [$k, $t, $help, $detail, 'all', array_values($c[$k])];
?>
<section class="card">
  <h2>Preview downloaded <?= h(date('n/j/Y g:i a', strtotime($staged['created']))) ?></h2>
  <ul class="log"><?php foreach ($staged['log'] as $l) echo '<li>' . h($l) . '</li>'; ?></ul>
  <div class="stats">
    <?php foreach ($groups as [$k, $t, , , , $list]) if ($list || $k === 'added') echo '<div><b>' . number_format(count($list)) . '</b><span>' . h($t) . '</span></div>'; ?>
    <div><b><?= (int) $c['unchanged'] ?></b><span>Unchanged</span></div>
  </div>

  <p class="muted">Each change is applied to the map the moment you accept it. Rejecting a change leaves that business as it is on the map; it comes up again in the next update if the City's data still shows it. Industry classifications already on the map are never changed.</p>
  <?php if (!empty($staged['done'])): ?><p class="muted">Already handled in this preview: <?= count(array_filter($staged['done'], fn($d) => $d['decision'] === 'accepted')) ?> accepted, <?= count(array_filter($staged['done'], fn($d) => $d['decision'] === 'rejected')) ?> rejected.</p><?php endif; ?>
  <?php foreach ($groups as [$k, $t, $help, $detail, $scope, $list]): if (!$list) continue; $wide = true; ?>
  <details class="grp" data-group="<?= $k ?>" data-scope="<?= $scope ?>">
    <summary><?= h($t) ?> (<span class="grp-count"><?= number_format(count($list)) ?></span> to decide)</summary>
    <p class="muted"><?= h($help) ?><?= count($list) > 200 ? ' The first 200 are listed; the buttons decide all ' . number_format(count($list)) . '.' : '' ?>
      <?php if ($wide): ?><button type="button" class="btn small" data-all-server="<?= $k ?>:all" data-n="<?= count($list) ?>" data-d="accept">Accept all <?= number_format(count($list)) ?></button> <button type="button" class="btn small" data-all-server="<?= $k ?>:all" data-n="<?= count($list) ?>" data-d="reject">Reject all <?= number_format(count($list)) ?></button>
      <?php else: ?><button type="button" class="btn small" data-all="accept">Accept all</button> <button type="button" class="btn small" data-all="reject">Reject all</button><?php endif; ?></p>
    <table><thead><tr><th>Business</th><th>Address</th><th>Details</th><th>Decision</th></tr></thead><tbody>
    <?php foreach ($wide ? array_slice($list, 0, 200) : $list as $x) {
      if ($wide) { echo '<tr data-key="' . h("$k|{$x['id']}") . '"><td>' . h($x['name']) . '<br><small class="muted">' . h($x['area'] ?? ($x['wider'] ?? 'Greater Lawndale')) . '</small></td><td>' . h($x['address']) . '</td><td>' . $detail($x) . '</td><td class="nowrap decision">'
        . '<button type="button" class="btn small accept" data-decision="accept">Accept</button> <button type="button" class="btn small reject" data-decision="reject">Reject</button></td></tr>'; continue; }
      $isNew = in_array($k, ['added', 'returned'], true);
      $ctx = $isNew ? new_business_context($staged, $x['id']) : null;
      $nameCell = $ctx ? '<button type="button" class="more-btn" data-more aria-expanded="false">' . h($x['name']) . '</button>'
        . (count($ctx['same_address']) ? ' <span class="pill">' . count($ctx['same_address']) . ' more at this address</span>' : '')
        . (count($ctx['same_name']) ? ' <span class="pill">' . count($ctx['same_name']) . ' with this name</span>' : '') : h($x['name']);
      echo '<tr data-key="' . h("$k|{$x['id']}") . '"><td>' . $nameCell . '</td><td>' . h($x['address']) . '</td><td>' . $detail($x) . '</td><td class="nowrap decision">'
        . '<button type="button" class="btn small accept" data-decision="accept">Accept</button> <button type="button" class="btn small reject" data-decision="reject">Reject</button></td></tr>';
      if ($ctx) echo '<tr class="more-row" hidden><td colspan="4">' . new_business_panel($ctx, "$k|{$x['id']}") . '</td></tr>';
    } ?>
    </tbody></table>
  </details>
  <?php endforeach; ?>

  <?php if (!empty($c['lapsed'])): ?>
  <details class="grp">
    <summary>Lapsed licenses, not added (<?= count($c['lapsed']) ?>)</summary>
    <p class="muted">Licensed locations that are not on the map and whose licenses have all expired. The update keeps a business that is already on the map for <?= GRACE_DAYS ?> days after its license expires, to allow for late renewals, but it does not add one whose licenses have already run out. Each is offered as new if it renews.</p>
    <table><thead><tr><th>Business</th><th>Address</th><th>Sector</th><th>License expired</th></tr></thead><tbody>
    <?php if (count($c['lapsed']) > 300) echo '<tr><td colspan="4" class="muted">The first 300 of ' . number_format(count($c['lapsed'])) . ' are listed.</td></tr>'; foreach (array_slice($c['lapsed'], 0, 300) as $x) echo '<tr><td>' . h($x['name']) . ($x['back'] ? ' <span class="muted small">(retired earlier)</span>' : '') . '</td><td>' . h($x['address']) . '</td><td>' . h($x['sector']) . '</td><td>' . h($x['expired']) . '</td></tr>'; ?>
    </tbody></table>
  </details>
  <?php endif; ?>

  <?php if ($staged['unmapped']): ?>
  <details class="grp" open>
    <summary>Business activities with no NAICS code (<?= count($staged['unmapped']) ?>)</summary>
    <p class="muted">These licenses will show as Unclassified. Enter a NAICS code (2 to 6 digits) for any you know; it is remembered for every future license with that activity. Leave blank to skip.</p>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="save_codes">
      <table><thead><tr><th>Business activity</th><th>Licenses</th><th>Examples</th><th>NAICS code</th><th>NAICS title (optional)</th></tr></thead><tbody>
      <?php foreach ($staged['unmapped'] as $act => $u): ?>
        <tr><td><?= h($act) ?></td><td><?= (int) $u['count'] ?></td><td class="small"><?= h(implode('; ', $u['examples'])) ?></td>
        <?php if ($act === '(no business activity recorded)'): ?><td colspan="2" class="small">No activity to attach a code to; give these licenses a code by editing data/license_naics.json if needed.</td></tr>
        <?php else: ?><td><input name="codes[<?= h($act) ?>][code]" inputmode="numeric" pattern="\d{2,6}" size="7"></td>
        <td><input name="codes[<?= h($act) ?>][title]" size="28"></td></tr><?php endif; ?>
      <?php endforeach; ?>
      </tbody></table>
      <button class="btn">Save codes and refresh preview</button>
    </form>
  </details>
  <?php endif; ?>

  <?php if ($staged['review']): ?>
  <details class="grp">
    <summary>Possible duplicates to check (<?= count($staged['review']) ?>)</summary>
    <p class="muted">Different license accounts at the same address with similar names. They are shown separately unless you merge them.</p>
    <table><thead><tr><th>Business A</th><th>Business B</th><th>Address</th><th>Name match</th><th></th></tr></thead><tbody>
    <?php foreach ($staged['review'] as [$a, $an, $b, $bn, $addr, $sim]): ?>
      <tr><td><?= h($an) ?></td><td><?= h($bn) ?></td><td><?= h($addr) ?></td><td><?= round($sim * 100) ?>%</td>
      <td class="nowrap"><?php foreach (['merge' => 'Same business', 'keep' => 'Different'] as $d => $lbl): ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="merge_decision">
        <input type="hidden" name="a" value="<?= h($a) ?>"><input type="hidden" name="b" value="<?= h($b) ?>"><input type="hidden" name="decision" value="<?= $d ?>">
        <button class="btn small"><?= $lbl ?></button></form>
      <?php endforeach; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  </details>
  <?php endif; ?>

  <div class="row publish">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="discard"><button class="btn">Close this preview</button></form>
    <span class="muted">Closing leaves any changes you haven't decided as they are; they come up again in the next update.</span>
  </div>
  <style>
  .more-btn { background: none; border: 0; padding: 0; font: inherit; font-weight: 700; color: #1a5fb4; text-decoration: underline; cursor: pointer; text-align: left; }
  .more-btn[aria-expanded="true"]::before { content: '\25BE  '; } .more-btn::before { content: '\25B8  '; }
  .pill { display: inline-block; font-size: 11px; font-weight: 700; background: #fff4d6; border: 1px solid #e0b84a; color: #5a4300; border-radius: 999px; padding: 0 7px; margin-left: 4px; white-space: nowrap; }
  tr.more-row > td { background: #f6f8fb; padding: 10px 14px 16px; }
  .more h4 { margin: 14px 0 6px; font-size: 14px; } .more h4:first-child { margin-top: 2px; }
  .more dl.fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 4px 16px; margin: 0; }
  .more dl.fields div { min-width: 0; } .more dt { font-size: 11px; color: #666; font-weight: 700; } .more dd { margin: 0; font-size: 13px; overflow-wrap: anywhere; }
  .more .scroll { overflow-x: auto; } .more table.lic { font-size: 12.5px; background: #fff; } .more table.lic td, .more table.lic th { padding: 4px 8px; vertical-align: top; }
  </style>
  <script>
  (function () {
    var csrf = <?= json_encode($_SESSION['csrf']) ?>, created = <?= json_encode($staged['created']) ?>;
    document.querySelectorAll('[data-more]').forEach(function (b) {
      b.addEventListener('click', function () {
        var more = b.closest('tr').nextElementSibling, open = more.hidden;
        more.hidden = !open; b.setAttribute('aria-expanded', String(open));
      });
    });
    document.querySelectorAll('[data-merge-into]').forEach(function (b) {
      b.addEventListener('click', function () {
        var row = document.querySelector('tr[data-key="' + CSS.escape(b.dataset.key) + '"]');
        if (!row || !row.querySelector('button.accept')) return;
        if (glConfirm(b, 'Put this business on the map merged into ' + b.dataset.intoName + '?')) send([row], 'merge', b.dataset.mergeInto);
      });
    });
    function send(rows, decision, into) {
      rows = rows.filter(function (r) { return r.querySelector('button'); });
      if (!rows.length) return;
      rows.forEach(function (r) { r.querySelector('.decision').textContent = 'Saving…'; });
      document.querySelectorAll('details[data-group] [data-all]').forEach(function (x) { x.disabled = true; });
      var fd = new FormData();
      fd.append('action', 'decide'); fd.append('ajax', '1'); fd.append('csrf', csrf); fd.append('created', created); fd.append('decision', decision); if (into) fd.append('into', into);
      rows.forEach(function (r) { fd.append('items[]', r.dataset.key); });
      var done = function () { document.querySelectorAll('details[data-group] [data-all]').forEach(function (x) { x.disabled = false; }); };
      fetch('update.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (res) { return res.text(); }).then(function (txt) {
        done();
        var out; try { out = JSON.parse(txt); } catch (e) { out = { error: 'The server sent back an error instead of a result: ' + txt.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200) }; }
        if (out.error) { rows.forEach(function (r) { r.querySelector('.decision').textContent = out.error; }); return; }
        out.results.forEach(function (x) {
          var r = document.querySelector('tr[data-key="' + CSS.escape(x.key) + '"]'); if (!r) return;
          r.querySelector('.decision').textContent = x.msg;
          r.classList.add(x.ok ? (decision === 'reject' ? 'rejected' : 'accepted') : 'failed');
          var more = r.nextElementSibling; if (more && more.classList.contains('more-row')) more.querySelectorAll('[data-merge-into]').forEach(function (m) { m.disabled = true; });
        });
        document.querySelectorAll('details[data-group]').forEach(function (d) {
          var left = d.querySelectorAll('tr[data-key] button.accept').length;
          d.querySelector('.grp-count').textContent = left;
          d.querySelectorAll('[data-all]').forEach(function (x) { x.hidden = !left; });
        });
        if (out.remaining === 0) {
          var p = document.createElement('p'); p.className = 'ok'; p.textContent = 'Every change in this preview has been decided. The map is up to date and the preview is closed.';
          document.querySelector('.row.publish').replaceWith(p);
        }
      }).catch(function () { done(); rows.forEach(function (r) { r.querySelector('.decision').textContent = 'Could not reach the server. Reload and try again.'; }); });
    }
    document.querySelectorAll('tr[data-key] [data-decision]').forEach(function (b) {
      b.addEventListener('click', function () { send([b.closest('tr')], b.dataset.decision); });
    });
    document.querySelectorAll('[data-all-server]').forEach(function (b) {
      b.addEventListener('click', function () {
        var d = b.dataset.d, n = +b.dataset.n;
        if (!glConfirm(b, (d === 'accept' ? 'Accept' : 'Reject') + ' all ' + n.toLocaleString() + ' changes in this group?')) return;
        var box = b.closest('details'); box.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
        b.textContent = 'Saving… (this can take a minute)';
        var fd = new FormData();
        fd.append('action', 'decide'); fd.append('ajax', '1'); fd.append('csrf', csrf); fd.append('created', created); fd.append('decision', d); fd.append('all', b.dataset.allServer);
        fetch('update.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (res) { return res.text(); }).then(function (txt) {
          var out; try { out = JSON.parse(txt); } catch (e) { out = { error: 'The server sent back an error instead of a result: ' + txt.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200) }; }
          if (out.error) { b.textContent = out.error; return; }
          var p = document.createElement('p'); p.className = 'ok';
          p.textContent = (d === 'accept' ? 'Accepted ' : 'Rejected ') + (out.handled || 0).toLocaleString() + ' changes. ' + (out.remaining === 0 ? 'Every change in this preview has been decided.' : 'Reload the page to see what is left.');
          box.replaceWith(p);
        }).catch(function () { b.textContent = 'Could not reach the server. Reload and try again.'; });
      });
    });
    document.querySelectorAll('details[data-group] [data-all]').forEach(function (b) {
      b.addEventListener('click', function () {
        var rows = [].slice.call(b.closest('details').querySelectorAll('tr[data-key]'));
        var n = rows.filter(function (r) { return r.querySelector('button'); }).length;
        if (n && glConfirm(b, (b.dataset.all === 'accept' ? 'Accept' : 'Reject') + ' all ' + n + ' changes in this group?')) send(rows, b.dataset.all);
      });
    });
  })();
  </script>
</section>
<?php endif; ?>

<?php $sets = $me['role'] === 'admin' ? array_slice(backup_sets(), 0, 25, true) : []; if ($sets): ?>
<section class="card">
  <details class="grp"><summary>Restore an earlier version</summary>
  <p class="muted">Puts the map's data back the way it was at an earlier point: the businesses, retired businesses and the lookups saved with it. Contact details are never affected. Corrections made with Edit details are only affected when you restore to before the NAICS 2022 conversion. The current data is saved first, so a restore can itself be undone.</p>
  <form method="post" class="row" data-confirm="Restore the selected version? The current data will be saved first."><?= csrf_field() ?><input type="hidden" name="action" value="restore">
    <select name="set" style="padding:8px;font:inherit;border:1px solid #aab;border-radius:6px">
      <?php foreach ($sets as $k => $set): $t = DateTime::createFromFormat('Ymd-His', $set['stamp']); $n = count(read_json('backup/' . basename($set['files']['businesses'] ?? ''), [])); ?>
        <option value="<?= h($k) ?>">Saved <?= h($set['kind']) ?> on <?= h($t->format('n/j/Y g:i a')) ?><?= $n ? " ($n businesses)" : '' ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn">Restore this version</button>
  </form></details>
</section>
<?php endif; ?>

<?php if ($retiredAll): ?>
<section class="card">
  <details class="grp"><summary>Retired businesses (<?= count($retiredAll) ?>)</summary>
  <table><thead><tr><th>Business</th><th>Address</th><th>Retired</th><th>Reason</th></tr></thead><tbody>
  <?php foreach (array_slice($retiredAll, 0, 500) as $b) { $l = label($b); echo '<tr><td>' . h($l['name']) . '</td><td>' . h($l['address']) . '</td><td>' . h($b['retired_date'] ?? '') . '</td><td>' . h($b['retired_reason'] ?? '') . '</td></tr>'; } ?>
  </tbody></table></details>
</section>
<?php endif; ?>

<?php page_foot();
