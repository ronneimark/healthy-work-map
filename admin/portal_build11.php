<?php
/* ---------------- City-owned land (City-Owned Land Inventory) ----------------
 * The City's inventory of land it owns, has owned or manages (data.cityofchicago.org/d/aksk-kvfp, kept by the Department of
 * Planning and Development): each parcel's PIN, address, status (Owned by City, Leased, Sold, Not City Owned), the City
 * department or program managing it, its size, value, zoning, and whether it is offered for sale (ChiBlockBuilder).
 * Two files, for the 23 community areas:
 *   data/cityland_parcels.json  the parcels the City owns or leases now, and those it sold in the past 24 months (marked
 *                               as no longer City property): a map layer of its own (loaded only when chosen)
 *   data/cityland.json          the same parcels (owned, leased, or sold in the past 24 months) at the address of a place on
 *                               the map, joined to that place; land the City sold longer ago is left out;
 *                               a City department's place there (a police station, a library) is confirmed by it
 * Downloaded from the City's data portal; the same columns from the dataset's CSV export can be read instead. */
const PORTAL_CITYLAND_ID = 'aksk-kvfp';
const PORTAL_CITYLAND_NEED = ['PIN', 'ADDRESS', 'MANAGING ORGANIZATION', 'PROPERTY STATUS', 'COMMUNITY AREA NUMBER', 'LATITUDE', 'LONGITUDE'];   // (the portal's column names, in capitals)

