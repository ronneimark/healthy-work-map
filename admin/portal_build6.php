<?php
/* Federal sources the server downloads itself (no file to upload): EPA facility compliance (ECHO), Paycheck Protection
 * Program loans (SBA) and federal contracts and grants (USAspending). Each reads the agency's national file or API, keeps
 * only what is in the map area, and joins it to places already on the map. */

// a file from the web to disk, with progress; returns the path. $what names it in messages.
function portal_fetch_file($url, $dest, $what, $post = null) {
  if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0755, true);
  $fh = fopen($dest, 'wb'); if (!$fh) throw new RuntimeException("The server couldn't save the $what download.");
  $ch = curl_init($url);
  $last = 0;
  curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 60, CURLOPT_TIMEOUT => 3000, CURLOPT_FAILONERROR => true,
    CURLOPT_USERAGENT => 'WorkplaceRecord/1.0 (workerpowerforhealth.com)', CURLOPT_NOPROGRESS => false,
    CURLOPT_PROGRESSFUNCTION => function ($c, $dlTotal, $dl) use (&$last, $what) {
      if ($dl - $last > 20e6) { $last = $dl; portal_progress("$what: " . number_format($dl / 1e6) . ($dlTotal > 0 ? ' of ' . number_format($dlTotal / 1e6) : '') . ' MB downloaded'); }
      return 0; }]);
  if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $post); }
  $ok = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
  curl_close($ch); fclose($fh);
  if (!$ok || $code >= 400) { @unlink($dest); throw new RuntimeException("The $what download failed (HTTP $code" . ($err ? ": $err" : '') . ") from $url"); }
  return $dest;
}
// JSON from a web API (GET, or POST of a JSON body)
function portal_api_json($url, $body = null, $what = 'the API') {
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 300, CURLOPT_USERAGENT => 'WorkplaceRecord/1.0 (workerpowerforhealth.com)',
    CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  $out = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
  $v = is_string($out) ? json_decode($out, true) : null;
  if ($out === false || $code >= 400) {
    $msg = is_array($v) ? ($v['detail'] ?? $v['message'] ?? json_encode($v)) : substr((string) $out, 0, 300);
    throw new RuntimeException("$what did not respond as expected (HTTP $code" . ($err ? ": $err" : '') . '): ' . (is_string($msg) ? $msg : json_encode($msg)));
  }
  if (!is_array($v)) throw new RuntimeException("$what returned something that is not JSON.");
  return $v;
}
// a CSV's header row as UPPER_CASE names => position; pick a column by name patterns
function portal_csv_head($h) { $m = []; foreach ($h as $i => $c) { $c = strtoupper(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c))); if ($c !== '' && !isset($m[$c])) $m[$c] = $i; } return $m; }
function portal_csv_pick($m, array $res, $need, $what, $file) {
  foreach ($res as $re) foreach ($m as $c => $i) if (preg_match($re, $c)) return $i;
  if ($need) throw new RuntimeException("The $file has no column for $what (its columns: " . implode(', ', array_slice(array_keys($m), 0, 60)) . '). Its layout may have changed.');
  return null;
}
// the places at an address whose names are like one of $names; or, with $all, every place there when none is
function portal_places_named($akey, array $names, $all = false) {
  $P = portal_places_at();
  if ($akey === '' || empty($P['at'][$akey])) return [[], ''];
  $m = [];
  foreach ($P['at'][$akey] as $id => [$name, $others]) {
    foreach (array_filter($names) as $x) foreach (array_filter([$name, $others]) as $y) if (portal_cert_sim($x, $y) >= 0.7) { $m[] = $id; continue 3; }
  }
  if ($m) return [$m, 'name'];
  return $all ? [array_keys($P['at'][$akey]), 'addr'] : [[], ''];
}
function portal_iso_any($s) {
  $s = trim((string) $s);
  if (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $s, $m)) return "$m[1]-$m[2]-$m[3]";
  if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $s, $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
  return '';
}
// keys kept from one update to the next: by a stable ID of the source's own, else new
function portal_keys_from($file, $prefix, $idField) {
  $cur = read_json($file, []); $keyOf = []; $max = 0;
  foreach ($cur['sites'] ?? [] as $e) { if (isset($e[$idField])) $keyOf[$e[$idField]] = $e['key']; if (preg_match('/^' . $prefix . '-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]); }
  return [$keyOf, $max, $cur];
}

/* ---------------- EPA facility compliance (ECHO Exporter) ----------------
 * echo.epa.gov/files/echodownloads/echo_exporter.zip: one row for each of the 1.5 million facilities EPA and the states
 * regulate, with its programs (air, water, hazardous waste, drinking water, TRI, greenhouse gases), inspections, informal and
 * formal enforcement actions, penalties and compliance status. Kept: facilities in Chicago in the 23 community areas at an
 * address with a place on the map. A facility is joined to the places there whose names are like its name; if none is, to
 * every place at the address (like building violations). data/echo.json: {sites: [{key EP-n, frs, match, how (name|addr),
 * name, address, d: {...}}]}. */
define('PORTAL_ECHO_URL', getenv('GL_ECHO_URL') ?: 'https://echo.epa.gov/files/echodownloads/echo_exporter.zip');   // (the environment variable is for testing)
function portal_build_echo(&$log) {
  @set_time_limit(3600);
  $zip = portal_fetch_file(PORTAL_ECHO_URL, portal_dir('cache-echo') . 'echo_exporter.zip', 'EPA ECHO Exporter');
  try {
    if (!class_exists('ZipArchive')) throw new RuntimeException('This server cannot open .zip files, which the ECHO download needs.');
    $z = new ZipArchive(); if ($z->open($zip) !== true) throw new RuntimeException("The ECHO download couldn't be opened as a zip file.");
    $name = null; for ($i = 0; $i < $z->numFiles; $i++) { $n = $z->getNameIndex($i); if (preg_match('/\.csv$/i', $n) && ($name === null || $z->statIndex($i)['size'] > $z->statName($name)['size'])) $name = $n; }
    if (!$name) throw new RuntimeException('The ECHO download has no CSV file in it.');
    $asOf = ($st = $z->statName($name)) && !empty($st['mtime']) ? date('Y-m-d', $st['mtime']) : '';   // (the date EPA wrote the file: its compliance statuses are as of then)
    $fh = $z->getStream($name);
    $H = portal_csv_head(fgetcsv($fh) ?: []);
    $f = 'ECHO Exporter';
    $c = [
      'frs' => portal_csv_pick($H, ['/^REGISTRY_ID$/'], true, 'the FRS ID', $f), 'name' => portal_csv_pick($H, ['/^FAC_NAME$/'], true, 'the facility name', $f),
      'street' => portal_csv_pick($H, ['/^FAC_STREET$/'], true, 'the street', $f), 'city' => portal_csv_pick($H, ['/^FAC_CITY$/'], true, 'the city', $f),
      'state' => portal_csv_pick($H, ['/^FAC_STATE$/'], true, 'the state', $f), 'lat' => portal_csv_pick($H, ['/^FAC_LAT$/'], true, 'the latitude', $f), 'lon' => portal_csv_pick($H, ['/^FAC_LONG$/'], true, 'the longitude', $f),
      'zip' => portal_csv_pick($H, ['/^FAC_ZIP$/'], false, '', $f),
      'active' => portal_csv_pick($H, ['/^FAC_ACTIVE_FLAG$/'], false, '', $f), 'major' => portal_csv_pick($H, ['/^FAC_MAJOR_FLAG$/'], false, '', $f),
      'insp' => portal_csv_pick($H, ['/^FAC_INSPECTION_COUNT$/'], false, '', $f), 'lastInsp' => portal_csv_pick($H, ['/^FAC_DATE_LAST_INSPECTION$/'], false, '', $f),
      'inf' => portal_csv_pick($H, ['/^FAC_INFORMAL_COUNT$/'], false, '', $f), 'lastInf' => portal_csv_pick($H, ['/^FAC_DATE_LAST_INFORMAL_ACTION$/'], false, '', $f),
      'form' => portal_csv_pick($H, ['/^FAC_FORMAL_ACTION_COUNT$/'], false, '', $f), 'lastForm' => portal_csv_pick($H, ['/^FAC_DATE_LAST_FORMAL_ACTION$/'], false, '', $f),
      'pen' => portal_csv_pick($H, ['/^FAC_TOTAL_PENALTIES$/'], false, '', $f), 'npen' => portal_csv_pick($H, ['/^FAC_PENALTY_COUNT$/'], false, '', $f),
      'lastPen' => portal_csv_pick($H, ['/^FAC_DATE_LAST_PENALTY$/'], false, '', $f), 'lastPenAmt' => portal_csv_pick($H, ['/^FAC_LAST_PENALTY_AMT$/'], false, '', $f),
      'qnc' => portal_csv_pick($H, ['/^FAC_QTRS_WITH_NC$/'], false, '', $f), 'snc' => portal_csv_pick($H, ['/^FAC_SNC_FLG$/'], false, '', $f),
      'status' => portal_csv_pick($H, ['/^FAC_COMPLIANCE_STATUS$/'], false, '', $f), 'hist' => portal_csv_pick($H, ['/^FAC_3YR_COMPLIANCE_HISTORY$/'], false, '', $f),
      'naics' => portal_csv_pick($H, ['/^FAC_NAICS_CODES$/'], false, '', $f), 'url' => portal_csv_pick($H, ['/^DFR_URL$/'], false, '', $f),
      'tri' => portal_csv_pick($H, ['/^TRI_RELEASES_TRANSFERS$/'], false, '', $f), 'triOn' => portal_csv_pick($H, ['/^TRI_ON_SITE_RELEASES$/'], false, '', $f),
      'ghg' => portal_csv_pick($H, ['/^GHG_CO2_RELEASES$/'], false, '', $f),
    ];
    $flags = []; foreach (['AIR' => 'Air', 'NPDES' => 'Water', 'RCRA' => 'Hazardous waste', 'SDWIS' => 'Drinking water', 'TRI' => 'Toxics Release Inventory', 'GHG' => 'Greenhouse gases'] as $k => $lab) { $i = portal_csv_pick($H, ['/^' . $k . '_FLAG$/'], false, '', $f); if ($i !== null) $flags[$lab] = $i; }
    [$keyOf, $max, $cur] = portal_keys_from('echo.json', 'EP', 'frs');
    $sites = []; $n = 0; $nChi = 0; $nIn = 0; $new = 0; $kept = 0; $byHow = ['name' => 0, 'addr' => 0];
    $g = fn($r, $k) => $c[$k] === null ? '' : trim((string) ($r[$c[$k]] ?? ''));
    while (($r = fgetcsv($fh)) !== false) {
      $n++; if ($n % 200000 === 0) portal_progress('ECHO: ' . number_format($n) . ' facilities read');
      if (strtoupper($g($r, 'state')) !== 'IL' || strtoupper($g($r, 'city')) !== 'CHICAGO') continue;
      $nChi++;
      if (!portal_ca($g($r, 'lat'), $g($r, 'lon'))) continue;
      $nIn++;
      $a = strtoupper(portal_ws($g($r, 'street'))); $ak = addr_key(portal_contrib_addr($a));
      [$ids, $how] = portal_places_named($ak, [$g($r, 'name')], true);
      if (!$ids) continue;
      $frs = $g($r, 'frs');
      if (isset($keyOf[$frs])) { $key = $keyOf[$frs]; $kept++; } else { $key = 'EP-' . (++$max); $new++; }
      $num = fn($k) => $g($r, $k) === '' ? 0 : (float) preg_replace('/[^0-9.\-]/', '', $g($r, $k));
      $progs = []; foreach ($flags as $lab => $i) if (strtoupper(trim((string) ($r[$i] ?? ''))) === 'Y') $progs[] = $lab;
      $sites[] = ['key' => $key, 'frs' => $frs, 'match' => $ids, 'how' => $how, 'name' => portal_ws($g($r, 'name'), 200), 'address' => $a, 'd' => array_filter([
        'progs' => $progs, 'active' => $g($r, 'active'), 'major' => $g($r, 'major') === 'Y' ? 1 : 0,
        'insp' => (int) $num('insp'), 'lastInsp' => portal_iso_any($g($r, 'lastInsp')), 'inf' => (int) $num('inf'), 'lastInf' => portal_iso_any($g($r, 'lastInf')),
        'form' => (int) $num('form'), 'lastForm' => portal_iso_any($g($r, 'lastForm')), 'pen' => (int) round($num('pen')), 'npen' => (int) $num('npen'),
        'lastPen' => portal_iso_any($g($r, 'lastPen')), 'lastPenAmt' => (int) round($num('lastPenAmt')), 'qnc' => (int) $num('qnc'), 'snc' => $g($r, 'snc') === 'Y' ? 1 : 0,
        'status' => portal_ws($g($r, 'status'), 120), 'hist' => $g($r, 'hist'), 'naics' => portal_ws($g($r, 'naics'), 100), 'url' => $g($r, 'url'),
        'tri' => (int) round($num('tri')), 'triOn' => (int) round($num('triOn')), 'ghg' => (int) round($num('ghg')),
      ], fn($v) => $v !== '' && $v !== 0 && $v !== [])];
      $byHow[$how]++;
    }
    fclose($fh); $z->close();
  } finally { portal_rm(rtrim(portal_dir('cache-echo'), '/')); }
  if (!$n) throw new RuntimeException('The ECHO download had no rows.');
  usort($sites, fn($p, $q) => strcmp($p['address'] . $p['name'], $q['address'] . $q['name']));
  portal_stage_file('echo', 'echo.json', ['source' => 'U.S. EPA, Enforcement and Compliance History Online (ECHO Exporter)', 'updated' => date('n/j/Y'), 'asOf' => $asOf, 'sites' => $sites]);
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  $snc = count(array_filter($sites, fn($e) => !empty($e['d']['snc'])));
  $pen = array_sum(array_map(fn($e) => $e['d']['pen'] ?? 0, $sites));
  $log[] = number_format($n) . ' facilities in the ECHO Exporter.';
  return ['lines' => [number_format($nChi) . ' EPA-regulated facilities in Chicago, ' . number_format($nIn) . ' in the 23 community areas',
    number_format(count($sites)) . " at addresses with a place on the map ($kept already on the map, $new new" . ($gone ? ", $gone no longer matched" : '') . '): ' . number_format($byHow['name']) . ' joined by name, ' . number_format($byHow['addr']) . ' to every place at the address',
    number_format($snc) . ' in significant violation now; $' . number_format($pen) . ' in penalties on record']];
}

/* ---------------- Paycheck Protection Program loans (SBA) ----------------
 * data.sba.gov's "PPP FOIA" dataset: one CSV of loans over $150,000 and several of smaller loans, every PPP loan made in
 * 2020 and 2021 (the program has ended; the files had their last update in 2024). The list of files is read from the site
 * (CKAN package_show), so a renamed file is still found. Kept: loans to borrowers in Chicago, in the map area's ZIP codes,
 * whose address has a place on the map with a name like the borrower's (many borrowers are sole proprietors filing under
 * their own names and home addresses: they are never joined by address alone). Owners' race, ethnicity, gender and veteran
 * status are not kept. data/ppp.json: {sites: [{key PP-n, match, loans: [[approved, amount, forgiven, forgiven on, jobs,
 * lender, status, borrower, loan number, business type, NAICS]]}]}. */
define('PORTAL_PPP_PACKAGE', getenv('GL_PPP_PACKAGE') ?: 'https://data.sba.gov/api/3/action/package_show?id=ppp-foia');
function portal_build_ppp(&$log) {
  @set_time_limit(7200);
  $pkg = portal_api_json(PORTAL_PPP_PACKAGE, null, "SBA's open data site");
  $files = [];
  foreach ($pkg['result']['resources'] ?? [] as $r) if (preg_match('/^public_.*\.csv$/i', basename(parse_url((string) ($r['url'] ?? ''), PHP_URL_PATH) ?: '')) || (preg_match('/^public_/i', (string) ($r['name'] ?? '')) && preg_match('/csv/i', (string) ($r['format'] ?? '')))) $files[] = $r['url'];
  if (!$files) throw new RuntimeException("SBA's PPP dataset lists no public_*.csv files. The dataset may have moved.");
  $zips = array_flip(map_area_zips());
  [$keyOf, $max, $cur] = portal_keys_from('ppp.json', 'PP', 'akey');
  $A = []; $n = 0; $nChi = 0; $nIn = 0;
  foreach ($files as $fi => $url) {
    $tmp = portal_fetch_file($url, portal_dir('cache-ppp') . 'ppp.csv', 'SBA PPP file ' . ($fi + 1) . ' of ' . count($files));
    try {
      $fh = fopen($tmp, 'rb'); $H = portal_csv_head(fgetcsv($fh) ?: []);
      $f = 'SBA PPP file ' . basename($url);
      $c = ['name' => portal_csv_pick($H, ['/^BORROWERNAME$/'], true, 'the borrower name', $f), 'addr' => portal_csv_pick($H, ['/^BORROWERADDRESS$/'], true, 'the borrower address', $f),
        'city' => portal_csv_pick($H, ['/^BORROWERCITY$/'], true, 'the borrower city', $f), 'state' => portal_csv_pick($H, ['/^BORROWERSTATE$/'], true, 'the borrower state', $f),
        'zip' => portal_csv_pick($H, ['/^BORROWERZIP$/'], true, 'the borrower ZIP', $f), 'date' => portal_csv_pick($H, ['/^DATEAPPROVED$/'], false, '', $f),
        'amt' => portal_csv_pick($H, ['/^CURRENTAPPROVALAMOUNT$/', '/^INITIALAPPROVALAMOUNT$/'], true, 'the loan amount', $f), 'forg' => portal_csv_pick($H, ['/^FORGIVENESSAMOUNT$/'], false, '', $f),
        'forgDate' => portal_csv_pick($H, ['/^FORGIVENESSDATE$/'], false, '', $f), 'jobs' => portal_csv_pick($H, ['/^JOBSREPORTED$/'], false, '', $f),
        'lender' => portal_csv_pick($H, ['/^ORIGINATINGLENDER$/', '/^SERVICINGLENDERNAME$/'], false, '', $f), 'status' => portal_csv_pick($H, ['/^LOANSTATUS$/'], false, '', $f),
        'num' => portal_csv_pick($H, ['/^LOANNUMBER$/'], false, '', $f), 'type' => portal_csv_pick($H, ['/^BUSINESSTYPE$/'], false, '', $f), 'naics' => portal_csv_pick($H, ['/^NAICSCODE$/'], false, '', $f)];
      $g = fn($r, $k) => $c[$k] === null ? '' : trim((string) ($r[$c[$k]] ?? ''));
      while (($r = fgetcsv($fh)) !== false) {
        $n++; if ($n % 200000 === 0) portal_progress('PPP: ' . number_format($n) . ' loans read');
        if (strtoupper($g($r, 'state')) !== 'IL' || strtoupper($g($r, 'city')) !== 'CHICAGO') continue;
        $nChi++;
        if (!isset($zips[substr($g($r, 'zip'), 0, 5)])) continue;
        $nIn++;
        $a = strtoupper(portal_ws($g($r, 'addr'))); $ak = addr_key(portal_contrib_addr(preg_replace('/,?\s*(SUITE|STE|UNIT|FL|FLOOR|RM|ROOM|#)\b.*$/i', '', $a)));
        [$ids] = portal_places_named($ak, [$g($r, 'name')], false);
        if (!$ids) continue;
        sort($ids); $gk = $ak . '|' . implode(' ', $ids);
        $A[$gk]['match'] = $ids; $A[$gk]['akey'] = $ak;
        $A[$gk]['loans'][$g($r, 'num') ?: count($A[$gk]['loans'] ?? [])] = [portal_iso_any($g($r, 'date')), (int) round((float) $g($r, 'amt')), $g($r, 'forg') === '' ? null : (int) round((float) $g($r, 'forg')),
          portal_iso_any($g($r, 'forgDate')), $g($r, 'jobs') === '' ? null : (int) $g($r, 'jobs'), portal_ws($g($r, 'lender'), 120), portal_ws($g($r, 'status'), 40), portal_ws($g($r, 'name'), 160),
          $g($r, 'num'), portal_ws($g($r, 'type'), 80), $g($r, 'naics')];
      }
      fclose($fh);
    } finally { @unlink($tmp); }
  }
  portal_rm(rtrim(portal_dir('cache-ppp'), '/'));
  $sites = []; $new = 0; $kept = 0; $tot = 0; $nl = 0;
  foreach ($A as $gk => $e) {
    $loans = array_values($e['loans']); usort($loans, fn($p, $q) => strcmp($p[0], $q[0]));
    if (isset($keyOf[$gk])) { $key = $keyOf[$gk]; $kept++; } else { $key = 'PP-' . (++$max); $new++; }
    $sites[] = ['key' => $key, 'akey' => $gk, 'match' => $e['match'], 'loans' => $loans];
    $tot += array_sum(array_column($loans, 1)); $nl += count($loans);
  }
  portal_stage_file('ppp', 'ppp.json', ['source' => 'U.S. Small Business Administration, Paycheck Protection Program loan data (PPP FOIA)', 'updated' => date('n/j/Y'), 'sites' => $sites]);
  $log[] = number_format($n) . ' PPP loans read from ' . count($files) . " files on SBA's open data site.";
  return ['lines' => [number_format($nChi) . ' loans to Chicago borrowers, ' . number_format($nIn) . ' in the map area\'s ZIP codes',
    number_format($nl) . ' loans ($' . number_format($tot) . ') joined by name and address to ' . number_format(count($sites)) . " places or groups of places ($kept already on the map, $new new)",
    'Loans to borrowers whose names are not like a place at their address (many of them sole proprietors) are left out']];
}

/* ---------------- Federal contracts and grants (USAspending) ----------------
 * USAspending's bulk award download (api.usaspending.gov/api/v2/bulk_download/awards/): prime contracts and grants
 * (award types A to D and 02 to 05) to recipients in Cook County since fiscal 2017, as award summaries. The download is
 * prepared by USAspending and fetched when ready. Kept: awards whose recipient's address has a place on the map with a name
 * like the recipient's. data/usasp.json: {sites: [{key UA-n, match, aw: [[kind c|g, award ID, agency, obligated, start, end,
 * description, recipient, link, UEI]]}]}. */
define('PORTAL_USASP_API', getenv('GL_USASP_API') ?: 'https://api.usaspending.gov/api/v2/');
const PORTAL_USASP_SINCE = '2016-10-01';
function portal_build_usasp(&$log) {
  @set_time_limit(3600);
  // USAspending takes at most a year at a time: one request a fiscal year, all made first (USAspending prepares them side by
  // side), then each fetched when ready
  $ranges = []; $y0 = (int) substr(PORTAL_USASP_SINCE, 0, 4);
  for ($y = $y0; ; $y++) {
    $a = sprintf('%04d-10-01', $y); if ($a > date('Y-m-d')) break;
    $b = min(sprintf('%04d-09-30', $y + 1), date('Y-m-d')); $ranges[] = [$a, $b];
  }
  $jobs = [];
  foreach ($ranges as [$a, $b]) {
    $filters = ['prime_award_types' => ['A', 'B', 'C', 'D', '02', '03', '04', '05'], 'date_type' => 'action_date',
      'date_range' => ['start_date' => $a, 'end_date' => $b], 'recipient_locations' => [['country' => 'USA', 'state' => 'IL', 'county' => '031']]];
    try { $req = portal_api_json(PORTAL_USASP_API . 'bulk_download/awards/', ['filters' => $filters + ['agencies' => [['type' => 'awarding', 'tier' => 'toptier', 'name' => 'All']]], 'file_format' => 'csv'], 'USAspending'); }
    catch (RuntimeException $e) { $req = portal_api_json(PORTAL_USASP_API . 'bulk_download/awards/', ['filters' => $filters, 'file_format' => 'csv'], 'USAspending'); }
    $fname = $req['file_name'] ?? ''; $url = $req['file_url'] ?? ($req['url'] ?? '');
    if ($fname === '' && $url === '') throw new RuntimeException('USAspending did not say where the download will be: ' . json_encode($req));
    $jobs[] = ['fy' => (int) substr($b, 0, 4) + (substr($b, 5, 2) >= '10' ? 1 : 0), 'name' => $fname, 'url' => $url, 'done' => false];
  }
  $zips = [];
  for ($i = 0; $i < 300 && array_filter($jobs, fn($j) => !$j['done']); $i++) {
    foreach ($jobs as $k => &$j) {
      if ($j['done']) continue;
      $st = portal_api_json(PORTAL_USASP_API . 'download/status/?' . http_build_query(['file_name' => $j['name']]), null, 'USAspending');
      $s = strtolower((string) ($st['status'] ?? ''));
      if ($s === 'failed') throw new RuntimeException("USAspending could not prepare the fiscal {$j['fy']} download: " . ($st['message'] ?? 'no reason given'));
      if ($s === 'finished') { $j['done'] = true; $zips[] = portal_fetch_file($st['file_url'] ?? ($st['url'] ?? $j['url']), portal_dir('cache-usasp') . "awards-$k.zip", "USAspending awards, fiscal {$j['fy']}"); }
    }
    unset($j);
    $left = count(array_filter($jobs, fn($j) => !$j['done']));
    if ($left) { portal_progress('USAspending is preparing the downloads: ' . (count($jobs) - $left) . ' of ' . count($jobs) . ' fiscal years ready'); sleep(10); }
  }
  if (array_filter($jobs, fn($j) => !$j['done'])) { portal_rm(rtrim(portal_dir('cache-usasp'), '/')); throw new RuntimeException('USAspending took too long to prepare the downloads. Try again later.'); }
  $log[] = count($jobs) . ' fiscal years requested from USAspending (it gives at most a year at a time).';
  [$keyOf, $max, $cur] = portal_keys_from('usasp.json', 'UA', 'akey');
  $A = []; $n = 0; $nIn = 0; $files = 0; $other = [];
  try {
   foreach ($zips as $zip) {
    $z = new ZipArchive(); if ($z->open($zip) !== true) throw new RuntimeException("A USAspending download couldn't be opened as a zip file.");
    for ($zi = 0; $zi < $z->numFiles; $zi++) {
      $nm = $z->getNameIndex($zi);
      if (!preg_match('/\.csv$/i', $nm) || preg_match('/Subaward/i', $nm)) continue;
      // the files are named for the agency and the kind: All_Contracts_PrimeTransactions_..._1.csv,
      // All_Assistance_PrimeTransactions_..., or (older) Contracts_PrimeAwardSummaries_...
      $bn = basename($nm);
      $kind = preg_match('/(^|_)Contracts?_/i', $bn) ? 'c' : (preg_match('/(^|_)Assistance_/i', $bn) ? 'g' : '');
      if ($kind === '') { $other[] = $bn; continue; }
      $files++;
      $fh = $z->getStream($nm); $H = portal_csv_head(fgetcsv($fh) ?: []);
      $f = 'USAspending file ' . basename($nm);
      $c = ['id' => portal_csv_pick($H, ['/^AWARD_ID_PIID$/', '/^AWARD_ID_FAIN$/', '/^AWARD_ID_URI$/', '/UNIQUE_KEY$/'], true, 'the award ID', $f),
        'key' => portal_csv_pick($H, ['/^(CONTRACT|ASSISTANCE)_AWARD_UNIQUE_KEY$/', '/UNIQUE_KEY$/'], false, '', $f),
        'name' => portal_csv_pick($H, ['/^RECIPIENT_NAME$/'], true, 'the recipient name', $f), 'uei' => portal_csv_pick($H, ['/^RECIPIENT_UEI$/'], false, '', $f),
        'addr' => portal_csv_pick($H, ['/^RECIPIENT_ADDRESS_LINE_1$/'], true, 'the recipient address', $f), 'city' => portal_csv_pick($H, ['/^RECIPIENT_CITY_NAME$/'], true, 'the recipient city', $f),
        'amt' => portal_csv_pick($H, ['/^TOTAL_OBLIGATED_AMOUNT$/', '/^TOTAL_DOLLARS_OBLIGATED$/', '/^TOTAL_OBLIGATION/'], true, 'the amount obligated', $f),
        'agency' => portal_csv_pick($H, ['/^AWARDING_AGENCY_NAME$/', '/^AWARDING_SUB_AGENCY_NAME$/'], false, '', $f),
        'start' => portal_csv_pick($H, ['/^PERIOD_OF_PERFORMANCE_START_DATE$/'], false, '', $f), 'end' => portal_csv_pick($H, ['/^PERIOD_OF_PERFORMANCE_CURRENT_END_DATE$/'], false, '', $f),
        'desc' => portal_csv_pick($H, ['/^PRIME_AWARD_BASE_TRANSACTION_DESCRIPTION$/', '/^TRANSACTION_DESCRIPTION$/', '/^AWARD_DESCRIPTION$/'], false, '', $f),
        'cfda' => portal_csv_pick($H, ['/^CFDA_TITLES?$/', '/^ASSISTANCE_LISTING_TITLES?$/', '/^NAICS_DESCRIPTION$/'], false, '', $f),
        'link' => portal_csv_pick($H, ['/^USASPENDING_PERMALINK$/'], false, '', $f)];
      $g = fn($r, $k) => $c[$k] === null ? '' : trim((string) ($r[$c[$k]] ?? ''));
      while (($r = fgetcsv($fh)) !== false) {
        $n++; if ($n % 50000 === 0) portal_progress('USAspending: ' . number_format($n) . ' awards read');
        if (strtoupper($g($r, 'city')) !== 'CHICAGO') continue;
        $a = strtoupper(portal_ws($g($r, 'addr'))); $ak = addr_key(portal_contrib_addr(preg_replace('/,?\s*(SUITE|STE|UNIT|FL|FLOOR|RM|ROOM|#)\b.*$/i', '', $a)));
        [$ids] = portal_places_named($ak, [$g($r, 'name')], false);
        if (!$ids) continue;
        $nIn++;
        sort($ids); $gk = $ak . '|' . implode(' ', $ids);
        $A[$gk]['match'] = $ids;
        $desc = portal_ws($g($r, 'desc'), 300); $cf = portal_ws($g($r, 'cfda'), 160);
        $A[$gk]['aw'][$g($r, 'key') ?: $g($r, 'id')] = [$kind, $g($r, 'id'), ucwords(strtolower(portal_ws($g($r, 'agency'), 120))), (int) round((float) $g($r, 'amt')), portal_iso_any($g($r, 'start')), portal_iso_any($g($r, 'end')),
          $desc !== '' ? $desc : $cf, portal_ws($g($r, 'name'), 160), $g($r, 'link'), $g($r, 'uei')];
      }
      fclose($fh);
    }
    $z->close();
   }
  } finally { portal_rm(rtrim(portal_dir('cache-usasp'), '/')); }
  if (!$files) throw new RuntimeException('The USAspending download had no contract or assistance award files in it' . ($other ? ' (it had ' . implode(', ', array_slice(array_unique($other), 0, 6)) . ')' : ($zips ? ' (its zip files were empty)' : '')) . '.');
  $sites = []; $new = 0; $kept = 0; $tot = 0; $na = 0;
  foreach ($A as $gk => $e) {
    $aw = array_values($e['aw']); usort($aw, fn($p, $q) => strcmp($q[4], $p[4]));
    if (isset($keyOf[$gk])) { $key = $keyOf[$gk]; $kept++; } else { $key = 'UA-' . (++$max); $new++; }
    $sites[] = ['key' => $key, 'akey' => $gk, 'match' => $e['match'], 'aw' => $aw];
    $tot += array_sum(array_column($aw, 3)); $na += count($aw);
  }
  portal_stage_file('usasp', 'usasp.json', ['source' => 'USAspending.gov: federal prime contracts and grants to recipients in Cook County', 'updated' => date('n/j/Y'), 'since' => PORTAL_USASP_SINCE, 'sites' => $sites]);
  $log[] = number_format($n) . ' award rows in the USAspending downloads (an award active in several years is counted once on the map).';
  return ['lines' => [number_format($n) . ' rows of federal contract and grant awards to Cook County recipients in ' . count($jobs) . ' fiscal years since fiscal 2017 (an award with actions in several years appears in each)',
    number_format($na) . ' awards ($' . number_format($tot) . ' obligated) joined by name and address to ' . number_format(count($sites)) . " places or groups of places ($kept already on the map, $new new)"]];
}

/* ---------------- EPA Toxics Release Inventory (uploaded by year) ----------------
 * EPA's TRI Basic Data Files (epa.gov: "TRI Basic Data Files: Calendar Years 1987-Present"), one CSV a year, chosen for
 * Illinois. Upload one year or several at once: a year uploaded replaces that year on the map, and the other years stay.
 * Kept: facilities in Chicago in the 23 community areas at an address with a place on the map, joined like ECHO facilities
 * (by name, else to every place at the address). Every year's facilities are joined again at each upload, so they follow the
 * map's current places. data/tri.json: {years: [...], sites: [{key TR-n, trifd, frs, name, address, parent, sector, match,
 * how, y: {year: [[chemical, carcinogen, PFAS, PBT, grams?, fugitive air, stack air, water, on-site release total,
 * off-site release total, total releases, production waste], ...]}}]}. */
function portal_build_tri(&$log, $files = null) {
  $files = array_values(array_filter((array) $files, 'is_file'));
  if (!$files) throw new RuntimeException("Choose one or more of EPA's TRI Basic Data Files to upload.");
  [$keyOf, $max, $cur] = portal_keys_from('tri.json', 'TR', 'trifd');
  $F = [];   // trifd => facility, with years
  foreach ($cur['sites'] ?? [] as $e) $F[$e['trifd']] = $e;
  $newYears = []; $nRows = 0; $nChi = 0; $byYear = [];
  foreach ($files as $fi => $file) {
    $fh = portal_contrib_open($file);
    $raw = fgetcsv($fh) ?: [];
    $H = portal_csv_head(array_map(fn($h) => preg_replace('/^\d+\.\s*/', '', (string) $h), $raw));
    $f = 'TRI file ' . ($fi + 1);
    $c = ['year' => portal_csv_pick($H, ['/^YEAR$/'], true, 'the year', $f), 'trifd' => portal_csv_pick($H, ['/^TRIFD$/', '/^TRI FACILITY ID$/'], true, 'the TRI facility ID', $f),
      'frs' => portal_csv_pick($H, ['/^FRS ID$/'], false, '', $f), 'name' => portal_csv_pick($H, ['/^FACILITY NAME$/'], true, 'the facility name', $f),
      'street' => portal_csv_pick($H, ['/^STREET ADDRESS$/'], true, 'the street address', $f), 'city' => portal_csv_pick($H, ['/^CITY$/'], true, 'the city', $f),
      'st' => portal_csv_pick($H, ['/^ST$/', '/^STATE$/'], true, 'the state', $f), 'lat' => portal_csv_pick($H, ['/^LATITUDE$/'], true, 'the latitude', $f), 'lon' => portal_csv_pick($H, ['/^LONGITUDE$/'], true, 'the longitude', $f),
      'parent' => portal_csv_pick($H, ['/^STANDARD PARENT CO NAME$/', '/^PARENT CO NAME$/'], false, '', $f), 'sector' => portal_csv_pick($H, ['/^INDUSTRY SECTOR$/'], false, '', $f),
      'chem' => portal_csv_pick($H, ['/^CHEMICAL$/'], true, 'the chemical', $f), 'carc' => portal_csv_pick($H, ['/^CARCINOGEN$/'], false, '', $f), 'pfas' => portal_csv_pick($H, ['/^PFAS$/'], false, '', $f),
      'pbt' => portal_csv_pick($H, ['/^PBT$/'], false, '', $f), 'unit' => portal_csv_pick($H, ['/^UNIT OF MEASURE$/'], false, '', $f),
      'fug' => portal_csv_pick($H, ['/FUGITIVE AIR$/'], false, '', $f), 'stack' => portal_csv_pick($H, ['/STACK AIR$/'], false, '', $f), 'water' => portal_csv_pick($H, ['/^5\.3 - WATER$/', '/ - WATER$/'], false, '', $f),
      'on' => portal_csv_pick($H, ['/^ON-SITE RELEASE TOTAL$/'], false, '', $f), 'off' => portal_csv_pick($H, ['/^OFF-SITE RELEASE TOTAL$/'], false, '', $f),
      'tot' => portal_csv_pick($H, ['/^TOTAL RELEASES$/'], true, 'the total releases', $f), 'prod' => portal_csv_pick($H, ['/^PRODUCTION WSTE/', '/PRODUCTION WASTE/'], false, '', $f)];
    $g = fn($r, $k) => $c[$k] === null ? '' : trim((string) ($r[$c[$k]] ?? ''));
    $num = fn($r, $k) => $c[$k] === null || $g($r, $k) === '' ? 0 : round((float) $g($r, $k), 3);
    $yearsHere = [];
    $rows = [];
    while (($r = fgetcsv($fh)) !== false) {
      if (count($r) < 10) continue;
      $nRows++;
      $y = (int) $g($r, 'year'); if ($y < 1987 || $y > 2100) continue;
      $yearsHere[$y] = 1;
      if (strtoupper($g($r, 'st')) !== 'IL' || strtoupper($g($r, 'city')) !== 'CHICAGO') continue;
      if (!portal_ca($g($r, 'lat'), $g($r, 'lon'))) continue;
      $nChi++;
      $rows[] = [$y, $g($r, 'trifd'), [
        'frs' => $g($r, 'frs'), 'name' => portal_ws($g($r, 'name'), 200), 'address' => strtoupper(portal_ws($g($r, 'street'))),
        'parent' => ($p = portal_ws($g($r, 'parent'), 200)) === 'NA' ? '' : $p, 'sector' => portal_ws($g($r, 'sector'), 100)],
        [portal_ws($g($r, 'chem'), 160), strtoupper($g($r, 'carc')) === 'YES' ? 1 : 0, strtoupper($g($r, 'pfas')) === 'YES' ? 1 : 0, strtoupper($g($r, 'pbt')) === 'YES' ? 1 : 0,
          stripos($g($r, 'unit'), 'gram') !== false ? 1 : 0, $num($r, 'fug'), $num($r, 'stack'), $num($r, 'water'), $num($r, 'on'), $num($r, 'off'), $num($r, 'tot'), $num($r, 'prod')]];
    }
    fclose($fh); portal_rm(rtrim(portal_dir('contrib-unzip'), '/'));
    if (!$yearsHere) throw new RuntimeException("TRI file " . ($fi + 1) . " has no rows with a reporting year.");
    // a year in this file replaces that year on the map (from every facility), then this file's rows go in
    foreach (array_keys($yearsHere) as $y) if (!isset($newYears[$y])) { $newYears[$y] = 1; foreach ($F as &$e) unset($e['y'][$y]); unset($e); }
    foreach ($rows as [$y, $id, $info, $chem]) {
      $F[$id] = ($F[$id] ?? ['trifd' => $id, 'y' => []]);
      if ($y >= max(array_merge([0], array_map('intval', array_keys($F[$id]['y']))))) $F[$id] = array_merge($F[$id], $info);   // the latest year's name and address
      $F[$id]['y'][$y][] = $chem;
      $byYear[$y] = ($byYear[$y] ?? 0) + 1;
    }
  }
  // join every facility again to the places now on the map
  $sites = []; $new = 0; $kept = 0; $unj = 0; $how = ['name' => 0, 'addr' => 0]; $years = [];
  foreach ($F as $id => $e) {
    $e['y'] = array_filter($e['y'] ?? []); if (!$e['y']) continue;
    krsort($e['y']);
    [$ids, $hw] = portal_places_named(addr_key(portal_contrib_addr($e['address'] ?? '')), [$e['name'] ?? '', $e['parent'] ?? ''], true);
    if (!$ids) { $unj++; continue; }
    if (isset($keyOf[$id])) { $key = $keyOf[$id]; $kept++; } else { $key = 'TR-' . (++$max); $new++; }
    $sites[] = ['key' => $key, 'trifd' => $id, 'frs' => $e['frs'] ?? '', 'name' => $e['name'] ?? '', 'address' => $e['address'] ?? '', 'parent' => $e['parent'] ?? '', 'sector' => $e['sector'] ?? '',
      'match' => $ids, 'how' => $hw, 'y' => $e['y']];
    $how[$hw]++;
    foreach (array_keys($e['y']) as $y) $years[$y] = 1;
  }
  $allYears = array_map('intval', array_keys($years)); sort($allYears);
  usort($sites, fn($p, $q) => strcmp($p['address'] . $p['name'], $q['address'] . $q['name']));
  portal_stage_file('tri', 'tri.json', ['source' => 'U.S. EPA, Toxics Release Inventory (TRI Basic Data Files)', 'updated' => date('n/j/Y'), 'years' => $allYears, 'sites' => $sites]);
  $before = $cur['years'] ?? [];
  ksort($byYear); ksort($newYears);
  return ['lines' => [number_format($nRows) . ' rows in ' . count($files) . ' file' . (count($files) > 1 ? 's' : '') . ' for ' . implode(', ', array_keys($newYears)) . '; ' . number_format($nChi) . ' of them (facility and chemical) in the 23 community areas'
      . ($byYear ? ' (' . implode(', ', array_map(fn($y, $n) => "$y: " . number_format($n), array_keys($byYear), $byYear)) . ')' : ''),
    number_format(count($sites)) . " facilities at addresses with a place on the map ($kept already on the map, $new new): " . $how['name'] . ' joined by name, ' . $how['addr'] . ' to every place at the address' . ($unj ? "; $unj not at an address with a place on the map" : ''),
    'Years on the map after this: ' . ($allYears ? implode(', ', $allYears) : 'none') . ($before ? ' (before: ' . implode(', ', $before) . ')' : '')]];
}

// the rows of one worksheet of an .xlsx file (by name, or the first), as arrays of cell text; numbers stay numbers,
// TRUE/FALSE become "1"/"" (no library needed: an .xlsx is a zip of XML). (A SimpleXML element whose children are all in a
// namespace counts as false, hence the instanceof tests.)
function portal_xlsx_rows($file, $sheet = null) {
  $NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'; $RNS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
  $z = new ZipArchive(); if ($z->open($file) !== true) throw new RuntimeException("The file couldn't be opened as an Excel (.xlsx) file.");
  $x = function ($n) use ($z) { $s = $z->getFromName(ltrim($n, '/')); return $s === false ? null : simplexml_load_string(preg_replace('/^\xEF\xBB\xBF/', '', $s)); };
  $wb = $x('xl/workbook.xml'); if (!($wb instanceof SimpleXMLElement)) throw new RuntimeException('This .xlsx file has no workbook in it.');
  $rels = []; $rx = $x('xl/_rels/workbook.xml.rels');
  if ($rx instanceof SimpleXMLElement) foreach ($rx->children('http://schemas.openxmlformats.org/package/2006/relationships')->Relationship as $r) { $ra = $r->attributes(); $t = (string) $ra['Target']; $rels[(string) $ra['Id']] = $t[0] === '/' ? ltrim($t, '/') : 'xl/' . $t; }
  if (!$rels && $rx instanceof SimpleXMLElement) foreach ($rx->Relationship as $r) { $ra = $r->attributes(); $t = (string) $ra['Target']; $rels[(string) $ra['Id']] = $t[0] === '/' ? ltrim($t, '/') : 'xl/' . $t; }
  $target = null; $names = [];
  foreach ($wb->children($NS)->sheets->sheet as $sh) {
    $nm = (string) $sh->attributes()['name']; $id = (string) $sh->attributes($RNS)['id']; $names[] = $nm;
    if ($target === null && ($sheet === null || strcasecmp($nm, $sheet) === 0)) $target = $rels[$id] ?? null;
  }
  if ($target === null) throw new RuntimeException('This .xlsx file has no sheet named "' . $sheet . '" (its sheets: ' . implode(', ', $names) . ').');
  $ss = []; $sx = $x('xl/sharedStrings.xml');
  if ($sx instanceof SimpleXMLElement) foreach ($sx->children($NS)->si as $si) { $t = ''; if (isset($si->t)) $t = (string) $si->t; foreach ($si->r as $run) $t .= (string) $run->t; $ss[] = $t; }
  $wx = $x($target); if (!($wx instanceof SimpleXMLElement)) throw new RuntimeException('The sheet could not be read.');
  $out = [];
  foreach ($wx->children($NS)->sheetData->row as $row) {
    $vals = [];
    foreach ($row->c as $c) {
      $at = $c->attributes(); $ref = (string) $at['r']; preg_match('/^([A-Z]+)/', $ref, $m); $col = 0; foreach (str_split($m[1] ?? 'A') as $ch) $col = $col * 26 + (ord($ch) - 64); $col--;
      $t = (string) $at['t']; $v = isset($c->v) ? (string) $c->v : '';
      if ($t === 's') $v = $ss[(int) $v] ?? ''; elseif ($t === 'inlineStr') $v = (string) ($c->is->t ?? ''); elseif ($t === 'b') $v = $v === '1' ? '1' : '';
      $vals[$col] = $v;
    }
    if (!$vals) continue;
    $line = array_fill(0, max(array_keys($vals)) + 1, ''); foreach ($vals as $k => $v) $line[$k] = $v; $out[] = $line;
  }
  $z->close();
  return $out;
}
// an Excel date (a serial day number) or a written date to Y-m-d
function portal_xl_date($v) { $v = trim((string) $v); if ($v === '') return ''; if (is_numeric($v) && $v > 20000 && $v < 80000) return gmdate('Y-m-d', (int) round(((float) $v - 25569) * 86400)); return portal_iso_any($v); }

/* ---------------- Layoff and closing notices (Illinois WARN) ----------------
 * The Illinois Department of Commerce's layoff data (Illinois workNet, "Illinois WARN Data": its search exports an .xlsx with
 * a Layoffs sheet and a Scheduled Layoffs sheet). Upload one export or several: each notice is kept by its IEBS ID, so a new
 * export adds new notices and updates ones already on the map, and the others stay. Kept: notices in Chicago at an address
 * with a place on the map, joined to the place whose name is like the employer's (or its DBA name); a notice whose employer
 * matches no place is joined to the places at its address only where there are three or fewer. data/warn.json: {sites:
 * [{key WN-n, iebs, match, how, name, dba, address, ...}], range: [first, last notice date]}. */
function portal_build_warn(&$log, $files = null) {
  $files = array_values(array_filter((array) $files, 'is_file'));
  if (!$files) throw new RuntimeException('Choose the Illinois WARN export (.xlsx, or a .csv of its Layoffs sheet) to upload.');
  [$keyOf, $max, $cur] = portal_keys_from('warn.json', 'WN', 'iebs');
  $N = []; foreach ($cur['all'] ?? [] as $e) $N[$e['iebs']] = $e;   // every notice in Chicago from earlier uploads, joined or not
  $nRows = 0; $nChi = 0; $upd = 0; $add = 0;
  foreach ($files as $fi => $file) {
    $zt = new ZipArchive(); $isX = $zt->open($file) === true && $zt->locateName('xl/workbook.xml') !== false; if ($isX) $zt->close();
    if ($isX) { $rows = portal_xlsx_rows($file, 'Layoffs'); try { $sched = portal_xlsx_rows($file, 'Scheduled Layoffs'); } catch (RuntimeException $e) { $sched = []; } }
    else { $fh = portal_contrib_open($file); $rows = []; while (($r = fgetcsv($fh)) !== false) $rows[] = $r; fclose($fh); $sched = []; }
    if (count($rows) < 1) throw new RuntimeException('File ' . ($fi + 1) . ' is empty.');
    $H = portal_csv_head(array_shift($rows)); $f = 'WARN file ' . ($fi + 1);
    $c = ['name' => portal_csv_pick($H, ['/^LOCATION NAME$/', '/^COMPANY NAME$/', '/^EMPLOYER/'], true, 'the employer (Location Name)', $f), 'dba' => portal_csv_pick($H, ['/^DOING BUSINESS AS/'], false, '', $f),
      'addr' => portal_csv_pick($H, ['/^LOCATION ADDRESS$/', '/ADDRESS/'], true, 'the address', $f), 'city' => portal_csv_pick($H, ['/^LOCATION CITY$/', '/CITY/'], true, 'the city', $f),
      'zip' => portal_csv_pick($H, ['/ZIP/'], false, '', $f), 'type' => portal_csv_pick($H, ['/^REASON$/'], false, '', $f), 'ltype' => portal_csv_pick($H, ['/^LAYOFF TYPE$/'], false, '', $f),
      'warn' => portal_csv_pick($H, ['/^WARN NOTICE$/'], false, '', $f), 'cause' => portal_csv_pick($H, ['/^CAUSES?$/'], false, '', $f), 'status' => portal_csv_pick($H, ['/^STATUS$/'], false, '', $f),
      'ind' => portal_csv_pick($H, ['/^INDUSTRY$/'], false, '', $f), 'naics' => portal_csv_pick($H, ['/^NAICS/'], false, '', $f), 'iebs' => portal_csv_pick($H, ['/^IEBS ?ID$/'], true, 'the IEBS Id', $f),
      'emp' => portal_csv_pick($H, ['/FULL-TIME EMPLOYEES/'], false, '', $f), 'exp' => portal_csv_pick($H, ['/^EXPECTED LAYOFF$/'], false, '', $f), 'rev' => portal_csv_pick($H, ['/^REVISED LAYOFF$/'], false, '', $f),
      'first' => portal_csv_pick($H, ['/^INITIAL DATE REPORTED$/'], false, '', $f), 'last' => portal_csv_pick($H, ['/^LAST REPORT DATE$/'], false, '', $f),
      'notif' => portal_csv_pick($H, ['/^NOTIFICATION DATE/'], false, '', $f), 'impact' => portal_csv_pick($H, ['/^IMPACT DATE$/'], false, '', $f),
      'union' => portal_csv_pick($H, ['/^UNIONS INVOLVED$/'], false, '', $f), 'unions' => portal_csv_pick($H, ['/^UNIONS$/'], false, '', $f), 'trade' => portal_csv_pick($H, ['/^TRADE$/'], false, '', $f)];
    $g = fn($r, $k) => $c[$k] === null ? '' : trim((string) ($r[$c[$k]] ?? ''));
    $ev = [];   // IEBS ID => [[layoff date, count], ...] from the Scheduled Layoffs sheet
    if ($sched) { $SH = portal_csv_head(array_shift($sched)); $si = portal_csv_pick($SH, ['/^IEBS ?ID$/'], false, '', $f); $sc = portal_csv_pick($SH, ['/COUNT/'], false, '', $f); $sd = portal_csv_pick($SH, ['/DATE/'], false, '', $f);
      if ($si !== null) foreach ($sched as $r) { $id = trim((string) ($r[$si] ?? '')); if ($id !== '') $ev[$id][] = [$sd !== null ? portal_xl_date($r[$sd] ?? '') : '', $sc !== null ? (int) ($r[$sc] ?? 0) : null]; } }
    foreach ($rows as $r) {
      if (!array_filter($r)) continue;
      $nRows++;
      if (strtoupper($g($r, 'city')) !== 'CHICAGO') continue;
      $id = $g($r, 'iebs'); if ($id === '') continue;
      $nChi++;
      $num = fn($k) => $g($r, $k) === '' ? null : (int) $g($r, $k);
      isset($N[$id]) ? $upd++ : $add++;
      $N[$id] = array_filter(['iebs' => $id, 'name' => portal_ws($g($r, 'name'), 200), 'dba' => portal_ws($g($r, 'dba'), 200), 'address' => strtoupper(portal_ws($g($r, 'addr'))), 'zip' => substr($g($r, 'zip'), 0, 5),
        'type' => portal_ws($g($r, 'type'), 60), 'ltype' => portal_ws($g($r, 'ltype'), 40), 'warn' => in_array(strtolower($g($r, 'warn')), ['1', 'true', 'yes'], true) ? 1 : 0, 'cause' => portal_ws($g($r, 'cause'), 120),
        'status' => portal_ws($g($r, 'status'), 40), 'industry' => portal_ws($g($r, 'ind'), 120), 'naics' => portal_ws($g($r, 'naics'), 160), 'emp' => $num('emp'), 'expected' => $num('exp'), 'revised' => $num('rev'),
        'reported' => portal_xl_date($g($r, 'first')), 'last' => portal_xl_date($g($r, 'last')), 'notified' => portal_ws($g($r, 'notif'), 200), 'impact' => portal_xl_date($g($r, 'impact')),
        'union' => in_array(strtolower($g($r, 'union')), ['1', 'true', 'yes'], true) ? 1 : 0, 'unions' => portal_ws($g($r, 'unions'), 300), 'trade' => strtolower($g($r, 'trade')) === 'yes' ? 1 : 0,
        'events' => $ev[$id] ?? ($N[$id]['events'] ?? [])], fn($v) => $v !== '' && $v !== null && $v !== []);
    }
  }
  // join every notice again to the places now on the map
  $P = portal_places_at(); $sites = []; $new = 0; $kept = 0; $how = ['name' => 0, 'addr' => 0]; $un = [];
  foreach ($N as $id => $e) {
    // (the street address alone: no place name before it, as "Chicago Midway International Airport 5700 S. Cicero Ave.", and
    // no suite or floor after it)
    $ak = addr_key(portal_contrib_addr(preg_replace('/,?\s+(?:(?:SUITE|STE|UNIT|FL|FLOOR|RM|ROOM)\b|#|S\d+-).*$/i', '', preg_replace('/^.*?(?=\b\d+\s+(?:[NSEW]\.?|NORTH|SOUTH|EAST|WEST)\s)/i', '', $e['address'] ?? ''))));
    [$ids, $hw] = portal_places_named($ak, [$e['name'] ?? '', $e['dba'] ?? ''], false);
    if (!$ids && $ak !== '' && !empty($P['at'][$ak]) && count($P['at'][$ak]) <= 3) { $ids = array_keys($P['at'][$ak]); $hw = 'addr'; }
    if (!$ids) { $un[] = ($e['name'] ?? $id) . ' (' . ($e['address'] ?? '') . ')'; continue; }
    if (isset($keyOf[$id])) { $key = $keyOf[$id]; $kept++; } else { $key = 'WN-' . (++$max); $new++; }
    $sites[] = ['key' => $key, 'match' => $ids, 'how' => $hw] + $e; $how[$hw]++;
  }
  usort($sites, fn($p, $q) => strcmp($q['reported'] ?? '', $p['reported'] ?? ''));
  $dates = array_filter(array_column($N, 'reported')); sort($dates);
  portal_stage_file('warn', 'warn.json', ['source' => 'Illinois Department of Commerce and Economic Opportunity: layoff and closing notices (Illinois workNet)', 'updated' => date('n/j/Y'),
    'range' => $dates ? [reset($dates), end($dates)] : [], 'all' => array_values($N), 'sites' => $sites]);
  return ['lines' => [number_format($nRows) . ' notices in ' . count($files) . ' file' . (count($files) > 1 ? 's' : '') . '; ' . number_format($nChi) . " in Chicago ($add new, $upd already uploaded and updated)",
    number_format(count($N)) . ' Chicago notices in all, reported ' . ($dates ? date('n/j/Y', strtotime(reset($dates))) . ' to ' . date('n/j/Y', strtotime(end($dates))) : '—') . '; ' . number_format(count($sites)) . " joined to places on the map ($kept already on the map, $new new): " . $how['name'] . ' to the place with the employer\'s name, ' . $how['addr'] . ' to every place at an address with three or fewer (no place there has the employer\'s name)',
    $un ? number_format(count($un)) . ' left out (no place at the address has the employer\'s name, and the address has no place on the map or more than three, as a campus or office tower): ' . implode('; ', array_slice($un, 0, 12)) . (count($un) > 12 ? '; …' : '') : 'Every Chicago notice is joined to a place']];
}
