<?php
/* ---------------- Campaign contributions (uploaded) ----------------
 * Two sources share one builder: Illinois political contributions (data/pol.json, keys PC-n), from the receipts Illinois
 * political committees report to the State Board of Elections, and Federal campaign contributions (data/fedc.json, keys
 * FC-n), uploaded by an administrator in the same layout: one row a receipt, with the columns ID, CommitteeID, LastOnlyName,
 * FirstName, RcvDate, Amount, Address1, City, D2Part, Archived, CommitteeName, TypeOfCommittee, CmtePartyAffiliation (and
 * the others of the State Board's export, which are not needed). The file can be CSV or tab-separated, and can come zipped
 * (.zip or .gz), since the files are large.
 *
 * Kept: gifts from organizations (no first name), not archived (a receipt from a report later amended), and, where the
 * file says, contributions, transfers in and in-kind gifts (D2Part 1A, 2A, 5A; a row with no D2Part is kept as a
 * contribution). An organization is joined to a place when it gave from the place's street address, in Chicago or Cicero,
 * under a name like the place's (as City lobbyists are). A place lists each committee once, with the total, number of gifts
 * and first and last dates (data/<file>_rows.json has each gift). An organization keeps its key while it is on any of the
 * same places as before. */
const PORTAL_CONTRIB = [
  'pol' => ['file' => 'pol', 'prefix' => 'PC', 'source' => 'Illinois State Board of Elections: campaign contributions received by Illinois political committees'],
  'fedc' => ['file' => 'fedc', 'prefix' => 'FC', 'source' => 'Federal campaign contributions: receipts reported by federal political committees (uploaded file)'],
];
// the uploaded file as lines of CSV (or tab-separated) text, unzipped where it came zipped
function portal_contrib_open($file) {
  $fh = fopen($file, 'rb'); if (!$fh) throw new RuntimeException("The uploaded file couldn't be read.");
  $magic = fread($fh, 4); fclose($fh);
  if (substr($magic, 0, 2) === "\x1f\x8b") { $h = gzopen($file, 'rb'); if (!$h) throw new RuntimeException("The uploaded .gz file couldn't be opened."); return $h; }
  if (substr($magic, 0, 2) === 'PK') {
    if (!class_exists('ZipArchive')) throw new RuntimeException('This server cannot open .zip files: upload the CSV, or a .gz file.');
    $z = new ZipArchive(); if ($z->open($file) !== true) throw new RuntimeException("The uploaded .zip file couldn't be opened.");
    $best = null; for ($i = 0; $i < $z->numFiles; $i++) { $st = $z->statIndex($i); if (substr($st['name'], -1) !== '/' && ($best === null || $st['size'] > $best['size'])) $best = $st; }
    if (!$best) throw new RuntimeException('The .zip file is empty.');
    $out = portal_dir('contrib-unzip') . 'data.csv'; if (!is_dir(dirname($out))) mkdir(dirname($out), 0755, true);
    $in = $z->getStream($best['name']); $o = fopen($out, 'wb'); stream_copy_to_stream($in, $o); fclose($o); fclose($in); $z->close();
    return fopen($out, 'rb');
  }
  return fopen($file, 'rb');
}
// an address as written by the committees, with the direction spelled out ("2229 South Halsted") shortened as on the map;
// a direction that is the street's name ("1500 North Ave") stays
function portal_contrib_addr($a) {
  $a = strtoupper(str_replace('.', '', (string) $a));
  return preg_replace_callback('/^(\d+[A-Z]?(?:\s*-\s*\d+)?)\s+(NORTH|SOUTH|EAST|WEST)\s+(?!(?:AVE|AVENUE|ST|STREET|RD|ROAD|BLVD|DR|DRIVE|PL|PLACE|CT|PKWY|TER|LN|WAY|HWY)\b)/',
    fn($m) => $m[1] . ' ' . $m[2][0] . ' ', $a);
}
/* ---- The FEC's own layout ----
 * The Federal Election Commission's contributions file (one row a receipt: CMTE_ID, AMNDT_IND, RPT_TP, TRANSACTION_PGI,
 * IMAGE_NUM, TRANSACTION_TP, ENTITY_TP, NAME, CITY, STATE, ZIP_CODE, EMPLOYER, OCCUPATION, TRANSACTION_DT, TRANSACTION_AMT,
 * OTHER_ID, TRAN_ID, FILE_NUM, MEMO_CD, MEMO_TEXT, SUB_ID, with the committee's and candidate's details joined on: CMTE_NM,
 * CMTE_TP, CMTE_PTY_AFFILIATION, CAND_NAME, CAND_OFFICE, CAND_OFFICE_ST, ...). It gives no street address, so an
 * organization is joined to a place by its ZIP code and name, and the names must match closely (see portal_fec_same).
 * Kept: gifts from organizations (ENTITY_TP ORG, PAC, COM, PTY or CCM; not individuals or candidates), not memo entries
 * (MEMO_CD X, which repeat a gift reported elsewhere) and not refunds (TRANSACTION_TP 20Y, 21Y, 22Y, 22Z) or amounts below 0. */
const PORTAL_FEC_TP = ['H' => 'House candidate', 'S' => 'Senate candidate', 'P' => 'Presidential candidate', 'X' => 'Political party', 'Y' => 'Political party', 'Z' => 'Political party (nonfederal account)',
  'N' => 'Political action committee (PAC)', 'Q' => 'Political action committee (PAC)', 'O' => 'Super PAC (independent expenditures only)', 'U' => 'Single-candidate independent expenditure committee',
  'V' => 'PAC with a non-contribution account', 'W' => 'PAC with a non-contribution account', 'I' => 'Independent expenditure filer', 'E' => 'Electioneering communication filer', 'C' => 'Communication cost filer', 'D' => 'Delegate committee'];
const PORTAL_FEC_KIND = ['15' => 'contribution', '15E' => 'earmarked contribution', '15C' => 'contribution', '11' => 'contribution', '10' => 'contribution to a Super PAC', '15Z' => 'in-kind', '15J' => 'contribution (joint fundraising)', '18J' => 'contribution (joint fundraising)', '18K' => 'transfer', '24K' => 'contribution', '24Z' => 'in-kind', '30' => 'contribution (convention account)', '31' => 'contribution (headquarters account)', '32' => 'contribution (recount account)'];
function portal_fec_party($p) { $p = strtoupper(trim((string) $p)); return ['DEM' => 'Democratic', 'DFL' => 'Democratic', 'REP' => 'Republican', 'LIB' => 'Libertarian', 'GRE' => 'Green', 'IND' => 'Independent', 'CON' => 'Constitution', 'NNE' => '', 'NON' => '', 'UNK' => '', 'OTH' => 'Other'][$p] ?? ($p === '' ? '' : $p); }
// two organization names close enough to join by ZIP code alone: the same once tidied, or most words in common both ways
function portal_fec_same($a, $b) {
  $a = portal_norm($a); $b = portal_norm($b);
  if ($a === '' || $b === '') return false;
  if ($a === $b) return true;
  $ta = array_unique(explode(' ', $a)); $tb = array_unique(explode(' ', $b));
  return count(array_intersect($ta, $tb)) / max(count($ta), count($tb)) >= 0.75;
}
// the ZIP code a point is in (the ZIP code outlines in data/boundaries.geojson)
function portal_zip_at($lat, $lon) {
  static $Z = null;
  if ($Z === null) { $Z = [];
    foreach ((read_json('boundaries.geojson', [])['features'] ?? []) as $f) { if (($f['properties']['layer'] ?? '') !== 'zip') continue;
      $g = $f['geometry']; $Z[] = [(string) $f['properties']['id'], $g['type'] === 'Polygon' ? [$g['coordinates']] : $g['coordinates']]; } }
  if (!is_numeric($lat) || !is_numeric($lon)) return '';
  $x = (float) $lon; $y = (float) $lat;
  foreach ($Z as [$zip, $polys]) foreach ($polys as $poly) { $ring = $poly[0]; $c = false;
    for ($i = 0, $n = count($ring), $j = $n - 1; $i < $n; $j = $i++) { [$x1, $y1] = $ring[$j]; [$x2, $y2] = $ring[$i];
      if ((($y2 > $y) !== ($y1 > $y)) && ($x < ($x1 - $x2) * ($y - $y2) / (($y1 - $y2) ?: 1e-12) + $x2)) $c = !$c; }
    if ($c) return $zip; }
  return '';
}
/* Gifts from people, credited to their employer: the FEC lists each person's employer by name only, with no location, so a
 * gift joins a place only when the employer's name (tidied as portal_norm does) is the name or legal name of places at one
 * address and no other: a name found at several addresses (a chain, a company with several sites) is skipped. Names that
 * are no employer (self-employed, retired, none, ...) and names too general to tell apart are skipped too. */
const PORTAL_FEC_NOT_EMPLOYER = ['self', 'self employed', 'selfemployed', 'retired', 'none', 'not employed', 'unemployed', 'n a', 'na', 'homemaker', 'student', 'disabled',
  'information requested', 'requested', 'info requested', 'information requested per best efforts', 'entrepreneur', 'owner', 'consultant', 'attorney', 'physician', 'various', 'refused', 'retiree'];
const PORTAL_FEC_GENERAL = ['city', 'state', 'county', 'illinois', 'university', 'hospital', 'school', 'church', 'bank', 'us', 'usa', 'government', 'federal', 'board education', 'park district'];
function portal_emp_index() {
  $I = [];
  foreach (map_records(false, true) as $id => $r) foreach (array_unique(array_filter([portal_norm($r['name']), portal_norm($r['legal'] ?? '')])) as $k) $I[$k][$id] = $r['akey'] ?? '';
  return $I;
}
function portal_emp_places(&$I, &$cache, $emp) {
  $k = portal_norm($emp);
  if (isset($cache[$k])) return $cache[$k];
  $ok = $k !== '' && strlen($k) >= 4 && !in_array($k, PORTAL_FEC_NOT_EMPLOYER, true) && !in_array($k, PORTAL_FEC_GENERAL, true) && !preg_match('/^(self|retired|not employed|none)\b/', $k);
  $ids = $ok ? ($I[$k] ?? []) : [];
  $at = array_unique(array_filter(array_values($ids)));
  return $cache[$k] = ($ids && count($at) === 1) ? array_keys($ids) : [];
}
/* Gifts from people who are owners or officers of a business on the map (the City's Business Owners data, data/owners.json,
 * by license account): the donor's first and last name (the FEC's "LAST, FIRST MIDDLE") must be an owner's or officer's,
 * the middle initials must not differ where both are given, the donor must give an Illinois address, and the name must be
 * found among the owners of places at one address only (a common name, or someone with businesses at several addresses,
 * is skipped). Owners that are companies are left out. */
