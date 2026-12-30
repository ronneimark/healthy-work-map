<?php
/* Greater Lawndale Healthy Work Map - data update pipeline.
 * Downloads current City of Chicago business licenses for Greater Lawndale (Community Areas 29 and 30) and the wider map
 * area around it (data/map_area.geojson), assigns NAICS codes,
 * merges licenses into one record per business location, retires businesses whose licenses have lapsed past
 * the grace period, and compares the result with the published data so it can be reviewed before publishing.
 * Loaded by update.php only; never served directly (see .htaccess).
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }
require_once __DIR__ . '/config.php';

const DATA_DIR = __DIR__ . '/../data/';
const PRIVATE_DIR = __DIR__ . '/private/';

const SECTORS = ['23' => 'Construction', '31' => 'Manufacturing', '32' => 'Manufacturing', '33' => 'Manufacturing',
  '42' => 'Wholesale Trade', '44' => 'Retail Trade', '45' => 'Retail Trade', '48' => 'Transportation and Warehousing',
  '49' => 'Transportation and Warehousing', '51' => 'Information', '52' => 'Finance and Insurance',
  '53' => 'Real Estate and Rental and Leasing', '54' => 'Professional, Scientific, and Technical Services',
  '55' => 'Management of Companies and Enterprises',
  '56' => 'Administrative and Support and Waste Management and Remediation Services', '61' => 'Educational Services',
  '62' => 'Health Care and Social Assistance', '71' => 'Arts, Entertainment, and Recreation',
  '72' => 'Accommodation and Food Services', '81' => 'Other Services (except Public Administration)',
  '92' => 'Public Administration', '11' => 'Agriculture, Forestry, Fishing and Hunting',
  '21' => 'Mining, Quarrying, and Oil and Gas Extraction', '22' => 'Utilities'];

// Output field order, identical to the published businesses.json (plus all_license_numbers)
const FIELDS = ['ID', 'PRIMARY LICENSE ID', 'ACCOUNT NUMBER', 'SITE NUMBER', 'LEGAL NAME', 'DOING BUSINESS AS NAME', 'ADDRESS',
  'CITY', 'STATE', 'ZIP CODE', 'WARD', 'PRECINCT', 'WARD PRECINCT', 'POLICE DISTRICT', 'COMMUNITY AREA', 'COMMUNITY AREA NAME',
  'NEIGHBORHOOD', 'PRIMARY LICENSE CODE', 'PRIMARY LICENSE DESCRIPTION', 'BUSINESS ACTIVITY ID', 'PRIMARY BUSINESS ACTIVITY',
  'LICENSE NUMBER', 'APPLICATION TYPE', 'APPLICATION CREATED DATE', 'APPLICATION REQUIREMENTS COMPLETE', 'PAYMENT DATE',
  'CONDITIONAL APPROVAL', 'LICENSE TERM START DATE', 'LICENSE TERM EXPIRATION DATE', 'LICENSE APPROVED FOR ISSUANCE',
  'DATE ISSUED', 'LICENSE STATUS', 'LICENSE STATUS CHANGE DATE', 'SSA', 'LATITUDE', 'LONGITUDE', 'LOCATION',
  'NAICS CODE', 'NAICS TITLE', 'NAICS 2-DIGIT', 'NAICS SECTOR', 'NAICS SOURCE', 'REVIEW NOTE',
  'license_count', 'multiple_licenses', 'multiple_license_descriptions', 'all_license_ids', 'all_naics_codes',
  'site_count', 'all_account_numbers', 'all_site_ids', 'other_names', 'all_license_numbers'];

// The City's own column labels; the portal's API field names are looked up from its metadata at run time
const RAW_LABELS = ['ID', 'LICENSE ID', 'ACCOUNT NUMBER', 'SITE NUMBER', 'LEGAL NAME', 'DOING BUSINESS AS NAME', 'ADDRESS', 'CITY',
  'STATE', 'ZIP CODE', 'WARD', 'PRECINCT', 'WARD PRECINCT', 'POLICE DISTRICT', 'COMMUNITY AREA', 'COMMUNITY AREA NAME',
  'NEIGHBORHOOD', 'LICENSE CODE', 'LICENSE DESCRIPTION', 'BUSINESS ACTIVITY ID', 'BUSINESS ACTIVITY', 'LICENSE NUMBER',
  'APPLICATION TYPE', 'APPLICATION CREATED DATE', 'APPLICATION REQUIREMENTS COMPLETE', 'PAYMENT DATE', 'CONDITIONAL APPROVAL',
  'LICENSE TERM START DATE', 'LICENSE TERM EXPIRATION DATE', 'LICENSE APPROVED FOR ISSUANCE', 'DATE ISSUED', 'LICENSE STATUS',
  'LICENSE STATUS CHANGE DATE', 'SSA', 'LATITUDE', 'LONGITUDE', 'LOCATION'];
// Licenses that come with another business's main license (tobacco, liquor, amusement, raffles, supplemental kitchen)
const ANCILLARY = ['1781', '1475', '1474', '1471', '1472', '1050', '1625', '8343', '1481'];
const ENDED_STATUS = ['REV' => 'license revoked', 'AAC' => 'license cancelled'];

function read_json($name, $default) {
  $p = DATA_DIR . $name;
  if (!is_file($p)) return $default;
  $v = json_decode(file_get_contents($p), true);
  return $v === null ? $default : $v;
}
function write_json($path, $value) {
  $tmp = $path . '.tmp';
  file_put_contents($tmp, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
  rename($tmp, $path);
}

/* ---------------- download ---------------- */
function http_get_json($url) {
  if (function_exists('portal_ds_rewrite')) $url = portal_ds_rewrite($url);   // a dataset the team changed on its update card
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 120,
    CURLOPT_HTTPHEADER => array_filter(['Accept: application/json', CITY_APP_TOKEN ? 'X-App-Token: ' . CITY_APP_TOKEN : null])]);
  $body = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err = curl_error($ch);
  curl_close($ch);
  if ($body === false || $code >= 400) throw new RuntimeException("The City data portal did not respond as expected (HTTP $code $err) for $url");
  $v = json_decode($body, true);
  if ($v === null) throw new RuntimeException("The City data portal returned something that is not JSON for $url");
  return $v;
}
// label => API field name, read from the dataset's own metadata
function column_map() {
  $meta = http_get_json(CITY_API_BASE . '/api/views/' . CITY_DATASET . '.json');
  $map = [];
  foreach ($meta['columns'] ?? [] as $c) {
    $map[strtoupper(trim($c['name']))] = $c['fieldName'];
    if (strtoupper(trim($c['name'])) === 'COMMUNITY AREA') $map['_area_is_number'] = ($c['dataTypeName'] ?? '') === 'number';
  }
  foreach (['COMMUNITY AREA', 'LICENSE TERM EXPIRATION DATE', 'LICENSE NUMBER'] as $need)
    if (!isset($map[$need])) throw new RuntimeException("The City dataset no longer has a \"$need\" column, so the update can't run. The dataset layout may have changed.");
  return $map;
}
function iso_to_us($v) {
  if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})T/', $v, $m)) return $v;
  return intval($m[2]) . '/' . intval($m[3]) . '/' . $m[1];
}
function us_to_ts($v) {
  if (!$v || !preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $v, $m)) return 0;
  return mktime(0, 0, 0, intval($m[1]), intval($m[2]), intval($m[3]));
}
// The West Side and Southwest Side community areas (community areas 29 and 30, Greater Lawndale, are among them). Every
// business licensed in them is downloaded, found by the City's community area as well as by location.
const WIDER_COMMUNITY_AREAS = ['23', '24', '25', '26', '27', '28', '29', '30', '31', '34', '56', '57', '58', '59', '60', '61', '62', '63', '64', '65', '66', '67', '68'];
function in_wider_area($b) { return in_array((string) ($b['COMMUNITY AREA'] ?? ''), WIDER_COMMUNITY_AREAS, true); }
function download_licenses(&$log) {
  $cols = column_map();
  $cutoff = date('Y-m-d', strtotime('-' . GRACE_DAYS . ' days')) . 'T00:00:00';
  $A = map_area();
  $areas = implode(',', array_map(fn($a) => $cols['_area_is_number'] ? intval($a) : "'" . $a . "'", array_unique(array_merge(COMMUNITY_AREAS, WIDER_COMMUNITY_AREAS))));
  $exp = $cols['LICENSE TERM EXPIRATION DATE'] . " > '$cutoff'";
  // Greater Lawndale by community area (as before, so a license with no map location there is still found), and the
  // rest of the map area by location: the boxes in data/map_area.geojson, each license then checked against the outline
  $loc = $cols['LOCATION'] ?? '';
  $boxes = $loc ? implode(' OR ', array_map(fn($b) => sprintf('within_box(%s, %.4f, %.4f, %.4f, %.4f)', $loc, $b[3], $b[0], $b[1], $b[2]), $A['boxes'])) : '';
  $zips = map_area_zips();
  $zipWhere = isset($cols['ZIP CODE']) && $zips ? $cols['ZIP CODE'] . ' in(' . implode(',', array_map(fn($z) => "'$z'", $zips)) . ')' : '';
  // (no fallback to Greater Lawndale alone: that would offer to retire every business outside it)
  $tries = array_values(array_filter([$boxes ? "({$cols['COMMUNITY AREA']} in($areas) OR $boxes) AND $exp" : '',
    $zipWhere ? "({$cols['COMMUNITY AREA']} in($areas) OR $zipWhere) AND $exp" : '']));
  if (!$tries) throw new RuntimeException('The City\'s license data has no location or ZIP code column to search the map area by. Nothing was changed.');
  $rows = []; $seen = 0; $outside = 0; $noLoc = 0; $how = '';
  foreach ($tries as $t => $where) {
    $rows = []; $seen = 0; $outside = 0; $noLoc = 0;
    try {
      for ($offset = 0; ; $offset += 10000) {
        $url = CITY_API_BASE . '/resource/' . CITY_DATASET . '.json?' . http_build_query(['$where' => $where, '$limit' => 10000, '$offset' => $offset, '$order' => ':id']);
        $page = http_get_json($url);
        foreach ($page as $p) {
          $r = [];
          foreach (RAW_LABELS as $label) {
            $f = $cols[$label] ?? null;
            $v = $f !== null ? ($p[$f] ?? '') : '';
            if (is_array($v)) $v = isset($v['coordinates']) ? 'POINT (' . json_encode($v['coordinates'][0]) . ' ' . json_encode($v['coordinates'][1]) . ')' : (isset($v['longitude']) ? 'POINT (' . $v['longitude'] . ' ' . $v['latitude'] . ')' : '');
            $r[$label] = is_string($v) ? trim(iso_to_us($v)) : (string) $v;
          }
          $seen++;
          // keep Greater Lawndale and the West Side and Southwest Side community areas, and anything else whose location is
          // inside the map area
          if (!in_greater_lawndale($r) && !in_wider_area($r)) {
            if ($r['LATITUDE'] === '' || $r['LONGITUDE'] === '') { $noLoc++; continue; }
            if (!in_map_area($r['LATITUDE'], $r['LONGITUDE'])) { $outside++; continue; }
          }
          if ($r['NEIGHBORHOOD'] === '') $r['NEIGHBORHOOD'] = $r['COMMUNITY AREA NAME'];
          $rows[] = $r;
        }
        unset($page);
        if ($seen < $offset + 10000) break;
      }
      $how = $t === 0 && $boxes ? 'by location' : 'by ZIP code';
      break;
    } catch (Throwable $e) {
      if ($t === count($tries) - 1) throw $e;
      $log[] = 'The City data portal did not accept the search by location (' . preg_replace('/ for https?:\/\/\S+/', '', $e->getMessage()) . '), so it searched by ZIP code.';
    }
  }
  $gl = count(array_filter($rows, 'in_greater_lawndale'));
  $ws = count(array_filter($rows, fn($r) => !in_greater_lawndale($r) && in_wider_area($r)));
  $log[] = count($rows) . ' license records downloaded with terms ending after ' . date('n/j/Y', strtotime($cutoff)) . ": $gl in Greater Lawndale (community areas "
    . implode(' and ', COMMUNITY_AREAS) . "), $ws elsewhere in the West Side and Southwest Side community areas, and " . (count($rows) - $gl - $ws) . " elsewhere in the map area (searched $how; $outside just outside the map area"
    . ($noLoc ? " and $noLoc with no map location outside Greater Lawndale" : '') . ' left out).';
  return $rows;
}
/* A license file downloaded from the City's data portal (Business Licenses, as CSV), added to an update: its rows join
 * the ones downloaded, and any the download already has are not repeated. Only rows the download itself would keep are
 * used (terms ending within the grace period or later; in Greater Lawndale, the West Side and Southwest Side community
 * areas, or the map area). */
function read_license_csv($path, &$log) {
  $fh = @fopen($path, 'r');
  if (!$fh) throw new RuntimeException("The license file couldn't be read.");
  $head = fgetcsv($fh, 0, ',', '"', '');
  if ($head) $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', $head[0]);
  $head = array_map(fn($h) => strtoupper(trim((string) $h)), $head ?: []);
  $missing = array_diff(['ID', 'ACCOUNT NUMBER', 'SITE NUMBER', 'LICENSE NUMBER', 'LICENSE TERM EXPIRATION DATE', 'COMMUNITY AREA', 'ADDRESS'], $head);
  if ($missing) { fclose($fh); throw new RuntimeException('The license file is missing these columns: ' . implode(', ', $missing) . '. Download it from the City\'s Business Licenses dataset as CSV.'); }
  $cut = strtotime('-' . GRACE_DAYS . ' days');
  $rows = []; $old = 0; $out = 0;
  while (($v = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if (count($v) < count($head)) continue;
    $x = array_combine($head, array_slice($v, 0, count($head)));
    $r = [];
    foreach (RAW_LABELS as $label) {
      $val = trim((string) ($x[$label] ?? ''));
      // dates as the download writes them (1/5/2027, not 01/05/2027)
      if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $val, $m)) $val = intval($m[1]) . '/' . intval($m[2]) . '/' . $m[3];
      elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $val, $m)) $val = intval($m[2]) . '/' . intval($m[3]) . '/' . $m[1];
      $r[$label] = $val;
    }
    if (us_to_ts($r['LICENSE TERM EXPIRATION DATE']) <= $cut) { $old++; continue; }
    if (!in_greater_lawndale($r) && !in_wider_area($r) && !in_map_area($r['LATITUDE'], $r['LONGITUDE'])) { $out++; continue; }
    if ($r['NEIGHBORHOOD'] === '') $r['NEIGHBORHOOD'] = $r['COMMUNITY AREA NAME'];
    $rows[] = $r;
  }
  fclose($fh);
  return [$rows, $old, $out];
}
function add_license_file(&$rows, $path, &$log) {
  [$extra, $old, $out] = read_license_csv($path, $log);
  $have = [];
  foreach ($rows as $r) $have[$r['ID'] !== '' ? $r['ID'] : $r['LICENSE ID']] = true;
  $added = 0;
  foreach ($extra as $r) { $k = $r['ID'] !== '' ? $r['ID'] : $r['LICENSE ID']; if ($k === '' || isset($have[$k])) continue; $have[$k] = true; $rows[] = $r; $added++; }
  $left = array_filter([$old ? "$old with terms that ended more than " . GRACE_DAYS . ' days ago' : '', $out ? "$out outside the map area" : '']);
  $log[] = 'License file added: ' . (count($extra) + $old + $out) . " rows, $added of them not already in the download" . ($left ? ' (' . implode(' and ', $left) . ' left out)' : '') . '.';
}
function map_area_zips() { return read_json('map_area.geojson', [])['zips'] ?? []; }

