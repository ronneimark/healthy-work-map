<?php
/* Contacts checklist: which businesses have contact details, which items still need checking, and research notes
 * (possible closures, moves, renames). Editing happens in the popup on the map or directory: open a business,
 * press Edit in its Contact box.
 */
define('GL_ADMIN', 1);
require __DIR__ . '/lib.php';
require __DIR__ . '/auth.php';
$me = require_login();
$canEdit = in_array($me['role'], contact_editor_roles(), true);

$contacts = load_contacts()['businesses'];
$research = load_contact_research();
$biz = [];
foreach (read_json('businesses.json', []) as $b) $biz[$b['ACCOUNT NUMBER'] . '-' . $b['SITE NUMBER']] = $b;
// contacts are keyed by any of a business's City site IDs
$keyOf = [];
foreach ($biz as $id => $b) foreach (array_filter(array_map('trim', explode(';', $b['all_site_ids'] ?: $id))) as $s) $keyOf[$s] = $id;
$byBiz = []; $noteByBiz = [];
foreach ($contacts as $k => $c) if (isset($keyOf[$k])) $byBiz[$keyOf[$k]] = $c;
foreach ($research as $k => $r) if (isset($keyOf[$k]) && !empty($r['status_note'])) $noteByBiz[$keyOf[$k]] = $r['status_note'];

$conf = ['verified' => 0, 'high' => 0, 'medium' => 0, 'low' => 0];
$unsure = [];
foreach ($byBiz as $id => $c) foreach ($c['items'] ?? [] as $it) {
  $conf[$it['confidence']] = ($conf[$it['confidence']] ?? 0) + 1;
  if (in_array($it['confidence'], ['medium', 'low'], true)) $unsure[$id] = ($unsure[$id] ?? 0) + 1;
}

$view = $_GET['view'] ?? 'unsure';
$q = strtolower(trim($_GET['q'] ?? ''));
$name = fn($b) => trim(str_replace('"', '', $b['DOING BUSINESS AS NAME'] ?: $b['LEGAL NAME']));
$rows = [];
foreach ($biz as $id => $b) {
  $has = isset($byBiz[$id]) && !empty($byBiz[$id]['items']);
  $ok = match ($view) {
    'unsure' => isset($unsure[$id]),
    'notes' => isset($noteByBiz[$id]),
    'none' => !$has,
    'all' => $has,
    default => true,
  };
  if (!$ok) continue;
  if ($q !== '' && strpos(strtolower($name($b) . ' ' . $b['LEGAL NAME'] . ' ' . $b['ADDRESS'] . ' ' . $b['other_names']), $q) === false) continue;
  $rows[$id] = $b;
}
uasort($rows, fn($a, $c) => strcasecmp($name($a), $name($c)));
$tabs = ['unsure' => ['Needs checking', count($unsure)], 'notes' => ['Research notes', count($noteByBiz)], 'all' => ['Has contacts', count(array_filter($byBiz, fn($c) => !empty($c['items'])))],
  'none' => ['No contacts', count($biz) - count(array_filter($byBiz, fn($c) => !empty($c['items'])))]];

/* new research delivered as admin/private/contacts_import.json: an Administrator adds it to the map */
$importFile = PRIVATE_DIR . 'contacts_import.json';
$importMsg = ''; $importErr = '';
if (($_POST['action'] ?? '') === 'import' && $me['role'] === 'admin' && is_file($importFile)) {
  check_csrf();
  try {
    [$changed, $added] = import_contact_research($importFile);
    rename($importFile, PRIVATE_DIR . 'contacts_import-done-' . date('Ymd-His') . '.json');
    log_activity($me['email'], "added researched contacts: $added item(s) for $changed business(es)");
    $importMsg = "Added $added contact item" . ($added === 1 ? '' : 's') . " for $changed business" . ($changed === 1 ? '' : 'es') . '. Businesses an administrator had already edited were left as they were.';
    header('Location: contacts.php?imported=' . urlencode($importMsg)); exit;
  } catch (Throwable $e) { $importErr = $e->getMessage(); }
}
if (isset($_GET['imported'])) $importMsg = $_GET['imported'];

