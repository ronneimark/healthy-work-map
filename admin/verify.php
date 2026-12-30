<?php
/* Verify for public: the team confirms establishments and details that only Data Axle or Mergent give, from public
 * sources, so they can be shown on the public map. See verifylib.php. Open to people with access to the licensed data. */
define('GL_ADMIN', 1);
require __DIR__ . '/lib.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/verifylib.php';
$me = require_login(null, true);

/* ---------- JSON API used by the page ---------- */
$api = $_GET['api'] ?? '';
if ($api !== '') {
  header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
  $reply = function ($x, $code = 200) { http_response_code($code); echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
  $idx = licensed_index();
  $V = load_verifications();
  $biz = [];
  foreach (read_json('businesses.json', []) as $r) $biz[$r['ACCOUNT NUMBER'] . '-' . $r['SITE NUMBER']] = $r;
  $empOf = function ($vals) { foreach ($vals['employees_here'] ?? [] as $x) if (preg_match('/\d[\d,]*/', $x['value'], $m)) return (int) str_replace(',', '', $m[0]); return null; };

  if ($api === 'list') {
    $rows = []; $auto = verify_confirmed_elsewhere($idx['name']);
    foreach ($idx['est'] as $id => $e) {
      if (!empty($e['inactive'])) continue;
      $r = $e['rec']; $vals = licensed_values($id); $v = $V['establishments'][$id] ?? null;
      $rows[] = ['id' => $id, 'kind' => 'est', 'name' => $idx['name'][$id], 'address' => $r['ADDRESS'] ?? '', 'hood' => ucwords(strtolower($r['NEIGHBORHOOD'] ?? '')),
        'src' => implode(' + ', array_unique(array_map(fn($p) => $p['src'], $idx['parts'][$id] ?? []))), 'industry' => trim(($r['NAICS CODE'] ?? '') . ' ' . ($r['NAICS TITLE'] ?? '')),
        'emp' => $empOf($vals), 'status' => $v['status'] ?? '', 'checked' => $v['date'] ?? '', 'pub' => $v['pub'] ?? '', 'nfields' => count($vals),
        'nverified' => count(array_filter($V['fields'][$id] ?? [], fn($x) => ($x['status'] ?? '') === 'verified'))]
        + (isset($auto[$id]) && in_array($v['status'] ?? '', ['', 'unconfirmed'], true) ? ['auto' => $auto[$id][0], 'autoDate' => $auto[$id][1]] : []);
    }
    foreach ($idx['parts'] as $id => $parts) {
      if (!isset($biz[$id]) || is_peddler($biz[$id])) continue;   // licensed businesses on the public map
      $r = $biz[$id]; $vals = licensed_values($id);
      if (!$vals) continue;
      $rows[] = ['id' => $id, 'kind' => 'lic', 'name' => $idx['name'][$id] ?? '', 'address' => $r['ADDRESS'] ?? '', 'hood' => ucwords(strtolower($r['NEIGHBORHOOD'] ?? '')),
        'src' => implode(' + ', array_unique(array_map(fn($p) => $p['src'], $parts))), 'industry' => trim(($r['NAICS CODE'] ?? '') . ' ' . ($r['NAICS TITLE'] ?? '')),
        'emp' => $empOf($vals), 'status' => 'public', 'checked' => max(array_merge([''], array_map(fn($x) => $x['date'] ?? '', $V['fields'][$id] ?? []))), 'pub' => $id,
        'nfields' => count($vals), 'nverified' => count(array_filter($V['fields'][$id] ?? [], fn($x) => ($x['status'] ?? '') === 'verified'))];
    }
    $reply(['rows' => $rows]);
  }

  $id = (string) ($_GET['id'] ?? '');
  $isEst = isset($idx['est'][$id]); $isLic = isset($biz[$id]) && !is_peddler($biz[$id]);
  if (!$isEst && !$isLic) $reply(['error' => 'Unknown business.'], 404);

  if ($api === 'item') {
    $r = $isEst ? $idx['est'][$id]['rec'] : $biz[$id];
    $reply(['id' => $id, 'kind' => $isEst ? 'est' : 'lic', 'name' => $idx['name'][$id] ?? trim($r['DOING BUSINESS AS NAME'] ?: $r['LEGAL NAME']),
      'legal' => $r['LEGAL NAME'] ?? '', 'address' => $r['ADDRESS'] ?? '', 'zip' => substr($r['ZIP CODE'] ?? '', 0, 5), 'hood' => ucwords(strtolower($r['NEIGHBORHOOD'] ?? '')),
      'industry' => trim(($r['NAICS CODE'] ?? '') . ' ' . ($r['NAICS TITLE'] ?? '')), 'licensed' => licensed_values($id),
      'est' => $V['establishments'][$id] ?? null, 'fields' => $V['fields'][$id] ?? (object) [], 'public_id' => $isEst ? ($V['establishments'][$id]['pub'] ?? public_id_for($id)) : $id]);
  }

  // saving: POST with JSON body and the page's csrf token
  $b = json_decode(file_get_contents('php://input'), true) ?: [];
  if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['csrf'] ?? '', (string) ($b['csrf'] ?? ''))) $reply(['error' => 'This page has been open too long. Reload it and try again.'], 400);
  $clean = fn($s, $n = 300) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) $s)), 0, $n);
  $methods = array_values(array_intersect(array_keys(VERIFY_METHODS), (array) ($b['methods'] ?? [])));
  $url = $clean($b['url'] ?? '', 500);
  if ($url !== '' && !preg_match('~^https?://~i', $url)) $url = 'https://' . $url;
  if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) $reply(['error' => "That link doesn't look like a web address."], 422);
  $date = $clean($b['date'] ?? '', 10) ?: date('Y-m-d');
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
  $who = ['by' => $me['name'], 'by_email' => $me['email'], 'at' => date('c')];
  $nm = $idx['name'][$id] ?? $id;

  if ($api === 'save_est') {
    if (!$isEst) $reply(['error' => 'Only establishments that Data Axle or Mergent list need this check.'], 400);
    $status = (string) ($b['status'] ?? '');
    if (!isset(VERIFY_OUTCOMES[$status])) $reply(['error' => 'Choose what you found.'], 422);
    $name = $clean($b['name'] ?? '', 160); $addr = $clean($b['address'] ?? '', 160); $naics = preg_replace('/\D/', '', (string) ($b['naics'] ?? ''));
    if ($status === 'verified') {
      if ($name === '' || $addr === '') $reply(['error' => 'Enter the name and address as you confirmed them.'], 422);
      if (strlen($naics) < 2 || !naics_public($naics)) $reply(['error' => 'Enter the industry as a NAICS code of 2 to 6 digits.'], 422);
      if (!$methods) $reply(['error' => 'Choose at least one way you confirmed it.'], 422);
    }
    $rec = update_verifications(function (&$d) use ($id, $status, $name, $addr, $naics, $methods, $url, $date, $b, $clean, $who) {
      $old = $d['establishments'][$id] ?? null;
      $new = ['status' => $status, 'pub' => $old['pub'] ?? public_id_for($id), 'name' => $name, 'address' => $addr, 'naics' => substr($naics, 0, 6),
        'methods' => $methods, 'url' => $url, 'note' => $clean($b['note'] ?? '', 1000), 'date' => $date] + $who;
      if ($old) $new['history'] = array_slice(array_merge($old['history'] ?? [], [array_diff_key($old, ['history' => 1])]), -10);
      $d['establishments'][$id] = $new;
      return $new;
    });
    log_activity($me['email'], "verify for public: $nm ($id) " . VERIFY_OUTCOMES[$status] . ($methods ? ' via ' . implode(', ', method_labels($methods)) : ''));
    $reply(['ok' => true, 'est' => $rec]);
  }

  if ($api === 'save_field') {
    $f = (string) ($b['field'] ?? '');
    if (!isset(VERIFY_FIELDS[$f])) $reply(['error' => 'Unknown detail.'], 400);
    $status = (string) ($b['status'] ?? '');
    if (!in_array($status, ['verified', 'unconfirmed', 'withdrawn'], true)) $reply(['error' => 'Unknown choice.'], 400);
    $value = $clean($b['value'] ?? '', 600);
    if ($status === 'verified') {
      if ($value === '') $reply(['error' => 'Enter the value as you confirmed it.'], 422);
      if ($f === 'industry') { $value = preg_replace('/\D/', '', $value); if (strlen($value) < 2 || !naics_public($value)) $reply(['error' => 'Enter the industry as a NAICS code of 2 to 6 digits.'], 422); $value = substr($value, 0, 6); }
      if (!$methods) $reply(['error' => 'Choose how you confirmed it.'], 422);
    }
    $rec = update_verifications(function (&$d) use ($id, $f, $status, $value, $methods, $url, $date, $b, $clean, $who) {
      $old = $d['fields'][$id][$f] ?? null;
      $new = ['status' => $status, 'value' => $value, 'methods' => $methods, 'url' => $url, 'note' => $clean($b['note'] ?? '', 1000), 'date' => $date] + $who;
      if ($old) $new['history'] = array_slice(array_merge($old['history'] ?? [], [array_diff_key($old, ['history' => 1])]), -10);
      $d['fields'][$id][$f] = $new;
      return $new;
    });
    log_activity($me['email'], "verify for public: $nm ($id) " . VERIFY_FIELDS[$f][0] . ' ' . ['verified' => 'confirmed', 'unconfirmed' => "couldn't be confirmed", 'withdrawn' => 'taken off the public map'][$status] . ($status === 'verified' ? " as \"$value\"" : ''));
    $reply(['ok' => true, 'field' => $rec]);
  }
  $reply(['error' => 'Unknown request.'], 400);
}

