<?php
/* Greater Lawndale Healthy Work Map - Data Updates (administrators).
 * Downloads each City of Chicago data portal source the map uses (other than the business licenses, which have the
 * City business licenses card, which opens update.php), rebuilds the map's files from it, and shows what changed; nothing reaches the map until an
 * administrator accepts it. See admin/portal.php.
 */
define('GL_ADMIN', 1);
require __DIR__ . '/lib.php';
set_time_limit(1800);
ini_set('memory_limit', '1536M');
require __DIR__ . '/auth.php';
require __DIR__ . '/portal.php';
$me = require_login('admin');
$action = $_POST['action'] ?? ''; $src = $_POST['source'] ?? '';
$flash = []; $error = '';
// a file larger than the server takes in one post arrives as nothing at all: say so, rather than showing the page again
$mb = fn($b) => number_format($b / 1048576, 1) . ' MB';
$iniBytes = function ($v) { $v = trim((string) $v); $n = (float) $v; $u = strtolower(substr($v, -1)); return (int) ($u === 'g' ? $n * 1073741824 : ($u === 'm' ? $n * 1048576 : ($u === 'k' ? $n * 1024 : $n))); };
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0)
  $error = 'The file (' . $mb((int) $_SERVER['CONTENT_LENGTH']) . ') is larger than the server accepts (' . $mb(min($iniBytes(ini_get('post_max_size')), $iniBytes(ini_get('upload_max_filesize')))) . '). Zip it (or cut it down to Chicago and Cicero) and upload it again.';
/* A download takes minutes, longer than the web server waits for a page, so it runs on after the page has answered: the
 * source's card shows that it is running and the page reloads until it is done (private/portal/run-<source>.json:
 * {state: running|done|error, started, finished, by, msg, seen}). Where PHP can't finish a page early, it runs while the
 * page waits, as before. */