/* ---------------- the map area ----------------
 * Greater Lawndale (community areas 29 and 30), every West Side and Southwest Side community area, and the wards, ZIP codes and TIF districts that include part of Greater Lawndale and the
 * industrial corridors that include part of it or border it, each whole (data/map_area.geojson). The enterprise zones are
 * shown on the map but do not widen the area. Business licenses anywhere in it are downloaded. The file also lists the boxes
 * the download asks the City for; each license is then checked against the outline itself.
 */
function map_area() {
  static $A = null;
  if ($A !== null) return $A;
  $g = read_json('map_area.geojson', null);
  if (!$g) throw new RuntimeException('data/map_area.geojson is missing, so the update does not know which area to download. Upload it and try again.');
  $rings = [];
  foreach ($g['features'] as $f) {
    $geo = $f['geometry'];
    foreach ($geo['type'] === 'Polygon' ? [$geo['coordinates']] : $geo['coordinates'] as $poly) foreach ($poly as $ring) $rings[] = $ring;
  }
  // grid index: for each 0.005-degree cell, the edges that cross it (cells no edge crosses are wholly in or out)
  $cs = 0.005; $edges = []; $cells = [];
  $minx = 999; $miny = 999; $maxx = -999; $maxy = -999;
  foreach ($rings as $ring) for ($i = 0, $n = count($ring), $j = $n - 1; $i < $n; $j = $i++) {
    [$x1, $y1] = $ring[$j]; [$x2, $y2] = $ring[$i];
    $e = count($edges); $edges[] = [$x1, $y1, $x2, $y2];
    $minx = min($minx, $x1); $maxx = max($maxx, $x1); $miny = min($miny, $y1); $maxy = max($maxy, $y1);
    for ($cx = (int) floor(min($x1, $x2) / $cs); $cx <= (int) floor(max($x1, $x2) / $cs); $cx++)
      for ($cy = (int) floor(min($y1, $y2) / $cs); $cy <= (int) floor(max($y1, $y2) / $cs); $cy++) $cells["$cx,$cy"][] = $e;
  }
  return $A = ['edges' => $edges, 'cells' => $cells, 'cs' => $cs, 'bbox' => [$minx, $miny, $maxx, $maxy], 'boxes' => $g['query_boxes'] ?? [], 'memo' => []];
}
// even-odd rule: a point is inside when a ray to the east crosses the outline an odd number of times
function area_ray($x, $y, $edges) {
  $in = false;
  foreach ($edges as [$x1, $y1, $x2, $y2])
    if (($y1 > $y) !== ($y2 > $y) && $x < ($x2 - $x1) * ($y - $y1) / ($y2 - $y1) + $x1) $in = !$in;
  return $in;
}
function in_map_area($lat, $lon) {
  if (!is_numeric($lat) || !is_numeric($lon)) return false;
  $A = map_area(); $x = (float) $lon; $y = (float) $lat;
  if ($x < $A['bbox'][0] || $x > $A['bbox'][2] || $y < $A['bbox'][1] || $y > $A['bbox'][3]) return false;
  $k = (int) floor($x / $A['cs']) . ',' . (int) floor($y / $A['cs']);
  if (isset($A['cells'][$k])) return area_ray($x, $y, $A['edges']);   // near the outline: check exactly
  static $memo = [];
  if (!isset($memo[$k])) { [$cx, $cy] = array_map('intval', explode(',', $k)); $memo[$k] = area_ray(($cx + 0.5) * $A['cs'], ($cy + 0.5) * $A['cs'], $A['edges']); }
  return $memo[$k];
}
// in Greater Lawndale itself (the two community areas), as the City's license file records it
function in_greater_lawndale($b) { return in_array((string) ($b['COMMUNITY AREA'] ?? ''), COMMUNITY_AREAS, true); }

/* ---------------- NAICS ---------------- */
function naics_fields($code, $title, $source, $note) {
  $two = substr($code, 0, 2);
  return ['NAICS CODE' => $code, 'NAICS TITLE' => $title, 'NAICS 2-DIGIT' => $code ? $two : '',
    'NAICS SECTOR' => SECTORS[$two] ?? '', 'NAICS SOURCE' => $source, 'REVIEW NOTE' => $note];
}
function assign_naics(&$rows, &$unmapped) {
  $byLicense = read_json('license_naics.json', []);
  // codes saved on this page for a business activity, then the starting lookup made from Greater Lawndale's coded
  // businesses (data/activity_naics_seed.json: the code most of them with that activity have, where at least 60% agree)
  $byActivity = (read_json('activity_naics.json', []) ?: []) + (read_json('activity_naics_seed.json', []) ?: []);
  $unmapped = [];
  foreach ($rows as &$r) {
    $ln = $r['LICENSE NUMBER'];
    if (isset($byLicense[$ln]) && $byLicense[$ln]['code'] !== '') {
      $m = $byLicense[$ln];
      $r += naics_fields($m['code'], $m['title'], $m['source'], $m['note'] ?? '');
    } elseif ($r['BUSINESS ACTIVITY'] !== '' && isset($byActivity[$r['BUSINESS ACTIVITY']])) {
      $m = $byActivity[$r['BUSINESS ACTIVITY']];
      $r += naics_fields($m['code'], $m['title'], 'Lookup (by business activity)', '');
    } else {
      $r += naics_fields('', '', '', '');
      $key = $r['BUSINESS ACTIVITY'] !== '' ? $r['BUSINESS ACTIVITY'] : '(no business activity recorded)';
      $unmapped[$key] ??= ['count' => 0, 'examples' => []];
      $unmapped[$key]['count']++;
      if (count($unmapped[$key]['examples']) < 3) $unmapped[$key]['examples'][] = ($r['DOING BUSINESS AS NAME'] ?: $r['LEGAL NAME']) . ' (' . $r['ADDRESS'] . ')';
    }
  }
  unset($r);
  ksort($unmapped);
}

/* ---------------- merging into businesses ---------------- */
function norm_name($x) {
  $x = strtoupper(str_replace('"', '', (string) $x));
  $x = preg_replace('/[^A-Z0-9 ]/', ' ', $x);
  $x = preg_replace('/\b(INC|INCORPORATED|LLC|L L C|CORP|CORPORATION|CO|COMPANY|LTD|THE|DBA|ENTERPRISES?|GROUP)\b/', ' ', $x);
  return trim(preg_replace('/\s+/', ' ', $x));
}
function ratio($a, $b) { if ($a === '' || $b === '') return 0; similar_text($a, $b, $pct); return $pct / 100; }
function parse_addr($a) {
  if (preg_match('/^(\d+)(?:\s*-\s*0*\d+)?\s+([NSEW])\s+(.+?)\s+(ST|AVE|RD|BLVD|PL|DR|CT|PKWY)\b/', strtoupper(trim($a)), $m))
    return [intval($m[1]), "$m[2] $m[3] $m[4]"];
  return [null, strtoupper(preg_replace('/\s+/', ' ', trim($a)))];
}
function build_businesses($rows, &$reviewList, &$licenses = null) {
  // keep only the newest record for each license number (a renewal replaces the previous term)
  $latest = [];
  foreach ($rows as $r) {
    $k = $r['LICENSE NUMBER'] ?: $r['LICENSE ID'];
    if (!isset($latest[$k]) || us_to_ts($r['LICENSE TERM START DATE']) > us_to_ts($latest[$k]['LICENSE TERM START DATE'])) $latest[$k] = $r;
  }
  $ended = [];
  $live = [];
  foreach ($latest as $r) {
    if (isset(ENDED_STATUS[$r['LICENSE STATUS']])) $ended[$r['ACCOUNT NUMBER'] . '-' . $r['SITE NUMBER']] = ENDED_STATUS[$r['LICENSE STATUS']];
    else $live[] = $r;
  }

  // group into City sites, then merge sites that are the same business at the same place
  $sites = [];
  foreach ($live as $r) {
    $sid = $r['ACCOUNT NUMBER'] . '-' . $r['SITE NUMBER'];
    if (!isset($sites[$sid])) { [$num, $street] = parse_addr($r['ADDRESS']);
      $sites[$sid] = ['acct' => $r['ACCOUNT NUMBER'], 'addr' => $r['ADDRESS'], 'dba' => $r['DOING BUSINESS AS NAME'], 'legal' => $r['LEGAL NAME'], 'num' => $num, 'street' => $street]; }
  }
  $ov = read_json('merge_overrides.json', ['merge' => [], 'keep_separate' => []]);
  $apart = [];
  foreach ($ov['keep_separate'] ?? [] as $pair) { $apart[$pair[0] . '|' . $pair[1]] = 1; $apart[$pair[1] . '|' . $pair[0]] = 1; }
  $parent = [];
  foreach (array_keys($sites) as $k) $parent[$k] = $k;
  $find = function ($k) use (&$parent) { while ($parent[$k] !== $k) { $parent[$k] = $parent[$parent[$k]]; $k = $parent[$k]; } return $k; };
  $union = function ($a, $b) use (&$parent, $find) { $parent[$find($a)] = $find($b); };
  $byStreet = [];
  foreach ($sites as $k => $s) $byStreet[$s['street']][] = $k;
  $reviewList = [];
  foreach ($byStreet as $keys) {
    $n = count($keys);
    for ($i = 0; $i < $n; $i++) for ($j = $i + 1; $j < $n; $j++) {
      $a = $sites[$keys[$i]]; $b = $sites[$keys[$j]];
      if (isset($apart[$keys[$i] . '|' . $keys[$j]])) continue;
      $sameNum = ($a['num'] === null || $b['num'] === null) ? strtoupper($a['addr']) === strtoupper($b['addr']) : $a['num'] === $b['num'];
      $near = ($a['num'] === null || $b['num'] === null) ? $sameNum : abs($a['num'] - $b['num']) <= 20;
      $da = norm_name($a['dba'] ?: $a['legal']); $db = norm_name($b['dba'] ?: $b['legal']);
      if ($a['acct'] === $b['acct'] && $near) {
        $fa = explode(' ', $da)[0] ?? ''; $fb = explode(' ', $db)[0] ?? '';
        if ($da === '' || $db === '' || ratio(str_replace(' ', '', $da), str_replace(' ', '', $db)) >= 0.85 || (strlen($fa) >= 3 && $fa === $fb)) $union($keys[$i], $keys[$j]);
        continue;
      }
      if ($sameNum) {
        $best = 0;
        foreach ([$a['dba'], $a['legal']] as $x) foreach ([$b['dba'], $b['legal']] as $y) {
          $nx = str_replace(' ', '', norm_name($x)); $ny = str_replace(' ', '', norm_name($y));
          if ($nx !== '' && $nx === $ny) $best = 1; else $best = max($best, ratio($nx, $ny));
        }
        if ($best >= 0.85) $union($keys[$i], $keys[$j]);
        elseif ($best >= 0.55) $reviewList[] = [$keys[$i], $a['dba'] ?: $a['legal'], $keys[$j], $b['dba'] ?: $b['legal'], $a['addr'], round($best, 2)];
      }
    }
  }
  foreach ($ov['merge'] ?? [] as $pair) if (isset($sites[$pair[0]], $sites[$pair[1]])) $union($pair[0], $pair[1]);

  // one record per business: the primary license is the one that best describes it
  $groups = [];
  foreach ($live as $r) $groups[$find($r['ACCOUNT NUMBER'] . '-' . $r['SITE NUMBER'])][] = $r;
  $rank = fn($r) => [
    (in_array($r['LICENSE CODE'], ANCILLARY) || (stripos($r['BUSINESS ACTIVITY'], 'Hazardous Materials') !== false && $r['LICENSE CODE'] !== '1009')) ? 1 : 0,
    $r['NAICS CODE'] === '' ? 1 : 0,
    ['1275' => 0, '1006' => 1][$r['LICENSE CODE']] ?? 2,
    -us_to_ts($r['LICENSE TERM START DATE'])];
  $uniq = fn($vals) => implode('; ', array_values(array_unique(array_filter($vals, fn($v) => $v !== ''))));
  $out = [];
  foreach ($groups as $g) {
    usort($g, fn($x, $y) => $rank($x) <=> $rank($y));
    $p = $g[0];
    $rec = [];
    foreach (FIELDS as $f) $rec[$f] = $p[$f] ?? '';
    $rec['PRIMARY LICENSE ID'] = $p['LICENSE ID'];
    $rec['PRIMARY LICENSE CODE'] = $p['LICENSE CODE'];
    $rec['PRIMARY LICENSE DESCRIPTION'] = $p['LICENSE DESCRIPTION'];
    $rec['PRIMARY BUSINESS ACTIVITY'] = $p['BUSINESS ACTIVITY'];
    $rec['license_count'] = (string) count($g);
    $rec['multiple_licenses'] = $uniq(array_column($g, 'LICENSE CODE'));
    $rec['multiple_license_descriptions'] = $uniq(array_column($g, 'LICENSE DESCRIPTION'));
    $rec['all_license_ids'] = $uniq(array_column($g, 'LICENSE ID'));
    $rec['all_naics_codes'] = $uniq(array_column($g, 'NAICS CODE'));
    $siteIds = array_map(fn($r) => $r['ACCOUNT NUMBER'] . '-' . $r['SITE NUMBER'], $g);
    $rec['site_count'] = (string) count(array_unique($siteIds));
    $rec['all_account_numbers'] = $uniq(array_column($g, 'ACCOUNT NUMBER'));
    $rec['all_site_ids'] = $uniq($siteIds);
    $rec['other_names'] = $uniq(array_filter(array_column($g, 'DOING BUSINESS AS NAME'), fn($n) => $n !== $p['DOING BUSINESS AS NAME']));
    $rec['all_license_numbers'] = $uniq(array_column($g, 'LICENSE NUMBER'));
    $licenses[$rec['ACCOUNT NUMBER'] . '-' . $rec['SITE NUMBER']] = $g;   // the license rows behind this business, for the preview
    $out[] = $rec;
  }
  usort($out, fn($a, $b) => [$a['ACCOUNT NUMBER'], $a['SITE NUMBER']] <=> [$b['ACCOUNT NUMBER'], $b['SITE NUMBER']]);
  return [$out, $ended];
}

/* ---------------- compare with what's published ---------------- */
/* Peddlers: a business holding a City Peddler License (code 4406), or licensed for a peddler activity such as Junk Peddler. Mostly individual street vendors licensed at a home
   address, so the map shows them only to people who are signed in (see data.php). */
