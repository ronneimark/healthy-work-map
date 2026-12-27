<?php
/* Greater Lawndale Healthy Work Map - Illinois professional licenses (Illinois Department of Financial and Professional
 * Regulation, data.illinois.gov dataset pzzh-kp68: every license holder, with city, ZIP and county but no street address).
 * Kept: licenses with a ZIP code in the map area, current or ended in the past five years.
 *   - Licenses held by a business (pharmacies, funeral homes, salons, collection agencies, real estate and design firms and
 *     the like) are joined to the place in the same ZIP code whose name is like the license's business name or DBA name,
 *     (only the same name, letter for letter, but for capitals, punctuation, a corporate ending, a store number or one letter in a long word; a license
 *     two or more places match equally well, or one in a town outside Chicago, is not joined).
 *     data/idfpr.json: {source, updated, sites: [{key PL-n, k, match, how, name, dba, zip, lic: [[type, description, number,
 *     status, issued, expires, specialty, disciplined, action, discipline reason, discipline start, discipline end, case]]}]}.
 *   - Licenses held by individuals are not mapped one by one, since all the data says of where a person is is a ZIP code:
 *     data/idfpr_zip.json counts them by ZIP code and license type ({zips: {zip: {center: [lat, lon], t: {type: [active,
 *     all, disciplined]}}}}), and data/idfpr_people/<zip>.json holds each ZIP's licensees, with every column the State
 *     publishes, for the team to list by type (data.php?f=idfpr_people, signed-in team members only; the folder is
 *     blocked from download). */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

const PORTAL_IDFPR_ID = 'pzzh-kp68';
function portal_state_base() { return rtrim(getenv('GL_STATE_API_BASE') ?: 'https://data.illinois.gov', '/'); }
// the columns of the people lists, in the State's order (header label => key)
const PORTAL_IDFPR_COLS = ['LICENSE TYPE' => 'type', 'DESCRIPTION' => 'desc', 'LICENSE NUMBER' => 'num', 'LICENSE STATUS' => 'status', 'BUSINESS' => 'business', 'TITLE' => 'title',
  'FIRST NAME' => 'first', 'MIDDLE' => 'middle', 'LAST NAME' => 'last', 'PREFIX' => 'prefix', 'SUFFIX' => 'suffix', 'BUSINESS NAME' => 'bname', 'BUSINESSDBA' => 'dba',
  'ORIGINAL ISSUE DATE' => 'issued', 'EFFECTIVE DATE' => 'effective', 'EXPIRATION DATE' => 'expires', 'CITY' => 'city', 'STATE' => 'state', 'ZIP' => 'zip', 'COUNTY' => 'county',
  'SPECIALTY/QUALIFIER' => 'specialty', 'CONTROLLED SUBSTANCE SCHEDULE' => 'cs', 'DELEGATED CONTROLLED SUBSTANCE SCHEDULE' => 'dcs', 'EVER DISCIPLINED' => 'disc',
  'LASTMODIFIEDDATE' => 'modified', 'CASE NUMBER' => 'case', 'ACTION' => 'action', 'DISCIPLINE START DATE' => 'dstart', 'DISCIPLINE END DATE' => 'dend', 'DISCIPLINE REASON' => 'reason'];