const PORTAL_NAME_SUFFIX = ['jr', 'sr', 'ii', 'iii', 'iv', 'mr', 'mrs', 'ms', 'dr', 'md', 'esq', 'phd'];
function portal_person_key($first, $last) { $f = preg_replace('/[^a-z]/', '', strtolower($first)); $l = preg_replace('/[^a-z]/', '', strtolower($last)); return strlen($f) >= 2 && strlen($l) >= 2 ? "$f|$l" : ''; }
// [key "first|last", middle initial] from an owner's name ("Ron M. Anderson") or an FEC name ("ANDERSON, RON M")
function portal_person($name, $fec) {
  $name = trim((string) $name);
  if ($fec) { if (strpos($name, ',') === false) return ['', '']; [$last, $rest] = array_map('trim', explode(',', $name, 2)); $t = preg_split('/[\s.]+/', strtolower($rest), -1, PREG_SPLIT_NO_EMPTY); }
  else { $t = preg_split('/[\s.,]+/', strtolower($name), -1, PREG_SPLIT_NO_EMPTY); $t = array_values(array_filter($t, fn($w) => !in_array($w, PORTAL_NAME_SUFFIX, true))); if (count($t) < 2) return ['', '']; $last = array_pop($t); }
  $t = array_values(array_filter($t, fn($w) => !in_array($w, PORTAL_NAME_SUFFIX, true)));
  if (!$t) return ['', ''];
  return [portal_person_key($t[0], preg_replace('/\s+(jr|sr|ii|iii|iv)$/i', '', $last)), isset($t[1]) ? $t[1][0] : ''];
}
function portal_owner_index() {
  $own = json_decode((string) @file_get_contents(DATA_DIR . 'owners.json'), true)['accounts'] ?? [];
  $acct = [];   // license account => place IDs
  foreach (read_json('businesses.json', []) as $b) { $id = ($b['ACCOUNT NUMBER'] ?? '') . '-' . ($b['SITE NUMBER'] ?? ''); foreach (split_list(($b['all_account_numbers'] ?? '') ?: ($b['ACCOUNT NUMBER'] ?? '')) as $a) $acct[$a][] = $id; }
  $recs = map_records(false, true); $I = [];
  foreach ($acct as $a => $ids) {
    foreach (($own[$a]['owners'] ?? []) as $o) {
      [$nm, $title] = [(string) ($o[0] ?? ''), (string) ($o[1] ?? '')];
      if ($nm === '' || preg_match('/\b(inc|llc|l\.l\.c|corp|corporation|company|co|ltd|lp|llp|trust|holdings|group|partners|bank|association|foundation|church|university)\b\.?/i', $nm)) continue;
      [$k, $mi] = portal_person($nm, false); if ($k === '') continue;
      foreach ($ids as $id) if (isset($recs[$id])) $I[$k][$id] = ['akey' => $recs[$id]['akey'] ?? '', 'name' => $nm, 'title' => $title, 'mi' => $mi];
    }
  }
  return $I;
}
// every place on the map by ZIP code: [zip => [id => [name, other names]]]
function portal_places_by_zip() {
  $ll = [];
  foreach (PUBLIC_RECORD_FILES as $file => [$list]) foreach ((read_json($file, [])[$list] ?? []) as $e) if (isset($e['key'], $e['lat'], $e['lon'])) $ll[(string) $e['key']] = [$e['lat'], $e['lon'], (string) ($e['zip'] ?? '')];
  $Z = [];
  foreach (map_records(false, true) as $id => $r) {
    $zip = substr((string) ($r['zip'] ?? ''), 0, 5);
    if (!preg_match('/^\d{5}$/', $zip) && isset($ll[$id])) $zip = preg_match('/^\d{5}/', $ll[$id][2]) ? substr($ll[$id][2], 0, 5) : portal_zip_at($ll[$id][0], $ll[$id][1]);
    if (preg_match('/^\d{5}$/', $zip)) $Z[$zip][$id] = [$r['name'], trim(($r['legal'] ?? '') . ' ' . ($r['others'] ?? ''))];
  }
  return $Z;
}
function portal_build_contrib($src, &$log, $file) {
  $C = PORTAL_CONTRIB[$src];
  if (!$file || !is_file($file)) throw new RuntimeException('Choose the contributions file (CSV, tab-separated, .zip or .gz) to upload.');
  $fh = portal_contrib_open($file);
  $first = fgets($fh); if ($first === false) throw new RuntimeException('The uploaded file is empty.');
  $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);
  $sep = substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',';
  $head = array_map(fn($h) => trim($h, " \t\r\n\""), str_getcsv(rtrim($first, "\r\n"), $sep));
  $ix = array_flip($head);
  $fec = isset($ix['CMTE_ID'], $ix['TRANSACTION_AMT']);   // the FEC's own layout
  foreach ($fec ? ['CMTE_ID', 'ENTITY_TP', 'NAME', 'ZIP_CODE', 'TRANSACTION_DT', 'TRANSACTION_AMT'] : ['LastOnlyName', 'Address1', 'RcvDate', 'Amount', 'CommitteeID', 'CommitteeName'] as $c)
    if (!isset($ix[$c])) throw new RuntimeException("This doesn't look like a contributions file in the expected layout: it has no $c column.");
  if ($fec && $src !== 'fedc') throw new RuntimeException("This is a Federal Election Commission file: upload it on the Federal campaign contributions card.");
  $Z = $fec ? portal_places_by_zip() : [];
  $EI = $fec ? portal_emp_index() : []; $EC = []; $E = []; $nInd = 0; $nEmp = 0;
  $OI = $fec ? portal_owner_index() : []; $O = []; $nOwn = 0;
  $col = fn($r, $c) => isset($ix[$c]) ? trim((string) ($r[$ix[$c]] ?? '')) : '';
  $na = fn($v) => in_array($v, ['', 'NA', 'N/A', 'NULL'], true) ? '' : $v;
  $P = portal_places_at();
  $KIND = ['1A' => 1, '2A' => 1, '5A' => 1];
  $G = []; $n = 0; $nOrg = 0; $nKept = 0; $dmin = ''; $dmax = ''; $idFec = 0; $idNum = 0;
  while (($line = fgets($fh)) !== false) {
    // a quoted field can run over lines
    while (substr_count($line, '"') % 2 === 1 && ($more = fgets($fh)) !== false) $line .= $more;
    $r = str_getcsv(rtrim($line, "\r\n"), $sep);
    if (count($r) < 3) continue;
    $n++;
    $cidAll = $col($r, $fec ? 'CMTE_ID' : 'CommitteeID'); if (preg_match('/^C\d{8}$/', $cidAll)) $idFec++; elseif (preg_match('/^\d+$/', $cidAll)) $idNum++;
    if ($n % 20000 === 0) portal_progress(number_format($n) . ' rows read so far, ' . number_format($nKept) . ' gifts matched');
    if ($fec) {
      $et = strtoupper($col($r, 'ENTITY_TP'));
      if (strtoupper($col($r, 'MEMO_CD')) === 'X') continue;
      $tp = strtoupper($col($r, 'TRANSACTION_TP')); if (in_array($tp, ['20Y', '21Y', '22Y', '22Z'], true)) continue;
      $dt = $col($r, 'TRANSACTION_DT');
      $date = preg_match('/^(\d{2})(\d{2})(\d{4})$/', $dt, $dm) ? "$dm[3]-$dm[1]-$dm[2]" : (preg_match('/^\d{4}-\d{2}-\d{2}/', $na($col($r, 'date'))) ? substr($col($r, 'date'), 0, 10) : '');
      $amt = round((float) $col($r, 'TRANSACTION_AMT'), 2);
      $cmte = function ($r) use ($col, $na) {
        $cand = portal_ws($na($col($r, 'CAND_NAME')));
        $office = ['H' => 'U.S. House', 'S' => 'U.S. Senate', 'P' => 'President'][strtoupper($col($r, 'CAND_OFFICE'))] ?? '';
        return ['name' => portal_ws($na($col($r, 'CMTE_NM'))) . ($cand !== '' ? ' (' . $cand . ($office ? ', ' . $office . ($col($r, 'CAND_OFFICE_ST') !== '' && $office !== 'President' ? ', ' . $col($r, 'CAND_OFFICE_ST') . ($col($r, 'CAND_OFFICE_DISTRICT') !== '' && $office === 'U.S. House' ? '-' . ltrim($col($r, 'CAND_OFFICE_DISTRICT'), '0') : '') : '') : '') . ')' : ''),
          'type' => PORTAL_FEC_TP[strtoupper($col($r, 'CMTE_TP'))] ?? 'Committee', 'party' => portal_fec_party($na($col($r, 'CMTE_PTY_AFFILIATION')) ?: $na($col($r, 'CAND_PTY_AFFILIATION'))), 'g' => []];
      };
      if ($et === 'IND') {   // a person's gift: by employer
        $nInd++;
        if ($date === '' || $amt < 0) continue;
        // an owner or officer of a place? (then not counted again by employer)
        [$pk, $pmi] = portal_person($col($r, 'NAME'), true);
        if ($pk !== '' && isset($OI[$pk]) && strtoupper($col($r, 'STATE')) === 'IL') {
          $hits = array_filter($OI[$pk], fn($x) => $pmi === '' || $x['mi'] === '' || $x['mi'] === $pmi);
          $at = array_unique(array_filter(array_column($hits, 'akey')));
          if ($hits && count($at) === 1) {
            $nOwn++;
            if ($dmin === '' || $date < $dmin) $dmin = $date; if ($date > $dmax) $dmax = $date;
            $m = array_keys($hits); sort($m); $g = &$O[implode(' ', $m)];
            $first = reset($hits); $who = $first['name'] . ($first['title'] !== '' ? ' (' . $first['title'] . ')' : '');
            $g['m'] = $m; $g['donors'][$who] = ($g['donors'][$who] ?? 0) + 1;
            $cid = $col($r, 'CMTE_ID'); $c = &$g['rc'][$cid];
            if (!isset($c)) $c = $cmte($r);
            $c['g'][] = [$date, $amt, PORTAL_FEC_KIND[$tp] ?? ($tp !== '' ? $tp : 'contribution'), portal_ws($col($r, 'NAME')), portal_ws($na($col($r, 'OCCUPATION')))];
            unset($c, $g);
            continue;
          }
        }
        $emp = portal_ws($na($col($r, 'EMPLOYER'))); if ($emp === '') continue;
        $m = portal_emp_places($EI, $EC, $emp); if (!$m) continue;
        $nEmp++;
        if ($dmin === '' || $date < $dmin) $dmin = $date; if ($date > $dmax) $dmax = $date;
        sort($m); $g = &$E[implode(' ', $m)];
        $g['m'] = $m; $g['donors'][$emp] = ($g['donors'][$emp] ?? 0) + 1;
        $cid = $col($r, 'CMTE_ID'); $c = &$g['rc'][$cid];
        if (!isset($c)) $c = $cmte($r);
        $c['g'][] = [$date, $amt, PORTAL_FEC_KIND[$tp] ?? ($tp !== '' ? $tp : 'contribution'), portal_ws($col($r, 'NAME')), portal_ws($na($col($r, 'OCCUPATION')))];
        unset($c, $g);
        continue;
      }
      if (!in_array($et, ['ORG', 'PAC', 'COM', 'PTY', 'CCM'], true)) continue;
      $donor = portal_ws($col($r, 'NAME')); if ($donor === '') continue;
      $nOrg++;
      $zip = $na($col($r, 'zip5')) ?: substr(preg_replace('/\D/', '', $col($r, 'ZIP_CODE')), 0, 5);
      if (!isset($Z[$zip])) continue;
      $m = []; foreach ($Z[$zip] as $id => [$name, $others]) if (portal_fec_same($donor, $name) || ($others !== '' && portal_fec_same($donor, $others))) $m[] = $id;
      if (!$m) continue;
      if ($date === '' || $amt < 0) continue;
      $nKept++;
      if ($dmin === '' || $date < $dmin) $dmin = $date; if ($date > $dmax) $dmax = $date;
      sort($m); $g = &$G[implode(' ', $m)];
      $g['m'] = $m; $g['donors'][$donor] = ($g['donors'][$donor] ?? 0) + 1;
      $cid = $col($r, 'CMTE_ID');
      $c = &$g['rc'][$cid];
      if (!isset($c)) $c = $cmte($r);
      $c['g'][] = [$date, $amt, PORTAL_FEC_KIND[$tp] ?? ($tp !== '' ? $tp : 'contribution')];
      unset($c, $g);
      continue;
    }
    if (strtoupper($col($r, 'Archived')) === 'TRUE' || strtoupper($col($r, 'archived')) === 'TRUE') continue;
    $d2 = $na($col($r, 'D2Part'));
    if ($d2 !== '' && !isset($KIND[$d2])) continue;
    if ($na($col($r, 'FirstName')) !== '') continue;   // a person's gift
    $donor = portal_ws($na($col($r, 'LastOnlyName')) ?: $na($col($r, 'donor_name')));
    if ($donor === '') continue;
    $nOrg++;
    $city = strtoupper($na($col($r, 'City')));
    if ($city !== '' && $city !== 'CHICAGO' && $city !== 'CICERO') continue;
    $k = addr_key(portal_contrib_addr($na($col($r, 'Address1')))); if ($k === '' || empty($P['at'][$k])) continue;
    $m = [];
    foreach ($P['at'][$k] as $id => [$name, $others]) {
      $best = 0; foreach (array_filter([$name, $others]) as $nm) $best = max($best, portal_sim($donor, $nm));
      if ($best >= 0.7) $m[] = $id;
    }
    if (!$m) continue;
    $date = substr($col($r, 'RcvDate'), 0, 10);
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $date, $dm)) $date = sprintf('%04d-%02d-%02d', $dm[3], $dm[1], $dm[2]);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) continue;
    $amt = round((float) preg_replace('/[^0-9.\-]/', '', $col($r, 'Amount')), 2);
    $nKept++;
    if ($dmin === '' || $date < $dmin) $dmin = $date; if ($date > $dmax) $dmax = $date;
    sort($m); $g = &$G[implode(' ', $m)];
    $g['m'] = $m; $g['donors'][$donor] = ($g['donors'][$donor] ?? 0) + 1;
    $cid = $col($r, 'CommitteeID');
    $c = &$g['rc'][$cid];
    $c ??= ['name' => portal_ws($na($col($r, 'CommitteeName'))), 'type' => portal_ws($na($col($r, 'TypeOfCommittee'))), 'party' => portal_ws($na($col($r, 'CmtePartyAffiliation'))), 'g' => []];
    $c['g'][] = [$date, $amt, $d2 === '' ? '1A' : $d2];
    unset($c, $g);
  }
  fclose($fh);
  portal_rm(rtrim(portal_dir('contrib-unzip'), '/'));
  if (!$nKept && !$nEmp && !$nOwn) throw new RuntimeException(number_format($n) . ' rows read, but no gifts from organizations ' . ($fec ? 'named like a place on the map in the same ZIP code' : 'at the address of a place on the map') . ($fec ? ', and no gifts from people whose employer is a place on the map' : '') . '.');
  $cur = read_json($C['file'] . '.json', []);
  // the entries, each keeping its key while it is on any of the same places as before ($pre: PC-, FC- or, for gifts from
  // people by employer, FC-E)
  $build = function ($G, $curList, $pre, &$rows, &$new, &$kept) use ($P) {
    $keyById = []; $max = 0; $used = [];
    foreach ($curList as $e) { foreach ($e['match'] as $id) $keyById[$id][] = $e['key']; if (preg_match('/^' . $pre . '(\d+)$/', $e['key'], $mm)) $max = max($max, (int) $mm[1]); }
    $tot = fn($g) => array_sum(array_map(fn($c) => array_sum(array_column($c['g'], 1)), $g['rc']));
    uasort($G, fn($p, $q) => $tot($q) <=> $tot($p));
    $out = [];
    foreach ($G as $g) {
      $rc = []; $det = []; $y = [];
      $cs = $g['rc']; uasort($cs, fn($p, $q) => array_sum(array_column($q['g'], 1)) <=> array_sum(array_column($p['g'], 1)));
      foreach ($cs as $cid => $c) {
        $gs = $c['g']; usort($gs, fn($p, $q) => strcmp($q[0], $p[0]));
        $ds = array_column($gs, 0);
        $rc[] = [(string) $cid, $c['name'], $c['type'], $c['party'], round(array_sum(array_column($gs, 1)), 2), count($gs), min($ds), max($ds)];
        $det[] = $gs;
        foreach ($gs as $z) $y[substr($z[0], 0, 4)] = round(($y[substr($z[0], 0, 4)] ?? 0) + $z[1], 2);
      }
      ksort($y);
      arsort($g['donors']); $donors = array_keys($g['donors']);
      $key = null;
      foreach ($g['m'] as $id) { foreach ($keyById[$id] ?? [] as $kk) if (!isset($used[$kk])) { $key = $kk; break 2; } }
      if ($key) $kept++; else { $key = $pre . (++$max); $new++; }
      $used[$key] = 1;
      $e = ['key' => $key, 'match' => $g['m'], 'donor' => $donors[0], 'also' => array_slice($donors, 1, 4), 'rc' => $rc,
        'total' => round(array_sum(array_column($rc, 4)), 2), 'n' => array_sum(array_column($rc, 5)), 'first' => min(array_column($rc, 6)), 'latest' => max(array_column($rc, 7)), 'y' => $y ?: new stdClass()];
      $at = []; foreach ($g['m'] as $id) foreach ($P['at'] as $list) if (isset($list[$id])) { $at[$id] = $list[$id]; break; }
      if (!$at) foreach ($g['m'] as $id) { $mr = map_records(false, true)[$id] ?? null; if ($mr) $at[$id] = [$mr['name'], '']; }
      portal_bv_own($e, $g['m'], $at);
      if (!empty($e['own'])) $e['address'] = (string) (map_records(false, true)[$g['m'][0]]['address'] ?? '');
      $out[] = $e; $rows[$key] = $det;
    }
    return $out;
  };
  $rows = []; $new = 0; $kept = 0; $newE = 0; $keptE = 0;
  $sites = $build($G, $cur['sites'] ?? [], $C['prefix'] . '-', $rows, $new, $kept);
  $emp = $fec ? $build($E, $cur['emp'] ?? [], $C['prefix'] . '-E', $rows, $newE, $keptE) : [];
  $newO = 0; $keptO = 0;
  $ownr = $fec ? $build($O, $cur['ownr'] ?? [], $C['prefix'] . '-O', $rows, $newO, $keptO) : [];
  $today = date('n/j/Y');
  portal_stage_file($src, $C['file'] . '.json', ['source' => $fec ? 'Federal Election Commission: contributions received by federal political committees' : $C['source'], 'updated' => $today, 'range' => [$dmin, $dmax], 'count' => ['rows' => $n, 'orgRows' => $nOrg, 'personRows' => $nInd]]
    + ($fec ? ['joined' => "joined where the organization's name closely matches the place's and its ZIP code is the place's (the FEC's receipts give no street address)"] : []) + ['sites' => $sites] + ($fec ? ['emp' => $emp, 'ownr' => $ownr] : []));
  portal_stage_file($src, $C['file'] . '_rows.json', ['updated' => $today, 'sites' => $rows ?: new stdClass()]);
  $places = count(array_unique(array_merge([], ...array_column($sites, 'match'))));
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  $total = array_sum(array_column($sites, 'total'));
  // which kind of committee IDs the file has: the FEC's look like C00123456, the State Board of Elections' are plain numbers
  $warn = [];
  if ($fec) $warn[] = 'From the FEC\'s file, which has no street addresses: organizations are joined to places by ZIP code and a closely matching name.';
  if ($src === 'fedc' && $idNum > $idFec) $warn[] = 'Check the file: most of its committee IDs are plain numbers, as in the Illinois State Board of Elections\' data, not federal committee IDs (like C00123456). If this is the Illinois file, discard it and upload it on the Political contributions (IL) card.';
  if ($src === 'pol' && $idFec > $idNum) $warn[] = 'Check the file: most of its committee IDs look like federal committee IDs (like C00123456). If this is a federal file, discard it and upload it on the Federal campaign contributions card.';
  $lines = [...$warn, number_format($n) . ' rows in the file, ' . number_format($nOrg) . ' of them gifts from organizations' . ($fec ? ', ' . number_format($nInd) . ' from people' : ''),
    number_format($nKept) . ' gifts from organizations ($' . number_format($total) . ') from ' . count($sites) . ($fec ? ' organizations named closely like a place in the same ZIP code' : ' organizations at the address of a place with a like name') . ($dmin ? ", $dmin to $dmax" : ''),
    "on $places places ($kept organizations already on the map, $new new" . ($gone ? ", $gone no longer matched" : '') . ')'];
  if ($fec) $lines[] = number_format($nOwn) . ' gifts from people ($' . number_format(array_sum(array_column($ownr, 'total'))) . ') who are owners or officers of a place on the map, at ' . count($ownr) . ' places (names found at one address only)';
  if ($fec) $lines[] = number_format($nEmp) . ' gifts from people ($' . number_format(array_sum(array_column($emp, 'total'))) . ') whose employer is a place on the map, at ' . count($emp) . ' employers (names found at one address only)';
  return ['lines' => $lines];
}
function portal_build_pol(&$log, $file = null) { return portal_build_contrib('pol', $log, $file); }
function portal_build_fedc(&$log, $file = null) { return portal_build_contrib('fedc', $log, $file); }

