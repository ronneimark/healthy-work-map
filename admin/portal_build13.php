<?php
/* Workplace Record - State of Illinois grants and contracts.
 *
 *  - State grants (source "stgrants"): the awards State agencies record under each program of the Catalog of State
 *    Financial Assistance (GATA, the Governor's Office of Management and Budget: omb.illinois.gov/public/gata/csfa/).
 *    Every program's award list, for the State fiscal years from two years ago on: award ID, grantee, start and end
 *    dates, amount, and whether the award is still active.
 *    data/stgrants.json: {source, updated, fys, sites: [{key SG-n, k, match, how, name,
 *      aw: [[award ID, program, CSFA number, agency, agency code, start, end, amount, fiscal years, inactive, CSFA id]]}]}
 *  - State contracts (source "stcontracts"): the contracts State agencies file with the Illinois Comptroller
 *    (illinoiscomptroller.gov, State Contracts), every agency, for the Comptroller's three fiscal years; for each
 *    contract joined to a place, its type, award code, class, dates and amounts (the Comptroller's contract lookup).
 *    data/stcontracts.json: {source, updated, fys, sites: [{key SK-n, k, match, how, name,
 *      ct: [[contract number, agency, agency code, fiscal year, current amount, type, award code, class, from, to,
 *            expended, planned amount, details URL, transparency document URL]]}]}
 *
 * Neither source gives an address, only a name (the Comptroller's cut to 30 characters and often abbreviated). A grantee
 * or vendor is joined to a place on the map only when its name is the place's name (letter for letter but for capitals,
 * punctuation, a corporate ending or one letter in a long word, as for State licenses; for a Comptroller name that may be
 * cut short or abbreviated, the place's name may start with it), and only when that name fits a single place (listings of one business at one address
 * count as one). Nothing named only for a person is joined, and no record creates a place of its own.
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

define('ST_GATA_BASE', getenv('GL_GATA_BASE') ?: 'https://omb.illinois.gov/public/gata/csfa/');
define('ST_IOC_BASE', getenv('GL_IOC_BASE') ?: 'https://illinoiscomptroller.gov');
define('ST_IOC_CONTRACTS', ST_IOC_BASE . '/financial-reports-data/find-a-report/state-contracts');
const ST_UA = 'Mozilla/5.0 (compatible; WorkplaceRecord/1.0; +https://workerpowerforhealth.com/healthy-work-map/)';

/* ---------------- downloading ---------------- */
function portal_st_curl($url, $post = null) {
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 300, CURLOPT_CONNECTTIMEOUT => 30,
    CURLOPT_ENCODING => '', CURLOPT_USERAGENT => ST_UA, CURLOPT_HTTPHEADER => ['Accept: text/html,application/json;q=0.9,*/*;q=0.8']]);
  if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
  return $ch;
}
// one page; throws a plain message when the site turns the server away
function portal_st_get($url, $post = null, $who = 'the State\'s site') {
  $ch = portal_st_curl($url, $post);
  $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
  if ($body === false || $code >= 400) throw new RuntimeException("$who did not respond as expected (HTTP $code" . ($err ? ", $err" : '') . ") for $url. If this keeps happening, the site may be turning the server away.");
  if (preg_match('/request is being verified|Access Denied|captcha/i', substr($body, 0, 20000)) && !preg_match('/<table/i', $body)) throw new RuntimeException("$who sent a bot check instead of the page ($url), so it is turning the server away.");
  return $body;
}
/* many pages at once ($conc at a time), each tried twice; $reqs: key => [url, post or null]. Returns key => body; a page
   that fails twice is left out and counted in $failed. With $each, each page is handed to it ($each(key, body)) and not kept,
   so large pages don't pile up in memory */
