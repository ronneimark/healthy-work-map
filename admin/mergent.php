<?php
/* Mergent review: establishments Mergent (D&B) lists in North Lawndale and Little Village that are not on the map.
 * An Administrator adds each one to the map (source "Other") or skips it; both can be undone. Candidates come from
 * admin/private/mergent_review.json; decisions are kept in admin/private/mergent_decisions.json and the added
 * establishments in data/mergent_added.json.
 *   GET  mergent.php?format=json          -> candidates (without their map records) and decisions
 *   POST mergent.php {action:"decide", decisions:{key:"add"|"skip"|"attach:<map id>"|""}, csrf} -> {ok, changed, decisions}
 *   "attach:<map id>": the same business as one already on the map; its Mergent data goes into that business's popup.
 */
define('GL_ADMIN', 1);
require __DIR__ . '/lib.php';
require __DIR__ . '/auth.php';
$me = require_login('admin', true);
$rev = mergent_review();

if (($_GET['format'] ?? '') === 'json' || $_SERVER['REQUEST_METHOD'] === 'POST') {
  header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
  $send = function ($v, $code = 200) { http_response_code($code); echo json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($body['csrf'] ?? ''))) $send(['error' => 'This page has been open too long. Reload it and try again.'], 400);
    $d = is_array($body['decisions'] ?? null) ? $body['decisions'] : [];
    if (!$d || count($d) > 6000) $send(['error' => 'Nothing to save.'], 400);
    $n = mergent_decide($d, $me['name']);
    $counts = array_count_values(array_map(fn($v) => explode(':', (string) $v)[0], array_values($d)));
    log_activity($me['email'], 'Mergent review: ' . implode(', ', array_filter([
      !empty($counts['add']) ? $counts['add'] . ' added to the map' : '', !empty($counts['skip']) ? $counts['skip'] . ' skipped' : '',
      !empty($counts['attach']) ? $counts['attach'] . ' attached to a business already on the map' : '',
      !empty($counts['']) ? $counts[''] . ' set back to undecided' : ''])) . (count($d) === 1 ? ' (' . ($body['name'] ?? array_key_first($d)) . ')' : ''));
    $send(['ok' => true, 'changed' => $n, 'decisions' => mergent_decisions()]);
  }
  if (isset($_GET['key'])) {   // one establishment's full Mergent details and contacts, for the details window
    foreach ($rev['candidates'] ?? [] as $c) if ($c['key'] === $_GET['key']) $send(['ok' => true, 'mergent' => $c['record']['mergent'] ?? [], 'candidate' => array_diff_key($c, ['record' => 1])]);
    $send(['error' => 'Not found.'], 404);
  }
  $list = array_map(function ($c) {
    $c['employees_all'] = $c['record']['mergent']['details']['Employees, whole company'] ?? '';
    unset($c['record']); return $c;
  }, $rev['candidates'] ?? []);
  $send(['created' => $rev['created'] ?? '', 'candidates' => $list, 'decisions' => mergent_decisions()]);
}

if ($rev) mergent_resync();   // added establishments pick up any new fields in a rebuilt review list
page_head('Mergent review', $me);
if (!$rev) { echo '<p class="err">There is no review list yet. Upload admin/private/mergent_review.json and reload this page.</p>'; page_foot(); exit; }
?>
<section class="card">
  <h2>Mergent establishments not on the map</h2>
  <p class="muted">Mergent (Dun &amp; Bradstreet) lists these establishments in North Lawndale and Little Village, and none of them matched a business already on the map. <b>Add</b> puts one on the map right away as source "Mergent only"; <b>Skip</b> leaves it off; <b>Same as&hellip;</b> says it is a business already on the map under another name or address, and puts its Mergent data in that business's popup instead of adding a marker. You can undo any of them. Each row's <b>Suggested</b> decision comes from simple checks; <b>Why to check</b> explains a "Check". <b>Nearby on map</b> opens the map at its location, so you can see whether it is already there under another name.</p>
  <div class="stats" id="mr-stats"></div>
