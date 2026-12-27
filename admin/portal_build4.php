<?php
/* Greater Lawndale Healthy Work Map - refreshing the building violations, the Administrative Hearings building cases and
 * the City lobbyists (admin/sources.php), and adding OSHA injury report case details from OSHA's files.
 *
 * Building violations and hearing cases are kept only at addresses where a place already is on the map: a City license,
 * a Data Axle or Mergent listing, or a place added from a public source. An address whose only places are Data Axle or
 * Mergent listings keeps their names (data.php shows visitors the name and address alone, never the listing).
 * Lobbyists are joined to a place only when they give the place's address as theirs and their employer has the place's
 * name. Each address or organization keeps the key (BV-…, LB-…) it had, so edits to the places made from them stay.
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

const PORTAL_BLDG_ID = '22u3-xenr';   // Building Violations (Department of Buildings)
const PORTAL_ORD_ID = '6br9-quuz';    // Ordinance Violations (Department of Administrative Hearings)
const PORTAL_LOBBY_ID = 'tq3e-t5yq';  // Lobbyist Data - Lobbyists (Board of Ethics)

// the places on the map, by address: id => [name, other names, kind], plus each Data Axle or Mergent listing's location
function portal_places_at() {
  static $P = null;
  if ($P !== null) return $P;
  $P = ['at' => [], 'll' => []];
  foreach (map_records(false, true) as $id => $r) {   // (with the records the map puts on another place: data joins to those too)
    if (($r['akey'] ?? '') === '') continue;
    $P['at'][$r['akey']][$id] = [$r['name'], trim(($r['legal'] ?? '') . ' ' . ($r['others'] ?? ''))];
  }
  foreach ([read_json('axle.json', [])['employers'] ?? [], read_json('mergent_added.json', [])['employers'] ?? []] as $list)
    foreach ($list as $r) {
      $id = ($r['ACCOUNT NUMBER'] ?? '') . '-' . ($r['SITE NUMBER'] ?? '');
      if (is_numeric($r['LATITUDE'] ?? '') && is_numeric($r['LONGITUDE'] ?? '')) $P['ll'][$id] = [(float) $r['LATITUDE'], (float) $r['LONGITUDE']];
    }
  return $P;
}
// a date as Y-m-d, allowing a hearing scheduled up to two years ahead; blank for none or nonsense (years like 1110 or 5112)
function portal_bv_iso($s) {
  return preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', (string) $s, $m) && $m[3] >= 1990 && $m[3] <= date('Y') + 2 ? sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]) : '';
}
function portal_bv_money($s) { return (int) round((float) preg_replace('/[^0-9.]/', '', (string) $s)); }
// a place of its own for an address or organization whose only places are Data Axle or Mergent listings
function portal_bv_own(&$e, $ids, $at) {
  $P = portal_places_at();
  if (!$ids || array_filter($ids, fn($i) => !preg_match('/^(DA|MG)-/', $i))) return;
  $ll = null; foreach ($ids as $i) if (isset($P['ll'][$i])) { $ll = $P['ll'][$i]; break; }
  if (!$ll) return;
  $ca = portal_ca($ll[0], $ll[1], true) ?: ['', ''];
  $e['own'] = 1; $e['names'] = [];
  foreach ($ids as $i) $e['names'][$i] = $at[$i][0] ?? '';
  $e += ['lat' => round($ll[0], 6), 'lon' => round($ll[1], 6), 'ca' => $ca[0], 'caName' => $ca[1], 'hood' => $ca[1]];
}

/* ---------------- building violations and Administrative Hearings cases ---------------- */
function portal_build_bldg(&$log) {
  $P = portal_places_at();
  $cur = read_json('bldg.json', []);
  $keyOf = []; $max = 0;
  foreach ($cur['sites'] ?? [] as $e) { $keyOf[$e['address']] = $e['key']; if (preg_match('/^BV-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]); }
  $A = []; $O = []; $CODES = []; $OCODES = []; $n = ['viol' => 0, 'violIn' => 0, 'ord' => 0, 'ordIn' => 0]; $st = [];
  $up = fn($a) => strtoupper(portal_ws($a));
  // the violations, at addresses with a place on the map
  portal_rows(PORTAL_BLDG_ID, portal_boxes('LOCATION'), ['VIOLATION DATE', 'VIOLATION CODE', 'INSPECTION NUMBER', 'ADDRESS', 'LATITUDE', 'LONGITUDE'],
    function ($x) use (&$A, &$CODES, &$n, &$st, $P, $up) {
      $n['viol']++;
      if (!portal_ca($x['LATITUDE'], $x['LONGITUDE'])) return;
      $n['violIn']++;
      $a = $up($x['ADDRESS']); $k = addr_key($a); if ($k === '' || empty($P['at'][$k])) return;
      $c = portal_ws($x['VIOLATION CODE']);
      if ($c !== '' && !isset($CODES[$c])) $CODES[$c] = [portal_ws($x['VIOLATION DESCRIPTION'] ?? '', 300), portal_ws($x['VIOLATION ORDINANCE'] ?? '', 600)];
      $loc = portal_ws($x['VIOLATION LOCATION'] ?? '', 120); if (preg_match('/^[\d\s:]*$|^OTHER\s*:?\s*:?\s*OTHER$/i', $loc)) $loc = '';
      $s = ucwords(strtolower(portal_ws($x['VIOLATION STATUS'] ?? ''))); $st[$s] = ($st[$s] ?? 0) + 1;
      $A[$a]['k'] = $k;
      $A[$a]['i'][$x['INSPECTION NUMBER']][] = [portal_bv_iso($x['VIOLATION DATE']), portal_ws($x['INSPECTION STATUS'] ?? ''), portal_ws($x['INSPECTION CATEGORY'] ?? ''), portal_ws($x['DEPARTMENT BUREAU'] ?? ''),
        [$c, portal_ws($x['VIOLATION STATUS'] ?? ''), portal_bv_iso($x['VIOLATION STATUS DATE'] ?? ''), $loc, portal_ws($x['VIOLATION INSPECTOR COMMENTS'] ?? '', 1500), $x['ID'] ?? '']];
    }, $log);
  // the hearing cases, at the same kind of address
  portal_rows(PORTAL_ORD_ID, portal_boxes('LOCATION'), ['DOCKET NUMBER', 'HEARING DATE', 'CASE DISPOSITION', 'VIOLATION CODE', 'ADDRESS', 'LATITUDE', 'LONGITUDE'],
    function ($x) use (&$O, &$A, &$OCODES, &$n, $P, $up) {
      $n['ord']++;
      if (!portal_ca($x['LATITUDE'], $x['LONGITUDE'])) return;
      $n['ordIn']++;
      $a = $up($x['ADDRESS']); $k = addr_key($a); if ($k === '' || empty($P['at'][$k])) return;
      $c = portal_ws($x['VIOLATION CODE']);
      if ($c !== '' && !isset($OCODES[$c])) $OCODES[$c] = portal_ws($x['VIOLATION DESCRIPTION'] ?? '', 300);
      $A[$a]['k'] = $k;
      $dk = portal_ws($x['DOCKET NUMBER']) ?: portal_ws($x['NOV NUMBER'] ?? '');
      $O[$a][$dk][] = [portal_bv_iso($x['VIOLATION DATE'] ?? ''), portal_bv_iso($x['HEARING DATE']), portal_ws($x['CASE DISPOSITION']), portal_bv_money($x['IMPOSED FINE'] ?? ''), portal_bv_money($x['ADMIN COSTS'] ?? ''),
        $c, portal_ws($x['RESPONDENTS'] ?? '', 1000), portal_ws($x['NOV NUMBER'] ?? '')];
    }, $log);
  $sites = []; $R = []; $RC = []; $new = 0; $kept = 0; $vtot = 0; $ctot = 0; $vd = []; $hd = [];
  $today = date('Y-m-d');
  foreach ($A as $a => $g) {
    $ids = array_keys($P['at'][$g['k']]);
    $insp = []; $rows = [];
    foreach ($g['i'] ?? [] as $num => $vs) {
      usort($vs, fn($p, $q) => strcmp($q[0], $p[0]));
      $v0 = $vs[0];
      $insp[] = [$v0[0], (string) $num, $v0[1], $v0[2], $v0[3], count($vs)];
      $rows[] = array_map(fn($v) => $v[4], $vs);
      $vtot += count($vs);
    }
    $ord = array_keys($insp); usort($ord, fn($p, $q) => strcmp($insp[$q][0] . $insp[$q][1], $insp[$p][0] . $insp[$p][1]));
    $insp = array_map(fn($i) => $insp[$i], $ord); $rows = array_map(fn($i) => $rows[$i], $ord);
    $cases = []; $rc = [];
    foreach ($O[$a] ?? [] as $dk => $vs) {
      $hs = []; $codes = []; $resp = []; $nov = []; $vds = [];
      foreach ($vs as $v) {
        $hs[$v[1] . '|' . $v[2] . '|' . $v[3] . '|' . $v[4]] = [$v[1], $v[2], $v[3], $v[4]];
        if ($v[5] !== '' && !in_array($v[5], $codes, true)) $codes[] = $v[5];
        foreach (explode('|', $v[6]) as $t) { $t = portal_ws($t); if ($t !== '' && !in_array($t, $resp, true)) $resp[] = $t; }
        if ($v[7] !== '' && !in_array($v[7], $nov, true)) $nov[] = $v[7];
        if ($v[0] !== '') $vds[] = $v[0];
      }
      $hs = array_values($hs); usort($hs, fn($p, $q) => strcmp($p[0] . $p[1], $q[0] . $q[1]));
      $fin = $hs ? end($hs) : ['', '', 0, 0];
      $first = $vds ? min($vds) : '';
      $cases[] = [$first, (string) $dk, $fin[0], $fin[1], $fin[2], $fin[3], count($codes)];
      $rc[] = ['r' => $resp, 'nov' => $nov, 'h' => $hs, 'v' => $codes];
      if ($first !== '' && $first <= $today) $vd[] = $first;
      foreach ($hs as $h) if ($h[0] !== '' && $h[0] <= $today) $hd[] = $h[0];
      $ctot++;
    }
    $ord = array_keys($cases); usort($ord, fn($p, $q) => strcmp(($cases[$q][2] ?: $cases[$q][0]) . $cases[$q][1], ($cases[$p][2] ?: $cases[$p][0]) . $cases[$p][1]));
    $cases = array_map(fn($i) => $cases[$i], $ord); $rc = array_map(fn($i) => $rc[$i], $ord);
    if (isset($keyOf[$a])) { $key = $keyOf[$a]; $kept++; } else { $key = 'BV-' . (++$max); $new++; }
    $e = ['key' => $key, 'match' => $ids, 'address' => $a, 'insp' => $insp];
    if ($cases) $e['cases'] = $cases;
    portal_bv_own($e, $ids, $P['at'][$g['k']]);
    $dates = array_merge(array_column($insp, 0), array_column($cases, 0), array_column($cases, 2));
    $e['_l'] = max(array_filter($dates, fn($d) => $d !== '' && $d <= $today) ?: ['']);
    $sites[] = $e; $R[$key] = $rows; if ($rc) $RC[$key] = $rc;
  }
  usort($sites, fn($p, $q) => strcmp($q['_l'], $p['_l']) ?: strcmp($p['address'], $q['address']));
  foreach ($sites as &$e) unset($e['_l']); unset($e);
  $vdates = []; foreach ($sites as $e) foreach ($e['insp'] as $i) if ($i[0] !== '' && $i[0] <= $today) $vdates[] = $i[0];
  arsort($st);
  $status = implode(', ', array_map(fn($k, $v) => strtolower($k ?: 'no status') . ' ' . number_format($v), array_keys($st), $st));
  $out = ['source' => 'City of Chicago, Department of Buildings: Building Violations (Chicago Data Portal)', 'updated' => date('n/j/Y'),
    'status' => 'of every status (' . implode(', ', array_map(fn($k) => strtolower($k ?: 'none given'), array_keys($st))) . ')',
    'range' => $vdates ? [min($vdates), max($vdates)] : ($cur['range'] ?? ['', '']),
    'count' => ['rows' => $n['viol'], 'inArea' => $n['violIn'], 'addrInArea' => count($A)],
    'ord' => ['source' => 'City of Chicago, Department of Administrative Hearings: Ordinance Violations (Chicago Data Portal)', 'rows' => $n['ord'], 'inArea' => $n['ordIn'],
      'range' => $vd ? [min($vd), max($vd)] : ($cur['ord']['range'] ?? ['', '']), 'hearings' => $hd ? [min($hd), max($hd)] : ($cur['ord']['hearings'] ?? ['', ''])],
    'sites' => $sites];
  portal_stage_file('bldg', 'bldg.json', $out);
  portal_stage_file('bldg', 'bldg_rows.json', ['updated' => $out['updated'], 'codes' => $CODES ?: new stdClass(), 'sites' => $R ?: new stdClass(), 'ocodes' => $OCODES ?: new stdClass(), 'cases' => $RC ?: new stdClass()]);
  $own = count(array_filter($sites, fn($e) => !empty($e['own'])));
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  return ['lines' => [number_format($n['violIn']) . ' building violations in the map area; ' . number_format($vtot) . ' of them at addresses with a place on the map (' . $status . ')',
    number_format($n['ordIn']) . ' Administrative Hearings rows in the map area; ' . number_format($ctot) . ' cases at addresses with a place on the map',
    number_format(count($sites)) . " addresses in all ($kept already on the map, $new new" . ($gone ? ", $gone no longer with any violation or case" : '') . "), $own of them where the only places are Data Axle or Mergent listings",
    'Violations dated ' . ($out['range'][0] ? portal_md(substr($out['range'][0], 5, 2) . '/' . substr($out['range'][0], 8, 2) . '/' . substr($out['range'][0], 0, 4)) : '—') . ' to ' . ($out['range'][1] ? portal_md(substr($out['range'][1], 5, 2) . '/' . substr($out['range'][1], 8, 2) . '/' . substr($out['range'][1], 0, 4)) : '—')]];
}

/* ---------------- City lobbyists ---------------- */
function portal_build_lobby(&$log) {
  $P = portal_places_at();
  $cur = read_json('lobby.json', []);
  // an organization keeps its key when it is on any of the same places as before
  $keyById = []; $max = 0; $used = [];
  foreach ($cur['sites'] ?? [] as $e) { foreach ($e['match'] as $id) $keyById[$id][] = $e['key']; if (preg_match('/^LB-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]); }
  $G = []; $n = 0; $years = []; $emps = [];
  portal_rows(PORTAL_LOBBY_ID, '', ['YEAR', 'LOBBYIST_ID', 'EMPLOYER_NAME', 'ADDRESS_1', 'CITY'], function ($x) use (&$G, &$n, &$years, &$emps, $P) {
    $n++; $years[$x['YEAR']] = 1; $emps[$x['EMPLOYER_ID'] ?? ''] = 1;
    if (strtoupper(portal_ws($x['CITY'])) !== 'CHICAGO') return;
    $k = addr_key(str_replace('.', '', $x['ADDRESS_1'])); if ($k === '' || empty($P['at'][$k])) return;
    $emp = portal_ws($x['EMPLOYER_NAME']); if ($emp === '') return;
    $m = [];
    foreach ($P['at'][$k] as $id => [$name, $others]) {
      $best = 0; foreach (array_filter([$name, $others]) as $nm) $best = max($best, portal_sim($emp, $nm));
      if ($best >= 0.7) $m[] = $id;
    }
    if (!$m) return;
    sort($m); $g = &$G[implode(' ', $m)];
    $g['m'] = $m; $g['names'][$emp] = ($g['names'][$emp] ?? 0) + 1; $g['y'][$x['YEAR']][$x['LOBBYIST_ID']] = 1; $g['rows'][] = $x;
    unset($g);
  }, $log);
  $sites = []; $new = 0; $kept = 0;
  foreach ($G as $mk => $g) {
    arsort($g['names']); $names = array_keys($g['names']);
    ksort($g['y']); $y = array_map('count', $g['y']);
    $L = [];
    $rows = $g['rows']; usort($rows, fn($p, $q) => strcmp($p['YEAR'], $q['YEAR']));
    foreach ($rows as $x) {
      $f = fn($c) => portal_ws($x[$c] ?? '');
      $id = $f('LOBBYIST_ID');
      $L[$id] ??= ['id' => $id, 'reg' => []];
      $city = trim(implode(' ', array_filter([$f('CITY'), $f('STATE'), $f('ZIP')])));
      $L[$id] = array_merge($L[$id], ['name' => implode(' ', array_filter([$f('SALUTATION'), $f('FIRST_NAME'), $f('MIDDLE_INITIAL'), $f('LAST_NAME'), $f('SUFFIX')])),
        'addr' => implode(', ', array_filter([$f('ADDRESS_1'), $f('ADDRESS_2'), $city, in_array($f('COUNTRY'), ['', 'United States'], true) ? '' : $f('COUNTRY')])),
        'email' => $f('EMAIL'), 'phone' => $f('PHONE'), 'fax' => $f('FAX')]);
      $L[$id]['reg'][] = [$f('YEAR'), $f('CREATED_DATE'), $f('EMPLOYER_NAME'), $f('EMPLOYER_ID')];
    }
    $L = array_values($L);
    usort($L, fn($p, $q) => (max(array_column($q['reg'], 0)) <=> max(array_column($p['reg'], 0))) ?: strcmp(substr(strrchr(' ' . $p['name'], ' '), 1), substr(strrchr(' ' . $q['name'], ' '), 1)));
    $key = null;
    foreach ($g['m'] as $id) { foreach ($keyById[$id] ?? [] as $k) if (!isset($used[$k])) { $key = $k; break 2; } }
    if ($key) $kept++; else { $key = 'LB-' . (++$max); $new++; }
    $used[$key] = 1;
    $e = ['key' => $key, 'match' => $g['m'], 'employer' => $names[0], 'also' => array_slice($names, 1, 5), 'y' => $y, 'latest' => (string) max(array_keys($y)), 'lob' => $L];
    $at = []; foreach ($g['m'] as $id) foreach ($P['at'] as $list) if (isset($list[$id])) { $at[$id] = $list[$id]; break; }
    portal_bv_own($e, $g['m'], $at);
    if (!empty($e['own'])) $e['address'] = (string) (map_records()[$g['m'][0]]['address'] ?? '');
    $sites[] = $e;
  }
  usort($sites, fn($p, $q) => strcmp($q['latest'], $p['latest']) ?: strcmp($p['employer'], $q['employer']));
  ksort($years);
  $out = ['source' => 'City of Chicago, Board of Ethics: Lobbyist Data - Lobbyists (Chicago Data Portal)', 'updated' => date('n/j/Y'),
    'years' => $years ? [(string) array_key_first($years), (string) array_key_last($years)] : ($cur['years'] ?? ['', '']), 'count' => ['rows' => $n, 'employers' => count($emps)], 'sites' => $sites];
  portal_stage_file('lobby', 'lobby.json', $out);
  $places = count(array_unique(array_merge([], ...array_column($sites, 'match'))));
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  return ['lines' => [number_format($n) . ' lobbyist registrations, ' . implode(' to ', $out['years']),
    count($sites) . " organizations whose own lobbyists give a place's address and name, on $places places ($kept already on the map, $new new" . ($gone ? ", $gone no longer matched" : '') . ')']];
}

/* ---------------- OSHA injury report case details (uploaded) ----------------
 * OSHA publishes the case details (Forms 300 and 301) as one CSV a year at osha.gov/Establishment-Specific-Injury-and-Illness-Data;
 * an administrator uploads the year's file (whole, or cut down to Chicago). Each case joins the establishment's report for
 * that year by OSHA's establishment ID; a year with no report in the data is listed on its own. */
const PORTAL_ITAC_COLS = ['case_number', 'date_of_incident', 'incident_outcome', 'dafw_num_away', 'djtr_num_tr', 'type_of_incident', 'time_started_work', 'time_of_incident', 'time_unknown', 'date_of_death',
  'job_description', 'soc_code', 'soc_description', 'soc_probability', 'new_incident_location', 'new_nar_before_incident', 'new_nar_what_happened', 'new_nar_injury_illness', 'new_nar_object_substance', 'new_incident_description',
  'nature_title_pred', 'part_title_pred', 'event_title_pred', 'source_title_pred', 'sec_source_title_pred', 'unexpected_naics_soc_combo', 'date_submitted', 'id'];
function portal_itac_date($s) {
  $s = trim((string) $s);
  if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $s, $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
  if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) return "$m[1]-$m[2]-$m[3]";
  $M = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];
  if (preg_match('/^(\d{2})([A-Z]{3})(\d{2,4})/i', $s, $m) && isset($M[strtoupper($m[2])])) return sprintf('%04d-%02d-%02d', strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3], $M[strtoupper($m[2])], $m[1]);
  return $s;
}
function portal_build_itac(&$log, $file = null) {
  if (!$file || !is_file($file)) throw new RuntimeException('Choose the case detail file (CSV) from OSHA to upload.');
  $ita = read_json('ita.json', []); $rowsAll = read_json('ita_rows.json', []);
  $cols = $rowsAll['cols'] ?? []; $ie = array_search('establishment_id', $cols, true); $iy = array_search('year_filing_for', $cols, true);
  if ($ie === false || $iy === false) throw new RuntimeException('The OSHA injury reports on the map have no establishment IDs to join the cases to.');
  $sid = []; foreach ($rowsAll['rows'] ?? [] as $id => $v) $sid[$v[$ie] . '|' . $v[$iy]] = (string) $id;
  $siteOf = []; $estSite = [];
  foreach ($ita['sites'] ?? [] as $s) foreach ($s['y'] as $x) $siteOf[(string) $x[9]] = $s['key'];
  foreach ($sid as $k => $id) if (isset($siteOf[$id])) $estSite[explode('|', $k)[0]] = $siteOf[$id];
  $cur = read_json('ita_cases.json', ['cols' => PORTAL_ITAC_COLS, 'rows' => []]);
  $out = []; $yearsIn = []; $n = 0; $joined = 0; $xc = [];
  $fh = fopen($file, 'r'); if (!$fh) throw new RuntimeException("The uploaded file couldn't be read.");
  $head = fgetcsv($fh); if (!$head) throw new RuntimeException('The uploaded file is empty.');
  $head = array_map(fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $head);
  if (!in_array('establishment_id', $head, true) || !in_array('case_number', $head, true)) throw new RuntimeException("This doesn't look like OSHA's case detail file: it has no establishment_id or case_number column.");
  while (($r = fgetcsv($fh)) !== false) {
    if (count($r) < count($head)) $r = array_pad($r, count($head), '');
    $x = array_combine($head, array_slice($r, 0, count($head)));
    $n++;
    $yr = trim($x['year_filing_for'] ?? '') ?: trim($x['year_of_filing'] ?? '');
    if ($yr === '') continue;
    $yearsIn[$yr] = 1;
    $est = trim($x['establishment_id']);
    $id = $sid[$est . '|' . $yr] ?? null;
    if ($id === null || !isset($siteOf[$id])) {
      if (!isset($estSite[$est])) continue;
      $id = "C$est-$yr"; $xc[$id] = [$estSite[$est], (int) $yr];
    }
    if (($x['date_submitted'] ?? '') === '') $x['date_submitted'] = $x['created_timestamp'] ?? '';
    $v = [];
    foreach (PORTAL_ITAC_COLS as $c) {
      $val = trim(trim((string) ($x[$c] ?? '')), '"');
      if ($val !== '' && !mb_check_encoding($val, 'UTF-8')) $val = mb_convert_encoding($val, 'UTF-8', 'Windows-1252');   // (OSHA's files are not all UTF-8)
      if ($c === 'date_of_incident' || $c === 'date_of_death' || $c === 'date_submitted') $val = $val === '' ? '' : portal_itac_date($val);
      if (($c === 'time_started_work' || $c === 'time_of_incident') && preg_match('/^\d{2}:\d{2}\.\d$/', $val)) $val = '';   // times that lost their hours in a spreadsheet
      if (($c === 'dafw_num_away' || $c === 'djtr_num_tr') && is_numeric($val)) $val = (int) $val;
      if (in_array($val, ['NA', 'N A', 'N/A'], true)) $val = '';
      $v[] = $val;
    }
    $out[$id][] = $v; $joined++;
  }
  fclose($fh);
  if (!$yearsIn) throw new RuntimeException('No cases with a filing year were found in the file.');
  // the file replaces the cases of the years it has; the other years stay
  $rows = [];
  foreach ($cur['rows'] ?? [] as $id => $list) {
    $y = preg_match('/^C\d+-(\d{4})$/', $id, $m) ? $m[1] : null;
    if ($y === null) foreach ($rowsAll['rows'] ?? [] as $rid => $rv) if ((string) $rid === (string) $id) { $y = (string) $rv[$iy]; break; }
    if ($y !== null && isset($yearsIn[$y])) continue;
    $rows[$id] = $list;
  }
  foreach ($out as $id => $list) { usort($list, fn($p, $q) => strcmp($p[1] . $p[0], $q[1] . $q[0])); $rows[$id] = $list; }
  // the counts on the reports, and the years with cases but no report
  $prevX = [];
  foreach ($ita['sites'] as &$s) {
    foreach ($s['xc'] ?? [] as $e) if (!isset($yearsIn[(string) $e[0]])) $prevX[$s['key']][] = $e;
    unset($s['xc']);
    foreach ($s['y'] as &$x) { $x = array_slice(array_pad($x, 10, ''), 0, 10); if (isset($rows[(string) $x[9]])) $x[] = count($rows[(string) $x[9]]); }
    unset($x);
  }
  unset($s);
  $byKey = []; foreach ($ita['sites'] as $i => $s) $byKey[$s['key']] = $i;
  foreach ($prevX as $k => $list) foreach ($list as $e) $ita['sites'][$byKey[$k]]['xc'][] = $e;
  foreach ($xc as $id => [$k, $y]) if (isset($byKey[$k])) $ita['sites'][$byKey[$k]]['xc'][] = [$y, $id, count($rows[$id])];
  foreach ($ita['sites'] as &$s) { if (!empty($s['xc'])) usort($s['xc'], fn($p, $q) => $q[0] <=> $p[0]); portal_empty_obj($s); } unset($s);
  portal_stage_file('itac', 'ita.json', $ita);
  ksort($yearsIn);
  $ys = array_unique(array_merge(array_map('trim', explode(',', preg_replace('/\s+to\s+/', ',', (string) ($cur['years'] ?? '')))), array_map('strval', array_keys($yearsIn))));
  $ys = array_values(array_filter($ys, fn($y) => preg_match('/^\d{4}$/', $y))); sort($ys);
  $ita['updated'] = $ita['updated'] ?? date('n/j/Y');
  portal_stage_file('itac', 'ita_cases.json', ['updated' => date('n/j/Y'), 'years' => $ys ? $ys[0] . ' to ' . end($ys) : '', 'cols' => PORTAL_ITAC_COLS, 'rows' => $rows ?: new stdClass()]);
  return ['lines' => [number_format($n) . ' cases in the file, for ' . implode(', ', array_keys($yearsIn)),
    number_format($joined) . ' of them at ' . number_format(count($out)) . ' establishment reports on the map (' . count($xc) . ' for a year with no report in the data)',
    'The cases already on the map for other years are kept: ' . number_format(array_sum(array_map('count', $rows)) - $joined) . ' cases']];
}

/* ---------------- Ward offices: each ward's alderperson ----------------
 * The City's Ward Offices dataset: the alderperson, the ward office's address, phone, email and website, for all 50 wards.
 * The map shows the alderperson with each ward in the Map tab and in a ward's popup. */
const PORTAL_WARDS_ID = 'htai-wnw4';
function portal_build_wards(&$log) {
  $cur = read_json('wards.json', []); $out = []; $n = 0;
  portal_rows(PORTAL_WARDS_ID, '', ['WARD'], function ($x) use (&$out, &$n) {
    $n++;
    $g = function (...$keys) use ($x) {   // a column by any of its names (the dataset has used a few)
      foreach ($x as $k => $v) { $kk = strtoupper(preg_replace('/[^A-Za-z]/', '', $k)); foreach ($keys as $want) if ($kk === $want) return portal_ws($v); }
      return ''; };
    $w = (string) (int) $g('WARD'); if ($w === '0') return;
    $name = $g('ALDERMAN', 'ALDERPERSON', 'ALDERWOMAN', 'NAME');
    $name = preg_replace('/^\s*(Ald\.?|Alderman|Alderperson|Alderwoman)\s+/i', '', $name);
    $addr = implode(', ', array_filter([$g('ADDRESS', 'WARDOFFICEADDRESS'), trim($g('CITY') . ' ' . $g('STATE') . ' ' . $g('ZIPCODE', 'ZIP'))]));
    $web = $g('WEBSITE', 'WEBSITEURL');
    if (preg_match('/^https?:\/\//i', $web) !== 1 && $web !== '') $web = (preg_match('/^www\./i', $web) ? 'https://' : '') . $web;
    // where the ward office is (the City services card uses it to put the office on the map)
    $ll = null; foreach ($x as $v) if (is_string($v) && preg_match('/POINT \(([-\d.]+) ([-\d.]+)\)/', $v, $m)) { $ll = [round((float) $m[2], 6), round((float) $m[1], 6)]; break; }
    if (!$ll && is_numeric($g('LATITUDE')) && is_numeric($g('LONGITUDE'))) $ll = [round((float) $g('LATITUDE'), 6), round((float) $g('LONGITUDE'), 6)];
    $out[$w] = array_filter(['name' => $name, 'address' => $addr, 'phone' => $g('WARDPHONE', 'PHONE'), 'email' => $g('EMAIL'), 'website' => preg_match('/^https?:\/\//i', $web) ? $web : '',
      'cityhall' => implode(', ', array_filter([$g('CITYHALLADDRESS'), $g('CITYHALLPHONE')])), 'lat' => $ll[0] ?? null, 'lon' => $ll[1] ?? null]);
  }, $log);
  if (count($out) < 40) throw new RuntimeException('The Ward Offices dataset had only ' . count($out) . ' wards; nothing was changed.');
  ksort($out, SORT_NUMERIC);
  portal_stage_file('wards', 'wards.json', ['source' => 'City of Chicago, Ward Offices (Chicago Data Portal)', 'updated' => date('n/j/Y'), 'wards' => $out]);
  $changed = 0; foreach ($out as $w => $o) if (($cur['wards'][$w]['name'] ?? '') !== ($o['name'] ?? '')) $changed++;
  return ['lines' => [count($out) . ' wards with their alderperson' . (isset($cur['wards']) ? ", $changed with a new name" : '')]];
}
