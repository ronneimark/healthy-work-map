<?php
/* Workplace Record - Corporate Accountability progress reports (source "dceoca"): the yearly reports companies that get
 * State economic development assistance (EDGE tax credits, Enterprise Zone and High Impact Business exemptions, grants
 * and the like) must file with the Department of Commerce and Economic Opportunity under the Corporate Accountability for
 * Tax Expenditures Act (20 ILCS 715), from DCEO's Illinois Corporate Accountability site (one PDF a company, site and year).
 * Each report gives the assistance (program, amount, agreement), the project site's address and NAICS code, the
 * employees when the company applied and at the end of the report year (by job classification, with average wages and
 * the gain or loss), the jobs the agreement says will be created and retained, the hires still planned, whether the
 * assistance cut jobs at another Illinois site, and the company's explanation of any shortfall.
 * Kept: reports for project sites in Chicago, for the last five report years, joined to the place at the address with a
 * like name (or to the one place there).
 *   data/dceoca.json: {source, updated, years, sites: [{key CA-n, k, match, how, name, address, naics, reports: [{y, url,
 *     award, ag: [[program, amount, agreement]], app: [positions, full-time, part-time, temporary], now: [positions,
 *     full-time, +/-, part-time, +/-, temporary, +/-], asOf, cls: [[classification, average wage, positions, full-time,
 *     +/-]], create: [...], retain: [...], hire: [positions, payroll], other, note, signed}]}]}
 * The PDFs are made by Microsoft Reporting Services in plain Helvetica, so their text is read here directly.
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

define('DCEO_CA_BASE', getenv('GL_DCEO_CA_BASE') ?: 'https://dceoapps.ildceo.net/ilcorpacct/corpacct/');
const DCEO_CA_YEARS = 5;

/* ---------------- the PDF's text ---------------- */
// each page's text as lines, top to bottom, each line's pieces left to right joined by " | "
function portal_pdf_lines($pdf) {
  $pages = [];
  if (!preg_match_all('/<<([^>]*?\/Filter\s*\/FlateDecode[^>]*?)>>\s*stream\r?\n/s', $pdf, $mm, PREG_OFFSET_CAPTURE)) return [];
  foreach ($mm[0] as $i => [$hit, $off]) {
    $start = $off + strlen($hit);
    $len = preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)/', $mm[1][$i][0], $lm) ? (int) $lm[1] : 0;
    $raw = $len ? substr($pdf, $start, $len) : substr($pdf, $start, max(0, strpos($pdf, 'endstream', $start) - $start));
    $txt = @gzuncompress($raw); if ($txt === false) $txt = @gzinflate(substr($raw, 2)); if ($txt === false || strpos($txt, 'BT') === false) continue;
    $items = [];
    if (preg_match_all('/BT\b(.*?)\bET\b/s', $txt, $bt)) foreach ($bt[1] as $b) {
      $x = 0; $y = 0; $lead = 0;
      if (preg_match('/([\d.]+)\s+TL/', $b, $tl)) $lead = (float) $tl[1];
      if (!preg_match_all('/(?<dx>-?[\d.]+)\s+(?<dy>-?[\d.]+)\s+Td|\((?<s>(?:\\\\.|[^\\\\)])*)\)\s*Tj|T\*/s', $b, $ops, PREG_SET_ORDER)) continue;
      foreach ($ops as $o) {
        if (str_ends_with($o[0], 'Td')) { $x += (float) $o['dx']; $y += (float) $o['dy']; }
        elseif ($o[0] === 'T*') $y -= $lead;
        else {
          $s = preg_replace_callback('/\\\\([nrtbf()\\\\]|[0-7]{1,3})/', function ($m) { $map = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0c", '(' => '(', ')' => ')', '\\' => '\\']; return $map[$m[1]] ?? chr(octdec($m[1])); }, $o['s'] ?? '');
          $s = trim(mb_convert_encoding($s, 'UTF-8', 'Windows-1252'));
          if ($s !== '') $items[] = [$x, $y, $s];
        }
      }
    }
    // lines: pieces within 2 points of each other's height
    usort($items, fn($a, $b) => $b[1] <=> $a[1] ?: $a[0] <=> $b[0]);
    $lines = []; $cur = null; $row = [];
    foreach ($items as $it) {
      if ($cur !== null && abs($it[1] - $cur) > 2) { usort($row, fn($a, $b) => $a[0] <=> $b[0]); $lines[] = implode(' | ', array_column($row, 2)); $row = []; }
      if (!$row) $cur = $it[1];
      $row[] = $it;
    }
    if ($row) { usort($row, fn($a, $b) => $a[0] <=> $b[0]); $lines[] = implode(' | ', array_column($row, 2)); }
    $pages[] = $lines;
  }
  return $pages;
}

/* ---------------- one progress report ---------------- */
function portal_dceoca_parse(array $pages) {
  $L = array_merge(...($pages ?: [[]]));
  $r = ['y' => 0, 'name' => '', 'site' => '', 'award' => 0, 'ag' => [], 'address' => '', 'city' => '', 'naics' => '', 'other' => '', 'note' => '', 'signed' => '',
    'app' => null, 'now' => null, 'asOf' => '', 'cls' => [], 'create' => null, 'retain' => null, 'hire' => null];
  $nums = fn($parts) => array_map(fn($v) => (float) str_replace([',', '$'], '', $v), $parts);
  $mode = ''; $sec = ''; $noteOn = false;
  foreach ($L as $i => $l) {
    $p = array_map('trim', explode(' | ', $l));
    if (preg_match('/Annual Project Progress Reports for (\d{4})/', $l, $m)) { if (!$r['y']) { $r['y'] = (int) $m[1]; $r['name'] = $L[$i + 1] ?? ''; $r['site'] = $L[$i + 2] ?? ''; } $noteOn = false; continue; }
    if (preg_match('/^Page \d+ of \d+$/', $l) || $l === $r['name'] || $l === $r['site'] || str_starts_with($l, 'Corporate Accountability for Tax Expenditures Act')) { $noteOn = false; continue; }
    if (preg_match('/^I\. Development Assistance Agreements Awarded in (\d{4})/', $l, $m)) { $r['award'] = (int) $m[1]; $sec = 'I'; continue; }
    if (preg_match('/^II\. /', $l)) { $sec = 'II'; continue; }
    if (preg_match('/^III\. .*\| (\w+)$/', $l, $m)) { $r['other'] = $m[1]; $sec = ''; continue; }
    if (preg_match('/^IV\. /', $l)) { $sec = 'IV'; continue; }
    if ($sec === 'I') { if (count($p) === 3 && preg_match('/^[\d,.]+$/', $p[1])) $r['ag'][] = [$p[0], (float) str_replace(',', '', $p[1]), $p[2]]; continue; }
    if ($sec === 'II') {
      if ($p[0] === 'Address' && isset($p[1])) { $r['address'] = $p[1]; for ($k = $i + 1; $k < $i + 4 && isset($L[$k]); $k++) if (preg_match('/^(.+?),\s*([A-Z]{2})\s+(\d{5})/', $L[$k], $cm)) { $r['city'] = $cm[1]; break; } elseif (!preg_match('/^(Phone|United States)/', $L[$k]) && $r['city'] === '' && strpos($L[$k], '|') === false) $r['address'] .= ', ' . $L[$k]; }
      elseif (preg_match('/\(NAICS\)$/', $p[0]) && isset($p[1])) $r['naics'] = $p[1];
      continue;
    }
    if (preg_match('/^Number of Employees At the Time of Application/', $l)) { $mode = 'app'; continue; }
    if (preg_match('/^Number of Employees As of the Date of the Report(?: \(([\d\/]+)\))?/', $l, $m)) { $mode = 'now'; $r['asOf'] = portal_iso_any($m[1] ?? ''); continue; }
    if (preg_match('/would be Created at the Site/', $l)) { $mode = 'create'; continue; }
    if (preg_match('/would be Retained at the Site/', $l)) { $mode = 'retain'; continue; }
    if (preg_match('/Anticipated To Be Hired/', $l)) { $mode = 'hire'; continue; }
    if (preg_match('/^Job Creation Data Explanatory Notes/', $l)) { $mode = ''; continue; }
    if (preg_match('/please explain why not:$/', $l)) { $noteOn = true; continue; }
    if (preg_match('/^Signature on File \| (.+)$/', $l, $m)) { $r['signed'] = portal_iso_any($m[1]); $noteOn = false; continue; }
    if ($noteOn) { if (preg_match('/^(I,|designee of the recipient)/', $l)) { $noteOn = false; continue; } $r['note'] = trim($r['note'] . ' ' . $l); continue; }
    if ($mode === '') continue;
    if ($p[0] === 'Totals:') { $v = $nums(array_slice($p, 1)); if ($mode === 'hire') $r['hire'] = [$v[0] ?? 0, $v[1] ?? 0]; else $r[$mode] = $v; continue; }
    if ($mode === 'now' && count($p) >= 5 && !preg_match('/^(Job Classification|NONE)$/', $p[0]) && is_numeric(str_replace(',', '', $p[1]))) { $r['cls'][] = [$p[0], (float) $p[1], (float) $p[2], (float) $p[3], (float) $p[4]]; continue; }
    if ($mode === 'now' && count($p) === 1 && $r['cls'] && !preg_match('/^(Number|Job|Totals)/', $l)) { $r['cls'][count($r['cls']) - 1][0] = trim(end($r['cls'])[0] . ' ' . $l); }   // (a classification on two lines)
  }
  // the program, amount and agreement of each Section IV block, when Section I listed none
  if (!$r['ag']) foreach ($L as $i => $l) if (preg_match('/^Program Type \| (.+)$/', $l, $m)) $r['ag'][] = [$m[1], (float) str_replace(',', '', preg_replace('/^Assistance Amount \| /', '', $L[$i + 2] ?? '0')), preg_replace('/^Agreement Number \| /', '', $L[$i + 1] ?? '')];
  return $r;
}

/* ---------------- the list of reports ---------------- */
function portal_dceoca_list($html) {
  $rows = [];
  if (preg_match_all('#<tr[^>]*>\s*<td>\s*<a[^>]*href="([^"]+\.pdf)"[^>]*>.*?</a>\s*</td>(.*?)</tr>#si', $html, $m, PREG_SET_ORDER)) foreach ($m as $x) {
    preg_match_all('#<td[^>]*>(.*?)</td>#si', $x[2], $td);
    $c = array_map(fn($v) => portal_st_text($v), $td[1]);
    if (count($c) >= 4) $rows[] = ['url' => html_entity_decode($x[1]), 'name' => $c[0], 'site' => $c[1], 'award' => (int) $c[2], 'y' => (int) $c[3]];
  }
  return $rows;
}
function portal_dceoca_hidden($html) {
  $h = []; if (preg_match_all('#<input[^>]*type="hidden"[^>]*>#i', $html, $m)) foreach ($m[0] as $tag) if (preg_match('/name="([^"]+)"/', $tag, $n)) $h[$n[1]] = preg_match('/value="([^"]*)"/', $tag, $v) ? html_entity_decode($v[1]) : '';
  return $h;
}

function portal_build_dceoca(&$log) {
  @set_time_limit(3600);
  $ch = curl_init(); $jar = tempnam(sys_get_temp_dir(), 'ca');
  $get = function ($url, $post = null) use ($ch, $jar) {
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 180, CURLOPT_USERAGENT => ST_UA, CURLOPT_ENCODING => '', CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
      CURLOPT_POST => $post !== null, CURLOPT_POSTFIELDS => $post !== null ? http_build_query($post) : null, CURLOPT_HTTPGET => $post === null]);
    $b = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($b === false || $code >= 400) throw new RuntimeException("DCEO's Corporate Accountability site did not respond as expected (HTTP $code) for $url.");
    return $b;
  };
  $page = $get(DCEO_CA_BASE . 'ProgressReport.aspx');
  if (!preg_match('#<select[^>]*name="ReportYearList"[^>]*>(.*?)</select>#si', $page, $sm)) throw new RuntimeException('DCEO\'s list of progress reports no longer has its report year list, so its layout has changed.');
  preg_match_all('/value="(\d{4})"/', $sm[1], $ym); $years = array_map('intval', $ym[1]); rsort($years); $years = array_slice($years, 0, DCEO_CA_YEARS);
  $list = portal_dceoca_list($page); $shown = $list ? $list[0]['y'] : 0;
  foreach ($years as $y) {
    if ($y === $shown) continue;
    $f = portal_dceoca_hidden($page); $f['__EVENTTARGET'] = 'ReportYearList'; $f['__EVENTARGUMENT'] = ''; $f['ReportYearList'] = (string) $y; $f['AwardYearList'] = ''; $f['ProgramTypeList'] = '';
    $page = $get(DCEO_CA_BASE . 'ProgressReport.aspx', $f);
    $got = portal_dceoca_list($page); $list = array_merge($list, $got);
    portal_progress("report year $y listed");
  }
  curl_close($ch); @unlink($jar);
  if (!$list) throw new RuntimeException('DCEO\'s list of progress reports had no reports in it.');
  $chi = array_values(array_filter($list, fn($r) => preg_match('/\bChicago\b/i', $r['site']) && !preg_match('/\b(West|North|East|South)\s+Chicago\b|\bChicago\s+(Heights|Ridge)\b/i', $r['site'])));
  $log[] = count($list) . ' progress reports for report years ' . min($years) . ' to ' . max($years) . ', ' . count($chi) . ' for project sites named Chicago.';
  // read each Chicago report
  $reqs = []; foreach ($chi as $i => $r) $reqs[$i] = [DCEO_CA_BASE . ltrim($r['url'], '/'), null];
  $reps = []; $bad = 0; $notChi = 0;
  portal_st_many($reqs, 4, $fail, 'reports', function ($i, $pdf) use (&$reps, &$bad, &$notChi, $chi) {
    $p = portal_dceoca_parse(portal_pdf_lines($pdf));
    if (!$p['y'] || $p['address'] === '') { $bad++; return; }
    if (stripos($p['city'], 'Chicago') !== 0) { $notChi++; return; }
    $p['url'] = DCEO_CA_BASE . ltrim($chi[$i]['url'], '/'); $p['name'] = $p['name'] ?: $chi[$i]['name'];
    $reps[] = $p;
  });
  if ($fail) $log[] = "$fail reports could not be downloaded after two tries.";
  if ($bad) $log[] = "$bad reports could not be read (no report year or address found in the PDF).";
  if (!$reps) throw new RuntimeException('None of the Chicago progress reports could be read.' . ($bad ? ' Their layout may have changed.' : ''));
  // by address and company, joined to places
  [$keyOf, $max] = portal_keys_from('dceoca.json', 'CA', 'k');
  $by = [];
  foreach ($reps as $p) { $ak = addr_key(portal_contrib_addr(preg_replace('/,?\s+(?:(?:SUITE|STE|UNIT|FL|FLOOR|RM|ROOM|BLDG)\b|#).*$/i', '', $p['address']))); if ($ak === '') continue; $by[$ak . '|' . strtoupper(portal_tidy($p['name']))][] = $p; }
  $P = portal_places_at(); $sites = []; $how = ['name' => 0, 'one' => 0]; $none = 0; $many = 0;
  foreach ($by as $k => $g) {
    [$ak] = explode('|', $k);
    usort($g, fn($a, $b) => $b['y'] <=> $a['y']);
    [$ids, $hw] = portal_places_named($ak, array_unique(array_column($g, 'name')), false);
    if (!$ids) { $at = array_keys($P['at'][$ak] ?? []); if (!$at) { $none++; continue; } if (count($at) > 1) { $many++; continue; } $ids = $at; $hw = 'one'; }
    $how[$hw]++;
    $key = $keyOf[$k] ?? ($keyOf[$k] = 'CA-' . (++$max));
    $sites[] = ['key' => $key, 'k' => $k, 'match' => $ids, 'how' => $hw, 'name' => $g[0]['name'], 'address' => $g[0]['address'], 'naics' => $g[0]['naics'],
      'reports' => array_map(fn($p) => array_intersect_key($p, array_flip(['y', 'url', 'award', 'ag', 'app', 'now', 'asOf', 'cls', 'create', 'retain', 'hire', 'other', 'note', 'signed'])), $g)];
  }
  portal_stage_file('dceoca', 'dceoca.json', ['source' => 'Illinois Department of Commerce and Economic Opportunity: Corporate Accountability progress reports', 'updated' => date('n/j/Y'), 'years' => [min($years), max($years)], 'sites' => $sites]);
  return ['lines' => [count($reps) . ' progress reports for project sites in Chicago, report years ' . min($years) . ' to ' . max($years) . ', from ' . count($by) . ' companies and sites' . ($notChi ? " ($notChi more listed as Chicago have an address in another town)" : ''),
    count($sites) . ' joined to a place on the map: ' . $how['name'] . ' by name at the address, ' . $how['one'] . ' to the one place at the address',
    "Not joined: $none at an address with no place on the map (most are downtown, outside the map area), $many at an address with several places and none of a like name"]];
}

