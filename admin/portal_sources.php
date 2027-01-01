<?php
/* ---------------- Each update card's data sources, which the team can add to or change ----------------
 * admin/private/portal/sources_custom.json:
 *   { "<source>": { "ids": { "<original dataset ID>": "<the one to use>" }, "link": "<address>",
 *                   "added": [ { "title", "url", "id", "agency", "note", "by", "on" } ] } }
 * A changed data portal dataset (City, County or State: an ID like abcd-1234) is used by the card's download in place of the
 * original: every request for the original dataset is sent to the new one (portal_ds_rewrite, from http_get_json and
 * county_get). A source added to a card is listed on it; on the City services card a data portal dataset added there is
 * downloaded with the others (a list of facilities, each a place on the map). Elsewhere an added source is a reference for
 * the team until its card's download is built to read it. */
function portal_custom() {
  $c = json_decode((string) @file_get_contents(PRIVATE_DIR . 'portal/sources_custom.json'), true);
  return is_array($c) ? $c : [];
}
function portal_custom_save(array $c) {
  if (!is_dir(PRIVATE_DIR . 'portal')) mkdir(PRIVATE_DIR . 'portal', 0755, true);
  write_json(PRIVATE_DIR . 'portal/sources_custom.json', $c);
}
// a data portal dataset ID from an ID or any address with one in it ('' if none)
function portal_ds_id($v) {
  $v = strtolower(trim((string) $v));
  if (preg_match('/^[a-z0-9]{4}-[a-z0-9]{4}$/', $v)) return $v;
  return preg_match('#/([a-z0-9]{4}-[a-z0-9]{4})(?:[/?.]|$)#', $v, $m) ? $m[1] : '';
}
// every changed dataset: original => new
function portal_ds_map() {
  $m = [];
  foreach (portal_custom() as $src => $c) foreach ((array) ($c['ids'] ?? []) as $old => $new) if (portal_ds_id($new) && $new !== $old) $m[$old] = portal_ds_id($new);
  return $m;
}
function portal_ds_use($id) { return portal_ds_map()[$id] ?? $id; }
// a request for a changed dataset goes to the new one
function portal_ds_rewrite($url) {
  $m = portal_ds_map(); if (!$m) return $url;
  return preg_replace_callback('#/(resource|api/views)/([a-z0-9]{4}-[a-z0-9]{4})(\.json|/|\?)#', fn($x) => '/' . $x[1] . '/' . ($m[$x[2]] ?? $x[2]) . $x[3], $url);
}
// the data portal a source's datasets are on
function portal_ds_base($src) {
  $S = portal_card_def($src) ?? [];
  $b = $S['base'] ?? 'https://data.cityofchicago.org';
  return [$b, str_contains($b, 'illinois.gov') ? 'State of Illinois data portal' : (str_contains($b, 'cookcounty') ? 'Cook County data portal' : (str_contains($b, 'transportation.gov') ? 'U.S. Department of Transportation data portal' : 'City of Chicago data portal'))];
}
/* The sources a card lists: its datasets (with their names where the card knows them) and its other links, each with what
   the team changed, then the ones the team added. Each: [key, title, url, id (dataset ID or ''), original, used (the
   download reads it), added (index or null), note] */
