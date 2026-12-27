<?php
/* Merge records: say that two listings on the map are the same business (for example a City license record and a Data
 * Axle or Mergent listing under another name or a slightly different address). The record kept stays on the map and
 * shows the other's Data Axle and Mergent details and contacts; the other comes off the map and stays in the directory
 * among inactive records as "Merged into …". Merges are kept in data/inactive.json (reason "merged", with "into").
 * Undo = make the merged record active again (here, or from either record's Administration window on the map).
 * Searching and saving go through api.php (action=find, action=merge, action=set_inactive).
 */
define('GL_ADMIN', 1);
require __DIR__ . '/lib.php';
require __DIR__ . '/auth.php';
$me = require_login('admin', true);
$autoN = merge_auto_safe();
$merges = list_merges();
$sugg = array_values(array_filter(merge_suggestions(), fn($x) => empty($x['exact'])));
$recs = map_records();
$dismissed = [];
foreach (merge_dismissed() as $k => $x) { [$a, $b] = explode('|', $k); if (isset($recs[$a], $recs[$b])) $dismissed[] = ['a' => $recs[$a], 'b' => $recs[$b], 'by' => $x['by'] ?? '', 'at' => $x['at'] ?? '']; }
$WHY = ['same' => ['Same legal name', 'One record\'s business name is identical to the other\'s legal name once punctuation and words like Inc or LLC are dropped'],
  'spelling' => ['Name spelled differently', 'The names are a few letters apart: a typo, spacing or abbreviation'],
  'contains' => ['One name inside the other', 'One record\'s whole name is part of the other\'s, e.g. "Lupita\'s" and "Lupita\'s Restaurant"']];
page_head('Merge records', $me);
?>
<section class="card">
  <h2>Merge records</h2>
  <p class="muted">Use this when the same business is on the map twice, for example a City license record and a Data Axle or Mergent listing under another name. Choose the record to <b>keep</b> and the record to <b>merge into it</b>. The record kept stays on the map, and its popup gains the other record's Data Axle and Mergent details and contacts. The merged record comes off the map; the A&ndash;Z directory keeps it among inactive records as "Merged into &hellip;". Every merge can be undone. You can also merge from a business's <b>Administration</b> window on the map.</p>
