<?php
/* Greater Lawndale Healthy Work Map - 311 complaints (City of Chicago 311 Service Requests, dataset v6vf-nfxy).
 * Two steps on the Data Updates page:
 *  1. "Count request types" asks the City for the number of requests of each type in the 23 community areas over the past
 *     five years (duplicates left out) and keeps the list in private/portal/sr311-types.json, so the team can choose the
 *     types that are complaints about a business or a work site (not requests for a City service).
 *  2. "Download" gets the requests of the chosen types (private/portal/sr311-pick.json) and joins each to the places at its
 *     address, where there are three or fewer (311 records give an address, not a business name, so at a strip mall or
 *     an industrial building with many places a request can't be tied to one of them; those are counted and left out).
 * data/sr311.json: {source, updated, since, types: [type names], range, count, byType: {type: [in area, at places, at
 * addresses with more than three places]}, depts, origins, sites: [{key SV-n, match, address, r: [[created, type index, status,
 * closed, SR number, department index, origin index (how it came in: phone, web, app, City staff), last updated (when not
 * the day made or closed), parent SR number], ...] newest first}]}. An index of -1 means not given. An address keeps its key while it is on the map. Who made a request is not in the
 * City's public data and is not kept. */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

const PORTAL_SR311_ID = 'v6vf-nfxy';
const PORTAL_SR311_YEARS = 5;
// suggested on the first count (the team decides): complaints about businesses, buildings and work sites
const PORTAL_SR311_SUGGEST = '/restaurant|sanitation code|building violation|no building permit|construction|fly dump|rodent|\brat\b|business|licens|liquor|amusement|smok|clean indoor|consumer|dumpster|grease|vacant|abandoned building|porch|sign complaint/i';