/* ---------------- EDGE tax credit agreements (source "edge") ----------------
 * DCEO's list of EDGE tax credit agreements signed since January 2015 (the table on its EDGE Agreements page, which it
 * loads from a JSON file): the company, the date executed, the project location (towns only), the new and retained jobs
 * the company must reach, the estimated value of the credit, whether the site is in an underserved area, and the agreement
 * itself (a PDF). Kept: agreements whose location names Chicago. The list gives no street address, so an agreement is
 * joined to a place by the company's Corporate Accountability report (which gives the site's address) when there is one,
 * and otherwise only by a name that fits a single place on the map.
 *   data/edge.json: {source, updated, sites: [{key ED-n, k, match, how, name, ag: [[date, location, new jobs, retained
 *     jobs, credit, underserved, agreement URL]]}]}
 */
define('DCEO_BASE', getenv('GL_DCEO_BASE') ?: 'https://dceo.illinois.gov');
const DCEO_EDGE_JSON = '/content/soi/dceo/en/expandrelocate/incentives/edgeagreements/jcr:content/responsivegrid/container/container_293684588/container/data_table_assets.datatableassets.json';
function portal_build_edge(&$log) {
  $raw = portal_st_get(DCEO_BASE . DCEO_EDGE_JSON, null, 'DCEO\'s EDGE agreements list');
  $j = json_decode($raw, true);
  if (!is_array($j['data'] ?? null) || count($j['data']) < 50) throw new RuntimeException('DCEO\'s EDGE agreements list did not come as expected (the page may have moved its table; check the address on this card\'s data sources).');
  $chi = []; $n = 0;
  foreach ($j['data'] as $r) {
    $n++;
    $name = portal_ws(is_array($r[0] ?? null) ? ($r[0][0] ?? '') : ($r[0] ?? '')); $pdf = is_array($r[0] ?? null) ? (string) ($r[0][1] ?? '') : '';
    $loc = portal_ws($r[2] ?? '');
    if ($name === '' || !preg_match('/\bChicago\b/i', $loc) || preg_match('/\b(West|North|East|South)\s+Chicago\b|\bChicago\s+(Heights|Ridge)\b/i', $loc)) continue;
    $chi[strtoupper($name)]['name'] = $name;
    $chi[strtoupper($name)]['ag'][] = [portal_iso_any($r[1] ?? ''), $loc, (int) preg_replace('/\D/', '', (string) ($r[3] ?? '')), (int) preg_replace('/\D/', '', (string) ($r[4] ?? '')), portal_amt($r[5] ?? ''), portal_ws($r[6] ?? ''), $pdf !== '' ? DCEO_BASE . $pdf : ''];
  }
  $log[] = "$n EDGE agreements on DCEO's list, " . array_sum(array_map(fn($g) => count($g['ag']), $chi)) . ' with locations naming Chicago, for ' . count($chi) . ' companies.';
  // addresses from the companies' Corporate Accountability reports (the staged update if there is one, else the map's)
  $ca = json_decode((string) @file_get_contents(portal_dir('dceoca') . 'files/dceoca.json'), true) ?: read_json('dceoca.json', []);
  $caBy = []; foreach ($ca['sites'] ?? [] as $s) $caBy[] = $s;
  [$P, $W] = portal_st_places();
  [$keyOf, $max] = portal_keys_from('edge.json', 'ED', 'k');
  $sites = []; $how = ['report' => 0, 'exact' => 0, 'close' => 0, 'start' => 0]; $why = ['none' => 0, 'several' => 0, 'person' => 0];
  foreach ($chi as $k => $g) {
    $ids = null; $hw = '';
    foreach ($caBy as $s) if (portal_st_same($s['name'], $g['name'], false) > 0) { $ids = $s['match']; $hw = 'report'; break; }
    if (!$ids) { [$ids, $hw] = portal_st_match($g['name'], false, $P, $W); if (!$ids) { $why[$hw]++; continue; } }
    $how[$hw]++;
    usort($g['ag'], fn($a, $b) => strcmp($b[0], $a[0]));
    $key = $keyOf[$k] ?? ($keyOf[$k] = 'ED-' . (++$max));
    $sites[] = ['key' => $key, 'k' => $k, 'match' => array_values($ids), 'how' => $hw, 'name' => $g['name'], 'ag' => $g['ag']];
  }
  portal_stage_file('edge', 'edge.json', ['source' => 'Illinois Department of Commerce and Economic Opportunity: EDGE tax credit agreements', 'updated' => date('n/j/Y'), 'sites' => $sites]);
  return ['lines' => [count($chi) . ' companies with EDGE tax credit agreements for Chicago locations (of ' . $n . ' agreements statewide since 2015)',
    count($sites) . ' joined to a place on the map: ' . $how['report'] . ' by the address in their Corporate Accountability report, ' . ($how['exact'] + $how['close']) . ' by a name that fits one place',
    'Not joined: ' . $why['none'] . ' with no place of that name on the map (most are downtown, outside the map area), ' . $why['several'] . ' whose name fits two or more places' . (empty($ca['sites']) ? ' (download the State incentive progress reports first, so their addresses can be used)' : '')]];
}