/* ---------------- Asbestos and demolition notifications (City) ----------------
 * Notices of intent for asbestos abatement and demolition (Municipal Code 11-4 Article XVIII) filed with the City (the
 * Department of Public Health, now the Department of Environment): Asbestos and Demolition Notification on the Chicago Data
 * Portal. Like building violations, they are joined to every place on the map at the notice's address (the notice names the
 * building's owner or the contractor, not the business inside), in the map area; an address whose only places are Data Axle
 * or Mergent listings shows them by name and address alone. data/asb.json: {sites: [{key AS-n, match, address, n: [[start,
 * end, type, owner or applicant, comment, application ID], ...] newest first}], types: [notification types]}. An address keeps
 * its key from one update to the next. Can also be read from the dataset's CSV export (an upload), as when it was added. */
const PORTAL_ASB_ID = 'qhb4-qx8k';
function portal_build_asb(&$log, $file = null) {
  $P = portal_places_at();
  $cur = read_json('asb.json', []);
  $keyOf = []; $max = 0;
  foreach ($cur['sites'] ?? [] as $e) { $keyOf[$e['address']] = $e['key']; if (preg_match('/^AS-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]); }
  $A = []; $T = []; $n = 0; $nIn = 0; $up = fn($a) => strtoupper(portal_ws($a));
  $date = function ($s) { $d = portal_bv_iso($s); return ($d !== '' && $d >= '1980' && $d <= '2100') ? $d : ''; };
  $each = function ($x) use (&$A, &$T, &$n, &$nIn, $P, $up, $date) {
    $n++;
    if (!portal_ca($x['LATITUDE'] ?? '', $x['LONGITUDE'] ?? '')) return;
    $nIn++;
    $a = $up($x['ADDRESS'] ?? ''); $k = addr_key($a); if ($k === '' || empty($P['at'][$k])) return;
    $t = portal_ws($x['NOTIFICATION TYPE'] ?? ''); if (!isset($T[$t])) $T[$t] = count($T);
    $s = $date($x['START DATE'] ?? ''); $e = $date($x['END DATE'] ?? ''); if ($e !== '' && $s !== '' && $e < $s) $e = '';
    $c = portal_ws($x['COMMENT'] ?? '', 300); if (preg_match('/^[\d\s.\-]*$/', $c)) $c = '';
    $A[$a]['k'] = $k;
    $A[$a]['n'][] = [$s, $e, $T[$t], portal_ws($x['OWNER/APPLICANT'] ?? '', 200), $c, portal_ws($x['APPLICATION ID'] ?? '')];
  };
  $need = ['NOTIFICATION TYPE', 'ADDRESS', 'START DATE', 'LATITUDE', 'LONGITUDE'];
  if ($file) {   // the dataset's CSV export
    $fh = portal_contrib_open($file);
    $head = fgetcsv($fh); if (!$head) throw new RuntimeException('The uploaded file is empty.');
    $head = array_map(fn($h) => strtoupper(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))), $head);
    foreach ($need as $c) if (!in_array($c, $head, true)) throw new RuntimeException("This doesn't look like the Asbestos and Demolition Notification file: it has no $c column.");
    while (($r = fgetcsv($fh)) !== false) { if (count($r) < count($head)) $r = array_pad($r, count($head), ''); $each(array_combine($head, array_slice($r, 0, count($head)))); if ($n % 20000 === 0) portal_progress(number_format($n) . ' rows read so far'); }
    fclose($fh); portal_rm(rtrim(portal_dir('contrib-unzip'), '/'));
  } else portal_rows(PORTAL_ASB_ID, portal_boxes('LOCATION'), $need, $each, $log);
  $sites = []; $new = 0; $kept = 0; $tot = 0; $ds = [];
  foreach ($A as $a => $g) {
    $ns = $g['n']; usort($ns, fn($p, $q) => strcmp($q[0], $p[0]) ?: strcmp($q[5], $p[5]));
    $ids = array_keys($P['at'][$g['k']]);
    if (isset($keyOf[$a])) { $key = $keyOf[$a]; $kept++; } else { $key = 'AS-' . (++$max); $new++; }
    $e = ['key' => $key, 'match' => $ids, 'address' => $a, 'n' => $ns];
    portal_bv_own($e, $ids, $P['at'][$g['k']]);
    $sites[] = $e; $tot += count($ns); foreach ($ns as $x) if ($x[0] !== '' && $x[0] <= date('Y-m-d')) $ds[] = $x[0];
  }
  usort($sites, fn($p, $q) => strcmp($q['n'][0][0], $p['n'][0][0]) ?: strcmp($p['address'], $q['address']));
  $out = ['source' => 'City of Chicago, Department of Environment: Asbestos and Demolition Notification (Chicago Data Portal)', 'updated' => date('n/j/Y'),
    'range' => $ds ? [min($ds), max($ds)] : ($cur['range'] ?? ['', '']), 'count' => ['rows' => $n, 'inArea' => $nIn], 'types' => array_keys($T), 'sites' => $sites];
  portal_stage_file('asb', 'asb.json', $out);
  $own = count(array_filter($sites, fn($e) => !empty($e['own'])));
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  return ['lines' => [number_format($nIn) . ' notifications in the map area (of ' . number_format($n) . '); ' . number_format($tot) . ' of them at addresses with a place on the map',
    number_format(count($sites)) . " addresses ($kept already on the map, $new new" . ($gone ? ", $gone no longer with a notification" : '') . "), $own of them where the only places are Data Axle or Mergent listings",
    'Notifications starting ' . ($out['range'][0] ?: '—') . ' to ' . ($out['range'][1] ?: '—')]];
}

/* ---------------- Certified firms (City) ----------------
 * The City's directory of certified firms (Department of Procurement Services, chicago.mwdbe.com: MBE, WBE, VBE, BEPD, DBE
 * and ACDBE firms, certified by the City or Cook County), as downloaded from the directory's search and uploaded here. A
 * firm is joined to a place on the map only when its physical address is the place's and its company or DBA name is like the
 * place's, so a firm at a home or shared office with no such place is left out. Kept for the map: the names, certification
 * types, certifying agency, dates (certified, renewal, expiration) and capability. Left out: owners' ethnicity, phone, fax and
 * email (the directory asks that it not be used for unsolicited contact). data/cert.json: {sites: [{key CF-n, match, firms:
 * [[company, DBA, [types], agency, certified, renewal, expiration, capability, owner], ...]}]}. A firm keeps its key while it
 * is on any of the same places as before. */
function portal_build_cert(&$log, $file = null) {
  if (!$file || !is_file($file)) throw new RuntimeException("Choose the directory's download (CSV) to upload.");
  $fh = portal_contrib_open($file);
  $head = null; $skipped = 0;
  while (($r = fgetcsv($fh)) !== false) { if ($r && in_array('Company Name', array_map('trim', $r), true)) { $head = array_map('trim', $r); break; } if (++$skipped > 50) break; }
  if (!$head) throw new RuntimeException("This doesn't look like the certified firms directory's download: it has no Company Name column.");
  $ix = []; foreach ($head as $i => $h) if ($h !== '' && !isset($ix[$h])) $ix[$h] = $i;   // (the mailing address repeats City, State, Zip: the first are the physical address's)
  foreach (['Company Name', 'Physical Address', 'Certification Type'] as $c) if (!isset($ix[$c])) throw new RuntimeException("The directory's download has no $c column.");
  $col = function ($r, $c) use ($ix) { if (!isset($ix[$c])) return ''; $v = trim((string) ($r[$ix[$c]] ?? '')); return mb_check_encoding($v, 'UTF-8') ? $v : mb_convert_encoding($v, 'UTF-8', 'Windows-1252'); };   // (the directory's download is Windows-1252)
  $blankDba = fn($s) => preg_match('/^(N\/?A|NONE|SAME|NULL|-+|\.)?$/i', trim($s)) ? '' : $s;
  $sim = 'portal_cert_sim';
  $iso = fn($s) => preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $s, $m) ? sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]) : '';
  $P = portal_places_at();
  $F = []; $n = 0; $nChi = 0;
  while (($r = fgetcsv($fh)) !== false) {
    if (count($r) < 5) continue;
    $n++;
    $city = strtoupper($col($r, 'City'));
    if ($city !== 'CHICAGO' && $city !== 'CICERO') continue;
    $nChi++;
    $a = preg_replace('/,?\s*(SUITE|STE|UNIT|FL|FLOOR|RM|ROOM|#)\b.*$/i', '', $col($r, 'Physical Address'));
    $k = addr_key(portal_contrib_addr($a)); if ($k === '' || empty($P['at'][$k])) continue;
    $co = portal_ws($col($r, 'Company Name')); $dba = portal_ws($blankDba($col($r, 'DBA Name')));
    $m = [];
    foreach ($P['at'][$k] as $id => [$name, $others]) {
      $best = 0; foreach (array_filter([$co, $dba]) as $x) foreach (array_filter([$name, $others]) as $y) $best = max($best, $sim($x, $y));
      if ($best >= 0.7) $m[] = $id;
    }
    if (!$m) continue;
    sort($m);
    $types = array_values(array_filter(array_map('trim', preg_split('/[,;\/]+/', $col($r, 'Certification Type')))));
    $cap = portal_ws(preg_replace('/\s+/', ' ', $col($r, 'Capability')), 400);
    $own = trim($col($r, 'Owner First') . ' ' . $col($r, 'Owner Last'));
    $key = implode(' ', $m) . '|' . strtoupper($co);
    if (isset($F[$key])) { $F[$key]['firm'][2] = array_values(array_unique(array_merge($F[$key]['firm'][2], $types))); continue; }   // (a firm listed once per certification)
    $F[$key] = ['m' => $m, 'firm' => [$co, $dba, $types, $col($r, 'Agency'), $iso($col($r, 'Certified')), $iso($col($r, 'Renewal')), $iso($col($r, 'Expiration')), $cap, $own]];
  }
  fclose($fh); portal_rm(rtrim(portal_dir('contrib-unzip'), '/'));
  if (!$F) throw new RuntimeException(number_format($n) . ' firms read, ' . number_format($nChi) . ' in Chicago or Cicero, but none at the address of a place on the map with a like name.');
  // one entry a set of places; keys kept while on any of the same places as before
  $G = []; foreach ($F as $f) { $gk = implode(' ', $f['m']); $G[$gk]['m'] = $f['m']; $G[$gk]['firms'][] = $f['firm']; }
  $cur = read_json('cert.json', []);
  $keyById = []; $max = 0; $used = [];
  foreach ($cur['sites'] ?? [] as $e) { foreach ($e['match'] as $id) $keyById[$id][] = $e['key']; if (preg_match('/^CF-(\d+)$/', $e['key'], $mm)) $max = max($max, (int) $mm[1]); }
  $sites = []; $new = 0; $kept = 0;
  foreach ($G as $g) {
    $key = null; foreach ($g['m'] as $id) { foreach ($keyById[$id] ?? [] as $kk) if (!isset($used[$kk])) { $key = $kk; break 2; } }
    if ($key) $kept++; else { $key = 'CF-' . (++$max); $new++; }
    $used[$key] = 1;
    usort($g['firms'], fn($p, $q) => strcmp($p[0], $q[0]));
    $e = ['key' => $key, 'match' => $g['m'], 'firms' => $g['firms']];
    $at = []; foreach ($g['m'] as $id) foreach ($P['at'] as $list) if (isset($list[$id])) { $at[$id] = $list[$id]; break; }
    portal_bv_own($e, $g['m'], $at);
    if (!empty($e['own'])) $e['address'] = (string) (map_records(false, true)[$g['m'][0]]['address'] ?? '');
    $sites[] = $e;
  }
  $out = ['source' => 'City of Chicago, Department of Procurement Services: directory of certified firms (MBE, WBE, VBE, BEPD, DBE, ACDBE)', 'updated' => date('n/j/Y'),
    'count' => ['rows' => $n, 'chicago' => $nChi], 'sites' => $sites];
  portal_stage_file('cert', 'cert.json', $out);
  $own = count(array_filter($sites, fn($e) => !empty($e['own'])));
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  return ['lines' => [number_format($n) . ' certified firms in the file, ' . number_format($nChi) . ' with a physical address in Chicago or Cicero',
    number_format(count($F)) . ' of them at the address of a place on the map with a like name, on ' . count($sites) . " entries ($kept already on the map, $new new" . ($gone ? ", $gone no longer matched" : '') . "), $own where the only places are Data Axle or Mergent listings"]];
}

