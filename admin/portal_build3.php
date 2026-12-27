<?php
/* Food inspections and environmental records (see admin/portal.php). */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

/* ============ Food inspections ============ */
// an industry code from a food establishment's name and type (as in the first import)
function portal_food_naics($name, $ft) {
  $n = strtoupper((string) $name); $t = strtoupper((string) $ft);
  if (preg_match('/EUREST|DINING SERVICE|FOOD SERVICE/', $n)) $c = '722310';
  elseif (str_contains($t, 'SCHOOL') || preg_match('/SCHOOL|ACADEMY|ELEMENTARY|\bCPC\b|CHARTER/', $n)) $c = '611110';
  elseif (preg_match('/DAYCARE|DAY CARE|CHILDREN/', $t) || preg_match('/LEARNING|DAY ?CARE|HEAD ?START|KIDS/', $n)) $c = '624410';
  elseif (str_contains($t, 'HOSPITAL') || str_contains($n, 'HOSPITAL')) $c = '622110';
  elseif (preg_match('/LONG TERM|NURSING/', $t) || preg_match('/NURSING|REHAB/', $n)) $c = '623110';
  elseif (str_contains($t, 'BAKERY') || preg_match('/BAKERY|PANADERIA|PASTEL|CAKE/', $n)) $c = '311811';
  elseif (preg_match('/MOBILE|PUSH/', $t)) $c = '722330';
  elseif (preg_match('/CATER|SHARED KITCHEN/', $t)) $c = '722320';
  elseif (str_contains($t, 'LIQUOR')) $c = '445320';
  elseif (str_contains($t, 'WHOLESALE')) $c = '424490';
  elseif (preg_match('/NUTRI|BIN?ENESTAR|SMOOTHIE|JUICE|COFFEE|CAFE|NEVERIA|PALETER|ICE CREAM|YOGURT|DONUT|SIPS/', $n)) $c = '722515';
  elseif (str_contains($t, 'GROCERY') || preg_match('/GROCER|MARKET|MART\b|TIENDA|SUPERMERCADO/', $n))
    $c = preg_match('/MART\b|FOOD ?& ?LIQ|GAS|MOBIL|\bBP\b|CITGO|SHELL|EXXON|DOLLAR/', $n) ? '445131' : (str_contains($n, 'CARNICERIA') ? '445240' : (str_contains($n, 'FRUTERIA') ? '445230' : '445110'));
  elseif (preg_match('/TACO|TAQUER|PIZZ|CHICK|BEEF|BURGER|SUB\b|SUBS\b|JERK|FISH|WINGS|HOT DOG|EXPRESS|SUBWAY|DOMINO|CHECKERS|MCDONALD|HAROLD/', $n)) $c = '722513';
  else $c = '722511';
  return portal_naics($c);
}
function portal_viols($s) {
  $out = [];
  if (trim((string) $s) === '' || $s === 'NA') return $out;
  foreach (explode(' | ', $s) as $part) {
    if (preg_match('/^\s*(\d+)\.\s*(.*?)(?:\s*-\s*Comments:\s*(.*))?$/s', $part, $m)) $out[] = [(int) $m[1], trim($m[2]), trim($m[3] ?? '')];
    elseif ($out) $out[count($out) - 1][2] .= ' | ' . trim($part);
  }
  return $out;
}
// a place's summary from its facilities (each license's inspections, newest first)
function portal_food_sum(&$e, $fs) {
  usort($fs, fn($a, $b) => strcmp($b['insp'][0][1] ?? '', $a['insp'][0][1] ?? ''));
  $f0 = $fs[0];
  $e['lics'] = array_column($fs, 'lic');
  $e['latest'] = $f0['insp'][0][1]; $e['result'] = $f0['insp'][0][3]; $e['type'] = $f0['type'] ?? ''; $e['n'] = array_sum(array_map(fn($f) => count($f['insp']), $fs));
  // the dates of its failed inspections in the past two years (the map's "Big" for food: failed in the past 24 months)
  $since = date('Y-m-d', strtotime('-2 years')); $fails = [];
  foreach ($fs as $f) foreach ($f['insp'] as $i) if (($i[3] ?? '') === 'Fail' && ($i[1] ?? '') >= $since) $fails[] = $i[1];
  rsort($fails); $e['fails'] = array_values(array_unique($fails));
  $oob = fn($r) => in_array($r, ['Out of Business', 'Business Not Located'], true);
  if (array_filter($fs, fn($f) => !$oob($f['insp'][0][3]))) unset($e['closed']);
  else { $l = max(array_map(fn($f) => $f['insp'][0][1], $fs)); $e['closed'] = (int) substr($l, 5, 2) . '/' . (int) substr($l, 8, 2) . '/' . substr($l, 0, 4); }
}
function portal_build_food(&$log) {
  $FX = ['1401 S CALIFORNIA AVE' => [41.8625197, -87.6956445], '3455-3459 S OGDEN AVE' => [41.85532546, -87.71223775]];
  $fac = []; $st = ['rows' => 0, 'outside' => 0];
  // by map location (some inspections have no ZIP code, or one just outside the map area's)
  portal_rows('4ijn-s7e5', portal_boxes('LOCATION') . " AND {INSPECTION DATE} >= '" . PORTAL_FOOD_SINCE . "T00:00:00'",
    ['INSPECTION ID', 'DBA NAME', 'LICENSE #', 'ADDRESS', 'INSPECTION DATE', 'RESULTS', 'VIOLATIONS', 'LATITUDE', 'LONGITUDE'],
    function ($x) use (&$fac, &$st, $FX) {
      $d = portal_iso($x['INSPECTION DATE']);
      if ($d === '' || $d < PORTAL_FOOD_SINCE) return;
      $a = trim($x['ADDRESS']);
      [$la, $lo] = is_numeric($x['LATITUDE']) ? [(float) $x['LATITUDE'], (float) $x['LONGITUDE']] : ($FX[$a] ?? [null, null]);
      $ca = $la ? portal_ca($la, $lo, true) : null;
      if (!$ca) { $st['outside']++; return; }
      if ($a === '3455-3459 S OGDEN AVE') $a = '3455-3459 W OGDEN AVE';
      $lic = in_array(trim($x['LICENSE #']), ['', '0'], true) ? '0-' . $x['INSPECTION ID'] : trim($x['LICENSE #']);
      $v = portal_viols($x['VIOLATIONS']);
      $f = &$fac[$lic];
      $f['rows'][] = [$x['INSPECTION ID'], $d, $x['INSPECTION TYPE'] ?? '', $x['RESULTS'], count($v)];
      if ($v) $f['v'][$x['INSPECTION ID']] = $v;
      if (!isset($f['d']) || $d > $f['d']) {
        $f['d'] = $d; $f['type'] = $x['FACILITY TYPE'] ?? ''; $f['risk'] = $x['RISK'] ?? ''; $f['addr'] = trim(preg_replace('/\s+/', ' ', preg_replace('/\(.*?\)|\bBLDG\b/', '', strtoupper($a))));
        $f['ll'] = [$la, $lo]; $f['ca'] = $ca;
      }
      foreach ([$x['DBA NAME'], $x['AKA NAME'] ?? ''] as $nm) { $nm = portal_ws($nm); if ($nm !== '' && $nm !== 'NA') $f['names'][$d . '|' . $nm] = $nm; }
      unset($f);
      $st['rows']++;
    }, $log);
  // each license's inspections, newest first, as the popup shows them
  $F = [];
  foreach ($fac as $lic => $f) {
    usort($f['rows'], fn($a, $b) => strcmp($b[1], $a[1]));
    krsort($f['names']); $names = array_values(array_unique($f['names']));
    $F[$lic] = ['lic' => (string) $lic, 'name' => $names[0] ?? '', 'type' => $f['type'], 'risk' => in_array($f['risk'], ['All', ''], true) ? '' : str_replace('Risk ', '', $f['risk']),
      'insp' => $f['rows'], 'v' => $f['v'] ?? new stdClass(), '_names' => $names, '_addr' => $f['addr'], '_ll' => $f['ll'], '_ca' => $f['ca']];
  }
  $strip = fn($f) => array_diff_key($f, ['_names' => 1, '_addr' => 1, '_ll' => 1, '_ca' => 1]);
  $cur = read_json('food.json', []); $used = []; $keep = []; $dropped = 0;
  foreach ($cur['establishments'] ?? [] as $e) {
    $fs = array_values(array_filter(array_map(fn($l) => $F[$l] ?? null, $e['lics'] ?? [])));
    if (!$fs) { $dropped++; continue; }
    foreach ($e['lics'] as $l) $used[$l] = 1;
    portal_food_sum($e, $fs); $keep[] = $e;
  }
  // the Food inspection review list (Greater Lawndale): its places keep their keys; their inspections are updated too
  $rv = json_decode((string) @file_get_contents(PRIVATE_DIR . 'food_review.json'), true) ?: ['candidates' => []];
  $cands = [];
  foreach ($rv['candidates'] as $c) {
    $r = $c['record']; $fs = array_values(array_filter(array_map(fn($l) => $F[$l] ?? null, $r['lics'] ?? array_column($r['facilities'] ?? [], 'lic'))));
    if (!$fs) continue;
    foreach ($fs as $f) $used[$f['lic']] = 1;
    portal_food_sum($r, $fs); $r['facilities'] = array_map(fn($f) => array_diff_key($strip($f), ['v' => 1]), $fs);
    $c['record'] = $r; $c['n'] = $r['n']; $c['result'] = $r['result']; $c['last'] = (int) substr($r['latest'], 5, 2) . '/' . (int) substr($r['latest'], 8, 2) . '/' . substr($r['latest'], 0, 4);
    $cands[] = $c;
  }
  // new places: licenses at the same address under a similar name are one place; joined on the server by license number
  // and in the browser by address and name; one with no match is shown when inspected in the past year and not found out
  // of business (not mobile vendors, and not places named for a person)
  $places = []; $year = date('Y-m-d', strtotime('-1 year'));
  foreach ($F as $lic => $f) {
    if (isset($used[$lic])) continue;
    $k = portal_addr_key($f['_addr']) ?: round($f['_ll'][0], 5) . ',' . round($f['_ll'][1], 5);
    $hit = false;
    foreach ($places[$k] ?? [] as $i => $g) if (max(array_map(fn($a) => max(array_map(fn($b) => portal_sim($a, $b), $g[0]['_names'])), $f['_names'])) >= 0.6) { $places[$k][$i][] = $f; $hit = true; break; }
    if (!$hit) $places[$k][] = [$f];
  }
  $keys = array_flip(array_merge(array_column($keep, 'key'), array_column($cands, 'key')));
  $new = 0; $newShown = 0; $FIRST = array_flip(portal_rules()['FOOD_FIRST']);
  foreach ($places as $gs) foreach ($gs as $fs) {
    usort($fs, fn($a, $b) => strcmp($b['insp'][0][1], $a['insp'][0][1])); $f0 = $fs[0];
    $k = 'FI-' . $f0['lic']; while (isset($keys[$k])) $k .= 'w';
    $keys[$k] = 1;
    $names = array_values(array_unique(array_merge(...array_map(fn($f) => $f['_names'], $fs))));
    $e = ['key' => $k, 'match' => '', 'name' => $names[0], 'address' => $f0['_addr'], 'ca' => $f0['_ca'][0], 'caName' => $f0['_ca'][1], 'lat' => round($f0['_ll'][0], 7), 'lon' => round($f0['_ll'][1], 7),
      'naics' => portal_food_naics($names[0], $f0['type']), 'w' => true];
    if (count($names) > 1) $e['also'] = array_slice($names, 1, 2);
    portal_food_sum($e, $fs);
    $w = preg_split('/\s+/', trim(preg_replace('/[^A-Z ]/', '', strtoupper($names[0]))));
    $biz = preg_match('/GROCER|TAQUER|RESTAURANT|BAKERY|MARKET|FOOD|CAFE|KITCHEN|TAMALES|PIZZ|GRILL|BAR\b|STORE|SHOP|TACOS|DELI|CATER|CORP|INC|LLC|SCHOOL|ACADEMY|CENTER/i', $names[0]);
    $person = !$biz && ((count($w) >= 2 && count($w) <= 4 && isset($FIRST[$w[0]])) || portal_is_person($names[0]));
    if ($e['latest'] >= $year && empty($e['closed']) && !preg_match('/MOBILE|PUSH/i', $f0['type']) && !$person) { $e['new'] = true; $e['active'] = true; $newShown++; }
    $keep[] = $e; $new++;
  }
  // the inspections themselves, with the violations, by license
  $R = [];
  foreach ($F as $lic => $f) $R[portal_hash((string) $lic, 256)][(string) $lic] = $strip($f);
  $through = $F ? max(array_map(fn($f) => $f['insp'][0][1], $F)) : '';
  $md = fn($s) => $s ? (int) substr($s, 5, 2) . '/' . (int) substr($s, 8, 2) . '/' . substr($s, 0, 4) : '';
  portal_stage_file('food', 'food.json', ['source' => 'City of Chicago, Food Inspections (inspections since 7/1/2018)', 'updated' => date('n/j/Y'), 'through' => $md($through), 'since' => '7/1/2018',
    'records_shards' => 256, 'establishments' => $keep]);
  for ($i = 0; $i < 256; $i++) portal_stage_file('food', "food_records/$i.json", ['updated' => date('n/j/Y'), 'licenses' => $R[$i] ?? new stdClass()]);
  portal_stage_file('food', 'food_review.json', ['created' => $rv['created'] ?? '', 'refreshed' => date('n/j/Y'), 'source' => 'City of Chicago, Food Inspections (7/1/2018 through ' . $md($through) . ')', 'candidates' => $cands]);
  $log[] = "{$st['outside']} inspections near the map area were outside the 23 community areas.";
  // the City has published food inspections in more than one dataset; if this one has stopped, say so
  $stale = $through && $through < date('Y-m-d', strtotime('-45 days'));
  return ['lines' => array_merge($stale ? ['Warning: the newest inspection in this dataset is from ' . $md($through) . '. The City may have moved food inspections to another dataset; check data.cityofchicago.org and change its ID in admin/portal.php before accepting.'] : [], [number_format($st['rows']) . ' inspections of ' . number_format(count($F)) . ' licenses in the 23 community areas, through ' . $md($through),
    (count($keep) - $new) . " places already on the map updated ($dropped with no inspection since 7/1/2018 left out)", count($cands) . ' places still on the Food inspection review list',
    "$new new places: $newShown inspected in the past year (shown on their own when no business matches them), the rest only joined to a business there"])];
}

