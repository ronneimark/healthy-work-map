<?php
/* Political districts (data/districts.geojson): U.S. House, Illinois Senate, Illinois House and Cook County Board districts
   in Cook County, with who holds each seat.
   - Boundaries: Cook County GIS, politicalBoundary map service (kept by the Cook County Clerk's elections office), the layers
     for the maps in force since the 2022 election (clipped to Cook County).
   - Officeholders: start from the list already on the map (or assets/officeholders.json, checked by hand on 1/2/2027), then
       Illinois General Assembly: Open States' current-members file (data.openstates.org);
       U.S. House: the congress-legislators project's current-members file (unitedstates.github.io), taken seat by seat only
         where its term began on or after the one already listed (so a file not yet updated for a new Congress changes nothing);
       Cook County Board: no machine-readable list is kept up to date, so those names stay as listed until the team updates them.
   The map reads the file straight from data/ (it is public: names of public officials and their public offices only). */

const DIST_GIS = 'https://gis.cookcountyil.gov/traditional/rest/services/politicalBoundary/MapServer/';
const DIST_TIGER = 'https://tigerweb.geo.census.gov/arcgis/rest/services/TIGERweb/tigerWMS_ACS2025/MapServer/';
// U.S. House and Illinois legislative districts whole, from the Census Bureau's TIGERweb (each one reaching into Cook County); County Board: Cook County GIS
// [source, layer or dataset, label, id field]
const DIST_LAYERS = ['cd' => ['tiger', 54, 'Congressional District ', 'BASENAME'], 'ilsen' => ['tiger', 56, 'State Senate District ', 'BASENAME'], 'ilhouse' => ['tiger', 58, 'State House District ', 'BASENAME'],
  'ccb' => ['cook', 9, 'Cook County Board District ', 'DISTRICT_INT'], 'bor' => ['cook', 10, 'Board of Review District ', 'DISTRICT_INT'], 'police' => ['city', '24zt-jpfn', 'Police District ', 'dist_num'],
  'cboe' => ['cook', 28, 'School Board Subdistrict ', 'Name'], 'sub' => ['cook', 5, 'Judicial Subcircuit ', 'DISTRICT'], 'muni' => ['cook', 27, 'Municipal District ', 'distNum']];

function portal_dist_get($url, $what) {
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 120, CURLOPT_USERAGENT => 'WorkplaceRecord/1.0 (workerpowerforhealth.com)']);
  $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
  if ($body === false || $code >= 300) throw new RuntimeException("$what did not respond as expected (HTTP $code" . ($err ? " $err" : '') . ').');
  return $body;
}
// neighboring districts get different colors: districts with boundary points within about 300 m of each other are neighbors
function portal_dist_colors(array &$feats) {
  $pal = ['#e6a23c', '#5aa469', '#4f86c6', '#c9608a', '#8e7cc3', '#d9534f', '#46b5b0', '#b5a642', '#9a7b5a'];
  $cells = []; $nb = [];
  foreach ($feats as $i => $f) { $g = $f['geometry']; $polys = $g['type'] === 'Polygon' ? [$g['coordinates']] : $g['coordinates'];
    foreach ($polys as $p) foreach ($p[0] as $c) $cells[(int) floor($c[0] / 0.003) . ',' . (int) floor($c[1] / 0.003)][$i] = 1; }
  foreach ($cells as $key => $ids) { [$x, $y] = array_map('intval', explode(',', $key));   // (a cell and the eight around it)
    for ($dx = -1; $dx <= 1; $dx++) for ($dy = -1; $dy <= 1; $dy++) { $t = $cells[($x + $dx) . ',' . ($y + $dy)] ?? null; if ($t) foreach (array_keys($ids) as $a) foreach (array_keys($t) as $b) if ($a !== $b) $nb[$a][$b] = 1; } }
  $order = array_keys($feats); usort($order, fn($a, $b) => count($nb[$b] ?? []) <=> count($nb[$a] ?? []));
  $col = [];
  foreach ($order as $i) { $used = []; foreach (array_keys($nb[$i] ?? []) as $j) if (isset($col[$j])) $used[$col[$j]] = 1;
    $k = 0; while (isset($used[$k]) && $k < count($pal) - 1) $k++; $col[$i] = $k; $feats[$i]['properties']['color'] = $pal[$k]; }
}