function portal_build_idfpr(&$log) {
  @set_time_limit(3600);
  $meta = http_get_json(portal_state_base() . '/api/views/' . PORTAL_IDFPR_ID . '.json');
  $F = []; foreach ($meta['columns'] ?? [] as $c) if (!empty($c['fieldName']) && $c['fieldName'][0] !== ':') $F[strtoupper(trim(preg_replace('/\s+/', ' ', $c['name'])))] = $c['fieldName'];
  foreach (['LICENSE TYPE', 'LICENSE NUMBER', 'LICENSE STATUS', 'ZIP'] as $need) if (!isset($F[$need])) throw new RuntimeException("The State's professional license dataset no longer has a \"$need\" column, so its layout has changed.");
  $zips = map_area_zips(); if (!$zips) throw new RuntimeException('The map area has no ZIP codes listed (data/map_area.geojson).');
  $where = '(' . implode(' OR ', array_map(fn($z) => "starts_with({$F['ZIP']}, '$z')", $zips)) . ')';
  $cut = date('Y-m-d', strtotime('-5 years'));
  $Z = array_flip($zips); $people = []; $biz = []; $n = 0; $kept = 0;
  for ($off = 0; ; $off += 10000) {
    $q = ['$limit' => 10000, '$offset' => $off, '$order' => ':id', '$where' => $where];
    $page = http_get_json(portal_state_base() . '/resource/' . PORTAL_IDFPR_ID . '.json?' . http_build_query($q));
    foreach ($page as $p) {
      $n++;
      $r = []; foreach (PORTAL_IDFPR_COLS as $label => $k) { $v = isset($F[$label]) ? ($p[$F[$label]] ?? '') : ''; $r[$k] = is_string($v) ? trim($v) : (is_scalar($v) ? (string) $v : ''); }
      $zip = substr(preg_replace('/\D/', '', $r['zip']), 0, 5); if (!isset($Z[$zip])) continue;
      foreach (['issued', 'effective', 'expires', 'modified', 'dstart', 'dend'] as $d) $r[$d] = portal_iso_any($r[$d]);
      $active = stripos($r['status'], 'active') === 0;
      if (!$active && $r['expires'] !== '' && $r['expires'] < $cut && $r['dstart'] < $cut) continue;   // (ended over five years ago)
      $kept++;
      $isBiz = strtoupper(substr($r['business'], 0, 1)) === 'Y' || ($r['bname'] !== '' && $r['first'] === '' && $r['last'] === '');
      $lic = [$r['type'], $r['desc'], $r['num'], $r['status'], $r['issued'], $r['expires'], $r['specialty'], strtoupper(substr($r['disc'], 0, 1)) === 'Y' ? 1 : 0, $r['action'], $r['reason'], $r['dstart'], $r['dend'], $r['case']];
      if ($isBiz) { $nm = portal_ws($r['bname'] ?: trim($r['first'] . ' ' . $r['last']), 200); $k = $zip . '|' . strtoupper($nm); $biz[$k] ??= ['name' => $nm, 'dba' => portal_ws($r['dba'], 200), 'zip' => $zip, 'city' => strtoupper($r['city']), 'lic' => []]; $biz[$k]['lic'][] = $lic; }
      else $people[$zip][] = $r;
    }
    $got = count($page); unset($page);
    portal_progress(number_format($n) . ' licenses read');
    if ($got < 10000) break;
  }
  $log[] = number_format($n) . " licenses downloaded from the State's dataset " . PORTAL_IDFPR_ID . ", $kept kept (current, or ended in the past five years).";
  if (!$kept) throw new RuntimeException('The State sent no licenses for the map area\'s ZIP codes.');

  // business licenses: the places in the license's ZIP code, by name
  $byZip = [];
  foreach (map_records(false, true) as $id => $x) { $z = substr(preg_replace('/\D/', '', (string) ($x['zip'] ?? '')), 0, 5); if (isset($Z[$z])) $byZip[$z][$id] = [$x['name'] ?? '', $x['legal'] ?? '']; }
  [$keyOf, $max] = portal_keys_from('idfpr.json', 'PL', 'k');
  $sites = []; $how = ['exact' => 0, 'close' => 0]; $un = 0; $amb = 0; $away = 0; $new = 0; $old = 0;
  // (an index of each ZIP's places by the words of their names, so a license is compared only with places sharing a word)
  $words = fn($x) => array_filter(array_unique(preg_split('/[^A-Z0-9]+/', strtoupper((string) $x))), fn($w) => strlen($w) >= 3);
  $W = []; foreach ($byZip as $z => $pl) foreach ($pl as $id => [$nm, $legal]) foreach ($words($nm . ' ' . $legal) as $w) $W[$z][$w][$id] = 1;
  foreach ($biz as $k => $b) {
    // the map's places are in Chicago: a license whose city is another town (a suburb sharing the ZIP code) is not joined
    if ($b['city'] !== '' && strpos($b['city'], 'CHICAGO') === false) { $away++; continue; }
    $all = $byZip[$b['zip']] ?? [];
    $near = []; foreach ($words($b['name'] . ' ' . $b['dba']) as $w) if (isset($W[$b['zip']][$w])) $near += $W[$b['zip']][$w];
    $ids = [];
    foreach (array_intersect_key($all, $near) as $id => [$nm, $legal]) foreach ([$b['name'], $b['dba']] as $want) if ($want !== '') foreach ([$nm, $legal] as $have) if ($have !== '') { $s = portal_idfpr_same($want, $have); if ($s > ($ids[$id] ?? 0)) $ids[$id] = $s; }
    if (!$ids) { $un++; continue; }
    // only the one place that matches best: when two or more places match equally well, the license is left out
    $top = max($ids); $best = array_keys(array_filter($ids, fn($x) => $x === $top));
    if (count($best) > 1) { $amb++; continue; }
    $hw = $top >= 1 ? 'exact' : 'close';
    if (isset($keyOf[$k])) { $key = $keyOf[$k]; $old++; } else { $key = 'PL-' . (++$max); $new++; }
    usort($b['lic'], fn($p, $q) => strcmp($q[4] ?? '', $p[4] ?? ''));
    unset($b['city']);
    $sites[] = ['key' => $key, 'k' => $k, 'match' => $best, 'how' => $hw] + $b; $how[$hw]++;
  }

  // individuals: counts by ZIP code and type, and each ZIP's list (team only)
  $centers = [];
  foreach (read_json('boundaries.geojson', [])['features'] ?? [] as $f) {
    if (($f['properties']['layer'] ?? '') !== 'zip' || !isset($Z[$f['properties']['id'] ?? ''])) continue;
    $pts = []; array_walk_recursive($f['geometry']['coordinates'], function ($v) use (&$pts) { $pts[] = $v; });
    $xs = []; $ys = []; for ($i = 0; $i + 1 < count($pts); $i += 2) { $xs[] = $pts[$i]; $ys[] = $pts[$i + 1]; }
    if ($xs) $centers[$f['properties']['id']] = [round((min($ys) + max($ys)) / 2, 5), round((min($xs) + max($xs)) / 2, 5)];
  }
  $counts = []; $dir = portal_dir('idfpr') . 'files/idfpr_people/';
  if (!is_dir($dir)) mkdir($dir, 0755, true);
  file_put_contents($dir . '.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
  $cols = array_values(PORTAL_IDFPR_COLS); $labels = array_keys(PORTAL_IDFPR_COLS); $np = 0;
  foreach ($people as $zip => $rows) {
    $t = [];
    foreach ($rows as $r) { $ty = $r['type'] ?: 'Other'; $t[$ty] ??= [0, 0, 0]; $t[$ty][1]++; if (stripos($r['status'], 'active') === 0) $t[$ty][0]++; if (strtoupper(substr($r['disc'], 0, 1)) === 'Y') $t[$ty][2]++; }
    ksort($t); $counts[$zip] = ['center' => $centers[$zip] ?? null, 't' => $t];
    usort($rows, fn($a, $b) => strcmp($a['type'] . $a['last'] . $a['first'], $b['type'] . $b['last'] . $b['first']));
    file_put_contents($dir . $zip . '.json', json_encode(['zip' => $zip, 'labels' => $labels, 'rows' => array_map(fn($r) => array_map(fn($k) => $r[$k], $cols), $rows)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $np += count($rows);
  }
  ksort($counts);
  portal_stage_file('idfpr', 'idfpr.json', ['source' => 'Illinois Department of Financial and Professional Regulation: professional licenses (data.illinois.gov)', 'updated' => date('n/j/Y'), 'sites' => $sites]);
  portal_stage_file('idfpr', 'idfpr_zip.json', ['source' => 'Illinois Department of Financial and Professional Regulation: professional licenses (data.illinois.gov)', 'updated' => date('n/j/Y'), 'zips' => $counts]);
  return ['lines' => [number_format($kept) . ' licenses in the map area\'s ' . count($zips) . ' ZIP codes (current, or ended in the past five years): ' . number_format(array_sum(array_map(fn($b) => count($b['lic']), $biz))) . ' held by ' . number_format(count($biz)) . ' businesses, ' . number_format($np) . ' by individuals',
    number_format(count($sites)) . " businesses joined to a place in the same ZIP code ($old already on the map, $new new): " . $how['exact'] . ' with the same name (letter for letter, but for capitals, punctuation or a corporate ending such as Inc. or LLC), ' . $how['close'] . ' the same but for one letter in a word; not joined: ' . number_format($un) . ' with no place of that name, ' . number_format($amb) . ' that two or more places match equally well, ' . number_format($away) . ' in a town outside Chicago',
    'Individual licensees counted by ZIP code and license type for ' . count($counts) . ' ZIP codes, with each ZIP\'s list for the team']];
}

// whether a license's business name is a place's name: 1 the same name, letter for letter and word for word in the same order,
// but for case, punctuation and spaces, "&"/"and", and a corporate ending such as Inc., LLC, Co.; 0.95 the same but for one
// letter in one word of six letters or more (Walgreen and Walgreens); 0 otherwise. A store number
// on both that differs (#3214 and #0517) is never a match.
function portal_idfpr_same($a, $b) {
  static $END = null;
  $END ??= array_flip(['INC', 'INCORPORATED', 'LLC', 'L', 'C', 'LTD', 'LIMITED', 'CORP', 'CORPORATION', 'CO', 'COMPANY', 'THE', 'DBA', 'PC', 'PLLC', 'LP', 'LLP', 'SC', 'PA', 'NFP', 'OF']);
  $nums = function ($x) { preg_match_all('/\d+/', $x, $m); return array_map(fn($n) => ltrim($n, '0'), $m[0]); };
  $toks = function ($x) use ($END) {
    $x = strtoupper(str_replace('&', ' AND ', (string) $x));
    $x = preg_replace('/\b(D\/?B\/?A|A\/?K\/?A)\b.*$/', '', $x);   // ("XYZ Inc DBA ABC": the legal name only)
    $x = preg_replace("/['\x{2019}]/u", '', $x);                         // (McDonald's and McDonalds)
    return array_values(array_filter(preg_split('/[^A-Z0-9]+/', $x), fn($w) => $w !== '' && !isset($END[$w]) && !ctype_digit($w)));
  };
  $na = $nums($a); $nb = $nums($b);
  if ($na && $nb && !array_intersect($na, $nb)) return 0;
  $ta = $toks($a); $tb = $toks($b);
  if (!$ta || !$tb) return 0;
  if (implode('', $ta) === implode('', $tb)) return 1;   // (also Lawn Care and Lawncare)
  // the same words in the same order, but for one letter in a word of six letters or more (Walgreen and Walgreens)
  if (count($ta) !== count($tb)) return 0;
  $off = 0;
  foreach ($ta as $i => $x) { $y = $tb[$i]; if ($x === $y) continue; if (min(strlen($x), strlen($y)) < 6 || levenshtein($x, $y) > 1 || ++$off > 1) return 0; }
  return 0.95;
}
