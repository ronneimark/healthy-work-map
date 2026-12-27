<?php
/* Food inspection review: establishments in the City's food inspections (North Lawndale and Little Village) that matched
 * no business on the map and were not put on the map automatically (last inspected more than a year ago, found out of
 * business, a mobile vendor, or named for a person). An Administrator adds each one to the map, says it is the same as a
 * business already on the map, or skips it; all can be undone. Candidates: admin/private/food_review.json; decisions:
 * admin/private/food_decisions.json; establishments added or attached: data/food_added.json.
 *   GET  food.php?format=json   -> candidates and decisions
 *   POST food.php {action:"decide", decisions:{key:"add"|"skip"|"attach:<map id>"|""}, csrf} -> {ok, changed, decisions}
 */
define('GL_ADMIN', 1);
require __DIR__ . '/lib.php';
require __DIR__ . '/auth.php';
$me = require_login('admin', true);
$rev = food_review();

if (($_GET['format'] ?? '') === 'json' || $_SERVER['REQUEST_METHOD'] === 'POST') {
  header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
  $send = function ($v, $code = 200) { http_response_code($code); echo json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($body['csrf'] ?? ''))) $send(['error' => 'This page has been open too long. Reload it and try again.'], 400);
    $d = is_array($body['decisions'] ?? null) ? $body['decisions'] : [];
    if (!$d || count($d) > 3000) $send(['error' => 'Nothing to save.'], 400);
    $n = food_decide($d, $me['name']);
    $counts = array_count_values(array_map(fn($v) => explode(':', (string) $v)[0], array_values($d)));
    log_activity($me['email'], 'Food inspection review: ' . implode(', ', array_filter([
      !empty($counts['add']) ? $counts['add'] . ' added to the map' : '', !empty($counts['skip']) ? $counts['skip'] . ' skipped' : '',
      !empty($counts['attach']) ? $counts['attach'] . ' attached to a business already on the map' : '',
      !empty($counts['']) ? $counts[''] . ' set back to undecided' : ''])) . (count($d) === 1 ? ' (' . ($body['name'] ?? array_key_first($d)) . ')' : ''));
    $send(['ok' => true, 'changed' => $n, 'decisions' => food_decisions()]);
  }
  $send(['created' => $rev['created'] ?? '', 'source' => $rev['source'] ?? '', 'candidates' => $rev['candidates'] ?? [], 'decisions' => food_decisions()]);
}

page_head('Food inspection review', $me);
if (!$rev) { echo '<p class="err">There is no review list yet. Upload admin/private/food_review.json and reload this page.</p>'; page_foot(); exit; }
?>
<section class="card">
  <h2>Food inspections with no establishment on the map</h2>
  <p class="muted">These places were inspected by the City's food inspectors in North Lawndale and Little Village, but none of them matched a business already on the map, and they were not added automatically: only places inspected in the past year, and not found out of business, go on the map on their own. <b>Add</b> puts one on the map right away (source "City food inspection record"; one found out of business is listed in the directory as closed); <b>Skip</b> leaves it off; <b>Same as&hellip;</b> says it is a business already on the map, and puts its inspections in that business's popup. You can undo any of them. <b>Suggested</b> comes from simple checks; <b>Why to check</b> explains it. <b>Nearby on map</b> opens the map at its location.</p>
  <div class="stats" id="mr-stats"></div>
