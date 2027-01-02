<?php
/* Sources that had no update card (see PORTAL_SOURCES in admin/portal.php):
 *  - OSHA inspections and Wage and Hour cases, from the Department of Labor's Data API (apiprod.dol.gov/v4), which needs
 *    an API key: each download asks for the recent records only and adds them to the file on the map, keeping the rest;
 *  - NLRB petitions, OSHA injury report summaries, Community Development Grants, State lobbying entities, Data Axle and
 *    Mergent, for which no automatic update has been built yet: the team puts the file together by hand and uploads it
 *    on the card, which checks it, shows what changes and keeps the old one when it is accepted.
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

/* ============ the Department of Labor's Data API ============ */
const PORTAL_DOL_KEY_FILE = 'dol_key.json';   // in admin/private/portal/: the team's API key, saved on the Data Updates page
function portal_dol_key() { $k = json_decode((string) @file_get_contents(portal_dir() . PORTAL_DOL_KEY_FILE), true); return is_array($k) ? trim((string) ($k['key'] ?? '')) : ''; }
function portal_dol_save_key($key) {
  $key = trim((string) $key);
  if ($key !== '' && !preg_match('/^[A-Za-z0-9_\-]{20,80}$/', $key)) throw new RuntimeException('That does not look like a DOL Data API key (letters, numbers, - and _ only).');
  if ($key === '') { @unlink(portal_dir() . PORTAL_DOL_KEY_FILE); return; }
  write_json(portal_dir() . PORTAL_DOL_KEY_FILE, ['key' => $key, 'saved' => date('n/j/Y')]);
  @chmod(portal_dir() . PORTAL_DOL_KEY_FILE, 0600);
}
// every row a filter matches, page by page ($filter: the API's filter_object, as a PHP array)
function portal_dol_rows($agency, $endpoint, array $filter, &$log, $what) {
  $key = portal_dol_key();
  if ($key === '') throw new RuntimeException("No DOL Data API key is saved yet: add the team's key on this card (it is free from dataportal.dol.gov). Until then, $what can only be updated by hand.");
  $base = rtrim(getenv('GL_DOL_API_BASE') ?: 'https://apiprod.dol.gov', '/');
  $out = []; $limit = 500;
  for ($offset = 0, $page = 0; $page < 200; $offset += $limit, $page++) {
    $url = "$base/v4/get/$agency/$endpoint/json?" . http_build_query(['X-API-KEY' => $key, 'limit' => $limit, 'offset' => $offset, 'filter_object' => json_encode($filter)]);
    for ($try = 0; ; $try++) {
      $ch = curl_init($url);
      curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
      $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
      if (($code === 429 || $code === 502 || $code === 503 || $code === 504 || $body === false) && $try < 3) { sleep(10 * ($try + 1)); continue; }
      break;
    }
    if ($code === 204 || ($code === 200 && trim((string) $body) === '')) break;   // (no more rows)
    if ($code === 401 || $code === 403) throw new RuntimeException("The Department of Labor's Data API turned the request away (HTTP $code): the saved key may be wrong, or the key has made too many requests; the API asks to wait about an hour.");
    if ($body === false || $code >= 400) throw new RuntimeException("The Department of Labor's Data API did not respond as expected (HTTP $code" . ($err ? ", $err" : '') . ').');
    $v = json_decode((string) $body, true);
    if (!is_array($v)) throw new RuntimeException("The Department of Labor's Data API sent something that is not JSON.");
    $rows = isset($v['data']) && is_array($v['data']) ? $v['data'] : (array_is_list($v) ? $v : []);
    foreach ($rows as $r) if (is_array($r)) $out[] = $r;
    portal_progress(number_format(count($out)) . " $what so far");
    if (count($rows) < $limit) break;
    usleep(500000);
  }
  $log[] = number_format(count($out)) . " $what from the DOL Data API ($agency/$endpoint).";
  return $out;
}
function portal_dol_day($s) { $s = trim((string) $s); if ($s === '') return ''; $d = portal_iso_any($s); return $d ?: (preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $m) ? $m[1] : ''); }
function portal_dol_num($v) { return is_numeric($v) ? 0 + $v : (float) preg_replace('/[^\d.\-]/', '', (string) $v); }

