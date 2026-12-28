<?php
/* Small JSON API used by the map and directory pages for editing contact details in the popup.
 *   GET  api.php?action=me           -> who is signed in, whether they may edit (Administrators and Team members), merge and
 *                                       make records inactive (Administrators), and verify for public; and a form token
 *   GET  api.php?action=contact&id=  -> one business's contacts plus private research notes (editors only)
 *   POST api.php  {action:"save_business", id, fields:{...}, csrf}  corrections to name, address, business type (editors only)
 *   POST api.php  {action:"set_inactive", id, inactive:true|false, reason, closed:"n/j/Y", dup_of, note, csrf}  make a record inactive or active (editors only)
 *   GET  api.php?action=find&q=&near=&exclude=  -> records on the map matching a name, address or ID (same address as "near" first)
 *   GET  api.php?action=suggestions  -> suggested merges: same address, same or very similar name
 *   POST api.php  {action:"not_same", a, b, undo?, csrf}  a suggested pair is two different businesses (hide the suggestion)
 *   POST api.php  {action:"merge", id, into, note, csrf}  merge record id into record "into"; undo with set_inactive inactive:false
 *   POST api.php  {action:"county_award", k, status:"yes"|"no"|"undo", places:[id], name, csrf}  a Cook County vendor is (or is not) this business (editors)
 *   GET  api.php?action=activity      -> the team's activity review: places confirmed active or suggested inactive (editors)
 *   POST api.php  {action:"activity_mark", id, status:"active"|"suggest"|"undo", how, note, csrf}  (editors)
 *   POST api.php  {action:"save_contact", id, items:[{field,value,confidence,source}], note, csrf}  (editors only)
 *   GET  api.php?action=wc_cases     -> workers' compensation cases the team found on the Commission's Case Docket (everyone)
 *   POST api.php  {action:"wc_case_add", id, name, c:{case, employer, accident, filed, status, body, county, hearing, note}, csrf}  (editors)
 *   POST api.php  {action:"wc_case_remove", uid, csrf}  (editors)
 */
define('GL_ADMIN', 1);
require __DIR__ . '/lib.php';
require __DIR__ . '/auth.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply($data, $code = 200) { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

$me = current_user();
require_once __DIR__ . '/verifylib.php';
// a verified establishment's public ID (VE-...) stands for its original record
$realId = function ($id) { return preg_match('/^VE-\d+$/', $id) ? (verified_public_map()[$id] ?? $id) : $id; };
// Administrators and Team members edit a popup's details and contacts, and (with access to the licensed data) verify for public;
// making a record inactive and merging records stay with Administrators
$isAdmin = $me && role_of($me['role'] ?? '') === 'admin';
$canEdit = $me && (in_array($me['role'], contact_editor_roles(), true) || has_licensed($me));
$body = $_SERVER['REQUEST_METHOD'] === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
$action = $body['action'] ?? ($_GET['action'] ?? '');

if ($action === 'me') {
  reply($me ? ['user' => ['name' => $me['name'], 'role' => ROLES[$me['role']] ?? $me['role']], 'canEditContacts' => $canEdit, 'admin' => $isAdmin, 'canVerify' => can_see_licensed($me), 'csrf' => $_SESSION['csrf'],
    'fields' => CONTACT_FIELDS, 'confidence' => CONTACT_CONFIDENCE, 'contactHow' => CONTACT_HOW, 'overrideFields' => OVERRIDE_FIELDS, 'sectors' => SECTORS, 'licensed' => can_see_licensed($me)] : ['user' => null, 'canEditContacts' => false]);
}
// (everyone: the workers' compensation cases the team found on the Commission's docket)
if ($action === 'wc_cases') { require_once __DIR__ . '/wccaseslib.php'; reply(['cases' => wc_cases_for($me)]); }
if (!$canEdit) reply(['error' => $me ? 'Your account can\'t edit contact details.' : 'Sign in on the admin page first.'], 403);