function portal_build_cityland(&$log, $file = null) {
  $P = portal_places_at();
  $cur = read_json('cityland.json', []);
  $keyOf = []; $max = 0;
  foreach ($cur['sites'] ?? [] as $e) { $keyOf[$e['address']] = $e['key']; if (preg_match('/^CL-(\d+)$/', $e['key'], $m)) $max = max($max, (int) $m[1]); }
  $num = fn($v) => (float) preg_replace('/[^0-9.]/', '', (string) $v);
  $n = 0; $nIn = 0; $L = []; $A = []; $st = []; $updated = ''; $oldSold = 0;
  $since = date('Y-m-d', strtotime('-24 months'));   // (land sold before this is no longer the City's and is left out)
  $each = function ($x) use (&$n, &$nIn, &$L, &$A, &$st, &$updated, &$oldSold, $P, $num, $since) {
    $n++;
    $x = array_change_key_case($x, CASE_UPPER);
    $ca = trim((string) ($x['COMMUNITY AREA NUMBER'] ?? ''));
    if (!in_array($ca, WIDER_COMMUNITY_AREAS, true)) return;
    $lat = (float) ($x['LATITUDE'] ?? 0); $lon = (float) ($x['LONGITUDE'] ?? 0);
    if (!$lat || !$lon) { if (preg_match('/POINT \(([-\d.]+) ([-\d.]+)\)/', (string) ($x['LOCATION'] ?? ''), $m)) { $lon = (float) $m[1]; $lat = (float) $m[2]; } }
    $nIn++;
    $status = portal_ws($x['PROPERTY STATUS'] ?? ''); $st[$status ?: '(none)'] = ($st[$status ?: '(none)'] ?? 0) + 1;
    $org = portal_ws($x['MANAGING ORGANIZATION'] ?? ''); if (in_array($org, ['None', 'Other', 'See notes', '-', '0'], true)) $org = '';
    if ($status === 'Not City Owned' || $org === 'Obsolete PIN') return;
    $u = portal_iso_any($x['LAST UPDATE'] ?? ''); if ($u > $updated) $updated = $u;
    $a = strtoupper(portal_ws($x['ADDRESS'] ?? ''));
    $sq = $num($x['SQ. FT.'] ?? '') ?: $num($x['SQUARE FOOTAGE - CITY ESTIMATE'] ?? '');
    $p = [
      'pin' => preg_replace('/\D/', '', (string) ($x['PIN'] ?? '')), 'a' => $a, 's' => $status, 'o' => $org,
      'acq' => portal_iso_any($x['DATE OF ACQUISITION'] ?? ''), 'disp' => portal_iso_any($x['DATE OF DISPOSITION'] ?? ''),
      'sq' => (int) round($sq), 'v' => (int) round($num($x['LAND VALUE'] ?? '')), 'vd' => portal_iso_any($x['VALUATION DATE'] ?? ''),
      'z' => portal_ws($x['ZONING CLASSIFICATION'] ?? ''), 'w' => portal_ws($x['WARD'] ?? ''), 'ca' => $ca,
      'sale' => portal_ws($x['SALES STATUS'] ?? ''), 'use' => portal_ws($x['APPLICATION USE'] ?? '', 80), 'grp' => portal_ws($x['GROUPED PARCELS'] ?? '', 80),
      'open' => portal_iso_any($x['APPLICATION OPENS'] ?? ''), 'due' => portal_iso_any($x['APPLICATION DEADLINE'] ?? ''), 'round' => portal_ws($x['OFFER ROUND'] ?? ''),
      'url' => preg_match('#^https?://#', trim((string) ($x['APPLICATION URL'] ?? ''))) ? trim((string) $x['APPLICATION URL']) : '',
      'env' => portal_ws($x['SALE OFFERING STATUS'] ?? '', 120),
    ];
    // only what the City owns or leases now, or sold in the past 24 months
    $now = $status === 'Owned by City' || $status === 'Leased';
    if (!$now) { if ($status !== 'Sold' || $p['disp'] === '' || $p['disp'] < $since) { $oldSold++; return; } }
    if ($lat && $lon)
      $L[] = [round($lat, 6), round($lon, 6), $a, $p['pin'], $status === 'Leased' ? 'L' : ($now ? 'O' : 'S'), $org, $p['sq'], $p['v'], $p['vd'], $p['z'], $p['w'], $ca, $p['acq'],
        $p['sale'], $p['use'], $p['open'], $p['due'], $p['url'], $p['round'], $p['grp'], $p['env'], $p['disp']];
    // joined to the places at the address
    $k = addr_key($a); if ($k === '' || empty($P['at'][$k])) return;
    $A[$a]['k'] = $k;
    $A[$a]['p'][] = [$p['pin'], $p['s'], $p['o'], $p['acq'], $p['disp'], $p['sq'], $p['v'], $p['z']];
  };
  if ($file) {   // the dataset's CSV export
    $fh = portal_contrib_open($file);
    $head = fgetcsv($fh); if (!$head) throw new RuntimeException('The uploaded file is empty.');
    $head = array_map(fn($h) => strtoupper(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))), $head);
    foreach (PORTAL_CITYLAND_NEED as $c) if (!in_array($c, $head, true)) throw new RuntimeException("This doesn't look like the City-Owned Land Inventory: it has no \"$c\" column.");
    while (($r = fgetcsv($fh)) !== false) { if (count($r) < count($head)) $r = array_pad($r, count($head), ''); $each(array_combine($head, array_slice($r, 0, count($head)))); }
    fclose($fh); portal_rm(rtrim(portal_dir('contrib-unzip'), '/'));
    $log[] = number_format($n) . ' rows read from the uploaded file.';
  } else {
    portal_rows(PORTAL_CITYLAND_ID, '', PORTAL_CITYLAND_NEED, $each, $log);   // (some 20,000 rows: the map area is picked out here)
  }
  if (!$L && !$A) throw new RuntimeException(number_format($n) . ' rows read, but no City-owned parcels in the map area.');
  $sites = []; $new = 0; $kept = 0;
  foreach ($A as $a => $g) {
    usort($g['p'], fn($x, $y) => strcmp($y[3] ?: $y[4], $x[3] ?: $x[4]));
    if (isset($keyOf[$a])) { $key = $keyOf[$a]; $kept++; } else { $key = 'CL-' . (++$max); $new++; }
    $sites[] = ['key' => $key, 'match' => array_keys($P['at'][$g['k']]), 'address' => $a, 'p' => $g['p']];
  }
  usort($sites, fn($p, $q) => strcmp($p['address'], $q['address']));
  $when = $updated ? date('n/j/Y', strtotime($updated)) : '';
  portal_stage_file('cityland', 'cityland.json', ['source' => 'City of Chicago: City-Owned Land Inventory (Chicago Data Portal ' . PORTAL_CITYLAND_ID . ')', 'updated' => date('n/j/Y'), 'asOf' => $when, 'sites' => $sites]);
  portal_stage_file('cityland', 'cityland_parcels.json', ['source' => 'City of Chicago: City-Owned Land Inventory (Chicago Data Portal ' . PORTAL_CITYLAND_ID . ')', 'updated' => date('n/j/Y'), 'asOf' => $when,
    'cols' => ['lat', 'lon', 'address', 'pin', 'status', 'org', 'sqft', 'value', 'valued', 'zoning', 'ward', 'ca', 'acquired', 'sale', 'use', 'opens', 'deadline', 'url', 'round', 'group', 'env', 'sold'], 'parcels' => $L]);
  $owned = count(array_filter($L, fn($x) => $x[4] === 'O')); $sold = count(array_filter($L, fn($x) => $x[4] === 'S')); $leased = count($L) - $owned - $sold;
  $offered = count(array_filter($L, fn($x) => $x[16] !== '' && $x[16] >= date('Y-m-d')));
  $before = count(read_json('cityland_parcels.json', [])['parcels'] ?? []);
  $gone = count(array_diff(array_column($cur['sites'] ?? [], 'key'), array_column($sites, 'key')));
  arsort($st);
  return ['lines' => [number_format($n) . ' rows read, ' . number_format($nIn) . ' of them in the map area (' . implode(', ', array_map(fn($k, $v) => number_format($v) . ' ' . $k, array_keys($st), $st)) . ')' . ($when ? '; the inventory was last updated ' . $when : ''),
    'Map layer: ' . number_format(count($L)) . ' parcels the City owns (' . number_format($owned) . ') or leases (' . number_format($leased) . '), or sold in the past 24 months (' . number_format($sold) . ', marked as no longer City property); ' . number_format($oldSold) . ' sold earlier, or not dated, left out' . ($before ? ', ' . number_format($before) . ' before' : '') . ($offered ? '; ' . number_format($offered) . ' open for sale applications now' : ''),
    number_format(count($sites)) . ' addresses with a place on the map have City land, owned now or sold in the past 24 months (' . $kept . ' already joined, ' . $new . ' new' . ($gone ? ", $gone no longer in the inventory" : '') . ')']];
}
