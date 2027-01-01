<?php
/* Verify for public: confirming Data Axle and Mergent information from public sources, so it can be shown to everyone.
 *
 * Data Axle and Mergent license their data for internal use only. The public map shows an establishment that only they
 * list, or a detail that only they give (employees, sales, phone, ...), once someone on the team has confirmed it from a
 * public source (City records, the business's website, a visit, a phone call, ...). What is published is the value the
 * team confirmed, labeled with how it was confirmed; never Data Axle's or Mergent's own record.
 *
 *   admin/private/verifications.json   every check: who, when, how, link, note (private)
 *   data/verified.json                 what the public sees: confirmed establishments and details only
 *
 * Verified establishments get a public ID (VE-##########), because the Data Axle and Mergent record IDs are themselves
 * licensed data (a Data Axle record number, a D&B D-U-N-S number).
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

/* How something was confirmed. Keys are stored; labels are shown. */
const VERIFY_METHODS = [
  'city_license' => 'City of Chicago business license data',
  'web_search' => 'Google or other web search',
  'maps' => 'Google Maps or Street View',
  'website' => "The business's own website",
  'social' => "The business's social media page",
  'directory' => 'Online directory or review site (Yelp, BBB, chamber of commerce)',
  'il_sos' => 'Secretary of State Business Entity Search',
  'irs' => 'IRS tax-exempt organization search',
  'gov_records' => 'Other government records (OSHA, state licenses, permits, inspections)',
  'nlrb' => 'NLRB case records (union petitions)',
  'city_contract' => 'City of Chicago contract records',
  'city_env' => 'City of Chicago environmental records',
  'sbif' => 'City of Chicago Small Business Improvement Fund records',
  'tif' => 'City of Chicago TIF-funded project records',
  'food' => 'City of Chicago food inspection records',
  'nof' => 'City of Chicago Neighborhood Opportunity Fund records',
  'tifworks' => 'City of Chicago TIF Works records',
  'osha' => 'U.S. Department of Labor OSHA inspection records',
  'whd' => 'U.S. Department of Labor Wage and Hour Division case records',
  'ita' => 'OSHA injury and illness reports (Form 300A summaries)',
  'cdg' => 'City of Chicago Community Development Grant records',
  'news' => 'News story or press release',
  'walk_in' => 'Walk-in visit',
  'sign' => 'Sign or storefront seen (photo)',
  'phone' => 'Phone call',
  'text' => 'Text message',
  'email' => 'E-mail',
  'worker' => 'Worker or community member report',
  'other' => 'Other public source',
];
/* What an establishment check can conclude */
const VERIFY_OUTCOMES = [
  'verified' => 'Confirmed: operating at this address',
  'unconfirmed' => "Couldn't confirm yet",
  'closed' => 'Closed or moved away',
  'not_workplace' => 'Not a workplace (ATM, drop box, duplicate listing, ...)',
];
/* The details that can be confirmed, and where Data Axle and Mergent keep them */
const VERIFY_FIELDS = [
  'industry' => ['Industry (NAICS code)', []],
  'employees_here' => ['Employees at this location', ['Employees at this location']],
  'employees_total' => ['Employees, whole company', ['Employees, whole company', 'Employees, whole company, D&B “Year 1” figure']],
  'sales' => ['Annual sales', ['Annual sales (estimate)', 'Sales, D&B “Year 1” figure']],
  'year_established' => ['Year established', ['Year established', 'Year founded']],
  'description' => ['What the business does', ['Description', 'Line of business', 'Other lines of business', 'Listed as (SIC)']],
  'phone' => ['Phone', []],
  'website' => ['Website', []],
  'email' => ['E-mail', []],
  'hours' => ['Hours', ['Hours']],
  'company_type' => ['Type of company', ['Company type', 'Ownership']],
  'location_type' => ['Location type (single site, headquarters, branch)', ['Location type']],
  'parent_company' => ['Parent company', ['Parent company', 'Subsidiary']],
  'other_name' => ['Also known as', ['Trade name']],
  'executives' => ['Owners and managers', ['Executives']],
  'building_size' => ['Building size (sq ft)', ['Building size (sq ft)', 'Facility size (sq ft)']],
  'owns_leases' => ['Owns or rents its space', ['Owns or leases', 'Owns or rents']],
  'ein' => ['Employer ID number (EIN)', ['Employer ID number (EIN)']],
  'duns' => ['D-U-N-S number', ['D-U-N-S number']],
  'minority_owned' => ['Minority-owned', ['Minority-owned']],
];
const CONTACT_FIELD_KEYS = ['phone' => 'phone', 'website' => 'website', 'email' => 'email'];

