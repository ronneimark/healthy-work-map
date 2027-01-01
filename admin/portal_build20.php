<?php
/* Motor carrier registrations (FMCSA) (see admin/portal.php). */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

/* ---------------- Motor carrier registrations (FMCSA Company Census File) ----------------
 * data.transportation.gov's Company Census File (az4n-8mr2): every entity with a USDOT number (trucking and bus companies,
 * and businesses running their own trucks), from the registration (form MCS-150) each must file and update every two years:
 * the physical address, the kind of operation (interstate, or intrastate with or without hazardous materials), for-hire or
 * private, power units, drivers and CDL drivers, cargo carried, mileage, the MC docket number, and any FMCSA safety rating.
 * Kept: active registrations with a physical address in Illinois in the map area's ZIP codes.
 *   - A carrier at an address with a place on the map whose name (or DBA) is like the carrier's joins that place (public).
 *   - A carrier registered under a person's name is skipped: its address is most likely a home.
 *   - Any other carrier (a business name at an address with no place of that name) goes on the team's review list only
 *     (admin/private/fmcsa_team.json, never sent to visitors): many small carriers are owner-operators registered at home, so the
 *     team checks each before it becomes a place.
 * Company officers' names and the review list are kept for the team only, in admin/private/fmcsa_team.json (the files in
 * data/ can be read by anyone). Phone numbers and e-mail are not kept.
 * data/fmcsa.json: {sites: [{key MC-n, dot, match, how, name, dba, address, zip, d: {...}}]}
 * admin/private/fmcsa_team.json: {officers: {dot: [names]}, review: [{dot, name, dba, address, zip, ll, ca, others, d}]} */
define('PORTAL_FMCSA_ID', 'az4n-8mr2');
function portal_fmcsa_base() { return rtrim(getenv('GL_DOT_API_BASE') ?: 'https://data.transportation.gov', '/'); }
const PORTAL_FMCSA_CARGO = ['genfreight' => 'General freight', 'household' => 'Household goods', 'metalsheet' => 'Metal: sheets, coils, rolls', 'motoveh' => 'Motor vehicles',
  'drivetow' => 'Drive away / towaway', 'logpole' => 'Logs, poles, beams, lumber', 'bldgmat' => 'Building materials', 'mobilehome' => 'Mobile homes', 'machlrg' => 'Machinery, large objects',
  'produce' => 'Fresh produce', 'liqgas' => 'Liquids / gases', 'intermodal' => 'Intermodal containers', 'passengers' => 'Passengers', 'oilfield' => 'Oilfield equipment',
  'livestock' => 'Livestock', 'grainfeed' => 'Grain, feed, hay', 'coalcoke' => 'Coal / coke', 'meat' => 'Meat', 'garbage' => 'Garbage, refuse, trash', 'usmail' => 'U.S. mail',
  'chem' => 'Chemicals', 'drybulk' => 'Commodities dry bulk', 'coldfood' => 'Refrigerated food', 'beverages' => 'Beverages', 'paperprod' => 'Paper products', 'utility' => 'Utilities',
  'farmsupp' => 'Agricultural / farm supplies', 'construct' => 'Construction', 'waterwell' => 'Water well', 'cargoothr' => 'Other'];

