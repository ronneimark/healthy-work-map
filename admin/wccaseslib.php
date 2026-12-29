<?php
/* Workplace Record - workers' compensation cases the team found on the Illinois Workers' Compensation Commission's Case
 * Docket (iwcc.dynamics365portals.us/newcasedocketsearch/), looked up by hand from a place's popup and entered there by a signed-in
 * Administrator or Team member, who checks that the case is this place's (the employer, the worksite). The docket can't be
 * searched by a program (its terms forbid scripted queries, and it asks for a CAPTCHA), so nothing here reads it.
 *   admin/private/wc_cases.json: {cases: [{uid, place, placeName, case, employer, accident, filed, status, body, county,
 *     hearing, note, by, at}]}
 * The worker's name is never asked for or kept. Every case entered is shown on the public map (on a Data Axle or Mergent
 * listing only once the team has verified that listing for the public). */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

function wc_cases_path() { return PRIVATE_DIR . 'wc_cases.json'; }
function wc_cases_load() { $d = json_decode((string) @file_get_contents(wc_cases_path()), true); return is_array($d) && isset($d['cases']) ? $d : ['cases' => []]; }
function wc_cases_save(array $d) { write_json(wc_cases_path(), $d); }
function wc_clean($s, $n = 120) { $s = trim(preg_replace('/\s+/', ' ', strip_tags((string) $s))); return mb_substr($s, 0, $n); }
function wc_day($s) { $s = trim((string) $s); if ($s === '') return ''; if (preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', $s)) return $s; if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{2,4})$#', $s, $m)) { $y = (int) $m[3]; if ($y < 100) $y += 2000; return sprintf('%04d-%02d-%02d', $y, $m[1], $m[2]); } return null; }
// a case entered from a popup: [case, problems]
function wc_case_from(array $c) {
  $bad = [];
  $num = strtoupper(preg_replace('/\s+/', '', (string) ($c['case'] ?? '')));
  if (preg_match('/^(\d{2})(WC|OD)0*(\d{1,6})$/', $num, $m)) $num = $m[1] . $m[2] . str_pad($m[3], 6, '0', STR_PAD_LEFT); else $bad[] = 'The case number should look like 23 WC 012345';
  $out = ['case' => $num, 'employer' => wc_clean($c['employer'] ?? '', 160), 'status' => wc_clean($c['status'] ?? '', 80), 'body' => wc_clean($c['body'] ?? '', 80),
    'county' => wc_clean($c['county'] ?? '', 40), 'hearing' => wc_clean($c['hearing'] ?? '', 40), 'note' => wc_clean($c['note'] ?? '', 300)];
  foreach (['accident' => 'accident date', 'filed' => 'date filed'] as $k => $label) { $d = wc_day($c[$k] ?? ''); if ($d === null) $bad[] = "The $label should be a date"; $out[$k] = $d ?? ''; }
  if ($out['employer'] === '') $bad[] = 'Enter the employer\'s name as the docket shows it';
  return [$out, $bad];
}
// the cases as this person may see them: for a visitor, a Data Axle or Mergent listing's cases only on its public (verified) record
function wc_cases_for($me) {
  $all = wc_cases_load()['cases'];
  if ($me) return $all;
  require_once __DIR__ . '/verifylib.php';
  $pub = array_flip(verified_public_map());   // original ID -> public ID
  $out = [];
  foreach ($all as $c) {
    $p = (string) ($c['place'] ?? '');
    if (preg_match('/^(DA|MG)-/', $p)) { if (!isset($pub[$p])) continue; $c['place'] = $pub[$p]; }
    unset($c['by']);
    $out[] = $c;
  }
  return $out;
}
