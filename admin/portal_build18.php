<?php
/* Workplace Record - Illinois Workers' Compensation Commission decisions (source "iwcc"): the Commission-level decisions
 * in workers' compensation cases (iwcc.illinois.gov, Commission-Level Decisions: a monthly index PDF since 2014, some 400
 * decisions a year), on appeals from arbitrators' decisions and on the Insurance Compliance Division's petitions for
 * penalties against employers that failed to carry workers' compensation insurance.
 * Each month's index lists the decision number, the case number, the case name ("Worker v. Employer"), the commissioner,
 * the proceeding type and the date. The index PDFs are read in the team member's browser (they come through this server,
 * see assets/pdf_rows.js), which sends back each row; the server keeps only the employer's side (never the worker's
 * name), adds the new months to what it has kept (in its own folder, as the Commission's page may drop old months), and
 * joins an employer to the map when its name is the name of a single place on the map (as for State grants).
 *   data/iwcc.json: {source, updated, from, to, n, sites: [{key WC-n, k, match, how, name, cases: [[decision number, case
 *     number, date, proceeding type, kind ("ic": an Insurance Compliance penalty case; "": a worker's claim), URL of the
 *     month's decisions PDF]]}]}
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

define('IWCC_BASE', getenv('GL_IWCC_BASE') ?: 'https://iwcc.illinois.gov');
const IWCC_PAGE = '/resources/resources-for/decisions.html';
function portal_iwcc_store_path() { return portal_dir() . 'iwcc-decisions.json'; }
function portal_iwcc_cands_path() { return portal_dir() . 'iwcc-cands.json'; }
function portal_iwcc_store() { $S = json_decode((string) @file_get_contents(portal_iwcc_store_path()), true); return is_array($S) ? $S + ['months' => [], 'd' => []] : ['months' => [], 'd' => []]; }

/* the months on the Commission's page: [index PDF URL => [label, decisions PDF URL]] */
function portal_iwcc_months() {
  $h = portal_st_get(IWCC_BASE . IWCC_PAGE, null, 'The Workers\' Compensation Commission\'s decisions page');
  preg_match_all('/<a\b[^>]*href="([^"]+\.pdf)"[^>]*>(.*?)<\/a>/is', $h, $m, PREG_SET_ORDER);
  $out = []; $cur = null;
  foreach ($m as $a) {
    $url = html_entity_decode($a[1]); $text = trim(preg_replace('/[\s\x{200B}\x{00A0}]+/u', ' ', strip_tags(html_entity_decode($a[2]))));
    $file = rawurldecode(basename(parse_url($url, PHP_URL_PATH) ?: ''));
    if (stripos($file, 'index') !== false && !preg_match('/corrected/i', $file)) {
      $abs = preg_match('#^https?://#', $url) ? $url : IWCC_BASE . $url;
      $out[$abs] = [$text !== '' ? $text : $file, '']; $cur = $abs;
    } elseif ($cur && $out[$cur][1] === '' && preg_match('/^decisions?\b/i', $text)) $out[$cur][1] = preg_match('#^https?://#', $url) ? $url : IWCC_BASE . $url;
  }
  if (count($out) < 12) throw new RuntimeException('The Workers\' Compensation Commission\'s decisions page did not list its monthly indexes as expected; its page may have changed.');
  return $out;
}
/* the year of a month on the Commission's page (from its label or its file's name) */
function portal_iwcc_year($label, $url) { return preg_match('/\b(20\d\d)\b/', $label . ' ' . rawurldecode((string) $url), $m) ? (int) $m[1] : 0; }
const IWCC_FROM = 2018;        // decisions before 2018 are left off the map
const IWCC_READ_FROM = 2022;   // from 2022 on, the month's decisions are read too: where each case was heard, and its page
/* step 1: the months to read: those not read yet, and from 2022 on those whose decisions haven't been read */
function portal_iwcc_list() {
  $M = portal_iwcc_months(); $S = portal_iwcc_store();
  $todo = [];
  foreach ($M as $u => [$label, $dec]) {
    $y = portal_iwcc_year($label, $u); if ($y && $y < IWCC_FROM) continue;
    $readDec = $y >= IWCC_READ_FROM && $dec !== '';
    if (empty($S['months'][$u]['n']) || ($readDec && empty($S['months'][$u]['v']))) $todo[] = ['url' => $u, 'label' => $label, 'dec' => $dec, 'd' => $readDec ? 1 : 0];
  }
  write_json(portal_iwcc_cands_path(), ['when' => date('c'), 'months' => $M, 'cands' => $todo]);
  return ['n' => count($M), 'cands' => array_map(fn($c, $i) => ['i' => $i, 'title' => $c['label'], 'd' => $c['d']], $todo, array_keys($todo))];
}
/* step 2: one index PDF, for the browser to read */
function portal_iwcc_pdf($i, $dec = false) {
  $c = json_decode((string) @file_get_contents(portal_iwcc_cands_path()), true)['cands'][(int) $i] ?? null;
  $url = $c ? ($dec ? ($c['dec'] ?? '') : $c['url']) : '';
  if ($url === '') { http_response_code(404); exit; }
  // (a month's decisions run to tens of megabytes: passed on as they come, not held in memory)
  @set_time_limit(600); while (ob_get_level()) ob_end_clean();
  $first = true; $ok = true;
  $ch = portal_st_curl($url); curl_setopt($ch, CURLOPT_RETURNTRANSFER, false); curl_setopt($ch, CURLOPT_TIMEOUT, 600);
  curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $data) use (&$first, &$ok) {
    if ($first) { $first = false; if (curl_getinfo($ch, CURLINFO_HTTP_CODE) >= 400 || substr($data, 0, 5) !== '%PDF-') { $ok = false; return 0; } header('Content-Type: application/pdf'); header('Cache-Control: no-store'); }
    echo $data; flush(); return strlen($data);
  });
  curl_exec($ch); curl_close($ch);
  if (!$ok || $first) http_response_code(502);
  exit;
}
/* the employer's side of a case name, and what kind of case it is ("ic": Insurance Compliance) - or null */
function portal_iwcc_parties($name) {
  $n = portal_ws(preg_replace('/\b\d{2}\s*(?:INC|WC|OD|QX|W)\s*0*\d{3,7}\b/i', ' ', (string) $name));
  $p = preg_split('/\s+v(?:s)?\.?\s+/i', $n, 2);
  if (count($p) < 2 || trim($p[1]) === '') return null;
  $kind = preg_match('/insurance\s+compl/i', $p[0]) ? 'ic' : '';
  $r = $p[1];
  if (preg_match('/\s+v(?:s)?\.?\s+/i', $r)) return null;   // (two rows' names run together in the index: the employer can't be told apart)
  $r = preg_replace('/\([^)]*\)?/', ' ', $r);
  $r = preg_replace('/\s*(?:&|\bAND\b|\/)\s*(?:ILLINOIS\s+ST(?:ATE)?\.?\s+TREAS.*|(?:THE\s+)?IWBF\b.*|STATE\s+OF\s+ILLINOIS\s*$)/i', '', $r);
  if (preg_match('/\b(?:PRESIDENT(?:\s*\/\s*SECRETARY)?|OWNER|OFFICER)\s+OF\s+(.+)$/i', $r, $m)) $r = $m[1];
  elseif (preg_match('/^(.*?)\s*\b(?:D\/B\/A|DBA)\s+(.+)$/i', $r, $m)) $r = preg_match('/\bINDV\b|\bINDIVIDUALLY\b|^\s*$/i', $m[1]) || str_word_count($m[1]) <= 3 && !preg_match('/\b(INC|LLC|CORP|CO|COMPANY|LTD|GROUP|LOGISTICS|SERVICES?)\b/i', $m[1]) ? $m[2] : trim($m[1]) . ' / ' . $m[2];   // (an owner doing business as a company: the company; a company doing business as another: both)
  $r = portal_ws(preg_replace('/,?\s*(et\.?\s*al\.?)\s*$/i', '', $r));
  $r = trim(preg_replace('/(\s+(AND|&))+\s*$/i', '', $r), " ,.;");
  return $r === '' ? null : [$r, $kind];
}
function portal_iwcc_date($s) {
  $s = trim((string) $s);
  if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $s, $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
  $t = strtotime(str_replace('.', '', $s)); return $t ? date('Y-m-d', $t) : '';
}
/* Employers a decision can't be placed by: the index names the employer but not the worksite, so a public employer (the
   State, the County, the City, a school district, a university) or a company with several locations could be any of its
   worksites, and a name of one or two common words could be anyone's */
