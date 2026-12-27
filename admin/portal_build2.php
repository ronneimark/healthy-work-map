<?php
/* City contracts, food inspections and environmental records (see admin/portal.php and portal_build.php). */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

/* ============ Placing an address on the map (contract vendors' addresses have no map location) ============ */
// known points: every establishment and public record on the map with a location; then along the street between known
// house numbers; then the city's street grid with any point on the same street
function portal_geocoder() {
  static $G = null;
  if ($G) return $G;
  $exact = []; $street = [];
  $add = function ($a, $la, $lo) use (&$exact, &$street) {
    if (!is_numeric($la) || !is_numeric($lo) || !(float) $la) return;
    $p = portal_parse($a); if (!$p) return;
    [$n, $d, $k] = $p; $exact["$n|$d|$k"] ??= [(float) $la, (float) $lo]; $street[($d ?? '') . "|$k"][] = [$n, (float) $la, (float) $lo];
  };
  // addresses placed by the City in its own data (environmental records, licenses, food inspections), saved by the map team
  foreach (json_decode((string) @file_get_contents(PRIVATE_DIR . 'portal_points.json'), true) ?: [] as $k => [$la, $lo]) {
    [$n, $d, $nm] = explode('|', $k, 3); $d = $d === 'None' ? null : $d;
    $exact["$n|$d|$nm"] = [$la, $lo]; $street[($d ?? '') . "|$nm"][] = [(int) $n, $la, $lo];
  }
  foreach (read_json('businesses.json', []) as $r) $add($r['ADDRESS'] ?? '', $r['LATITUDE'] ?? '', $r['LONGITUDE'] ?? '');
  foreach (['contracts.json' => 'vendors', 'osha.json' => 'sites', 'ita.json' => 'sites', 'whd.json' => 'sites', 'cdg.json' => 'grants', 'sbif.json' => 'grants', 'tif.json' => 'projects',
    'nof.json' => 'projects', 'tifworks.json' => 'projects', 'food.json' => 'establishments'] as $f => $k)
    foreach ((read_json($f, [])[$k] ?? []) as $r) $add($r['address'] ?? '', $r['lat'] ?? '', $r['lon'] ?? '');
  foreach ((read_json('env.json', [])['new'] ?? []) as $r) $add($r['address'] ?? '', $r['lat'] ?? '', $r['lon'] ?? '');
  foreach ($street as &$s) usort($s, fn($a, $b) => $a[0] <=> $b[0]);
  unset($s);
  $byname = [];
  foreach ($exact as $k => $ll) { [, $d, $nm] = explode('|', $k, 3); $byname[(in_array($d, ['E', 'W'], true) ? 'EW' : 'NS') . "|$nm"][] = $ll; }
  $grid = json_decode((string) @file_get_contents(PRIVATE_DIR . 'portal_grid.json'), true) ?: [];
  return $G = compact('exact', 'street', 'byname', 'grid');
}
function portal_median($a) { sort($a); $n = count($a); return $n ? ($n % 2 ? $a[intdiv($n, 2)] : ($a[$n / 2 - 1] + $a[$n / 2]) / 2) : null; }
function portal_geocode($addr) {
  $G = portal_geocoder(); $p = portal_parse($addr);
  if (!$p) return null;
  [$n, $d, $k] = $p;
  if (isset($G['exact']["$n|$d|$k"])) return $G['exact']["$n|$d|$k"];
  $P = $G['street'][($d ?? '') . "|$k"] ?? [];
  if (count($P) >= 2 && end($P)[0] - $P[0][0] >= 100) {   // between the nearest known numbers on the street
    $lo = null; $hi = null;
    foreach ($P as $x) { if ($x[0] <= $n) $lo = $x; if ($x[0] >= $n && $hi === null) $hi = $x; }
    $a = $lo ?? $P[0]; $b = $hi ?? end($P);
    if ($a[0] === $b[0]) { $c = array_values(array_filter($P, fn($x) => $x[0] !== $a[0])); usort($c, fn($x, $y) => abs($x[0] - $n) <=> abs($y[0] - $n)); $b = $c[0]; }
    $f = ($n - $a[0]) / ($b[0] - $a[0]);
    if (abs($n - $a[0]) <= 1600 || abs($n - $b[0]) <= 1600) return [$a[1] + $f * ($b[1] - $a[1]), $a[2] + $f * ($b[2] - $a[2])];
  }
  $g = $G['grid']; if (!$g || !$d) return null;
  [$bx0, $bx1] = $g['bx']; [$by0, $by1] = $g['by'];
  foreach (array_unique(array_filter([$k, str_contains($k, ' ') ? explode(' ', $k)[0] : null])) as $kk) {
    $ew = in_array($d, ['E', 'W'], true);
    if ($ew && $d === 'W' && preg_match('/^\d+$/', $kk)) return [$by0 * ((int) $kk * 100) + $by1, $bx0 * $n + $bx1];
    if ($ew && $d === 'W' && isset($g['named'][$kk])) return [$by0 * $g['named'][$kk] + $by1, $bx0 * $n + $bx1];
    if ($d === 'S' && isset($g['nsx'][$kk])) return [$by0 * $n + $by1, $g['nsx'][$kk]];
    $P = $G['byname'][($ew ? 'EW' : 'NS') . "|$kk"] ?? null;
    if ($P) return $ew ? [portal_median(array_column($P, 0)), $bx0 * $n * ($d === 'W' ? 1 : -1) + $bx1] : [$by0 * $n * ($d === 'S' ? 1 : -1) + $by1, portal_median(array_column($P, 1))];
  }
  return null;
}