function portal_build_fmcsa(&$log) {
  @set_time_limit(3600);
  $base = portal_fmcsa_base(); $id = PORTAL_FMCSA_ID;
  $meta = http_get_json("$base/api/views/$id.json");
  $F = []; foreach ($meta['columns'] ?? [] as $c) if (!empty($c['fieldName']) && $c['fieldName'][0] !== ':') $F[$c['fieldName']] = 1;
  foreach (['dot_number', 'legal_name', 'phy_street', 'phy_zip', 'phy_state', 'status_code'] as $need)
    if (!isset($F[$need])) throw new RuntimeException("The FMCSA Company Census File no longer has a \"$need\" column, so its layout has changed.");
  $zips = map_area_zips(); if (!$zips) throw new RuntimeException('The map area has no ZIP codes listed (data/map_area.geojson).');
  $want = ['dot_number', 'legal_name', 'dba_name', 'phy_street', 'phy_city', 'phy_zip', 'carrier_operation', 'classdef', 'business_org_desc', 'power_units', 'truck_units', 'bus_units',
    'total_drivers', 'total_cdl', 'hm_ind', 'mcs150_date', 'mcs150_mileage', 'mcs150_mileage_year', 'add_date', 'safety_rating', 'safety_rating_date', 'review_type', 'review_date',
    'recordable_crash_rate', 'docket1prefix', 'docket1', 'docket1_status_code', 'company_officer_1', 'company_officer_2', 'crgo_cargoothr_desc'];
  foreach (array_keys(PORTAL_FMCSA_CARGO) as $k) $want[] = "crgo_$k";
  $sel = implode(',', array_values(array_filter($want, fn($k) => isset($F[$k]))));
  $where = "phy_state='IL' AND status_code='A' AND (" . implode(' OR ', array_map(fn($z) => "starts_with(phy_zip, '$z')", $zips)) . ')';
  $Z = array_flip($zips);
  [$keyOf, $max, $cur] = portal_keys_from('fmcsa.json', 'MC', 'dot');
  $sites = []; $review = []; $officers = []; $n = 0; $nIn = 0; $person = 0; $kept = 0; $new = 0;
  $iso = function ($s) { $s = preg_replace('/\D/', '', (string) $s); return strlen($s) >= 8 ? substr($s, 0, 4) . '-' . substr($s, 4, 2) . '-' . substr($s, 6, 2) : ''; };
  $int = fn($v) => is_numeric($v) ? (int) $v : 0;
  for ($off = 0; ; $off += 10000) {
    $page = http_get_json("$base/resource/$id.json?" . http_build_query(['$select' => $sel, '$where' => $where, '$order' => 'dot_number', '$limit' => 10000, '$offset' => $off]));
    foreach ($page as $p) {
      $n++;
      $g = fn($k) => is_scalar($p[$k] ?? null) ? trim((string) $p[$k]) : '';
      $zip = substr(preg_replace('/\D/', '', $g('phy_zip')), 0, 5); if (!isset($Z[$zip])) continue;
      $name = portal_ws($g('legal_name'), 200); $dba = portal_ws($g('dba_name'), 200); if ($name === '') continue;
      $nIn++;
      if (portal_is_person($name) && ($dba === '' || portal_is_person($dba))) { $person++; continue; }   // (a person's name: most likely a home address)
      $a = strtoupper(portal_ws($g('phy_street'))); $ak = addr_key(portal_contrib_addr($a));
      $cargo = []; foreach (PORTAL_FMCSA_CARGO as $k => $lab) { $v = strtoupper($g("crgo_$k")); if ($v !== '' && $v !== 'N') $cargo[] = $k === 'cargoothr' && $g('crgo_cargoothr_desc') !== '' ? 'Other: ' . portal_ws($g('crgo_cargoothr_desc'), 60) : $lab; }
      $mc = $g('docket1') !== '' ? trim($g('docket1prefix') . '-' . ltrim($g('docket1'), '0')) : '';
      $d = array_filter([
        'op' => $g('carrier_operation'), 'cls' => portal_ws($g('classdef'), 160), 'org' => portal_ws($g('business_org_desc'), 60),
        'pu' => $int($g('power_units')), 'tu' => $int($g('truck_units')), 'bu' => $int($g('bus_units')), 'dr' => $int($g('total_drivers')), 'cdl' => $int($g('total_cdl')),
        'hm' => strtoupper($g('hm_ind')) === 'Y' ? 1 : 0, 'mcs' => $iso($g('mcs150_date')), 'mi' => $int($g('mcs150_mileage')), 'miY' => $int($g('mcs150_mileage_year')),
        'add' => $iso($g('add_date')), 'rating' => strtoupper($g('safety_rating')), 'ratingD' => $iso($g('safety_rating_date')), 'rev' => portal_ws($g('review_type'), 20), 'revD' => $iso($g('review_date')),
        'crash' => is_numeric($g('recordable_crash_rate')) ? round((float) $g('recordable_crash_rate'), 2) : 0, 'mc' => $mc, 'mcSt' => $mc !== '' ? $g('docket1_status_code') : '',
        'cargo' => $cargo,
      ], fn($v) => $v !== '' && $v !== 0 && $v !== []);
      $dot = $g('dot_number');
      $off = array_values(array_filter([portal_ws($g('company_officer_1'), 80), portal_ws($g('company_officer_2'), 80)])); if ($off) $officers[$dot] = $off;
      [$ids, $how] = portal_places_named($ak, [$name, $dba], false);
      if ($ids) {
        if (isset($keyOf[$dot])) { $key = $keyOf[$dot]; $kept++; } else { $key = 'MC-' . (++$max); $new++; }
        $sites[] = ['key' => $key, 'dot' => $dot, 'match' => $ids, 'how' => $how, 'name' => $name, 'dba' => $dba, 'address' => $a, 'zip' => $zip, 'd' => $d];
      } else {
        $ll = portal_geocode($a); $ca = $ll ? portal_ca($ll[0], $ll[1]) : null;
        if ($ll && !$ca) continue;   // (placed outside the map's community areas)
        $review[] = ['dot' => $dot, 'name' => $name, 'dba' => $dba, 'address' => $a, 'zip' => $zip, 'll' => $ll, 'ca' => $ca ? ucwords(strtolower($ca[1])) : '', 'others' => !empty(portal_places_at()['at'][$ak]) ? count(portal_places_at()['at'][$ak]) : 0, 'd' => $d];
      }
    }
    $got = count($page); unset($page);
    portal_progress(number_format($n) . ' registrations read');
    if ($got < 10000) break;
  }
  if (!$n) throw new RuntimeException('FMCSA sent no active registrations for the map area\'s ZIP codes.');
  usort($sites, fn($p, $q) => strcmp($p['address'] . $p['name'], $q['address'] . $q['name']));
  usort($review, fn($p, $q) => (($q['d']['pu'] ?? 0) <=> ($p['d']['pu'] ?? 0)) ?: strcmp($p['name'], $q['name']));
  portal_stage_file('fmcsa', 'fmcsa.json', ['source' => 'Federal Motor Carrier Safety Administration, Company Census File (data.transportation.gov ' . $id . ')', 'updated' => date('n/j/Y'), 'sites' => $sites]);
  portal_stage_file('fmcsa', 'fmcsa_team.json', ['updated' => date('n/j/Y'), 'officers' => $officers ?: new stdClass(), 'review' => $review]);
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  $fleet = fn($e) => $e['d']['pu'] ?? 0;
  $big = array_values(array_filter($review, fn($e) => $fleet($e) >= 2));
  $log[] = number_format($n) . " active registrations downloaded from FMCSA's Company Census File ($id) for the map area's ZIP codes.";
  $log[] = 'Carriers for the team to review (a business name at an address with no place of that name), largest fleets first:';
  foreach (array_slice($review, 0, 300) as $e) $log[] = '  ' . $e['name'] . ($e['dba'] ? ' (d/b/a ' . $e['dba'] . ')' : '') . ', ' . $e['address'] . ' ' . $e['zip'] . ($e['ca'] ? ' · ' . $e['ca'] : '') . ' · ' . $fleet($e) . ' power unit' . ($fleet($e) === 1 ? '' : 's') . (($e['d']['dr'] ?? 0) ? ', ' . $e['d']['dr'] . ' driver' . ($e['d']['dr'] === 1 ? '' : 's') : '') . ' · USDOT ' . $e['dot'] . ($e['others'] ? ' · other places at this address' : '') . ($fleet($e) <= 1 ? ' · one truck: may be an owner-operator\'s home' : '');
  if (count($review) > 300) $log[] = '  … and ' . number_format(count($review) - 300) . ' more (all are in the file for the team).';
  return ['lines' => [number_format($nIn) . ' active registrations in the map area\'s ZIP codes; ' . number_format($person) . ' registered under a person\'s name skipped (most likely a home address)',
    number_format(count($sites)) . " joined to a place on the map at the same address with a like name ($kept already on the map, $new new" . ($gone ? ", $gone no longer matched" : '') . ')',
    number_format(count($review)) . ' others for the team to review before any becomes a place (' . number_format(count($big)) . ' with two or more power units); listed in the details']];
}