function portal_st_many(array $reqs, $conc, &$failed, $what = '', ?callable $each = null) {
  $out = []; $failed = 0; $tries = []; $queue = array_keys($reqs); $done = 0; $total = count($reqs);
  $mh = curl_multi_init(); $live = [];
  $add = function ($k) use (&$live, $mh, $reqs) { $ch = portal_st_curl($reqs[$k][0], $reqs[$k][1] ?? null); curl_multi_add_handle($mh, $ch); $live[(int) $ch] = [$k, $ch]; };
  while ($queue || $live) {
    while ($queue && count($live) < $conc) $add(array_shift($queue));
    do { $st = curl_multi_exec($mh, $running); } while ($st === CURLM_CALL_MULTI_PERFORM);
    if ($running) curl_multi_select($mh, 1.0);
    while ($info = curl_multi_info_read($mh)) {
      $ch = $info['handle']; [$k] = $live[(int) $ch]; unset($live[(int) $ch]);
      $body = curl_multi_getcontent($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
      curl_multi_remove_handle($mh, $ch); curl_close($ch);
      if ($info['result'] === CURLE_OK && $code < 400 && $body !== '' && $body !== false) { if ($each) $each($k, $body); else $out[$k] = $body; unset($body); $done++; }
      elseif (($tries[$k] = ($tries[$k] ?? 0) + 1) < 2) { $queue[] = $k; usleep(500000); }
      else { $failed++; $done++; }
      if ($what !== '') portal_progress(number_format($done) . ' of ' . number_format($total) . " $what read");
    }
  }
  curl_multi_close($mh);
  return $out;
}
function portal_st_text($html) { return portal_ws(html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8')); }
// the rows of an HTML table: each row's cells as [inner HTML]
function portal_st_rows($table) {
  $rows = [];
  // (row by row, so a list of several thousand rows never goes through one regular expression at once)
  foreach (preg_split('#</tr\s*>#i', $table) as $r) { $p = stripos($r, '<tr'); if ($p === false) continue; $r = substr($r, $p); if (preg_match_all('#<td\b([^>]*)>(.*?)</td>#si', $r, $td, PREG_SET_ORDER)) $rows[] = array_map(fn($c) => ['a' => $c[1], 'h' => $c[2]], $td); }
  return $rows;
}

/* ---------------- names ---------------- */
// the Comptroller's abbreviations, written out, so "MOUNT SINAI HOSP MEDICAL CTR" is compared as Mount Sinai Hospital Medical Center
const ST_ABBR = ['CTR' => 'CENTER', 'CNTR' => 'CENTER', 'CTRS' => 'CENTERS', 'COMM' => 'COMMUNITY', 'CMTY' => 'COMMUNITY', 'HOSP' => 'HOSPITAL', 'MED' => 'MEDICAL', 'MEDCL' => 'MEDICAL',
  'SVC' => 'SERVICE', 'SVCS' => 'SERVICES', 'SRVS' => 'SERVICES', 'SERV' => 'SERVICES', 'ASSN' => 'ASSOCIATION', 'ASSOC' => 'ASSOCIATION', 'FDN' => 'FOUNDATION', 'FNDTN' => 'FOUNDATION', 'FOUND' => 'FOUNDATION',
  'INST' => 'INSTITUTE', 'UNIV' => 'UNIVERSITY', 'DEV' => 'DEVELOPMENT', 'DEVEL' => 'DEVELOPMENT', 'ORG' => 'ORGANIZATION', 'NATL' => 'NATIONAL', 'INTL' => 'INTERNATIONAL', 'MGMT' => 'MANAGEMENT',
  'CONST' => 'CONSTRUCTION', 'CONSTR' => 'CONSTRUCTION', 'ENGRG' => 'ENGINEERING', 'ENGR' => 'ENGINEERING', 'BROS' => 'BROTHERS', 'MFG' => 'MANUFACTURING', 'SCH' => 'SCHOOL', 'SCHS' => 'SCHOOLS',
  'HLTH' => 'HEALTH', 'FAM' => 'FAMILY', 'SOC' => 'SOCIAL', 'SVCES' => 'SERVICES', 'REHAB' => 'REHABILITATION', 'AMER' => 'AMERICAN', 'EDUC' => 'EDUCATION', 'EDUCATNL' => 'EDUCATIONAL', 'CHILDRENS' => 'CHILDREN',
  'MT' => 'MOUNT', 'COOP' => 'COOPERATIVE', 'PROF' => 'PROFESSIONAL', 'TRANS' => 'TRANSPORTATION', 'TRANSP' => 'TRANSPORTATION', 'ENVIRON' => 'ENVIRONMENTAL', 'ENVTL' => 'ENVIRONMENTAL'];
function portal_st_expand($s) {
  $s = strtoupper(str_replace('&', ' AND ', (string) $s));
  return preg_replace_callback('/[A-Z]+/', fn($m) => ST_ABBR[$m[0]] ?? $m[0], $s);
}
// the words compared (as for State licenses: no corporate endings, "the", "of", numbers or punctuation)
function portal_st_toks($s) {
  static $END = null;
  $END ??= array_flip(['INC', 'INCORPORATED', 'LLC', 'L', 'C', 'LTD', 'LIMITED', 'CORP', 'CORPORATION', 'CO', 'COMPANY', 'THE', 'DBA', 'PC', 'PLLC', 'LP', 'LLP', 'SC', 'PA', 'NFP', 'OF']);
  $s = preg_replace('/\b(D\/?B\/?A|A\/?K\/?A)\b.*$/', '', $s);
  $s = preg_replace("/['\x{2019}]/u", '', $s);
  return array_values(array_filter(preg_split('/[^A-Z0-9]+/', $s), fn($w) => $w !== '' && !isset($END[$w]) && !ctype_digit($w)));
}
/* 1 or 0.95 as for State licenses (portal_idfpr_same, after writing out abbreviations); 0.9 for a name the Comptroller may
   have cut short ($cut) that the place's name starts with: every word the same but the last, which begins the place's word
   there, and at least half the place's words */
function portal_st_same($vendor, $place, $cut) {
  $a = portal_st_expand($vendor); $b = portal_st_expand($place);
  $s = portal_idfpr_same($a, $b); if ($s > 0 || !$cut) return $s;
  $ta = portal_st_toks($a); $tb = portal_st_toks($b); $n = count($ta);
  if ($n < 2 || count($tb) < $n || $n < count($tb) / 2) return 0;
  for ($i = 0; $i < $n - 1; $i++) if ($ta[$i] !== $tb[$i]) return 0;
  return str_starts_with($tb[$n - 1], $ta[$n - 1]) ? 0.9 : 0;
}
// the places on the map by name: [id => [names, address key]], and an index of their words
function portal_st_places() {
  $P = []; $W = [];
  foreach (map_records(false, true) as $id => $x) {
    $names = array_values(array_unique(array_filter(array_merge([$x['name'] ?? '', $x['legal'] ?? ''], split_list($x['others'] ?? '')), fn($n) => trim($n) !== '')));
    if (!$names) continue;
    $P[$id] = [$names, (string) ($x['akey'] ?? '')];
    foreach ($names as $nm) foreach (portal_st_toks(portal_st_expand($nm)) as $w) if (strlen($w) >= 3) $W[$w][$id] = 1;
  }
  return [$P, $W];
}
/* the place a name belongs to: [ids, how] (how: exact, close or start), or [null, why] (none, several, person) */
function portal_st_match($name, $cut, array $P, array $W) {
  if (portal_is_person($name)) return [null, 'person'];
  $t = portal_st_toks(portal_st_expand($name));
  $look = $cut && count($t) > 1 ? array_slice($t, 0, -1) : $t;   // (a cut name's last word may be cut too)
  $look = array_filter($look, fn($w) => strlen($w) >= 3); if (!$look) return [null, 'none'];
  // the places sharing the name's least common word (every word must be the same, so any one of them will do)
  $best = null; foreach ($look as $w) { $c = isset($W[$w]) ? count($W[$w]) : 0; if ($c === 0) return [null, 'none']; if ($best === null || $c < count($W[$best])) $best = $w; }
  $score = [];
  foreach (array_keys($W[$best]) as $id) foreach ($P[$id][0] as $nm) { $s = portal_st_same($name, $nm, $cut); if ($s > ($score[$id] ?? 0)) $score[$id] = $s; }
  if (!$score) return [null, 'none'];
  $top = max($score); $ids = array_keys(array_filter($score, fn($s) => $s === $top));
  // one place: listings of one business at one address count as one
  $at = []; foreach ($ids as $id) $at[$P[$id][1] !== '' ? $P[$id][1] : "#$id"][] = $id;
  if (count($at) > 1) return [null, 'several'];
  return [array_values(reset($at)), $top >= 1 ? 'exact' : ($top >= 0.95 ? 'close' : 'start')];
}
// whether the Comptroller may have cut a vendor's name short: 25 characters or more, or abbreviated to fit
function portal_st_cut($name) { return strlen($name) >= 25 || portal_st_expand($name) !== strtoupper(str_replace('&', ' AND ', $name)); }
function portal_st_fy() { return (int) date('Y') + ((int) date('n') >= 7 ? 1 : 0); }   // the State's fiscal year (July to June)

/* ---------------- State grants (GATA) ---------------- */
function portal_build_stgrants(&$log) {
  @set_time_limit(5400);
  $list = portal_st_get(ST_GATA_BASE . 'ProgramList.aspx', null, 'The State\'s grant catalog (GATA)');
  $progs = [];
  foreach (portal_st_rows($list) as $c) {
    if (count($c) < 4 || !preg_match('/Program\.aspx\?csfa=(\d+)/i', $c[0]['h'], $m)) continue;
    $ag = portal_st_text($c[2]['h']);
    $progs[$m[1]] = ['title' => portal_st_text($c[0]['h']), 'num' => portal_st_text($c[1]['h']), 'agency' => $ag, 'code' => preg_match('/\((\d+)\)/', $ag, $mm) ? $mm[1] : ''];
  }
  if (count($progs) < 100) throw new RuntimeException('The State\'s grant catalog (GATA) listed only ' . count($progs) . ' programs, so its program list may have changed.');
  $log[] = number_format(count($progs)) . ' programs in the Catalog of State Financial Assistance.';
  $fy0 = portal_st_fy(); $cut = $fy0 - 2;
  // each program's award list as it opens (the current fiscal year, and the years it has awards for)
  $reqs = []; foreach ($progs as $id => $p) $reqs[$id] = [ST_GATA_BASE . 'AwardList.aspx?CSFA=' . $id, null];
  $first = portal_st_many($reqs, 6, $failA, 'programs');
  $pages = []; $more = [];
  foreach ($first as $id => $h) {
    preg_match_all('/<option([^>]*)value="(\d{4})"/', $h, $om, PREG_SET_ORDER);
    $shown = $fy0; foreach ($om as $o) if (stripos($o[1], 'selected') !== false) $shown = (int) $o[2];
    $pages["$id|$shown"] = $h;
    foreach ($om as $o) { $y = (int) $o[2]; if ($y >= $cut && $y !== $shown) $more["$id|$y"] = [ST_GATA_BASE . "AwardList.aspx?CSFA=$id&FY=$y", null]; }
  }
  $pages += portal_st_many($more, 6, $failB, 'award lists');
  if ($failA + $failB) $log[] = ($failA + $failB) . ' award list pages could not be read after two tries; their awards are missing from this update.';
  // the awards, by grantee
  $aw = []; $n = 0;
  foreach ($pages as $key => $h) {
    [$id, $fy] = explode('|', $key); $fy = (int) $fy; if ($fy < $cut) continue;
    if (!preg_match('#<table[^>]*id="tblList".*?</table>#si', $h, $tm)) continue;
    foreach (portal_st_rows($tm[0]) as $c) {
      if (count($c) < 5) continue;
      $awid = portal_st_text($c[0]['h']); $who = portal_st_text($c[1]['h']); if ($awid === '' || $who === '') continue;
      $k = strtoupper($who); $ak = "$id|$awid";
      $inactive = stripos($c[3]['a'] . $c[2]['a'], 'background') !== false ? 1 : 0;
      if (isset($aw[$k]['a'][$ak])) { $aw[$k]['a'][$ak][8][] = $fy; if (!$inactive) $aw[$k]['a'][$ak][9] = 0; continue; }
      $p = $progs[$id] ?? ['title' => '', 'num' => '', 'agency' => '', 'code' => ''];
      $aw[$k]['name'] ??= $who;
      $aw[$k]['a'][$ak] = [$awid, $p['title'], $p['num'], preg_replace('/\s*\(\d+\)\s*$/', '', $p['agency']), $p['code'], portal_iso_any(portal_st_text($c[2]['h'])), portal_iso_any(portal_st_text($c[3]['h'])),
        portal_amt(portal_st_text($c[4]['h'])), [$fy], $inactive, (int) $id];
      $n++;
    }
  }
  if (!$n) throw new RuntimeException('No awards were found in the State\'s grant catalog, so its award lists may have changed.');
  $log[] = number_format($n) . ' awards to ' . number_format(count($aw)) . " grantees for State fiscal years $cut to " . max($fy0, $cut + 2) . '.';
  // joined to places by name
  [$P, $W] = portal_st_places();
  [$keyOf, $max] = portal_keys_from('stgrants.json', 'SG', 'k');
  $sites = []; $how = ['exact' => 0, 'close' => 0, 'start' => 0]; $why = ['none' => 0, 'several' => 0, 'person' => 0]; $old = 0; $new = 0; $na = 0;
  foreach ($aw as $k => $g) {
    [$ids, $hw] = portal_st_match($g['name'], false, $P, $W);
    if (!$ids) { $why[$hw]++; continue; }
    if (isset($keyOf[$k])) { $key = $keyOf[$k]; $old++; } else { $key = 'SG-' . (++$max); $new++; }
    $a = array_values($g['a']); foreach ($a as &$x) { sort($x[8]); } unset($x);
    usort($a, fn($p, $q) => strcmp($q[5], $p[5]) ?: $q[7] <=> $p[7]);
    $sites[] = ['key' => $key, 'k' => $k, 'match' => $ids, 'how' => $hw, 'name' => $g['name'], 'aw' => $a]; $how[$hw]++; $na += count($a);
  }
  portal_stage_file('stgrants', 'stgrants.json', ['source' => 'State of Illinois, Governor\'s Office of Management and Budget: Catalog of State Financial Assistance (GATA) award lists', 'updated' => date('n/j/Y'), 'fys' => [$cut, max($fy0, $cut + 2)], 'sites' => $sites]);
  return ['lines' => [number_format($n) . ' State awards to ' . number_format(count($aw)) . " grantees, State fiscal years $cut on, from " . number_format(count($progs)) . ' programs',
    number_format(count($sites)) . " grantees joined to a place on the map ($old already on the map, $new new), with " . number_format($na) . ' awards: ' . $how['exact'] . ' with the same name, ' . $how['close'] . ' the same but for one letter in a word',
    'Not joined: ' . number_format($why['none']) . ' with no place of that name on the map (most are outside Chicago), ' . number_format($why['several']) . ' whose name fits two or more places, ' . number_format($why['person']) . ' named for a person']];
}

/* ---------------- State contracts (Comptroller) ---------------- */
function portal_build_stcontracts(&$log) {
  @set_time_limit(5400);
  $form = portal_st_get(ST_IOC_CONTRACTS, null, 'The Illinois Comptroller\'s site');
  $opts = function ($name) use ($form) {
    if (!preg_match('#<select[^>]*name="' . $name . '"[^>]*>(.*?)</select>#si', $form, $m)) return [];
    preg_match_all('#<option[^>]*value="([^"]*)"[^>]*>(.*?)</option>#si', $m[1], $om, PREG_SET_ORDER);
    $o = []; foreach ($om as $x) if ($x[1] !== '0' && trim($x[1]) !== '') $o[$x[1]] = portal_st_text($x[2]); return $o;
  };
  $agencies = $opts('contractAgency'); $fys = array_keys(array_filter($opts('contractFY'), fn($t, $v) => preg_match('/^\d{4}$/', (string) $v), ARRAY_FILTER_USE_BOTH));
  if (count($agencies) < 20 || !$fys) throw new RuntimeException('The Comptroller\'s State Contracts page no longer lists its agencies and fiscal years as before, so its layout has changed.');
  rsort($fys); $fys = array_slice($fys, 0, 3);
  $reqs = [];
  foreach ($fys as $fy) foreach (array_keys($agencies) as $ag) $reqs["$fy|$ag"] = [ST_IOC_CONTRACTS, ['FindVendor' => '', 'contractFY' => $fy, 'contractAgency' => $ag, 'contractAward' => '0', 'contractType' => '0', 'contractClass' => '0', 'submitted' => 'Search']];
  $abs = fn($u) => $u === '' ? '' : (preg_match('#^https?://#', $u) ? $u : ST_IOC_BASE . '/' . ltrim($u, '/'));
  // each agency's list as it comes (the largest are over 10 MB), read row by row; a vendor is matched to the map the first
  // time it comes up, and only the contracts of vendors joined to a place are kept
  [$P, $W] = portal_st_places();
  $by = []; $mt = []; $n = 0;
  portal_st_many($reqs, 4, $failA, 'agency contract lists', function ($key, $h) use (&$by, &$mt, &$n, $abs, $P, $W) {
    [$fy] = explode('|', $key);
    $a = stripos($h, '<tbody'); if ($a === false) return;
    $b = stripos($h, '</tbody>', $a); $h = substr($h, $a, ($b === false ? strlen($h) : $b) - $a);
    foreach (portal_st_rows($h) as $c) {
      if (count($c) < 6) continue;
      $vendor = portal_st_text($c[0]['h']); if ($vendor === '') continue;
      $k = strtoupper($vendor); $n++;
      $mt[$k] ??= portal_st_match($vendor, portal_st_cut($vendor), $P, $W);
      if (!$mt[$k][0]) continue;
      $det = preg_match('#href="([^"]*contract-details[^"]*)"#i', $c[5]['h'], $dm) ? html_entity_decode($dm[1]) : '';
      parse_str((string) parse_url($det, PHP_URL_QUERY), $q);
      $num = trim((string) ($q['ID'] ?? '')) ?: portal_st_text($c[2]['h']);
      if ($num === '') continue;
      $ctd = preg_match('#href="([^"]+)"#i', $c[4]['h'], $xm) && !str_starts_with($xm[1], 'mailto:') ? $abs(html_entity_decode($xm[1])) : '';
      $ck = $num . '|' . ($q['ID3'] ?? '') . '|' . $fy;
      $by[$k]['name'] ??= $vendor;
      $by[$k]['c'][$ck] = [$num, portal_st_text($c[1]['h']), (string) ($q['ID3'] ?? ''), (int) $fy, portal_amt(portal_st_text($c[3]['h'])), '', '', '', '', '', null, null, $abs($det), $ctd];
    }
  });
  if ($failA) $log[] = "$failA agency contract lists could not be read after two tries; their contracts are missing from this update.";
  if (!$n) throw new RuntimeException('No contracts were found on the Comptroller\'s State Contracts page, so its layout may have changed.');
  $log[] = number_format($n) . ' contracts with ' . number_format(count($mt)) . ' vendors, fiscal years ' . min($fys) . ' to ' . max($fys) . ', from ' . count($agencies) . ' agencies.';
  // the vendors joined to places; then the details of their contracts
  [$keyOf, $max] = portal_keys_from('stcontracts.json', 'SK', 'k');
  $joined = []; $how = ['exact' => 0, 'close' => 0, 'start' => 0]; $why = ['none' => 0, 'several' => 0, 'person' => 0];
  foreach ($mt as $k => [$ids, $hw]) { if ($ids && isset($by[$k])) { $joined[$k] = [$ids, $hw]; $how[$hw]++; } elseif (!$ids) $why[$hw]++; }
  $look = []; foreach (array_keys($joined) as $k) foreach ($by[$k]['c'] as $c) $look[$c[0]] = [ST_IOC_BASE . '/ioc/remoteData?' . http_build_query(['contract_number' => $c[0], 'component' => 'Queries/Autosuggest', 'method' => 'GetContractLookUp']), null];
  $det = portal_st_many($look, 4, $failB, 'contract details');
  if ($failB) $log[] = "$failB contracts' details could not be read; they are shown without their type and dates.";
  $sites = []; $old = 0; $new = 0; $nc = 0;
  foreach ($joined as $k => [$ids, $hw]) {
    $ct = [];
    foreach ($by[$k]['c'] as $c) {
      $rows = json_decode((string) ($det[$c[0]] ?? ''), true);
      if (is_array($rows) && $rows) {
        $d = $rows[0]; foreach ($rows as $r) if ((string) ($r['Agency'] ?? '') === $c[2]) { $d = $r; break; }
        $c[5] = portal_ws($d['TYPE_DESCRIPTION'] ?? ''); $c[6] = portal_ws($d['AWARD_DESCRIPTION'] ?? ''); $c[7] = portal_ws($d['CLASS_DESCRIPTION'] ?? '');
        $c[8] = portal_iso_any($d['FROM_DATE'] ?? ''); $c[9] = portal_iso_any($d['TO_DATE'] ?? '');
        $c[10] = isset($d['EXPENDED_AMT']) ? portal_amt($d['EXPENDED_AMT']) : null; $c[11] = isset($d['MAX_CONTRACT_AMT']) ? portal_amt($d['MAX_CONTRACT_AMT']) : null;
      }
      $ct[] = $c;
    }
    usort($ct, fn($p, $q) => $q[3] <=> $p[3] ?: $q[4] <=> $p[4]);
    if (isset($keyOf[$k])) { $key = $keyOf[$k]; $old++; } else { $key = 'SK-' . (++$max); $new++; }
    $sites[] = ['key' => $key, 'k' => $k, 'match' => $ids, 'how' => $hw, 'name' => $by[$k]['name'], 'ct' => $ct]; $nc += count($ct);
  }
  portal_stage_file('stcontracts', 'stcontracts.json', ['source' => 'Illinois Office of the Comptroller: State Contracts', 'updated' => date('n/j/Y'), 'fys' => [min($fys), max($fys)], 'sites' => $sites]);
  return ['lines' => [number_format($n) . ' State contracts with ' . number_format(count($mt)) . ' vendors, fiscal years ' . min($fys) . ' to ' . max($fys),
    number_format(count($sites)) . " vendors joined to a place on the map ($old already on the map, $new new), with " . number_format($nc) . ' contracts: ' . $how['exact'] . ' with the same name, ' . $how['close'] . ' the same but for one letter in a word, ' . $how['start'] . ' whose name, shortened by the Comptroller, begins the place\'s name',
    'Not joined: ' . number_format($why['none']) . ' with no place of that name on the map (most are outside Chicago), ' . number_format($why['several']) . ' whose name fits two or more places, ' . number_format($why['person']) . ' named for a person']];
}