</section>
<section class="card">
  <div class="mr-filters">
    <label>Status<select id="f-status"><option value="todo">Not decided yet</option><option value="add">Added to the map</option><option value="attach">Same as a business on the map</option><option value="skip">Skipped</option><option value="">All</option></select></label>
    <label>Suggested<select id="f-sugg"><option value="">Any</option><option>Add</option><option>Check</option><option>Skip</option></select></label>
    <label>Why to check<select id="f-flag"><option value="">Any</option><option value="none">No flags</option>
      <option value="Possibly already on the map">Possibly already on the map</option><option value="Same address as">Same address as a business on the map</option>
      <option value="Named for a person">Named for a person, 1 employee</option><option value="Apartment or rear-unit">Apartment or rear-unit address</option>
      <option value="No industry classification">No industry classification</option><option value="Not a workplace">Not a workplace</option></select></label>
    <label>Neighborhood<select id="f-hood"><option value="">Both</option><option>North Lawndale</option><option>Little Village</option></select></label>
    <label>Employees here<select id="f-emp"><option value="0">Any</option><option value="2">2 or more</option><option value="5">5 or more</option><option value="10">10 or more</option></select></label>
    <label class="mr-search">Search<input id="f-q" type="search" placeholder="Name, address, industry, phone"></label>
  </div>
  <div class="row mr-bulk"><span id="mr-count" class="muted"></span>
    <button class="btn small accept" id="bulk-add" type="button">Add all shown</button>
    <button class="btn small reject" id="bulk-skip" type="button">Skip all shown</button>
    <span class="muted" id="mr-msg" role="status"></span></div>
  <table><thead><tr id="mr-head"><th aria-sort="none"><button type="button" class="mr-sort" data-sort="name">Establishment</button></th><th aria-sort="none"><button type="button" class="mr-sort" data-sort="industry">Industry</button></th><th aria-sort="none"><button type="button" class="mr-sort" data-sort="employees">Employees</button></th><th aria-sort="none"><button type="button" class="mr-sort" data-sort="check">Why to check</button></th><th aria-sort="none"><button type="button" class="mr-sort" data-sort="decision">Decision</button></th></tr></thead><tbody id="mr-rows"></tbody></table>
  <div class="row" id="mr-pages"></div>
</section>
<dialog id="mr-dlg" aria-labelledby="mr-dlg-title"><div class="mr-dlg-inner">
  <button type="button" class="mr-x" id="mr-close" aria-label="Close">&times;</button>
  <div id="mr-dlg-body"></div>