/* Placing a record by its address: the site already on the map at the address, or a new site where the address can be
   placed (admin/portal_build2.php's geocoder) inside the map's community areas; null when it can't be placed there */
function portal_dol_place(array &$sites, array &$byAddr, $address, $prefix, &$max, $listKey) {
  $ak = portal_addr_key($address);
  if ($ak !== '' && isset($byAddr[$ak])) return $byAddr[$ak];
  $ll = portal_geocode($address); if (!$ll) return null;
  $ca = portal_ca($ll[0], $ll[1]); if (!$ca || !in_array($ca[0], WIDER_COMMUNITY_AREAS, true)) return null;
  $sites[] = ['key' => $prefix . '-' . (++$max), 'match' => '', 'address' => strtoupper(portal_ws($address)), 'hood' => $ca[1], 'caName' => $ca[1], 'ca' => $ca[0],
    'lat' => round($ll[0], 6), 'lon' => round($ll[1], 6), 'latest' => '', $listKey => [], 'outside' => !in_array($ca[0], COMMUNITY_AREAS, true), 'active' => true, '_new' => 1];
  $i = count($sites) - 1; if ($ak !== '') $byAddr[$ak] = $i;
  return $i;
}
function portal_dol_index(array $sites) { $by = []; foreach ($sites as $i => $s) { $ak = portal_addr_key($s['address'] ?? ''); if ($ak !== '' && !isset($by[$ak])) $by[$ak] = $i; } return $by; }
function portal_dol_maxkey(array $sites, $prefix) { $m = 0; foreach ($sites as $s) if (preg_match('/^' . $prefix . '-(\d+)$/', (string) ($s['key'] ?? ''), $x)) $m = max($m, (int) $x[1]); return $m; }