if ($action === 'contact') {
  $id = $realId($_GET['id'] ?? '');
  if (!editable_place_id($id)) reply(['error' => 'Unknown business.'], 400);
  reply(['record' => load_contacts()['businesses'][$id] ?? null, 'research' => load_contact_research()[$id] ?? null]);
}

if ($action === 'save_contact' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($body['csrf'] ?? ''))) reply(['error' => 'This page has been open too long. Reload it and try again.'], 400);
  $id = $realId((string) ($body['id'] ?? ''));
  if (!editable_place_id($id)) reply(['error' => 'Unknown business.'], 400);
  $before = load_contacts()['businesses'][$id] ?? null;
  [$record, $bad] = save_business_contacts($id, is_array($body['items'] ?? null) ? $body['items'] : [], $body['note'] ?? '', $me['email']);
  if ($bad) reply(['error' => 'These don\'t look like a valid phone number, email or web address: ' . implode('; ', $bad)], 422);
  $name = trim((string) ($body['name'] ?? $id));
  log_activity($me['email'], 'edited contacts for ' . $name . " ($id): " . count($before['items'] ?? []) . ' item(s) before, ' . count($record['items']) . ' now');
  reply(['ok' => true, 'record' => $record]);
}
// workers' compensation cases found on the Commission's Case Docket (admin/wccaseslib.php)
if (($action === 'wc_case_add' || $action === 'wc_case_remove') && $_SERVER['REQUEST_METHOD'] === 'POST') {
  require_once __DIR__ . '/wccaseslib.php';
  if (!$canEdit) reply(['error' => 'Only signed-in Administrators and Team members can add cases.'], 403);
  if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($body['csrf'] ?? ''))) reply(['error' => 'This page has been open too long. Reload it and try again.'], 400);
  $D = wc_cases_load();
  if ($action === 'wc_case_remove') {
    $uid = (string) ($body['uid'] ?? ''); $before = count($D['cases']);
    $D['cases'] = array_values(array_filter($D['cases'], fn($c) => ($c['uid'] ?? '') !== $uid));
    if (count($D['cases']) === $before) reply(['error' => 'That case is no longer listed.'], 404);
    wc_cases_save($D); log_activity($me['email'], "took a workers' compensation case off a popup ($uid)"); reply(['ok' => true]);
  }
  $id = $realId((string) ($body['id'] ?? ''));
  if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{1,40}$/', $id)) reply(['error' => 'Unknown business.'], 400);
  [$c, $bad] = wc_case_from(is_array($body['c'] ?? null) ? $body['c'] : []);
  if ($bad) reply(['error' => implode('. ', $bad) . '.'], 422);
  foreach ($D['cases'] as $x) if (($x['place'] ?? '') === $id && ($x['case'] ?? '') === $c['case']) reply(['error' => 'That case is already on this place.'], 409);
  $c = ['uid' => bin2hex(random_bytes(6)), 'place' => $id, 'placeName' => wc_clean($body['name'] ?? '', 160)] + $c + ['by' => $me['name'] ?? $me['email'], 'at' => date('c')];
  $D['cases'][] = $c; wc_cases_save($D);
  log_activity($me['email'], 'added workers\' compensation case ' . $c['case'] . ' to ' . ($c['placeName'] ?: $id));
  reply(['ok' => true, 'case' => $c]);
}
if ($action === 'save_business' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($body['csrf'] ?? ''))) reply(['error' => 'This page has been open too long. Reload it and try again.'], 400);
  $id = $realId((string) ($body['id'] ?? ''));
  if (!editable_place_id($id)) reply(['error' => 'Unknown business.'], 400);
  [$record, $bad] = save_business_override($id, is_array($body['fields'] ?? null) ? $body['fields'] : [], $me['email']);
  if ($bad) reply(['error' => implode('. ', $bad) . '.'], 422);
  $changed = $record ? implode(', ', array_map(fn($f) => OVERRIDE_FIELDS[$f] ?? $f, array_intersect(array_keys($record['fields']), array_keys(OVERRIDE_FIELDS)))) : 'nothing (back to City data)';
  log_activity($me['email'], 'corrected business details for ' . trim((string) ($body['name'] ?? $id)) . " ($id): $changed");
  reply(['ok' => true, 'record' => $record]);
}
// the activity review: what the team has said about places with no current license and no recent records
if ($action === 'activity') reply(['review' => load_activity_review() ?: new stdClass(), 'how' => ACTIVITY_HOW, 'admin' => $isAdmin]);
if ($action === 'activity_mark' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($body['csrf'] ?? ''))) reply(['error' => 'This page has been open too long. Reload it and try again.'], 400);
  $id = $realId((string) ($body['id'] ?? ''));
  if (!editable_place_id($id)) reply(['error' => 'Unknown business.'], 400);
  if (preg_match('/^(DA|MG)-/', $id) && !can_see_licensed($me)) reply(['error' => 'This record comes from Data Axle or Mergent. An Administrator can give you access on the People page.'], 403);
  $st = (string) ($body['status'] ?? '');
  [$record, $bad] = save_activity_review($id, $st, $body['note'] ?? '', (string) ($body['how'] ?? ''), $me['name']);
  if ($bad) reply(['error' => implode('. ', $bad) . '.'], 422);
  $name = trim((string) ($body['name'] ?? $id));
  log_activity($me['email'], $st === 'active' ? "confirmed $name ($id) is still active (" . (ACTIVITY_HOW[$record['how']] ?? '') . ')' : ($st === 'suggest' ? "suggested $name ($id) is no longer active" : "cleared the activity review of $name ($id)"));
  reply(['ok' => true, 'record' => $record]);
}
// merging and closing records works with the Data Axle and Mergent listings: only for people with access to them
if (in_array($action, ['find', 'merges', 'suggestions', 'not_same', 'merge'], true) && !can_see_licensed($me))
  reply(['error' => 'This uses Data Axle and Mergent data. An Administrator can give you access on the People page.'], 403);
