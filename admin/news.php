<?php
/* News stories: check the stories a news search found for each place, change their details, remove the ones that aren't
 * about the place, and add stories. Only approved stories ("On the map") are shown in the map's popups and counted by its
 * News stories filter. For Administrators and Team members. The stories are in admin/private/news.json (see newslib.php).
 */
define('GL_ADMIN', 1);
require __DIR__ . '/lib.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/newslib.php';
$me = require_login();
if (!has_licensed($me)) { page_head('News stories', $me); echo '<section class="card"><p>Only Administrators and Team members can work on news stories.</p></section>'; page_foot(); exit; }
$lic = can_see_licensed($me);
$seeable = fn($s) => $lic || !preg_match('/^(DA|MG)-/', (string) ($s['place'] ?? ''));   // stories about Data Axle or Mergent listings: for people with access to them

/* ---------- changes ---------- */
$msg = ''; $err = '';
$action = $_POST['action'] ?? '';
if ($action !== '') {
  check_csrf();
  $d = load_news();
  $byId = []; foreach ($d['stories'] as $i => $s) $byId[$s['id']] = $i;
  $stamp = fn(&$s) => ($s['changed'] = date('Y-m-d H:i')) && ($s['changed_by'] = $me['name']);
  if ($action === 'status') {
    $to = $_POST['to'] ?? ''; $ids = array_filter((array) ($_POST['ids'] ?? []), 'is_string');
    if (!isset(NEWS_STATUSES[$to])) $err = 'Choose what to do with the stories.';
    elseif (!$ids) $err = 'Tick the stories first.';
    else {
      $n = 0;
      foreach ($ids as $id) if (isset($byId[$id]) && $seeable($d['stories'][$byId[$id]]) && ($d['stories'][$byId[$id]]['status'] ?? '') !== $to) { $d['stories'][$byId[$id]]['status'] = $to; $stamp($d['stories'][$byId[$id]]); $n++; }
      save_news($d);
      log_activity($me['email'], "news stories: $n set to " . NEWS_STATUSES[$to]);
      $msg = "$n " . ($n === 1 ? 'story' : 'stories') . ' set to ' . NEWS_STATUSES[$to] . '.';
    }
  } elseif ($action === 'edit' || $action === 'add') {
    $f = fn($k) => trim((string) ($_POST[$k] ?? ''));
    $url = $f('url'); $title = $f('title'); $date = news_date($f('date')); $place = $f('place');
    if (!news_url_ok($url)) $err = 'The web address must start with http:// or https://.';
    elseif ($title === '') $err = 'Enter the headline.';
    elseif ($f('date') !== '' && $date === '') $err = 'Write the date as 11/3/2026 or 2026-11-03.';
    elseif (!news_place_ok($place)) $err = 'That place ID doesn\'t look right. Open the place on the map and use its News stories link.';
    elseif (!$lic && preg_match('/^(DA|MG)-/', $place)) $err = 'That place is a Data Axle or Mergent listing. An Administrator can give you access on the People page.';
    if (!$err) {
      $fields = ['title' => mb_substr($title, 0, 400), 'url' => $url, 'outlet' => mb_substr($f('outlet') ?: news_outlet_of($url), 0, 120), 'date' => $date,
        'note' => mb_substr($f('note'), 0, 500), 'place' => $place];
      if (preg_match('/^[a-z]{2}$/', $f('lang'))) $fields['lang'] = $f('lang'); elseif ($action === 'add') $fields['lang'] = 'en';
      if ($f('place_name') !== '') $fields['place_name'] = mb_substr($f('place_name'), 0, 200);
      if ($f('place_address') !== '') $fields['place_address'] = mb_substr($f('place_address'), 0, 200);
      if ($action === 'edit') {
        $id = $f('id');
        if (!isset($byId[$id]) || !$seeable($d['stories'][$byId[$id]])) $err = 'That story is no longer there. Reload the page.';
        else {
          $s = &$d['stories'][$byId[$id]];
          if ($fields['place'] !== $s['place'] && empty($fields['place_name'])) { $fields['place_name'] = ''; $fields['place_address'] = ''; }
          $s = array_merge($s, $fields); $stamp($s); unset($s);
          save_news($d); log_activity($me['email'], "news story changed: $title ($place)");
          $msg = 'Saved.';
        }
      } else {
        foreach ($d['stories'] as $s) if ($s['place'] === $place && rtrim($s['url'], '/') === rtrim($url, '/')) { $err = 'This place already has that story' . ($s['status'] !== 'approved' ? ' (' . strtolower(NEWS_STATUSES[$s['status']]) . ')' : '') . '.'; break; }
        if (!$err) {
          $d['stories'][] = $fields + ['id' => 'tm-' . bin2hex(random_bytes(6)), 'status' => 'approved', 'match' => '', 'how' => 'Added by the team', 'added' => date('Y-m-d'), 'by' => $me['name']];
          save_news($d); log_activity($me['email'], "news story added: $title ($place)");
          $msg = 'Added. It is on the map now.';
        }
      }
    }
  }
  if (!$err) { header('Location: news.php?' . http_build_query(array_filter(['view' => $_GET['view'] ?? null, 'q' => $_GET['q'] ?? null, 'place' => $_GET['place'] ?? null, 'msg' => $msg]))); exit; }
}
if (isset($_GET['msg'])) $msg = (string) $_GET['msg'];