/* ---------------- Jobs and workplaces by ZIP code (IDES, Where Workers Work) ----------------
 * IDES's yearly Where Workers Work report (its ZIP of spreadsheets, or the PDF), read in the browser by assets/www_pdf.js: private-sector jobs covered by
 * unemployment insurance in each Chicago ZIP code by industry sector in March of the report year (Tables 9-16), the same jobs
 * (all industries) in each of the past twenty years (Tables 25-32), and the number of covered establishments in each ZIP code
 * over twenty years (Table 35). IDES publishes only these totals: employer records are confidential under the Unemployment
 * Insurance Act (820 ILCS 405/1900). ZIP codes reported together are keyed "60610,60654"; O'Hare is 60666.
 * Every report uploaded is kept whole, one per year (an upload replaces only its own year), since later reports revise the
 * figures of earlier years. data/ideswww.json: {source, updated, years: [report years], reports: {year: {year, file, updated,
 * sectors, emp: {zip: {all, sector code: jobs or null (withheld)}}, mfg: {zip: {manufacturing subsector: jobs}} (ZIP only), est: {zip: [count per estYears]}, estYears, jobs: {zip:
 * {year: jobs}}, jobYears, problems}}} */
function ideswww_reports($d) {   // the reports in a file, an earlier one-report file included
  if (!is_array($d)) return [];
  if (isset($d['reports']) && is_array($d['reports'])) return $d['reports'];
  if (!empty($d['emp']) && !empty($d['year'])) return [(string) $d['year'] => ['year' => (string) $d['year'], 'file' => '', 'updated' => $d['updated'] ?? '', 'sectors' => $d['sectors'] ?? [],
    'emp' => $d['emp'], 'est' => $d['est'] ?? [], 'estYears' => $d['years'] ?? [], 'jobs' => new stdClass(), 'jobYears' => [], 'problems' => []]];
  return [];
}
function portal_build_ideswww(&$log, $file = null) {
  if (!$file || !is_file($file)) throw new RuntimeException('Choose the Where Workers Work report (the PDF from IDES) to upload.');
  $raw = (string) file_get_contents($file);
  if (str_starts_with($raw, '%PDF-') || str_starts_with($raw, "PK\x03\x04")) throw new RuntimeException('The file reached the server as it is: this page reads it in your browser first. Reload the page and choose the file again.');
  $d = json_decode($raw, true);
  if (!is_array($d) || (empty($d['emp']) && empty($d['jobs']))) throw new RuntimeException('The file has no ZIP code employment tables in it.');
  $zipOk = fn($z) => preg_match('/^60\d{3}(,60\d{3})*$/', (string) $z);
  $yr = fn($y) => preg_match('/^(19|20)\d\d$/', (string) $y);
  $n = fn($x) => is_numeric($x) ? (int) $x : null;
  $emp = []; $jobsAll = 0;
  foreach ((array) ($d['emp'] ?? []) as $z => $row) {
    if (!$zipOk($z) || !is_array($row)) continue;
    $o = []; foreach ($row as $k => $v) if (preg_match('/^(all|\d\d(-\d\d)?)$/', (string) $k)) $o[$k] = $n($v);
    if (!array_key_exists('all', $o)) continue;
    $emp[$z] = $o; $jobsAll += (int) $o['all'];
  }
  $mfg = []; foreach ((array) ($d['mfg'] ?? []) as $z => $row) {   // manufacturing's subsectors (from the ZIP's spreadsheets)
    if (!$zipOk($z) || !is_array($row)) continue;
    $o = []; foreach (array_slice($row, 0, 40, true) as $k => $v) { $k = portal_ws($k, 60); if ($k !== '') $o[$k] = $n($v); }
    if ($o) $mfg[$z] = $o;
  }
  $estYears = array_values(array_filter(array_map('strval', (array) ($d['estYears'] ?? [])), $yr));
  $est = []; foreach ((array) ($d['est'] ?? []) as $z => $v) if ($zipOk($z) && is_array($v) && count($v) === count($estYears)) $est[$z] = array_map($n, array_values($v));
  $jobYears = array_values(array_filter(array_map('strval', (array) ($d['jobYears'] ?? [])), $yr));
  $jobs = []; foreach ((array) ($d['jobs'] ?? []) as $z => $v) if ($zipOk($z) && is_array($v)) { $o = []; foreach ($v as $y => $x) if ($yr($y)) $o[(string) $y] = $n($x); if ($o) $jobs[$z] = $o; }
  $year = $yr($d['year'] ?? '') ? (string) $d['year'] : (string) (end($jobYears) ?: '');
  if (!$year) throw new RuntimeException('The report\'s year could not be read.');
  if (count($emp) + count($jobs) < 20) throw new RuntimeException('Only ' . max(count($emp), count($jobs)) . ' ZIP codes were read from the report, fewer than expected: it may not be the Where Workers Work report, or its layout has changed.');
  $sectors = []; foreach ((array) ($d['sectors'] ?? []) as $k => $v) if (preg_match('/^\d\d(-\d\d)?$/', (string) $k)) $sectors[$k] = portal_ws($v, 80);
  $problems = array_map(fn($p) => portal_ws($p, 100), array_slice((array) ($d['problems'] ?? []), 0, 200));

  $cur = read_json('ideswww.json', []); $reports = ideswww_reports($cur); $had = isset($reports[$year]);
  $reports[$year] = ['year' => $year, 'file' => portal_ws($d['source'] ?? '', 160), 'updated' => date('n/j/Y'), 'sectors' => $sectors ?: new stdClass(), 'emp' => $emp ?: new stdClass(), 'mfg' => $mfg ?: new stdClass(),
    'est' => $est ?: new stdClass(), 'estYears' => $estYears, 'jobs' => $jobs ?: new stdClass(), 'jobYears' => $jobYears, 'problems' => $problems];
  krsort($reports, SORT_STRING);
  portal_stage_file('ideswww', 'ideswww.json', ['source' => 'Illinois Department of Employment Security, Where Workers Work', 'updated' => date('n/j/Y'),
    'years' => array_map('intval', array_keys($reports)), 'reports' => $reports]);

  foreach ($problems as $p) $log[] = 'Not read: ' . $p;
  $noInd = array_values(array_filter(array_keys($jobs), fn($z) => !isset($emp[$z]) && isset($jobs[$z][$year]) && $jobs[$z][$year] !== null));
  $lines = ['The ' . $year . ' report: ' . number_format(count($emp)) . ' Chicago ZIP codes (or groups of them) with private-sector jobs by industry in March ' . $year . ($emp ? ', ' . number_format($jobsAll) . ' jobs in all' : '')];
  if ($mfg) $lines[] = 'Manufacturing broken down into ' . count(reset($mfg)) . ' subsectors for ' . number_format(count($mfg)) . ' ZIP codes';
  if ($jobYears) $lines[] = number_format(count($jobs)) . ' ZIP codes with jobs in each year, ' . reset($jobYears) . '–' . end($jobYears);
  if ($estYears) $lines[] = number_format(count($est)) . ' ZIP codes with the number of workplaces in each year, ' . reset($estYears) . '–' . end($estYears);
  if ($noInd) $lines[] = 'No industry detail for ' . count($noInd) . ' ZIP codes, whose tables in this report could not be read (their pages hold no text, perhaps a picture of the table): ' . implode(', ', $noInd) . '. Their total jobs are still on the map, from the twenty-year tables.';
  if ($problems) $lines[] = count($problems) . ' rows could not be read (listed in Details); they are left out';
  $lines[] = ($had ? 'Replaces the ' . $year . ' report now on the map' : 'Adds ' . $year . ' to the map') . '; reports on the map after this: ' . implode(', ', array_keys($reports));
  return ['lines' => $lines];
}