// how alike a certified firm's name and a place's name are, 0 to 1: the same once tidied, or one inside the other (whole words, 5
// or more letters), or most of their distinctive words in common (words like Construction, Group or Consulting, and short ones,
// don't count, so "GLC Vending" is not "AMD Vending"; one word in common is not enough when either has two or more, so "Rocket
// Crane Services" is not "Rocket Productions" nor "America Environmental" "Chicago Environmental"); letters mostly in common count
// only for names with no distinctive words or with them in common
function portal_cert_sim($a, $b) {
  static $GEN = null;
  $GEN ??= array_flip(['CONSTRUCTION', 'CONSTRUCTIONS', 'GROUP', 'CONSULTING', 'CONSULTANTS', 'SERVICES', 'SERVICE', 'ENTERPRISES', 'ENTERPRISE', 'SOLUTIONS', 'ENGINEERING', 'MANAGEMENT',
    'VENDING', 'CONTRACTING', 'CONTRACTORS', 'CONTRACTOR', 'COMPANY', 'CORPORATION', 'ASSOCIATES', 'ASSOC', 'ASSOCS', 'SUPPLY', 'DESIGN', 'DEVELOPMENT',
    'PARTNERS', 'HOLDINGS', 'INDUSTRIES', 'SYSTEMS', 'TECHNOLOGIES', 'TECHNOLOGY', 'TRANSPORTATION', 'TRUCKING', 'LOGISTICS', 'CLEANING', 'MAINTENANCE', 'GENERAL',
    'STUDIO', 'STUDIOS', 'CAFE', 'EVENTS', 'PRODUCTIONS', 'MEDIA', 'MARKETING', 'REALTY', 'PROPERTIES', 'ELECTRIC', 'ELECTRICAL', 'MECHANICAL', 'PLUMBING', 'ROOFING', 'PAINTING',
    'STAFFING', 'INCORPORATED', 'LIMITED', 'INC', 'LLC', 'LTD', 'CORP', 'CO', 'THE', 'AND', 'OF']);
  // (distinctive words keep "Chicago", which portal_norm drops, so "Chicago Environmental" is not "America Environmental")
  // (words alike but for a letter, like Optic and Optics or Eletric and Electric, count as the same word)
  $eq = fn($x, $y) => $x === $y || (min(strlen($x), strlen($y)) >= 5 && levenshtein($x, $y) <= 1);
  $gen = function ($w) use ($GEN, $eq) { if (isset($GEN[$w])) return true; if (strlen($w) < 6) return false; foreach ($GEN as $g => $_) if (strlen($g) >= 6 && $eq($w, $g)) return true; return false; };
  $dw = fn($x) => array_values(array_filter(array_unique(preg_split('/\s+/', trim(preg_replace('/[^A-Z0-9 ]/', ' ', strtoupper((string) $x))))), fn($w) => $w === 'CHICAGO' || (strlen($w) >= 3 && !in_array(strtolower($w), PORTAL_STOP, true) && !$gen($w))));
  $sq = fn($x) => preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $x));
  if ($sq($a) !== '' && $sq($a) === $sq($b)) return 1;   // (the same but for spaces and punctuation: Lawn Care and Lawncare)
  $ta = $dw($a); $tb = $dw($b);
  $a = strtoupper(portal_norm($a)); $b = strtoupper(portal_norm($b));
  if ($a === '' || $b === '') return 0;
  if ($a === $b) return 1;
  $ok = true; $w = 0;
  if ($ta && $tb) { $n = count(array_filter($ta, function ($x) use ($tb, $eq) { foreach ($tb as $y) if ($eq($x, $y)) return true; return false; })); $r = $n / max(count($ta), count($tb)); $ok = $r > 0.5 || ($n >= 2 && $r >= 0.5); $w = $ok ? $n / min(count($ta), count($tb)) : 0; }
  elseif ($ta || $tb) $ok = false;
  if (!$ok) return 0;
  [$s, $l] = strlen($a) <= strlen($b) ? [$a, $b] : [$b, $a];
  if (strlen($s) >= 5 && preg_match('/\b' . preg_quote($s, '/') . '\b/', $l)) return 1;
  if (strlen($s) < 4) return 0;
  similar_text($a, $b, $pct);
  return max($w, $pct >= 80 ? $pct / 100 : 0);
}

/* ---------------- Property tax-exempt parcels (County) ----------------
 * Parcels the Cook County Assessor lists as exempt from property tax (Assessor - Property Tax-Exempt Parcels,
 * datacatalog.cookcountyil.gov/d/vgzx-68gb: the property of religious, charitable and educational organizations and of units of
 * government, granted by the Illinois Department of Revenue), one row a parcel a tax year from 2022 on. Like building violations,
 * a parcel is joined to every place on the map at its address (the owner of the parcel is not necessarily the business there),
 * in the map area; an address whose only places are Data Axle or Mergent listings shows them by name and address alone.
 * data/taxex.json: {sites: [{key EX-n, match, address, latest, p: [[PIN, owner, class, [tax years], government 1/0, owner number,
 * owner kind, owner group], ...]}], years: [first, last], groups: {group: [name, kind, parcels in Chicago]}}.
 * The owner number is the Assessor's number for an exempt owner (one an owner: 1 the City, 2 the County, 7 the Board of
 * Education...); it says nothing of the kind of exemption, so the owner's kind (the level of government, or religious,
 * educational or charitable) comes from the number for the large public owners and otherwise from the owner's name (a
 * "likely" kind). Owners with many parcels in Chicago are grouped under one clean name (portal_taxex_groups). An address keeps its key from one update to the next. Read from the County portal or from the dataset's
 * CSV export (an upload). The Assessor notes owner names have not been regularly updated since 2017. */
const PORTAL_TAXEX_ID = 'vgzx-68gb';
function portal_taxex_gov($o) {
  return (bool) preg_match('/\b(CITY OF|CHICAGO CITY|VILLAGE OF|COOK COUNTY|COUNTY OF|STATE OF|BOARD OF ED|BD OF ED|PARK DIST|TRANSIT AUTH|HSING AUTH|HOUSING AUTH|HOUSING ADMINISTRATION|LAND BANK|PUB BLDG|PUBLIC BUILDING|FOREST PRE|WATER RECL|RECLM DIST|SANITARY|METRO PIER|MEDICAL DIST|JR COLLEGE|CITY COLLEGES|CITYJR|SCHOOL DIST|U ?S POSTAL|UNITED STATES|U S A|USA\b|DEPT|DEPARTMENT|RTA|METRA|IL DEPT|ILL DEPT|ILLINOIS DEPT|AUTHORITY|AUTHOR\b|AUTHORTI|CHICAGO HSG|STREET$|ALLEY$|EXPRESSWAY$|UNIVERSITY OF ILLINOIS|BOARD OF TRUSTEES|CHICAGO PARK|CTA\b|PUBLIC LIBRARY|COLLEGE DISTRICT|DISTRICT \d+|U S GENERAL|GENERAL SERVICES ADM|CHICAGO STATE UNIV|NORTHEASTERN ILL|GOVERNORS STATE)\b/', strtoupper((string) $o))
    || preg_match('/^(STREET|ALLEY|EXPRESSWAY|CHICAGO|CITY|COUNTY)$/', strtoupper(trim((string) $o)));
}
/* the owner's kind: city, cityAg (the City's sister agencies), county, state, federal, regional, gov (another unit of
   government), row (a public way), pending, rel, edu, char, np (a nonprofit of no stated kind) */
const PORTAL_TAXEX_NUM = [
  '1' => ['city', 'City of Chicago'], '22' => ['city', 'City of Chicago (Department of Transportation)'],
  '5' => ['cityAg', 'Chicago Housing Authority'], '51' => ['cityAg', 'Chicago Housing Authority'], '7' => ['cityAg', 'Chicago Public Schools (Board of Education)'], '9' => ['cityAg', 'Chicago Park District'],
  '10' => ['cityAg', 'Chicago Transit Authority'], '5357' => ['cityAg', 'Public Building Commission of Chicago'], '3041' => ['cityAg', 'City Colleges of Chicago'],
  '2' => ['county', 'Cook County'], '3' => ['county', 'Housing Authority of Cook County'], '6' => ['county', 'Forest Preserves of Cook County'], '16' => ['county', 'Cook County (Highway Department)'], '25' => ['county', 'Cook County Land Bank Authority'],
  '11' => ['state', 'State of Illinois'], '12' => ['state', 'Illinois State Toll Highway Authority'], '18' => ['state', 'Illinois Department of Transportation'], '7756' => ['state', 'University of Illinois'],
  '4167' => ['state', 'Illinois Medical District Commission'], '4216' => ['state', 'Metropolitan Pier and Exposition Authority'],
  '15' => ['federal', 'U.S. General Services Administration'], '7712' => ['federal', 'United States of America'], '7764' => ['federal', 'U.S. Postal Service'], '7763' => ['federal', 'U.S. Department of State'],
  '7765' => ['federal', 'U.S. Army Corps of Engineers'], '7776' => ['federal', 'U.S. Army Corps of Engineers'],
  '13' => ['regional', 'Metropolitan Water Reclamation District'], '4666' => ['regional', 'RTA / Metra'],
  '14' => ['pending', 'Exempt status pending'], '6875' => ['row', 'Street'], '229' => ['row', 'Alley'], '2336' => ['row', 'Expressway'],
  '17' => ['rel', 'Archdiocese of Chicago (Catholic Bishop of Chicago)'], '8' => ['rel', 'Archdiocese of Chicago (Catholic Bishop of Chicago)'],
  '2012' => ['edu', 'DePaul University'], '3949' => ['edu', 'Loyola University Chicago'], '7735' => ['edu', 'University of Chicago'], '3389' => ['edu', 'Illinois Institute of Technology'],
  '4702' => ['edu', 'North Park University'], '6468' => ['edu', 'Saint Ignatius College Prep'], '4019' => ['edu', 'Lycée Français de Chicago'],
  '5629' => ['char', 'Rush University Medical Center'], '4809' => ['char', 'Norwegian American Hospital'], '2304' => ['char', 'Advocate Health and Hospitals'], '4422' => ['char', 'Mount Sinai Hospital'],
  '2024' => ['edu', 'DePaul University'], '4725' => ['edu', 'North Park University'], '4791' => ['edu', 'Northwestern University'], '1741' => ['edu', 'Columbia College Chicago'], '3342' => ['edu', 'Illinois College of Optometry'],
  '4732' => ['state', 'Northeastern Illinois University'], '495' => ['state', 'Chicago State University'], '3410' => ['state', 'Illinois Sports Facilities Authority'], '3368' => ['state', 'Illinois Department of Human Services'], '3404' => ['state', 'Illinois State Police'], '3369' => ['state', 'Illinois Department of Natural Resources'],
  '1156' => ['cityAg', 'Chicago Public Library'], '2022' => ['city', 'City of Chicago (Department of Aviation)'], '1151' => ['city', 'City of Chicago (O\'Hare Modernization)'],
  '7025' => ['char', 'The Salvation Army'], '937' => ['char', 'Catholic Charities'], '6319' => ['rel', 'Society of Mount Carmel (Carmelites)'], '6318' => ['rel', 'Society of Mount Carmel (Carmelites)'],
  '20' => ['rel', 'Chicago Center for Torah and Chesed'], '1108' => ['rel', 'Chicago Center for Torah and Chesed'], '1034' => ['rel', 'Church of Jesus Christ of Latter-day Saints'],
  '4780' => ['char', 'Northwestern Memorial Hospital'], '1265' => ['char', 'Ann & Robert H. Lurie Children\'s Hospital'], '3812' => ['char', 'Lawndale Christian Health Center'], '2606' => ['char', 'Foundation for Human Development'],
  '7049' => ['char', 'Thorek Memorial Hospital'], '4' => ['char', 'YMCA'], '7027' => ['char', 'The Salvation Army'], '4460' => ['char', 'NeighborSpace']];