function verifications_path() { private_dir(); return PRIVATE_DIR . 'verifications.json'; }
function load_verifications() {
  $p = verifications_path();
  $d = is_file($p) ? json_decode(file_get_contents($p), true) : null;
  return (is_array($d) ? $d : []) + ['establishments' => [], 'fields' => []];
}
/* read-modify-write under a lock; rebuilds the public file afterwards */
function update_verifications(callable $fn) {
  $fp = fopen(verifications_path() . '.lock', 'c'); flock($fp, LOCK_EX);
  $d = load_verifications();
  $out = $fn($d);
  $tmp = verifications_path() . '.tmp';
  file_put_contents($tmp, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
  rename($tmp, verifications_path());
  build_verified_public($d);
  flock($fp, LOCK_UN); fclose($fp);
  return $out;
}

/* A public ID for an establishment that only Data Axle or Mergent listed. Fixed once given (kept in its record). */
function public_id_for($orig) {
  $h = hash_hmac('sha256', $orig, 'gl-verified|' . (defined('SETUP_CODE') ? SETUP_CODE : 'x'));
  return 'VE-' . str_pad((string) (hexdec(substr($h, 0, 8)) % 10000000000), 10, '0', STR_PAD_LEFT);
}

/* ---------- what Data Axle and Mergent say, organized the way the map shows it ----------
   'est'   => establishments only Data Axle or Mergent list (shown as their own markers on the map)
   'parts' => for each business on the map (license or establishment), the Data Axle and Mergent records that describe it
   Follows applyAxle / applyMergent / applyMerges in assets/common.js. */
function licensed_index() {
  static $idx = null;
  if ($idx !== null) return $idx;
  $idx = ['est' => [], 'parts' => [], 'name' => []];
  $byAddr = []; $sites = [];
  $idOf = fn($r) => ($r['ACCOUNT NUMBER'] ?? '') . '-' . ($r['SITE NUMBER'] ?? '');
  $here = function ($r) use (&$byAddr, $idOf) { $k = addr_key($r['ADDRESS'] ?? ''); if ($k !== '') $byAddr[$k][] = $r; };
  $twinOf = function ($r) use (&$byAddr, $idOf) {
    $at = $byAddr[addr_key($r['ADDRESS'] ?? '')] ?? [];
    foreach ($at as $o) if (same_business($r['DOING BUSINESS AS NAME'] ?? '', array_merge([$o['DOING BUSINESS AS NAME'] ?? '', $o['LEGAL NAME'] ?? ''], split_list($o['other_names'] ?? '')), count($at) >= 3)) return $idOf($o);
    return null;
  };
  $part = function ($to, $src, $name, $details, $contacts, $naics) use (&$idx) {
    $idx['parts'][$to][] = ['src' => $src, 'name' => $name, 'details' => $details ?: [], 'contacts' => $contacts ?: [], 'naics' => $naics];
  };
  foreach (read_json('businesses.json', []) as $r) {
    $here($r); $id = $idOf($r); $sites[$id] = $id; foreach (split_list($r['all_site_ids'] ?? '') as $s) $sites[$s] = $sites[$s] ?? $id;
    $idx['name'][$id] = trim($r['DOING BUSINESS AS NAME'] ?: $r['LEGAL NAME']);
  }
  $axle = read_json('axle.json', []);
  foreach (($axle['info'] ?? []) as $sid => $e) if (isset($sites[$sid]))
    $part($sites[$sid], 'Data Axle', $e['name'] ?? '', $e['details'] ?? [], $e['contacts'] ?? [], ($e['naics']['NAICS CODE'] ?? '') ?: null);
  $daEst = [];
  foreach (($axle['employers'] ?? []) as $r) {
    $ax = $r['axle'] ?? [];
    $to = $twinOf($r);
    if ($to) { $part($to, 'Data Axle', $r['DOING BUSINESS AS NAME'] ?? '', $ax['details'] ?? [], $ax['contacts'] ?? [], $r['NAICS CODE'] ?? null); continue; }
    $id = $idOf($r); unset($r['axle']);
    $idx['est'][$id] = ['rec' => $r, 'src' => 'Data Axle']; $idx['name'][$id] = trim($r['DOING BUSINESS AS NAME'] ?: $r['LEGAL NAME']);
    $part($id, 'Data Axle', $r['DOING BUSINESS AS NAME'] ?? '', $ax['details'] ?? [], $ax['contacts'] ?? [], $r['NAICS CODE'] ?? null);
    $daEst[] = $r; $sites[$id] = $id;
  }
  foreach ($daEst as $r) $here($r);
  $mg = read_json('mergent.json', []);
  foreach (($mg['info'] ?? []) as $sid => $e) if (isset($sites[$sid]))
    $part($sites[$sid], 'Mergent', $e['name'] ?? '', $e['details'] ?? [], $e['contacts'] ?? [], null);
  foreach ((read_json('mergent_added.json', [])['employers'] ?? []) as $r) {
    $m = $r['mergent'] ?? [];
    $to = !empty($r['ATTACH_TO']) && isset($sites[$r['ATTACH_TO']]) ? $sites[$r['ATTACH_TO']] : $twinOf($r);
    if ($to) { $part($to, 'Mergent', $r['DOING BUSINESS AS NAME'] ?? '', $m['details'] ?? [], $m['contacts'] ?? [], null); continue; }
    $id = $idOf($r); unset($r['mergent']);
    $idx['est'][$id] = ['rec' => $r, 'src' => 'Mergent']; $idx['name'][$id] = trim($r['DOING BUSINESS AS NAME'] ?? '');
    $part($id, 'Mergent', $r['DOING BUSINESS AS NAME'] ?? '', $m['details'] ?? [], $m['contacts'] ?? [], $r['NAICS CODE'] ?? null);
  }
  // merged records: the one kept shows the details of the one merged into it
  $inactive = load_inactive()['businesses'];
  foreach ($inactive as $id => $x) {
    if (($x['reason'] ?? '') === 'merged' && !empty($x['into']) && !empty($idx['parts'][$id]))
      foreach ($idx['parts'][$id] as $p) $idx['parts'][$x['into']][] = $p;
    if (isset($idx['est'][$id])) $idx['est'][$id]['inactive'] = $x;
  }
  return $idx;
}

/* What Data Axle and Mergent say for each detail of one business: [field => [['src' => ..., 'value' => ...], ...]] */
function licensed_values($id) {
  $out = [];
  $add = function ($f, $src, $v) use (&$out) {
    if (is_array($v)) $v = implode('; ', array_map(fn($e) => is_array($e) ? trim(($e['name'] ?? '') . (!empty($e['title']) ? ', ' . $e['title'] : '')) : (string) $e, $v));
    $v = trim((string) $v); if ($v === '') return;
    foreach ($out[$f] ?? [] as $x) if (strcasecmp($x['value'], $v) === 0) return;
    $out[$f][] = ['src' => $src, 'value' => $v];
  };
  foreach (licensed_index()['parts'][$id] ?? [] as $p) {
    if (!empty($p['naics'])) $add('industry', $p['src'], substr(preg_replace('/\D/', '', $p['naics']), 0, 6) . ' ' . (naics_title(substr(preg_replace('/\D/', '', $p['naics']), 0, 6)) ?? ''));
    foreach (VERIFY_FIELDS as $f => [$label, $keys]) foreach ($keys as $k) if (isset($p['details'][$k]) && $k !== 'Sales and employees by year') $add($f, $p['src'], $p['details'][$k]);
    if (!empty($p['details']['NAICS (D&B)'])) $add('industry', $p['src'], $p['details']['NAICS (D&B)']);
    foreach ($p['contacts'] as $c) { $t = is_array($c) ? ($c[0] ?? ($c['field'] ?? '')) : ''; $v = is_array($c) ? ($c[1] ?? ($c['value'] ?? '')) : ''; if (isset(CONTACT_FIELD_KEYS[$t])) $add(CONTACT_FIELD_KEYS[$t], $p['src'], $v); }
  }
  return $out;
}

/* ---------- the public file ---------- */
function method_labels($keys) { return array_values(array_filter(array_map(fn($k) => VERIFY_METHODS[$k] ?? null, (array) $keys))); }
function naics_public($code) {   // at most 6 digits, with its title and sector
  $c = substr(preg_replace('/\D/', '', (string) $code), 0, 6);
  if ($c === '') return null;
  $t = naics_title($c);
  for ($n = strlen($c) - 1; !$t && $n >= 2; $n--) $t = naics_title(substr($c, 0, $n));
  return ['code' => $c, 'title' => $t ?? '', 'sector' => SECTORS[substr($c, 0, 2)] ?? ''];
}
function build_verified_public($d = null) {
  $d = $d ?? load_verifications();
  $idx = licensed_index();
  $pub = ['updated' => date('n/j/Y g:i a'), 'establishments' => [], 'fields' => []];
  $pubIds = [];
  foreach ($d['establishments'] as $orig => $v) {
    if (($v['status'] ?? '') !== 'verified' || empty($idx['est'][$orig])) continue;
    $r = $idx['est'][$orig]['rec'];
    if (!empty($idx['est'][$orig]['inactive'])) continue;   // merged away or marked closed on the map
    $n = naics_public($v['naics'] ?? '');
    $loc = [];
    foreach (['CITY', 'STATE', 'ZIP CODE', 'COMMUNITY AREA', 'COMMUNITY AREA NAME', 'NEIGHBORHOOD', 'WARD', 'PRECINCT', 'WARD PRECINCT', 'POLICE DISTRICT', 'LATITUDE', 'LONGITUDE'] as $k) if (($r[$k] ?? '') !== '') $loc[$k] = $r[$k];
    $pub['establishments'][] = ['id' => $v['pub'], 'name' => $v['name'], 'address' => $v['address'], 'loc' => $loc,
      'naics' => $n, 'how' => method_labels($v['methods'] ?? []), 'url' => $v['url'] ?? '', 'date' => $v['date'] ?? ''];
    $pubIds[$orig] = $v['pub'];
  }
  $licensed = [];
  foreach (read_json('businesses.json', []) as $r) $licensed[$r['ACCOUNT NUMBER'] . '-' . $r['SITE NUMBER']] = is_peddler($r);
  foreach ($d['fields'] as $id => $fields) {
    $to = $pubIds[$id] ?? ((isset($licensed[$id]) && !$licensed[$id]) ? $id : null);   // public businesses only (not peddlers)
    if (!$to) continue;
    foreach ($fields as $f => $v) {
      if (($v['status'] ?? '') !== 'verified' || !isset(VERIFY_FIELDS[$f])) continue;
      $val = $f === 'industry' ? naics_public($v['value']) : trim((string) $v['value']);
      if (!$val) continue;
      $pub['fields'][$to][$f] = ['label' => VERIFY_FIELDS[$f][0], 'value' => $val, 'how' => method_labels($v['methods'] ?? []), 'url' => $v['url'] ?? '', 'date' => $v['date'] ?? ''];
    }
  }
  // NLRB petitions (data/nlrb.json) are public records that an establishment exists: a Data Axle or Mergent listing
  // matched to a petition is public, unless the team has checked it and found it closed or not a workplace,
  // or it has since closed (then the map shows the NLRB record as closed instead)
  foreach (public_record_matches() as $orig => $e) {
    if (isset($pubIds[$orig]) || empty($idx['est'][$orig]) || !empty($idx['est'][$orig]['inactive'])) continue;
    $team = $d['establishments'][$orig]['status'] ?? '';
    if (in_array($team, ['closed', 'not_workplace'], true)) continue;
    $r = $idx['est'][$orig]['rec']; $loc = [];
    foreach (['CITY', 'STATE', 'ZIP CODE', 'COMMUNITY AREA', 'COMMUNITY AREA NAME', 'NEIGHBORHOOD', 'WARD', 'PRECINCT', 'WARD PRECINCT', 'POLICE DISTRICT', 'LATITUDE', 'LONGITUDE'] as $k) if (($r[$k] ?? '') !== '') $loc[$k] = $r[$k];
    $id = public_id_for($orig);
    $dt = DateTime::createFromFormat('!n/j/Y', (string) ($e['filed'] ?? ''));
    $pub['establishments'][] = ['id' => $id, 'name' => $e['name'] ?? '', 'address' => $e['address'] ?? '', 'loc' => $loc,
      'naics' => naics_public($e['naics']['code'] ?? ''), 'how' => [$e['how']], 'url' => $e['url'], 'date' => $dt ? $dt->format('Y-m-d') : ''];
    $pubIds[$orig] = $id;
  }
  if (!$pub['fields']) $pub['fields'] = new stdClass();
  write_json(DATA_DIR . 'verified.json', $pub);
  return $pub;
}
/* public ID -> original record ID, for verified establishments (used to give non-licensed editors the right record) */
function verified_public_map() {
  $m = [];
  foreach (load_verifications()['establishments'] as $orig => $v) if (!empty($v['pub'])) $m[$v['pub']] = $orig;
  foreach (array_keys(public_record_matches()) as $orig) { $p = public_id_for($orig); if (!isset($m[$p])) $m[$p] = $orig; }
  return $m;
}
/* Public records matched to a Data Axle or Mergent listing, by original record ID: NLRB petitions (data/nlrb.json,
   open establishments only) and City of Chicago contracts (data/contracts.json). Each gives the name, address and
   estimated industry to publish, how it is known ('how', 'url') and the date of the latest record ('filed'). */
function public_record_matches() {
  static $m = null; if ($m !== null) return $m;
  $m = [];
  $latest = function ($dates) { $dates = array_filter($dates); usort($dates, fn($a, $b) => strtotime($a) <=> strtotime($b)); return end($dates) ?: ''; };
  $n = json_decode((string) @file_get_contents(DATA_DIR . 'nlrb.json'), true) ?: [];
  foreach (($n['establishments'] ?? []) as $e) {
    if (!preg_match('/^(DA|MG)-\d+$/', (string) ($e['match'] ?? '')) || !empty($e['closed'])) continue;
    $m[$e['match']] = $e + ['filed' => $latest(array_map(fn($c) => $n['petitions'][$c]['filed'] ?? '', $e['cases'])),
      'how' => 'NLRB case records (union petition ' . implode(', ', $e['cases']) . ')', 'url' => 'https://www.nlrb.gov/case/' . end($e['cases'])];
  }
  $c = json_decode((string) @file_get_contents(DATA_DIR . 'contracts.json'), true) ?: [];
  foreach (($c['vendors'] ?? []) as $v) {
    if (!preg_match('/^(DA|MG)-\d+$/', (string) ($v['match'] ?? '')) || isset($m[$v['match']])) continue;
    // the summary gives the number of contracts and the latest approval (the contracts themselves are in data/contract_records/)
    $k = (int) ($v['n'] ?? count($v['contracts'] ?? []));
    $m[$v['match']] = array_diff_key($v, ['rh' => 1, 'ags' => 1]) + ['filed' => $v['last'] ?? $latest(array_map(fn($x) => $x['last'] ?? '', $v['contracts'] ?? [])),
      'how' => "City of Chicago contract records ($k contract" . ($k > 1 ? 's' : '') . ')', 'url' => ''];
  }
  // City environmental records (data/env.json): a listing that a permit, inspection or enforcement case at its address names
  $v = json_decode((string) @file_get_contents(DATA_DIR . 'env.json'), true) ?: [];
  foreach (($v['public'] ?? []) as $orig => $e) {
    if (!preg_match('/^(DA|MG)-\d+$/', (string) $orig) || isset($m[$orig])) continue;
    $m[$orig] = $e + ['how' => 'City of Chicago environmental records (named on a permit, inspection or enforcement case at this address)', 'url' => ''];
  }
  // Small Business Improvement Fund grants (data/sbif.json); a grant named only for a person makes nothing public
  $g = json_decode((string) @file_get_contents(DATA_DIR . 'sbif.json'), true) ?: [];
  foreach (($g['grants'] ?? []) as $e) {
    $orig = (string) ($e['match'] ?? '');
    if (!preg_match('/^(DA|MG)-\d+$/', $orig) || !empty($e['joined'])) continue;
    if (isset($m[$orig])) {   // already public from another record: fill in an industry it lacks
      if (empty($m[$orig]['naics']['code']) && !empty($e['naics']['code'])) $m[$orig]['naics'] = $e['naics'];
      continue;
    }
    $last = $e['projects'][0] ?? [];
    $m[$orig] = $e + ['filed' => $last['completed'] ?? ($last['approved'] ?? ''), 'how' => 'City of Chicago Small Business Improvement Fund records (' . count($e['projects']) . ' grant' . (count($e['projects']) > 1 ? 's' : '') . ')', 'url' => ''];
  }
  // City food inspections (data/food.json and the establishments attached in the Food inspection review): a listing
  // inspected in the past 5 years and not found out of business
  $cut = date('Y-m-d', strtotime('-5 years'));
  foreach ((food_all()['establishments'] ?? []) as $e) {
    $orig = (string) ($e['match'] ?? '');
    if (!preg_match('/^(DA|MG)-\d+$/', $orig) || isset($m[$orig]) || !empty($e['closed']) || ($e['latest'] ?? '') < $cut) continue;
    $n = (int) ($e['n'] ?? 0); if (!$n) foreach (($e['facilities'] ?? []) as $fa) $n += count($fa['insp']);
    $name = ucwords(strtolower($e['name']));
    $m[$orig] = ['name' => $name, 'address' => $e['address'], 'naics' => $e['naics'], 'filed' => date('n/j/Y', strtotime($e['latest'])),
      'how' => "City of Chicago food inspection records ($n inspection" . ($n > 1 ? 's' : '') . ', latest ' . date('n/j/Y', strtotime($e['latest'])) . ')', 'url' => ''];
  }
  // Neighborhood Opportunity Fund grants (data/nof.json)
  $nf = json_decode((string) @file_get_contents(DATA_DIR . 'nof.json'), true) ?: [];
  foreach (($nf['projects'] ?? []) as $e) {
    $orig = (string) ($e['match'] ?? '');
    if (!preg_match('/^(DA|MG)-\d+$/', $orig) || isset($m[$orig]) || empty($e['name'])) continue;
    $last = $e['projects'][0] ?? []; $n = count($e['projects']);
    $m[$orig] = $e + ['filed' => ($last['completed'] ?? '') ?: ($last['approved'] ?? ''), 'how' => "City of Chicago Neighborhood Opportunity Fund records ($n grant" . ($n > 1 ? 's' : '') . ')', 'url' => ''];
  }
  // TIF Works workforce training grants (data/tifworks.json)
  $tw = json_decode((string) @file_get_contents(DATA_DIR . 'tifworks.json'), true) ?: [];
  foreach (($tw['projects'] ?? []) as $e) {
    $orig = (string) ($e['match'] ?? '');
    if (!preg_match('/^(DA|MG)-\d+$/', $orig) || isset($m[$orig]) || empty($e['name'])) continue;
    $last = $e['projects'][0] ?? []; $n = count($e['projects']);
    $m[$orig] = $e + ['filed' => ($last['completed'] ?? '') ?: ($last['approved'] ?? ''), 'how' => "City of Chicago TIF Works records ($n training grant" . ($n > 1 ? 's' : '') . ')', 'url' => ''];
  }
  // OSHA inspections (data/osha.json): a listing inspected at a fixed workplace in the past 5 years, shown under OSHA's
  // own name, address and industry for the establishment
  $os = json_decode((string) @file_get_contents(DATA_DIR . 'osha.json'), true) ?: [];
  $cut = date('Y-m-d', strtotime('-5 years'));
  foreach (($os['sites'] ?? []) as $e) {
    $orig = (string) ($e['match'] ?? '');
    if (!preg_match('/^(DA|MG)-\d+$/', $orig) || isset($m[$orig]) || empty($e['name']) || !empty($e['site']) || ($e['latest'] ?? '') < $cut) continue;
    $n = count($e['insp']);
    $m[$orig] = ['name' => $e['name'], 'address' => $e['address'], 'naics' => $e['naics'] ?? [], 'filed' => date('n/j/Y', strtotime($e['latest'])),
      'how' => "U.S. Department of Labor OSHA inspection records ($n inspection" . ($n > 1 ? 's' : '') . ', latest ' . date('n/j/Y', strtotime($e['latest'])) . ')', 'url' => ''];
  }
  // Wage and Hour Division cases (data/whd.json): a listing with a case in the past 5 years, shown under the name, address
  // and industry in the case record
  $wh = json_decode((string) @file_get_contents(DATA_DIR . 'whd.json'), true) ?: [];
  foreach (($wh['sites'] ?? []) as $e) {
    $orig = (string) ($e['match'] ?? '');
    if (!preg_match('/^(DA|MG)-\d+$/', $orig) || isset($m[$orig]) || empty($e['name']) || ($e['latest'] ?? '') < $cut) continue;
    $n = count($e['cases']);
    $m[$orig] = ['name' => $e['name'], 'address' => $e['address'], 'naics' => $e['naics'] ?? [], 'filed' => date('n/j/Y', strtotime($e['latest'])),
      'how' => "U.S. Department of Labor Wage and Hour Division case records ($n case" . ($n > 1 ? 's' : '') . ', latest ending ' . date('n/j/Y', strtotime($e['latest'])) . ')', 'url' => ''];
  }
  // OSHA injury and illness reports (data/ita.json): a listing whose employer filed a report for one of the past 5 years,
  // shown under the name, address and industry in its latest report
  $it = json_decode((string) @file_get_contents(DATA_DIR . 'ita.json'), true) ?: [];
  $cutY = (int) date('Y') - 5;
  foreach (($it['sites'] ?? []) as $e) {
    $orig = (string) ($e['match'] ?? '');
    if (!preg_match('/^(DA|MG)-\d+$/', $orig) || isset($m[$orig]) || empty($e['name']) || (int) ($e['latest'] ?? 0) < $cutY) continue;
    $n = count(array_unique(array_column($e['y'] ?? [], 0)));
    $m[$orig] = ['name' => $e['name'], 'address' => $e['address'], 'naics' => $e['naics'] ?? [], 'filed' => '12/31/' . $e['latest'],
      'how' => "OSHA injury and illness reports ($n year" . ($n > 1 ? 's' : '') . ', latest for ' . $e['latest'] . ')', 'url' => ''];
  }
  // Community Development Grants (data/cdg.json): a listing awarded a grant, shown under the grant record's name and address
  $cd = json_decode((string) @file_get_contents(DATA_DIR . 'cdg.json'), true) ?: [];
  foreach (($cd['grants'] ?? []) as $e) {
    $orig = (string) ($e['match'] ?? '');
    if (!preg_match('/^(DA|MG)-\d+$/', $orig) || isset($m[$orig]) || empty($e['name'])) continue;
    $m[$orig] = ['name' => $e['name'], 'address' => $e['address'], 'naics' => $e['naics'] ?? [], 'filed' => date('n/j/Y', strtotime($e['latest'])),
      'how' => 'City of Chicago Community Development Grant records', 'url' => ''];
  }
  // TIF-funded redevelopment and intergovernmental projects (data/tif.json)
  $t = json_decode((string) @file_get_contents(DATA_DIR . 'tif.json'), true) ?: [];
  foreach (($t['projects'] ?? []) as $e) {
    $orig = (string) ($e['match'] ?? '');
    if (!preg_match('/^(DA|MG)-\d+$/', $orig) || isset($m[$orig])) continue;
    $last = $e['projects'][0] ?? [];
    $n = count($e['projects']);
    $m[$orig] = $e + ['filed' => ($last['completed'] ?? '') ?: ($last['approved'] ?? ''), 'how' => "City of Chicago TIF-funded project records ($n project" . ($n > 1 ? 's' : '') . ')', 'url' => ''];
  }
  return $m;
}

/* ---------- Data Axle and Mergent establishments confirmed by other public records ----------
 * As on the map (assets/common.js): an establishment a City service confirms (a fire or police station, school, library,
 * Park District building, senior, community service or workforce center, or public health clinic: data/citysvc.json), a
 * City department's place on land the City owns now (data/cityland.json), or one a public record named in the past 24
 * months (OSHA inspections, Wage and Hour cases, NLRB petitions, EPA ECHO and TRI, certified firms, City and State lobbying,
 * Illinois and federal contributions, tax-exempt parcels), with a name like the listing's. They come off the list of
 * establishments to verify. id => [what confirms it, date]. */
const VERIFY_CITY_NAME = '/\b(CITY OF CHICAGO|CHICAGO (POLICE|FIRE|PUBLIC LIBRARY|DEPARTMENT|DEPT|PARK DISTRICT|HOUSING AUTHORITY|TRANSIT AUTHORITY|PUBLIC SCHOOLS)|DEP(ARTMEN)?T\.? OF|POLICE (STATION|DEP(ARTMEN)?T|DISTRICT|HEADQUARTERS)|FIRE (STATION|DEP(ARTMEN)?T|ENGINE|HOUSE)|ENGINE CO(MPANY)?\b|TRUCK CO(MPANY)?\b|PUBLIC LIBRARY|BRANCH LIBRARY|CHICAGO PUB[A-Z]*|ALDERM[AE]N|WARD OFFICE|STREETS (AND|&) SAN|SANITATION|WATER MANAGEMENT|PUBLIC HEALTH|MENTAL HEALTH CENTER|SENIOR CENTER|COMMUNITY SERVICE CENTER|FAMILY (AND|&) SUPPORT|BUREAU OF|CITY HALL|CHICAGO (CITY|MUNICIPAL))\b/i';
function verify_confirmed_elsewhere(array $names) {
  $out = [];
  $since = date('Y-m-d', strtotime('-24 months')); $today = date('Y-m-d');
  $ids = fn($g) => array_values(array_unique(array_merge(array_map('strval', (array) ($g['match'] ?? [])), array_map('strval', array_keys((array) ($g['names'] ?? []))))));
  $iso = function ($d) { $d = (string) $d; if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m)) return $m[0]; if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $d, $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]); return preg_match('/^\d{4}$/', $d) ? "$d-12-31" : ''; };
  $put = function ($id, $why, $date = '') use (&$out) { if (!isset($out[$id]) || $date > $out[$id][1]) $out[$id] = [$why, $date]; };
  // a public record's name, with its date, for each listing it is joined to whose name is like it
  $named = function ($g, $name, $date, $src, $strict = false) use ($names, $ids, $since, $put) {
    if ($date === '' || $date < $since || trim((string) $name) === '') return;
    foreach ($ids($g) as $id) if (isset($names[$id]) && same_business($name, [$names[$id]], $strict)) $put($id, $src, $date);
  };
  // City services
  $cs = read_json('citysvc.json', []);
  $kw = ['fire' => '/FIRE|ENGINE|TRUCK/i', 'police' => '/POLICE|DISTRICT/i', 'school' => '/SCHOOL|ACADEMY|ELEM|HIGH|PREP|CPS/i', 'library' => '/LIBRARY|BRANCH/i',
    'park' => '/PARK|FIELD ?HOUSE|POOL|GYM|NATATORIUM/i', 'senior' => '/SENIOR|ELDER|AGING/i', 'csc' => '/COMMUNITY SERVICE|FAMILY (AND|&) SUPPORT|DFSS/i',
    'workforce' => '/WORKFORCE|EMPLOYMENT|JOB/i', 'clinic' => '/CLINIC|HEALTH|WIC\b|CDPH/i', 'ward' => '/WARD|ALDERM|ALDERPERSON|ALDERWOMAN/i'];
  foreach ($cs['sites'] ?? [] as $g) {
    if (!isset($kw[$g['kind']])) continue;   // (warming and cooling centers are notes, not confirmation)
    $est = array_values(array_filter($ids($g), fn($id) => isset($names[$id])));
    $hit = array_values(array_filter($est, fn($id) => preg_match(VERIFY_CITY_NAME, $names[$id]) || preg_match($kw[$g['kind']], $names[$id]) || same_business($g['name'], [$names[$id]], false)));
    if (!$hit && count($est) === 1) $hit = $est;
    foreach ($hit as $id) $put($id, 'City services: ' . $g['name'], $today);
  }
  // City offices on land the City owns now
  foreach (read_json('cityland.json', [])['sites'] ?? [] as $g) {
    if (!array_filter($g['p'] ?? [], fn($p) => in_array($p[1] ?? '', ['Owned by City', 'Leased'], true))) continue;
    foreach ($ids($g) as $id) if (isset($names[$id]) && preg_match(VERIFY_CITY_NAME, $names[$id])) $put($id, 'City office on City-owned land', $today);
  }
  // public records naming the business
  foreach (read_json('osha.json', [])['sites'] ?? [] as $g) foreach ($g['insp'] ?? [] as $i) if (empty($i['pw'])) $named($g, $i['e'] ?? '', $iso($i['d'] ?? ''), 'OSHA inspection');
  foreach (read_json('whd.json', [])['sites'] ?? [] as $g) foreach ($g['cases'] ?? [] as $c) if (empty($c['pw'])) { $named($g, $c['e'] ?? '', $iso($c['d'] ?? ''), 'Wage and Hour case'); $named($g, $c['legal'] ?? '', $iso($c['d'] ?? ''), 'Wage and Hour case'); }
  $nl = read_json('nlrb.json', []);
  foreach ($nl['establishments'] ?? [] as $g) foreach ((array) ($g['cases'] ?? []) as $c) { $p = $nl['petitions'][$c] ?? null; if ($p) $named($g, $p['employer'] ?? '', $iso($p['filed'] ?? ''), 'NLRB petition'); }
  foreach (read_json('echo.json', [])['sites'] ?? [] as $g) { $d = (array) ($g['d'] ?? []); $named($g, $g['name'] ?? '', max(array_map($iso, [$d['lastInsp'] ?? '', $d['lastInf'] ?? '', $d['lastForm'] ?? '', $d['lastPen'] ?? ''])), 'EPA facility compliance (ECHO)'); }
  foreach (read_json('fmcsa.json', [])['sites'] ?? [] as $g) { $d = (array) ($g['d'] ?? []); foreach (array_filter([$g['name'] ?? '', $g['dba'] ?? '']) as $nm) $named($g, $nm, $d['mcs'] ?? '', 'FMCSA motor carrier registration'); }   // (the date its registration, form MCS-150, was last updated)
  foreach (read_json('tri.json', [])['sites'] ?? [] as $g) { $ys = array_keys((array) ($g['y'] ?? [])); if ($ys) $named($g, $g['name'] ?? '', max($ys) . '-12-31', 'EPA Toxics Release Inventory'); }
  foreach (read_json('cert.json', [])['sites'] ?? [] as $g) foreach ($g['firms'] ?? [] as $f) { $d = empty($f[6]) || $f[6] >= $today ? $today : $iso($f[6]); $named($g, ($f[1] ?? '') ?: ($f[0] ?? ''), $d, 'Certified firm'); }
  foreach (read_json('lobby.json', [])['sites'] ?? [] as $g) $named($g, $g['employer'] ?? '', $iso($g['latest'] ?? ''), 'City lobbying');
  foreach (read_json('slobby.json', [])['sites'] ?? [] as $g) foreach ($g['ents'] ?? [] as $e) { $ys = (array) ($e[4] ?? []); if ($ys) $named($g, $e[1] ?? '', max($ys) . '-12-31', 'State lobbying'); }
  foreach (['pol.json' => 'Illinois political contributions', 'fedc.json' => 'Federal campaign contributions'] as $f => $src) foreach (read_json($f, [])['sites'] ?? [] as $g) $named($g, $g['donor'] ?? '', $iso($g['latest'] ?? ''), $src);
  foreach (read_json('taxex.json', [])['sites'] ?? [] as $g) foreach ($g['p'] ?? [] as $p) { $ys = (array) ($p[3] ?? []); if ($ys) $named($g, $p[1] ?? '', max($ys) . '-12-31', 'Tax-exempt property', true); }   // (the parcel's owner is often a landlord: its name must match closely)
  return $out;
}