/* ============ OSHA inspections ============ */
function portal_build_osha(&$log) {
  $cur = read_json('osha.json', []); $sites = $cur['sites'] ?? [];
  if (!$sites) throw new RuntimeException('There is no osha.json on the map to add to.');
  $latest = ''; foreach ($sites as $s) foreach ($s['insp'] ?? [] as $i) if (($i['d'] ?? '') > $latest) $latest = $i['d'];
  $since = date('Y-m-d', strtotime(($latest ?: date('Y-m-d')) . ' -18 months'));
  $rows = portal_dol_rows('OSHA', 'inspection', ['and' => [['field' => 'site_state', 'operator' => 'eq', 'value' => 'IL'],
    ['field' => 'site_city', 'operator' => 'in', 'value' => ['CHICAGO', 'CICERO']], ['field' => 'open_date', 'operator' => 'gt', 'value' => $since]]], $log, 'OSHA inspections');
  $ins = []; foreach ($rows as $r) { $n = preg_replace('/\D/', '', (string) ($r['activity_nr'] ?? '')); if ($n !== '') $ins[$n] = $r; }
  // their citations: counted by kind, with the penalties as issued and as they stand now
  $V = [];
  foreach (array_chunk(array_keys($ins), 100) as $chunk) {
    foreach (portal_dol_rows('OSHA', 'violation', ['and' => [['field' => 'activity_nr', 'operator' => 'in', 'value' => array_map('strval', $chunk)]]], $log, 'OSHA citations') as $v) {
      if (strtoupper((string) ($v['delete_flag'] ?? '')) === 'X') continue;
      $n = preg_replace('/\D/', '', (string) ($v['activity_nr'] ?? '')); if (!isset($ins[$n])) continue;
      $t = strtoupper(substr((string) ($v['viol_type'] ?? ''), 0, 1)) ?: 'O';
      $V[$n]['v'][$t] = ($V[$n]['v'][$t] ?? 0) + 1;
      $V[$n]['p'] = ($V[$n]['p'] ?? 0) + portal_dol_num($v['current_penalty'] ?? 0);
      $V[$n]['ip'] = ($V[$n]['ip'] ?? 0) + portal_dol_num($v['initial_penalty'] ?? 0);
    }
  }
  $byAddr = portal_dol_index($sites); $max = portal_dol_maxkey($sites, 'OS');
  $where = []; foreach ($sites as $si => $s) foreach ($s['insp'] ?? [] as $ii => $i) $where[$i['n']] = [$si, $ii];
  $st = ['updated' => 0, 'same' => 0, 'added' => 0, 'new sites' => 0, 'not placed' => 0]; $unplaced = [];
  foreach ($ins as $n => $r) {
    $n = (string) $n;   // (PHP turns a numeric key into a number)
    $e = portal_ws($r['estab_name'] ?? '', 200); $pw = $e !== '' && portal_is_person($e);
    $rec = array_filter(['n' => $n, 'd' => portal_dol_day($r['open_date'] ?? ''), 't' => strtoupper((string) ($r['insp_type'] ?? '')), 's' => strtoupper((string) ($r['insp_scope'] ?? '')),
      'k' => strtoupper((string) ($r['safety_hlth'] ?? '')), 'c' => portal_dol_day($r['close_case_date'] ?? ''), 'v' => $V[$n]['v'] ?? null,
      'p' => isset($V[$n]['p']) && $V[$n]['p'] > 0 ? round($V[$n]['p'], 2) : null, 'ip' => isset($V[$n]['ip']) && $V[$n]['ip'] > 0 ? round($V[$n]['ip'], 2) : null,
      'e' => $pw ? '' : $e, 'pw' => $pw ? 1 : null, 'x' => preg_replace('/\D/', '', (string) ($r['naics_code'] ?? '')),
      'u' => in_array(strtoupper((string) ($r['union_status'] ?? '')), ['Y', 'A'], true) ? 1 : null, 'g' => in_array(strtoupper((string) ($r['owner_type'] ?? '')), ['B', 'C', 'D'], true) ? strtoupper($r['owner_type']) : null],
      fn($x) => $x !== null && $x !== '');
    if (empty($rec['d'])) continue;
    if (isset($where[$n])) {   // already on the map: brought up to date (closed, penalized, contested since)
      [$si, $ii] = $where[$n];
      if ($sites[$si]['insp'][$ii] == $rec) { $st['same']++; continue; }
      $sites[$si]['insp'][$ii] = $rec; $sites[$si]['_touched'] = 1; $st['updated']++; continue;
    }
    $addr = portal_ws(($r['site_address'] ?? ''));
    $si = $addr !== '' ? portal_dol_place($sites, $byAddr, $addr, 'OS', $max, 'insp') : null;
    if ($si === null) { $st['not placed']++; $unplaced[] = ($pw ? 'an employer named for a person' : ($e ?: $n)) . ' (' . $addr . ', ' . ucfirst(strtolower((string) ($r['site_city'] ?? ''))) . ')'; continue; }
    if (!empty($sites[$si]['_new'])) { if (empty($sites[$si]['insp'])) $st['new sites']++; } else $st['added']++;
    $sites[$si]['insp'][] = $rec; $sites[$si]['_touched'] = 1; $where[$n] = [$si, count($sites[$si]['insp']) - 1];
  }
  // the sites that changed: their latest inspection, worst citation, penalties, name and industry (from the latest inspection)
  $rank = ['W' => 4, 'R' => 3, 'S' => 2, 'O' => 1, 'U' => 1];
  foreach ($sites as &$s) {
    if (empty($s['_touched'])) continue;
    usort($s['insp'], fn($a, $b) => strcmp($b['d'] ?? '', $a['d'] ?? ''));
    $s['latest'] = $s['insp'][0]['d'] ?? $s['latest'] ?? '';
    $w = ''; $pen = 0; foreach ($s['insp'] as $i) { foreach (array_keys($i['v'] ?? []) as $t) if (($rank[$t] ?? 0) > ($rank[$w] ?? 0)) $w = $t; $pen += $i['p'] ?? 0; }
    if ($w) $s['worst'] = $w; if ($pen) $s['pen'] = round($pen, 2);
    if (!empty($s['_new']) || empty($s['name'])) { $top = array_values(array_filter($s['insp'], fn($i) => !empty($i['e'])))[0] ?? null;
      if ($top) $s['name'] = portal_tidy($top['e']); elseif (!empty($s['insp'][0]['pw'])) $s['pw'] = 1;
      $x = $s['insp'][0]['x'] ?? ''; if ($x !== '') $s['naics'] = portal_naics($x); }
    if ($s['latest'] >= date('Y-m-d', strtotime('-10 years'))) $s['active'] = true;
    unset($s['_touched'], $s['_new']);
  }
  unset($s);
  $cur['sites'] = $sites; $cur['updated'] = date('n/j/Y');
  portal_stage_file('osha', 'osha.json', $cur);
  if ($unplaced) $log[] = 'Not placed (outside the 23 community areas, or an address the map could not place): ' . implode('; ', array_slice($unplaced, 0, 60)) . (count($unplaced) > 60 ? '; and ' . (count($unplaced) - 60) . ' more' : '') . '.';
  return ['lines' => [number_format(count($ins)) . ' inspections in Chicago and Cicero opened since ' . date('n/j/Y', strtotime($since)) . ' (18 months before the latest one on the map).',
    "{$st['updated']} already on the map brought up to date, {$st['same']} unchanged; {$st['added']} new ones added to places already on the map, {$st['new sites']} new places; {$st['not placed']} not placed (outside the map's community areas, or an address that couldn't be placed: see Details).",
    number_format(count($sites)) . ' places with OSHA inspections in the file.']];
}

