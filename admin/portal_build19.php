<?php
/* Workplace Record - IRS tax-exempt organizations (source "irs"): the IRS's Exempt Organizations Business Master File for
 * Illinois (irs.gov/pub/irs-soi/eo_il.csv, refreshed monthly): every organization the IRS recognizes as tax-exempt, with its
 * EIN, name and address, its 501(c) subsection (a charity, a labor union, a business league, an employees' benefit fund...),
 * its foundation code (a church, a school, a hospital...), its activity (NTEE) code, and its assets, income and revenue
 * from its latest return. Chicago's organizations are used three ways:
 *   - an organization whose name is the name of a place at its address joins that place;
 *   - a worker-related organization (a labor union, an employees' benefit fund, a workforce or employment program, a worker
 *     center or civil, immigrant or legal rights group, a business league or chamber of commerce) at an address in the map
 *     area with no such place becomes a place of its own;
 *   - the owner of a tax-exempt parcel (data/taxex.json) is matched to the organization of its name (at the parcel's address,
 *     or anywhere in Chicago when only one organization has that name), which gives the IRS's own kind of the owner.
 *   data/irs.json: {source, updated, count, orgs: {EIN: [name, street, subsection, classification, ruling (YYYYMM),
 *     foundation, NTEE, assets, income, revenue, tax period (YYYYMM), deductibility, affiliation, group, worker kind, parcel
 *     kind]}, sites: [{key EO-n, k, match: [ids] | lat, lon, address, ca, caName, hood, name, naics, eins: [EIN]}],
 *     parcels: {PIN: [EIN, how]}}
 * The "in care of" name (often a person) is not kept. */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

define('IRS_EO_URL', getenv('GL_IRS_URL') ?: 'https://www.irs.gov/pub/irs-soi/eo_il.csv');
const IRS_W_NAICS = [
  'union' => ['813930', 'Labor Unions and Similar Labor Organizations', 'Other Services (except Public Administration)'],
  'benefit' => ['525120', 'Health and Welfare Funds', 'Finance and Insurance'],
  'workforce' => ['624310', 'Vocational Rehabilitation Services', 'Health Care and Social Assistance'],
  'rights' => ['813311', 'Human Rights Organizations', 'Other Services (except Public Administration)'],
  'bizassoc' => ['813910', 'Business Associations', 'Other Services (except Public Administration)']];
// abbreviations in the Assessor's owner names (and the IRS's), written out before names are compared
const IRS_ABBR = ['CHGO' => 'CHICAGO', 'UNIV' => 'UNIVERSITY', 'BAPT' => 'BAPTIST', 'CH' => 'CHURCH', 'CHR' => 'CHURCH', 'HOSP' => 'HOSPITAL', 'ASSN' => 'ASSOCIATION', 'ASSOC' => 'ASSOCIATION',
  'FND' => 'FOUNDATION', 'FDN' => 'FOUNDATION', 'FOUND' => 'FOUNDATION', 'MB' => 'MISSIONARY BAPTIST', 'COGIC' => 'CHURCH OF GOD IN CHRIST', 'CONG' => 'CONGREGATION', 'LUTH' => 'LUTHERAN',
  'METH' => 'METHODIST', 'PRESB' => 'PRESBYTERIAN', 'EV' => 'EVANGELICAL', 'SCH' => 'SCHOOL', 'COMM' => 'COMMUNITY', 'CTR' => 'CENTER', 'CNTR' => 'CENTER', 'CNR' => 'CENTER', 'CENT' => 'CENTER', 'CT' => 'CENTER',
  'SVC' => 'SERVICES', 'SVCS' => 'SERVICES', 'SV' => 'SERVICES', 'SERV' => 'SERVICES', 'HSG' => 'HOUSING', 'HSING' => 'HOUSING', 'IL' => 'ILLINOIS', 'ILL' => 'ILLINOIS',
  'NATL' => 'NATIONAL', 'INTL' => 'INTERNATIONAL', 'DEV' => 'DEVELOPMENT', 'ORTH' => 'ORTHODOX', 'TAB' => 'TABERNACLE', 'ASSM' => 'ASSEMBLY', 'APOST' => 'APOSTOLIC',
  'PENT' => 'PENTECOSTAL', 'MIN' => 'MINISTRIES', 'MINS' => 'MINISTRIES', 'CATH' => 'CATHOLIC', 'ARCHDIOC' => 'ARCHDIOCESE', 'MEM' => 'MEMORIAL', 'MED' => 'MEDICAL', 'HLTH' => 'HEALTH',
  'ST' => 'SAINT', 'STS' => 'SAINTS', 'MT' => 'MOUNT', 'AMER' => 'AMERICAN', 'SOC' => 'SOCIETY', 'INST' => 'INSTITUTE', 'ACAD' => 'ACADEMY', 'COLL' => 'COLLEGE', 'EDUC' => 'EDUCATION',
  'JEH' => 'JEHOVAHS', 'WT' => 'WITNESSES', 'GRTR' => 'GREATER', 'SR' => 'SENIOR', 'CORP' => '', 'INC' => '', 'NFP' => '', 'THE' => '', 'OF' => '', 'AND' => '', 'LLC' => '', 'CO' => ''];