// (the City business licenses, reviewed on update.php, have a card of their own: 'licenses')
function portal_card_def($src) { return PORTAL_SOURCES[$src] ?? ($src === 'licenses' ? ['title' => 'City business licenses', 'ids' => [CITY_DATASET]] : null); }
function portal_card_sources($src) {
  $S = portal_card_def($src) ?? []; $c = portal_custom()[$src] ?? []; [$base, $where] = portal_ds_base($src); $out = [];
  $names = [];
  if ($src === 'citysvc' && defined('CITYSVC_SETS')) foreach (CITYSVC_SETS as $k => $X) $names[$X['id']] = $X['agency'] . ': ' . $X['title'] . (!empty($X['note']) ? ' (marked on places)' : '');
  $DN = portal_ds_names();
  foreach ($S['ids'] ?? [] as $id) {
    $now = $c['ids'][$id] ?? $id;
    $portal = (string) ($DN[$now]['name'] ?? '');
    $out[] = ['key' => 'id:' . $id, 'title' => ($c['names'][$id] ?? '') ?: ($portal !== '' ? $portal : ($names[$id] ?? ($where . ' dataset'))), 'named' => isset($c['names'][$id]) || $portal !== '' ? 1 : 0,
      'about' => $portal !== '' && isset($names[$id]) && !isset($c['names'][$id]) ? $names[$id] : '', 'url' => "$base/d/$now", 'id' => $now, 'orig' => $id, 'used' => true, 'added' => null, 'note' => ''];
  }
  if (!empty($S['link'])) {
    $now = $c['link'] ?? $S['link'];
    $out[] = ['key' => 'link', 'title' => $S['linkText'] ?? 'Where the file comes from', 'named' => 1, 'about' => '', 'url' => $now, 'id' => '', 'orig' => $S['link'], 'used' => !empty($S['upload']) || !$S['ids'], 'added' => null, 'note' => ''];
  }
  foreach ((array) ($c['added'] ?? []) as $i => $a) {
    $id = portal_ds_id($a['url'] ?? '');
    $out[] = ['key' => 'add:' . $i, 'title' => $a['title'] ?? '', 'named' => 1, 'about' => '', 'url' => $a['url'] ?? '', 'id' => $id, 'orig' => '', 'used' => $src === 'citysvc' && $id !== '', 'added' => $i,
      'note' => trim(($a['agency'] ?? '') . (($a['agency'] ?? '') !== '' && ($a['note'] ?? '') !== '' ? ' · ' : '') . ($a['note'] ?? '')), 'by' => $a['by'] ?? '', 'on' => $a['on'] ?? ''];
  }
  return $out;
}
// the team's change to one of a card's sources: a new dataset or address ('' puts back the original)
function portal_card_source_edit($src, $key, $value, $who, $name = null) {
  if (!portal_card_def($src)) throw new RuntimeException('Unknown source.');
  $c = portal_custom(); $x = $c[$src] ?? []; $value = trim((string) $value);
  if ($name !== null) {   // its name on the card ('' for the portal's own)
    $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) $name)), 0, 200);
    if (str_starts_with($key, 'id:')) { $old = substr($key, 3); if ($name === '') unset($x['names'][$old]); else $x['names'][$old] = $name; }
    elseif (str_starts_with($key, 'add:') && isset($x['added'][(int) substr($key, 4)]) && $name !== '') $x['added'][(int) substr($key, 4)]['title'] = $name;
  }
  if (str_starts_with($key, 'id:')) {
    $old = substr($key, 3); if (!in_array($old, portal_card_def($src)['ids'] ?? [], true)) throw new RuntimeException('That dataset is not on this card.');
    if ($value === '') unset($x['ids'][$old]);
    else { $id = portal_ds_id($value); if ($id === '') throw new RuntimeException("\"$value\" has no data portal dataset ID in it (like $old)."); if ($id === $old) unset($x['ids'][$old]); else $x['ids'][$old] = $id; }
  } elseif ($key === 'link') {
    if ($value === '') unset($x['link']); elseif (!preg_match('#^https?://#i', $value)) throw new RuntimeException('Give the full address, starting with https://.'); else $x['link'] = $value;
  } elseif (str_starts_with($key, 'add:')) {
    $i = (int) substr($key, 4); if (!isset($x['added'][$i])) throw new RuntimeException('That source is no longer listed.');
    if ($value === '') { array_splice($x['added'], $i, 1); }
    else { if (!preg_match('#^https?://#i', $value) && !portal_ds_id($value)) throw new RuntimeException('Give the full address, starting with https://, or a data portal dataset ID.');
      $x['added'][$i]['url'] = portal_ds_id($value) && !preg_match('#^https?://#i', $value) ? portal_ds_base($src)[0] . '/d/' . portal_ds_id($value) : $value; $x['added'][$i]['on'] = date('n/j/Y'); $x['added'][$i]['by'] = $who; }
  } else throw new RuntimeException('Unknown source.');
  $c[$src] = array_filter($x); if (!$c[$src]) unset($c[$src]);
  portal_custom_save($c);
}
function portal_card_source_add($src, $title, $url, $agency, $note, $who) {
  if (!portal_card_def($src)) throw new RuntimeException('Unknown source.');
  $title = mb_substr(trim(preg_replace('/\s+/', ' ', (string) $title)), 0, 200); $url = trim((string) $url);
  if ($title === '') throw new RuntimeException('Give the source a name.');
  if (!preg_match('#^https?://#i', $url) && !portal_ds_id($url)) throw new RuntimeException('Give the full address, starting with https://, or a data portal dataset ID.');
  if (!preg_match('#^https?://#i', $url)) $url = portal_ds_base($src)[0] . '/d/' . portal_ds_id($url);
  $c = portal_custom();
  $c[$src]['added'][] = ['title' => $title, 'url' => $url, 'agency' => mb_substr(trim((string) $agency), 0, 200), 'note' => mb_substr(trim((string) $note), 0, 500), 'by' => $who, 'on' => date('n/j/Y')];
  portal_custom_save($c);
}

