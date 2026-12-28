<?php
/* Workplace Record - nursing home violations (source "idphnh"): the Illinois Department of Public Health's quarterly
 * reports of nursing homes it has acted against for violating the Nursing Home Care Act (dph.illinois.gov, one page a
 * quarter since 2017): the facility and its address, the docket (with a link to the Department's notice), the licensee
 * (the operating company), the survey date, each violation's type (AA the most serious, then A, B and C, or an
 * administrative warning), the sections of the Code and the fine, the total, and any final order.
 * Kept: facilities in Chicago, joined to the place at the facility's address with a like name (the facility's or the
 * licensee's), or to the places there when there are three or fewer.
 *   data/idphnh.json: {source, updated, from, quarters, sites: [{key NH-n, k, match, how, name, address, licensee,
 *     licAddr, cases: [[docket, survey date, quarter, [[type, fine, text]], total fine, notice URL, final order]]}]}
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

define('IDPH_BASE', getenv('GL_IDPH_BASE') ?: 'https://dph.illinois.gov');
const IDPH_NH_PATH = '/topics-services/health-care-regulation/nursing-homes/violator-quarterly-reports/';
const IDPH_NH_FROM = 2017;

function portal_idphnh_page($y, $q) {
  foreach (["$y/q$q-report.html", "$y-q$q-report.html"] as $p) {
    $ch = portal_st_curl(IDPH_BASE . IDPH_NH_PATH . $p);
    $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body !== false && $code < 400 && stripos($body, 'FACILITY NAME') !== false) return [$body, IDPH_BASE . IDPH_NH_PATH . $p];
    if ($body !== false && preg_match('/request is being verified|One moment, please/i', substr($body, 0, 20000))) throw new RuntimeException('The Department of Public Health\'s site sent a bot check instead of its report, so it is turning the server away.');
  }
  return [null, ''];
}
// a report page's facilities, each as label => value, with its violations and links
function portal_idphnh_parse($html, $url, $quarter) {
  $out = [];
  $html = preg_replace('#<(script|style)\b.*?</\1>#si', '', $html);
  $blocks = preg_split('/(?=FACILITY NAME\s*:)/i', $html);
  array_shift($blocks);
  foreach ($blocks as $b) {
    $pdf = preg_match('#href="([^"]+\.pdf)"#i', $b, $pm) ? $pm[1] : '';
    if ($pdf !== '' && !preg_match('#^https?://#', $pdf)) $pdf = IDPH_BASE . '/' . ltrim($pdf, '/');
    $t = html_entity_decode(strip_tags(preg_replace('#<br\s*/?>|</p>|</li>|</div>|</h\d>#i', "\n", $b)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $L = array_values(array_filter(array_map(fn($l) => portal_ws($l), explode("\n", $t)), fn($l) => $l !== ''));
    $r = ['name' => '', 'address' => '', 'city' => '', 'docket' => '', 'licensee' => '', 'licAddr' => '', 'licCity' => '', 'survey' => '', 'v' => [], 'total' => null, 'final' => '', 'pdf' => $pdf, 'q' => $quarter];
    foreach ($L as $l) {
      if (preg_match('/^(Footer|Helpful Links|\d(st|nd|rd|th) Quarter Report)\b/i', $l)) break;
      if (preg_match('/^FACILITY NAME\s*:\s*(.*)$/i', $l, $m)) $r['name'] = $m[1];
      elseif (preg_match('/^FACILITY ADDRESS\s*:\s*(.*)$/i', $l, $m)) $r['address'] = $m[1];
      elseif (preg_match('/^FACILITY CITY, STATE, ZIP\s*:\s*(.*)$/i', $l, $m)) $r['city'] = $m[1];
      elseif (preg_match('/^DOCKET NUMBER\s*:\s*(.*)$/i', $l, $m)) $r['docket'] = $m[1];
      elseif (preg_match('/^LICENSEE INFO\s*:\s*(.*)$/i', $l, $m)) $r['licensee'] = $m[1];
      elseif (preg_match('/^LICENSEE ADDRESS\s*:\s*(.*)$/i', $l, $m)) $r['licAddr'] = $m[1];
      elseif (preg_match('/^LICENSEE CITY, STATE, ZIP\s*:\s*(.*)$/i', $l, $m)) $r['licCity'] = $m[1];
      elseif (preg_match('/^Survey Date\s*(?:–|—|-)?\s*(\d{1,2}\/\d{1,2}\/\d{4})/iu', $l, $m)) $r['survey'] = portal_iso_any($m[1]);
      elseif (preg_match('/^Type (AA|A|B|C)\b/i', $l, $m)) $r['v'][] = [strtoupper($m[1]), preg_match('/fine of \$([\d,]+(?:\.\d+)?)/i', $l, $f) ? (float) str_replace(',', '', $f[1]) : 0, $l];
      elseif (preg_match('/^Administrative Warning/i', $l)) $r['v'][] = ['W', 0, $l];
      elseif (preg_match('/^Total Fines?\s*:?\s*\$([\d,]+(?:\.\d+)?)/i', $l, $m)) $r['total'] = (float) str_replace(',', '', $m[1]);
      elseif (preg_match('/^FINAL ORDER\b/i', $l)) $r['final'] = $l;
    }
    if ($r['name'] !== '') $out[] = $r;
  }
  return $out;
}
function portal_build_idphnh(&$log) {
  @set_time_limit(1800);
  $y1 = (int) date('Y'); $all = []; $quarters = []; $miss = [];
  for ($y = IDPH_NH_FROM; $y <= $y1; $y++) for ($q = 1; $q <= 4; $q++) {
    if ($y === $y1 && ($q - 1) * 3 + 1 > (int) date('n')) break;
    [$h, $url] = portal_idphnh_page($y, $q);
    portal_progress("$y Q$q read");
    if ($h === null) { $miss[] = "$y Q$q"; continue; }
    $rows = portal_idphnh_parse($h, $url, "$y Q$q"); $quarters[] = "$y Q$q";
    foreach ($rows as $r) $all[] = $r;
  }
  if (!$all) throw new RuntimeException('No quarterly reports of nursing home violations could be read from the Department of Public Health\'s site, so their pages may have moved.');
  $last = end($quarters); $gap = array_filter($miss, fn($x) => strcmp(str_replace(' Q', '', $x), str_replace(' Q', '', $last)) < 0);
  $log[] = count($quarters) . ' quarterly reports read (' . $quarters[0] . ' to ' . $last . '), ' . number_format(count($all)) . ' facility actions in Illinois.' . ($gap ? ' Not found on the site: ' . implode(', ', $gap) . '.' : '') . ' Reports after ' . $last . ' are not posted yet.';
  // Chicago facilities, by address
  [$keyOf, $max] = portal_keys_from('idphnh.json', 'NH', 'k');
  $by = []; $nChi = 0;
  foreach ($all as $r) {
    if (stripos($r['city'], 'CHICAGO') !== 0) continue;
    $nChi++;
    $ak = addr_key(portal_contrib_addr($r['address'])); if ($ak === '') continue;
    $by[$ak]['rows'][] = $r;
  }
  $P = portal_places_at(); $sites = []; $how = ['name' => 0, 'addr' => 0]; $none = 0; $many = 0;
  foreach ($by as $ak => $g) {
    usort($g['rows'], fn($a, $b) => strcmp($b['survey'], $a['survey']));
    $r0 = $g['rows'][0];
    $names = array_values(array_unique(array_filter(array_merge(array_column($g['rows'], 'name'), array_column($g['rows'], 'licensee')))));
    [$ids, $hw] = portal_places_named($ak, $names, false);
    if (!$ids) { $at = array_keys($P['at'][$ak] ?? []); if (!$at) { $none++; continue; } if (count($at) > 3) { $many++; continue; } $ids = $at; $hw = 'addr'; }
    $how[$hw]++;
    $k = $ak; $key = $keyOf[$k] ?? ($keyOf[$k] = 'NH-' . (++$max));
    $cases = array_map(fn($r) => [$r['docket'], $r['survey'], $r['q'], $r['v'], $r['total'] ?? array_sum(array_column($r['v'], 1)), $r['pdf'], $r['final']], $g['rows']);
    $sites[] = ['key' => $key, 'k' => $k, 'match' => $ids, 'how' => $hw, 'name' => $r0['name'], 'address' => $r0['address'], 'licensee' => $r0['licensee'], 'licAddr' => trim($r0['licAddr'] . ', ' . $r0['licCity'], ', '), 'cases' => $cases];
  }
  portal_stage_file('idphnh', 'idphnh.json', ['source' => 'Illinois Department of Public Health: quarterly reports of nursing home violations', 'updated' => date('n/j/Y'), 'from' => IDPH_NH_FROM, 'quarters' => [$quarters[0], end($quarters)], 'sites' => $sites]);
  $nCases = array_sum(array_map(fn($s) => count($s['cases']), $sites));
  return ['lines' => [number_format($nChi) . ' actions against nursing homes in Chicago in the Department\'s quarterly reports, ' . $quarters[0] . ' to ' . end($quarters) . ', at ' . count($by) . ' addresses',
    count($sites) . " nursing homes joined to a place on the map, with $nCases actions: " . $how['name'] . ' by name at the address, ' . $how['addr'] . ' to the places at the address (three or fewer)',
    "Not joined: $none at an address with no place on the map (most are outside the map area), $many at an address with more than three places and none of a like name"]];
}
