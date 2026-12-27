<?php
/* Greater Lawndale Healthy Work Map - Cook County contract bids (admin/sources.php, source "county").
 *
 * From Cook County's "Procurement - Bid Tabulations" dataset (datacatalog.cookcountyil.gov/d/32au-zaqn): every bid the
 * County's Office of the Chief Procurement Officer opened, one line per bidder, with the bidder's company name, city and
 * state (no street address) and the amount bid.
 *
 * The map keeps the bidders in Chicago and Cicero, with every bid each one made and, for each of those solicitations,
 * all of the bids opened (so a popup can show the competition):
 *   data/cookcounty.json       the bidders: {k, name, town, n (solicitations), lines (bid lines), latest, max, low, p}, loaded with the map
 *   data/cookcounty_bids.json  the solicitations {key: {n, d, t, p, dep, c, nr, b: [[company, city, state, amount, notes]]}}
 *                              and each bidder's solicitations {k: [key, ...]}, loaded when a popup needs them
 * A bidder joins a business on the map by its name alone (in the browser, see applyCounty in assets/common.js), since the
 * County gives only the city; a name that may be a person's (p) joins nothing.
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }
if (!defined('COUNTY_API_BASE')) define('COUNTY_API_BASE', getenv('GL_COUNTY_API_BASE') ?: 'https://datacatalog.cookcountyil.gov');
const COUNTY_BIDS_ID = '32au-zaqn';
const COUNTY_TOWNS = ['CHICAGO', 'CICERO'];

// the whole dataset (a few thousand lines): the County portal's query API, or its older one if that fails
function county_get($url) {
  if (function_exists('portal_ds_rewrite')) $url = portal_ds_rewrite($url);   // a dataset the team changed on its update card
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 300, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
  $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
  if ($body === false || $code >= 400) throw new RuntimeException("The Cook County data portal did not respond as expected (HTTP $code $err) for $url");
  $v = json_decode($body, true);
  if (!is_array($v)) throw new RuntimeException("The Cook County data portal returned something that is not a list of records for $url");
  return $v;
}
function county_rows(&$log, $id = COUNTY_BIDS_ID, $need = ['contract_number', 'company_name']) {
  $v3 = COUNTY_API_BASE . '/api/v3/views/' . $id . '/query.json';
  try { $rows = county_get($v3); }
  catch (Throwable $e) {
    $log[] = 'The query API did not answer (' . $e->getMessage() . '); trying the older one.';
    $rows = [];
    for ($off = 0; ; $off += 10000) {
      $page = county_get(COUNTY_API_BASE . '/resource/' . $id . '.json?' . http_build_query(['$limit' => 10000, '$offset' => $off, '$order' => ':id']));
      array_push($rows, ...$page);
      if (count($page) < 10000) break;
    }
  }
  if (isset($rows['data']) && is_array($rows['data'])) $rows = $rows['data'];
  // the records' keys are the columns' API names; a column the map reads that no record has means the layout changed
  $seen = []; foreach (array_slice($rows, 0, 200) as $r) foreach ($r as $k => $v) $seen[$k] = 1;
  $miss = array_values(array_filter($need, fn($k) => !isset($seen[$k])));
  if ($rows && $miss) throw new RuntimeException("The Cook County dataset $id no longer has the columns the map reads (" . implode(', ', $miss) . '). The dataset\'s layout may have changed.');
  $log[] = number_format(count($rows)) . " lines downloaded from Cook County's dataset $id.";
  return $rows;
}
// "Chicago" or "Cicero" for a bidder's city as typed (CHICAGOQ, CHIC AGO, CHICGO ...), or '' for anywhere else
function county_town($city, $state) {
  $c = preg_replace('/[^A-Z]/', '', strtoupper((string) $city)); $s = preg_replace('/[^A-Z]/', '', strtoupper((string) $state));
  if ($s !== '' && $s !== 'IL' && $s !== 'ILLINOIS') return '';
  foreach (COUNTY_TOWNS as $t) if ($c === $t || (strlen($c) >= 5 && levenshtein($c, $t) <= 1)) return $t;
  return '';
}
function county_val($r, $k) { $v = $r[$k] ?? ''; return is_array($v) ? '' : portal_ws((string) $v); }

function portal_build_county(&$log) {
  $rows = county_rows($log);
  $sols = []; $bidOf = [];   // solicitation key => solicitation; bidder key => [solicitation key => 1]
  $names = []; $towns = [];
  $through = ''; $local = 0;
  foreach ($rows as $r) {
    $num = county_val($r, 'contract_number'); $d = portal_iso(iso_to_us(county_val($r, 'bid_opening_date')));
    if ($num === '') continue;
    $key = $num . '|' . $d;
    if ($d > $through) $through = $d;
    $nr = $r['no_responses'] ?? false; $nr = $nr === true || in_array(strtolower((string) $nr), ['1', 'true', 'yes'], true);
    $sols[$key] ??= ['n' => $num, 'd' => $d, 't' => county_val($r, 'procurement_type'), 'p' => county_val($r, 'project_name'),
      'dep' => county_val($r, 'department_name'), 'c' => county_val($r, 'procurement_contact'), 'nr' => false, 'b' => []];
    $S = &$sols[$key];
    foreach (['t', 'p', 'dep', 'c'] as $f) if ($S[$f] === '') $S[$f] = county_val($r, ['t' => 'procurement_type', 'p' => 'project_name', 'dep' => 'department_name', 'c' => 'procurement_contact'][$f]);
    $co = county_val($r, 'company_name');
    if ($co === '') { if ($nr) $S['nr'] = true; unset($S); continue; }
    $amt = county_val($r, 'bid_amount'); $amt = $amt === '' ? null : round(portal_amt($amt), 2);
    $city = county_val($r, 'city'); $state = county_val($r, 'state');
    $S['b'][] = [$co, $city, $state, $amt, county_val($r, 'notes')];
    $town = county_town($city, $state);
    if ($town !== '') {
      $k = $town . '|' . (portal_norm($co) ?: strtolower($co));
      $bidOf[$k][$key] = 1; $names[$k][$co] = ($names[$k][$co] ?? 0) + 1; $towns[$k] = $town; $local++;
    }
    unset($S);
  }
  // the bidders here: their name (as most often written), number of bids, latest, largest, and how often theirs was lowest
  $bidders = []; $by = []; $keep = [];
  foreach ($bidOf as $k => $keys) {
    arsort($names[$k]); $name = array_key_first($names[$k]);
    $n = 0; $latest = ''; $max = null; $low = 0; $rh = []; $since = date('Y-m-d', strtotime('-2 years'));
    foreach (array_keys($keys) as $sk) {
      $S = $sols[$sk]; $keep[$sk] = 1;
      $mine = null; $priced = []; $per = [];
      foreach ($S['b'] as $b) { $bk = portal_norm($b[0]) ?: strtolower($b[0]); $per[$bk] = ($per[$bk] ?? 0) + 1; }
      $lines = max($per ?: [0]) > 1;   // bid by group or line item: amounts aren't comparable, so no "lowest"
      foreach ($S['b'] as $b) {
        if ($b[3] !== null && $b[3] > 0) $priced[] = $b[3];
        if (county_town($b[1], $b[2]) === $towns[$k] && (portal_norm($b[0]) ?: strtolower($b[0])) === explode('|', $k, 2)[1]) { $n++; if ($b[3] !== null) { $mine = $mine === null ? $b[3] : min($mine, $b[3]); } }
      }
      if ($S['d'] > $latest) $latest = $S['d'];
      if ($mine !== null && $mine > 0) { $max = max($max ?? 0, $mine); if (!$lines && count($priced) > 1 && $mine <= min($priced)) $low++; }
      if ($S['d'] >= $since) $rh[] = [$S['d'], $mine];   // bids in the past two years: [opening date, its bid] (the map's "Big")
    }
    $lines_n = $n; $n = count($keys);   // n: solicitations bid on (a bid by group or line item is several lines)
    $sk = array_keys($keys); usort($sk, fn($a, $b) => strcmp($sols[$b]['d'], $sols[$a]['d']));
    $by[$k] = $sk;
    usort($rh, fn($a, $b) => strcmp($b[0], $a[0]));
    $bidders[] = ['k' => $k, 'name' => $name, 'town' => $towns[$k], 'n' => $n, 'lines' => $lines_n, 'latest' => $latest, 'max' => $max, 'low' => $low, 'p' => portal_is_person($name) ? 1 : 0, 'rh' => $rh];
  }
  usort($bidders, fn($a, $b) => strcmp($a['k'], $b['k']));
  $out = array_intersect_key($sols, $keep); ksort($out);
  $md = fn($s) => $s ? (int) substr($s, 5, 2) . '/' . (int) substr($s, 8, 2) . '/' . substr($s, 0, 4) : '';
  $first = min(array_map(fn($s) => $s['d'] ?: '9999', $out ?: [['d' => '']]));
  $cur = read_json('cookcounty.json', []); $had = [];
  foreach ($cur['bidders'] ?? [] as $b) $had[$b['k']] = $b['n'];
  $new = 0; $more = 0; foreach ($bidders as $b) { if (!isset($had[$b['k']])) $new++; elseif ($b['n'] > $had[$b['k']]) $more++; }
  $meta = ['updated' => date('n/j/Y'), 'since' => $md($first === '9999' ? '' : $first), 'through' => $md($through), 'source' => COUNTY_BIDS_ID];
  portal_stage_file('county', 'cookcounty.json', $meta + ['bidders' => $bidders]);
  portal_stage_file('county', 'cookcounty_bids.json', $meta + ['sols' => $out, 'by' => $by]);
  $persons = count(array_filter($bidders, fn($b) => $b['p']));
  $chi = count(array_filter($bidders, fn($b) => $b['town'] === 'CHICAGO'));
  return ['lines' => [number_format(count($rows)) . ' bid lines in all, bids opened ' . $md($first === '9999' ? '' : $first) . ' through ' . $md($through),
    number_format($local) . ' bids by ' . number_format(count($bidders)) . ' bidders in Chicago (' . number_format($chi) . ') and Cicero (' . number_format(count($bidders) - $chi) . '), on ' . number_format(count($out)) . ' solicitations (all of their bids kept)',
    "$new bidders new since the last update, $more with new bids",
    "$persons bidders whose names may be a person's (kept in the bid lists, never joined to a business on the map)",
    'Each bidder is joined in the browser to the business on the map with the same name, in the same town; a name shared by more than one business is left unjoined.']];
}

/* ---------------- Cook County awarded contracts (source "county_awards") ----------------
 * From "Procurement - Awarded Contracts & Amendments" (datacatalog.cookcountyil.gov/d/qh8j-6k63): every new contract and
 * amendment the County awarded, with the vendor's name (no address, not even a city), amount, description, department,
 * dates, board approval and a link to the document.
 *   data/cookcounty_award_vendors.json  every vendor: {k, name, nums, n (contracts), lines, total, first, latest, p}
 *   data/cookcounty_awards/N.json       each vendor's awards {awards: {k: [{n, d, a, cat, url, desc, dep, s, e, b, ct}]}}, newest first,
 *                                       in COUNTY_AWARD_SHARDS files by portal_hash(k) (a popup loads only the one it needs)
 * With no address, a vendor is joined to a business only by name (see applyCountyAwards in assets/common.js): when a
 * company of the same name also bid on County contracts from Chicago or Cicero, it goes on the map by itself; otherwise the
 * team sees it as a possible match and says yes or no (admin/private/county_awards.json, through api.php). A team member
 * can also say no to one placed by itself.
 */