function portal_taxex_kind($num, $name) {
  $num = ltrim(trim((string) $num), '0'); $o = strtoupper(portal_ws($name));
  if (isset(PORTAL_TAXEX_NUM[$num])) return PORTAL_TAXEX_NUM[$num][0];
  if ($o === '' ) return 'np';
  if (preg_match('/EXEMPT STATUS PENDING/', $o)) return 'pending';
  if (preg_match('/^(STREET|STREETS|ALLEY|ALLEYS|EXPRESSWAY|EXPWY|VACATED ALLEY|PUBLIC WAY)$/', $o)) return 'row';
  if (preg_match('/\b(UNITED STATES (OF )?AMER|UNITED STATES GOV|^U ?S (POSTAL|GOV|GEN|DEPT|ARMY|NAVY|POST)|POSTAL SERV|GENERAL SERVICES ADM|VETERANS AFFAIRS|DEPT OF VETERANS|FEDERAL (GOV|RESERVE|AVIATION))/', $o) && !preg_match('/\b(INC|CO|CORP|LLC|STEEL)\b/', $o)) return 'federal';
  if (preg_match('/(WATER RECL|RECLM DIST|RECLAMATION DIST|SANITARY DIST|\bRTA\b|METRA|COMMUTER RAIL|\bPACE\b|SUBURBAN BUS|WATER COMM)/', $o)) return 'regional';
  if (preg_match('/(STATE OF IL|^ST OF IL|\bIL(LINOIS)? (STATE|DEPT|DEP|ST TOLL|TOLL)|TOLL H(I)?(GH)?WAY|UNIV(ERSITY)? OF IL|BD OF TRUSTEES UNIV OF IL|CHICAGO STATE UNIV|NORTHEASTERN IL|NORTHEASTERN ILL|GOVERNORS STATE|MEDICAL DIST|PIER (&|AND) EXPO|SPORTS FAC|IL HSG DEV|IL HOUSING DEV)/', $o)) return 'state';
  if (preg_match('/(COOK COUNTY|COUNTY OF COOK|CO OF COOK|FOREST PRE|LAND BANK)/', $o)) return 'county';
  if (preg_match('/^(CITY OF CHICAGO|CHICAGO CITY OF|CHICAGO CITY|CITY|CHICAGO)$|^CITY OF CHGO|^CHGO CITY|CHICAGO DEPT|CITY OF CHICAGO DEPT/', $o)) return 'city';
  if (preg_match('/(CHICAGO (HOUSING|HSING|HSG)|\bCHA\b|CHICAGO (BOARD|BD) OF ED|BOARD OF EDUCATION|BD OF ED|CHICAGO PARK DIST|CHICAGO TRANSIT|CHICAGO PUB BLDG|PUBLIC BUILDING COMM|CITY COLL|CHICAGO CITY ?JR|CHICAGO PUBLIC LIB)/', $o)) return 'cityAg';
  if (preg_match('/(VILLAGE OF|TOWN OF|TOWNSHIP|SCHOOL DIST|SCH DIST|PARK DIST|LIBRARY DIST|FIRE PROT|HOUSING AUTH)/', $o)) return 'gov';
  $school = '/\b(UNIV|UNIVERSITY|COLLEGE|COLL|SCHO\w*|SCH|SCHL|ACADEMY|ACAD|SEMINARY|INST OF TECH|INSTITUTE OF TECH|LYCEE|MONTESSORI|EDUCATION|EDUC|LEARNING|CHARTER|PREP|HIGH SCH|ELEMENTARY|DUGSI|YESHIVA|YESHIVAS|MESIVTA|CHEDER|BAIS YAAKOV|KOLLEL|H\.S)\b/';
  if (preg_match($school, $o)) return 'edu';
  if (preg_match('/\b(HOSP|HOSPITAL|HOSPITALS|MEDICAL|MED CTR|MED CT|HEALTH|HLTH|HEALTHCARE|CLINIC)\b/', $o)) return 'char';   // (a hospital, even one named for a saint)
  if (preg_match('/\b(CHURCH|CHURCHES|CH|CHR|CHAPEL|PARISH|CATHOLIC|CATH|ARCHDIOC|ARCHDIOCESE|DIOCESE|BISHOP|TEMPLE|SYNAGOGUE|CONGREGATION|CONG|MOSQUE|MASJID|ISLAMIC|MUSLIM|TORAH|JEWISH|BAPTIST|BAPT|METHODIST|LUTHERAN|PRESBYTERIAN|PRESB|EPISCOPAL|PENTECOSTAL|APOSTOLIC|EVANGELICAL|EVANG|MINISTRY|MINISTRIES|MINISTR|MISSIONARY|MISSION|GOSPEL|TABERNACLE|CHRIST|CHRISTIAN|BIBLE|ORTHODOX|SISTERS|FATHERS|JESUIT|JESUITS|PROVINCE|KINGDOM HALL|JEHOVAH|BUDDHIST|HINDU|SIKH|GURDWARA|SHRINE|CONVENT|RECTORY|DEACONESS|SAINTS|ST JOHN|ST PAUL|ST MARY|PASTOR|REV|REVEREND|ASSEMBLY OF GOD|GOD|HOLY|ANGELS|MESSIAH|ZION|BETHEL|GRACE|FAITH|COVENANT|PROVINCE|ABBEY|FRIARS|FRIAR|BENEDICTINE|FRANCISCAN|FRANCISCANS|CARMELITE|DOMINICAN|DOMINICANS|VINCENTIAN|SALESIAN|CLARETIAN|MARIST|COV|JESUS|JEH|JEHOVAHS|SYN|IGLESIA|IGLES|7TH DAY|SEVENTH DAY|ADV|ADVENTIST|DAUGHTERS OF CHARITY|DAUGHTS|LUBAVITCH|SOKA GAKKAI|EVANGELISTIC|REVIVAL|SPIRITUAL|ASSM|MIN|MINIS|COGIC|AME|CME|UM|MB)\b/', $o)) return 'rel';
  if (preg_match('/\b(HOSP|HOSPITAL|HOSPITALS|MEDICAL|MED CTR|MED CT|HEALTH|CLINIC|FOUNDATION|FOUND|FND|YMCA|YWCA|BOYS|GIRLS|CLUB|SERVICES|SERV|SVCS|CENTER|CENTRE|CNTR|CTR|COMMUNITY|COMM|HOUSING|HSG|HOME|HOMES|SHELTER|CHARITIES|CHARITY|CHARITABLE|ASSOCIATION|ASSN|ASSOC|SOCIETY|LEAGUE|MUSEUM|LIBRARY|ZOO|ZOOLOGICAL|ARTS|THEATER|THEATRE|NEIGHBORSPACE|HABITAT|LAND TRUST|ALLIANCE|COUNCIL|AID|RELIEF|SALVATION ARMY|NFP|NOT FOR PROFIT|NOT-FOR-PROFIT|NONPROFIT|DEVELOPMENT CORP|DEV CORP|SENIOR|ELDERLY|VETERANS|REHAB|HULL HOUSE|SETTLEMENT|HSING|HSIG|YOUTH|CHILD|CHILDRENS|CHLD|PROGRAM|ART|RED CROSS|RED CRSS|NAACP|URBAN LEAGUE|HANDICAPPED|HDCP|DISABLED|MENTAL)\b/', $o)) return 'char';
  if (portal_taxex_gov($o) && !preg_match('/\b(INC|CO|CORP|LLC|LTD|STEEL)\b/', $o)) return 'gov';
  return 'np';
}
function portal_taxex_title($s) {   // an owner name as the Assessor writes it, in title case (abbreviations and initials kept in capitals)
  return implode(' ', array_map(fn($w) => preg_match('/^(LLC|INC|NFP|YMCA|YWCA|CHA|CTA|RTA|USA|II|III|IV|[A-Z]\.?|[A-Z]\.[A-Z]\.?.*)$/', $w) ? $w : ucfirst(strtolower($w)), preg_split('/\s+/', strtoupper(trim((string) $s)))));
}
const PORTAL_TAXEX_GOV_KINDS = ['city', 'cityAg', 'county', 'state', 'federal', 'regional', 'gov', 'row'];
function portal_build_taxex(&$log, $file = null) {
  $P = portal_places_at();
  $cur = read_json('taxex.json', []);
  $keyOf = []; $max = 0;
  foreach ($cur['sites'] ?? [] as $e) { $keyOf[$e['address']] = $e['key']; if (preg_match('/^EX-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]); }
  $A = []; $n = 0; $nChi = 0; $nIn = 0; $caOf = []; $Y = []; $byNum = [];
  $each = function ($x) use (&$A, &$n, &$nChi, &$nIn, &$caOf, &$Y, &$byNum, $P) {
    $n++;
    if (strtoupper(trim($x['property_city'] ?? '')) !== 'CHICAGO') return;
    $nChi++;
    $pin = preg_replace('/\D/', '', (string) ($x['pin'] ?? '')); if ($pin === '') return; $pin = str_pad($pin, 14, '0', STR_PAD_LEFT);
    $num = ltrim(trim((string) ($x['owner_num'] ?? '')), '0'); $yy = (int) ($x['tax_year'] ?? 0);
    if ($num !== '') { $bn = &$byNum[$num]; $bn['p'][$pin] = 1; if ($yy >= ($bn['y'] ?? 0)) { $bn['y'] = $yy; $bn['name'] = portal_ws($x['owner_name'] ?? '', 200); } unset($bn); }   // (every Chicago parcel, to find the large owners)
    $caOf[$pin] ??= (bool) portal_ca($x['latitude'] ?? '', $x['longitude'] ?? '');
    if (!$caOf[$pin]) return;
    $nIn++;
    $a = strtoupper(portal_ws($x['property_address'] ?? '')); $k = addr_key($a); if ($k === '' || empty($P['at'][$k])) return;
    $y = (int) ($x['tax_year'] ?? 0); if ($y < 1990 || $y > 2100) return;
    $Y[$y] = 1;
    $A[$a]['k'] = $k;
    $p = &$A[$a]['p'][$pin];
    if (!isset($p) || $y >= $p[0]) $p = [$y, portal_ws($x['owner_name'] ?? '', 200), portal_ws($x['class'] ?? ''), $p[3] ?? [], $num];
    $p[3][$y] = 1;
    unset($p);
  };
  $need = ['pin', 'tax_year', 'owner_name', 'class', 'property_address', 'property_city', 'latitude', 'longitude'];   // (and owner_num, where the file has it)
  if ($file) {   // the dataset's CSV export
    $fh = portal_contrib_open($file);
    $head = fgetcsv($fh); if (!$head) throw new RuntimeException('The uploaded file is empty.');
    $head = array_map(fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))), $head);
    foreach ($need as $c) if (!in_array($c, $head, true)) throw new RuntimeException("This doesn't look like the Assessor's Property Tax-Exempt Parcels file: it has no $c column.");
    while (($r = fgetcsv($fh)) !== false) { if (count($r) < count($head)) $r = array_pad($r, count($head), ''); $each(array_combine($head, array_slice($r, 0, count($head)))); if ($n % 50000 === 0) portal_progress(number_format($n) . ' rows read so far'); }
    fclose($fh); portal_rm(rtrim(portal_dir('contrib-unzip'), '/'));
  } else {   // the County portal, Chicago's parcels only
    require_once __DIR__ . '/portal_county.php';
    for ($off = 0; ; $off += 10000) {
      $page = county_get(COUNTY_API_BASE . '/resource/' . PORTAL_TAXEX_ID . '.json?' . http_build_query(['$limit' => 10000, '$offset' => $off, '$order' => ':id', '$where' => "upper(property_city) = 'CHICAGO'"]));
      // (the portal's API names some columns differently from the CSV export: year, lat, lon)
      $page = array_map(function ($r) { foreach (['year' => 'tax_year', 'lat' => 'latitude', 'lon' => 'longitude'] as $a => $b) if (!isset($r[$b]) && isset($r[$a])) $r[$b] = $r[$a]; return $r; }, $page);
      if ($off === 0 && $page) { $miss = array_diff(array_diff($need, ['owner_name', 'class']), array_keys($page[0])); if ($miss) throw new RuntimeException('The Cook County dataset ' . PORTAL_TAXEX_ID . ' no longer has the columns the map reads (' . implode(', ', $miss) . '). The dataset\'s layout may have changed.'); }
      foreach ($page as $r) $each(array_map(fn($v) => is_array($v) ? '' : (string) $v, $r));
      portal_progress(number_format($n) . ' rows downloaded so far');
      if (count($page) < 10000) break;
    }
    $log[] = number_format($n) . " rows downloaded from Cook County's dataset " . PORTAL_TAXEX_ID . '.';
  }
  if (!$A) throw new RuntimeException(number_format($n) . ' rows read, ' . number_format($nIn) . ' parcels in the map area, but none at an address with a place on the map.');
  // the large owners (25 or more exempt parcels in Chicago), each under one clean name; a few owners have two numbers
  $groups = []; $groupOf = [];
  foreach ($byNum as $num => $b) {
    $cnt = count($b['p']); $known = PORTAL_TAXEX_NUM[$num] ?? null;
    if ($cnt < 25 && !$known) continue;
    $kind = portal_taxex_kind($num, $b['name']);
    if (in_array($kind, ['row', 'pending'], true)) continue;
    $name = $known ? $known[1] : portal_taxex_title($b['name']);
    $gk = 'g' . substr(md5(strtoupper($name)), 0, 8);
    $groupOf[$num] = $gk;
    $groups[$gk] = [$name, $kind, ($groups[$gk][2] ?? 0) + $cnt];
  }
  uasort($groups, fn($a, $b) => strcasecmp($a[0], $b[0]));
  $sites = []; $new = 0; $kept = 0; $np = 0; $K = [];
  foreach ($A as $a => $g) {
    $ps = [];
    foreach ($g['p'] as $pin => $p) {
      $ys = array_map('intval', array_keys($p[3])); sort($ys);
      $num = $p[4] ?? ''; $kind = portal_taxex_kind($num, $p[1]); $K[$kind] = ($K[$kind] ?? 0) + 1;
      $ps[] = [(string) $pin, $p[1], $p[2], $ys, in_array($kind, PORTAL_TAXEX_GOV_KINDS, true) ? 1 : 0, $num, $kind, $groupOf[$num] ?? ''];
    }
    usort($ps, fn($x, $y) => end($y[3]) <=> end($x[3]) ?: strcmp($x[0], $y[0]));
    $ids = array_keys($P['at'][$g['k']]);
    if (isset($keyOf[$a])) { $key = $keyOf[$a]; $kept++; } else { $key = 'EX-' . (++$max); $new++; }
    $e = ['key' => $key, 'match' => $ids, 'address' => $a, 'latest' => max(array_map(fn($x) => end($x[3]), $ps)), 'p' => $ps];
    portal_bv_own($e, $ids, $P['at'][$g['k']]);
    $sites[] = $e; $np += count($ps);
  }
  usort($sites, fn($p, $q) => strcmp($p['address'], $q['address']));
  $ys = array_keys($Y); sort($ys);
  $out = ['source' => 'Cook County Assessor: Property Tax-Exempt Parcels (Cook County data portal)', 'updated' => date('n/j/Y'),
    'years' => $ys ? [$ys[0], end($ys)] : ($cur['years'] ?? []), 'count' => ['rows' => $n, 'chicago' => $nChi, 'inArea' => $nIn], 'groups' => $groups, 'sites' => $sites];
  portal_stage_file('taxex', 'taxex.json', $out);
  $own = count(array_filter($sites, fn($e) => !empty($e['own'])));
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  $now = count(array_filter($sites, fn($e) => $e['latest'] === end($ys)));
  return ['lines' => [number_format($n) . ' rows (one a parcel a tax year), ' . number_format($nIn) . ' of them for parcels in the map area; tax years ' . ($ys ? $ys[0] . ' to ' . end($ys) : '—'),
    number_format($np) . ' exempt parcels at ' . number_format(count($sites)) . " addresses with a place on the map ($kept already on the map, $new new" . ($gone ? ", $gone no longer exempt" : '') . "), $own of them where the only places are Data Axle or Mergent listings",
    number_format($now) . ' of the addresses have a parcel exempt in ' . (end($ys) ?: 'the latest year'),
    'Owners: ' . implode(', ', array_map(fn($k, $v) => number_format($v) . ' ' . (['city' => 'City of Chicago', 'cityAg' => 'Chicago agencies', 'county' => 'Cook County', 'state' => 'State', 'federal' => 'federal', 'regional' => 'regional districts', 'gov' => 'other governments', 'row' => 'public ways', 'pending' => 'pending', 'rel' => 'likely religious', 'edu' => 'likely educational', 'char' => 'likely charitable', 'np' => 'nonprofit, kind not stated'][$k] ?? $k), array_keys($K), $K)) . '; ' . number_format(count($groups)) . ' large owners grouped by name (25 or more exempt parcels in Chicago)' . ($byNum ? '' : ' (this file has no owner numbers, so owners are sorted by name alone)')]];
}

