<?php
/* Workplace Record - Illinois Human Rights Commission decisions (source "ihrc"): the Commission's published decisions under
 * the Illinois Human Rights Act (hrc.illinois.gov, Decisions: some 6,000 since 2001, each a PDF), on charges of
 * discrimination and harassment in employment, housing and public accommodations.
 * The Commission's list gives each decision's title ("Complainant vs. Respondent"), ALS number, date and PDF, but not how
 * the case came out. So: the server lists the decisions whose respondent's name is the name of a single place on the map
 * (as for State grants and contracts); the team member's browser reads those decisions' PDFs (through this server, see
 * assets/pdf_rows.js) and sends back the start and end of each one's text; the server reads the outcome from that text.
 * Outcomes: found (the Commission or its judge found discrimination, harassment or retaliation), dismissed, upheld (on a
 * request for review, IDHR's dismissal of the charge was upheld), remanded (sent back to IDHR), settled (settled or
 * withdrawn), unclear. The public map shows only decisions that found discrimination or harassment; the team sees all.
 *   data/ihrc.json: {source, updated, sites: [{key HR-n, k, match, how, name, cases: [[ALS number, title, date, kind
 *     (rod: recommended order and decision; nne: notice of no exceptions; order; decision), outcome, area, URL]]}]}
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

define('IHRC_BASE', getenv('GL_IHRC_BASE') ?: 'https://hrc.illinois.gov');
const IHRC_LIST = '/content/soi/hrc/en/decisions/jcr:content/responsivegrid/container/container/data_table_assets.datatableassets.json';
function portal_ihrc_cands_path() { return portal_dir() . 'ihrc-cands.json'; }

// the respondent named in a decision's title ("Jane Doe vs. Acme, Inc., et al." -> "Acme, Inc.")
function portal_ihrc_respondent($title) {
  $p = preg_split('/\s+v(?:s)?\.?\s+/i', (string) $title, 2);
  if (count($p) < 2) return '';
  return trim(preg_replace('/,?\s*(et\.?\s*al\.?|and others)\s*$/i', '', $p[1]), " ,.;");
}
/* step 1: the decisions whose respondent is one place on the map (kept for steps 2 and 3) */
function portal_ihrc_list() {
  $j = json_decode(portal_st_get(IHRC_BASE . IHRC_LIST, null, 'The Human Rights Commission\'s list of decisions'), true);
  if (!is_array($j['data'] ?? null) || count($j['data']) < 100) throw new RuntimeException('The Human Rights Commission\'s list of decisions did not come as expected; its page may have changed.');
  [$P, $W] = portal_st_places();
  $out = []; $n = 0; $seen = [];
  foreach ($j['data'] as $r) {
    $title = portal_ws(is_array($r[0] ?? null) ? ($r[0][0] ?? '') : ($r[0] ?? '')); $url = is_array($r[0] ?? null) ? (string) ($r[0][1] ?? '') : '';
    $als = portal_ws($r[1] ?? ''); if ($title === '' || $url === '') continue;
    $n++;
    $resp = portal_ihrc_respondent($title); if ($resp === '') continue;
    $names = array_values(array_unique(array_filter(array_merge([$resp], preg_split('/\s+and\s+|;\s*|\s*&\s+(?=[A-Z])/', $resp)), fn($x) => strlen(trim($x)) > 3)));
    foreach ($names as $nm) {
      [$ids, $how] = portal_st_match(trim($nm), false, $P, $W);
      if ($ids) { $key = $url; if (isset($seen[$key])) break; $seen[$key] = 1; $out[] = ['als' => $als, 'title' => $title, 'resp' => trim($nm), 'date' => portal_iso_any($r[3] ?? ''), 'url' => IHRC_BASE . $url, 'ids' => $ids, 'how' => $how]; break; }
    }
  }
  write_json(portal_ihrc_cands_path(), ['when' => date('c'), 'n' => $n, 'cands' => $out]);
  return ['n' => $n, 'cands' => array_map(fn($c, $i) => ['i' => $i, 'als' => $c['als'], 'title' => $c['title']], $out, array_keys($out))];
}
/* step 2: one decision's PDF, for the browser to read (the Commission's site doesn't let other sites' pages fetch it) */
function portal_ihrc_pdf($i) {
  $c = json_decode((string) @file_get_contents(portal_ihrc_cands_path()), true)['cands'][(int) $i] ?? null;
  if (!$c) { http_response_code(404); exit; }
  $ch = portal_st_curl($c['url']); $b = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  if ($b === false || $code >= 400 || substr($b, 0, 5) !== '%PDF-') { http_response_code(502); exit; }
  header('Content-Type: application/pdf'); header('Cache-Control: no-store'); echo $b; exit;
}
// how a decision came out, from the start and end of its text
function portal_ihrc_outcome($t) {
  $t = strtolower(preg_replace('/\s+/', ' ', (string) $t));
  if ($t === '') return 'unread';
  if (preg_match('/request for review/', $t)) {
    if (preg_match('/(dismissal|determination|decision)[^.]{0,160}\b(is|are|be|was)\s+(hereby\s+)?sustained/', $t)) return 'upheld';
    if (preg_match('/\b(vacate[ds]?|reverse[ds]?|remand(ed)?)\b/', $t)) return 'remanded';
  }
  $found = preg_match('/\bliable\b|in favor of (the )?complainant|judgment (is |be )?(hereby )?entered (for|in favor of) (the )?complainant|complainant (is|be) (hereby )?awarded|respondent (shall|is ordered to|is hereby ordered to|must) pay (to )?(the )?complainant|committed (a )?civil rights violation|(engaged in|committed) (unlawful )?(sexual harassment|discrimination|retaliation)|(sustained|proved|established) (her|his|their) (claim|charge|complaint)/', $t);
  $dism = preg_match('/(complaint|case|matter|charge)s?[^.]{0,80}\b(is|are|be)\s+(hereby\s+)?dismissed|in favor of (the )?respondent|failed to (prove|establish)/', $t);
  if ($found && !$dism) return 'found';
  if ($found && $dism) { $a = max(strrpos($t, 'awarded') ?: 0, strrpos($t, 'liable') ?: 0, strrpos($t, 'in favor of complainant') ?: 0, strrpos($t, 'in favor of the complainant') ?: 0); $b = max(strrpos($t, 'dismissed') ?: 0, strrpos($t, 'in favor of respondent') ?: 0, strrpos($t, 'in favor of the respondent') ?: 0); return $a > $b ? 'found' : 'dismissed'; }
  if ($dism) return preg_match('/settlement|settled|voluntar(il)?y dismiss|withdr[ae]w/', $t) ? 'settled' : 'dismissed';
  if (preg_match('/settlement agreement|settled|voluntar(il)?y dismiss|withdr[ae]w/', $t)) return 'settled';
  return 'unclear';
}
function portal_ihrc_area($t) {
  $t = strtolower((string) $t);
  $c = ['employment' => preg_match_all('/\bemploy|\bworkplace|back pay|\bdischarg|\bhir(e|ed|ing)\b|\bpromot|\bwages?\b|\bsupervisor/', $t), 'housing' => preg_match_all('/\bhousing\b|\btenan|\blandlord|\bcondominium|\brent(al)?\b|\bdwelling|\breal estate/', $t), 'public accommodation' => preg_match_all('/public accommodation/', $t) * 3];
  arsort($c); return reset($c) > 0 ? key($c) : '';
}
/* step 3: the texts the browser read, and the map's file */
function portal_build_ihrc(&$log, $arg = null) {
  $file = is_array($arg) ? ($arg[1] ?? '') : '';
  $raw = is_file($file) ? @gzdecode((string) file_get_contents($file)) : false;
  $R = $raw !== false ? json_decode($raw, true) : null;
  if (!is_array($R) || !isset($R['rows'])) throw new RuntimeException('The decisions\' text did not reach the server in one piece. Try again.');
  $C = json_decode((string) @file_get_contents(portal_ihrc_cands_path()), true)['cands'] ?? [];
  if (!$C) throw new RuntimeException('The list of decisions to read is gone; start again from this card.');
  $text = []; foreach ($R['rows'] as $row) $text[(int) ($row['i'] ?? -1)] = (string) ($row['t'] ?? '');
  [$keyOf, $max] = portal_keys_from('ihrc.json', 'HR', 'k');
  $by = []; $out = []; $unread = 0;
  foreach ($C as $i => $c) {
    $t = $text[$i] ?? ''; if ($t === '') $unread++;
    $kind = preg_match('/-(rod|nne|order)(?:-\d+)?\.pdf$/i', $c['url'], $km) ? strtolower($km[1]) : 'decision';
    $o = portal_ihrc_outcome($t); $out[$o] = ($out[$o] ?? 0) + 1;
    $k = implode(',', $c['ids']) . '|' . strtoupper($c['resp']);
    $by[$k]['name'] ??= $c['resp']; $by[$k]['ids'] = $c['ids']; $by[$k]['how'] = $c['how'];
    $by[$k]['cases'][] = [$c['als'], $c['title'], $c['date'], $kind, $o, portal_ihrc_area($t), $c['url']];
  }
  $sites = [];
  foreach ($by as $k => $g) {
    usort($g['cases'], fn($a, $b) => strcmp($b[2], $a[2]));
    $key = $keyOf[$k] ?? ($keyOf[$k] = 'HR-' . (++$max));
    $sites[] = ['key' => $key, 'k' => $k, 'match' => $g['ids'], 'how' => $g['how'], 'name' => $g['name'], 'cases' => $g['cases']];
  }
  portal_stage_file('ihrc', 'ihrc.json', ['source' => 'Illinois Human Rights Commission: decisions', 'updated' => date('n/j/Y'), 'sites' => $sites]);
  $w = ['found' => 'found discrimination or harassment', 'dismissed' => 'dismissed', 'upheld' => 'upheld IDHR\'s dismissal of the charge', 'remanded' => 'sent the charge back to IDHR', 'settled' => 'settled or withdrawn', 'unclear' => 'outcome not clear from the text', 'unread' => 'not read'];
  return ['lines' => [count($C) . ' Commission decisions name a respondent whose name is one place on the map, ' . count($sites) . ' places in all',
    'Outcomes: ' . implode('; ', array_map(fn($o) => number_format($out[$o]) . ' ' . $w[$o], array_keys(array_intersect_key($w, $out)))),
    'The public map shows only the ' . number_format($out['found'] ?? 0) . ' that found discrimination or harassment; the team sees all. Read the decision before relying on an outcome: it is read from the decision\'s wording.']];
}