function portal_sr311_since() { return date('Y-m-d', strtotime('-' . PORTAL_SR311_YEARS . ' years')); }
function portal_sr311_types_path() { return portal_dir('') . 'sr311-types.json'; }
function portal_sr311_pick_path() { return portal_dir('') . 'sr311-pick.json'; }
function portal_sr311_types() { $d = json_decode((string) @file_get_contents(portal_sr311_types_path()), true); return is_array($d) ? $d : null; }
function portal_sr311_pick() { $d = json_decode((string) @file_get_contents(portal_sr311_pick_path()), true); return is_array($d) ? array_values(array_filter($d, 'is_string')) : null; }
function portal_sr311_save_pick(array $types) {
  $p = portal_sr311_pick_path(); if (!is_dir(dirname($p))) mkdir(dirname($p), 0755, true);
  file_put_contents($p, json_encode(array_values(array_unique($types)), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}
// the dataset's columns by what they hold (the City's labels have varied: SR_TYPE, SR TYPE, Sr Type)
function portal_sr311_cols() {
  static $out = null; if ($out) return $out;
  $meta = http_get_json(CITY_API_BASE . '/api/views/' . PORTAL_SR311_ID . '.json'); $norm = []; $typ = [];
  foreach ($meta['columns'] ?? [] as $col) if (!empty($col['fieldName']) && $col['fieldName'][0] !== ':') {
    $n = preg_replace('/[^A-Z]/', '', strtoupper((string) $col['name'])); $norm[$n] = $col['fieldName']; $typ[$n] = strtolower((string) ($col['dataTypeName'] ?? ''));
  }
  if (!$norm) throw new RuntimeException('The City data portal sent no column list for the 311 dataset.');
  $want = ['type' => 'SRTYPE', 'dept' => 'OWNERDEPARTMENT', 'created' => 'CREATEDDATE', 'closed' => 'CLOSEDDATE', 'status' => 'STATUS',
    'address' => 'STREETADDRESS', 'ca' => 'COMMUNITYAREA', 'dup' => 'DUPLICATE', 'num' => 'SRNUMBER'];
  $out = [];
  foreach ($want as $k => $n) {
    if (!isset($norm[$n])) throw new RuntimeException('The City\'s 311 dataset no longer has a "' . $n . '" column, so it can\'t be read. Its layout may have changed.');
    $out[$k] = $norm[$n];
  }
  foreach (['origin' => 'ORIGIN', 'modified' => 'LASTMODIFIEDDATE', 'parent' => 'PARENTSRNUMBER'] as $k => $n) $out[$k] = $norm[$n] ?? '';   // (shown when the City has them)
  // (the community area is a number column and "duplicate" a checkbox in the City's dataset; quoted if they are text)
  $out['caNum'] = in_array($typ['COMMUNITYAREA'] ?? '', ['number', 'double', 'money'], true);
  $out['dupBool'] = ($typ['DUPLICATE'] ?? 'checkbox') === 'checkbox';
  return $out;
}
function portal_sr311_where($c) {
  return $c['ca'] . ' in(' . implode(',', array_map(fn($x) => $c['caNum'] ? (int) $x : "'$x'", WIDER_COMMUNITY_AREAS)) . ')'
    . ' AND ' . $c['created'] . " >= '" . portal_sr311_since() . "T00:00:00'"
    . ' AND (' . $c['dup'] . ' IS NULL OR ' . $c['dup'] . ($c['dupBool'] ? ' = false' : " != 'true'") . ')';
}

// step 1: every request type in the map area, with its count and department
function portal_sr311_count() {
  $c = portal_sr311_cols();
  $q = ['$select' => $c['type'] . ' AS t, ' . $c['dept'] . ' AS d, count(*) AS n', '$where' => portal_sr311_where($c),
    '$group' => $c['type'] . ', ' . $c['dept'], '$order' => 'n DESC', '$limit' => 5000];
  $rows = http_get_json(CITY_API_BASE . '/resource/' . PORTAL_SR311_ID . '.json?' . http_build_query($q));
  $T = [];
  foreach ((array) $rows as $r) {
    $t = portal_ws($r['t'] ?? ''); if ($t === '' || stripos($t, 'information only') !== false) continue;
    $T[$t] ??= ['', 0]; $T[$t][1] += (int) ($r['n'] ?? 0); if ($T[$t][0] === '') $T[$t][0] = portal_ws($r['d'] ?? '');
  }
  if (!$T) throw new RuntimeException('The City sent no 311 request types for the map area. Try again later.');
  uasort($T, fn($a, $b) => $b[1] <=> $a[1]);
  $out = ['counted' => date('n/j/Y'), 'since' => portal_sr311_since(), 'types' => array_map(fn($t, $v) => [$t, $v[0], $v[1]], array_keys($T), $T)];
  $p = portal_sr311_types_path(); if (!is_dir(dirname($p))) mkdir(dirname($p), 0755, true);
  file_put_contents($p, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
  if (portal_sr311_pick() === null) portal_sr311_save_pick(array_values(array_filter(array_keys($T), fn($t) => preg_match(PORTAL_SR311_SUGGEST, $t))));
  return $out;
}

// step 2: the chosen types' requests, joined to the places at their addresses
function portal_build_sr311(&$log, $file = null) {
  $pick = portal_sr311_pick();
  if (!$pick) throw new RuntimeException('Choose the request types to put on the map first (count the request types, tick the ones to keep and save the choice).');
  $c = portal_sr311_cols();
  $P = portal_places_at();
  $cur = read_json('sr311.json', []);
  $keyOf = []; $max = 0;
  foreach ($cur['sites'] ?? [] as $e) { $keyOf[$e['address']] = $e['key']; if (preg_match('/^SV-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]); }
  $TI = array_flip($pick); $DI = []; $OI = [];
  $idx = function (&$L, $v) { $v = portal_ws($v); if ($v === '') return -1; if (!isset($L[$v])) $L[$v] = count($L); return $L[$v]; }; $by = array_fill_keys($pick, [0, 0, 0]); $A = []; $n = 0; $ds = []; $big = [];
  $day = fn($s) => preg_match('/^(\d{4}-\d{2}-\d{2})/', (string) $s, $m) ? $m[1] : '';
  foreach (array_chunk($pick, 25) as $chunk) {
    $w = portal_sr311_where($c) . ' AND ' . $c['type'] . ' in(' . implode(',', array_map(fn($t) => "'" . str_replace("'", "''", $t) . "'", $chunk)) . ')';
    for ($off = 0; ; $off += 10000) {
      $q = ['$select' => implode(',', array_filter([$c['num'], $c['type'], $c['status'], $c['created'], $c['closed'], $c['address'], $c['dept'], $c['origin'], $c['modified'], $c['parent']])),
        '$where' => $w, '$order' => ':id', '$limit' => 10000, '$offset' => $off];
      $page = http_get_json(CITY_API_BASE . '/resource/' . PORTAL_SR311_ID . '.json?' . http_build_query($q));
      foreach ((array) $page as $x) {
        $n++; $t = portal_ws($x[$c['type']] ?? ''); if (!isset($TI[$t])) continue;
        $by[$t][0]++;
        $a = strtoupper(portal_ws($x[$c['address']] ?? '')); $k = addr_key($a);
        if ($k === '' || empty($P['at'][$k])) continue;
        if (count($P['at'][$k]) > 3) { $by[$t][2]++; $big[$a] = ($big[$a] ?? 0) + 1; continue; }
        $by[$t][1]++;
        $cr = $day($x[$c['created']] ?? ''); $cl = $day($x[$c['closed']] ?? '');
        $A[$a]['k'] = $k;
        $md = $c['modified'] ? $day($x[$c['modified']] ?? '') : '';
        $A[$a]['r'][] = [$cr, $TI[$t], portal_ws($x[$c['status']] ?? ''), $cl, portal_ws($x[$c['num']] ?? ''),
          $idx($DI, $x[$c['dept']] ?? ''), $c['origin'] ? $idx($OI, $x[$c['origin']] ?? '') : -1, $md !== $cr && $md !== $cl ? $md : '', $c['parent'] ? portal_ws($x[$c['parent']] ?? '') : ''];
        if ($cr !== '') $ds[] = $cr;
      }
      $got = count((array) $page); unset($page);
      portal_progress(number_format($n) . ' requests read');
      if ($got < 10000) break;
    }
  }
  $log[] = number_format($n) . ' requests downloaded from the City\'s 311 dataset ' . PORTAL_SR311_ID . '.';
  $sites = []; $new = 0; $kept = 0; $tot = 0;
  foreach ($A as $a => $g) {
    $rs = $g['r']; usort($rs, fn($p, $q) => strcmp($q[0], $p[0]) ?: strcmp($q[4], $p[4]));
    $ids = array_keys($P['at'][$g['k']]);
    if (isset($keyOf[$a])) { $key = $keyOf[$a]; $kept++; } else { $key = 'SV-' . (++$max); $new++; }
    $e = ['key' => $key, 'match' => $ids, 'address' => $a, 'r' => $rs];
    portal_bv_own($e, $ids, $P['at'][$g['k']]);
    $sites[] = $e; $tot += count($rs);
  }
  usort($sites, fn($p, $q) => strcmp($q['r'][0][0], $p['r'][0][0]) ?: strcmp($p['address'], $q['address']));
  $out = ['source' => 'City of Chicago, 311 Service Requests (Chicago Data Portal)', 'updated' => date('n/j/Y'), 'since' => portal_sr311_since(),
    'types' => $pick, 'depts' => array_keys($DI), 'origins' => array_keys($OI), 'range' => $ds ? [min($ds), max($ds)] : ['', ''], 'count' => ['rows' => $n, 'joined' => $tot], 'byType' => $by, 'sites' => $sites];
  portal_stage_file('sr311', 'sr311.json', $out);
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  arsort($big);
  $lines = [number_format($n) . ' requests of ' . count($pick) . ' types in the map area since ' . date('n/j/Y', strtotime(portal_sr311_since())) . '; ' . number_format($tot) . ' of them joined to places, at ' . number_format(count($sites)) . " addresses ($kept already on the map, $new new" . ($gone ? ", $gone no longer with a request" : '') . ')'];
  foreach ($by as $t => [$in, $at, $many]) $lines[] = "$t: " . number_format($in) . ' in the map area, ' . number_format($at) . ' joined to places' . ($many ? ', ' . number_format($many) . ' left out at addresses with more than three places' : '');
  if ($big) $lines[] = 'Addresses left out with the most requests (more than three places there): ' . implode('; ', array_map(fn($a, $k) => "$a ($k)", array_slice(array_keys($big), 0, 8), array_slice($big, 0, 8)));
  return ['lines' => $lines];
}

/* ---- OSHA severe injury reports (uploaded: the Illinois download from osha.gov/severe-injury-reports). Employers must report
 * to OSHA within 24 hours any work-related inpatient hospitalization, amputation or loss of an eye. Each upload adds to those
 * already uploaded (by OSHA's report ID). Kept: reports at Chicago addresses, joined to the place whose name is like the
 * employer's at the address, else to the places at the address where there are three or fewer.
 * data/sir.json: {source, updated, range, all: [every Chicago report], sites: [{key SI-n, match, how, id, date, employer,
 * address, naics, hosp (number hospitalized), amp, eye, insp (OSHA inspection number), text (OSHA's summary), nature, body,
 * event, src, src2}]}. */
function portal_build_sir(&$log, $files = null) {
  $files = array_values(array_filter((array) $files, 'is_file'));
  if (!$files) throw new RuntimeException('Choose the severe injury reports file (.csv) downloaded from OSHA to upload.');
  [$keyOf, $max, $cur] = portal_keys_from('sir.json', 'SI', 'id');
  $N = []; foreach ($cur['all'] ?? [] as $e) $N[$e['id']] = $e;
  $nRows = 0; $nChi = 0; $upd = 0; $add = 0;
  $title = fn($s) => portal_ws(preg_replace('/\s{2,}/', ', ', trim((string) $s)), 160);
  foreach ($files as $fi => $file) {
    $fh = portal_contrib_open($file); $H = portal_csv_head(fgetcsv($fh) ?: []); $f = 'Severe injury file ' . ($fi + 1);
    $c = ['id' => portal_csv_pick($H, ['/^ID$/'], true, 'the report ID', $f), 'date' => portal_csv_pick($H, ['/^EVENTDATE$/', '/^EVENT ?DATE$/'], true, 'the event date', $f),
      'emp' => portal_csv_pick($H, ['/^EMPLOYER$/'], true, 'the employer', $f), 'a1' => portal_csv_pick($H, ['/^ADDRESS ?1$/'], true, 'the address', $f), 'a2' => portal_csv_pick($H, ['/^ADDRESS ?2$/'], false, '', $f),
      'city' => portal_csv_pick($H, ['/^CITY$/'], true, 'the city', $f), 'zip' => portal_csv_pick($H, ['/^ZIP/'], false, '', $f), 'naics' => portal_csv_pick($H, ['/NAICS/'], false, '', $f),
      'hosp' => portal_csv_pick($H, ['/^HOSPITALIZED$/'], false, '', $f), 'amp' => portal_csv_pick($H, ['/^AMPUTATION$/'], false, '', $f), 'eye' => portal_csv_pick($H, ['/^LOSS[ _]OF[ _]EYE$/'], false, '', $f),
      'insp' => portal_csv_pick($H, ['/^INSPECTION$/'], false, '', $f), 'text' => portal_csv_pick($H, ['/NARRATIVE/'], false, '', $f),
      'nature' => portal_csv_pick($H, ['/^NATURE ?TITLE$/'], false, '', $f), 'body' => portal_csv_pick($H, ['/^PART[ _]OF[ _]BODY[ _]TITLE$/'], false, '', $f),
      'event' => portal_csv_pick($H, ['/^EVENT ?TITLE$/'], false, '', $f), 'src' => portal_csv_pick($H, ['/^SOURCE ?TITLE$/'], false, '', $f), 'src2' => portal_csv_pick($H, ['/^SECONDARY[ _]SOURCE[ _]TITLE$/'], false, '', $f)];
    $g = fn($r, $k) => $c[$k] === null ? '' : trim(html_entity_decode((string) ($r[$c[$k]] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));   // (OSHA's file has &#39; and the like)
    while (($r = fgetcsv($fh)) !== false) {
      if (!array_filter($r)) continue;
      $nRows++;
      if (strtoupper($g($r, 'city')) !== 'CHICAGO') continue;
      $id = $g($r, 'id'); if ($id === '') continue;
      $nChi++; isset($N[$id]) ? $upd++ : $add++;
      $s2 = $title($g($r, 'src2')); if (stripos($s2, 'not applicable') !== false) $s2 = '';
      $N[$id] = array_filter(['id' => $id, 'date' => portal_iso_any($g($r, 'date')), 'employer' => portal_ws($g($r, 'emp'), 200),
        'address' => strtoupper(portal_ws($g($r, 'a1'))), 'zip' => substr($g($r, 'zip'), 0, 5), 'naics' => $g($r, 'naics'),
        'hosp' => (int) $g($r, 'hosp'), 'amp' => (int) $g($r, 'amp') ? 1 : 0, 'eye' => (int) $g($r, 'eye') ? 1 : 0, 'insp' => preg_replace('/\D/', '', $g($r, 'insp')),
        'text' => portal_ws($g($r, 'text'), 2000), 'nature' => $title($g($r, 'nature')), 'body' => $title($g($r, 'body')), 'event' => $title($g($r, 'event')),
        'src' => $title($g($r, 'src')), 'src2' => $s2], fn($v) => $v !== '' && $v !== 0);
    }
    fclose($fh);
  }
  $P = portal_places_at(); $sites = []; $new = 0; $kept = 0; $how = ['name' => 0, 'word' => 0, 'addr' => 0]; $un = []; $inArea = 0;
  foreach ($N as $id => $e) {
    $ak = addr_key(portal_contrib_addr(preg_replace('/,?\s+(?:(?:SUITE|STE|UNIT|FL|FLOOR|RM|ROOM|BLDG|BUILDING|DOCK)\b|#).*$/i', '', $e['address'] ?? '')));
    if ($ak === '' || empty($P['at'][$ak])) continue;   // (no place on the map at the address: outside the 23 community areas, mostly)
    $inArea++;
    [$ids, $hw] = portal_places_named($ak, [$e['employer'] ?? ''], false);
    if (!$ids) { $ids = portal_places_word($P['at'][$ak], $e['employer'] ?? ''); if ($ids) $hw = 'word'; }
    if (!$ids && count($P['at'][$ak]) <= 3) { $ids = array_keys($P['at'][$ak]); $hw = 'addr'; }
    if (!$ids) { $un[] = ($e['employer'] ?? $id) . ' (' . ($e['address'] ?? '') . ')'; continue; }
    if (isset($keyOf[$id])) { $key = $keyOf[$id]; $kept++; } else { $key = 'SI-' . (++$max); $new++; }
    $sites[] = ['key' => $key, 'match' => $ids, 'how' => $hw] + $e; $how[$hw]++;
  }
  usort($sites, fn($p, $q) => strcmp($q['date'] ?? '', $p['date'] ?? ''));
  $dates = array_filter(array_column($N, 'date')); sort($dates);
  portal_stage_file('sir', 'sir.json', ['source' => 'U.S. Department of Labor, OSHA: severe injury reports', 'updated' => date('n/j/Y'),
    'range' => $dates ? [reset($dates), end($dates)] : [], 'all' => array_values($N), 'sites' => $sites]);
  $amp = count(array_filter($sites, fn($e) => !empty($e['amp'])));
  return ['lines' => [number_format($nRows) . ' reports in ' . count($files) . ' file' . (count($files) > 1 ? 's' : '') . '; ' . number_format($nChi) . " in Chicago ($add new, $upd already uploaded)",
    number_format(count($N)) . ' Chicago reports in all, from ' . ($dates ? date('n/j/Y', strtotime(reset($dates))) . ' to ' . date('n/j/Y', strtotime(end($dates))) : '—') . '; ' . number_format($inArea) . ' at addresses with a place on the map',
    number_format(count($sites)) . " joined to places ($kept already on the map, $new new; $amp with an amputation): " . $how['name'] . ' to the place with the employer\'s name, ' . $how['word'] . ' to places at the address that share a distinctive word of its name (as Jewel Osco and "Jewel Food Store #3721"), ' . $how['addr'] . ' to every place at an address with three or fewer',
    $un ? number_format(count($un)) . ' left out (no place at the address has the employer\'s name, and it has more than three places): ' . implode('; ', array_slice($un, 0, 12)) . (count($un) > 12 ? '; …' : '') : 'Every report at an address on the map is joined to a place']];
}

// the places at an address whose names share a distinctive word with the employer's (a brand: "Mars Wrigley" and "MARS SNACKFOOD US",
// "Jewel Osco" and "JEWEL FOOD STORE #3721"): words of three or more letters, leaving out legal forms and common business words
function portal_places_word(array $at, string $name) {
  static $STOP = null;
  $STOP ??= array_flip(['INC', 'LLC', 'LLP', 'CORP', 'CORPORATION', 'COMPANY', 'USA', 'THE', 'AND', 'DBA', 'AKA', 'SERVICE', 'SERVICES', 'GROUP', 'OPERATING', 'SOLUTIONS',
    'AMERICA', 'AMERICAN', 'CHICAGO', 'ILLINOIS', 'LIMITED', 'LTD', 'HOLDINGS', 'ENTERPRISES', 'INTERNATIONAL', 'INDUSTRIES', 'INDUSTRIAL', 'MANUFACTURING', 'FOOD', 'FOODS',
    'STORE', 'STORES', 'MIDWEST', 'NORTH', 'SOUTH', 'EAST', 'WEST', 'CENTER', 'SUPPLY', 'PRODUCTS', 'PARTS', 'PART', 'DISTRIBUTING', 'DISTRIBUTION', 'CONSTRUCTION', 'CONTRACTING',
    'BUILDING', 'BUILDINGS', 'STAFFING', 'LABOR', 'SECURITY', 'UNIVERSAL', 'PACKAGING', 'SYSTEMS', 'TECHNOLOGIES', 'NATIONAL', 'UNITED', 'GENERAL', 'CITY', 'CARE', 'HEALTH', 'RESIDENT', 'PARKING', 'PUBLIC', 'SCHOOL', 'SCHOOLS', 'DEPT', 'DEPARTMENT', 'HOSPITAL', 'MEMORIAL', 'TRANSPORTATION', 'LOGISTICS', 'DESIGN', 'CLEANING', 'CORPORATE', 'ELECTRICAL', 'SPECIALTY', 'MANAGEMENT', 'PROPERTIES', 'PROPERTY']);
  $words = fn($s) => array_values(array_filter(preg_split('/[^A-Z0-9]+/', strtoupper($s)), fn($w) => strlen($w) >= 3 && !ctype_digit($w) && !isset($STOP[$w])));
  $mine = array_flip($words(preg_replace('/\b(D\/?B\/?A|A\/?K\/?A)\b/i', ' ', $name)));
  if (!$mine) return [];
  $ids = [];
  foreach ($at as $id => $v) { $nm = is_array($v) ? implode(' ', array_map('strval', array_filter($v, 'is_string'))) : (string) $v; foreach ($words($nm) as $w) if (isset($mine[$w])) { $ids[] = $id; break; } }
  return $ids;
}

/* ---- Union-avoidance consultant ("persuader") reports: Form LM-20, which a labor relations consultant files with the U.S.
 * Department of Labor's Office of Labor-Management Standards within 30 days of agreeing with an employer to persuade its
 * workers about unionizing (or to gather information on them or a union). Read from Forest Gregg's Labor Data project
 * (labordata.bunkum.us/lm20), which copies every LM-20 from the OLMS Online Public Disclosure Room nightly, through its
 * Datasette JSON API: the employers with a Chicago address, then their filings, the work described and the consultant.
 * An amended filing replaces the one it amends. Each is joined to the place with the employer's name at the employer's
 * street address (when the filing gives one); the rest are listed for the team.
 * data/lm20.json: {source, updated, range, count, sites: [{key LR-n, match, how, k (filing:employer, the key's anchor), rpt, employer,
 * dba, address, person (the consultant's person named), entered, directText, indirectText (the activities planned), terms (fee
 * notes), amount, ended, received, url, consultant, consultantCity, acts: [{what, when, extent, workers, unions}]}], review: [...]}. */
const PORTAL_LM20_BASE = 'https://labordata.bunkum.us/lm20';
function portal_lm20_base() { return rtrim(getenv('GL_LM20_BASE') ?: PORTAL_LM20_BASE, '/'); }
// every row of a table that matches the filters, page by page (Datasette's table API: ?col__op=value&_shape=objects&_size=max)
function portal_lm20_rows($table, array $filters) {
  $url = portal_lm20_base() . '/' . $table . '.json?' . http_build_query($filters + ['_shape' => 'objects', '_size' => 'max']);
  $rows = []; $n = 0;
  while ($url && $n++ < 200) {
    $v = portal_api_json($url, null, 'The Labor Data LM-20 database (' . $table . ')');
    foreach ($v['rows'] ?? [] as $r) $rows[] = $r;
    $url = $v['next_url'] ?? null;
    if ($url && $url[0] === '/') $url = preg_replace('#^(https?://[^/]+).*$#', '$1', portal_lm20_base()) . $url;
  }
  return $rows;
}
function portal_lm20_in($table, $col, array $ids) {
  $out = [];
  foreach (array_chunk(array_values(array_unique(array_filter(array_map('strval', $ids), 'strlen'))), 60) as $ch)
    foreach (portal_lm20_rows($table, [$col . '__in' => implode(',', $ch)]) as $r) $out[] = $r;
  return $out;
}
function portal_build_lm20(&$log, $file = null) {
  $ws = fn($s, $n = 300) => portal_ws(html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $n);
  $up = fn($s) => strtoupper(trim((string) $s));
  $isChi = fn($r) => $up($r['city'] ?? '') === 'CHICAGO' && in_array($up($r['state'] ?? ''), ['IL', 'ILLINOIS', ''], true);
  // 1. the agreements with a Chicago employer. On electronic filings the employer is the "organization" of the lm20 table,
  // with its street address; on older filings the employer table has its name (and sometimes its city). Filings whose
  // described work names Chicago, for an employer based elsewhere, are kept for the team to look at.
  $agr = array_values(array_filter(portal_lm20_rows('lm20', ['city__contains' => 'chicago']), $isChi));
  $emp = array_values(array_filter(portal_lm20_rows('employer', ['city__contains' => 'chicago']), $isChi));
  $mention = portal_lm20_rows('specific_activity', ['specific_subject_employees__contains' => 'chicago']);
  portal_progress(count($agr) + count($emp) . ' Chicago agreements read');
  $rpts = array_values(array_unique(array_map('strval', array_merge(array_column($agr, 'rptId'), array_column($emp, 'rptId'), array_column($mention, 'rptId')))));
  if (!$rpts) throw new RuntimeException('The Labor Data LM-20 database sent no filings for Chicago employers.');
  // 2. the filings, the work described, every employer named on them, and the consultants
  $F = []; foreach (portal_lm20_in('filing', 'rptId', $rpts) as $r) $F[(string) $r['rptId']] = $r;
  $A = []; foreach (portal_lm20_in('specific_activity', 'rptId', $rpts) as $r) $A[(string) $r['rptId']][] = $r;
  $L = []; foreach (portal_lm20_in('lm20', 'rptId', $rpts) as $r) $L[(string) $r['rptId']][] = $r;
  $E = []; foreach (portal_lm20_in('employer', 'rptId', $rpts) as $r) $E[(string) $r['rptId']][] = $r;
  $C = []; foreach (portal_lm20_in('filer', 'srNum', array_column($F, 'srNum')) as $r) $C[(string) $r['srNum']] = $r;
  // an amendment replaces the filing it amends
  $gone = []; foreach ($F as $id => $f) if (!empty($f['originalRptId']) && (string) $f['originalRptId'] !== (string) $id) $gone[(string) $f['originalRptId']] = (string) $id;
  [$keyOf, $max, $cur] = portal_keys_from('lm20.json', 'LR', 'k');
  $P = portal_places_at(); $sites = []; $review = []; $new = 0; $kept = 0; $how = ['name' => 0, 'word' => 0, 'addr' => 0]; $dates = []; $seen = [];
  foreach ($rpts as $id) {
    $f = $F[$id] ?? null;
    if (!$f || isset($gone[$id]) || strtoupper((string) ($f['formFiled'] ?? 'LM-20')) !== 'LM-20') continue;
    $acts = array_map(fn($a) => array_filter(['what' => $ws($a['specific_nature_of_activity'] ?? '', 1200), 'when' => $ws($a['specific_period_of_performance'] ?? '', 120),
      'extent' => $ws($a['specific_extent_of_performance'] ?? '', 200), 'workers' => $ws($a['specific_subject_employees'] ?? '', 300), 'unions' => $ws($a['specific_subject_labor_orgs'] ?? '', 200)]), $A[$id] ?? []);
    $c = $C[(string) ($f['srNum'] ?? '')] ?? [];
    $base = array_filter(['rpt' => $id, 'received' => portal_iso_any($f['receiveDate'] ?? '') ?: portal_iso_any($f['registerDate'] ?? ''), 'url' => (string) ($f['filing_url'] ?? ''),
      'consultant' => $ws(($c['companyName'] ?? '') ?: ($f['empLabOrg'] ?? ''), 200), 'consultantCity' => trim($ws(($c['companyCity'] ?? '') ?: ($f['city'] ?? ''), 60) . ', ' . $ws(($c['companyState'] ?? '') ?: ($f['state'] ?? ''), 4), ', '),
      'acts' => array_values(array_filter($acts))]);
    // the employers on this filing: the lm20 rows (electronic: name, street, city, the planned activities and fee terms),
    // else the employer table's rows
    $who = [];
    foreach ($L[$id] ?? [] as $l) {
      $name = $ws($l['organization'] ?? '', 200); if ($name === '') continue;
      $em = null; foreach ($E[$id] ?? [] as $e) if (portal_cert_sim($ws($e['empLabOrg'] ?? ''), $name) >= 0.5) { $em = $e; break; }
      $who[] = ['employer' => $name, 'dba' => $ws($em['empTrdName'] ?? '', 200), 'address' => $isChi($l) ? strtoupper($ws($l['street'] ?? '', 120)) : '', 'chi' => $isChi($l) || ($em && $isChi($em)),
        'person' => $ws($l['name'] ?? '', 120), 'entered' => portal_iso_any($l['date_entered_into'] ?? ''), 'directText' => $ws($l['direct'] ?? '', 800), 'indirectText' => $ws($l['indirect'] ?? '', 800),
        'terms' => $ws($l['notes'] ?? '', 600), 'amount' => $ws($em['amount'] ?? '', 80), 'ended' => portal_iso_any($em['termDate'] ?? '')];
    }
    if (!$who) foreach ($E[$id] ?? [] as $e) $who[] = ['employer' => $ws($e['empLabOrg'] ?? '', 200), 'dba' => $ws($e['empTrdName'] ?? '', 200), 'address' => '', 'chi' => $isChi($e),
      'amount' => $ws($e['amount'] ?? '', 80), 'ended' => portal_iso_any($e['termDate'] ?? '')];
    foreach ($who as $w) {
      $name = $w['employer']; if ($name === '' || isset($seen[$id . ':' . $name])) continue; $seen[$id . ':' . $name] = 1;
      $chi = $w['chi']; unset($w['chi']);
      $row = $base + array_filter($w, fn($v) => $v !== '' && $v !== null);
      if (!$chi && !isset(array_flip(array_map('strval', array_column($mention, 'rptId')))[$id])) continue;   // (another employer on a filing that also names a Chicago one)
      if (!empty($row['received'])) $dates[] = $row['received'];
      $addr = $row['address'] ?? '';
      $ak = $addr !== '' ? addr_key(portal_contrib_addr(preg_replace('/,?\s+(?:(?:SUITE|STE|UNIT|FL|FLOOR|RM|ROOM)\b|#).*$/i', '', $addr))) : '';
      $ids = []; $hw = '';
      if ($ak !== '' && !empty($P['at'][$ak])) {
        [$ids, $hw] = portal_places_named($ak, [$name, $row['dba'] ?? ''], false);
        if (!$ids) { $ids = portal_places_word($P['at'][$ak], $name . ' ' . ($row['dba'] ?? '')); if ($ids) $hw = 'word'; }
        if (!$ids && count($P['at'][$ak]) <= 3) { $ids = array_keys($P['at'][$ak]); $hw = 'addr'; }
      }
      if (!$ids) {
        $review[] = $row + ['why' => !$chi ? 'employer based outside Chicago; the work described names Chicago' : ($addr === '' ? 'no street address on the filing' : ($ak !== '' && !empty($P['at'][$ak]) ? 'no place at the address has the employer\'s name' : 'no place on the map at the address'))];
        continue;
      }
      $k = $id . ':' . $name;
      if (isset($keyOf[$k])) { $key = $keyOf[$k]; $kept++; } else { $key = 'LR-' . (++$max); $new++; }
      $sites[] = ['key' => $key, 'match' => $ids, 'how' => $hw, 'k' => $k] + $row; $how[$hw]++;
    }
  }
  usort($sites, fn($p, $q) => strcmp($q['received'] ?? '', $p['received'] ?? ''));
  usort($review, fn($p, $q) => strcmp($q['received'] ?? '', $p['received'] ?? ''));
  sort($dates);
  portal_stage_file('lm20', 'lm20.json', ['source' => 'U.S. Department of Labor, OLMS: Form LM-20 (via Labor Data, labordata.bunkum.us)', 'updated' => date('n/j/Y'),
    'range' => $dates ? [reset($dates), end($dates)] : [], 'count' => ['filings' => count($F)], 'sites' => $sites, 'review' => $review]);
  $log[] = count($F) . ' LM-20 filings read.';
  return ['lines' => [number_format(count($F) - count($gone)) . ' LM-20 filings for Chicago employers (' . number_format(count($agr)) . ' electronic agreements with a Chicago address, ' . number_format(count($emp)) . ' older entries naming a Chicago employer)' . ($mention ? ', and ' . count($mention) . ' filings whose described work names Chicago' : '') . '; ' . number_format(count($gone)) . ' filings replaced by amendments',
    number_format(count($sites)) . " joined to places ($kept already on the map, $new new): " . $how['name'] . ' to the place with the employer\'s name, ' . $how['word'] . ' to places sharing a distinctive word of its name, ' . $how['addr'] . ' to every place at an address with three or fewer',
    $review ? number_format(count($review)) . ' not joined, listed on this card for the team: ' . implode('; ', array_map(fn($r) => ($r['employer'] ?? '?') . ' (' . $r['why'] . ')', array_slice($review, 0, 10))) . (count($review) > 10 ? '; …' : '') : 'Every Chicago filing is joined to a place']];
}