function portal_build_districts(&$log) {
  // the officeholders: the list on the map now, else the one checked by hand
  $cur = json_decode((string) @file_get_contents(DATA_DIR . 'districts.geojson'), true);
  $who = is_array($cur) && isset($cur['officeholders']) ? $cur['officeholders'] : json_decode((string) @file_get_contents(__DIR__ . '/../assets/officeholders.json'), true);
  $seed = json_decode((string) @file_get_contents(__DIR__ . '/../assets/officeholders.json'), true);
  if (is_array($who) && is_array($seed)) { foreach ($seed as $sk => $sv) if (!isset($who[$sk])) $who[$sk] = $sv; $who['sources'] = ($who['sources'] ?? []) + ($seed['sources'] ?? []); }
  if (!is_array($who) || empty($who['cd'])) throw new RuntimeException('The list of officeholders (assets/officeholders.json) could not be read.');
  $changes = [];

  // Illinois General Assembly (Open States)
  try {
    $csv = portal_dist_get('https://data.openstates.org/people/current/il.csv', 'Open States');
    $rows = array_map('str_getcsv', preg_split('/\r?\n/', trim($csv))); $h = array_flip(array_shift($rows));
    foreach (['name', 'current_party', 'current_district', 'current_chamber'] as $c) if (!isset($h[$c])) throw new RuntimeException("Open States' file no longer has the column $c.");
    $seen = ['ilsen' => [], 'ilhouse' => []];
    foreach ($rows as $r) {
      $k = ($r[$h['current_chamber']] ?? '') === 'upper' ? 'ilsen' : (($r[$h['current_chamber']] ?? '') === 'lower' ? 'ilhouse' : ''); if (!$k) continue;
      $d = trim($r[$h['current_district']] ?? ''); $n = trim($r[$h['name']] ?? ''); if ($d === '' || $n === '') continue;
      $p = ['Democratic' => 'D', 'Republican' => 'R', 'Independent' => 'I'][$r[$h['current_party']] ?? ''] ?? substr($r[$h['current_party']] ?? '', 0, 1);
      $seen[$k][$d] = 1; $old = $who[$k][$d] ?? [];
      if (($old['name'] ?? '') !== $n) { $changes[] = ($k === 'ilsen' ? 'Illinois Senate' : 'Illinois House') . " district $d: " . ($old['name'] ?? 'vacant') . " → $n";
        $who[$k][$d] = ['name' => $n, 'party' => $p, 'since' => '']; }
      else $who[$k][$d]['party'] = $p;
      if (isset($h['district_address']) && trim($r[$h['district_address']] ?? '') !== '') $who[$k][$d]['office'] = trim(preg_replace('/\s*;\s*/', ', ', $r[$h['district_address']]));
      if (isset($h['district_voice']) && trim($r[$h['district_voice']] ?? '') !== '') $who[$k][$d]['phone'] = trim($r[$h['district_voice']]);
    }
    $log[] = 'Open States: ' . count($seen['ilsen']) . ' Illinois senators and ' . count($seen['ilhouse']) . ' representatives';
    foreach (['ilsen' => 59, 'ilhouse' => 118] as $k => $n) if (count($seen[$k]) < $n) $log[] = ($n - count($seen[$k])) . ' ' . ($k === 'ilsen' ? 'Senate' : 'House') . ' seats are not in Open States\' file (vacant, or not yet filled in); the names already listed for them stay';
  } catch (Throwable $e) { $log[] = 'Illinois General Assembly names not refreshed: ' . $e->getMessage(); }

  // U.S. House (congress-legislators)
  try {
    $leg = json_decode(portal_dist_get('https://unitedstates.github.io/congress-legislators/legislators-current.json', 'The congress-legislators project'), true);
    if (!is_array($leg)) throw new RuntimeException('its file could not be read.');
    $n = 0;
    foreach ($leg as $m) { $t = end($m['terms']); if (($t['type'] ?? '') !== 'rep' || ($t['state'] ?? '') !== 'IL') continue; $d = (string) ($t['district'] ?? ''); $n++;
      $old = $who['cd'][$d] ?? []; $nm = $m['name']['official_full'] ?? trim(($m['name']['first'] ?? '') . ' ' . ($m['name']['last'] ?? ''));
      if (($t['start'] ?? '') < ($old['since'] ?? '')) continue;   // a term older than the one listed: the file is behind
      if (($old['name'] ?? '') !== $nm) $changes[] = "U.S. House district $d: " . ($old['name'] ?? 'vacant') . " → $nm";
      $who['cd'][$d] = ['name' => $nm, 'party' => ['Democrat' => 'D', 'Republican' => 'R'][$t['party'] ?? ''] ?? substr($t['party'] ?? '', 0, 1), 'since' => $t['start'] ?? ''] + (!empty($t['url']) ? ['url' => $t['url']] : []) + (!empty($t['phone']) ? ['phone' => $t['phone']] : []);
    }
    $log[] = "congress-legislators: $n Illinois members of the U.S. House (a seat changes only where the file's term began on or after the one listed)";
  } catch (Throwable $e) { $log[] = 'U.S. House names not refreshed: ' . $e->getMessage(); }

  // the boundaries (Cook County GIS)
  $feats = []; $counts = [];
  foreach (DIST_LAYERS as $k => [$srcx, $layer, $label, $fld]) {
    $url = $srcx === 'tiger' ? DIST_TIGER . $layer . "/query?where=STATE%3D'17'&geometry=-88.27,41.46,-87.52,42.16&geometryType=esriGeometryEnvelope&inSR=4326&spatialRel=esriSpatialRelIntersects&outFields=$fld&returnGeometry=true&outSR=4326&maxAllowableOffset=0.0003&geometryPrecision=5&f=geojson"
      : ($srcx === 'city' ? "https://data.cityofchicago.org/resource/$layer.geojson?\$select=$fld,simplify_preserve_topology(the_geom,0.0002)%20as%20the_geom&\$limit=100"
      : DIST_GIS . $layer . '/query?where=1%3D1&outFields=' . ($fld === 'distNum' ? 'distNum,crtHse' : $fld) . '&returnGeometry=true&outSR=4326&maxAllowableOffset=0.0002&geometryPrecision=5&f=geojson');
    $j = json_decode(portal_dist_get($url, ['tiger' => 'The Census Bureau\'s TIGERweb', 'city' => 'The Chicago Data Portal', 'cook' => 'Cook County GIS'][$srcx]), true);
    if (!is_array($j) || empty($j['features'])) throw new RuntimeException("No $label boundaries came back (layer $layer).");
    $fs = [];
    foreach ($j['features'] as $f) { $v = $f['properties'][$fld] ?? '';
      $d = $k === 'cboe' ? strtoupper(preg_replace('/^\s*sub\s*district\s*/i', '', (string) $v)) : (string) (int) $v;
      if ($d === '' || $d === '0' || ($k === 'police' && $d === '31') || empty($f['geometry'])) continue;
      $fs[] = ['type' => 'Feature', 'geometry' => $f['geometry'], 'properties' => ['layer' => $k, 'id' => $d, 'name' => $label . $d] + (!empty($f['properties']['crtHse']) ? ['court' => $f['properties']['crtHse']] : [])]; }
    portal_dist_colors($fs); $feats = array_merge($feats, $fs); $counts[] = count($fs) . ' ' . strtolower(trim($label)) . 's';
  }
  $who['updated'] = date('n/j/Y');
  portal_stage_file('districts', 'districts.geojson', ['type' => 'FeatureCollection', 'source' => 'U.S. Census Bureau TIGERweb (U.S. House and Illinois legislative districts); Cook County GIS (County Board districts); officeholders: Open States, congress-legislators, Cook County Board',
    'updated' => date('n/j/Y'), 'officeholders' => $who, 'features' => $feats]);
  return ['lines' => array_merge(['Boundaries (TIGERweb; County Board from Cook County GIS): ' . implode(', ', $counts)],
    $changes ? array_merge([count($changes) . ' officeholder changes (check them before accepting):'], array_slice($changes, 0, 40)) : ['No officeholder changes'])];
}