/* ---------------- City payments to the map's contract vendors ----------------
 * The City's Payments dataset (data.cityofchicago.org/d/pkr3-4xv7: every voucher paid, with the vendor's name, amount, check
 * date, department and contract number; "DV", a direct voucher, for payments not under a signed contract). It has no vendor
 * ID or address, so it is joined only to vendors already on the map through the City's Contracts dataset: a payment under one
 * of their contract numbers goes to that vendor (where two vendors share a number, to the one whose name is like the payee's);
 * a direct voucher goes to a vendor only when the payee's name is exactly one of that vendor's names on its contracts, and
 * that name belongs to no other vendor. data/payments.json: {vendors: {CC-key: {t total, n, first, last (ISO dates),
 * y: {year: amount}, c: {contract number: [amount, n, last]}, dv: [amount, n, last], dd: {department: amount} (direct
 * vouchers)}}}. Older payments in the dataset carry only a year as their check date; they count in that year. */
const PORTAL_PAY_ID = 'pkr3-4xv7';
function portal_build_pay(&$log) {
  $numKeys = []; $nameKeys = []; $nCt = 0;
  foreach (glob(DATA_DIR . 'contract_records/*.json') as $f) foreach ((json_decode((string) file_get_contents($f), true)['vendors'] ?? []) as $k => $cs) foreach ($cs as $c) {
    if (($c['num'] ?? '') !== '') $numKeys[strtoupper(trim($c['num']))][$k] = 1;
    $nm = strtoupper(portal_ws($c['vendor'] ?? '')); if ($nm !== '') $nameKeys[$nm][$k] = 1;
    $nCt++;
  }
  foreach (read_json('contracts.json', [])['vendors'] ?? [] as $v) foreach (array_merge([$v['name'] ?? ''], $v['vendors'] ?? []) as $nm) { $nm = strtoupper(portal_ws($nm)); if ($nm !== '') $nameKeys[$nm][$v['key']] = 1; }
  if (!$numKeys) throw new RuntimeException('The map has no City contracts to join payments to. Download the City contracts first.');
  $vnames = []; foreach ($nameKeys as $nm => $ks) foreach ($ks as $k => $_) $vnames[$k][] = $nm;
  $V = []; $seen = []; $st = ['rows' => 0, 'ct' => 0, 'dv' => 0, 'amb' => 0];
  $add = function ($k, $x, $num) use (&$V) {
    $amt = (float) ($x['amount'] ?? 0);
    $d = trim((string) ($x['check_date'] ?? ''));
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $d, $m)) $iso = sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
    elseif (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $d, $m)) $iso = "$m[1]-$m[2]-$m[3]";
    elseif (preg_match('#^(\d{4})$#', $d, $m)) $iso = "$m[1]-12-31";
    else $iso = '';
    $v = &$V[$k];
    $v ??= ['t' => 0, 'n' => 0, 'first' => '', 'last' => '', 'y' => [], 'c' => [], 'dv' => [0, 0, ''], 'dd' => []];
    $v['t'] += $amt; $v['n']++;
    if ($iso !== '') { if ($v['first'] === '' || $iso < $v['first']) $v['first'] = $iso; if ($iso > $v['last']) $v['last'] = $iso; $y = substr($iso, 0, 4); $v['y'][$y] = ($v['y'][$y] ?? 0) + $amt; }
    if ($num === 'DV') { $v['dv'][0] += $amt; $v['dv'][1]++; if ($iso > $v['dv'][2]) $v['dv'][2] = $iso; $dp = portal_ws($x['department_name'] ?? '') ?: 'Department not given'; $v['dd'][$dp] = ($v['dd'][$dp] ?? 0) + $amt; }
    else { $c = &$v['c'][$num]; $c ??= [0, 0, '']; $c[0] += $amt; $c[1]++; if ($iso > $c[2]) $c[2] = $iso; unset($c); }
    unset($v);
  };
  $take = function ($x) use (&$seen, &$st, $numKeys, $nameKeys, $vnames, $add) {
    $id = implode('|', [$x['voucher_number'] ?? '', $x['contract_number'] ?? '', $x['amount'] ?? '', $x['check_date'] ?? '', $x['vendor_name'] ?? '', $x['department_name'] ?? '']);
    if (isset($seen[$id])) return; $seen[$id] = 1;   // (a payment found by both its contract number and its payee)
    $st['rows']++;
    $num = strtoupper(trim((string) ($x['contract_number'] ?? ''))); $pay = strtoupper(portal_ws($x['vendor_name'] ?? ''));
    if ($num !== '' && $num !== 'DV' && isset($numKeys[$num])) {
      $ks = array_keys($numKeys[$num]);
      if (count($ks) > 1) { $best = null; $bs = 0; foreach ($ks as $k) foreach ($vnames[$k] ?? [] as $nm) { $s = portal_cert_sim($pay, $nm); if ($s > $bs) { $bs = $s; $best = $k; } } if ($bs < 0.7) { $st['amb']++; return; } $ks = [$best]; }
      $add($ks[0], $x, $num); $st['ct']++; return;
    }
    if ($num === 'DV' && isset($nameKeys[$pay]) && count($nameKeys[$pay]) === 1) { $add(array_key_first($nameKeys[$pay]), $x, 'DV'); $st['dv']++; }
  };
  $q = function ($where) use ($take) {
    for ($off = 0; ; $off += 10000) {
      $page = http_get_json(CITY_API_BASE . '/resource/' . PORTAL_PAY_ID . '.json?' . http_build_query(['$limit' => 10000, '$offset' => $off, '$order' => ':id', '$where' => $where]));
      if (!is_array($page)) throw new RuntimeException('The City data portal did not send a list of payments.');
      if ($off === 0 && $page && !array_key_exists('vendor_name', $page[0]) && !array_key_exists('amount', $page[0])) throw new RuntimeException('The City\'s Payments dataset no longer has the columns the map reads (vendor_name, amount, check_date, contract_number). Its layout may have changed.');
      foreach ($page as $x) $take(array_map(fn($v) => is_array($v) ? '' : (string) $v, $x));
      if (count($page) < 10000) break;
    }
  };
  $lit = fn($s) => "'" . str_replace("'", "''", $s) . "'";
  $nums = array_keys($numKeys); $i = 0;
  foreach (array_chunk($nums, 150) as $ch) { $q('contract_number in(' . implode(',', array_map($lit, $ch)) . ')'); $i += count($ch); portal_progress('payments under ' . number_format($i) . ' of ' . number_format(count($nums)) . ' contract numbers read'); }
  $names = array_keys(array_filter($nameKeys, fn($ks) => count($ks) === 1)); $i = 0;
  foreach (array_chunk($names, 40) as $ch) { $q("contract_number = 'DV' AND upper(vendor_name) in(" . implode(',', array_map($lit, $ch)) . ')'); $i += count($ch); portal_progress('direct vouchers for ' . number_format($i) . ' of ' . number_format(count($names)) . ' vendor names read'); }
  foreach ($V as &$v) { $v['t'] = round($v['t'], 2); foreach ($v['y'] as &$a) $a = round($a, 2); unset($a); foreach ($v['c'] as &$c) $c[0] = round($c[0], 2); unset($c); $v['dv'][0] = round($v['dv'][0], 2); foreach ($v['dd'] as &$a) $a = round($a, 2); unset($a); arsort($v['dd']); ksort($v['y']);
    if (!$v['dv'][1]) unset($v['dv'], $v['dd']); if (!$v['c']) unset($v['c']); }
  unset($v);
  $log[] = number_format($st['rows']) . " payments downloaded from the City's dataset " . PORTAL_PAY_ID . '.';
  $cur = read_json('payments.json', []);
  $out = ['source' => 'City of Chicago, Payments dataset (vouchers paid), joined to the vendors on the map from the Contracts dataset', 'updated' => date('n/j/Y'),
    'through' => max(array_merge([''], array_column($V, 'last'))), 'vendors' => $V];
  portal_stage_file('pay', 'payments.json', $out);
  $tot = array_sum(array_column($V, 't'));
  $nv = count(array_filter(read_json('contracts.json', [])['vendors'] ?? [], fn($v) => isset($V[$v['key']])));
  return ['lines' => [number_format($st['ct']) . ' payments under ' . number_format(count(array_unique(array_merge(...array_map(fn($v) => array_keys($v['c'] ?? []), array_values($V) ?: [[]]))))) . ' of the map\'s ' . number_format(count($nums)) . ' contract numbers' . ($st['amb'] ? ' (' . number_format($st['amb']) . ' more under numbers two vendors share, left out: the payee\'s name was like neither)' : ''),
    number_format($st['dv']) . ' direct vouchers (payments without a contract) to vendors on the map by name',
    '$' . number_format($tot) . ' paid in all to ' . number_format(count($V)) . ' vendors (' . number_format($nv) . ' of the ' . number_format(count(read_json('contracts.json', [])['vendors'] ?? [])) . ' vendors on the map), last check ' . ($out['through'] ?: '—')
      . (isset($cur['vendors']) ? '; ' . number_format(count($cur['vendors'])) . ' vendors before' : '')]];
}