page_head('Contacts', $me);
if ($importMsg) echo '<p class="ok">' . h($importMsg) . '</p>';
if ($importErr) echo '<p class="err">' . h($importErr) . '</p>';
if (is_file($importFile) && $me['role'] === 'admin') {
  $imp = json_decode(file_get_contents($importFile), true) ?: [];
  $nb = count($imp['businesses'] ?? []); $ni = array_sum(array_map(fn($b) => count($b['items'] ?? []), $imp['businesses'] ?? []));
  echo '<section class="card"><h2>New contact research is ready</h2><p>' . $ni . ' items for ' . $nb . ' businesses' . (!empty($imp['created']) ? ', researched ' . h($imp['created']) : '') . '. Adding it puts new items on the map with their confidence labels. Nothing already on the map is changed or removed, and businesses an administrator has edited are skipped.</p>'
    . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="import"><button class="btn primary">Add to the map</button></form></section>';
}
?>
<section class="card">
  <div class="stats">
    <div><b><?= $tabs['all'][1] ?></b><span>of <?= count($biz) ?> businesses have contact details</span></div>
    <div><b><?= $conf['verified'] ?></b><span>Verified items</span></div>
    <div><b><?= $conf['high'] ?></b><span>High-confidence items</span></div>
    <div><b><?= $conf['medium'] + $conf['low'] ?></b><span>Medium or low confidence, marked in the popup</span></div>
  </div>
  <p class="muted"><?= $canEdit
    ? 'To change a business\'s contacts, open it on the map and press <b>Edit</b> in its Contact box. Set an item to <b>Verified</b> once you\'ve confirmed it; its confidence label then disappears from the popup.'
    : 'Only ' . h(implode(' and ', array_map(fn($r) => ROLES[$r] . 's', contact_editor_roles()))) . ' can edit contact details.' ?></p>
  <form method="get" class="row">
    <input type="hidden" name="view" value="<?= h($view) ?>">
    <?php foreach ($tabs as $k => [$label, $n]) echo '<a class="btn small' . ($k === $view ? ' primary' : '') . '" href="?view=' . $k . ($q !== '' ? '&q=' . h(urlencode($q)) : '') . '">' . h($label) . ' (' . $n . ')</a>'; ?>
    <input name="q" value="<?= h($_GET['q'] ?? '') ?>" placeholder="Search name or address" aria-label="Search name or address" style="padding:6px 8px;border:1px solid #aab;border-radius:6px;font:inherit;flex:1;min-width:180px">
    <button class="btn small">Search</button>
  </form>
</section>

<section class="card">
  <p class="muted"><?= count($rows) ?> business<?= count($rows) === 1 ? '' : 'es' ?><?= count($rows) > 300 ? ' (first 300 shown; search to narrow)' : '' ?></p>
  <table><thead><tr><th>Business</th><th>Contact items</th><th>Research note</th><th></th></tr></thead><tbody>
  <?php foreach (array_slice($rows, 0, 300, true) as $id => $b):
    $c = $byBiz[$id] ?? ['items' => []];
    $counts = [];
    foreach ($c['items'] as $it) $counts[$it['confidence']] = ($counts[$it['confidence']] ?? 0) + 1;
    $href = $b['LATITUDE'] ? '../map.html?focus=' . urlencode($id) : '../list.html?focus=' . urlencode($id); ?>
    <tr><td><b><?= h($name($b)) ?></b><br><span class="small"><?= h($b['ADDRESS']) ?> · <?= h($b['NAICS SECTOR'] ?: 'Unclassified') ?></span></td>
      <td class="small"><?php
        if (!$c['items']) echo '<span class="muted">none</span>';
        foreach (CONTACT_CONFIDENCE as $k => $label) if (!empty($counts[$k])) echo '<span class="tag conf-' . $k . '">' . $counts[$k] . ' ' . strtolower($label) . '</span> ';
        if (!empty($c['note'])) echo '<br>Popup note: ' . h($c['note']); ?></td>
      <td class="small"><?= h($noteByBiz[$id] ?? '') ?></td>
      <td class="nowrap"><a class="btn small" href="<?= h($href) ?>" target="_blank"><?= $canEdit ? 'Open to edit' : 'Open' ?></a></td></tr>
  <?php endforeach; ?>
  </tbody></table>
</section>
<style>.conf-verified{background:#d8efe9}.conf-high{background:#e3ecfa}.conf-medium{background:#fbeec9}.conf-low{background:#f3dede}</style>
<?php page_foot();