/* ---------- what to show ---------- */
$all = array_values(array_filter(load_news()['stories'], $seeable));
$view = $_GET['view'] ?? ''; $q = trim((string) ($_GET['q'] ?? '')); $place = trim((string) ($_GET['place'] ?? ''));
$count = ['candidate' => 0, 'approved' => 0, 'removed' => 0];
foreach ($all as $s) $count[$s['status']] = ($count[$s['status']] ?? 0) + 1;
if (!isset(NEWS_STATUSES[$view]) && $view !== 'all') $view = $place !== '' ? 'all' : 'candidate';
$qq = mb_strtolower($q);
$rows = array_filter($all, fn($s) => ($view === 'all' || $s['status'] === $view) && ($place === '' || $s['place'] === $place)
  && ($qq === '' || mb_strpos(mb_strtolower("{$s['title']} {$s['outlet']} {$s['place']} " . ($s['place_name'] ?? '') . ' ' . ($s['place_address'] ?? '')), $qq) !== false));
// grouped by place, places with headline matches first, then by name
$groups = [];
foreach ($rows as $s) $groups[$s['place']][] = $s;
$gkey = [];
foreach ($groups as $pid => $l) $gkey[$pid] = (array_filter($l, fn($x) => ($x['match'] ?? '') === 'headline') ? '0' : '1') . mb_strtolower(($l[0]['place_name'] ?? '') ?: $pid);
uksort($groups, fn($a, $b) => strcmp($gkey[$a], $gkey[$b]));
$per = 40; $pages = max(1, (int) ceil(count($groups) / $per)); $pg = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
$shown = array_slice($groups, ($pg - 1) * $per, $per, true);
$fmt = function ($d) { return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $d, $m) ? ((int) $m[2]) . '/' . ((int) $m[3]) . '/' . $m[1] : ''; };
$link = fn($extra) => 'news.php?' . http_build_query(array_filter(array_merge(['view' => $view, 'q' => $q, 'place' => $place], $extra), fn($v) => $v !== '' && $v !== null));
$pName = $_GET['name'] ?? ''; $pAddr = $_GET['address'] ?? '';
if ($place !== '' && $pName === '' && isset($groups[$place])) { $pName = $groups[$place][0]['place_name'] ?? ''; $pAddr = $groups[$place][0]['place_address'] ?? ''; }