/* ============ Wage and Hour cases ============ */
function portal_build_whd(&$log) {
  $cur = read_json('whd.json', []); $sites = $cur['sites'] ?? [];
  if (!$sites) throw new RuntimeException('There is no whd.json on the map to add to.');
  $latest = ''; foreach ($sites as $s) foreach ($s['cases'] ?? [] as $c) if (($c['d'] ?? '') > $latest) $latest = $c['d'];
  $since = date('Y-m-d', strtotime(($latest ?: date('Y-m-d')) . ' -12 months'));
  $rows = portal_dol_rows('WHD', 'enforcement', ['and' => [['field' => 'st_cd', 'operator' => 'eq', 'value' => 'IL'],
    ['field' => 'cty_nm', 'operator' => 'in', 'value' => ['CHICAGO', 'Chicago', 'CICERO', 'Cicero']], ['field' => 'findings_end_date', 'operator' => 'gt', 'value' => $since]]], $log, 'Wage and Hour cases');
  $byAddr = portal_dol_index($sites); $max = portal_dol_maxkey($sites, 'WH');
  $where = []; foreach ($sites as $si => $s) foreach ($s['cases'] ?? [] as $ci => $c) $where[$c['n']] = [$si, $ci];
  $st = ['updated' => 0, 'same' => 0, 'added' => 0, 'new sites' => 0, 'not placed' => 0]; $unplaced = []; $seen = [];
  foreach ($rows as $r) {
    $n = preg_replace('/\D/', '', (string) ($r['case_id'] ?? '')); if ($n === '' || isset($seen[$n])) continue; $seen[$n] = 1;
    // the laws with violations, the civil money penalties of all of them, and the FLSA's details
    $laws = []; $cmp = 0;
    foreach ($r as $f => $val) {
      if (preg_match('/^([a-z0-9]+(?:_cl|_smw14)?)_violtn_cnt$/', $f, $m) && $m[1] !== 'case' && portal_dol_num($val) > 0) $laws[strtoupper($m[1])] = (int) portal_dol_num($val);
      if (preg_match('/_cmp_assd_amt$/', $f)) $cmp += portal_dol_num($val);
    }
    $e = portal_ws($r['trade_nm'] ?? '', 200); $legal = portal_ws($r['legal_name'] ?? '', 200);
    $rep = strtoupper(trim((string) ($r['flsa_repeat_violator'] ?? '')));
    $rec = array_filter(['n' => $n, 's' => portal_dol_day($r['findings_start_date'] ?? ''), 'd' => portal_dol_day($r['findings_end_date'] ?? ''),
      'e' => $e ?: $legal, 'legal' => $legal !== '' && $e !== '' && portal_norm($legal) !== portal_norm($e) ? $legal : null, 'x' => preg_replace('/\D/', '', (string) ($r['naic_cd'] ?? '')),
      'v' => (int) portal_dol_num($r['case_violtn_cnt'] ?? 0) ?: null, 'l' => $laws ?: null, 'ev' => (int) portal_dol_num($r['ee_violtd_cnt'] ?? 0) ?: null,
      'ea' => (int) portal_dol_num($r['ee_atp_cnt'] ?? 0) ?: null, 'bw' => round(portal_dol_num($r['bw_atp_amt'] ?? 0), 2) ?: null,
      'mw' => round(portal_dol_num($r['flsa_mw_bw_atp_amt'] ?? 0), 2) ?: null, 'ot' => round(portal_dol_num($r['flsa_ot_bw_atp_amt'] ?? 0), 2) ?: null,
      'cmp' => round($cmp, 2) ?: null, 'rep' => $rep !== '' && $rep !== 'N' && $rep !== '0' ? 1 : null, 'minors' => (int) portal_dol_num($r['flsa_cl_minor_cnt'] ?? 0) ?: null],
      fn($x) => $x !== null && $x !== '');
    if (empty($rec['d'])) continue;
    if (isset($where[$n])) { [$si, $ci] = $where[$n]; if ($sites[$si]['cases'][$ci] == $rec) { $st['same']++; continue; } $sites[$si]['cases'][$ci] = $rec; $sites[$si]['_touched'] = 1; $st['updated']++; continue; }
    $addr = portal_ws($r['street_addr_1_txt'] ?? '');
    $si = $addr !== '' ? portal_dol_place($sites, $byAddr, $addr, 'WH', $max, 'cases') : null;
    if ($si === null) { $st['not placed']++; $unplaced[] = ($rec['e'] ?? $n) . ' (' . $addr . ', ' . ucfirst(strtolower((string) ($r['cty_nm'] ?? ''))) . ')'; continue; }
    if (!empty($sites[$si]['_new'])) { if (empty($sites[$si]['cases'])) $st['new sites']++; } else $st['added']++;
    $sites[$si]['cases'][] = $rec; $sites[$si]['_touched'] = 1; $where[$n] = [$si, count($sites[$si]['cases']) - 1];
  }
  foreach ($sites as &$s) {
    if (empty($s['_touched'])) continue;
    usort($s['cases'], fn($a, $b) => strcmp($b['d'] ?? '', $a['d'] ?? ''));
    $s['latest'] = $s['cases'][0]['d'] ?? $s['latest'] ?? '';
    if (!empty($s['_new']) || empty($s['name'])) { $s['name'] = portal_tidy($s['cases'][0]['e'] ?? ''); $x = $s['cases'][0]['x'] ?? ''; if ($x !== '') $s['naics'] = portal_naics($x); }
    if ($s['latest'] >= date('Y-m-d', strtotime('-10 years'))) $s['active'] = true;
    unset($s['_touched'], $s['_new']);
  }
  unset($s);
  $through = ''; foreach ($sites as $s) foreach ($s['cases'] ?? [] as $c) if (($c['d'] ?? '') > $through) $through = $c['d'];
  $cur['sites'] = $sites; $cur['updated'] = date('n/j/Y'); if ($through) $cur['through'] = date('n/j/Y', strtotime($through));
  portal_stage_file('whd', 'whd.json', $cur);
  if ($unplaced) $log[] = 'Not placed (outside the 23 community areas, or an address the map could not place): ' . implode('; ', array_slice($unplaced, 0, 60)) . (count($unplaced) > 60 ? '; and ' . (count($unplaced) - 60) . ' more' : '') . '.';
  return ['lines' => [number_format(count($seen)) . ' cases in Chicago and Cicero concluded since ' . date('n/j/Y', strtotime($since)) . ' (a year before the latest one on the map).',
    "{$st['updated']} already on the map brought up to date, {$st['same']} unchanged; {$st['added']} new ones added to places already on the map, {$st['new sites']} new places; {$st['not placed']} not placed (outside the map's community areas, or an address that couldn't be placed: see Details).",
    number_format(count($sites)) . ' places with Wage and Hour cases in the file.']];
}

