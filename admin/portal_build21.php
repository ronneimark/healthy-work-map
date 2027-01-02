<?php
/* Workplace Record - Data Updates: population estimates from the U.S. Census Bureau's American Community Survey (ACS 5-year).
 * The Current Population Survey (CPS) is not used: it is a national sample with no estimates below the state.
 *   - ZIP codes: total population (table B01003) for ZIP Code Tabulation Areas (ZCTAs), for every ACS 5-year release from
 *     2011 (2007-2011) to the newest, with margins of error: the history a ZIP code's popup shows.
 *   - Community areas, wards and neighborhoods (not Census areas): the newest release's block group populations added up by
 *     where each block group's center (its internal point, from the Census Bureau's TIGERweb service) falls. The margins of
 *     error are combined as the Census Bureau advises for sums (the square root of the sum of squares): an approximation.
 * The Census Data API needs a key (free, from api.census.gov/data/key_signup.html), saved on the card in admin/private/portal/.
 * data/census_pop.json: {source, updated, year, vintage, zip: {zip: [est, moe]}, zipHist: {zip: {year: [est, moe]}},
 *   ca: {id: [est, moe]}, ward: {id: [est, moe]}, nbhd: {NAME: [est, moe]}, bg: {n, placed}} */

const PORTAL_CENSUS_KEY_FILE = 'census_key.json';   // in admin/private/portal/
function portal_census_key() { $k = json_decode((string) @file_get_contents(portal_dir() . PORTAL_CENSUS_KEY_FILE), true); return is_array($k) ? trim((string) ($k['key'] ?? '')) : ''; }
function portal_census_save_key($key) {
  $key = trim((string) $key);
  if ($key !== '' && !preg_match('/^[A-Za-z0-9]{20,64}$/', $key)) throw new RuntimeException('That does not look like a Census Data API key (letters and numbers, about 40 of them).');
  if ($key === '') { @unlink(portal_dir() . PORTAL_CENSUS_KEY_FILE); return; }
  write_json(portal_dir() . PORTAL_CENSUS_KEY_FILE, ['key' => $key, 'saved' => date('n/j/Y')]);
  @chmod(portal_dir() . PORTAL_CENSUS_KEY_FILE, 0600);
}
// one request to a Census Bureau service; the key (when given) never appears in a message
function portal_census_get($url, $key = '') {
  $ch = curl_init($url . ($key !== '' ? (str_contains($url, '?') ? '&' : '?') . 'key=' . rawurlencode($key) : ''));
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
  $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
  if ($body === false || $code >= 300) throw new RuntimeException("The Census Bureau did not respond as expected (HTTP $code" . ($err ? " $err" : '') . ') for ' . preg_replace('/[?&]key=[^&]*/', '', $url));
  $v = json_decode($body, true);
  if (!is_array($v)) throw new RuntimeException('The Census Bureau sent something that is not data for ' . preg_replace('/[?&]key=[^&]*/', '', $url) . (stripos($body, 'key') !== false ? ' (the key may be wrong)' : ''));
  return $v;
}
function portal_census_n($v) { return is_numeric($v) && (float) $v >= 0 ? (int) round((float) $v) : null; }   // (the API marks missing values with large negative numbers)
// the polygons of a GeoJSON feature, with its bounding box
function portal_geo_polys($g) { $polys = $g['type'] === 'Polygon' ? [$g['coordinates']] : ($g['type'] === 'MultiPolygon' ? $g['coordinates'] : []);
  $bx = [999, 999, -999, -999]; foreach ($polys as $p) foreach ($p[0] as $c) { $bx = [min($bx[0], $c[0]), min($bx[1], $c[1]), max($bx[2], $c[0]), max($bx[3], $c[1])]; }
  return [$polys, $bx]; }
