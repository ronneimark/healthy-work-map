<?php
/* Workplace Record - Illinois Department of Labor public lists.
 *
 *  - Registered day and temporary labor agencies (source "dtla"): the list IDOL publishes under the Day and Temporary Labor
 *    Services Act (820 ILCS 175/45) of agencies and branches registered and in good standing, as a PDF. The card's page
 *    reads the PDF in the browser (assets/pdf_to_csv.js) and uploads it as a CSV: name, postal address, city, state, ZIP,
 *    company or branch. A branch at an address in the map area is joined to the place there with a like name. A temporary
 *    help service on the map (NAICS 561320) whose name is on no registered agency is marked as not found on the list.
 *    data/dtla.json: {source, updated, asOf, n, sites: [{key DT-n, k, match, kind (reg | nf), name, address, branch}]}
 *  - Public works debarred contractors (source "idoldebar"): contractors IDOL has barred from public works contracts for
 *    violating the Prevailing Wage Act twice (820 ILCS 130/11a), from its notice page.
 *  - Private employment agencies whose licenses are revoked or suspended (source "idolpea"), from IDOL's notice page.
 *    Both: data/idoldebar.json and data/idolpea.json: {source, updated, n, listed: [[name, text]], sites: [{key, k, match,
 *    how, name, text, date}]}. Neither page gives an address, so a name is joined only to the one place it fits (as for
 *    State grants and contracts).
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

define('IDOL_BASE', getenv('GL_IDOL_BASE') ?: 'https://labor.illinois.gov');
const IDOL_DEBAR_PAGE = '/laws-rules/conmed/debarred-contractors.html';
const IDOL_PEA_PAGE = '/laws-rules/fls/private-employment-agencies-debarred.html';

/* ---------------- registered day and temporary labor agencies ---------------- */
function portal_build_dtla(&$log, $file = null) {
  if (!$file || !is_file($file)) throw new RuntimeException('Choose IDOL\'s list of registered agencies (the PDF, or a CSV made from it) to upload.');
  $fh = fopen($file, 'r'); $head = (string) fread($fh, 5); rewind($fh);
  if ($head === '%PDF-') throw new RuntimeException('The PDF reached the server as it is: this page reads it in your browser first. Reload the page and choose the PDF again (if it still fails, the browser could not read it; try another browser).');
  $asOf = ''; $rows = [];
  while (($r = fgetcsv($fh)) !== false) {
    if (isset($r[0]) && str_starts_with((string) $r[0], '#')) { if (preg_match('#(\d{1,2})[-/](\d{1,2})[-/](\d{2,4})#', implode(' ', $r), $m)) $asOf = sprintf('%d/%d/%d', $m[1], $m[2], strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3]); continue; }
    $rows[] = $r;
  }
  fclose($fh);
  if (count($rows) < 2) throw new RuntimeException('The file has no agencies in it.');
  $H = portal_csv_head(array_shift($rows)); $f = 'The list';
  $c = ['name' => portal_csv_pick($H, ['/^NAME$/', '/NAME/'], true, 'the agency name (Name)', $f), 'addr' => portal_csv_pick($H, ['/ADDRESS/'], true, 'the address (Postal Address)', $f),
    'city' => portal_csv_pick($H, ['/^CITY$/'], true, 'the city (City)', $f), 'zip' => portal_csv_pick($H, ['/^ZIP ?5$/', '/^ZIP/'], false, '', $f), 'kind' => portal_csv_pick($H, ['/BRANCH/', '/COMPANY/'], false, '', $f)];
  $g = fn($r, $k) => $c[$k] === null ? '' : portal_ws($r[$c[$k]] ?? '');
  $all = []; $chi = []; $n = 0;
  foreach ($rows as $r) {
    $nm = $g($r, 'name'); if ($nm === '' || preg_match('/^(NAME|TOTAL)$/i', $nm)) continue;
    $n++; $all[strtoupper($nm)] = $nm;
    if (stripos($g($r, 'city'), 'CHICAGO') === 0) $chi[] = ['name' => $nm, 'address' => strtoupper(preg_replace('/,?\s+(?:(?:SUITE|STE|UNIT|FL|FLOOR|RM|ROOM|BLDG)\b|#).*$/i', '', $g($r, 'addr'))), 'full' => $g($r, 'addr'), 'zip' => $g($r, 'zip'), 'branch' => stripos($g($r, 'kind'), 'BRANCH') !== false ? 1 : 0];
  }
  if ($n < 20) throw new RuntimeException("The file lists only $n agencies, so it may not be IDOL's list (or the PDF was read wrongly).");
  $log[] = number_format($n) . ' registered agencies and branches in Illinois' . ($asOf ? ", as of $asOf" : '') . ', ' . count($chi) . ' in Chicago.';
  [$keyOf, $max] = portal_keys_from('dtla.json', 'DT', 'k');
  $key = function ($k) use (&$keyOf, &$max) { return $keyOf[$k] ?? ($keyOf[$k] = 'DT-' . (++$max)); };
  // the Chicago branches: the place at the address with a like name
  $P = portal_places_at(); $sites = []; $atNo = 0; $nameNo = 0;
  foreach ($chi as $b) {
    $ak = addr_key($b['address']); $at = $ak !== '' ? ($P['at'][$ak] ?? []) : [];
    if (!$at) { $atNo++; continue; }
    $ids = []; foreach ($at as $id => [$nm, $other]) if (map_name_like($b['name'], $nm) || ($other !== '' && map_name_like($b['name'], $other))) $ids[] = $id;
    if (!$ids) { $nameNo++; continue; }
    $k = 'reg|' . strtoupper($b['name']) . '|' . $ak;
    $sites[] = ['key' => $key($k), 'k' => $k, 'match' => $ids, 'kind' => 'reg', 'name' => $b['name'], 'address' => $b['full'], 'branch' => $b['branch']];
  }
  // temporary help services on the map (NAICS 561320) under no registered agency's name
  $regToks = []; foreach ($all as $nm) $regToks[] = $nm;
  $isReg = function ($name) use ($regToks) { foreach ($regToks as $r) if (portal_st_same($r, $name, false) > 0) return true; return false; };
  $joined = []; foreach ($sites as $s) foreach ($s['match'] as $id) $joined[$id] = 1;
  $temp = 0; $nf = 0;
  $lists = [['City license', read_json('businesses.json', [])], ['Data Axle', read_json('axle.json', [])['employers'] ?? []], ['Mergent', read_json('mergent_added.json', [])['employers'] ?? []]];
  foreach ($lists as [$src, $list]) foreach ($list as $r) {
    if (!str_starts_with(preg_replace('/\D/', '', (string) ($r['NAICS CODE'] ?? '')), '561320')) continue;
    $id = ($r['ACCOUNT NUMBER'] ?? '') . '-' . ($r['SITE NUMBER'] ?? ''); if (isset($joined[$id])) continue;
    $names = array_filter([$r['DOING BUSINESS AS NAME'] ?? '', $r['LEGAL NAME'] ?? '']); if (!$names) continue;
    $temp++;
    foreach ($names as $nm) if ($isReg($nm)) continue 2;
    $nf++; $k = 'nf|' . $id;
    $sites[] = ['key' => $key($k), 'k' => $k, 'match' => [$id], 'kind' => 'nf', 'name' => portal_ws(reset($names))];
  }
  portal_stage_file('dtla', 'dtla.json', ['source' => 'Illinois Department of Labor: registered day and temporary labor service agencies', 'updated' => date('n/j/Y'), 'asOf' => $asOf, 'n' => $n, 'sites' => $sites]);
  $reg = count(array_filter($sites, fn($s) => $s['kind'] === 'reg'));
  return ['lines' => [number_format($n) . ' registered day and temporary labor agencies and branches in Illinois' . ($asOf ? " (IDOL's list as of $asOf)" : '') . ', ' . count($chi) . ' of them in Chicago',
    "$reg Chicago branches joined to the place at their address with a like name; not joined: $atNo at an address with no place on the map, $nameNo at an address where no place has a like name",
    "$nf of the map's $temp temporary help services (NAICS 561320) not found under any registered agency's name (shown as not found on IDOL's list; a registration under another name is possible)"]];
}

