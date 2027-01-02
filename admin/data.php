<?php
/* Greater Lawndale Healthy Work Map - the map's data, as each person may see it.
 *   data.php?f=businesses     businesses with a City license (data/businesses.json)
 *   data.php?f=axle           Data Axle listings and details (data/axle.json)
 *   data.php?f=mergent        Mergent (D&B) details (data/mergent.json)
 *   data.php?f=mergent_added  establishments added from the Mergent review (data/mergent_added.json)
 *   data.php?f=verified       what the team has verified from public sources (data/verified.json)
 *   data.php?f=food           City food inspections, with the establishments added in the Food inspection review
 *   data.php?f=contacts | overrides | inactive   contact details, the team's corrections, closed and merged records
 *   data.php?f=news           news stories about the places on the map (admin/private/news.json; see newslib.php)
 *   data.php?f=stamp          a fingerprint of this person's data, for the copy the map keeps in the browser
 *   data.php?f=bundle&n=...   several of these in one reply
 *   data.php?f=countyawards   Cook County awarded contracts the team confirmed for places on the map (see countyawardslib.php)
 *
 * Who sees what:
 *   - Visitors (and signed-in people without access to the licensed data) get public information only: the City's
 *     license data without peddlers, the team's own coding and corrections, web-researched contacts, and what has been
 *     verified. Nothing from Data Axle or Mergent, and no Data Axle or Mergent record IDs.
 *   - Signed-in people see peddlers.
 *   - People given access to the licensed data (People page) who accepted its notice get everything.
 * The files themselves are blocked from direct download (data/.htaccess), so this is the only way the map gets them.
 */
define('GL_ADMIN', 1);
// a PHP warning or notice printed into the reply would break the map's data, so none are shown (they still go to the error log)
ini_set('display_errors', '0');
ob_start();
require __DIR__ . '/lib.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/verifylib.php';

const DATA_FILES = ['businesses' => 'businesses.json', 'axle' => 'axle.json', 'mergent' => 'mergent.json', 'mergent_added' => 'mergent_added.json',
  'verified' => 'verified.json', 'contacts' => 'contacts.json', 'overrides' => 'overrides.json', 'inactive' => 'inactive.json', 'nlrb' => 'nlrb.json', 'fmcsa' => 'fmcsa.json', 'ideswww' => 'ideswww.json', 'census' => 'census_pop.json', 'contracts' => 'contracts.json', 'env' => 'env.json', 'owners' => 'owners.json', 'sbif' => 'sbif.json', 'tif' => 'tif.json', 'food' => 'food.json', 'nof' => 'nof.json', 'tifworks' => 'tifworks.json', 'osha' => 'osha.json', 'ita' => 'ita.json', 'bldg' => 'bldg.json', 'lobby' => 'lobby.json', 'pol' => 'pol.json', 'slobby' => 'slobby.json', 'fedc' => 'fedc.json', 'asb' => 'asb.json', 'cert' => 'cert.json', 'taxex' => 'taxex.json', 'pay' => 'payments.json', 'parcels' => 'parcels.json', 'delinq' => 'delinq.json', 'permits' => 'permits.json', 'echo' => 'echo.json', 'ppp' => 'ppp.json', 'usasp' => 'usasp.json', 'tri' => 'tri.json', 'warn' => 'warn.json', 'sr311' => 'sr311.json', 'sir' => 'sir.json', 'lm20' => 'lm20.json', 'visa' => 'visa.json', 'idfpr' => 'idfpr.json', 'idfpr_zip' => 'idfpr_zip.json', 'whd' => 'whd.json', 'cdg' => 'cdg.json', 'cookcounty' => 'cookcounty.json', 'pta' => 'pta.json', 'cityland' => 'cityland.json', 'cityland_parcels' => 'cityland_parcels.json', 'citysvc' => 'citysvc.json', 'stgrants' => 'stgrants.json', 'stcontracts' => 'stcontracts.json', 'dtla' => 'dtla.json', 'idoldebar' => 'idoldebar.json', 'idolpea' => 'idolpea.json', 'idphnh' => 'idphnh.json', 'dceoca' => 'dceoca.json', 'edge' => 'edge.json', 'ihrc' => 'ihrc.json', 'iwcc' => 'iwcc.json', 'irs' => 'irs.json'];
const LICENSED_FILES = ['axle', 'mergent', 'mergent_added'];
// send only the data: throw away anything PHP printed before it. Large replies go compressed when the browser accepts it
// (the businesses file for the whole map area is tens of megabytes as plain JSON).
// one reply for several data files (data.php?f=bundle&n=a,b,c): each file's reply is collected instead of sent
final class DataReply extends Exception { public $body; public function __construct($b) { parent::__construct('reply'); $this->body = $b; } }
$IN_BUNDLE = false;
/* Text the map shows only in a popup comes only when a popup shows it: the descriptions of Small Business Improvement Fund
   grants and TIF projects, and the names and parties of the committees in the political contributions (and the other names
   an organization gave under). The files go out without them ("texts": 1), and data.php?f=texts&n=sbif (tif, pol) sends
   them from the same file as this person gets it: {key: [description of each project, in order]}, or for pol {key:
   {n: [committee names], p: [parties], a: [other names]}}. */