/* ============ Environmental records ============ */
const PORTAL_ENV = ['permits' => 'ir7v-8mc8', 'complaints' => 'fypr-ksnz', 'inspections' => 'i9rk-duva', 'enforcement' => 'yqn4-3th2'];
function portal_env_row($k, $x) {
  $T = fn($s, $n = 300) => portal_ws($s, $n); $md = 'portal_md'; $iso = 'portal_iso';
  if ($k === 'permits') return [$x['APPLICATION ID'], $md($x['ISSUE DATE']), $md($x['EXPIRATION DATE'] ?? ''), $T($x['APPLICATION TYPE'] ?? '', 60), $T($x['APPLICATION SUBTYPE'] ?? '', 60),
    ucwords(strtolower($T($x['STATUS'] ?? '', 20))), $T($x['APPLICATION NAME'] ?? '', 80), $T($x['APPLICANT'] ?? '', 80), $T($x['COMMENT'] ?? '', 200), $iso($x['ISSUE DATE'])];
  if ($k === 'complaints') return [$x['COMPLAINT ID'], $md($x['COMPLAINT DATE']), $T($x['COMPLAINT TYPE'] ?? '', 60), $T($x['COMPLAINT DETAIL'] ?? '', 300), $T($x['RESOLUTION'] ?? '', 120), $md($x['RESOLVED DATE'] ?? ''), $iso($x['COMPLAINT DATE'])];
  if ($k === 'inspections') return [$x['INSPECTION ID'], $md($x['INSPECTION DATE']) ?: $md($x['RESULT DATE'] ?? ''), $T($x['INSPECTION CATEGORY'] ?? '', 60), $T($x['INSPECTION SUB CATEGORY'] ?? '', 70),
    $T($x['INSPECTION NAME'] ?? '', 80), $T($x['RESULT'] ?? '', 120), $md($x['RESULT DATE'] ?? ''), $iso($x['INSPECTION DATE']) ?: $iso($x['RESULT DATE'] ?? '')];
  return [$x['CASE NUMBER'], $md($x['VIOLATION DATE']), $T($x['RESPONDENT'] ?? '', 80), ucwords(strtolower($T($x['CASE TYPE'] ?? '', 50))), $T(preg_replace('/Full Description:\s*/', '', $x['CODE VIOLATION'] ?? ''), 200),
    $T($x['DISPOSITION'] ?? '', 100), ucwords(strtolower($T($x['CASE STATUS'] ?? '', 20))), $T($x['FINE AMOUNT'] ?? '', 20), $T(($x['DOCKET NO.'] ?? '') ?: ($x['TICKET NO.'] ?? ''), 30), $iso($x['VIOLATION DATE'])];
}
function portal_build_env(&$log) {
  $ID = ['permits' => 'APPLICATION ID', 'complaints' => 'COMPLAINT ID', 'inspections' => 'INSPECTION ID', 'enforcement' => 'CASE NUMBER'];
  $DATE = ['permits' => 'ISSUE DATE', 'complaints' => 'COMPLAINT DATE', 'inspections' => 'INSPECTION DATE', 'enforcement' => 'VIOLATION DATE'];
  $ok = fn($n) => !preg_match(portal_re('ENV_NOTEST'), $n) && !portal_is_person($n) && !preg_match(portal_re('ENV_GENERIC'), $n) && strlen(preg_replace('/\W/', '', $n)) >= 3;
  $S = []; $st = 0;
  foreach (PORTAL_ENV as $k => $id) {
    portal_rows($id, portal_boxes('LOCATION'), [$ID[$k], $DATE[$k], 'LATITUDE', 'LONGITUDE', 'ADDRESS'], function ($x) use ($k, &$S, &$st, $ok) {
      if (!is_numeric($x['LATITUDE']) || !is_numeric($x['LONGITUDE'])) return;
      $ca = portal_ca($x['LATITUDE'], $x['LONGITUDE']); if (!$ca) return;
      $a = ($x['ADDRESS'] ?? '') !== '' ? $x['ADDRESS'] : implode(' ', array_filter([$x['STREET NUMBER FROM'] ?? '', $x['DIRECTION'] ?? '', $x['STREET NAME'] ?? '', $x['STREET TYPE'] ?? '']));
      $key = portal_addr_key($a); if ($key === '') return;
      $s = &$S[$key];
      $r = portal_env_row($k, $x); $s['recs'][$k][] = $r; $s['ll'] ??= [(float) $x['LATITUDE'], (float) $x['LONGITUDE']]; $s['ca'] = $ca;
      $s['addr'][strtoupper($a)] = ($s['addr'][strtoupper($a)] ?? 0) + 1;
      if ($k === 'inspections' || $k === 'permits') {
        $nm = portal_ws($x[$k === 'inspections' ? 'INSPECTION NAME' : 'APPLICATION NAME'] ?? '');
        if ($nm !== '' && $ok($nm) && !preg_match('/^\d+\s/', $nm)) { $s['fac'][$nm][0] = ($s['fac'][$nm][0] ?? 0) + 1; $s['fac'][$nm][1] = max($s['fac'][$nm][1] ?? '', end($r)); }
      }
      unset($s); $st++;
    }, $log);
  }
  $env = read_json('env.json', []);
  $cut = date('Y-m-d', strtotime('-5 years'));
  $LIC = [];
  foreach (read_json('businesses.json', []) as $b) { $k = portal_addr_key($b['ADDRESS'] ?? ''); if ($k) $LIC[$k] = 1; }
  // the records already on the map: an address keeps any the City data no longer lists (some had no map location)
  $N = $env['records_shards'] ?? 64; $prev = [];
  for ($i = 0; $i < $N; $i++) foreach ((read_json("env_records/$i.json", [])['sites'] ?? []) as $key => $v) $prev[$key] = $v;
  $oldRec = [];
  $wsites = array_flip($env['wsites'] ?? []); $upd = 0; $add = 0; $left = 0;
  foreach ($S as $key => $s) {
    $out = []; $all = []; $tl = [];   // $tl: the latest date of each kind of record
    foreach ($s['recs'] as $k => $v) {
      if (isset($prev[$key][$k])) {   // with the ones already on the map (by record number), dated for sorting
        $have = array_flip(array_column($v, 0));
        foreach ($prev[$key][$k] as $r) if (!isset($have[$r[0]])) { $r[] = portal_iso($r[1] ?? ''); $v[] = $r; }
      }
      usort($v, fn($a, $b) => strcmp(end($b), end($a))); foreach ($v as $r) if (end($r)) { $all[] = end($r); $tl[$k] = max($tl[$k] ?? '', end($r)); } $out[$k] = array_map(fn($r) => array_slice($r, 0, -1), $v);
    }
    foreach ($prev[$key] ?? [] as $k => $v) if (!isset($out[$k])) { $out[$k] = $v; foreach ($v as $r) if ($d = portal_iso($r[1] ?? '')) { $all[] = $d; $tl[$k] = max($tl[$k] ?? '', $d); } }
    $activeFac = !empty($s['fac']) && $all && max($all) >= $cut;
    if (!isset($env['sites'][$key]) && !isset($LIC[$key]) && !$activeFac) { $left++; continue; }
    arsort($s['addr']);
    $sum = ['addr' => $env['sites'][$key]['addr'] ?? array_key_first($s['addr']), 'n' => array_map('count', $out), 'latest' => $all ? max($all) : '', 'first' => $all ? min($all) : ''];
    if (count($out) > 1 && $tl) $sum['l'] = $tl;   // with more than one kind of record, each kind's latest date (the map filters each kind by it)
    if (isset($env['sites'][$key])) { if (!empty($env['sites'][$key]['w'])) $sum['w'] = 1; $upd++; }
    else { $sum['w'] = 1; $wsites[$key] = 1; $add++;
      if ($activeFac && !isset($LIC[$key])) {   // a facility named on the records, not otherwise on the map
        $rec = array_keys(array_filter($s['fac'], fn($v) => $v[1] >= $cut)) ?: array_keys($s['fac']);
        usort($rec, fn($a, $b) => $s['fac'][$b][0] <=> $s['fac'][$a][0]); $name = $rec[0];
        $max = 300000; foreach ($env['new'] ?? [] as $e) if (preg_match('/^EV-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]);
        $env['new'][] = ['key' => 'EV-' . ($max + 1), 'w' => true, 'site' => $key, 'name' => portal_tidy($name), 'also' => array_slice(array_map('portal_tidy', array_diff(array_keys($s['fac']), [$name])), 0, 4),
          'address' => $sum['addr'], 'zip' => '', 'hood' => $s['ca'][1], 'caName' => $s['ca'][1], 'ca' => $s['ca'][0], 'lat' => round($s['ll'][0], 7), 'lon' => round($s['ll'][1], 7),
          'naics' => portal_naics(portal_est($name)), 'latest' => $sum['latest'], 'active' => $sum['latest'] >= $cut];
      }
    }
    $env['sites'][$key] = $sum;
    $oldRec[$key] = $out;
  }
  // addresses on the map with nothing in the City data now keep what they had
  $kept = 0;
  foreach ($prev as $key => $v) if (!isset($oldRec[$key]) && isset($env['sites'][$key])) { $oldRec[$key] = $v; $kept++; }
  foreach ($env['new'] ?? [] as &$e) if (isset($S[$e['site']]) && ($l = $env['sites'][$e['site']]['latest'] ?? '')) { $e['latest'] = $l; $e['active'] = $l >= $cut; }
  unset($e);
  $env['wsites'] = array_keys($wsites); $env['records_shards'] = 64; $env['updated'] = date('n/j/Y');
  $today = date('Y-m-d'); $lat = array_filter(array_column($env['sites'], 'latest'), fn($d) => $d && $d <= $today); $env['through'] = $lat ? portal_md(substr(max($lat), 5, 2) . '/' . substr(max($lat), 8, 2) . '/' . substr(max($lat), 0, 4)) : ($env['through'] ?? '');
  portal_stage_file('env', 'env.json', $env);
  $P = [];
  foreach ($oldRec as $key => $v) $P[portal_hash($key, 64)][$key] = $v;
  for ($i = 0; $i < 64; $i++) portal_stage_file('env', "env_records/$i.json", ['updated' => $env['updated'], 'sites' => $P[$i] ?? new stdClass()]);
  return ['lines' => [number_format($st) . ' records in the 23 community areas, through ' . $env['through'], "$upd addresses already on the map updated", "$add new addresses (a licensed business or an active facility is there)",
    number_format($left) . ' addresses left out (no licensed business or active facility)', "$kept addresses with no records in the City data now keep the ones they had"]];
}