/* ---------------- IDOL notice pages: debarred contractors, revoked or suspended agencies ---------------- */
function portal_idol_page($path) {
  $h = portal_st_get(IDOL_BASE . $path, null, 'The Illinois Department of Labor\'s site');
  $t = html_entity_decode(strip_tags(preg_replace(['#<(script|style)\b.*?</\1>#si', '#<br\s*/?>|</p>|</li>|</div>|</tr>|</h\d>#i'], ['', "\n"], $h)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $lines = array_values(array_filter(array_map(fn($l) => portal_ws($l), explode("\n", $t)), fn($l) => $l !== ''));
  $a = null; foreach ($lines as $i => $l) if (stripos($l, 'NOTICE OF PUBLIC INFORMATION') !== false) { $a = $i; break; }
  if ($a === null) throw new RuntimeException('The Department of Labor\'s page ' . IDOL_BASE . $path . ' no longer has its notice, so its layout has changed.');
  $out = []; foreach (array_slice($lines, $a + 1) as $l) { if (preg_match('/^(Footer|Helpful Links)$/i', $l)) break; $out[] = $l; }
  return $out;
}
function portal_idol_stage($src, $file, $prefix, $title, array $listed, array &$log) {
  [$P, $W] = portal_st_places();
  [$keyOf, $max] = portal_keys_from($file, $prefix, 'k');
  $sites = []; $why = ['none' => 0, 'several' => 0, 'person' => 0];
  foreach ($listed as [$name, $text, $date]) {
    [$ids, $hw] = portal_st_match($name, false, $P, $W);
    if (!$ids) { $why[$hw]++; continue; }
    $k = strtoupper($name); $key = $keyOf[$k] ?? ($keyOf[$k] = $prefix . '-' . (++$max));
    $sites[] = ['key' => $key, 'k' => $k, 'match' => $ids, 'how' => $hw, 'name' => $name, 'text' => $text, 'date' => $date];
  }
  portal_stage_file($src, $file, ['source' => "Illinois Department of Labor: $title", 'updated' => date('n/j/Y'), 'n' => count($listed), 'listed' => array_map(fn($x) => [$x[0], $x[1], $x[2]], $listed), 'sites' => $sites]);
  return [count($listed) . " listed by the Department of Labor" . ($listed ? ': ' . implode('; ', array_map(fn($x) => $x[0], array_slice($listed, 0, 12))) . (count($listed) > 12 ? ' and ' . (count($listed) - 12) . ' more' : '') : ''),
    count($sites) . ' joined to a place on the map by name; not joined: ' . $why['none'] . ' with no place of that name, ' . $why['several'] . ' whose name fits two or more places, ' . $why['person'] . ' named for a person'];
}
// a date such as "May 5, 2025" in a line, as Y-m-d
function portal_idol_date($s) { return preg_match('/\b(January|February|March|April|May|June|July|August|September|October|November|December)\s+(\d{1,2}),?\s+(\d{4})/i', $s, $m) ? date('Y-m-d', strtotime("$m[1] $m[2] $m[3]")) : ''; }

function portal_build_idoldebar(&$log) {
  $lines = portal_idol_page(IDOL_DEBAR_PAGE);
  $listed = []; $other = [];
  foreach ($lines as $l) {
    if (preg_match('/^(.{3,160}?)\s+(?:has|have) been debarred\b/i', $l, $m)) { $listed[] = [trim($m[1], " ,.;:"), $l, portal_idol_date($l)]; continue; }
    // (only that sentence is read as a listing, so the notice's own text is never taken for a company; the rest goes in the
    // update's details for the team to look over, in case the page's wording changes)
    if (strlen($l) > 3) $other[] = $l;
  }
  $log[] = 'Lines on the page not read as a debarred contractor (for the team to check): ' . (array_slice($other, 0, 20) ? implode(' | ', array_map(fn($x) => portal_ws($x, 160), array_slice($other, 0, 20))) : 'none');
  return ['lines' => portal_idol_stage('idoldebar', 'idoldebar.json', 'DB', 'public works debarred contractors (Prevailing Wage Act)', $listed, $log)];
}

function portal_build_idolpea(&$log) {
  $lines = portal_idol_page(IDOL_PEA_PAGE);
  $listed = []; $on = false;
  foreach ($lines as $l) {
    if (preg_match('/^Agencies:\s*(.*)$/i', $l, $m)) { $on = true; $l = trim($m[1]); if ($l === '') continue; }
    if (!$on) continue;
    if (preg_match('/^no (currently )?revoked or suspended/i', $l)) break;
    $nm = trim(preg_split('/\s+[-–—]\s+|\s*\(|,\s*(?:license|revoked|suspended)/i', $l)[0], " ,.;:");
    if ($nm !== '' && strlen($nm) <= 160) $listed[] = [$nm, $l, portal_idol_date($l)];
  }
  return ['lines' => portal_idol_stage('idolpea', 'idolpea.json', 'EA', 'private employment agencies with revoked or suspended licenses', $listed, $log)];
}