/* ============ who publishes each source: its level of government (or a private company) and the agency, named on its
   card so that agencies with like names at different levels (the U.S. and Illinois Departments of Labor) aren't confused ============ */
const PORTAL_LEVELS = ['city' => 'City of Chicago', 'county' => 'Cook County', 'state' => 'State of Illinois', 'fed' => 'Federal', 'private' => 'Private company (licensed)'];
const PORTAL_AGENCY = [
  'contracts' => ['city', 'City of Chicago Department of Procurement Services'], 'cert' => ['city', 'City of Chicago Department of Procurement Services (certification and compliance)'],
  'pay' => ['city', 'City of Chicago Department of Finance (Comptroller)'], 'food' => ['city', 'Chicago Department of Public Health (food protection)'],
  'env' => ['city', 'Chicago Department of Public Health (environmental permitting and inspections)'], 'asb' => ['city', 'Chicago Department of Public Health (environmental permitting and inspections)'],
  'sbif' => ['city', 'City of Chicago Department of Planning and Development'], 'tif' => ['city', 'City of Chicago Department of Planning and Development'],
  'tifworks' => ['city', 'City of Chicago Department of Planning and Development'], 'nof' => ['city', 'City of Chicago Department of Planning and Development'],
  'pta' => ['county', 'Cook County Assessor\'s Office (incentive classes; listed by the City of Chicago Department of Planning and Development)'], 'cdg' => ['city', 'City of Chicago Department of Planning and Development'],
  'owners' => ['city', 'City of Chicago Department of Business Affairs and Consumer Protection'], 'wards' => ['city', 'Chicago City Council (ward offices)'],
  'bldg' => ['city', 'City of Chicago Department of Buildings and Department of Administrative Hearings'], 'permits' => ['city', 'City of Chicago Department of Buildings'],
  'sr311' => ['city', 'City of Chicago Office of Emergency Management and Communications (311 City Services)'], 'lobby' => ['city', 'City of Chicago Board of Ethics'],
  'county' => ['county', 'Cook County Office of the Chief Procurement Officer'], 'county_awards' => ['county', 'Cook County Office of the Chief Procurement Officer'],
  'parcels' => ['county', 'Cook County Assessor\'s Office'], 'taxex' => ['county', 'Cook County Assessor\'s Office'], 'cityland' => ['city', 'City of Chicago Department of Planning and Development'], 'citysvc' => ['city', 'Chicago Fire Department, Chicago Police Department, Chicago Public Schools, Chicago Public Library, Chicago Park District, Department of Family and Support Services and Department of Public Health'], 'delinq' => ['county', 'Cook County Clerk\'s Office'],
  'warn' => ['state', 'Illinois Department of Commerce and Economic Opportunity (Illinois workNet)'], 'idfpr' => ['state', 'Illinois Department of Financial and Professional Regulation'],
  'stgrants' => ['state', 'Governor\'s Office of Management and Budget (Catalog of State Financial Assistance, GATA)'], 'stcontracts' => ['state', 'Illinois Office of the Comptroller'], 'dtla' => ['state', 'Illinois Department of Labor (Fair Labor Standards Division)'], 'idphnh' => ['state', 'Illinois Department of Public Health (Office of Health Care Regulation)'], 'dceoca' => ['state', 'Illinois Department of Commerce and Economic Opportunity (Corporate Accountability)'], 'edge' => ['state', 'Illinois Department of Commerce and Economic Opportunity (EDGE tax credits)'], 'ihrc' => ['state', 'Illinois Human Rights Commission'], 'iwcc' => ['state', 'Illinois Workers\' Compensation Commission'], 'irs' => ['federal', 'Internal Revenue Service'], 'idoldebar' => ['state', 'Illinois Department of Labor (Conciliation and Mediation Division)'], 'idolpea' => ['state', 'Illinois Department of Labor (Fair Labor Standards Division)'],
  'pol' => ['state', 'Illinois State Board of Elections'], 'slobby' => ['state', 'Illinois Secretary of State (Index Department)'],
  'osha' => ['fed', 'U.S. Department of Labor, Occupational Safety and Health Administration (OSHA)'], 'ita' => ['fed', 'U.S. Department of Labor, Occupational Safety and Health Administration (OSHA)'],
  'itac' => ['fed', 'U.S. Department of Labor, Occupational Safety and Health Administration (OSHA)'], 'sir' => ['fed', 'U.S. Department of Labor, Occupational Safety and Health Administration (OSHA)'],
  'whd' => ['fed', 'U.S. Department of Labor, Wage and Hour Division'], 'visa' => ['fed', 'U.S. Department of Labor, Office of Foreign Labor Certification'],
  'lm20' => ['fed', 'U.S. Department of Labor, Office of Labor-Management Standards (through Labor Data)'], 'nlrb' => ['fed', 'National Labor Relations Board'],
  'echo' => ['fed', 'U.S. Environmental Protection Agency'], 'tri' => ['fed', 'U.S. Environmental Protection Agency'], 'ppp' => ['fed', 'U.S. Small Business Administration'],
  'usasp' => ['fed', 'U.S. Department of the Treasury (USAspending.gov)'], 'census' => ['fed', 'U.S. Census Bureau'], 'districts' => ['fed', 'U.S. Census Bureau (TIGERweb); Cook County GIS (Cook County Clerk, elections); Open States; congress-legislators'], 'ideswww' => ['state', 'Illinois Department of Employment Security (Economic Information and Analysis Division)'], 'fmcsa' => ['fed', 'U.S. Department of Transportation, Federal Motor Carrier Safety Administration'], 'fedc' => ['fed', 'Federal Election Commission'],
  'axle' => ['private', 'Data Axle (Reference Solutions)'], 'mergent' => ['private', 'Mergent Intellect (Dun & Bradstreet)'],
];