</div></dialog>
<style>
.mg-fin{border-collapse:collapse;font-size:12px;font-variant-numeric:tabular-nums}.mg-fin th,.mg-fin td{padding:2px 8px;border-bottom:1px solid #eee;text-align:right;white-space:nowrap}.mg-fin th{color:#555;font-size:11px}.mg-fin td:first-child,.mg-fin th:first-child{text-align:left}
#mr-dlg{border:0;border-radius:10px;padding:0;width:min(640px,calc(100vw - 24px));max-height:88vh;box-shadow:0 6px 30px rgba(0,0,0,.35)}
#mr-dlg::backdrop{background:rgba(0,0,0,.45)}.mr-dlg-inner{padding:18px 20px 20px;max-height:88vh;overflow-y:auto;position:relative}
.mr-x{position:absolute;top:10px;right:10px;width:34px;height:34px;border-radius:50%;border:0;background:var(--blue);color:#fff;font-size:22px;cursor:pointer}
#mr-dlg h3{margin:0 40px 2px 0;font-size:20px}#mr-dlg dl{display:grid;grid-template-columns:minmax(120px,34%) 1fr;gap:4px 12px;margin:10px 0}
#mr-dlg dt{color:#5a6070;font-size:13px}#mr-dlg dd{margin:0;font-size:14px}#mr-dlg ul{margin:0;padding-left:18px}
.mr-contact{background:#f4f5f8;border-radius:8px;padding:10px 12px;margin:10px 0}.mr-contact a{font-weight:600}
.mr-verify{display:flex;flex-wrap:wrap;gap:6px;margin-top:10px}.mr-links{margin-top:4px;display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.mr-dlg-dec{border-top:1px solid #e1e3ea;margin-top:14px;padding-top:12px;display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.mr-filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:0 12px}.mr-filters label{font-size:13px;margin-bottom:8px}
.mr-filters select,.mr-filters input{padding:6px}.mr-search{grid-column:span 2}
.mr-bulk{margin:4px 0 8px}#mr-rows td{font-size:13.5px}.mr-name{font-weight:700}.mr-flags{color:#7a4b00;font-size:12.5px}
.mr-sugg{display:inline-block;font-size:11px;font-weight:700;padding:0 6px;border-radius:8px;margin-right:4px}.s-Add{background:#d8efe9}.s-Check{background:#fbeec9}.s-Skip{background:#f3dede}
.mr-same{display:flex;flex-direction:column;gap:6px;max-height:50vh;overflow-y:auto}.mr-same-row{display:flex;justify-content:space-between;align-items:center;gap:8px;border:1px solid #e1e3ea;border-radius:8px;padding:7px 10px}
.mr-done.attach{color:#0b4f8a}tr.d-attach td{background:#eef3fa}
.mr-sort{background:none;border:0;padding:0;font:inherit;font-weight:700;color:inherit;cursor:pointer;text-align:left;white-space:nowrap}
.mr-sort::after{content:' \2195';color:#9aa0ab;font-weight:400}th[aria-sort="ascending"] .mr-sort::after{content:' \25B2';color:inherit}th[aria-sort="descending"] .mr-sort::after{content:' \25BC';color:inherit}
.mr-sort:hover,.mr-sort:focus-visible{text-decoration:underline}
.mr-dec{white-space:nowrap}.mr-dec .btn{margin:0 4px 4px 0}.mr-done{font-weight:700}.mr-done.add{color:#0b5a54}.mr-done.skip{color:#a12a2a}
tr.d-add td{background:#eef8f5}tr.d-skip td{color:#888}
</style>
<script>
(function () {
  const CSRF = <?= json_encode($_SESSION['csrf']) ?>;
  const $ = (id) => document.getElementById(id);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  let C = [], D = {}, page = 0, shown = [];
  // ---- sorting: click a column heading; click it again to reverse. Employees starts with the largest; unknown counts go last.
  let sort = { key: '', dir: 1 };
  try { const v = JSON.parse(localStorage.getItem('gl-mr-sort') || 'null'); if (v && v.key) sort = v; } catch (e) { /* not remembered */ }
  const num = (v) => { const n = parseFloat(String(v ?? '').replace(/[^0-9.]/g, '')); return Number.isFinite(n) ? n : null; };
  const SUGG_ORDER = { Add: 0, Check: 1, Skip: 2 }, DEC_ORDER = { '': 0, add: 1, attach: 2, skip: 3 };
  const SORTS = {
    name: (c) => [String(c.trade || c.name || '').toLowerCase()],
    industry: (c) => [String(c.line || '').toLowerCase() || '\uffff', String(c.naics || '')],
    employees: (c) => [num(c.employees) || null, num(c.employees_all) || null],   // 0 means not known
    check: (c) => [SUGG_ORDER[c.suggested] ?? 9, c.flags.length, (c.flags[0] || '').toLowerCase()],
    decision: (c) => [DEC_ORDER[dec(c)] ?? 9, String((D[c.key] || {}).at || '')],
  };
  function sortShown() {
    if (!sort.key || !SORTS[sort.key]) return;
    const f = SORTS[sort.key], name = SORTS.name;
    shown.sort((a, b) => {
      const A = f(a), B = f(b);
      for (let i = 0; i < A.length; i++) {
        const x = A[i], y = B[i];
        if (x === y) continue;
        if (x === null) return 1; if (y === null) return -1;   // unknown always last
        const r = typeof x === 'number' ? x - y : String(x).localeCompare(String(y));
        if (r) return r * sort.dir;
      }
      return name(a)[0].localeCompare(name(b)[0]);
    });
  }
  function showSort() {
    document.querySelectorAll('#mr-head th').forEach((th) => { const k = th.querySelector('.mr-sort').dataset.sort;
      th.setAttribute('aria-sort', k === sort.key ? (sort.dir > 0 ? 'ascending' : 'descending') : 'none'); });
  }
  $('mr-head').addEventListener('click', (e) => {
    const b = e.target.closest('.mr-sort'); if (!b) return;
    const k = b.dataset.sort;
    sort = k === sort.key ? { key: k, dir: -sort.dir } : { key: k, dir: k === 'employees' ? -1 : 1 };
    try { localStorage.setItem('gl-mr-sort', JSON.stringify(sort)); } catch (err) { /* not remembered */ }
    sortShown(); showSort(); page = 0; render();
  });
  const PER = 50;
  const dec = (c) => (D[c.key] || {}).decision || '';
  const doneLabel = (d) => ({ add: 'On the map', skip: 'Skipped', attach: 'Same as a map business' })[d] || d;
  function stats() {
    const n = { add: 0, skip: 0, attach: 0 }; C.forEach((c) => { const d = dec(c); if (d in n) n[d]++; });
    $('mr-stats').innerHTML = `<div><b>${C.length.toLocaleString()}</b><span>establishments to review</span></div>
      <div><b>${(C.length - n.add - n.skip - n.attach).toLocaleString()}</b><span>not decided yet</span></div>
      <div><b>${n.add.toLocaleString()}</b><span>added to the map</span></div><div><b>${n.attach.toLocaleString()}</b><span>same as a business on the map</span></div><div><b>${n.skip.toLocaleString()}</b><span>skipped</span></div>`;
  }
  function filter() {
    const st = $('f-status').value, sg = $('f-sugg').value, fl = $('f-flag').value, hd = $('f-hood').value, emp = +$('f-emp').value, q = $('f-q').value.trim().toLowerCase();
    shown = C.filter((c) => {
      const d = dec(c);
      if (st === 'todo' ? d : st && d !== st) return false;
      if (sg && c.suggested !== sg) return false;
      if (fl === 'none' ? c.flags.length : fl && !c.flags.some((f) => f.startsWith(fl) || f.includes(fl))) return false;
      if (hd && c.hood !== hd) return false;
      if (emp && (c.employees || 0) < emp) return false;
      if (q && ![c.name, c.trade, c.address, c.line, c.naics, c.phone].join(' ').toLowerCase().includes(q)) return false;
      return true;
    });
    sortShown(); showSort(); page = 0; render();
  }
  function render() {
    stats();
    $('mr-count').textContent = `${shown.length.toLocaleString()} shown`;
    $('bulk-add').disabled = $('bulk-skip').disabled = !shown.length;
    const rows = shown.slice(page * PER, page * PER + PER);
    $('mr-rows').innerHTML = rows.map((c) => {
      const d = dec(c), info = D[c.key] || {};
      const near = `../map.html?at=${c.lat},${c.lon}&label=${encodeURIComponent(c.trade || c.name)}`;
      return `<tr class="${d ? 'd-' + d : ''}" data-key="${esc(c.key)}">
        <td><span class="mr-name">${esc(c.trade || c.name)}</span>${c.trade && c.trade !== c.name ? `<br><span class="small">${esc(c.name)}</span>` : ''}
          <br>${esc(c.address)}, ${esc(c.zip)} &middot; ${esc(c.hood)}
          <br><span class="small">${[c.phone, c.website].filter(Boolean).map(esc).join(' &middot; ')}</span>
          <div class="mr-links"><button type="button" class="btn small" data-info>Details &amp; contacts</button> <a class="small" href="${esc(near)}" target="_blank" rel="noopener">Nearby on map</a></div></td>
        <td>${esc(c.line)}<br><span class="small">${esc(c.naics)}</span></td>
        <td class="nowrap">${c.employees ? `<b>${c.employees.toLocaleString()}</b> employee${c.employees === 1 ? '' : 's'} here` : '<span class="muted">Employees unknown</span>'}${c.employees_all ? `<br><span class="small">${esc(c.employees_all)} in whole company</span>` : ''}
          <br><span class="small">${c.sales ? 'Sales ' + esc(c.sales) : ''}${c.founded && +c.founded > 1700 ? '<br>Founded ' + esc(c.founded) : ''}</span></td>
        <td><span class="mr-sugg s-${c.suggested}">${c.suggested}</span><span class="mr-flags">${c.flags.map(esc).join('<br>')}</span></td>
        <td class="mr-dec">${d ? `<span class="mr-done ${d}">${doneLabel(d)}</span>${d === 'attach' ? `<br><span class="small">${esc(info.into_name || info.into || '')}</span>` : ''}<br><span class="small">${esc(info.by || '')} ${esc(info.at || '')}</span><br>
            <button class="btn small" data-d="">Undo</button>`
          : `<button class="btn small accept" data-d="add">Add</button><button class="btn small reject" data-d="skip">Skip</button><br><button class="btn small" data-same>Same as&hellip;</button>`}</td></tr>`;
    }).join('') || '<tr><td colspan="5" class="muted">Nothing matches these filters.</td></tr>';
    const pages = Math.ceil(shown.length / PER);
    $('mr-pages').innerHTML = pages > 1 ? `<button class="btn small" data-p="${page - 1}" ${page ? '' : 'disabled'}>Previous</button>
      <span class="muted">Page ${page + 1} of ${pages}</span><button class="btn small" data-p="${page + 1}" ${page < pages - 1 ? '' : 'disabled'}>Next</button>` : '';
  }
  async function save(decisions, label) {
    $('mr-msg').textContent = 'Saving…';
    try {
      const res = await fetch('mergent.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'decide', decisions, name: label, csrf: CSRF }) });
      const out = await res.json().catch(() => ({ error: 'The server sent an unexpected reply.' }));
      if (!res.ok || !out.ok) { $('mr-msg').textContent = out.error || 'Could not save.'; return false; }
      D = out.decisions || {}; $('mr-msg').textContent = `Saved (${out.changed}).`; return true;
    } catch (e) { $('mr-msg').textContent = 'Could not reach the server. Check your connection and try again.'; return false; }
  }
  // ---- details window: everything Mergent has on the establishment, with contacts and quick ways to check it
  const dlg = $('mr-dlg');
  $('mr-close').addEventListener('click', () => dlg.close());
  dlg.addEventListener('click', (e) => { if (e.target === dlg) dlg.close(); });
  async function openInfo(c) {
    $('mr-dlg-body').innerHTML = '<p class="muted">Loading…</p>'; dlg.showModal();
    let mg = {};
    try { const r = await fetch('mergent.php?format=json&key=' + encodeURIComponent(c.key), { credentials: 'same-origin' }); mg = (await r.json()).mergent || {}; } catch (e) { /* show what the list has */ }
    const det = mg.details || {}, items = mg.contacts || [];
    const phones = items.filter((x) => x[0] === 'phone').map((x) => x[1]), sites = items.filter((x) => x[0] === 'website').map((x) => x[1]);
    const execs = Array.isArray(det.Executives) ? det.Executives : [];
    const where = `${c.address}, Chicago, IL ${c.zip}`, nm = c.trade || c.name;
    const q = (s) => encodeURIComponent(s);
    const fin = (rows) => `<table class="mg-fin"><tr><th>Year</th><th>Sales</th><th>Employees, company</th><th>Employees, here</th></tr>${rows.map((x) => `<tr>${x.map((c) => `<td>${esc(c)}</td>`).join('')}</tr>`).join('')}</table>`;
    const dd = Object.entries(det).filter(([k]) => k !== 'Executives').map(([k, v]) => `<dt>${esc(k)}</dt><dd>${Array.isArray(v) ? fin(v) : esc(v)}</dd>`).join('');
    $('mr-dlg-body').innerHTML = `<h3 id="mr-dlg-title">${esc(nm)}</h3>${c.trade && c.trade !== c.name ? `<div class="small">${esc(c.name)}</div>` : ''}
      <div>${esc(where)} &middot; ${esc(c.hood)}</div>
      <div class="mr-contact"><b>Contact</b>
        ${phones.length ? phones.map((p) => `<div>&#9742; <a href="tel:+1${esc(p.replace(/\D/g, ''))}">${esc(p)}</a></div>`).join('') : '<div class="muted">No phone number in Mergent</div>'}
        ${sites.map((w) => `<div>&#127760; <a href="${esc(w)}" target="_blank" rel="noopener nofollow">${esc(w.replace(/^https?:\/\/(www\.)?/, ''))}</a></div>`).join('')}
        ${execs.length ? `<div style="margin-top:6px"><b>People</b><ul>${execs.map((e) => `<li>${esc(e.name)}${e.title ? ', ' + esc(e.title) : ''}${e.email ? ` &middot; <a href="mailto:${esc(e.email)}">${esc(e.email)}</a>` : ''}</li>`).join('')}</ul></div>` : ''}
        <div class="mr-verify">
          <a class="btn small" href="https://www.google.com/search?q=${q(nm + ' ' + where)}" target="_blank" rel="noopener">Search the web</a>
          <a class="btn small" href="https://www.google.com/maps/search/?api=1&query=${q(nm + ', ' + where)}" target="_blank" rel="noopener">Google Maps</a>
          <a class="btn small" href="https://www.google.com/maps/@?api=1&map_action=pano&viewpoint=${c.lat},${c.lon}" target="_blank" rel="noopener">Street View</a>
          <a class="btn small" href="https://www.ilsos.gov/corporatellc/" target="_blank" rel="noopener" title="Illinois Secretary of State business entity search">IL business registry</a>
          <a class="btn small" href="../map.html?at=${c.lat},${c.lon}&label=${q(nm)}" target="_blank" rel="noopener">Nearby on map</a>
        </div></div>
      <dl>${dd}</dl>
      ${c.flags.length ? `<p class="mr-flags"><b>Why to check:</b> ${c.flags.map(esc).join('; ')}</p>` : ''}
      <div class="mr-dlg-dec" data-key="${esc(c.key)}">${dec(c) ? `<span class="mr-done ${dec(c)}">${doneLabel(dec(c))}${dec(c) === 'attach' ? ': ' + esc((D[c.key] || {}).into_name || '') : ''}</span><button class="btn small" data-dd="">Undo</button>`
        : '<button class="btn small accept" data-dd="add">Add to the map</button><button class="btn small reject" data-dd="skip">Skip</button><button class="btn small" data-same-dlg>Same as a business on the map&hellip;</button>'}</div>`;
  }
  // ---- "Same as…": pick the business already on the map; records at the establishment's address are listed first
  function openSame(c) {
    $('mr-dlg-body').innerHTML = `<h3 id="mr-dlg-title">Same as a business on the map</h3>
      <p><b>${esc(c.trade || c.name)}</b>${c.trade && c.trade !== c.name ? ` (${esc(c.name)})` : ''}<br>${esc(c.address)}, ${esc(c.zip)} &middot; ${esc(c.hood)}</p>
      <p class="muted">Choose the business on the map that this establishment is. Its Mergent data goes into that business's popup, and no new marker is added.</p>
      <label>Search by name, address or record ID<input type="search" id="same-q" placeholder="Records at the same address are listed first" autocomplete="off"></label>
      <div id="same-res" class="mr-same" data-key="${esc(c.key)}"><p class="muted">Loading…</p></div>`;
    if (!dlg.open) dlg.showModal();
    const run = async () => {
      const q = $('same-q').value.trim();
      try {
        const r = await fetch(`api.php?action=find&q=${encodeURIComponent(q)}&near=${encodeURIComponent(c.address)}`, { credentials: 'same-origin' });
        const list = (await r.json()).records || [];
        $('same-res')._list = list;
        $('same-res').innerHTML = list.length ? list.map((x, i) => `<div class="mr-same-row"><span><b>${esc(x.name)}</b>${x.same_address ? ' <span class="mr-sugg s-Check">same address</span>' : ''}<br><span class="small">${esc(x.address)} &middot; ${esc(x.source)} &middot; ${esc(x.id)}${x.activity ? ' &middot; ' + esc(x.activity) : ''}</span></span>
          <button class="btn small accept" type="button" data-same-pick="${i}">This one</button></div>`).join('')
          : `<p class="muted">${q ? 'No records match.' : 'No records at this address. Search by name.'}</p>`;
      } catch (err) { $('same-res').innerHTML = '<p class="err">Could not search. Reload the page and try again.</p>'; }
    };
    let tm; $('same-q').addEventListener('input', () => { clearTimeout(tm); tm = setTimeout(run, 200); });
    run(); $('same-q').focus();
  }
  $('mr-dlg-body').addEventListener('click', async (e) => {
    const sp = e.target.closest('[data-same-pick]');
    if (sp) {
      const box = $('same-res'), x = box._list[+sp.dataset.samePick], c = C.find((y) => y.key === box.dataset.key);
      sp.disabled = true;
      if (await save({ [c.key]: 'attach:' + x.id }, c.trade || c.name)) { render(); openInfo(c); } else sp.disabled = false;
      return;
    }
    if (e.target.closest('[data-same-dlg]')) { openSame(C.find((y) => y.key === e.target.closest('[data-key]').dataset.key)); return; }
    const b = e.target.closest('[data-dd]'); if (!b) return;
    const key = b.closest('[data-key]').dataset.key, c = C.find((x) => x.key === key);
    b.disabled = true;
    if (await save({ [key]: b.dataset.dd }, c.trade || c.name)) { render(); openInfo(c); } else b.disabled = false;
  });
  $('mr-rows').addEventListener('click', async (e) => {
    const info = e.target.closest('[data-info]');
    if (info) { openInfo(C.find((x) => x.key === info.closest('tr').dataset.key)); return; }
    const same = e.target.closest('[data-same]');
    if (same) { openSame(C.find((x) => x.key === same.closest('tr').dataset.key)); return; }
    const b = e.target.closest('[data-d]'); if (!b) return;
    const tr = b.closest('tr'), c = C.find((x) => x.key === tr.dataset.key);
    b.disabled = true;
    if (await save({ [c.key]: b.dataset.d }, c.trade || c.name)) render(); else b.disabled = false;
  });
  $('mr-pages').addEventListener('click', (e) => { const b = e.target.closest('[data-p]'); if (b) { page = +b.dataset.p; render(); window.scrollTo(0, $('mr-count').offsetTop - 80); } });
  const bulk = async (d) => {
    const todo = shown.filter((c) => dec(c) !== d);
    if (!todo.length) return;
    if (!glConfirm($(d === 'add' ? 'bulk-add' : 'bulk-skip'), `${d === 'add' ? 'Add' : 'Skip'} all ${todo.length.toLocaleString()} establishments shown?` + (d === 'add' ? ' They go on the map right away.' : ''))) return;
    if (await save(Object.fromEntries(todo.map((c) => [c.key, d])), '')) filter();
  };
  $('bulk-add').addEventListener('click', () => bulk('add'));
  $('bulk-skip').addEventListener('click', () => bulk('skip'));
  ['f-status', 'f-sugg', 'f-flag', 'f-hood', 'f-emp'].forEach((id) => $(id).addEventListener('change', filter));
  let t; $('f-q').addEventListener('input', () => { clearTimeout(t); t = setTimeout(filter, 150); });
  fetch('mergent.php?format=json', { credentials: 'same-origin' }).then((r) => r.json()).then((out) => { C = out.candidates || []; D = out.decisions || {}; filter(); })
    .catch(() => { $('mr-rows').innerHTML = '<tr><td colspan="5" class="err">Could not load the review list.</td></tr>'; });
})();
</script>
<?php page_foot();
