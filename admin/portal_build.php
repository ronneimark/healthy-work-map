<?php
/* The rebuild of each City data portal source (see admin/portal.php). Each portal_build_<source>(&$log) downloads the
 * source, writes the rebuilt files with portal_stage_file(), and returns a summary: ['lines' => [...]] for the page. */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

const PORTAL_CUT10 = '-10 years';   // grants and projects older than this are kept in the directory, not on the map

/* ============ Business owners ============ */
function portal_build_owners(&$log) {
  $accts = [];
  foreach (read_json('businesses.json', []) as $b) if (($b['ACCOUNT NUMBER'] ?? '') !== '') $accts[(string) $b['ACCOUNT NUMBER']] = 1;
  $ret = read_json('retired.json', []); $ret = $ret['businesses'] ?? $ret['records'] ?? $ret;
  foreach ((array) $ret as $b) if (is_array($b) && ($b['ACCOUNT NUMBER'] ?? '') !== '') $accts[(string) $b['ACCOUNT NUMBER']] = 1;
  $accts = array_keys($accts);
  $tc = function ($s) { $s = strtolower(portal_ws($s)); $s = preg_replace_callback("/(^|[\s\-\/(&.'])([a-z])/", fn($m) => $m[1] . strtoupper($m[2]), $s); return preg_replace("/'S\b/", "'s", $s); };
  $rows = [];
  foreach (array_chunk($accts, 300) as $chunk) {
    $in = implode(',', array_map(fn($a) => "'" . preg_replace('/\D/', '', $a) . "'", $chunk));
    portal_rows('ezma-pppn', "{ACCOUNT NUMBER} in($in)", ['ACCOUNT NUMBER', 'LEGAL NAME', 'OWNER FIRST NAME', 'OWNER LAST NAME', 'TITLE'], function ($r) use (&$rows) { $rows[$r['ACCOUNT NUMBER']][] = $r; }, $quiet);
  }
  $RANKS = ['Sole Proprietor', 'President', 'Principal Officer', 'Chief Executive Officer', 'Ceo', 'Managing Member', 'Manager', 'General Partner', 'Partner', 'Vice President', 'Secretary', 'Treasurer', 'Member', 'Director', 'Shareholder', 'Other'];
  $cur = read_json('owners.json', []); $out = $cur['accounts'] ?? [];
  $changed = 0; $added = 0;
  foreach ($rows as $k => $rs) {
    $seen = [];
    foreach ($rs as $r) {
      if (($r['OWNER FIRST NAME'] ?? '') !== '' || ($r['OWNER LAST NAME'] ?? '') !== '') {
        $mi = trim($r['OWNER MIDDLE INITIAL'] ?? ''); $mi = $mi !== '' && ctype_alpha($mi[0]) ? strtoupper($mi[0]) . '.' : '';
        $n = implode(' ', array_filter([$tc($r['OWNER FIRST NAME']), $mi, $tc($r['OWNER LAST NAME'])]));
        if (trim($r['SUFFIX'] ?? '') !== '') $n .= ' ' . str_replace(['Iii', 'Ii'], ['III', 'II'], ucwords(strtolower(trim($r['SUFFIX']))));
      } else $n = trim($r['LEGAL ENTITY OWNER'] ?? '');
      if ($n === '') continue;
      $t = ($r['TITLE'] ?? '') !== '' ? $tc($r['TITLE']) : '';
      $seen[$n] ??= [];
      if ($t !== '' && !in_array($t, $seen[$n], true)) $seen[$n][] = $t;
    }
    if (!$seen) continue;
    $owners = [];
    foreach ($seen as $n => $ts) $owners[] = [$n, implode(', ', $ts)];
    $rk = function ($o) use ($RANKS) { $m = count($RANKS); foreach (explode(', ', $o[1]) as $t) { $i = array_search($t, $RANKS, true); if ($i !== false) $m = min($m, $i); } return $m; };
    usort($owners, fn($a, $b) => $rk($a) <=> $rk($b));
    $rec = ['legal' => $rs[0]['LEGAL NAME'] ?? '', 'owners' => $owners];
    $same = function ($a, $b) { $f = fn($x) => array_map(function ($o) { $t = explode(', ', $o[1]); sort($t); return $o[0] . "\t" . implode(',', $t); }, $x['owners']); $x = $f($a); $y = $f($b); sort($x); sort($y); return $a['legal'] === $b['legal'] && $x === $y; };
    if (isset($out[$k]) && $same($out[$k], $rec)) continue;   // the same owners: left as they are
    if (!isset($out[$k])) $added++;
    elseif ($out[$k] != $rec) $changed++;
    $out[$k] = $rec;
  }
  portal_stage_file('owners', 'owners.json', ['source' => 'City of Chicago, Business Owners dataset', 'updated' => date('n/j/Y'), 'accounts' => $out ?: new stdClass()]);
  $log[] = count($accts) . ' license accounts on the map looked up; owners found for ' . count($rows) . '.';
  return ['lines' => ["$added accounts with owners not listed before", "$changed accounts whose owners or officers changed", count($out) . ' accounts in all']];
}