function portal_irs_toks($s) {
  $s = strtoupper(str_replace(['&', '.', "'", '-', '/', ','], [' AND ', ' ', '', ' ', ' ', ' '], (string) $s));
  $out = [];
  foreach (preg_split('/[^A-Z0-9]+/', $s) as $w) { if ($w === '') continue; $x = IRS_ABBR[$w] ?? $w; foreach (explode(' ', $x) as $y) if ($y !== '') $out[] = $y; }
  return $out;
}
/* whether an Assessor's owner name is an IRS organization's name: the same words (abbreviations written out), or, for a name
   the Assessor cut short (22 letters or more), every word the same but the last, which begins the IRS's word there */
function portal_irs_same($owner, $irs) {
  $a = portal_irs_toks($owner); $b = portal_irs_toks($irs); $n = count($a);
  if (!$n || !$b) return false;
  if ($a === $b) return true;
  if (strlen(trim((string) $owner)) < 20 || $n < 2 || count($b) < $n) return false;
  for ($i = 0; $i < $n - 1; $i++) if ($a[$i] !== $b[$i]) return false;
  return str_starts_with($b[$n - 1], $a[$n - 1]);
}
// the worker-related kind of an organization ('' for the rest)
function portal_irs_w($sub, $cls, $ntee, $name) {
  $n = strtoupper((string) $ntee); $sub = str_pad(trim((string) $sub), 2, '0', STR_PAD_LEFT);
  if (($sub === '05' && substr((string) $cls, 0, 1) === '1') || str_starts_with($n, 'J40')) return 'union';
  if (in_array($sub, ['09', '17', '18'], true) || preg_match('/\b(HEALTH (AND|&) WELFARE|WELFARE FUND|PENSION FUND|ANNUITY FUND|APPRENTICESHIP|TRAINING FUND|TRUST FUND)\b/i', (string) $name) && in_array($sub, ['03', '05', '09'], true)) return 'benefit';
  if (preg_match('/^J[0-9]/', $n)) return 'workforce';
  if (preg_match('/^(R|I8[0-3]|P84)/', $n) || (in_array($sub, ['03', '04'], true) && preg_match('/\b(WORKERS?|JORNALEROS?|TRABAJADORES|LABOR|LABOUR|ARISE|WORKPLACE)\b/i', (string) $name))) return 'rights';
  if ($sub === '06') return 'bizassoc';
  return '';
}
// the kind of a parcel's owner, from its IRS record
function portal_irs_pk($sub, $found, $ntee) {
  $n = strtoupper((string) $ntee); $f = str_pad(trim((string) $found), 2, '0', STR_PAD_LEFT);
  if (str_pad(trim((string) $sub), 2, '0', STR_PAD_LEFT) !== '03') return 'np';
  if ($f === '10' || str_starts_with($n, 'X')) return 'rel';
  if ($f === '11' || str_starts_with($n, 'B')) return 'edu';
  return 'char';
}