/* ---------- the page ---------- */
$naicsList = [];
foreach (read_json('naics_codes.json', []) as $list) foreach ($list as [$c, $t]) if (strlen($c) >= 4) $naicsList[] = [$c, $t];
// embed=1: only the form for one place (?id=), for the window the map opens from a popup's "Edit and verify" button
$embed = !empty($_GET['embed']) && isset($_GET['id']);
page_head('Verify for public', $me); ?>
<style>
.vf-tabs{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 10px}.vf-tabs button{font:inherit;font-weight:700;padding:7px 12px;border:1px solid #c5cad6;background:#fff;border-radius:8px;cursor:pointer}
.vf-tabs button[aria-selected="true"]{background:var(--blue);color:#fff;border-color:var(--blue)}.vf-tabs button span{font-weight:400;opacity:.85}
.vf-filters{display:flex;gap:8px;flex-wrap:wrap;align-items:end;margin:6px 0 10px}.vf-filters label{margin:0;font-size:13px}.vf-filters input,.vf-filters select{margin-top:2px;padding:6px}
.vf-name{font-weight:700}.vf-st{font-size:12px;font-weight:700;padding:1px 8px;border-radius:10px;white-space:nowrap}
.vf-st.verified,.vf-st.public{background:#e3f4ef;color:#0b5a54}.vf-st.unconfirmed{background:#fff4d6;color:#5a4300}.vf-st.closed,.vf-st.not_workplace{background:#f3e3e3;color:#7a1f1f}.vf-st.todo{background:#e8ebf3;color:#333}
tr.vf-open>td{background:#f6f8fb}.vf-panel{padding:6px 2px 12px}.vf-panel h3{font-size:15px;margin:14px 0 6px}
.vf-links{display:flex;flex-wrap:wrap;gap:6px;margin:4px 0 8px}.vf-links a{font-size:12.5px;padding:3px 9px;border:1px solid #c5cad6;border-radius:999px;background:#fff;text-decoration:none;color:var(--link)}
.vf-est{background:#fff;border:1px solid #d9dce3;border-radius:8px;padding:12px}.vf-out label{display:flex;gap:6px;align-items:center;font-weight:600;margin:0 0 4px}
.vf-out input{width:auto;margin:0}.vf-methods{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:2px 12px;margin:4px 0 10px}
.vf-methods label{display:flex;gap:6px;align-items:flex-start;font-weight:400;font-size:13px;margin:0}.vf-methods input{width:auto;margin:2px 0 0}
.vf-fields td{font-size:13px}.vf-fields input,.vf-fields select{width:100%;padding:4px 6px}.vf-fields .src{font-size:11.5px;color:#555}
.vf-msg{font-size:13px;font-weight:700;margin-left:6px}.vf-msg.err{color:#a12a2a;background:none;border:0;padding:0}.vf-msg.ok{color:#0b5a54;background:none;border:0;padding:0}
.vf-note{font-size:13px;background:#fff8e6;border-left:4px solid var(--amber);padding:8px 12px;border-radius:4px;margin:8px 0}
.vf-pages{display:flex;gap:6px;align-items:center;margin:8px 0}
</style>
<?php if ($embed): ?>
<style>
body>header,body>footer,header+nav{display:none}main{max-width:none;padding:10px}body{background:#f4f5f8}
.vf-panel{padding:0}.vf-panel h3{margin-top:12px}
@media (max-width:760px){.vf-fields thead{display:none}.vf-fields,.vf-fields tbody,.vf-fields tr,.vf-fields td{display:block;width:auto!important}
 .vf-fields tr{border-top:1px solid #d9dce3;padding:6px 0}.vf-fields td{border:0;padding:3px 0}.grid2{grid-template-columns:1fr!important}}
</style>
<div class="card vf-panel-row" id="vf-one"><p class="muted">Loading...</p></div>
<?php else: ?>
<div class="card">
  <p style="margin-top:0">Data Axle and Mergent data is licensed for internal research only, so treat what they say as a lead, not as the answer. The public map shows an establishment, or a detail like employees or a phone number, only after someone on the team confirms it from a <b>public source</b>: City records, a web search, the business's website, a visit, a phone call, and so on. What the public sees is <b>the value you confirmed</b> and how you confirmed it, never Data Axle's or Mergent's own record.</p>
  <div class="stats" id="vf-stats"></div>
</div>
<div class="vf-tabs" role="tablist">
  <button type="button" role="tab" data-tab="todo" aria-selected="true">Establishments to verify <span id="n-todo"></span></button>
  <button type="button" role="tab" data-tab="details" aria-selected="false">Details for businesses on the public map <span id="n-details"></span></button>
  <button type="button" role="tab" data-tab="public" aria-selected="false">Verified establishments <span id="n-public"></span></button>
  <button type="button" role="tab" data-tab="auto" aria-selected="false" title="Taken off the list to verify since it was made: a City service, a City office on land the City owns, or a public record in the past 24 months confirms them">Confirmed by public records <span id="n-auto"></span></button>
  <button type="button" role="tab" data-tab="done" aria-selected="false">Checked, not public <span id="n-done"></span></button>
</div>
<div class="card">
  <div class="vf-filters">
    <label>Search<input id="f-q" type="search" placeholder="Name, address or industry"></label>
    <label>Listed by<select id="f-src"><option value="">Any</option><option>Data Axle</option><option>Mergent</option></select></label>
    <label>Neighborhood<select id="f-hood"><option value="">Both</option><option>North Lawndale</option><option>Little Village</option></select></label>
    <label>Sort<select id="f-sort"><option value="emp">Most employees first</option><option value="name">A to Z</option><option value="checked">Most recently checked</option></select></label>
    <span class="muted" id="f-count"></span>
  </div>
  <table><thead><tr><th>Business</th><th>Address</th><th>Listed by</th><th>Industry</th><th>Employees</th><th>Status</th><th></th></tr></thead><tbody id="vf-rows"></tbody></table>
  <div class="vf-pages" id="vf-pages"></div>
</div>
<?php endif; ?>
<datalist id="naics-list"><?php foreach ($naicsList as [$c, $t]) echo '<option value="' . h($c) . '">' . h($t) . '</option>'; ?></datalist>
<script>
(function () {
  var EMBED = <?= $embed ? 'true' : 'false' ?>, CSRF = <?= json_encode($_SESSION['csrf']) ?>, METHODS = <?= json_encode(VERIFY_METHODS) ?>, OUTCOMES = <?= json_encode(VERIFY_OUTCOMES) ?>, FIELDS = <?= json_encode(array_map(fn($x) => $x[0], VERIFY_FIELDS)) ?>;
  var ROWS = [], tab = 'todo', page = 0, PER = 50, openId = new URLSearchParams(location.search).get('id') || '';
  var $ = function (id) { return document.getElementById(id); };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var today = function () { var d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
  var stLabel = { verified: 'Public', public: 'On public map', unconfirmed: "Couldn't confirm yet", closed: 'Closed or moved', not_workplace: 'Not a workplace', '': 'Not checked' };
  function inTab(r) {
    if (tab === 'details') return r.kind === 'lic';
    if (r.kind !== 'est') return false;
    if (tab === 'todo') return (r.status === '' || r.status === 'unconfirmed') && !r.auto;
    if (tab === 'auto') return !!r.auto;
    if (tab === 'public') return r.status === 'verified';
    return r.status === 'closed' || r.status === 'not_workplace';
  }
  function load() {
    return fetch('verify.php?api=list', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      ROWS = d.rows || []; stats();
      var want = openId && ROWS.find(function (r) { return r.id === openId; });   // opened from a map popup: go to that business
      if (want) {
        tab = want.kind === 'lic' ? 'details' : want.auto ? 'auto' : want.status === 'verified' ? 'public' : (want.status === 'closed' || want.status === 'not_workplace') ? 'done' : 'todo';
        document.querySelectorAll('[data-tab]').forEach(function (x) { x.setAttribute('aria-selected', x.dataset.tab === tab); });
        page = Math.floor(shown().indexOf(want) / PER);
      }
      render();
    });
  }
  function stats() {
    if (!$('vf-stats')) return;
    var est = ROWS.filter(function (r) { return r.kind === 'est'; }), pub = est.filter(function (r) { return r.status === 'verified'; });
    var lic = ROWS.filter(function (r) { return r.kind === 'lic'; }), nf = ROWS.reduce(function (a, r) { return a + r.nverified; }, 0);
    $('vf-stats').innerHTML = '<div><b>' + pub.length.toLocaleString() + ' of ' + est.length.toLocaleString() + '</b><span>Data Axle and Mergent establishments verified for the public map</span></div>' +
      '<div><b>' + nf.toLocaleString() + '</b><span>details confirmed and public</span></div>' +
      '<div><b>' + lic.length.toLocaleString() + '</b><span>licensed businesses on the public map with Data Axle or Mergent details to confirm</span></div>';
    $('n-todo').textContent = '(' + est.filter(function (r) { return (r.status === '' || r.status === 'unconfirmed') && !r.auto; }).length.toLocaleString() + ')';
    $('n-auto').textContent = '(' + est.filter(function (r) { return r.auto; }).length.toLocaleString() + ')';
    $('n-details').textContent = '(' + lic.length.toLocaleString() + ')'; $('n-public').textContent = '(' + pub.length.toLocaleString() + ')';
    $('n-done').textContent = '(' + est.filter(function (r) { return r.status === 'closed' || r.status === 'not_workplace'; }).length.toLocaleString() + ')';
  }
  function shown() {
    var q = $('f-q').value.trim().toLowerCase(), src = $('f-src').value, hood = $('f-hood').value, s = $('f-sort').value;
    var out = ROWS.filter(function (r) { return inTab(r) && (!src || r.src.indexOf(src) >= 0) && (!hood || r.hood === hood) && (!q || (r.name + ' ' + r.address + ' ' + r.industry).toLowerCase().indexOf(q) >= 0); });
    out.sort(function (a, b) {
      if (s === 'name') return a.name.localeCompare(b.name);
      if (s === 'checked') return (b.checked || '').localeCompare(a.checked || '') || a.name.localeCompare(b.name);
      return (b.emp == null ? -1 : b.emp) - (a.emp == null ? -1 : a.emp) || a.name.localeCompare(b.name);
    });
    return out;
  }
  function render() {
    var list = shown(), pages = Math.max(1, Math.ceil(list.length / PER)); if (page >= pages) page = pages - 1;
    $('f-count').textContent = list.length.toLocaleString() + ' shown';
    $('vf-rows').innerHTML = list.slice(page * PER, page * PER + PER).map(function (r) {
      var st = r.kind === 'lic' ? (r.nverified ? r.nverified + ' of ' + r.nfields + ' details public' : 'No details public yet') : r.auto ? r.auto + (r.autoDate && tab === 'auto' && !/^City (services|office)/.test(r.auto) ? ' (' + (r.autoDate === today() ? 'current' : r.autoDate.replace(/^(\d{4})-12-31$/, '$1').replace(/^(\d{4})-(\d{2})-(\d{2})$/, function (m, y, mo, d) { return +mo + '/' + +d + '/' + y; })) + ')' : '') : stLabel[r.status];
      return '<tr data-id="' + esc(r.id) + '"><td><span class="vf-name">' + esc(r.name) + '</span></td><td>' + esc(r.address) + '<br><span class="muted">' + esc(r.hood) + '</span></td><td>' + esc(r.src) +
        '</td><td class="small">' + esc(r.industry) + '</td><td>' + (r.emp == null ? '<span class="muted">?</span>' : r.emp.toLocaleString()) + '</td><td><span class="vf-st ' + (r.kind === 'lic' ? (r.nverified ? 'public' : 'todo') : r.auto ? 'verified' : (r.status || 'todo')) + '">' + esc(st) + '</span></td>' +
        '<td><button type="button" class="btn small" data-open="' + esc(r.id) + '" aria-expanded="false">' + (r.kind === 'lic' ? 'Confirm details' : 'Check') + '</button></td></tr>';
    }).join('') || '<tr><td colspan="7" class="muted">Nothing here.</td></tr>';
    $('vf-pages').innerHTML = pages > 1 ? '<button class="btn small" data-page="-1"' + (page ? '' : ' disabled') + '>Previous</button> Page ' + (page + 1) + ' of ' + pages + ' <button class="btn small" data-page="1"' + (page < pages - 1 ? '' : ' disabled') + '>Next</button>' : '';
    if (openId) { var b = document.querySelector('[data-open="' + CSS.escape(openId) + '"]'); if (b) { openPanel(b); b.scrollIntoView({ block: 'center' }); } openId = ''; }
  }
  function links(it) {
    var q = encodeURIComponent(it.name + ' ' + it.address + ' Chicago IL'), a = encodeURIComponent(it.address + ', Chicago, IL ' + it.zip), n = encodeURIComponent(it.name);
    return '<div class="vf-links">' + [
      ['https://www.google.com/search?q=' + q, 'Google'], ['https://www.google.com/maps/search/?api=1&query=' + q, 'Google Maps'],
      ['https://www.google.com/maps/@?api=1&map_action=pano&viewpoint=' + a, 'Street View (address)'], ['https://www.yelp.com/search?find_desc=' + n + '&find_loc=' + a, 'Yelp'],
      ['https://www.bbb.org/search?find_text=' + n + '&find_loc=Chicago%2C%20IL', 'BBB'], ['https://apps.ilsos.gov/businessentitysearch/', 'Secretary of State Business Entity Search'],
      ['https://apps.irs.gov/app/eos/', 'IRS tax-exempt search'], ['https://data.cityofchicago.org/d/r5kz-chrr', 'City business licenses'],
      ['https://www.osha.gov/ords/imis/establishment.html', 'OSHA establishment search'],
    ].map(function (l) { return '<a href="' + l[0] + '" target="_blank" rel="noopener noreferrer">' + l[1] + '</a>'; }).join('') + '</div>';
  }
  function methodBoxes(name, chosen) {
    return '<div class="vf-methods">' + Object.keys(METHODS).map(function (k) { return '<label><input type="checkbox" name="' + name + '" value="' + k + '"' + (chosen.indexOf(k) >= 0 ? ' checked' : '') + '>' + esc(METHODS[k]) + '</label>'; }).join('') + '</div>';
  }
  function methodSelect(chosen) {
    return '<select data-k="method"><option value="">How confirmed?</option>' + Object.keys(METHODS).map(function (k) { return '<option value="' + k + '"' + (chosen.indexOf(k) >= 0 ? ' selected' : '') + '>' + esc(METHODS[k]) + '</option>'; }).join('') + '</select>';
  }
  function panel(it) {
    var e = it.est || {}, h = links(it);
    if (it.kind === 'est') {
      var lv = it.licensed.industry || [];
      h += '<div class="vf-est"><h3 style="margin-top:0">Does this establishment exist? <span class="muted" style="font-weight:400">' + (e.status ? 'Last checked ' + esc(e.date) + ' by ' + esc(e.by) + ': ' + esc(OUTCOMES[e.status]) : 'Not checked yet') + '</span></h3>' +
        '<div class="vf-out">' + Object.keys(OUTCOMES).map(function (k) { return '<label><input type="radio" name="out-' + esc(it.id) + '" value="' + k + '"' + (e.status === k ? ' checked' : '') + '>' + esc(OUTCOMES[k]) + '</label>'; }).join('') + '</div>' +
        '<div class="grid2" style="margin-top:8px"><label>Name, as confirmed<input data-e="name" value="' + esc(e.name || it.name) + '"></label><label>Address, as confirmed<input data-e="address" value="' + esc(e.address || it.address) + '"></label>' +
        '<label>Industry: NAICS code, up to 6 digits<input data-e="naics" list="naics-list" value="' + esc(e.naics || (lv[0] ? lv[0].value.split(' ')[0] : '')) + '" placeholder="e.g. 722511"></label>' +
        '<label>Link to the public source (optional)<input data-e="url" value="' + esc(e.url || '') + '" placeholder="https://"></label></div>' +
        '<b style="font-size:13px">How did you confirm it?</b>' + methodBoxes('m-' + it.id, e.methods || []) +
        '<div class="grid2"><label>Note (who you spoke with, what you saw; private)<input data-e="note" value="' + esc(e.note || '') + '"></label><label>Date checked<input type="date" data-e="date" value="' + esc(e.date || today()) + '"></label></div>' +
        '<button type="button" class="btn primary" data-save-est>Save</button><span class="vf-msg" data-msg-est></span>' +
        '<p class="muted" style="margin:8px 0 0">Check the name, address and industry against the public source and correct them if they differ. "Confirmed" puts it on the public map at its listed location, with the name, address and industry you entered, labeled "Verified by the project team". Its public ID will be ' + esc(it.public_id) + '.</p></div>';
    }
    var keys = Object.keys(FIELDS).filter(function (f) { return it.licensed[f] || (it.fields && it.fields[f]); });
    var extra = Object.keys(FIELDS).filter(function (f) { return keys.indexOf(f) < 0; });
    h += '<h3>Details' + (it.kind === 'est' && e.status !== 'verified' ? ' <span class="muted" style="font-weight:400">(they become public once the establishment itself is confirmed)</span>' : '') + '</h3>' +
      '<table class="vf-fields"><thead><tr><th style="width:17%">Detail</th><th style="width:25%">Data Axle and Mergent say</th><th style="width:20%">Value you confirmed</th><th style="width:16%">How</th><th style="width:12%">Link</th><th></th></tr></thead><tbody>' +
      keys.map(function (f) { return fieldRow(it, f); }).join('') + '</tbody></table>' +
      '<label style="max-width:360px;font-size:13px">Confirm another detail<select data-add-field><option value="">Choose a detail</option>' + extra.map(function (f) { return '<option value="' + f + '">' + esc(FIELDS[f]) + '</option>'; }).join('') + '</select></label>';
    return '<div class="vf-panel">' + h + '</div>';
  }
  function fieldRow(it, f) {
    var v = (it.fields && it.fields[f]) || {}, lic = it.licensed[f] || [];
    var st = v.status === 'verified' ? '<span class="vf-st public">Public</span>' : v.status === 'unconfirmed' ? '<span class="vf-st unconfirmed">Couldn\'t confirm</span>' : v.status === 'withdrawn' ? '<span class="vf-st todo">Taken off</span>' : '';
    return '<tr data-field="' + f + '"><td><b>' + esc(FIELDS[f]) + '</b><br>' + st + (v.date ? ' <span class="src">' + esc(v.date) + ', ' + esc(v.by || '') + '</span>' : '') + '</td>' +
      '<td>' + (lic.length ? lic.map(function (x) { return '<div>' + esc(x.value) + ' <span class="src">(' + esc(x.src) + ')</span></div>'; }).join('') : '<span class="muted">(none)</span>') + '</td>' +
      // left empty on purpose: type what the public source says, so nothing is published just because Data Axle or Mergent said it
      '<td><input data-k="value" value="' + esc(v.value || '') + '" placeholder="' + (f === 'industry' ? 'NAICS code, e.g. 722511' : 'As the public source says') + '"' + (f === 'industry' ? ' list="naics-list"' : '') + '></td>' +
      '<td>' + methodSelect(v.methods || []) + '</td><td><input data-k="url" value="' + esc(v.url || '') + '" placeholder="https://"></td>' +
      '<td class="nowrap"><button type="button" class="btn small accept" data-fsave="verified">Confirm</button> <button type="button" class="btn small" data-fsave="unconfirmed" title="Couldn\'t confirm it from a public source">Couldn\'t</button>' +
      (v.status === 'verified' ? ' <button type="button" class="btn small reject" data-fsave="withdrawn" title="Take it off the public map">Take off</button>' : '') + '<div class="vf-msg" data-msg></div></td></tr>';
  }
  function post(api, body) {
    body.csrf = CSRF;
    return fetch('verify.php?api=' + api + '&id=' + encodeURIComponent(body.id), { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }
  function openPanel(b) {
    var tr = b.closest('tr'), next = tr.nextElementSibling;
    if (next && next.classList.contains('vf-panel-row')) { next.remove(); tr.classList.remove('vf-open'); b.setAttribute('aria-expanded', 'false'); return; }
    b.disabled = true;
    fetch('verify.php?api=item&id=' + encodeURIComponent(b.dataset.open), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (it) {
      b.disabled = false; tr.classList.add('vf-open'); b.setAttribute('aria-expanded', 'true');
      var row = document.createElement('tr'); row.className = 'vf-panel-row vf-open'; row.innerHTML = '<td colspan="7">' + panel(it) + '</td>'; row._item = it;
      tr.after(row);
    });
  }
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    var tb = t.closest('[data-tab]'); if (tb) { tab = tb.dataset.tab; page = 0; document.querySelectorAll('[data-tab]').forEach(function (x) { x.setAttribute('aria-selected', x === tb); }); render(); return; }
    var pg = t.closest('[data-page]'); if (pg) { page += +pg.dataset.page; render(); return; }
    var op = t.closest('[data-open]'); if (op) { openPanel(op); return; }
    var pr = t.closest('.vf-panel-row'); if (!pr) return;
    var it = pr._item;
    if (t.closest('[data-save-est]')) {
      var g = function (k) { var el = pr.querySelector('[data-e="' + k + '"]'); return el ? el.value : ''; }, out = pr.querySelector('input[name="out-' + CSS.escape(it.id) + '"]:checked');
      var msg = pr.querySelector('[data-msg-est]'); msg.className = 'vf-msg'; msg.textContent = 'Saving...';
      post('save_est', { id: it.id, status: out ? out.value : '', name: g('name'), address: g('address'), naics: g('naics'), url: g('url'), note: g('note'), date: g('date'),
        methods: Array.prototype.map.call(pr.querySelectorAll('input[name="m-' + CSS.escape(it.id) + '"]:checked'), function (x) { return x.value; }) })
        .then(function (d) {
          if (d.error) { msg.className = 'vf-msg err'; msg.textContent = d.error; return; }
          msg.className = 'vf-msg ok'; msg.textContent = 'Saved: ' + OUTCOMES[d.est.status] + '.'; saved();
          var r = ROWS.find(function (x) { return x.id === it.id; }); if (r) { r.status = d.est.status; r.checked = d.est.date; }
          it.est = d.est; stats();
        }).catch(function () { msg.className = 'vf-msg err'; msg.textContent = 'Could not reach the server. Try again.'; });
      return;
    }
    var fs = t.closest('[data-fsave]');
    if (fs) {
      var fr = fs.closest('tr[data-field]'), f = fr.dataset.field, m = fr.querySelector('[data-msg]'), method = fr.querySelector('[data-k="method"]').value;
      m.className = 'vf-msg'; m.textContent = 'Saving...';
      post('save_field', { id: it.id, field: f, status: fs.dataset.fsave, value: fr.querySelector('[data-k="value"]').value, url: fr.querySelector('[data-k="url"]').value, methods: method ? [method] : [], date: today() })
        .then(function (d) {
          if (d.error) { m.className = 'vf-msg err'; m.textContent = d.error; return; }
          it.fields = it.fields || {}; it.fields[f] = d.field; saved();
          var nr = document.createElement('tbody'); nr.innerHTML = fieldRow(it, f); fr.replaceWith(nr.firstElementChild);
          var r = ROWS.find(function (x) { return x.id === it.id; }); if (r) { r.nverified = Object.keys(it.fields).filter(function (k) { return it.fields[k].status === 'verified'; }).length; } stats();
        }).catch(function () { m.className = 'vf-msg err'; m.textContent = 'Could not reach the server. Try again.'; });
    }
  });
  document.addEventListener('change', function (ev) {
    var a = ev.target.closest('[data-add-field]'); if (!a || !a.value) return;
    var pr = a.closest('.vf-panel-row'), it = pr._item, tb = pr.querySelector('.vf-fields tbody');
    tb.insertAdjacentHTML('beforeend', fieldRow(it, a.value)); a.querySelector('option[value="' + a.value + '"]').remove(); a.value = '';
  });
  // tell the map (when this form is open in its window) that something was saved
  function saved() { if (EMBED && window.parent !== window) window.parent.postMessage({ glVerify: 'saved' }, location.origin); }
  if (EMBED) {
    var one = $('vf-one');
    fetch('verify.php?api=item&id=' + encodeURIComponent(openId), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (it) {
      if (it.error) { one.innerHTML = '<p class="err">' + esc(it.error) + '</p>'; return; }
      one._item = it; one.innerHTML = panel(it);
    }).catch(function () { one.innerHTML = '<p class="err">Could not reach the server. Close this window and try again.</p>'; });
  } else {
    ['f-q', 'f-src', 'f-hood', 'f-sort'].forEach(function (id) { $(id).addEventListener(id === 'f-q' ? 'input' : 'change', function () { page = 0; render(); }); });
    load();
  }
})();
</script>
<?php page_foot();