page_head('News stories', $me);
if ($msg) echo '<p class="ok" role="status">' . h($msg) . '</p>';
if ($err) echo '<p class="err" role="alert">' . h($err) . '</p>';
?>
<section class="card">
  <div class="stats">
    <div><b><?= number_format($count['approved']) ?></b><span>On the map, in the places' popups</span></div>
    <div><b><?= number_format($count['candidate']) ?></b><span>Found by the news search, to check</span></div>
    <div><b><?= number_format($count['removed']) ?></b><span>Removed: not about the place</span></div>
  </div>
  <p class="muted">Only stories <b>on the map</b> are shown to visitors. A story belongs on the map when it is about this place or the organization
    there, not just another business or person with the same name. To add a story, open the place on the map and use the link in its
    <b>News</b> tab, or fill in the form below with the place's ID.</p>
  <form method="get" class="row">
    <?php foreach (['candidate' => 'To check', 'approved' => 'On the map', 'removed' => 'Removed', 'all' => 'All'] as $k => $l)
      echo '<a class="btn small' . ($k === $view ? ' primary' : '') . '" href="' . h($link(['view' => $k, 'page' => null])) . '">' . h($l) . ($k !== 'all' ? ' (' . number_format($count[$k]) . ')' : '') . '</a>'; ?>
    <input type="hidden" name="view" value="<?= h($view) ?>">
    <?php if ($place !== ''): ?><input type="hidden" name="place" value="<?= h($place) ?>"><?php endif; ?>
    <input name="q" value="<?= h($q) ?>" placeholder="Search headline, outlet or place" aria-label="Search headline, outlet or place" style="padding:6px 8px;border:1px solid #aab;border-radius:6px;font:inherit;flex:1;min-width:180px">
    <button class="btn small">Search</button>
    <?php if ($place !== '' || $q !== ''): ?><a class="btn small" href="news.php?view=<?= h($view) ?>">Show every place</a><?php endif; ?>
  </form>
</section>

<?php if ($place !== ''): ?>
<section class="card">
  <h2>Add a story for <?= h($pName ?: $place) ?></h2>
  <?php if ($pAddr) echo '<p class="muted">' . h($pAddr) . ' · ID ' . h($place) . '</p>'; ?>
  <form method="post" action="<?= h($link([])) ?>" class="grid2">
    <?= csrf_field() ?><input type="hidden" name="action" value="add"><input type="hidden" name="place" value="<?= h($place) ?>">
    <input type="hidden" name="place_name" value="<?= h($pName) ?>"><input type="hidden" name="place_address" value="<?= h($pAddr) ?>">
    <label>Web address of the story<input name="url" type="url" required placeholder="https://"></label>
    <label>Headline<input name="title" required></label>
    <label>News outlet<input name="outlet" placeholder="Taken from the web address if left blank"></label>
    <label>Date published<input name="date" placeholder="11/3/2026"></label>
    <label>Language<select name="lang"><option value="en">English</option><option value="es">Spanish</option><option value="pl">Polish</option><option value="ar">Arabic</option><option value="zh">Chinese</option></select></label>
    <label>Note for the team (not shown on the map)<input name="note"></label>
    <div><button class="btn primary">Add to the map</button></div>
  </form>
</section>
<?php else: ?>
<details class="card"><summary><b>Add a story by place ID</b></summary>
  <p class="muted">The place's ID is in the link from its popup (for example <code>456213-5</code> for a City license, or <code>OS-114</code> for a place added from OSHA records).</p>
  <form method="get" class="row"><input type="hidden" name="view" value="all"><input name="place" placeholder="Place ID" aria-label="Place ID" required style="padding:6px 8px;border:1px solid #aab;border-radius:6px;font:inherit"><button class="btn small">Continue</button></form>
</details>
<?php endif; ?>