</section>
<section class="card">
  <div class="mr-filters">
    <label>Status<select id="f-status"><option value="todo">Not decided yet</option><option value="add">Added to the map</option><option value="attach">Same as a business on the map</option><option value="skip">Skipped</option><option value="">All</option></select></label>
    <label>Suggested<select id="f-sugg"><option value="">Any</option><option>Check</option><option>Skip</option></select></label>
    <label>Why to check<select id="f-flag"><option value="">Any</option>
      <option value="Last inspected">Last inspected 1 to 5 years ago</option><option value="Not inspected since">Not inspected in 5 years</option>
      <option value="Out of business">Out of business at its last inspection</option><option value="Possibly already on the map">Possibly already on the map</option>
      <option value="Mobile food vendor">Mobile food vendor</option><option value="Named for a person">Named for a person</option></select></label>
    <label>Neighborhood<select id="f-hood"><option value="">Both</option><option>North Lawndale</option><option>Little Village</option></select></label>
    <label>Last inspected<select id="f-year"><option value="">Any year</option></select></label>
    <label class="mr-search">Search<input id="f-q" type="search" placeholder="Name, address, facility type"></label>
  </div>
  <div class="row mr-bulk"><span id="mr-count" class="muted"></span>
    <button class="btn small accept" id="bulk-add" type="button">Add all shown</button>
    <button class="btn small reject" id="bulk-skip" type="button">Skip all shown</button>
    <span class="muted" id="mr-msg" role="status"></span></div>
  <table><thead><tr id="mr-head"><th aria-sort="none"><button type="button" class="mr-sort" data-sort="name">Establishment</button></th><th aria-sort="none"><button type="button" class="mr-sort" data-sort="type">Facility type</button></th><th aria-sort="none"><button type="button" class="mr-sort" data-sort="last">Inspections</button></th><th aria-sort="none"><button type="button" class="mr-sort" data-sort="check">Why to check</button></th><th aria-sort="none"><button type="button" class="mr-sort" data-sort="decision">Decision</button></th></tr></thead><tbody id="mr-rows"></tbody></table>
  <div class="row" id="mr-pages"></div>
</section>
<dialog id="mr-dlg" aria-labelledby="mr-dlg-title"><div class="mr-dlg-inner">
  <button type="button" class="mr-x" id="mr-close" aria-label="Close">&times;</button>
  <div id="mr-dlg-body"></div>