function is_peddler($b) {
  foreach (array_map('trim', explode(';', ($b['multiple_licenses'] ?? '') . ';' . ($b['PRIMARY LICENSE CODE'] ?? ''))) as $c) if ($c === '4406') return true;
  // also a license for peddling under another license type (e.g. a Regulated Business License for "Junk Peddler")
  return stripos(($b['multiple_license_descriptions'] ?? '') . ' ' . ($b['PRIMARY LICENSE DESCRIPTION'] ?? '') . ' ' . ($b['PRIMARY BUSINESS ACTIVITY'] ?? ''), 'peddler') !== false;
}
function peddler_ids() {
  $ids = [];
  foreach (read_json('businesses.json', []) as $b) if (is_peddler($b)) foreach (array_merge([$b['ACCOUNT NUMBER'] . '-' . $b['SITE NUMBER']], site_ids($b)) as $s) $ids[$s] = 1;
  return $ids;
}
function site_ids($b) { return array_filter(array_map('trim', explode(';', $b['all_site_ids'] ?: ($b['ACCOUNT NUMBER'] . '-' . $b['SITE NUMBER'])))); }
function label($b) {
  $name = trim(str_replace('"', '', $b['DOING BUSINESS AS NAME'] ?: $b['LEGAL NAME']));
  $l = ['name' => $name, 'address' => $b['ADDRESS'], 'sector' => $b['NAICS SECTOR'] ?: 'Unclassified', 'id' => $b['ACCOUNT NUMBER'] . '-' . $b['SITE NUMBER']];
  $l['area'] = ucwords(strtolower($b['COMMUNITY AREA NAME'] ?: $b['NEIGHBORHOOD'] ?: 'Map area'));
  if (!in_greater_lawndale($b)) $l['wider'] = $l['area'];   // outside Greater Lawndale
  return $l;
}
function compare($old, $new, $ended, $retiredBefore, $licRows = []) {
  // The grace period (GRACE_DAYS) only keeps businesses that are already on the map. One that is not on the map is offered
  // as new (or back from retired) only when at least one of its licenses is still in force today; the others are listed
  // as lapsed for reference.
  $today = strtotime('today');
  $current = function ($b) use ($licRows, $today) {
    $rows = $licRows[$b['ACCOUNT NUMBER'] . '-' . $b['SITE NUMBER']] ?? [$b];
    foreach ($rows as $r) if (us_to_ts($r['LICENSE TERM EXPIRATION DATE'] ?? '') >= $today) return true;
    return false;
  };
  $oldBySite = [];
  foreach ($old as $i => $b) foreach (site_ids($b) as $s) $oldBySite[$s] = $i;
  $retiredSites = [];
  foreach ($retiredBefore as $b) foreach (site_ids($b) as $s) $retiredSites[$s] = 1;
  $matchedOld = [];
  $c = ['added' => [], 'returned' => [], 'renewed' => [], 'reclassified' => [], 'retired' => [], 'unchanged' => 0, 'lapsed' => []];
  foreach ($new as $b) {
    $hits = [];
    foreach (site_ids($b) as $s) if (isset($oldBySite[$s])) $hits[$oldBySite[$s]] = 1;
    if (!$hits) {
      $back = false; foreach (site_ids($b) as $s) if (isset($retiredSites[$s])) $back = true;
      if (!$current($b)) { $c['lapsed'][] = label($b) + ['expired' => $b['LICENSE TERM EXPIRATION DATE'], 'back' => $back]; continue; }
      $c[$back ? 'returned' : 'added'][] = label($b);
      continue;
    }
    foreach (array_keys($hits) as $i) $matchedOld[$i] = 1;
    $o = $old[array_key_first($hits)];
    if (($o['NAICS SECTOR'] ?: 'Unclassified') !== ($b['NAICS SECTOR'] ?: 'Unclassified'))
      $c['reclassified'][] = label($b) + ['from' => $o['NAICS SECTOR'] ?: 'Unclassified', 'old' => $o['ACCOUNT NUMBER'] . '-' . $o['SITE NUMBER']];
    $oldIds = array_filter(array_map('trim', explode(';', $o['all_license_ids'])));
    $newIds = array_filter(array_map('trim', explode(';', $b['all_license_ids'])));
    if (array_diff($newIds, $oldIds)) $c['renewed'][] = label($b) + ['term' => $b['LICENSE TERM START DATE'] . ' to ' . $b['LICENSE TERM EXPIRATION DATE'], 'old' => $o['ACCOUNT NUMBER'] . '-' . $o['SITE NUMBER']];
    else $c['unchanged']++;
  }
  $today = date('n/j/Y');
  $retiring = [];
  foreach ($old as $i => $b) {
    if (isset($matchedOld[$i])) continue;
    $reason = 'no license renewed within ' . GRACE_DAYS . ' days of expiring';
    foreach (site_ids($b) as $s) if (isset($ended[$s])) $reason = $ended[$s];
    if ($b['COMMUNITY AREA'] !== '' && !in_greater_lawndale($b) && !in_map_area($b['LATITUDE'] ?? '', $b['LONGITUDE'] ?? '')) $reason = 'no longer in the map area';
    $b['retired_date'] = $today; $b['retired_reason'] = $reason;
    $retiring[] = $b;
    $c['retired'][] = label($b) + ['reason' => $reason, 'expired' => $b['LICENSE TERM EXPIRATION DATE']];  // last expiration date on the published map
  }
  return [$c, $retiring];
}

/* ---------------- whole run ---------------- */
function run_update($licenseFile = null) {
  $log = [];
  $rows = download_licenses($log);
  if ($licenseFile) add_license_file($rows, $licenseFile, $log);
  if (count($rows) < 100) throw new RuntimeException('Only ' . count($rows) . ' license records came back from the City, far fewer than expected. Nothing was changed; try again later.');
  assign_naics($rows, $unmapped);
  [$businesses, $ended] = build_businesses($rows, $review, $licRows);
  $old = read_json('businesses.json', []);
  keep_classifications($businesses, array_merge($old, read_json('retired.json', [])));
  $retiredBefore = read_json('retired.json', []);
  [$changes, $retiring] = compare($old, $businesses, $ended, $retiredBefore, $licRows);
  $log[] = count($businesses) . ' businesses after merging licenses (' . count($old) . ' published now).';
  // for each business new to the map, keep its license rows and every earlier term of those licenses, so the preview can show them
  $terms = [];
  foreach ($rows as $r) if (($r['LICENSE NUMBER'] ?? '') !== '') $terms[$r['LICENSE NUMBER']][] = $r;
  $licenses = [];
  foreach (['added', 'returned'] as $t) foreach ($changes[$t] as $x) {
    if (!empty($x['wider'])) continue;
    $cur = $licRows[$x['id']] ?? [];
    $hist = [];
    foreach (array_unique(array_column($cur, 'LICENSE NUMBER')) as $ln) foreach ($terms[$ln] ?? [] as $r) $hist[] = $r;
    $licenses[$x['id']] = ['current' => array_map('slim_license', $cur), 'history' => array_map('slim_license', $hist)];
  }
  return ['created' => date('c'), 'downloaded' => date('n/j/Y'), 'log' => $log, 'businesses' => $businesses,
    'retiring' => $retiring, 'changes' => $changes, 'unmapped' => $unmapped, 'review' => $review, 'licenses' => $licenses];
}

/* One license row as the preview shows it: the City's license fields, without the location columns repeated on every row. */
const LICENSE_ROW_FIELDS = ['LICENSE ID', 'LICENSE NUMBER', 'LICENSE CODE', 'LICENSE DESCRIPTION', 'BUSINESS ACTIVITY ID', 'BUSINESS ACTIVITY',
  'ACCOUNT NUMBER', 'SITE NUMBER', 'DOING BUSINESS AS NAME', 'LEGAL NAME', 'ADDRESS', 'APPLICATION TYPE', 'APPLICATION CREATED DATE',
  'APPLICATION REQUIREMENTS COMPLETE', 'PAYMENT DATE', 'CONDITIONAL APPROVAL', 'LICENSE TERM START DATE', 'LICENSE TERM EXPIRATION DATE',
  'LICENSE APPROVED FOR ISSUANCE', 'DATE ISSUED', 'LICENSE STATUS', 'LICENSE STATUS CHANGE DATE', 'ID'];
function slim_license($r) { $o = []; foreach (LICENSE_ROW_FIELDS as $f) if (($r[$f] ?? '') !== '') $o[$f] = $r[$f]; return $o; }

/* What the preview shows about a business that is new to the map: other licensed businesses at the same address
   (on the map, inactive, retired, or also new in this preview) and licensed businesses with the same name elsewhere. */
function new_business_context($staged, $id) {
  $idOf = fn($b) => $b['ACCOUNT NUMBER'] . '-' . $b['SITE NUMBER'];
  $rec = null; foreach ($staged['businesses'] as $b) if ($idOf($b) === $id) { $rec = $b; break; }
  if (!$rec) return null;
  static $cache = [];
  $inactive = $cache['inactive'] ??= load_inactive()['businesses'];
  $newIds = [];
  foreach (['added', 'returned'] as $t) foreach ($staged['changes'][$t] ?? [] as $x) $newIds[$x['id']] = 1;
  foreach ($staged['done'] ?? [] as $d) if (in_array($d['type'], ['added', 'returned'], true)) $newIds[$d['id']] = 1;
  $pool = [];
  foreach ($cache['live'] ??= read_json('businesses.json', []) as $b) { $k = $idOf($b);
    $pool[$k] = ['rec' => $b, 'where' => isset($inactive[$k]) ? 'inactive' : 'map', 'note' => isset($inactive[$k]) ? ($inactive[$k]['reason'] === 'merged' ? 'merged into ' . ($inactive[$k]['dup_of'] ?? $inactive[$k]['into'] ?? '') : (INACTIVE_REASONS[$inactive[$k]['reason']] ?? $inactive[$k]['reason'])) : ''];
  }
  foreach ($cache['retired'] ??= read_json('retired.json', []) as $b) { $k = $idOf($b); $pool[$k] ??= ['rec' => $b, 'where' => 'retired', 'note' => trim(($b['retired_date'] ?? '') . ' ' . ($b['retired_reason'] ?? ''))]; }
  foreach ($staged['businesses'] as $b) { $k = $idOf($b); if (isset($newIds[$k]) && !isset($pool[$k])) $pool[$k] = ['rec' => $b, 'where' => 'new', 'note' => '']; }
  unset($pool[$id]);
  [$num, $street] = parse_addr($rec['ADDRESS']);
  $names = array_filter([norm_name($rec['DOING BUSINESS AS NAME']), norm_name($rec['LEGAL NAME'])]);
  $sameAddr = []; $sameName = [];
  foreach ($pool as $k => $p) {
    $b = $p['rec']; [$n2, $s2] = parse_addr($b['ADDRESS']);
    $here = $s2 === $street && ($num === null || $n2 === null ? strtoupper(trim($b['ADDRESS'])) === strtoupper(trim($rec['ADDRESS'])) : $n2 === $num);
    $row = $p + ['id' => $k];
    if ($here) $sameAddr[] = $row;
    elseif ($names && array_intersect($names, array_filter([norm_name($b['DOING BUSINESS AS NAME']), norm_name($b['LEGAL NAME'])]))) $sameName[] = $row;
  }
  return ['rec' => $rec, 'licenses' => $staged['licenses'][$id] ?? null, 'same_address' => $sameAddr, 'same_name' => $sameName];
}

/* The industry classification on the map is authoritative (it was coded with NIOCCS and corrected by hand), so the
   weekly update never changes it: a business already on the map, or retired and coming back, keeps its NAICS code,
   title, sector, source and review note. Only businesses that are new to the map get a code from the license lookups. */
function keep_classifications(&$businesses, $known) {
  $bySite = [];
  foreach ($known as $o) foreach (site_ids($o) as $s) $bySite[$s] ??= $o;
  foreach ($businesses as &$b) {
    $o = null;
    foreach (site_ids($b) as $s) if (isset($bySite[$s])) { $o = $bySite[$s]; break; }
    if (!$o) continue;
    foreach (NAICS_KEYS as $k) $b[$k] = $o[$k] ?? '';
  }
  unset($b);
}

/* ---------------- restoring an earlier version ----------------
 * Every publish and the NAICS 2022 conversion save the files they replace in data/backup as <file>-<stamp>.json
 * (or <file>-naics2017-<stamp>.json). A backup set is all files sharing one stamp. */
function backup_sets() {
  $sets = [];
  foreach (glob(DATA_DIR . 'backup/*.json') ?: [] as $p) {
    if (!preg_match('/^([a-z_]+?)-(naics2017-)?(\d{8}-\d{6})\.json$/', basename($p), $m)) continue;
    $key = $m[3] . ($m[2] ? '-naics' : '');
    $sets[$key] ??= ['stamp' => $m[3], 'kind' => $m[2] ? 'before the NAICS 2022 conversion' : 'before an update was applied', 'files' => []];
    $sets[$key]['files'][$m[1]] = $p;
  }
  krsort($sets);
  return $sets;
}
function restore_backup($key, $who) {
  $sets = backup_sets();
  if (!isset($sets[$key]) || empty($sets[$key]['files']['businesses'])) throw new RuntimeException('That backup was not found.');
  // save what is live now, so the restore itself can be undone
  $stamp = date('Ymd-His');
  foreach ($sets[$key]['files'] as $name => $p) if (is_file(DATA_DIR . "$name.json")) copy(DATA_DIR . "$name.json", DATA_DIR . "backup/$name-$stamp.json");
  foreach ($sets[$key]['files'] as $name => $p) copy($p, DATA_DIR . "$name.json");
  if (is_file(PRIVATE_DIR . 'staging.json')) unlink(PRIVATE_DIR . 'staging.json');
  return [$sets[$key], $stamp];
}

/* Keys of every change in a preview, "type|id": the unit an administrator accepts or rejects */
function change_keys($staged) {
  $keys = [];
  foreach (['added', 'returned', 'renewed', 'reclassified', 'retired'] as $t) foreach ($staged['changes'][$t] ?? [] as $x) $keys[] = "$t|{$x['id']}";
  return $keys;
}
/* Apply an administrator's choices to a preview before publishing. A rejected change leaves that business as it is
   on the map now: a new or returning business is not added, a retirement doesn't happen, a renewal keeps the current
   record, and a sector change keeps the current classification. Rejected changes come up again in the next update. */
const NAICS_KEYS = ['NAICS CODE', 'NAICS TITLE', 'NAICS 2-DIGIT', 'NAICS SECTOR', 'NAICS SOURCE', 'REVIEW NOTE', 'all_naics_codes'];
function apply_decisions($staged, $rejected) {
  $rej = array_flip($rejected);
  if (!$rej) return $staged;
  $oldById = [];
  foreach (read_json('businesses.json', []) as $o) $oldById[$o['ACCOUNT NUMBER'] . '-' . $o['SITE NUMBER']] = $o;
  $oldOf = [];
  foreach (['renewed', 'reclassified'] as $t) foreach ($staged['changes'][$t] as $x) if (!empty($x['old'])) $oldOf[$x['id']] = $x['old'];
  $out = [];
  foreach ($staged['businesses'] as $b) {
    $id = $b['ACCOUNT NUMBER'] . '-' . $b['SITE NUMBER'];
    if (isset($rej["added|$id"]) || isset($rej["returned|$id"])) continue;
    $old = isset($oldOf[$id]) ? ($oldById[$oldOf[$id]] ?? null) : null;
    if ($old && isset($rej["renewed|$id"])) {
      $keepNew = $b; $b = $old;
      if (isset($oldOf[$id]) && !isset($rej["reclassified|$id"])) foreach (NAICS_KEYS as $k) if (array_key_exists($k, $keepNew)) $b[$k] = $keepNew[$k];
    } elseif ($old && isset($rej["reclassified|$id"])) {
      foreach (NAICS_KEYS as $k) if (array_key_exists($k, $old)) $b[$k] = $old[$k];
    }
    $out[] = $b;
  }
  $retiring = [];
  foreach ($staged['retiring'] as $r) {
    $id = $r['ACCOUNT NUMBER'] . '-' . $r['SITE NUMBER'];
    if (isset($rej["retired|$id"])) { unset($r['retired_date'], $r['retired_reason']); $out[] = $r; }
    else $retiring[] = $r;
  }
  usort($out, fn($a, $b) => [$a['ACCOUNT NUMBER'], $a['SITE NUMBER']] <=> [$b['ACCOUNT NUMBER'], $b['SITE NUMBER']]);
  $staged['businesses'] = $out;
  $staged['retiring'] = $retiring;
  return $staged;
}

