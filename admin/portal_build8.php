<?php
/* Greater Lawndale Healthy Work Map - foreign worker visa filings and prevailing wage determinations (U.S. Department of
 * Labor, Office of Foreign Labor Certification disclosure data): H-1B labor condition applications (LCA: H-1B, H-1B1, E-3)
 * and their additional worksites, H-2B applications for temporary non-farm workers (with a job contractor's clients and
 * the foreign labor recruiters named), PERM applications for permanent labor certification (the first step of an
 * employer-sponsored green card), and the prevailing wage determinations employers request for these jobs.
 * dol.gov turns the server away and the files are 10 to 200 MB, so they are read in the team member's browser
 * (assets/visa_extract.js), which sends only the rows for Chicago; this builds the map's file from them, one federal
 * fiscal year (October to September) at a time. Each year's Chicago filings are kept in private/portal/visa-years/
 * FY<year>.json, and the map's file is built again from every year on the map: each filing is joined to the place at its
 * worksite address whose name is like the employer's (or the client's, for a worker placed at a client), else to the places
 * at the address if there are three or fewer. data/visa.json: {source, updated, years, sites: [{key VF-n, k, match, how,
 * employer, address, y: {FY: [[program, job title, SOC title, filings, certified, workers, wage from, wage to, unit,
 * prevailing wage, its unit, wage level, latest decision date, flags], ...]}}]}; program PW is a prevailing wage
 * determination, its wage the one the Department set. Who the workers are is not in the data; contact people, attorneys,
 * preparers and recruiters' personal names are not read. */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

