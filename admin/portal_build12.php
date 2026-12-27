<?php
/* ---------------- City services: fire stations, police stations, public schools, public libraries, Park District buildings ----------------
 * Five datasets on the City's data portal, each a list of public facilities with a name and a location:
 *   fire     Fire Stations (28km-gtjn)                                Chicago Fire Department
 *   police   Police Stations (z8bn-74gv)                              Chicago Police Department
 *   school   Chicago Public Schools - School Locations (pb6d-zzuh: SY2025-26; CPS publishes a new one each school year)
 *   library  Libraries - Locations, Contact Information, and Usual Hours of Operation (x8fc-8rcq)
 *   park     CPD_Park_Buildings (vcti-mbcd), the Chicago Park District's buildings people use or work in: fieldhouses, gyms,
 *            pools, cultural centers, offices, maintenance buildings, garages, greenhouses
 * The facilities in the 23 community areas go on the map as public places of their own, confirmed by the City's records,
 * or confirm the place already on the map at the same address (a police station listed by Data Axle, say) and give it its
 * name. The datasets' columns are found by their names (each lays them out its own way), and the summary says which were
 * used. A dataset that fails is reported and the others still come. data/citysvc.json. */
const CITYSVC_SETS = [
  'fire' => ['id' => '28km-gtjn', 'title' => 'Fire Stations', 'agency' => 'Chicago Fire Department', 'naics' => '922160'],
  'police' => ['id' => 'z8bn-74gv', 'title' => 'Police Stations', 'agency' => 'Chicago Police Department', 'naics' => '922120'],
  'school' => ['id' => 'pb6d-zzuh', 'title' => 'Chicago Public Schools - School Locations', 'agency' => 'Chicago Public Schools', 'naics' => '611110'],
  'library' => ['id' => 'x8fc-8rcq', 'title' => 'Libraries - Locations, Contact Information, and Usual Hours of Operation', 'agency' => 'Chicago Public Library', 'naics' => '519210'],
  'park' => ['id' => 'vcti-mbcd', 'title' => 'CPD_Park_Buildings', 'agency' => 'Chicago Park District', 'naics' => '713940'],
  'senior' => ['id' => 'qhfc-4cw2', 'title' => 'Senior Centers', 'agency' => 'Department of Family and Support Services', 'naics' => '624120'],
  'csc' => ['id' => 'bspy-6mw8', 'title' => 'Community Service Centers', 'agency' => 'Department of Family and Support Services', 'naics' => '624190'],
  'workforce' => ['id' => 'cs4s-nsna', 'title' => 'Workforce Centers', 'agency' => 'Department of Family and Support Services', 'naics' => '624310'],
  'clinic' => ['id' => 'kcki-hnch', 'title' => 'Chicago Department of Public Health Clinic Locations', 'agency' => 'Chicago Department of Public Health', 'naics' => '621498'],
  // seasonal: a note on the places already on the map at the address (most are libraries, Park District buildings and senior
  // centers), not places of their own
  'warm' => ['id' => 'h243-v2q5', 'title' => 'Warming Centers', 'agency' => 'Department of Family and Support Services', 'note' => true],
  'cool' => ['id' => 'msrk-w9ih', 'title' => 'Cooling Centers', 'agency' => 'Department of Family and Support Services', 'note' => true],
];
// the datasets: the card's (as the team may have changed them on the card), and any the team added there, each a list of
// facilities that become places on the map
function citysvc_sets() {
  $sets = CITYSVC_SETS;
  foreach (array_values(portal_custom()['citysvc']['added'] ?? []) as $i => $a) {
    $id = portal_ds_id($a['url'] ?? ''); if ($id === '') continue;
    $sets['x' . ($i + 1)] = ['id' => $id, 'title' => $a['title'] ?? 'City facilities', 'agency' => ($a['agency'] ?? '') ?: 'City of Chicago', 'naics' => '', 'added' => true];
  }
  return $sets;
}
// every row of a dataset as label (capitals) => value, geometry kept as given
function citysvc_rows($id) {
  $cols = portal_columns($id); $out = [];
  for ($off = 0; ; $off += 5000) {
    $page = http_get_json(CITY_API_BASE . '/resource/' . $id . '.json?' . http_build_query(['$limit' => 5000, '$offset' => $off, '$order' => ':id']));
    foreach ($page as $p) { $r = []; foreach ($cols as $label => $f) $r[$label] = $p[$f] ?? ''; $out[] = $r; }
    if (count($page) < 5000) break;
  }
  return [$cols, $out];
}
// the first label matching one of the patterns, in order
function citysvc_col(array $labels, array $pats) {
  foreach ($pats as $re) foreach ($labels as $l) if (preg_match($re, $l)) return $l;
  return null;
}
// a point from a geometry (a point, or the middle of a polygon's outline), a "POINT (lon lat)" text, or lat/lon columns
function citysvc_point($r, $latC, $lonC, $geoC) {
  if ($latC && $lonC && is_numeric($r[$latC]) && is_numeric($r[$lonC]) && abs((float) $r[$latC]) <= 90 && abs((float) $r[$lonC]) <= 180 && (float) $r[$latC]) return [(float) $r[$latC], (float) $r[$lonC]];
  $g = $geoC ? $r[$geoC] : null;
  if (is_array($g)) {
    if (isset($g['latitude'], $g['longitude'])) return [(float) $g['latitude'], (float) $g['longitude']];
    $c = $g['coordinates'] ?? null; $pts = [];
    $walk = function ($a) use (&$walk, &$pts) { if (is_array($a) && count($a) >= 2 && is_numeric($a[0]) && is_numeric($a[1])) { $pts[] = $a; return; } if (is_array($a)) foreach ($a as $b) $walk($b); };
    $walk($c);
    if ($pts) { $x = array_sum(array_column($pts, 0)) / count($pts); $y = array_sum(array_column($pts, 1)) / count($pts); return [$y, $x]; }
  }
  if (is_string($g) && preg_match('/POINT \(([-\d.]+) ([-\d.]+)\)/', $g, $m)) return [(float) $m[2], (float) $m[1]];
  return null;
}
function citysvc_tc($s) { $s = portal_ws($s); return $s === strtoupper($s) ? ucwords(strtolower($s), " \t(-/.'") : $s; }