/* ---------------- Property records (Cook County Assessor) ----------------
 * For every address with a place on the map: the parcels there (Assessor - Parcel Addresses, 3723-97qp: PIN, the property's
 * address, the owner's and the taxpayer's names and mailing addresses, which the Assessor says are only intermittently
 * updated), and their class and latest assessed values (Assessor - Assessed Values, uzyt-m557: mailed, certified and Board of
 * Review values a year). The estimated market value is the assessed value over the class's level of assessment. Joined by the
 * property's street address, like building violations: a parcel shows on every place at its address. data/parcels.json:
 * {year, sites: [{key PR-n, match, address, p: [[PIN, class, owner name, taxpayer name, assessed value, stage (b, c or m),
 * value year, land, building, owner mailing, taxpayer mailing]]}]}. The mailing addresses (often people's homes) are for the
 * team only: admin/data.php takes them out for visitors. Column names are read from the datasets' own lists, so a renamed
 * column stops the download with a message instead of a wrong file. */
const PORTAL_PARCEL_ADDR_ID = '3723-97qp';
const PORTAL_PARCEL_VAL_ID = 'uzyt-m557';
function portal_parcel_cols($id) {
  require_once __DIR__ . '/portal_county.php';
  $m = [];
  foreach ((county_get(COUNTY_API_BASE . '/api/views/' . $id . '.json')['columns'] ?? []) as $c) if (!empty($c['fieldName']) && $c['fieldName'][0] !== ':') $m[$c['fieldName']] = strtolower((string) ($c['dataTypeName'] ?? 'text'));
  if (!$m) throw new RuntimeException("The Cook County data portal sent no column list for dataset $id.");
  return $m;
}
function portal_parcel_pick($cols, array $res, $need = true, $what = '') {
  foreach ($res as $re) foreach ($cols as $f => $_) if (preg_match($re, $f)) return $f;
  if ($need) throw new RuntimeException("The Cook County dataset has no column for $what (columns: " . implode(', ', array_keys($cols)) . '). Its layout may have changed.');
  return null;
}
// the level of assessment by class (the share of market value that is assessed), Cook County's current levels
function portal_parcel_level($cls) {
  $c = strtoupper(trim((string) $cls));
  if ($c === '' || $c[0] === 'E' || $c[0] === 'R' || $c[0] === '0') return 0;
  return ['1' => .10, '2' => .10, '3' => .10, '4' => .20, '5' => .25, '6' => .10, '7' => .10, '8' => .10, '9' => .10][$c[0]] ?? 0;
}
function portal_build_parcels(&$log) {
  require_once __DIR__ . '/portal_county.php';
  $P = portal_places_at();
  // the addresses to look up: each place's street address as the map has it, upper case
  $want = [];
  foreach (map_records(false, true) as $id => $r) { $k = (string) ($r['akey'] ?? ''); $a = strtoupper(portal_ws($r['address'] ?? '')); if ($k !== '' && $a !== '' && isset($P['at'][$k])) $want[$a] = $k; }
  if (!$want) throw new RuntimeException('The map has no addresses to look up.');
  $A = portal_parcel_cols(PORTAL_PARCEL_ADDR_ID);
  $fPin = portal_parcel_pick($A, ['/^pin$/'], true, 'the PIN');
  $fYear = portal_parcel_pick($A, ['/^(tax_)?year$/'], false);
  $fAddr = portal_parcel_pick($A, ['/^prop_address_full$/', '/^prop.*address.*full/', '/^(property|situs)_address(_full)?$/'], true, "the property's address");
  $fCity = portal_parcel_pick($A, ['/^prop_address_city_name$/', '/^prop.*city/'], false);
  $fOwn = portal_parcel_pick($A, ['/^owner(_address)?_name$/', '/^owner.*name/'], false);
  $fTax = portal_parcel_pick($A, ['/^taxpayer(_address)?_name$/', '/^mail(_address)?_name$/', '/^(taxpayer|mail).*name/'], false);
  if (!$fOwn && !$fTax) throw new RuntimeException('The Cook County dataset ' . PORTAL_PARCEL_ADDR_ID . ' has no owner or taxpayer name column (columns: ' . implode(', ', array_keys($A)) . ').');
  $mailOf = function ($pfx) use ($A) {   // [full address, city, state, ZIP] columns of the owner's or taxpayer's mailing address
    $o = [];
    foreach (['full', 'city', 'state', 'zip'] as $part) $o[] = portal_parcel_pick($A, ['/^' . $pfx . '_address_' . $part . '/', '/^' . $pfx . '.*' . $part . '/'], false);
    return $o;
  };
  $mOwn = $fOwn ? $mailOf(preg_replace('/_.*$/', '', $fOwn)) : [null, null, null, null];
  $mTax = $fTax ? $mailOf(preg_replace('/_.*$/', '', $fTax)) : [null, null, null, null];
  $num = fn($f) => in_array($A[$f] ?? 'text', ['number', 'double', 'money'], true);
  $year = '';
  if ($fYear) { $r = county_get(COUNTY_API_BASE . '/resource/' . PORTAL_PARCEL_ADDR_ID . '.json?' . http_build_query(['$select' => "max($fYear) as y"])); $year = (string) ($r[0]['y'] ?? ''); }
  $lit = fn($s) => "'" . str_replace("'", "''", $s) . "'";
  $yw = $fYear && $year !== '' ? "$fYear = " . ($num($fYear) ? (int) $year : $lit($year)) . ' AND ' : '';
  $cw = $fCity ? "upper($fCity) = 'CHICAGO' AND " : '';
  $mail = fn($x, $m) => portal_ws(implode(', ', array_filter([trim((string) ($x[$m[0]] ?? '')), trim((string) ($x[$m[1]] ?? '')), trim(trim((string) ($x[$m[2]] ?? '')) . ' ' . trim((string) ($x[$m[3]] ?? '')))])));
  $parcels = []; $n = 0; $i = 0; $addrs = array_keys($want);
  foreach (array_chunk($addrs, 80) as $ch) {
    for ($off = 0; ; $off += 10000) {
      $page = county_get(COUNTY_API_BASE . '/resource/' . PORTAL_PARCEL_ADDR_ID . '.json?' . http_build_query(['$limit' => 10000, '$offset' => $off, '$where' => $yw . $cw . "upper($fAddr) in(" . implode(',', array_map($lit, $ch)) . ')']));
      foreach ($page as $x) {
        $x = array_map(fn($v) => is_array($v) ? '' : (string) $v, $x);
        $pin = str_pad(preg_replace('/\D/', '', $x[$fPin] ?? ''), 14, '0', STR_PAD_LEFT); if ($pin === str_repeat('0', 14)) continue;
        $a = strtoupper(portal_ws($x[$fAddr] ?? '')); if (!isset($want[$a])) continue;
        $n++;
        $parcels[$pin] = ['a' => $a, 'own' => $fOwn ? portal_ws($x[$fOwn] ?? '', 200) : '', 'tax' => $fTax ? portal_ws($x[$fTax] ?? '', 200) : '',
          'om' => $fOwn ? $mail($x, $mOwn) : '', 'tm' => $fTax ? $mail($x, $mTax) : ''];
      }
      if (count($page) < 10000) break;
    }
    $i += count($ch); portal_progress('parcels at ' . number_format($i) . ' of ' . number_format(count($addrs)) . ' addresses looked up');
  }
  $log[] = number_format($n) . ' parcels found at ' . number_format(count(array_unique(array_column($parcels, 'a')))) . ' of the map\'s ' . number_format(count($addrs)) . " addresses (Cook County's dataset " . PORTAL_PARCEL_ADDR_ID . ($year !== '' ? ", year $year" : '') . ').';
  if (!$parcels) throw new RuntimeException('No parcels were found at the addresses on the map. The Assessor\'s address format may have changed.');
  // assessed values: the latest year with a value, the Board of Review's if there is one, else the Assessor's certified, else mailed
  $V = portal_parcel_cols(PORTAL_PARCEL_VAL_ID);
  $vPin = portal_parcel_pick($V, ['/^pin$/'], true, 'the PIN'); $vYear = portal_parcel_pick($V, ['/^(tax_)?year$/'], true, 'the year');
  $vClass = portal_parcel_pick($V, ['/^class$/', '/class/'], false);
  $stages = []; foreach (['b' => 'board', 'c' => 'certified', 'm' => 'mailed'] as $s => $w) $stages[$s] = [portal_parcel_pick($V, ['/^' . $w . '_tot$/', '/^' . $w . '.*tot/'], false), portal_parcel_pick($V, ['/^' . $w . '_land$/'], false), portal_parcel_pick($V, ['/^' . $w . '_bldg$/'], false)];
  if (!array_filter(array_column($stages, 0))) throw new RuntimeException('The Cook County dataset ' . PORTAL_PARCEL_VAL_ID . ' has no assessed value columns (columns: ' . implode(', ', array_keys($V)) . ').');
  $vy = (int) ($year ?: date('Y')) - 2;
  $val = []; $i = 0; $pins = array_keys($parcels);
  foreach (array_chunk($pins, 150) as $ch) {
    for ($off = 0; ; $off += 10000) {
      $page = county_get(COUNTY_API_BASE . '/resource/' . PORTAL_PARCEL_VAL_ID . '.json?' . http_build_query(['$limit' => 10000, '$offset' => $off,
        '$where' => "$vYear >= " . (in_array($V[$vYear], ['number', 'double'], true) ? $vy : $lit((string) $vy)) . " AND $vPin in(" . implode(',', array_map($lit, $ch)) . ')']));
      foreach ($page as $x) {
        $x = array_map(fn($v) => is_array($v) ? '' : (string) $v, $x);
        $pin = str_pad(preg_replace('/\D/', '', $x[$vPin] ?? ''), 14, '0', STR_PAD_LEFT); $y = (int) ($x[$vYear] ?? 0);
        foreach ($stages as $s => [$t, $l, $b]) {
          if (!$t || ($x[$t] ?? '') === '') continue;
          if (isset($val[$pin]) && $val[$pin][2] > $y) break;
          $val[$pin] = [(int) round((float) $x[$t]), $s, $y, $l ? (int) round((float) ($x[$l] ?? 0)) : null, $b ? (int) round((float) ($x[$b] ?? 0)) : null, $vClass ? trim($x[$vClass] ?? '') : ''];
          break;
        }
      }
      if (count($page) < 10000) break;
    }
    $i += count($ch); portal_progress('assessed values for ' . number_format($i) . ' of ' . number_format(count($pins)) . ' parcels read');
  }
  $log[] = 'Assessed values found for ' . number_format(count($val)) . ' of the parcels (dataset ' . PORTAL_PARCEL_VAL_ID . ').';
  // one entry an address with a place on the map
  $cur = read_json('parcels.json', []);
  $keyOf = []; $max = 0;
  foreach ($cur['sites'] ?? [] as $e) { $keyOf[$e['address']] = $e['key']; if (preg_match('/^PR-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]); }
  $byA = []; foreach ($parcels as $pin => $p) $byA[$p['a']][$pin] = $p;
  $sites = []; $new = 0; $kept = 0; $own = 0;
  foreach ($byA as $a => $ps) {
    $k = $want[$a]; $ids = array_keys($P['at'][$k]);
    $rows = [];
    foreach ($ps as $pin => $p) { $v = $val[$pin] ?? null;
      $rows[] = [(string) $pin, $v[5] ?? '', $p['own'], $p['tax'], $v[0] ?? null, $v[1] ?? '', $v[2] ?? null, $v[3] ?? null, $v[4] ?? null, $p['om'], $p['tm']]; }
    usort($rows, fn($x, $y) => ($y[4] ?? 0) <=> ($x[4] ?? 0) ?: strcmp($x[0], $y[0]));
    if (isset($keyOf[$a])) { $key = $keyOf[$a]; $kept++; } else { $key = 'PR-' . (++$max); $new++; }
    $e = ['key' => $key, 'match' => $ids, 'address' => $a, 'p' => $rows];
    if (!array_filter($ids, fn($i) => !preg_match('/^(DA|MG)-/', $i))) $own++;   // (shown to the team only: property records make no places of their own)
    $sites[] = $e;
  }
  usort($sites, fn($p, $q) => strcmp($p['address'], $q['address']));
  $out = ['source' => 'Cook County Assessor: Parcel Addresses and Assessed Values (Cook County data portal)', 'updated' => date('n/j/Y'), 'year' => $year, 'sites' => $sites];
  portal_stage_file('parcels', 'parcels.json', $out);
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  return ['lines' => [number_format(count($parcels)) . ' parcels at ' . number_format(count($sites)) . ' of the map\'s ' . number_format(count($addrs)) . " addresses ($kept already on the map, $new new" . ($gone ? ", $gone no longer found" : '') . "), $own of them where the only places are Data Axle or Mergent listings (team view only)",
    number_format(count($val)) . ' with assessed values' . ($val ? ', latest year ' . max(array_column($val, 2)) : ''),
    'Owner names: ' . ($fOwn ? 'yes' : 'not in the dataset') . '; taxpayer names: ' . ($fTax ? 'yes' : 'not in the dataset') . ($year !== '' ? "; addresses of $year" : '')]];
}

/* ---------------- Delinquent property taxes (Cook County Clerk) ----------------
 * The Clerk's delinquent property file (updated monthly; 20 years of taxes sold at the tax sale, forfeited or open, by PIN),
 * uploaded here as downloaded (CSV or text, comma, tab or pipe separated, or zipped). Only the parcels in the map's property
 * records (data/parcels.json) are kept, so download the property records first. The columns are found by their names; a file
 * without the ones needed stops with a list of what it has. data/delinq.json: {pins: {PIN: [[tax year, status, amount,
 * date], ...]}}. */
function portal_build_delinq(&$log, $file = null) {
  if (!$file || !is_file($file)) throw new RuntimeException("Choose the Clerk's delinquent property file to upload.");
  $want = [];
  foreach (read_json('parcels.json', [])['sites'] ?? [] as $e) foreach ($e['p'] ?? [] as $p) $want[(string) $p[0]] = 1;
  if (!$want) throw new RuntimeException('The map has no property records yet. Download the property records (Cook County Assessor) first, then upload this file.');
  $fh = portal_contrib_open($file);
  $first = (string) fgets($fh); rewind($fh);
  $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);
  $d = substr_count($first, '|') > 2 ? '|' : (substr_count($first, "\t") > 2 ? "\t" : ',');
  $head = array_map(fn($h) => strtoupper(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), fgetcsv($fh, 0, $d) ?: []);
  $find = function (array $res) use ($head) { foreach ($res as $re) foreach ($head as $i => $h) if (preg_match($re, $h)) return $i; return null; };
  $cPin = $find(['/^PIN$/', '/\bPIN\b/', '/PROPERTY INDEX/']);
  $cYear = $find(['/TAX ?_?YEAR/', '/^YEAR$/', '/\bYEAR\b/']);
  $cStat = $find(['/STATUS/', '/^TYPE$/', '/SOLD|FORFEIT/']);
  $cAmt = $find(['/BALANCE/', '/AMOUNT/', '/TAX ?DUE/', '/DELINQ/', '/\bTAX\b/']);
  $cDate = $find(['/SALE ?DATE/', '/FORFEIT.*DATE/', '/DATE/']);
  if ($cPin === null || $cYear === null) throw new RuntimeException("This doesn't look like the Clerk's delinquent property file, or its columns have new names: it needs a PIN and a tax year column. Its first line has: " . implode(', ', array_slice(array_filter($head), 0, 30)) . '. Send the file to the map\'s developer to adjust the upload.');
  $out = []; $n = 0; $nIn = 0; $amt = 0;
  while (($r = fgetcsv($fh, 0, $d)) !== false) {
    if (count($r) <= $cPin) continue;
    $n++;
    $pin = str_pad(preg_replace('/\D/', '', (string) $r[$cPin]), 14, '0', STR_PAD_LEFT);
    if (!isset($want[$pin])) continue;
    $nIn++;
    $y = (int) preg_replace('/\D/', '', (string) ($r[$cYear] ?? ''));
    $st = $cStat !== null ? ucfirst(strtolower(portal_ws($r[$cStat] ?? ''))) : '';
    $a = $cAmt !== null ? round((float) preg_replace('/[^0-9.\-]/', '', (string) ($r[$cAmt] ?? '')), 2) : null;
    $dt = $cDate !== null ? (string) ($r[$cDate] ?? '') : '';
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $dt, $m)) $dt = sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]); elseif (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $dt, $m)) $dt = "$m[1]-$m[2]-$m[3]"; else $dt = '';
    $out[$pin][] = [$y, $st, $a, $dt];
    $amt += (float) $a;
    if ($n % 50000 === 0) portal_progress(number_format($n) . ' lines read so far');
  }
  fclose($fh); portal_rm(rtrim(portal_dir('contrib-unzip'), '/'));
  foreach ($out as &$l) usort($l, fn($x, $y) => $y[0] <=> $x[0]); unset($l);
  if (!$n) throw new RuntimeException('The file has no rows.');
  $cur = read_json('delinq.json', []);
  portal_stage_file('delinq', 'delinq.json', ['source' => 'Cook County Clerk: delinquent property file (taxes sold, forfeited or open)', 'updated' => date('n/j/Y'), 'pins' => $out ?: new stdClass()]);
  $sts = []; foreach ($out as $l) foreach ($l as $x) if ($x[1] !== '') $sts[$x[1]] = ($sts[$x[1]] ?? 0) + 1;
  arsort($sts);
  return ['lines' => [number_format($n) . ' lines in the file; ' . number_format($nIn) . ' of them for ' . number_format(count($out)) . ' of the ' . number_format(count($want)) . ' parcels in the map\'s property records',
    ($sts ? 'By status: ' . implode(', ', array_map(fn($k, $v) => "$k " . number_format($v), array_keys($sts), $sts)) . '; ' : '') . '$' . number_format($amt) . ' in all' . (isset($cur['pins']) ? '; ' . number_format(count((array) $cur['pins'])) . ' parcels before' : ''),
    'Columns read: PIN "' . $head[$cPin] . '", year "' . $head[$cYear] . '"' . ($cStat !== null ? ', status "' . $head[$cStat] . '"' : ', no status') . ($cAmt !== null ? ', amount "' . $head[$cAmt] . '"' : ', no amount') . ($cDate !== null ? ', date "' . $head[$cDate] . '"' : '')]];
}