function portal_build_irs(&$log, $file = null) {
  // the file: the upload, or the IRS's download
  $tmp = null;
  if (!$file) {
    $tmp = portal_dir() . 'irs-eo_il.csv'; $fh = fopen($tmp, 'w');
    $ch = portal_st_curl(IRS_EO_URL); curl_setopt($ch, CURLOPT_RETURNTRANSFER, false); curl_setopt($ch, CURLOPT_FILE, $fh); curl_setopt($ch, CURLOPT_TIMEOUT, 600);
    portal_progress('Downloading the IRS file for Illinois');
    $ok = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); fclose($fh);
    if (!$ok || $code >= 400 || filesize($tmp) < 100000) { @unlink($tmp); throw new RuntimeException('The IRS\'s site did not send its file for Illinois (HTTP ' . $code . '). Download eo_il.csv yourself from the IRS\'s Exempt Organizations Business Master File page and upload it here.'); }
    $file = $tmp;
  }
  $fh = fopen($file, 'r'); $head = fgetcsv($fh);
  if (!$head) throw new RuntimeException('The file is empty.');
  $head = array_map(fn($h) => strtoupper(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))), $head);
  foreach (['EIN', 'NAME', 'STREET', 'CITY', 'STATE', 'SUBSECTION', 'NTEE_CD'] as $c) if (!in_array($c, $head, true)) throw new RuntimeException("This doesn't look like the IRS's Exempt Organizations Business Master File: it has no $c column.");
  $P = portal_places_at(); $n = 0; $O = []; $byAddr = []; $byKey = [];
  while (($r = fgetcsv($fh)) !== false) {
    $n++; if ($n % 20000 === 0) portal_progress(number_format($n) . ' organizations read');
    if (count($r) < count($head)) $r = array_pad($r, count($head), '');
    $x = array_combine($head, array_slice($r, 0, count($head)));
    if (strtoupper(trim($x['CITY'])) !== 'CHICAGO' || strtoupper(trim($x['STATE'])) !== 'IL') continue;
    $ein = preg_replace('/\D/', '', $x['EIN']); if ($ein === '') continue;
    $name = portal_ws($x['NAME'], 200); $street = strtoupper(portal_ws($x['STREET'], 120));
    $sub = str_pad(trim($x['SUBSECTION']), 2, '0', STR_PAD_LEFT); $ntee = strtoupper(trim($x['NTEE_CD'] ?? ''));
    $num = fn($k) => is_numeric($x[$k] ?? '') ? (int) $x[$k] : 0;
    $O[$ein] = [$name, $street, $sub, trim($x['CLASSIFICATION'] ?? ''), trim($x['RULING'] ?? ''), trim($x['FOUNDATION'] ?? ''), $ntee,
      $num('ASSET_AMT'), $num('INCOME_AMT'), $num('REVENUE_AMT'), trim($x['TAX_PERIOD'] ?? ''), trim($x['DEDUCTIBILITY'] ?? ''), trim($x['AFFILIATION'] ?? ''), trim($x['GROUP'] ?? ''),
      portal_irs_w($sub, $x['CLASSIFICATION'] ?? '', $ntee, $name), portal_irs_pk($sub, $x['FOUNDATION'] ?? '', $ntee)];
    $ak = addr_key($street); if ($ak !== '') $byAddr[$ak][] = $ein;
    $byKey[implode(' ', portal_irs_toks($name))][] = $ein;
  }
  fclose($fh); if ($tmp) @unlink($tmp);
  if (!$O) throw new RuntimeException(number_format($n) . ' organizations read, none in Chicago.');
  $log[] = number_format($n) . ' Illinois organizations read; ' . number_format(count($O)) . ' in Chicago.';

  // 1-2: places
  [$keyOf, $max] = portal_keys_from('irs.json', 'EO', 'k');
  $joined = []; $own = []; $kept = []; $geo = 0; $wNew = [];
  foreach ($O as $ein => $o) {
    $ak = addr_key($o[1]);
    if ($ak !== '' && !empty($P['at'][$ak])) {
      [$ids, $how] = portal_places_named($ak, [$o[0]]);
      if ($ids) { sort($ids); $k = implode(',', $ids); $joined[$k]['ids'] = $ids; $joined[$k]['eins'][] = (string) $ein; $kept[$ein] = 1; continue; }
    }
    if ($o[14] === '') continue;
    // a worker-related organization of its own: at the place's coordinates there, or placed by its address in the map area
    $ll = null; $ca = null;
    if ($ak !== '' && !empty($P['at'][$ak])) { foreach (array_keys($P['at'][$ak]) as $i) if (isset($P['ll'][$i])) { $ll = $P['ll'][$i]; break; } }
    if (!$ll) { $g = portal_geocode($o[1]); $geo++; if ($g) $ll = $g; }
    if (!$ll) continue;
    $ca = portal_ca($ll[0], $ll[1]); if (!$ca || !in_array($ca[0], WIDER_COMMUNITY_AREAS, true)) continue;
    $k = 'at:' . ($ak ?: $o[1]);
    $own[$k] ??= ['address' => $o[1], 'lat' => round($ll[0], 6), 'lon' => round($ll[1], 6), 'ca' => $ca[0], 'caName' => $ca[1], 'hood' => $ca[1], 'eins' => []];
    $own[$k]['eins'][] = (string) $ein; $kept[$ein] = 1; $wNew[$o[14]] = ($wNew[$o[14]] ?? 0) + 1;
  }
  $sites = [];
  foreach ($joined as $k => $g) { $key = $keyOf['ids:' . $k] ?? ($keyOf['ids:' . $k] = 'EO-' . (++$max)); $sites[] = ['key' => $key, 'k' => 'ids:' . $k, 'match' => $g['ids'], 'eins' => $g['eins']]; }
  foreach ($own as $k => $g) {
    // the place's name: the worker-related organization with the most revenue there
    usort($g['eins'], fn($a, $b) => ($O[$b][14] !== '') <=> ($O[$a][14] !== '') ?: $O[$b][9] <=> $O[$a][9]);
    $top = $O[$g['eins'][0]]; $nc = IRS_W_NAICS[$top[14]] ?? null;
    $key = $keyOf[$k] ?? ($keyOf[$k] = 'EO-' . (++$max));
    $sites[] = ['key' => $key, 'k' => $k, 'match' => [], 'own' => 1, 'name' => $top[0], 'naics' => $nc ? ['code' => $nc[0], 'title' => $nc[1], 'sector' => $nc[2]] : null] + $g;
  }

  // 3: tax-exempt parcels' owners
  $parcels = []; $how = ['addr' => 0, 'name' => 0]; $owners = 0;
  foreach (read_json('taxex.json', [])['sites'] ?? [] as $s) {
    $ak = addr_key($s['address'] ?? '');
    foreach ($s['p'] ?? [] as $p) {
      $kind = $p[6] ?? ''; if (in_array($kind, ['city', 'cityAg', 'county', 'state', 'federal', 'regional', 'gov', 'row', 'pending'], true) || !empty($p[4]) && $kind === '') continue;
      $owner = (string) ($p[1] ?? ''); if (trim($owner) === '') continue;
      $owners++; $hit = null;
      foreach ($byAddr[$ak] ?? [] as $ein) if (portal_irs_same($owner, $O[$ein][0]) || portal_cert_sim($owner, $O[$ein][0]) >= 0.8) { $hit = [(string) $ein, 'addr']; break; }
      if (!$hit) { $c = $byKey[implode(' ', portal_irs_toks($owner))] ?? []; if (count($c) === 1) $hit = [(string) $c[0], 'name']; }
      if ($hit) { $parcels[(string) $p[0]] = $hit; $how[$hit[1]]++; $kept[$hit[0]] = 1; }
    }
  }
  $orgs = []; foreach ($kept as $ein => $_) $orgs[$ein] = $O[$ein];
  usort($sites, fn($a, $b) => strnatcmp($a['key'], $b['key']));
  portal_stage_file('irs', 'irs.json', ['source' => 'IRS: Exempt Organizations Business Master File (Illinois)', 'updated' => date('n/j/Y'),
    'count' => ['illinois' => $n, 'chicago' => count($O)], 'orgs' => $orgs, 'sites' => $sites, 'parcels' => $parcels]);
  $W = ['union' => 'labor unions', 'benefit' => 'employee benefit funds', 'workforce' => 'workforce programs', 'rights' => 'worker centers and rights groups', 'bizassoc' => 'business leagues and chambers'];
  $wAll = []; foreach ($O as $o) if ($o[14] !== '') $wAll[$o[14]] = ($wAll[$o[14]] ?? 0) + 1;
  return ['lines' => [
    number_format($n) . ' Illinois organizations in the IRS file, ' . number_format(count($O)) . ' with a Chicago address; worker-related among them: ' . implode(', ', array_map(fn($k, $v) => number_format($v) . ' ' . ($W[$k] ?? $k), array_keys($wAll), $wAll)),
    number_format(array_sum(array_map(fn($g) => count($g['eins']), $joined))) . ' organizations joined to ' . number_format(count($joined)) . ' places on the map by name at their address',
    number_format(count($own)) . ' new places for worker-related organizations in the map area (' . ($wNew ? implode(', ', array_map(fn($k, $v) => number_format($v) . ' ' . ($W[$k] ?? $k), array_keys($wNew), $wNew)) : 'none') . ')',
    'Tax-exempt parcels: ' . number_format(count($parcels)) . ' of ' . number_format($owners) . ' nonprofit-owned parcels matched to the owner\'s IRS record (' . number_format($how['addr']) . ' at the parcel\'s address, ' . number_format($how['name']) . ' by a name only one Chicago organization has)' . ($owners ? '' : ' (update the tax-exempt parcels first to match their owners)')]];
}