const COUNTY_AWARDS_ID = 'qh8j-6k63';
const COUNTY_AWARD_SHARDS = 16;
// the dataset's columns by label (from its own description), so a renamed API field still reads; the usual names otherwise
function county_fields($id, $labels) {
  $map = [];
  try { foreach ((county_get(COUNTY_API_BASE . '/api/views/' . $id . '.json')['columns'] ?? []) as $c) if (!empty($c['fieldName'])) $map[strtoupper(trim($c['name']))] = $c['fieldName']; }
  catch (Throwable $e) { }
  $out = [];
  foreach ($labels as $l) $out[$l] = $map[$l] ?? strtolower(preg_replace('/\W+/', '_', trim(str_replace('&', 'and', $l))));
  return $out;
}
function portal_build_county_awards(&$log) {
  $F = county_fields(COUNTY_AWARDS_ID, ['CONTRACT NUMBER', 'VENDOR NUMBER', 'VENDOR NAME', 'AMOUNT', 'DESCRIPTION', 'SYSTEM RELEASE', 'LEAD DEPARTMENT', 'START DATE', 'END DATE', 'CATEGORY', 'BOARD APPROVAL', 'COMMODITY TYPE']);
  $rows = county_rows($log, COUNTY_AWARDS_ID, [$F['CONTRACT NUMBER'], $F['VENDOR NAME']]);
  $V = []; $A = []; $through = ''; $first = '9999';
  $md = fn($s) => $s ? (int) substr($s, 5, 2) . '/' . (int) substr($s, 8, 2) . '/' . substr($s, 0, 4) : '';
  $iso = fn($v) => portal_iso(iso_to_us(is_array($v) ? '' : (string) $v));
  foreach ($rows as $r) {
    $g = fn($l) => $r[$F[$l]] ?? '';
    $name = portal_ws(is_array($g('VENDOR NAME')) ? '' : $g('VENDOR NAME')); $num = portal_ws(is_array($g('CONTRACT NUMBER')) ? '' : $g('CONTRACT NUMBER'));
    if ($name === '' || $num === '') continue;
    // the category is a link: "New Contract" or "Amendment", and the contract or amendment document
    $c = $g('CATEGORY'); $url = ''; $cat = '';
    if (is_array($c)) { $url = (string) ($c['url'] ?? ''); $cat = (string) ($c['description'] ?? ''); }
    else { $c = (string) $c; if (preg_match('~https?://\S+?(?=\)|$)~', $c, $m)) $url = $m[0]; $cat = trim(preg_replace('~\(?\s*https?://\S+\)?~', '', $c)); }
    if ($cat === '' && $url) $cat = str_contains($url, '/modifications/') ? 'Amendment' : 'New Contract';
    $d = $iso($g('SYSTEM RELEASE'));
    $amt = $g('AMOUNT'); $amt = is_array($amt) || trim((string) $amt) === '' ? null : round(portal_amt($amt), 2);
    $b = $g('BOARD APPROVAL'); $b = $b === true || in_array(strtolower((string) $b), ['1', 'true', 'yes'], true);
    $dep = preg_replace('/^\d+\.\s*/', '', portal_ws((string) (is_array($g('LEAD DEPARTMENT')) ? '' : $g('LEAD DEPARTMENT'))));
    $k = portal_norm($name) ?: strtolower($name);
    $A[$k][] = ['n' => $num, 'd' => $d, 'a' => $amt, 'cat' => $cat, 'url' => preg_match('~^https?://~', $url) ? $url : '', 'desc' => portal_ws((string) (is_array($g('DESCRIPTION')) ? '' : $g('DESCRIPTION'))),
      'dep' => $dep, 's' => $iso($g('START DATE')), 'e' => $iso($g('END DATE')), 'b' => $b, 'ct' => portal_ws((string) (is_array($g('COMMODITY TYPE')) ? '' : $g('COMMODITY TYPE')))];
    $V[$k]['names'][$name] = ($V[$k]['names'][$name] ?? 0) + 1;
    $vn = preg_replace('/\D/', '', (string) (is_array($g('VENDOR NUMBER')) ? '' : $g('VENDOR NUMBER'))); if ($vn !== '') $V[$k]['nums'][$vn] = 1;
    if ($d > $through) $through = $d;
    if ($d && $d < $first) $first = $d;
  }
  $vendors = [];
  foreach ($A as $k => &$list) {
    usort($list, fn($a, $b) => strcmp($b['d'], $a['d']) ?: strcmp($a['n'], $b['n']));
    arsort($V[$k]['names']); $name = array_key_first($V[$k]['names']);
    $ds = array_filter(array_column($list, 'd'));
    $vendors[] = ['k' => $k, 'name' => $name, 'nums' => array_map('strval', array_keys($V[$k]['nums'] ?? [])), 'n' => count(array_unique(array_column($list, 'n'))), 'lines' => count($list),
      'total' => round(array_sum(array_map(fn($x) => $x['a'] ?? 0, $list)), 2), 'first' => $ds ? min($ds) : '', 'latest' => $ds ? max($ds) : '', 'p' => portal_is_person($name) ? 1 : 0,
      // contracts and amendments in the past two years, by date: [date, amount] (the map's "Big")
      'rh' => (function () use ($list) { $since = date('Y-m-d', strtotime('-2 years')); $h = [];
        foreach ($list as $x) if (($x['d'] ?? '') >= $since) $h[$x['d']] = round(($h[$x['d']] ?? 0) + ($x['a'] ?? 0), 2);
        krsort($h); return array_map(fn($d, $a) => [$d, $a], array_keys($h), array_values($h)); })()];
  }
  unset($list);
  usort($vendors, fn($a, $b) => strcmp($a['k'], $b['k'])); ksort($A);
  $meta = ['updated' => date('n/j/Y'), 'since' => $md($first === '9999' ? '' : $first), 'through' => $md($through), 'source' => COUNTY_AWARDS_ID];
  $cur = read_json('cookcounty_award_vendors.json', []); $had = []; foreach ($cur['vendors'] ?? [] as $v) $had[$v['k']] = $v['lines'] ?? 0;
  $new = 0; $more = 0; foreach ($vendors as $v) { if (!isset($had[$v['k']])) $new++; elseif ($v['lines'] > $had[$v['k']]) $more++; }
  portal_stage_file('county_awards', 'cookcounty_award_vendors.json', $meta + ['shards' => COUNTY_AWARD_SHARDS, 'vendors' => $vendors]);
  $sh = array_fill(0, COUNTY_AWARD_SHARDS, []); foreach ($A as $k => $l) $sh[portal_hash((string) $k, COUNTY_AWARD_SHARDS)][$k] = $l;
  foreach ($sh as $i => $part) portal_stage_file('county_awards', "cookcounty_awards/$i.json", ['awards' => $part ?: new stdClass()]);
  $dec = json_decode((string) @file_get_contents(PRIVATE_DIR . 'county_awards.json'), true)['decisions'] ?? [];
  $gone = count(array_filter(array_keys($dec), fn($k) => !isset($A[$k])));
  return ['lines' => [number_format(count($rows)) . ' new contracts and amendments, released ' . $md($first === '9999' ? '' : $first) . ' through ' . $md($through) . ', with ' . number_format(count($vendors)) . ' vendors',
    "$new vendors new since the last update, $more with new awards",
    'The County lists no address for its vendors: a vendor with the same name as one business on the map goes on it by itself when a company of that name also bid from Chicago or Cicero, and is shown to the team to confirm or reject otherwise. ' . count($dec) . ' vendors have been checked so far' . ($gone ? " ($gone of them no longer in the County's data; their decisions are kept)" : '') . '.']];
}