const TEXT_SPLIT = ['sbif' => 'grants', 'tif' => 'projects', 'pol' => 'sites', 'fedc' => 'sites'];
$TEXT_F = ''; $TEXT_ONLY = false;
function text_split($s, $list, $only) {
  $d = json_decode($s, true);
  if (!is_array($d) || !isset($d[$list]) || !is_array($d[$list])) return $only ? '{}' : $s;
  $texts = [];
  if ($list === 'sites') {   // political contributions: rc = [[committee id, name, type, party, total, count, first, last], ...]
    foreach ($d[$list] as &$g) {
      $t = ['n' => [], 'p' => [], 'a' => $g['also'] ?? []];
      foreach (($g['rc'] ?? []) as $i => $c) { $t['n'][] = $c[1] ?? ''; $t['p'][] = $c[3] ?? ''; $g['rc'][$i][1] = null; $g['rc'][$i][3] = null; }
      unset($g['also']);
      if (isset($g['key'])) $texts[$g['key']] = $t;
    }
    unset($g);
    if ($only) return json_encode($texts ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $d['texts'] = 1;
    return json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  }
  foreach ($d[$list] as &$g) {
    $t = [];
    foreach (($g['projects'] ?? []) as $i => $pr) { $t[] = isset($pr['desc']) && $pr['desc'] !== '' ? $pr['desc'] : null; unset($g['projects'][$i]['desc']); }
    if (array_filter($t, fn($x) => $x !== null) && isset($g['key'])) $texts[$g['key']] = $t;
  }
  unset($g);
  if ($only) return json_encode($texts ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $d['texts'] = 1;
  return json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
/* Each file the map keeps in the browser goes with a fingerprint of what was sent ("__h"); when the map asks again with the
   fingerprint it has (&h= for one file, &h=name:fingerprint,... for a bundle) and nothing changed, only {"__same": 1} is
   sent, and the map uses its own copy. */
$KNOWN_H = null;
function reply_hash($s) { return substr(md5($s), 0, 16); }
function with_hash($s, $h) { return ($s !== '' && $s[0] === '{' && $s !== '{}') ? '{"__h":' . json_encode($h) . ',' . substr($s, 1) : $s; }
function send_json($s) {
  if ($GLOBALS['TEXT_F'] !== '' && isset(TEXT_SPLIT[$GLOBALS['TEXT_F']]) && $s !== 'null') $s = text_split($s, TEXT_SPLIT[$GLOBALS['TEXT_F']], $GLOBALS['TEXT_ONLY']);
  if ($GLOBALS['IN_BUNDLE']) throw new DataReply($s);
  if ($GLOBALS['KNOWN_H'] !== null) { $h = reply_hash($s); $s = $GLOBALS['KNOWN_H'] === $h ? '{"__same":1,"__h":' . json_encode($h) . '}' : with_hash($s, $h); $GLOBALS['KNOWN_H'] = null; }
  while (ob_get_level()) ob_end_clean();
  if (strlen($s) > 50000 && function_exists('gzencode') && !ini_get('zlib.output_compression') && stripos($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') !== false && !headers_sent()) {
    $z = gzencode($s, 4);
    if ($z !== false) { header('Content-Encoding: gzip'); header('Vary: Cookie, Accept-Encoding'); header('Content-Length: ' . strlen($z)); echo $z; exit; }
  }
  echo $s; exit;
}
/* The businesses list as columns: the field names once, then one array of values per business ("" sent as null, and
   the LOCATION column, which repeats the latitude and longitude, left out). About half the size of the plain list.
   The map asks for it with &c=1 (see loadData in assets/common.js). */
function to_columns($json) {
  $rows = json_decode($json, true);
  if (!is_array($rows) || !$rows || !isset($rows[0])) return $json;
  $cols = [];
  foreach ($rows as $r) foreach ($r as $k => $v) $cols[$k] = 1;
  unset($cols['LOCATION']);
  $cols = array_keys($cols);
  $out = [];
  foreach ($rows as $r) { $a = []; foreach ($cols as $c) { $v = $r[$c] ?? ''; $a[] = $v === '' ? null : $v; } $out[] = $a; }
  return json_encode(['cols' => $cols, 'rows' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
// a file sent as columns, kept in admin/private/public/ until the file changes
function send_columns($path, $tag) {
  $dir = PRIVATE_DIR . 'public/'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $c = $dir . $tag . '-cols.json';
  if (is_file($c) && filesize($c) && filemtime($c) >= filemtime($path) && filemtime($c) >= filemtime(__FILE__)) send_file($c);
  $json = to_columns((string) @file_get_contents($path));
  if (@file_put_contents($c . '.tmp', $json) !== false) @rename($c . '.tmp', $c);
  send_json($json);
}
$cols = $_GET['c'] ?? '';
/* The license details the map fetches only when they are shown (see DETAIL_SHARDS in assets/common.js): with c=2 the
   businesses list leaves these fields out, and data.php?f=bizdetail&s=N sends them for the establishments in group N. */
const DETAIL_FIELDS = ['APPLICATION CREATED DATE', 'APPLICATION REQUIREMENTS COMPLETE', 'APPLICATION TYPE', 'BUSINESS ACTIVITY ID', 'CONDITIONAL APPROVAL',
  'DATE ISSUED', 'ID', 'LICENSE APPROVED FOR ISSUANCE', 'LICENSE NUMBER', 'LICENSE STATUS', 'LICENSE STATUS CHANGE DATE', 'LICENSE TERM START DATE',
  'LICENSE TERM EXPIRATION DATE', 'PAYMENT DATE', 'PRIMARY LICENSE ID', 'WARD PRECINCT', 'PRECINCT', 'POLICE DISTRICT', 'SSA',
  'all_account_numbers', 'all_license_ids', 'all_license_numbers', 'all_naics_codes', 'site_count', 'REVIEW NOTE'];
const DETAIL_SHARDS = 128;
function detail_shard($id) { $h = 0; for ($i = 0, $n = strlen($id); $i < $n; $i++) $h = ($h * 31 + ord($id[$i])) % 1000003; return $h % DETAIL_SHARDS; }
/* c=3, the list the map uses: as c=2, made smaller. Columns another column decides (the NAICS title, 2-digit code and
   sector by the NAICS code; the community area's name by its number; the primary license's description by its code; the
   descriptions and number of licenses by the list of license codes; the city and state, nearly always Chicago, IL) are
   sent once per value of the column that decides them ("d": {column: [deciding column or "", {value: its value}]}), with
   the businesses that differ in "x" ({row: {column: value}}); a few columns with few values are sent as numbers into a
   list ("e": {column: [values]}); latitude and longitude are cut to 7 decimals (about 1 cm). fromColumns in
   assets/common.js puts the businesses back together. */
const LITE_DERIVED = ['NAICS TITLE' => 'NAICS CODE', 'NAICS 2-DIGIT' => 'NAICS CODE', 'NAICS SECTOR' => 'NAICS CODE', 'COMMUNITY AREA NAME' => 'COMMUNITY AREA',
  'PRIMARY LICENSE DESCRIPTION' => 'PRIMARY LICENSE CODE', 'multiple_license_descriptions' => 'multiple_licenses', 'license_count' => 'multiple_licenses', 'CITY' => '', 'STATE' => ''];
const LITE_ENUM = ['NAICS SOURCE', 'NEIGHBORHOOD'];
function lite_compact($json) {
  $x = json_decode($json, true);
  if (!is_array($x) || !isset($x['cols'], $x['rows'])) return $json;
  $ci = array_flip($x['cols']); $rows = $x['rows'];
  $kv = fn($v) => $v === null ? '' : (string) $v;
  $d = []; $ex = []; $drop = [];
  foreach (LITE_DERIVED as $col => $key) {
    if (!isset($ci[$col]) || ($key !== '' && !isset($ci[$key]))) continue;
    $i = $ci[$col]; $k = $key === '' ? null : $ci[$key];
    $n = [];   // value of the deciding column => [this column's value (as JSON) => count]
    foreach ($rows as $r) { $kk = $k === null ? '' : $kv($r[$k]); $vv = json_encode($r[$i]); $n[$kk][$vv] = ($n[$kk][$vv] ?? 0) + 1; }
    $map = []; foreach ($n as $kk => $vals) { arsort($vals); $map[(string) $kk] = json_decode((string) array_key_first($vals), true); }
    foreach ($rows as $ri => $r) { $kk = $k === null ? '' : $kv($r[$k]); if (json_encode($r[$i]) !== json_encode($map[$kk])) $ex[$ri][$col] = $r[$i]; }
    $d[$col] = [$key, $map ?: new stdClass()]; $drop[$i] = true;
  }
  $e = [];
  foreach (LITE_ENUM as $col) {
    if (!isset($ci[$col])) continue;
    $i = $ci[$col]; $vals = [];
    foreach ($rows as &$r) { $v = $r[$i]; $key = json_encode($v); if (!isset($vals[$key])) $vals[$key] = count($vals); $r[$i] = $vals[$key]; }
    unset($r);
    $e[$col] = array_map(fn($k) => json_decode($k, true), array_keys($vals));
  }
  foreach (['LATITUDE', 'LONGITUDE'] as $col) if (isset($ci[$col])) { $i = $ci[$col];
    foreach ($rows as &$r) if (is_numeric($r[$i]) && strpos((string) $r[$i], '.') !== false && strlen(substr(strrchr((string) $r[$i], '.'), 1)) > 7) $r[$i] = rtrim(rtrim(number_format((float) $r[$i], 7, '.', ''), '0'), '.');
    unset($r); }
  $keep = array_values(array_filter(array_keys($x['cols']), fn($i) => !isset($drop[$i])));
  $out = ['cols' => array_map(fn($i) => $x['cols'][$i], $keep), 'rows' => array_map(fn($r) => array_map(fn($i) => $r[$i], $keep), $rows),
    'd' => $d ?: new stdClass(), 'x' => $ex ?: new stdClass(), 'e' => $e ?: new stdClass()];
  return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
// the businesses list as columns without the license details, kept until the file changes
const LITE_FORMAT = 2;   // raise when the businesses list sent to the map changes (2: NEW LICENSE DATE)
function send_lite($path, $tag, $compact = false) {
  $dir = PRIVATE_DIR . 'public/'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
  // (LITE_FORMAT in the name: a copy made by an older data.php is never sent once what the list holds changes, even when
  //  the uploaded data.php keeps an older date than the copy)
  $c = $dir . $tag . ($compact ? '-lite3' : '-lite') . '-f' . LITE_FORMAT . '.json';
  if (is_file($c) && filesize($c) && filemtime($c) >= filemtime($path) && filemtime($c) >= filemtime(__FILE__)) send_file($c);
  $rows = json_decode((string) @file_get_contents($path), true) ?: [];
  $drop = array_flip(DETAIL_FIELDS);
  // (kept from the details: the start of a new license here, not a renewal: a new license (ISSUE) or one that moved
  //  here from another address (C_LOC), as YYYY-MM-DD; the map's Data table counts those of the past 24 months as Recent)
  foreach ($rows as &$b) {
    $new = '';
    if (in_array(strtoupper(trim($b['APPLICATION TYPE'] ?? '')), ['ISSUE', 'C_LOC'], true)) {
      $day = fn($v) => us_to_ts((string) $v) ?: (preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $v) ? strtotime(substr((string) $v, 0, 10)) : 0);   // (5/16/2026 or 2026-05-16)
      $t = $day($b['LICENSE TERM START DATE'] ?? '') ?: $day($b['DATE ISSUED'] ?? '');
      if ($t) $new = date('Y-m-d', $t);
    }
    $b = array_diff_key($b, $drop); $b['NEW LICENSE DATE'] = $new;
  }
  unset($b);
  $json = to_columns(json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  if ($compact) $json = lite_compact($json);
  if (@file_put_contents($c . '.tmp', $json) !== false) @rename($c . '.tmp', $c);
  send_json($json);
}
// one group of license details: { "account-site": { field: value } }, all the groups written at once when the file changes
function send_detail($path, $tag, $s, $keep = null) {
  $dir = PRIVATE_DIR . 'public/' . $tag . '-detail/'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $c = $dir . $s . '.json';
  if (is_file($c) && filemtime($c) >= filemtime($path) && filemtime($c) >= filemtime(__FILE__)) send_file($c);
  $groups = array_fill(0, DETAIL_SHARDS, []);
  $want = array_flip(DETAIL_FIELDS);
  foreach ((json_decode((string) @file_get_contents($path), true) ?: []) as $b) {
    if ($keep && !$keep($b)) continue;
    $id = ($b['ACCOUNT NUMBER'] ?? '') . '-' . ($b['SITE NUMBER'] ?? '');
    $d = array_filter(array_intersect_key($b, $want), fn($v) => $v !== '' && $v !== null);
    if ($d) $groups[detail_shard($id)][$id] = $d;
  }
  foreach ($groups as $i => $g) { $j = json_encode($g ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); if (@file_put_contents($dir . $i . '.json.tmp', $j) !== false) @rename($dir . $i . '.json.tmp', $dir . $i . '.json'); }
  send_json(json_encode($groups[$s] ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
/* owners and officers (data/owners.json covers every City license account): only the accounts of businesses on the map,
   without peddlers for visitors. The map loads them only when a popup shows them: data.php?f=owners sends just the file's
   source and date and the number of groups, and data.php?f=ownersdetail&s=N the accounts in group N (by account number,
   see OWNER_SHARDS in assets/common.js). Kept in admin/private/public/ until owners.json or businesses.json changes. */
const OWNER_SHARDS = 64;
function owners_build($withPeddlers) {
  $dir = PRIVATE_DIR . 'public/' . ($withPeddlers ? 'all' : 'public') . '-owners/';
  $head = $dir . 'head.json';
  $t = max(@filemtime(DATA_DIR . 'owners.json'), @filemtime(DATA_DIR . 'businesses.json'), filemtime(__FILE__));
  if (is_file($head) && filesize($head) && filemtime($head) >= $t) return $dir;
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $data = json_decode((string) @file_get_contents(DATA_DIR . 'owners.json'), true) ?: [];
  $keep = [];
  foreach (read_json('businesses.json', []) as $b) if ($withPeddlers || !is_peddler($b)) foreach (split_list($b['all_account_numbers'] ?: $b['ACCOUNT NUMBER']) as $a) $keep[$a] = 1;
  $groups = array_fill(0, OWNER_SHARDS, []);
  foreach (array_intersect_key($data['accounts'] ?? [], $keep) as $a => $x) $groups[detail_shard((string) $a) % OWNER_SHARDS][$a] = $x;
  foreach ($groups as $i => $g) { $j = json_encode($g ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); if (@file_put_contents($dir . $i . '.json.tmp', $j) !== false) @rename($dir . $i . '.json.tmp', $dir . $i . '.json'); }
  unset($data['accounts']); $data['shards'] = OWNER_SHARDS;
  $j = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  if (@file_put_contents($head . '.tmp', $j) !== false) @rename($head . '.tmp', $head);
  return $dir;
}
function send_owners($withPeddlers) { send_file(owners_build($withPeddlers) . 'head.json'); }
function send_file($p) { send_json((string) @file_get_contents($p)); }

/* Large public map layers that are the same for everyone, sent compressed (the server may not compress .geojson files
   itself) and cacheable by the browser for a day; the map asks for them with a version, so a new file is fetched fresh. */
const PUBLIC_LAYERS = ['zoning_city' => 'zoning_city.geojson'];
$f = $_GET['f'] ?? '';
/* data.php?f=stamp: a short fingerprint of everything the map's data depends on for this person (who they are, and when
   each data file and each of the team's files last changed). The map keeps its finished data in the browser and uses it
   again while the fingerprint is the same (see loadData in assets/common.js), so a return visit doesn't download and
   match everything again. 'u' tells the browser when someone else signed in, so it drops what it kept for the last person. */
const STAMP_SKIP = ['staging.json', 'staging_status.json', 'portal_points.json', 'portal_rules.json', 'portal_grid.json', 'contacts_sources.json', 'contacts_pending.json',
  'naics_import_report.json', 'naics2022_report.json', 'merge_dismissed.json'];
if ($f === 'stamp') {
  $me = current_user();
  $who = $me ? implode('|', [$me['email'] ?? '', role_of($me['role'] ?? ''), can_see_licensed($me) ? 'L' : '', has_licensed($me) ? 'T' : '']) : 'visitor';
  $parts = [$who];
  foreach ([DATA_DIR, DATA_DIR . 'cookcounty_awards/', PRIVATE_DIR] as $d) foreach ((array) @scandir($d) as $n) {
    if ($n === '' || $n[0] === '.' || $n === 'users.json' || substr($n, -5) !== '.json') continue;
    if ($d === PRIVATE_DIR && in_array($n, STAMP_SKIP, true)) continue;   // the team's working files, which no map data comes from
    $parts[] = $n . ':' . @filemtime($d . $n) . ':' . @filesize($d . $n);
  }
  foreach ((array) glob(__DIR__ . '/*.php') as $p) $parts[] = basename($p) . ':' . @filemtime($p);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: private, no-store, max-age=0'); header('X-LiteSpeed-Cache-Control: no-cache'); header('Pragma: no-cache'); header('Vary: Cookie');
  send_json(json_encode(['s' => substr(sha1(implode("\n", $parts)), 0, 24), 'u' => substr(sha1($who), 0, 12)]));
}
/* data.php?f=bundle&n=contacts,overrides,...: the map's data files in one reply, {name: data, ...}, each exactly as
   data.php?f=name would send it to this person. One request instead of twenty: the server answers each request in turn,
   so many small requests at once kept the map waiting. A file that fails is left out, and the map asks for it on its own. */
if ($f === 'bundle') {
  $names = array_values(array_unique(array_filter(explode(',', (string) ($_GET['n'] ?? '')), fn($n) => $n === 'news' || $n === 'countyawards' || (isset(DATA_FILES[$n]) && $n !== 'businesses'))));
  $known = []; foreach (explode(',', (string) ($_GET['h'] ?? '')) as $kh) { $kh = explode(':', $kh, 2); if (count($kh) === 2) $known[$kh[0]] = $kh[1]; }
  $hashes = [];
  while (ob_get_level()) ob_end_clean();
  // written out file by file (compressed as it goes when the browser accepts it), so the server never holds the whole reply
  $z = function_exists('deflate_init') && !ini_get('zlib.output_compression') && stripos($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') !== false ? deflate_init(ZLIB_ENCODING_GZIP, ['level' => 4]) : null;
  $out = function ($s, $end = false) use ($z) { echo $z ? deflate_add($z, $s, $end ? ZLIB_FINISH : ZLIB_NO_FLUSH) : $s; };
  $first = true; $started = false;
  // each file sets its own headers, which can't change once the reply has begun: that is expected here, not worth a log line
  set_error_handler(fn($no, $msg) => (bool) preg_match('/headers already sent|Cannot modify header|Cannot set response code/i', $msg), E_WARNING);
  foreach ($names as $n) {
    $IN_BUNDLE = true; $j = null;
    $TEXT_F = $n;
    try { data_dispatch($n, ''); } catch (DataReply $r) { $j = (string) $r->body; } catch (Throwable $e) { error_log("data bundle $n: " . $e->getMessage()); }
    $IN_BUNDLE = false; $TEXT_F = '';
    if ($j === null) continue;              // left out: the map asks for it on its own
    if (trim($j) === '') $j = 'null';
    if (!$started) {
      $started = true;
      header('Content-Type: application/json; charset=utf-8');
      header('Cache-Control: private, no-store, max-age=0'); header('X-LiteSpeed-Cache-Control: no-cache'); header('Pragma: no-cache');
      header('X-Content-Type-Options: nosniff'); header_remove('Content-Length');
      if ($z) { header('Content-Encoding: gzip'); header('Vary: Cookie, Accept-Encoding'); } else header('Vary: Cookie');
      $out('{');
    }
    $hashes[$n] = $h = reply_hash($j);
    if (($known[$n] ?? '') === $h) $j = '{"__same":1}';
    $out(($first ? '' : ',') . json_encode($n) . ':' . $j); $first = false; unset($j);
  }
  if ($started) $out(',"__h":' . json_encode($hashes ?: new stdClass()));
  if (!$started) { http_response_code(200); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: private, no-store, max-age=0'); header('Vary: Cookie'); echo '{}'; exit; }
  $out('}', true);
  exit;
}
if ($f === 'texts') {
  $n = (string) ($_GET['n'] ?? '');
  if (!isset(TEXT_SPLIT[$n])) { http_response_code(400); header('Content-Type: application/json; charset=utf-8'); echo '{"error":"Unknown file."}'; exit; }
  $TEXT_F = $n; $TEXT_ONLY = true;
  data_dispatch($n, '');
}
// the Methods page's table of data sources: when each map file was last updated (and the latest record it has), read from the
// start of each file (no file is read whole)
// a ZIP code's individual professional licensees (Illinois IDFPR), for signed-in team members only (data/idfpr_people/ is
// blocked from download)
if ($f === 'idfpr_people') {
  header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: private, no-store');
  if (!current_user()) { http_response_code(403); echo '{"error":"Sign in to see the list."}'; exit; }
  $zip = preg_replace('/\D/', '', (string) ($_GET['zip'] ?? '')); $p = DATA_DIR . 'idfpr_people/' . $zip . '.json';
  if (strlen($zip) !== 5 || !is_file($p)) { http_response_code(404); echo '{"error":"No list for that ZIP code."}'; exit; }
  while (ob_get_level()) ob_end_clean(); readfile($p); exit;
}
if ($f === 'sourcedates') {
  $files = ['fmcsa' => 'fmcsa.json', 'ideswww' => 'ideswww.json', 'census' => 'census_pop.json', 'contracts' => 'contracts.json', 'pay' => 'payments.json', 'parcels' => 'parcels.json', 'delinq' => 'delinq.json', 'permits' => 'permits.json', 'echo' => 'echo.json', 'ppp' => 'ppp.json', 'usasp' => 'usasp.json', 'tri' => 'tri.json', 'warn' => 'warn.json', 'sr311' => 'sr311.json', 'sir' => 'sir.json', 'lm20' => 'lm20.json', 'visa' => 'visa.json', 'idfpr' => 'idfpr.json', 'idfpr_zip' => 'idfpr_zip.json', 'stgrants' => 'stgrants.json', 'stcontracts' => 'stcontracts.json', 'dtla' => 'dtla.json', 'idoldebar' => 'idoldebar.json', 'idolpea' => 'idolpea.json', 'idphnh' => 'idphnh.json', 'dceoca' => 'dceoca.json', 'edge' => 'edge.json', 'ihrc' => 'ihrc.json', 'iwcc' => 'iwcc.json', 'irs' => 'irs.json', 'cityland' => 'cityland.json', 'citysvc' => 'citysvc.json', 'county' => 'cookcounty.json', 'county_awards' => 'cookcounty_award_vendors.json', 'pta' => 'pta.json',
    'env' => 'env.json', 'owners' => 'owners.json', 'sbif' => 'sbif.json', 'tif' => 'tif.json', 'tifworks' => 'tifworks.json', 'nof' => 'nof.json', 'food' => 'food.json', 'cdg' => 'cdg.json',
    'osha' => 'osha.json', 'ita' => 'ita.json', 'bldg' => 'bldg.json', 'lobby' => 'lobby.json', 'slobby' => 'slobby.json', 'asb' => 'asb.json', 'taxex' => 'taxex.json', 'cert' => 'cert.json',
    'fedc' => 'fedc.json', 'pol' => 'pol.json', 'whd' => 'whd.json', 'nlrb' => 'nlrb.json', 'zoning' => 'zoning_city.geojson', 'itac' => 'ita_cases.json', 'wards' => 'wards.json', 'districts' => 'districts.geojson'];
  $out = [];
  foreach ($files as $k => $n) {
    $p = DATA_DIR . $n; if (!is_file($p)) continue;
    $h = (string) @file_get_contents($p, false, null, 0, 8192);
    $o = [];
    if (preg_match('/"updated"\s*:\s*"([^"]{4,40})"/', $h, $m)) $o['updated'] = $m[1];
    elseif (preg_match('/downloaded (\d{1,2}\/\d{1,2}\/\d{4})/', $h, $m)) $o['updated'] = $m[1];
    else $o['updated'] = date('n/j/Y', filemtime($p));
    if (preg_match('/"through"\s*:\s*"([^"]{4,40})"/', $h, $m)) $o['through'] = $m[1];
    $out[$k] = $o;
  }
  $meta = read_json('meta.json', []);
  $out['licenses'] = ['updated' => (string) ($meta['data_downloaded'] ?? date('n/j/Y', (int) @filemtime(DATA_DIR . 'businesses.json')))];
  header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: public, max-age=600');
  echo json_encode($out); exit;
}
$TEXT_F = isset(TEXT_SPLIT[$f]) ? $f : '';
if ($f === 'businesses' && ($cols === '3' || isset($_GET['h']))) $KNOWN_H = (string) ($_GET['h'] ?? '');
data_dispatch($f, $cols);
// one data file, as this person may see it (sent, or collected for a bundle)
function data_dispatch($f, $cols) {
  if (isset(PUBLIC_LAYERS[$f])) {
    header('Content-Type: application/json; charset=utf-8');
    header_remove('Pragma'); header_remove('Expires');
    header('Cache-Control: public, max-age=86400');
    send_file(DATA_DIR . PUBLIC_LAYERS[$f]);
  }
  if ($f === 'ownersdetail') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store, max-age=0'); header('X-LiteSpeed-Cache-Control: no-cache'); header('Vary: Cookie');
    $s = (int) ($_GET['s'] ?? -1);
    if ($s < 0 || $s >= OWNER_SHARDS) { http_response_code(400); send_json('{"error":"Unknown group."}'); }
    if (!is_file(DATA_DIR . 'owners.json')) send_json('{}');
    send_file(owners_build((bool) current_user()) . $s . '.json');   // signed in: peddlers' accounts too
  }
  if ($f === 'bizdetail') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store, max-age=0'); header('X-LiteSpeed-Cache-Control: no-cache'); header('Vary: Cookie');
    $s = (int) ($_GET['s'] ?? -1);
    if ($s < 0 || $s >= DETAIL_SHARDS) { http_response_code(400); send_json('{"error":"Unknown group."}'); }
    // signed in: every business (peddlers too), as the map's businesses list; visitors: without peddlers
    if (current_user()) send_detail(DATA_DIR . 'businesses.json', 'all', $s);
    send_detail(DATA_DIR . 'businesses.json', 'public', $s, fn($b) => !is_peddler($b));
  }
  /* news stories (admin/private/news.json): the approved ones, as this person may see them (see admin/newslib.php) */
  if ($f === 'news') {
    require_once __DIR__ . '/newslib.php';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store, max-age=0'); header('X-LiteSpeed-Cache-Control: no-cache'); header('Vary: Cookie');
    header('X-Content-Type-Options: nosniff');
    $me = current_user();
    // for visitors, a copy is kept until the stories, the licenses (peddlers) or the verified listings change
    $cf = $me ? null : PRIVATE_DIR . 'public/news.json';
    $dep = max(@filemtime(news_path()) ?: 0, @filemtime(DATA_DIR . 'businesses.json') ?: 0, @filemtime(DATA_DIR . 'verified.json') ?: 0, filemtime(__DIR__ . '/newslib.php'));
    if ($cf && is_file($cf) && filemtime($cf) >= $dep) send_json((string) file_get_contents($cf));
    $out = json_encode(news_for($me), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($cf) { @mkdir(dirname($cf), 0750, true); @file_put_contents($cf . '.tmp', $out) && @rename($cf . '.tmp', $cf); }
    send_json($out);
  }
  if ($f === 'countyawards') {
    require_once __DIR__ . '/countyawardslib.php';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store, max-age=0'); header('X-LiteSpeed-Cache-Control: no-cache'); header('Vary: Cookie');
    header('X-Content-Type-Options: nosniff');
    $me = current_user();
    // for visitors, a copy is kept until the decisions, the County data, the licenses (peddlers) or the verified listings change
    $cf = $me ? null : PRIVATE_DIR . 'public/countyawards.json';
    $dep = max(@filemtime(county_awards_path()) ?: 0, @filemtime(DATA_DIR . 'cookcounty_award_vendors.json') ?: 0, @filemtime(DATA_DIR . 'businesses.json') ?: 0, @filemtime(DATA_DIR . 'verified.json') ?: 0, filemtime(__DIR__ . '/countyawardslib.php'));
    if ($cf && is_file($cf) && filemtime($cf) >= $dep) send_json((string) file_get_contents($cf));
    $out = json_encode(county_awards_for($me), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($cf) { @mkdir(dirname($cf), 0750, true); @file_put_contents($cf . '.tmp', $out) && @rename($cf . '.tmp', $cf); }
    send_json($out);
  }
  $file = DATA_FILES[$f] ?? null;
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: private, no-store, max-age=0');   // what is sent depends on who is signed in: never cache it
  header('X-LiteSpeed-Cache-Control: no-cache');            // GreenGeeks' LiteSpeed server cache, too
  header('Pragma: no-cache');
  header('Vary: Cookie');
  header('X-Content-Type-Options: nosniff');
  if (!$file) { http_response_code(400); send_json('{"error":"Unknown data file."}'); }
  $me = current_user();
  $licensed = can_see_licensed($me);
  // rebuilt when missing, or when a newer NLRB, contracts, environmental, SBIF or TIF file (which can make listings public) has been uploaded
  if (in_array($f, ['verified', 'nlrb', 'contracts', 'env', 'sbif', 'tif', 'food', 'nof', 'tifworks', 'osha', 'ita', 'whd', 'cdg'], true) && (!is_file(DATA_DIR . 'verified.json') || max(@filemtime(DATA_DIR . 'nlrb.json'), @filemtime(DATA_DIR . 'contracts.json'), @filemtime(DATA_DIR . 'env.json'), @filemtime(DATA_DIR . 'sbif.json'), @filemtime(DATA_DIR . 'tif.json'), @filemtime(DATA_DIR . 'food.json'), @filemtime(DATA_DIR . 'food_added.json'), @filemtime(DATA_DIR . 'nof.json'), @filemtime(DATA_DIR . 'tifworks.json'), @filemtime(DATA_DIR . 'osha.json'), @filemtime(DATA_DIR . 'whd.json'), @filemtime(DATA_DIR . 'ita.json'), @filemtime(DATA_DIR . 'cdg.json')) > filemtime(DATA_DIR . 'verified.json'))) {
    try { build_verified_public(); } catch (Throwable $e) { error_log('verified: ' . $e->getMessage()); } }
  if (!is_file(DATA_DIR . $file)) send_json('null');

  if ($licensed) {
    if ($f === 'businesses' && $cols === '1') send_columns(DATA_DIR . $file, 'all-businesses');
    if ($f === 'businesses' && $cols === '2') send_lite(DATA_DIR . $file, 'all-businesses');
    if ($f === 'businesses' && $cols === '3') send_lite(DATA_DIR . $file, 'all-businesses', true);
    if ($f === 'owners') send_owners(true);
    if ($f === 'food') send_json(json_encode(food_all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if ($f !== 'verified') send_file(DATA_DIR . $file);
    // for the team: the public file, plus which original record each verified establishment is
    $v = json_decode(file_get_contents(DATA_DIR . $file), true) ?: [];
    $v['orig'] = verified_public_map() ?: new stdClass();
    send_json(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  }
  if (in_array($f, LICENSED_FILES, true)) send_json('null');   // licensed data: not for this person
  if ($f === 'verified') send_file(DATA_DIR . $file);       // public by design
  if ($f === 'owners') send_owners((bool) $me);
  if ($f === 'businesses' && $me) { if ($cols === '1') send_columns(DATA_DIR . $file, 'all-businesses'); if ($cols === '2') send_lite(DATA_DIR . $file, 'all-businesses'); if ($cols === '3') send_lite(DATA_DIR . $file, 'all-businesses', true); send_file(DATA_DIR . $file); }   // signed in: peddlers included

  // public copies, rebuilt whenever the data (or the verifications) change
  $cacheDir = PRIVATE_DIR . 'public/';
  if (!is_dir($cacheDir)) @mkdir($cacheDir, 0755, true);
  $cache = $cacheDir . ($me ? 'team-' : '') . $file;
  $deps = [DATA_DIR . $file, DATA_DIR . 'food_added.json', DATA_DIR . 'businesses.json', DATA_DIR . 'verified.json', DATA_DIR . 'inactive.json', __FILE__];
  $srcTime = max(array_map(fn($p) => is_file($p) ? filemtime($p) : 0, $deps));
  if (!is_file($cache) || filemtime($cache) < $srcTime || !filesize($cache)) {
    $data = $f === 'food' ? food_all() : json_decode(file_get_contents(DATA_DIR . $file), true);
    if ($f === 'warn' || $f === 'sir') unset($data['all']);
    if ($f === 'ihrc' && !$me) { foreach ($data['sites'] as $i => &$e) { $e['cases'] = array_values(array_filter($e['cases'] ?? [], fn($c) => ($c[4] ?? '') === 'found')); if (!$e['cases']) unset($data['sites'][$i]); } unset($e); $data['sites'] = array_values($data['sites']); }   // (the public sees only decisions that found discrimination or harassment)
    if ($f === 'visa' || $f === 'idfpr' || $f === 'stgrants' || $f === 'stcontracts' || $f === 'dtla' || $f === 'idoldebar' || $f === 'idolpea' || $f === 'idphnh' || $f === 'dceoca' || $f === 'edge' || $f === 'ihrc' || $f === 'iwcc' || $f === 'irs') { foreach ($data['sites'] as &$e) unset($e['k']); unset($e); }
    if ($f === 'fmcsa' && $me) { $o = json_decode((string) @file_get_contents(PRIVATE_DIR . 'fmcsa_team.json'), true)['officers'] ?? []; foreach ($data['sites'] as &$e) if (!empty($o[$e['dot'] ?? ''])) $e['d']['off'] = $o[$e['dot']]; unset($e); }   // (company officers' names: for the team only)
    if ($f === 'lm20') { unset($data['review']); foreach ($data['sites'] as &$e) unset($e['k']); unset($e); }   // (every Chicago notice uploaded, kept for the next upload to add to; the map needs only those joined to places)
    $peddlers = $me ? [] : peddler_ids();
    $pubOf = array_flip(verified_public_map());   // original ID -> public ID, for verified establishments
    $verifiedNow = [];
    foreach ((json_decode(@file_get_contents(DATA_DIR . 'verified.json'), true)['establishments'] ?? []) as $e) $verifiedNow[$e['id']] = 1;
    // a record the public may see: a City-licensed business (not a peddler, unless signed in), or a verified establishment
    $publicKey = function ($id) use ($peddlers, $pubOf, $verifiedNow) {
      if (preg_match('/^\d+-\d+$/', $id)) return isset($peddlers[$id]) ? null : $id;
      $p = $pubOf[$id] ?? null;
      return $p && isset($verifiedNow[$p]) ? $p : null;
    };
    if ($f === 'businesses') $data = array_values(array_filter($data, fn($b) => !is_peddler($b)));
    elseif ($f === 'contacts' || $f === 'overrides') {
      $out = [];
      foreach (($data['businesses'] ?? []) as $id => $rec) {
        $k = preg_match('/^(NL|CC|EV|SB|TF|FI|NF|TW|OS|WH|CD|PT|IT|BV|LB|PC|SL|FC|AS|CF|EX|PR|BP|EP|PP|UA|TR|WN|SV|SI|LR|VF|PL)-/', (string) $id) ? (string) $id : $publicKey($id);   // a record from a public source is public
        if ($k === null || ($f === 'overrides' && $k !== $id)) continue;   // corrections to licensed records stay private
        // contact items that came only from Data Axle or Mergent stay private until confirmed from a public source
        if ($f === 'contacts' && isset($rec['items'])) $rec['items'] = array_values(array_filter($rec['items'], fn($it) => !contact_item_licensed($it)));
        $out[$k] = $rec;
      }
      $data['businesses'] = $out ?: new stdClass();
    } elseif ($f === 'nlrb' || $f === 'contracts' || $f === 'sbif' || $f === 'tif' || $f === 'food' || $f === 'nof' || $f === 'tifworks' || $f === 'osha' || $f === 'ita' || $f === 'whd' || $f === 'cdg' || $f === 'pta') {
      // NLRB petitions and City contracts are public; one matched to a Data Axle or Mergent listing points to the listing's
      // public (verified) record, or to no record at all (the map then shows the NLRB or contract record itself)
      $list = $f === 'nlrb' ? 'establishments' : ($f === 'contracts' ? 'vendors' : ($f === 'tif' || $f === 'nof' || $f === 'tifworks' || $f === 'pta' ? 'projects' : ($f === 'food' ? 'establishments' : ($f === 'osha' || $f === 'ita' || $f === 'whd' ? 'sites' : 'grants'))));
      foreach ($data[$list] as $i => &$e) {
        $m = (string) ($e['match'] ?? '');
        if (preg_match('/^(DA|MG)-/', $m)) { $p = $pubOf[$m] ?? null; $e['match'] = $p && isset($verifiedNow[$p]) && ($f === 'food' || empty($e['closed'])) ? $p : ''; }
        elseif (preg_match('/^(NL|CC|EV|SB|TF|FI|NF|TW|OS|WH|CD|PT|IT|BV|LB|PC|SL|FC|AS|CF|EX|PR|BP|EP|PP|UA|TR|WN|SV|SI|LR|VF|PL)-/', $m)) continue;   // another public record
        elseif ($m !== '' && $publicKey($m) === null) $e['match'] = '';
        // a grant named only for a person shows only on a business the visitor can see
        if (!empty($e['joined']) && $e['match'] === '') unset($data[$list][$i]);
        // food inspections: a place matched to a listing the visitor can't see is left out (only new places get records of their own)
        if ($f === 'food' && $e['match'] === '' && empty($e['new']) && empty($e['w'])) unset($data[$list][$i]);   // West Side places are also joined in the browser, by address and name
      }
      unset($e);
      $data[$list] = array_values($data[$list]);
    } elseif ($f === 'bldg' || $f === 'lobby' || $f === 'pol' || $f === 'slobby' || $f === 'fedc' || $f === 'asb' || $f === 'cert' || $f === 'taxex' || $f === 'parcels' || $f === 'permits' || $f === 'echo' || $f === 'fmcsa' || $f === 'ppp' || $f === 'usasp' || $f === 'tri' || $f === 'warn' || $f === 'sr311' || $f === 'sir' || $f === 'lm20' || $f === 'visa' || $f === 'idfpr' || $f === 'stgrants' || $f === 'stcontracts' || $f === 'dtla' || $f === 'idoldebar' || $f === 'idolpea' || $f === 'idphnh' || $f === 'dceoca' || $f === 'edge' || $f === 'ihrc' || $f === 'iwcc' || $f === 'irs') {   // (City lobbyists: the same, by organization)
      // building violations are public, shown only on places at the address: a place the visitor may see (a Data Axle or
      // Mergent listing only as its public, verified record). At an address whose only places are listings the visitor can't
      // see, each listing shows by its business name and the address alone (nothing else from Data Axle or Mergent, not even
      // its ID); any other address with no such place is left out.
      foreach (['sites', 'emp', 'ownr'] as $L) { if (!isset($data[$L]) || !is_array($data[$L])) continue;   // (emp: federal gifts from people, by employer)
      foreach ($data[$L] as $i => &$e) {
        if ($f === 'parcels') { foreach ($e['p'] as &$pp) { $pp[9] = ''; $pp[10] = ''; } unset($pp); }
        if ($f === 'permits') { foreach ($e['p'] as &$pp) { if (!empty($pp[8])) foreach ($pp[8] as &$cc) $cc[2] = ''; unset($cc); } unset($pp); }   // (permit contacts' city, state and ZIP: team only)   // (property records: owners' and taxpayers' mailing addresses are for the team only)
        $keep = [];
        $names = [];
        foreach ((array) ($e['match'] ?? []) as $m) {
          $m = (string) $m;
          if (preg_match('/^(DA|MG)-/', $m)) {
            $p = $pubOf[$m] ?? null;
            if ($p && isset($verifiedNow[$p])) $keep[] = $p;
            else { $nm = trim((string) ($e['names'][$m] ?? '')); if ($nm !== '' && !empty($e['own'])) $names[map_norm_name($nm)] = $nm; }   // the business's name only
          }
          elseif (preg_match('/^(NL|CC|EV|SB|TF|FI|NF|TW|OS|WH|CD|PT|IT|BV|LB|PC|SL|FC|AS|CF|EX|PR|BP|EP|PP|UA|TR|WN|SV|SI|LR|VF|PL)-/', $m) || $publicKey($m) !== null) $keep[] = $m;
        }
        $e['match'] = array_values(array_unique($keep));
        unset($e['names']);   // (keyed by the listings' IDs, which stay private)
        if ($e['match']) unset($e['own']);
        elseif ($names) $e['names'] = array_values($names);
        if (!$e['match'] && empty($e['own'])) unset($data[$L][$i]);
      }
      unset($e);
      $data[$L] = array_values($data[$L]);
      }
    } elseif ($f === 'env') {
      // environmental records are public; links to Data Axle or Mergent listings point to their public (verified) records,
      // or are dropped. Which listings the records make public is the team's business.
      $links = [];
      foreach (($data['links'] ?? []) as $id => $sites) {
        if (preg_match('/^(DA|MG)-/', $id)) { $p = $pubOf[$id] ?? null; if ($p && isset($verifiedNow[$p])) $links[$p] = $sites; }
        elseif (preg_match('/^(NL|CC|EV|SB|TF)-/', $id) || $publicKey($id) !== null) $links[$id] = $sites;
      }
      $data['links'] = $links ?: new stdClass();
      unset($data['public']);
    } elseif ($f === 'owners') {
      // owners and officers from the City's Business Owners data: for visitors, only the accounts of businesses they can see
      // (not peddlers, which the public map leaves out)
      $keep = [];
      foreach (read_json('businesses.json', []) as $b) if (!is_peddler($b)) $keep[(string) $b['ACCOUNT NUMBER']] = 1;
      $data['accounts'] = array_intersect_key($data['accounts'] ?? [], $keep) ?: new stdClass();
    } elseif ($f === 'inactive') {
      $out = [];
      foreach (($data['businesses'] ?? []) as $id => $x) {
        // only closed or merged City-licensed records; merges involving licensed listings stay private
        // (and records from public sources merged into a business: both are public)
        $pubSrc = fn($k) => (bool) preg_match('/^(NL|CC|EV|SB|TF|FI|NF|TW|OS|WH|CD|PT|IT|BV|LB|PC|SL|FC|AS|CF|EX|PR|BP|EP|PP|UA|TR|WN|SV|SI|LR|VF|PL)-/', (string) $k);
        if ((!preg_match('/^\d+-\d+$/', $id) && !$pubSrc($id)) || isset($peddlers[$id])) continue;
        if (!empty($x['into']) && !preg_match('/^\d+-\d+$/', $x['into']) && !$pubSrc($x['into'])) continue;
        $out[$id] = $x;
      }
      $data['businesses'] = $out ?: new stdClass();
    }
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // keep a copy for next time if the folder is writable; send the data either way
    if (@file_put_contents($cache . '.tmp', $json) !== false) @rename($cache . '.tmp', $cache);
    if ($f === 'businesses' && $cols === '1') { if (is_file($cache) && filesize($cache)) send_columns($cache, 'public-businesses'); send_json(to_columns($json)); }
    if ($f === 'businesses' && $cols === '2' && is_file($cache) && filesize($cache)) send_lite($cache, 'public-businesses');
    if ($f === 'businesses' && $cols === '3' && is_file($cache) && filesize($cache)) send_lite($cache, 'public-businesses', true);
    send_json($json);
  }
  if ($f === 'businesses' && $cols === '1') send_columns($cache, 'public-businesses');
  if ($f === 'businesses' && $cols === '2') send_lite($cache, 'public-businesses');
  if ($f === 'businesses' && $cols === '3') send_lite($cache, 'public-businesses', true);
  send_file($cache);
}