if (in_array($action, ['merges', 'suggestions', 'not_same', 'merge', 'set_inactive'], true) && !$isAdmin)
  reply(['error' => 'Only Administrators can merge records or make them inactive.'], 403);
// Cook County awarded contracts: a team member or administrator says whether a vendor is this business
//   POST {action: 'county_award', k: vendor key, status: 'yes'|'no'|'undo', places: [placeId, ...], name}
if ($action === 'county_award') {
  require_once __DIR__ . '/countyawardslib.php';
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(['error' => 'POST only.'], 405);
  if (!$canEdit) reply(['error' => 'Only team members and administrators can do this.'], 403);
  if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($body['csrf'] ?? ''))) reply(['error' => 'This page has been open too long. Reload it and try again.'], 400);
  $k = trim((string) ($body['k'] ?? '')); $st = (string) ($body['status'] ?? '');
  $places = array_values(array_unique(array_filter(array_map(fn($x) => $realId(trim((string) $x)), (array) ($body['places'] ?? [])), 'county_place_ok')));
  $known = false; foreach (read_json('cookcounty_award_vendors.json', [])['vendors'] ?? [] as $v) if ($v['k'] === $k) { $known = true; break; }
  if (!$known) reply(['error' => 'That vendor is not in the County data on the map.'], 400);
  if (!in_array($st, ['yes', 'no', 'undo'], true) || ($st !== 'undo' && !$places)) reply(['error' => 'Say yes or no for a place on the map.'], 400);
  $d = load_county_awards();
  if ($st === 'undo') unset($d['decisions'][$k]);
  else $d['decisions'][$k] = ['status' => $st, 'places' => $places, 'name' => mb_substr(trim((string) ($body['name'] ?? '')), 0, 200), 'by' => $me['name'], 'when' => date('Y-m-d H:i')];
  save_county_awards($d);
  log_activity($me['email'], ($st === 'undo' ? 'cleared the decision on' : ($st === 'yes' ? 'confirmed' : 'rejected')) . " Cook County vendor $k" . ($places ? ' for ' . implode(', ', $places) : ''));
  reply(['ok' => true, 'decision' => $d['decisions'][$k] ?? null]);
}
if ($action === 'find') {
  reply(['records' => find_records($_GET['q'] ?? '', $_GET['near'] ?? '', $_GET['exclude'] ?? '')]);
}
if ($action === 'merges') reply(['merges' => list_merges()]);
if ($action === 'suggestions') reply(['suggestions' => merge_suggestions()]);
if ($action === 'not_same' && $_SERVER['REQUEST_METHOD'] === 'POST') {   // a suggested pair is two different businesses
  if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($body['csrf'] ?? ''))) reply(['error' => 'This page has been open too long. Reload it and try again.'], 400);
  $a = (string) ($body['a'] ?? ''); $b = (string) ($body['b'] ?? '');
  if (!preg_match('/^(\d+|DA|MG)-\d+$/', $a) || !preg_match('/^(\d+|DA|MG)-\d+$/', $b)) reply(['error' => 'Unknown records.'], 400);
  merge_dismiss($a, $b, $me['name'], !empty($body['undo']));
  log_activity($me['email'], (!empty($body['undo']) ? 'brought back the merge suggestion for ' : 'marked as different businesses (not a merge): ') . "$a and $b");
  reply(['ok' => true]);
}
if ($action === 'merge' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($body['csrf'] ?? ''))) reply(['error' => 'This page has been open too long. Reload it and try again.'], 400);
  $id = (string) ($body['id'] ?? ''); $into = (string) ($body['into'] ?? '');
  if (!editable_place_id($id) || !editable_place_id($into)) reply(['error' => 'Choose two records.'], 400);
  [$record, $bad] = save_inactive($id, date('n/j/Y'), $body['note'] ?? '', $me['name'], 'merged', '', $into);
  if ($bad) reply(['error' => implode('. ', $bad) . '.'], 422);
  $recs = map_records();
  log_activity($me['email'], 'merged ' . ($recs[$id]['name'] ?? $id) . " ($id) into " . ($recs[$into]['name'] ?? $into) . " ($into)");
  reply(['ok' => true, 'record' => $record]);
}
if ($action === 'set_inactive' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($body['csrf'] ?? ''))) reply(['error' => 'This page has been open too long. Reload it and try again.'], 400);
  $id = $realId((string) ($body['id'] ?? ''));
  if (!editable_place_id($id)) reply(['error' => 'Unknown business.'], 400);
  if (preg_match('/^(DA|MG)-/', $id) && !can_see_licensed($me)) reply(['error' => 'This record comes from Data Axle or Mergent. An Administrator can give you access on the People page.'], 403);
  $closed = !empty($body['inactive']) ? (string) ($body['closed'] ?? date('n/j/Y')) : '';
  $prev = load_inactive()['businesses'][$id] ?? null;
  [$record, $bad] = save_inactive($id, $closed, $body['note'] ?? '', $me['name'], (string) ($body['reason'] ?? 'closed'), (string) ($body['dup_of'] ?? ''));
  if ($bad) reply(['error' => implode('. ', $bad) . '.'], 422);
  // undoing an automatic merge says the two aren't the same business, so the pair isn't merged again
  if (!$record && $prev && ($prev['by'] ?? '') === AUTO_MERGE_BY && ($prev['into'] ?? '') !== '') merge_dismiss($id, $prev['into'], $me['name']);
  $name = trim((string) ($body['name'] ?? $id));
  if (($body['reason'] ?? '') === 'merged') reply(['error' => 'Use the merge tool to merge records.'], 400);
  log_activity($me['email'], $record ? "made $name ($id) inactive: " . (!empty($record['dup_of']) ? "duplicate of {$record['dup_of']}" : INACTIVE_REASONS[$record['reason']]) . " ({$record['closed']})" : "made $name ($id) active again (undoes a merge, if it was merged)");
  reply(['ok' => true, 'record' => $record]);
}
reply(['error' => 'Unknown request.'], 400);
