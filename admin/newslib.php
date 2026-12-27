<?php
/* News stories about the places on the map.
 *
 * The stories live in admin/private/news.json (closed to the web): one entry per story and place, each with a status:
 *   approved   shown in the place's popup, and counted by the News stories filter
 *   candidate  found by a search but not checked yet: only the team sees it, on the News stories page
 *   removed    checked and not about this place: kept so a later search doesn't bring it back
 * The first stories came from a Media Cloud search (12/2–12/3/2026; see the Methods page). Team members and
 * administrators check them, change their details, and add stories of their own on admin/news.php.
 * The map gets the approved stories through data.php?f=news, as each person may see them (news_for()).
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

const NEWS_STATUSES = ['approved' => 'On the map', 'candidate' => 'To check', 'removed' => 'Removed'];

function news_path() { return PRIVATE_DIR . 'news.json'; }
function load_news() {
  $d = is_file(news_path()) ? json_decode((string) file_get_contents(news_path()), true) : null;
  return (is_array($d) ? $d : []) + ['updated' => '', 'source' => '', 'stories' => []];
}
function save_news($d) {
  $d['updated'] = date('Y-m-d');
  write_json(news_path(), $d);
}
// a web address that may be shown as a link: http or https only
function news_url_ok($u) { return (bool) preg_match('~^https?://[^\s<>"]+$~i', trim((string) $u)); }
// a date as YYYY-MM-DD, from YYYY-MM-DD or m/d/YYYY
function news_date($s) {
  $s = trim((string) $s);
  if (preg_match('~^(\d{4})-(\d{1,2})-(\d{1,2})~', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
  if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', $s, $m) && checkdate((int) $m[1], (int) $m[2], (int) $m[3])) return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
  return '';
}
// the outlet's name from a web address, when none is given (www. left off)
function news_outlet_of($u) { $h = strtolower((string) parse_url(trim((string) $u), PHP_URL_HOST)); return preg_replace('/^www\./', '', $h); }
// the place IDs the map uses: City license account-site, Data Axle or Mergent listings, and the records added from public sources
function news_place_ok($id) { return (bool) preg_match('/^((\d+|DA|MG)-\d+|(NL|CC|EV|SB|TF|FI|NF|TW|OS|WH|CD|PT|IT|BV|LB|PC|SL|FC|AS|CF|EX|PR|BP|EP|PP|UA|TR|WN|SV|SI|LR|VF|PL|VE)-[A-Za-z0-9]+)$/', (string) $id); }

/* What the map gets: {updated, places: {placeId: [[title, url, outlet, date, lang], ...]}, review: {placeId: n}}
   - Visitors: approved stories of the places they can see. A story about a Data Axle or Mergent listing is shown only on the
     listing's public (verified) record, and a peddler's only to people signed in (the public map leaves peddlers out).
   - Team members and administrators also get how many stories each place has waiting to be checked. */
function news_for($me) {
  $lic = can_see_licensed($me); $team = has_licensed($me);
  $pubOf = null; $verifiedNow = []; $peddlers = [];
  // the public IDs of the verified Data Axle and Mergent listings: looked up only when a story is about one (it takes a moment)
  $pub = function ($id) use (&$pubOf, &$verifiedNow) {
    if ($pubOf === null) {
      $pubOf = array_flip(verified_public_map());
      foreach ((json_decode((string) @file_get_contents(DATA_DIR . 'verified.json'), true)['establishments'] ?? []) as $e) $verifiedNow[$e['id']] = 1;
    }
    $p = $pubOf[$id] ?? null; return $p && isset($verifiedNow[$p]) ? $p : null;
  };
  if (!$lic && !$me) $peddlers = peddler_ids();
  $places = []; $review = []; $news = load_news();
  foreach ($news['stories'] as $s) {
    $id = (string) ($s['place'] ?? '');
    if (!$lic && preg_match('/^(DA|MG)-/', $id)) { if (($s['status'] ?? '') !== 'approved' || !($p = $pub($id))) continue; $id = $p; }
    if (isset($peddlers[$id])) continue;
    $st = $s['status'] ?? 'candidate';
    if ($st === 'approved' && news_url_ok($s['url'] ?? '')) $places[$id][] = [(string) $s['title'], (string) $s['url'], (string) ($s['outlet'] ?? ''), (string) ($s['date'] ?? ''), (string) ($s['lang'] ?? '')];
    elseif ($st === 'candidate' && $team) $review[$id] = ($review[$id] ?? 0) + 1;
  }
  foreach ($places as &$l) usort($l, fn($a, $b) => strcmp($b[3], $a[3]));
  unset($l);
  $out = ['updated' => $news['updated'], 'places' => $places ?: new stdClass()];
  if ($team) $out['review'] = $review ?: new stdClass();
  return $out;
}