function publish($staged) {
  $bk = DATA_DIR . 'backup/';
  if (!is_dir($bk)) mkdir($bk, 0755, true);
  $stamp = date('Ymd-His');
  foreach (['businesses.json', 'retired.json', 'license_naics.json', 'meta.json'] as $f)
    if (is_file(DATA_DIR . $f)) copy(DATA_DIR . $f, $bk . str_replace('.json', "-$stamp.json", $f));

  // remember every code now in use, keyed by license number, so future runs keep it
  $byLicense = read_json('license_naics.json', []);
  foreach ($staged['businesses'] as $b) foreach (array_filter(array_map('trim', explode(';', $b['all_license_numbers']))) as $ln)
    if (!isset($byLicense[$ln]) && $b['NAICS CODE'] !== '')
      $byLicense[$ln] = ['code' => $b['NAICS CODE'], 'title' => $b['NAICS TITLE'], 'source' => $b['NAICS SOURCE'], 'note' => $b['REVIEW NOTE']];

  // retired list: add newly retired, drop any that came back
  $live = [];
  foreach ($staged['businesses'] as $b) foreach (site_ids($b) as $s) $live[$s] = 1;
  $retired = array_values(array_filter(read_json('retired.json', []), function ($b) use ($live) { foreach (site_ids($b) as $s) if (isset($live[$s])) return false; return true; }));
  $retired = array_merge($staged['retiring'], $retired);

  $meta = read_json('meta.json', []);
  $meta['data_downloaded'] = $staged['downloaded'];
  $meta['last_update_run'] = date('n/j/Y g:i a');
  $meta['grace_days'] = GRACE_DAYS;
  $meta['counts'] = ['businesses' => count($staged['businesses']), 'retired_total' => count($retired)];

  write_json(DATA_DIR . 'license_naics.json', $byLicense);
  write_json(DATA_DIR . 'retired.json', $retired);
  write_json(DATA_DIR . 'businesses.json', $staged['businesses']);
  write_json(DATA_DIR . 'meta.json', $meta);

  // keep the 20 most recent backups of each file
  foreach (['businesses', 'retired', 'license_naics', 'meta'] as $f) {
    $files = glob($bk . "$f-*.json"); rsort($files);
    foreach (array_slice($files, 20) as $x) unlink($x);
  }
  return $stamp;
}

function save_activity_codes($codes) {
  $byActivity = read_json('activity_naics.json', []);
  $titles = read_json('naics_titles.json', []);
  $saved = 0;
  foreach ($codes as $activity => $entry) {
    $code = preg_replace('/\D/', '', $entry['code'] ?? '');
    if (strlen($code) < 2 || strlen($code) > 6 || !isset(SECTORS[substr($code, 0, 2)])) continue;
    $title = trim($entry['title'] ?? '') ?: ($titles[$code] ?? (SECTORS[substr($code, 0, 2)]));
    $byActivity[$activity] = ['code' => $code, 'title' => $title];
    $titles[$code] ??= $title;
    $saved++;
  }
  ksort($byActivity); ksort($titles);
  write_json(DATA_DIR . 'activity_naics.json', $byActivity);
  write_json(DATA_DIR . 'naics_titles.json', $titles);
  return $saved;
}

/* ---------------- business contact details (data/contacts.json) ----------------
 * Public file, read by the popups:
 *   {"updated": "n/j/Y", "businesses": {"<account-site>": {"items": [{"field","value","confidence","source"}], "note": "", "checked": "n/j/Y"}}}
 * confidence is "verified" (confirmed by an administrator), or "high" / "medium" / "low" from web research.
 * Research notes (possible closures, what was searched) stay private in admin/private/contacts_research.json.
 */
const CONTACT_FIELDS = ['phone' => 'Phone', 'email' => 'Email', 'website' => 'Website', 'facebook' => 'Facebook', 'instagram' => 'Instagram',
  'tiktok' => 'TikTok', 'x' => 'X (Twitter)', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'yelp' => 'Yelp', 'google_maps' => 'Google Maps', 'other' => 'Other link'];
const CONTACT_CONFIDENCE = ['verified' => 'Verified', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];
/* How a team member confirmed a contact item from a public source. A confirmed item is public, and the popup cites it.
   (Keep in step with CONTACT_HOW in assets/common.js.) */
const CONTACT_HOW = ['google_search' => 'Google search', 'google_maps' => 'Google Maps / Business Profile', 'website' => "The business's website",
  'social' => "The business's social media", 'directory' => 'Online directory (Yelp, BBB, chamber)', 'il_sos' => 'Secretary of State Business Entity Search', 'gov_records' => 'Government record',
  'phone' => 'Phone call', 'text' => 'Text message', 'email' => 'E-mail', 'walk_in' => 'Walk-in visit', 'sign' => 'Sign or storefront',
  'other' => 'Other public source'];
/* An item that came only from Data Axle or Mergent and hasn't been confirmed from a public source: team only */
function contact_item_licensed($it) { return empty($it['how']) && preg_match('/^\s*(data axle|mergent|d&b|dun\b)/i', (string) ($it['source'] ?? '')); }

/* Clean one value for its field; returns '' when it isn't usable */
function clean_contact($field, $v) {
  $v = trim((string) $v);
  if ($v === '') return '';
  if ($field === 'phone') {
    $d = preg_replace('/\D/', '', $v);
    if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);
    return strlen($d) === 10 ? sprintf('(%s) %s-%s', substr($d, 0, 3), substr($d, 3, 3), substr($d, 6)) : '';
  }
  if ($field === 'email') return filter_var($v, FILTER_VALIDATE_EMAIL) ? strtolower($v) : '';
  if (!preg_match('#^https?://#i', $v)) $v = 'https://' . $v;
  return filter_var($v, FILTER_VALIDATE_URL) ? $v : '';
}
function contacts_path() { return DATA_DIR . 'contacts.json'; }
function load_contacts() {
  $all = read_json('contacts.json', ['updated' => '', 'businesses' => []]) + ['businesses' => []];
  foreach ($all['businesses'] as $id => $c) {
    if (isset($c['items']) && is_array($c['items'])) continue;
    // first-version format ({phone: [...], website: [...], note, checked}): everything in it was approved by hand
    $items = [];
    foreach (array_keys(CONTACT_FIELDS) as $f) foreach ((array) ($c[$f] ?? []) as $v) $items[] = ['field' => $f, 'value' => $v, 'confidence' => 'verified', 'source' => ''];
    $all['businesses'][$id] = ['items' => $items, 'note' => $c['note'] ?? '', 'checked' => $c['checked'] ?? date('n/j/Y'), 'edited' => true];
  }
  return $all;
}
function load_contact_research() {
  $p = PRIVATE_DIR . 'contacts_research.json';
  return is_file($p) ? (json_decode(file_get_contents($p), true) ?: []) : [];
}
/* Validate and save one business's contacts. $items: list of [field, value, confidence, source].
   Returns [record or null, list of problems]. Values that fail validation are reported and nothing is saved. */
function save_business_contacts($id, $items, $note, $by) {
  $clean = []; $bad = []; $seen = [];
  foreach ($items as $it) {
    $f = $it['field'] ?? '';
    if (!isset(CONTACT_FIELDS[$f])) continue;
    $raw = $it['value'] ?? '';
    if (trim($raw) === '') continue;
    $v = clean_contact($f, $raw);
    if ($v === '') { $bad[] = CONTACT_FIELDS[$f] . ': ' . $raw; continue; }
    if (isset($seen["$f|$v"])) continue;
    $seen["$f|$v"] = 1;
    $c = $it['confidence'] ?? 'verified';
    $src = trim($it['source'] ?? '');
    $row = ['field' => $f, 'value' => $v, 'confidence' => isset(CONTACT_CONFIDENCE[$c]) ? $c : 'verified',
      'source' => preg_match('#^https?://#i', $src) ? $src : ($src === '' ? '' : mb_substr($src, 0, 80))];
    $how = (string) ($it['how'] ?? '');
    if (isset(CONTACT_HOW[$how])) {   // confirmed by the team from a public source: verified, with the date it was confirmed
      $d = DateTime::createFromFormat('!n/j/Y', (string) ($it['confirmed'] ?? ''));
      $row['confidence'] = 'verified'; $row['how'] = $how;
      $row['confirmed'] = $d && $d->getTimestamp() <= time() ? $d->format('n/j/Y') : date('n/j/Y');
      if ($row['source'] !== '' && !preg_match('#^https?://#i', $row['source'])) $row['source'] = '';   // "Data Axle" etc. no longer the source
    }
    $clean[] = $row;
  }
  if ($bad) return [null, $bad];
  $order = array_flip(array_keys(CONTACT_FIELDS));
  usort($clean, fn($a, $b) => $order[$a['field']] <=> $order[$b['field']]);
  $note = mb_substr(trim((string) $note), 0, 200);
  $fp = fopen(contacts_path() . '.lock', 'c'); flock($fp, LOCK_EX);
  $all = load_contacts();
  if ($clean || $note !== '') $all['businesses'][$id] = ['items' => $clean, 'note' => $note, 'checked' => date('n/j/Y'), 'edited' => true];
  else $all['businesses'][$id] = ['items' => [], 'note' => '', 'checked' => date('n/j/Y'), 'edited' => true];   // cleared on purpose: keep the marker
  $all['updated'] = date('n/j/Y');
  ksort($all['businesses']);
  write_json(contacts_path(), $all);
  flock($fp, LOCK_UN); fclose($fp);
  return [$all['businesses'][$id], []];
}

/* Add researched contacts from admin/private/contacts_import.json without touching anything already published:
   items already on a business (including ones an administrator verified, edited or deleted-and-replaced) stay as they are;
   only new items are added. Returns [businesses changed, items added]. */
function import_contact_research($path) {
  $imp = json_decode(file_get_contents($path), true);
  if (!is_array($imp) || !isset($imp['businesses'])) throw new RuntimeException('The research file is not in the expected format.');
  $fp = fopen(contacts_path() . '.lock', 'c'); flock($fp, LOCK_EX);
  $all = load_contacts();
  $order = array_flip(array_keys(CONTACT_FIELDS));
  $changed = 0; $added = 0;
  foreach ($imp['businesses'] as $id => $rec) {
    if (!preg_match('/^\d+-\d+$/', $id)) continue;
    $cur = $all['businesses'][$id] ?? ['items' => [], 'note' => '', 'checked' => date('n/j/Y')];
    if (!empty($cur['edited'])) continue;   // an administrator has edited this business: leave it alone
    $have = [];
    foreach ($cur['items'] as $it) $have[$it['field'] . '|' . $it['value']] = 1;
    $n = 0;
    foreach ($rec['items'] ?? [] as $it) {
      $f = $it['field'] ?? ''; if (!isset(CONTACT_FIELDS[$f])) continue;
      $v = clean_contact($f, $it['value'] ?? ''); if ($v === '' || isset($have["$f|$v"])) continue;
      $c = in_array($it['confidence'] ?? '', ['high', 'medium', 'low'], true) ? $it['confidence'] : 'low';
      $cur['items'][] = ['field' => $f, 'value' => $v, 'confidence' => $c, 'source' => preg_match('#^https?://#i', $it['source'] ?? '') ? $it['source'] : ''];
      $have["$f|$v"] = 1; $n++;
    }
    if ($n) {
      usort($cur['items'], fn($a, $b) => $order[$a['field']] <=> $order[$b['field']]);
      $cur['checked'] = $cur['checked'] ?? date('n/j/Y');
      $all['businesses'][$id] = $cur; $changed++; $added += $n;
    }
  }
  $all['updated'] = date('n/j/Y');
  ksort($all['businesses']);
  write_json(contacts_path(), $all);
  flock($fp, LOCK_UN); fclose($fp);
  // research notes (private): newer notes replace older ones
  $research = load_contact_research();
  foreach ($imp['research'] ?? [] as $id => $r) $research[$id] = $r;
  write_json(PRIVATE_DIR . 'contacts_research.json', $research);
  return [$changed, $added];
}

/* ---------------- corrections to business details (data/overrides.json) ----------------
 * Administrators can correct what the City license data says about a business (name, address, business type).
 * Corrections are kept separately from businesses.json, so the weekly data update never undoes them, and the
 * map and directory apply them when they load:
 *   {"updated": "n/j/Y", "businesses": {"<account-site>": {"fields": {"NAICS CODE": "722511", ...}, "edited": "n/j/Y"}}}
 */
const OVERRIDE_FIELDS = [
  // business type
  'NAICS 2-DIGIT' => 'Sector (2-digit NAICS)', 'NAICS CODE' => 'NAICS code', 'NAICS TITLE' => 'NAICS title', 'PRIMARY BUSINESS ACTIVITY' => 'Business activity', 'REVIEW NOTE' => 'Classification note',
  // name and location
  'DOING BUSINESS AS NAME' => 'Business name', 'LEGAL NAME' => 'Legal name', 'other_names' => 'Also known as', 'ADDRESS' => 'Street address',
  'ZIP CODE' => 'ZIP code', 'NEIGHBORHOOD' => 'Neighborhood', 'LATITUDE' => 'Latitude', 'LONGITUDE' => 'Longitude',
  'COMMUNITY AREA' => 'Community area number', 'COMMUNITY AREA NAME' => 'Community area', 'WARD' => 'Ward', 'PRECINCT' => 'Precinct',
  'POLICE DISTRICT' => 'Police district', 'SSA' => 'Special Service Area',
  // size (the OSHA injury reports give it for the places they cover)
  'EMPLOYEES' => 'Total number of employees',
  // licenses
  'PRIMARY LICENSE CODE' => 'Primary license code', 'PRIMARY LICENSE DESCRIPTION' => 'Primary license', 'multiple_licenses' => 'All license codes',
  'multiple_license_descriptions' => 'All licenses', 'LICENSE NUMBER' => 'License number', 'APPLICATION TYPE' => 'Application type',
  'LICENSE TERM START DATE' => 'License term start', 'LICENSE TERM EXPIRATION DATE' => 'License term end', 'DATE ISSUED' => 'Date issued',
  'LICENSE STATUS' => 'License status'];
// the place IDs whose business information and contacts the map team may edit: City licenses, Data Axle and Mergent listings,
// and the records the map adds from public sources (NLRB, City contracts, grants, inspections, property tax incentives ...)
const PUBLIC_RECORD_FILES = ['pta.json' => ['projects', 'Property tax incentive'], 'sbif.json' => ['grants', 'Small Business Improvement Fund'],
  'tif.json' => ['projects', 'TIF-funded project'], 'nof.json' => ['projects', 'Neighborhood Opportunity Fund'], 'tifworks.json' => ['projects', 'TIF Works'],
  'cdg.json' => ['grants', 'Community Development Grant'], 'contracts.json' => ['vendors', 'City contract'], 'nlrb.json' => ['establishments', 'NLRB petition'],
  'osha.json' => ['sites', 'OSHA inspection'], 'ita.json' => ['sites', 'OSHA injury report'], 'whd.json' => ['sites', 'Wage and Hour case'], 'food.json' => ['establishments', 'City food inspection'],
  'env.json' => ['new', 'City environmental record']];