function portal_visa_dir() { return portal_dir('') . 'visa-years/'; }
function portal_visa_unit($u) {
  $u = strtolower(trim((string) $u));
  return str_starts_with($u, 'y') ? 'year' : (str_starts_with($u, 'h') ? 'hour' : (str_starts_with($u, 'bi') ? '2 weeks' : (str_starts_with($u, 'w') ? 'week' : (str_starts_with($u, 'm') ? 'month' : $u))));
}
// the rows the browser sent (by kind, as header-named text), as compact filing records at Chicago worksites
function portal_visa_records(array $R, &$log) {
  $num = fn($v) => $v === '' || $v === null ? null : (float) preg_replace('/[^0-9.]/', '', (string) $v);
  $chi = fn($r) => strtoupper(trim($r['city'] ?? '')) === 'CHICAGO' && in_array(strtoupper(trim($r['state'] ?? 'IL')), ['IL', 'ILLINOIS', ''], true);
  $yes = fn($v) => strtoupper(substr(trim((string) $v), 0, 1)) === 'Y' ? 1 : 0;
  $rec = function ($p, $r) use ($num, $yes) {
    return array_filter(['p' => $p, 'case' => trim($r['case'] ?? ''), 'status' => portal_ws($r['status'] ?? '', 60), 'received' => portal_xl_date($r['received'] ?? ''),
      'decision' => portal_xl_date($r['decision'] ?? ''), 'visa' => portal_ws($r['visa'] ?? '', 30), 'job' => portal_ws($r['job'] ?? '', 120), 'soc' => portal_ws($r['soc'] ?? '', 120),
      'workers' => (int) $num($r['workers'] ?? 0), 'certified' => isset($r['certified']) && $r['certified'] !== '' ? (int) $num($r['certified']) : null,
      'employer' => portal_ws($r['employer'] ?? '', 200), 'dba' => portal_ws($r['dba'] ?? '', 200), 'client' => portal_ws($r['client'] ?? '', 200), 'address' => strtoupper(portal_ws($r['address'] ?? '', 120)),
      'naics' => trim((string) ($r['naics'] ?? '')), 'from' => $num($r['from'] ?? null), 'to' => $num($r['to'] ?? null), 'unit' => portal_visa_unit($r['unit'] ?? ''), 'pw' => $num($r['pw'] ?? null),
      'pwUnit' => portal_visa_unit($r['pwUnit'] ?? ''), 'level' => portal_ws($r['level'] ?? '', 10), 'hours' => isset($r['hours']) ? $num($r['hours']) : null,
      'payroll' => isset($r['payroll']) && $r['payroll'] !== '' ? (int) $num($r['payroll']) : null, 'type' => portal_ws($r['type'] ?? '', 40),
      'dependent' => $yes($r['dependent'] ?? ''), 'willful' => $yes($r['willful'] ?? '')], fn($v) => $v !== '' && $v !== null && $v !== 0 && $v !== 0.0);
  };
  $out = []; $seen = [];
  $add = function ($r) use (&$out, &$seen) { $k = $r['p'] . '|' . ($r['case'] ?? '') . '|' . ($r['address'] ?? ''); if (isset($seen[$k])) return; $seen[$k] = 1; $out[] = $r; };
  // H-1B: the filing's own worksite, and its additional worksites (with the filing's employer, job and dates)
  $lca = []; foreach ($R['H-1B'] ?? [] as $r) $lca[trim($r['case'] ?? '')] = $r;
  foreach ($R['H-1B'] ?? [] as $r) if ($chi($r)) $add($rec('H-1B', $r));
  foreach ($R['H-1B-ws'] ?? [] as $w) { if (!$chi($w)) continue; $m = $lca[trim($w['case'] ?? '')] ?? null; if (!$m) continue;
    $add($rec('H-1B', array_merge($m, array_filter($w, fn($v) => $v !== '' && $v !== null)))); }
  // H-2B: the worksite, a job contractor's clients, and the recruiters named
  $rcr = []; foreach ($R['H-2B-C'] ?? [] as $c) { $n = portal_ws($c['recruiter'] ?? '', 120); if ($n === '') continue; $rcr[trim($c['case'] ?? '')][] = $n . (!empty($c['rcountry']) ? ' (' . portal_ws($c['rcountry'], 40) . ')' : ''); }
  $h2b = []; foreach ($R['H-2B'] ?? [] as $r) $h2b[trim($r['case'] ?? '')] = $r;
  $withR = function ($x) use ($rcr) { $c = $x['case'] ?? ''; if (!empty($rcr[$c])) $x['recruiters'] = array_values(array_unique($rcr[$c])); return $x; };
  foreach ($R['H-2B'] ?? [] as $r) if ($chi($r)) $add($withR($rec('H-2B', $r)));
  foreach ($R['H-2B-D'] ?? [] as $d) { if (!$chi($d)) continue; $m = $h2b[trim($d['case'] ?? '')] ?? null; if (!$m) continue;
    $x = $rec('H-2B', array_merge($m, ['client' => $d['client'] ?? '', 'address' => $d['address'] ?? '', 'city' => 'CHICAGO'])); $x['type'] = 'Job Contractor'; $add($withR($x)); }
  foreach ($R['PERM'] ?? [] as $r) if ($chi($r)) $add($rec('PERM', $r));
  // prevailing wage determinations: the wage the Department set for the job ('from'), what it requires, and for which program
  foreach ($R['PW'] ?? [] as $r) {
    if (!$chi($r)) continue;
    $x = $rec('PW', $r);
    $req = array_filter([trim($r['education'] ?? '') !== '' && strcasecmp(trim($r['education']), 'None') !== 0 ? portal_ws($r['education'], 40) : '',
      (int) $num($r['experience'] ?? 0) ? (int) $num($r['experience']) . ' months\' experience' : '', (int) $num($r['training'] ?? 0) ? (int) $num($r['training']) . ' months\' training' : '', $yes($r['language'] ?? '') ? 'a foreign language' : '']);
    $x['req'] = $req ? 'requires ' . implode(', ', $req) : '';
    $x['src'] = portal_ws($r['source'] ?? '', 40); $x['cba'] = $yes($r['cba'] ?? '');
    $x['redet'] = portal_xl_date($r['redetermined'] ?? '') ?: portal_xl_date($r['review'] ?? '');
    $x['for'] = portal_ws($r['visa'] ?? '', 20);
    $add(array_filter($x, fn($v) => $v !== '' && $v !== null && $v !== 0));
  }
  return $out;
}