/* ============ updated by hand: a replacement file, checked before it goes on the map ============ */
// [file, the list in it, what its entries are, their key prefix ('' for none)]
const PORTAL_MANUAL = ['nlrb' => ['nlrb.json', 'establishments', 'places with petitions', 'NL'], 'ita' => ['ita.json', 'sites', 'establishments', 'IT'],
  'cdg' => ['cdg.json', 'grants', 'grant recipients', 'CD'], 'slobby' => ['slobby.json', 'sites', 'places', 'SL'],
  'axle' => ['axle.json', 'employers', 'Data Axle employers', ''], 'mergent' => ['mergent.json', 'info', 'businesses with Mergent records', '']];
function portal_manual_replace($src, $file) {
  [$name, $list, $what, $prefix] = PORTAL_MANUAL[$src];
  $file = is_array($file) ? ($file[0] ?? '') : $file;
  if (!$file || !is_file($file)) throw new RuntimeException("Choose the new $name to upload.");
  $raw = (string) file_get_contents($file);
  if (str_starts_with($raw, "\x1f\x8b")) $raw = (string) gzdecode($raw);
  $j = json_decode($raw, true);
  if (!is_array($j)) throw new RuntimeException("The file is not JSON ($name is a JSON file: " . json_last_error_msg() . ').');
  if (empty($j[$list]) || !is_array($j[$list])) throw new RuntimeException("The file has no \"$list\" list, so it isn't a $name like the one on the map (check that it is the right file).");
  $items = $j[$list]; $n = count($items);
  if ($prefix !== '') {
    $bad = 0; foreach ($items as $x) if (!is_array($x) || !preg_match('/^' . $prefix . '-\d+$/', (string) ($x['key'] ?? ''))) $bad++;
    if ($bad) throw new RuntimeException("$bad of the file's $n entries have no key like $prefix-123, which the map uses to tell them apart. Keep the keys the entries had (new ones get the next numbers).");
  }
  $cur = read_json($name, []); $was = is_array($cur[$list] ?? null) ? count($cur[$list]) : 0;
  $lines = ["A replacement $name with " . number_format($n) . " $what (on the map now: " . number_format($was) . ').'];
  if ($prefix !== '') {
    $old = []; foreach ($cur[$list] ?? [] as $x) $old[$x['key'] ?? ''] = 1;
    $now = []; foreach ($items as $x) $now[$x['key']] = 1;
    $lines[] = number_format(count(array_diff_key($now, $old))) . ' new, ' . number_format(count(array_diff_key($old, $now))) . ' no longer in the file, ' . number_format(count(array_intersect_key($now, $old))) . ' kept.';
  }
  $when = $j['updated'] ?? $j['imported'] ?? ''; $lines[] = 'The file says it was ' . ($when !== '' ? "updated $when" : 'not dated (it has no "updated" date)') . (!empty($j['source']) ? '; source: ' . portal_ws($j['source'], 400) : '') . '.';
  if ($was && $n < $was * 0.5) $lines[] = 'Note: the new file has less than half as many entries as the one on the map. Check that nothing was left out before accepting it.';
  portal_stage_file($src, $name, $j);
  return ['lines' => $lines];
}
function portal_build_nlrb(&$log, $file = null) { return portal_manual_replace('nlrb', $file); }
function portal_build_ita(&$log, $file = null) { return portal_manual_replace('ita', $file); }
function portal_build_cdg(&$log, $file = null) { return portal_manual_replace('cdg', $file); }
function portal_build_slobby(&$log, $file = null) { return portal_manual_replace('slobby', $file); }
function portal_build_axle(&$log, $file = null) { return portal_manual_replace('axle', $file); }
function portal_build_mergent(&$log, $file = null) { return portal_manual_replace('mergent', $file); }