function editable_place_id($id) { return (bool) preg_match('/^((\d+|DA|MG)-\d+|(NL|CC|EV|SB|TF|FI|NF|TW|OS|WH|CD|PT|IT|BV|LB|PC|SL|FC|AS|CF|EX|PR|BP|EP|PP|UA|TR|WN|SV|SI|LR|VF|PL)-[A-Za-z0-9][A-Za-z0-9-]*)$/', (string) $id); }
// the license fields come from the City's records: the map team does not change them (corrections made before are kept,
// until "Use City data")
const OVERRIDE_SOURCE_FIELDS = ['PRIMARY LICENSE CODE', 'PRIMARY LICENSE DESCRIPTION', 'multiple_licenses', 'multiple_license_descriptions', 'LICENSE NUMBER',
  'APPLICATION TYPE', 'LICENSE TERM START DATE', 'LICENSE TERM EXPIRATION DATE', 'DATE ISSUED', 'LICENSE STATUS'];
function naics_title($code) {
  static $all = null;
  if ($all === null) { $all = []; foreach (read_json('naics_codes.json', []) as $list) foreach ($list as [$c, $t]) $all[$c] = $t; }
  return $all[$code] ?? null;
}
function overrides_path() { return DATA_DIR . 'overrides.json'; }
function load_overrides() { return read_json('overrides.json', ['updated' => '', 'businesses' => []]) + ['businesses' => []]; }
/* $fields: only the fields that differ from the City data ('' = use the City value). Returns [record or null, problems]. */
function save_business_override($id, $fields, $by) {
  $clean = []; $bad = [];
  foreach (OVERRIDE_FIELDS as $f => $label) {
    if (!array_key_exists($f, $fields) || in_array($f, OVERRIDE_SOURCE_FIELDS, true)) continue;   // source data: not edited here
    $v = trim(preg_replace('/\s+/', ' ', (string) $fields[$f]));
    if ($v === '') continue;                                  // '' = keep the City's value
    if ($v === '__clear__') { $clean[$f] = ''; continue; }    // blank out the City's value
    if (mb_strlen($v) > 400) { $bad[] = "$label is too long"; continue; }
    if (in_array($f, ['LATITUDE', 'LONGITUDE'], true)) {
      if (!is_numeric($v) || ($f === 'LATITUDE' ? abs($v - 41.85) > 0.2 : abs($v + 87.70) > 0.2)) { $bad[] = "$label must be a coordinate in or near Greater Lawndale"; continue; }
    }
    if (preg_match('/DATE/', $f) && !preg_match('#^\d{1,2}/\d{1,2}/\d{4}$#', $v)) { $bad[] = "$label must be a date like 10/28/2026"; continue; }
    if ($f === 'ZIP CODE' && !preg_match('/^\d{5}$/', $v)) { $bad[] = 'ZIP code needs 5 digits'; continue; }
    if ($f === 'EMPLOYEES') { $v = str_replace([',', ' '], '', $v); if (!preg_match('/^\d{1,7}$/', $v)) { $bad[] = 'Total number of employees must be a whole number'; continue; } $v = (string) (int) $v; }
    if ($f === 'NEIGHBORHOOD') { $v = strtoupper($v); if (!preg_match("/^[A-Z][A-Z .'\/-]{1,40}$/", $v)) { $bad[] = 'Neighborhood must be a neighborhood or community area name'; continue; } }
    if ($f === 'NAICS 2-DIGIT' && !isset(SECTORS[$v])) { $bad[] = 'Sector ' . $v . ' is not a 2-digit NAICS sector'; continue; }
    if ($f === 'NAICS CODE') {
      // only 3- to 6-digit codes from the NAICS list (data/naics_codes.json), with the official title
      $v = preg_replace('/\D/', '', $v);
      $title = naics_title($v);
      if (strlen($v) < 3 || strlen($v) > 6 || $title === null) { $bad[] = 'NAICS code ' . $v . ' is not a NAICS code from the list (3 to 6 digits)'; continue; }
      $clean['NAICS TITLE'] = $title;
    }
    if ($f === 'NAICS TITLE' && isset($clean['NAICS TITLE'])) continue;   // the title comes with the code
    $clean[$f] = $v;
  }
  // the 6-digit code and the sector must agree; a sector can also be set on its own (with the code cleared)
  if (!empty($clean['NAICS CODE'])) {
    $two = substr($clean['NAICS CODE'], 0, 2);
    if (!empty($clean['NAICS 2-DIGIT']) && SECTORS[$clean['NAICS 2-DIGIT']] !== SECTORS[$two])
      $bad[] = 'NAICS code ' . $clean['NAICS CODE'] . ' belongs to ' . SECTORS[$two] . ', not ' . SECTORS[$clean['NAICS 2-DIGIT']] . '. Change the code, or clear it to set only the sector';
    $clean['NAICS 2-DIGIT'] = $two;
  }
  if ($bad) return [null, $bad];
  if (array_key_exists('NAICS 2-DIGIT', $clean)) {
    $clean['NAICS SECTOR'] = $clean['NAICS 2-DIGIT'] === '' ? '' : SECTORS[$clean['NAICS 2-DIGIT']];
    $clean['NAICS SOURCE'] = 'Corrected by the map team';
  }
  if (!empty($clean['NAICS CODE'])) {
    if (!isset($clean['NAICS TITLE'])) { $t = read_json('naics_titles.json', []); if (!empty($t[$clean['NAICS CODE']])) $clean['NAICS TITLE'] = $t[$clean['NAICS CODE']]; }
  }
  $fp = fopen(overrides_path() . '.lock', 'c'); flock($fp, LOCK_EX);
  $all = load_overrides();
  if ($fields) $clean += array_intersect_key($all['businesses'][$id]['fields'] ?? [], array_flip(OVERRIDE_SOURCE_FIELDS));   // kept unless the whole record goes back to the source data
  if ($clean) $all['businesses'][$id] = ['fields' => $clean, 'edited' => date('n/j/Y')];
  else unset($all['businesses'][$id]);
  $all['updated'] = date('n/j/Y');
  ksort($all['businesses']);
  write_json(overrides_path(), $all);
  flock($fp, LOCK_UN); fclose($fp);
  // Acronyms: when a corrected name is typed in mixed case, its all-capital words (e.g. "LKQ", "ABC123") are
  // remembered in data/acronyms.json so the map keeps them capitalized in every business name
  $acr = read_json('acronyms.json', []); $n = count($acr);
  foreach (['DOING BUSINESS AS NAME', 'LEGAL NAME', 'other_names'] as $f) {
    $v = $clean[$f] ?? '';
    if ($v === '' || $v === strtoupper($v)) continue;
    preg_match_all("/\\b[A-Z0-9][A-Z0-9&]*[A-Z][A-Z0-9&]*\\b|\\b[A-Z][A-Z0-9&]*\\b/", $v, $m);
    foreach ($m[0] as $w) if (strlen($w) >= 2 && preg_match('/[A-Z]/', $w) && !in_array($w, $acr, true)) $acr[] = $w;
  }
  if (count($acr) > $n) { sort($acr); write_json(DATA_DIR . 'acronyms.json', array_values($acr)); }
  // remember a corrected code and title so they are offered next time
  if (!empty($clean['NAICS CODE']) && !empty($clean['NAICS TITLE'])) {
    $t = read_json('naics_titles.json', []);
    if (empty($t[$clean['NAICS CODE']])) { $t[$clean['NAICS CODE']] = $clean['NAICS TITLE']; ksort($t); write_json(DATA_DIR . 'naics_titles.json', $t); }
  }
  return [$all['businesses'][$id] ?? null, []];
}

/* ---------------- one-time conversion from NAICS 2017 to NAICS 2022 ----------------
 * Uses data/naics_2017_to_2022.json, built from the Census Bureau's 2017-to-2022 concordance:
 *   {"codes": {"<2017 code>": ["<2022 code>", "<review note if 2022 split the code, else ''>"]}, "titles": {"<2022 code>": "<title>"}}
 * Converts every place a NAICS code is stored: the published businesses, retired businesses, the lookups the weekly
 * update uses, and administrators' corrections. Backs everything up first and records naics_version in meta.json.
 */
/* NAICS codes from a file, by license: a CSV with the City's license record ID (the ID column of Business Licenses, e.g.
 * 1938223-20270116), a NAICS code and a NAICS title. Each establishment on the map gets the code of its primary license
 * (or of another of its licenses when the file has none for the primary one). NAICS 2017 codes are converted to 2022 the
 * same way as the map's own conversion; codes that only name a sector (31-33, 44-45) are kept as the sector; "009990"
 * (insufficient information) leaves the establishment as it is. The team's corrections (Edit details) still come first on
 * the map, and later updates keep these codes like any other classification. businesses.json is backed up first. */