</div></dialog>
<style>
#mr-dlg{border:0;border-radius:10px;padding:0;width:min(640px,calc(100vw - 24px));max-height:88vh;box-shadow:0 6px 30px rgba(0,0,0,.35)}
#mr-dlg::backdrop{background:rgba(0,0,0,.45)}.mr-dlg-inner{padding:18px 20px 20px;max-height:88vh;overflow-y:auto;position:relative}
.mr-x{position:absolute;top:10px;right:10px;width:34px;height:34px;border-radius:50%;border:0;background:var(--blue);color:#fff;font-size:22px;cursor:pointer}
#mr-dlg h3{margin:0 40px 2px 0;font-size:20px}
.fi-tbl{border-collapse:collapse;font-size:12.5px;width:100%;margin-top:8px}.fi-tbl th,.fi-tbl td{padding:3px 8px;border-bottom:1px solid #eee;text-align:left}.fi-tbl th{color:#555;font-size:11.5px}
.r-Fail{color:#a12a2a;font-weight:700}.r-Pass{color:#0b5a54}.r-oob{color:#7a4b00;font-weight:700}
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
.mr-dec{white-space:nowrap}.mr-dec .btn{margin:0 4px 4px 0}.mr-done{font-weight:700}.mr-done.add{color:#0b5a54}.mr-done.skip{color:#a12a2a}
tr.d-add td{background:#eef8f5}tr.d-skip td{color:#888}
</style>
<script>
(function () {
  const CSRF = <?= json_encode($_SESSION['csrf']) ?>;
  const $ = (id) => document.getElementById(id);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const tc = (s) => String(s || '').toLowerCase().replace(/(^|[\s\-/(&.])([a-z])/g, (m, a, b) => a + b.toUpperCase()).replace(/'S\b/g, "'s");
  const iso = (md) => { const m = String(md || '').match(/^(\d+)\/(\d+)\/(\d{4})$/); return m ? `${m[3]}-${m[1].padStart(2, '0')}-${m[2].padStart(2, '0')}` : ''; };
  const mdOf = (d) => (d ? `${+d.slice(5, 7)}/${+d.slice(8, 10)}/${d.slice(0, 4)}` : '');
  let C = [], D = {}, page = 0, shown = [];
  let sort = { key: '', dir: 1 };
  try { const v = JSON.parse(localStorage.getItem('gl-fr-sort') || 'null'); if (v && v.key) sort = v; } catch (e) { /* not remembered */ }
  const SUGG_ORDER = { Add: 0, Check: 1, Skip: 2 }, DEC_ORDER = { '': 0, add: 1, attach: 2, skip: 3 };
  const dec = (c) => (D[c.key] || {}).decision || '';
  const SORTS = {
    name: (c) => [String(c.name).toLowerCase()],
    type: (c) => [String(c.type || '').toLowerCase() || '￿'],
    last: (c) => [iso(c.last)],
    check: (c) => [SUGG_ORDER[c.suggested] ?? 9, (c.flags[0] || '').toLowerCase()],
    decision: (c) => [DEC_ORDER[dec(c)] ?? 9, String((D[c.key] || {}).at || '')],
  };
  function sortShown() {
    if (!sort.key || !SORTS[sort.key]) return;
    const f = SORTS[sort.key];
    shown.sort((a, b) => { const A = f(a), B = f(b);
      for (let i = 0; i < A.length; i++) { if (A[i] === B[i]) continue; return String(A[i]).localeCompare(String(B[i])) * sort.dir; }
      return String(a.name).localeCompare(String(b.name)); });
  }
  function showSort() {
    document.querySelectorAll('#mr-head th').forEach((th) => { const k = th.querySelector('.mr-sort').dataset.sort;
      th.setAttribute('aria-sort', k === sort.key ? (sort.dir > 0 ? 'ascending' : 'descending') : 'none'); });
  }
  $('mr-head').addEventListener('click', (e) => {
    const b = e.target.closest('.mr-sort'); if (!b) return;
    const k = b.dataset.sort;
    sort = k === sort.key ? { key: k, dir: -sort.dir } : { key: k, dir: k === 'last' ? -1 : 1 };
    try { localStorage.setItem('gl-fr-sort', JSON.stringify(sort)); } catch (err) { /* not remembered */ }
    sortShown(); showSort(); page = 0; render();
  });
  const PER = 50;
  const doneLabel = (d) => ({ add: 'On the map', skip: 'Skipped', attach: 'Same as a map business' })[d] || d;
  const resCls = (r) => (r === 'Fail' ? 'r-Fail' : /^Pass/.test(r) ? 'r-Pass' : /Out of Business|Not Located/.test(r) ? 'r-oob' : '');
  function stats() {
    const n = { add: 0, skip: 0, attach: 0 }; C.forEach((c) => { const d = dec(c); if (d in n) n[d]++; });
    $('mr-stats').innerHTML = `<div><b>${C.length.toLocaleString()}</b><span>establishments to review</span></div>
      <div><b>${(C.length - n.add - n.skip - n.attach).toLocaleString()}</b><span>not decided yet</span></div>
      <div><b>${n.add.toLocaleString()}</b><span>added to the map</span></div><div><b>${n.attach.toLocaleString()}</b><span>same as a business on the map</span></div><div><b>${n.skip.toLocaleString()}</b><span>skipped</span></div>`;
  }
  function filter() {
    const st = $('f-status').value, sg = $('f-sugg').value, fl = $('f-flag').value, hd = $('f-hood').value, yr = $('f-year').value, q = $('f-q').value.trim().toLowerCase();
    shown = C.filter((c) => {
      const d = dec(c);
      if (st === 'todo' ? d : st && d !== st) return false;
      if (sg && c.suggested !== sg) return false;
      if (fl && !c.flags.some((f) => f.startsWith(fl))) return false;
      if (hd && c.hood !== hd) return false;
      if (yr && !String(c.last).endsWith('/' + yr)) return false;
      if (q && ![c.name, ...(c.also || []), c.address, c.type].join(' ').toLowerCase().includes(q)) return false;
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
      const near = `../map.html?at=${c.lat},${c.lon}&label=${encodeURIComponent(tc(c.name))}`;
      return `<tr class="${d ? 'd-' + d : ''}" data-key="${esc(c.key)}">
        <td><span class="mr-name">${esc(tc(c.name))}</span>${(c.also || []).length ? `<br><span class="small">Also: ${c.also.map((x) => esc(tc(x))).join('; ')}</span>` : ''}
          <br>${esc(c.address)} &middot; ${esc(c.hood)}
          <div class="mr-links"><button type="button" class="btn small" data-info>Inspections</button> <a class="small" href="${esc(near)}" target="_blank" rel="noopener">Nearby on map</a></div></td>
        <td>${esc(c.type || 'Not given')}</td>
        <td class="nowrap"><b>${c.n}</b> inspection${c.n === 1 ? '' : 's'}<br><span class="small">${esc(c.first)} to ${esc(c.last)}</span><br><span class="small ${resCls(c.result)}">Last: ${esc(c.result)}</span></td>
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
      const res = await fetch('food.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'decide', decisions, name: label, csrf: CSRF }) });
      const out = await res.json().catch(() => ({ error: 'The server sent an unexpected reply.' }));
      if (!res.ok || !out.ok) { $('mr-msg').textContent = out.error || 'Could not save.'; return false; }
      D = out.decisions || {}; $('mr-msg').textContent = `Saved (${out.changed}).`; return true;
    } catch (e) { $('mr-msg').textContent = 'Could not reach the server. Check your connection and try again.'; return false; }
  }
  // ---- inspections window: every inspection the City has for the establishment, with quick ways to check it
  const dlg = $('mr-dlg');
  $('mr-close').addEventListener('click', () => dlg.close());
  dlg.addEventListener('click', (e) => { if (e.target === dlg) dlg.close(); });
  function openInfo(c) {
    const f = (c.record.facilities || [])[0] || {}, q = encodeURIComponent, nm = tc(c.name), where = `${c.address}, Chicago, IL`;
    $('mr-dlg-body').innerHTML = `<h3 id="mr-dlg-title">${esc(nm)}</h3><div>${esc(where)} &middot; ${esc(c.hood)}</div>
      <div class="small">${[f.type, f.risk ? 'Risk ' + f.risk : '', f.lic && !/^0-/.test(f.lic) ? 'License ' + f.lic : ''].filter(Boolean).map(esc).join(' &middot; ')}</div>
      <div class="mr-verify">
        <a class="btn small" href="https://www.google.com/search?q=${q(nm + ' ' + where)}" target="_blank" rel="noopener">Search the web</a>
        <a class="btn small" href="https://www.google.com/maps/search/?api=1&query=${q(nm + ', ' + where)}" target="_blank" rel="noopener">Google Maps</a>
        <a class="btn small" href="https://www.google.com/maps/@?api=1&map_action=pano&viewpoint=${c.lat},${c.lon}" target="_blank" rel="noopener">Street View</a>
        <a class="btn small" href="../map.html?at=${c.lat},${c.lon}&label=${q(nm)}" target="_blank" rel="noopener">Nearby on map</a></div>
      <table class="fi-tbl"><tr><th>Date</th><th>Inspection</th><th>Result</th><th>Violations</th></tr>
        ${(f.insp || []).map((x) => `<tr><td>${esc(mdOf(x[1]))}</td><td>${esc(x[2])}</td><td class="${resCls(x[3])}">${esc(x[3])}</td><td>${x[4] || ''}</td></tr>`).join('')}</table>
      ${c.flags.length ? `<p class="mr-flags"><b>Why to check:</b> ${c.flags.map(esc).join('; ')}</p>` : ''}
      <div class="mr-dlg-dec" data-key="${esc(c.key)}">${dec(c) ? `<span class="mr-done ${dec(c)}">${doneLabel(dec(c))}${dec(c) === 'attach' ? ': ' + esc((D[c.key] || {}).into_name || '') : ''}</span><button class="btn small" data-dd="">Undo</button>`
        : '<button class="btn small accept" data-dd="add">Add to the map</button><button class="btn small reject" data-dd="skip">Skip</button><button class="btn small" data-same-dlg>Same as a business on the map&hellip;</button>'}</div>`;
    if (!dlg.open) dlg.showModal();
  }
  // ---- "Same as…": pick the business already on the map; records at the establishment's address are listed first
  function openSame(c) {
    $('mr-dlg-body').innerHTML = `<h3 id="mr-dlg-title">Same as a business on the map</h3>
      <p><b>${esc(tc(c.name))}</b><br>${esc(c.address)} &middot; ${esc(c.hood)}</p>
      <p class="muted">Choose the business on the map that this establishment is. Its inspections go into that business's popup, and no new marker is added.</p>
      <label>Search by name, address or record ID<input type="search" id="same-q" placeholder="Records at the same address are listed first" autocomplete="off"></label>
      <div id="same-res" class="mr-same" data-key="${esc(c.key)}"><p class="muted">Loading…</p></div>`;
    if (!dlg.open) dlg.showModal();
    const run = async () => {
      const q = $('same-q').value.trim();
      try {
        const r = await fetch(`api.php?action=find&q=${encodeURIComponent(q)}&near=${encodeURIComponent(c.address)}`, { credentials: 'same-origin' });
        const list = (await r.json()).records || [];
        $('same-res')._list = list;
        $('same-res').innerHTML = list.length ? list.map((x, i) => `<div class="mr-same-row"><span><b>${esc(x.name)}</b>${x.same_address ? ' <span class="mr-sugg s-Check">same address</span>' : ''}${x.id === c.maybe ? ' <span class="mr-sugg s-Add">suggested</span>' : ''}<br><span class="small">${esc(x.address)} &middot; ${esc(x.source)} &middot; ${esc(x.id)}${x.activity ? ' &middot; ' + esc(x.activity) : ''}</span></span>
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
      if (await save({ [c.key]: 'attach:' + x.id }, tc(c.name))) { render(); openInfo(c); } else sp.disabled = false;
      return;
    }
    if (e.target.closest('[data-same-dlg]')) { openSame(C.find((y) => y.key === e.target.closest('[data-key]').dataset.key)); return; }
    const b = e.target.closest('[data-dd]'); if (!b) return;
    const key = b.closest('[data-key]').dataset.key, c = C.find((x) => x.key === key);
    b.disabled = true;
    if (await save({ [key]: b.dataset.dd }, tc(c.name))) { render(); openInfo(c); } else b.disabled = false;
  });
  $('mr-rows').addEventListener('click', async (e) => {
    const info = e.target.closest('[data-info]');
    if (info) { openInfo(C.find((x) => x.key === info.closest('tr').dataset.key)); return; }
    const same = e.target.closest('[data-same]');
    if (same) { openSame(C.find((x) => x.key === same.closest('tr').dataset.key)); return; }
    const b = e.target.closest('[data-d]'); if (!b) return;
    const tr = b.closest('tr'), c = C.find((x) => x.key === tr.dataset.key);
    b.disabled = true;
    if (await save({ [c.key]: b.dataset.d }, tc(c.name))) render(); else b.disabled = false;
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
  ['f-status', 'f-sugg', 'f-flag', 'f-hood', 'f-year'].forEach((id) => $(id).addEventListener('change', filter));
  let t; $('f-q').addEventListener('input', () => { clearTimeout(t); t = setTimeout(filter, 150); });
  fetch('food.php?format=json', { credentials: 'same-origin' }).then((r) => r.json()).then((out) => {
    C = out.candidates || []; D = out.decisions || {};
    const yrs = [...new Set(C.map((c) => String(c.last).slice(-4)))].sort().reverse();
    $('f-year').insertAdjacentHTML('beforeend', yrs.map((y) => `<option>${y}</option>`).join(''));
    filter();
  }).catch(() => { $('mr-rows').innerHTML = '<tr><td colspan="5" class="err">Could not load the review list.</td></tr>'; });
})();
</script>
<?php page_foot();