/* ============ Grants: Small Business Improvement Fund, TIF Works, Neighborhood Opportunity Fund ============ */
const PORTAL_GRANTS = [
  'sbif' => ['file' => 'sbif.json', 'list' => 'grants', 'prefix' => 'SB-', 'first' => 300001, 'active' => true, 'ids' => ['etqr-sz5x' => ''],
    'source' => 'City of Chicago, Small Business Improvement Fund (SBIF) grants in Greater Lawndale and the West Side and Southwest Side community areas'],
  'tifworks' => ['file' => 'tifworks.json', 'list' => 'projects', 'prefix' => 'TW-', 'first' => 0, 'active' => true, 'ids' => ['v7gx-e2v6' => ''],
    'source' => 'City of Chicago, Financial Incentive Projects: TIF Works'],
  'nof' => ['file' => 'nof.json', 'list' => 'projects', 'prefix' => 'NF-', 'first' => 0, 'active' => false, 'ids' => ['j7ew-b73u' => 'Large', 'rym7-49n8' => 'Small'],
    'source' => 'City of Chicago, Financial Incentive Projects: Neighborhood Opportunity Fund (NOF) Large and Small'],
];
function portal_grant_project($src, $x, $fund) {
  $name = portal_ws($x['PROJECT NAME'] ?? '');
  if ($src === 'sbif') {   // "Owner Name - Business" and "Company dba Business": the business
    if (str_contains($name, ' - ') && portal_is_person(trim(explode(' - ', $name)[0]))) $name = trim(explode(' - ', $name, 2)[1]);
    if (preg_match('/\bdba\b/i', $name)) $name = trim(preg_replace('/^.*\bdba\s+/i', '', $name));
  }
  $p = ['name' => $name];
  if ($src === 'nof') $p['fund'] = $fund;
  $p += ['applicant' => portal_ws($x['APPLICANT NAME'] ?? ''), 'approved' => portal_md($x['APPROVAL DATE'] ?? ''), 'completed' => portal_md($x['COMPLETION DATE'] ?? '')];
  if ($src === 'sbif') $p += ['type' => portal_ws($x['PROPERTY TYPE'] ?? ''), 'desc' => portal_ws($x['PROJECT DESCRIPTION'] ?? '', 600), 'amount' => portal_amt($x['INCENTIVE AMOUNT'] ?? ''),
    'cost' => portal_amt($x['TOTAL PROJECT COST'] ?? ''), 'tif' => portal_ws($x['TIF DISTRICT'] ?? ''), 'created' => portal_ws($x['JOBS CREATED: ASPIRATIONAL'] ?? ''), 'retained' => portal_ws($x['JOBS RETAINED: ASPIRATIONAL'] ?? '')];
  elseif ($src === 'tifworks') $p += ['sector' => portal_ws($x['INDUSTRY SECTOR'] ?? ''), 'tif' => portal_ws($x['TIF DISTRICT'] ?? ''), 'desc' => portal_ws($x['PROJECT DESCRIPTION'] ?? '', 600),
    'amount' => portal_amt($x['INCENTIVE AMOUNT'] ?? ''), 'cost' => portal_amt($x['TOTAL PROJECT COST'] ?? ''), 'created' => portal_ws($x['JOBS CREATED: ASPIRATIONAL'] ?? ''), 'retained' => portal_ws($x['JOBS RETAINED: ASPIRATIONAL'] ?? '')];
  else $p += ['amount' => portal_amt($x['INCENTIVE AMOUNT'] ?? ''), 'cost' => portal_amt($x['TOTAL PROJECT COST'] ?? ''), 'type' => portal_ws($x['PROPERTY TYPE'] ?? ''),
    'sqft' => preg_replace('/\D/', '', $x['SQUARE FOOTAGE'] ?? ''), 'desc' => portal_ws($x['PROJECT DESCRIPTION'] ?? '', 600)];
  return $p;
}
function portal_pdate($p) { return portal_iso($p['completed'] ?? '') ?: portal_iso($p['approved'] ?? ''); }
// Neighborhood Opportunity Fund places are dated by their latest approval; the others by completion
function portal_gdate($src, $p) { return $src === 'nof' ? (portal_iso($p['approved'] ?? '') ?: portal_iso($p['completed'] ?? '')) : portal_pdate($p); }
function portal_empty_obj(&$e, $keys = ['naics']) { foreach ($keys as $k) if (isset($e[$k]) && $e[$k] === []) $e[$k] = new stdClass(); }
// a grant is the same one as before when its name, place and date (approval, or completion when there is none) agree
function portal_grant_fp($p, $ak) { return portal_norm($p['name']) . '|' . $ak . '|' . ($p['fund'] ?? '') . '|' . (($p['approved'] ?? '') ?: ($p['completed'] ?? '')); }
function portal_grant_totals(&$e, $active, $src) {
  usort($e['projects'], fn($a, $b) => strcmp(portal_gdate($src, $b), portal_gdate($src, $a)));
  $e['latest'] = $e['projects'] ? portal_gdate($src, $e['projects'][0]) : ($e['latest'] ?? '');
  portal_empty_obj($e);
  $e['total'] = round(array_sum(array_map(fn($p) => (float) ($p['amount'] ?? 0), $e['projects'])), 2);
  if ($active && (isset($e['active']) || !empty($e['w']))) $e['active'] = $e['latest'] >= date('Y-m-d', strtotime(PORTAL_CUT10));
}
function portal_build_grants($src, &$log) {
  $G = PORTAL_GRANTS[$src];
  $cur = read_json($G['file'], []); $list = $cur[$G['list']] ?? [];
  $fp = []; $fp2 = []; $fp3 = []; $byAddr = []; $max = 0; $taken = [];
  foreach ($list as $i => $e) {
    $ak = portal_addr_key($e['address'] ?? '');
    if ($ak) $byAddr[$ak][] = $i;
    foreach ($e['projects'] as $j => $p) {
      $fp[portal_grant_fp($p, $ak)][] = [$i, $j];
      // the same grant where the map team corrected its address or name: by name and date, or by address, date and amount
      $fp2[portal_grant_fp($p, '*')][] = [$i, $j];
      $fp3[$ak . '|' . (($p['approved'] ?? '') ?: ($p['completed'] ?? '')) . '|' . round((float) ($p['amount'] ?? 0))][] = [$i, $j];
    }
    if (preg_match('/-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]);
  }
  $st = ['updated' => 0, 'same' => 0, 'added to a place on the map' => 0, 'new' => 0, 'outside' => 0];
  $fresh = [];
  foreach ($G['ids'] as $id => $fund) {
    portal_rows($id, '', ['PROJECT NAME', 'ADDRESS NUMBER', 'STREET NAME', 'LOCATION'], function ($x) use (&$fresh, $src, $fund, &$st) {
      $ll = portal_point($x['LOCATION'] ?? ''); $ca = $ll ? portal_ca($ll[0], $ll[1]) : null;
      if (!$ca) { $st['outside']++; return; }
      $num = $x['ADDRESS NUMBER'] . (($x['ADDRESS NUMBER (HIGH)'] ?? '') !== '' ? '-' . $x['ADDRESS NUMBER (HIGH)'] : '');
      $addr = strtoupper(implode(' ', array_filter([$num, $x['STREET DIRECTION'] ?? '', $x['STREET NAME'] ?? '', $x['STREET TYPE'] ?? ''])));
      $fresh[] = ['p' => portal_grant_project($src, $x, $fund), 'addr' => $addr, 'ak' => portal_addr_key($addr), 'll' => $ll, 'ca' => $ca];
    }, $log);
  }
  $new = [];
  foreach ($fresh as $f) {
    $k = portal_grant_fp($f['p'], $f['ak']);
    // several grants can share a name, place and date: the one with the same amount first; each is used once
    $pick = function ($cands) use ($f, &$taken, $list) {
      $c = array_values(array_filter($cands ?? [], fn($x) => !isset($taken[$x[0] . '/' . $x[1]])));
      foreach ($c as $x) if (round((float) ($list[$x[0]]['projects'][$x[1]]['amount'] ?? 0)) == round((float) $f['p']['amount'])) return $x;
      return $c[0] ?? null;
    };
    $at = $pick($fp[$k] ?? []);
    if (!$at && count($fp2[portal_grant_fp($f['p'], '*')] ?? []) === 1) $at = $pick($fp2[portal_grant_fp($f['p'], '*')]);
    $k3 = $f['ak'] . '|' . (($f['p']['approved'] ?? '') ?: ($f['p']['completed'] ?? '')) . '|' . round((float) $f['p']['amount']);
    if (!$at && count($fp3[$k3] ?? []) === 1) $at = $pick($fp3[$k3]);
    if ($at) {
      $taken[$at[0] . '/' . $at[1]] = 1;   // the same grant: its details as the City has them now (its name as the map has it)
      [$i, $j] = $at; $old = $list[$i]['projects'][$j];
      $p = $f['p']; $p['name'] = $old['name'];
      foreach ($p as $fk => $fv) if ($fv === '' && !array_key_exists($fk, $old)) unset($p[$fk]);   // fields the map leaves out when blank
      $p = $p + $old;
      if ($p != $old) { $list[$i]['projects'][$j] = $p; $st['updated']++; } else $st['same']++;
      continue;
    }
    // a new grant at a place already on the map under a similar name
    $hit = null;
    foreach ($byAddr[$f['ak']] ?? [] as $i) foreach ($list[$i]['projects'] as $p) if (portal_sim($p['name'], $f['p']['name']) >= 0.6) { $hit = $i; break 2; }
    if ($hit !== null) { $list[$hit]['projects'][] = $f['p']; $taken[$hit . '/' . (count($list[$hit]['projects']) - 1)] = 1; $st['added to a place on the map']++; continue; }
    $g = null;
    foreach ($new as $n => $x) if ($x['ak'] === $f['ak'] && portal_sim($x['projects'][0]['name'], $f['p']['name']) >= 0.6) { $g = $n; break; }
    if ($g === null) { $new[] = $f + ['projects' => []]; $g = count($new) - 1; }
    $new[$g]['projects'][] = $f['p'];
  }
  foreach ($list as &$e) portal_grant_totals($e, $G['active'], $src);
  unset($e);
  // new places: joined in the browser to a business at the same address with a similar name, or shown on their own;
  // one named only for a person goes only with a business at the address
  $n0 = max($max + 1, $G['first']);
  foreach ($new as $f) {
    $names = array_values(array_unique(array_map(fn($p) => $p['name'], $f['projects'])));
    $e = ['key' => $G['prefix'] . $n0++, 'match' => '', 'w' => true, 'address' => $f['addr'], 'hood' => $f['ca'][1], 'caName' => $f['ca'][1], 'ca' => $f['ca'][0],
      'lat' => round($f['ll'][0], 7), 'lon' => round($f['ll'][1], 7), 'projects' => $f['projects']];
    if (portal_is_person($names[0])) $e['atAddr'] = true;
    else $e += ['name' => portal_tidy($names[0]), 'also' => array_map('portal_tidy', array_slice($names, 1)), 'naics' => portal_naics(portal_est(implode(' ', $names)))];
    if ($G['active']) $e['active'] = true;
    portal_grant_totals($e, $G['active'], $src);
    $list[] = $e; $st['new']++;
  }
  $cur[$G['list']] = $list; $cur['updated'] = date('n/j/Y'); $cur['source'] = $cur['source'] ?? $G['source'];
  portal_stage_file($src, $G['file'], $cur);
  $n = array_sum(array_map(fn($e) => count($e['projects']), $list));
  return ['lines' => [count($fresh) . ' grants in the 23 community areas in the City data', "{$st['updated']} grants with changed details, {$st['same']} unchanged",
    "{$st['added to a place on the map']} new grants at places already on the map", "{$st['new']} new places", count($list) . " places and $n grants in all after the refresh"]];
}
function portal_build_sbif(&$log) { return portal_build_grants('sbif', $log); }
function portal_build_tifworks(&$log) { return portal_build_grants('tifworks', $log); }
function portal_build_nof(&$log) { return portal_build_grants('nof', $log); }

/* ============ TIF-funded RDA and IGA projects ============ */
function portal_build_tif(&$log) {
  $cur = read_json('tif.json', []); $list = $cur['projects'] ?? [];
  $byId = [];
  foreach ($list as $i => $e) foreach ($e['projects'] as $j => $p) if (($p['id'] ?? '') !== '') $byId[(string) $p['id']] = [$i, $j];
  $st = ['updated' => 0, 'same' => 0, 'new' => 0, 'n' => 0];
  $fa = fn($a) => preg_replace('/ AV$/', ' AVE', preg_replace('/ BV$/', ' BLVD', strtoupper(portal_ws($a))));
  $short = fn($n) => trim(preg_replace('/^IGA\s*(with)?\s*-?\s*(CBE|CPS|CPD)?\s*-?\s*(ADA\s*-\s*)?(Park \d+\s*-\s*)?/i', '', $n));
  portal_rows('mex4-ppfc', '', ['ID', 'PROJECT NAME', 'LATITUDE', 'LONGITUDE'], function ($x) use (&$list, &$byId, &$st, $fa, $short) {
    $ca = portal_ca($x['LATITUDE'] ?? '', $x['LONGITUDE'] ?? '');
    if (!$ca) return;
    $st['n']++;
    $id = (string) $x['ID'];
    $p = ['id' => $id, 'name' => portal_ws($x['PROJECT NAME']), 'developer' => portal_ws($x['DEVELOPER'] ?? ''), 'tif' => portal_ws($x['TIF DISTRICT'] ?? ''),
      'desc' => portal_ws(str_replace("\u{FFFD}", '"', $x['PROJECT DESCRIPTION'] ?? ''), 600), 'approved' => portal_md($x['CDC DATE'] ?? ''), 'completed' => portal_md($x['COC DATE'] ?? ''),
      'amount' => portal_amt($x['APPROVED AMOUNT'] ?? ''), 'cost' => portal_amt($x['TOTAL PROJECT COST'] ?? ''), 'pct' => portal_ws($x['TIF SUBSIDY PERCENTAGE'] ?? ''), 'units' => portal_ws($x['AFFORDABLE UNITS'] ?? '')];
    if (isset($byId[$id])) {
      [$i, $j] = $byId[$id]; $old = $list[$i]['projects'][$j]; $q = $p + $old;
      if ($q != $old) { $list[$i]['projects'][$j] = $q; $st['updated']++; } else $st['same']++;
      return;
    }
    $nm = $short($p['name']) ?: $p['developer'];
    $latest = portal_iso($x['COC DATE'] ?? '') ?: portal_iso($x['CDC DATE'] ?? '');
    $list[] = ['key' => 'TF-' . $id, 'match' => '', 'w' => true, 'address' => $fa($x['ADDRESS'] ?? ''), 'hood' => $ca[1], 'caName' => $ca[1], 'ca' => $ca[0],
      'lat' => round((float) $x['LATITUDE'], 7), 'lon' => round((float) $x['LONGITUDE'], 7), 'latest' => $latest, 'projects' => [$p], 'total' => $p['amount'],
      'name' => portal_tidy(preg_replace('/\s+(IGA\b.*|TIF( IGA)?\b.*)$/i', '', $nm)) ?: portal_tidy($nm), 'naics' => portal_naics(portal_est($nm)),
      'active' => $latest === '' || $latest >= date('Y-m-d', strtotime(PORTAL_CUT10))];
    $byId[$id] = [count($list) - 1, 0]; $st['new']++;
  }, $log);
  foreach ($list as &$e) {
    usort($e['projects'], fn($a, $b) => strcmp(portal_pdate($b), portal_pdate($a)));
    $e['latest'] = $e['projects'] ? portal_pdate($e['projects'][0]) : ($e['latest'] ?? '');
    $e['total'] = round(array_sum(array_map(fn($p) => (float) ($p['amount'] ?? 0), $e['projects'])), 2);
    portal_empty_obj($e);
  }
  unset($e);
  $cur['projects'] = $list; $cur['updated'] = date('n/j/Y');
  portal_stage_file('tif', 'tif.json', $cur);
  return ['lines' => ["{$st['n']} projects in the 23 community areas in the City data", "{$st['updated']} projects with changed details, {$st['same']} unchanged", "{$st['new']} new projects", count($list) . ' places in all after the refresh']];
}

/* ============ Property tax incentives: Cook County classes 6b, 7a-7d, 8 and C (City of Chicago, 2021 on) ============ */
// a project is the same one as before when its ID is; a place is one address (the first the City lists)
function portal_build_pta(&$log) {
  $cur = read_json('pta.json', []); $list = $cur['projects'] ?? [];
  $byId = []; $byAddr = [];
  foreach ($list as $i => $e) { foreach ($e['projects'] as $j => $p) if (($p['id'] ?? '') !== '') $byId[(string) $p['id']] = [$i, $j]; $byAddr[portal_addr_key($e['address'] ?? '')] = $i; }
  $st = ['updated' => 0, 'same' => 0, 'new' => 0, 'added' => 0, 'n' => 0];
  // "5567 W North Av 60639; 5571 W North Av 60639": the first address, as the map writes it
  $fa = function ($a) {
    $a = trim(explode(';', (string) $a)[0]);
    $a = strtoupper(portal_ws(preg_replace('/\s+\d{5}(-\d{4})?$/', '', $a)));
    return preg_replace(['/ AV$/', '/ BV$/', '/ XP$/', '/ HW$/', '/ PL$/'], [' AVE', ' BLVD', ' EXPY', ' HWY', ' PL'], $a);
  };
  $jobs = fn($v) => preg_replace('/[^\d]/', '', (string) $v);
  portal_rows('wy5s-xrw5', '', ['ID', 'PROJECT NAME', 'ADDRESS', 'LATITUDE', 'LONGITUDE'], function ($x) use (&$list, &$byId, &$byAddr, &$st, $fa, $jobs) {
    $ca = portal_ca($x['LATITUDE'] ?? '', $x['LONGITUDE'] ?? '');
    if (!$ca) return;
    $st['n']++;
    $id = (string) $x['ID'];
    $all = array_values(array_filter(array_map('trim', explode(';', (string) ($x['ADDRESS'] ?? '')))));
    $p = ['id' => $id, 'name' => portal_ws($x['PROJECT NAME']), 'status' => portal_ws($x['STATUS'] ?? ''), 'applicant' => portal_ws($x['APPLICANT NAME'] ?? ''),
      'program' => portal_ws($x['PROGRAM'] ?? ''), 'kind' => portal_ws($x['APPLICATION TYPE'] ?? ''), 'desc' => portal_ws($x['PROJECT DESCRIPTION'] ?? '', 1200),
      'type' => portal_ws($x['PROPERTY TYPE'] ?? ''), 'build' => portal_ws($x['CONSTRUCTION TYPE'] ?? ''), 'sqft' => preg_replace('/\D/', '', $x['SQUARE FOOTAGE'] ?? ''),
      'approved' => portal_md($x['APPROVAL DATE'] ?? ''), 'completed' => portal_md($x['CERTIFICATE OF COMPLETION DATE'] ?? ''),
      'savings' => portal_amt($x['ESTIMATED PROPERTY TAX SAVINGS'] ?? ''), 'cost' => portal_amt($x['TOTAL PROJECT COST'] ?? ''),
      'created' => $jobs($x['JOBS CREATED: ASPIRATIONAL'] ?? ''), 'retained' => $jobs($x['JOBS RETAINED: ASPIRATIONAL'] ?? ''),
      'createdReq' => $jobs($x['JOBS CREATED: REQUIRED'] ?? ''), 'retainedReq' => $jobs($x['JOBS RETAINED: REQUIRED'] ?? ''),
      'addresses' => count($all) > 1 ? implode('; ', $all) : '', 'ward' => portal_ws($x['WARD'] ?? '')];
    $p = array_filter($p, fn($v) => $v !== '' && $v !== null);
    if (isset($byId[$id])) {
      [$i, $j] = $byId[$id]; $old = $list[$i]['projects'][$j]; $q = $p + ['name' => $old['name']];
      if ($q != $old) { $list[$i]['projects'][$j] = $q; $st['updated']++; } else $st['same']++;
      return;
    }
    $addr = $fa($x['ADDRESS'] ?? ''); $ak = portal_addr_key($addr);
    if ($ak !== '' && isset($byAddr[$ak])) { $i = $byAddr[$ak]; $list[$i]['projects'][] = $p; $byId[$id] = [$i, count($list[$i]['projects']) - 1]; $st['added']++; return; }
    // the place's name: the project's, unless it is only an address; else the applicant's, unless a person's
    // (an address and the business, "1120 W Exchange - Oak Barrell Corp": the business; "... Class 7D", "... - 6b Renewal": left off)
    $nm = preg_replace('/\s*[-:]?\s*\b(Class\s+)?(6b|7[a-d]|C|8)(\s+(PTI|Renewal|incentive))*\s*$/i', '', $p['name']);
    if (preg_match('/^\d/', $nm)) $nm = preg_match('/^\d+(-\d+)?\s+[NSEW]\.?\s[^-]*\s-\s+(\D.*)$/i', $nm, $m) ? trim($m[2]) : '';
    if ($nm === '' && ($p['applicant'] ?? '') !== '' && !portal_is_person($p['applicant'])) $nm = $p['applicant'];
    $e = ['key' => 'PT-' . $id, 'match' => '', 'w' => true, 'address' => $addr, 'hood' => $ca[1], 'caName' => $ca[1], 'ca' => $ca[0],
      'lat' => round((float) $x['LATITUDE'], 7), 'lon' => round((float) $x['LONGITUDE'], 7), 'projects' => [$p]];
    if ($nm === '' || portal_is_person($nm)) $e['atAddr'] = true;   // shown only with a business at the address
    else $e += ['name' => portal_tidy($nm), 'naics' => portal_naics(portal_est($nm . ' ' . ($p['desc'] ?? '')))];
    $list[] = $e; $byId[$id] = [count($list) - 1, 0]; $byAddr[$ak] = count($list) - 1; $st['new']++;
  }, $log);
  foreach ($list as &$e) {
    usort($e['projects'], fn($a, $b) => strcmp(portal_iso($b['approved'] ?? ''), portal_iso($a['approved'] ?? '')));
    $e['latest'] = $e['projects'] ? portal_iso($e['projects'][0]['approved'] ?? '') : ($e['latest'] ?? '');
    $e['savings'] = round(array_sum(array_map(fn($p) => (float) ($p['savings'] ?? 0), $e['projects'])), 2);
    portal_empty_obj($e);
  }
  unset($e);
  $cur['projects'] = $list; $cur['updated'] = date('n/j/Y');
  $cur['source'] = 'City of Chicago, Financial Incentive Projects - Property Tax Abatement - 2021-Current';
  portal_stage_file('pta', 'pta.json', $cur);
  return ['lines' => ["{$st['n']} projects in the 23 community areas in the City data", "{$st['updated']} projects with changed details, {$st['same']} unchanged",
    "{$st['added']} new projects at places already in the data, {$st['new']} new places", count($list) . ' places in all after the refresh']];
}

require __DIR__ . '/portal_build2.php';