const RUN_MAX = 1800;   // still "running" after 30 minutes: it stopped without finishing
function run_path($src) { return portal_dir() . 'run-' . preg_replace('/[^a-z0-9_-]/i', '', $src) . '.json'; }   // (outside the source's folder, which a download clears)
function run_status($src) { $p = run_path($src); return is_file($p) ? (json_decode((string) file_get_contents($p), true) ?: []) : []; }
function run_running($src) { $r = run_status($src); return ($r['state'] ?? '') === 'running' && time() - (int) ($r['started'] ?? 0) < RUN_MAX ? $r : null; }
function run_background($src, $me, $T, $file = null, $fileName = '') {
  if ($r = run_running($src)) throw new RuntimeException("A download of $T is already running (started " . date('g:i a', (int) $r['started']) . ' by ' . ($r['by'] ?? '') . ').');
  $started = time();
  write_json(run_path($src), ['state' => 'running', 'started' => $started, 'by' => $me['name']]);
  // how far it has got, shown on the source's card (see portal_progress), and why it stopped if PHP itself stops it
  // (out of memory or time), which no catch sees
  $GLOBALS['PORTAL_PROGRESS'] = function ($msg) use ($src, $started, $me) { write_json(run_path($src), ['state' => 'running', 'started' => $started, 'by' => $me['name'], 'msg' => $msg]); };
  register_shutdown_function(function () use ($src, $started, $me, $file) {
    $r = run_status($src); if (($r['state'] ?? '') !== 'running' || (int) ($r['started'] ?? 0) !== $started) return;
    $e = error_get_last();
    $why = $e && in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR], true) ? (stripos($e['message'], 'memory') !== false ? 'the server ran out of memory for it' : (stripos($e['message'], 'time') !== false ? 'it took longer than the server allows' : 'of an error on the server (' . $e['message'] . ')')) : 'the server ended it';
    portal_discard($src); foreach ((array) $file as $ff) if ($ff && is_file($ff)) @unlink($ff);
    write_json(run_path($src), ['state' => 'error', 'started' => $started, 'finished' => time(), 'by' => $me['name'], 'msg' => "It stopped because $why. Try a smaller file (only the Chicago and Cicero rows), or tell the map team. Nothing on the map was changed."]);
  });
  $early = function_exists('litespeed_finish_request') || function_exists('fastcgi_finish_request');
  if ($early) {
    ignore_user_abort(true);
    session_write_close();
    header('Location: sources.php#src-' . $src, true, 303); header('Content-Length: 0'); header('Connection: close');
    while (ob_get_level()) ob_end_clean();
    flush();
    function_exists('litespeed_finish_request') ? litespeed_finish_request() : fastcgi_finish_request();
  }
  try {
    portal_run($src, $me['name'], $file);
    log_activity($me['email'], $file ? "uploaded $T ($fileName)" : "downloaded a preview of $T from the City");
    write_json(run_path($src), ['state' => 'done', 'started' => $started, 'finished' => time(), 'by' => $me['name'], 'seen' => !$early]);
  } catch (Throwable $e) {
    portal_discard($src);
    write_json(run_path($src), ['state' => 'error', 'started' => $started, 'finished' => time(), 'by' => $me['name'], 'msg' => $e->getMessage() . ' Nothing on the map was changed.', 'seen' => !$early]);
    if (!$early) throw $e;
  } finally { foreach ((array) $file as $ff) if ($ff && is_file($ff)) @unlink($ff); }
  if ($early) exit;
}
if (isset($_GET['ds_names'])) {   // the data portals' names for the datasets on the cards, asked once and kept
  header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
  try { echo json_encode(portal_ds_fetch_names(portal_ds_all()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); } catch (Throwable $e) { echo '{}'; }
  exit;
}
// Human Rights Commission decisions: the list of decisions to read, and each one's PDF for the browser (portal_build17.php)
if (isset($_GET['ihrc_list'])) {
  header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
  try { echo json_encode(portal_ihrc_list(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); } catch (Throwable $e) { echo json_encode(['error' => $e->getMessage()]); }
  exit;
}
if (isset($_GET['ihrc_pdf'])) portal_ihrc_pdf($_GET['ihrc_pdf']);
// Workers' Compensation Commission decisions: the monthly indexes to read, and each one's PDF for the browser (portal_build18.php)
if (isset($_GET['iwcc_list'])) {
  header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
  try { echo json_encode(portal_iwcc_list(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); } catch (Throwable $e) { echo json_encode(['error' => $e->getMessage()]); }
  exit;
}
if (isset($_GET['iwcc_pdf'])) portal_iwcc_pdf($_GET['iwcc_pdf'], !empty($_GET['d']));
if ($action) {
  check_csrf();
  if (!isset(PORTAL_SOURCES[$src]) && !($src === 'licenses' && in_array($action, ['src_edit', 'src_add'], true))) $error = 'Unknown source.';
  else try {
    $T = portal_card_def($src)['title'];
    if ($action === 'download' && (!empty(PORTAL_SOURCES[$src]['upload']) || !empty(PORTAL_SOURCES[$src]['orUpload']) && !empty($_FILES['file']['name']))) {
      if (!empty(PORTAL_SOURCES[$src]['multi'])) {   // several files at once (one a year): all read together
        $U = $_FILES['file'] ?? null; $keep = []; $names = [];
        foreach ((array) ($U['tmp_name'] ?? []) as $i => $tmp) {
          if (($U['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
          if (($U['error'][$i] ?? 0) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) throw new RuntimeException(in_array($U['error'][$i] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? basename((string) $U['name'][$i]) . ' is larger than the server accepts (' . ini_get('upload_max_filesize') . '). Upload it as a .zip, or alone.' : basename((string) $U['name'][$i]) . ' could not be uploaded. Try it again, alone.');
          $k = portal_dir() . 'upload-' . $src . '-' . $i . '.csv';
          if (!move_uploaded_file($tmp, $k)) throw new RuntimeException('The file could not be saved on the server.');
          $keep[] = $k; $names[] = basename((string) $U['name'][$i]);
        }
        if (!$keep) throw new RuntimeException('Choose the file or files to upload.' . (empty($_FILES) && !empty($_SERVER['CONTENT_LENGTH']) ? ' The files together were larger than the server accepts in one upload (' . ini_get('post_max_size') . '): upload fewer at a time.' : ''));
        run_background($src, $me, $T, $keep, implode(', ', $names)); $flash[] = "$T read from " . implode(', ', $names) . '. Check the summary below, then accept or discard it.';
      } else {
      $u = $_FILES['file'] ?? null;
      if (!$u || ($u['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($u['tmp_name'])) throw new RuntimeException(($u['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($u['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE ? 'The file is larger than the server accepts (' . ini_get('upload_max_filesize') . '). Cut it down to Chicago (or Illinois), or zip it, and upload it again.' : 'Choose the file to upload.');
      $keep = portal_dir() . 'upload-' . $src . '.csv';   // the upload's own temporary file goes when this page answers (and the source's folder is cleared)
      if (!move_uploaded_file($u['tmp_name'], $keep)) throw new RuntimeException('The file could not be saved on the server.');
      run_background($src, $me, $T, $keep, basename((string) $u['name'])); $flash[] = "$T read from " . basename((string) $u['name']) . '. Check the summary below, then accept or discard it.';
      }
    }
    // the team's Department of Labor Data API key (OSHA inspections, Wage and Hour cases): kept in admin/private/portal/
    // a card's data sources: change one (a new dataset or address; blank puts back the original), add one, or take an added one off
    elseif ($action === 'src_edit') {
      portal_card_source_edit($src, (string) ($_POST['key'] ?? ''), (string) ($_POST['value'] ?? ''), $me['name'], isset($_POST['name']) ? (string) $_POST['name'] : null);
      log_activity($me['email'], "changed a data source of $T"); $flash[] = trim((string) ($_POST['value'] ?? '')) === '' ? "$T: the data source was put back as it was (or taken off)." : "$T: the data source is changed. The next download uses it.";
    }
    elseif ($action === 'src_add') {
      portal_card_source_add($src, $_POST['title'] ?? '', $_POST['url'] ?? '', $_POST['agency'] ?? '', $_POST['note'] ?? '', $me['name']);
      log_activity($me['email'], "added a data source to $T"); $flash[] = "$T: data source added" . ($src === 'citysvc' && portal_ds_id($_POST['url'] ?? '') ? '. The next download reads it as a list of City facilities.' : '. It is listed on the card for the team; the download does not read it until the card is built to.');
    }
    elseif ($action === 'census_key' && !empty(PORTAL_SOURCES[$src]['census'])) {
      portal_census_save_key($_POST['key'] ?? ''); log_activity($me['email'], trim((string) ($_POST['key'] ?? '')) === '' ? 'removed the Census Data API key' : 'saved the Census Data API key');
      $flash[] = trim((string) ($_POST['key'] ?? '')) === '' ? 'The Census Data API key was removed.' : 'The Census Data API key is saved. It is used for the population download.';
    }
    elseif ($action === 'dol_key' && !empty(PORTAL_SOURCES[$src]['dol'])) {
      portal_dol_save_key($_POST['key'] ?? ''); log_activity($me['email'], trim((string) ($_POST['key'] ?? '')) === '' ? 'removed the DOL Data API key' : 'saved the DOL Data API key');
      $flash[] = trim((string) ($_POST['key'] ?? '')) === '' ? 'The DOL Data API key was removed.' : 'The DOL Data API key is saved. It is used for the OSHA inspections and Wage and Hour cases downloads.';
    }
    // 311: count the request types in the map area, and keep the team's choice of the ones to put on the map
    elseif ($action === 'sr_count' && !empty(PORTAL_SOURCES[$src]['types'])) { $c = portal_sr311_count(); $flash[] = 'Counted ' . count($c['types']) . ' kinds of 311 requests in the map area. Tick the ones to put on the map and save the choice, then download.'; }
    elseif ($action === 'sr_pick' && !empty(PORTAL_SOURCES[$src]['types'])) {
      $known = array_column(portal_sr311_types()['types'] ?? [], 0);
      $pick = array_values(array_intersect($known, array_map('strval', (array) ($_POST['types'] ?? []))));
      portal_sr311_save_pick($pick); log_activity($me['email'], 'chose ' . count($pick) . ' kinds of 311 requests for the map');
      $flash[] = 'Saved: ' . count($pick) . ' kinds of 311 requests will be downloaded. The map changes only when you download and accept.';
    }
    // visa filings: the Chicago rows the browser read from the OFLC files on the team member's computer (assets/visa_extract.js)
    elseif ($action === 'fy_rows' && (!empty(PORTAL_SOURCES[$src]['fyPick']) || !empty(PORTAL_SOURCES[$src]['browserRead']))) {
      $u = $_FILES['rows'] ?? null;
      if (!$u || ($u['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($u['tmp_name'])) throw new RuntimeException('The rows from the files did not reach the server. Try again.');
      $keep = portal_dir() . 'upload-' . $src . '-rows.json.gz';
      if (!move_uploaded_file($u['tmp_name'], $keep)) throw new RuntimeException('The rows could not be saved on the server.');
      run_background($src, $me, $T, ['rows', $keep]); $flash[] = "$T read from the files. Check the summary below, then accept or discard it.";
    }
    elseif ($action === 'download') { run_background($src, $me, $T); $flash[] = "$T downloaded. Check the summary below, then accept or discard it."; }
    elseif ($action === 'accept') { portal_accept($src, $me['name'] ?? $me['email'] ?? ''); log_activity($me['email'], "accepted the $T update"); $flash[] = "$T updated on the map. Its summary is kept on the card (Last update put on the map), the files it replaced are saved in data/backup/portal/, and the card is ready for the next update."; }
    // take one year of a year-by-year source off the map (the file before is kept in data/backup/portal/)
    elseif ($action === 'remove_year' && !empty(PORTAL_SOURCES[$src]['years'])) {
      $y = (int) ($_POST['year'] ?? 0); $fn = rtrim(PORTAL_SOURCES[$src]['files'][0], '/'); $d = read_json($fn, []);
      if (!$y || !in_array($y, array_map('intval', $d['years'] ?? []), true)) throw new RuntimeException('That year is not on the map.');
      $bk = DATA_DIR . 'backup/portal/' . date('Ymd-His') . "-$src-removed-$y/"; mkdir($bk, 0755, true); copy(DATA_DIR . $fn, $bk . basename($fn));
      if (isset($d['reports'])) unset($d['reports'][$y], $d['reports'][(string) $y]);   // (a source kept one report a year: IDES's Where Workers Work)
      else {
        foreach ($d['sites'] as $i => &$e) { unset($e['y'][$y], $e['y'][(string) $y]); if (!$e['y']) unset($d['sites'][$i]); }
        unset($e);
        $d['sites'] = array_values($d['sites']);
      } $d['years'] = array_values(array_filter(array_map('intval', $d['years']), fn($x) => $x !== $y)); $d['updated'] = date('n/j/Y');
      write_json(DATA_DIR . $fn, $d);
      log_activity($me['email'], "took $y of $T off the map"); $flash[] = "$y of $T taken off the map. The file before is saved in data/backup/portal/.";
    }
    elseif ($action === 'discard') { portal_discard($src); $flash[] = "The $T preview was discarded; the map is unchanged."; }
    // take an uploaded source off the map altogether (its files are kept in data/backup/portal/, as when an update replaces them)
    elseif ($action === 'remove' && !empty(PORTAL_SOURCES[$src]['removable'])) {
      $bk = DATA_DIR . 'backup/portal/' . date('Ymd-His') . "-$src-removed/"; $n = 0;
      foreach (PORTAL_SOURCES[$src]['files'] as $f) { $live = DATA_DIR . rtrim($f, '/'); if (is_file($live)) { portal_copy($live, $bk . basename($live)); unlink($live); $n++; } }
      log_activity($me['email'], "removed $T from the map");
      $flash[] = $n ? "$T taken off the map. Its files are saved in data/backup/portal/." : "$T was not on the map.";
    }
  } catch (Throwable $e) { $error = $e->getMessage() . ' Nothing on the map was changed.'; portal_discard($src); }
}
// downloads that ended since the page last looked
$anyRunning = false;
foreach (PORTAL_SOURCES as $k => $S) {
  if (run_running($k)) { $anyRunning = true; continue; }
  $r = run_status($k); if (!$r || !empty($r['seen'])) continue;
  if (($r['state'] ?? '') === 'done') $flash[] = "{$S['title']} " . (!empty($S['upload']) ? 'read from the file' : 'downloaded') . ' (' . max(1, (int) round(((int) ($r['finished'] ?? 0) - (int) ($r['started'] ?? 0)) / 60)) . ' min). Check the summary below, then accept or discard it.';
  elseif (($r['state'] ?? '') === 'error') $error = trim($error . ' ' . $S['title'] . ': ' . ($r['msg'] ?? 'the download did not finish.'));
  else $error = trim($error . ' ' . $S['title'] . ': the download stopped without finishing (the server may have ended it). Try again.');
  $r['seen'] = true; write_json(run_path($k), $r);
}
page_head('Data Updates', $me);
echo '<style>.src-last{background:#eaf5ee;border:1px solid #6fb08a;border-left:5px solid #2f8a57;border-radius:6px;padding:8px 10px;margin:4px 0 10px;font-size:13.5px}.src-last-none{background:#f4f4f4;border-color:#ccc;border-left-color:#999}.src-last details{margin-top:4px}.src-hist{border-top:1px solid #cfe3d6;margin-top:6px;padding-top:6px}.src-agency{margin:-4px 0 8px;font-size:14px;font-weight:600;display:flex;flex-wrap:wrap;align-items:center;gap:8px}.lvl{display:inline-block;padding:2px 8px;border-radius:10px;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#fff}.lvl-city{background:#0b5394}.lvl-county{background:#2f6f5e}.lvl-state{background:#7a4b12}.lvl-fed{background:#5b3a8c}.lvl-private{background:#555}.src-manual{background:#fff6e0;border:1px solid #d9a400;border-radius:6px;padding:8px 10px;margin:6px 0 10px;font-size:13px}.src-key{gap:8px;align-items:center;flex-wrap:wrap;margin:4px 0 10px}.err-text{color:#a12020;font-weight:600}.yrs{margin:6px 0 10px;font-size:13px;display:flex;flex-wrap:wrap;gap:4px;align-items:center}.yr{display:inline-block;padding:1px 7px;border:1px solid #ccc;border-radius:10px;color:#888;background:#fafafa}.yr.on{border-color:#2f6f5e;color:#fff;background:#2f6f5e}.yrs-rm{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.yrs-rm select{width:auto;display:inline-block;margin-left:6px}.yrs-rm .btn{margin:0}body>header{position:sticky;top:0;z-index:40}.src-group{font-size:20px;margin:26px 0 10px;padding:8px 0 4px;border-bottom:2px solid #2f6f5e;color:#2f6f5e;position:sticky;top:var(--hdr,0px);z-index:20;background:#f4f5f8;box-shadow:0 6px 6px -6px rgba(0,0,0,.15)}.src-group+.card,section.card[id^=src-]{scroll-margin-top:calc(var(--hdr,0px) + 56px)}.src-list{margin:6px 0 10px;border:1px solid #e1e3ea;border-radius:8px;padding:6px 10px;background:#fbfbfd}.src-list>summary{cursor:pointer}.src-tbl{margin:6px 0}.src-tbl td{font-size:13px}.src-edit summary{cursor:pointer;color:#0b5394}.src-edit form{margin-top:4px;gap:6px;align-items:center;flex-wrap:wrap}.src-add{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:6px 12px;align-items:end;margin:6px 0}.src-add label{display:flex;flex-direction:column;gap:2px}.src-add .muted{grid-column:1/-1}.card h3{font-size:18px;margin:0 0 8px}.src-toc{font-size:13px;line-height:1.7}.src-toc b{color:#2f6f5e}.sr-types{margin:8px 0 12px}.sr-types summary{cursor:pointer;margin-bottom:6px}.sr-list{columns:2 360px;column-gap:24px;font-size:13px}.sr-list fieldset{break-inside:avoid;border:0;padding:0;margin:0 0 10px}.sr-list legend{font-weight:600;color:#2f6f5e;padding:0}.vx-steps{margin:6px 0 8px;padding-left:20px}.vx-steps li{margin:3px 0}.sr-list label{display:flex;align-items:baseline;gap:6px;margin:3px 0;font-weight:400}.sr-list input[type=checkbox]{width:auto;display:inline-block;margin:0;flex:none}</style><script>(function(){function f(){var h=document.querySelector("body>header");if(h)document.documentElement.style.setProperty("--hdr",h.offsetHeight+"px");}addEventListener("load",f);addEventListener("load",function(){var w=document.querySelectorAll(".ds-name[data-ds]");if(!w.length)return;fetch("sources.php?ds_names=1",{credentials:"same-origin"}).then(function(r){return r.json();}).then(function(n){w.forEach(function(el){var t=n[el.dataset.ds];if(t){el.textContent=t;el.removeAttribute("data-ds");}});}).catch(function(){});});addEventListener("resize",f);document.addEventListener("DOMContentLoaded",f);})();</script>';
if ($anyRunning) echo '<script>setTimeout(() => location.reload(), 15000);</script>';
foreach ($flash as $f) echo '<p class="ok">' . h($f) . '</p>';
if ($error) echo '<p class="err">' . h($error) . '</p>';
?>
<section class="card">
  <p>Each card below is one data source, grouped as in the map's filters and popups. The badge on a card says whether the source is the City, Cook County, the State, a federal agency or a licensed private database, and names the agency. A card updates in one of three ways, and says which:</p>
  <ul>
    <li><b>Download</b>: the site gets the latest records for the map area itself, from the City, County or State data portals, the Department of Labor's Data API (OSHA inspections and Wage and Hour cases, with the team's DOL key saved on the card), EPA, SBA, USAspending and the like. Some downloads take a few minutes.</li>
    <li><b>Upload</b>: you download a file from the source, as the card explains, and upload it here (OSHA severe injury reports, the Toxics Release Inventory, layoff notices, certified firms and campaign contributions, among others).</li>
    <li><b>By hand</b>: for a source with no automatic update yet, the team puts the new file together outside the site and uploads it; the card checks it before it replaces the one on the map.</li>
  </ul>
  <p>Either way, the summary shows what would change, and nothing reaches the map until you <b>accept</b> it. Once accepted, the card shows the date of the last update put on the map and what it changed, with the updates before it. Each card's <b>Data sources</b> list shows the datasets and pages it reads; change one there when it moves or is replaced, or add one. The City business licenses card (first, under Business details) opens its own review page, where each change is accepted or rejected one by one.</p>
  <p class="muted">What the map team decided by hand is kept: which business a record belongs to, names, industry codes, and places left out. New records follow the rules on the methods page: a record is joined to a business at the same address with a similar name (food inspections also by license number; State business licenses only by a near-exact name); a place with no match is shown on its own only when its record is recent; nothing named only for a person is put on the map by itself; and an address with public records but no confirmed business is shown once, as an unconfirmed business, not as a scatter of places. City services (fire and police stations, schools, libraries, Park District buildings, ward offices and others) confirm the City facilities at their addresses. The files an update replaces are saved in data/backup/portal/.</p>
</section>
<?php
// a card's data sources, with a way to change one or add one
function src_list($k, $open) { $CS = portal_card_sources($k); ?>
  <details class="src-list"<?= $open ? ' open' : '' ?>>
    <summary><b>Data sources</b> (<?= count($CS) ?>)<span class="muted small"> · add one, or change one when it moves or is replaced</span></summary>
    <table class="src-tbl"><thead><tr><th>Source</th><th>Where</th><th>Used by the update</th><th></th></tr></thead><tbody>
    <?php foreach ($CS as $x): $chg = $x['orig'] !== '' && ($x['id'] !== '' ? $x['id'] !== $x['orig'] : $x['url'] !== $x['orig']); ?>
      <tr><td><span class="ds-name"<?= empty($x['named']) && $x['id'] !== '' ? ' data-ds="' . h($x['id']) . '"' : '' ?>><?= h($x['title']) ?></span><?= $x['about'] !== '' ? '<div class="muted small">' . h($x['about']) . '</div>' : '' ?><?= $x['note'] !== '' ? '<div class="muted small">' . h($x['note']) . '</div>' : '' ?><?= $x['added'] !== null ? '<div class="muted small">Added by ' . h($x['by'] ?: '?') . ' ' . h($x['on'] ?? '') . '</div>' : '' ?></td>
        <td class="small"><a href="<?= h($x['url']) ?>" target="_blank" rel="noopener"><?= h($x['id'] !== '' ? $x['id'] : preg_replace('#^https?://(www\.)?#', '', $x['url'])) ?></a><?= $chg ? '<div class="muted">changed from ' . h($x['id'] !== '' ? $x['orig'] : $x['orig']) . '</div>' : '' ?></td>
        <td class="small"><?= $x['used'] ? 'Yes' : '<span class="muted">Listed for the team</span>' ?></td>
        <td><details class="src-edit"><summary class="small">Edit</summary>
          <form method="post" class="row small"><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="src_edit"><input type="hidden" name="key" value="<?= h($x['key']) ?>">
            <?php if ($x['id'] !== '' || $x['added'] !== null): $tn = $x['added'] !== null ? $x['title'] : (portal_custom()[$k]['names'][$x['orig']] ?? ''); ?><input name="name" value="<?= h($tn) ?>" placeholder="Name (blank: the data portal's name)" style="width:16em" title="Its name on this card"><?php endif; ?>
            <input name="value" value="<?= h($x['id'] !== '' && $x['added'] === null ? $x['id'] : $x['url']) ?>" placeholder="<?= $x['id'] !== '' ? 'Dataset ID or its address' : 'https://' ?>" style="width:16em" title="The dataset ID or address">
            <button class="btn small">Save</button><?php if ($chg || $x['added'] !== null): ?> <button class="btn small" name="value" value="" title="<?= $x['added'] !== null ? 'Take this source off the card' : 'Put back the original' ?>"><?= $x['added'] !== null ? 'Remove' : 'Restore' ?></button><?php endif; ?>
          </form></details></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <details class="src-edit"><summary class="small"><b>+ Add a data source</b></summary>
      <form method="post" class="src-add small"><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="src_add">
        <label>Name <input name="title" required placeholder="e.g. Senior Centers"></label>
        <label>Address or data portal dataset ID <input name="url" required placeholder="https://data.cityofchicago.org/d/abcd-1234"></label>
        <label>Agency <input name="agency" placeholder="e.g. Department of Family and Support Services"></label>
        <label>Note <input name="note" placeholder="What it adds, or how to use it"></label>
        <button class="btn small">Add</button>
        <span class="muted"><?= $k === 'citysvc' ? 'A City data portal dataset added here is downloaded with the others: a list of facilities, each a place on the map (its name, address and location columns are found by their names).' : 'An added source is listed on this card for the team. The download reads only the sources marked Yes; to use a new one, change one of those, or have the card built to read it.' ?></span>
      </form></details>
  </details>
<?php }
?>
<?php
// the sources in the order of the map's filters and popups, under the same headings (any source not named here goes last)
$SRC_GROUPS = [
  'Business details' => ['owners', 'idfpr', 'fmcsa', 'ideswww', 'census', 'irs', 'wards', 'districts', 'citysvc'],
  'Labor and Employment Relations' => ['nlrb', 'whd', 'ihrc', 'warn', 'visa', 'lm20', 'dtla', 'idoldebar', 'idolpea'],
  'Community and Worker Health' => ['env', 'osha', 'ita', 'itac', 'sir', 'iwcc', 'idphnh', 'bldg', 'permits', 'echo', 'tri', 'asb', 'food', 'sr311'],
  'Grants' => ['sbif', 'tif', 'tifworks', 'nof', 'cdg', 'stgrants', 'dceoca', 'edge', 'ppp'],
  'Contracts' => ['contracts', 'pay', 'county_awards', 'county', 'stcontracts', 'usasp', 'cert'],
  'Property Taxes and Ownership' => ['pta', 'taxex', 'parcels', 'delinq', 'cityland'],
  'Lobbying and Contributions' => ['lobby', 'slobby', 'pol', 'fedc'],
  'Licensed business databases (team only)' => ['axle', 'mergent'],
];
$named = array_merge(...array_values($SRC_GROUPS));
$rest = array_values(array_diff(array_keys(PORTAL_SOURCES), $named));
if ($rest) $SRC_GROUPS['Other sources'] = $rest;
?>
<nav class="card src-toc" aria-label="Sources on this page"><?php foreach ($SRC_GROUPS as $g => $keys): $keys = array_values(array_filter($keys, fn($x) => isset(PORTAL_SOURCES[$x]))); if (!$keys) continue; ?>
  <div><b><?= h($g) ?>:</b> <?= $g === 'Business details' ? '<a href="#src-licenses">City business licenses</a> <span class="muted small">(City)</span> · ' : '' ?><?= implode(' · ', array_map(fn($x) => '<a href="#src-' . h($x) . '">' . h(PORTAL_SOURCES[$x]['title']) . '</a>' . (isset(PORTAL_AGENCY[$x]) ? ' <span class="muted small">(' . h(['city' => 'City', 'county' => 'County', 'state' => 'State', 'fed' => 'Federal', 'private' => 'licensed'][PORTAL_AGENCY[$x][0]]) . ')</span>' : ''), $keys)) ?></div><?php endforeach; ?>
</nav>
<?php foreach ($SRC_GROUPS as $grp => $keys): $keys = array_values(array_filter($keys, fn($x) => isset(PORTAL_SOURCES[$x]))); if (!$keys) continue; ?>
<h2 class="src-group" id="grp-<?= h(strtolower(preg_replace('/[^A-Za-z]+/', '-', $grp))) ?>"><?= h($grp) ?></h2>
<?php if ($grp === 'Business details'):   // the City business licenses: the map's establishments, reviewed change by change on their own page (update.php)
  $lm = read_json('meta.json', []); $lst = is_file(PRIVATE_DIR . 'staging_status.json') ? (json_decode((string) file_get_contents(PRIVATE_DIR . 'staging_status.json'), true) ?: []) : [];
  $lrun = ($lst['state'] ?? '') === 'running' && time() - (int) ($lst['started'] ?? 0) < 1200; $lprev = is_file(PRIVATE_DIR . 'staging.json') ? filemtime(PRIVATE_DIR . 'staging.json') : 0; ?>
<section class="card" id="src-licenses">
  <h3>City business licenses</h3>
  <p class="src-agency"><span class="lvl lvl-city">City of Chicago</span> City of Chicago Department of Business Affairs and Consumer Protection</p>
  <?php src_list('licenses', in_array($action, ['src_edit', 'src_add'], true) && $src === 'licenses'); ?>
  <p>The licenses of every business in the map area, from the City's Business Licenses dataset (<a href="https://data.cityofchicago.org/d/r5kz-chrr" target="_blank" rel="noopener">r5kz-chrr</a>): the establishments the map is built on. A download is reviewed change by change (new businesses, renewals, lapsed and retired licenses, new industry codes) on the review page, and each change goes on the map when it is accepted. <span class="muted">Businesses are retired when no license has been renewed within <?= GRACE_DAYS ?> days of expiring.</span></p>
  <div class="src-last"><b>Last change put on the map: <?= h(($lm['last_update_run'] ?? '') ?: 'none yet') ?></b> <span class="small">(data on the map downloaded <?= h($lm['data_downloaded'] ?? '—') ?>)</span></div>
  <?php if ($lrun): ?><p class="ok"><b>Downloading from the City&hellip;</b> started <?= h(date('g:i a', (int) $lst['started'])) ?> by <?= h($lst['by'] ?? '') ?>. The review page shows the preview when it finishes.</p>
  <?php elseif ($lprev): ?><div class="preview"><p><b>A preview downloaded <?= h(date('n/j/Y g:i a', $lprev)) ?> is waiting for review.</b> Its changes go on the map one by one as they are accepted on the review page.</p></div><?php endif; ?>
  <div class="row">
    <a class="btn<?= $lprev && !$lrun ? ' primary' : '' ?>" href="update.php"><?= $lprev && !$lrun ? 'Review the changes' : 'Open the review page' ?></a>
    <?php if (!$lrun): ?><form method="post" action="update.php" enctype="multipart/form-data" class="row inline" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Starting the download…'"><?= csrf_field() ?><input type="hidden" name="action" value="preview">
      <button class="btn<?= $lprev ? '' : ' primary' ?>">Download &amp; preview<?= $lprev ? ' a new update' : '' ?></button>
      <label class="muted small">Add a license file (optional): <input type="file" name="licfile" accept=".csv,text/csv"></label></form><?php endif; ?>
  </div>
</section>
<?php endif; ?>
<?php foreach ($keys as $k): $S = PORTAL_SOURCES[$k];
  $staged = portal_staged($k);
  $file = rtrim($S['files'][0], '/'); $cur = read_json($file, []);
  $base = $S['base'] ?? 'https://data.cityofchicago.org'; $who = isset($S['base']) ? (str_contains($S['base'], 'illinois.gov') ? 'State' : (str_contains($S['base'], 'transportation.gov') ? 'U.S. Department of Transportation' : 'Cook County')) : 'City'; $from = $S['from'] ?? (isset($S['base']) ? 'Cook County' : 'the City');
  $ids = implode(', ', array_map(fn($i) => '<a href="' . h($base) . '/d/' . h($i) . '" target="_blank" rel="noopener">' . h($i) . '</a>', $S['ids']));
  $up = !empty($S['upload']); ?>
<section class="card" id="src-<?= h($k) ?>">
  <h3><?= h($S['title']) ?></h3>
  <?php if (isset(PORTAL_AGENCY[$k])): [$lv, $ag] = PORTAL_AGENCY[$k]; ?><p class="src-agency"><span class="lvl lvl-<?= h($lv) ?>"><?= h(PORTAL_LEVELS[$lv]) ?></span> <?= h($ag) ?></p><?php endif; ?>
  <p><?= h($S['about']) ?> <span class="muted"><?php if ($up || !$S['ids']): ?>From <a href="<?= h(portal_custom()[$k]['link'] ?? $S['link']) ?>" target="_blank" rel="noopener"><?= h($S['linkText'] ?? "OSHA's injury and illness data") ?></a><?php else: ?><?= $who ?> dataset<?= count($S['ids']) > 1 ? 's' : '' ?> <?= $ids ?><?php endif; ?>. On the map now: updated <?= h($cur['updated'] ?? $cur['imported'] ?? '—') ?><?= !empty($cur['through']) ? ', records through ' . h($cur['through']) : '' ?>.</span></p>
  <?php src_list($k, in_array($action, ['src_edit', 'src_add'], true) && $src === $k); ?>
  <?php $hist = portal_history($k); if ($hist): $last = $hist[0]; ?>
    <div class="src-last"><b>Last update put on the map: <?= h(preg_replace('/ \d{1,2}:\d{2} [ap]m$/', '', $last['accepted'])) ?></b> <span class="small">(accepted <?= h($last['accepted']) ?> by <?= h($last['acceptedBy'] ?: '?') ?>; <?= $up ? 'uploaded' : 'downloaded' ?> <?= h($last['when']) ?> by <?= h($last['by'] ?: '?') ?>)</span>
      <details><summary class="small">What it changed<?= count($hist) > 1 ? ', and the ' . (count($hist) - 1) . ' update' . (count($hist) > 2 ? 's' : '') . ' before it' : '' ?></summary>
        <?php foreach ($hist as $i => $u): ?><div class="src-hist"><b><?= $i ? 'Accepted ' . h($u['accepted']) . ' by ' . h($u['acceptedBy'] ?: '?') : 'This update' ?></b>
          <ul class="small"><?php foreach ($u['lines'] as $l) echo '<li>' . h($l) . '</li>'; ?></ul>
          <?php if (!empty($u['log'])): ?><details><summary class="muted small">Details</summary><ul class="muted small"><?php foreach ($u['log'] as $l) echo '<li>' . h($l) . '</li>'; ?></ul></details><?php endif; ?>
          <p class="muted small">The files it replaced are in <?= h($u['backup']) ?></p></div><?php endforeach; ?>
      </details></div>
  <?php elseif (!empty($cur)): ?>
    <div class="src-last src-last-none small">No update has been put on the map from this card yet<?= !empty($cur['updated']) || !empty($cur['imported']) ? '; the file on the map is dated ' . h($cur['updated'] ?? $cur['imported']) : '' ?>.</div>
  <?php endif; ?>
  <?php if (!empty($S['manual'])): ?>
    <p class="src-manual"><b>No automatic update yet.</b> Until a way to download it is built, the team updates this source by hand: put the new file together outside the site (in the same form as the one on the map) and upload it here. The card checks it and shows what changes; it goes on the map only when it is accepted, and the file it replaces is kept in data/backup/portal/.</p>
  <?php endif; ?>
  <?php if (!empty($S['census'])): $ck = portal_census_key(); ?>
    <form method="post" class="row src-key"><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="census_key">
      <label class="small"><b>Census Data API key:</b> <?= $ck !== '' ? 'saved (ending &hellip;' . h(substr($ck, -4)) . ')' : '<span class="err-text">none saved: the download needs one</span>' ?>
        <input type="password" name="key" autocomplete="off" placeholder="<?= $ck !== '' ? 'A new key, or blank to remove it' : 'Paste the key' ?>" style="width:20em"></label>
      <button class="btn"><?= $ck !== '' ? 'Change' : 'Save' ?></button>
      <span class="muted small">Free from <a href="https://api.census.gov/data/key_signup.html" target="_blank" rel="noopener">api.census.gov</a> (it comes by email). It is kept with the site's private files and is never shown again.</span>
    </form>
  <?php endif; ?>
  <?php if (!empty($S['dol'])): $dk = portal_dol_key(); ?>
    <form method="post" class="row src-key"><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="dol_key">
      <label class="small"><b>DOL Data API key:</b> <?= $dk !== '' ? 'saved (ending &hellip;' . h(substr($dk, -4)) . ')' : '<span class="err-text">none saved: the download needs one</span>' ?>
        <input type="password" name="key" autocomplete="off" placeholder="<?= $dk !== '' ? 'A new key, or blank to remove it' : 'Paste the key' ?>" style="width:20em"></label>
      <button class="btn"><?= $dk !== '' ? 'Change' : 'Save' ?></button>
      <span class="muted small">Free from <a href="https://dataportal.dol.gov/registration" target="_blank" rel="noopener">dataportal.dol.gov</a>; one key serves both DOL cards. <?php if ($dk === ''): ?>Until a key is saved, this source can only be updated by hand.<?php endif; ?></span>
    </form>
  <?php endif; ?>
  <?php if (!empty($S['years'])): $yrs = array_map('intval', $cur['years'] ?? []); $span = $yrs ? range(min(min($yrs), (int) date('Y') - 9), max(max($yrs), (int) date('Y') - 1)) : range((int) date('Y') - 9, (int) date('Y') - 1); ?>
    <div class="yrs" aria-label="Years on the map"><b>Years on the map:</b> <?php foreach ($span as $y): $on = in_array($y, $yrs, true); ?><span class="yr<?= $on ? ' on' : '' ?>" title="<?= $y ?>: <?= $on ? 'on the map' : 'not uploaded' ?>"><?= $on ? '&#10003; ' : '' ?><?= $y ?></span><?php endforeach; ?><?php if (!$yrs): ?> <span class="muted small">none yet</span><?php endif; ?></div>
  <?php endif; ?>
  <?php if (!empty($S['range'])): $rg = $cur['range'] ?? []; ?>
    <?php $rw = $S['rangeWords'] ?? ['Notices', 'reported', 'notices']; ?>
    <div class="yrs"><b><?= h($rw[0]) ?> on the map:</b> <?= $rg ? h($rw[1]) . ' ' . h(date('n/j/Y', strtotime($rg[0]))) . ' to ' . h(date('n/j/Y', strtotime($rg[1]))) . ' · ' . number_format(count($cur['all'] ?? [])) . ' Chicago ' . h($rw[2]) . ', ' . number_format(count($cur['sites'] ?? [])) . ' joined to places' : '<span class="muted small">none yet</span>' ?></div>
  <?php endif; ?>
  <?php if ($k === 'lm20' && !empty($cur['review'])): ?>
    <details class="sr-types"><summary><b>Filings not on the map</b> (<?= count($cur['review']) ?>): Chicago employers whose filing couldn't be joined to a place</summary>
      <p class="muted small">Look these up and, where the employer is on the map, check its name and address there; a place added or renamed is picked up at the next download.</p>
      <ul class="small"><?php foreach (array_slice($cur['review'], 0, 200) as $r): ?><li><b><?= h($r['employer'] ?? '?') ?></b><?= !empty($r['address']) ? ', ' . h($r['address']) : '' ?> · <?= h($r['received'] ? date('n/j/Y', strtotime($r['received'])) : '') ?> · consultant <?= h($r['consultant'] ?? '?') ?> · <span class="muted"><?= h($r['why'] ?? '') ?></span><?= !empty($r['url']) ? ' · <a href="' . h($r['url']) . '" target="_blank" rel="noopener">filing ↗</a>' : '' ?></li><?php endforeach; ?></ul>
    </details>
  <?php endif; ?>
  <?php if (!empty($S['types'])): $TY = portal_sr311_types(); $PK = portal_sr311_pick() ?? []; $onMap = $cur['types'] ?? []; $BY = $cur['byType'] ?? []; ?>
    <details class="sr-types"<?= !$TY || !$PK || !$onMap || in_array($action, ['sr_count', 'sr_pick'], true) ? ' open' : '' ?>>
      <summary><b>Request types</b> <?= $TY ? '(' . count($PK) . ' of ' . count($TY['types']) . ' chosen; counted ' . h($TY['counted']) . ')' : '(not counted yet)' ?></summary>
      <?php if ($TY): ?>
      <p class="muted small">Requests of each type in the 23 community areas since <?= h(date('n/j/Y', strtotime($TY['since']))) ?>, duplicates left out, by the department that handles them. <?= $onMap ? 'For the types on the map now, the last download\'s count of those joined to places is shown too.' : 'How many of them are at addresses with a place on the map shows in the summary after you download.' ?> Ticked first: types that look like complaints about a business, a building or a work site (a suggestion only).</p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="sr_pick">
        <div class="sr-list">
        <?php $byDept = []; foreach ($TY['types'] as [$t, $d, $nn]) $byDept[$d ?: 'Other'][] = [$t, $nn]; ksort($byDept);
        foreach ($byDept as $d => $ts): ?><fieldset><legend><?= h($d) ?></legend><?php foreach ($ts as [$t, $nn]): ?>
          <label><input type="checkbox" name="types[]" value="<?= h($t) ?>"<?= in_array($t, $PK, true) ? ' checked' : '' ?>> <?= h($t) ?> <span class="muted">(<?= number_format($nn) ?><?= isset($BY[$t]) ? '; ' . number_format($BY[$t][1]) . ' joined' : '' ?>)</span></label>
        <?php endforeach; ?></fieldset><?php endforeach; ?>
        </div>
        <div class="row"><button class="btn primary">Save the choice</button></div>
      </form>
      <?php endif; ?>
      <form method="post" class="row" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Counting…'"><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="sr_count"><button class="btn"><?= $TY ? 'Count the request types again' : 'Count request types' ?></button> <span class="muted small">Takes a few seconds. Your choice is kept.</span></form>
    </details>
  <?php endif; ?>
  <?php if ($run = run_running($k)): ?>
    <p class="ok"><b><?= $up ? 'Reading the file' : 'Downloading from ' . h($from) ?>&hellip;</b> started <?= h(date('g:i a', (int) $run['started'])) ?> by <?= h($run['by'] ?? '') ?><?= !empty($run['msg']) ? ' (' . h($run['msg']) . ')' : '' ?>. It can take a few minutes; this page checks every 15 seconds and shows the summary when it is done. You can leave the page.</p>
  <?php elseif ($staged): ?>
    <div class="preview">
      <p><b><?= $up ? 'Uploaded' : 'Downloaded' ?> <?= h($staged['when']) ?></b> by <?= h($staged['by']) ?>, not yet on the map:</p>
      <ul><?php foreach ($staged['lines'] as $l) echo '<li>' . h($l) . '</li>'; ?></ul>
      <?php if (!empty($staged['log'])): ?><details><summary class="muted">Details</summary><ul class="muted small"><?php foreach ($staged['log'] as $l) echo '<li>' . h($l) . '</li>'; ?></ul></details><?php endif; ?>
      <form method="post" class="row inline" data-confirm="Put this update of <?= h($S['title']) ?> on the map now?"><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="accept"><button class="btn primary">Accept and put on the map</button></form>
      <form method="post" class="row inline"><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="discard"><button class="btn">Discard</button></form>
    </div>
  <?php elseif ($up): ?>
    <form method="post" class="row" enctype="multipart/form-data"<?= !empty($S['pdfHead']) ? ' data-pdf-csv data-pdf-head="' . h($S['pdfHead']) . '"' : '' ?><?= !empty($S['wwwPdf']) ? ' data-www-pdf' : '' ?> onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Starting…'">
      <?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="download">
      <input type="file" name="<?= !empty($S['multi']) ? 'file[]' : 'file' ?>"<?= !empty($S['multi']) ? ' multiple' : '' ?> accept="<?= !empty($S['accept']) ? h($S['accept']) : ($k === 'warn' ? '.xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv' : (in_array($k, ['pol', 'fedc', 'delinq', 'tri'], true) ? '.csv,.txt,.tsv,.zip,.gz,text/csv,text/plain' : '.csv,text/csv')) ?>" required aria-label="<?= h($S['title']) ?> file<?= !empty($S['multi']) ? 's' : '' ?>">
      <button class="btn primary">Upload and preview</button><?php if (!empty($S['multi'])): ?> <span class="muted small">You can choose several files at once.</span><?php endif; ?>
      <span class="muted small">The server accepts files up to <?= h(ini_get('upload_max_filesize')) ?>.</span>
    </form>
    <?php if (!empty($S['pdfHead'])): ?><script src="../assets/pdf_to_csv.js?v=20261227n"></script><?php endif; ?>
    <?php if (!empty($S['wwwPdf'])): ?><script src="../assets/www_pdf.js?v=20270101k"></script><?php endif; ?>
    <?php if (!empty($S['years']) && !empty($yrs)): ?>
      <form method="post" class="row inline yrs-rm" data-confirm="Take this year off the map? The file before is kept in data/backup/portal/."><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="remove_year">
        <label class="muted small">Take a year off the map: <select name="year"><?php foreach (array_reverse($yrs) as $y) echo '<option>' . $y . '</option>'; ?></select></label> <button class="btn">Take off</button></form>
    <?php endif; ?>
    <?php if (!empty($S['removable']) && is_file(DATA_DIR . rtrim($S['files'][0], '/'))): ?>
      <form method="post" class="row" data-confirm="Take <?= h($S['title']) ?> off the map? Its files are kept in data/backup/portal/."><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="remove"><button class="btn">Take off the map</button> <span class="muted small">Removes what is on the map now, for instance a file uploaded on the wrong card.</span></form>
    <?php endif; ?>
  <?php else: ?>
    <?php if (!empty($S['browserRead'])): ?>
      <form method="post" class="vx-form" enctype="multipart/form-data" data-pdf-rows data-list="<?= h($S['readList'] ?? 'sources.php?ihrc_list=1') ?>" data-pdf="<?= h($S['readPdf'] ?? 'sources.php?ihrc_pdf=') ?>"<?= !empty($S['readMode']) ? ' data-pdf-mode="' . h($S['readMode']) . '"' : '' ?>><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="fy_rows">
        <input type="file" name="rows" hidden>
        <p class="small"><?= h($S['readNote'] ?? 'Your browser does this part: the server lists the decisions whose respondent is a place on the map, your browser reads each one (a few hundred PDFs, several minutes; keep this page open), and the server reads the outcomes from their text.') ?></p>
        <div class="row"><button type="submit" class="btn primary"><?= h($S['readButton'] ?? 'Read the decisions and preview') ?></button></div>
        <p class="muted small pdf-status" role="status" aria-live="polite"></p>
      </form>
      <script src="../assets/pdf_rows.js?v=20261228b"></script>
    <?php elseif (!empty($S['fyPick'])): $fyNow = (int) date('Y') + ((int) date('n') >= 10 ? 1 : 0); ?>
      <form method="post" class="vx-form" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="fy_rows">
        <ol class="small vx-steps">
          <li>On <a href="<?= h($S['link']) ?>" target="_blank" rel="noopener">OFLC's Performance Data page</a>, download the fiscal year's files (.xlsx): the <b>LCA disclosure data</b> (one for each quarter) and <b>LCA worksites</b>; the <b>H-2B disclosure data</b> and its <b>Appendix C</b> and <b>Appendix D</b>; the <b>PERM disclosure data</b>; and the <b>prevailing wage (PW) disclosure data</b>. Any of them can be left out, and a later upload of a kind replaces only that kind for the year.</li>
          <li>Choose them all here. Your browser reads them on your computer (a few minutes for a whole year; keep this page open) and sends the server only the rows for Chicago.</li>
        </ol>
        <div class="row"><label>Fiscal year <select name="fy"><?php for ($y = $fyNow; $y >= 2015; $y--) echo '<option value="' . $y . '"' . ($y === $fyNow - 1 ? ' selected' : '') . '>FY' . $y . ' (Oct ' . ($y - 1) . '–Sep ' . $y . ')</option>'; ?></select></label>
          <input type="file" name="file[]" multiple accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" aria-label="The fiscal year's OFLC files">
          <button type="submit" class="btn primary">Read the files and preview</button></div>
        <p class="muted small vx-status" role="status" aria-live="polite"></p>
      </form>
      <script src="../assets/visa_extract.js?v=20261225a"></script>
    <?php else: ?>
    <form method="post" class="row" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Starting the download…'">
      <?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="download">
      <button class="btn primary"<?= !empty($S['types']) && !portal_sr311_pick() ? ' disabled title="Count the request types and choose some first"' : '' ?>>Download from <?= $from ?></button>
    </form>
    <?php if (!empty($S['orUpload'])): ?>
    <form method="post" class="row" enctype="multipart/form-data" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Starting…'">
      <?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="download">
      <span class="muted small">If the download fails, download the file from <a href="<?= h($S['link']) ?>" target="_blank" rel="noopener"><?= h($S['linkText']) ?></a> and upload it:</span>
      <input type="file" name="file" accept=".csv,text/csv"> <button class="btn">Upload and preview</button>
    </form>
    <?php endif; ?>
    <?php endif; ?>
    <?php if (!empty($S['years']) && !empty($yrs)): ?>
      <form method="post" class="row inline yrs-rm" data-confirm="Take this year off the map? The file before is kept in data/backup/portal/."><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($k) ?>"><input type="hidden" name="action" value="remove_year">
        <label class="muted small">Take a year off the map: <select name="year"><?php foreach (array_reverse($yrs) as $y) echo '<option>' . $y . '</option>'; ?></select></label> <button class="btn">Take off</button></form>
    <?php endif; ?>
  <?php endif; ?>
</section>
<?php endforeach; endforeach;
page_foot();
