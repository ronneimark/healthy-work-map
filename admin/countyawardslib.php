<?php
/* Cook County awarded contracts on the map (see portal_county.php for the data files).
 *
 * The County lists no address or city for its vendors. The team's decisions on matches live in
 * admin/private/county_awards.json (closed to the web):
 *   {decisions: {vendorKey: {status: 'yes'|'no', places: [placeId, ...], name, by, when}}}
 * 'yes': the vendor's awards are shown on those places, to everyone; 'no': it is not this business (the map no longer puts
 * it or suggests it there). The map places a vendor by itself when a company of the same name bid from Chicago or Cicero,
 * and suggests the others to the team (applyCountyAwards in assets/common.js).
 * The map gets the confirmed and rejected ones through data.php?f=countyawards, as each person may see them (county_awards_for()).
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

// which of the data/cookcounty_awards/N.json files holds a vendor (the same as portal_hash and ccShard in assets/common.js)
function county_hash($k, $n) { $h = 0; foreach (preg_split('//u', (string) $k, -1, PREG_SPLIT_NO_EMPTY) as $ch) $h = ($h * 31 + mb_ord($ch)) % 1000003; return $h % $n; }
function county_awards_path() { return PRIVATE_DIR . 'county_awards.json'; }
function load_county_awards() {
  $d = is_file(county_awards_path()) ? json_decode((string) file_get_contents(county_awards_path()), true) : null;
  return (is_array($d) ? $d : []) + ['decisions' => []];
}
function save_county_awards($d) { $d['updated'] = date('Y-m-d'); write_json(county_awards_path(), $d); }
// the place IDs the map uses (as for news stories)
function county_place_ok($id) { return (bool) preg_match('/^((\d+|DA|MG)-\d+|(NL|CC|EV|SB|TF|FI|NF|TW|OS|WH|CD|PT|IT|BV|LB|PC|SL|FC|AS|CF|EX|PR|BP|EP|PP|UA|TR|WN|SV|SI|LR|VF|PL|VE)-[A-Za-z0-9]+)$/', (string) $id); }

/* What the map gets: {updated, through, places: {placeId: [vendorKey, ...]}, vendors: {k: summary}, awards: {k: [...]}}
   with the confirmed vendors only. Visitors: a match on a Data Axle or Mergent listing shows only on its public (verified)
   record, and a peddler's only to people signed in. Team members and administrators also get every decision, so the map
   stops suggesting what has been checked. */
function county_awards_for($me) {
  $lic = can_see_licensed($me); $team = has_licensed($me);
  $dec = load_county_awards()['decisions'];
  $pubOf = null; $verifiedNow = [];
  $pub = function ($id) use (&$pubOf, &$verifiedNow) {
    if ($pubOf === null) {
      $pubOf = array_flip(verified_public_map());
      foreach ((json_decode((string) @file_get_contents(DATA_DIR . 'verified.json'), true)['establishments'] ?? []) as $e) $verifiedNow[$e['id']] = 1;
    }
    $p = $pubOf[$id] ?? null; return $p && isset($verifiedNow[$p]) ? $p : null;
  };
  $peddlers = (!$lic && !$me) ? peddler_ids() : [];
  $places = []; $keys = []; $rejected = [];
  foreach ($dec as $k => $d) {
    $yes = ($d['status'] ?? '') === 'yes';
    foreach ($d['places'] ?? [] as $id) {
      if (!$lic && preg_match('/^(DA|MG)-/', $id)) { if (!($id = $pub($id))) continue; }
      if (isset($peddlers[$id])) continue;
      if ($yes) { $places[$id][] = (string) $k; $keys[$k] = 1; } else $rejected[(string) $k][] = $id;
    }
  }
  $V = read_json('cookcounty_award_vendors.json', []); $vend = [];
  foreach ($V['vendors'] ?? [] as $v) if (isset($keys[$v['k']])) $vend[$v['k']] = $v;
  $aw = [];
  $n = (int) ($V['shards'] ?? 16); $S = [];
  foreach (array_keys($keys) as $k) { $i = county_hash((string) $k, $n); $S[$i] ??= read_json("cookcounty_awards/$i.json", [])['awards'] ?? []; if (isset($S[$i][$k])) $aw[$k] = $S[$i][$k]; }
  $out = ['updated' => $V['updated'] ?? '', 'since' => $V['since'] ?? '', 'through' => $V['through'] ?? '', 'places' => $places ?: new stdClass(), 'vendors' => $vend ?: new stdClass(), 'awards' => $aw ?: new stdClass(), 'rejected' => $rejected ?: new stdClass()];
  if ($team) $out['decisions'] = array_map(fn($d) => ['status' => $d['status'] ?? '', 'places' => $d['places'] ?? [], 'by' => $d['by'] ?? '', 'when' => $d['when'] ?? ''], $dec) ?: new stdClass();
  return $out;
}