function portal_geo_in($polys, $bx, $x, $y) {
  if ($x < $bx[0] || $x > $bx[2] || $y < $bx[1] || $y > $bx[3]) return false;
  $in = function ($ring) use ($x, $y) { $c = false; for ($i = 0, $n = count($ring), $j = $n - 1; $i < $n; $j = $i++) { [$x1, $y1] = $ring[$j]; [$x2, $y2] = $ring[$i];
    if (($y1 > $y) !== ($y2 > $y) && $x < ($x2 - $x1) * ($y - $y1) / ($y2 - $y1) + $x1) $c = !$c; } return $c; };
  foreach ($polys as $p) { if (!$in($p[0])) continue; $hole = false; foreach (array_slice($p, 1) as $h) if ($in($h)) { $hole = true; break; } if (!$hole) return true; }
  return false;
}

function portal_build_census(&$log) {
  $key = portal_census_key();
  if ($key === '') throw new RuntimeException('Save a Census Data API key on this card first (free, from api.census.gov/data/key_signup.html).');
  $api = 'https://api.census.gov/data/';
  $bnd = read_json('boundaries.geojson', []);
  $zips = [];
  foreach (($bnd['features'] ?? []) as $f) if (($f['properties']['layer'] ?? '') === 'zip') $zips[] = (string) $f['properties']['name'];
  $zips = array_values(array_unique(array_filter($zips, fn($z) => preg_match('/^\d{5}$/', $z))));
  if (!$zips) throw new RuntimeException('The map\'s ZIP code boundaries (data/boundaries.geojson) were not found.');

  // the newest ACS 5-year release
  $latest = 0;
  for ($y = (int) date('Y') - 1; $y >= (int) date('Y') - 4 && !$latest; $y--) {
    try { portal_census_get($api . $y . '/acs/acs5?get=B01003_001E&for=zip%20code%20tabulation%20area:' . $zips[0], $key); $latest = $y; }
    catch (Throwable $e) { if ($y === (int) date('Y') - 4) throw $e; }
  }
  $log[] = 'Newest ACS 5-year release: ' . ($latest - 4) . '–' . $latest;

  // ZIP codes, every release from 2011 (ZCTAs were nested in states before the 2020 releases)
  $zipHist = []; $zip = []; $got = [];
  for ($y = 2011; $y <= $latest; $y++) {
    $q = $api . $y . '/acs/acs5?get=B01003_001E,B01003_001M&for=zip%20code%20tabulation%20area:' . implode(',', $zips);
    $rows = null;
    foreach ($y < 2020 ? [$q . '&in=state:17', $q] : [$q, $q . '&in=state:17'] as $u) { try { $rows = portal_census_get($u, $key); break; } catch (Throwable $e) { $err = $e->getMessage(); } }
    if (!$rows) { $log[] = "No ZIP code figures for $y: " . ($err ?? ''); continue; }
    $h = array_flip($rows[0]); $zc = $h['zip code tabulation area'] ?? null; if ($zc === null) continue;
    foreach (array_slice($rows, 1) as $r) { $z = (string) $r[$zc]; $e = portal_census_n($r[$h['B01003_001E']]); if ($e === null) continue;
      $zipHist[$z][(string) $y] = [$e, portal_census_n($r[$h['B01003_001M']])]; }
    $got[] = $y;
  }
  foreach ($zipHist as $z => $hh) if (isset($hh[(string) $latest])) $zip[$z] = $hh[(string) $latest];
  $log[] = 'ZIP code releases read: ' . ($got ? implode(', ', $got) : 'none');

  // block groups of Cook County (newest release) and where each one's center is
  $rows = portal_census_get($api . $latest . '/acs/acs5?get=B01003_001E,B01003_001M&for=block%20group:*&in=state:17&in=county:031&in=tract:*', $key);
  $h = array_flip($rows[0]); $bg = [];
  foreach (array_slice($rows, 1) as $r) { $id = $r[$h['state']] . $r[$h['county']] . $r[$h['tract']] . $r[$h['block group']];
    $bg[$id] = [portal_census_n($r[$h['B01003_001E']]), portal_census_n($r[$h['B01003_001M']])]; }
  $tw = 'https://tigerweb.geo.census.gov/arcgis/rest/services/TIGERweb/tigerWMS_ACS' . $latest . '/MapServer';
  $layer = null;
  foreach ((portal_census_get($tw . '?f=json')['layers'] ?? []) as $l) if (($l['name'] ?? '') === 'Census Block Groups') { $layer = $l['id']; break; }
  if ($layer === null) throw new RuntimeException("The Census Bureau's TIGERweb service has no block group layer for $latest.");
  $pts = [];
  for ($off = 0; $off < 20000; $off += 5000) {
    $j = portal_census_get($tw . '/' . $layer . '/query?where=' . rawurlencode("STATE='17' AND COUNTY='031'") . '&outFields=GEOID,INTPTLAT,INTPTLON&returnGeometry=false&resultOffset=' . $off . '&resultRecordCount=5000&f=json');
    foreach (($j['features'] ?? []) as $f) { $a = $f['attributes']; $pts[(string) $a['GEOID']] = [(float) $a['INTPTLAT'], (float) $a['INTPTLON']]; }
    if (count($j['features'] ?? []) < 5000) break;
  }

  // the areas: community areas and wards from the map's boundaries; neighborhoods from the City's boundaries (dataset y6yq-dbs2)
  $areas = ['ca' => [], 'ward' => [], 'nbhd' => []];
  foreach (($bnd['features'] ?? []) as $f) { $k = $f['properties']['layer'] ?? ''; if ($k === 'ca' || $k === 'ward') $areas[$k][(string) $f['properties']['id']] = portal_geo_polys($f['geometry']); }
  try { foreach ((http_get_json('https://data.cityofchicago.org/resource/y6yq-dbs2.geojson?$limit=500')['features'] ?? []) as $f) { $n = strtoupper(trim((string) ($f['properties']['pri_neigh'] ?? ''))); if ($n !== '' && !empty($f['geometry'])) $areas['nbhd'][$n] = portal_geo_polys($f['geometry']); } }
  catch (Throwable $e) { $log[] = 'The City\'s neighborhood boundaries could not be read: ' . $e->getMessage(); }
  $sum = ['ca' => [], 'ward' => [], 'nbhd' => []]; $placed = 0;
  foreach ($bg as $id => [$e, $m]) {
    if ($e === null || !isset($pts[$id])) continue; [$lat, $lon] = $pts[$id]; $hit = false;
    foreach ($areas as $k => $A) foreach ($A as $aid => [$polys, $bx]) if (portal_geo_in($polys, $bx, $lon, $lat)) {
      $s = &$sum[$k][$aid]; $s = $s ?? [0, 0]; $s[0] += $e; $s[1] += ($m ?? 0) ** 2; unset($s); $hit = true; break;
    }
    if ($hit) $placed++;
  }
  $fin = fn($A) => array_map(fn($s) => [$s[0], (int) round(sqrt($s[1]))], $A);
  portal_stage_file('census', 'census_pop.json', ['source' => 'U.S. Census Bureau, American Community Survey 5-year estimates, table B01003 (total population)',
    'updated' => date('n/j/Y'), 'year' => $latest, 'vintage' => ($latest - 4) . '–' . $latest,
    'zip' => $zip ?: new stdClass(), 'zipHist' => $zipHist ?: new stdClass(),
    'ca' => $fin($sum['ca']) ?: new stdClass(), 'ward' => $fin($sum['ward']) ?: new stdClass(), 'nbhd' => $fin($sum['nbhd']) ?: new stdClass(),
    'bg' => ['n' => count($bg), 'placed' => $placed]]);
  return ['lines' => [
    'ACS ' . ($latest - 4) . '–' . $latest . ': population for ' . count($zip) . ' ZIP codes, with every release back to ' . ($got ? min($got) : '?') . ' (' . count($got) . ' releases)',
    number_format(count($bg)) . ' Cook County block groups read; ' . number_format($placed) . ' of them fall in a Chicago community area, ward or neighborhood',
    count($sum['ca']) . ' community areas, ' . count($sum['ward']) . ' wards and ' . count($sum['nbhd']) . ' neighborhoods with a population total (added up from block groups)']];
}