function import_naics_file($path, $who) {
  $fh = @fopen($path, 'r');
  if (!$fh) throw new RuntimeException("The NAICS file couldn't be read.");
  $head = array_map(fn($h) => strtoupper(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), fgetcsv($fh, 0, ',', '"', '') ?: []);
  $iId = array_search('ID', $head, true); $iCode = array_search('NAICS CODE', $head, true); $iTitle = array_search('NAICS TITLE', $head, true);
  if ($iId === false || $iCode === false) { fclose($fh); throw new RuntimeException('The NAICS file needs columns named ID, NAICS Code and NAICS Title.'); }
  $byLic = []; $rows = 0;
  while (($v = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    $id = trim((string) ($v[$iId] ?? '')); $code = trim((string) ($v[$iCode] ?? ''));
    if ($id === '' || $code === '') continue;
    $rows++;
    $lic = explode('-', $id)[0];   // the license number: the record ID is the license number and the term start
    $byLic[$lic] = [$code, trim((string) ($iTitle !== false ? ($v[$iTitle] ?? '') : ''))];
  }
  fclose($fh);
  if (!$rows) throw new RuntimeException('The NAICS file has no rows with an ID and a NAICS code.');
  $map = read_json('naics_2017_to_2022.json', []); $codes = $map['codes'] ?? []; $titles = $map['titles'] ?? [];
  $known = [];
  foreach ((read_json('naics_codes.json', []) ?: []) as $list) foreach ($list as [$c, $t]) $known[$c] = $t;
  $conv = function ($code, $title) use ($codes, $titles, $known) {   // -> [code, title, 2-digit, note] or null to leave as is
    if ($code === '009990' || !preg_match('/^\d{2}(-\d{2})?$|^\d{3,6}$/', $code)) return null;
    if (preg_match('/^(\d{2})-\d{2}$/', $code, $m)) return [$code, $title ?: (SECTORS[$m[1]] ?? ''), $m[1], ''];
    if (isset($known[$code])) return [$code, $known[$code], substr($code, 0, 2), ''];
    [$new, $note] = $codes[$code] ?? [$code, ''];
    return [$new, $titles[$new] ?? ($known[$new] ?? $title), substr($new, 0, 2), $note ? "NAICS 2017 code $code in the uploaded file. $note" : ''];
  };
  $stamp = date('Ymd-His'); $bk = DATA_DIR . 'backup/';
  if (!is_dir($bk)) mkdir($bk, 0755, true);
  copy(DATA_DIR . 'businesses.json', $bk . "businesses-$stamp.json");
  $biz = read_json('businesses.json', []);
  $report = ['rows' => $rows, 'set' => 0, 'same' => 0, 'no_info' => 0, 'converted' => 0, 'flagged' => 0, 'not_on_map' => 0];
  $used = [];
  $source = 'Map team NAICS coding file, uploaded ' . date('n/j/Y');
  foreach ($biz as &$b) {
    $lics = array_values(array_unique(array_filter(array_merge([(string) ($b['LICENSE NUMBER'] ?? '')], split_list($b['all_license_numbers'] ?? '')))));
    $hit = null;
    foreach ($lics as $l) if (isset($byLic[$l])) { $hit = $byLic[$l]; break; }   // the primary license first
    if (!$hit) continue;
    foreach ($lics as $l) $used[$l] = 1;
    $c = $conv($hit[0], $hit[1]);
    if ($c === null) { $report['no_info']++; continue; }
    [$code, $title, $two, $note] = $c;
    if ($code !== $hit[0]) $report['converted']++;
    if ($note) $report['flagged']++;
    if (($b['NAICS CODE'] ?? '') === $code && ($b['NAICS TITLE'] ?? '') === $title) { $report['same']++; continue; }
    $b['NAICS CODE'] = $code; $b['NAICS TITLE'] = $title; $b['NAICS 2-DIGIT'] = $two; $b['NAICS SECTOR'] = SECTORS[$two] ?? '';
    $b['NAICS SOURCE'] = $source; $b['REVIEW NOTE'] = $note;
    $report['set']++;
  }
  unset($b);
  $report['not_on_map'] = count(array_diff_key($byLic, $used));
  write_json(DATA_DIR . 'businesses.json', $biz);
  $report['date'] = date('n/j/Y g:i a'); $report['by'] = $who; $report['backup'] = $stamp;
  write_json(PRIVATE_DIR . 'naics_import_report.json', $report);
  return $report;
}
function naics_version() { return read_json('meta.json', [])['naics_version'] ?? '2017'; }
function convert_to_naics_2022($who) {
  if (naics_version() === '2022') throw new RuntimeException('The data is already on NAICS 2022.');
  $map = read_json('naics_2017_to_2022.json', []);
  if (empty($map['codes']) || empty($map['titles'])) throw new RuntimeException('data/naics_2017_to_2022.json is missing. Upload it and try again.');
  $codes = $map['codes']; $titles = $map['titles'];
  $conv = function ($code) use ($codes, $titles) {   // -> [new code, new title or null, note]
    $code = trim((string) $code);
    if ($code === '') return ['', null, ''];
    [$new, $note] = $codes[$code] ?? [$code, ''];
    return [$new, $titles[$new] ?? null, $note];
  };
  $stamp = date('Ymd-His');
  $bk = DATA_DIR . 'backup/';
  if (!is_dir($bk)) mkdir($bk, 0755, true);
  foreach (['businesses', 'retired', 'license_naics', 'activity_naics', 'naics_titles', 'overrides', 'meta'] as $f)
    if (is_file(DATA_DIR . "$f.json")) copy(DATA_DIR . "$f.json", $bk . "$f-naics2017-$stamp.json");

  $report = ['changed' => 0, 'same' => 0, 'flagged' => []];
  $fixRecord = function (&$b, $count) use ($conv, &$report) {
    $old = $b['NAICS CODE'] ?? '';
    [$new, $title, $note] = $conv($old);
    if ($old !== '') {
      $b['NAICS CODE'] = $new;
      if ($title !== null) $b['NAICS TITLE'] = $title;
      if ($new !== '') { $b['NAICS 2-DIGIT'] = substr($new, 0, 2); $b['NAICS SECTOR'] = SECTORS[substr($new, 0, 2)] ?? ($b['NAICS SECTOR'] ?? ''); }
      if ($note) $b['REVIEW NOTE'] = trim(($b['REVIEW NOTE'] ?? '') . ' ' . $note);
    }
    if (!empty($b['all_naics_codes']))
      $b['all_naics_codes'] = implode('; ', array_values(array_unique(array_map(fn($c) => $conv($c)[0], array_filter(array_map('trim', explode(';', $b['all_naics_codes'])))))));
    if ($count && $old !== '') {
      if ($note) $report['flagged'][] = ['id' => $b['ACCOUNT NUMBER'] . '-' . $b['SITE NUMBER'], 'name' => trim(str_replace('"', '', $b['DOING BUSINESS AS NAME'] ?: $b['LEGAL NAME'])), 'from' => $old, 'to' => $new, 'title' => $b['NAICS TITLE'], 'note' => $note];
      elseif ($new !== $old) $report['changed']++;
      else $report['same']++;
    }
  };
  foreach (['businesses.json' => true, 'retired.json' => false] as $file => $count) {
    $rows = read_json($file, []);
    foreach ($rows as &$b) $fixRecord($b, $count);
    unset($b);
    write_json(DATA_DIR . $file, $rows);
  }
  // lookups used by the weekly update
  $ln = read_json('license_naics.json', []);
  foreach ($ln as &$e) { if (($e['code'] ?? '') === '') continue; [$n, $t, $note] = $conv($e['code']); $e['code'] = $n; if ($t !== null) $e['title'] = $t; if ($note) $e['note'] = trim(($e['note'] ?? '') . ' ' . $note); }
  unset($e);
  write_json(DATA_DIR . 'license_naics.json', $ln);
  $an = read_json('activity_naics.json', []);
  foreach ($an as &$e) { [$n, $t] = $conv($e['code'] ?? ''); $e['code'] = $n; if ($t !== null) $e['title'] = $t; }
  unset($e);
  write_json(DATA_DIR . 'activity_naics.json', $an);
  write_json(DATA_DIR . 'naics_titles.json', $titles);
  // administrators' corrections
  $ov = load_overrides();
  foreach ($ov['businesses'] as &$o) {
    if (!isset($o['fields']['NAICS CODE']) || $o['fields']['NAICS CODE'] === '') continue;
    [$n, $t, $note] = $conv($o['fields']['NAICS CODE']);
    $o['fields']['NAICS CODE'] = $n;
    if ($t !== null) $o['fields']['NAICS TITLE'] = $t;
    $o['fields']['NAICS 2-DIGIT'] = substr($n, 0, 2);
    $o['fields']['NAICS SECTOR'] = SECTORS[substr($n, 0, 2)] ?? '';
  }
  unset($o);
  if (is_file(overrides_path())) write_json(overrides_path(), $ov);
  if (is_file(PRIVATE_DIR . 'staging.json')) unlink(PRIVATE_DIR . 'staging.json');   // a preview made with 2017 codes is stale
  $meta = read_json('meta.json', []);
  $meta['naics_version'] = '2022';
  $meta['naics_converted'] = date('n/j/Y');
  write_json(DATA_DIR . 'meta.json', $meta);
  $report['date'] = date('n/j/Y g:i a'); $report['by'] = $who; $report['backup'] = $stamp;
  write_json(PRIVATE_DIR . 'naics2022_report.json', $report);
  return $report;
}

/* ---------------- applying one change at a time ----------------
 * Accepting a change in the preview writes it to the live data straight away; rejecting it just takes it off the
 * preview list. The files a change touches are backed up once per preview, before the first change is applied. */
function apply_one_change(&$staged, $type, $id, $who) {
  $r = apply_changes($staged, [[$type, $id]], $who)[0];
  if (!$r['ok']) throw new RuntimeException($r['msg']);
  return $r['msg'];
}
/* Accept several changes from a preview at once: the files are read and written once, however many there are.
   Returns [['type', 'id', 'ok', 'msg'], ...] in the order given. */
function apply_changes(&$staged, $items, $who) {
  $fp = fopen(DATA_DIR . 'businesses.json.lock', 'c'); flock($fp, LOCK_EX);
  if (empty($staged['backup'])) {
    $staged['backup'] = date('Ymd-His');
    $bk = DATA_DIR . 'backup/';
    if (!is_dir($bk)) mkdir($bk, 0755, true);
    foreach (['businesses', 'retired', 'license_naics', 'meta'] as $f)
      if (is_file(DATA_DIR . "$f.json")) copy(DATA_DIR . "$f.json", $bk . "$f-{$staged['backup']}.json");
    foreach (['businesses', 'retired', 'license_naics', 'meta'] as $f) {   // keep the 20 most recent of each
      $files = glob($bk . "$f-[0-9]*.json") ?: []; rsort($files);
      foreach (array_slice($files, 20) as $old) unlink($old);
    }
  }
  $idOf = fn($b) => $b['ACCOUNT NUMBER'] . '-' . $b['SITE NUMBER'];
  $live = []; foreach (read_json('businesses.json', []) as $b) $live[$idOf($b)] = $b;
  $retired = read_json('retired.json', []);
  $byLicense = read_json('license_naics.json', []);
  $staging = []; foreach ($staged['businesses'] as $b) $staging[$idOf($b)] = $b;
  $retiringById = []; foreach ($staged['retiring'] as $r) $retiringById[$idOf($r)] = $r;
  $pending = [];   // type => [id => index in the change list]
  foreach (['added', 'returned', 'renewed', 'reclassified', 'retired'] as $t) foreach ($staged['changes'][$t] ?? [] as $i => $x) $pending[$t][$x['id']] = $i;
  $out = []; $handled = []; $dropRetired = []; $newRetired = [];
  foreach ($items as [$type, $id]) {
    try {
      if (!isset($staged['changes'][$type])) throw new RuntimeException('Unknown kind of change.');
      if (!isset($pending[$type][$id])) throw new RuntimeException('That change was already handled.');
      $newRec = $staging[$id] ?? null;
      if ($type === 'added' || $type === 'returned') {
        if (!$newRec) throw new RuntimeException('That business is missing from the preview.');
        $live[$id] = $newRec;
        foreach (site_ids($newRec) as $s) $dropRetired[$s] = 1;
        // remember its suggested code by license number so future updates keep it
        foreach (array_filter(array_map('trim', explode(';', $newRec['all_license_numbers'] ?? ''))) as $ln)
          if (!isset($byLicense[$ln]) && $newRec['NAICS CODE'] !== '')
            $byLicense[$ln] = ['code' => $newRec['NAICS CODE'], 'title' => $newRec['NAICS TITLE'], 'source' => $newRec['NAICS SOURCE'], 'note' => $newRec['REVIEW NOTE']];
        $msg = 'added to the map';
      } elseif ($type === 'retired') {
        $rec = $retiringById[$id] ?? null;
        if (!$rec) throw new RuntimeException('That business is missing from the preview.');
        unset($live[$id]); $newRetired[] = $rec;
        $msg = 'retired';
      } elseif ($type === 'renewed') {
        if (!$newRec) throw new RuntimeException('That business is missing from the preview.');
        $x = $staged['changes'][$type][$pending[$type][$id]];
        $oldId = $x['old'] ?? $id;
        if (!isset($live[$oldId])) throw new RuntimeException('That business is no longer on the map.');
        foreach (NAICS_KEYS as $k) $newRec[$k] = $live[$oldId][$k] ?? '';   // the classification on the map is kept
        unset($live[$oldId]); $live[$id] = $newRec;
        $msg = 'license details updated';
      } else throw new RuntimeException('This kind of change can\'t be applied.');
      $handled[$type][$id] = 1;
      $out[] = ['type' => $type, 'id' => $id, 'ok' => true, 'msg' => $msg];
    } catch (Throwable $e) { $out[] = ['type' => $type, 'id' => $id, 'ok' => false, 'msg' => $e->getMessage()]; }
  }
  if ($handled) {
    if ($dropRetired) $retired = array_values(array_filter($retired, function ($b) use ($dropRetired) { foreach (site_ids($b) as $s) if (isset($dropRetired[$s])) return false; return true; }));
    $retired = array_merge(array_reverse($newRetired), $retired);
    $live = array_values($live);
    usort($live, fn($a, $b) => [$a['ACCOUNT NUMBER'], $a['SITE NUMBER']] <=> [$b['ACCOUNT NUMBER'], $b['SITE NUMBER']]);
    $meta = read_json('meta.json', []);
    $meta['data_downloaded'] = $staged['downloaded'];
    $meta['last_update_run'] = date('n/j/Y g:i a');
    $meta['grace_days'] = GRACE_DAYS;
    $meta['counts'] = ['businesses' => count($live), 'retired_total' => count($retired)];
    write_json(DATA_DIR . 'license_naics.json', $byLicense);
    write_json(DATA_DIR . 'businesses.json', $live);
    write_json(DATA_DIR . 'retired.json', $retired);
    write_json(DATA_DIR . 'meta.json', $meta);
    // take the handled changes off the preview's lists
    $names = [];
    foreach ($handled as $t => $ids) {
      foreach ($staged['changes'][$t] as $x) if (isset($ids[$x['id']])) $names[$t][$x['id']] = $x['name'];
      $staged['changes'][$t] = array_values(array_filter($staged['changes'][$t], fn($x) => !isset($ids[$x['id']])));
    }
    $at = date('c');
    foreach ($out as $o) if ($o['ok']) $staged['done'][] = ['type' => $o['type'], 'id' => $o['id'], 'name' => $names[$o['type']][$o['id']] ?? '', 'decision' => 'accepted', 'by' => $who, 'at' => $at];
  }
  flock($fp, LOCK_UN); fclose($fp);
  return $out;
}
function reject_one_change(&$staged, $type, $id, $who) {
  foreach ($staged['changes'][$type] ?? [] as $i => $x) if ($x['id'] === $id) {
    array_splice($staged['changes'][$type], $i, 1);
    $staged['done'][] = ['type' => $type, 'id' => $id, 'name' => $x['name'], 'decision' => 'rejected', 'by' => $who, 'at' => date('c')];
    return;
  }
  throw new RuntimeException('That change was already handled.');
}

/* ---------------- inactive records (data/inactive.json) ----------------
 * An administrator makes a record inactive (closed, a duplicate, not a workplace, ...); the map and the directory then
 * leave it off, and the directory can still show it among inactive records. Kept apart from businesses.json, so the
 * weekly license update never undoes it:
 *   {"updated": "n/j/Y", "businesses": {"<id>": {"reason": "closed", "closed": "n/j/Y", "dup_of": "", "note": "", "by": "Name", "marked": "n/j/Y"}}}
 * "closed" is the date the reason took effect (the date a business closed, or the date it was confirmed).
 */
const INACTIVE_REASONS = ['closed' => 'No longer in business', 'duplicate' => 'Duplicate of another listing',
  'outside' => 'Outside North Lawndale and Little Village (moved, or wrongly located)', 'not_workplace' => 'Not a workplace (residence, ATM, mailbox, vacant lot)',
  'wrong' => 'Listing is wrong (no such business at this address)', 'other' => 'Other reason (explained in the note)',
  'merged' => 'Merged into another record'];
function inactive_path() { return DATA_DIR . 'inactive.json'; }
function load_inactive() { return read_json('inactive.json', ['updated' => '', 'businesses' => []]) + ['businesses' => []]; }
/* $date: '' to make the record active again, else the date (n/j/Y). Returns [record or null, problems]. */
function save_inactive($id, $date, $note, $byName, $reason = 'closed', $dupOf = '', $into = '') {
  $date = trim((string) $date); $note = mb_substr(trim((string) $note), 0, 200); $dupOf = mb_substr(trim((string) $dupOf), 0, 120);
  if ($date !== '') {
    if (!preg_match('#^\d{1,2}/\d{1,2}/\d{4}$#', $date)) return [null, ['The date must look like 10/28/2026']];
    if (!isset(INACTIVE_REASONS[$reason])) return [null, ['Choose a reason']];
    if ($reason === 'duplicate' && $dupOf === '') return [null, ['Say which listing it duplicates']];
    if ($reason === 'other' && $note === '') return [null, ['Explain the reason in the note']];
    if ($reason === 'merged') {   // a merge names the record that is kept; its data shows there from now on
      $recs = map_records();
      if (!isset($recs[$into]) || $into === $id) return [null, ['Choose the record to keep']];
      if (isset(load_inactive()['businesses'][$into])) return [null, ['The record to keep is inactive. Make it active again first, or choose another']];
      foreach (load_inactive()['businesses'] as $k => $x) if (($x['into'] ?? '') === $id) return [null, ['Other records are merged into this one. Undo those merges first, or merge them into the record you keep']];
      $dupOf = $recs[$into]['name'] . ', ' . $recs[$into]['address'];
    } else $into = '';
  }
  $fp = fopen(inactive_path() . '.lock', 'c'); flock($fp, LOCK_EX);
  $all = load_inactive();
  if ($date === '') unset($all['businesses'][$id]);
  else $all['businesses'][$id] = array_filter(['reason' => $reason, 'closed' => $date, 'dup_of' => in_array($reason, ['duplicate', 'merged'], true) ? $dupOf : '', 'into' => $into,
    'note' => $note, 'by' => $byName, 'marked' => date('n/j/Y')], fn($v) => $v !== '');
  $all['updated'] = date('n/j/Y');
  ksort($all['businesses']);
  write_json(inactive_path(), $all);
  flock($fp, LOCK_UN); fclose($fp);
  return [$all['businesses'][$id] ?? null, []];
}


/* ---------------- Every record on the map, for choosing the record to keep in a merge ----------------
 * City license records (data/businesses.json), Data Axle employers (data/axle.json) and establishments added from the
 * Mergent review (data/mergent_added.json), with administrators' corrections to names and addresses applied. */
function addr_key($a) {   // same rule as addrKey() in assets/common.js: house number, direction, street name
  $s = preg_replace('/\s+/', ' ', preg_replace('/\s+1\/2\b/', '', preg_replace('/[.,]/', ' ', strtoupper(trim((string) $a)))));
  if (!preg_match('/^(\d+)(?:\s*-\s*\d+)?\s+([NSEW])\s+(\S+)/', $s, $m)) return '';
  return $m[1] . ' ' . $m[2] . ' ' . preg_replace('/^(\d+)(ST|ND|RD|TH)$/', '$1', $m[3]);
}
/* $withJoined: also the records the map puts on another place at their address (for the update tools, which join new
   data to every record at an address); kept apart from the list without them */
function map_records($fresh = false, $withJoined = false) {
  static $cache = [];
  if (isset($cache[(int) $withJoined]) && !$fresh) return $cache[(int) $withJoined];
  $all = &$cache[(int) $withJoined]; $all = [];
  $ov = read_json('overrides.json', [])['businesses'] ?? [];
  $add = function ($r, $src) use (&$all, $ov) {
    $id = ($r['ACCOUNT NUMBER'] ?? '') . '-' . ($r['SITE NUMBER'] ?? '');
    if (!preg_match('/^(\d+|DA|MG)-\d+$/', $id)) return;
    $o = $ov[$id]['fields'] ?? ($ov[$id] ?? []);
    $f = fn($k) => trim((string) (is_array($o) && isset($o[$k]) && !is_array($o[$k]) ? $o[$k] : ($r[$k] ?? '')));
    $name = $f('DOING BUSINESS AS NAME') ?: $f('LEGAL NAME');
    $all[$id] = ['id' => $id, 'name' => $name, 'legal' => $f('LEGAL NAME'), 'address' => $f('ADDRESS'), 'zip' => substr($f('ZIP CODE'), 0, 5),
      'hood' => ucwords(strtolower($f('NEIGHBORHOOD'))), 'source' => $src, 'activity' => $f('NAICS TITLE') ?: $f('PRIMARY BUSINESS ACTIVITY'),
      'others' => $r['other_names'] ?? '', 'akey' => addr_key($f('ADDRESS'))];
  };
  // As on the map (applyAxle / applyMergent in assets/common.js): a Data Axle or Mergent listing at the same address as,
  // and with the same name as, a record already there is shown as part of that record, not as a record of its own.
  $byAddr = [];
  $here = function ($r) use (&$byAddr) { $k = addr_key($r['ADDRESS'] ?? ''); if ($k !== '') $byAddr[$k][] = $r; };
  $twin = function ($r) use (&$byAddr) {
    $at = $byAddr[addr_key($r['ADDRESS'] ?? '')] ?? [];
    foreach ($at as $o) if (same_business($r['DOING BUSINESS AS NAME'] ?? '', array_merge([$o['DOING BUSINESS AS NAME'] ?? '', $o['LEGAL NAME'] ?? ''], split_list($o['other_names'] ?? '')), count($at) >= 3)) return true;
    return false;
  };
  foreach (read_json('businesses.json', []) as $r) { $add($r, 'City license'); $here($r); }
  $axle = [];
  foreach ((read_json('axle.json', [])['employers'] ?? []) as $r) if (!$twin($r)) { $add($r, 'Data Axle'); $axle[] = $r; }
  foreach ($axle as $r) $here($r);
  foreach ((read_json('mergent_added.json', [])['employers'] ?? []) as $r) if (empty($r['ATTACH_TO']) && !$twin($r)) $add($r, 'Mergent');
  // the records the map adds from public sources (a grant, contract, inspection, petition or tax incentive whose workplace
  // isn't otherwise on the map), so they can be found and merged into the business they belong to
  $idx = []; foreach ($all as $r) if ($r['akey'] !== '') $idx[$r['akey']][] = $r;
  foreach (PUBLIC_RECORD_FILES as $file => [$list, $src]) {
    foreach ((read_json($file, [])[$list] ?? []) as $e) {
      $id = (string) ($e['key'] ?? ''); $name = trim((string) ($e['name'] ?? ''));
      // one named only for its address (a tax incentive, for one): under its first project's name, as the map shows it
      if ($name === '' && preg_match('/^\d/', (string) ($e['projects'][0]['name'] ?? ''))) $name = trim((string) $e['projects'][0]['name']);
      if ($id === '' || $name === '' || ($e['match'] ?? '') !== '' || isset($all[$id]) || !editable_place_id($id)) continue;
      // the map puts a record with no match on a place already at its address with a like name (J.named and the like in
      // assets/common.js), so it is not a place of its own and there is nothing to merge
      // (always for OSHA, Wage and Hour, Community Development, NOF and TIF Works; elsewhere only outside Greater Lawndale,
      // flagged w; never for OSHA injury reports). Records from the same source aren't counted: the map can show those twice.
      $how = PUBLIC_JOIN_BY_ADDRESS[$file] ?? '';
      if (!$withJoined && ($how === 'always' || ($how === 'w' && !empty($e['w'])))) {
        $nm2 = array_merge([$name], (array) ($e['also'] ?? []), (array) ($e['vendors'] ?? []), array_map(fn($p) => (string) ($p['name'] ?? ''), (array) ($e['projects'] ?? [])));
        if (map_named_at($idx, addr_key((string) ($e['address'] ?? '')), $nm2, $src)) continue;
      }
      $o = $ov[$id]['fields'] ?? [];
      $nm = trim((string) ($o['DOING BUSINESS AS NAME'] ?? '')) ?: $name; $ad = trim((string) ($o['ADDRESS'] ?? '')) ?: (string) ($e['address'] ?? '');
      $all[$id] = ['id' => $id, 'name' => $nm, 'legal' => '', 'address' => $ad, 'zip' => '', 'hood' => ucwords(strtolower((string) ($e['hood'] ?? $e['caName'] ?? ''))),
        'source' => $src, 'activity' => '', 'others' => implode(' ', (array) ($e['also'] ?? [])), 'akey' => addr_key($ad)];
      if ($all[$id]['akey'] !== '') $idx[$all[$id]['akey']][] = $all[$id];
    }
  }
  return $all;
}
/* The map's nameLike (assets/common.js): half the words (of 3+ letters) of the shorter name are in the other */
function map_join_words($s) { return array_unique(array_filter(explode(' ', map_norm_name($s)), fn($w) => strlen($w) > 2)); }
function map_name_like($a, $b) { $A = map_join_words($a); $B = map_join_words($b); if (!$A || !$B) return false;
  $n = count(array_intersect($A, $B)); return $n > 0 && $n / min(count($A), count($B)) >= 0.5; }
const PUBLIC_JOIN_BY_ADDRESS = ['osha.json' => 'always', 'whd.json' => 'always', 'cdg.json' => 'always', 'nof.json' => 'always', 'tifworks.json' => 'always',
  'pta.json' => 'w', 'sbif.json' => 'w', 'tif.json' => 'w', 'contracts.json' => 'w', 'nlrb.json' => 'w', 'food.json' => 'w', 'env.json' => 'w'];
function map_named_at($idx, $akey, $names, $notSource = '') {
  if ($akey === '') return false;
  foreach ($idx[$akey] ?? [] as $r) if ($r['source'] !== $notSource) foreach ($names as $n) if ($n !== '' && (map_name_like($n, $r['name']) || map_name_like($n, $r['legal']))) return true;
  return false;
}
function split_list($s) { return array_values(array_filter(array_map('trim', preg_split('/\s*;\s*/', (string) $s)))); }
/* Business names compared without punctuation and words like Inc, LLC, Company, The (normName in assets/common.js) */
function map_norm_name($s) {
  $s = preg_replace('/[^A-Z0-9 ]/', ' ', strtoupper(trim((string) $s)));
  $s = preg_replace('/\b(INC|INCORPORATED|LLC|L L C|CORP|CORPORATION|CO|COMPANY|LTD|THE|DBA|NFP|OF|AND|A)\b/', ' ', $s);
  return trim(preg_replace('/\s+/', ' ', $s));
}
const GENERIC_WORDS = ['AUTO', 'AUTOMOTIVE', 'REPAIR', 'REPAIRS', 'SERVICE', 'SERVICES', 'SVC', 'SVCS', 'CENTER', 'CTR', 'STORE', 'STORES', 'FOOD', 'FOODS',
  'GROCERY', 'GROCERIES', 'MARKET', 'RESTAURANT', 'REST', 'CHICAGO', 'LITTLE', 'VILLAGE', 'LAWNDALE', 'INTERNATIONAL', 'INTL', 'CHURCH', 'SHOP', 'SALES',
  'BODY', 'TIRE', 'TIRES', 'SUPPLY', 'SUPPLIES', 'FASHION', 'FASHIONS', 'BEAUTY', 'SALON', 'INSURANCE', 'TAX', 'GROUP', 'ENTERPRISES', 'TRAVEL', 'TOURS',
  'MART', 'LIQUOR', 'LIQUORS', 'EXPRESS', 'PIZZA', 'TACOS', 'TAQUERIA', 'CORP', 'WIRELESS', 'MOBILE', 'CLEANERS', 'MUFFLER', 'BRAKE', 'COMMUNITY',
  'HEALTH', 'MEDICAL', 'CLINIC', 'DENTAL', 'FAMILY', 'STUDIO', 'JEWELRY', 'JEWELERS', 'JEWELERY', 'SPORT', 'SPORTS', 'SHOES', 'STAFFING', 'TRAILER',
  'TRUCK', 'TRUCKS', 'BRIDAL', 'BOUTIQUE', 'PRODUCTIONS', 'DESIGN', 'DESIGNS', 'WASH', 'LAUNDRY', 'LAUNDROMAT', 'CELLULAR', 'PHONE', 'PHONES', 'BAKERY',
  'PANADERIA', 'CARNICERIA', 'DOLLAR', 'DISCOUNT', 'PLUS'];
/* The map's rule for "the same business" (sameBusiness in assets/common.js) */
function same_business($name, $others, $strict = false) {
  $a = map_norm_name($name); if ($a === '' || $a === 'N A') return false;
  foreach ($others as $o) {
    $b = map_norm_name($o); if ($b === '' || $b === 'N A') continue;
    if ($a === $b) return true;
    $wa = explode(' ', $a); $wb = explode(' ', $b);
    $inside = fn($x, $y) => !array_diff($x, $y);
    if (min(strlen($a), strlen($b)) >= 5 && ($inside($wa, $wb) || $inside($wb, $wa))) return true;
    if ($strict) continue;
    foreach ($wa as $w) if (strlen($w) >= 4 && !in_array($w, GENERIC_WORDS, true) && in_array($w, $wb, true)) return true;
  }
  return false;
}
/* How alike two names are: 'same' (identical once Inc, LLC, spaces and punctuation are dropped), 'contains' (one whole
 * name inside the other, e.g. "Lupita's" and "Lupita's Restaurant"), 'spelling' (a few letters apart: typos and
 * abbreviations), or ''. A shared word alone ("Kids", "Munoz") is not enough: it is common in shared buildings. */
function name_likeness($a, $b) {
  $x = map_norm_name($a); $y = map_norm_name($b);
  if ($x === '' || $y === '' || $x === 'N A' || $y === 'N A') return '';
  $nx = str_replace(' ', '', $x); $ny = str_replace(' ', '', $y);
  if ($nx === $ny) return 'same';
  $wx = explode(' ', $x); $wy = explode(' ', $y);
  $distinct = fn($w) => array_filter($w, fn($t) => strlen($t) >= 3 && !in_array($t, GENERIC_WORDS, true));
  if (min(strlen($nx), strlen($ny)) >= 5 && ((!array_diff($wx, $wy) && $distinct($wx)) || (!array_diff($wy, $wx) && $distinct($wy)))) return 'contains';
  if (min(strlen($nx), strlen($ny)) >= 6) {
    similar_text($nx, $ny, $pct);
    $lev = strlen($nx) <= 255 && strlen($ny) <= 255 ? levenshtein($nx, $ny) : 99;
    if ($pct >= 88 || $lev <= max(1, (int) floor(min(strlen($nx), strlen($ny)) / 7))) return 'spelling';
  }
  return '';
}
/* Suggested merges: two records at the same address whose names are the same or very alike. Leaves out inactive and
 * merged records and pairs an administrator marked "not the same" (admin/private/merge_dismissed.json). The record
 * suggested to keep is the City license record when there is one, then Data Axle, then Mergent. */
function merge_dismissed() { $p = PRIVATE_DIR . 'merge_dismissed.json'; return is_file($p) ? (json_decode(file_get_contents($p), true) ?: []) : []; }
function pair_key($a, $b) { return strcmp($a, $b) < 0 ? "$a|$b" : "$b|$a"; }
function merge_suggestions() {
  $recs = map_records(); $inact = load_inactive()['businesses']; $dis = merge_dismissed();
  $rank = fn($s) => ['City license' => 0, 'Data Axle' => 2, 'Mergent' => 3][$s] ?? 1;   // public records rank between the City license and the licensed lists
  $groups = [];
  foreach ($recs as $id => $r) if (!isset($inact[$id]) && $r['akey'] !== '') $groups[$r['akey']][] = $r;
  $out = [];
  foreach ($groups as $g) {
    $n = count($g); if ($n < 2) continue;
    for ($i = 0; $i < $n; $i++) for ($j = $i + 1; $j < $n; $j++) {
      [$a, $b] = [$g[$i], $g[$j]];
      if (isset($dis[pair_key($a['id'], $b['id'])])) continue;
      $best = '';
      // business names against each other, and each against the other's legal name (Data Axle often lists the legal name)
      $rankW = ['same' => 3, 'spelling' => 2, 'contains' => 1, '' => 0];
      foreach ([[$a['name'], $b['name']], [$a['legal'], $b['name']], [$a['name'], $b['legal']]] as [$x, $y]) {
        $l = name_likeness($x, $y);
        if ($rankW[$l] > $rankW[$best]) $best = $l;
      }
      if ($best === '') continue;
      if ($rank($b['source']) < $rank($a['source'])) [$a, $b] = [$b, $a];   // the record to keep first
      $out[] = ['keep' => $a, 'merge' => $b, 'why' => $best, 'same_source' => $a['source'] === $b['source'], 'exact' => name_likeness($a['name'], $b['name']) === 'same'];
    }
  }
  $order = ['same' => 0, 'spelling' => 1, 'contains' => 2];
  usort($out, fn($p, $q) => [$order[$p['why']], $p['keep']['name']] <=> [$order[$q['why']], $q['keep']['name']]);
  return $out;
}
/* Automatic merges: two records at the same address whose business names are the same (once punctuation and words like
 * Inc or LLC are dropped) are merged without anyone having to act, the record kept chosen as for a suggestion (City license,
 * then a public record, then Data Axle, then Mergent). Where three or more records match, all go into one. Runs when the
 * Merge records page opens and after a data update is accepted. Each is marked "by" AUTO_MERGE_BY and can be undone like
 * any merge; undoing one marks the pair "not the same", so it isn't merged again (bringing the pair back merges it again).
 * Records already merged into the record that goes are moved to the record kept.
 * Returns the number of records merged. */
const AUTO_MERGE_BY = 'Automatic (same name and address)';
function merge_auto() {
  $recs = map_records(true);
  $pairs = array_filter(merge_suggestions(), fn($x) => !empty($x['exact']));
  if (!$pairs) return 0;
  $fp = fopen(inactive_path() . '.lock', 'c'); flock($fp, LOCK_EX);
  $all = load_inactive(); $biz = &$all['businesses'];
  $hasIn = []; foreach ($biz as $k => $x) if (($x['into'] ?? '') !== '') $hasIn[$x['into']] = true;
  $to = [];   // merged in this run: id => the record it went into
  $root = function ($id) use (&$to) { while (isset($to[$id])) $id = $to[$id]; return $id; };
  $n = 0; $today = date('n/j/Y');
  foreach ($pairs as $x) {
    $keep = $root($x['keep']['id']); $gone = $root($x['merge']['id']);
    if ($keep === $gone || !isset($recs[$keep], $recs[$gone])) continue;
    if (isset($biz[$keep]) || isset($biz[$gone])) continue;   // inactive
    if (isset($hasIn[$gone])) foreach ($biz as $k => $y) if (($y['into'] ?? '') === $gone) {   // records merged into it go into the record kept
      $biz[$k]['into'] = $keep; $biz[$k]['dup_of'] = $recs[$keep]['name'] . ', ' . $recs[$keep]['address']; }
    $biz[$gone] = ['reason' => 'merged', 'closed' => $today, 'dup_of' => $recs[$keep]['name'] . ', ' . $recs[$keep]['address'], 'into' => $keep,
      'note' => 'Merged automatically: same name and address', 'by' => AUTO_MERGE_BY, 'marked' => $today];
    $to[$gone] = $keep; $hasIn[$keep] = true; $n++;
  }
  if ($n) { $all['updated'] = $today; ksort($biz); write_json(inactive_path(), $all); }
  flock($fp, LOCK_UN); fclose($fp);
  if ($n) { if (function_exists('log_activity')) log_activity('system', "merged $n record" . ($n === 1 ? '' : 's') . ' automatically (same name and address)'); map_records(true); }
  return $n;
}
function merge_auto_safe() { try { return merge_auto(); } catch (Throwable $e) { error_log('merge_auto: ' . $e->getMessage()); return 0; } }
function merge_dismiss($a, $b, $byName, $undo = false) {
  $p = PRIVATE_DIR . 'merge_dismissed.json';
  $fp = fopen($p . '.lock', 'c'); flock($fp, LOCK_EX);
  $d = merge_dismissed(); $k = pair_key($a, $b);
  if ($undo) unset($d[$k]); else $d[$k] = ['by' => $byName, 'at' => date('n/j/Y')];
  write_json($p, $d);
  flock($fp, LOCK_UN); fclose($fp);
}
/* Records matching a search (name, address or ID), records at the same address as $near first. Inactive records are left out. */
function find_records($q, $near = '', $exclude = '', $limit = 25) {
  $recs = map_records(); $inact = load_inactive()['businesses'];
  $q = strtoupper(trim((string) $q)); $words = array_filter(preg_split('/\s+/', preg_replace('/[^A-Z0-9 -]/', ' ', $q)));
  $nk = $near !== '' ? (isset($recs[$near]) ? $recs[$near]['akey'] : addr_key($near)) : '';
  $out = [];
  foreach ($recs as $id => $r) {
    if ($id === $exclude || isset($inact[$id])) continue;
    $hay = strtoupper("$id {$r['name']} {$r['legal']} {$r['address']} {$r['others']}");
    $hit = $words && !array_filter($words, fn($w) => strpos($hay, $w) === false);
    $same = $nk !== '' && $r['akey'] === $nk;
    if ($words ? !$hit : !$same) continue;   // a search must match; with no search, records at the same address
    $out[] = $r + ['same_address' => $same, 'score' => ($same ? 2 : 0) + ($hit ? 1 : 0)];
  }
  usort($out, fn($a, $b) => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);
  return array_map(fn($r) => array_diff_key($r, ['akey' => 1, 'score' => 1, 'others' => 1]), array_slice($out, 0, $limit));
}
/* Merges now in force: [{id, name, address, source, into, into_name, into_address, into_source, by, marked, note}] */
function list_merges() {
  $recs = map_records(); $out = [];
  foreach (load_inactive()['businesses'] as $id => $x) {
    if (($x['reason'] ?? '') !== 'merged') continue;
    $a = $recs[$id] ?? ['name' => $id, 'address' => '', 'source' => '']; $b = $recs[$x['into'] ?? ''] ?? ['name' => $x['dup_of'] ?? '', 'address' => '', 'source' => ''];
    $out[] = ['id' => $id, 'name' => $a['name'], 'address' => $a['address'], 'source' => $a['source'], 'into' => $x['into'] ?? '',
      'into_name' => $b['name'], 'into_address' => $b['address'], 'into_source' => $b['source'], 'by' => $x['by'] ?? '', 'marked' => $x['marked'] ?? '', 'note' => $x['note'] ?? ''];
  }
  usort($out, fn($a, $b) => strtotime($b['marked'] ?: '1/1/2000') <=> strtotime($a['marked'] ?: '1/1/2000'));
  return $out;
}

/* ---------------- Mergent review (admin/private/mergent_review.json -> data/mergent.json employers) ----------------
 * Mergent (D&B) establishments in North Lawndale and Little Village that are not on the map. An administrator adds or
 * skips each one; "Add" puts it on the map straight away (source "Other"), "Skip" or "Undo" takes it back off.
 *   private/mergent_review.json     {"created", "source", "candidates": [{key, suggested, flags, name, ..., record}]}
 *   private/mergent_decisions.json  {"<key>": {"decision": "add"|"skip"|"attach", "into"?, "into_name"?, "by": "Name", "at": "n/j/Y g:i a"}}
 * "attach" (same business as one already on the map): its Mergent data goes into that business's popup; no new marker.
 */
function mergent_review() {
  static $r = null;
  if ($r === null) { $p = PRIVATE_DIR . 'mergent_review.json'; $r = is_file($p) ? (json_decode(file_get_contents($p), true) ?: []) : []; }
  return $r;
}
function mergent_decisions() { $p = PRIVATE_DIR . 'mergent_decisions.json'; return is_file($p) ? (json_decode(file_get_contents($p), true) ?: []) : []; }
/* The establishments added from the review live in data/mergent_added.json, apart from data/mergent.json (the Mergent
   section for businesses already on the map), so a new mergent.json can be uploaded without losing what was added. */
function mergent_added() {
  $p = DATA_DIR . 'mergent_added.json';
  if (is_file($p)) return json_decode(file_get_contents($p), true) ?: ['employers' => []];
  $old = read_json('mergent.json', []);   // first version kept them in mergent.json
  return ['employers' => $old['employers'] ?? []];
}
/* Refresh added establishments from the current review list (after it is rebuilt with more fields), keyed by ID */
function mergent_resync() {
  $byKey = [];
  foreach (mergent_review()['candidates'] ?? [] as $c) $byKey[$c['key']] = $c['record'];
  $fp = fopen(DATA_DIR . 'mergent.json.lock', 'c'); flock($fp, LOCK_EX);
  $add = mergent_added(); $n = 0;
  foreach ($add['employers'] as $i => $e) {
    if (!isset($byKey[$e['ID']])) continue;
    $new = $byKey[$e['ID']];
    if (!empty($e['ATTACH_TO'])) $new['ATTACH_TO'] = $e['ATTACH_TO'];   // attached to a business already on the map
    if ($new != $e) { $add['employers'][$i] = $new; $n++; }
  }
  if ($n || !is_file(DATA_DIR . 'mergent_added.json')) { $add['updated'] = date('n/j/Y'); write_json(DATA_DIR . 'mergent_added.json', $add); }
  flock($fp, LOCK_UN); fclose($fp);
  return $n;
}
/* $decisions: [key => 'add'|'skip'|'' ('' = undecided again)]. Returns the number changed. */
function mergent_decide($decisions, $byName) {
  $byKey = [];
  foreach (mergent_review()['candidates'] ?? [] as $c) $byKey[$c['key']] = $c;
  $fp = fopen(DATA_DIR . 'mergent.json.lock', 'c'); flock($fp, LOCK_EX);
  $dec = mergent_decisions();
  $add = mergent_added();
  $emp = [];
  foreach ($add['employers'] ?? [] as $e) $emp[$e['ID']] = $e;
  $n = 0;
  foreach ($decisions as $key => $d) {
    $into = '';
    if (is_string($d) && preg_match('/^attach:((\d+|DA|MG)-\d+)$/', $d, $m)) {   // same business as one already on the map
      $into = $m[1]; $d = 'attach';
      $recs = map_records();
      if (!isset($recs[$into])) continue;
    }
    if (!isset($byKey[$key]) || !in_array($d, ['add', 'skip', 'attach', ''], true)) continue;
    if ($d === '') unset($dec[$key]);
    else $dec[$key] = array_filter(['decision' => $d, 'into' => $into, 'into_name' => $into ? $recs[$into]['name'] . ', ' . $recs[$into]['address'] : '', 'by' => $byName, 'at' => date('n/j/Y g:i a')]);
    if ($d === 'add') $emp[$key] = $byKey[$key]['record'];
    elseif ($d === 'attach') $emp[$key] = $byKey[$key]['record'] + ['ATTACH_TO' => $into];
    else unset($emp[$key]);
    $n++;
  }
  ksort($emp);
  write_json(DATA_DIR . 'mergent_added.json', ['updated' => date('n/j/Y'), 'employers' => array_values($emp)]);
  write_json(PRIVATE_DIR . 'mergent_decisions.json', $dec);
  flock($fp, LOCK_UN); fclose($fp);
  return $n;
}

/* ---------------- Food inspection review (admin/private/food_review.json -> data/food_added.json) ----------------
 * Establishments in the City's food inspections that match nothing on the map and were last inspected more than a year
 * ago (or were found out of business, or are mobile vendors or named for a person). An administrator adds each one to the
 * map (source "City food inspection record"), says it is the same as a business already on the map (its inspections go
 * into that business's popup), or skips it. All can be undone.
 *   private/food_review.json     {"created", "source", "candidates": [{key, suggested, flags, maybe, name, ..., record}]}
 *   private/food_decisions.json  {"<key>": {"decision": "add"|"skip"|"attach", "into"?, "into_name"?, "by", "at"}}
 *   data/food_added.json         {"updated", "establishments": [the records added or attached, as in data/food.json]}
 */
function food_review() {
  static $r = null;
  if ($r === null) { $p = PRIVATE_DIR . 'food_review.json'; $r = is_file($p) ? (json_decode(file_get_contents($p), true) ?: []) : []; }
  return $r;
}
function food_decisions() { $p = PRIVATE_DIR . 'food_decisions.json'; return is_file($p) ? (json_decode(file_get_contents($p), true) ?: []) : []; }
/* data/food.json with the establishments added or attached in the review */
function food_all() {
  $f = read_json('food.json', []);
  if (!$f) return $f;
  // establishments added or attached in the Food inspection review: their record as it stands in the current review list
  // (so they follow its date range, inspections since 7/1/2018); one no longer on the list has no inspections left
  $cand = [];
  foreach (food_review()['candidates'] ?? [] as $c) $cand[$c['key']] = $c['record'];
  $add = [];
  foreach ((read_json('food_added.json', [])['establishments'] ?? []) as $e) {
    if (!empty($f['records_shards'])) {
      if (!isset($cand[$e['key']])) continue;
      $r = $cand[$e['key']]; unset($r['facilities']);   // the inspections themselves are in data/food_records/
      $r['match'] = $e['match'] ?? '';
      if (!empty($e['new'])) $r['new'] = true; else unset($r['new']);
      $e = $r;
    }
    $add[] = $e;
  }
  // West Side and Southwest Side places: joined to the City-licensed business that holds the food license
  $idx = food_license_index();
  foreach ($f['establishments'] as &$e) {
    if (empty($e['w']) || ($e['match'] ?? '') !== '') continue;
    foreach (($e['lics'] ?? []) as $l) if (isset($idx[$l])) { $e['match'] = $idx[$l]; break; }
  }
  unset($e);
  $f['establishments'] = array_merge($f['establishments'], $add);
  return $f;
}
// license number -> account-site of the business holding it, from businesses.json (kept in private/public/ until that changes)
function food_license_index() {
  $src = DATA_DIR . 'businesses.json'; $c = PRIVATE_DIR . 'public/license_index.json';
  if (is_file($c) && filemtime($c) >= filemtime($src)) return json_decode((string) file_get_contents($c), true) ?: [];
  $idx = [];
  foreach (read_json('businesses.json', []) as $b) {
    $id = ($b['ACCOUNT NUMBER'] ?? '') . '-' . ($b['SITE NUMBER'] ?? '');
    $nums = array_merge([(string) ($b['LICENSE NUMBER'] ?? '')], preg_split('/\s*;\s*/', (string) ($b['all_license_numbers'] ?? '')));
    foreach ($nums as $n) if ($n !== '' && !isset($idx[$n])) $idx[$n] = $id;
  }
  if (!is_dir(PRIVATE_DIR . 'public/')) @mkdir(PRIVATE_DIR . 'public/', 0755, true);
  @file_put_contents($c, json_encode($idx));
  return $idx;
}
function food_decide($decisions, $byName) {
  $byKey = [];
  foreach (food_review()['candidates'] ?? [] as $c) $byKey[$c['key']] = $c;
  $fp = fopen(DATA_DIR . 'food.json.lock', 'c'); flock($fp, LOCK_EX);
  $dec = food_decisions();
  $est = [];
  foreach ((read_json('food_added.json', [])['establishments'] ?? []) as $e) $est[$e['key']] = $e;
  $n = 0; $recs = null;
  foreach ($decisions as $key => $d) {
    $into = '';
    if (is_string($d) && preg_match('/^attach:((\d+|DA|MG)-\d+)$/', $d, $m)) {   // same business as one already on the map
      $into = $m[1]; $d = 'attach';
      $recs = $recs ?? map_records();
      if (!isset($recs[$into])) continue;
    }
    if (!isset($byKey[$key]) || !in_array($d, ['add', 'skip', 'attach', ''], true)) continue;
    if ($d === '') unset($dec[$key]);
    else $dec[$key] = array_filter(['decision' => $d, 'into' => $into, 'into_name' => $into ? $recs[$into]['name'] . ', ' . $recs[$into]['address'] : '', 'by' => $byName, 'at' => date('n/j/Y g:i a')]);
    $r = $byKey[$key]['record'];
    if ($d === 'add') $est[$key] = $r + ['new' => true];
    elseif ($d === 'attach') { $r['match'] = $into; unset($r['new']); $est[$key] = $r; }
    else unset($est[$key]);
    $n++;
  }
  ksort($est);
  write_json(DATA_DIR . 'food_added.json', ['updated' => date('n/j/Y'), 'establishments' => array_values($est)]);
  write_json(PRIVATE_DIR . 'food_decisions.json', $dec);
  flock($fp, LOCK_UN); fclose($fp);
  return $n;
}


/* ---------------- Activity review (private/activity_review.json) ----------------
 * Places with no current City license and no dated record of any kind in the past 24 months are listed for the team to
 * review (map.html#activity-review). A team member marks one "still active" (it then leaves the list for 24 months: the
 * check counts as activity) or suggests it is no longer active; an Administrator makes it inactive with the usual tool
 * (data/inactive.json). {"<id>": {"status": "active"|"suggest", "date": "Y-m-d", "by": "Name", "note": "", "how": ""}} */
const ACTIVITY_HOW = ['visit' => 'Visited or saw it open', 'phone' => 'Phoned it', 'web' => 'Its website or social media is current', 'records' => 'Other records show it operating', 'other' => 'Other (in the note)'];
function activity_review_path() { return PRIVATE_DIR . 'activity_review.json'; }
function load_activity_review() { return read_json_path(activity_review_path(), []); }
function read_json_path($p, $def) { if (!is_file($p)) return $def; $d = json_decode((string) file_get_contents($p), true); return is_array($d) ? $d : $def; }
function save_activity_review($id, $status, $note, $how, $byName) {
  if (!in_array($status, ['active', 'suggest', 'undo'], true)) return [null, ['Choose active or not active']];
  $note = mb_substr(trim((string) $note), 0, 300); $how = isset(ACTIVITY_HOW[$how]) ? $how : '';
  if ($status === 'active' && $how === '') return [null, ['Say how you know it is still active']];
  if ($how === 'other' && $note === '') return [null, ['Explain in the note how you know']];
  $fp = fopen(activity_review_path() . '.lock', 'c'); flock($fp, LOCK_EX);
  $all = load_activity_review();
  if ($status === 'undo') unset($all[$id]);
  else $all[$id] = array_filter(['status' => $status, 'date' => date('Y-m-d'), 'by' => $byName, 'how' => $how, 'note' => $note], fn($v) => $v !== '');
  ksort($all);
  file_put_contents(activity_review_path(), json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
  flock($fp, LOCK_UN); fclose($fp);
  return [$all[$id] ?? null, []];
}