/* ---------------- Building permits (City) ----------------
 * The City's Building Permits dataset (data.cityofchicago.org/d/ydr8-5enu: every permit the Department of Buildings has
 * issued since 2006), from 2016 on, in the map area. Like building violations, a permit is joined to every place at its
 * address: the work is the property's, not necessarily the business's. The owners, contractors, architects and others named
 * on the permit are kept by name and role. data/permits.json: {types: [...], sites: [{key BP-n, match, address, p: [[issued, permit number,
 * type index, reported cost, total fee, work description, application date, work type, [[contact type, name, city state ZIP], ...]]]}]}.
 * The contacts' city, state and ZIP are for the team only: admin/data.php takes them out for visitors. A permit's columns are found by
 * their names, so a renamed column stops the download with a message instead of a wrong file. */
const PORTAL_PERMITS_ID = 'ydr8-5enu';
const PORTAL_PERMITS_SINCE = '2016-01-01';
function portal_build_permits(&$log) {
  $P = portal_places_at();
  $cols = portal_columns(PORTAL_PERMITS_ID);
  $pick = function (array $res, $need = true, $what = '') use ($cols) {
    foreach ($res as $re) foreach ($cols as $label => $_) if (preg_match($re, $label)) return $label;
    if ($need) throw new RuntimeException('The City\'s Building Permits dataset has no column for ' . $what . ' (columns: ' . implode(', ', array_keys($cols)) . '). Its layout may have changed.');
    return null;
  };
  $cNum = $pick(['/^PERMIT ?#$/', '/^PERMIT_?NUMBER$/', '/^PERMIT[ _]?(NO|#)/', '/^PERMIT$/'], true, 'the permit number');
  $cType = $pick(['/^PERMIT[ _]TYPE$/'], true, 'the permit type');
  $cIss = $pick(['/^ISSUE[ _]DATE$/'], true, 'the issue date');
  $cApp = $pick(['/^APPLICATION[ _]START[ _]DATE$/', '/^APPLICATION.*DATE/'], false);
  $cSn = $pick(['/^STREET[ _]NUMBER$/'], true, 'the street number');
  $cSd = $pick(['/^STREET[ _]DIRECTION$/'], false);
  $cSt = $pick(['/^STREET[ _]NAME$/'], true, 'the street name');
  $cSx = $pick(['/^SUFFIX$/', '/^STREET[ _]SUFFIX$/'], false);
  $cDesc = $pick(['/^WORK[ _]DESCRIPTION$/', '/DESCRIPTION/'], false);
  $cWt = $pick(['/^WORK[ _]TYPE$/'], false);
  $cCost = $pick(['/^REPORTED[ _]COST$/', '/COST/'], false);
  $cFee = $pick(['/^TOTAL[ _]FEE$/', '/^TOTAL.*FEE/'], false);
  $cLat = $pick(['/^LATITUDE$/'], true, 'the latitude'); $cLon = $pick(['/^LONGITUDE$/'], true, 'the longitude');
  $cLoc = $pick(['/^LOCATION$/'], true, 'the location');
  // the people and firms named on the permit: CONTACT_1_TYPE, CONTACT_1_NAME, ... CONTACT_15_... (city, state and ZIP for the team)
  $C = [];
  foreach ($cols as $label => $_) if (preg_match('/^CONTACT[ _]?(\d+)[ _]?(TYPE|NAME|CITY|STATE|ZIP ?CODE|ZIPCODE|ZIP)$/', $label, $m)) $C[(int) $m[1]][str_starts_with($m[2], 'ZIP') ? 'ZIP' : $m[2]] = $label;
  ksort($C); $C = array_filter($C, fn($c) => isset($c['NAME']));
  $cur = read_json('permits.json', []);
  $keyOf = []; $max = 0;
  foreach ($cur['sites'] ?? [] as $e) { $keyOf[$e['address']] = $e['key']; if (preg_match('/^BP-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]); }
  $A = []; $T = []; $n = 0; $nIn = 0;
  $iso = fn($s) => preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', (string) $s, $m) ? sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]) : '';
  portal_rows(PORTAL_PERMITS_ID, '{' . $cIss . "} >= '" . PORTAL_PERMITS_SINCE . "T00:00:00' AND " . portal_boxes($cLoc), [],
    function ($x) use (&$A, &$T, &$n, &$nIn, $P, $iso, $cNum, $cType, $cIss, $cApp, $cSn, $cSd, $cSt, $cSx, $cDesc, $cWt, $cCost, $cFee, $cLat, $cLon, $C) {
      $n++;
      if (!portal_ca($x[$cLat] ?? '', $x[$cLon] ?? '')) return;
      $nIn++;
      $a = strtoupper(portal_ws(implode(' ', array_filter([$x[$cSn] ?? '', $cSd ? ($x[$cSd] ?? '') : '', $x[$cSt] ?? '', $cSx ? ($x[$cSx] ?? '') : '']))));
      $k = addr_key($a); if ($k === '' || empty($P['at'][$k])) return;
      $t = ucwords(strtolower(preg_replace('/^PERMIT\s*-\s*/i', '', portal_ws($x[$cType] ?? '')))); $ti = $T[$t] ??= count($T);
      $A[$a]['k'] = $k;
      $A[$a]['p'][portal_ws($x[$cNum] ?? '')] = [$iso($x[$cIss] ?? ''), portal_ws($x[$cNum] ?? ''), $ti, $cCost ? (int) round((float) preg_replace('/[^0-9.]/', '', (string) ($x[$cCost] ?? ''))) : 0,
        $cFee ? (int) round((float) preg_replace('/[^0-9.]/', '', (string) ($x[$cFee] ?? ''))) : 0, $cDesc ? portal_ws($x[$cDesc] ?? '', 500) : '', $cApp ? $iso($x[$cApp] ?? '') : '', $cWt ? portal_ws($x[$cWt] ?? '', 120) : '', portal_permit_contacts($x, $C)];
    }, $log);
  if (!$A) throw new RuntimeException(number_format($n) . ' permits read, ' . number_format($nIn) . ' in the map area, but none at an address with a place on the map.');
  $sites = []; $new = 0; $kept = 0; $np = 0; $cost = 0;
  foreach ($A as $a => $g) {
    $ps = array_values($g['p']); usort($ps, fn($p, $q) => strcmp($q[0] . $q[1], $p[0] . $p[1]));
    $ids = array_keys($P['at'][$g['k']]);
    if (isset($keyOf[$a])) { $key = $keyOf[$a]; $kept++; } else { $key = 'BP-' . (++$max); $new++; }
    $e = ['key' => $key, 'match' => $ids, 'address' => $a, 'p' => $ps];
    portal_bv_own($e, $ids, $P['at'][$g['k']]);
    $sites[] = $e; $np += count($ps); $cost += array_sum(array_column($ps, 3));
  }
  usort($sites, fn($p, $q) => strcmp($p['address'], $q['address']));
  $types = array_keys($T);
  portal_stage_file('permits', 'permits.json', ['source' => 'City of Chicago, Department of Buildings: Building Permits', 'updated' => date('n/j/Y'), 'since' => PORTAL_PERMITS_SINCE, 'types' => $types, 'sites' => $sites]);
  $own = count(array_filter($sites, fn($e) => !empty($e['own'])));
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  $byT = []; foreach ($sites as $e) foreach ($e['p'] as $p) $byT[$types[$p[2]]] = ($byT[$types[$p[2]]] ?? 0) + 1; arsort($byT);
  return ['lines' => [number_format($n) . ' permits issued since ' . date('n/j/Y', strtotime(PORTAL_PERMITS_SINCE)) . ' in the search area, ' . number_format($nIn) . ' in the 23 community areas',
    number_format($np) . ' permits at ' . number_format(count($sites)) . " addresses with a place on the map ($kept already on the map, $new new" . ($gone ? ", $gone no longer matched" : '') . "), $own where the only places are Data Axle or Mergent listings; \$" . number_format($cost) . ' in reported costs',
    'By type: ' . implode(', ', array_map(fn($k, $v) => "$k " . number_format($v), array_slice(array_keys($byT), 0, 8), array_slice($byT, 0, 8)))]];
}

// the contacts named on a permit row: [[type, name, "city, state ZIP"], ...], without blanks or repeats
function portal_permit_contacts($x, $C) {
  $out = []; $seen = [];
  foreach ($C as $c) {
    $nm = portal_ws($x[$c['NAME']] ?? '', 150); if ($nm === '') continue;
    $t = isset($c['TYPE']) ? portal_ws($x[$c['TYPE']] ?? '') : '';
    if (preg_match('/^CONTRACTOR\s*-\s*(.+)$/i', $t, $m)) $t = stripos($m[1], 'contractor') !== false ? $m[1] : $m[1] . ' contractor';   // "CONTRACTOR-ELECTRICAL" → "Electrical contractor"
    $t = ucfirst(strtolower($t));
    $k = strtoupper($t . '|' . $nm); if (isset($seen[$k])) continue; $seen[$k] = 1;
    $where = portal_ws(trim(implode(', ', array_filter([isset($c['CITY']) ? ucwords(strtolower(portal_ws($x[$c['CITY']] ?? ''))) : '', isset($c['STATE']) ? strtoupper(portal_ws($x[$c['STATE']] ?? '')) : ''])) . ' ' . (isset($c['ZIP']) ? portal_ws($x[$c['ZIP']] ?? '') : '')));
    $out[] = [$t, $nm, $where];
  }
  return $out;
}