function portal_build_citysvc(&$log, $file = null) {
  $P = portal_places_at();
  $cur = read_json('citysvc.json', []);
  $keyOf = []; $max = 0;
  foreach ($cur['sites'] ?? [] as $e) { $keyOf[$e['kind'] . '|' . $e['sid']] = $e['key']; if (preg_match('/^CS-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]); }
  $SETS = citysvc_sets(); $sites = []; $sets = []; $lines = []; $failed = [];
  foreach ($SETS as $kind => $S) {
    $id = portal_ds_use($S['id']);
    try {
      [$cols, $rows] = citysvc_rows($id);
      $L = array_keys($cols);
      $geoC = citysvc_col($L, ['/^THE_GEOM$/', '/^LOCATION$/', '/GEOM/', '/^SHAPE$/', '/POINT/']);
      $latC = citysvc_col($L, ['/^LATITUDE$/', '/^LAT$/', '/^Y$/', '/LATITUDE/']);
      $lonC = citysvc_col($L, ['/^LONGITUDE$/', '/^LONG$/', '/^LON$/', '/^X$/', '/LONGITUDE/']);
      $addrC = citysvc_col($L, ['/^ADDRESS$/', '/^STREET[ _]?ADDRESS$/', '/ADDRESS/', '/^STREET$/']);
      $zipC = citysvc_col($L, ['/^ZIP$/', '/ZIP/']);
      $phoneC = citysvc_col($L, ['/^PHONE$/', '/PHONE/']);
      $webC = citysvc_col($L, ['/^WEBSITE$/', '/WEBSITE/', '/^URL$/', '/WEB/']);
      $nameC = match ($kind) {
        'fire' => citysvc_col($L, ['/^NAME$/', '/STATION/', '/^ENGINE$/']),
        'police' => citysvc_col($L, ['/^DISTRICT[ _]NAME$/', '/NAME/']),
        'school' => citysvc_col($L, ['/^LONG[ _]NAME$/', '/^SCHOOL[ _]NM$/', '/^SCHOOL[ _]NAME$/', '/^SHORT[ _]NAME$/', '/NAME/']),
        'library' => citysvc_col($L, ['/^BRANCH$/', '/^NAME[ _]?$/', '/^NAME/', '/BRANCH/']),
        'park' => citysvc_col($L, ['/^BUILDING[ _]?NAME$/', '/^BLDG[ _]?NAME$/', '/^BLDG[ _]?NM$/', '/BUILDING[ _]?N/', '/^NAME$/', '/^FACILITY[ _]N/', '/NAME/']),
        default => citysvc_col($L, ['/^SITE[ _]NAME$/', '/^FACILITY[ _]NAME$/', '/^CENTER[ _]NAME$/', '/^CLINIC[ _]NAME$/', '/^NAME[ _]?$/', '/^SITE$/', '/^FACILITY$/', '/NAME/', '/^PROGRAM$/']),
      };
      $parkC = citysvc_col($L, ['/^PARK$/', '/^PARK[ _]NAME$/', '/^PARK_?NM$/']);
      $distC = $kind === 'police' ? citysvc_col($L, ['/^DISTRICT$/']) : null;
      $engC = $kind === 'fire' ? citysvc_col($L, ['/^ENGINE$/']) : null;
      $typeC = match ($kind) { 'school' => citysvc_col($L, ['/^SCHOOL[ _]TYPE$/', '/^GOVERNANCE$/', '/TYPE/']), 'park' => citysvc_col($L, ['/^BLDG[ _]?TYPE$/', '/^BUILDING[ _]?TYPE$/', '/TYPE/', '/USE/']),
        'clinic', 'warm', 'cool' => citysvc_col($L, ['/^CLINIC[ _]TYPE$/', '/^SITE[ _]TYPE$/', '/TYPE/']), default => null };
      $gradeC = $kind === 'school' ? citysvc_col($L, ['/^GRADES?$/', '/GRADE/', '/^PRIMARY[ _]CATEGORY$/']) : null;
      $hoursC = citysvc_col($L, ['/^HOURS OF OPERATION$/', '/HOURS/']);
      $sidC = match ($kind) { 'school' => citysvc_col($L, ['/^SCHOOL[ _]ID$/', '/^SCHOOLID$/', '/^ID$/']), 'park' => citysvc_col($L, ['/^BLDG[ _]?ID$/', '/^BUILDING[ _]?ID$/', '/OBJECTID/', '/^ID$/']), 'police' => $distC, default => null };
      if (!$nameC) throw new RuntimeException('no name column (its columns: ' . implode(', ', $L) . ')');
      if (!$addrC && !$geoC && !($latC && $lonC)) throw new RuntimeException('no address or location column (its columns: ' . implode(', ', $L) . ')');
      $n = 0; $in = 0; $skipped = 0;
      foreach ($rows as $i => $r) {
        $n++;
        $raw = portal_ws(is_array($r[$nameC]) ? '' : $r[$nameC]); if ($raw === '') continue;
        $pt = citysvc_point($r, $latC, $lonC, $geoC);
        $addr = $addrC && !is_array($r[$addrC]) ? strtoupper(portal_ws($r[$addrC])) : '';
        if (!$pt && $addr !== '' && function_exists('portal_geocode')) { $g = portal_geocode($addr); if ($g) $pt = [$g[0], $g[1]]; }
        if (!$pt) continue;
        $ca = portal_ca($pt[0], $pt[1]); if (!$ca) continue;
        $park = $parkC && !is_array($r[$parkC]) ? citysvc_tc($r[$parkC]) : '';
        if ($park !== '' && !preg_match('/\b(PARK|PLAYLOT|GARDEN|BEACH|SQUARE|CENTER|PLAZA|COURSE|HARBOR|PLAYGROUND)\b/i', $park)) $park .= ' Park';
        $type = $typeC && !is_array($r[$typeC]) ? portal_ws($r[$typeC]) : '';
        // Park District: the buildings people use (fieldhouses, gyms, pools, cultural centers) and the ones people work in
        // (offices, maintenance buildings, garages, service yards, greenhouses, warehouses, concessions); not comfort
        // stations, sheds, shelters, gazebos and pump houses, which no one works in
        if ($kind === 'park') {
          $hay = strtoupper("$raw $type");
          if (preg_match('/COMFORT|RESTROOM|TOILET|WASHROOM|LATRINE|\bSHED\b|STORAGE (SHED|BIN|BOX|CONTAINER)|SHELTER|GAZEBO|PAVILION|PERGOLA|KIOSK|PUMP|LIFT STATION|TRANSFORMER|ELECTRIC(AL)? (VAULT|ROOM)|CANOPY|DUGOUT|BLEACHER/', $hay)
            && !preg_match('/FIELD ?HOUSE|OFFICE|MAINTENANCE|GARAGE|WAREHOUSE|GREENHOUSE|SERVICE|SHOP\b|CONCESSION|BOAT ?HOUSE/', $hay)) { $skipped++; continue; }
        }
        $in++;
        $nm = citysvc_tc($raw);
        $name = match ($kind) {
          'fire' => preg_match('/^E?\s*0*(\d+)$/i', $raw, $m) ? 'Chicago Fire Department Engine ' . $m[1] : (preg_match('/FIRE/i', $raw) ? $nm : 'Chicago Fire Department ' . $nm),
          'police' => preg_match('/HEADQUARTERS/i', $raw) ? 'Chicago Police Department Headquarters' : 'Chicago Police Department, ' . preg_replace('/\s+District$/i', '', $nm) . ' District' . ($distC && $r[$distC] !== '' ? ' (' . (int) $r[$distC] . ')' : ''),
          'library' => preg_match('/LIBRARY/i', $raw) ? $nm : 'Chicago Public Library, ' . $nm . (preg_match('/BRANCH|CENTER/i', $raw) ? '' : ' Branch'),
          'park' => $park && !preg_match('/' . preg_quote(strtok($park, ' '), '/') . '/i', $nm) ? "$park $nm" : $nm,
          'senior' => preg_match('/SENIOR|CENTER/i', $raw) ? $nm : "$nm Senior Center",
          'csc' => preg_match('/CENTER/i', $raw) ? $nm : "$nm Community Service Center",
          'workforce' => preg_match('/CENTER|WORKFORCE/i', $raw) ? $nm : "$nm Workforce Center",
          default => $nm,
        };
        if ($addr === '' && $kind === 'park') $addr = strtoupper($park ?: $nm);
        $sid = $sidC && !is_array($r[$sidC]) && $r[$sidC] !== '' ? (string) $r[$sidC] : strtoupper($name);
        $kk = "$kind|$sid";
        if (isset($keyOf[$kk])) $key = $keyOf[$kk]; else { $key = 'CS-' . (++$max); $keyOf[$kk] = $key; }
        $k = addr_key($addr);
        $e = ['key' => $key, 'kind' => $kind, 'sid' => $sid, 'name' => $name, 'address' => $addr, 'lat' => round($pt[0], 6), 'lon' => round($pt[1], 6),
          'ca' => $ca[0], 'caName' => $ca[1], 'naics' => empty($S['note']) && !empty($S['naics']) ? portal_naics($S['naics']) : new stdClass(), 'match' => $k !== '' && !empty($P['at'][$k]) ? array_keys($P['at'][$k]) : []];
        if ($zipC && !is_array($r[$zipC]) && preg_match('/\d{5}/', (string) $r[$zipC], $m)) $e['zip'] = $m[0];
        if ($phoneC && !is_array($r[$phoneC]) && trim((string) $r[$phoneC]) !== '') { $ph = portal_ws($r[$phoneC]); $d = preg_replace('/\D/', '', $ph); $e['phone'] = strlen($d) === 10 ? sprintf('(%s) %s-%s', substr($d, 0, 3), substr($d, 3, 3), substr($d, 6)) : $ph; }
        if ($webC) { $w = is_array($r[$webC]) ? ($r[$webC]['url'] ?? '') : (string) $r[$webC]; if (preg_match('#^https?://#', trim($w))) $e['web'] = trim($w); }
        if ($type !== '') $e['type'] = $type;
        if ($park !== '') $e['park'] = $park;
        if ($gradeC && !is_array($r[$gradeC]) && trim((string) $r[$gradeC]) !== '') $e['grades'] = portal_ws($r[$gradeC], 60);
        if ($hoursC && !is_array($r[$hoursC]) && trim((string) $r[$hoursC]) !== '') $e['hours'] = portal_ws($r[$hoursC], 300);
        $sites[] = $e;
      }
      $sets[$kind] = ['id' => $id, 'title' => $S['title'], 'agency' => $S['agency'], 'naics' => $S['naics'] ?? '', 'n' => $in, 'note' => !empty($S['note'])];
      $cnt = count(array_filter($sites, fn($x) => $x['kind'] === $kind && $x['match']));
      $lines[] = (!empty($S['note']) ? $S['title'] . ' (' . $S['agency'] . ', a note on the places at the address)' : $S['agency'] . ($kind === 'senior' || $kind === 'csc' || $kind === 'workforce' ? ' (' . strtolower($S['title']) . ')' : (!empty($S['added']) ? ' (' . $S['title'] . ', added on this card)' : ''))) . ': ' . number_format($in) . ' in the map area of ' . number_format($n) . " rows ($cnt at the address of a place already on the map)" . ($skipped ? '; ' . number_format($skipped) . ' structures no one works in left out (comfort stations, sheds, shelters, gazebos and the like)' : '');
      $log[] = "$id ({$S['title']}): name from $nameC" . ($addrC ? ", address from $addrC" : ', no address column') . ($geoC ? ", location from $geoC" : ($latC ? ", location from $latC/$lonC" : '')) . '.';
    } catch (Throwable $ex) {
      $failed[] = $kind;
      $lines[] = $S['agency'] . ': not downloaded (dataset ' . $id . ': ' . $ex->getMessage() . ')' . (isset($cur['sets'][$kind]) ? '; the ones on the map are kept' : '');
      foreach ($cur['sites'] ?? [] as $old) if ($old['kind'] === $kind) $sites[] = $old;
      if (isset($cur['sets'][$kind])) $sets[$kind] = $cur['sets'][$kind];
    }
  }
  // ward offices: from the Ward alderpersons card's download (data/wards.json), each confirming the place at its address or a
  // place of its own
  $W = read_json('wards.json', []); $nw = 0; $nwIn = 0;
  foreach ($W['wards'] ?? [] as $num => $w) {
    $nw++;
    $addr = strtoupper(portal_ws(explode(',', (string) ($w['address'] ?? ''))[0])); if ($addr === '') continue;
    $pt = isset($w['lat'], $w['lon']) && is_numeric($w['lat']) ? [(float) $w['lat'], (float) $w['lon']] : (function_exists('portal_geocode') ? portal_geocode($addr) : null);
    $k = addr_key($addr); $match = $k !== '' && !empty($P['at'][$k]) ? array_keys($P['at'][$k]) : [];
    $ca = $pt ? portal_ca($pt[0], $pt[1]) : null;
    if (!$ca && !$match) continue;   // (outside the map area, or not placeable)
    $nwIn++;
    $kk = "ward|$num"; if (isset($keyOf[$kk])) $key = $keyOf[$kk]; else { $key = 'CS-' . (++$max); $keyOf[$kk] = $key; }
    $e = ['key' => $key, 'kind' => 'ward', 'sid' => (string) $num, 'name' => 'Ward ' . (int) $num . ' Office' . (!empty($w['name']) ? ' (Ald. ' . $w['name'] . ')' : ''), 'address' => $addr,
      'lat' => $pt ? round($pt[0], 6) : null, 'lon' => $pt ? round($pt[1], 6) : null, 'ca' => $ca[0] ?? '', 'caName' => $ca[1] ?? '', 'naics' => portal_naics('921120'), 'match' => $match];
    if (preg_match('/\b(\d{5})\b/', (string) ($w['address'] ?? ''), $m)) $e['zip'] = $m[1];
    foreach (['phone' => 'phone', 'website' => 'web'] as $from => $to) if (!empty($w[$from])) $e[$to] = $w[$from];
    $sites[] = $e;
  }
  if ($W) { $sets['ward'] = ['id' => 'htai-wnw4', 'title' => 'Ward Offices', 'agency' => 'Chicago City Council', 'naics' => '921120', 'n' => $nwIn, 'note' => false];
    $lines[] = 'Ward offices (from the Ward alderpersons card\'s last download): ' . $nwIn . ' in the map area of ' . $nw . ' wards'; }
  else $lines[] = 'Ward offices: none yet; download the Ward alderpersons card first';
  if (count($failed) === count($SETS)) throw new RuntimeException('None of the datasets could be downloaded: ' . implode(' ', $lines));
  usort($sites, fn($a, $b) => strcmp($a['kind'], $b['kind']) ?: strcmp($a['name'], $b['name']));
  portal_stage_file('citysvc', 'citysvc.json', ['source' => 'City of Chicago data portal: Fire Stations, Police Stations, CPS School Locations, Libraries, Chicago Park District buildings, Senior Centers, Community Service Centers, Workforce Centers, CDPH clinics, Warming and Cooling Centers', 'updated' => date('n/j/Y'), 'sets' => $sets, 'sites' => $sites]);
  $nNote = count(array_filter($sites, fn($x) => !empty($SETS[$x['kind']]['note'])));
  array_unshift($lines, number_format(count($sites) - $nNote) . ' City services in the map area, each a public place on the map or confirming the place at its address' . ($nNote ? '; ' . number_format($nNote) . ' warming and cooling centers, marked on the places at their address' : ''));
  return ['lines' => $lines];
}