</section>
<section class="card">
  <h2>Suggested merges (<?= count($sugg) ?>)</h2>
  <p class="muted"><b>Records at the same address with the same business name are merged automatically</b> (when this page opens and after a data update is accepted), so they aren't listed here; they appear under Merges below, by &ldquo;<?= h(AUTO_MERGE_BY) ?>&rdquo;<?= $autoN ? ' (' . number_format($autoN) . ' just now)' : '' ?>. Undoing one marks the pair <b>Not the same</b>, so it isn't merged again. Below are pairs at the <b>same address</b> with <b>very similar names</b> (business names, and each against the other's legal name). The record suggested to keep is the City license record when there is one; use <b>Swap</b> to keep the other. <b>Not the same</b> hides a pair for good (you can bring it back below). Listings the map already combines on its own, like a Data Axle listing with the same name and address as a City license, are not listed.</p>
  <?php if (!$sugg): ?><p class="muted">No suggestions right now.</p><?php else: ?>
  <div class="row"><label class="sg-filter">Show<select id="sg-why"><option value="">All (<?= count($sugg) ?>)</option>
    <?php foreach ($WHY as $k => [$lbl]) { $n = count(array_filter($sugg, fn($x) => $x['why'] === $k)); if ($n) echo '<option value="' . h($k) . '">' . h($lbl) . " ($n)</option>"; } ?></select></label></div>
  <table class="sg"><thead><tr><th>Keep</th><th></th><th>Merge into it</th><th>Why</th><th></th></tr></thead><tbody>
  <?php foreach ($sugg as $i => $x): $k = $x['keep']; $m = $x['merge']; ?>
    <tr data-why="<?= h($x['why']) ?>" data-keep="<?= h($k['id']) ?>" data-merge="<?= h($m['id']) ?>">
      <td class="sg-a"><b><?= h($k['name']) ?></b><?= $k['legal'] && strcasecmp($k['legal'], $k['name']) ? '<br><span class="small">Legal name: ' . h($k['legal']) . '</span>' : '' ?><br><span class="small"><?= h($k['address']) ?> &middot; <?= h($k['source']) ?> &middot; <?= h($k['id']) ?><?= $k['activity'] ? ' &middot; ' . h($k['activity']) : '' ?></span></td>
      <td class="sg-arrow" aria-hidden="true">&#8592;</td>
      <td class="sg-b"><b><?= h($m['name']) ?></b><?= $m['legal'] && strcasecmp($m['legal'], $m['name']) ? '<br><span class="small">Legal name: ' . h($m['legal']) . '</span>' : '' ?><br><span class="small"><?= h($m['address']) ?> &middot; <?= h($m['source']) ?> &middot; <?= h($m['id']) ?><?= $m['activity'] ? ' &middot; ' . h($m['activity']) : '' ?></span></td>
      <td><span class="sg-why sg-<?= h($x['why']) ?>" title="<?= h($WHY[$x['why']][1]) ?>"><?= h($WHY[$x['why']][0]) ?></span><br><span class="small">Same address</span></td>
      <td class="sg-btns"><button class="btn small primary" type="button" data-sg="merge">Merge</button><button class="btn small" type="button" data-sg="swap" title="Keep the other record instead">Swap</button><button class="btn small" type="button" data-sg="not">Not the same</button>
        <a class="small" href="../map.html?focus=<?= urlencode($k['id']) ?>" target="_blank" rel="noopener">See on map</a></td></tr>
  <?php endforeach; ?></tbody></table><?php endif; ?>
  <span id="sg-msg" class="muted" role="status"></span>
  <?php if ($dismissed): ?><details class="grp"><summary>Marked as different businesses (<?= count($dismissed) ?>)</summary>
    <table><tbody><?php foreach ($dismissed as $d): ?><tr><td><b><?= h($d['a']['name']) ?></b> <span class="small"><?= h($d['a']['source']) ?> &middot; <?= h($d['a']['id']) ?></span></td>
      <td><b><?= h($d['b']['name']) ?></b> <span class="small"><?= h($d['b']['source']) ?> &middot; <?= h($d['b']['id']) ?></span></td><td class="small"><?= h($d['a']['address']) ?></td>
      <td class="small nowrap"><?= h($d['by']) ?> <?= h($d['at']) ?></td><td><button class="btn small" type="button" data-unnot="<?= h($d['a']['id']) ?>|<?= h($d['b']['id']) ?>">Bring back</button></td></tr><?php endforeach; ?></tbody></table></details><?php endif; ?>
</section>
<section class="card">
  <h2>Merge two records</h2>
  <div class="mg-cols">
    <div class="mg-col">
      <h3><span class="mg-badge gone">1</span> Record to merge away</h3>
      <label>Search by name, address or record ID<input type="search" id="q-gone" placeholder="e.g. Lupita's, 3401 W 26th St, DA-123456789" autocomplete="off"></label>
      <div class="mg-pick" id="pick-gone" aria-live="polite"></div>
      <div class="mg-res-list" id="res-gone"></div>
    </div>
    <div class="mg-col">
      <h3><span class="mg-badge keep">2</span> Record to keep</h3>
      <label>Search by name, address or record ID<input type="search" id="q-keep" placeholder="Records at the same address as record 1 are listed first" autocomplete="off"></label>
      <div class="mg-pick" id="pick-keep" aria-live="polite"></div>
      <div class="mg-res-list" id="res-keep"></div>
    </div>
  </div>
  <p class="muted">When one of the two has a City license, keep that one: its license details stay with the business.</p>
  <label>Note (optional)<input id="mg-note" maxlength="200" placeholder="e.g. Same restaurant: Data Axle lists it under the owner's company"></label>
  <div class="row"><button class="btn primary" id="mg-save" type="button" disabled>Merge</button><span id="mg-msg" class="muted" role="status"></span></div>
</section>
<section class="card">
  <h2>Merged records (<?= count($merges) ?>)</h2>
  <?php if (!$merges): ?><p class="muted">No records have been merged yet.</p><?php else: ?>
  <table><thead><tr><th>Merged away</th><th>Into (kept)</th><th>By</th><th></th></tr></thead><tbody>
  <?php foreach ($merges as $m): ?>
    <tr><td><b><?= h($m['name']) ?></b><br><span class="small"><?= h($m['address']) ?> &middot; <?= h($m['source']) ?> &middot; <?= h($m['id']) ?></span><?= $m['note'] ? '<br><span class="small">Note: ' . h($m['note']) . '</span>' : '' ?></td>
      <td><b><?= h($m['into_name']) ?></b><br><span class="small"><?= h($m['into_address']) ?> &middot; <?= h($m['into_source']) ?> &middot; <?= h($m['into']) ?></span>
        <br><a class="small" href="../map.html?focus=<?= urlencode($m['into']) ?>" target="_blank" rel="noopener">Open on the map</a></td>
      <td class="nowrap small"><?= h($m['by']) ?><br><?= h($m['marked']) ?></td>
      <td><button class="btn small" type="button" data-undo="<?= h($m['id']) ?>" data-name="<?= h($m['name']) ?>">Undo</button></td></tr>
  <?php endforeach; ?></tbody></table><?php endif; ?>
</section>
<style>
.sg td{font-size:14px}.sg-arrow{color:var(--teal);font-size:20px;text-align:center;vertical-align:middle}
.sg-a{background:#f1faf7}.sg-btns{white-space:nowrap}.sg-btns .btn{margin:0 4px 4px 0}
.sg-why{display:inline-block;font-size:12px;font-weight:700;border-radius:8px;padding:1px 7px}.sg-same{background:#d8efe9}.sg-spelling{background:#e3e9f8}.sg-contains{background:#fbeec9}
.sg-filter{display:flex;gap:8px;align-items:center;font-size:14px}.sg-filter select{width:auto;margin:0}
.mg-cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px}
.mg-col h3{font-size:15px;margin:0 0 8px;display:flex;align-items:center;gap:8px}
.mg-badge{display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px;border-radius:50%;font-size:13px;color:#fff}
.mg-badge.gone{background:#7a7f8c}.mg-badge.keep{background:var(--teal)}
.mg-res-list{display:flex;flex-direction:column;gap:6px;max-height:340px;overflow-y:auto}
.mg-r{display:flex;justify-content:space-between;align-items:center;gap:8px;border:1px solid #e1e3ea;border-radius:8px;padding:7px 10px;font-size:14px}
.mg-r .small,.mg-pick .small{display:block}.mg-same{display:inline-block;font-size:11px;font-weight:700;background:#fff3cd;color:#6b5200;border-radius:8px;padding:0 6px}
.mg-pick:empty{display:none}.mg-pick{border-radius:8px;padding:9px 12px;margin-bottom:8px;font-size:14px;display:flex;justify-content:space-between;gap:8px;align-items:center}
#pick-gone{background:#f4f4f4;border:1.5px dashed #999}#pick-keep{background:#e3f4ef;border:1.5px solid var(--teal)}
</style>
<script>
(function () {
  const CSRF = <?= json_encode($_SESSION['csrf']) ?>;
  const $ = (id) => document.getElementById(id);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const sel = { gone: null, keep: null };
  const line = (r) => `<b>${esc(r.name)}</b>${r.same_address ? ' <span class="mg-same">same address</span>' : ''}<span class="small">${esc(r.address)}${r.hood ? ' &middot; ' + esc(r.hood) : ''} &middot; ${esc(r.source)} &middot; ${esc(r.id)}${r.activity ? '<br>' + esc(r.activity) : ''}</span>`;
  async function find(which) {
    const q = $('q-' + which).value.trim();
    const near = which === 'keep' && sel.gone ? sel.gone.id : (which === 'gone' && sel.keep ? sel.keep.id : '');
    const exclude = which === 'keep' ? (sel.gone || {}).id || '' : (sel.keep || {}).id || '';
    if (!q && !near) { $('res-' + which).innerHTML = ''; return; }
    try {
      const res = await fetch(`api.php?action=find&q=${encodeURIComponent(q)}&near=${encodeURIComponent(near)}&exclude=${encodeURIComponent(exclude)}`, { credentials: 'same-origin' });
      const out = await res.json();
      const list = (out.records || []);
      $('res-' + which).innerHTML = list.length ? list.map((r, i) => `<div class="mg-r"><span>${line(r)}</span><button class="btn small" type="button" data-pick="${which}" data-i="${i}">Choose</button></div>`).join('')
        : `<p class="muted">${q ? 'No records match.' : 'No other records at this address. Search by name.'}</p>`;
      $('res-' + which)._list = list;
    } catch (e) { $('res-' + which).innerHTML = '<p class="err">Could not search. Reload the page and try again.</p>'; }
  }
  function show(which) {
    const r = sel[which];
    $('pick-' + which).innerHTML = r ? `<span>${line(r)}</span><button class="btn small" type="button" data-clear="${which}">Change</button>` : '';
    $('mg-save').disabled = !(sel.gone && sel.keep);
  }
  document.addEventListener('click', async (e) => {
    const p = e.target.closest('[data-pick]');
    if (p) {
      const which = p.dataset.pick; sel[which] = $('res-' + which)._list[+p.dataset.i];
      $('res-' + which).innerHTML = ''; $('q-' + which).value = ''; show(which);
      const other = which === 'gone' ? 'keep' : 'gone'; if (!sel[other]) find(other);   // offer records at the same address
      return;
    }
    const c = e.target.closest('[data-clear]');
    if (c) { sel[c.dataset.clear] = null; show(c.dataset.clear); $('q-' + c.dataset.clear).focus(); return; }
    const u = e.target.closest('[data-undo]');
    if (u) {
      if (!glConfirm(u, `Undo the merge? ${u.dataset.name} goes back on the map as its own record.`)) return;
      u.disabled = true;
      const out = await post({ action: 'set_inactive', id: u.dataset.undo, name: u.dataset.name, inactive: false }, 'mg-msg');
      if (out) location.reload(); else u.disabled = false;
    }
  });
  async function post(body, msgId = 'mg-msg') {
    const msg = $(msgId); msg.textContent = 'Saving…';
    try {
      const res = await fetch('api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign({ csrf: CSRF }, body)) });
      const out = await res.json().catch(() => ({ error: 'The server sent an unexpected reply.' }));
      if (!res.ok || !out.ok) { msg.textContent = out.error || 'Could not save.'; return null; }
      return out;
    } catch (e) { msg.textContent = 'Could not reach the server. Check your connection and try again.'; return null; }
  }
  $('mg-save').addEventListener('click', async () => {
    if (!sel.gone || !sel.keep) return;
    $('mg-save').disabled = true;
    const out = await post({ action: 'merge', id: sel.gone.id, into: sel.keep.id, note: $('mg-note').value.trim() });
    if (out) location.reload(); else $('mg-save').disabled = false;
  });
  // ---- suggestions: merge, swap which record is kept, or mark as two different businesses
  const sgWhy = $('sg-why');
  if (sgWhy) sgWhy.addEventListener('change', () => document.querySelectorAll('table.sg tbody tr').forEach((tr) => { tr.hidden = sgWhy.value && tr.dataset.why !== sgWhy.value; }));
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-sg]');
    if (b) {
      const tr = b.closest('tr');
      if (b.dataset.sg === 'swap') {   // keep the other record: swap the two cells and ids
        const a = tr.querySelector('.sg-a'), z = tr.querySelector('.sg-b'), tmp = a.innerHTML; a.innerHTML = z.innerHTML; z.innerHTML = tmp;
        [tr.dataset.keep, tr.dataset.merge] = [tr.dataset.merge, tr.dataset.keep];
        tr.querySelector('a[href*="focus="]').href = '../map.html?focus=' + encodeURIComponent(tr.dataset.keep);
        return;
      }
      b.disabled = true;
      const out = b.dataset.sg === 'merge'
        ? await post({ action: 'merge', id: tr.dataset.merge, into: tr.dataset.keep, note: 'From suggested merges' }, 'sg-msg')
        : await post({ action: 'not_same', a: tr.dataset.keep, b: tr.dataset.merge }, 'sg-msg');
      if (out) location.reload(); else b.disabled = false;
      return;
    }
    const nb = e.target.closest('[data-unnot]');
    if (nb) { const [a, z] = nb.dataset.unnot.split('|'); nb.disabled = true; if (await post({ action: 'not_same', a, b: z, undo: true }, 'sg-msg')) location.reload(); else nb.disabled = false; }
  });
  let t = {};
  ['gone', 'keep'].forEach((w) => $('q-' + w).addEventListener('input', () => { clearTimeout(t[w]); t[w] = setTimeout(() => find(w), 200); }));
})();
</script>
<?php page_foot();