/* ============ City contracts ============ */
function portal_build_contracts(&$log) {
  $cname = fn($n) => trim(preg_replace('/\s+/', ' ', preg_replace('/\s+0\d$/', '', trim(explode('|', str_replace("\u{FFFD}", '', (string) $n))[0]))), ' ,');
  // the contracts approved since 1/1/2007 at the map area's ZIP codes, placed on the map, in the 23 community areas
  $loc = []; $geo = []; $st = ['rows' => 0, 'unplaced' => 0, 'outside' => 0];
  portal_rows('rsxa-ify5', portal_zip_in('ZIP') . " AND {APPROVAL DATE} >= '" . PORTAL_CONTRACTS_SINCE . "T00:00:00'",
    ['VENDOR NAME', 'VENDOR ID', 'ADDRESS 1', 'ZIP', 'APPROVAL DATE', 'AWARD AMOUNT', 'PURCHASE ORDER (CONTRACT) NUMBER'],
    function ($x) use (&$loc, &$geo, &$st) {
      $ap = portal_iso($x['APPROVAL DATE']);
      if ($ap === '' || $ap < PORTAL_CONTRACTS_SINCE || !in_array(substr($x['ZIP'], 0, 5), map_area_zips(), true)) return;
      $a1 = trim($x['ADDRESS 1']); $a2 = trim($x['ADDRESS 2'] ?? '');
      $a = portal_parse($a1) ? $a1 : (portal_parse($a2) ? $a2 : $a1);
      $gk = $a . '|' . substr($x['ZIP'], 0, 5);
      if (!array_key_exists($gk, $geo)) { $ll = portal_geocode($a); $geo[$gk] = $ll ? [$ll, portal_ca($ll[0], $ll[1], true)] : null; }
      if (!$geo[$gk]) { $st['unplaced']++; return; }
      if (!$geo[$gk][1]) { $st['outside']++; return; }
      $p = portal_parse($a);
      $x['_addr'] = $a; $x['_ap'] = $ap; $x['_amt'] = portal_amt($x['AWARD AMOUNT']);
      $loc[$p[0] . '|' . ($p[1] ?? 'None') . '|' . $p[2]][] = $x + ['_g' => $geo[$gk]];
      $st['rows']++;
    }, $log);
  $old = read_json('contracts.json', []);
  $OLD = []; $oldAt = [];
  foreach ($old['vendors'] ?? [] as $v) { $OLD[$v['key']] = $v; $k = portal_addr_key($v['address']); if ($k) $oldAt[$k][] = $v; }
  $out = []; $recs = []; $used = []; $stats = ['kept' => 0, 'new' => 0, 'new_join' => 0, 'person' => 0];
  ksort($loc);
  foreach ($loc as $key => $xs) {
    // vendors at the address: the same vendor ID, or a similar name
    $cl = [];
    foreach ($xs as $x) {
      $n = $cname($x['VENDOR NAME']); $hit = false;
      foreach ($cl as &$c) {
        if (isset($c['ids'][$x['VENDOR ID']]) || max(array_map(fn($m) => portal_sim($n, $m), array_keys($c['names']))) >= 0.6) { $c['names'][$n] = ($c['names'][$n] ?? 0) + 1; $c['rows'][] = $x; $c['ids'][$x['VENDOR ID']] = 1; $hit = true; break; }
      }
      unset($c);
      if (!$hit) $cl[] = ['names' => [$n => 1], 'rows' => [$x], 'ids' => [$x['VENDOR ID'] => 1]];
    }
    // housing partnerships using a host organization's address join the host
    if (count($cl) > 1) {
      usort($cl, fn($a, $b) => count($b['rows']) <=> count($a['rows']));
      foreach (array_keys($cl) as $i) if ($i > 0 && !array_filter(array_keys($cl[$i]['names']), fn($m) => !preg_match(portal_re('HOUSING'), $m))) {
        foreach ($cl[$i]['names'] as $m => $c) $cl[0]['names'][$m] = ($cl[0]['names'][$m] ?? 0) + $c;
        $cl[0]['rows'] = array_merge($cl[0]['rows'], $cl[$i]['rows']); $cl[0]['ids'] += $cl[$i]['ids']; unset($cl[$i]);
      }
    }
    foreach ($cl as $c) {
      arsort($c['names']); $names = array_map('strval', array_keys($c['names']));
      $vids = array_map(fn($i) => preg_replace('/\W/', '', $i), array_keys($c['ids'])); sort($vids);
      // the key it had before (and with it, what the map team decided about it)
      $k = null;
      foreach ($vids as $v) if (isset($OLD["CC-$v"]) && !isset($used["CC-$v"])) { $k = "CC-$v"; break; }
      if (!$k) foreach ($oldAt[$key] ?? [] as $v) if (!isset($used[$v['key']]) && max(array_map(fn($a) => max(array_map(fn($b) => portal_sim($a, $b), $v['vendors'] ?: [$v['name']])), $names)) >= 0.6) { $k = $v['key']; break; }
      $was = $k ? $OLD[$k] : null;
      // contracts with people are left out: in Greater Lawndale, as in the first import, a name with no business or organization
      // word in it; elsewhere, a name that reads as a person's
      $gl = in_array($c['rows'][0]['_g'][1][0], COMMUNITY_AREAS, true);
      $person = fn($m) => preg_match(portal_re('INDIV_FORCE'), $m) || ($gl ? !preg_match(portal_re('GLBIZ'), $m) : (portal_is_person($m) || portal_is_person_loose($m)));
      if (!$was && count(array_filter($names, $person)) === count($names)) { $stats['person'] += count($c['rows']); continue; }
      if (!$k) { $k = 'CC-' . $vids[0]; while (isset($used[$k]) || isset($OLD[$k])) $k .= 'x'; }
      $used[$k] = 1;
      // contracts: one entry per contract number, its revisions added up
      $K = [];
      // (the City lists some revisions twice, once under each of a vendor's IDs: each revision is counted once)
      $seen = [];
      foreach ($c['rows'] as $x) {
        $sk = $x['PURCHASE ORDER (CONTRACT) NUMBER'] . '|' . trim((string) ($x['REVISION NUMBER'] ?? '')) . '|' . $x['_ap'] . '|' . round($x['_amt'], 2);
        if (isset($seen[$sk])) continue;
        $seen[$sk] = 1; $K[$x['PURCHASE ORDER (CONTRACT) NUMBER']][] = $x;
      }
      $cons = [];
      foreach ($K as $num => $cx) {
        usort($cx, fn($a, $b) => [$a['_ap'], (int) preg_replace('/\D/', '', $a['REVISION NUMBER'] ?? '')] <=> [$b['_ap'], (int) preg_replace('/\D/', '', $b['REVISION NUMBER'] ?? '')]);
        $last = end($cx);
        $starts = array_filter(array_map(fn($x) => portal_iso($x['START DATE'] ?? ''), $cx)); $ends = array_filter(array_map(fn($x) => portal_iso($x['END DATE'] ?? ''), $cx));
        $pdf = array_values(array_filter(array_map(fn($x) => $x['CONTRACT PDF'] ?? '', $cx), fn($u) => str_starts_with($u, 'http')));
        $tc = fn($s) => preg_replace_callback('/\b([A-Z])([A-Z\']+)\b/', fn($m) => $m[1] . strtolower($m[2]), ucwords(strtolower(trim($s))));
        $isoMd = fn($s) => $s ? (int) substr($s, 5, 2) . '/' . (int) substr($s, 8, 2) . '/' . substr($s, 0, 4) : '';
        $desc = trim(portal_ws($last['PURCHASE ORDER DESCRIPTION'] ?? ''), ' :');
        // the specification (bid or solicitation) number: the latest one given (all 9s is the City's "none")
        $specs = array_values(array_filter(array_map(fn($x) => portal_ws($x['SPECIFICATION NUMBER'] ?? ''), $cx), fn($s) => $s !== '' && !preg_match('/^9+$/', $s)));
        // each revision: [approval date, amount, revision number, and its own description when it isn't the contract's]
        $hist = array_map(function ($x) use ($desc) {
          $h = [$x['_ap'], round($x['_amt'], 2), trim((string) ($x['REVISION NUMBER'] ?? ''))];
          $d = trim(portal_ws($x['PURCHASE ORDER DESCRIPTION'] ?? ''), ' :');
          if ($d !== '' && $d !== $desc) $h[] = $d;
          return $h;
        }, $cx);
        $cons[] =['num' => (string) $num, 'desc' => $desc,'dept' => $tc($last['DEPARTMENT'] ?? ''), 'type' => ucwords(strtolower($last['CONTRACT TYPE'] ?? '')),
          'how' => ucwords(strtolower($last['PROCUREMENT TYPE'] ?? '')), 'start' => $starts ? $isoMd(min($starts)) : '', 'end' => $ends ? $isoMd(max($ends)) : '', 'approved' => $isoMd($cx[0]['_ap']), 'last' => $isoMd($last['_ap']),
          'total' => round(array_sum(array_column($cx, '_amt')), 2), 'revs' => count($cx), 'pdf' => $pdf ? end($pdf) : '', 'vendor' => $cname($last['VENDOR NAME']),
          'hist' => $hist, 'spec' => $specs ? end($specs) : '', 'vid' => preg_replace('/\W/', '', (string) ($last['VENDOR ID'] ?? '')),
          '_k' => $ends ? max($ends) : $last['_ap']];
      }
      usort($cons, fn($a, $b) => strcmp($b['_k'], $a['_k']));
      foreach ($cons as &$x) unset($x['_k']);
      unset($x);
      $g = $c['rows'][0]['_g'];
      if ($was) {   // kept as the map team left it: its match, name, place and industry; the contracts are the City's now
        $v = $was; $v['vendors'] = array_values(array_unique(array_merge($was['vendors'] ?? [], $names))); $stats['kept']++;
      } else {
        $addrs = array_count_values(array_column($c['rows'], '_addr')); arsort($addrs);
        $pool = array_values(array_filter($names, fn($m) => !preg_match(portal_re('HOUSING'), $m))) ?: $names;
        $top = trim(preg_split('/\s+D\/?B\/?A\s+/i', $pool[0])[count(preg_split('/\s+D\/?B\/?A\s+/i', $pool[0])) - 1]);
        $org = (bool) array_filter($names, fn($m) => preg_match(portal_re('ORG'), $m) || preg_match(portal_re('GLBIZ'), $m));
        $v = ['key' => $k, 'match' => '', 'w' => true, 'vendors' => $names, 'name' => $top, 'address' => strtoupper(portal_ws(preg_replace('/\b(FL|FLOOR|STE|SUITE|UNIT|RM|ROOM|APT|BSMT|BLDG)\b.*$|\bEFT\b.*$|[#,.]/i', ' ', array_key_first($addrs)))),
          'zip' => substr($c['rows'][0]['ZIP'], 0, 5), 'ca' => $g[1][0], 'caName' => $g[1][1], 'hood' => $g[1][1], 'lat' => round($g[0][0], 7), 'lon' => round($g[0][1], 7)];
        if (!$org) { $v['joinOnly'] = true; $stats['new_join']++; }
        else { $v['naics'] = portal_naics(portal_est(implode(' ', $names), true)); $stats['new']++; }
      }
      $recs[portal_hash($k, 32)][$k] = $cons;
      $v['total'] = round(array_sum(array_column($cons, 'total')), 2);
      $firsts = array_filter(array_map(fn($x) => portal_iso($x['approved']), $cons)); $v['first'] = $firsts ? (int) substr(min($firsts), 5, 2) . '/' . (int) substr(min($firsts), 8, 2) . '/' . substr(min($firsts), 0, 4) : '';
      $all = []; foreach ($cons as $x) foreach ($x['hist'] as $h) $all[] = $h;
      $li = max(array_column($all, 0)); $v['last'] = (int) substr($li, 5, 2) . '/' . (int) substr($li, 8, 2) . '/' . substr($li, 0, 4);
      $v['n'] = count($cons); $v['ags'] = array_values(array_unique(array_column($cons, 'dept'))); sort($v['ags']);
      $rh = []; $since = date('Y-m-d', strtotime('-2 years'));
      foreach ($all as [$d, $a]) if ($d >= $since) $rh[$d] = round(($rh[$d] ?? 0) + $a, 2);
      ksort($rh); $v['rh'] = array_map(fn($d, $a) => [$d, $a], array_keys($rh), $rh);
      unset($v['contracts']);
      $out[] = $v;
    }
  }
  $gone = count(array_diff_key($OLD, $used));
  $through = max(array_map(fn($xs) => max(array_column($xs, '_ap')), $loc ?: [[['_ap' => '']]]));
  $d = ['source' => 'City of Chicago, Contracts dataset (contracts and their revisions approved since 1/1/2007), vendors at addresses on the West Side and Southwest Side',
    'updated' => date('n/j/Y'), 'through' => $through ? (int) substr($through, 5, 2) . '/' . (int) substr($through, 8, 2) . '/' . substr($through, 0, 4) : '', 'since' => '1/1/2007', 'records_shards' => 32, 'vendors' => $out];
  portal_stage_file('contracts', 'contracts.json', $d);
  for ($i = 0; $i < 32; $i++) portal_stage_file('contracts', "contract_records/$i.json", ['updated' => $d['updated'], 'vendors' => $recs[$i] ?? new stdClass()]);
  $log[] = "{$st['unplaced']} contract lines had an address that could not be placed on the map; {$st['outside']} were outside the 23 community areas.";
  return ['lines' => [number_format($st['rows']) . ' contract lines in the 23 community areas, approvals through ' . $d['through'], "{$stats['kept']} vendors already on the map (their matches kept)",
    "{$stats['new']} new vendors, each joined to a business at its address with a similar name or shown on its own", "{$stats['new_join']} new vendors whose names may be a person's, shown only on a business of the same name",
    number_format($stats['person']) . ' contract lines with people left out', "$gone vendors on the map before with no contract approved since 1/1/2007 (left out)"]];
}
require __DIR__ . '/portal_build3.php';
