<?php
/* Workplace Record - Illinois Workers' Compensation Commission decisions (source "iwcc"): the Commission-level decisions
 * in workers' compensation cases (iwcc.illinois.gov, Commission-Level Decisions: a monthly index PDF since 2014, some 400
 * decisions a year), on appeals from arbitrators' decisions and on the Insurance Compliance Division's petitions for
 * penalties against employers that failed to carry workers' compensation insurance.
 * Each month's index lists the decision number, the case number, the case name ("Worker v. Employer"), the commissioner,
 * the proceeding type and the date. The index PDFs are read in the team member's browser (they come through this server,
 * see assets/pdf_rows.js), which sends back each row; the server keeps only the employer's side (never the worker's
 * name), adds the new months to what it has kept (in its own folder, as the Commission's page may drop old months), and
 * joins an employer to the map when its name is the name of a single place on the map (as for State grants).
 *   data/iwcc.json: {source, updated, from, to, n, sites: [{key WC-n, k, match, how, name, cases: [[decision number, case
 *     number, date, proceeding type, kind ("ic": an Insurance Compliance penalty case; "": a worker's claim), URL of the
 *     month's decisions PDF]]}]}
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

define('IWCC_BASE', getenv('GL_IWCC_BASE') ?: 'https://iwcc.illinois.gov');
const IWCC_PAGE = '/resources/resources-for/decisions.html';
function portal_iwcc_store_path() { return portal_dir() . 'iwcc-decisions.json'; }
function portal_iwcc_cands_path() { return portal_dir() . 'iwcc-cands.json'; }
function portal_iwcc_store() { $S = json_decode((string) @file_get_contents(portal_iwcc_store_path()), true); return is_array($S) ? $S + ['months' => [], 'd' => []] : ['months' => [], 'd' => []]; }

/* the months on the Commission's page: [index PDF URL => [label, decisions PDF URL]] */
function portal_iwcc_months() {
  $h = portal_st_get(IWCC_BASE . IWCC_PAGE, null, 'The Workers\' Compensation Commission\'s decisions page');
  preg_match_all('/<a\b[^>]*href="([^"]+\.pdf)"[^>]*>(.*?)<\/a>/is', $h, $m, PREG_SET_ORDER);
  $out = []; $cur = null;
  foreach ($m as $a) {
    $url = html_entity_decode($a[1]); $text = trim(preg_replace('/[\s\x{200B}\x{00A0}]+/u', ' ', strip_tags(html_entity_decode($a[2]))));
    $file = rawurldecode(basename(parse_url($url, PHP_URL_PATH) ?: ''));
    if (stripos($file, 'index') !== false && !preg_match('/corrected/i', $file)) {
      $abs = preg_match('#^https?://#', $url) ? $url : IWCC_BASE . $url;
      $out[$abs] = [$text !== '' ? $text : $file, '']; $cur = $abs;
    } elseif ($cur && $out[$cur][1] === '' && preg_match('/^decisions?\b/i', $text)) $out[$cur][1] = preg_match('#^https?://#', $url) ? $url : IWCC_BASE . $url;
  }
  if (count($out) < 12) throw new RuntimeException('The Workers\' Compensation Commission\'s decisions page did not list its monthly indexes as expected; its page may have changed.');
  return $out;
}
/* step 1: the months not yet read */
function portal_iwcc_list() {
  $M = portal_iwcc_months(); $S = portal_iwcc_store();
  $todo = []; foreach ($M as $u => [$label, $dec]) if (empty($S['months'][$u]['n'])) $todo[] = ['url' => $u, 'label' => $label, 'dec' => $dec];
  write_json(portal_iwcc_cands_path(), ['when' => date('c'), 'months' => $M, 'cands' => $todo]);
  return ['n' => count($M), 'cands' => array_map(fn($c, $i) => ['i' => $i, 'title' => $c['label']], $todo, array_keys($todo))];
}
/* step 2: one index PDF, for the browser to read */
function portal_iwcc_pdf($i) {
  $c = json_decode((string) @file_get_contents(portal_iwcc_cands_path()), true)['cands'][(int) $i] ?? null;
  if (!$c) { http_response_code(404); exit; }
  $ch = portal_st_curl($c['url']); $b = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  if ($b === false || $code >= 400 || substr($b, 0, 5) !== '%PDF-') { http_response_code(502); exit; }
  header('Content-Type: application/pdf'); header('Cache-Control: no-store'); echo $b; exit;
}
/* the employer's side of a case name, and what kind of case it is ("ic": Insurance Compliance) - or null */
function portal_iwcc_parties($name) {
  $n = portal_ws(preg_replace('/\b\d{2}\s*(?:INC|WC|OD|QX|W)\s*0*\d{3,7}\b/i', ' ', (string) $name));
  $p = preg_split('/\s+v(?:s)?\.?\s+/i', $n, 2);
  if (count($p) < 2 || trim($p[1]) === '') return null;
  $kind = preg_match('/insurance\s+compl/i', $p[0]) ? 'ic' : '';
  $r = $p[1];
  if (preg_match('/\s+v(?:s)?\.?\s+/i', $r)) return null;   // (two rows' names run together in the index: the employer can't be told apart)
  $r = preg_replace('/\([^)]*\)?/', ' ', $r);
  $r = preg_replace('/\s*(?:&|\bAND\b|\/)\s*(?:ILLINOIS\s+ST(?:ATE)?\.?\s+TREAS.*|(?:THE\s+)?IWBF\b.*|STATE\s+OF\s+ILLINOIS\s*$)/i', '', $r);
  if (preg_match('/\b(?:PRESIDENT(?:\s*\/\s*SECRETARY)?|OWNER|OFFICER)\s+OF\s+(.+)$/i', $r, $m)) $r = $m[1];
  elseif (preg_match('/^(.*?)\s*\b(?:D\/B\/A|DBA)\s+(.+)$/i', $r, $m)) $r = preg_match('/\bINDV\b|\bINDIVIDUALLY\b|^\s*$/i', $m[1]) || str_word_count($m[1]) <= 3 && !preg_match('/\b(INC|LLC|CORP|CO|COMPANY|LTD|GROUP|LOGISTICS|SERVICES?)\b/i', $m[1]) ? $m[2] : trim($m[1]) . ' / ' . $m[2];   // (an owner doing business as a company: the company; a company doing business as another: both)
  $r = portal_ws(preg_replace('/,?\s*(et\.?\s*al\.?)\s*$/i', '', $r));
  $r = trim(preg_replace('/(\s+(AND|&))+\s*$/i', '', $r), " ,.;");
  return $r === '' ? null : [$r, $kind];
}
function portal_iwcc_date($s) {
  $s = trim((string) $s);
  if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $s, $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
  $t = strtotime(str_replace('.', '', $s)); return $t ? date('Y-m-d', $t) : '';
}
/* step 3: the rows the browser read, added to what was kept, and the map's file */
function portal_build_iwcc(&$log, $arg = null) {
  $file = is_array($arg) ? ($arg[1] ?? '') : '';
  $raw = is_file($file) ? @gzdecode((string) file_get_contents($file)) : false;
  $R = $raw !== false ? json_decode($raw, true) : null;
  if (!is_array($R) || !isset($R['rows'])) throw new RuntimeException('The indexes\' rows did not reach the server in one piece. Try again.');
  $CF = json_decode((string) @file_get_contents(portal_iwcc_cands_path()), true);
  if (!is_array($CF)) throw new RuntimeException('The list of months to read is gone; start again from this card.');
  $S = portal_iwcc_store(); $newM = 0; $newD = 0; $failed = [];
  foreach ($CF['months'] ?? [] as $u => [$label, $dec]) { $S['months'][$u]['label'] = $label; $S['months'][$u]['dec'] = $dec; $S['months'][$u]['n'] ??= 0; }
  foreach ($R['rows'] as $row) {
    $c = $CF['cands'][(int) ($row['i'] ?? -1)] ?? null; if (!$c) continue;
    $rows = json_decode((string) ($row['t'] ?? ''), true);
    if (!is_array($rows) || !$rows) { $failed[] = $c['label']; continue; }
    $n = 0;
    foreach ($rows as $x) {
      $d = strtoupper(preg_replace('/\s+/', '', (string) ($x['d'] ?? ''))); $case = strtoupper(preg_replace('/\s+/', '', (string) ($x['c'] ?? ''))); $date = portal_iwcc_date($x['f'] ?? '');
      if (!preg_match('/^\d\dIWCC\d{4}$/', $d)) { if ($case === '' || $date === '') continue; $d = $case . '@' . $date; }   // (an index whose decision numbers were cut off)
      $pt = portal_iwcc_parties($x['n'] ?? ''); $n++;
      if (!isset($S['d'][$d])) $newD++;
      // the worker's name is never kept: only the employer's side of the case name
      $S['d'][$d] = [$case, $pt ? $pt[0] : '', portal_ws($x['t'] ?? ''), $date, $c['url'], $pt ? $pt[1] : ''];
    }
    $S['months'][$c['url']]['n'] = $n; $newM++;
  }
  ksort($S['d']); write_json(portal_iwcc_store_path(), $S);
  // join employers to the map
  [$P, $W] = portal_st_places(); $memo = []; $by = []; $noName = 0; $joined = 0; $ic = 0;
  foreach ($S['d'] as $d => [$case, $resp, $proc, $date, $mu, $kind]) {
    if ($resp === '') { $noName++; continue; }
    $U = strtoupper($resp);
    if (!array_key_exists($U, $memo)) {
      $memo[$U] = null;
      $names = array_values(array_unique(array_filter(array_merge([$resp], preg_split('/\s*\/\s*|;\s*|\s+AND\s+(?=[A-Z])|\s+(?:AKA|A\/K\/A|F\/K\/A|N\/K\/A)\s+/i', $resp)), fn($x) => strlen(trim($x)) > 3 && !preg_match('/\bINDV\b|\bINDIVIDUALLY\b/i', $x) && !portal_is_person(trim($x)))));
      foreach ($names as $nm) { [$ids, $how] = portal_st_match(trim($nm), portal_st_cut(trim($nm)), $P, $W); if ($ids) { $memo[$U] = [$ids, $how, trim($nm)]; break; } }
    }
    if (!$memo[$U]) continue;
    [$ids, $how, $nm] = $memo[$U]; $joined++; if ($kind === 'ic') $ic++;
    $k = implode(',', $ids);   // (one entry a place, however the indexes spelled the employer)
    if (!isset($by[$k]['date']) || $date > $by[$k]['date']) { $by[$k]['name'] = $nm; $by[$k]['date'] = $date; } $by[$k]['ids'] = $ids; $by[$k]['how'] = $how;
    $by[$k]['cases'][] = [$d, $case, $date, $proc, $kind, $S['months'][$mu]['dec'] ?? ''];
  }
  [$keyOf, $max] = portal_keys_from('iwcc.json', 'WC', 'k');
  $sites = [];
  foreach ($by as $k => $g) {
    usort($g['cases'], fn($a, $b) => strcmp($b[2], $a[2]) ?: strcmp($b[0], $a[0]));
    $key = $keyOf[$k] ?? ($keyOf[$k] = 'WC-' . (++$max));
    $sites[] = ['key' => $key, 'k' => $k, 'match' => $g['ids'], 'how' => $g['how'], 'name' => $g['name'], 'cases' => $g['cases']];
  }
  $dates = array_filter(array_column($S['d'], 3)); sort($dates);
  $from = $dates ? reset($dates) : ''; $to = $dates ? end($dates) : '';
  portal_stage_file('iwcc', 'iwcc.json', ['source' => 'Illinois Workers\' Compensation Commission: Commission-level decisions', 'updated' => date('n/j/Y'), 'from' => $from, 'to' => $to, 'n' => count($S['d']), 'sites' => $sites]);
  $months = count(array_filter($S['months'], fn($m) => !empty($m['n'])));
  return ['lines' => [
    ($newM ? number_format($newM) . ' monthly ' . ($newM === 1 ? 'index' : 'indexes') . ' read (' . number_format($newD) . ' new decisions)' : 'No new monthly index on the Commission\'s page') . '; ' . number_format(count($S['d'])) . ' decisions kept in all, from ' . number_format($months) . ' months' . ($from ? ' (' . date('M Y', strtotime($from)) . ' to ' . date('M Y', strtotime($to)) . ')' : ''),
    number_format($joined) . ' decisions name an employer whose name is one place on the map (' . number_format(count($sites)) . ' places), ' . number_format($ic) . ' of them Insurance Compliance penalty cases (employers without workers\' compensation insurance)',
    $failed ? 'Could not read: ' . implode(', ', $failed) . ' (tried again next time)' : 'Every index sent was read.',
    ($noName ? number_format($noName) . ' decisions\' case names could not be split into worker and employer and were left out. ' : '') . 'Only the employer\'s side of each case name is kept, never the worker\'s name.']];
}