<section class="card">
  <p class="muted"><?= number_format(count($rows)) ?> stor<?= count($rows) === 1 ? 'y' : 'ies' ?> at <?= number_format(count($groups)) ?> place<?= count($groups) === 1 ? '' : 's' ?>.
    Places whose name is in a headline come first. <?= $pages > 1 ? "Page $pg of $pages." : '' ?></p>
  <?php if (!$groups) echo '<p>Nothing here.</p>'; ?>
  <form method="post" action="<?= h($link(['page' => $pg])) ?>" id="news-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="status">
    <?php foreach ($shown as $pid => $list): $first = $list[0]; ?>
    <div class="news-place">
      <h3><?= h(($first['place_name'] ?? '') ?: $pid) ?> <span class="small"><?= h($first['place_address'] ?? '') ?> · ID <?= h($pid) ?></span>
        <a class="small" href="../map.html?focus=<?= h(urlencode($pid)) ?>" target="_blank" rel="noopener">Open on the map</a>
        <?php if ($place === '') echo ' · <a class="small" href="' . h('news.php?' . http_build_query(['place' => $pid, 'view' => 'all'])) . '">All its stories, or add one</a>'; ?></h3>
      <table><thead><tr><th style="width:28px"><input type="checkbox" class="pick-all" aria-label="Tick every story at this place"></th><th>Story</th><th style="width:120px">Status</th></tr></thead><tbody>
      <?php foreach ($list as $s): ?>
        <tr class="st-<?= h($s['status']) ?>">
          <td><input type="checkbox" name="ids[]" value="<?= h($s['id']) ?>" aria-label="Tick: <?= h($s['title']) ?>"></td>
          <td><a href="<?= h(news_url_ok($s['url']) ? $s['url'] : '#') ?>" target="_blank" rel="noopener nofollow noreferrer"><?= h($s['title']) ?></a>
            <div class="small"><?= h($s['outlet']) ?><?= $s['date'] ? ' · ' . h($fmt($s['date'])) : '' ?><?= ($s['match'] ?? '') === 'headline' ? ' · <b>name in headline</b>' : (($s['match'] ?? '') === 'text' ? ' · name in the story only' : '') ?>
              · <?= h($s['how'] ?? '') ?><?= !empty($s['changed_by']) ? ' · last changed by ' . h($s['changed_by']) . ' ' . h($s['changed']) : '' ?><?= !empty($s['note']) ? '<br>Note: ' . h($s['note']) : '' ?></div>
            <details class="edit"><summary class="small">Change</summary>
              <div class="grid2" data-edit="<?= h($s['id']) ?>">
                <label>Headline<input data-k="e_title" value="<?= h($s['title']) ?>"></label>
                <label>Web address<input data-k="e_url" value="<?= h($s['url']) ?>"></label>
                <label>News outlet<input data-k="e_outlet" value="<?= h($s['outlet']) ?>"></label>
                <label>Date published<input data-k="e_date" value="<?= h($fmt($s['date'])) ?>"></label>
                <label>Place ID (to move it to another place)<input data-k="e_place" value="<?= h($s['place']) ?>"></label>
                <label>Note for the team<input data-k="e_note" value="<?= h($s['note'] ?? '') ?>"></label>
                <div><button type="button" class="btn small" data-save="<?= h($s['id']) ?>">Save</button></div>
              </div>
            </details></td>
          <td><span class="tag st"><?= h(NEWS_STATUSES[$s['status']] ?? $s['status']) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>
    <?php endforeach; ?>
    <?php if ($shown): ?>
    <div class="row news-bar">With the ticked stories:
      <button class="btn small accept" name="to" value="approved">Show on the map</button>
      <button class="btn small reject" name="to" value="removed">Remove</button>
      <button class="btn small" name="to" value="candidate">Back to check</button>
    </div>
    <?php endif; ?>
  </form>
  <?php if ($pages > 1): ?><p class="row"><?php for ($i = 1; $i <= $pages; $i++) echo '<a class="btn small' . ($i === $pg ? ' primary' : '') . '" href="' . h($link(['page' => $i])) . '">' . $i . '</a> '; ?></p><?php endif; ?>
</section>
<!-- a story's changes go in their own form, sent when Save is pressed -->
<form method="post" action="<?= h($link(['page' => $pg])) ?>" id="edit-form" hidden><?= csrf_field() ?><input type="hidden" name="action" value="edit">
  <input type="hidden" name="id"><input type="hidden" name="title"><input type="hidden" name="url"><input type="hidden" name="outlet"><input type="hidden" name="date"><input type="hidden" name="place"><input type="hidden" name="note"></form>
<style>
a.btn{color:var(--navy)}.news-place{margin:0 0 18px}.news-place h3{font-size:16px;margin:0 0 4px}.news-place h3 .small{font-weight:400}
tr.st-approved td{background:#eef8f5}tr.st-removed td{color:#888}tr.st-removed a{color:#777}
details.edit summary{cursor:pointer;color:var(--link);margin-top:2px}details.edit .grid2{margin-top:6px}details.edit label{font-size:13px}
.news-bar{position:sticky;bottom:0;background:#fff;padding:10px 0;border-top:1px solid #ddd}
</style>
<script>
document.querySelectorAll('.pick-all').forEach(function (c) { c.addEventListener('change', function () { c.closest('table').querySelectorAll('tbody input[type=checkbox]').forEach(function (x) { x.checked = c.checked; }); }); });
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-save]'); if (!b) return;
  var box = b.closest('[data-edit]'), f = document.getElementById('edit-form');
  f.elements.id.value = box.dataset.edit;
  ['title', 'url', 'outlet', 'date', 'place', 'note'].forEach(function (k) { f.elements[k].value = box.querySelector('[data-k=e_' + k + ']').value; });
  f.submit();
});
</script>
<?php page_foot();