function portal_build_visa(&$log, $arg = null) {
  @set_time_limit(1800);
  // $arg: ['rows', the gzipped JSON the browser sent]
  $file = is_array($arg) ? ($arg[1] ?? '') : '';
  $raw = is_file($file) ? @gzdecode((string) file_get_contents($file)) : false;
  $P0 = $raw !== false ? json_decode($raw, true) : null;
  if (!is_array($P0) || !isset($P0['rows'])) throw new RuntimeException('The rows from the files did not reach the server in one piece. Try again.');
  $fy = (int) ($P0['fy'] ?? 0); if ($fy < 2008 || $fy > (int) date('Y') + 1) throw new RuntimeException('Choose the fiscal year of the files.');
  foreach ($P0['files'] ?? [] as $f) $log[] = portal_ws($f, 300);
  if (!empty($P0['skipped'])) $log[] = 'Not read (not a file this card uses): ' . implode(', ', array_map(fn($x) => portal_ws($x, 120), $P0['skipped']));
  $rows = portal_visa_records($P0['rows'], $log);
  if (!$rows) throw new RuntimeException("The files had no filings with a worksite in Chicago for fiscal year $fy.");
  $dir = portal_visa_dir(); if (!is_dir($dir)) mkdir($dir, 0755, true);
  // a year's earlier files of other kinds stay: each kind sent replaces that kind for the year
  $old = json_decode((string) @file_get_contents($dir . "FY$fy.json"), true) ?: [];
  $sentP = array_values(array_unique(array_column($rows, 'p')));
  $rows = array_merge(array_values(array_filter($old, fn($r) => !in_array($r['p'] ?? '', $sentP, true))), $rows);
  file_put_contents($dir . "FY$fy.json", json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
  // every year on the map (a year taken off the map stays off until it is downloaded again)
  $cur = read_json('visa.json', []);
  $years = array_values(array_unique(array_merge(array_map('intval', $cur['years'] ?? []), [$fy]))); sort($years);
  $P = portal_places_at(); $S = []; $how = ['name' => 0, 'word' => 0, 'addr' => 0]; $left = []; $nIn = 0; $byProg = [];
  [$keyOf, $max] = portal_keys_from('visa.json', 'VF', 'k');
  foreach ($years as $y) {
    $yr = $y === $fy ? $rows : (json_decode((string) @file_get_contents($dir . "FY$y.json"), true) ?: []);
    foreach ($yr as $f) {
      $addr = $f['address'] ?? ''; if ($addr === '') continue;
      $ak = addr_key(portal_contrib_addr(preg_replace('/,?\s+(?:(?:SUITE|STE|UNIT|FL|FLOOR|RM|ROOM|BLDG)\b|#).*$/i', '', $addr)));
      if ($ak === '' || empty($P['at'][$ak])) continue;
      $nIn++;
      $names = array_filter([$f['employer'] ?? '', $f['dba'] ?? '', $f['client'] ?? '']);
      [$ids, $hw] = portal_places_named($ak, $names, false);
      if (!$ids) { $ids = portal_places_word($P['at'][$ak], implode(' ', $names)); if ($ids) $hw = 'word'; }
      if (!$ids && count($P['at'][$ak]) <= 3) { $ids = array_keys($P['at'][$ak]); $hw = 'addr'; }
      if (!$ids) { $left[($f['employer'] ?? '?') . ' (' . $addr . ')'] = 1; continue; }
      $k = $ak . '|' . strtoupper($f['employer'] ?? '');
      if (!isset($S[$k])) { $S[$k] = ['k' => $k, 'match' => $ids, 'how' => $hw, 'employer' => $f['employer'] ?? '', 'address' => $addr, 'g' => []]; $how[$hw]++; }
      // grouped by year, program, job and pay unit
      $g = $y . '|' . $f['p'] . '|' . strtoupper($f['job'] ?? '') . '|' . ($f['unit'] ?? '');
      $e = &$S[$k]['g'][$g];
      if (!$e) $e = ['y' => $y, 'p' => $f['p'], 'job' => $f['job'] ?? '', 'soc' => $f['soc'] ?? '', 'n' => 0, 'cert' => 0, 'w' => 0, 'lo' => null, 'hi' => null, 'unit' => $f['unit'] ?? '', 'pw' => null, 'pwUnit' => $f['pwUnit'] ?? '', 'lv' => [], 'last' => '', 'fl' => []];
      $e['n']++; $st = strtolower($f['status'] ?? ''); if ($f['p'] === 'PW' ? str_contains($st, 'issued') : str_contains($st, 'certif') && !str_contains($st, 'withdrawn') && !str_contains($st, 'denied') && !str_contains($st, 'partial')) $e['cert']++;   // (H-2B: "Determination Issued - Certification")
      $e['w'] += (int) ($f['certified'] ?? $f['workers'] ?? 0);
      foreach ([$f['from'] ?? null, $f['to'] ?? null] as $v) if ($v) { $e['lo'] = $e['lo'] === null ? $v : min($e['lo'], $v); $e['hi'] = $e['hi'] === null ? $v : max($e['hi'], $v); }
      if (!empty($f['pw'])) $e['pw'] = $e['pw'] === null ? $f['pw'] : min($e['pw'], $f['pw']);
      if (!empty($f['level'])) $e['lv'][$f['level']] = 1;
      $d = $f['decision'] ?? $f['received'] ?? ''; if ($d > $e['last']) $e['last'] = $d;
      foreach (['dependent' => 'H-1B dependent', 'willful' => 'willful violator'] as $fk => $lab) if (!empty($f[$fk])) $e['fl'][$lab] = 1;
      if (!empty($f['type']) && stripos($f['type'], 'contractor') !== false) $e['fl']['job contractor'] = 1;
      if (!empty($f['client']) && portal_cert_sim($f['client'], $f['employer'] ?? '') < 0.5) $e['fl']['placed at ' . $f['client']] = 1;
      if (!empty($f['payroll'])) $e['fl']['about ' . number_format($f['payroll']) . ' employees'] = 1;
      foreach ($f['recruiters'] ?? [] as $rc) $e['fl']['recruiter: ' . $rc] = 1;
      if ($f['p'] === 'PW') { if (!empty($f['for'])) $e['fl']['for ' . $f['for']] = 1; if (!empty($f['req'])) $e['fl'][$f['req']] = 1; if (!empty($f['src'])) $e['fl']['wage source: ' . $f['src']] = 1;
        if (!empty($f['cba'])) $e['fl']['set by a union contract'] = 1; if (!empty($f['redet'])) $e['fl']['redetermined or reviewed'] = 1; }
      unset($e);
      $byProg[$f['p']] = ($byProg[$f['p']] ?? 0) + 1;
    }
  }
  $sites = []; $new = 0; $kept = 0;
  foreach ($S as $k => $s) {
    $y = [];
    foreach ($s['g'] as $e) $y[$e['y']][] = [$e['p'], $e['job'], $e['soc'], $e['n'], $e['cert'], $e['w'], $e['lo'], $e['hi'], $e['unit'], $e['pw'], $e['pwUnit'], implode('/', array_keys($e['lv'])), $e['last'], array_keys($e['fl'])];
    krsort($y);
    if (isset($keyOf[$k])) { $key = $keyOf[$k]; $kept++; } else { $key = 'VF-' . (++$max); $new++; }
    $sites[] = ['key' => $key, 'k' => $k, 'match' => $s['match'], 'how' => $s['how'], 'employer' => $s['employer'], 'address' => $s['address'], 'y' => $y];
  }
  portal_stage_file('visa', 'visa.json', ['source' => 'U.S. Department of Labor, Office of Foreign Labor Certification: disclosure data', 'updated' => date('n/j/Y'), 'years' => $years, 'sites' => $sites]);
  $c = []; foreach ($rows as $f) $c[$f['p']] = ($c[$f['p']] ?? 0) + 1;
  return ['lines' => ["Fiscal year $fy (October " . ($fy - 1) . " to September $fy): " . (implode(', ', array_map(fn($p, $n) => number_format($n) . " $p", array_keys($c), $c)) ?: 'no') . ' records with a worksite in Chicago (PW: prevailing wage determinations)',
    'Years on the map after this: ' . implode(', ', array_map(fn($y) => "FY$y", $years)) . '; ' . number_format($nIn) . ' filings at addresses with a place on the map, at ' . number_format(count($sites)) . " employer sites ($kept already on the map, $new new): " . $how['name'] . ' joined by name, ' . $how['word'] . ' by a distinctive word of the name, ' . $how['addr'] . ' to every place at an address with three or fewer',
    $left ? number_format(count($left)) . ' employers left out (no place at the address has their name, and it has more than three places): ' . implode('; ', array_slice(array_keys($left), 0, 10)) . (count($left) > 10 ? '; …' : '') : 'Every filing at an address on the map is joined to a place']];
}