/* ---------- dataset names ----------
 * A data portal dataset is shown by its name: the one the team gave it on the card, else its name on the portal (asked once
 * and kept in admin/private/portal/ds_names.json), else the card's own name for it. */
function portal_ds_names() { $n = json_decode((string) @file_get_contents(PRIVATE_DIR . 'portal/ds_names.json'), true); return is_array($n) ? $n : []; }
// the API address of a card's data portal (the test site's mock portals included)
function portal_ds_api($src) {
  $b = portal_ds_base($src)[0];
  if (str_contains($b, 'illinois.gov')) return function_exists('portal_state_base') ? portal_state_base() : $b;
  if (str_contains($b, 'cookcounty')) return defined('COUNTY_API_BASE') ? COUNTY_API_BASE : $b;
  return CITY_API_BASE;
}
// ask the portals for the names not yet kept (all at once, a few seconds at most); id => name
function portal_ds_fetch_names(array $want) {
  $have = portal_ds_names(); $todo = [];
  $week = date('Y-m-d', strtotime('-7 days'));
  foreach ($want as $id => $api) if (!isset($have[$id]) || (($have[$id]['name'] ?? '') === '' && ($have[$id]['at'] ?? '') < $week)) $todo[$id] = $api;   // (one not found is asked again after a week)
  if ($todo) {
    $mh = curl_multi_init(); $hs = [];
    foreach ($todo as $id => $api) {
      $ch = curl_init(rtrim($api, '/') . '/api/views/' . $id . '.json');
      curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER => array_filter(['Accept: application/json', defined('CITY_APP_TOKEN') && CITY_APP_TOKEN ? 'X-App-Token: ' . CITY_APP_TOKEN : null])]);
      curl_multi_add_handle($mh, $ch); $hs[$id] = $ch;
    }
    do { $st = curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1); } while ($run && $st === CURLM_OK);
    foreach ($hs as $id => $ch) {
      $j = json_decode((string) curl_multi_getcontent($ch), true);
      $have[$id] = ['name' => curl_getinfo($ch, CURLINFO_HTTP_CODE) < 400 && is_array($j) ? trim((string) ($j['name'] ?? '')) : '', 'at' => date('Y-m-d')];
      curl_multi_remove_handle($mh, $ch); curl_close($ch);
    }
    curl_multi_close($mh);
    if (!is_dir(PRIVATE_DIR . 'portal')) mkdir(PRIVATE_DIR . 'portal', 0755, true);
    write_json(PRIVATE_DIR . 'portal/ds_names.json', $have);
  }
  $out = []; foreach ($want as $id => $api) if (($have[$id]['name'] ?? '') !== '') $out[$id] = $have[$id]['name'];
  return $out;
}
// every data portal dataset the cards list (as changed or added by the team) => its portal's API address
function portal_ds_all() {
  $out = [];
  foreach (array_merge(array_keys(PORTAL_SOURCES), ['licenses']) as $src) foreach (portal_card_sources($src) as $x) if ($x['id'] !== '') $out[$x['id']] = portal_ds_api($src);
  return $out;
}