function portal_iwcc_public($n) {
  return (bool) preg_match('/\b(STATE OF ILLINOIS|STATE OF IL|^IL(LINOIS)? (DEP(AR)?T|STATE|DEPARTMENT)|^IDES$|^IDOT$|^OEMC$|^CTA$|DEP(AR)?T\.? OF|DEPARTMENT OF|COUNTY|CITY OF|CITY HALL|VILLAGE OF|TOWN OF|TOWNSHIP|SCHOOL DIST|DISTRICT \d|BOARD OF (ED|EDUCATION)|CHICAGO PUBLIC SCHOOLS|UNIVERSITY OF ILLINOIS|CITY COLLEGES|CIRCUIT COURT|COURT|CORRECTION|JUVENILE JUSTICE|SHERIFF|POLICE|FIRE (DEPARTMENT|DEPT|PROTECTION)|TRANSIT AUTH|PARK DISTRICT|HOUSING AUTH|WATER RECLAMATION|TOLLWAY|TOLL HIGHWAY|PUBLIC SCHOOLS|ELEMENTARY SCHOOL|HIGH SCHOOL|UNITED STATES|U\.?S\.? POSTAL)\b/i', (string) $n)
    || preg_match('/^(CHICAGO|EVANSTON|CICERO|BERWYN|OAK PARK|OAK LAWN|SKOKIE|JOLIET|AURORA|ELGIN|ROCKFORD|PEORIA|SPRINGFIELD)$/i', trim((string) $n));
}
function portal_iwcc_vague($n) {
  $t = portal_st_toks(portal_st_expand($n));
  $GEN = ['LOCAL', 'MIDWEST', 'FAMILY', 'SERVICES', 'SERVICE', 'CHICAGO', 'ILLINOIS', 'AMERICA', 'AMERICAN', 'NATIONAL', 'UNITED', 'GENERAL', 'CENTER', 'GROUP', 'STAFFING', 'MANAGEMENT', 'CONSTRUCTION', 'MAINTENANCE', 'TRANSPORTATION', 'COMPANY', 'INDUSTRIES', 'ENTERPRISES', 'HOLDINGS', 'SOLUTIONS', 'AV', 'GRAND', 'BAR'];
  $own = array_values(array_filter($t, fn($w) => !in_array($w, $GEN, true) && strlen($w) >= 3));
  return !$own || (count($t) === 1 && strlen($t[0]) < 6);
}
/* a company with City business licenses at two or more Chicago addresses (a chain): its decisions can't be placed */
function portal_iwcc_chain($n) {
  static $C = null, $cache = [];
  // the name's words, with any punctuation between them ("WAL-MART" is "WALMART", "PORTILLOS" is "PORTILLO'S")
  $t = array_values(array_filter(preg_split('/[^A-Z0-9]+/', strtoupper((string) $n)), fn($w) => $w !== '' && !in_array($w, ['INC', 'INCORPORATED', 'LLC', 'L', 'C', 'CO', 'CORP', 'CORPORATION', 'COMPANY', 'LTD', 'THE', 'USA'], true)));
  if (!$t || strlen(implode('', $t)) < 4) return false;
  $last = count($t) - 1; if (strlen($t[$last]) >= 5 && str_ends_with($t[$last], 'S')) $t[$last] = substr($t[$last], 0, -1);
  $pat = implode('%', $t) . '%';
  if (array_key_exists($pat, $cache)) return $cache[$pat];
  try {
    $C ??= portal_columns(CITY_DATASET);
    $dba = $C['DOING BUSINESS AS NAME'] ?? 'doing_business_as_name'; $leg = $C['LEGAL NAME'] ?? 'legal_name'; $ad = $C['ADDRESS'] ?? 'address';
    $ex = 'expiration_date'; foreach ($C as $label => $f) if (str_contains($label, 'EXPIRATION')) { $ex = $f; break; }
    // licenses in force now, so a company that moved isn't counted twice
    $r = http_get_json(CITY_API_BASE . '/resource/' . CITY_DATASET . '.json?' . http_build_query(['$select' => "count(distinct $ad) AS n",
      '$where' => "(upper($dba) like '$pat' OR upper($leg) like '$pat') AND $ex >= '" . date('Y-m-d') . "'"]));
    return $cache[$pat] = ((int) ($r[0]['n'] ?? 0)) >= 2;
  } catch (Throwable $e) { return $cache[$pat] = false; }
}
/* step 3: the rows the browser read, added to what was kept, and the map's file */
function portal_build_iwcc(&$log, $arg = null) {
  $file = is_array($arg) ? ($arg[1] ?? '') : '';
  $raw = is_file($file) ? @gzdecode((string) file_get_contents($file)) : false;
  $R = $raw !== false ? json_decode($raw, true) : null;
  if (!is_array($R) || !isset($R['rows'])) throw new RuntimeException('The indexes\' rows did not reach the server in one piece. Try again.');
  $CF = json_decode((string) @file_get_contents(portal_iwcc_cands_path()), true);
  if (!is_array($CF)) throw new RuntimeException('The list of months to read is gone; start again from this card.');
  $S = portal_iwcc_store(); $newM = 0; $newD = 0; $failed = [];
  foreach ($CF['months'] ?? [] as $u => [$label, $dec]) { $S['months'][$u]['label'] = $label; $S['months'][$u]['dec'] = $dec; $S['months'][$u]['n'] ??= 0; }
  foreach ($R['rows'] as $row) {
    $c = $CF['cands'][(int) ($row['i'] ?? -1)] ?? null; if (!$c) continue;
    $R2 = json_decode((string) ($row['t'] ?? ''), true);
    $rows = is_array($R2) && isset($R2['rows']) ? $R2['rows'] : $R2; $DEC = is_array($R2['dec'] ?? null) ? $R2['dec'] : null;
    if (!is_array($rows) || !$rows) { $failed[] = $c['label']; continue; }
    if (!empty($c['d']) && !$DEC) { $failed[] = $c['label'] . ' (its decisions)'; }
    $n = 0;
    foreach ($rows as $x) {
      $d = strtoupper(preg_replace('/\s+/', '', (string) ($x['d'] ?? ''))); $case = strtoupper(preg_replace('/\s+/', '', (string) ($x['c'] ?? ''))); $date = portal_iwcc_date($x['f'] ?? '');
      if (!preg_match('/^\d\dIWCC\d{4}$/', $d)) { if ($case === '' || $date === '') continue; $d = $case . '@' . $date; }   // (an index whose decision numbers were cut off)
      $pt = portal_iwcc_parties($x['n'] ?? ''); $n++;
      if (!isset($S['d'][$d])) $newD++;
      // the worker's name is never kept: only the employer's side of the case name
      $old = $S['d'][$d] ?? [];
      $v = $DEC ? (string) ($DEC[$d][1] ?? '') : ($old[6] ?? ''); $pg = $DEC ? (int) ($DEC[$d][0] ?? 0) : ($old[7] ?? 0);
      $S['d'][$d] = [$case, $pt ? $pt[0] : '', portal_ws($x['t'] ?? ''), $date, $c['url'], $pt ? $pt[1] : '', $v, $pg];   // (6: the city where it was heard, 7: its page in the month's decisions)
    }
    $S['months'][$c['url']]['n'] = $n; if ($DEC) $S['months'][$c['url']]['v'] = 1; $newM++;
  }
  ksort($S['d']); write_json(portal_iwcc_store_path(), $S);
  // join employers to the map
  [$P, $W] = portal_st_places(); $memo = []; $by = []; $noName = 0; $joined = 0; $ic = 0; $why = ['public' => [], 'chain' => [], 'vague' => [], 'loose' => []];
  $old = 0; $away = 0; $unread = 0; $warned = 0;
  foreach ($S['d'] as $d => $E) {
    [$case, $resp, $proc, $date, $mu, $kind] = $E; $venue = (string) ($E[6] ?? ''); $page = (int) ($E[7] ?? 0);
    $y = (int) substr($date, 0, 4) ?: portal_iwcc_year($S['months'][$mu]['label'] ?? '', $mu);
    if ($y && $y < IWCC_FROM) { $old++; continue; }   // (before 2018: left off the map)
    $warn = $y < IWCC_READ_FROM;   // (2018 to 2021: the decisions are scans, so where the case was heard can't be read)
    if (!$warn) {   // from 2022 on: only cases heard in Chicago (the Commission's Chicago hearings are for injuries in Cook County)
      if (empty($S['months'][$mu]['v'])) { $unread++; continue; }
      if ($venue !== 'CHICAGO') { $away++; continue; }
    }
    if ($resp === '') { $noName++; continue; }
    $U = strtoupper($resp);
    if (!array_key_exists($U, $memo)) {
      $memo[$U] = null;
      $names = array_values(array_unique(array_filter(array_merge([$resp], preg_split('/\s*\/\s*|;\s*|\s+AND\s+(?=[A-Z])|\s+(?:AKA|A\/K\/A|F\/K\/A|N\/K\/A)\s+/i', $resp)), fn($x) => strlen(trim($x)) > 3 && !preg_match('/\bINDV\b|\bINDIVIDUALLY\b/i', $x) && !portal_is_person(trim($x)))));
      foreach ($names as $nm) {
        $nm = trim($nm);
        if (portal_iwcc_public($nm)) { $why['public'][$nm] = 1; continue; }
        if (portal_iwcc_vague($nm)) { $why['vague'][$nm] = 1; continue; }
        [$ids, $how] = portal_st_match($nm, false, $P, $W);
        if (!$ids) continue;
        if ($how !== 'exact') { $why['loose'][$nm] = 1; continue; }   // (only the employer's very name: no shortened or one-letter-off names)
        if (portal_iwcc_chain($nm)) { $why['chain'][$nm] = 1; continue; }
        $memo[$U] = [$ids, $how, $nm]; break;
      }
    }
    if (!$memo[$U]) continue;
    [$ids, $how, $nm] = $memo[$U]; $joined++; if ($kind === 'ic') $ic++; if ($warn) $warned++;
    $k = implode(',', $ids);   // (one entry a place, however the indexes spelled the employer)
    if (!isset($by[$k]['date']) || $date > $by[$k]['date']) { $by[$k]['name'] = $nm; $by[$k]['date'] = $date; } $by[$k]['ids'] = $ids; $by[$k]['how'] = $how;
    $url = $S['months'][$mu]['dec'] ?? ''; if ($url !== '' && $page > 0) $url .= '#page=' . $page;
    $by[$k]['cases'][] = [$d, $case, $date, $proc, $kind, $url, $warn ? '' : $venue, $warn ? 1 : 0];
  }
  [$keyOf, $max] = portal_keys_from('iwcc.json', 'WC', 'k');
  $sites = [];
  foreach ($by as $k => $g) {
    usort($g['cases'], fn($a, $b) => strcmp($b[2], $a[2]) ?: strcmp($b[0], $a[0]));
    $key = $keyOf[$k] ?? ($keyOf[$k] = 'WC-' . (++$max));
    $sites[] = ['key' => $key, 'k' => $k, 'match' => $g['ids'], 'how' => $g['how'], 'name' => $g['name'], 'cases' => $g['cases']];
  }
  $dates = array_filter(array_column($S['d'], 3)); sort($dates);
  $from = $dates ? reset($dates) : ''; $to = $dates ? end($dates) : '';
  portal_stage_file('iwcc', 'iwcc.json', ['source' => 'Illinois Workers\' Compensation Commission: Commission-level decisions', 'updated' => date('n/j/Y'), 'from' => $from, 'to' => $to, 'n' => count($S['d']), 'sites' => $sites]);
  $months = count(array_filter($S['months'], fn($m) => !empty($m['n'])));
  return ['lines' => [
    ($newM ? number_format($newM) . ' monthly ' . ($newM === 1 ? 'index' : 'indexes') . ' read (' . number_format($newD) . ' new decisions)' : 'No new monthly index on the Commission\'s page') . '; ' . number_format(count($S['d'])) . ' decisions kept in all, from ' . number_format($months) . ' months' . ($from ? ' (' . date('M Y', strtotime($from)) . ' to ' . date('M Y', strtotime($to)) . ')' : ''),
    number_format($joined) . ' decisions name an employer whose name is one place on the map (' . number_format(count($sites)) . ' places), ' . number_format($ic) . ' of them Insurance Compliance penalty cases (employers without workers\' compensation insurance)',
    $failed ? 'Could not read: ' . implode(', ', $failed) . ' (tried again next time)' : 'Every index sent was read.',
    'From 2022 on, only cases heard in Chicago (injuries in Cook County): ' . number_format($away) . ' decisions heard elsewhere or with no hearing city in the decision left out' . ($unread ? ', and ' . number_format($unread) . ' in months whose decisions are not read yet (read next time)' : '') . '; 2018 to 2021 (scanned decisions): ' . number_format($warned) . ' joined by the employer\'s name only, marked with a warning; ' . number_format($old) . ' decisions from before 2018 left off the map',
    'Not joined, because the index names the employer but not the worksite: ' . number_format(count($why['public'])) . ' public employers (the State, counties, cities, schools, courts and the like), ' . number_format(count($why['chain'])) . ' companies with City licenses at two or more Chicago addresses (' . implode(', ', array_slice(array_keys($why['chain']), 0, 12)) . (count($why['chain']) > 12 ? '…' : '') . '), ' . number_format(count($why['vague'])) . ' names too general to tell apart, and ' . number_format(count($why['loose'])) . ' names only like a place\'s',
    ($noName ? number_format($noName) . ' decisions\' case names could not be split into worker and employer and were left out. ' : '') . 'Only the employer\'s side of each case name is kept, never the worker\'s name.']];
}
