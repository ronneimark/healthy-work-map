/* Shared code for the Greater Lawndale business pages (map.html, list.html).
   Popup markup, buttons and directions follow the Counter the Cough map; markers carry a sector icon. */
(function () {
  // through admin/data.php, which leaves out peddlers for visitors who are not signed in
  /* The web host turns requests away when too many arrive at once (HTTP 503 or 508) or has a passing error (500, 502,
     504, or no answer at all). So the map's data files are asked for a few at a time, and one that fails is asked for
     again after a pause (up to 4 tries). A file that still fails is reported once on the page (see LOAD_FAILED). */
  const FETCH_AT_ONCE = 4, FETCH_TRIES = 4;
  let fetchActive = 0; const fetchQueue = [];
  const fetchSlot = () => new Promise((ok) => { if (fetchActive < FETCH_AT_ONCE) { fetchActive++; ok(); } else fetchQueue.push(ok); });
  const fetchDone = () => { const next = fetchQueue.shift(); if (next) next(); else fetchActive--; };
  const retryable = (st) => st === 429 || st >= 500;
  async function fetchRetry(url, opts) {
    await fetchSlot();
    try {
      for (let i = 1; ; i++) {
        let r = null;
        try { r = await fetch(url, opts); } catch (e) { if (i >= FETCH_TRIES) throw e; }
        if (r && (!retryable(r.status) || i >= FETCH_TRIES)) return r;
        await new Promise((ok) => setTimeout(ok, [0, 800, 2000, 4500][i] || 4500));
      }
    } finally { fetchDone(); }
  }
  const LOAD_FAILED = [];   // [label] of data files that could not be loaded, after the tries
  const DATA_URL = 'admin/data.php?f=businesses&c=3';   // c=3: sent as columns, made smaller (see fromColumns), without the license details
  // The license details (dates, application, license and record IDs, precinct and the like) are left out of the first
  // download and fetched when a popup, the directory's details, the printable view or the editor needs them: data.php
  // splits them into DETAIL_SHARDS small files by establishment ID (detailShard), so one popup fetches one small file.
  const DETAIL_SHARDS = 128;
  const detailShard = (id) => { let h = 0; for (let i = 0; i < id.length; i++) h = (h * 31 + id.charCodeAt(i)) % 1000003; return h % DETAIL_SHARDS; };
  // Date the license data was downloaded from the City data portal; read from data/meta.json,
  // which the admin update page rewrites on every publish
  let DATA_DOWNLOADED = '10/27/2026';
  let DATA_VERSION = '';
  let NAICS_VERSION = '';   // '2022' once the data has been converted (data/meta.json)
  // Contact details reviewed on the admin Contacts page, keyed by City account-site ID (data/contacts.json)
  let CONTACTS = {};
  // Corrections made by administrators to the City's data (data/overrides.json), keyed by City account-site ID
  let OVERRIDES = {};
  // Data Axle import (data/axle.json): details and NAICS codes for businesses on the map, plus employers that have
  // no City license. Order of precedence for the type of business: administrators' corrections, then Data Axle, then
  // the map's own code (NIOCCS), then the license lookup. The weekly license update never touches this file.
  let AXLE = null;
  // Businesses an administrator has marked as no longer in existence (data/inactive.json), keyed by account-site ID.
  // The map leaves them off; the directory lists them only when asked to show inactive listings.
  let INACTIVE = {};
  const AXLE_CONTACTS = {};   // business id -> [[field, value], ...] from Data Axle
  // Mergent Intellect / Dun & Bradstreet (data/mergent.json): a "Mergent data" section for businesses on the map, and any
  // establishments approved from the Mergent review list (shown as source "Other")
  let MERGENT = null;
  // What the team verified from public sources (admin/verify.php). Visitors see these instead of the Data Axle and
  // Mergent data, which is licensed for internal use and only sent to signed-in people with access.
  let PTA = null, COUNTY = null, VERIFIED = null, LICENSED = false, NLRB = null, CONTRACTS = null, ENV = null, ENV_RECORDS = null, OWNERS = null, SBIF = null, TIF = null, FOOD = null, NOF = null, TIFWORKS = null, OSHA = null, ITA = null, BLDG = null, LOBBY = null, POL = null, SLOB = null, FEDC = null, ASB = null, CERT = null, TAXEX = null, CITYLAND = null, CITYSVC = null, PAY = null, PARCELS = null, DELINQ = null, PERMITS = null, ECHO = null, FMCSA = null, PPP = null, USASP = null, STG = null, STC = null, DTLA = null, IDB = null, IPEA = null, NHV = null, DCA = null, EDG = null, IHR = null, IWC = null, IRS = null, WCF = null, TRI = null, WARN = null, SR311 = null, SIR = null, LM20 = null, VISA = null, IDFPR = null, WHD = null, CDG = null;
  const MERGENT_CONTACTS = {};
  // Fields an administrator can correct, in editor order. Business type comes first: it is what most often needs fixing.
  const OVERRIDE_GROUPS = [
    ['Type of business (NAICS)', true, [['NAICS 2-DIGIT', 'Sector (2-digit NAICS)'], ['NAICS TITLE', 'NAICS title'], ['NAICS CODE', 'NAICS code'], ['PRIMARY BUSINESS ACTIVITY', 'Business activity'], ['REVIEW NOTE', 'Classification note']]],
    ['Name and location', false, [['DOING BUSINESS AS NAME', 'Business name'], ['LEGAL NAME', 'Legal name'], ['other_names', 'Also known as (separate with ;)'],
      ['ADDRESS', 'Street address'], ['ZIP CODE', 'ZIP code'], ['NEIGHBORHOOD', 'Neighborhood'], ['LATITUDE', 'Latitude'], ['LONGITUDE', 'Longitude'],
      ['COMMUNITY AREA', 'Community area number'], ['COMMUNITY AREA NAME', 'Community area'], ['WARD', 'Ward'], ['PRECINCT', 'Precinct'],
      ['POLICE DISTRICT', 'Police district'], ['SSA', 'Special Service Area']]],
    ['Employees', false, [['EMPLOYEES', 'Total number of employees']]],
    ['Licenses', false, [['PRIMARY LICENSE CODE', 'Primary license code'], ['PRIMARY LICENSE DESCRIPTION', 'Primary license'],
      ['multiple_licenses', 'All license codes (separate with ;)'], ['multiple_license_descriptions', 'All licenses (separate with ;)'],
      ['LICENSE NUMBER', 'License number'], ['APPLICATION TYPE', 'Application type'], ['LICENSE TERM START DATE', 'License term start'],
      ['LICENSE TERM EXPIRATION DATE', 'License term end'], ['DATE ISSUED', 'Date issued'], ['LICENSE STATUS', 'License status']]],
  ];
  const OVERRIDE_FIELDS = OVERRIDE_GROUPS.flatMap((g) => g[2]);
  // what the map team edits: the business information (not the license fields, which are the City's records)
  const EDIT_GROUPS = OVERRIDE_GROUPS.filter((g) => g[0] !== 'Licenses');
  // records the map adds from public sources (NLRB, contracts, grants, inspections, tax incentives ...): their own data is the source's
  const PUBLIC_SRC = /^(NL|CC|EV|SB|TF|FI|NF|TW|OS|WH|CD|PT|IT|BV|LB|PC|SL|FC|AS|CF|EX|PR|BP|EP|PP|UA|TR|WN|SV|SI|LR|VF|PL)-/;
  const DERIVED = ['NAICS 2-DIGIT', 'NAICS SECTOR', 'NAICS SOURCE'];
  function overrideKey(r) {
    const ids = String(r.all_site_ids || '').split(/\s*;\s*/).filter(Boolean);
    if (!ids.length) ids.push(`${r['ACCOUNT NUMBER']}-${r['SITE NUMBER']}`);
    return ids.find((id) => OVERRIDES[id]) || `${r['ACCOUNT NUMBER']}-${r['SITE NUMBER']}`;
  }
  // one record after its corrections changed: back to the source data, then the corrections as they are now
  // before a reload after an edit: the map keeps its place, zoom and filters (map.html's glKeepView)
  const keepView = () => { try { if (window.glKeepView) window.glKeepView(); } catch (e) { /* the page reloads as usual */ } };
  function reapplyOverride(r) {
    delete r._mgHay;
    if (r._orig) { Object.assign(r, r._orig); delete r._orig; delete r._edited; }
    applyOverrides([r]);
  }
  function applyOverrides(rows) {
    rows.forEach((r) => {
      const o = OVERRIDES[overrideKey(r)]; if (!o || !o.fields) return;
      r._orig = {};
      [...OVERRIDE_FIELDS.map((f) => f[0]), ...DERIVED].forEach((f) => { if (f in o.fields) r._orig[f] = r[f]; });
      Object.assign(r, o.fields);
      r._edited = o.edited || '';
    });
    return rows;
  }
  const UNCLASSIFIED = 'Unclassified';

  // ---- Sector styles: color + a white icon for the sector's broad kind of work, so sectors can be told apart
  //      without color. "pattern" names the icon in SECTOR_ICONS (kept as the key name for map.html).
  const SECTOR_STYLE = {
    'Retail Trade':                                       { color: '#1f5fa8', pattern: 'bag' },
    'Other Services (except Public Administration)':      { color: '#8c564b', pattern: 'wrench' },
    'Accommodation and Food Services':                    { color: '#c62828', pattern: 'fork' },
    'Manufacturing':                                      { color: '#4d4d4d', pattern: 'factory' },
    'Administrative and Support and Waste Management and Remediation Services': { color: '#7a7a00', pattern: 'clipboard' },
    'Construction':                                       { color: '#d35400', pattern: 'hardhat' },
    'Wholesale Trade':                                    { color: '#0b6e8c', pattern: 'boxes' },
    'Professional, Scientific, and Technical Services':   { color: '#6a3d9a', pattern: 'briefcase' },
    'Health Care and Social Assistance':                  { color: '#c2185b', pattern: 'medical' },
    'Transportation and Warehousing':                     { color: '#228833', pattern: 'truck' },
    'Finance and Insurance':                              { color: '#1B3A6B', pattern: 'dollar' },
    'Real Estate and Rental and Leasing':                 { color: '#a0306e', pattern: 'house' },
    'Educational Services':                               { color: '#5c6b00', pattern: 'gradcap' },
    'Information':                                        { color: '#843c39', pattern: 'broadcast' },
    'Arts, Entertainment, and Recreation':                { color: '#b8860b', pattern: 'palette' },
    'Public Administration':                              { color: '#3d5a80', pattern: 'government' },
    'Agriculture, Forestry, Fishing and Hunting':         { color: '#2e7d32', pattern: 'sprout' },
    'Mining, Quarrying, and Oil and Gas Extraction':      { color: '#6d4c41', pattern: 'pickaxe' },
    'Utilities':                                          { color: '#00838f', pattern: 'bolt' },
    'Management of Companies and Enterprises':            { color: '#455a64', pattern: 'orgchart' },
  };
  // 24 x 24 stroke icons (white on the sector color); circles are written as two arcs so each icon is one path
  const arc = (x, y, r) => `M${x - r} ${y}a${r} ${r} 0 1 0 ${2 * r} 0a${r} ${r} 0 1 0 ${-2 * r} 0`;
  const SECTOR_ICONS = {
    sprout: 'M12 21v-9M12 12c0-4 2.6-6.5 7-6.5 0 4.3-2.6 6.5-7 6.5zM12 14.5c0-3.4-2.2-5.5-6-5.5 0 3.6 2.2 5.5 6 5.5z',
    pickaxe: 'M4.5 19.5l9.5-9.5M5 8.5c4-3.6 10-4 14.5-.5M14.5 5.8l3.7 3.7',
    bolt: 'M13.5 2.5L5 13.5h6l-1 8 8.5-11h-6z',
    hardhat: 'M5 16a7 7 0 0 1 14 0M3 16h18v2.5H3zM12 9v3.5M9.5 9.6v3M14.5 9.6v3',
    factory: 'M3 20.5V10l5 3.2V10l5 3.2V10l5 3.2V4h3v16.5zM3 20.5h18',
    boxes: 'M3.5 13h7.5v7.5H3.5zM13 13h7.5v7.5H13zM8.2 4.5h7.5V12H8.2z',
    bag: 'M5.5 8h13l-1.2 12.5H6.7zM9 10.5V7a3 3 0 0 1 6 0v3.5',
    truck: 'M2.5 6.5h11.5v9.5H2.5zM14 10h4l3.5 3.5V16H14' + arc(7, 17.5, 1.8) + arc(17, 17.5, 1.8),
    broadcast: 'M12 19.5h.01M8.5 15.8a5 5 0 0 1 7 0M5.3 12.6a9.5 9.5 0 0 1 13.4 0M2.2 9.3a14 14 0 0 1 19.6 0',
    dollar: 'M12 2.5v19M16.5 6.8c-1-1.3-2.6-2-4.5-2-2.5 0-4.5 1.3-4.5 3.4s2 2.9 4.5 3.5 4.5 1.5 4.5 3.6-2 3.4-4.5 3.4c-2 0-3.7-.8-4.7-2.2',
    house: 'M3.5 11.5L12 4l8.5 7.5M6 9.8V20h12V9.8M10 20v-5.5h4V20',
    briefcase: 'M3.5 7.5h17v12h-17zM9 7.5V5h6v2.5M3.5 12.5h17M12 11.5v2',
    orgchart: 'M9.5 3h5v4.5h-5zM2.5 16.5h5V21h-5zM9.5 16.5h5V21h-5zM16.5 16.5h5V21h-5zM12 7.5v4.5M5 16.5V12h14v4.5M12 12v4.5',
    clipboard: 'M8.5 3.5h7v3h-7zM8.5 5H5.5v16h13V5h-3M9 13.5l2.2 2.2 4.3-4.3',
    gradcap: 'M1.5 9L12 4l10.5 5L12 14zM6 11.2v4.8c3.2 2.3 8.8 2.3 12 0v-4.8M22.5 9v5',
    medical: 'M9 3.5h6V9h5.5v6H15v5.5H9V15H3.5V9H9z',
    palette: 'M12 3a9 9 0 0 0 0 18c1.4 0 2-.9 2-1.9 0-1.3-1-1.7-1-2.7 0-1 .9-1.6 2-1.6h2.2A3.8 3.8 0 0 0 21 11c0-4.4-4-8-9-8z' + arc(7.5, 11, 1.1) + arc(10, 7.2, 1.1) + arc(14.6, 7.2, 1.1),
    fork: 'M7 3v18M4.5 3v5.5a2.5 2.5 0 0 0 5 0V3M17.5 21V3c-2.4 1.8-3 5.5-3 9h3',
    wrench: 'M14.7 6.3a4.2 4.2 0 0 0-5.5 5.5L3 18l3 3 6.2-6.2a4.2 4.2 0 0 0 5.5-5.5l-2.6 2.6-2.5-.6-.6-2.5z',
    government: 'M2.5 9.5L12 4l9.5 5.5zM5.5 9.5v8M9.8 9.5v8M14.2 9.5v8M18.5 9.5v8M2.5 20.5h19',
    question: 'M9.2 9a2.9 2.9 0 1 1 4 2.7c-.9.4-1.2 1.1-1.2 1.9v.6M12 17.8h.01',
  };
  SECTOR_STYLE[UNCLASSIFIED] = { color: '#3D3D3D', pattern: 'question' };
  // 2-digit NAICS code(s) for each sector; ranges follow the NAICS manual (e.g. Manufacturing 31-33)
  const SECTOR_CODE = {
    'Construction': '23', 'Manufacturing': '31-33', 'Wholesale Trade': '42', 'Retail Trade': '44-45',
    'Transportation and Warehousing': '48-49', 'Information': '51', 'Finance and Insurance': '52',
    'Real Estate and Rental and Leasing': '53', 'Professional, Scientific, and Technical Services': '54',
    'Administrative and Support and Waste Management and Remediation Services': '56', 'Educational Services': '61',
    'Health Care and Social Assistance': '62', 'Arts, Entertainment, and Recreation': '71',
    'Accommodation and Food Services': '72', 'Other Services (except Public Administration)': '81', 'Public Administration': '92',
    'Agriculture, Forestry, Fishing and Hunting': '11', 'Mining, Quarrying, and Oil and Gas Extraction': '21', 'Utilities': '22',
    'Management of Companies and Enterprises': '55',
  };
  // Sectors in numerical order by 2-digit code; Unclassified last
  const SECTOR_ORDER = Object.keys(SECTOR_STYLE).sort((a, b) =>
    (parseInt(SECTOR_CODE[a]) || 999) - (parseInt(SECTOR_CODE[b]) || 999));
  const sectorCode = (s) => SECTOR_CODE[s] || '';
  const sectorLabel = (s) => (SECTOR_CODE[s] ? SECTOR_CODE[s].replace('-', '\u2013') + ' ' : '') + s;

  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const sectorOf = (r) => r['NAICS SECTOR'] || UNCLASSIFIED;
  // ---- Where each business's record comes from. Markers are colored by source (the icon still shows the sector),
  //      or by sector when a visitor switches "Marker color" to Sector; the choice is remembered per browser.
  const SOURCE_STYLE = {
    license: { label: 'City license', short: 'City license', color: '#0b5394' },
    both:    { label: 'City license and Data Axle', short: 'City license + Data Axle', color: '#1b7a5a' },
    axle:    { label: 'Data Axle only', short: 'Data Axle', color: '#b85000' },
    other:   { label: 'Mergent only', short: 'Mergent only', color: '#7b3f8c' },
    verified: { label: 'Verified by the project team', short: 'Verified', color: '#0e7490' },
    nlrb:    { label: 'NLRB petition record', short: 'NLRB', color: '#a1452c' },
    contract: { label: 'City of Chicago contract record', short: 'City contract', color: '#5b6b2f' },
    env:     { label: 'City environmental record', short: 'Environmental', color: '#1f7a6d' },
    sbif:    { label: 'Small Business Improvement Fund record', short: 'SBIF', color: '#8a5a00' },
    tif:     { label: 'TIF-funded project record', short: 'TIF project', color: '#5b3f8c' },
    nof:     { label: 'Neighborhood Opportunity Fund record', short: 'NOF grant', color: '#b3541e' },
    tifworks: { label: 'TIF Works record', short: 'TIF Works', color: '#2a6f97' },
    food:    { label: 'City food inspection record', short: 'Food inspection', color: '#2f6f2f' },
    osha:    { label: 'OSHA inspection record', short: 'OSHA', color: '#9b2335' },
    whd:     { label: 'Wage and Hour case record', short: 'Wage and Hour', color: '#4a4a8a' },
    cdg:     { label: 'Community Development Grant record', short: 'Community Development Grant', color: '#2f7d4a' },
    pta:     { label: 'Property tax incentive record', short: 'Property tax incentive', color: '#7a4b12' },
    ita:     { label: 'OSHA injury report', short: 'OSHA injury report', color: '#7b2d6b' },
    bldg:    { label: 'Building violation record', short: 'Building violations', color: '#8a4b16' },
    lobby:   { label: 'Lobbying record', short: 'City lobbying', color: '#4a3b7a' },
    pol:     { label: 'Political contributions record', short: 'Political contributions', color: '#5b3a8c' },
    slobby:  { label: 'State lobbying record', short: 'State lobbying', color: '#6a4c93' },
    permits: { label: 'Building permit record', short: 'Building permits', color: '#8a6d1c' },
    sr311: { label: '311 complaint record', short: '311 complaints', color: '#7a4f9a' },
    taxex:   { label: 'Tax-exempt property record', short: 'Tax-exempt property', color: '#6b5a8e' },
    cert:    { label: 'Certified firm record', short: 'Certified firms', color: '#2f6f5e' },
    citysvc: { label: 'City service (fire, police, school, library, park)', short: 'City services', color: '#3d5a80' },
    asb:     { label: 'Asbestos and demolition record', short: 'Asbestos & demolition', color: '#7a5c3b' },
    fedc:    { label: 'Federal campaign contributions record', short: 'Federal contributions', color: '#3d2c6e' },
  };
  const SOURCE_ORDER = ['license', 'both', 'axle', 'other', 'verified', 'nlrb', 'contract', 'env', 'sbif', 'tif', 'food', 'nof', 'tifworks', 'osha', 'ita', 'bldg', 'lobby', 'pol', 'slobby', 'fedc', 'asb', 'cert', 'citysvc', 'taxex', 'permits', 'sr311', 'whd', 'cdg', 'pta'];
  // _source: 'axle' for a Data Axle employer with no license; any other value (e.g. 'mergent', 'dnb') counts as Other
  const sourceOf = (r) => (r._source === 'verified' || r._source === 'nlrb' || r._source === 'contract' || r._source === 'env' || r._source === 'sbif' || r._source === 'tif' || r._source === 'food' || r._source === 'nof' || r._source === 'tifworks' || r._source === 'osha' || r._source === 'ita' || r._source === 'bldg' || r._source === 'lobby' || r._source === 'pol' || r._source === 'slobby' || r._source === 'fedc' || r._source === 'asb' || r._source === 'cert' || r._source === 'citysvc' || r._source === 'taxex' || r._source === 'permits' || r._source === 'sr311' || r._source === 'whd' || r._source === 'cdg' || r._source === 'pta' ? r._source : r._source === 'axle' ? 'axle' : r._source ? 'other' : r._axle ? 'both' : 'license');
  /* Every source a place is found in, by name, for the directory's Source column: its City license, its State licenses,
     then each data source with records joined to it (Data Axle and Mergent for signed-in team members only).
     sourceSummary: "City license" or "State license" when it has one, otherwise the one source, or "3 sources". */
  const SOURCE_FIELDS = [['_verified', 'Verified by the project team'], ['_nlrb', 'NLRB petitions'], ['_whd', 'Wage and Hour cases'], ['_ihrc', 'Human Rights Commission decisions'], ['_iwcc', 'Workers\' compensation decisions'], ['_irs', 'IRS tax-exempt organization records'], ['_warn', 'Layoff and closing notices'],
    ['_visa', 'Foreign worker visas'], ['_lm20', 'Union-avoidance consultants'], ['_nh', 'Nursing home violations'], ['_mc', 'Motor carrier registration (FMCSA)'], ['_dtlaReg', 'Registered temp agencies'], ['_debar', 'Debarred contractors'], ['_pea', 'Revoked employment agency licenses'], ['_osha', 'OSHA inspections'], ['_ita', 'OSHA injury reports'], ['_sir', 'OSHA severe injury reports'],
    ['_env', 'City environmental records'], ['_food', 'Food inspections'], ['_bldg', 'Building violations'], ['_permits', 'Building permits'], ['_asb', 'Asbestos and demolition notices'],
    ['_sr311', '311 complaints'], ['_echo', 'EPA facility compliance'], ['_tri', 'Toxic releases'], ['_sbif', 'Small Business Improvement Fund'], ['_tif', 'TIF-funded projects'],
    ['_tw', 'TIF Works training grants'], ['_nof', 'Neighborhood Opportunity Fund'], ['_cdg', 'Community Development Grants'], ['_ppp', 'Paycheck Protection loans'],
    ['_contracts', 'City contracts'], ['_pay', 'Payments to City contract vendors'], ['_county', 'Cook County contracts and bids'], ['_usasp', 'Federal contracts and grants'], ['_stg', 'State grants'], ['_dca', 'State incentive progress reports'], ['_edge', 'EDGE tax credit agreements'], ['_stc', 'State contracts'],
    ['_cert', 'Certified firms'], ['_pta', 'Property tax incentives'], ['_taxex', 'Tax-exempt property'], ['_cityland', 'City-owned land'], ['_citysvc', 'City services'], ['_relief', 'Warming and cooling centers'], ['_lobby', 'City lobbying'], ['_slob', 'State lobbying'],
    ['_pol', 'Political contributions (Illinois)'], ['_fedc', 'Federal campaign contributions']];
  const hasAny = (v) => !!v && (Array.isArray(v) ? v.length > 0 : typeof v === 'object' ? Object.keys(v).length > 0 : true);
  function sourcesOf(r) {
    const out = [];
    if (licensesOf(r).length) out.push('City license');
    if (r._idfpr) out.push('State license');
    if (LICENSED) { if (r._axle || r._source === 'axle') out.push('Data Axle'); if (r._mergent || (r._source && /mergent|dnb/i.test(r._source))) out.push('Mergent'); }
    SOURCE_FIELDS.forEach(([f, label]) => { if (hasAny(r[f])) out.push(label); });
    // a place that came from one of these sources (no City license) names it even when its records sit elsewhere
    const own = r._source && SOURCE_STYLE[r._source] && !/^(axle|other|license|both)$/.test(r._source) ? SOURCE_STYLE[r._source].short : '';
    if (own && !out.some((x) => x.toLowerCase().startsWith(own.toLowerCase().slice(0, 6)))) out.push(own);
    return [...new Set(out)];
  }
  function sourceSummary(r) {
    const list = sourcesOf(r);
    const text = list.includes('City license') ? 'City license' : list.includes('State license') ? 'State license' : list.length === 1 ? list[0] : list.length ? `${list.length} sources` : 'No source';
    // with a City or State license: how many other sources it is found in ("City license + 3")
    const more = text === 'City license' || text === 'State license' ? list.length - 1 : 0;
    return { text, list, more };
  }
  let COLOR_BY = 'sector';
  const COLOR_MODES = ['sector', 'license', 'state'];   // (Source is no longer a marker color)
  try { const v = localStorage.getItem('gl_color_by'); if (COLOR_MODES.includes(v)) COLOR_BY = v; } catch (e) { /* storage blocked: default */ }
  // When markers are colored by source, the picture on them can show the sector (default) or the City license
  let ICON_BY = 'sector';
  try { const v = localStorage.getItem('gl_icon_by'); if (v === 'license' || v === 'state') ICON_BY = v; } catch (e) { /* storage blocked: default */ }
  const NEUTRAL = '#4a4f5c';   // sector swatches in the legend when markers are colored by source
  const styleOf = (r) => {
    const st = SECTOR_STYLE[sectorOf(r)] || SECTOR_STYLE[UNCLASSIFIED];
    if (COLOR_BY === 'sector') return st;
    // by City license: the license group's color and picture (a dash for listings with no City license)
    const licPic = () => { const g = LICENSE_GROUPS[markerLicenseGroup(r)]; return r._swatch ? st.pattern : g ? g.icon : 'none'; };
    if (COLOR_BY === 'license') { const g = LICENSE_GROUPS[markerLicenseGroup(r)];
      return { color: r._swatch ? NEUTRAL : (g || NO_LICENSE_STYLE).color, pattern: licPic() }; }
    // by State license (IDFPR): the color of the kind of license the business holds (gray for none), the sector's picture
    // (its picture: the kind of State license, a dash for none)
    const statePic = () => { const g = markerStateGroup(r); return r._swatch ? st.pattern : g ? g.icon : 'none'; };
    if (COLOR_BY === 'state') { const g = markerStateGroup(r); return { color: r._swatch ? NEUTRAL : g ? g.color : NO_LICENSE_STYLE.color, pattern: statePic() }; }
    return { color: r._swatch ? NEUTRAL : SOURCE_STYLE[sourceOf(r)].color, pattern: ICON_BY === 'license' ? licPic() : ICON_BY === 'state' ? statePic() : st.pattern };
  };
  // State professional licenses (IDFPR) in kinds, by the license type's name, for coloring markers and their legend; a
  // business with several takes the first kind in this order
  const STATE_GROUPS = [
    { key: 'health', icon: 'rx', label: 'Health care', color: '#c0392b', re: /PHARM|MEDIC|DENT|NURS|CONTROLLED SUBSTANCE|OPTOM|OPTIC|PHYSICIAN|CHIROPRACT|PODIATR|THERAP|CLINIC|PSYCHOLOG|COUNSEL|DIETITIAN|VETERIN|AUDIOLOG|SPEECH|ACUPUNCT|RESPIRATORY|ATHLETIC|SOCIAL WORK|HEALTH|HEARING|NAPRAPATH|ORTHOTIC|PROSTHETIC|MIDWI|DRUG|LABORATOR/ },
    { key: 'funeral', icon: 'flower', label: 'Funeral and cemetery', color: '#3d3d3d', re: /FUNERAL|EMBALM|CEMETER|CREMAT/ },
    { key: 'personal', icon: 'scissors', label: 'Personal care', color: '#d35400', re: /COSMETOLOG|BARBER|NAIL|ESTHETIC|BRAID|MASSAGE|TATTOO|ELECTROLOG|BEAUTY|SALON/ },
    { key: 'security', icon: 'shield', label: 'Security and investigation', color: '#2c3e70', re: /DETECTIVE|SECURITY|ALARM|LOCKSMITH|FINGERPRINT|INVESTIGAT/ },
    { key: 'design', icon: 'compass', label: 'Design and engineering', color: '#138d75', re: /ARCHITECT|ENGINEER|SURVEY|INTERIOR DESIGN|LANDSCAPE/ },
    { key: 'money', icon: 'key', label: 'Real estate and finance', color: '#2471a3', re: /REAL ESTATE|APPRAIS|COLLECTION|ACCOUNT|AUCTION|COMMUNITY ASSOCIATION|LOAN|MORTGAGE|PAWN|CURRENCY|BANK|TITLE|CREDIT|DEBT|FINANC|TRUST/ },
    { key: 'trades', icon: 'hardhat', label: 'Building trades', color: '#9a7d0a', re: /ROOF|PLUMB|ELECTRIC|HOME INSPECT|ENVIRONMENTAL|ASBESTOS|ELEVATOR|SPRINKLER|CONTRACTOR/ },
    { key: 'other', icon: 'badge', label: 'Other State licenses', color: '#7d3c98', re: /./ }];
  const stateGroupOfType = (t) => STATE_GROUPS.find((g) => g.re.test(String(t || '').toUpperCase())) || STATE_GROUPS[STATE_GROUPS.length - 1];
  function markerStateGroup(r) {
    if (!r._idfpr) return null;
    const ks = new Set(r._idfpr.types.map((t) => stateGroupOfType(t).key));
    return STATE_GROUPS.find((g) => ks.has(g.key)) || null;
  }
  // Coloring by City license: a business with several licenses takes the most specific one's color
  // (a restaurant with a liquor license is Liquor, a gas station with a food license is Motor vehicles)
  const LICENSE_PRIORITY = ['peddler', 'liquor', 'tobacco', 'children', 'animal', 'amusement', 'secondhand', 'housing', 'popup', 'vehicle', 'manufacturing', 'food', 'regulated', 'general', 'other'];
  const NO_LICENSE_STYLE = { label: 'No City license', color: '#8A9099' };
  function markerLicenseGroup(r) {
    const gs = new Set(licensesOf(r).map((l) => l.group));
    return LICENSE_PRIORITY.find((g) => gs.has(g)) || '';
  }
  function setIconBy(v) { ICON_BY = v === 'license' || v === 'state' ? v : 'sector'; try { localStorage.setItem('gl_icon_by', ICON_BY); } catch (e) { /* not remembered */ } }
  // Source is a team view (it tells the licensed sources apart); the public map offers Sector and License only
  function setColorBy(v) { COLOR_BY = COLOR_MODES.includes(v) ? v : 'sector'; try { localStorage.setItem('gl_color_by', COLOR_BY); } catch (e) { /* not remembered */ } }
  function sourceSwatch(key, size = 14) {
    const c = SOURCE_STYLE[key].color;
    return `<span class="src-dot" style="display:inline-block;flex:none;width:${size}px;height:${size}px;border-radius:50%;background:${c};box-shadow:0 0 0 1.5px #fff,0 0 0 2.5px rgba(0,0,0,.3)"></span>`;
  }
  const colorOf = (r) => styleOf(r).color;
  const clean = (s) => String(s || '').replace(/^"+|"+$/g, '').trim();
  // Title Case for business names and addresses that the City records in all caps.
  // Keeps acronyms, single letters (street directions, unit letters) and ordinals sensible:
  // "3115 W 26TH ST 1ST" -> "3115 W 26th St 1st", "RAFA'S ENTERPRISES LLC" -> "Rafa's Enterprises LLC"
  const KEEP_UPPER = new Set(['LLC', 'LLP', 'L3C', 'USA', 'US', 'UPS', 'YMCA', 'DBA', 'BBQ', 'CBD', 'ATM', 'II', 'III', 'IV',
    'DTLR', 'BP', 'PLS', 'JJ', 'AA', 'JDD', 'ATT', 'BBF', 'SJ', 'MJ', 'MJM', 'MPE', 'JLG', 'CAS', 'CSC', 'EMA', 'UFC', 'AVM',
    'RPI', 'RRM', 'MW', 'SN', 'JP', 'DNA', 'TYK', 'YTSB', 'LQBK', 'VNVK', 'HJP', 'KFC', 'IL', 'PO', 'MVR', 'TV', 'PC', 'NW', 'NE', 'SW', 'SE']);
  // Short words with no vowels are almost always initials (JLC, DTLR, MJM): keep them capitalized,
  // except these ordinary abbreviations, which read better in title case
  const NOT_ACRONYM = new Set(['LTD', 'ST', 'TH', 'MFG', 'SR', 'MR', 'MRS', 'JR', 'DR', 'LT', 'VS', 'MT', 'FT', 'CT', 'PL', 'RD', 'LN', 'PKWY', 'BLVD', 'HWY', 'PHD']);
  const looksLikeAcronym = (w) => w.length >= 2 && w.length <= 5 && /^[A-Z]+$/.test(w) && !/[AEIOUY]/.test(w) && !NOT_ACRONYM.has(w);
  const SMALL = new Set(['of', 'and', 'the', 'de', 'del', 'la', 'las', 'los', 'y', 'en', 'for', 'a', 'an', 'at', 'by', 'to', 'in', 'on', 'or']);
  // The joins below ask for the same few thousand names and addresses tens of thousands of times: these string
  // functions remember their answers (memoStr)
  const memoStr = (fn) => { const m = new Map(); return (s) => { const k = s == null ? '' : String(s); let v = m.get(k); if (v === undefined) { v = fn(k); m.set(k, v); } return v; }; };
  const titleCaseName = memoStr(function (s) {
    s = clean(s); if (!s) return '';
    if (s !== s.toUpperCase()) return s;           // already mixed case: leave it as entered
    let i = 0;
    return s.split(/(\s+|[\/\-(),&.#]+)/).map((tok) => {
      if (!/[A-Za-z]/.test(tok)) return tok;
      const first = i++ === 0, up = tok.toUpperCase();
      if (KEEP_UPPER.has(up.replace(/'S$/, '')) || looksLikeAcronym(up.replace(/'S$/, ''))) return up.replace(/'S$/, "'s");
      if (/^\d+(ST|ND|RD|TH)$/.test(up)) return tok.toLowerCase();   // 26TH -> 26th
      if (/^\d/.test(tok)) return up;                                // 1R, 2F, 3M unit codes
      if (up === 'Y' && !first) return 'y';                            // Spanish 'and': Pozoleria y Antojitos
      if (tok.length === 1) return up;                                // S, W, A, B
      if (!first && SMALL.has(tok.toLowerCase())) return tok.toLowerCase();
      const low = tok.toLowerCase();
      let out = low.charAt(0).toUpperCase() + low.slice(1);
      out = out.replace(/'([a-z])/g, (m, ch) => (/^s\b/.test(out.slice(out.indexOf(m) + 1)) && out.endsWith("'s")) ? "'" + ch : "'" + ch.toUpperCase());
      out = out.replace(/^(Mc)([a-z])/, (m, a, b) => a + b.toUpperCase());
      return out;
    }).join('');
  });
  const nameOf = (r) => titleCaseName(r['DOING BUSINESS AS NAME'] || r['LEGAL NAME']);
  const addrOf = (r) => titleCaseName(r['ADDRESS']);
  const TITLE_FIELDS = new Set(['LEGAL NAME', 'DOING BUSINESS AS NAME', 'ADDRESS', 'CITY']);
  const titleCase = (s) => String(s || '').toLowerCase().replace(/\b\w/g, (c) => c.toUpperCase());
  const idOf = (r) => `${r['ACCOUNT NUMBER']}-${r['SITE NUMBER']}`;
  // Data Axle's 8-digit NAICS code: its own finer split of the 6-digit code. Used only when it extends the map's 6-digit code.
  const SMALL_WORDS = /^(and|or|of|the|for|in|to|on|by|with|except|a|an)$/;
  const industryCase = (s) => titleCase(s).replace(/\b(\w+)\b/g, (w, x, i) => (i > 0 && SMALL_WORDS.test(w.toLowerCase()) ? w.toLowerCase() : w));
  function naics8(r) {
    const six = clean(r['NAICS CODE']), e = clean(r['NAICS 8-DIGIT']);
    // its title is only the detail the 8-digit code adds (from Data Axle's SIC category), never a repeat of the 6-digit title
    const t = clean(r['NAICS 8-DIGIT TITLE']);
    return six.length === 6 && e.length === 8 && e.startsWith(six) ? { code: e, title: t && t === t.toUpperCase() ? industryCase(t) : t } : null;
  }
  // The industry description shown in lists: the NAICS title, with Data Axle's finer detail after it when there is some
  const industryOf = (r) => { const e = naics8(r), t = clean(r['NAICS TITLE']); return t ? (e && e.title ? `${t} (${e.title})` : t) : sectorOf(r); };
  const hexToRgb = (h) => { const n = parseInt(h.slice(1), 16); return [(n >> 16) & 255, (n >> 8) & 255, n & 255]; };
  // phone or tablet layout; worked out once and again when the window changes size (it is asked for every marker)
  let mobileView = null;
  const isMobileView = () => mobileView !== null ? mobileView : (mobileView = matchMedia('(max-width: 768px)').matches ||
    (matchMedia('(pointer: coarse)').matches && matchMedia('(max-width: 1366px)').matches));
  window.addEventListener('resize', () => { mobileView = null; });

  // ---- Marker artwork: a circle in the sector color with the sector's icon in white
  function markerFillSvg(icon, color, size) {
    const d = SECTOR_ICONS[icon] || LICENSE_ICONS[icon] || SECTOR_ICONS.question;   // sector pictures, or license pictures when colored by license
    const w = size >= 20 ? 2.2 : size >= 14 ? 2.6 : 3;     // heavier strokes keep small icons legible
    const inset = size * 0.15, inner = size - 2 * inset;
    // a legend picture whose color means nothing (NEUTRAL) is drawn black on white
    const plain = color === NEUTRAL, ink = plain ? '#111' : '#fff';
    return `<svg width="${size}" height="${size}" viewBox="0 0 ${size} ${size}" style="display:block" aria-hidden="true"><circle cx="${size / 2}" cy="${size / 2}" r="${plain ? size / 2 - 0.6 : size / 2}" fill="${plain ? '#fff' : color}"${plain ? ' stroke="#111" stroke-width="1.2"' : ''}/>` +
      `<svg x="${inset}" y="${inset}" width="${inner}" height="${inner}" viewBox="0 0 24 24" fill="none" stroke="${ink}" stroke-width="${w}" stroke-linecap="round" stroke-linejoin="round"><path d="${d}"/></svg></svg>`;
  }
  // a construction site's marker: the same picture in a triangle with a white rim and a thin dark edge
  function markerTriSvg(icon, color, size) {
    const d = SECTOR_ICONS[icon] || LICENSE_ICONS[icon] || SECTOR_ICONS.question, h = size * 0.9, ink = color === NEUTRAL ? '#111' : '#fff', fill = color === NEUTRAL ? '#fff' : color;
    const pt = (k) => `${size / 2},${k} ${size - k * 1.15},${h - k * 0.55} ${k * 1.15},${h - k * 0.55}`;
    const ic = size * 0.38;
    return `<svg width="${size}" height="${h}" viewBox="0 0 ${size} ${h}" style="display:block;overflow:visible" aria-hidden="true">` +
      `<polygon points="${pt(0.5)}" fill="#fff" stroke="rgba(0,0,0,.45)" stroke-width="1" stroke-linejoin="round"/><polygon points="${pt(3.6)}" fill="${fill}" stroke-linejoin="round"${color === NEUTRAL ? ' stroke="#111" stroke-width="1.1"' : ''}/>` +
      `<svg x="${(size - ic) / 2}" y="${h * 0.47}" width="${ic}" height="${ic}" viewBox="0 0 24 24" fill="none" stroke="${ink}" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="${d}"/></svg></svg>`;
  }
  const ringShadow = (w) => `box-shadow:0 0 0 ${w / 2}px #fff,0 0 0 ${w}px #fff,0 0 0 ${w + 1}px rgba(0,0,0,.35)`;
  // Small inline copy of a marker for lists, popup headers, legend (CTC buildSmallMarkerHtml)
  function smallMarkerHtml(r, size = 14) {
    const st = styleOf(r);
    const ring = Math.max(1.5, size * 2.5 / 26), fill = Math.round(size - 2 * ring);
    // the same small dark dot as on the map when D&B (Mergent) data is attached
    const pip = r._mergent && !r._swatch ? `<span class="dnb-pip" style="width:${Math.max(6, Math.round(size * 0.36))}px;height:${Math.max(6, Math.round(size * 0.36))}px;top:-1px;right:-2px" title="Has D&amp;B (Mergent) data"></span>` : '';
    if (r._unconfirmed && !r._swatch) return `<span class="sb-marker-dot" style="position:relative;display:inline-flex;align-items:center;justify-content:center;width:${size}px;height:${size}px;flex:none" title="Unconfirmed business">${unconfRing(size - 2, Math.max(1.5, size / 9))}${pip}</span>`;
    return `<span class="sb-marker-dot" style="position:relative;display:inline-flex;align-items:center;justify-content:center;width:${size}px;height:${size}px;flex:none"><span style="display:block;width:${fill}px;height:${fill}px;border-radius:50%;overflow:hidden;box-shadow:0 0 0 ${ring / 2}px #fff,0 0 0 ${ring / 2 + 1}px rgba(0,0,0,.3)">${markerFillSvg(st.pattern, st.color, fill)}</span>${pip}</span>`;
  }
  function sectorSwatch(sector, size = 14) { return smallMarkerHtml({ 'NAICS SECTOR': sector === UNCLASSIFIED ? '' : sector, _swatch: true }, size); }

  // ---- City business licenses: each license type belongs to a group with its own icon (a rounded square, so it is not
  //      mistaken for a sector marker). Shown in popup headers and used by the map's "City license" filter.
  const LICENSE_ICONS = {
    glass: 'M7 3.5h10l-1.2 6.8a3.8 3.8 0 0 1-7.6 0zM12 14.5v6M8.5 20.5h7',
    smoke: 'M2.5 14h14.5v4H2.5zM13.5 14v4M19 14v4M21.5 14v4M19 11c0-1.8 2-2 2-3.8S19.6 4.5 19.6 4.5',
    car: 'M3.5 16.5v-4.5l2.2-5h12.6l2.2 5v4.5zM3.5 12h17' + arc(7.5, 16.5, 1.6) + arc(16.5, 16.5, 1.6),
    child: arc(12, 5, 2.2) + 'M12 7.5v7M7.5 10l4.5 1.6 4.5-1.6M9 21l3-6.5 3 6.5',
    paw: arc(6.5, 10, 1.5) + arc(10, 6, 1.5) + arc(14.5, 6, 1.5) + arc(18, 10, 1.5) + 'M8 17.5c0-3 1.8-5.2 4-5.2s4 2.2 4 5.2c0 1.7-1.6 2.8-4 2.2-2.4.6-4-.5-4-2.2z',
    ticket: 'M3 8.5V6h18v2.5a2.5 2.5 0 0 0 0 5V18H3v-4.5a2.5 2.5 0 0 0 0-5zM14.5 6v12',
    tag: 'M3 12.5V3.5h9l9 9-8.5 8.5zM7.5 8h.01',
    cart: 'M2.5 4h3l2.2 10.5h10.6l2-7.5H6.6' + arc(9, 19, 1.5) + arc(17, 19, 1.5),
    none: 'M6.5 12h11',   // no City license
    // State professional licenses (STATE_GROUPS)
    rx: 'M6 20.5V3.5h5.5a3.7 3.7 0 0 1 0 7.4H6M10.5 11l8 9.5M18.5 13l-6.5 7.5',
    flower: arc(12, 6, 2.3) + arc(8, 10, 2.3) + arc(16, 10, 2.3) + 'M12 12.5v8.5M8.5 17.5c2 0 3.5 1.3 3.5 3.5M15.5 17.5c-2 0-3.5 1.3-3.5 3.5',
    scissors: arc(6, 6.5, 2.6) + arc(6, 17.5, 2.6) + 'M8.3 8l12.2 9.5M8.3 16l12.2-9.5',
    shield: 'M12 3l7.5 3v5.5c0 4.6-3.2 8.1-7.5 9.5-4.3-1.4-7.5-4.9-7.5-9.5V6z',
    compass: arc(12, 4.8, 1.8) + 'M11.1 6.4L5.5 20.5M12.9 6.4l5.6 14.1M7.5 15.5h9',
    key: arc(7.5, 12, 3.6) + 'M11.1 12h9.9M17.5 12v3.5M20.5 12v2.5',
    badge: arc(12, 9, 4.8) + 'M9 13.2l-1.4 7.8 4.4-2.4 4.4 2.4-1.4-7.8',
  };
  const LICENSE_GROUPS = {
    general: { label: 'General business', icon: 'briefcase', color: '#4B5563' },
    regulated: { label: 'Regulated business', icon: 'clipboard', color: '#5B4B8A' },
    food: { label: 'Food', icon: 'fork', color: '#C2410C' },
    liquor: { label: 'Liquor', icon: 'glass', color: '#9D174D' },
    tobacco: { label: 'Tobacco', icon: 'smoke', color: '#57534E' },
    vehicle: { label: 'Motor vehicles', icon: 'car', color: '#1D4ED8' },
    manufacturing: { label: 'Manufacturing', icon: 'factory', color: '#0F766E' },
    children: { label: "Children's services", icon: 'child', color: '#BE185D' },
    animal: { label: 'Animal care', icon: 'paw', color: '#4D7C0F' },
    amusement: { label: 'Amusement and events', icon: 'ticket', color: '#6D28D9' },
    secondhand: { label: 'Secondhand and pawn', icon: 'tag', color: '#A16207' },
    housing: { label: 'Shared housing', icon: 'house', color: '#0369A1' },
    popup: { label: 'Pop-up retail', icon: 'bag', color: '#9F1239' },
    peddler: { label: 'Peddlers', icon: 'cart', color: '#B45309' },
    other: { label: 'Other licenses', icon: 'clipboard', color: '#6B7280' },
  };
  const LICENSE_GROUP_OF = {
    1010: 'general', 4404: 'regulated', 1006: 'food', 1007: 'food', 8342: 'food', 8343: 'food', 8344: 'food', 1329: 'food', 4405: 'food',
    1470: 'liquor', 1471: 'liquor', 1473: 'liquor', 1474: 'liquor', 1475: 'liquor', 1481: 'liquor', 1781: 'tobacco',
    8340: 'vehicle', 1275: 'vehicle', 1003: 'vehicle', 7029: 'vehicle', 7030: 'vehicle', 1009: 'manufacturing', 1023: 'children',
    1032: 'animal', 1050: 'amusement', 1472: 'amusement', 1625: 'amusement', 1683: 'secondhand', 1594: 'secondhand',
    7008: 'housing', 4409: 'popup', 7013: 'popup', 4406: 'peddler',
  };
  const LICENSE_GROUP_ORDER = Object.keys(LICENSE_GROUPS);
  function licenseGroupFor(code, desc) {
    if (LICENSE_GROUP_OF[code]) return LICENSE_GROUP_OF[code];
    const d = String(desc || '').toLowerCase();   // license types not seen yet: guess from the name
    return /peddler/.test(d) ? 'peddler' : /food|kitchen|caterer/.test(d) ? 'food' : /liquor|tavern|package goods|consumption/.test(d) ? 'liquor'
      : /tobacco/.test(d) ? 'tobacco' : /motor|vehicle|filling|garage|tow/.test(d) ? 'vehicle' : /pop-up/.test(d) ? 'popup' : 'other';
  }
  // The City licenses a business holds: [{ code, desc, group }], one per license type
  function licensesOf(r) {
    if (r._source) return [];   // Data Axle or Mergent listing with no City license
    const codes = splitList(r.multiple_licenses || r['PRIMARY LICENSE CODE']), descs = splitList(r.multiple_license_descriptions || r['PRIMARY LICENSE DESCRIPTION']);
    const seen = new Set(), out = [];
    descs.forEach((d, i) => { const c = codes.length === descs.length ? codes[i] : ''; if (seen.has(d)) return; seen.add(d); out.push({ code: c, desc: d, group: licenseGroupFor(c, d) }); });
    return out;
  }
  // a State license kind's picture (STATE_GROUPS), drawn as licenseIcon draws a City license group's; '' for none
  function stateIcon(key, size = 16, plain = false) {
    const g = STATE_GROUPS.find((x) => x.key === key), d = g ? (LICENSE_ICONS[g.icon] || SECTOR_ICONS[g.icon]) : LICENSE_ICONS.none, color = g ? g.color : NO_LICENSE_STYLE.color;
    const w = size >= 20 ? 2.2 : size >= 14 ? 2.5 : 2.9, pad = size * 0.16, inner = size - 2 * pad;
    return `<svg class="lic-icon" width="${size}" height="${size}" viewBox="0 0 ${size} ${size}" aria-hidden="true" style="flex:none;display:inline-block;vertical-align:middle">${plain ? `<rect x="0.6" y="0.6" width="${size - 1.2}" height="${size - 1.2}" rx="${size * 0.2}" fill="#fff" stroke="#111" stroke-width="1.2"/>` : `<rect width="${size}" height="${size}" rx="${size * 0.22}" fill="${color}"/>`}` +
      `<svg x="${pad}" y="${pad}" width="${inner}" height="${inner}" viewBox="0 0 24 24" fill="none" stroke="${plain ? '#111' : '#fff'}" stroke-width="${w}" stroke-linecap="round" stroke-linejoin="round"><path d="${d}"/></svg></svg>`;
  }
  function licenseIcon(group, size = 16, plain = false) {   // plain: black on white, for when color stands for something else
    const g = LICENSE_GROUPS[group] || LICENSE_GROUPS.other, d = LICENSE_ICONS[g.icon] || SECTOR_ICONS[g.icon] || SECTOR_ICONS.question;
    const w = size >= 20 ? 2.2 : size >= 14 ? 2.5 : 2.9, pad = size * 0.16, inner = size - 2 * pad;
    return `<svg class="lic-icon" width="${size}" height="${size}" viewBox="0 0 ${size} ${size}" aria-hidden="true" style="flex:none;display:inline-block;vertical-align:middle">${plain ? `<rect x="0.6" y="0.6" width="${size - 1.2}" height="${size - 1.2}" rx="${size * 0.2}" fill="#fff" stroke="#111" stroke-width="1.2"/>` : `<rect width="${size}" height="${size}" rx="${size * 0.22}" fill="${g.color}"/>`}` +
      `<svg x="${pad}" y="${pad}" width="${inner}" height="${inner}" viewBox="0 0 24 24" fill="none" stroke="${plain ? '#111' : '#fff'}" stroke-width="${w}" stroke-linecap="round" stroke-linejoin="round"><path d="${d}"/></svg></svg>`;
  }
  // a row of license chips for a popup header
  function licenseChips(r) {
    const L = licensesOf(r); if (!L.length) return '';
    return `<div class="popup-lic" role="group" aria-label="City business licenses">${L.map((l) => `<span class="lic-chip" title="${esc(LICENSE_GROUPS[l.group].label + ': ' + l.desc + (l.code ? ' (license code ' + l.code + ')' : ''))}">${licenseIcon(l.group, 15)}<span>${esc(l.desc)}</span></span>`).join('')}</div>`;
  }

  // ---- Directions (CTC provider set, remembered per browser)
  const PROVIDERS = { google: 'Google Maps', apple: 'Apple Maps', waze: 'Waze', osm: 'OpenStreetMap' };
  function getProvider() { try { return localStorage.getItem('gl_maps_provider') || 'google'; } catch (e) { return 'google'; } }
  function setProvider(p) { try { localStorage.setItem('gl_maps_provider', p); } catch (e) {} }
  function directionsHref(r, origin) {
    const dest = `${nameOf(r)}, ${addrOf(r)}, Chicago, IL ${r['ZIP CODE'] || ''}`.trim();
    const lat = r.LATITUDE, lon = r.LONGITUDE, o = origin ? `${origin.lat},${origin.lon}` : '';
    switch (getProvider()) {
      case 'apple': return `https://maps.apple.com/directions?destination=${encodeURIComponent(dest)}${o ? `&source=${o}` : ''}&mode=driving`;
      case 'waze': return lat ? `https://waze.com/ul?ll=${lat},${lon}&navigate=yes` : `https://waze.com/ul?q=${encodeURIComponent(dest)}&navigate=yes`;
      case 'osm': return `https://www.openstreetmap.org/directions?engine=fossgis_osrm_car&route=${o};${lat},${lon}`;
      default: return `https://www.google.com/maps/dir/?api=1${o ? `&origin=${o}` : ''}&destination=${encodeURIComponent(dest)}&travelmode=driving`;
    }
  }

  // ---- Popup: header carries name, address, neighborhood, sector and NAICS; the body adds only what the
  //      header doesn't say, in collapsible sections. Empty fields and repeats are left out.
  const cap = (s) => titleCase(clean(s));
  const splitList = (s) => clean(s).split(/\s*;\s*/).filter(Boolean);
  function row(label, value) {
    return value === '' || value == null ? '' : `<div class="popup-row"><span class="popup-label">${esc(label)}:</span> ${esc(value)}</div>`;
  }
  const join = (...parts) => parts.filter((p) => p !== '' && p != null).join(', ');
  // Every key the sections below account for (shown, or deliberately dropped as a repeat)
  const HANDLED = new Set(['LEGAL NAME', 'DOING BUSINESS AS NAME', 'ADDRESS', 'CITY', 'STATE', 'ZIP CODE', 'NEIGHBORHOOD',
    'COMMUNITY AREA', 'COMMUNITY AREA NAME', 'WARD', 'PRECINCT', 'WARD PRECINCT', 'POLICE DISTRICT', 'SSA', 'LATITUDE', 'LONGITUDE', 'LOCATION', 'EMPLOYEES',
    'NAICS CODE', 'NAICS TITLE', 'NAICS 2-DIGIT', 'NAICS SECTOR', 'NAICS SOURCE', 'NAICS 8-DIGIT', 'NAICS 8-DIGIT TITLE', 'REVIEW NOTE', 'all_naics_codes',
    'license_count', 'multiple_licenses', 'multiple_license_descriptions', 'all_license_ids', 'site_count', 'all_site_ids', 'all_account_numbers', 'other_names',
    'PRIMARY LICENSE ID', 'PRIMARY LICENSE CODE', 'PRIMARY LICENSE DESCRIPTION', 'BUSINESS ACTIVITY ID', 'PRIMARY BUSINESS ACTIVITY', 'LICENSE NUMBER',
    'APPLICATION TYPE', 'APPLICATION CREATED DATE', 'APPLICATION REQUIREMENTS COMPLETE', 'PAYMENT DATE', 'CONDITIONAL APPROVAL',
    'LICENSE TERM START DATE', 'LICENSE TERM EXPIRATION DATE', 'LICENSE APPROVED FOR ISSUANCE', 'DATE ISSUED', 'LICENSE STATUS', 'LICENSE STATUS CHANGE DATE',
    'ACCOUNT NUMBER', 'SITE NUMBER', 'ID']);
  const APP_TYPE = { ISSUE: 'New license', RENEW: 'Renewal', C_LOC: 'Change of location', C_CAPA: 'Change of activity' };
  const STATUS = { AAI: 'Active (issued)', AAC: 'Cancelled', REV: 'Revoked', REA: 'Revocation appealed', INQ: 'Inquiry' };

  // Mergent's year-by-year sales and employees, latest year first; the whole-company column is left out when it never differs
  function finTable(rows) {
    if (!rows.length) return '';
    const both = rows.some((x) => x[2] && x[3] && x[2] !== x[3]);
    return `<div class="popup-row"><span class="popup-label">Sales and employees by year (D&amp;B estimates):</span>
      <table class="popup-fin"><thead><tr><th scope="col">Year</th><th scope="col">Sales</th>${both ? '<th scope="col">Employees, company</th>' : ''}<th scope="col">Employees${both ? ', here' : ''}</th></tr></thead>
      <tbody>${rows.map(([y, sl, all, here]) => `<tr><th scope="row">${y}</th><td>${esc(sl)}</td>${both ? `<td>${esc(all)}</td>` : ''}<td>${esc(here || all)}</td></tr>`).join('')}</tbody></table></div>`;
  }
  // which group of a popup's records was last picked, by establishment (kept while its popup is redrawn)
  const POPUP_CAT = new Map();
  const PCAT_ICON = {
    lic: '<svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M4 4h16v16H4zM6 6v12h12V6zm2 2h8v2H8zm0 4h8v2H8zm0 4h5v2H8z"/></svg>',
    state: '<svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M5 3h14v18l-7-3.5L5 21zm2 2v12.8l5-2.5 5 2.5V5zm5 1.5l1.2 2.6 2.8.3-2.1 1.9.6 2.8L12 12.7l-2.5 1.4.6-2.8L8 9.4l2.8-.3z"/></svg>',
    labor: '<svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M7 11V5.5a1.5 1.5 0 013 0V10h1V4.5a1.5 1.5 0 013 0V10h1V5.5a1.5 1.5 0 013 0V14a7 7 0 01-7 7h-.5A6.5 6.5 0 014 14.5V11a1.5 1.5 0 013 0z"/></svg>',
    health: '<svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M12 21s-7.5-4.6-9.3-9.6C1.5 7.8 3.8 4.5 7.2 4.5c2 0 3.4 1 4.8 2.7 1.4-1.7 2.8-2.7 4.8-2.7 3.4 0 5.7 3.3 4.5 6.9C19.5 16.4 12 21 12 21zm-1-12v3H8v2h3v3h2v-3h3v-2h-3V9z"/></svg>',
    db: '<svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M12 3c-4.4 0-8 1.3-8 3v12c0 1.7 3.6 3 8 3s8-1.3 8-3V6c0-1.7-3.6-3-8-3zm0 2c3.6 0 6 1 6 1s-2.4 1-6 1-6-1-6-1 2.4-1 6-1zm6 13c0 .3-2.3 1-6 1s-6-.7-6-1v-2.3c1.5.8 3.7 1.3 6 1.3s4.5-.5 6-1.3zm0-4.5c0 .3-2.3 1-6 1s-6-.7-6-1v-2.3c1.5.8 3.7 1.3 6 1.3s4.5-.5 6-1.3zm0-4.5c0 .3-2.3 1-6 1s-6-.7-6-1V6.8C7.5 7.6 9.7 8 12 8s4.5-.4 6-1.2z"/></svg>',
    grants: '<svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M3 9l9-5 9 5v2H3zm2 3h2v6H5zm4 0h2v6H9zm4 0h2v6h-2zm4 0h2v6h-2zM3 19h18v2H3z"/></svg>',
    contracts: '<svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M6 2h9l5 5v13a2 2 0 01-2 2H6a2 2 0 01-2-2V4a2 2 0 012-2zm8 1.5V8h4.5zM7 11v2h10v-2zm0 4v2h6v-2zm8.3 1.3l-1.4 1.4 2.1 2.1 3.7-3.7-1.4-1.4-2.3 2.3z"/></svg>',
    tax: '<svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M5 3h14a1 1 0 011 1v17l-3-2-2.5 2-2.5-2-2.5 2L7 19l-3 2V4a1 1 0 011-1zm2.5 4a1.5 1.5 0 100 3 1.5 1.5 0 000-3zm9 6a1.5 1.5 0 100 3 1.5 1.5 0 000-3zM16.3 6.3L6.3 16.3l1.4 1.4 10-10z"/></svg>',
    lobby: '<svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M12 2l10 5v2H2V7zm-7 9h2v7H5zm4 0h2v7H9zm4 0h2v7h-2zm4 0h2v7h-2zM2 20h20v2H2z"/></svg>',
    news: '<svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M4 4h13v15a1 1 0 001 1H5a2 2 0 01-2-2V5a1 1 0 011-1zm15 4h2v10a2 2 0 01-2 2 1 1 0 01-1-1V8zM6 7v4h4V7zm6 0v2h3V7zm0 3v1h3v-1zm-6 3v1h9v-1zm0 3v1h9v-1z"/></svg>',
  };
  /* News stories in the popup: the stories the map team has checked, newest first (five, then the rest behind "more"). For the
     team, a link to the News stories page to check the ones found for this place, or to add one. */
  const NEWS_MON = ['Jan.', 'Feb.', 'March', 'April', 'May', 'June', 'July', 'Aug.', 'Sept.', 'Oct.', 'Nov.', 'Dec.'];
  const newsDate = (d) => { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(d || ''); return m ? `${NEWS_MON[+m[2] - 1]} ${+m[3]}, ${m[1]}` : (d || ''); };
  function newsHtml(r) {
    const x = r._news, list = x ? x.stories : [];
    const li = (s) => `<li class="news-item"><a href="${esc(safeUrl(s.u) || '#')}" target="_blank" rel="noopener nofollow"${s.l && s.l !== 'en' ? ` lang="${esc(s.l)}"` : ''}>${esc(s.t)}</a>` +
      `<div class="popup-how">${esc(s.o)}${s.d ? ` &middot; ${esc(newsDate(s.d))}` : ''}</div></li>`;
    const body = list.length ? `<ul class="news-list">${list.slice(0, 5).map(li).join('')}</ul>` +
      (list.length > 5 ? `<details class="news-more"><summary>${list.length - 5} more ${list.length - 5 === 1 ? 'story' : 'stories'}</summary><ul class="news-list">${list.slice(5).map(li).join('')}</ul></details>` : '') +
      '<div class="popup-how">Stories the map team has checked. Links open the news site.</div>' : '';
    const team = EDITOR ? `<div class="news-team"><a href="admin/news.php?place=${encodeURIComponent(idOf(r))}&amp;name=${encodeURIComponent(nameOf(r))}&amp;address=${encodeURIComponent(addrOf(r))}" target="_blank" rel="noopener">` +
      `${r._newsReview ? `Check ${r._newsReview} possible ${r._newsReview === 1 ? 'story' : 'stories'} found for this place, or add one` : list.length ? 'Change these stories, or add one' : 'Add a news story'}</a></div>` : '';
    return body + team;
  }
  document.addEventListener('click', (e) => {
    const b = e.target.closest && e.target.closest('[data-pcat]'); if (!b) return;
    const pop = b.closest('.gl-popup'); if (!pop) return;
    const pick = b.classList.contains('active') ? '' : b.dataset.pcat;   // a second click closes it again
    POPUP_CAT.set(pop.dataset.siteId, pick);
    pop.querySelectorAll('[data-pcat]').forEach((x) => { const on = x.dataset.pcat === pick; x.classList.toggle('active', on); x.setAttribute('aria-selected', String(on)); });
    pop.querySelectorAll('[data-ppanel]').forEach((p) => { p.hidden = p.dataset.ppanel !== pick; });
  });
  function sectionsHtml(r, open) {
    const sec = (title, body) => body ? `<details class="popup-section"${open ? ' open' : ''}><summary class="popup-section-title">${esc(title)}</summary><div class="popup-section-body">${body}</div></details>` : '';
    const dba = nameOf(r), legal = titleCaseName(r['LEGAL NAME']);
    const axleOnly = !!r._source, ax = r._axle, mg = r._mergent;   // axleOnly: any listing without a City license
    // Data Axle: employees, sales, hours and the like (personal and financial-profile fields are left out of the import)
    const axd = ax ? [
      ax.name && normName(ax.name) !== normName(dba) && normName(ax.name) !== normName(legal) ? row('Listed in Data Axle as', ax.name) : '',
      ax.also && ax.also.length ? row('Data Axle also lists here', ax.also.join('; ')) : '',
      naics8(r) ? row('NAICS 8-digit code', `${naics8(r).code} \u00b7 ${naics8(r).title || 'no more detail than ' + clean(r['NAICS CODE'])}`) : '',
      ...Object.entries(ax.details || {}).map(([k, v]) => row(k, v)),
      axleOnly && ax.located ? row('Map location', ax.located) : '',
    ].join('') : '';
    const mgd = mg ? [
      mg.name && normName(mg.name) !== normName(dba) && normName(mg.name) !== normName(legal) ? row('Listed in Mergent as', mg.name) : '',
      mg.also && mg.also.length ? row('Mergent also lists here', mg.also.join('; ')) : '',
      ...Object.entries(mg.details || {}).map(([k, v]) => k === 'Sales and employees by year' && Array.isArray(v) ? finTable(v)
        : Array.isArray(v)
        ? `<div class="popup-row"><span class="popup-label">${esc(k)}:</span><ul class="popup-list">${v.map((e) => `<li>${esc(e.name)}${e.title ? `, ${esc(e.title)}` : ''}${e.email ? ` &middot; <a href="mailto:${esc(e.email)}">${esc(e.email)}</a>` : ''}</li>`).join('')}</ul></div>`
        : row(k, v)),
      r._source === 'mergent' && mg.located ? row('Map location', mg.located) : '',
    ].join('') : '';
    const otherNames = splitList(r.other_names).map(titleCaseName).filter((n) => n.toUpperCase() !== dba.toUpperCase());

    // Location & business
    const loc = [
      r._source === 'axle' ? row('Source', 'Data Axle business listing (no City business license found for it)') : '',
      r._source === 'mergent' ? row('Source', 'Mergent (D&B) listing, approved by the map team (no City license or Data Axle listing found)') : '',
      r._source === 'verified' ? row('Source', 'Confirmed by the project team from public sources (no City business license found for it)') : '',
      r._merged ? row('Merged with', r._merged.map((m) => `${m.name}, ${m.address} (${m.source}, record ${m.id})`).join('; ')) : '',
      legal && legal.toUpperCase() !== dba.toUpperCase() ? row('Legal name', legal) : '',
      otherNames.length ? row('Also licensed as', otherNames.join('; ')) : '',
      clean(r.EMPLOYEES) !== '' ? row('Total number of employees', `${(+String(r.EMPLOYEES).replace(/,/g, '') || 0).toLocaleString()}${r._orig && 'EMPLOYEES' in r._orig ? ' (corrected by the map team)' : r._empYear ? ` (annual average in the employer's OSHA injury and illness report for ${r._empYear})` : ''}`) : '',
      row('Community area', join(clean(r['COMMUNITY AREA']), cap(r['COMMUNITY AREA NAME']))),
      row('Ward / precinct', r.WARD ? `Ward ${clean(r.WARD)}${r.PRECINCT ? ', precinct ' + clean(r.PRECINCT) : ''}` : ''),
      row('Police district', clean(r['POLICE DISTRICT'])),
      row('Special Service Area', clean(r.SSA)),
      row('Coordinates', r.LATITUDE ? `${(+r.LATITUDE).toFixed(5)}, ${(+r.LONGITUDE).toFixed(5)}` : ''),
    ].join('');

    // Industry: only what the header's NAICS line doesn't already say
    const codes = splitList(r.all_naics_codes).filter((c) => c !== clean(r['NAICS CODE']) && !(r._orig && c === clean(r._orig['NAICS CODE'])));
    const ind = [
      row('Code assigned by', clean(r['NAICS SOURCE'])),
      !ax && naics8(r) ? row('Data Axle 8-digit code', `${naics8(r).code}${naics8(r).title ? ' \u00b7 ' + naics8(r).title : ''}`) : '',
      r._naicsWas ? row('Map code before the OSHA injury report', (r._naicsWas.code ? `${r._naicsWas.code} ${r._naicsWas.title}`.trim() : '(none)') + (r._naicsWas.sector ? ` (${r._naicsWas.sector})` : '') + (r._naicsWas.source ? `, from ${r._naicsWas.source}` : '')) : '',
      r._prevNaics ? row('Map code before Data Axle', (r._prevNaics.code ? `${r._prevNaics.code} ${r._prevNaics.title}`.trim() : '(none)') + (r._prevNaics.sector ? ` (${r._prevNaics.sector})` : '') + (r._prevNaics.source ? `, from ${r._prevNaics.source}` : '')) : '',
      r._orig && ('NAICS CODE' in r._orig || 'NAICS SECTOR' in r._orig) ? row(ax && clean(r._orig['NAICS SOURCE'] || '') === 'Data Axle' ? 'Data Axle had' : 'City data had', `${clean(r._orig['NAICS CODE'])} ${clean(r._orig['NAICS TITLE'] || '')}`.trim() + (r._orig['NAICS SECTOR'] ? ` (${clean(r._orig['NAICS SECTOR'])})` : '')) : '',
      r._edited ? row('Details corrected by the map team', r._edited) : '',
      row('Review note', clean(r['REVIEW NOTE'])),
      codes.length ? row("Other licenses' NAICS codes", codes.join('; ')) : '',
    ].join('');

    // Licenses at this location: pair each license code with its description
    const lc = splitList(r.multiple_licenses), ld = splitList(r.multiple_license_descriptions);
    const pc = clean(r['PRIMARY LICENSE CODE']);
    const types = (lc.length === ld.length ? lc.map((c, i) => `${c} ${ld[i]}${c === pc && lc.length > 1 ? ' (primary)' : ''}`) : ld.length ? ld : lc);
    const n = +r.license_count || 1, sites = +r.site_count || 1;
    const lic = [
      types.length ? `<ul class="popup-list">${types.map((t) => `<li>${esc(t)}</li>`).join('')}</ul>` : '',
      row(n > 1 ? 'License IDs' : 'License ID', splitList(r.all_license_ids).join('; ')),
      sites > 1 ? row(`City sites merged (${sites})`, splitList(r.all_site_ids).join('; ')) : row('Account / site', join(clean(r['ACCOUNT NUMBER']) && `account ${clean(r['ACCOUNT NUMBER'])}`, clean(r['SITE NUMBER']) && `site ${clean(r['SITE NUMBER'])}`)),
      splitList(r.all_account_numbers).length > 1 ? row('Accounts', splitList(r.all_account_numbers).join('; ')) : '',
    ].join('');

    // Primary license details (code/description already listed above)
    const start = clean(r['LICENSE TERM START DATE']), end = clean(r['LICENSE TERM EXPIRATION DATE']);
    const prim = needsLic(r) ? '<div class="popup-loading">Loading license details\u2026</div>' : [
      row('Business activity', clean(r['PRIMARY BUSINESS ACTIVITY']) + (r['BUSINESS ACTIVITY ID'] ? ` (activity ID ${clean(r['BUSINESS ACTIVITY ID'])})` : '')),
      row('License number', clean(r['LICENSE NUMBER'])),
      clean(r['PRIMARY LICENSE ID']) !== clean(r['LICENSE NUMBER']) ? row('License ID', clean(r['PRIMARY LICENSE ID'])) : '',
      row('City record ID (ID column in the City file)', clean(r.ID)),
      row('Application', join(APP_TYPE[clean(r['APPLICATION TYPE'])] || clean(r['APPLICATION TYPE']), r['APPLICATION CREATED DATE'] && `created ${clean(r['APPLICATION CREATED DATE'])}`)),
      row('Requirements complete', clean(r['APPLICATION REQUIREMENTS COMPLETE'])),
      row('Payment date', clean(r['PAYMENT DATE'])),
      row('Conditional approval', clean(r['CONDITIONAL APPROVAL']) === 'Y' ? 'Yes' : ''),
      row('Approved for issuance', clean(r['LICENSE APPROVED FOR ISSUANCE'])),
      row('Date issued', clean(r['DATE ISSUED'])),
      row('License term', start || end ? `${start || '?'} to ${end || '?'}` : ''),
      row('Status', STATUS[clean(r['LICENSE STATUS'])] || clean(r['LICENSE STATUS'])),
      row('Status changed', clean(r['LICENSE STATUS CHANGE DATE'])),
    ].join('');

    // Anything new in the data that the sections above don't know about yet
    const rest = Object.keys(r).filter((k) => !HANDLED.has(k) && k.charAt(0) !== '_' && clean(r[k]) !== '');
    const other = rest.map((k) => row(k, clean(r[k]))).join('');

    // verified from public sources: what the public sees (and, for the team, whether this record is public yet)
    const vf = r._verified || {}, ck = r._check;
    const vrow = (label, v, value) => `<div class="popup-row"><span class="popup-label">${esc(label)}:</span> ${value}<div class="popup-how">${esc(howText(v))}${v.url ? ` &middot; <a href="${esc(safeUrl(v.url) || '#')}" target="_blank" rel="noopener nofollow">source</a>` : ''}</div></div>`;
    const ver = [
      ck ? vrow('Confirmed operating here', ck, 'Yes') : '',
      ...Object.entries(vf).filter(([k]) => !['phone', 'website', 'email'].includes(k) || LICENSED).map(([k, v]) =>
        vrow(v.label || k, v, esc(k === 'industry' && v.value && v.value.code ? `${v.value.code} ${v.value.title || ''}`.trim() : String(v.value)))),
    ].join('');
    const pubLine = LICENSED && (r._public || !r._source || r._source === 'nlrb' || r._source === 'contract' || r._source === 'env' || r._source === 'sbif' || r._source === 'tif' || r._source === 'food' || r._source === 'nof' || r._source === 'tifworks' || r._source === 'osha' || r._source === 'ita' || r._source === 'bldg' || r._source === 'lobby' || r._source === 'pol' || r._source === 'slobby' || r._source === 'fedc' || r._source === 'asb' || r._source === 'cert' || r._source === 'citysvc' || r._source === 'taxex' || r._source === 'permits' || r._source === 'sr311' || r._source === 'whd' || r._source === 'cdg' || r._source === 'pta')
      ? `<div class="popup-public">${r._source === 'nlrb' ? '<b>Shown to the public</b> from the NLRB\'s case records.' : r._source === 'contract' ? '<b>Shown to the public</b> from the City\'s contract records.' : r._source === 'env' ? '<b>Shown to the public</b> from the City\'s environmental records.' : r._source === 'sbif' ? '<b>Shown to the public</b> from the City\'s Small Business Improvement Fund records.' : r._source === 'tif' ? '<b>Shown to the public</b> from the City\'s TIF-funded project records.' : r._source === 'food' ? '<b>Shown to the public</b> from the City\'s food inspection records.' : r._source === 'nof' ? '<b>Shown to the public</b> from the City\'s Neighborhood Opportunity Fund records.' : r._source === 'tifworks' ? '<b>Shown to the public</b> from the City\'s TIF Works records.' : r._source === 'osha' ? '<b>Shown to the public</b> from OSHA\'s inspection records.' : r._source === 'whd' ? '<b>Shown to the public</b> from the Wage and Hour Division\'s case records.' : r._source === 'ita' ? '<b>Shown to the public</b> from the injury and illness summaries employers file with OSHA.' : r._source === 'bldg' ? '<b>Shown to the public</b> from the City\'s building violation records.' : r._source === 'lobby' ? '<b>Shown to the public</b> from the City\'s lobbyist registrations.' : r._source === 'pol' ? '<b>Shown to the public</b> from Illinois campaign finance reports.' : r._source === 'slobby' ? '<b>Shown to the public</b> from the Illinois Secretary of State\'s lobbying registrations.' : r._source === 'fedc' ? '<b>Shown to the public</b> from federal campaign finance reports.' : r._source === 'asb' ? '<b>Shown to the public</b> from the City\'s asbestos and demolition notifications.' : r._source === 'cert' ? '<b>Shown to the public</b> from the City\'s directory of certified firms.' : r._source === 'citysvc' ? '<b>Shown to the public</b> from the City\'s records of its facilities.' : r._source === 'taxex' ? '<b>Shown to the public</b> from the County Assessor\'s list of tax-exempt parcels.' : r._source === 'permits' ? '<b>Shown to the public</b> from the City\'s building permits.' : r._source === 'sr311' ? '<b>Shown to the public</b> from the City\'s 311 service requests.' : r._source === 'cdg' ? '<b>Shown to the public</b> from the City\'s Community Development Grant records.' : r._source === 'pta' ? '<b>Shown to the public</b> from the City\'s property tax incentive records.' : r._source ? (r._public && r._public.shown ? '<b>Shown to the public</b> (verified).' : '<b>Not shown to the public</b> until it is verified.')
        : `<b>Shown to the public</b> from the City license data${Object.keys(vf).length ? `, with ${Object.keys(vf).length} verified detail${Object.keys(vf).length > 1 ? 's' : ''}` : ''}.`}
        ${EDITOR && EDITOR.verify ? ` <button type="button" class="popup-linkbtn" data-action="verify" data-site-id="${esc(idOf(r))}">Verify for public</button>` : ''}</div>` : '';
    const pt = r._pta ? ptaHtml(r) : '', kc = r._county ? countyHtml(r) : '', ka = r._award ? awardsHtml(r, false) : '', kp = r._awardProv && EDITOR ? awardsHtml(r, true) : '', nw = r._news || EDITOR ? newsHtml(r) : '', nl = r._nlrb ? nlrbHtml(r) : '', cc = r._contracts ? contractsHtml(r) : '', [ev, evN] = r._env ? envHtml(r, ENV_OTHER) : ['', 0], [ep, epN] = r._env ? envHtml(r, ENV_PERMITS) : ['', 0], ow = ownersHtml(r), sb = r._sbif ? sbifHtml(r) : '', tf = r._tif ? tifHtml(r) : '', fd = r._food ? foodHtml(r) : '', nf = r._nof ? nofHtml(r) : '', tw = r._tw ? twHtml(r) : '', os = r._osha ? oshaHtml(r) : '', it = r._ita ? itaHtml(r) : '', bv = r._bldg ? bldgHtml(r) : '', lb = r._lobby ? lobbyHtml(r) : '', asq = r._asb ? asbHtml(r) : '', cf = r._cert ? certHtml(r) : '', tx = r._taxex ? taxexHtml(r) : '', cl = r._cityland ? citylandHtml(r) : '', pr = r._parcels ? parcelsHtml(r) : '', bp = r._permits ? permitsHtml(r) : '', eq = r._echo ? echoHtml(r) : '', pp = r._ppp ? pppHtml(r) : '', ua = r._usasp ? usaHtml(r) : '', sg = r._stg ? stgHtml(r) : '', dc = r._dca ? dcaHtml(r) : '', ed = r._edge ? edgeHtml(r) : '', il = r._dtla || r._debar || r._pea ? idolHtml(r) : '', nh = r._nh ? nhHtml(r) : '', hr = r._ihrc ? ihrcHtml(r) : '', wcd = r._iwcc ? iwcHtml(r) : '', irsd = r._irs ? irsHtml(r) : '', sk = r._stc && stcShown(r).length ? stcHtml(r) : '', tq = r._tri ? triHtml(r) : '', pl = r._idfpr ? idfprHtml(r) : '', vz = r._visa ? visaHtml(r) : '', lr = r._lm20 ? lm20Html(r) : '', si = r._sir ? sirHtml(r) : '', sv = r._sr311 ? sr311Html(r) : '', wn = r._warn ? warnHtml(r) : '', pq = r._pol ? polHtml(r) : '', sl = r._slob ? slobHtml(r) : '', fq = r._fedc ? fedHtml(r) : '', fe = r._fede ? fedeHtml(r) : '', fo = r._fedo ? fedoHtml(r) : '', wh = r._whd ? whdHtml(r) : '', cd = r._cdg ? cdgHtml(r) : '';
    // the sections in four groups, picked with the buttons at the top of the popup: the City license (or listing) data, and
    //  the three groups of other public records (the same groups as the filter's)
    const groups = [
      ['lic', 'Business details', '', sosHtml(r) + (r._mc ? `<details class="popup-section popup-mc"${open ? ' open' : ''}><summary class="popup-section-title">Motor carrier registration (Federal) (${r._mc.n})</summary><div class="popup-section-body">${mcHtml(r)}</div></details>` : '') + (ow ? `<details class="popup-section popup-owners"${open ? ' open' : ''}><summary class="popup-section-title">Owners and officers</summary><div class="popup-section-body">${ow}</div></details>` : '') + sec(LICENSED ? 'Verified for the public' : 'Verified by the project team', ver) + sec(axleOnly ? 'Location details' : 'Business details (Chicago license data)', loc) + sec('Industry classification', ind) +
      (axleOnly ? '' : sec(`City licenses at this location (${n})`, lic) + sec('Primary City license', prim)) +
      (pl ? `<details class="popup-section popup-idfpr"${open ? ' open' : ''}><summary class="popup-section-title">State professional licenses (Illinois IDFPR) (${r._idfpr.n})</summary><div class="popup-section-body">${pl}</div></details>` : '') + sec('Other fields', other)],
      ['labor', 'Labor & employment', 'Labor and Employment Relations', (nl ? `<details class="popup-section popup-nlrb"><summary class="popup-section-title">NLRB petitions since 2007 (${r._nlrb.petitions.length})</summary><div class="popup-section-body">${nl}</div></details>` : '') + (wh ? `<details class="popup-section popup-whd"><summary class="popup-section-title">Wage and Hour cases (${r._whd.cases.length})</summary><div class="popup-section-body">${wh}</div></details>` : '') + (wn ? `<details class="popup-section popup-warn"><summary class="popup-section-title">Layoff and closing notices (State) (${r._warn.n})</summary><div class="popup-section-body">${wn}</div></details>` : '') + (vz ? `<details class="popup-section popup-visa"><summary class="popup-section-title">Foreign worker visas and prevailing wages (DOL) (${r._visa.n.toLocaleString()})</summary><div class="popup-section-body">${vz}</div></details>` : '') + (hr ? `<details class="popup-section popup-ihrc"${r._ihrc.found ? ' open' : ''}><summary class="popup-section-title">Human Rights Commission decisions (State) (${r._ihrc.n})</summary><div class="popup-section-body">${hr}</div></details>` : '') + (il ? `<details class="popup-section popup-idol"${r._debar || r._pea ? ' open' : ''}><summary class="popup-section-title">Illinois Department of Labor (${idolCount(r)})</summary><div class="popup-section-body">${il}</div></details>` : '') + (lr ? `<details class="popup-section popup-lm20"><summary class="popup-section-title">Union-avoidance consultant reports (OLMS) (${r._lm20.n})</summary><div class="popup-section-body">${lr}</div></details>` : '')],
      ['health', 'Community & worker health', 'Community and Worker Health', (ev ? `<details class="popup-section popup-env"><summary class="popup-section-title">City environmental inspections and complaints (${evN.toLocaleString()})</summary><div class="popup-section-body">${ev}</div></details>` : '') + (ep ? `<details class="popup-section popup-env"><summary class="popup-section-title">City environmental permits (${epN.toLocaleString()})</summary><div class="popup-section-body">${ep}</div></details>` : '') + (nh ? `<details class="popup-section popup-nh"${r._nh.serious ? ' open' : ''}><summary class="popup-section-title">Nursing home violations (State) (${r._nh.n})</summary><div class="popup-section-body">${nh}</div></details>` : '') + (os ? `<details class="popup-section popup-osha"><summary class="popup-section-title">OSHA inspections (${r._osha.insp.length})</summary><div class="popup-section-body">${os}</div></details>` : '') + (it ? `<details class="popup-section popup-ita"><summary class="popup-section-title">OSHA injury and illness reports (${r._ita.years} year${r._ita.years > 1 ? 's' : ''})</summary><div class="popup-section-body">${it}</div></details>` : '') + (wcd ? `<details class="popup-section popup-iwcc"${r._iwcc.ic ? ' open' : ''}><summary class="popup-section-title">Workers' compensation decisions (State) (${r._iwcc.n})</summary><div class="popup-section-body">${wcd}</div></details>` : '') + (si ? `<details class="popup-section popup-sir"><summary class="popup-section-title">OSHA severe injury reports (${r._sir.n})</summary><div class="popup-section-body">${si}</div></details>` : '') + (bv ? `<details class="popup-section popup-bldg"><summary class="popup-section-title">City building violations${r._bldg.nc ? ' and hearings' : ''} (${[r._bldg.n ? `${r._bldg.n.toLocaleString()} violation${r._bldg.n === 1 ? '' : 's'}` : '', r._bldg.nc ? `${r._bldg.nc.toLocaleString()} hearing case${r._bldg.nc === 1 ? '' : 's'}` : ''].filter(Boolean).join(', ')})</summary><div class="popup-section-body">${bv}</div></details>` : '') +
        (eq ? `<details class="popup-section popup-echo"><summary class="popup-section-title">EPA facility compliance (${r._echo.n})</summary><div class="popup-section-body">${eq}</div></details>` : '') + (tq ? `<details class="popup-section popup-tri"><summary class="popup-section-title">EPA Toxics Release Inventory (${r._tri.n})</summary><div class="popup-section-body">${tq}</div></details>` : '') + (bp ? `<details class="popup-section popup-permits"><summary class="popup-section-title">City building permits (${r._permits.n.toLocaleString()})</summary><div class="popup-section-body">${bp}</div></details>` : '') + (sv ? `<details class="popup-section popup-sr311"><summary class="popup-section-title">311 complaints (City) (${r._sr311.n.toLocaleString()})</summary><div class="popup-section-body">${sv}</div></details>` : '') + (asq ? `<details class="popup-section popup-asb"><summary class="popup-section-title">City asbestos and demolition notifications (${r._asb.n.toLocaleString()})</summary><div class="popup-section-body">${asq}</div></details>` : '') + (fd ? `<details class="popup-section popup-food"><summary class="popup-section-title">City food inspections (${r._food.n.toLocaleString()})</summary><div class="popup-section-body">${fd}</div></details>` : '') + wcLookHtml(r) + wcCovHtml(r)],
      ['tax', 'Property taxes and ownership', 'Property Taxes and Ownership', (pt ? `<details class="popup-section popup-pta"${open ? ' open' : ''}><summary class="popup-section-title">Cook County property tax incentives (${r._pta.projects.length})</summary><div class="popup-section-body">${pt}</div></details>` : '') + (tx ? `<details class="popup-section popup-taxex"><summary class="popup-section-title">Tax-exempt property (County) (${r._taxex.n.toLocaleString()})</summary><div class="popup-section-body">${tx}</div></details>` : '') + (irsd ? `<details class="popup-section popup-irs"${r._irs.w.length ? ' open' : ''}><summary class="popup-section-title">Tax-exempt organizations (IRS) (${r._irs.n})</summary><div class="popup-section-body">${irsd}</div></details>` : '') + (pr ? `<details class="popup-section popup-parcels"><summary class="popup-section-title">Property records (Cook County Assessor) (${r._parcels.n.toLocaleString()})</summary><div class="popup-section-body">${pr}</div></details>` : '') +
        (cl ? `<details class="popup-section popup-cityland"${open ? ' open' : ''}><summary class="popup-section-title">City-owned land (City) (${r._cityland.n.toLocaleString()})</summary><div class="popup-section-body">${cl}</div></details>` : '')],
      ['lobby', 'Political activity', 'Political Activity', (GL.reprHtml ? `<details class="popup-section popup-repr" open><summary class="popup-section-title">Political representation of this location</summary><div class="popup-section-body">${GL.reprHtml(r)}</div></details>` : '') + (lb ? `<details class="popup-section popup-lobby"${open ? ' open' : ''}><summary class="popup-section-title">Registered City lobbyists (${r._lobby.years} year${r._lobby.years === 1 ? '' : 's'})</summary><div class="popup-section-body">${lb}</div></details>` : '') +
        (sl ? `<details class="popup-section popup-slob"${open ? ' open' : ''}><summary class="popup-section-title">State lobbying entity (${r._slob.ents.length === 1 ? 'registered ' + r._slob.years.length + ' year' + (r._slob.years.length === 1 ? '' : 's') : r._slob.ents.length + ' entities'})</summary><div class="popup-section-body">${sl}</div></details>` : '') +
        (pq ? `<details class="popup-section popup-pol"${open ? ' open' : ''}><summary class="popup-section-title">Political contributions (${r._pol.rc.length.toLocaleString()} recipient${r._pol.rc.length === 1 ? '' : 's'}, $${Math.round(r._pol.total).toLocaleString()})</summary><div class="popup-section-body">${pq}</div></details>` : '') +
        (fq ? `<details class="popup-section popup-fedc"${open ? ' open' : ''}><summary class="popup-section-title">Federal campaign contributions (${r._fedc.rc.length.toLocaleString()} recipient${r._fedc.rc.length === 1 ? '' : 's'}, $${Math.round(r._fedc.total).toLocaleString()})</summary><div class="popup-section-body">${fq}</div></details>` : '') +
        (fo ? `<details class="popup-section popup-fedo"${open ? ' open' : ''}><summary class="popup-section-title">Federal contributions from owners and officers (${r._fedo.rc.length.toLocaleString()} recipient${r._fedo.rc.length === 1 ? '' : 's'}, $${Math.round(r._fedo.total).toLocaleString()})</summary><div class="popup-section-body">${fo}</div></details>` : '') +
        (fe ? `<details class="popup-section popup-fede"${open ? ' open' : ''}><summary class="popup-section-title">Federal contributions from people who work here (${r._fede.rc.length.toLocaleString()} recipient${r._fede.rc.length === 1 ? '' : 's'}, $${Math.round(r._fede.total).toLocaleString()})</summary><div class="popup-section-body">${fe}</div></details>` : '')],
      ['news', 'News', 'News stories', nw ? `<details class="popup-section popup-news"><summary class="popup-section-title">News stories (${r._news ? r._news.n : 0})</summary><div class="popup-section-body">${nw}</div></details>` : ''],
      ['db', 'Data Axle & Mergent', 'Licensed business databases (team only)', sec('Data Axle', axd) + sec('Mergent (D&B)', mgd)],
      ['grants', 'Grants', 'Grants', (ed ? `<details class="popup-section popup-edge"><summary class="popup-section-title">EDGE tax credit agreements (State) (${r._edge.n})</summary><div class="popup-section-body">${ed}</div></details>` : '') + (dc ? `<details class="popup-section popup-dca"><summary class="popup-section-title">State incentives and job promises (DCEO) (${r._dca.n})</summary><div class="popup-section-body">${dc}</div></details>` : '') + (sg ? `<details class="popup-section popup-stg"><summary class="popup-section-title">State grants (Illinois) (${r._stg.n.toLocaleString()})</summary><div class="popup-section-body">${sg}</div></details>` : '') + (pp ? `<details class="popup-section popup-ppp"><summary class="popup-section-title">Paycheck Protection Program loans (${r._ppp.n})</summary><div class="popup-section-body">${pp}</div></details>` : '') + (sb ? `<details class="popup-section popup-sbif"><summary class="popup-section-title">Small Business Improvement Fund (${r._sbif.projects.length})</summary><div class="popup-section-body">${sb}</div></details>` : '') + (tf ? `<details class="popup-section popup-tif"><summary class="popup-section-title">TIF-funded projects (${r._tif.projects.length})</summary><div class="popup-section-body">${tf}</div></details>` : '') + (cd ? `<details class="popup-section popup-cdg"><summary class="popup-section-title">Community Development Grants (${r._cdg.awards.length})</summary><div class="popup-section-body">${cd}</div></details>` : '') + (tw ? `<details class="popup-section popup-tw"><summary class="popup-section-title">TIF Works training grants (${r._tw.projects.length})</summary><div class="popup-section-body">${tw}</div></details>` : '') + (nf ? `<details class="popup-section popup-nof"><summary class="popup-section-title">Neighborhood Opportunity Fund (${r._nof.projects.length})</summary><div class="popup-section-body">${nf}</div></details>` : '')],
      ['contracts', 'Contracts', 'Contracts', (sk ? `<details class="popup-section popup-stc"><summary class="popup-section-title">State contracts (Illinois) (${stcShown(r).length.toLocaleString()})</summary><div class="popup-section-body">${sk}</div></details>` : '') + (ua ? `<details class="popup-section popup-usasp"><summary class="popup-section-title">Federal contracts and grants (${r._usasp.n.toLocaleString()})</summary><div class="popup-section-body">${ua}</div></details>` : '') + (cf ? `<details class="popup-section popup-cert"><summary class="popup-section-title">Certified firm (City directory)${r._cert.firms.length > 1 ? ` (${r._cert.firms.length})` : ''}</summary><div class="popup-section-body">${cf}</div></details>` : '') + (cc ? `<details class="popup-section popup-cc"><summary class="popup-section-title">City of Chicago contracts (${r._contracts.n.toLocaleString()})</summary><div class="popup-section-body">${cc}</div></details>` : '') + (r._pay ? `<details class="popup-section popup-pay"><summary class="popup-section-title">City of Chicago payments (${money(r._pay.t)})</summary><div class="popup-section-body">${payFullHtml(r)}</div></details>` : '') + (ka ? `<details class="popup-section popup-ka"><summary class="popup-section-title">Cook County contracts (${r._award.n.toLocaleString()})</summary><div class="popup-section-body">${ka}</div></details>` : '') + (kp ? `<details class="popup-section popup-ka popup-ka-prov"><summary class="popup-section-title">Cook County contracts: possible match, not checked (${r._awardProv.n.toLocaleString()})</summary><div class="popup-section-body">${kp}</div></details>` : '') + (kc ? `<details class="popup-section popup-kc"><summary class="popup-section-title">Cook County bids (${r._county.n.toLocaleString()} solicitation${r._county.n > 1 ? 's' : ''})</summary><div class="popup-section-body">${kc}</div></details>` : '')],
    ].filter((g) => g[3]).sort((a, b) => ({ news: 1, db: 2 }[a[0]] || 0) - ({ news: 1, db: 2 }[b[0]] || 0));   // news after the public records, the licensed databases last
    const counts = { tax: (r._pta ? r._pta.projects.length : 0) + (r._taxex ? r._taxex.n : 0) + (r._irs ? r._irs.n : 0) + (r._parcels ? r._parcels.n : 0) + (r._cityland ? r._cityland.n : 0), lobby: (r._lobby ? r._lobby.years : 0) + (r._slob ? r._slob.ents.length : 0) + (r._pol ? r._pol.rc.length : 0) + (r._fedc ? r._fedc.rc.length : 0) + (r._fede ? r._fede.rc.length : 0) + (r._fedo ? r._fedo.rc.length : 0), db: (axd ? 1 : 0) + (mgd ? 1 : 0), lic: (axleOnly ? 0 : n) + (r._idfpr ? r._idfpr.n : 0), labor: (r._nlrb ? r._nlrb.petitions.length : 0) + (r._whd ? r._whd.cases.length : 0) + (r._warn ? r._warn.n : 0) + (r._lm20 ? r._lm20.n : 0) + (r._visa ? r._visa.n : 0) + idolCount(r) + (r._ihrc ? r._ihrc.n : 0),
      health: (r._env ? r._env.sites.reduce((a, k) => a + Object.values((ENV.sites[k] || {}).n || {}).reduce((x, y) => x + y, 0), 0) : 0) + (r._osha ? r._osha.insp.length : 0) + (r._nh ? r._nh.n : 0) + (r._ita ? r._ita.years : 0) + (r._iwcc ? r._iwcc.n : 0) + (r._bldg ? r._bldg.n + r._bldg.nc : 0) + (r._asb ? r._asb.n : 0) + (r._permits ? r._permits.n : 0) + (r._echo ? r._echo.n : 0) + (r._tri ? r._tri.n : 0) + (r._sr311 ? r._sr311.n : 0) + (r._sir ? r._sir.n : 0) + (r._food ? r._food.n : 0),
      news: r._news ? r._news.n : 0, grants: (r._sbif ? r._sbif.projects.length : 0) + (r._tif ? r._tif.projects.length : 0) + (r._cdg ? r._cdg.awards.length : 0) + (r._tw ? r._tw.projects.length : 0) + (r._nof ? r._nof.projects.length : 0) + (r._ppp ? r._ppp.n : 0) + (r._stg ? r._stg.n : 0) + (r._dca ? r._dca.n : 0) + (r._edge ? r._edge.n : 0),
      contracts: (r._contracts ? r._contracts.n : 0) + (r._county ? r._county.n : 0) + (r._award ? r._award.n : 0) + (r._awardProv && EDITOR ? r._awardProv.n : 0) + (r._cert ? r._cert.firms.length : 0) + (r._usasp ? r._usasp.n : 0) + (r._stc ? stcShown(r).length : 0) };
    if (open || !groups.length) return pubLine + groups.map((g) => (open && g[2] ? `<h2 class="popup-group-title">${g[2]}</h2>` : '') + g[3]).join('');
    // every group stays closed until its button is clicked (the choice is kept while the popup is redrawn)
    const cur = POPUP_CAT.get(idOf(r)) || '';
    return pubLine + `<div class="popup-cats" role="tablist" aria-label="Kinds of records">` + groups.map((g) => `<button type="button" class="pcat pcat-${g[0]}${g[0] === cur ? ' active' : ''}" role="tab" aria-selected="${g[0] === cur}" data-pcat="${g[0]}" title="${esc(g[2] || g[1])}">` +
        `<span class="pcat-icon" aria-hidden="true">${PCAT_ICON[g[0]]}</span><span class="pcat-label">${esc(g[1])}</span>${counts[g[0]] ? `<span class="pcat-n">${counts[g[0]].toLocaleString()}</span>` : ''}</button>`).join('') + '</div>' +
      groups.map((g) => `<div class="popup-cat-panel pcp-${g[0]}" role="tabpanel" data-ppanel="${g[0]}"${g[0] === cur ? '' : ' hidden'}>${g[3]}</div>`).join('');
  }
  function headerLines(r) {
    // compact: address and neighborhood on one line, sector and NAICS on the next
    const code = SECTOR_CODE[sectorOf(r)], hood = titleCase(r['NEIGHBORHOOD']);
    const v = r._naicsVersion || NAICS_VERSION;
    // the most detailed code there is: Data Axle's 8-digit code when it has one, with the full title (its industry, then the detail)
    const e8 = naics8(r);
    return `<div class="popup-addr">${esc(addrOf(r))}, ${esc(titleCaseName(r.CITY) || 'Chicago')}, ${esc(clean(r.STATE) || 'IL')} ${esc(clean(r['ZIP CODE']))}${hood ? ` <span class="popup-hood">&middot; ${esc(hood)}</span>` : ''}</div>
        <div class="popup-ind"><span class="popup-sector">${code ? `<span class="popup-sector-code">${esc(code.replace('-', '–'))}</span>` : ''}${esc(sectorOf(r))}</span>${r['NAICS CODE'] ? `<span class="popup-naics">${e8
          ? `NAICS ${esc(e8.code)} <small class="popup-naics-da">Data Axle</small> &middot; ${esc(industryOf(r))}`
          : `NAICS${v ? ' ' + esc(v) : ''} ${esc(clean(r['NAICS CODE']))} &middot; ${esc(clean(r['NAICS TITLE']))}`}</span>` : ''}</div>${empLine(r)}${licenseChips(r)}`;
  }
  // the number of employees, when there is one (the latest OSHA injury report, or the map team's correction)
  /* Establishment size in northeast Illinois by industry (IDES, Quarterly Census of Employment and Wages, 1st quarter 2025,
     Economic Development Region 4): jobs by the size of the workplace, [size class, establishments (null: suppressed), jobs].
     IDES's own grouping of sectors. An industry norm shown where no figure for the place itself is public. */
  const IDES_SIZE = { asOf: '1st quarter 2025', url: 'https://ides.illinois.gov/content/dam/soi/en/web/ides/labor_market_information/quarterly_censusofemploymentwagesqcew/edr4.pdf', g: {
    '11': ['agriculture, forestry, fishing and hunting', [[0, 478], [5, 506], [10, 666], [20, 856], [50, 611], [100, 593]]],
    '21-22': ['mining and utilities', [[0, 303], [5, 306], [10, 531], [20, 1257], [50, 1907], [100, 1839], [250, 1761], [500, 8521]]],
    '23': ['construction', [[0, 20080], [5, 14351], [10, 18884], [20, 30819], [50, 22440], [100, 23712], [250, 11778], [500, 7182]]],
    '31-33': ['manufacturing', [[0, 7152], [5, 10428], [10, 20990], [20, 48096], [50, 57081], [100, 83657], [250, 58729], [500, 87655]]],
    '42-49': ['wholesale and retail trade, transportation and warehousing', [[0, 42168], [5, 45272], [10, 73953], [20, 106561], [50, 113555], [100, 192121], [250, 104858], [500, 180138]]],
    '51, 54': ['information and professional and technical services', [[0, 34386], [5, 25428], [10, 33640], [20, 53648], [50, 52375], [100, 68248], [250, 35566], [500, 94190]]],
    '52, 53, 55': ['finance, insurance, real estate and management', [[0, 20690], [5, 21185], [10, 23783], [20, 33185], [50, 33537], [100, 56437], [250, 42738], [500, 105382]]],
    '56, 81': ['administrative support and other services', [[0, 32606], [5, 29318], [10, 37730], [20, 52332], [50, 46413], [100, 66585], [250, 53317], [500, 119923]]],
    '61': ['educational services', [[0, 2407], [5, 3316], [10, 6332], [20, 22724], [50, 35114], [100, 42003], [250, 45476], [500, 242898]]],
    '62': ['health care and social assistance', [[0, 20775], [5, 26019], [10, 37330], [20, 53953], [50, 51723], [100, 86133], [250, 55094], [500, 300541]]],
    '71-72': ['accommodation, food and entertainment', [[0, 14454], [5, 28407], [10, 65639], [20, 122698], [50, 72311], [100, 59141], [250, 34249], [500, 45827]]],
    '92': ['public administration', [[0, 343], [5, 646], [10, 1605], [20, 6646], [50, 10000], [100, 20102], [250, 15973], [500, 83414]]] } };
  const IDES_GROUP = { 11: '11', 21: '21-22', 22: '21-22', 23: '23', 31: '31-33', 32: '31-33', 33: '31-33', 42: '42-49', 44: '42-49', 45: '42-49', 48: '42-49', 49: '42-49',
    51: '51, 54', 54: '51, 54', 52: '52, 53, 55', 53: '52, 53, 55', 55: '52, 53, 55', 56: '56, 81', 81: '56, 81', 61: '61', 62: '62', 71: '71-72', 72: '71-72', 92: '92' };
  const SIZE_WORD = { 0: 'any size', 5: '5 or more employees', 10: '10 or more employees', 20: '20 or more employees', 50: '50 or more employees', 100: '100 or more employees', 250: '250 or more employees', 500: '500 or more employees' };
  // the industry norm for a place's sector: the size of workplace the middle job is at, and the share of jobs at places under 20
  function sizeNorm(r) {
    const g = IDES_GROUP[String(clean(r['NAICS CODE'])).slice(0, 2)]; const G = g && IDES_SIZE.g[g]; if (!G) return null;
    const rows = G[1], tot = rows.reduce((a, x) => a + x[1], 0); let cum = 0, mid = rows[0][0];
    for (const x of rows) { cum += x[1]; if (cum >= tot / 2) { mid = x[0]; break; } }
    const small = rows.filter((x) => x[0] < 20).reduce((a, x) => a + x[1], 0);
    return { title: G[0], mid, small: Math.round(100 * small / tot) };
  }
  // the best public figure for the people working here when no employee count is: a State incentive report, a PPP loan, FMCSA drivers
  function empEstimate(r) {
    const rep = r._dca && r._dca.latest && r._dca.latest.find((p) => p.now && p.now[1]);
    if (rep) return { n: Math.round(rep.now[1]), word: 'full-time employees', src: `DCEO Corporate Accountability report, ${rep.y}` };
    const loan = r._ppp && r._ppp.loans.filter((x) => x[4]).sort((a, b) => String(b[0]).localeCompare(String(a[0])))[0];
    if (loan) return { n: loan[4], word: 'jobs', src: `reported on a Paycheck Protection Program loan, ${String(loan[0]).slice(0, 4)}` };
    if (r._mc && r._mc.dr) return { n: r._mc.dr, word: 'drivers', src: 'FMCSA motor carrier registration', atLeast: true };
    return null;
  }
  function empLine(r) {
    const n = +String(r.EMPLOYEES == null ? '' : r.EMPLOYEES).replace(/,/g, '');
    if (clean(r.EMPLOYEES) !== '' && isFinite(n)) {
      const src = r._orig && 'EMPLOYEES' in r._orig ? 'map team' : r._empYear ? `OSHA injury report, ${r._empYear}` : '';
      return `<div class="popup-emp"><b>${n.toLocaleString()}</b> employee${n === 1 ? '' : 's'}${src ? ` <small>(${esc(src)})</small>` : ''}</div>`;
    }
    const e = empEstimate(r);
    if (e) return `<div class="popup-emp">${e.atLeast ? 'At least ' : 'About '}<b>${e.n.toLocaleString()}</b> ${esc(e.word)} <small>(${esc(e.src)}; an estimate of the people working here)</small></div>`;
    const s = sizeNorm(r); if (!s) return '';
    return `<div class="popup-emp popup-emp-norm"><small>No public count of employees here. In northeast Illinois, at least half of ${esc(s.title)} jobs are at workplaces with ${esc(SIZE_WORD[s.mid])}, and ${s.small}% are at workplaces with fewer than 20 (<a href="${esc(IDES_SIZE.url)}" target="_blank" rel="noopener">IDES</a>, ${esc(IDES_SIZE.asOf)}): an industry norm, not this place's count.</small></div>`;
  }
  // ---- Contact box: phone, email, website and social links found for the business.
  //      Each item carries a confidence: verified (checked by an administrator), or high / medium / low from web research.
  const CONTACT_FIELDS = [
    ['phone', 'Phone', '&#9742;'], ['email', 'Email', '&#9993;'], ['website', 'Website', '&#127760;'],
    ['facebook', 'Facebook', 'f'], ['instagram', 'Instagram', '&#9673;'], ['tiktok', 'TikTok', '&#9835;'], ['x', 'X', 'X'],
    ['linkedin', 'LinkedIn', 'in'], ['youtube', 'YouTube', '&#9654;'], ['yelp', 'Yelp', '&#9733;'], ['google_maps', 'Google Maps', '&#128205;'], ['other', 'Other link', '&#128279;']];
  const FIELD_INFO = Object.fromEntries(CONTACT_FIELDS.map(([f, label, icon]) => [f, { label, icon }]));
  const CONF_LABEL = { verified: 'Verified', high: 'High', medium: 'Medium', low: 'Low' };
  // How a team member confirmed an item from a public source (keep in step with CONTACT_HOW in admin/lib.php)
  const CONTACT_HOW = { google_search: 'Google search', google_maps: 'Google Maps / Business Profile', website: "The business's website",
    social: "The business's social media", directory: 'Online directory (Yelp, BBB, chamber)', il_sos: 'Secretary of State Business Entity Search', gov_records: 'Government record',
    phone: 'Phone call', text: 'Text message', email: 'E-mail', walk_in: 'Walk-in visit', sign: 'Sign or storefront', other: 'Other public source' };
  const hostOf = (u) => String(u).replace(/^https?:\/\/(www\.)?/i, '').split(/[/?#]/)[0];
  // The source line under each contact item, so every published item says where it came from
  function contactCite(it) {
    const url = safeUrl(it.source || ''), link = url ? ` <a href="${esc(url)}" target="_blank" rel="noopener nofollow">${esc(hostOf(url))}</a>` : '';
    if (it.how) return `Confirmed by the map team: ${esc((CONTACT_HOW[it.how] || it.how).replace(/^The business's/, "the business's"))}${it.confirmed ? ', ' + esc(it.confirmed) : ''}${link ? ' &middot;' + link : ''}`;
    if (it.howText) return `Verified by the map team: ${esc(it.howText)}${link ? ' &middot;' + link : ''}`;
    if (url) return `Found on${link}`;
    if (it.source) return `From ${esc(it.source)}`;
    return it.confidence === 'verified' ? 'Checked by the map team' : '';
  }
  let EDITOR = null;   // set when a signed-in Administrator or Team member is viewing: {name, csrf, admin, verify}
                       //  (admin: may merge records and make them inactive; verify: may confirm Data Axle and Mergent data for the public)
  const REC = new Map();   // site id -> business record, for re-drawing a popup's contact box after an edit
  function contactKey(r) {
    const ids = splitList(r.all_site_ids); if (!ids.length) ids.push(idOf(r));
    return ids.find((id) => CONTACTS[id]) || idOf(r);
  }
  function contactsFor(r) {
    let c = CONTACTS[contactKey(r)];
    if (c && !Array.isArray(c.items)) {
      // older format: {phone: [..], website: [..], note, checked}
      const items = [];
      CONTACT_FIELDS.forEach(([f]) => (c[f] || []).forEach((v) => items.push({ field: f, value: v, confidence: 'verified', source: '' })));
      c = { items, note: c.note || '', checked: c.checked || '', edited: true };
    }
    // Data Axle's phone, website and social links are added to what research found, unless an administrator has
    // already edited this business's contacts (then their list stands as saved)
    const ax = [...(AXLE_CONTACTS[idOf(r)] || []).map((x) => [x[0], x[1], 'Data Axle']), ...(MERGENT_CONTACTS[idOf(r)] || []).map((x) => [x[0], x[1], 'Mergent'])];
    if (!ax.length || (c && c.edited)) return c || null;
    const items = c ? c.items.map((it) => Object.assign({}, it)) : [];
    const have = new Map(items.map((it) => [it.field + '|' + contactNorm(it.field, it.value), it]));
    ax.forEach(([field, value, source]) => {
      const k = field + '|' + contactNorm(field, value), same = have.get(k);
      // web research found it and a business database lists it too: no longer an unconfirmed lead
      if (same) { if (same.confidence === 'medium' || same.confidence === 'low') { same.confidence = 'high'; same.source = source; } return; }
      if (FIELD_INFO[field]) { const it = { field, value, confidence: 'high', source }; have.set(k, it); items.push(it); }
    });
    const order = Object.fromEntries(CONTACT_FIELDS.map(([f], i) => [f, i]));
    items.sort((a, b) => (order[a.field] ?? 99) - (order[b.field] ?? 99));
    return { items, note: c ? c.note || '' : '', checked: (c && c.checked) || (AXLE && AXLE.imported) || (MERGENT && MERGENT.imported) || '' };
  }
  const contactNorm = (f, v) => (f === 'phone' ? String(v).replace(/\D/g, '').slice(-10)
    : String(v).toLowerCase().replace(/^https?:\/\/(www\.)?/, '').replace(/\/+$/, ''));
  const safeUrl = (u) => (/^https?:\/\//i.test(u) ? u : '');
  function contactLabel(field, value) {
    if (field === 'website' || field === 'other') return value.replace(/^https?:\/\/(www\.)?/i, '').replace(/\/$/, '');
    if (['facebook', 'instagram', 'tiktok', 'x', 'youtube', 'linkedin'].includes(field)) {
      const path = value.replace(/^https?:\/\/[^/]+\/?/i, '').replace(/[?#].*$/, '').replace(/\/$/, '');
      let last = path.split('/').filter(Boolean).pop() || '';
      try { last = decodeURIComponent(last); } catch (e) { /* keep as is */ }
      return last && last.length < 40 && !/^\d+$/.test(last) && !/^(profile\.php|pages|company|channel|biz)$/i.test(last)
        ? (field === 'linkedin' || field === 'facebook' ? last : '@' + last.replace(/^@/, '')) : FIELD_INFO[field].label;
    }
    return FIELD_INFO[field].label;
  }
  function contactHtml(r, opts = {}) {
    const id = idOf(r); REC.set(id, r);
    const c = contactsFor(r);
    const canEdit = EDITOR && !opts.print;
    const nMore = opts.print ? 0 : moreContacts(r).reduce((n, g) => n + g.items.length, 0);
    if ((!c || (!c.items.length && !c.note)) && !canEdit && !nMore) return '';
    const items = (c ? c.items : []).filter((it) => FIELD_INFO[it.field]);
    const rows = items.map((it) => {
      const f = it.field, v = it.value, info = FIELD_INFO[f];
      const href = f === 'phone' ? 'tel:+1' + v.replace(/\D/g, '').replace(/^1(?=\d{10}$)/, '') : f === 'email' ? 'mailto:' + v : safeUrl(v);
      const text = f === 'phone' || f === 'email' ? v : contactLabel(f, v);
      const conf = it.confidence || 'verified';
      const badge = conf === 'medium' || conf === 'low'
        ? ` <span class="contact-conf conf-${conf}" title="Found by web research${it.source ? ' on ' + esc(it.source.replace(/^https?:\/\/(www\.)?/, '').split('/')[0]) : ''}; not yet checked by the map team">${conf} confidence</span>` : '';
      return `<li class="contact-${f}"><span class="contact-icon" aria-hidden="true">${info.icon}</span><span class="contact-kind">${esc(info.label)}</span><span class="contact-val">${href
        ? `<a href="${esc(href)}"${f === 'phone' || f === 'email' ? '' : ' target="_blank" rel="noopener nofollow"'}>${esc(text)}</a>` : esc(text)}${badge}${(() => { const ct = contactCite(it); return ct ? `<span class="contact-cite">${ct}</span>` : ''; })()}</span></li>`;
    });
    const unsure = items.some((it) => it.confidence === 'medium' || it.confidence === 'low');
    return `<div class="popup-contact" data-contact-for="${esc(id)}"><div class="popup-contact-head"><span class="popup-contact-title">Contact</span>${canEdit ? `<span class="popup-contact-tools"><button type="button" class="ce-small" data-action="edit-contacts" data-site-id="${esc(id)}" data-add="1">+ Add</button>${rows.length || (c && c.note) ? `<button type="button" class="ce-small" data-action="edit-contacts" data-site-id="${esc(id)}">&#9998; Edit</button>` : ''}</span>` : ''}</div>
      ${rows.length ? `<ul>${rows.join('')}</ul>` : (canEdit ? '<div class="popup-contact-note">No contact details yet.</div>' : '')}
      ${c && c.note ? `<div class="popup-contact-note">${esc(c.note)}</div>` : ''}
      ${unsure ? '<div class="popup-contact-date">Items marked medium or low confidence were found by web research and haven\'t been checked yet.</div>' : ''}
      ${c && c.checked ? `<div class="popup-contact-date">Contact details updated ${esc(c.checked)}</div>` : ''}
      ${nMore ? `<button type="button" class="contact-more-btn" data-action="more-contacts" data-site-id="${esc(id)}">More contact information (${nMore})</button>` : ''}</div>`;
  }

  // ---- More contact information: everything Data Axle and Mergent have that the popup doesn't show
  //      (fax and toll-free numbers, mailing addresses, people with their titles, direct phones and emails)
  function moreContacts(r) {
    const groups = [];
    if (r._axle && r._axle.more && r._axle.more.length) groups.push({ source: 'Data Axle', items: r._axle.more });
    if (r._mergent && r._mergent.more && r._mergent.more.length) groups.push({ source: 'Mergent (Dun & Bradstreet)', items: r._mergent.more });
    return groups;
  }
  function openMoreContacts(r) {
    let d = document.getElementById('gl-more');
    if (!d) {
      d = document.createElement('dialog'); d.id = 'gl-more'; d.className = 'gl-modal gl-more';
      d.addEventListener('click', (e) => { if (e.target === d || e.target.closest('[data-more-close]')) d.close(); });
      document.body.appendChild(d);
    }
    const tel = (p) => `<a href="tel:+1${esc(String(p).replace(/\D/g, '').slice(-10))}">${esc(p)}</a>`;
    const line = (it) => {
      if (it.kind === 'person') return `<li><b>${esc(it.value)}</b>${it.label && it.label !== 'Contact' ? `<span class="more-role">${esc(it.label)}</span>` : ''}
        ${it.phone ? `<div>&#9742; ${tel(it.phone)}</div>` : ''}${it.email ? `<div>&#9993; <a href="mailto:${esc(it.email)}">${esc(it.email)}</a></div>` : ''}</li>`;
      const v = it.kind === 'phone' ? tel(it.value) : it.kind === 'address'
        ? `<a href="https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(it.value)}" target="_blank" rel="noopener">${esc(it.value)}</a>` : esc(it.value);
      return `<li><span class="more-role">${esc(it.label)}</span> ${v}</li>`;
    };
    d.innerHTML = `<div class="gl-modal-inner"><button type="button" class="gl-modal-close" data-more-close aria-label="Close">&times;</button>
      <h2 class="more-title">More contact information</h2><p class="more-sub">${esc(nameOf(r))} &middot; ${esc(addrOf(r))}</p>
      ${moreContacts(r).map((g) => {
        const people = g.items.filter((x) => x.kind === 'person'), other = g.items.filter((x) => x.kind !== 'person');
        return `<section class="more-group"><h3>From ${esc(g.source)}</h3>${other.length ? `<ul class="more-list">${other.map(line).join('')}</ul>` : ''}
          ${people.length ? `<h4>People (${people.length})</h4><ul class="more-list more-people">${people.map(line).join('')}</ul>` : ''}</section>`;
      }).join('')}
      <p class="more-note">Listed by commercial business databases; names, titles and numbers may be out of date.</p></div>`;
    d.showModal();
  }
  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-action="more-contacts"]'); if (!b) return;
    e.preventDefault(); const r = REC.get(b.dataset.siteId); if (r) openMoreContacts(r);
  });

  // ---- Business details editor (administrators): corrects name, address and type of business.
  //      Saved to data/overrides.json; the page then reloads so the map's colors, filters and counts follow the change.
  const SECTOR_BY_2 = {};
  Object.entries(SECTOR_CODE).forEach(([name, code]) => {
    const [a, b] = code.split('-').map(Number);
    for (let n = a; n <= (b || a); n++) SECTOR_BY_2[String(n)] = name;
  });
  // Every 3- to 6-digit NAICS code with its title, grouped by sector (data/naics_codes.json; key = the sector's first 2 digits)
  let NAICS = null;
  async function naicsCodes() {
    if (NAICS) return NAICS;
    try { const res = await fetch('data/naics_codes.json'); NAICS = res.ok ? await res.json() : {}; } catch (e) { NAICS = {}; }
    return NAICS;
  }
  const groupOf = (two) => (SECTOR_BY_2[two] ? SECTOR_CODE[SECTOR_BY_2[two]].split('-')[0] : '');
  function bizDialog() {
    let d = document.getElementById('gl-biz-editor');
    if (d) return d;
    d = document.createElement('dialog'); d.id = 'gl-biz-editor'; d.className = 'gl-modal gl-biz-editor';
    d.addEventListener('keydown', (e) => e.stopPropagation());
    d.addEventListener('click', (e) => { if (e.target === d) d.close(); });
    document.body.appendChild(d);
    return d;
  }
  const NAICS_FIELDS = ['NAICS 2-DIGIT', 'NAICS TITLE', 'NAICS CODE'];
  async function openBusinessEditor(id) {
    const r = REC.get(id); if (!r || !EDITOR) return;
    await ensureDetail(r);   // the license fields it edits
    const codes = await naicsCodes();
    const city = (f) => (r._orig && f in r._orig ? r._orig[f] : r[f]) || '';
    const d = bizDialog();
    const curCode = clean(r['NAICS CODE']), curTitle = clean(r['NAICS TITLE']);
    const field = ([f, label]) => {
      const cur = r[f] || '', was = city(f), changed = r._orig && f in r._orig;
      const note = (text) => (changed ? `<small>Source data: ${esc(text)}</small>` : '');
      if (f === 'NAICS 2-DIGIT') {
        const g = groupOf(String(cur).slice(0, 2)) || groupOf(curCode.slice(0, 2));
        return `<label class="be-field be-sector-field"><span>${esc(label)}</span><select data-f="${f}"><option value="">Unclassified (no sector)</option>${
          SECTOR_ORDER.filter((n) => SECTOR_CODE[n]).map((n) => { const v = SECTOR_CODE[n].split('-')[0]; return `<option value="${v}"${v === g ? ' selected' : ''}>${esc(sectorLabel(n))}</option>`; }).join('')
        }</select>${note(was ? `${was} ${SECTOR_BY_2[was] || ''}` : 'Unclassified')}</label>`;
      }
      if (f === 'NAICS TITLE') return `<label class="be-field be-title-field"><span>${esc(label)}</span><select data-f="${f}"></select>${note(was || '(blank)')}</label>`;
      if (f === 'NAICS CODE') return `<label class="be-field"><span>${esc(label)}</span><input data-f="${f}" value="${esc(cur)}" readonly tabindex="-1" class="be-readonly" title="Set by the NAICS title">${note(was || '(blank)')}</label>`;
      let input;
      if (f === 'NEIGHBORHOOD') input = `<select data-f="${f}">${[...new Set(['LITTLE VILLAGE', 'NORTH LAWNDALE', ...ALL_ROWS.map((x) => String(x.NEIGHBORHOOD || '').toUpperCase()).filter(Boolean), String(cur || '').toUpperCase()].filter(Boolean))].sort().map((n) => `<option value="${esc(n)}"${n === String(cur || '').toUpperCase() ? ' selected' : ''}>${esc(titleCase(n))}</option>`).join('')}</select>`;
      else if (f === 'REVIEW NOTE' || f.startsWith('multiple_') || f === 'other_names') input = `<textarea data-f="${f}" rows="2" maxlength="400">${esc(cur)}</textarea>`;
      else input = `<input data-f="${f}" value="${esc(cur)}" maxlength="400"${['LATITUDE', 'LONGITUDE', 'WARD', 'PRECINCT', 'POLICE DISTRICT', 'COMMUNITY AREA', 'ZIP CODE'].includes(f) ? ' inputmode="decimal"' : f === 'EMPLOYEES' ? ' inputmode="numeric"' : ''}>`;
      return `<label class="be-field"><span>${esc(label)}</span>${input}${note(was || '(blank)')}</label>`;
    };
    d.innerHTML = `<form method="dialog" class="gl-modal-inner be-form">
      <button type="button" class="gl-modal-close" data-be="cancel" aria-label="Close">&times;</button>
      <h2>Edit business information</h2>
      <p class="be-help">${esc(nameOf(r))} &middot; ${esc(addrOf(r))}<br>Correct the business's name, type of business and location. Corrections are kept when the data is updated; "Use source data" undoes all of them for this business. The records from the data sources themselves (licenses, grants, contracts, inspections, petitions and the like) can't be changed here.</p>
      ${EDIT_GROUPS.map(([title, open, fields], gi) => {
        const n = fields.filter(([f]) => r._orig && f in r._orig).length;
        return `<details class="be-group"${open || n ? ' open' : ''}><summary>${esc(title)}${n ? ` <span class="be-count">${n} corrected</span>` : ''}</summary>
          ${gi === 0 ? `<p class="be-help">Search for the type of business, or choose the sector and then the NAICS title. Titles are listed from broad (3-digit) to specific (6-digit); the NAICS code follows the title.</p>
            <div class="be-search"><label class="be-field"><span>Search NAICS titles and codes</span>
              <input type="search" class="be-search-input" placeholder="e.g. restaurant, auto repair, 8111" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="be-search-results" aria-autocomplete="list"></label>
              <ul class="be-search-results" id="be-search-results" role="listbox" hidden></ul></div>` : ''}
          <div class="be-grid">${fields.map(field).join('')}</div></details>`;
      }).join('')}
      <div class="ce-msg" role="status"></div>
      <div class="ce-actions"><button type="button" class="ctc-3d-btn" data-be="save">Save</button><button type="button" class="ctc-3d-btn" data-be="cancel">Cancel</button>
        ${r._orig ? '<button type="button" class="ctc-3d-btn be-reset" data-be="reset">Use source data</button>' : ''}</div>
    </form>`;
    d.dataset.siteId = id;
    const secSel = d.querySelector('[data-f="NAICS 2-DIGIT"]'), titleSel = d.querySelector('[data-f="NAICS TITLE"]'), codeOut = d.querySelector('[data-f="NAICS CODE"]');
    // titles offered = the 3- to 6-digit codes in the chosen sector; a current code not in the list (e.g. 2-digit) is kept as its own choice
    const fillTitles = (selected) => {
      const list = codes[secSel.value] || [];
      const known = list.some(([c]) => c === selected);
      const keepCurrent = selected && !known && selected === curCode && groupOf(curCode.slice(0, 2)) === secSel.value;
      titleSel.innerHTML = `<option value="">${secSel.value ? '— Choose a NAICS title —' : '(no sector)'}</option>` +
        (keepCurrent ? `<option value="${esc(curCode)}" data-title="${esc(curTitle)}" selected>${esc(curTitle || 'Current classification')} (current code ${esc(curCode)})</option>` : '') +
        list.map(([c, t]) => `<option value="${c}" data-title="${esc(t)}"${c === selected ? ' selected' : ''}>${'\u2003'.repeat(c.length - 3)}${esc(t)} (${c})</option>`).join('');
      titleSel.disabled = !secSel.value;
      codeOut.value = titleSel.value;
    };
    fillTitles(curCode);
    const clearMsg = () => { const m = d.querySelector('.ce-msg'); m.textContent = ''; m.className = 'ce-msg'; };
    secSel.addEventListener('change', () => { fillTitles(''); clearMsg(); });
    titleSel.addEventListener('change', () => { codeOut.value = titleSel.value; clearMsg(); });
    // search every NAICS title (all sectors, 3 to 6 digits) by words or by code; picking a result sets sector, title and code
    const searchIn = d.querySelector('.be-search-input'), results = d.querySelector('.be-search-results');
    const all = Object.entries(codes).flatMap(([g, list]) => list.map(([c, t]) => ({ g, c, t, low: t.toLowerCase() })));
    let hits = [], active = -1;
    const show = (open) => { results.hidden = !open; searchIn.setAttribute('aria-expanded', open); };
    const render = () => {
      results.innerHTML = hits.length ? hits.map((h, i) => `<li role="option" id="be-hit-${i}" data-i="${i}"${i === active ? ' aria-selected="true" class="active"' : ''}>
          <span class="be-hit-title">${esc(h.t)}</span><span class="be-hit-meta">${h.c} &middot; ${esc(sectorLabel(SECTOR_BY_2[h.g] || ''))}</span></li>`).join('')
        : '<li class="be-hit-none">No NAICS title matches. Try a shorter word.</li>';
      searchIn.setAttribute('aria-activedescendant', active >= 0 ? `be-hit-${active}` : '');
      results.querySelector('.active')?.scrollIntoView({ block: 'nearest' });
    };
    const search = () => {
      const q = searchIn.value.trim().toLowerCase();
      if (q.length < 2) { hits = []; show(false); return; }
      const words = q.split(/\s+/);
      hits = /^\d+$/.test(q) ? all.filter((h) => h.c.startsWith(q))
        : all.filter((h) => words.every((w) => h.low.includes(w)))
          .sort((a, b) => (b.low.startsWith(words[0]) - a.low.startsWith(words[0])) || a.t.length - b.t.length);
      hits = hits.slice(0, 40); active = hits.length ? 0 : -1; render(); show(true);
    };
    const pick = (h) => {
      secSel.value = h.g; fillTitles(h.c); clearMsg();
      searchIn.value = ''; hits = []; show(false); titleSel.focus();
    };
    searchIn.addEventListener('input', search);
    searchIn.addEventListener('keydown', (e) => {
      if (results.hidden || !hits.length) return;
      if (e.key === 'ArrowDown') { active = (active + 1) % hits.length; render(); e.preventDefault(); }
      else if (e.key === 'ArrowUp') { active = (active - 1 + hits.length) % hits.length; render(); e.preventDefault(); }
      else if (e.key === 'Enter') { pick(hits[active]); e.preventDefault(); }
      else if (e.key === 'Escape') { show(false); e.preventDefault(); }
    });
    results.addEventListener('mousedown', (e) => { const li = e.target.closest('[data-i]'); if (li) { e.preventDefault(); pick(hits[+li.dataset.i]); } });
    searchIn.addEventListener('blur', () => setTimeout(() => { if (document.activeElement !== searchIn) show(false); }, 150));
    d.showModal();
    searchIn.focus();
  }
  async function saveBusiness(d, reset) {
    const id = d.dataset.siteId, r = REC.get(id), msg = d.querySelector('.ce-msg');
    const city = (f) => String((r._orig && f in r._orig ? r._orig[f] : r[f]) || '').trim();
    const fields = {};
    const fail = (t) => { msg.textContent = t; msg.className = 'ce-msg ce-err'; };
    if (!reset) {
      d.querySelectorAll('[data-f]').forEach((el) => {
        const f = el.dataset.f, v = el.value.trim(), was = city(f);
        if (NAICS_FIELDS.includes(f)) return;
        if (v !== was) fields[f] = v === '' ? '__clear__' : v;
      });
      // business type: sector + title (which carries the code)
      const sec = d.querySelector('[data-f="NAICS 2-DIGIT"]').value, opt = d.querySelector('[data-f="NAICS TITLE"]').selectedOptions[0];
      const code = opt ? opt.value : '', title = opt && opt.value ? opt.dataset.title : '';
      if (sec && !code) return fail('Choose a NAICS title for this sector, or choose "Unclassified".');
      if (!sec) {
        if (city('NAICS CODE')) fields['NAICS CODE'] = '__clear__';
        if (city('NAICS TITLE')) fields['NAICS TITLE'] = '__clear__';
        if (city('NAICS 2-DIGIT') || city('NAICS SECTOR')) fields['NAICS 2-DIGIT'] = '__clear__';
      } else if (code !== city('NAICS CODE')) {
        fields['NAICS CODE'] = code; fields['NAICS TITLE'] = title;
      }
    }
    msg.textContent = 'Saving…'; msg.className = 'ce-msg';
    try {
      const res = await fetch('admin/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'save_business', id: overrideKey(r), name: nameOf(r), fields, csrf: EDITOR.csrf }) });
      const out = await res.json().catch(() => ({ error: 'The server sent an unexpected reply.' }));
      if (!res.ok || !out.ok) { msg.textContent = out.error || 'Could not save.'; msg.className = 'ce-msg ce-err'; return; }
      // the correction goes on the record where it is: the map keeps its place, zoom, filters and open popup
      const key = overrideKey(r);
      if (out.record && out.record.fields && Object.keys(out.record.fields).length) OVERRIDES[key] = out.record; else delete OVERRIDES[key];
      reapplyOverride(r);
      const ev = new CustomEvent('gl:record-updated', { detail: { id }, cancelable: true });
      document.dispatchEvent(ev);
      if (ev.defaultPrevented) { d.close(); return; }
      msg.textContent = 'Saved. Updating the page…';   // a page that can't update a record in place reloads, with it open
      const u = new URL(location.href); u.searchParams.set('focus', id); keepView(); location.href = u.toString();
    } catch (e) { msg.textContent = 'Could not reach the server. Check your connection and try again.'; msg.className = 'ce-msg ce-err'; }
  }
  document.addEventListener('click', (e) => {
    const open = e.target.closest('[data-action="edit-business"]');
    if (open && EDITOR) { e.preventDefault(); openBusinessEditor(open.dataset.siteId); return; }
    const b = e.target.closest('[data-be]'); if (!b) return;
    const d = b.closest('dialog');
    if (b.dataset.be === 'cancel') d.close();
    else if (b.dataset.be === 'save') saveBusiness(d, false);
    else if (b.dataset.be === 'reset') saveBusiness(d, true);
  });

  // ---- In-popup editor for signed-in administrators (saves through admin/api.php)
  async function loadEditor() {
    try {
      const res = await fetch('admin/api.php?action=me', { credentials: 'same-origin', cache: 'no-store' });
      if (!res.ok) return;
      const me = await res.json();
      if (me && me.canEditContacts) EDITOR = { name: me.user.name, csrf: me.csrf, admin: !!me.admin, verify: !!me.canVerify };
      if (me && me.user) showSignedIn(me);
    } catch (e) { /* no admin folder, or not signed in: no editing */ }
  }
  // Banner: "Sign in" for visitors; for a signed-in person, their name (opens the admin pages) and Sign out
  // Banner for a signed-in person: an "Update data" button and an admin menu with everything needed to run the site
  function showSignedIn(me) {
    const a = document.getElementById('banner-auth'); if (!a) return;
    const page = /list\.html/.test(location.pathname) ? 'list' : 'map';
    const isAdmin = me.user.role === 'Administrator';
    const upd = document.createElement('a');
    upd.href = isAdmin ? 'admin/sources.php' : 'admin/update.php'; upd.className = 'banner-update'; upd.title = isAdmin ? 'Data Updates: every data source, its last update and a new one' : 'Download the latest City license data and publish it';
    upd.setAttribute('aria-label', 'Update data');
    upd.innerHTML = '&#10227;<span class="ba-label"> Update data</span>';
    const wrap = document.createElement('div'); wrap.className = 'banner-admin';
    const items = [
      isAdmin ? ['admin/sources.php', '&#10227;', 'Update data', 'Every data source: download, review and publish updates (City licenses included)'] : ['admin/update.php', '&#10227;', 'Update data', 'Download new City data, review changes, publish'],
      ['admin/contacts.php', '&#9742;', 'Contacts', 'Phone, email and web links that need checking'],
      [(page === 'map' ? '' : 'map.html') + '#activity-review', '&#9203;', 'Activity review', 'Places with no current license and no records in 24 months: still active?'],
      ...(isAdmin ? [['admin/mergent.php', '&#9745;', 'Mergent review', 'Add or skip establishments that Mergent lists but the map doesn\'t'],
        ['admin/merge.php', '&#8644;', 'Merge records', 'Combine listings of the same business from different sources, or undo a merge'],
        ['admin/users.php', '&#128101;', 'People', 'Add people, reset passwords, activity log']] : []),
      ['admin/account.php', '&#128100;', 'My account', 'Change your name or password'],
    ];
    wrap.innerHTML = `<button type="button" class="banner-admin-btn" aria-haspopup="true" aria-expanded="false" title="Signed in as ${esc(me.user.name)} (${esc(me.user.role)})">
        &#128100;<span class="ba-label"> ${esc(me.user.name.split(' ')[0])}</span> &#9662;</button>
      <div class="banner-admin-menu" role="menu" hidden>
        <div class="bam-who">Signed in as <b>${esc(me.user.name)}</b><br><span>${esc(me.user.role)}</span></div>
        ${items.map(([href, icon, label, help]) => `<a role="menuitem" href="${href}"><span class="bam-icon" aria-hidden="true">${icon}</span><span><b>${label}</b><small>${help}</small></span></a>`).join('')}
        <div class="bam-tip">To correct a business or its contacts, open it on the map or in the A&ndash;Z directory and use <b>&#9998; Edit</b> at the top of its popup, or <b>+ Add</b> and <b>&#9998; Edit</b> in its Contact box.</div>
        <form method="post" action="admin/update.php?next=${page}" class="bam-signout"><input type="hidden" name="csrf" value="${esc(me.csrf)}"><input type="hidden" name="action" value="logout">
          <button type="submit" role="menuitem">&#9099; Sign out</button></form>
      </div>`;
    a.replaceWith(upd, wrap);
    const btn = wrap.querySelector('.banner-admin-btn'), menu = wrap.querySelector('.banner-admin-menu');
    // signing out: the copy of this person's data kept in the browser goes first (see cacheDb)
    const out = wrap.querySelector('.bam-signout');
    out.addEventListener('submit', (e) => { if (out._cleared) return; e.preventDefault(); out._cleared = true;
      Promise.race([cacheClear(), new Promise((ok) => setTimeout(ok, 1500))]).then(() => out.submit()); });
    const setOpen = (open) => { menu.hidden = !open; btn.setAttribute('aria-expanded', open); if (open) menu.querySelector('a')?.focus(); };
    btn.addEventListener('click', (e) => { e.stopPropagation(); setOpen(menu.hidden); });
    document.addEventListener('click', (e) => { if (!wrap.contains(e.target)) setOpen(false); });
    wrap.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') { setOpen(false); btn.focus(); }
      if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && !menu.hidden) {
        const links = [...menu.querySelectorAll('[role="menuitem"]')], i = links.indexOf(document.activeElement);
        links[(i + (e.key === 'ArrowDown' ? 1 : -1) + links.length) % links.length].focus(); e.preventDefault();
      }
    });
  }
  // what to type, by kind of contact item
  const CE_PH = { phone: '(773) 555-1234', email: 'name@business.com', website: 'https://www.business.com', facebook: 'https://www.facebook.com/…',
    instagram: 'https://www.instagram.com/…', tiktok: 'https://www.tiktok.com/@…', x: 'https://x.com/…', linkedin: 'https://www.linkedin.com/company/…',
    youtube: 'https://www.youtube.com/@…', yelp: 'https://www.yelp.com/biz/…', google_maps: 'https://maps.app.goo.gl/…', other: 'https://…', any: '(773) 555-1234, name@business.com or https://…' };
  // the kinds offered as one-click "Add" buttons in the editor (the rest are in each row's list)
  const CE_QUICK = [['phone', 'Phone'], ['email', 'Email'], ['website', 'Website'], ['facebook', 'Facebook'], ['instagram', 'Instagram'], ['other', 'Other link']];
  function editorRow(it) {
    const opt = (o, sel) => Object.entries(o).map(([k, v]) => `<option value="${k}"${k === sel ? ' selected' : ''}>${esc(v)}</option>`).join('');
    const src = it.source || '', how = it.how || '';
    return `<div class="ce-row" data-confirmed="${esc(it.confirmed || '')}" data-how="${esc(how)}">
      <select class="ce-field" aria-label="Type">${opt(Object.fromEntries(CONTACT_FIELDS.map(([f, l]) => [f, l])), it.field || 'phone')}</select>
      <input class="ce-value" value="${esc(it.value || '')}" aria-label="Value" placeholder="${esc(CE_PH[it.field] || CE_PH.any)}">
      <select class="ce-conf" aria-label="Confidence">${opt(CONF_LABEL, it.confidence || 'verified')}</select>
      <button type="button" class="ce-del" title="Remove this item" aria-label="Remove this item">&times;</button>
      <div class="ce-how-line"><label>Confirmed by <select class="ce-how" aria-label="How this was confirmed"><option value="">Not yet</option>${opt(CONTACT_HOW, how)}</select></label>
        <input class="ce-src" value="${esc(src)}" data-orig="${esc(it.value || '')}" data-orig-src="${esc(src)}" aria-label="Source" placeholder="Link to the source (optional)"></div>
      ${src && !safeUrl(src) && !how ? `<div class="ce-srcline">from ${esc(src)}: confirm it from a public source to show it to the public</div>` : ''}
    </div>`;
  }
  // a new item: at the top of the list when picked from the Add buttons, so it shows without scrolling
  function addRow(box, field, top) {
    const rows = box.querySelector('.ce-rows'); if (!rows) return;
    rows.insertAdjacentHTML(top ? 'afterbegin' : 'beforeend', editorRow(field ? { field } : {}));
    const row = top ? rows.firstElementChild : rows.lastElementChild;
    row.classList.add('ce-new'); row.querySelector('.ce-value').focus(); row.scrollIntoView({ block: 'nearest' });
    resized(box);
  }
  async function openEditor(box, id, addField) {
    const r = REC.get(id); if (!r) return;
    const c = contactsFor(r) || { items: [], note: '' };
    let research = null;
    try { const res = await fetch('admin/api.php?action=contact&id=' + encodeURIComponent(contactKey(r)), { credentials: 'same-origin' }); if (res.ok) research = (await res.json()).research; } catch (e) { /* notes are optional */ }
    box.classList.add('editing');
    box.innerHTML = `<div class="popup-contact-head"><span class="popup-contact-title">Edit contact details</span></div>
      ${research && research.status_note ? `<div class="ce-research">Research note: ${esc(research.status_note)}</div>` : ''}
      <div class="ce-addbar" role="group" aria-label="Add a contact item"><span>Add:</span>${CE_QUICK.map(([f, l]) => `<button type="button" class="ce-small ce-quick" data-ce="add" data-field="${f}">+ ${esc(l)}</button>`).join('')}</div>
      <div class="ce-rows">${c.items.map(editorRow).join('')}</div>
      <button type="button" class="ce-small" data-ce="add">+ Add another item</button>
      <button type="button" class="ce-small" data-ce="verify-all" title="For items not already confirmed another way">Mark all confirmed by Google search</button>
      <label class="ce-note">Note shown in the popup <input class="ce-note-input" maxlength="200" value="${esc(c.note || '')}" placeholder="e.g. May have closed; Google lists it as permanently closed"></label>
      <div class="ce-msg" role="status"></div>
      <div class="ce-actions"><button type="button" class="ctc-3d-btn" data-ce="save">Save</button><button type="button" class="ctc-3d-btn" data-ce="cancel">Cancel</button></div>`;
    // keep typing inside the editor from reaching the map's keyboard shortcuts
    box.addEventListener('keydown', (e) => e.stopPropagation());
    // "+ Add" in the Contact box: the editor opens at its Add buttons
    if (addField === '_bar') box.querySelector('.ce-quick')?.focus();
    else if (addField) addRow(box, addField, true);
    else { if (!c.items.length) box.querySelector('.ce-rows').insertAdjacentHTML('beforeend', editorRow({})); box.querySelector('.ce-value')?.focus(); }
    resized(box);
  }
  function redraw(box, id) {
    const r = REC.get(id); if (!r) return;
    const tmp = document.createElement('div'); tmp.innerHTML = contactHtml(r);
    const fresh = tmp.firstElementChild;
    if (fresh) box.replaceWith(fresh); else box.remove();
    resized(fresh || document.body);
  }
  function resized(el) { document.dispatchEvent(new CustomEvent('gl:popup-resized', { detail: el })); }
  async function saveEditor(box, id) {
    const r = REC.get(id);
    const items = [...box.querySelectorAll('.ce-row')].map((row) => ({
      field: row.querySelector('.ce-field').value, value: row.querySelector('.ce-value').value.trim(),
      confidence: row.querySelector('.ce-conf').value,
      how: row.querySelector('.ce-how').value,
      // the date it was confirmed stays as it was unless the way it was confirmed changes
      confirmed: row.querySelector('.ce-how').value && row.querySelector('.ce-how').value === row.dataset.how ? row.dataset.confirmed : '',
      // a value changed by hand no longer comes from the page it was found on (unless a new link was typed in)
      source: (() => { const s = row.querySelector('.ce-src'), v = s.value.trim();
        return row.querySelector('.ce-value').value.trim() === s.dataset.orig || v !== s.dataset.origSrc ? v : ''; })() })).filter((it) => it.value);
    const msg = box.querySelector('.ce-msg');
    msg.textContent = 'Saving…'; msg.className = 'ce-msg';
    try {
      const res = await fetch('admin/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'save_contact', id: contactKey(r), name: nameOf(r), items, note: box.querySelector('.ce-note-input').value, csrf: EDITOR.csrf }) });
      const out = await res.json().catch(() => ({ error: 'The server sent an unexpected reply.' }));
      if (!res.ok || !out.ok) { msg.textContent = out.error || 'Could not save.'; msg.className = 'ce-msg ce-err'; return; }
      const key = contactKey(r);
      if (out.record && (out.record.items.length || out.record.note)) CONTACTS[key] = out.record; else delete CONTACTS[key];
      redraw(box, id);
    } catch (e) { msg.textContent = 'Could not reach the server. Check your connection and try again.'; msg.className = 'ce-msg ce-err'; }
  }
  // the example in the value box follows the kind of item
  document.addEventListener('change', (e) => {
    const f = e.target.closest && e.target.closest('.ce-field'); if (!f) return;
    const v = f.closest('.ce-row').querySelector('.ce-value'); if (v) v.placeholder = CE_PH[f.value] || CE_PH.any;
  });
  // choosing how an item was confirmed makes it verified
  document.addEventListener('change', (e) => {
    const h = e.target.closest && e.target.closest('.ce-how'); if (!h || !h.value) return;
    const conf = h.closest('.ce-row').querySelector('.ce-conf'); if (conf) conf.value = 'verified';
  });
  document.addEventListener('click', (e) => {
    const edit = e.target.closest('[data-action="edit-contacts"]');
    if (edit && EDITOR) {
      e.preventDefault();
      const box = edit.closest('.popup-contact') || [...document.querySelectorAll('.popup-contact')].find((b) => b.dataset.contactFor === edit.dataset.siteId);
      if (box) { openEditor(box, edit.dataset.siteId, edit.dataset.add ? '_bar' : ''); box.scrollIntoView({ block: 'nearest' }); }
      return;
    }
    const ce = e.target.closest('[data-ce], .ce-del'); if (!ce) return;
    const box = ce.closest('.popup-contact'); if (!box) return;
    const id = box.dataset.contactFor;
    if (ce.classList.contains('ce-del')) { ce.closest('.ce-row').remove(); resized(box); }
    else if (ce.dataset.ce === 'add') addRow(box, ce.dataset.field || '', !!ce.dataset.field);
    else if (ce.dataset.ce === 'verify-all') box.querySelectorAll('.ce-row').forEach((row) => {
      const h = row.querySelector('.ce-how'); if (!h.value) h.value = 'google_search'; row.querySelector('.ce-conf').value = 'verified'; });
    else if (ce.dataset.ce === 'cancel') redraw(box, id);
    else if (ce.dataset.ce === 'save') saveEditor(box, id);
  });
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-copy-id]'); if (!b) return;
    const id = b.dataset.copyId;
    try { await navigator.clipboard.writeText(id); b.textContent = 'Copied'; }
    catch (err) { const t = document.createElement('textarea'); t.value = id; document.body.appendChild(t); t.select(); try { document.execCommand('copy'); b.textContent = 'Copied'; } catch (x) { b.textContent = id; } t.remove(); }
    setTimeout(() => { b.textContent = 'Copy ID'; }, 2000);
  });
  // ---- Administration window: every editing and removal tool for one business, from a single header button
  function openAdminTools(r) {
    let d = document.getElementById('gl-admin');
    if (!d) {
      d = document.createElement('dialog'); d.id = 'gl-admin'; d.className = 'gl-modal gl-admin';
      d.addEventListener('click', (e) => {
        if (e.target === d || e.target.closest('[data-admin-close]')) { d.close(); return; }
        const b = e.target.closest('[data-admin-go]'); if (!b) return;
        const rec = REC.get(d.dataset.siteId); d.close(); if (!rec) return;
        if (b.dataset.adminGo === 'details') openBusinessEditor(d.dataset.siteId);
        else if (b.dataset.adminGo === 'inactive') inactiveDialog(rec);
        else if (b.dataset.adminGo === 'merge') mergeDialog(rec);
        else if (b.dataset.adminGo === 'verify') verifyDialog(rec);
        else if (b.dataset.adminGo === 'contacts') {
          const box = [...document.querySelectorAll('.popup-contact')].find((x) => x.dataset.contactFor === d.dataset.siteId);
          if (box) { openEditor(box, d.dataset.siteId); box.scrollIntoView({ block: 'nearest' }); }
        }
      });
      document.body.appendChild(d);
    }
    const c = contactsFor(r), n = c ? c.items.length : 0;
    d.dataset.siteId = idOf(r);
    d.innerHTML = `<div class="gl-modal-inner"><button type="button" class="gl-modal-close" data-admin-close aria-label="Close">&times;</button>
      <h2 class="admin-title">Edit</h2><p class="admin-sub">${esc(nameOf(r))} &middot; ${esc(addrOf(r))}</p>
      <p class="admin-id">Record ID <code>${esc(idOf(r))}</code> <button type="button" class="ce-small" data-copy-id="${esc(idOf(r))}">Copy ID</button> <small>(to merge it from the other record's window)</small></p>
      <div class="admin-tools">
        <button type="button" class="admin-tool" data-admin-go="details"><span class="admin-ico" aria-hidden="true">&#9998;</span><span><b>Edit business information</b>
          <small>Name, other names, type of business (sector and NAICS), address and location. The data sources' own records can't be changed</small></span></button>
        <button type="button" class="admin-tool" data-admin-go="contacts"><span class="admin-ico" aria-hidden="true">&#9742;</span><span><b>${n ? 'Edit' : 'Add'} contact details</b>
          <small>Phone, email, website and social links, their confidence, and a note shown in the popup${n ? ` (${n} item${n === 1 ? '' : 's'} now)` : ''}</small></span></button>
        ${canVerify(r) ? `<button type="button" class="admin-tool admin-verify" data-admin-go="verify"><span class="admin-ico" aria-hidden="true">&#10003;</span><span><b>Verify for the public map</b>
          <small>${/^(DA|MG)-/.test(idOf(r)) ? 'Only Data Axle or Mergent list this place, so the public map leaves it out. Confirm it, and its details, from a public source to share them' : 'Confirm details that only Data Axle or Mergent give (employees, sales, phone, hours, ...) from a public source, so the public map can show them'}</small></span></button>` : ''}
        ${!EDITOR.admin || r._inactive ? '' : `<button type="button" class="admin-tool" data-admin-go="merge"><span class="admin-ico" aria-hidden="true">&#8644;</span><span><b>Merge with another record${r._merged ? ` (${r._merged.length} merged in)` : ''}</b>
          <small>The same business listed twice, for example under a City license and in Data Axle or Mergent. One record is kept, with the other's details and contacts${r._merged ? '; or undo a merge' : ''}</small></span></button>`}
        ${EDITOR.admin && !PUBLIC_SRC.test(idOf(r)) ? `<button type="button" class="admin-tool ${r._inactive ? '' : 'admin-danger'}" data-admin-go="inactive"><span class="admin-ico" aria-hidden="true">${r._inactive ? '&#8634;' : '&#10006;'}</span><span><b>${r._inactive ? 'Make record active again' : 'Make record inactive'}</b>
          <small>${r._inactive ? `${esc(inactiveText(r._inactive))}; puts it back on the map` : 'No longer in business, a duplicate, outside the area, not a workplace, or a wrong listing. Takes it off the map; the directory keeps it among inactive records'}</small></span></button>` : ''}
      </div>
      <p class="admin-foot">Changes are saved for everyone and recorded in the activity log.</p></div>`;
    d.showModal();
  }
  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-action="admin-tools"]'); if (!b || !EDITOR) return;
    e.preventDefault(); const r = REC.get(b.dataset.siteId); if (r) openAdminTools(r);
  });

  // ---- Verify for public (Administrators and Team members with access to the licensed data): the Verify for public page's
  //      form for this one place (admin/verify.php?embed=1), in a window over the map. What is confirmed shows on the map
  //      after it is reloaded.
  const canVerify = (r) => !!(EDITOR && EDITOR.verify) && /^(\d+|DA|MG)-\d+$/.test(idOf(r)) && !!(r._axle || r._mergent || /^(DA|MG)-/.test(idOf(r)));
  function verifyDialog(r) {
    let d = document.getElementById('gl-verify');
    if (!d) {
      d = document.createElement('dialog'); d.id = 'gl-verify'; d.className = 'gl-modal gl-verify';
      d.setAttribute('aria-labelledby', 'gl-verify-title');
      d.addEventListener('click', (e) => {
        if (e.target === d || e.target.closest('[data-vf="close"]')) d.close();
        else if (e.target.closest('[data-vf="reload"]')) { keepView(); location.reload(); }
      });
      d.addEventListener('close', () => { const f = d.querySelector('iframe'); if (f) f.src = 'about:blank'; });
      window.addEventListener('message', (e) => {
        if (e.origin !== location.origin || !e.data || e.data.glVerify !== 'saved' || !d.open) return;
        const n = d.querySelector('.vf-saved'); if (n) n.hidden = false;
      });
      document.body.appendChild(d);
    }
    d.innerHTML = `<div class="gl-modal-inner">
      <button type="button" class="gl-modal-close" data-vf="close" aria-label="Close">&times;</button>
      <h2 class="admin-title" id="gl-verify-title">Verify for the public map</h2>
      <p class="admin-sub">${esc(nameOf(r))} &middot; ${esc(addrOf(r))}</p>
      <p class="vf-saved" role="status" hidden>Saved. <button type="button" class="ctc-3d-btn" data-vf="reload">Reload the map</button> to see it in the popup.</p>
      <iframe class="vf-frame" title="Verify ${esc(nameOf(r))} for the public map" src="admin/verify.php?embed=1&amp;id=${encodeURIComponent(idOf(r))}"></iframe>
    </div>`;
    d.showModal();
  }
  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-action="verify"]'); if (!b || !EDITOR || !EDITOR.verify) return;
    e.preventDefault(); const r = REC.get(b.dataset.siteId); if (r) verifyDialog(r);
  });

  // ---- Merging two records (administrators): the record merged away comes off the map and stays in the directory as
  //      "Merged into …"; the record kept shows both records' details. Undo = make the merged record active again.
  function mergeDialog(r) {
    let d = document.getElementById('gl-merge');
    if (!d) {
      d = document.createElement('dialog'); d.id = 'gl-merge'; d.className = 'gl-modal gl-biz-editor gl-merge';
      d.addEventListener('keydown', (e) => e.stopPropagation());
      d.addEventListener('click', (e) => {
        if (e.target === d || e.target.closest('[data-mg="cancel"]')) { d.close(); return; }
        const pick = e.target.closest('[data-mg-pick]');
        if (pick) { mergeChoose(d, pick.dataset.mgPick, pick.dataset.mgDir); return; }
        const byid = e.target.closest('[data-mg-byid]');
        if (byid) {
          const id = d.querySelector('[data-mg="id"]').value.trim().toUpperCase().replace(/\s+/g, ''), msg = d.querySelector('.ce-msg');
          if (!/^((\d+|DA|MG)-\d+|(NL|CC|EV|SB|TF|FI|NF|TW|OS|WH|CD|PT|IT|BV|LB|PC|SL|FC|AS|CF|EX|PR|BP|EP|PP|UA|TR|WN|SV|SI|LR|VF|PL)-[A-Z0-9][A-Z0-9-]*)$/.test(id)) { msg.textContent = 'That is not a record ID. IDs look like PT-19987, 408104-1 or DA-947628004.'; msg.className = 'ce-msg ce-err'; return; }
          if (id === d.dataset.siteId) { msg.textContent = 'That is this record. Enter the other one\'s ID.'; msg.className = 'ce-msg ce-err'; return; }
          mergeChoose(d, id, byid.dataset.mgByid); return;
        }
        if (e.target.closest('[data-mg="back"]')) { mergeChoose(d, '', ''); return; }
        if (e.target.closest('[data-mg="save"]')) { mergeSave(d); return; }
        const un = e.target.closest('[data-mg-undo]'); if (un) mergeUndo(d, un.dataset.mgUndo, un.dataset.mgName);
      });
      d.addEventListener('input', (e) => { if (e.target.matches('[data-mg="q"]')) mergeList(d); });
      document.body.appendChild(d);
    }
    d.dataset.siteId = idOf(r); d.dataset.choice = ''; d.dataset.dir = '';
    const merged = r._merged || [];
    d.innerHTML = `<div class="gl-modal-inner be-form">
      <button type="button" class="gl-modal-close" data-mg="cancel" aria-label="Close">&times;</button>
      <h2>Merge with another record</h2>
      <p class="be-help"><b>${esc(nameOf(r))}</b> &middot; ${esc(addrOf(r))} &middot; ${esc(recSource(r))} &middot; record ${esc(idOf(r))}</p>
      ${merged.length ? `<div class="mg-merged"><b>Merged into this record</b>${merged.map((m) => `<div class="mg-mrow"><span>${esc(m.name)}, ${esc(m.address)} <small>(${esc(m.source)}, record ${esc(m.id)}${m.by ? ', merged by ' + esc(m.by) : ''}${m.marked ? ' ' + esc(m.marked) : ''})</small></span>
        <button type="button" class="ctc-3d-btn" data-mg-undo="${esc(m.key)}" data-mg-name="${esc(m.name)}">Undo</button></div>`).join('')}</div>` : ''}
      <div class="mg-step1">
        <p class="be-help">Find the other listing of the same business. Records at the same address are listed first. When one of the two has a City license, keep that one.</p>
        <label class="be-field"><span>Search by name, address or record ID</span><input data-mg="q" type="search" placeholder="e.g. El Milagro, 3050 W 26th St"></label>
        <div class="mg-results" role="list"></div>
        <details class="mg-byid"><summary>Merge by record ID</summary>
          <p class="be-help">For a listing the search doesn't bring up: copy its record ID from its own <b>&#9998; Edit</b> window and paste it here.</p>
          <div class="mg-idrow"><input data-mg="id" placeholder="e.g. PT-19987, 408104-1, DA-947628004" aria-label="The other record's ID" autocomplete="off">
            <button type="button" class="ctc-3d-btn" data-mg-byid="into">Keep that one</button><button type="button" class="ctc-3d-btn" data-mg-byid="from">Keep the current one</button></div>
        </details>
      </div>
      <div class="mg-step2" hidden></div>
      <div class="ce-msg" role="status"></div>
    </div>`;
    d.showModal();
    mergeList(d);
    d.querySelector('[data-mg="q"]').focus();
  }
  const recSource = (x) => (x._source === 'mergent' ? 'Mergent (D&B)' : SOURCE_STYLE[sourceOf(x)].label);
  // what a record can be found by in the merge search: its names, address and ID, and for a record from a public source the
  // names in its records (a tax incentive's project and applicant, a grant's project, a contract's vendor ...)
  function mergeHay(x) {
    if (x._mgHay) return x._mgHay;
    const more = [];
    ['_pta', '_sbif', '_tif', '_nof', '_tw'].forEach((k) => (x[k] && x[k].projects || []).forEach((p) => more.push(p.name, p.applicant, p.developer)));
    if (x._cdg) x._cdg.awards.forEach((a) => more.push(a.project));
    if (x._nlrb) x._nlrb.petitions.forEach((p) => more.push(p.employer, p.name));
    return (x._mgHay = normName([nameOf(x), x['LEGAL NAME'], ...splitList(x.other_names), ...more].filter(Boolean).join(' | ')) + ' ' + clean(x.ADDRESS).toUpperCase() + ' ' + idOf(x).toUpperCase());
  }
  function mergeList(d) {
    const r = REC.get(d.dataset.siteId), raw = d.querySelector('[data-mg="q"]').value, q = normName(raw), qa = clean(raw).toUpperCase().trim();
    const words = q.split(' ').filter(Boolean);
    const ak = addrKey(r.ADDRESS);
    const all = ALL_ROWS.filter((x) => x !== r && !x._inactive && !x._mergedInto).map((x) => {
      const same = !!ak && addrKey(x.ADDRESS) === ak, nm = normName(nameOf(x)), hay = mergeHay(x);
      // every word typed, anywhere in its names, address or ID; the closer the name, the higher it comes
      const hit = !!words.length && (words.every((w) => hay.includes(w)) || (!!qa && (clean(x.ADDRESS).toUpperCase().includes(qa) || idOf(x).toUpperCase() === qa)));
      const score = (same ? 3 : 0) + (hit ? 1 : 0) + (hit && nm === q ? 6 : hit && nm.startsWith(q) ? 4 : hit && nm.includes(q) ? 2 : 0);
      return { x, same, hit, score };
    }).filter((o) => (words.length ? o.hit : o.same)).sort((a, b) => b.score - a.score || nameOf(a.x).localeCompare(nameOf(b.x)));
    const list = all.slice(0, 50);
    d.querySelector('.mg-results').innerHTML = list.length ? list.map(({ x, same }) => `<div class="mg-res" role="listitem">
        <span class="mg-who">${smallMarkerHtml(x, 18)}<span><b>${esc(nameOf(x))}</b>${same ? ' <span class="mg-same">same address</span>' : ''}<br><small>${esc(addrOf(x))} &middot; ${esc(recSource(x))} &middot; record ${esc(idOf(x))}</small></span></span>
        <span class="mg-btns"><button type="button" class="ctc-3d-btn" data-mg-pick="${esc(idOf(x))}" data-mg-dir="into">Keep this one</button>
          <button type="button" class="ctc-3d-btn" data-mg-pick="${esc(idOf(x))}" data-mg-dir="from">Keep the current one</button></span></div>`).join('')
      : `<p class="be-help">${q ? 'No records match.' : 'No other records at this address. Search for the other listing by name.'}</p>`;
    if (all.length > list.length) d.querySelector('.mg-results').insertAdjacentHTML('beforeend', `<p class="be-help">${(all.length - list.length).toLocaleString()} more match. Add a word or part of the address to narrow the list.</p>`);
  }
  function mergeChoose(d, otherId, dir) {
    const s1 = d.querySelector('.mg-step1'), s2 = d.querySelector('.mg-step2');
    d.querySelector('.ce-msg').textContent = '';
    if (!otherId) { s1.hidden = false; s2.hidden = true; return; }
    const r = REC.get(d.dataset.siteId);
    // (a record entered by ID that this page hasn't loaded, or that is part of another record, is named by its ID; the server checks it)
    const o = ALL_ROWS.find((x) => idOf(x) === otherId) || ALL_ROWS.find((x) => splitList(x.all_site_ids).includes(otherId))
      || { 'ACCOUNT NUMBER': otherId.split('-')[0], 'SITE NUMBER': otherId.split('-').slice(1).join('-'), 'DOING BUSINESS AS NAME': 'Record ' + otherId, ADDRESS: '(address not shown on this page)', _source: 'other' };
    const keep = dir === 'into' ? o : r, gone = dir === 'into' ? r : o;
    d.dataset.choice = otherId; d.dataset.dir = dir;
    s1.hidden = true; s2.hidden = false;
    s2.innerHTML = `<div class="mg-pair"><div class="mg-keep"><small>KEEP</small><b>${esc(nameOf(keep))}</b><span>${esc(addrOf(keep))}<br>${esc(recSource(keep))} &middot; record ${esc(idOf(keep))}</span></div>
        <div class="mg-arrow" aria-hidden="true">&#8592;</div>
        <div class="mg-gone"><small>MERGE INTO IT</small><b>${esc(nameOf(gone))}</b><span>${esc(addrOf(gone))}<br>${esc(recSource(gone))} &middot; record ${esc(idOf(gone))}</span></div></div>
      <p class="be-help">${esc(nameOf(keep))} stays on the map, and its popup gains ${esc(nameOf(gone))}'s Data Axle and Mergent details and contacts. ${esc(nameOf(gone))} comes off the map; the directory keeps it among inactive records as "Merged into ${esc(nameOf(keep))}". You can undo this from either record.</p>
      <label class="be-field"><span>Note (optional)</span><input data-mg="note" maxlength="200" placeholder="e.g. Same restaurant: Data Axle lists it under the owner's company"></label>
      <div class="ce-actions"><button type="button" class="ctc-3d-btn" data-mg="save">Merge</button><button type="button" class="ctc-3d-btn" data-mg="back">Back</button></div>`;
  }
  async function mergePost(d, body, focusId) {
    const msg = d.querySelector('.ce-msg'); msg.textContent = 'Saving…'; msg.className = 'ce-msg';
    try {
      const res = await fetch('admin/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign({ csrf: EDITOR.csrf }, body)) });
      const out = await res.json().catch(() => ({ error: 'The server sent an unexpected reply.' }));
      if (!res.ok || !out.ok) { msg.textContent = out.error || 'Could not save.'; msg.className = 'ce-msg ce-err'; return; }
      msg.textContent = 'Saved. Reloading…';
      const u = new URL(location.href); u.searchParams.set('focus', focusId); keepView(); location.href = u.toString();
    } catch (e) { msg.textContent = 'Could not reach the server. Check your connection and try again.'; msg.className = 'ce-msg ce-err'; }
  }
  function mergeSave(d) {
    const r = REC.get(d.dataset.siteId), o = ALL_ROWS.find((x) => idOf(x) === d.dataset.choice); if (!o) return;
    const keep = d.dataset.dir === 'into' ? o : r, gone = d.dataset.dir === 'into' ? r : o;
    mergePost(d, { action: 'merge', id: gone._inactiveKey || idOf(gone), into: idOf(keep), note: d.querySelector('[data-mg="note"]').value.trim() }, idOf(keep));
  }
  function mergeUndo(d, key, name) {
    if (!confirm(`Undo the merge? ${name} goes back on the map as its own record.`)) return;
    mergePost(d, { action: 'set_inactive', id: key, name, inactive: false }, d.dataset.siteId);
  }

  // ---- Making a record inactive (administrators): it leaves the map and stays in the directory among inactive records
  const INACTIVE_REASONS = {
    closed: { label: 'No longer in business', date: 'Date it closed (or the date you confirmed it)', note: 'e.g. Storefront empty; sign removed' },
    duplicate: { label: 'Duplicate of another listing', date: 'Date confirmed', note: 'e.g. Same business, listed under its legal name' },
    outside: { label: 'Outside North Lawndale and Little Village (moved, or wrongly located)', date: 'Date confirmed', note: 'e.g. Moved to 5600 W Fillmore' },
    not_workplace: { label: 'Not a workplace (residence, ATM, mailbox, vacant lot)', date: 'Date confirmed', note: 'e.g. Home address of the owner; no business on site' },
    wrong: { label: 'Listing is wrong (no such business at this address)', date: 'Date confirmed', note: 'e.g. No record of this business at the address' },
    other: { label: 'Other reason', date: 'Date', note: 'Explain the reason (required)' },
    merged: { label: 'Merged into another record', date: 'Date merged', note: '', tool: true },   // set by the merge tool, not this list
    not_seen: { label: 'Not seen in recent records', date: 'Last record', note: '', tool: true },   // City environmental records older than 5 years
  };
  const reasonOf = (x) => INACTIVE_REASONS[x && x.reason] || INACTIVE_REASONS.closed;
  function inactiveText(x) {
    const k = (x && x.reason) || 'closed';
    if (k === 'closed') return `No longer in business. Closed ${x.closed}`;
    if (k === 'duplicate' && x.dup_of) return `Inactive: duplicate of ${x.dup_of} (${x.closed})`;
    if (k === 'merged') return `Merged into ${x.dup_of || 'another record'} (${x.closed})`;
    if (k === 'not_seen') return `Not seen in recent records: ${x.tw ? 'last TIF Works grant' : x.tif ? 'last City TIF project' : x.sbif ? 'last City grant' : 'last City environmental record'} ${x.closed}`;
    return `Inactive: ${INACTIVE_REASONS[k] ? INACTIVE_REASONS[k].label : k} (${x.closed})`;
  }
  function inactiveDialog(r) {
    let d = document.getElementById('gl-inactive');
    if (!d) {
      d = document.createElement('dialog'); d.id = 'gl-inactive'; d.className = 'gl-modal gl-biz-editor';
      d.addEventListener('keydown', (e) => e.stopPropagation());
      d.addEventListener('click', (e) => { if (e.target === d) d.close(); });
      d.addEventListener('change', (e) => {   // the date label, duplicate field and note hint follow the chosen reason
        if (!e.target.matches('[name="in-reason"]')) return;
        const k = e.target.value, rs = INACTIVE_REASONS[k];
        d.querySelector('.in-date-label').textContent = rs.date;
        d.querySelector('[data-in="note"]').placeholder = rs.note;
        d.querySelector('.in-note-label').textContent = k === 'other' ? 'Reason (shown in its listing)' : 'Note (optional, shown in its listing)';
        d.querySelector('.in-dup').hidden = k !== 'duplicate';
      });
      document.body.appendChild(d);
    }
    const t = new Date(), today = `${t.getMonth() + 1}/${t.getDate()}/${t.getFullYear()}`;
    const making = !r._inactive;
    d.innerHTML = `<form method="dialog" class="gl-modal-inner be-form">
      <button type="button" class="gl-modal-close" data-in="cancel" aria-label="Close">&times;</button>
      <h2>${making ? 'Make record inactive' : 'Make record active again'}</h2>
      <p class="be-help">${esc(nameOf(r))} &middot; ${esc(addrOf(r))}<br>${making
        ? 'The record comes off the map and out of the directory\'s main list. It stays in the directory among inactive records, and you can make it active again at any time. The weekly license update won\'t bring it back.'
        : `${esc(inactiveText(r._inactive))}${r._inactive.by ? ', marked by ' + esc(r._inactive.by) : ''}${r._inactive.note ? '. Note: ' + esc(r._inactive.note) : ''}. Making it active puts it back on the map and in the directory.`}</p>
      ${making ? `<fieldset class="in-reasons"><legend>Reason</legend>${Object.entries(INACTIVE_REASONS).filter(([, v]) => !v.tool).map(([k, v], i) =>
          `<label class="in-reason"><input type="radio" name="in-reason" value="${k}"${i === 0 ? ' checked' : ''}> ${esc(v.label)}</label>`).join('')}</fieldset>
        <div class="be-grid">
          <label class="be-field in-dup" hidden><span>Duplicate of (name, address or ID of the listing to keep)</span><input data-in="dup" maxlength="120" placeholder="e.g. Taqueria El Molino, 3945 W 31st St"></label>
          <label class="be-field"><span class="in-date-label">${INACTIVE_REASONS.closed.date}</span><input data-in="closed" value="${today}" maxlength="10" inputmode="numeric" placeholder="10/28/2026"></label>
          <label class="be-field"><span class="in-note-label">Note (optional, shown in its listing)</span><input data-in="note" maxlength="200" placeholder="${esc(INACTIVE_REASONS.closed.note)}"></label>
        </div>` : ''}
      <div class="ce-msg" role="status"></div>
      <div class="ce-actions"><button type="button" class="ctc-3d-btn" data-in="save">${making ? 'Make inactive' : 'Make active'}</button><button type="button" class="ctc-3d-btn" data-in="cancel">Cancel</button></div>
    </form>`;
    d.dataset.siteId = idOf(r);
    d.showModal();
    d.querySelector('[name="in-reason"]')?.focus();
  }
  async function saveInactive(d) {
    const r = REC.get(d.dataset.siteId), msg = d.querySelector('.ce-msg');
    const closing = !r._inactive;
    const closed = closing ? d.querySelector('[data-in="closed"]').value.trim() : '';
    const reason = closing ? (d.querySelector('[name="in-reason"]:checked') || {}).value : '';
    const dupOf = closing ? d.querySelector('[data-in="dup"]').value.trim() : '', note = closing ? d.querySelector('[data-in="note"]').value.trim() : '';
    const fail = (t) => { msg.textContent = t; msg.className = 'ce-msg ce-err'; };
    if (closing && !reason) return fail('Choose a reason.');
    if (closing && reason === 'duplicate' && !dupOf) return fail('Say which listing it duplicates.');
    if (closing && reason === 'other' && !note) return fail('Explain the reason in the note.');
    if (closing && !/^\d{1,2}\/\d{1,2}\/\d{4}$/.test(closed)) return fail('Enter the date like 10/28/2026.');
    msg.textContent = 'Saving…'; msg.className = 'ce-msg';
    try {
      const res = await fetch('admin/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'set_inactive', id: r._inactiveKey || idOf(r), name: nameOf(r), inactive: closing, closed,
          reason, dup_of: dupOf, note, csrf: EDITOR.csrf }) });
      const out = await res.json().catch(() => ({ error: 'The server sent an unexpected reply.' }));
      if (!res.ok || !out.ok) { msg.textContent = out.error || 'Could not save.'; msg.className = 'ce-msg ce-err'; return; }
      msg.textContent = closing ? 'Saved. Taking it off the map…' : 'Saved. Putting it back on the map…';
      const u = new URL(location.href);
      if (closing && !/list\.html/.test(u.pathname)) u.searchParams.delete('focus'); else u.searchParams.set('focus', idOf(r));
      keepView(); location.href = u.toString();
    } catch (e) { msg.textContent = 'Could not reach the server. Check your connection and try again.'; msg.className = 'ce-msg ce-err'; }
  }
  document.addEventListener('click', (e) => {
    const open = e.target.closest('[data-action="set-inactive"]');
    if (open && EDITOR && EDITOR.admin) { e.preventDefault(); const r = REC.get(open.dataset.siteId); if (r) inactiveDialog(r); return; }
    const b = e.target.closest('[data-in]'); if (!b || b.tagName === 'INPUT') return;
    const d = b.closest('dialog');
    if (b.dataset.in === 'cancel') d.close(); else if (b.dataset.in === 'save') saveInactive(d);
  });
  const sourceTag = (r) => `<div class="popup-source">${sourceSwatch(sourceOf(r), 10)}<span>Source: ${esc(r._source === 'mergent' ? 'Mergent (D&B)' : SOURCE_STYLE[sourceOf(r)].label)}${r._mergent && r._source !== 'mergent' ? ' · also in Mergent' : ''}</span></div>`;
  function sourceLine(r) {
    const axle = AXLE && AXLE.imported ? ` Business details from Data Axle, imported ${esc(AXLE.imported)}.` : ' Business details from Data Axle.';
    if (r._source === 'axle') return 'Business listing from Data Axle; this employer has no City business license on the map.' + (AXLE && AXLE.imported ? ` Imported ${esc(AXLE.imported)}.` : '');
    const mg = r._mergent && MERGENT ? ` Mergent data from Mergent Intellect (Dun & Bradstreet)${MERGENT.imported ? ', imported ' + esc(MERGENT.imported) : ''}.` : '';
    if (r._source === 'mergent') return 'Business listing from Mergent Intellect (Dun & Bradstreet), added after review by the map team.' + (MERGENT && MERGENT.imported ? ` Imported ${esc(MERGENT.imported)}.` : '');
    if (r._source === 'pta') return 'Workplace known from City of Chicago records of Cook County property tax incentives; name and address from the project record, industry estimated by the map team.';
    if (r._source === 'cdg') return 'Grantee known from the City of Chicago Community Development Grant records; name and address from the grant record, industry assigned from the grantee\'s name and project.';
    if (r._source === 'sr311') return "A listing at an address with 311 complaints; its name and address from the map team's business listings.";
    if (r._source === 'permits') return "A listing at an address with City building permits; its name and address from the map team's business listings.";
    if (r._source === 'taxex') return "A listing at an address with a parcel exempt from property tax; its name and address from the map team's business listings.";
    if (r._source === 'citysvc') return 'A City service (a fire or police station, public school, public library, Park District building, senior center, community service center, workforce center, public health clinic or ward office) from the City\'s records of its facilities on the Chicago Data Portal; name, address and location from those records.';
    if (r._source === 'cert') return "A firm in the City's directory of certified firms at this address; its name and address from the map team's business listings.";
    if (r._source === 'asb') return "A place at an address with City asbestos or demolition notifications; its name and address from the map team's business listings.";
    if (r._source === 'fedc') return "Organization that gave to federal political committees from this address; its name and address from the map team's business listings.";
    if (r._source === 'slobby') return "Organization registered with the Illinois Secretary of State as a lobbying entity at this address; its name and address from the map team's business listings.";
    if (r._source === 'pol') return "Organization that gave to Illinois political committees from this address; its name and address from the map team's business listings.";
    if (r._source === 'lobby') return "Organization whose own staff are registered City of Chicago lobbyists; its name and address from the map team's business listings.";
    if (r._source === 'bldg') return r['DOING BUSINESS AS NAME'].startsWith('Building at ') ? "Building known from the City of Chicago Department of Buildings' violation records at the address; the map shows it under its address." : "Business at an address with City of Chicago building violations; its name and address from the map team's business listings.";
    if (r._source === 'ita') return "Workplace known from the injury and illness summaries (OSHA Form 300A) the employer filed with the U.S. Department of Labor; name, address and industry from the employer's latest report.";
    if (r._source === 'whd') return 'Workplace known from U.S. Department of Labor Wage and Hour Division case records; name, address and industry from the case record.';
    if (r._source === 'osha') return r._site ? 'Construction site known from U.S. Department of Labor OSHA inspection records; address from the inspections.' : "Workplace known from U.S. Department of Labor OSHA inspection records; name, address and industry from OSHA's inspection record.";
    if (r._source === 'tifworks') return 'Workplace known from City of Chicago TIF Works records; name and address from the grant record, industry estimated by the map team from the sector the City lists.';
    if (r._source === 'nof') return 'Workplace known from City of Chicago Neighborhood Opportunity Fund records; name and address from the grant record, industry estimated by the map team.';
    if (r._source === 'food') return 'Workplace known from City of Chicago food inspection records; name and address from the inspections, industry estimated by the map team.';
    if (r._source === 'tif') return 'Workplace known from City of Chicago records of TIF-funded projects; name and address from the project record, industry estimated by the map team.';
    if (r._source === 'sbif') return 'Business known from City of Chicago Small Business Improvement Fund records; name and address from the grant record, industry estimated by the map team.';
    if (r._source === 'env') return 'Workplace known from City of Chicago environmental records; name and address from the records, industry estimated by the map team.';
    if (r._source === 'contract') return 'Workplace known from City of Chicago contract records; name and address from the vendor record, industry estimated by the map team.';
    if (r._source === 'nlrb') return 'Workplace known from National Labor Relations Board union petitions; name and address from the petition, industry estimated by the map team.';
    if (r._source === 'verified') return 'Workplace confirmed by the project team from public sources' + (r._check && r._check.date ? ', ' + esc(howText({ date: r._check.date })) : '') + '.';
    return `Data downloaded ${DATA_DOWNLOADED} from the City of Chicago Business Licenses dataset.${r._axle ? axle : ''}${mg}`;
  }
  // ---- license details fetched on demand (see DETAIL_SHARDS)
  let DETAIL_LITE = false;
  const DETAIL_REQ = new Map();   // group number -> promise of { "account-site": { field: value } } (null if it failed)
  const licKeyOf = (r) => `${r['ACCOUNT NUMBER']}-${r['SITE NUMBER']}`;
  const needsLic = (r) => !!(DETAIL_LITE && r && !r._detailed && !r._source && /^\d+-\d+$/.test(licKeyOf(r)));
  const needsCc = (r) => !!(r && r._contracts && !r._contracts.contracts);
  // owners and officers come by license account, 64 groups (data.php?f=ownersdetail&s=N; the same groups as admin/data.php's)
  const OWN_REQ = new Map();
  const needsOwn = (r) => !!(OWNERS && OWNERS.shards && r && !r._source && !r._ownersDone && /^\d+-\d+$/.test(licKeyOf(r)));
  const ownAccts = (r) => [...new Set([clean(r['ACCOUNT NUMBER']), ...splitList(r.all_account_numbers)].filter(Boolean))];
  function ensureOwn(r) {
    if (!needsOwn(r)) return Promise.resolve(r);
    const accts = ownAccts(r), n = OWNERS.shards;
    return Promise.all(accts.map((a) => { const sh = detailShard(a) % n;
      if (!OWN_REQ.has(sh)) OWN_REQ.set(sh, fetchRetry('admin/data.php?f=ownersdetail&s=' + sh + (OWNERS.updated ? '&v=' + encodeURIComponent(OWNERS.updated) : ''), { credentials: 'same-origin' })
        .then((x) => (x.ok ? x.json() : null)).catch(() => null).then((d) => { if (!d || typeof d !== 'object') { OWN_REQ.delete(sh); return null; } return d; }));   // a failure is tried again next time
      return OWN_REQ.get(sh).then((d) => (d ? [a, d[a] || null] : undefined)); }))
      .then((got) => { if (got.some((g) => g === undefined)) return r;
        r._owners = got.filter((g) => g[1]).map((g) => g[1]); r._ownersDone = true; return r; });
  }
  // the descriptions of SBIF grants and TIF projects (sent apart when the file says "texts": see TEXT_SPLIT in admin/data.php),
  // put into the projects of the whole file at once
  const TEXT_REQ = {};
  const textsOf = (k) => (k === 'sbif' ? SBIF : k === 'tif' ? TIF : k === 'fedc' ? FEDC : POL);
  const needsTxt = (r) => !!r && ['sbif', 'tif', 'pol', 'fedc'].some((k) => r['_' + k] && textsOf(k) && textsOf(k).texts && !textsOf(k)._texted);
  function ensureTxt(r) {
    if (!needsTxt(r)) return Promise.resolve(r);
    return Promise.all(['sbif', 'tif', 'pol', 'fedc'].filter((k) => r['_' + k] && textsOf(k) && textsOf(k).texts && !textsOf(k)._texted).map((k) => {
      const F = textsOf(k);
      if (!TEXT_REQ[k]) TEXT_REQ[k] = fetchRetry('admin/data.php?f=texts&n=' + k + (F.updated ? '&v=' + encodeURIComponent(F.updated) : ''), { credentials: 'same-origin' })
        .then((x) => (x.ok ? x.json() : null)).catch(() => null).then((d) => { if (!d || typeof d !== 'object') { delete TEXT_REQ[k]; return null; } return d; });
      return TEXT_REQ[k].then((d) => { if (!d || F._texted) return;
        if (k === 'pol' || k === 'fedc') F.sites.forEach((g) => { const t = d[g.key]; if (!t) return; (g.rc || []).forEach((c, i) => { if (c[1] == null) c[1] = (t.n || [])[i] || ''; if (c[3] == null) c[3] = (t.p || [])[i] || ''; }); if (!g.also) g.also = t.a || []; });
        else (k === 'sbif' ? F.grants : F.projects).forEach((g) => { const t = d[g.key]; if (t) (g.projects || []).forEach((p, i) => { if (t[i] != null && p.desc == null) p.desc = t[i]; }); });
        F._texted = true; });
    })).then(() => r);
  }
  const needsDetail = (r) => needsLic(r) || needsCc(r) || needsFood(r) || needsKc(r) || needsAw(r) || needsOwn(r) || needsTxt(r);
  // a business's City contracts, from the one of the files that holds each vendor (by the hash the map team's build uses)
  const CC_REQ = new Map();
  const ccShard = (k) => { let h = 0; for (const ch of k) h = (h * 31 + ch.codePointAt(0)) % 1000003; return h % ((CONTRACTS && CONTRACTS.records_shards) || 32); };
  function ensureCc(r) {
    if (!needsCc(r)) return Promise.resolve(r);
    const x = r._contracts;
    return Promise.all(x.keys.map((k) => { const sh = ccShard(k);
      if (!CC_REQ.has(sh)) CC_REQ.set(sh, fetch(`data/contract_records/${sh}.json` + (CONTRACTS.updated ? '?v=' + encodeURIComponent(CONTRACTS.updated) : ''), { cache: 'no-cache' })
        .then((y) => (y.ok ? y.json() : null)).catch(() => null).then((j) => { if (!j) CC_REQ.delete(sh); return j; }));
      return CC_REQ.get(sh).then((j) => (j ? j.vendors[k] || [] : null)); }))
      .then((lists) => { if (lists.some((l) => l === null)) return r;   // tried again next time
        const key = (c) => isoOf(c.end) || isoOf(c.last);
        x.contracts = [].concat(...lists).sort((a, b) => key(b).localeCompare(key(a))); return r; });
  }
  function ensureDetail(r) {
    if (!needsDetail(r)) return Promise.resolve(r);
    // the owners go by every license account at the place, which comes with the license details
    return Promise.all([ensureCc(r), ensureFood(r), ensureKc(r), ensureAw(r), ensureTxt(r), ensureLic(r).then(() => ensureOwn(r))]).then(() => r);
  }
  function ensureLic(r) {
    if (!needsLic(r)) return Promise.resolve(r);
    const sh = detailShard(licKeyOf(r));
    if (!DETAIL_REQ.has(sh)) DETAIL_REQ.set(sh, fetchRetry('admin/data.php?f=bizdetail&s=' + sh + (DATA_VERSION ? '&v=' + encodeURIComponent(DATA_VERSION) : ''), { credentials: 'same-origin' })
      .then((x) => (x.ok ? x.json() : null)).catch(() => null).then((d) => { if (!d || typeof d !== 'object') { DETAIL_REQ.delete(sh); return null; } return d; }));   // a failure is tried again next time
    return DETAIL_REQ.get(sh).then((d) => {
      if (!d) return r;
      // a field the team corrected (Edit details) keeps the correction; the City's value is what it was before
      Object.entries(d[licKeyOf(r)] || {}).forEach(([fk, v]) => { if (r[fk] === undefined) r[fk] = v; else if (r._orig && fk in r._orig && r._orig[fk] === undefined) r._orig[fk] = v; });
      r._detailed = true;
      return r;
    });
  }

  function recordHTML(r, opts = {}) {
    REC.set(idOf(r), r);
    const [cr, cg, cb] = hexToRgb(colorOf(r));
    const id = esc(idOf(r));
    return `<div class="gl-popup" data-site-id="${id}">
      <div class="popup-sticky-header" style="background-image:linear-gradient(rgba(${cr},${cg},${cb},.18),rgba(${cr},${cg},${cb},.18));background-color:#fff">
        <span class="popup-marker">${smallMarkerHtml(r, 26)}</span>
        <div class="popup-title">${esc(nameOf(r))}${r._unconfirmed ? ` <span class="unconf-tag">${unconfTag(r)}</span>` : ''}</div>
        ${headerLines(r)}
        ${opts.origin && opts.dist != null ? `<div class="popup-dist">${opts.dist < 0.1 ? Math.round(opts.dist * 5280 / 10) * 10 + ' ft' : opts.dist.toFixed(2) + ' mi'} from ${esc(opts.originLabel || 'your location')} (straight line)</div>` : ''}
        <div class="popup-foot"><div class="popup-btns">
          ${EDITOR ? `<button type="button" class="ctc-3d-btn m-admin-btn" data-action="admin-tools" data-site-id="${id}" title="Edit this business's information and contacts${PUBLIC_SRC.test(idOf(r)) ? '' : ', verify it for the public map'}${EDITOR.admin ? (PUBLIC_SRC.test(idOf(r)) ? ', merge it into the business it belongs to' : ', merge it or make it inactive') : ''}">&#9998; Edit</button>` : ''}
        </div>${sourceTag(r)}</div>
      </div>
      ${r._inactive ? `<div class="popup-inactive" role="note"><b>${esc(inactiveText(r._inactive))}.</b>${r._inactive.note ? ` ${esc(r._inactive.note)}` : ''}${r._inactive.env ? `<span>Based on the City's environmental records; it does not appear on the map.</span>` : r._inactive.sbif || r._inactive.tif || r._inactive.food || r._inactive.tw ? `<span>Based on the City's ${r._inactive.food ? 'food inspection' : r._inactive.tif ? 'TIF project' : r._inactive.tw ? 'TIF Works' : 'grant'} records; it does not appear on the map.</span>` : r._inactive.nlrb ? `<span>From public reports${safeUrl(r._inactive.url || '') ? ` (<a href="${esc(r._inactive.url)}" target="_blank" rel="noopener">source</a>)` : ''}; it no longer appears on the map, but its NLRB petitions are below.</span>` : `<span>Made inactive by the map team ${esc(r._inactive.marked || '')}; it no longer appears on the map.</span>`}</div>` : ''}
      ${unconfirmedHtml(r)}${r._citysvc ? citysvcHtml(r) : cityOfficeHtml(r)}${r._relief ? reliefHtml(r) : ''}
      ${contactHtml(r)}
      ${sectionsHtml(r, false)}
      <div class="popup-data-date">${sourceLine(r)}</div>
    </div>`;
  }

  // Printable view in its own window (CTC openPrintableFacilityView, simplified)
  function openPrintable(r) {
    const w = window.open('', '_blank', 'width=650,height=800');
    if (!w) return;
    if (needsDetail(r)) { w.document.write('<p style="font:14px sans-serif;margin:24px">Loading\u2026</p>'); ensureDetail(r).then(() => { w.document.open(); writePrintable(w, r); }); return; }
    writePrintable(w, r);
  }
  function writePrintable(w, r) {
    w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>${esc(nameOf(r))}</title>
      <style>body{font:13px/1.4 'Source Sans 3','Segoe UI',Arial,sans-serif;margin:24px;color:#1a1a2e}
      h1{font-size:22px;margin:0 0 2px;color:#c00000}.popup-addr{font-weight:700}.popup-sector{font-weight:700;margin-top:4px}.popup-sector-code{margin-right:6px}.popup-naics{margin-bottom:10px;color:#444}summary{list-style:none}summary::-webkit-details-marker{display:none}.popup-list{margin:2px 0 4px 18px;padding:0}
      .popup-section{margin-top:10px;padding-top:6px;border-top:1px solid #ddd}.popup-section-title{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.3px;color:#444;margin-bottom:3px}
      .popup-contact{margin:10px 0;padding:8px 10px;border:1px solid #ccd;border-radius:6px}.popup-contact ul{list-style:none;margin:0;padding:0}.popup-contact li{margin:2px 0}.contact-icon{display:inline-block;width:18px}.contact-kind{color:#666;margin-right:6px}.popup-contact-title{font-weight:700;font-size:11px;text-transform:uppercase}.popup-contact-note,.popup-contact-date{font-size:11px;color:#666}.contact-conf{font-size:9px;font-weight:700;text-transform:uppercase;border:1px solid #999;border-radius:8px;padding:0 4px;margin-left:4px}
      .popup-row{margin:2px 0}.popup-label{color:#666}.bar{margin-bottom:16px;display:flex;gap:8px}
      button{font:600 12px inherit;padding:6px 12px;cursor:pointer}@media print{.bar{display:none}}</style></head><body>
      <div class="bar"><button onclick="window.print()">Print</button><button onclick="window.close()">Close</button></div>
      <h1>${esc(nameOf(r))}</h1>${headerLines(r)}${sourceTag(r)}
      ${contactHtml(r, { print: true })}
      ${sectionsHtml(r, true)}<p style="margin-top:14px;font-size:11px;color:#666">${sourceLine(r)}</p></body></html>`);
    w.document.close();
  }

  // a note at the top of the page when some records could not be loaded
  function showLoadFailed() {
    if (document.getElementById('load-failed')) return;
    const d = document.createElement('div'); d.id = 'load-failed'; d.className = 'load-failed'; d.setAttribute('role', 'alert');
    const list = LOAD_FAILED.length > 1 ? LOAD_FAILED.slice(0, -1).join(', ') + ' and ' + LOAD_FAILED[LOAD_FAILED.length - 1] : LOAD_FAILED[0];
    d.innerHTML = `<span>The website was busy, and some records didn't load: ${esc(list)}. The map is missing them for now.</span>` +
      '<button type="button" data-reload>Reload the page</button><button type="button" data-close aria-label="Close this note">\u00d7</button>';
    d.addEventListener('click', (e) => { if (e.target.closest('[data-reload]')) { keepView(); location.reload(); } else if (e.target.closest('[data-close]')) d.remove(); });
    document.body.appendChild(d);
  }

  /* ---- The finished data kept in the browser (IndexedDB), so a return visit opens at once. Kept with a fingerprint from
     data.php?f=stamp (who is signed in, and when each data file and each of the team's files last changed), this file's
     version and the data's: while all three are the same, the copy is used instead of downloading and matching everything
     again. Only one copy is kept, for the last person who opened the map in this browser; when someone else signs in (or
     signs out, see showSignedIn) it is deleted. Where the browser keeps no storage (private windows, blocked storage) the
     map simply loads as before. Each data file is also kept as it came ("file:<name>", with the fingerprint of what the
     server sent): when something has changed, only the files that differ are downloaded again (see loadData). */
  const CODE_V = (() => { try { return (document.currentScript && (document.currentScript.src.match(/[?&]v=([^&]+)/) || [])[1]) || ''; } catch (e) { return ''; } })();
  const CACHE_DB = 'gl-map-data', CACHE_STORE = 'kept';
  function cacheDb() {
    return new Promise((ok) => {
      try { const q = indexedDB.open(CACHE_DB, 1); q.onupgradeneeded = () => q.result.createObjectStore(CACHE_STORE); q.onsuccess = () => ok(q.result); q.onerror = () => ok(null); q.onblocked = () => ok(null); }
      catch (e) { ok(null); }
    });
  }
  async function cacheRun(mode, fn) {
    const db = await cacheDb(); if (!db) return null;
    return new Promise((ok) => {
      try { const tx = db.transaction(CACHE_STORE, mode), q = fn(tx.objectStore(CACHE_STORE)); let v = null;
        if (q) q.onsuccess = () => { v = q.result; };
        tx.oncomplete = () => { db.close(); ok(v); }; tx.onerror = tx.onabort = () => { db.close(); ok(null); }; }
      catch (e) { try { db.close(); } catch (x) { /* closed */ } ok(null); }
    });
  }
  const cacheClear = () => cacheRun('readwrite', (st) => st.clear());
  // everything loadData works out, as one value (the records share objects with the data files, so they go together)
  const keepState = (rows) => ({ rows, CONTACTS, OVERRIDES, AXLE, INACTIVE, AXLE_CONTACTS, MERGENT, MERGENT_CONTACTS, PTA, COUNTY, VERIFIED, LICENSED,
    NLRB, CONTRACTS, ENV, OWNERS, SBIF, TIF, FOOD, NOF, TIFWORKS, OSHA, ITA, BLDG, LOBBY, POL, SLOB, FEDC, ASB, CERT, TAXEX, CITYLAND, CITYSVC, PAY, PARCELS, DELINQ, PERMITS, ECHO, FMCSA, PPP, USASP, STG, STC, DTLA, IDB, IPEA, NHV, DCA, EDG, IHR, IWC, IRS, TRI, WARN, SR311, SIR, LM20, VISA, IDFPR, WHD, CDG, DETAIL_LITE, NEWS_UPDATED, CA, AWC: [...AWC], upper: [...KEEP_UPPER] });
  function useState(k) {
    CONTACTS = k.CONTACTS; OVERRIDES = k.OVERRIDES; AXLE = k.AXLE; INACTIVE = k.INACTIVE; Object.assign(AXLE_CONTACTS, k.AXLE_CONTACTS);
    MERGENT = k.MERGENT; Object.assign(MERGENT_CONTACTS, k.MERGENT_CONTACTS); PTA = k.PTA; COUNTY = k.COUNTY; VERIFIED = k.VERIFIED; LICENSED = k.LICENSED;
    NLRB = k.NLRB; CONTRACTS = k.CONTRACTS; ENV = k.ENV; OWNERS = k.OWNERS; SBIF = k.SBIF; TIF = k.TIF; FOOD = k.FOOD; NOF = k.NOF; TIFWORKS = k.TIFWORKS;
    OSHA = k.OSHA; ITA = k.ITA; BLDG = k.BLDG; LOBBY = k.LOBBY; POL = k.POL; SLOB = k.SLOB; FEDC = k.FEDC; ASB = k.ASB; CERT = k.CERT; TAXEX = k.TAXEX; CITYLAND = k.CITYLAND; CITYSVC = k.CITYSVC; PAY = k.PAY; PARCELS = k.PARCELS; DELINQ = k.DELINQ; PERMITS = k.PERMITS; ECHO = k.ECHO; FMCSA = k.FMCSA; PPP = k.PPP; USASP = k.USASP; STG = k.STG; STC = k.STC; DTLA = k.DTLA; IDB = k.IDB; IPEA = k.IPEA; NHV = k.NHV; DCA = k.DCA; EDG = k.EDG; IHR = k.IHR; IWC = k.IWC; IRS = k.IRS; TRI = k.TRI; WARN = k.WARN; SR311 = k.SR311; SIR = k.SIR; LM20 = k.LM20; VISA = k.VISA; IDFPR = k.IDFPR; WHD = k.WHD; CDG = k.CDG; DETAIL_LITE = k.DETAIL_LITE; NEWS_UPDATED = k.NEWS_UPDATED; CA = k.CA;
    (k.AWC || []).forEach(([key, l]) => AWC.set(key, l)); (k.upper || []).forEach((w) => KEEP_UPPER.add(w));
    licensedView();
    return k.rows;
  }
  function licensedView() {
    if (!LICENSED) SOURCE_STYLE.license = Object.assign({}, SOURCE_STYLE.license, { label: 'City license', short: 'City license' });
    if (!LICENSED && COLOR_BY === 'source') COLOR_BY = 'sector';   // public view: no Source mode (a team member's saved choice is left as is)
  }
  // a pause between the steps of the matching, so the page can draw and still answer clicks and scrolling meanwhile
  const breathe = () => new Promise((ok) => setTimeout(ok, 0));

  /* The map's records. opts.early(rows), when given, is called as soon as the establishments and the team's corrections are
     in, before the slow matching with the other data sources (or, with the copy kept in the browser, before the page sets
     up its filters and list): the map draws these markers first, and puts the finished ones in their place when this
     returns. The early records are to look at only (before the matching, simplified copies). */
  async function loadData(opts) {
    const early = opts && typeof opts.early === 'function' ? opts.early : null;
    const metaReq = fetch('data/meta.json', { cache: 'no-cache' }).then((m) => (m.ok ? m.json() : null)).catch(() => null);
    const stampReq = fetch('admin/data.php?f=stamp', { credentials: 'same-origin', cache: 'no-store' }).then((x) => (x.ok ? x.json() : null)).catch(() => null);
    const keptReq = cacheRun('readonly', (st) => st.get('data'));
    // each data file as it last came, with its fingerprint (see the end of this note), kept under "file:<name>"
    const filesReq = cacheRun('readonly', (st) => st.getAll(IDBKeyRange.bound('file:', 'file:\uffff')));
    const editorReq = loadEditor();
    const meta = await metaReq;
    if (meta) { if (meta.data_downloaded) DATA_DOWNLOADED = meta.data_downloaded; NAICS_VERSION = meta.naics_version || ''; DATA_VERSION = meta.last_update_run || meta.data_downloaded || ''; }
    const stamp = await stampReq;
    const key = stamp && stamp.s ? [CODE_V, DATA_VERSION, stamp.s].join('|') : '';
    const kept = await keptReq;
    if (kept && key && kept.key === key && Array.isArray(kept.state && kept.state.rows)) {
      await editorReq;
      const rows = useState(kept.state);
      ALL_ROWS = rows;
      if (early) { try { early(rows.filter((r) => !r._inactive)); } catch (e) { console.warn('early markers', e); } await breathe(); }
      return rows;
    }
    if (kept && (!stamp || kept.who !== stamp.u)) await cacheClear();   // kept for someone else (or the website can't say who): not to be left here
    /* Something changed, but most files usually haven't: each is asked for with the fingerprint of the copy kept here, and
       the server sends only {"__same": 1} for those that are the same (see KNOWN_H in admin/data.php). The new files are
       kept as they come, before the matching changes them. */
    const FILES = {};
    const keptFiles = (await filesReq) || [];
    if (keptFiles.some((x) => !x || !stamp || x.who !== stamp.u)) { await cacheClear(); keptFiles.length = 0; }   // someone else's: not to be left here
    keptFiles.forEach((x) => { if (x.name && x.h) FILES[x.name] = x; });
    // (a copy taken now: the matching changes the file's objects before the browser gets to store them)
    const keepFile = (name, h, d) => { if (!h || !stamp || !stamp.u || d == null) return;
      try { const c = typeof structuredClone === 'function' ? structuredClone(d) : JSON.parse(JSON.stringify(d)); cacheRun('readwrite', (st) => st.put({ name, h, who: stamp.u, d: c }, 'file:' + name)); } catch (e) { /* not kept */ } };
    // the version param makes browsers fetch the new file right after an update is published
    const v = DATA_VERSION ? '?v=' + encodeURIComponent(DATA_VERSION) : '';
    // everything goes through admin/data.php, which sends each person only what they may see
    const LABEL = { contacts: 'contact details', overrides: 'corrections', inactive: 'closed or inactive places', verified: 'verified places', nlrb: 'union petitions (NLRB)',
      contracts: 'City contracts', env: 'environmental records', owners: 'owners', sbif: 'Small Business Improvement Fund grants', tif: 'TIF projects', food: 'food inspections',
      nof: 'Neighborhood Opportunity Fund grants', tifworks: 'TIF Works grants', osha: 'OSHA inspections', fmcsa: 'motor carrier registrations (FMCSA)', ita: 'OSHA injury reports', bldg: 'building violations', lobby: 'City lobbying', pol: 'political contributions', slobby: 'State lobbying entities', fedc: 'Federal campaign contributions', asb: 'asbestos and demolition notifications', cert: 'certified firms', taxex: 'tax-exempt parcels', pay: 'City payments', parcels: 'property records', delinq: 'delinquent property taxes', permits: 'building permits', sr311: '311 complaints', echo: 'EPA facility compliance', ppp: 'PPP loans', usasp: 'federal contracts and grants', stgrants: 'State grants', stcontracts: 'State contracts', dtla: 'registered temp agencies', idoldebar: 'debarred contractors', idolpea: 'revoked employment agency licenses', idphnh: 'nursing home violations', dceoca: 'State incentive progress reports', edge: 'EDGE tax credit agreements', ihrc: 'Human Rights Commission decisions', iwcc: 'workers\' compensation decisions', irs: 'IRS tax-exempt organizations', tri: 'toxic releases', whd: 'wage and hour cases', cdg: 'Community Development Grants', pta: 'property tax incentives', news: 'news stories' };
    const failed = (f) => { if (LABEL[f] && !LOAD_FAILED.includes(LABEL[f])) LOAD_FAILED.push(LABEL[f]); };
    const one = (f, dflt) => fetchRetry('admin/data.php?f=' + f, { credentials: 'same-origin', cache: 'no-cache' })
      .then((c) => { if (c.ok) return c.json(); if (retryable(c.status)) failed(f); return dflt; }).catch(() => { failed(f); return dflt; });
    // the establishments first: the biggest file, and the map can't start without it
    const resReq = fetchRetry(DATA_URL + v.replace('?', '&') + (FILES.businesses ? '&h=' + FILES.businesses.h : ''), { credentials: 'same-origin', cache: 'no-cache' });
    /* Everything else in one request (data.php?f=bundle): the server works through requests a few at a time, so twenty small
       ones kept the map waiting. A file missing from the reply (or the whole reply failing) is fetched on its own. */
    const BUNDLE = ['contacts', 'overrides', 'axle', 'mergent', 'mergent_added', 'news', 'inactive', 'verified', 'nlrb', 'contracts', 'env', 'owners', 'sbif', 'tif', 'food', 'nof', 'tifworks', 'osha', 'ita', 'bldg', 'lobby', 'pol', 'slobby', 'fedc', 'asb', 'cert', 'taxex', 'cityland', 'citysvc', 'pay', 'parcels', 'delinq', 'permits', 'echo', 'fmcsa', 'ppp', 'usasp', 'stgrants', 'stcontracts', 'dtla', 'idoldebar', 'idolpea', 'idphnh', 'dceoca', 'edge', 'ihrc', 'iwcc', 'irs', 'tri', 'warn', 'sr311', 'sir', 'lm20', 'visa', 'idfpr', 'whd', 'cdg', 'pta', 'cookcounty', 'countyawards'];
    const known = BUNDLE.filter((f) => FILES[f]).map((f) => f + ':' + FILES[f].h).join(',');
    const bundleReq = fetchRetry('admin/data.php?f=bundle&n=' + BUNDLE.join(',') + (known ? '&h=' + known : ''), { credentials: 'same-origin', cache: 'no-cache' })
      .then((c) => (c.ok ? c.json() : null)).catch(() => null)
      .then((b) => { if (!b) return b;
        const hs = b.__h || {}; delete b.__h;
        Object.keys(b).forEach((f) => {
          if (b[f] && b[f].__same === 1) { if (FILES[f]) b[f] = FILES[f].d; else delete b[f]; }   // (a copy gone meanwhile: asked for on its own)
          else keepFile(f, hs[f], b[f]);
        });
        return b; });
    const get = (f, dflt) => bundleReq.then((b) => (b && Object.prototype.hasOwnProperty.call(b, f) ? (b[f] == null ? dflt : b[f]) : one(f, dflt)));
    // every County vendor, to match by name (see applyCountyAwards)
    const awVendReq = fetch('data/cookcounty_award_vendors.json', { cache: 'no-cache' }).then((x) => (x.ok ? x.json() : null)).catch(() => null);
    const contactsReq = get('contacts', {});
    const acronymsReq = fetch('data/acronyms.json', { cache: 'no-cache' }).then((c) => (c.ok ? c.json() : [])).catch(() => []);
    const overridesReq = get('overrides', {}), axleReq = get('axle', null), mergentReq = get('mergent', null), mergentAddedReq = get('mergent_added', null);
    const newsReq = get('news', null), inactiveReq = get('inactive', {}), verifiedReq = get('verified', null), nlrbReq = get('nlrb', null), contractsReq = get('contracts', null), envReq = get('env', null), ownersReq = get('owners', null), sbifReq = get('sbif', null), tifReq = get('tif', null), foodReq = get('food', null), nofReq = get('nof', null), twReq = get('tifworks', null), oshaReq = get('osha', null), itaReq = get('ita', null), bldgReq = get('bldg', null), lobbyReq = get('lobby', null), polReq = get('pol', null), slobReq = get('slobby', null), fedcReq = get('fedc', null), asbReq = get('asb', null), certReq = get('cert', null), taxexReq = get('taxex', null), citylandReq = get('cityland', null), citysvcReq = get('citysvc', null), payReq = get('pay', null), parcelsReq = get('parcels', null), delinqReq = get('delinq', null), permitsReq = get('permits', null), echoReq = get('echo', null), fmcsaReq = get('fmcsa', null), pppReq = get('ppp', null), usaspReq = get('usasp', null), stgReq = get('stgrants', null), stcReq = get('stcontracts', null), dtlaReq = get('dtla', null), idbReq = get('idoldebar', null), ipeaReq = get('idolpea', null), nhvReq = get('idphnh', null), dcaReq = get('dceoca', null), edgReq = get('edge', null), ihrReq = get('ihrc', null), iwcReq = get('iwcc', null), irsReq = get('irs', null), wcfReq = fetch('admin/api.php?action=wc_cases', { credentials: 'same-origin', cache: 'no-store' }).then((x) => (x.ok ? x.json() : null)).catch(() => null), triReq = get('tri', null), warnReq = get('warn', null), sr311Req = get('sr311', null), sirReq = get('sir', null), lm20Req = get('lm20', null), visaReq = get('visa', null), idfprReq = get('idfpr', null), whdReq = get('whd', null), cdgReq = get('cdg', null), ptaReq = get('pta', null), countyReq = get('cookcounty', null), countyAwReq = get('countyawards', null);
    const res = await resReq;
    CONTACTS = ((await contactsReq) || {}).businesses || {};
    OVERRIDES = ((await overridesReq) || {}).businesses || {};
    const learned = await acronymsReq; if (Array.isArray(learned)) learned.forEach((w) => KEEP_UPPER.add(String(w).toUpperCase()));
    await editorReq;
    if (!res.ok) throw new Error(`Could not load ${DATA_URL} (HTTP ${res.status})`);
    AXLE = await axleReq;
    MERGENT = await mergentReq;
    const added = await mergentAddedReq;   // establishments administrators added from the Mergent review
    if (MERGENT && added && Array.isArray(added.employers)) MERGENT.employers = [...(MERGENT.employers || []), ...added.employers];
    INACTIVE = ((await inactiveReq) || {}).businesses || {};
    VERIFIED = await verifiedReq;
    NLRB = await nlrbReq;
    CONTRACTS = await contractsReq;
    ENV = await envReq;
    OWNERS = await ownersReq;
    SBIF = await sbifReq;
    TIF = await tifReq;
    FOOD = await foodReq;
    NOF = await nofReq;
    TIFWORKS = await twReq;
    OSHA = await oshaReq;
    ITA = await itaReq;
    BLDG = await bldgReq;
    LOBBY = await lobbyReq;
    POL = await polReq;
    SLOB = await slobReq;
    FEDC = await fedcReq;
    ASB = await asbReq;
    CERT = await certReq;
    TAXEX = await taxexReq; CITYLAND = await citylandReq; CITYSVC = await citysvcReq;
    PAY = await payReq;
    PARCELS = await parcelsReq;
    DELINQ = await delinqReq;
    PERMITS = await permitsReq;
    ECHO = await echoReq; FMCSA = await fmcsaReq; PPP = await pppReq; USASP = await usaspReq; STG = await stgReq; STC = await stcReq; DTLA = await dtlaReq; IDB = await idbReq; IPEA = await ipeaReq; NHV = await nhvReq; DCA = await dcaReq; EDG = await edgReq; IHR = await ihrReq; IWC = await iwcReq; IRS = await irsReq; WCF = await wcfReq; TRI = await triReq; WARN = await warnReq; SR311 = await sr311Req; SIR = await sirReq; LM20 = await lm20Req; VISA = await visaReq; IDFPR = await idfprReq;
    WHD = await whdReq;
    CDG = await cdgReq;
    PTA = await ptaReq;
    COUNTY = await countyReq;
    LICENSED = !!(AXLE || MERGENT);
    licensedView();
    // the businesses come as columns (field names once, then values; null for an empty field): back to one object each
    // c=3 (see lite_compact in admin/data.php): columns another column decides come back from "d", the businesses that differ
    // from "x", and columns sent as numbers from the lists in "e"
    const fromColumns = (x) => {
      if (!(x && Array.isArray(x.cols) && Array.isArray(x.rows))) return x;
      const d = Object.entries(x.d || {}), e = Object.entries(x.e || {}).map(([c, list]) => [x.cols.indexOf(c), list]).filter(([i]) => i >= 0), ex = x.x || {};
      return x.rows.map((a, ri) => { const o = {};
        e.forEach(([i, list]) => { if (typeof a[i] === 'number') a[i] = list[a[i]]; });
        x.cols.forEach((c, i) => { o[c] = a[i] == null ? '' : a[i]; });
        d.forEach(([c, [key, map]]) => { const v = map[key ? String(o[key] ?? '') : '']; o[c] = v == null ? '' : v; });
        const xr = ex[ri]; if (xr) Object.entries(xr).forEach(([c, v]) => { o[c] = v == null ? '' : v; });
        return o; }); };
    DETAIL_LITE = /[?&]c=[23]\b/.test(DATA_URL);
    let biz = await res.json();
    if (biz && biz.__same === 1) {
      if (FILES.businesses) biz = FILES.businesses.d;
      else { const again = await fetchRetry(DATA_URL + v.replace('?', '&'), { credentials: 'same-origin', cache: 'no-cache' }); if (!again.ok) throw new Error(`Could not load ${DATA_URL} (HTTP ${again.status})`); biz = await again.json(); }
    } else if (biz && biz.__h) keepFile('businesses', biz.__h, biz);
    let rows = fromColumns(biz);
    if (early) {
      try { early(earlyRows(rows)); } catch (e) { console.warn('early markers', e); }
      await breathe();
    }
    for (const step of [applyAxle, applyMergent, applyVerified, applyNlrb, applyContracts, applyEnv, applySbif, applyTif, applyFood, applyNof, applyTifWorks, applyOsha, applyIrs, applyWhd, applyIta, applyBldg, applyAsb, applyCert, applyTaxex, applyParcels, applyPermits, (rows) => attachSites(ECHO, '_echo', echoSum)(rows), (rows) => attachSites(FMCSA, '_mc', mcSum)(rows), (rows) => attachSites(PPP, '_ppp', pppSum)(rows), (rows) => attachSites(USASP, '_usasp', usaSum)(rows), (rows) => attachSites(STG, '_stg', stgSum)(rows), (rows) => attachSites(STC, '_stc', stcSum)(rows), (rows) => attachSites(DTLA, '_dtla', idolSum)(rows), (rows) => { rows.forEach((r) => { if (r._dtla && r._dtla.reg) r._dtlaReg = r._dtla; }); return rows; }, (rows) => attachSites(IDB, '_debar', idolSum)(rows), (rows) => attachSites(IPEA, '_pea', idolSum)(rows), (rows) => attachSites(NHV, '_nh', nhSum)(rows), (rows) => attachSites(DCA, '_dca', dcaSum)(rows), (rows) => attachSites(EDG, '_edge', edgeSum)(rows), (rows) => attachSites(IHR, '_ihrc', ihrcSum)(rows), (rows) => attachSites(IWC, '_iwcc', iwcSum)(rows), applyWcFound, (rows) => attachSites(TRI, '_tri', triSum)(rows), (rows) => attachSites(WARN, '_warn', warnSum)(rows), applySr311, (rows) => attachSites(SIR, '_sir', sirSum)(rows), (rows) => attachSites(LM20, '_lm20', lm20Sum)(rows), (rows) => attachSites(VISA, '_visa', visaSum)(rows), (rows) => attachSites(IDFPR, '_idfpr', idfprSum)(rows), applyLobby, applyPol, applyFed, applyFede, applyFedo, applySlob, applyCdg, applyPta, applyOverrides, applyCitySvc, applyCityland]) {
      rows = step(rows);
      if (early) await breathe();
    }
    rows.forEach((r) => { const k = [idOf(r), ...splitList(r.all_site_ids)].find((id) => INACTIVE[id]); if (k) { r._inactive = INACTIVE[k]; r._inactiveKey = k; } });
    applyMerges(rows);
    rows = consolidateOwn(rows);
    rows.forEach((r) => { if (r._contracts) { const p = payOf(r._contracts.keys); if (p) r._pay = p; } });   // City payments, after merges join contracts
    applyCounty(rows);
    { const av = await awVendReq, ca = await countyAwReq; if (ca && av) ca.shards = av.shards; applyCountyAwards(rows, ca, av); }
    applyNews(rows, await newsReq);
    ALL_ROWS = rows;
    if (LOAD_FAILED.length) showLoadFailed();
    // kept for next time, as it is now (before the page adds its own working fields); not when part of it failed to load
    else if (key) { try { const value = { key, who: stamp.u, at: Date.now(), state: keepState(rows) }; cacheRun('readwrite', (st) => st.put(value, 'data')); } catch (e) { /* not kept */ } }
    return rows;
  }
  /* The establishments as the map first draws them (see loadData's opts.early): where each is, its name and its industry,
     with the team's corrections and (for the team) the Data Axle industry; closed and merged ones left out. Copies, so the
     matching that follows works on the records as they came. */
  function earlyRows(rows) {
    const out = [];
    rows.forEach((r) => {
      const ids = [idOf(r), ...splitList(r.all_site_ids)];
      if (ids.some((id) => INACTIVE[id])) return;
      let x = null;
      const ax = AXLE && AXLE.info ? ids.map((id) => AXLE.info[id]).find(Boolean) : null;
      if (ax) { x = Object.assign({}, r, (ax.naics && ax.naics['NAICS CODE']) ? ax.naics : {}); x._axle = ax; }
      const vf = !LICENSED && VERIFIED && VERIFIED.fields ? VERIFIED.fields[ids[0]] : null, n = vf && vf.industry && vf.industry.value;
      if (n && n.code) x = Object.assign(x || Object.assign({}, r), { 'NAICS CODE': n.code, 'NAICS TITLE': n.title, 'NAICS 2-DIGIT': n.code.slice(0, 2), 'NAICS SECTOR': n.sector });
      const o = OVERRIDES[overrideKey(r)];
      if (o && o.fields) x = Object.assign(x || Object.assign({}, r), o.fields);
      out.push(x || r);
    });
    return out;
  }

  /* ---- News stories (admin/private/news.json, through data.php?f=news): the stories the team has checked, on their place's
     record as r._news = {stories: [{t, u, o, d, l}], n, latest}. A story about a record merged into another goes on the one
     kept. For the team, r._newsReview = how many stories found for the place are waiting to be checked. */
  let NEWS_UPDATED = '';
  function applyNews(rows, N) {
    if (!N || !N.places) return;
    NEWS_UPDATED = N.updated || '';
    const bySite = new Map();
    rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((s) => { if (!bySite.has(s)) bySite.set(s, r); }));
    const at = (id) => { let r = bySite.get(id); if (r && r._mergedInto) r = bySite.get(r._mergedInto.id) || r; return r; };
    Object.entries(N.places).forEach(([id, list]) => {
      const r = at(id); if (!r || !Array.isArray(list)) return;
      const x = r._news || (r._news = { stories: [], n: 0, latest: '' });
      list.forEach(([t, u, o, d, l]) => { if (u && !x.stories.some((y) => y.u === u)) x.stories.push({ t: t || u, u, o: o || '', d: d || '', l: l || '' }); });
      x.stories.sort((a, b) => b.d.localeCompare(a.d)); x.n = x.stories.length; x.latest = x.stories.length ? x.stories[0].d : '';
    });
    Object.entries(N.review || {}).forEach(([id, n]) => { const r = at(id); if (r) r._newsReview = (r._newsReview || 0) + n; });
  }

  // ---- Merged records: an administrator said two listings are the same business. The one merged away stays inactive
  //      ("Merged into …"); the one kept shows its Data Axle and Mergent details, contacts and name.
  /* ---- Unconfirmed businesses: an address with public records (building violations, 311, permits, lobbying, ...) whose only
     business on file is a Data Axle or Mergent listing. The update tools give the records a place of their own there (_own),
     one per source and listing; the visitor, who can't see the listing, would get several places at one spot, each under
     the listing's name. They become one place, under the address, marked unconfirmed, with the listings' names as a note.
     For the team the records join the listing itself, which is marked unconfirmed the same way. */
  const PUBLIC_FIELDS = SOURCE_FIELDS.map(([f]) => f).filter((f) => f !== '_verified');
  /* The business names that public records joined to a place give, each with the record's latest date (ISO; a year alone
     counts as that year's end) and its source: certified firms, City and State lobbying, Illinois and federal campaign
     contributions, OSHA inspections, Wage and Hour cases, NLRB petitions, EPA (ECHO and TRI), and tax-exempt parcels (the parcel's owner, only where it is like a listing's name). "Current" is
     within the last 24 months. */
  const CURRENT_MONTHS = 24;
  const currentSince = () => { const d = new Date(); d.setMonth(d.getMonth() - CURRENT_MONTHS); return d.toISOString().slice(0, 10); };
  const yearEnd = (y) => (y ? String(y) + '-12-31' : '');
  function publicNamesOf(r, listed) {
    const out = [], add = (name, date, src, when) => { name = clean(name); if (name) out.push({ name, date: date || '', src, when }); };
    const today = new Date().toISOString().slice(0, 10);
    if (r._cert) r._cert.s.forEach((g) => (g.firms || []).forEach((f) => add(f[1] || f[0], !f[6] || f[6] >= today ? today : (f[6] || f[4]), 'Certified firms (City of Chicago)', !f[6] ? 'certification current' : f[6] >= today ? 'certified through ' + unconfDay(f[6]) : '')));
    if (r._lobby) r._lobby.s.forEach((g) => add(g.employer, yearEnd(g.latest), 'City lobbying (Chicago Board of Ethics)'));
    if (r._slob) r._slob.ents.forEach((e) => add(e[1], yearEnd((e[4] || []).slice().sort().pop()), 'State lobbying (Illinois Secretary of State)'));
    if (r._pol) r._pol.s.forEach((g) => add(g.donor, g.latest, 'Political contributions (Illinois State Board of Elections)'));
    if (r._fedc) r._fedc.s.forEach((g) => add(g.donor, g.latest, 'Federal campaign contributions (FEC)'));
    // OSHA inspections, Wage and Hour cases and NLRB petitions: the employer's name, where it is like a listing's name (at
    // an address the employer can be a contractor working there)
    const like = (n) => !listed.length || sameBusiness(n, listed, false);
    const iso = (d) => { d = String(d || ''); const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(d), u = /^(\d{1,2})\/(\d{1,2})\/(\d{4})/.exec(d);
      return m ? m[0] : u ? `${u[3]}-${u[1].padStart(2, '0')}-${u[2].padStart(2, '0')}` : (Date.parse(d) ? new Date(d).toISOString().slice(0, 10) : ''); };
    if (r._osha) r._osha.insp.forEach((i) => { if (i.e && !i.pw && like(i.e)) add(i.e, iso(i.d), 'OSHA inspections (U.S. Department of Labor)'); });
    if (r._whd) r._whd.cases.forEach((c) => { const n = c.pw ? '' : [c.e, c.legal].find((x) => x && like(x)); if (n) add(n, iso(c.d), 'Wage and Hour cases (U.S. Department of Labor)'); });
    if (r._nlrb) (r._nlrb.petitions || []).forEach((q) => { if (q.employer && like(q.employer)) add(q.employer, iso(q.filed), 'NLRB petitions'); });
    // EPA: the facility's name in ECHO (its latest inspection, enforcement or report) and in the Toxics Release Inventory
    if (r._echo) r._echo.s.forEach((g) => { const d = g.d || {}; if (g.name && like(g.name)) add(g.name, ['lastInsp', 'lastInf', 'lastForm', 'lastPen'].map((k) => iso(d[k])).sort().pop(), 'EPA facility compliance (ECHO)'); });
    // FMCSA: the carrier's name (or d/b/a) on its motor carrier registration, as of its latest update (form MCS-150)
    if (r._mc) r._mc.s.forEach((g) => { const n = [g.name, g.dba].find((x) => x && like(x)); if (n) add(n, iso((g.d || {}).mcs), 'Motor carrier registration (FMCSA)'); });
    if (r._tri) r._tri.s.forEach((g) => { if (g.name && like(g.name)) add(g.name, yearEnd(Object.keys(g.y || {}).sort().pop()), 'EPA Toxics Release Inventory'); });
    if (r._taxex) r._taxex.s.forEach((g) => (g.p || []).forEach((x) => { if (x[1] && listed.length && sameBusiness(x[1], listed, true)) add(x[1], yearEnd((x[3] || []).slice().sort().pop()), 'Tax-exempt property (Cook County Assessor)'); }));
    return out.sort((a, b) => b.date.localeCompare(a.date));
  }
  function consolidateOwn(rows) {
    const groups = new Map();
    rows.forEach((r) => {
      if (!r._own || r._mergedInto) return;
      const k = addrKey(r.ADDRESS) || (r.LATITUDE + ',' + r.LONGITUDE);
      if (!groups.has(k)) groups.set(k, []); groups.get(k).push(r);
    });
    const drop = new Set(), since = currentSince();
    groups.forEach((list) => {
      const lead = list[0], ids = [];
      list.slice(1).forEach((r) => {
        Object.keys(r).forEach((f) => { if (f[0] === '_' && !(f in lead)) lead[f] = r[f]; });
        ids.push(idOf(r), ...splitList(r.all_site_ids)); drop.add(r);
      });
      if (ids.length) lead.all_site_ids = [...new Set([...splitList(lead.all_site_ids), ...ids])].join('; ');
      const listed = [...new Set(list.map((r) => titleCaseName(r._ownName)).filter(Boolean))];
      // a City service (fire or police station, school, library, Park District building): confirmed, under the City's name for it
      if (lead._citysvc) { lead['DOING BUSINESS AS NAME'] = lead._citysvc.name; lead['LEGAL NAME'] = ''; if (listed.length) lead.other_names = listed.join('; ');
        if (!lead._inactive) { const off = list.find((r) => r._inactive); if (off) { lead._inactive = off._inactive; lead._inactiveKey = off._inactiveKey; } }
        return; }
      // a City office on City-owned land: confirmed by the City's land inventory, under its listed name (or as City property)
      const co = cityOffice(lead, listed);
      if (co) { lead._cityOffice = co; lead['DOING BUSINESS AS NAME'] = co.name || 'City of Chicago property (' + cityOrg(co.org) + ')'; lead['LEGAL NAME'] = '';
        if (!lead._inactive) { const off = list.find((r) => r._inactive); if (off) { lead._inactive = off._inactive; lead._inactiveKey = off._inactiveKey; } }
        return; }
      // its name: the latest a public record gives (a current one first); otherwise the address
      const pub = publicNamesOf(lead, listed), cur = pub.find((x) => x.date >= since), best = cur || pub[0];
      lead._unconfirmed = { listed, pub: best || null, stale: !cur };
      lead['DOING BUSINESS AS NAME'] = best ? best.name : lead.ADDRESS; lead['LEGAL NAME'] = '';
      if (!lead._inactive) { const off = list.find((r) => r._inactive); if (off) { lead._inactive = off._inactive; lead._inactiveKey = off._inactiveKey; } }
    });
    // the team: a Data Axle or Mergent listing that public records joined, not confirmed by a license or the project team
    if (LICENSED) rows.forEach((r) => {
      if (r._unconfirmed || r._citysvc || r._mergedInto || !/^(axle|mergent)$/.test(r._source || '') || (r._public && r._public.shown) || r._check || licensesOf(r).length || r._idfpr) return;
      if (!PUBLIC_FIELDS.some((f) => hasAny(r[f]))) return;
      const listed = [nameOf(r), ...splitList(r.other_names)].filter(Boolean);
      const co = cityOffice(r, listed); if (co) { r._cityOffice = co; return; }
      const pub = publicNamesOf(r, listed), cur = pub.find((x) => x.date >= since);
      r._unconfirmed = { listed: [], pub: cur || pub[0] || null, stale: !cur, team: r._source === 'axle' ? 'Data Axle' : 'Mergent' };
    });
    return drop.size ? rows.filter((r) => !drop.has(r)) : rows;
  }
  const unconfDay = (iso) => { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || ''); return !m ? '' : m[2] === '12' && m[3] === '31' ? m[1] : `${+m[2]}/${+m[3]}/${m[1]}`; };
  const unconfTag = (r) => (r._unconfirmed.stale ? 'Unconfirmed · may no longer be here' : 'Unconfirmed business');
  function unconfirmedHtml(r) {
    const u = r._unconfirmed; if (!u) return '';
    const title = normName(nameOf(r)), p = u.pub;
    const ns = u.listed.filter((n) => normName(n) !== title).map((n) => `<b>${esc(n)}</b>`);
    const list = ns.length > 1 ? ns.slice(0, -1).join(', ') + ' and ' + ns[ns.length - 1] : ns[0];
    const head = `<b>Unconfirmed business${u.stale ? '; it may no longer be here' : ''}.</b> `;
    const nobody = 'No City or State license or check by the project team confirms a business here.';
    let body;
    if (u.team) body = `Known from ${esc(u.team)}. ${nobody} ` + (!p ? 'No public record names this business.'
      : u.stale ? `A public record last named it in ${esc(unconfDay(p.date))} (${esc(p.src)}); none has in the last ${CURRENT_MONTHS} months.`
      : `A public record named it in the last ${CURRENT_MONTHS} months (${esc(p.src)}, ${p.when ? esc(p.when) : esc(unconfDay(p.date))}).`);
    else if (p) body = `The name comes from public records: ${esc(p.src)}, ${p.when ? esc(p.when) : (u.stale ? 'last dated ' : 'dated ') + esc(unconfDay(p.date))}${u.stale ? `; no public record has named it in the last ${CURRENT_MONTHS} months` : ''}. ${nobody}`;
    else body = `The public records below are for this address, but no public record names the business here. ${nobody}`;
    return `<div class="popup-unconf" role="note">${head}${body}` +
      (ns.length ? ` Business data sources have indicated that ${list} ${ns.length > 1 ? 'were once names of businesses' : 'was once the name of the business'} at this location.` : '') + '</div>';
  }
  // the marker of an unconfirmed business: a dashed gray ring with no fill
  const unconfRing = (size, border) => `<span style="display:block;box-sizing:border-box;width:${size}px;height:${size}px;border-radius:50%;border:${border}px dashed #5f6672;background:rgba(255,255,255,.85)"></span>`;
  function applyMerges(rows) {
    const bySite = new Map();
    rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((s) => { if (!bySite.has(s)) bySite.set(s, r); }));
    rows.forEach((d) => {
      const x = d._inactive; if (!x || x.reason !== 'merged' || !x.into) return;
      const t = bySite.get(x.into); if (!t || t === d || t._inactive) return;
      const tid = idOf(t), did = idOf(d);
      (t._merged = t._merged || []).push({ id: did, key: d._inactiveKey || did, name: nameOf(d), address: addrOf(d),
        source: d._source === 'mergent' ? 'Mergent (D&B)' : SOURCE_STYLE[sourceOf(d)].label, by: x.by || '', marked: x.marked || '' });
      d._mergedInto = { id: tid, name: nameOf(t) };
      if (d._axle && !t._axle) t._axle = d._axle;
      else if (d._axle) t._axle = Object.assign({}, t._axle, { also: [...(t._axle.also || []), d._axle.name || nameOf(d)] });
      if (d._mergent && !t._mergent) t._mergent = d._mergent;
      else if (d._mergent) t._mergent = Object.assign({}, t._mergent, { also: [...(t._mergent.also || []), d._mergent.name || nameOf(d)] });
      [AXLE_CONTACTS, MERGENT_CONTACTS].forEach((m) => {
        if (m[did]) m[tid] = [...(m[tid] || []), ...m[did].filter((c) => !(m[tid] || []).some((y) => y[0] === c[0] && y[1] === c[1]))];
      });
      const ck = contactKey(d); if (CONTACTS[ck] && !CONTACTS[contactKey(t)]) CONTACTS[tid] = CONTACTS[ck];
      mergePublicRecords(t, d);
    });
  }
  // A record from a public source (a grant, contract, inspection, petition or tax incentive) merged into a business: its
  // records go on the business's popup, filters and counts
  function mergePublicRecords(t, d) {
    const later = (a, b) => ((a || '') > (b || '') ? a : b);
    ['_sbif', '_tif', '_nof', '_tw'].forEach((k) => { const a = t[k], g = d[k]; if (!g) return;
      t[k] = a ? Object.assign({}, a, { projects: [...a.projects, ...g.projects], total: (a.total || 0) + (g.total || 0), latest: later(a.latest, g.latest) }) : g; });
    if (d._pta) { const a = t._pta, g = d._pta; t._pta = a ? { projects: [...a.projects, ...g.projects], savings: (a.savings || 0) + (g.savings || 0), latest: later(a.latest, g.latest) } : g; }
    if (d._cdg) { const aw = [...(t._cdg ? t._cdg.awards : []), ...d._cdg.awards].sort((a, b) => (b.date || '').localeCompare(a.date || ''));
      t._cdg = t._cdg ? { awards: aw, latest: aw.reduce((m, a) => (a.date > m ? a.date : m), ''), total: aw.reduce((n, a) => n + (a.amount || 0), 0) } : d._cdg; }
    if (d._nlrb) t._nlrb = t._nlrb ? Object.assign({}, t._nlrb, { petitions: [...t._nlrb.petitions, ...d._nlrb.petitions] }) : d._nlrb;
    if (d._whd) t._whd = t._whd ? whdSum([...t._whd.cases, ...d._whd.cases].sort((a, b) => b.d.localeCompare(a.d))) : d._whd;
    if (d._ita) t._ita = t._ita ? itaSum([...t._ita.y, ...d._ita.y], [...(t._ita.xc || []), ...(d._ita.xc || [])]) : d._ita;
    if (d._tri) t._tri = t._tri ? triSum([...t._tri.s, ...d._tri.s.filter((g) => !t._tri.s.includes(g))]) : d._tri;
    if (d._idfpr) t._idfpr = t._idfpr ? idfprSum([...t._idfpr.s, ...d._idfpr.s.filter((g) => !t._idfpr.s.includes(g))]) : d._idfpr;
    if (d._visa) t._visa = t._visa ? visaSum([...t._visa.s, ...d._visa.s.filter((g) => !t._visa.s.includes(g))]) : d._visa;
    if (d._lm20) t._lm20 = t._lm20 ? lm20Sum([...t._lm20.s, ...d._lm20.s.filter((g) => !t._lm20.s.includes(g))]) : d._lm20;
    if (d._sir) t._sir = t._sir ? sirSum([...t._sir.s, ...d._sir.s.filter((g) => !t._sir.s.includes(g))]) : d._sir;
    if (d._sr311) t._sr311 = t._sr311 ? sr311Sum([...t._sr311.s, ...d._sr311.s.filter((g) => !t._sr311.s.includes(g))]) : d._sr311;
    if (d._warn) t._warn = t._warn ? warnSum([...t._warn.s, ...d._warn.s.filter((g) => !t._warn.s.includes(g))]) : d._warn;
    if (d._mc) t._mc = t._mc ? mcSum([...t._mc.s, ...d._mc.s.filter((g) => !t._mc.s.includes(g))]) : d._mc;
    if (d._echo) t._echo = t._echo ? echoSum([...t._echo.s, ...d._echo.s.filter((g) => !t._echo.s.includes(g))]) : d._echo;
    if (d._ppp) t._ppp = t._ppp ? pppSum([...t._ppp.s, ...d._ppp.s.filter((g) => !t._ppp.s.includes(g))]) : d._ppp;
    ['_dtla', '_debar', '_pea'].forEach((f) => { if (d[f]) t[f] = t[f] ? idolSum([...t[f].s, ...d[f].s.filter((g) => !t[f].s.includes(g))]) : d[f]; });
    if (t._dtla && t._dtla.reg) t._dtlaReg = t._dtla;
    if (d._irs) t._irs = t._irs ? irsSum([...new Set([...t._irs.eins, ...d._irs.eins])]) : d._irs;
    if (d._iwcc) t._iwcc = t._iwcc ? iwcSum([...t._iwcc.s, ...d._iwcc.s.filter((g) => !t._iwcc.s.includes(g))]) : d._iwcc;
    if (d._ihrc) t._ihrc = t._ihrc ? ihrcSum([...t._ihrc.s, ...d._ihrc.s.filter((g) => !t._ihrc.s.includes(g))]) : d._ihrc;
    if (d._edge) t._edge = t._edge ? edgeSum([...t._edge.s, ...d._edge.s.filter((g) => !t._edge.s.includes(g))]) : d._edge;
    if (d._dca) t._dca = t._dca ? dcaSum([...t._dca.s, ...d._dca.s.filter((g) => !t._dca.s.includes(g))]) : d._dca;
    if (d._nh) t._nh = t._nh ? nhSum([...t._nh.s, ...d._nh.s.filter((g) => !t._nh.s.includes(g))]) : d._nh;
    if (d._stg) t._stg = t._stg ? stgSum([...t._stg.s, ...d._stg.s.filter((g) => !t._stg.s.includes(g))]) : d._stg;
    if (d._stc) t._stc = t._stc ? stcSum([...t._stc.s, ...d._stc.s.filter((g) => !t._stc.s.includes(g))]) : d._stc;
    if (d._usasp) t._usasp = t._usasp ? usaSum([...t._usasp.s, ...d._usasp.s.filter((g) => !t._usasp.s.includes(g))]) : d._usasp;
    if (d._permits) t._permits = t._permits ? permitsSum([...t._permits.s, ...d._permits.s.filter((g) => !t._permits.s.includes(g))]) : d._permits;
    if (d._parcels) t._parcels = t._parcels ? parcelsSum([...t._parcels.s, ...d._parcels.s.filter((g) => !t._parcels.s.includes(g))]) : d._parcels;
    if (d._citysvc && !t._citysvc) t._citysvc = d._citysvc;
    if (d._relief) t._relief = [...(t._relief || []), ...d._relief.filter((x) => !(t._relief || []).some((y) => y.key === x.key))];
    if (d._cityland) t._cityland = t._cityland ? citylandSum([...t._cityland.s, ...d._cityland.s.filter((g) => !t._cityland.s.includes(g))]) : d._cityland;
    if (d._taxex) t._taxex = t._taxex ? taxexSum([...t._taxex.s, ...d._taxex.s.filter((g) => !t._taxex.s.includes(g))]) : d._taxex;
    if (d._cert) t._cert = t._cert ? certSum([...t._cert.s, ...d._cert.s.filter((g) => !t._cert.s.includes(g))]) : d._cert;
    if (d._asb) t._asb = t._asb ? asbSum([...t._asb.s, ...d._asb.s.filter((g) => !t._asb.s.includes(g))]) : d._asb;
    if (d._fedo) t._fedo = t._fedo ? fedoSum([...t._fedo.s, ...d._fedo.s.filter((g) => !t._fedo.s.includes(g))]) : d._fedo;
    if (d._fede) t._fede = t._fede ? fedeSum([...t._fede.s, ...d._fede.s.filter((g) => !t._fede.s.includes(g))]) : d._fede;
    if (d._fedc) t._fedc = t._fedc ? fedSum([...t._fedc.s, ...d._fedc.s.filter((g) => !t._fedc.s.includes(g))]) : d._fedc;
    if (d._slob) t._slob = t._slob ? slobSum([...t._slob.s, ...d._slob.s.filter((g) => !t._slob.s.includes(g))]) : d._slob;
    if (d._pol) t._pol = t._pol ? polSum([...t._pol.s, ...d._pol.s.filter((g) => !t._pol.s.includes(g))]) : d._pol;
    if (d._lobby) t._lobby = t._lobby ? lobbySum([...t._lobby.s, ...d._lobby.s.filter((g) => !t._lobby.s.includes(g))]) : d._lobby;
    if (d._bldg) t._bldg = t._bldg ? bldgSum([...t._bldg.s, ...d._bldg.s.filter((g) => !t._bldg.s.includes(g))]) : d._bldg;
    if (d._osha) t._osha = t._osha ? oshaSum([...t._osha.insp, ...d._osha.insp].sort((a, b) => b.d.localeCompare(a.d))) : d._osha;
    if (d._contracts) { const a = t._contracts, v = d._contracts;
      t._contracts = a ? Object.assign({}, a, { keys: [...a.keys, ...v.keys], n: a.n + v.n, total: a.total + v.total, first: [a.first, v.first].filter(Boolean).sort()[0] || '',
        ags: [...new Set([...(a.ags || []), ...(v.ags || [])])], rh: [...(a.rh || []), ...(v.rh || [])] }) : v; }
    ['_env', '_food'].forEach((k) => { if (d[k] && !t[k]) t[k] = d[k]; });   // (one each: the business's own stays when it has one)
  }
  let ALL_ROWS = [];

  // ---- Data Axle: put its details (and NAICS code) on businesses already on the map, and add the employers it lists
  //      that have no City license. An employer that has since turned up in the license data (same street address,
  //      same name) is not shown twice: its Data Axle details go onto the licensed business instead.
  const NAME_STOP = /\b(INC|INCORPORATED|LLC|L L C|CORP|CORPORATION|CO|COMPANY|LTD|THE|DBA|NFP|OF|AND|A)\b/g;
  const normName = memoStr((s) => clean(s).toUpperCase().replace(/[^A-Z0-9 ]/g, ' ').replace(NAME_STOP, ' ').replace(/\s+/g, ' ').trim());
  const GENERIC_WORDS = new Set(('AUTO AUTOMOTIVE REPAIR REPAIRS SERVICE SERVICES SVC SVCS CENTER CTR STORE STORES FOOD FOODS GROCERY GROCERIES MARKET ' +
    'RESTAURANT REST CHICAGO LITTLE VILLAGE LAWNDALE INTERNATIONAL INTL CHURCH SHOP SALES BODY TIRE TIRES SUPPLY SUPPLIES FASHION FASHIONS BEAUTY ' +
    'SALON INSURANCE TAX GROUP ENTERPRISES TRAVEL TOURS MART LIQUOR LIQUORS EXPRESS PIZZA TACOS TAQUERIA CORP WIRELESS MOBILE CLEANERS MUFFLER ' +
    'BRAKE COMMUNITY HEALTH MEDICAL CLINIC DENTAL FAMILY STUDIO JEWELRY JEWELERS JEWELERY SPORT SPORTS SHOES STAFFING TRAILER TRUCK TRUCKS BRIDAL ' +
    'BOUTIQUE PRODUCTIONS DESIGN DESIGNS WASH LAUNDRY LAUNDROMAT CELLULAR PHONE PHONES BAKERY PANADERIA CARNICERIA DOLLAR DISCOUNT PLUS').split(' '));
  const addrKey = memoStr(function (a) {
    const m = clean(a).toUpperCase().replace(/[.,]/g, ' ').replace(/\s+1\/2\b/, '').replace(/\s+/g, ' ')
      .match(/^(\d+)(?:\s*-\s*\d+)?\s+([NSEW])\s+(\S+)/);
    return m ? `${m[1]} ${m[2]} ${m[3].replace(/^(\d+)(ST|ND|RD|TH)$/, '$1')}` : '';
  });
  function sameBusiness(name, others, strict) {
    const a = normName(name); if (!a || a === 'N A') return false;
    return others.some((o) => {
      const b = normName(o); if (!b || b === 'N A') return false;
      if (a === b) return true;
      const wa = a.split(' '), wb = b.split(' ');
      const inside = (x, y) => x.every((w) => y.includes(w));
      if (Math.min(a.length, b.length) >= 5 && (inside(wa, wb) || inside(wb, wa))) return true;
      if (strict) return false;
      return wa.some((w) => w.length >= 4 && !GENERIC_WORDS.has(w) && wb.includes(w));
    });
  }
  function applyAxle(rows) {
    if (!AXLE) return rows;
    const version = AXLE.naics_version || '2022';
    const bySite = new Map(), byAddr = new Map();
    rows.forEach((r) => {
      [idOf(r), ...splitList(r.all_site_ids)].forEach((s) => { if (!bySite.has(s)) bySite.set(s, r); });
      const k = addrKey(r.ADDRESS); if (k) { if (!byAddr.has(k)) byAddr.set(k, []); byAddr.get(k).push(r); }
    });
    const put = (r, e) => {
      if (r._axle) return;
      const n = e.naics || {};
      if (n['NAICS CODE']) {
        if (n['NAICS CODE'] !== clean(r['NAICS CODE']))
          r._prevNaics = { code: clean(r['NAICS CODE']), title: clean(r['NAICS TITLE']), sector: clean(r['NAICS SECTOR']), source: clean(r['NAICS SOURCE']) };
        Object.assign(r, n);
        r._naicsVersion = version;
      }
      r._axle = e;
      if (e.contacts && e.contacts.length) AXLE_CONTACTS[idOf(r)] = e.contacts;
    };
    Object.entries(AXLE.info || {}).forEach(([id, e]) => { const r = bySite.get(id); if (r) put(r, e); });
    const NK = ['NAICS CODE', 'NAICS TITLE', 'NAICS 2-DIGIT', 'NAICS SECTOR', 'NAICS SOURCE', 'NAICS 8-DIGIT', 'NAICS 8-DIGIT TITLE'];
    (AXLE.employers || []).forEach((src) => {
      const rec = Object.assign({}, src), ax = rec.axle || {}; delete rec.axle;
      const here = byAddr.get(addrKey(rec.ADDRESS)) || [];
      const twin = here.find((r) => sameBusiness(rec['DOING BUSINESS AS NAME'], [r['DOING BUSINESS AS NAME'], r['LEGAL NAME'], ...splitList(r.other_names)], here.length >= 3));
      if (twin) { put(twin, { naics: Object.fromEntries(NK.map((k) => [k, rec[k]])), details: ax.details, contacts: ax.contacts, more: ax.more, name: rec['DOING BUSINESS AS NAME'] }); return; }
      rec._source = 'axle'; rec._axle = { details: ax.details || {}, contacts: ax.contacts || [], more: ax.more || [], located: ax.located || '' }; rec._naicsVersion = version;
      if (ax.contacts && ax.contacts.length) AXLE_CONTACTS[idOf(rec)] = ax.contacts;
      rows.push(rec);
    });
    return rows;
  }

  // ---- Mergent: its details go in their own popup section (its NAICS code doesn't replace the map's); approved
  //      Mergent-only establishments are added like Data Axle employers, unless one has since appeared at the same address
  function applyMergent(rows) {
    if (!MERGENT) return rows;
    const bySite = new Map(), byAddr = new Map();
    rows.forEach((r) => {
      [idOf(r), ...splitList(r.all_site_ids)].forEach((s) => { if (!bySite.has(s)) bySite.set(s, r); });
      const k = addrKey(r.ADDRESS); if (k) { if (!byAddr.has(k)) byAddr.set(k, []); byAddr.get(k).push(r); }
    });
    // a business can get Mergent data from more than one D&B record: the first leads, the others add their names and contacts
    const put = (r, e) => {
      const id = idOf(r), have = MERGENT_CONTACTS[id] || [];
      if (e.contacts && e.contacts.length) MERGENT_CONTACTS[id] = [...have, ...e.contacts.filter((c) => !have.some((x) => x[0] === c[0] && x[1] === c[1]))];
      if (!r._mergent) { r._mergent = e; return; }
      const nm = e.name || '';
      r._mergent = Object.assign({}, r._mergent, { also: [...(r._mergent.also || []), ...(nm ? [nm] : [])], more: [...(r._mergent.more || []), ...(e.more || [])] });
    };
    Object.entries(MERGENT.info || {}).forEach(([id, e]) => { const r = bySite.get(id); if (r) put(r, e); });
    (MERGENT.employers || []).forEach((src) => {
      const rec = Object.assign({}, src), mg = rec.mergent || {}; delete rec.mergent;
      // attached during the Mergent review: same business as one already on the map
      const attached = rec.ATTACH_TO && bySite.get(rec.ATTACH_TO);
      if (attached) { put(attached, { details: mg.details, contacts: mg.contacts, more: mg.more, name: rec['DOING BUSINESS AS NAME'] }); return; }
      const here = byAddr.get(addrKey(rec.ADDRESS)) || [];
      const twin = here.find((r) => sameBusiness(rec['DOING BUSINESS AS NAME'], [r['DOING BUSINESS AS NAME'], r['LEGAL NAME'], ...splitList(r.other_names)], here.length >= 3));
      if (twin) { put(twin, { details: mg.details, contacts: mg.contacts, more: mg.more, name: rec['DOING BUSINESS AS NAME'] }); return; }
      rec._source = 'mergent'; rec._mergent = { details: mg.details || {}, contacts: mg.contacts || [], more: mg.more || [], located: mg.located || '' }; rec._naicsVersion = '2022';
      if (mg.contacts && mg.contacts.length) MERGENT_CONTACTS[idOf(rec)] = mg.contacts;
      rows.push(rec);
    });
    return rows;
  }

  // ---- Verified from public sources (admin/verify.php).
  //      Visitors: verified establishments become records of their own (source "Verified by the project team"), and each
  //      business gets its verified details, phone, website and e-mail. The team (with the licensed data): each record
  //      says whether it is public yet.
  function applyVerified(rows) {
    if (!VERIFIED) return rows;
    const F = VERIFIED.fields || {}, byId = new Map(rows.map((r) => [idOf(r), r]));
    if (LICENSED) {
      const pubOf = Object.fromEntries(Object.entries(VERIFIED.orig || {}).map(([p, o]) => [o, p]));
      const live = new Set((VERIFIED.establishments || []).map((e) => e.id));
      rows.forEach((r) => {
        const id = idOf(r), p = pubOf[id];
        if (r._source) r._public = { shown: !!(p && live.has(p)), id: p || '' };
        const f = F[p && live.has(p) ? p : id]; if (f) r._verified = f;
      });
      return rows;
    }
    (VERIFIED.establishments || []).forEach((e) => {
      if (byId.has(e.id)) return;
      const n = e.naics || {}, [acct, site] = e.id.split('-');
      const rec = Object.assign({ 'ACCOUNT NUMBER': acct, 'SITE NUMBER': site, 'DOING BUSINESS AS NAME': e.name, ADDRESS: e.address }, e.loc || {},
        n.code ? { 'NAICS CODE': n.code, 'NAICS TITLE': n.title, 'NAICS 2-DIGIT': n.code.slice(0, 2), 'NAICS SECTOR': n.sector, 'NAICS SOURCE': 'Verified by the project team' } : {});
      rec._source = 'verified'; rec._naicsVersion = '2022'; rec._check = e;
      rows.push(rec); byId.set(e.id, rec);
    });
    Object.entries(F).forEach(([id, f]) => {
      const r = byId.get(id); if (!r) return;
      r._verified = f;
      if (f.industry && f.industry.value && f.industry.value.code && r._source !== 'verified') {   // a verified industry replaces the map's own code
        const n = f.industry.value;
        r._prevNaics = { code: clean(r['NAICS CODE']), title: clean(r['NAICS TITLE']), sector: clean(r['NAICS SECTOR']), source: clean(r['NAICS SOURCE']) };
        Object.assign(r, { 'NAICS CODE': n.code, 'NAICS TITLE': n.title, 'NAICS 2-DIGIT': n.code.slice(0, 2), 'NAICS SECTOR': n.sector, 'NAICS SOURCE': 'Verified by the project team' });
      }
      // verified phone, website and e-mail join the contact box
      const add = ['phone', 'website', 'email'].filter((k) => f[k] && f[k].value);
      if (add.length) {
        const c = CONTACTS[id] = CONTACTS[id] || { items: [], note: '', checked: '' };
        add.forEach((k) => { if (!c.items.some((it) => it.field === k && String(it.value).toLowerCase() === String(f[k].value).toLowerCase()))
          c.items.push({ field: k, value: f[k].value, confidence: 'verified', source: f[k].url || '', howText: howText(f[k]) }); });
      }
    });
    return rows;
  }
  // ---- NLRB union petitions (data/nlrb.json, public records): each establishment's petitions join the record it
  //      matches; an establishment not on the map is added as an NLRB record (inactive if it has since closed)
  function applyNlrb(rows) {
    if (!NLRB || !Array.isArray(NLRB.establishments)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const J = addrJoiner(rows);
    NLRB.establishments.forEach((e) => {
      const info = Object.assign({}, e, { petitions: (e.cases || []).map((c) => NLRB.petitions[c]).filter(Boolean) });
      let t = e.match && byId.get(e.match);
      // West Side outside Greater Lawndale: joined in the browser to a business at the same address with a similar name
      if (!t && e.w) t = J.named(e.address, [e.name, ...(e.also || []), ...info.petitions.map((p) => p.employer)]);
      if (t) {
        t._nlrb = t._nlrb ? Object.assign({}, t._nlrb, { petitions: [...t._nlrb.petitions, ...info.petitions] }) : info;
        // closed, from public reports: off the map for everyone, like a record the team made inactive
        if (e.closed && !t._inactive) t._inactive = { reason: 'closed', closed: e.closed.when, note: e.closed.note, url: e.closed.url, nlrb: true };
        return;
      }
      if (!e.name) return;
      const n = e.naics || {}, [acct, site] = e.key.split('-');
      const rec = { 'ACCOUNT NUMBER': acct, 'SITE NUMBER': site, 'DOING BUSINESS AS NAME': e.name, ADDRESS: e.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': e.zip,
        'COMMUNITY AREA': e.ca, 'COMMUNITY AREA NAME': caNameOf(e), NEIGHBORHOOD: e.hood, LATITUDE: String(e.lat), LONGITUDE: String(e.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'Estimated by the map team from the NLRB petition' : '' };
      if (e.also && e.also.length) rec.other_names = e.also.join('|');
      rec._source = 'nlrb'; rec._naicsVersion = '2022'; rec._nlrb = info;
      if (e.closed) rec._inactive = { reason: 'closed', closed: e.closed.when, note: e.closed.note, url: e.closed.url, nlrb: true };
      else if (e.stale) rec._inactive = { reason: 'not_seen', closed: isoMd(e.stale), note: 'Its latest NLRB petition is more than 10 years old, and no City-licensed business at that address has a similar name; it may have closed or moved.', nlrb: true };
      rows.push(rec); byId.set(e.key, rec); J.put(rec);
    });
    return rows;
  }
  // ---- City of Chicago contracts (data/contracts.json, public records): a vendor's contracts join the record it matches;
  //      a vendor not on the map is added as a contract record
  //      (outside Greater Lawndale, joined in the browser to a business at the same address with a similar name; a vendor
  //      whose name may be a person's is shown only on a business of the same name at its address, never on its own). The summary is loaded with the map; the
  //      contracts themselves come when a popup needs them (data/contract_records/N.json, see ensureDetail).
  const ccSum = (v) => ({ keys: [v.key], n: v.n, total: v.total, first: v.first, last: v.last || '', ags: v.ags || [], rh: v.rh || [] });
  function joinCc(t, v) {
    const a = t._contracts;
    if (!a) { t._contracts = ccSum(v); return; }
    const fi = [a.first, v.first].filter(Boolean).sort((x, y) => isoOf(x).localeCompare(isoOf(y)));
    t._contracts = { keys: [...a.keys, v.key], n: a.n + v.n, total: a.total + v.total, first: fi[0] || '', last: [a.last, v.last].filter(Boolean).sort((x, y) => isoOf(y).localeCompare(isoOf(x)))[0] || '', ags: [...new Set([...a.ags, ...(v.ags || [])])], rh: [...a.rh, ...(v.rh || [])] };
  }
  const isoOf = (s) => { const [m, d, y] = String(s || '').split('/'); return y ? `${y}-${m.padStart(2, '0')}-${d.padStart(2, '0')}` : ''; };
  function applyContracts(rows) {
    if (!CONTRACTS || !Array.isArray(CONTRACTS.vendors)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const J = addrJoiner(rows);
    CONTRACTS.vendors.forEach((v) => {
      let t = v.match && byId.get(v.match);
      if (!t && v.w) t = J.named(v.address, [v.name, ...(v.vendors || [])]);
      if (t) { joinCc(t, v); return; }
      if (v.joinOnly || !v.name) return;
      const n = v.naics || {}, [acct, site] = v.key.split('-');
      const rec = { 'ACCOUNT NUMBER': acct, 'SITE NUMBER': site, 'DOING BUSINESS AS NAME': v.name, ADDRESS: v.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': v.zip,
        'COMMUNITY AREA': v.ca, 'COMMUNITY AREA NAME': caNameOf(v), NEIGHBORHOOD: v.hood, LATITUDE: String(v.lat), LONGITUDE: String(v.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'Estimated by the map team from the vendor name' : '' };
      rec._source = 'contract'; rec._naicsVersion = '2022'; joinCc(rec, v);
      rows.push(rec); byId.set(v.key, rec); J.put(rec);
    });
    return rows;
  }
  // ---- City environmental records (data/env.json): permits, complaints, inspections and enforcement at an address.
  //      They join every business at the address; a facility named on them that is not on the map is added (shown on the
  //      map when it has a record in the past 5 years; older ones stay in the directory as not seen recently)
  /* Joining public records to establishments by address (and name). Outside Greater Lawndale the City's licenses are only
     on the server, so grants, projects and environmental records there are joined here, in the browser. */
  const joinWords = memoStr((x) => new Set(normName(x).split(' ').filter((w) => w.length > 2)));
  const nameLike = (a, b) => { const A = joinWords(a), B = joinWords(b); let n = 0; A.forEach((w) => { if (B.has(w)) n++; }); return n && n / Math.min(A.size, B.size) >= 0.5; };
  // a grant to a person (atAddr) goes only with a business at that address: a City-licensed one first
  const firstAt = (list) => { const h = (list || []).filter((r) => !r._inactive && !r._site); return h.find((r) => !r._source) || h[0]; };
  function addrJoiner(rows) {
    const byAddr = new Map();
    const put = (r) => { const k = addrKey(r.ADDRESS); if (k) { if (!byAddr.has(k)) byAddr.set(k, []); byAddr.get(k).push(r); } };
    rows.forEach(put);
    const at = (addr) => (byAddr.get(addrKey(addr)) || []).filter((r) => !r._site);
    return {
      put, all: at, any: (addr) => firstAt(at(addr)),
      named: (addr, names) => at(addr).find((r) => !r._inactive && names.some((n) => n && (nameLike(n, nameOf(r)) || nameLike(n, r['LEGAL NAME'] || '')))),
    };
  }
  const caNameOf = (g) => g.caName || (g.ca === '29' ? 'NORTH LAWNDALE' : g.ca === '30' ? 'SOUTH LAWNDALE' : '');
  function applyEnv(rows) {
    if (!ENV || !ENV.sites) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    Object.entries(ENV.links || {}).forEach(([id, sites]) => { const r = byId.get(id); if (r) r._env = { sites: [...sites] }; });
    const J = addrJoiner(rows), link = (r, k) => { r._env = r._env || { sites: [] }; if (!r._env.sites.includes(k)) r._env.sites.push(k); };
    // West Side and Southwest Side addresses: their records go with every establishment at the address
    (ENV.wsites || []).forEach((k) => { const v = ENV.sites[k]; if (v) J.all(v.addr).forEach((r) => link(r, k)); });
    (ENV.new || []).forEach((e) => {
      if (e.w) { const t = J.named(e.address, [e.name, ...(e.also || [])]); if (t) { link(t, e.site); return; } }
      const n = e.naics || {}, [acct, site] = e.key.split('-');
      const rec = { 'ACCOUNT NUMBER': acct, 'SITE NUMBER': site, 'DOING BUSINESS AS NAME': e.name, ADDRESS: e.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': e.zip || '',
        'COMMUNITY AREA': e.ca, 'COMMUNITY AREA NAME': caNameOf(e), NEIGHBORHOOD: e.hood, LATITUDE: String(e.lat), LONGITUDE: String(e.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'Estimated by the map team from the facility name' : '' };
      rec._source = 'env'; rec._naicsVersion = '2022'; rec._env = { sites: [e.site], also: e.also || [] };
      if (!e.active) { const [y, m, d] = (e.latest || '').split('-'); rec._inactive = { reason: 'not_seen', closed: y ? `${+m}/${+d}/${y}` : 'unknown', note: 'No City environmental record for it in the past 5 years; it may have closed or moved.', env: true }; }
      rows.push(rec); byId.set(e.key, rec);
    });
    return rows;
  }
  const ENV_TYPES = [['inspections', 'inspection'], ['permits', 'permit'], ['complaints', 'complaint'], ['enforcement', 'enforcement case']];
  const isoMd = (s) => { const [y, m, d] = String(s || '').split('-'); return y ? `${+m}/${+d}/${y}` : ''; };
  // the popup has two environmental sections: permits, and the rest (inspections, complaints, enforcement cases); each
  //  summarizes its own kinds of record and loads only those. Returns [html, number of records].
  const ENV_PERMITS = ['permits'], ENV_OTHER = ['inspections', 'complaints', 'enforcement'];
  function envHtml(r, kinds) {
    const x = r._env; if (!x || !ENV) return ['', 0];
    const sums = x.sites.map((k) => [k, ENV.sites[k]]).filter(([, v]) => v && kinds.some((t) => v.n[t]));
    if (!sums.length) return ['', 0];
    const tot = {}; let latest = '', first = '', all = 0, multi = false;
    sums.forEach(([, v]) => {
      const mine = kinds.filter((t) => v.n[t]); mine.forEach((t) => { tot[t] = (tot[t] || 0) + v.n[t]; all += v.n[t]; });
      // the dates: each kind's own latest where the address has more than one kind; the address's dates otherwise
      const one = Object.keys(v.n).length === 1, l = one ? v.latest : mine.map((t) => (v.l && v.l[t]) || '').sort().pop() || '';
      if (l > latest) latest = l; if (!one) multi = true; else if (v.first && (!first || v.first < first)) first = v.first;
    });
    const parts = ENV_TYPES.filter(([k]) => tot[k]).map(([k, w]) => `${tot[k].toLocaleString()} ${w}${tot[k] > 1 ? 's' : ''}`);
    if (multi) first = '';   // the first date of each kind isn't kept, only the latest
    const span = first && latest ? `, ${esc(isoMd(first))} to ${esc(isoMd(latest))}` : latest ? `, the latest ${esc(isoMd(latest))}` : '';
    return [`<div class="cc-sum"><b>${parts.join(', ')}</b>${span}.
        ${sums.length === 1 ? `All at ${esc(titleCase(sums[0][1].addr))}; records at an address can concern any business there.` : `At ${sums.length} addresses: ${sums.map(([, v]) => esc(titleCase(v.addr))).join('; ')}.`}</div>
      ${x.also && x.also.length ? `<div class="cc-meta">Also recorded as: ${x.also.map(esc).join('; ')}</div>` : ''}
      <div class="env-detail" data-env-sites="${esc(sums.map(([k]) => k).join(','))}" data-env-kinds="${kinds.join(',')}"><button type="button" class="ce-small env-load" data-env-load>Show the records</button></div>
      <div class="nlrb-src">From the City of Chicago's environmental ${kinds.includes('permits') ? 'permits' : 'complaints, inspections and enforcement'} data (Department of Public Health and the former Department of Environment)${ENV.updated ? `, added to the map ${esc(ENV.updated)}${ENV.through ? ` (records through ${esc(ENV.through)})` : ''}` : ''}.</div>`, all];
  }
  // the records themselves load the first time someone asks for them, from the one of 64 files that holds each address
  //  (data/env_records/N.json, by the same hash the map team's build uses)
  const envShard = (k) => { let h = 0; for (const ch of k) h = (h * 31 + ch.codePointAt(0)) % 1000003; return h % (ENV.records_shards || 64); };
  async function envRecords(keys) {
    ENV_RECORDS = ENV_RECORDS || {};
    const need = [...new Set(keys.map(envShard))];
    const got = await Promise.all(need.map((n) => {
      if (!ENV_RECORDS[n]) ENV_RECORDS[n] = fetch(`data/env_records/${n}.json` + (ENV.updated ? '?v=' + encodeURIComponent(ENV.updated) : ''), { cache: 'no-cache' })
        .then((x) => (x.ok ? x.json() : null)).catch(() => null).then((j) => { if (!j) delete ENV_RECORDS[n]; return j; });
      return ENV_RECORDS[n];
    }));
    if (got.some((j) => !j)) return null;
    const sites = {}; got.forEach((j) => Object.assign(sites, j.sites)); return { sites };
  }
  function envList(k, rows) {
    const line = {
      inspections: (x) => `<b>${esc(x[1] || 'Undated')}</b> &middot; ${esc([x[2], x[3]].filter(Boolean).join(': '))}${x[4] ? ` &middot; ${esc(x[4])}` : ''}<div class="cc-meta">${esc(x[5] || 'No result recorded')}${x[6] && x[6] !== x[1] ? ` (${esc(x[6])})` : ''}</div>`,
      permits: (x) => `<b>${esc(x[1] || 'Undated')}</b> &middot; ${esc([x[3], x[4]].filter(Boolean).join(': '))} &middot; ${esc(x[5])}<div class="cc-meta">${esc([x[6], x[7] ? 'applicant: ' + x[7] : '', x[2] ? 'expires ' + x[2] : ''].filter(Boolean).join(' \u00b7 '))}</div>${x[8] ? `<div class="cc-meta">${esc(x[8])}</div>` : ''}`,
      complaints: (x) => `<b>${esc(x[1] || 'Undated')}</b> &middot; ${esc(x[2])}${x[3] ? `<div class="cc-desc">${esc(x[3])}</div>` : ''}<div class="cc-meta">${esc(x[4] || 'No resolution recorded')}${x[5] ? ` (${esc(x[5])})` : ''}</div>`,
      enforcement: (x) => `<b>${esc(x[1] || 'Undated')}</b> &middot; ${esc(x[2])} &middot; ${esc(x[3])}<div class="cc-desc">${esc(x[4])}</div><div class="cc-meta">${esc([x[6], x[5], (() => { const f = parseFloat(String(x[7] || '').replace(/[$,]/g, '')); return f > 0 ? 'fine $' + f.toLocaleString() : ''; })(), x[8] ? 'no. ' + x[8] : '', x[0] ? 'case ' + x[0] : ''].filter(Boolean).join(' \u00b7 '))}</div>`,
    }[k];
    const item = (x) => `<div class="cc-row env-row">${line(x)}</div>`;
    return rows.slice(0, 8).map(item).join('') + (rows.length > 8 ? `<details class="cc-more"><summary>Show ${(rows.length - 8).toLocaleString()} more</summary>${rows.slice(8).map(item).join('')}</details>` : '');
  }
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-env-load]'); if (!b) return;
    const box = b.closest('[data-env-sites]'); b.disabled = true; b.textContent = 'Loading\u2026';
    const sites = box.dataset.envSites.split(','), kinds = (box.dataset.envKinds || '').split(',').filter(Boolean), rec = {};
    const all = await envRecords(sites);
    if (!all) { b.disabled = false; b.textContent = "Couldn't load the records. Try again"; return; }
    sites.forEach((k) => { const v = all.sites[k] || {}; ENV_TYPES.forEach(([t]) => { if (v[t] && (!kinds.length || kinds.includes(t))) rec[t] = (rec[t] || []).concat(v[t]); }); });
    const when = (x) => { const [m, d, y] = String(x[1] || '').split('/'); return y ? `${y}-${m.padStart(2, '0')}-${d.padStart(2, '0')}` : ''; };
    Object.values(rec).forEach((list) => list.sort((a, b) => when(b).localeCompare(when(a))));   // newest first, across addresses
    box.innerHTML = ENV_TYPES.filter(([t]) => rec[t]).map(([t]) => `<details class="env-type"${t === 'enforcement' || t === 'complaints' ? ' open' : ''}><summary>${esc(t[0].toUpperCase() + t.slice(1))} (${rec[t].length.toLocaleString()})</summary>${envList(t, rec[t])}</details>`).join('');
  });
  // ---- Owners and officers of a City-licensed business (data/owners.json, from the City's Business Owners data),
  //      by license account number
  function ownersHtml(r) {
    if (!OWNERS || r._source) return '';
    // (an older owners file came whole, with every account in "accounts")
    const found = OWNERS.accounts ? ownAccts(r).map((a) => OWNERS.accounts[a]).filter(Boolean) : r._owners || [];
    if (!found.length) return '';
    const dba = normName(nameOf(r));
    return found.map((o) => `${normName(o.legal) !== dba && o.legal ? `<div class="popup-row"><span class="popup-label">Licensed to:</span> ${esc(titleCaseName(o.legal))}</div>` : ''}
        <ul class="popup-list owners-list">${o.owners.map(([n, t]) => `<li>${esc(n)}${t ? ` <span class="owner-title">${esc(t)}</span>` : ''}</li>`).join('')}</ul>`).join('') +
      `<div class="nlrb-src">From the City of Chicago's Business Owners data (owners and officers listed with the business's license account)${OWNERS.updated ? `, downloaded ${esc(OWNERS.updated)}` : ''}.</div>`;
  }
  // ---- Small Business Improvement Fund grants (data/sbif.json): a business's grants join the record it matches; a business
  //      not on the map is added (shown on the map when its latest grant is from the past 10 years, otherwise kept in the directory)
  function applySbif(rows) {
    if (!SBIF || !Array.isArray(SBIF.grants)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const J = addrJoiner(rows);
    SBIF.grants.forEach((g) => {
      let t = g.match && byId.get(g.match);
      if (!t && g.w) t = g.atAddr ? J.any(g.address) : J.named(g.address, [g.name, ...(g.also || []), ...g.projects.map((p) => p.name)]);   // outside Greater Lawndale
      if (t) { t._sbif = t._sbif ? { projects: [...t._sbif.projects, ...g.projects], total: t._sbif.total + g.total, latest: g.latest > t._sbif.latest ? g.latest : t._sbif.latest } : g; return; }
      if (g.joined || g.atAddr || !g.name) return;
      const n = g.naics || {}, [acct, site] = g.key.split('-');
      const rec = { 'ACCOUNT NUMBER': acct, 'SITE NUMBER': site, 'DOING BUSINESS AS NAME': g.name, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
        'COMMUNITY AREA': g.ca, 'COMMUNITY AREA NAME': caNameOf(g), NEIGHBORHOOD: g.hood, LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'Estimated by the map team from the business name' : '' };
      rec._source = 'sbif'; rec._naicsVersion = '2022'; rec._sbif = g;
      if (!g.active) rec._inactive = { reason: 'not_seen', closed: isoMd(g.latest), note: 'Its latest Small Business Improvement Fund grant is more than 10 years old; it may have closed or moved.', sbif: true };
      rows.push(rec); byId.set(g.key, rec); J.put(rec);
    });
    return rows;
  }
  function sbifHtml(r) {
    const g = r._sbif; if (!g) return '';
    const ps = [...g.projects].sort((a, b) => (b.completed || b.approved || '').split('/').reverse().join('').localeCompare((a.completed || a.approved || '').split('/').reverse().join('')));
    const nm = normName(nameOf(r));
    return `<div class="cc-sum"><b>${ps.length} grant${ps.length > 1 ? 's' : ''}</b>, ${money(g.total)} in all.</div>` + ps.map((p) => `<div class="cc-row">
        <div class="cc-head"><span class="cc-amt">${money(p.amount)}</span> grant${p.cost ? ` toward a ${money(p.cost)} project` : ''}</div>
        ${p.desc ? `<div class="cc-desc">${esc(p.desc)}</div>` : ''}
        <div class="cc-meta">${[p.approved ? 'approved ' + p.approved : '', p.completed ? 'completed ' + p.completed : '', p.type, p.tif ? 'TIF district: ' + p.tif : ''].filter(Boolean).map(esc).join(' \u00b7 ')}</div>
        ${p.created || p.retained ? `<div class="cc-meta">Jobs the business aimed to create: ${esc(p.created || '0')}; to keep: ${esc(p.retained || '0')}</div>` : ''}
        ${normName(p.name) !== nm ? `<div class="cc-meta">Project: ${esc(p.name)}</div>` : ''}${p.applicant ? `<div class="cc-meta">Applicant: ${esc(p.applicant)}</div>` : ''}
      </div>`).join('') +
      `<div class="nlrb-src">From the City of Chicago's Small Business Improvement Fund data (grants paid from TIF funds toward building improvements)${SBIF && SBIF.updated ? `, added to the map ${esc(SBIF.updated)}` : ''}.</div>`;
  }
  // ---- TIF-funded redevelopment (RDA) and intergovernmental (IGA) projects (data/tif.json): a project joins the record it
  //      matches; a workplace not on the map is added (one with no recent sign of operating stays in the directory)
  function applyTif(rows) {
    if (!TIF || !Array.isArray(TIF.projects)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const J = addrJoiner(rows);
    TIF.projects.forEach((g) => {
      let t = g.match && byId.get(g.match);
      if (!t && g.w) t = J.named(g.address, [g.name, ...g.projects.flatMap((p) => [p.name, p.developer])]);   // outside Greater Lawndale
      if (t) { t._tif = t._tif ? { projects: [...t._tif.projects, ...g.projects], total: t._tif.total + g.total, latest: g.latest > t._tif.latest ? g.latest : t._tif.latest } : g; return; }
      if (!g.name) return;
      const n = g.naics || {}, [acct, site] = g.key.split('-');
      const rec = { 'ACCOUNT NUMBER': acct, 'SITE NUMBER': site, 'DOING BUSINESS AS NAME': g.name, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
        'COMMUNITY AREA': g.ca, 'COMMUNITY AREA NAME': caNameOf(g), NEIGHBORHOOD: g.hood, LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'Estimated by the map team from the project record' : '' };
      rec._source = 'tif'; rec._naicsVersion = '2022'; rec._tif = g;
      if (!g.active) rec._inactive = { reason: 'not_seen', closed: isoMd(g.latest), note: 'Its TIF-funded project is decades old and the business no longer appears in other records.', tif: true };
      rows.push(rec); byId.set(g.key, rec); J.put(rec);
    });
    return rows;
  }
  function tifHtml(r) {
    const g = r._tif; if (!g) return '';
    const dk = (p) => (p.completed || p.approved || '').split('/').map((x, i) => (i < 2 ? x.padStart(2, '0') : x)).reverse().join('');
    const ps = [...g.projects].sort((a, b) => dk(b).localeCompare(dk(a)));
    return `<div class="cc-sum"><b>${ps.length} project${ps.length > 1 ? 's' : ''}</b>, ${money(g.total)} in TIF funds approved.</div>` + ps.map((p) => `<div class="cc-row">
        <div class="cc-head"><span class="cc-amt">${money(p.amount)}</span> ${esc(p.name)}</div>
        ${p.cost ? `<div class="cc-meta">Total project cost ${money(p.cost)}${p.pct ? ` (TIF share ${esc(p.pct)}%)` : ''}${p.units && p.units !== '0' ? ` \u00b7 ${esc(p.units)} affordable units` : ''}</div>` : ''}
        ${p.desc ? `<div class="cc-desc">${esc(p.desc)}</div>` : ''}
        <div class="cc-meta">${[p.approved ? 'approved ' + p.approved : '', p.completed ? 'completed ' + p.completed : '', p.tif ? 'TIF district: ' + p.tif : ''].filter(Boolean).map(esc).join(' \u00b7 ')}</div>
        ${p.developer ? `<div class="cc-meta">Developer: ${esc(p.developer)}</div>` : ''}
      </div>`).join('') +
      `<div class="nlrb-src">From the City of Chicago's TIF-funded redevelopment (RDA) and intergovernmental (IGA) projects data; amounts are what the City approved${TIF && TIF.updated ? `, added to the map ${esc(TIF.updated)}` : ''}.</div>`;
  }
  // ---- City food inspections (data/food.json): a place's inspections join the record it matches; a place inspected in the
  //      past year with no record on the map gets one (and those added in the Food inspection review)
  function applyFood(rows) {
    if (!FOOD || !Array.isArray(FOOD.establishments)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const J = addrJoiner(rows);
    FOOD.establishments.forEach((g) => {
      let t = g.match && byId.get(g.match);
      if (!t && g.w) t = J.named(g.address, [g.name, ...(g.also || [])]);   // West Side and Southwest Side: same address, similar name
      if (t) { joinFood(t, g); return; }
      if (!g.new || !g.name) return;
      const n = g.naics || {}, k = g.key.split('-'), acct = k[0], site = k.slice(1).join('-');
      const rec = { 'ACCOUNT NUMBER': acct, 'SITE NUMBER': site, 'DOING BUSINESS AS NAME': g.name, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
        'COMMUNITY AREA': g.ca, 'COMMUNITY AREA NAME': caNameOf(g), NEIGHBORHOOD: g.hood || caNameOf(g), LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'Estimated by the map team from the inspection records' : '' };
      if (g.also && g.also.length) rec.other_names = g.also.join('|');
      rec._source = 'food'; rec._naicsVersion = '2022'; joinFood(rec, g);
      if (g.closed) rec._inactive = { reason: 'closed', closed: g.closed, note: 'The City\'s food inspectors found it out of business.', food: true };
      rows.push(rec); byId.set(g.key, rec); J.put(rec);
    });
    return rows;
  }
  // a place's food inspections: the summary from data/food.json; the inspections themselves (with their violations) are
  // loaded when a popup needs them, from data/food_records/N.json by license (see ensureDetail)
  const foodSum = (g) => { const fs = g.facilities;
    return { lics: g.lics || (fs || []).map((f) => f.lic), latest: g.latest, result: g.result, n: g.n || (fs || []).reduce((a, f) => a + f.insp.length, 0),
      type: g.type || (fs && fs.length ? [...fs].sort((a, b) => ((b.insp[0] || [])[1] || '').localeCompare((a.insp[0] || [])[1] || ''))[0].type : '') || '', facilities: fs, fails: g.fails }; };
  function joinFood(t, g) {
    const b = foodSum(g), a = t._food;
    if (!a) { t._food = b; return; }
    const newer = b.latest > a.latest;
    t._food = { lics: [...a.lics, ...b.lics], n: a.n + b.n, latest: newer ? b.latest : a.latest, result: newer ? b.result : a.result, type: newer ? b.type : a.type,
      facilities: a.facilities && b.facilities ? [...a.facilities, ...b.facilities] : undefined, fails: a.fails && b.fails ? [...a.fails, ...b.fails] : undefined };
  }
  const FOOD_REQ = new Map();
  const foodShardOf = (lic) => { let h = 0; for (const ch of String(lic)) h = (h * 31 + ch.codePointAt(0)) % 1000003; return h % ((FOOD && FOOD.records_shards) || 256); };
  const needsFood = (r) => !!(r && r._food && !r._food.facilities && FOOD && FOOD.records_shards);
  function ensureFood(r) {
    if (!needsFood(r)) return Promise.resolve(r);
    const x = r._food;
    return Promise.all(x.lics.map((lic) => { const sh = foodShardOf(lic);
      if (!FOOD_REQ.has(sh)) FOOD_REQ.set(sh, fetch(`data/food_records/${sh}.json` + (FOOD.updated ? '?v=' + encodeURIComponent(FOOD.updated) : ''), { cache: 'no-cache' })
        .then((y) => (y.ok ? y.json() : null)).catch(() => null).then((j) => { if (!j) FOOD_REQ.delete(sh); return j; }));
      return FOOD_REQ.get(sh).then((j) => (j ? j.licenses[lic] || null : undefined)); }))
      .then((fs) => { if (fs.some((f) => f === undefined)) return r;   // tried again next time
        x.facilities = fs.filter(Boolean); return r; });
  }
  const FOOD_RES = (x) => (x === 'Fail' ? 'fi-fail' : x === 'Pass' ? 'fi-pass' : x === 'Pass w/ Conditions' ? 'fi-cond' : /Out of Business|Not Located/.test(x) ? 'fi-oob' : 'fi-other');
  const isoMdy = (d) => (d ? `${+d.slice(5, 7)}/${+d.slice(8, 10)}/${d.slice(0, 4)}` : '');
  function foodHtml(r) {
    const g = r._food; if (!g) return '';
    if (!g.facilities) return `<div class="cc-sum"><b>${g.n.toLocaleString()} inspection${g.n > 1 ? 's' : ''}</b>, the latest ${esc(isoMdy(g.latest))}: ${esc(g.result)}.</div><div class="popup-loading">Loading the inspections\u2026</div>`;
    const fs = [...g.facilities].sort((a, b) => (b.insp[0] || [])[1] > (a.insp[0] || [])[1] ? 1 : -1);
    const nm = normName(nameOf(r));
    const one = (f) => {
      const row = (x) => `<tr><td>${esc(isoMdy(x[1]))}</td><td>${esc(x[2])}</td><td class="${FOOD_RES(x[3])}">${esc(x[3])}</td><td>${x[4] || ''}</td></tr>`;
      const fails = f.insp.filter((x) => x[3] === 'Fail').length;
      return `<div class="cc-row fi-fac" data-fi-lic="${esc(f.lic)}">
        <div class="cc-head">${normName(f.name) !== nm ? `<b>${esc(titleCase(f.name))}</b> \u00b7 ` : ''}${esc(f.type || 'Food establishment')}${f.risk ? ` \u00b7 risk ${esc(f.risk.toLowerCase())}` : ''}</div>
        <div class="cc-meta">${f.insp.length} inspection${f.insp.length > 1 ? 's' : ''}${fails ? `, ${fails} failed` : ''}${/^0-/.test(f.lic) ? '' : ` \u00b7 license ${esc(f.lic)}`}</div>
        <table class="fi-tbl"><thead><tr><th>Date</th><th>Inspection</th><th>Result</th><th title="Number of violations cited">Viol.</th></tr></thead>
          <tbody>${f.insp.slice(0, 5).map(row).join('')}</tbody>${f.insp.length > 5 ? `<tbody class="fi-more" hidden>${f.insp.slice(5).map(row).join('')}</tbody>` : ''}</table>
        <div class="fi-btns">${f.insp.length > 5 ? `<button type="button" class="ce-small" data-fi-more>Show all ${f.insp.length}</button>` : ''}${f.insp.some((x) => x[4]) ? '<button type="button" class="ce-small" data-fi-viol>Show the violations</button>' : ''}</div>
        <div class="fi-viol"></div></div>`;
    };
    return fs.map(one).join('') +
      `<div class="nlrb-src">From the City of Chicago's food inspections (Department of Public Health)${FOOD && FOOD.updated ? `, added to the map ${esc(FOOD.updated)}${FOOD.through ? ` (inspections ${FOOD.since ? 'from ' + esc(FOOD.since) + ' ' : ''}through ${esc(FOOD.through)})` : ''}` : ''}. Inspections are of the food establishment at this address; a new owner gets a new license.</div>`;
  }
  // the violations came with the inspections (each facility's v: inspection ID -> violations)
  document.addEventListener('click', async (e) => {
    const more = e.target.closest('[data-fi-more]');
    if (more) { const t = more.closest('.fi-fac').querySelector('.fi-more'); if (t) { t.hidden = !t.hidden; more.textContent = t.hidden ? more.textContent.replace(/^Show fewer/, 'Show all') : 'Show fewer'; if (!t.hidden) more.textContent = 'Show fewer'; } return; }
    const b = e.target.closest('[data-fi-viol]'); if (!b) return;
    const box = b.closest('.fi-fac'), out = box.querySelector('.fi-viol');
    if (out.innerHTML) { out.innerHTML = ''; b.textContent = 'Show the violations'; return; }
    const fac = (() => { for (const r of ALL_ROWS) if (r._food && r._food.facilities) { const f = r._food.facilities.find((x) => x.lic === box.dataset.fiLic); if (f) return f; } return null; })();
    const all = (fac && fac.v) || {};
    const insp = (fac ? fac.insp : []).filter((x) => all[x[0]]);
    const item = (x) => `<div class="cc-row env-row"><b>${esc(isoMdy(x[1]))}</b> \u00b7 ${esc(x[2])} \u00b7 <span class="${FOOD_RES(x[3])}">${esc(x[3])}</span>
        <ul class="fi-vlist">${all[x[0]].map((v) => `<li><b>${v[0]}.</b> ${esc(v[1].charAt(0) + v[1].slice(1).toLowerCase())}${v[2] ? `<div class="cc-desc">${esc(v[2].charAt(0) + v[2].slice(1).toLowerCase())}</div>` : ''}</li>`).join('')}</ul></div>`;
    out.innerHTML = insp.length ? insp.slice(0, 4).map(item).join('') + (insp.length > 4 ? `<details class="cc-more"><summary>Show ${insp.length - 4} more inspections with violations</summary>${insp.slice(4).map(item).join('')}</details>` : '') : '<div class="cc-meta">No violation details recorded.</div>';
    b.textContent = 'Hide the violations';
  });
  // ---- Cook County property tax incentives the City supported (data/pta.json; see portal_build_pta in admin/portal_build.php):
  //      a project joins the business at its address with a similar name; otherwise it is shown on its own (one named only
  //      for an address or a person goes only with a business at the address)
  const PTA_CLASS = { '6b': 'Class 6b (industrial)', '7a': 'Class 7a (commercial)', '7b': 'Class 7b (commercial)', '7c': 'Class 7c (commercial)', '7d': 'Class 7d (commercial)', 'c': 'Class C (contaminated industrial or commercial site)', '8': 'Class 8 (industrial or commercial, in a designated area)' };
  const ptaClass = (c) => PTA_CLASS[String(c || '').toLowerCase()] || (c ? 'Class ' + c : '');
  function applyPta(rows) {
    if (!PTA || !Array.isArray(PTA.projects)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const J = addrJoiner(rows);
    const join = (t, g) => { t._pta = t._pta ? { projects: [...t._pta.projects, ...g.projects], savings: t._pta.savings + g.savings, latest: g.latest > t._pta.latest ? g.latest : t._pta.latest } : { projects: g.projects, savings: g.savings, latest: g.latest }; };
    PTA.projects.forEach((g) => {
      let t = g.match && byId.get(g.match);
      // (names that are only an address, like "4000 S Racine", would match any business on that street: left out)
      if (!t && g.w) t = J.named(g.address, [g.name, ...g.projects.flatMap((p) => [p.name, p.applicant])].filter((n) => n && !/^\d/.test(n)));
      if (!t && g.atAddr) t = J.any(g.address);
      if (t) { join(t, g); return; }
      // a project named only for its address, with no business there on the map: shown under that address (never under
      // the applicant's name when it may be a person's), so it can be found, and merged into the business it belongs to
      const nm = g.name || (/^\d/.test((g.projects[0] || {}).name || '') ? g.projects[0].name : '');
      if (!nm) return;
      const n = g.naics || {}, [acct, site] = g.key.split('-');
      const rec = { 'ACCOUNT NUMBER': acct, 'SITE NUMBER': site, 'DOING BUSINESS AS NAME': nm, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
        'COMMUNITY AREA': g.ca, 'COMMUNITY AREA NAME': caNameOf(g), NEIGHBORHOOD: g.hood, LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'Estimated by the map team from the project record' : '' };
      rec._source = 'pta'; rec._naicsVersion = '2022'; join(rec, g);
      rows.push(rec); byId.set(g.key, rec); J.put(rec);
    });
    return rows;
  }
  function ptaHtml(r) {
    const g = r._pta; if (!g) return '';
    const dk = (p) => (p.approved || '').split('/').map((x, i) => (i < 2 ? x.padStart(2, '0') : x)).reverse().join('');
    const ps = [...g.projects].sort((a, b) => dk(b).localeCompare(dk(a)));
    const jobs = (a, b) => [a ? a + ' to create' : '', b ? b + ' to keep' : ''].filter(Boolean).join(', ');
    return `<div class="cc-sum"><b>${ps.length} incentive${ps.length > 1 ? 's' : ''}</b>${g.savings ? `, an estimated ${money(g.savings)} in property tax savings` : ''}.</div>` + ps.map((p) => `<div class="cc-row">
        <div class="cc-head"><span class="cc-amt">${p.savings ? money(p.savings) : 'savings not listed'}</span> ${esc(p.name)}</div>
        <div class="cc-meta">${[ptaClass(p.program), p.kind ? (p.kind === 'Renewal' ? 'renewal' : p.kind.toLowerCase() + ' incentive') : '', p.status].filter(Boolean).map(esc).join(' · ')}</div>
        ${p.desc ? `<div class="cc-desc">${esc(p.desc)}</div>` : ''}
        <div class="cc-meta">${[p.approved ? 'approved by City Council ' + p.approved : '', p.completed ? 'certificate of completion ' + p.completed : ''].filter(Boolean).map(esc).join(' · ')}</div>
        <div class="cc-meta">${[p.cost ? 'Total project cost ' + money(p.cost) : '', p.type, p.build && p.build !== 'NA' ? p.build : '', p.sqft ? Number(p.sqft).toLocaleString() + ' sq. ft.' : ''].filter(Boolean).map(esc).join(' · ')}</div>
        ${p.created || p.retained ? `<div class="cc-meta">Jobs the applicant aimed for: ${esc(jobs(p.created, p.retained))}</div>` : ''}
        ${p.createdReq || p.retainedReq ? `<div class="cc-meta">Jobs required: ${esc(jobs(p.createdReq, p.retainedReq))}</div>` : ''}
        ${p.applicant ? `<div class="cc-meta">Applicant: ${esc(p.applicant)}</div>` : ''}${p.addresses ? `<div class="cc-meta">Addresses: ${esc(p.addresses)}</div>` : ''}${p.ward ? `<div class="cc-meta">Ward ${esc(p.ward)}</div>` : ''}
      </div>`).join('') +
      `<div class="nlrb-src">From the City of Chicago's Financial Incentive Projects - Property Tax Abatement data (Cook County property tax classes the City Council supported, 2021 on). Savings are the City's estimate over the incentive's term${PTA && PTA.updated ? `; added to the map ${esc(PTA.updated)}` : ''}.</div>`;
  }
  // ---- Community Development Grants (data/cdg.json): joined to the record they match, or one at the same address under a
  //      similar name; otherwise the grantee is added from the grant record
  const CDG_KIND = { project: 'Community Development Grant', pre: 'Pre-development grant' };
  const cdgMonth = (iso) => { const m = /^(\d{4})-(\d{2})/.exec(iso || ''); return m ? new Date(+m[1], +m[2] - 1, 1).toLocaleDateString('en-US', { month: 'long', year: 'numeric' }) : ''; };
  function applyCdg(rows) {
    if (!CDG || !Array.isArray(CDG.grants)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const byAddr = new Map(); rows.forEach((r) => { const k = addrKey(r.ADDRESS); if (k) { if (!byAddr.has(k)) byAddr.set(k, []); byAddr.get(k).push(r); } });
    const words = (s) => new Set(normName(s).split(' ').filter((w) => w.length > 2));
    const like = (a, b) => { const A = words(a), B = words(b); let n = 0; A.forEach((w) => { if (B.has(w)) n++; }); return n && n / Math.min(A.size, B.size) >= 0.5; };
    CDG.grants.forEach((g) => {
      let t = g.match && byId.get(g.match);
      if (!t && !g.match) { const names = [g.name, ...g.awards.map((a) => a.project)].filter(Boolean);
        t = (byAddr.get(addrKey(g.address)) || []).find((r) => !r._inactive && !r._site && names.some((n) => like(n, nameOf(r)) || like(n, r['LEGAL NAME'] || ''))); }
      const sum = (aw) => ({ awards: aw, latest: aw.reduce((m, a) => (a.date > m ? a.date : m), ''), total: aw.reduce((n, a) => n + (a.amount || 0), 0) });
      if (!t && g.atAddr) t = firstAt(byAddr.get(addrKey(g.address)));
      if (t) { t._cdg = sum([...(t._cdg ? t._cdg.awards : []), ...g.awards].sort((a, b) => b.date.localeCompare(a.date))); return; }
      if (!g.name || g.atAddr) return;
      const n = g.naics || {}, k = g.key.split('-');
      const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1], 'DOING BUSINESS AS NAME': g.name, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
        'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood, LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'Assigned from the grantee\'s name and project' : '', _source: 'cdg', _naicsVersion: '2022' };
      rec._cdg = sum(g.awards);
      rows.push(rec); byId.set(g.key, rec);
      const ak = addrKey(g.address); if (ak) { if (!byAddr.has(ak)) byAddr.set(ak, []); byAddr.get(ak).push(rec); }
    });
    return rows;
  }
  function cdgHtml(r) {
    const g = r._cdg; if (!g) return '';
    const nm = normName(nameOf(r));
    return `<div class="cc-sum"><b>${money(g.total)}</b> in ${g.awards.length > 1 ? g.awards.length + ' grants' : 'a grant'}, latest ${esc(cdgMonth(g.latest))}.</div>` +
      g.awards.map((a) => `<div class="cc-row"><div class="cc-head"><b>${money(a.amount)}</b> · ${esc(CDG_KIND[a.kind] || 'Grant')}</div>
        <div class="cc-meta">${esc(cdgMonth(a.date))}${normName(a.project) !== nm ? ` · Project: ${esc(a.project)}` : ''}</div></div>`).join('') +
      `<div class="nlrb-src">From the City of Chicago Department of Planning and Development's Community Development Grant awards and pre-development grants${CDG && CDG.updated ? `, added to the map ${esc(CDG.updated)}` : ''}. Amounts are the anticipated grant amounts; dates are the month listed for the award.</div>`;
  }
  // ---- Wage and Hour Division cases (data/whd.json): joined like the OSHA inspections at fixed workplaces
  const WHD_LAW = { FLSA: 'minimum wage or overtime (FLSA)', FLSA_CL: 'child labor', FMLA: 'family and medical leave (FMLA)', DBRA: 'prevailing wage on federal construction (Davis-Bacon)', SCA: 'prevailing wage on federal service contracts (SCA)',
    CWHSSA: 'overtime on federal contracts (CWHSSA)', PCA: 'federal supply contracts (Walsh-Healey)', H1B: 'H-1B visa program', H2A: 'H-2A farmworker visa program', H2B: 'H-2B visa program', MSPA: 'migrant and seasonal farmworker protections',
    CCPA: 'wage garnishment limits (CCPA)', EPPA: 'lie detector tests (EPPA)', FLSA_SMW14: 'subminimum wage certificates', FLSA_HMWKR: 'homeworker rules', OSHA: 'field sanitation or farmworker housing' };
  const WHD_REP = { R: 'a repeat violator', W: 'a willful violator', RW: 'a repeat and willful violator' };
  const whdSum = (cs) => ({ cases: cs, latest: cs.reduce((m, c) => (c.d > m ? c.d : m), ''), bw: cs.reduce((n, c) => n + (c.bw || 0), 0), cmp: cs.reduce((n, c) => n + (c.cmp || 0), 0) });
  function applyWhd(rows) {
    if (!WHD || !Array.isArray(WHD.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const byAddr = new Map(); rows.forEach((r) => { const k = addrKey(r.ADDRESS); if (k) { if (!byAddr.has(k)) byAddr.set(k, []); byAddr.get(k).push(r); } });
    const words = (s) => new Set(normName(s).split(' ').filter((w) => w.length > 2));
    const like = (a, b) => { const A = words(a), B = words(b); let n = 0; A.forEach((w) => { if (B.has(w)) n++; }); return n && n / Math.min(A.size, B.size) >= 0.5; };
    WHD.sites.forEach((g) => {
      let t = g.match && byId.get(g.match);
      if (!t && !g.match) { const names = [g.name, ...g.cases.flatMap((c) => [c.e, c.legal])].filter(Boolean);
        t = (byAddr.get(addrKey(g.address)) || []).find((r) => !r._inactive && !r._site && names.some((n) => like(n, nameOf(r)) || like(n, r['LEGAL NAME'] || ''))); }
      if (t) { t._whd = whdSum([...(t._whd ? t._whd.cases : []), ...g.cases].sort((a, b) => b.d.localeCompare(a.d))); return; }
      if (!g.name) return;
      const n = g.naics || {}, k = g.key.split('-');
      const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1], 'DOING BUSINESS AS NAME': g.name, ADDRESS: g.address, CITY: g.city || 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
        'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood, LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'From the Wage and Hour Division case record' : '', _source: 'whd', _naicsVersion: '2022' };
      rec._whd = whdSum(g.cases);
      // (not in Cicero: the test is for a City-licensed business at the address, and Cicero is outside the City)
      if (!g.active && String(g.city || g.caName || '').toUpperCase() !== 'CICERO') rec._inactive = { reason: 'not_seen', closed: isoMd(g.latest), note: 'Its latest Wage and Hour case ended more than 10 years ago, and no City-licensed business at that address has a similar name; it may have closed or moved.', whd: true };
      rows.push(rec); byId.set(g.key, rec);
      const ak = addrKey(g.address); if (ak) { if (!byAddr.has(ak)) byAddr.set(ak, []); byAddr.get(ak).push(rec); }
    });
    return rows;
  }
  function whdHtml(r) {
    const g = r._whd; if (!g) return '';
    const nm = normName(nameOf(r)), cs = g.cases;
    const row = (c) => `<div class="cc-row">
        <div class="cc-head"><b>${c.bw ? money(c.bw) + ' in back wages' : c.v ? 'No back wages' : 'No violations found'}</b>${c.ea ? ` for ${c.ea.toLocaleString()} worker${c.ea > 1 ? 's' : ''}` : ''}${c.cmp ? ` · ${money(c.cmp)} in civil penalties` : ''}</div>
        <div class="cc-meta">Period investigated: ${esc(isoMdy(c.s))} to ${esc(isoMdy(c.d))}</div>
        ${c.v ? `<div class="cc-meta">${c.v.toLocaleString()} violation${c.v > 1 ? 's' : ''}${c.ev ? ` affecting ${c.ev.toLocaleString()} worker${c.ev > 1 ? 's' : ''}` : ''}: ${esc(Object.keys(c.l || {}).map((k) => WHD_LAW[k] || k).join('; '))}</div>` : ''}
        ${c.mw || c.ot ? `<div class="cc-meta">Back wages: ${[c.mw ? money(c.mw) + ' minimum wage' : '', c.ot ? money(c.ot) + ' overtime' : ''].filter(Boolean).join(', ')}</div>` : ''}
        ${c.minors ? `<div class="cc-meta">${c.minors} minor${c.minors > 1 ? 's' : ''} employed in violation of child labor rules</div>` : ''}
        ${c.rep ? `<div class="cc-meta"><span class="os-v os-v-R">Found ${esc(WHD_REP[c.rep])}</span> under the FLSA</div>` : ''}
        ${c.pw ? '<div class="cc-meta">Employer: <i>name withheld (a person\'s name)</i></div>' : (c.e && normName(c.e) !== nm) || c.legal ? `<div class="cc-meta">Employer: ${esc([c.e, c.legal].filter(Boolean).join(' · '))}</div>` : ''}
        <div class="cc-meta muted">Case ${esc(c.n)}</div></div>`;
    return `<div class="cc-sum"><b>${cs.length} case${cs.length > 1 ? 's' : ''}</b>, latest ending ${esc(isoMdy(g.latest))}${g.bw ? `; ${money(g.bw)} in back wages` : ''}${g.cmp ? `; ${money(g.cmp)} in civil penalties` : ''}.</div>` +
      cs.slice(0, 4).map(row).join('') + (cs.length > 4 ? `<details class="cc-more"><summary>Show ${cs.length - 4} more case${cs.length > 5 ? 's' : ''}</summary>${cs.slice(4).map(row).join('')}</details>` : '') +
      `<div class="nlrb-src">From the U.S. Department of Labor Wage and Hour Division's compliance actions (concluded cases; periods ending since 1/1/2007)${WHD && WHD.updated ? `, added to the map ${esc(WHD.updated)}` : ''}. Back wages are the amounts the employer agreed to pay. A case can also find no violations.</div>`;
  }
  /* ---- OSHA injury and illness reports (data/ita.json): the yearly summaries (Form 300A) employers file through OSHA's Injury
     Tracking Application, 2016 on. Each place's years: [year, employees, hours, days-away cases, job transfer or restriction
     cases, other cases, deaths, days away, days of transfer or restriction, report ID]; every column of a report loads on
     request from data/ita_rows.json. A report matched to a place gives it the industry (NAICS) the employer reported. */
  /* A report [year, employees, hours, …, report ID, number of case details]; xc: [year, key, number] for the case details
     (OSHA Form 300 and 301, from 2023 on) of a year whose summary isn't in the data. The case details load on request from
     data/ita_cases.json. */
  const itaSum = (ys, xc = []) => { const y = ys.slice().sort((a, b) => b[0] - a[0] || String(b[9]).localeCompare(String(a[9]))); const s = (i) => y.reduce((n, r) => n + (+r[i] || 0), 0);
    return { y, xc: xc.slice().sort((a, b) => b[0] - a[0]), latest: y.length ? y[0][0] : 0, years: new Set(y.map((r) => r[0])).size, deaths: s(6), dafw: s(3), djtr: s(4), other: s(5),
      details: y.reduce((n, r) => n + (+r[10] || 0), 0) + xc.reduce((n, r) => n + (+r[2] || 0), 0) }; };
  const itaPart = (y) => (ITA && ITA.years && /through/.test(ITA.years[y] || '') ? ITA.years[y].replace(/^through\s*/, '') : '');
  function itaNaics(t, g) {
    const n = g.naics || {};
    if (!n.code || (t._naicsIta && t._naicsIta > g.naicsYear)) return;
    if (clean(t['NAICS CODE']) === n.code) { t._naicsIta = g.naicsYear; return; }
    if (!t._naicsWas) t._naicsWas = { code: clean(t['NAICS CODE']), title: clean(t['NAICS TITLE']), sector: clean(t['NAICS SECTOR']), source: clean(t['NAICS SOURCE']) };
    Object.assign(t, { 'NAICS CODE': n.code, 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': n.code.slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': `The employer's OSHA injury and illness report for ${g.naicsYear}` });
    t._naicsVersion = '2022'; t._naicsIta = g.naicsYear;
  }
  /* Total number of employees (EMPLOYEES): the annual average in the latest report. Two establishments joined to one place
     that reported for the same latest year count together; the map team's correction, if any, comes after (applyOverrides). */
  function itaEmployees(t, g) {
    const y = g.y.slice().sort((a, b) => b[0] - a[0])[0]; if (!y || y[1] === '' || y[1] == null) return;
    const n = Math.round(+y[1] || 0);
    if (t._empYear && t._empYear > y[0]) return;
    if (t._empYear === y[0] && t._empKeys && !t._empKeys.includes(g.key)) { t.EMPLOYEES = String((+t.EMPLOYEES || 0) + n); t._empKeys.push(g.key); return; }
    t.EMPLOYEES = String(n); t._empYear = y[0]; t._empKeys = [g.key];
  }
  function applyIta(rows) {
    if (!ITA || !Array.isArray(ITA.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    ITA.sites.forEach((g) => {
      const t = g.match && byId.get(g.match);
      if (t) { t._ita = itaSum([...(t._ita ? t._ita.y : []), ...g.y], [...(t._ita ? t._ita.xc : []), ...(g.xc || [])]); itaNaics(t, g); itaEmployees(t, g); return; }
      if (!g.name || g.pw) return;   // (a workplace named only for a person gets no record of its own)
      const k = g.key.split('-'), n = g.naics || {};
      const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1], 'DOING BUSINESS AS NAME': g.name, ADDRESS: g.address, CITY: g.city || 'CHICAGO', STATE: 'IL', 'ZIP CODE': g.zip || '',
        'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood, LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? `The employer's OSHA injury and illness report for ${g.naicsYear}` : '', _source: 'ita', _naicsVersion: '2022' };
      rec._ita = itaSum(g.y, g.xc || []); itaEmployees(rec, g);
      if (!g.active && String(g.city || '').toUpperCase() !== 'CICERO') rec._inactive = { reason: 'not_seen', closed: `12/31/${g.latest}`, note: `Its latest OSHA injury and illness report is for ${g.latest}, and no City-licensed business at that address has a similar name; it may have closed, moved or stopped reporting.`, ita: true };
      rows.push(rec); byId.set(g.key, rec);
    });
    return rows;
  }
  /* ---- City building violations (data/bldg.json): violations the Department of Buildings recorded at addresses where a place
     on the map is, by inspection. Each address: the places there, and its inspections [date, inspection number, inspection
     status, category, bureau, number of violations]; each violation's details load on request from data/bldg_rows.json.
     The violations concern the building, whoever's business is in it. An address whose only places are Data Axle or Mergent
     listings shows to visitors as a place of its own, under its address (the listings stay hidden). */
  /* Each address may also have cases at the Department of Administrative Hearings (data/bldg.json "cases", from the City's
     Ordinance Violations): [violation date, docket, latest hearing date, its result, fine, administrative costs, number of
     violations]; the respondents, every hearing and the violations load on request from data/bldg_rows.json. A hearing
     date after today is the next one scheduled. Dates after today don't count as a place's latest. */
  const BLDG_TODAY = new Date(Date.now() - new Date().getTimezoneOffset() * 6e4).toISOString().slice(0, 10);
  /* ---- Certified firms (data/cert.json): firms in the City's directory of certified firms (MBE, WBE, VBE, BEPD, DBE, ACDBE;
     certified by the City or Cook County), joined where the firm's physical address is the place's and its name is like the
     place's. Each firm: [company, DBA, [certification types], certifying agency, certified, renewal, expiration, capability,
     owner]. */
  const CERT_TYPE = { MBE: 'Minority-owned business (MBE)', WBE: 'Women-owned business (WBE)', VBE: 'Veteran-owned business (VBE)', BEPD: 'Business owned by a person with a disability (BEPD)',
    DBE: 'Disadvantaged business enterprise (DBE)', ACDBE: 'Airport concession disadvantaged business (ACDBE)' };
  const certSum = (s) => { const firms = s.flatMap((g) => g.firms || []); const today = new Date().toISOString().slice(0, 10);
    return { s, firms, types: [...new Set(firms.flatMap((f) => f[2] || []))], current: firms.some((f) => !f[6] || f[6] >= today), latest: firms.map((f) => f[4] || '').sort().pop() || '' }; };
  function applyCert(rows) {
    if (!CERT || !Array.isArray(CERT.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    CERT.sites.forEach((g) => {
      const ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
      if (ts.size) { ts.forEach((t) => { t._cert = certSum([...(t._cert ? t._cert.s : []), g]); }); return; }
      if (!g.own || g.lat == null || !g.names) return;
      Object.values(g.names).forEach((nm, j) => {
        const k = g.key.split('-');
        const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1] + (j ? String.fromCharCode(97 + j) : ''), 'DOING BUSINESS AS NAME': nm, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
          'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood || '', LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
          'NAICS CODE': '', 'NAICS TITLE': '', 'NAICS 2-DIGIT': '', 'NAICS SECTOR': '', 'NAICS SOURCE': '', _own: 1, _ownName: nm || '', _source: 'cert' };
        rec._cert = certSum([g]); rows.push(rec); byId.set(idOf(rec), rec);
      });
    });
    return rows;
  }
  const certDay = (iso) => { const m = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? `${+m[2]}/${+m[3]}/${m[1]}` : ''; };
  function certHtml(r) {
    const b = r._cert; if (!b) return '';
    const today = new Date().toISOString().slice(0, 10);
    return b.firms.map((f) => `<div class="lobby-person"><div><b>${esc(f[0])}</b>${f[1] ? ` <span class="muted">(doing business as ${esc(f[1])})</span>` : ''}</div>` +
      `<div>${(f[2] || []).map((t) => `<span class="cert-t">${esc(CERT_TYPE[t] || t)}</span>`).join(' ')}${f[3] ? ` · certified by ${esc(f[3] === 'Chicago' ? 'the City of Chicago' : f[3])}` : ''}</div>` +
      `<div>${f[4] ? `Certified <span class="rec-date">${esc(certDay(f[4]))}</span>` : ''}${f[5] ? ` · renewal due <span class="rec-date">${esc(certDay(f[5]))}</span>` : ''}${f[6] ? ` · ${f[6] < today ? 'expired' : 'expires'} <span class="rec-date">${esc(certDay(f[6]))}</span>` : ''}</div>` +
      (f[8] ? `<div>Owner: ${esc(titleCaseName(f[8]))}</div>` : '') + (f[7] ? `<div class="muted">${esc(f[7])}</div>` : '') + '</div>').join('') +
      `<div class="nlrb-src">From the City of Chicago's directory of certified firms (Department of Procurement Services), which lists firms certified by the City or Cook County for its contracting programs, joined where the firm's physical address is this place's and its name is like the place's. <a href="https://chicago.mwdbe.com" target="_blank" rel="noopener">Search the directory ↗</a>${CERT && CERT.updated ? ` Added to the map ${esc(CERT.updated)}.` : ''}</div>`;
  }
  /* ---- Property tax-exempt parcels (data/taxex.json): parcels the Cook County Assessor lists as exempt from property tax,
     joined to every place at the parcel's address. Each parcel: [PIN, owner, class, [tax years], government 1/0, the
     Assessor's owner number, the owner's kind, the owner's group (a large owner)]. */
  const TAX_KIND = { city: 'City of Chicago', cityAg: 'Chicago government agency (CHA, CPS, Park District, CTA and others)', county: 'Cook County government', state: 'State of Illinois',
    federal: 'Federal government', regional: 'Regional district (Water Reclamation District, RTA/Metra)', gov: 'Another unit of government', row: 'Public way (street, alley, expressway)', pending: 'Exempt status pending',
    rel: 'Likely religious', edu: 'Likely educational', char: 'Likely charitable (hospitals, social services, housing, arts)', np: 'Nonprofit, kind not stated' };
  const irsParcel = (p) => { const m = IRS && IRS.parcels && IRS.parcels[p[0]]; const o = m && IRS.orgs && IRS.orgs[m[0]]; return o ? { ein: m[0], how: m[1], o } : null; };
  const taxKind = (p) => { const ir = irsParcel(p); return ir ? ir.o[15] : p[6] || (p[4] ? 'gov' : 'np'); };
  const taxexSum = (s) => { const ps = s.flatMap((g) => g.p || []); return { s, ps, n: ps.length, latest: Math.max(0, ...s.map((g) => g.latest || 0)), gov: ps.some((p) => p[4]), other: ps.some((p) => !p[4]),
    kinds: [...new Set(ps.map(taxKind))], groups: [...new Set(ps.map((p) => p[7] || ''))] }; };
  function applyTaxex(rows) {
    if (!TAXEX || !Array.isArray(TAXEX.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    TAXEX.sites.forEach((g) => {
      const ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
      if (ts.size) { ts.forEach((t) => { t._taxex = taxexSum([...(t._taxex ? t._taxex.s : []), g]); }); return; }
      if (!g.own || g.lat == null || !g.names) return;
      Object.values(g.names).forEach((nm, j) => {
        const k = g.key.split('-');
        const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1] + (j ? String.fromCharCode(97 + j) : ''), 'DOING BUSINESS AS NAME': nm, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
          'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood || '', LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
          'NAICS CODE': '', 'NAICS TITLE': '', 'NAICS 2-DIGIT': '', 'NAICS SECTOR': '', 'NAICS SOURCE': '', _own: 1, _ownName: nm || '', _source: 'taxex' };
        rec._taxex = taxexSum([g]); rows.push(rec); byId.set(idOf(rec), rec);
      });
    });
    return rows;
  }
  const taxexYears = (ys) => { ys = [...ys].sort(); const out = []; ys.forEach((y) => { const l = out[out.length - 1]; if (l && y === l[1] + 1) l[1] = y; else out.push([y, y]); }); return out.map(([a, b]) => (a === b ? String(a) : `${a}–${b}`)).join(', '); };
  function taxexHtml(r) {
    const b = r._taxex; if (!b) return '';
    const last = (TAXEX && TAXEX.years && TAXEX.years[1]) || b.latest;
    const many = new Set(b.s.map((g) => g.address)).size > 1;
    const G = (TAXEX && TAXEX.groups) || {};
    return b.s.map((g) => (g.p || []).map((p) => `<div class="lobby-person"><div>Listed owner: ${p[1] ? `<b>${esc(p[1])}</b>` : '<span class="muted">none listed</span>'}${p[5] ? ` <span class="muted">(Assessor owner no. ${esc(p[5])})</span>` : ''}</div>` +
      (irsParcel(p) ? (() => { const ir = irsParcel(p), o = ir.o; return `<div><span class="tx-kind tx-kind-${esc(o[15])}">${esc(IRS_PK[o[15]] || '')}</span> · IRS: <b>${esc(o[0])}</b> <span class="muted">(EIN ${esc(irsEin(ir.ein))}, ${esc(irsSub(o))}${o[5] && IRS_FOUND[o[5]] ? ', ' + esc(IRS_FOUND[o[5]]) : ''}${o[6] ? ', ' + esc(nteeOf(o[6])) : ''}; ${ir.how === 'addr' ? 'the owner\'s name at this address' : 'the only Chicago organization of the owner\'s name'})</span></div>`; })() : '') +
      `<div><span class="tx-kind tx-kind-${esc(taxKind(p))}">${irsParcel(p) ? '' : esc(TAX_KIND[taxKind(p)] || '')}</span>${p[7] && G[p[7]] && G[p[7]][0].toUpperCase() !== String(p[1]).toUpperCase() ? ` · ${esc(G[p[7]][0])}${G[p[7]][2] ? ` <span class="muted">(${G[p[7]][2].toLocaleString()} exempt parcels in Chicago)</span>` : ''}` : (p[7] && G[p[7]] && G[p[7]][2] ? ` <span class="muted">· ${G[p[7]][2].toLocaleString()} exempt parcels in Chicago</span>` : '')}</div>` +
      `<div>Exempt in tax year${p[3].length > 1 ? 's' : ''} <span class="rec-date">${esc(taxexYears(p[3]))}</span>${p[3][p[3].length - 1] < last ? ` <span class="muted">(not listed as exempt in ${last})</span>` : ''}</div>` +
      `<div class="muted">Parcel <a href="https://www.cookcountyassessor.com/pin/${esc(p[0])}" target="_blank" rel="noopener">${esc(p[0].replace(/^(\d\d)(\d\d)(\d{3})(\d{3})(\d{4})$/, '$1-$2-$3-$4-$5'))} ↗</a>${p[2] && p[2] !== 'EX' ? ` · class ${esc(p[2])}` : ''}${many ? ` · ${esc(g.address)}` : ''}</div></div>`).join('')).join('') +
      `<div class="nlrb-src">From the Cook County Assessor's list of parcels exempt from property tax (the property of religious, charitable and educational organizations and of units of government; the Illinois Department of Revenue grants the exemption). A parcel is shown on every place at its address: the owner is not necessarily this business, and the Assessor notes that owner names have not been regularly updated since 2017. <a href="https://datacatalog.cookcountyil.gov/d/vgzx-68gb" target="_blank" rel="noopener">The data ↗</a>${TAXEX && TAXEX.updated ? ` Added to the map ${esc(TAXEX.updated)}.` : ''} The owner's kind is the Assessor's owner number for the large public owners and otherwise read from the owner's name (\"likely\"); the Illinois Department of Revenue, which grants the exemption, publishes no list of its decisions.</div>`;
  }
  /* ---- City services (data/citysvc.json): the City's fire and police stations, public schools, public libraries and Park
     District buildings in the map area. Each confirms the place at its address that is a City facility or has no license
     (a listing from Data Axle or Mergent, or a place the update tools added for public records there), which takes its
     name; where there is none, it is a public place of its own. */
  const SVC_KIND = { fire: 'Fire station', police: 'Police station', school: 'Public school', library: 'Public library', park: 'Park District building',
    senior: 'Senior center', csc: 'Community service center', workforce: 'Workforce center', clinic: 'Public health clinic', ward: 'Ward office', warm: 'Warming center', cool: 'Cooling center' };
  const SVC_NOTE = { warm: 1, cool: 1 };   // seasonal: a note on the places at the address, not places of their own
  function applyCitySvc(rows) {
    if (!CITYSVC || !Array.isArray(CITYSVC.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const byAddr = new Map(); rows.forEach((r) => { if (r._inactive) return; const k = addrKey(r.ADDRESS); if (k) { if (!byAddr.has(k)) byAddr.set(k, []); byAddr.get(k).push(r); } });
    const drop = new Set();
    // the facilities first, then the warming and cooling centers, which go on the places at their address (a library, say)
    [...CITYSVC.sites.filter((g) => !SVC_NOTE[g.kind]), ...CITYSVC.sites.filter((g) => SVC_NOTE[g.kind])].forEach((g) => {
      if (SVC_NOTE[g.kind]) {
        const at = [...new Set([...(g.match || []).map((k) => byId.get(k)).filter(Boolean), ...(byAddr.get(addrKey(g.address)) || []), ...rows.filter((r) => r._citysvc && addrKey(r.ADDRESS) === addrKey(g.address))])].filter((r) => !r._inactive && !drop.has(r));
        // the City's facility there (a library, a senior center), or a place by the same name, or the one place there; not every
        // tenant of a large building
        const svc = at.filter((r) => r._citysvc), named = at.filter((r) => sameBusiness(g.name, [nameOf(r), r['LEGAL NAME'] || '', ...splitList(r.other_names)], false));
        (svc.length ? svc : named.length ? named : at.length === 1 ? at : []).forEach((t) => { t._relief = [...(t._relief || []).filter((x) => x.key !== g.key), g]; });
        return;
      }
      const near = [...new Set([...(g.match || []).map((k) => byId.get(k)).filter(Boolean), ...(byAddr.get(addrKey(g.address)) || [])])].filter((r) => !r._inactive && !r._citysvc);
      // the place it confirms: one with the City's name, or with no City or State license (a listing, or a public record's place)
      const KW = { fire: /FIRE|ENGINE|TRUCK/i, police: /POLICE|DISTRICT/i, school: /SCHOOL|ACADEMY|ELEM|HIGH|PREP|CPS/i, library: /LIBRARY|BRANCH/i, park: /PARK|FIELD ?HOUSE|POOL|GYM|NATATORIUM/i,
        senior: /SENIOR|ELDER|AGING/i, csc: /COMMUNITY SERVICE|FAMILY (AND|&) SUPPORT|DFSS/i, workforce: /WORKFORCE|EMPLOYMENT|JOB/i, clinic: /CLINIC|HEALTH|WIC\b|CDPH/i, ward: /WARD|ALDERM|ALDERPERSON|ALDERWOMAN/i }[g.kind];
      const named = near.filter((r) => CITY_NAME.test(nameOf(r)) || (KW && KW.test(nameOf(r))) || sameBusiness(g.name, [nameOf(r), r['LEGAL NAME'] || ''], false));
      const bare = near.filter((r) => !named.includes(r) && !licensesOf(r).length && !r._idfpr && r._source !== 'verified');
      // otherwise the places the update tools added for public records there, and a listing only if it is the one place there
      const ts = named.length ? named : [...bare.filter((r) => r._own), ...(bare.filter((r) => !r._own).length === 1 ? bare.filter((r) => !r._own) : [])];
      if (ts.length) {
        // the places with no license become one place under the City's name (their records together); a licensed one keeps its own
        const bare2 = ts.filter((t) => !licensesOf(t).length), lead = bare2[0], names = [];
        bare2.slice(1).forEach((t) => { Object.keys(t).forEach((f) => { if (f[0] === '_' && !(f in lead)) lead[f] = t[f]; });
          lead.all_site_ids = [...new Set([...splitList(lead.all_site_ids), idOf(t), ...splitList(t.all_site_ids)])].join('; '); names.push(nameOf(t)); drop.add(t); });
        if (lead) { const was = nameOf(lead); if (normName(was) !== normName(g.name)) names.unshift(was);
          lead['DOING BUSINESS AS NAME'] = g.name; lead['LEGAL NAME'] = '';
          const other = [...new Set([...splitList(lead.other_names), ...names.filter((x) => x && normName(x) !== normName(g.name))])]; if (other.length) lead.other_names = other.join('; ');
          lead._citysvc = g; if (lead._own) lead._ownName = lead._ownName || g.name;
          const n = g.naics || {}; if (!clean(lead['NAICS CODE']) && n.code) Object.assign(lead, { 'NAICS CODE': n.code, 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': n.code.slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': 'Assigned from the kind of City facility', _naicsVersion: '2022' }); }
        ts.filter((t) => licensesOf(t).length).forEach((t) => { t._citysvc = g; });
        return;
      }
      if (g.lat == null || g.lon == null) return;   // (a ward office the City gives no location for, with no place at its address)
      const k = g.key.split('-'), n = g.naics || {};
      const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1], 'DOING BUSINESS AS NAME': g.name, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': g.zip || '',
        'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.caName || '', LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'Assigned from the kind of City facility' : '',
        _source: 'citysvc', _naicsVersion: '2022', _citysvc: g };
      rows.push(rec); byId.set(g.key, rec);
    });
    return drop.size ? rows.filter((r) => !drop.has(r)) : rows;
  }
  // a warming or cooling center at the place
  function reliefHtml(r) {
    return (r._relief || []).map((g) => { const S = (CITYSVC && CITYSVC.sets && CITYSVC.sets[g.kind]) || {};
      return `<div class="popup-cityoffice popup-relief" role="note"><b>${esc(SVC_KIND[g.kind])}${S.agency ? ', ' + esc(S.agency) : ''}.</b> Listed in the City's ${esc(S.title || 'records')}${S.id ? ` (<a href="https://data.cityofchicago.org/d/${esc(S.id)}" target="_blank" rel="noopener">Chicago Data Portal ↗</a>)` : ''}${g.kind === 'warm' ? ', open in winter' : ', open in summer'}; call 311 to check it is open.${g.hours ? `<div>Hours: ${esc(g.hours)}</div>` : ''}</div>`; }).join('');
  }
  function citysvcHtml(r) {
    const g = r._citysvc; if (!g) return '';
    const S = (CITYSVC && CITYSVC.sets && CITYSVC.sets[g.kind]) || {};
    const bits = [g.grades ? 'Grades ' + esc(g.grades.replace(/,\s*/g, ', ')) : '', g.type ? esc(g.type) : '', g.park && !normName(g.name).includes(normName(g.park)) ? 'In ' + esc(g.park) : ''].filter(Boolean).join(' · ');
    return `<div class="popup-cityoffice" role="note"><b>${esc(SVC_KIND[g.kind] || S.title || 'City service')}${S.agency ? ', ' + esc(S.agency) : ''}.</b> Confirmed by the City's ${esc(S.title || 'facility records')}${S.id ? ` (<a href="https://data.cityofchicago.org/d/${esc(S.id)}" target="_blank" rel="noopener">Chicago Data Portal ↗</a>)` : ''}.` +
      (normName(nameOf(r)) !== normName(g.name) ? ` <span>Listed there as ${esc(g.name)}.</span>` : '') +
      (bits ? `<div>${bits}</div>` : '') + (g.hours ? `<div>Hours: ${esc(g.hours)}</div>` : '') +
      (g.phone || g.web ? `<div>${g.phone ? esc(g.phone) : ''}${g.phone && g.web ? ' · ' : ''}${g.web && safeUrl(g.web) ? `<a href="${esc(g.web)}" target="_blank" rel="noopener">Website ↗</a>` : ''}</div>` : '') + '</div>';
  }
  /* ---- City-owned land (data/cityland.json): the City-Owned Land Inventory's parcels at the place's address, now or in the
     past. Each parcel: [PIN, status, managing department or program, acquired, sold, sq ft, land value, zoning]. Joined to the
     places the update tool found at the address, or, where those aren't on this map (a listing the visitor can't see), to
     the places at the same address. */
  const CITY_ORG = { '2FM': 'Department of Fleet and Facility Management', '2FM Surplus': 'Department of Fleet and Facility Management (surplus)',
    DOH: 'Department of Housing', CDOT: 'Chicago Department of Transportation', DWM: 'Department of Water Management', CTA: 'Chicago Transit Authority',
    CHA: 'Chicago Housing Authority', 'Chicago Housing Authority': 'Chicago Housing Authority', 'Chicago Public Schools': 'Chicago Public Schools',
    'Park District': 'Chicago Park District', 'Chicago Park District': 'Chicago Park District', PBC: 'Public Building Commission', 'CDA Midway': 'Chicago Department of Aviation (Midway)',
    'DPD Large Lots': 'Department of Planning and Development (Large Lots)', 'DPD Planning': 'Department of Planning and Development',
    'DPD Open Space': 'Department of Planning and Development (open space)', 'DPD Real Estate': 'Department of Planning and Development (real estate)',
    'DPD Business Development': 'Department of Planning and Development (business development)', 'DPD Economic Development': 'Department of Planning and Development (economic development)',
    'DPD Land Resources': 'Department of Planning and Development (land resources)', 'DPD ANLAP': 'Department of Planning and Development (ANLAP)',
    'CBB Round 1': 'Department of Planning and Development (ChiBlockBuilder)', 'Revenue Lot': 'Department of Finance (revenue lot)', 'Skyway Concessions': 'Chicago Skyway (concession)', 'Open Space': 'open space' };
  const cityOrg = (o) => CITY_ORG[o] || o || '';
  // only land the City owns or leases now, or sold in the past 24 months (counted from today, so a sale ages out between updates)
  const clRecent = (p) => p[1] === 'Owned by City' || p[1] === 'Leased' || (p[1] === 'Sold' && !!p[4] && p[4] >= new Date(Date.now() - 730.5 * 864e5).toISOString().slice(0, 10));
  const citylandSum = (s) => { const ps = s.flatMap((g) => g.p || []); const now = ps.filter((x) => x[1] === 'Owned by City' || x[1] === 'Leased');
    return { s, ps, n: ps.length, owned: now.length > 0, orgs: [...new Set(now.map((x) => x[2]).filter(Boolean))] }; };
  function applyCityland(rows) {
    if (!CITYLAND || !Array.isArray(CITYLAND.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const byAddr = new Map(); rows.forEach((r) => { if (r._inactive) return; const k = addrKey(r.ADDRESS); if (k) { if (!byAddr.has(k)) byAddr.set(k, []); byAddr.get(k).push(r); } });
    CITYLAND.sites.forEach((g0) => {
      const g = { ...g0, p: (g0.p || []).filter(clRecent) }; if (!g.p.length) return;
      let ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
      if (!ts.size) ts = new Set(byAddr.get(addrKey(g.address)) || []);
      ts.forEach((t) => { t._cityland = citylandSum([...(t._cityland ? t._cityland.s : []), g]); });
    });
    return rows;
  }
  const clDay = (iso) => { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || ''); return m ? `${+m[2]}/${+m[3]}/${m[1]}` : ''; };
  function citylandHtml(r) {
    const b = r._cityland; if (!b) return '';
    const many = new Set(b.s.map((g) => g.address)).size > 1;
    return b.s.map((g) => (g.p || []).map((p) => `<div class="lobby-person"><div><b>${esc(p[1] === 'Owned by City' ? 'Owned by the City' : p[1] === 'Leased' ? 'Owned by the City, leased' : p[1] === 'Sold' ? 'Sold by the City: no longer City property' : p[1] || 'Listed')}</b>${p[2] ? ` · managed by ${esc(cityOrg(p[2]))}` : ''}</div>` +
      `<div>${p[3] ? `Acquired <span class="rec-date">${esc(clDay(p[3]))}</span>` : ''}${p[4] ? `${p[3] ? ' · ' : ''}sold <span class="rec-date">${esc(clDay(p[4]))}</span>` : ''}${p[5] ? `${p[3] || p[4] ? ' · ' : ''}${p[5].toLocaleString()} sq ft` : ''}${p[6] ? ` · land value ${money(p[6])}` : ''}${p[7] ? ` · zoned ${esc(p[7])}` : ''}</div>` +
      `<div class="muted">Parcel <a href="https://www.cookcountyassessor.com/pin/${esc(p[0])}" target="_blank" rel="noopener">${esc(String(p[0]).replace(/^(\d\d)(\d\d)(\d{3})(\d{3})(\d{4})$/, '$1-$2-$3-$4-$5'))} ↗</a>${many ? ` · ${esc(g.address)}` : ''}</div></div>`).join('')).join('') +
      `<div class="nlrb-src">From the City of Chicago's City-Owned Land Inventory (Department of Planning and Development, Chicago Data Portal)${CITYLAND.asOf ? `, as of ${esc(CITYLAND.asOf)}` : ''}. A parcel is shown on every place at its address; land the City sold more than 24 months ago is not shown. <a href="https://data.cityofchicago.org/d/aksk-kvfp" target="_blank" rel="noopener">The inventory ↗</a></div>`;
  }
  // a City office: a place of a City department, agency or office on land the City owns now
  const CITY_NAME = /\b(CITY OF CHICAGO|CHICAGO (POLICE|FIRE|PUBLIC LIBRARY|DEPARTMENT|DEPT|PARK DISTRICT|HOUSING AUTHORITY|TRANSIT AUTHORITY|PUBLIC SCHOOLS)|DEP(ARTMEN)?T\.? OF|POLICE (STATION|DEP(ARTMEN)?T|DISTRICT|HEADQUARTERS)|FIRE (STATION|DEP(ARTMEN)?T|ENGINE|HOUSE)|ENGINE CO(MPANY)?\b|TRUCK CO(MPANY)?\b|PUBLIC LIBRARY|BRANCH LIBRARY|CHICAGO PUB[A-Z]*|ALDERM[AE]N|WARD OFFICE|STREETS (AND|&) SAN|SANITATION|WATER MANAGEMENT|PUBLIC HEALTH|MENTAL HEALTH CENTER|SENIOR CENTER|COMMUNITY SERVICE CENTER|FAMILY (AND|&) SUPPORT|BUREAU OF|CITY HALL|CHICAGO (CITY|MUNICIPAL))\b/i;
  function cityOffice(r, names) {
    const b = r._cityland; if (!b || !b.owned) return null;
    const gov = names.find((n) => n && CITY_NAME.test(n));
    if (gov) return { name: gov, org: b.orgs[0] || '' };
    if (!names.filter(Boolean).length && b.orgs.some((o) => /^2FM/.test(o))) return { name: '', org: b.orgs.find((o) => /^2FM/.test(o)) };
    return null;
  }
  function cityOfficeHtml(r) {
    const c = r._cityOffice; if (!c) return '';
    return `<div class="popup-cityoffice" role="note"><b>City of Chicago property.</b> The City-Owned Land Inventory lists this address as owned by the City${c.org ? `, managed by the ${esc(cityOrg(c.org))}` : ''}.${c.name ? '' : ' No business name is on file for it.'}</div>`;
  }
  /* ---- Property records (data/parcels.json): the parcels the Cook County Assessor lists at the place's address, with their
     owners and taxpayers, class and latest assessed values. Each parcel: [PIN, class, owner, taxpayer, assessed value, stage
     (b: Board of Review, c: Assessor certified, m: mailed), value year, land, building, owner's mailing address, taxpayer's
     mailing address]; the mailing addresses come only to the team. */
  const delinqOf = (pin) => (DELINQ && DELINQ.pins && DELINQ.pins[pin]) || null;
  const parcelsSum = (s) => { const ps = s.flatMap((g) => g.p || []); const dl = ps.flatMap((p) => delinqOf(p[0]) || []); return { s, ps, n: ps.length, av: ps.reduce((a, p) => a + (p[4] || 0), 0), mv: ps.reduce((a, p) => a + parcelMv(p), 0), dn: dl.length, damt: dl.reduce((a, x) => a + (x[2] || 0), 0) }; };
  const PARCEL_LEVEL = { 1: 0.1, 2: 0.1, 3: 0.1, 4: 0.2, 5: 0.25, 6: 0.1, 7: 0.1, 8: 0.1, 9: 0.1 };
  const parcelMv = (p) => { const l = PARCEL_LEVEL[String(p[1] || '')[0]]; return l && p[4] ? Math.round(p[4] / l) : 0; };
  const PARCEL_CLASS = { 0: 'Exempt or railroad', 1: 'Vacant land', 2: 'Residential (6 units or fewer)', 3: 'Multi-family rental (7 units or more)', 4: 'Not-for-profit', 5: 'Commercial or industrial',
    6: 'Industrial incentive (6b)', 7: 'Commercial incentive (7a to 7c)', 8: 'Commercial or industrial incentive (Class 8)', 9: 'Affordable rental incentive (Class 9)', E: 'Exempt', R: 'Railroad' };
  function applyParcels(rows) {
    if (!PARCELS || !Array.isArray(PARCELS.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    PARCELS.sites.forEach((g) => {
      const ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
      if (ts.size) ts.forEach((t) => { t._parcels = parcelsSum([...(t._parcels ? t._parcels.s : []), g]); });
    });
    return rows;
  }
  function parcelsHtml(r) {
    const b = r._parcels; if (!b) return '';
    const many = new Set(b.s.map((g) => g.address)).size > 1;
    const stage = { b: 'Board of Review', c: 'Assessor certified', m: 'Assessor mailed' };
    return (b.n > 1 ? `<div class="pay-sum"><b>${b.n.toLocaleString()} parcels</b>: ${money(b.av)} assessed${b.mv ? `, about ${money(b.mv)} market value` : ''} in all.</div>` : '') +
      (b.dn ? `<div class="pay-sum dlq"><b>Delinquent property taxes:</b> ${b.dn.toLocaleString()} tax year${b.dn > 1 ? 's' : ''} sold, forfeited or open${b.damt ? `, ${money(b.damt)}` : ''} (County Clerk).</div>` : '') +
      b.s.map((g) => (g.p || []).map((p) => {
        const pin = String(p[0]), dash = pin.replace(/^(\d\d)(\d\d)(\d{3})(\d{3})(\d{4})$/, '$1-$2-$3-$4-$5'), mv = parcelMv(p), cls = String(p[1] || '');
        return `<div class="lobby-person"><div><b>Parcel ${esc(dash)}</b>${many ? ` <span class="muted">${esc(g.address)}</span>` : ''}</div>` +
          (cls ? `<div>Class ${esc(cls)}: ${esc(PARCEL_CLASS[cls[0]] || 'other')}</div>` : '') +
          (p[2] ? `<div>Owner: <b>${esc(p[2])}</b>${p[9] ? ` <span class="muted">· mailing: ${esc(p[9])}</span>` : ''}</div>` : '') +
          (p[3] && p[3] !== p[2] ? `<div>Taxpayer: ${esc(p[3])}${p[10] ? ` <span class="muted">· mailing: ${esc(p[10])}</span>` : ''}</div>` : (p[10] && p[10] !== p[9] ? `<div class="muted">Tax bill mailed to ${esc(p[10])}</div>` : '')) +
          (p[4] != null ? `<div>Assessed value ${money(p[4])}${p[7] != null && p[8] != null ? ` <span class="muted">(land ${money(p[7])}, building ${money(p[8])})</span>` : ''}, ${esc(String(p[6] || ''))} ${esc(stage[p[5]] || '')}${mv ? ` · <b>about ${money(mv)}</b> market value` : ''}</div>` : '<div class="muted">No assessed value listed</div>') +
          ((dl) => dl ? `<div class="dlq">Delinquent taxes: ${dl.map((x) => `${x[0] || '?'}${x[1] ? ' ' + esc(x[1].toLowerCase()) : ''}${x[2] ? ' ' + money(x[2]) : ''}${x[3] ? ` (${esc(payDay(x[3]))})` : ''}`).join('; ')}</div>` : (DELINQ ? '<div class="muted">No delinquent taxes in the Clerk\'s file</div>' : ''))(delinqOf(pin)) +
          `<div class="muted"><a href="https://www.cookcountyassessor.com/pin/${esc(pin)}" target="_blank" rel="noopener">Assessor's record ↗</a> · <a href="https://cookcountyclerkil.gov/service/delinquent-property-tax-search?pin=${esc(pin)}" target="_blank" rel="noopener">Clerk: delinquent taxes ↗</a> · <a href="https://www.cookcountytreasurer.com/" target="_blank" rel="noopener" title="Search the Treasurer's Your Property Tax Overview by PIN ${esc(dash)}">Treasurer: payments and bills ↗</a></div></div>`;
      }).join('')).join('') +
      `<div class="nlrb-src">From the Cook County Assessor's open data (Parcel Addresses and Assessed Values)${PARCELS && PARCELS.updated ? `, added to the map ${esc(PARCELS.updated)}` : ''}. Parcels are joined by street address, so they show on every place at the address: the owner is often a landlord, not this business. The Assessor says owner and taxpayer names are only intermittently updated. Market value is estimated from the assessed value and the class's level of assessment (10% for most classes, 20% not-for-profit, 25% commercial and industrial). ${EDITOR ? '<b>Mailing addresses are shown to the team only.</b> ' : ''}${DELINQ ? `Delinquent taxes (sold at the tax sale, forfeited or open) are from the Cook County Clerk's delinquent property file${DELINQ.updated ? `, added ${esc(DELINQ.updated)}` : ''}. ` : ''}Payments and tax bills are on the Cook County Treasurer's site: search its Your Property Tax Overview by the parcel number.</div>`;
  }
  /* ---- Building permits (data/permits.json): permits the Department of Buildings issued at the place's address since 2016.
     Each permit: [issued, permit number, type index, reported cost, total fee, work description, applied, work type, [[role, name,
     city state ZIP (team only)], ...]]. */
  const permitsSum = (s) => { const ps = s.flatMap((g) => g.p || []); return { s, ps, n: ps.length, latest: ps.reduce((a, p) => (p[0] > a ? p[0] : a), ''), cost: ps.reduce((a, p) => a + (p[3] || 0), 0) }; };
  const permitType = (p) => (((PERMITS || {}).types || [])[p[2]] || '');
  function applyPermits(rows) {
    if (!PERMITS || !Array.isArray(PERMITS.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    PERMITS.sites.forEach((g) => {
      const ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
      if (ts.size) { ts.forEach((t) => { t._permits = permitsSum([...(t._permits ? t._permits.s : []), g]); }); return; }
      if (!g.own || g.lat == null || !g.names) return;
      Object.values(g.names).forEach((nm, j) => {
        const k = g.key.split('-');
        const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1] + (j ? String.fromCharCode(97 + j) : ''), 'DOING BUSINESS AS NAME': nm, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
          'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood || '', LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
          'NAICS CODE': '', 'NAICS TITLE': '', 'NAICS 2-DIGIT': '', 'NAICS SECTOR': '', 'NAICS SOURCE': '', _own: 1, _ownName: nm || '', _source: 'permits' };
        rec._permits = permitsSum([g]); rows.push(rec); byId.set(idOf(rec), rec);
      });
    });
    return rows;
  }
  function permitsHtml(r) {
    const b = r._permits; if (!b) return '';
    const many = new Set(b.s.map((g) => g.address)).size > 1;
    const all = b.s.flatMap((g) => (g.p || []).map((p) => [p, g.address])).sort((x, y) => (y[0][0] + y[0][1]).localeCompare(x[0][0] + x[0][1]));
    const row = ([p, a]) => `<div class="lobby-person"><div><b>${esc(permitType(p))}</b> <span class="rec-date">${esc(payDay(p[0]))}</span>${p[3] ? ` · reported cost ${money(p[3])}` : ''}</div>` +
      (p[5] ? `<div>${esc(p[5])}</div>` : '') +
      (p[8] && p[8].length ? `<div class="bp-who">${p[8].map((c) => `${c[0] ? `<span class="muted">${esc(c[0])}:</span> ` : ''}${esc(c[1])}${c[2] ? ` <span class="muted">(${esc(c[2])})</span>` : ''}`).join(' · ')}</div>` : '') +
      `<div class="muted">Permit ${esc(p[1])}${p[7] ? ` · ${esc(p[7])}` : ''}${p[6] && p[6] !== p[0] ? ` · applied ${esc(payDay(p[6]))}` : ''}${p[4] ? ` · fees ${money(p[4])}` : ''}${many ? ` · ${esc(a)}` : ''}</div></div>`;
    return `<div class="pay-sum"><b>${b.n.toLocaleString()} permit${b.n > 1 ? 's' : ''}</b> since ${esc(String((PERMITS && PERMITS.since) || '2016').slice(0, 4))}${b.cost ? `, ${money(b.cost)} in reported costs` : ''}${b.latest ? `, the latest issued ${esc(payDay(b.latest))}` : ''}.</div>` +
      all.slice(0, 10).map(row).join('') + (all.length > 10 ? `<details class="cc-more"><summary>Show ${(all.length - 10).toLocaleString()} more</summary>${all.slice(10).map(row).join('')}</details>` : '') +
      `<div class="nlrb-src">From the City of Chicago's Building Permits (Department of Buildings)${PERMITS && PERMITS.updated ? `, added to the map ${esc(PERMITS.updated)}` : ''}. A permit is shown on every place at its address: the work is the property's, not necessarily this business's. The owners, contractors, architects and others are as named on the permit${EDITOR ? '; their city and ZIP are shown to the team only' : ''}. <a href="https://data.cityofchicago.org/d/ydr8-5enu" target="_blank" rel="noopener">The data ↗</a></div>`;
  }
  /* ---- Federal sources the server downloads (data/echo.json, ppp.json, usasp.json): EPA facility compliance (ECHO),
     Paycheck Protection Program loans and federal contracts and grants (USAspending), each joined to places on the map */
  function attachSites(D, field, sum) {
    if (!D || !Array.isArray(D.sites)) return (rows) => rows;
    return (rows) => {
      const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
      D.sites.forEach((g) => new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean)).forEach((t) => { t[field] = sum([...(t[field] ? t[field].s : []), g]); }));
      return rows;
    };
  }
  const echoSum = (s) => { const d = s.map((g) => g.d || {}); const mx = (k) => d.reduce((a, x) => (x[k] && x[k] > a ? x[k] : a), '');
    return { s, n: s.length, snc: d.some((x) => x.snc), viol: d.some((x) => /violation/i.test(x.status || '') && !/no violation/i.test(x.status || '')), pen: d.reduce((a, x) => a + (x.pen || 0), 0),
      latest: [mx('lastInsp'), mx('lastInf'), mx('lastForm'), mx('lastPen')].sort().pop() || '', lastPen: mx('lastPen'), progs: [...new Set(d.flatMap((x) => x.progs || []))] }; };
  /* ---- Motor carrier registrations (data/fmcsa.json, FMCSA's Company Census File): a carrier {dot, name, dba, address, how,
     d: {op (A interstate, B intrastate with hazardous materials, C intrastate), cls, org, pu, tu, bu, dr, cdl, hm, mcs, mi, miY,
     add, rating (S, C, U), ratingD, rev, revD, crash, mc, mcSt, cargo, off (officers: team only)}} */
  const mcSum = (s) => { const d = s.map((g) => g.d || {});
    return { s, n: s.length, pu: d.reduce((a, x) => a + (x.pu || 0), 0), dr: d.reduce((a, x) => a + (x.dr || 0), 0), hm: d.some((x) => x.hm),
      rating: d.map((x) => x.rating).find((x) => x === 'U') || d.map((x) => x.rating).find((x) => x === 'C') || d.map((x) => x.rating).find(Boolean) || '',
      latest: d.map((x) => x.mcs || '').sort().pop() || '', kinds: [...new Set(d.map((x) => (/AUTHORIZED FOR HIRE|EXEMPT FOR HIRE/.test(x.cls || '') ? 'hire' : /PRIVATE/.test(x.cls || '') ? 'private' : 'other')))] }; };
  const MC_OP = { A: 'Interstate', B: 'Intrastate, with hazardous materials', C: 'Intrastate, no hazardous materials' };
  const MC_RATING = { S: 'Satisfactory', C: 'Conditional', U: 'Unsatisfactory' };
  function mcHtml(r) {
    const b = r._mc; if (!b) return '';
    const day = (iso) => { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || ''); return m ? `${+m[2]}/${+m[3]}/${m[1]}` : ''; };
    const lc = (t) => String(t || '').toLowerCase().replace(/(^|[\s;,(])\S/g, (x) => x.toUpperCase());
    return b.s.map((g) => { const d = g.d || {};
      const fleet = [d.pu ? `${d.pu.toLocaleString()} power unit${d.pu > 1 ? 's' : ''}` : '', d.tu && d.tu !== d.pu ? `${d.tu.toLocaleString()} truck${d.tu > 1 ? 's' : ''}` : '', d.bu ? `${d.bu.toLocaleString()} bus${d.bu > 1 ? 'es' : ''}` : '',
        d.dr ? `${d.dr.toLocaleString()} driver${d.dr > 1 ? 's' : ''}${d.cdl ? ` (${d.cdl.toLocaleString()} with a CDL)` : ''}` : ''].filter(Boolean).join(' · ');
      return `<div class="lobby-person"><div><b>${esc(titleCaseName(g.name))}</b>${g.dba ? ` <span class="muted">d/b/a ${esc(titleCaseName(g.dba))}</span>` : ''}</div>` +
        `<div>USDOT <a href="https://safer.fmcsa.dot.gov/query.asp?searchtype=ANY&query_type=queryCarrierSnapshot&query_param=USDOT&query_string=${encodeURIComponent(g.dot)}" target="_blank" rel="noopener">${esc(g.dot)} ↗</a>${d.mc ? ` · docket ${esc(d.mc)}${d.mcSt === 'I' ? ' (inactive)' : ''}` : ''}${d.org ? ` · ${esc(lc(d.org))}` : ''}</div>` +
        `<div>${esc(MC_OP[d.op] || 'Operation not given')}${d.cls ? ` · ${esc(lc(d.cls).replace(/;/g, ', '))}` : ''}${d.hm ? ' · <b>carries hazardous materials</b>' : ''}</div>` +
        (fleet ? `<div>${fleet}</div>` : '') +
        (d.cargo && d.cargo.length ? `<div class="muted">Cargo: ${esc(d.cargo.join(', '))}</div>` : '') +
        (d.rating ? `<div${d.rating === 'U' || d.rating === 'C' ? ' class="dlq"' : ''}>FMCSA safety rating: <b>${esc(MC_RATING[d.rating] || d.rating)}</b>${d.ratingD ? ` (${esc(day(d.ratingD))})` : ''}</div>` : '') +
        (d.crash ? `<div class="muted">Recordable crash rate at its last review: ${esc(String(d.crash))} per million miles${d.revD ? ` (${esc(day(d.revD))})` : ''}</div>` : '') +
        `<div class="muted">${d.mcs ? `Registration (MCS-150) last updated ${esc(day(d.mcs))}` : 'Registration date not given'}${d.mi ? ` · ${d.mi.toLocaleString()} miles driven${d.miY ? ` in ${d.miY}` : ''}` : ''}${d.add ? ` · registered since ${esc(day(d.add).replace(/^\d+\/\d+\//, ''))}` : ''}</div>` +
        (d.off && d.off.length ? `<div class="muted">Company officers (team only): ${esc(d.off.map(titleCaseName).join(', '))}</div>` : '') + '</div>'; }).join('') +
      `<div class="nlrb-src">From the registrations carriers file with the Federal Motor Carrier Safety Administration (form MCS-150), in its Company Census File${FMCSA && FMCSA.updated ? `, added to the map ${esc(FMCSA.updated)}` : ''}. The fleet, drivers and mileage are the carrier's own figures. Joined to this place because the carrier is registered at this address under a name like its name. The USDOT number links to FMCSA's company snapshot.</div>`;
  }
  const pppSum = (s) => { const l = s.flatMap((g) => g.loans || []); return { s, loans: l, n: l.length, amt: l.reduce((a, x) => a + (x[1] || 0), 0), forg: l.reduce((a, x) => a + (x[2] || 0), 0), latest: l.map((x) => x[0]).sort().pop() || '' }; };
  const usaSum = (s) => { const a = s.flatMap((g) => g.aw || []); return { s, aw: a, n: a.length, amt: a.reduce((t, x) => t + (x[3] || 0), 0), latest: a.map((x) => x[4]).sort().pop() || '', kinds: [...new Set(a.map((x) => x[0]))] }; };
  const fedDay = (iso) => { const m = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? `${+m[2]}/${+m[3]}/${m[1]}` : ''; };
  const ECHO_HIST = { _: 'no violation', V: 'violation', S: 'significant violation', U: 'undetermined' };
  // the date a facility's compliance status is as of: EPA's ECHO file date, else the day it was added to the map
  const echoAsOf = () => (ECHO && ECHO.asOf ? ` as of ${esc(fedDay(ECHO.asOf))}` : ECHO && ECHO.updated ? ` as of ${esc(ECHO.updated)}` : '');
  function echoHtml(r) {
    const b = r._echo; if (!b) return '';
    return b.s.map((g) => { const d = g.d || {};
      return `<div class="lobby-person"><div><b>${esc(titleCaseName(g.name))}</b>${g.how === 'addr' ? ' <span class="muted">(a facility at this address)</span>' : ''}${d.active === 'N' ? ' <span class="muted">· inactive</span>' : ''}${d.major ? ' · <b>major facility</b>' : ''}</div>` +
        (d.progs && d.progs.length ? `<div>Regulated for: ${esc(d.progs.join(', '))}</div>` : '') +
        `<div${d.snc ? ' class="dlq"' : ''}>${d.snc ? '<b>In significant violation</b>' : esc(d.status || 'Compliance status not given')}${d.snc || d.status ? echoAsOf() : ''}${d.qnc ? ` · ${d.qnc} of the past 12 quarters out of compliance` : ''}</div>` +
        `<div>${d.insp ? `${d.insp} inspection${d.insp > 1 ? 's' : ''} in five years${d.lastInsp ? `, the latest ${esc(fedDay(d.lastInsp))}` : ''}` : 'No inspections in five years'}${d.inf ? ` · ${d.inf} informal action${d.inf > 1 ? 's' : ''}` : ''}${d.form ? ` · <b>${d.form} formal enforcement action${d.form > 1 ? 's' : ''}</b>${d.lastForm ? ` (latest ${esc(fedDay(d.lastForm))})` : ''}` : ''}</div>` +
        (d.pen ? `<div><b>${money(d.pen)}</b> in penalties (${d.npen || '?'})${d.lastPen ? `, the latest ${esc(fedDay(d.lastPen))}${d.lastPenAmt ? ` for ${money(d.lastPenAmt)}` : ''}` : ''}</div>` : '') +
        (d.tri ? `<div>Toxics Release Inventory: ${Math.round(d.tri).toLocaleString()} lb released or transferred${d.triOn ? ` (${Math.round(d.triOn).toLocaleString()} lb on site)` : ''} in the latest year EPA had in ECHO${ECHO && (ECHO.asOf || ECHO.updated) ? ` as of ${esc(ECHO.asOf ? fedDay(ECHO.asOf) : ECHO.updated)}` : ''}${r._tri ? '; the facility\'s reports year by year are under <i>EPA Toxics Release Inventory</i>' : ''}</div>` : '') +
        `<div class="muted">EPA facility ${esc(g.frs)}${d.naics ? ` · NAICS ${esc(d.naics)}` : ''}${d.url ? ` · <a href="${esc(d.url)}" target="_blank" rel="noopener">EPA's facility report ↗</a>` : ''}</div></div>`; }).join('') +
      `<div class="nlrb-src">From EPA's Enforcement and Compliance History Online (ECHO), which covers EPA's and Illinois's air, water and hazardous waste programs${ECHO && ECHO.updated ? `, added to the map ${esc(ECHO.updated)}` : ''}. A facility is joined to the place whose name is like its own, or, where none is, to every place at its address. Inspections and enforcement are counted over the past five years, as ECHO counts them; penalties over the facility's history in ECHO.</div>`;
  }
  function pppHtml(r) {
    const b = r._ppp; if (!b) return '';
    return (b.n > 1 ? `<div class="pay-sum"><b>${b.n} loans, ${money(b.amt)}</b>${b.forg ? `; ${money(b.forg)} forgiven` : ''}.</div>` : '') +
      b.loans.map((l) => `<div class="lobby-person"><div><b>${money(l[1])}</b> approved <span class="rec-date">${esc(fedDay(l[0]))}</span>${l[4] != null ? ` · ${l[4].toLocaleString()} job${l[4] === 1 ? '' : 's'} reported` : ''}</div>` +
        `<div>${l[2] ? `${money(l[2])} forgiven${l[3] ? ` ${esc(fedDay(l[3]))}` : ''}` : 'Not forgiven'}${l[6] ? ` · ${esc(l[6])}` : ''}${l[5] ? ` · lender ${esc(l[5])}` : ''}</div>` +
        `<div class="muted">Borrower: ${esc(l[7])}${l[9] ? ` · ${esc(l[9])}` : ''}${l[8] ? ` · loan ${esc(l[8])}` : ''}</div></div>`).join('') +
      `<div class="nlrb-src">From the U.S. Small Business Administration's Paycheck Protection Program loan data (2020 and 2021)${PPP && PPP.updated ? `, added to the map ${esc(PPP.updated)}` : ''}. A loan is joined to a place at the borrower's address whose name is like the borrower's. <a href="https://data.sba.gov/dataset/ppp-foia" target="_blank" rel="noopener">The data ↗</a></div>`;
  }
  function usaHtml(r) {
    const b = r._usasp; if (!b) return '';
    const row = (a) => `<div class="lobby-person"><div><b>${money(a[3])}</b> ${a[0] === 'c' ? 'contract' : 'grant'} from ${esc(a[2] || 'a federal agency')}</div>` +
      (a[6] ? `<div>${esc(a[6])}</div>` : '') +
      `<div class="muted">${a[4] ? `${esc(fedDay(a[4]))}${a[5] ? ' to ' + esc(fedDay(a[5])) : ''} · ` : ''}${esc(a[1])}${a[7] ? ` · to ${esc(a[7])}` : ''}${a[8] ? ` · <a href="${esc(a[8])}" target="_blank" rel="noopener">USAspending ↗</a>` : ''}</div></div>`;
    const all = b.aw;
    return `<div class="pay-sum"><b>${b.n.toLocaleString()} federal award${b.n > 1 ? 's' : ''}, ${money(b.amt)} obligated</b> since fiscal ${esc(String((USASP && USASP.since) || '2016').slice(0, 4) * 1 + 1)}.</div>` +
      all.slice(0, 8).map(row).join('') + (all.length > 8 ? `<details class="cc-more"><summary>Show ${(all.length - 8).toLocaleString()} more</summary>${all.slice(8).map(row).join('')}</details>` : '') +
      `<div class="nlrb-src">From USAspending.gov: federal prime contracts and grants to recipients in Cook County${USASP && USASP.updated ? `, added to the map ${esc(USASP.updated)}` : ''}, joined where the recipient's address is this place's and its name is like the place's.</div>`;
  }
  /* ---- EDGE tax credit agreements (data/edge.json, DCEO's EDGE Agreements list). An agreement: [date executed, project
     location, new jobs target, retained jobs target, estimated value of the credit, in an underserved area, agreement URL] */
  const edgeSum = (s) => { const a = s.flatMap((g) => g.ag || []).sort((x, y) => String(y[0]).localeCompare(String(x[0])));
    return { s, ag: a, n: a.length, amt: a.reduce((t, x) => t + (x[4] || 0), 0), latest: a.map((x) => x[0]).filter(Boolean).sort().pop() || '', jobs: a.reduce((t, x) => t + (x[2] || 0), 0) }; };
  function edgeHtml(r) {
    const b = r._edge; if (!b) return '';
    const g0 = b.s[0];
    return `<div class="pay-sum"><b>${b.n} EDGE agreement${b.n > 1 ? 's' : ''}, ${money(b.amt)}</b> in estimated tax credits for ${b.jobs.toLocaleString()} new jobs.</div>` +
      b.ag.map((a) => `<div class="lobby-person"><div><b>${money(a[4])}</b> estimated credit · signed ${esc(fedDay(a[0]))}</div>` +
        `<div>To earn it: ${(a[2] || 0).toLocaleString()} new job${a[2] === 1 ? '' : 's'} and ${(a[3] || 0).toLocaleString()} retained${a[5] ? ` · underserved area: ${esc(a[5])}` : ''}</div>` +
        `<div class="muted">${esc(a[1])}${a[6] ? ` · <a href="${esc(a[6])}" target="_blank" rel="noopener">the agreement ↗</a>` : ''}</div></div>`).join('') +
      `<div class="nlrb-src">From DCEO's list of EDGE tax credit agreements${EDG && EDG.updated ? `, added to the map ${esc(EDG.updated)}` : ''}. The list gives towns, not addresses: these are the agreements with <i>${esc(g0.name)}</i>, joined ${g0.how === 'report' ? 'by the address in its Corporate Accountability report' : 'because that name is this place\'s and no other place\'s'}. The company's yearly job reports are under <i>State incentives and job promises</i> where DCEO publishes them.</div>`;
  }
  /* ---- State incentive progress reports (data/dceoca.json, DCEO's Corporate Accountability site): a report per year for
     each company and site. Its job promise is met when the gain in full-time jobs since the company applied is at least the
     full-time jobs the agreement says will be created. */
  const dcaGain = (p) => (p.now && p.app ? (p.now[1] || 0) - (p.app[1] || 0) : null);
  const dcaStatus = (p) => { const want = p.create ? p.create[1] || 0 : 0, g = dcaGain(p); return !want ? 'na' : g == null ? 'na' : g >= want ? 'met' : 'short'; };
  const dcaSum = (s) => { const reps = s.flatMap((g) => (g.reports || []).map((p) => Object.assign({ g }, p))).sort((a, b) => b.y - a.y);
    const latest = []; const seen = new Set(); reps.forEach((p) => { if (!seen.has(p.g)) { seen.add(p.g); latest.push(p); } });
    const st = latest.map(dcaStatus);
    return { s, reps, latest, n: reps.length, status: st.includes('short') ? 'short' : st.includes('met') ? 'met' : 'na', amt: latest.reduce((t, p) => t + (p.ag || []).reduce((u, a) => u + (a[1] || 0), 0), 0),
      dates: reps.map((p) => p.signed || (p.y ? p.y + '-12-31' : '')).filter(Boolean) }; };
  function dcaHtml(r) {
    const b = r._dca; if (!b) return '';
    const n = (v) => (v == null ? '?' : Math.round(v).toLocaleString());
    const one = (p) => { const st = dcaStatus(p), g = dcaGain(p);
      return `<div class="lobby-person${st === 'short' ? ' dlq' : ''}"><div><b>${esc(p.y)} report</b>${p.asOf ? ` (as of ${esc(fedDay(p.asOf))})` : ''}: ${n(p.now && p.now[1])} full-time employees, ${g == null ? '' : `${g >= 0 ? '+' : ''}${n(g)} since applying (${n(p.app && p.app[1])})`}</div>` +
        (p.create || p.retain ? `<div>Agreement: ${n(p.create && p.create[1])} full-time jobs to be created, ${n(p.retain && p.retain[1])} retained · <b>${st === 'met' ? 'promise met' : st === 'short' ? 'short of the promise' : 'no jobs to create'}</b>${p.hire && p.hire[0] ? `; ${n(p.hire[0])} more hires planned` : ''}</div>` : '') +
        (p.cls && p.cls.length ? `<div class="muted">${p.cls.map((c) => `${esc(c[0])}: ${n(c[3])} full-time at ${money(c[1])} average${c[4] ? ` (${c[4] > 0 ? '+' : ''}${n(c[4])})` : ''}`).join(' · ')}</div>` : '') +
        (p.other && !/^no$/i.test(p.other) ? `<div><b>Reduced employment at another Illinois site: ${esc(p.other)}</b></div>` : '') +
        (p.note ? `<div class="muted">Company's explanation: “${esc(p.note)}”</div>` : '') +
        `<div class="muted">${(p.ag || []).map((a) => `${esc(a[0])} ${money(a[1])} (agreement ${esc(a[2])})`).join('; ')}${p.award ? ` · awarded ${esc(p.award)}` : ''}${p.url ? ` · <a href="${esc(p.url)}" target="_blank" rel="noopener">the report ↗</a>` : ''}</div></div>`; };
    const lat = b.latest, older = b.reps.filter((p) => !lat.includes(p));
    return `<div class="pay-sum"><b>${money(b.amt)} in State assistance</b> under ${lat.length} agreement${lat.length > 1 ? 's' : ''}${b.status === 'short' ? '; <b>short of its job promise</b> in the latest report' : b.status === 'met' ? '; job promise met in the latest report' : ''}.</div>` +
      lat.map(one).join('') + (older.length ? `<details class="cc-more"><summary>Earlier reports (${older.length})</summary>${older.map(one).join('')}</details>` : '') +
      `<div class="nlrb-src">From the progress reports companies file with the Illinois Department of Commerce and Economic Opportunity under the Corporate Accountability for Tax Expenditures Act${DCA && DCA.updated ? `, added to the map ${esc(DCA.updated)}` : ''}${DCA && DCA.years ? ` (report years ${esc(DCA.years[0])} to ${esc(DCA.years[1])})` : ''}. The figures are the company's own. A promise is counted as met when the gain in full-time jobs since applying is at least the full-time jobs the agreement says will be created.</div>`;
  }
  /* ---- Nursing home violations (data/idphnh.json, the Illinois Department of Public Health's quarterly reports). A case:
     [docket, survey date, quarter, [[type (AA, A, B, C, W for an administrative warning), fine, text]], total fine, notice URL, final order] */
  const NH_RANK = { AA: 5, A: 4, B: 3, C: 2, W: 1 };
  const NH_WORD = { AA: 'Type AA (a violation that caused a resident\'s death)', A: 'Type A (substantial probability of death or serious harm)', B: 'Type B', C: 'Type C', W: 'Administrative warning' };
  const nhSum = (s) => { const c = s.flatMap((g) => (g.cases || []).map((x) => [...x, g])).sort((a, b) => String(b[1]).localeCompare(String(a[1])));
    const types = c.flatMap((x) => (x[3] || []).map((v) => v[0])); const worst = types.sort((a, b) => (NH_RANK[b] || 0) - (NH_RANK[a] || 0))[0] || '';
    return { s, cases: c, n: c.length, worst, fines: c.reduce((t, x) => t + (x[4] || 0), 0), latest: c.map((x) => x[1]).filter(Boolean).sort().pop() || '',
      serious: c.some((x) => (x[3] || []).some((v) => v[0] === 'AA' || v[0] === 'A')), kinds: [...new Set(types)] }; };
  function nhHtml(r) {
    const b = r._nh; if (!b) return '';
    const g0 = b.s[0];
    const row = (x) => `<div class="lobby-person${(x[3] || []).some((v) => v[0] === 'AA' || v[0] === 'A') ? ' dlq' : ''}"><div><b>${x[1] ? 'Surveyed ' + esc(fedDay(x[1])) : esc(x[2])}</b>${x[4] ? ` · ${money(x[4])} in fines` : ''} <span class="muted">· ${esc(x[2])} report · ${esc(x[0])}</span></div>` +
      (x[3] || []).map((v) => `<div><b>${esc(NH_WORD[v[0]] || v[0])}</b>${v[1] ? `, ${money(v[1])}` : ', no fine'}: <span class="muted">${esc(String(v[2]).replace(/^Type \w+ violation( of an occurrence)? for violating /i, '').replace(/\s*A fine of \$[\d,.]+\.?$/i, ''))}</span></div>`).join('') +
      (x[6] ? `<div class="muted">${esc(x[6])}</div>` : '') + (x[5] ? `<div class="muted"><a href="${esc(x[5])}" target="_blank" rel="noopener">The Department's notice ↗</a></div>` : '') + '</div>';
    return `<div class="pay-sum"><b>${b.n} action${b.n > 1 ? 's' : ''}, ${money(b.fines)} in fines</b>${b.worst ? `; most serious: ${esc(NH_WORD[b.worst] || b.worst)}` : ''}.</div>` +
      `<div class="muted">${esc(g0.name)}${g0.address ? ', ' + esc(g0.address) : ''}${g0.licensee ? ` · licensee: ${esc(g0.licensee)}${g0.licAddr ? ' (' + esc(g0.licAddr) + ')' : ''}` : ''}${g0.how === 'addr' ? ' · <i>joined because the facility is at this address</i>' : ''}</div>` +
      b.cases.slice(0, 6).map(row).join('') + (b.cases.length > 6 ? `<details class="cc-more"><summary>Show ${b.cases.length - 6} more</summary>${b.cases.slice(6).map(row).join('')}</details>` : '') +
      `<div class="nlrb-src">From the Illinois Department of Public Health's quarterly reports of nursing homes cited under the Nursing Home Care Act${NHV && NHV.updated ? `, added to the map ${esc(NHV.updated)}` : ''}${NHV && NHV.quarters ? ` (reports ${esc(NHV.quarters[0])} to ${esc(NHV.quarters[1])})` : ''}. A violation's type is the Department's: AA and A are the most serious. <a href="https://dph.illinois.gov/topics-services/health-care-regulation/nursing-homes/violator-quarterly-reports.html" target="_blank" rel="noopener">The reports ↗</a></div>`;
  }
  /* ---- Workers' compensation cases found on the Commission's Case Docket (admin/api.php?action=wc_cases): looked up by
     hand from the popup (the docket asks for a CAPTCHA and forbids scripted queries) and entered by the team. A case:
     {uid, place, case, employer, accident, filed, status, body, county, hearing, note, at}. */
  const WC_DOCKET = 'https://iwcc.dynamics365portals.us/newcasedocketsearch/';
  const wcfIds = (r) => new Set([overrideKey(r), idOf(r), ...splitList(r.all_site_ids)]);
  let WCF_ROWS = [];
  function applyWcFound(rows) {
    WCF_ROWS = rows;
    const cs = (WCF && WCF.cases) || []; if (!cs.length) return rows;
    const by = new Map(); cs.forEach((c) => { if (!by.has(c.place)) by.set(c.place, []); by.get(c.place).push(c); });
    rows.forEach((r) => { const f = [...wcfIds(r)].flatMap((k) => by.get(k) || []); if (f.length) r._wcf = f; });
    return rows;
  }
  const wcfDay = (iso) => { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || ''); return m ? `${+m[2]}/${+m[3]}/${m[1]}` : ''; };
  const wcfRow = (c) => `<div class="lobby-person" data-wcf-row="${esc(c.uid)}"><div><b>Case ${esc(String(c.case).replace(/^(\d\d)(WC|OD)(\d+)$/, '$1 $2 $3'))}</b>${c.status ? ' · ' + esc(c.status) : ''}${c.accident ? ' · accident ' + esc(wcfDay(c.accident)) : ''}</div>` +
    `<div>${[c.employer ? 'employer on the docket: ' + esc(c.employer) : '', c.body ? 'injury: ' + esc(c.body) : '', c.county ? esc(c.county) + ' County' : '', c.hearing ? 'heard in ' + esc(c.hearing) : '', c.filed ? 'filed ' + esc(wcfDay(c.filed)) : ''].filter(Boolean).join(' · ')}</div>` +
    (c.note ? `<div class="muted">${esc(c.note)}</div>` : '') +
    `<div class="muted">Entered from the Commission's Case Docket${c.at ? ' ' + esc(wcfDay(String(c.at).slice(0, 10))) : ''}${EDITOR && c.by ? ' by ' + esc(c.by) : ''}${EDITOR ? ` · <button type="button" class="popup-linkbtn" data-wcf-remove="${esc(c.uid)}">Take off</button>` : ''}</div></div>`;
  // a small Copy button beside a name, for pasting into a search on another site
  const copyBtn = (t) => `<button type="button" class="copy-name" data-copy="${esc(t)}" aria-label="Copy ${esc(t)}">Copy</button>`;
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('.copy-name'); if (!b) return;
    e.preventDefault(); e.stopPropagation();
    const t = b.dataset.copy; let ok = false;
    try { await navigator.clipboard.writeText(t); ok = true; } catch (_) {
      const ta = document.createElement('textarea'); ta.value = t; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
      document.body.appendChild(ta); ta.select(); try { ok = document.execCommand('copy'); } catch (__) {} ta.remove();
    }
    b.textContent = ok ? 'Copied' : 'Copy failed'; b.classList.toggle('copied', ok);
    setTimeout(() => { b.textContent = 'Copy'; b.classList.remove('copied'); }, 1600);
  });
  // Illinois Secretary of State business entity search: a button posts the business-name search with the name filled in
  //  (the visitor's own click; nothing is fetched or stored here)
  const SOS_SEARCH = 'https://apps.ilsos.gov/businessentitysearch/businessentitysearch';
  const sosForm = (name, label) => `<form class="sos-form" method="post" action="${SOS_SEARCH}" target="_blank" rel="noopener">` +
    `<input type="hidden" name="command" value="entitySearch"><input type="hidden" name="method" value="search">` +
    `<input type="hidden" name="searchMethod" value="s"><input type="hidden" name="searchValue" value="${esc(name)}">` +
    `<button type="submit" class="mb-btn sos-btn">${label} ↗</button></form>`;
  function sosHtml(r) {
    const legal = r['LEGAL NAME'] && normName(r['LEGAL NAME']) !== normName(nameOf(r)) ? titleCaseName(r['LEGAL NAME']) : '';
    return `<details class="popup-section popup-sos"><summary class="popup-section-title">Illinois Secretary of State business record (State)</summary><div class="popup-section-body">` +
      `<p class="small">Look up this business's registration with the Illinois Secretary of State: whether it is a registered corporation or LLC, its status (active, dissolved, revoked), its file number, its registered agent and its officers or managers. Sole proprietors and most partnerships are not listed there.</p>` +
      `<div class="sos-btns">${sosForm(nameOf(r), `Search for ${esc(nameOf(r))}`)}${legal ? sosForm(legal, `Search for ${esc(legal)}`) : ''}</div>` +
      `<p class="small muted">The button opens the Secretary of State's Business Entity Search with a Business Name search for the name already filled in. If its page opens empty, choose <b>Business Name</b>, paste the name ${copyBtn(nameOf(r))}${legal ? ` or ${copyBtn(legal).replace('>Copy<', '>Copy legal name<')}` : ''} into the search box, and search. If nothing comes up, try a shorter form of the name.</p></div></details>`;
  }
  // Workers' compensation insurance: a link to the coverage verification search (looked up by hand; nothing is fetched or stored)
  const WC_COVERAGE = 'https://www.ewccv.com/cvs/';
  function wcCovHtml(r) {
    const legal = r['LEGAL NAME'] && normName(r['LEGAL NAME']) !== normName(nameOf(r)) ? titleCaseName(r['LEGAL NAME']) : '';
    return `<details class="popup-section popup-wccov"><summary class="popup-section-title">Workers' compensation insurance coverage</summary><div class="popup-section-body">` +
      `<p class="small">Check whether this employer has workers' compensation insurance:</p><ol class="small wc-steps">` +
      `<li>Copy the employer's name: <b>${esc(nameOf(r))}</b> ${copyBtn(nameOf(r))}${legal ? ` or its legal name, <b>${esc(legal)}</b> ${copyBtn(legal)}` : ''}</li>` +
      `<li>Open the <a href="${WC_COVERAGE}" target="_blank" rel="noopener">Workers Compensation Coverage Verification</a> search ↗.</li>` +
      `<li>Agree to the search terms.</li>` +
      `<li>Choose Illinois as the state, paste the name into <b>Employer Name</b>, and search.</li>` +
      `<li>Check that this workplace's address, <b>${esc(addrOf(r))}, ${esc(titleCaseName(r.CITY) || 'Chicago')}, ${esc(clean(r.STATE) || 'IL')} ${esc(clean(r['ZIP CODE']))}</b>, is one of the covered sites listed. Click that address, and the site shows the name of the workers' compensation insurance company and the policy number.</li></ol>` +
      `<p class="small muted">Illinois law requires most employers to carry this insurance for their workers.</p></div></details>`;
  }
  function wcLookHtml(r) {
    const f = r._wcf || [];
    const legal = r['LEGAL NAME'] && normName(r['LEGAL NAME']) !== normName(nameOf(r)) ? titleCaseName(r['LEGAL NAME']) : '';
    const form = EDITOR ? `<details class="wcf-add"><summary>Add a case you found on the docket</summary><form class="wcf-form" data-wcf-form data-wcf-id="${esc(overrideKey(r))}" data-wcf-name="${esc(nameOf(r))}">` +
      `<p class="muted small">Add only a case you have checked is this place's: the docket's employer is this business and, where the docket shows them, the accident's county and the hearing location fit this address. Don't enter the worker's name.</p>` +
      `<label>Case number <input name="case" required placeholder="23 WC 012345" size="14"></label> <label>Employer on the docket <input name="employer" required size="26"></label>` +
      `<label>Accident date <input name="accident" type="date"></label> <label>Date filed <input name="filed" type="date"></label> <label>Status <input name="status" size="16" placeholder="Open, settled, award…"></label>` +
      `<label>Body part <input name="body" size="14"></label> <label>County <input name="county" size="10" value="Cook"></label> <label>Hearing location <input name="hearing" size="12" placeholder="Chicago"></label>` +
      `<label class="wcf-note">Note <input name="note" size="40" placeholder="Anything that ties it to this place (optional)"></label>` +
      `<button type="submit" class="ctc-3d-btn">Add to this place</button> <span class="wcf-msg" role="status" aria-live="polite"></span></form></details>` : '';
    return `<details class="popup-section popup-wcf"${f.length ? ' open' : ''}><summary class="popup-section-title">Workers' compensation cases on the Commission's docket${f.length ? ` (${f.length})` : ''}</summary><div class="popup-section-body">` +
      `<div class="wcf-list">${f.map(wcfRow).join('')}</div>` +
      `<p class="small">Look up this employer's open and closed cases yourself on the Illinois Workers' Compensation Commission's Case Docket:</p><ol class="small wc-steps">` +
      `<li>Copy the employer's name: <b>${esc(nameOf(r))}</b> ${copyBtn(nameOf(r))}${legal ? ` or its legal name, <b>${esc(legal)}</b> ${copyBtn(legal)}` : ''}</li>` +
      `<li>Open the <a href="${WC_DOCKET}" target="_blank" rel="noopener">Case Docket</a> ↗.</li>` +
      `<li>Prove you're not a bot: type the code shown in the picture (there is an audio option too).</li>` +
      `<li>Paste the name into the <b>Respondent</b> field and search. If nothing comes up, try the other name or a shorter form of it.</li></ol>` +
      `${EDITOR ? '' : '<p class="small muted">The map team adds cases it has checked are this place\'s.</p>'}` + form + '</div></details>';
  }
  document.addEventListener('submit', async (e) => {
    const fm = e.target.closest('[data-wcf-form]'); if (!fm || !EDITOR) return;
    e.preventDefault();
    const msg = fm.querySelector('.wcf-msg'), btn = fm.querySelector('button[type=submit]'); btn.disabled = true; msg.textContent = 'Saving…'; msg.className = 'wcf-msg';
    const c = Object.fromEntries(new FormData(fm).entries());
    try {
      const res = await fetch('admin/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'wc_case_add', id: fm.dataset.wcfId, name: fm.dataset.wcfName, c, csrf: EDITOR.csrf }) });
      const out = await res.json().catch(() => ({ error: 'The server sent an unexpected reply.' }));
      if (!res.ok || !out.ok) throw new Error(out.error || 'Could not save.');
      WCF = WCF || { cases: [] }; WCF.cases.push(out.case);
      fm.closest('.popup-section-body').querySelector('.wcf-list').insertAdjacentHTML('beforeend', wcfRow(out.case));
      WCF_ROWS.forEach((r) => { if (wcfIds(r).has(out.case.place)) r._wcf = [...(r._wcf || []), out.case]; });
      fm.reset(); msg.textContent = 'Added. It shows on the public map from now on.';
      document.dispatchEvent(new Event('gl:popup-resized'));
    } catch (err) { msg.textContent = err.message === 'Failed to fetch' ? 'Could not reach the server. Try again.' : err.message; msg.className = 'wcf-msg ce-err'; }
    btn.disabled = false;
  });
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-wcf-remove]'); if (!b || !EDITOR) return;
    e.preventDefault(); b.disabled = true;
    try {
      const res = await fetch('admin/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'wc_case_remove', uid: b.dataset.wcfRemove, csrf: EDITOR.csrf }) });
      const out = await res.json().catch(() => ({}));
      if (!res.ok || !out.ok) throw new Error(out.error || 'Could not take it off.');
      const uid = b.dataset.wcfRemove;
      if (WCF) WCF.cases = WCF.cases.filter((c) => c.uid !== uid);
      WCF_ROWS.forEach((r) => { if (r._wcf) { r._wcf = r._wcf.filter((c) => c.uid !== uid); if (!r._wcf.length) delete r._wcf; } });
      const row = b.closest('[data-wcf-row]'); if (row) row.remove();
    } catch (err) { b.disabled = false; b.textContent = err.message; }
  });
  /* ---- IRS tax-exempt organizations (data/irs.json). An organization: [name, street, subsection, classification, ruling
     (YYYYMM), foundation, NTEE, assets, income, revenue, tax period, deductibility, affiliation, group, worker kind, parcel
     kind]. Joined to the place of its name at its address; a worker-related organization with no place there is one of its own. */
  const IRS_W = { union: 'Labor union', benefit: 'Employee benefit fund (health, welfare, pension, training)', workforce: 'Workforce or employment program', rights: 'Worker center, civil or immigrant rights, legal aid', bizassoc: 'Business league, trade association or chamber of commerce' };
  const IRS_PK = { rel: 'Religious (IRS record)', edu: 'Educational (IRS record)', char: 'Charitable (IRS record)', np: 'Other tax-exempt organization (IRS record)' };
  const IRS_SUB = { '02': 'title-holding corporation (501(c)(2))', '03': 'charity (501(c)(3))', '04': 'social welfare organization (501(c)(4))', '05': 'labor, agricultural or horticultural organization (501(c)(5))', '06': 'business league (501(c)(6))',
    '07': 'social club (501(c)(7))', '08': 'fraternal beneficiary society (501(c)(8))', '09': 'voluntary employees\' beneficiary association (501(c)(9))', '10': 'fraternal society (501(c)(10))', '12': 'mutual benefit company (501(c)(12))', '13': 'cemetery company (501(c)(13))',
    '14': 'credit union (501(c)(14))', '17': 'supplemental unemployment benefit trust (501(c)(17))', '18': 'employee-funded pension trust (501(c)(18))', '19': 'veterans\' organization (501(c)(19))', '25': 'title-holding corporation (501(c)(25))', '92': 'charitable trust (4947(a)(1))' };
  const IRS_FOUND = { '02': 'private operating foundation', '03': 'private operating foundation', '04': 'private non-operating foundation', '10': 'church', '11': 'school', '12': 'hospital or medical research', '13': 'supports a public college or university', '14': 'governmental unit', '15': 'publicly supported', '16': 'publicly supported (gross receipts)', '17': 'supporting organization', '21': 'supporting organization', '22': 'supporting organization', '23': 'supporting organization', '24': 'supporting organization' };
  const NTEE = { A: 'Arts and culture', B: 'Education', C: 'Environment', D: 'Animals', E: 'Health care', F: 'Mental health', G: 'Diseases', H: 'Medical research', I: 'Crime and legal', J: 'Employment', K: 'Food and agriculture', L: 'Housing', M: 'Public safety', N: 'Recreation and sports', O: 'Youth development', P: 'Human services', Q: 'International', R: 'Civil rights and advocacy', S: 'Community improvement', T: 'Philanthropy', U: 'Science', V: 'Social science', W: 'Public and societal benefit', X: 'Religion', Y: 'Mutual and membership benefit', Z: 'Unknown' };
  const NTEE_J = { J20: 'employment preparation and procurement', J21: 'vocational counseling', J22: 'job training', J30: 'vocational rehabilitation', J32: 'Goodwill Industries', J33: 'sheltered employment', J40: 'labor unions' };
  const nteeOf = (c) => { c = String(c || ''); return (NTEE[c[0]] || '') + (NTEE_J[c.slice(0, 3)] ? ': ' + NTEE_J[c.slice(0, 3)] : '') + (c ? ` (${c})` : ''); };
  const irsSub = (o) => IRS_SUB[o[2]] || (o[2] ? `501(c)(${+o[2]})` : '');
  const irsEin = (e) => String(e).replace(/^(\d{2})(\d{7})$/, '$1-$2');
  const irsSum = (eins) => { const os = eins.map((e) => [e, (IRS && IRS.orgs && IRS.orgs[e]) || null]).filter((x) => x[1]);
    return { eins: os.map((x) => x[0]), orgs: os, n: os.length, w: [...new Set(os.map((x) => x[1][14]).filter(Boolean))], kinds: [...new Set(os.map((x) => x[1][14] || (x[1][2] === '03' ? 'c3' : 'other')))] }; };
  function applyIrs(rows) {
    if (!IRS || !Array.isArray(IRS.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    IRS.sites.forEach((g) => {
      const ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
      if (ts.size) { ts.forEach((t) => { t._irs = irsSum([...new Set([...(t._irs ? t._irs.eins : []), ...g.eins])]); }); return; }
      if (g.lat == null || !g.name) return;
      const k = g.key.split('-'), n = g.naics || {};
      const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1], 'DOING BUSINESS AS NAME': titleCase(g.name), ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
        'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood || '', LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'From the IRS record (the kind of exempt organization)' : '', _source: 'irs', _naicsVersion: '2022' };
      rec._irs = irsSum(g.eins); rows.push(rec); byId.set(g.key, rec);
    });
    return rows;
  }
  const irsMoney = (v) => (v ? money(v) : '');
  function irsHtml(r) {
    const b = r._irs; if (!b) return '';
    return b.orgs.map(([ein, o]) => `<div class="lobby-person${o[14] ? ' irs-w' : ''}"><div><b>${esc(titleCase(o[0]))}</b>${o[14] ? ` <span class="tx-kind">${esc(IRS_W[o[14]])}</span>` : ''}</div>` +
      `<div>${esc(irsSub(o))}${o[5] && IRS_FOUND[o[5]] ? ' · ' + esc(IRS_FOUND[o[5]]) : ''}${o[6] ? ' · ' + esc(nteeOf(o[6])) : ''}${/^\d{6}$/.test(o[4]) ? ` · exempt since ${esc(+o[4].slice(4) + '/' + o[4].slice(0, 4))}` : ''}</div>` +
      `<div>${[o[9] ? 'revenue ' + irsMoney(o[9]) : '', o[8] ? 'income ' + irsMoney(o[8]) : '', o[7] ? 'assets ' + irsMoney(o[7]) : ''].filter(Boolean).join(' · ')}${/^\d{6}$/.test(o[10]) && (o[7] || o[8] || o[9]) ? ` <span class="muted">(return for the year ending ${esc(+o[10].slice(4) + '/' + o[10].slice(0, 4))})</span>` : ''}</div>` +
      `<div class="muted">EIN ${esc(irsEin(ein))} · ${esc(titleCase(o[1]))} · <a href="https://projects.propublica.org/nonprofits/organizations/${esc(ein)}" target="_blank" rel="noopener">its tax returns (Form 990) ↗</a></div></div>`).join('') +
      `<div class="nlrb-src">From the IRS's Exempt Organizations Business Master File for Illinois${IRS.updated ? `, added to the map ${esc(IRS.updated)}` : ''}. An organization is shown here because its name is this place's at its address${r._source === 'irs' ? ', or, for a labor, employee-benefit, workforce, rights or business organization, because the IRS lists it at this address' : ''}. Revenue, income and assets are from its latest return the IRS has processed. The returns (Form 990) show officers' pay, employees and grants.</div>`;
  }
  /* ---- Illinois Workers' Compensation Commission decisions (data/iwcc.json). A case: [decision number (or "case@date" when
     the index cut it off), case number, date, proceeding type, kind ("ic": an Insurance Compliance penalty case), URL of the
     month's decisions PDF]. Only the employer's side of each case is kept. */
  const iwcSum = (s) => { const c = s.flatMap((g) => g.cases || []).sort((a, b) => String(b[2]).localeCompare(String(a[2])));
    return { s, cases: c, n: c.length, ic: c.filter((x) => x[4] === 'ic').length, latest: c.map((x) => x[2]).filter(Boolean).sort().pop() || '' }; };
  function iwcHtml(r) {
    const b = r._iwcc; if (!b) return '';
    return (b.ic ? `<div class="pay-sum"><b>${b.ic} Insurance Compliance case${b.ic > 1 ? 's' : ''}</b>: the State's case against an employer for not carrying workers' compensation insurance.</div>` : '') +
      b.cases.map((c) => { const num = /IWCC/.test(c[0]) ? c[0].replace(/^(\d\d)IWCC0*(\d+)$/, '$1 IWCC $2') : '';
        const direct = /#page=\d+/.test(c[5] || '');
        return `<div class="lobby-person${c[4] === 'ic' ? ' dlq' : ''}"><div><b>${c[4] === 'ic' ? 'Insurance Compliance penalty case' : 'Worker\'s claim decided by the Commission'}</b> · ${esc(fedDay(c[2]))}${c[6] ? ` · heard in ${esc(titleCase(c[6]))}` : ''}</div>` +
        (c[7] ? `<div class="wc-warn" role="note">&#9888; Matched by the employer's name only. This decision's file is a scan, so where the case was heard (and so where the injury happened) can't be checked; it may be from another of the employer's worksites.</div>` : '') +
        `<div class="muted">${c[3] ? esc(c[3]) + ' · ' : ''}${num ? esc(num) + ' · ' : ''}case ${esc(c[1])}${c[5] ? ` · <a href="${esc(c[5])}" target="_blank" rel="noopener">${direct ? 'the decision ↗' : 'all of that month\'s decisions, in one file ↗'}</a>${num && !direct ? ` (this one is ${esc(num)}${c[7] ? '; the file is a scan, so page through it to that number' : '; search the file for ' + esc(c[0])})` : ''}` : ''}</div></div>`; }).join('') +
      `<div class="nlrb-src">From the Illinois Workers' Compensation Commission's monthly indexes of its decisions${IWC && IWC.updated ? `, added to the map ${esc(IWC.updated)}` : ''}${IWC && IWC.from ? ` (decisions from ${esc(fedDay(IWC.from))} on)` : ''}. The Commission's index names the employer but not the worksite, so a decision is shown here only when the employer's name is this place's and no other place's, and the employer is not a public body or a company licensed at more than one Chicago address. From 2022 on, only cases heard in Chicago (the Commission's hearings for injuries in Cook County) are shown; decisions from 2018 to 2021 can't be checked that way and carry a warning; earlier ones are not shown. These are disputed claims that reached the Commission on appeal; a decision may have gone either way, so read it before drawing a conclusion. Workers' names are not shown.</div>`;
  }
  /* ---- Illinois Human Rights Commission decisions (data/ihrc.json). A case: [ALS number, title, date, kind, outcome, area,
     URL]. The public file holds only the decisions that found discrimination or harassment. */
  const IHRC_RANK = { found: 6, remanded: 5, settled: 4, dismissed: 3, upheld: 3, unclear: 2, unread: 1 };
  const IHRC_WORD = { found: 'Found discrimination or harassment', dismissed: 'Dismissed', upheld: 'IDHR\'s dismissal of the charge upheld', remanded: 'Sent back to IDHR', settled: 'Settled or withdrawn', unclear: 'Outcome not clear from the decision\'s text', unread: 'Not read' };
  const IHRC_KIND = { rod: 'recommended order and decision', nne: 'notice of no exceptions (the judge\'s decision became final)', order: 'Commission order', decision: 'decision' };
  const ihrcSum = (s) => { const c = s.flatMap((g) => g.cases || []).sort((a, b) => String(b[2]).localeCompare(String(a[2])));
    const worst = c.map((x) => x[4]).sort((a, b) => (IHRC_RANK[b] || 0) - (IHRC_RANK[a] || 0))[0] || '';
    return { s, cases: c, n: c.length, found: c.filter((x) => x[4] === 'found').length, worst, latest: c.map((x) => x[2]).filter(Boolean).sort().pop() || '' }; };
  function ihrcHtml(r) {
    const b = r._ihrc; if (!b) return '';
    return (b.found ? `<div class="pay-sum"><b>${b.found} decision${b.found > 1 ? 's' : ''} finding discrimination or harassment</b>${b.n > b.found ? ` (of ${b.n} decisions)` : ''}.</div>` : '') +
      b.cases.map((c) => `<div class="lobby-person${c[4] === 'found' ? ' dlq' : ''}"><div><b>${esc(IHRC_WORD[c[4]] || c[4])}</b> · ${esc(fedDay(c[2]))}${c[5] ? ` · ${esc(c[5])}` : ''}</div><div>${esc(c[1])}</div>` +
        `<div class="muted">ALS ${esc(c[0])} · ${esc(IHRC_KIND[c[3]] || c[3])}${c[6] ? ` · <a href="${esc(c[6])}" target="_blank" rel="noopener">the decision ↗</a>` : ''}</div></div>`).join('') +
      `<div class="nlrb-src">From the Illinois Human Rights Commission's published decisions under the Illinois Human Rights Act${IHR && IHR.updated ? `, added to the map ${esc(IHR.updated)}` : ''}. A decision is shown here because the respondent's name is this place's name and no other place's. The outcome is read from the decision's own wording; read the decision before relying on it.${EDITOR ? ' The public map shows only decisions that found discrimination or harassment.' : ''}</div>`;
  }
  /* ---- Illinois Department of Labor lists (data/dtla.json, idoldebar.json, idolpea.json): registered day and temporary
     labor agencies (and temporary help services not found on that list), public works debarred contractors, private
     employment agencies with revoked or suspended licenses */
  const idolSum = (s) => ({ s, n: s.length, reg: s.some((g) => g.kind === 'reg'), nf: s.length > 0 && s.every((g) => g.kind === 'nf') });
  const idolCount = (r) => (r._dtla ? 1 : 0) + (r._debar ? r._debar.n : 0) + (r._pea ? r._pea.n : 0);
  function idolHtml(r) {
    const out = [];
    (r._debar ? r._debar.s : []).forEach((g) => out.push(`<div class="lobby-person dlq"><div><b>Debarred from public works contracts</b>${g.date ? ` effective ${esc(fedDay(g.date))}` : ''}</div><div>${esc(g.text || g.name)}</div>` +
      `<div class="muted">Listed as <i>${esc(g.name)}</i> on the Department's notice of contractors who disregarded their obligations to workers under the Prevailing Wage Act on two separate occasions${IDB && IDB.updated ? ` (read ${esc(IDB.updated)})` : ''}. <a href="https://labor.illinois.gov/laws-rules/conmed/debarred-contractors.html" target="_blank" rel="noopener">The notice ↗</a></div></div>`));
    (r._pea ? r._pea.s : []).forEach((g) => out.push(`<div class="lobby-person dlq"><div><b>Private employment agency license revoked or suspended</b>${g.date ? ` ${esc(fedDay(g.date))}` : ''}</div><div>${esc(g.text || g.name)}</div>` +
      `<div class="muted">Listed as <i>${esc(g.name)}</i>${IPEA && IPEA.updated ? ` (read ${esc(IPEA.updated)})` : ''}. <a href="https://labor.illinois.gov/laws-rules/fls/private-employment-agencies-debarred.html" target="_blank" rel="noopener">The notice ↗</a></div></div>`));
    if (r._dtla) {
      const asOf = DTLA && DTLA.asOf ? ` as of ${esc(DTLA.asOf)}` : DTLA && DTLA.updated ? ` (added to the map ${esc(DTLA.updated)})` : '';
      const reg = r._dtla.s.filter((g) => g.kind === 'reg');
      if (reg.length) out.push(`<div class="lobby-person"><div><b>Registered day and temporary labor agency</b>${asOf}</div>` + reg.map((g) => `<div>${esc(g.name)}${g.branch ? ' (branch office)' : ''}${g.address ? ` · ${esc(g.address)}` : ''}</div>`).join('') +
        `<div class="muted">On the Department's list of agencies registered under the Day and Temporary Labor Services Act. <a href="https://labor.illinois.gov/laws-rules/fls/day-temporary-labor.html" target="_blank" rel="noopener">The list ↗</a></div></div>`);
      else out.push(`<div class="lobby-person"><div><b>Not found on the list of registered day and temporary labor agencies</b>${asOf}</div>` +
        `<div class="muted">This place is listed as a temporary help service (NAICS 561320), and its name is not the name of any agency on the Department's list. An agency placing day or temporary workers must register, but it may be registered under another name, or may not place day or temporary workers. <a href="https://labor.illinois.gov/laws-rules/fls/day-temporary-labor.html" target="_blank" rel="noopener">The list ↗</a></div></div>`);
    }
    return out.join('');
  }
  /* ---- State of Illinois grants (data/stgrants.json, the Catalog of State Financial Assistance) and contracts
     (data/stcontracts.json, the Comptroller), joined to places by name on the server.
     A grant: [award ID, program, CSFA number, agency, agency code, start, end, amount, fiscal years, inactive, CSFA id]
     A contract: [number, agency, agency code, fiscal year, amount, type, award code, class, from, to, spent, planned, details URL, transparency document URL] */
  const stgSum = (s) => { const a = s.flatMap((g) => g.aw || []); return { s, aw: a, n: a.length, amt: a.reduce((t, x) => t + (x[7] || 0), 0), latest: a.map((x) => x[5]).sort().pop() || '',
    active: a.filter((x) => !x[9]).length, agencies: [...new Set(a.map((x) => x[4]).filter(Boolean))], fys: [...new Set(a.flatMap((x) => x[8] || []))] }; };
  const stcSum = (s) => { const c = s.flatMap((g) => g.ct || []); return { s, ct: c, n: c.length, amt: c.reduce((t, x) => t + (x[4] || 0), 0), latest: c.map((x) => x[8]).filter(Boolean).sort().pop() || '',
    types: [...new Set(c.map((x) => x[5] || 'Not given'))] }; };
  /* a contract the Comptroller lists as a grant ("Awards & Grants") from an agency this place also has a State grant from, in
     the same fiscal year, is the same money: shown under State grants only */
  const stcDup = (r, c) => !!r._stg && /AWARDS\s*&\s*GRANTS/i.test(c[5] || '') && r._stg.aw.some((a) => a[4] && a[4] === String(c[2]) && (a[8] || []).includes(c[3]));
  const stcShown = (r) => (r._stc ? r._stc.ct.filter((c) => !stcDup(r, c)) : []);
  function stgHtml(r) {
    const b = r._stg; if (!b) return '';
    const row = (a) => `<div class="lobby-person"><div><b>${money(a[7])}</b> from ${esc(a[3] || 'a State agency')}${a[9] ? ' <span class="muted">· ended</span>' : ''}</div>` +
      (a[1] ? `<div>${esc(a[1])}</div>` : '') +
      `<div class="muted">${a[5] ? `${esc(fedDay(a[5]))}${a[6] ? ' to ' + esc(fedDay(a[6])) : ''} · ` : ''}award ${esc(a[0])}${a[2] ? ` · program ${esc(a[2])}` : ''}${a[10] ? ` · <a href="https://omb.illinois.gov/public/gata/csfa/Program.aspx?csfa=${encodeURIComponent(a[10])}" target="_blank" rel="noopener">the program ↗</a>` : ''}</div></div>`;
    const names = [...new Set(b.s.map((g) => g.name))];
    return `<div class="pay-sum"><b>${b.n.toLocaleString()} State grant${b.n > 1 ? 's' : ''}, ${money(b.amt)}</b>${b.active < b.n ? ` (${b.active.toLocaleString()} still active)` : ''}${STG && STG.fys ? `, State fiscal years ${esc(STG.fys[0])} to ${esc(STG.fys[1])}` : ''}.</div>` +
      b.aw.slice(0, 8).map(row).join('') + (b.aw.length > 8 ? `<details class="cc-more"><summary>Show ${(b.aw.length - 8).toLocaleString()} more</summary>${b.aw.slice(8).map(row).join('')}</details>` : '') +
      `<div class="nlrb-src">From the award lists in the State's Catalog of State Financial Assistance (GATA, Governor's Office of Management and Budget)${STG && STG.updated ? `, added to the map ${esc(STG.updated)}` : ''}. The catalog gives a grantee's name, not its address: these are the awards to ${names.map((n) => '<i>' + esc(n) + '</i>').join(', ')}, joined because that name is this place's name and no other place's.</div>`;
  }
  function stcHtml(r) {
    const b = r._stc; if (!b) return '';
    const shown = stcShown(r), dup = b.ct.length - shown.length;
    const row = (c) => `<div class="lobby-person"><div><b>${money(c[4])}</b> ${esc(c[5] ? c[5].toLowerCase().replace(/(^|[\s-])\S/g, (x) => x.toUpperCase()) : 'contract')} · ${esc(c[1] || 'a State agency')}</div>` +
      (c[7] || c[6] ? `<div>${esc([c[7] ? titleCase(c[7]) : '', c[6] ? titleCase(c[6]) : ''].filter(Boolean).join(' · '))}</div>` : '') +
      `<div class="muted">${c[8] ? `${esc(fedDay(c[8]))}${c[9] ? ' to ' + esc(fedDay(c[9])) : ''} · ` : ''}fiscal ${esc(c[3])} · contract ${esc(c[0])}${c[10] != null ? ` · ${money(c[10])} spent` : ''}${c[12] ? ` · <a href="${esc(c[12])}" target="_blank" rel="noopener">the Comptroller's record ↗</a>` : ''}${c[13] ? ` · <a href="${esc(c[13])}" target="_blank" rel="noopener">transparency document ↗</a>` : ''}</div></div>`;
    const amt = shown.reduce((t, c) => t + (c[4] || 0), 0), names = [...new Set(b.s.map((g) => g.name))];
    return (shown.length ? `<div class="pay-sum"><b>${shown.length.toLocaleString()} State contract${shown.length > 1 ? 's' : ''}, ${money(amt)}</b>${STC && STC.fys ? `, fiscal years ${esc(STC.fys[0])} to ${esc(STC.fys[1])}` : ''}.</div>` : '') +
      shown.slice(0, 8).map(row).join('') + (shown.length > 8 ? `<details class="cc-more"><summary>Show ${(shown.length - 8).toLocaleString()} more</summary>${shown.slice(8).map(row).join('')}</details>` : '') +
      (dup ? `<div class="muted">${dup.toLocaleString()} grant${dup > 1 ? 's' : ''} the Comptroller also lists ${dup > 1 ? 'are' : 'is'} shown under <i>State grants</i>, not counted again.</div>` : '') +
      `<div class="nlrb-src">From the contracts State agencies file with the Illinois Comptroller (State Contracts)${STC && STC.updated ? `, added to the map ${esc(STC.updated)}` : ''}. The Comptroller gives a vendor's name, cut to 30 characters, not its address: these are the contracts with ${names.map((n) => '<i>' + esc(n) + '</i>').join(', ')}, joined because that name is this place's name (or begins it) and no other place's.</div>`;
  }
  /* ---- EPA Toxics Release Inventory (data/tri.json): chemicals each facility reported releasing, by year. A chemical:
     [name, carcinogen, PFAS, PBT, in grams, fugitive air, stack air, water, on-site total, off-site total, total, production waste] */
  const triSum = (s) => { const ys = [...new Set(s.flatMap((g) => Object.keys(g.y || {})))].sort(); const latest = ys[ys.length - 1] || '';
    const lb = (c) => (c[4] ? 0 : c[10] || 0);
    const tot = (y) => s.reduce((a, g) => a + ((g.y || {})[y] || []).reduce((t, c) => t + lb(c), 0), 0);
    return { s, n: s.length, years: ys, latest, totLatest: latest ? tot(latest) : 0, totOf: tot, carc: s.some((g) => ((g.y || {})[latest] || []).some((c) => c[1] && (c[10] || 0) > 0)) }; };
  const lbs = (v) => `${Math.round(v).toLocaleString()} lb`;
  function triHtml(r) {
    const b = r._tri; if (!b) return '';
    return b.s.map((g) => { const ys = Object.keys(g.y || {}).sort().reverse(); const y0 = ys[0]; const cs = ((g.y || {})[y0] || []).slice().sort((a, c) => (c[10] || 0) - (a[10] || 0));
      const amt = (c, v) => (c[4] ? `${(+v).toLocaleString()} g` : lbs(v));
      return `<div class="lobby-person"><div><b>${esc(titleCaseName(g.name))}</b>${g.how === 'addr' ? ' <span class="muted">(a facility at this address)</span>' : ''}${g.parent ? ` <span class="muted">· parent: ${esc(titleCaseName(g.parent))}</span>` : ''}</div>` +
        `<div>Reporting year <b>${esc(y0)}</b> (January to December): <b>${lbs(cs.reduce((t, c) => t + (c[4] ? 0 : c[10] || 0), 0))}</b> released (on and off site) of ${cs.length} chemical${cs.length > 1 ? 's' : ''}${ys.length > 1 ? ` · reported for ${ys.length} years (${esc(ys[ys.length - 1])}–${esc(y0)})` : ''}</div>` +
        `<div class="tri-chems">${cs.slice(0, 8).map((c) => `<div>${esc(titleCaseName(c[0]))}${c[1] ? ' <span class="dlq">(carcinogen)</span>' : ''}${c[2] ? ' <span class="dlq">(PFAS)</span>' : ''}${c[3] ? ' <span class="muted">(persistent, bioaccumulative, toxic)</span>' : ''}: ${amt(c, c[10] || 0)}${(c[5] || c[6]) ? ` <span class="muted">· air ${amt(c, (c[5] || 0) + (c[6] || 0))}</span>` : ''}${c[7] ? ` <span class="muted">· water ${amt(c, c[7])}</span>` : ''}${c[9] ? ` <span class="muted">· sent off site ${amt(c, c[9])}</span>` : ''}</div>`).join('')}${cs.length > 8 ? `<div class="muted">and ${cs.length - 8} more</div>` : ''}</div>` +
        (ys.length > 1 ? `<div class="muted">Released by year: ${ys.map((y) => `${esc(y)} ${lbs(((g.y || {})[y] || []).reduce((t, c) => t + (c[4] ? 0 : c[10] || 0), 0))}`).join(' · ')}</div>` : '') +
        `<div class="muted">TRI facility ${esc(g.trifd)}${g.sector ? ` · ${esc(g.sector)}` : ''}</div></div>`; }).join('') +
      `<div class="nlrb-src">From EPA's Toxics Release Inventory (the facilities' own yearly reports)${TRI && TRI.updated ? `, added to the map ${esc(TRI.updated)}` : ''}; years on the map: ${esc(((TRI && TRI.years) || []).join(', '))}. Amounts are in pounds, except dioxins, which are in grams. A facility is joined to the place whose name is like its own, or, where none is, to every place at its address.</div>`;
  }  // OSHA severe injury reports (uploaded from osha.gov/severe-injury-reports)
  const sirSum = (s) => { const ss = s.slice().sort((a, b) => String(b.date || '').localeCompare(String(a.date || '')));
    return { s: ss, n: ss.length, latest: ss.length ? ss[0].date || '' : '', amp: ss.some((g) => g.amp), eye: ss.some((g) => g.eye), hosp: ss.some((g) => g.hosp) }; };
  const sirKinds = (g) => [g.hosp ? (g.hosp > 1 ? `${g.hosp} workers hospitalized` : 'Hospitalized') : '', g.amp ? 'Amputation' : '', g.eye ? 'Loss of an eye' : ''].filter(Boolean);
  function sirHtml(r) {
    const b = r._sir; if (!b) return '';
    return b.s.map((g) => `<div class="lobby-person"><div><b><span class="rec-date">${esc(fedDay(g.date))}</span></b> · <b${g.amp || g.eye ? ' class="dlq"' : ''}>${esc(sirKinds(g).join(', ') || 'Severe injury')}</b>${g.how === 'addr' ? ' <span class="muted">(an employer at this address)</span>' : ''}</div>` +
      (g.employer ? `<div>${esc(titleCaseName(g.employer))}</div>` : '') +
      (g.text ? `<div class="sir-text">${esc(g.text)}</div>` : '') +
      `<div class="muted">${[g.nature, g.body ? `to the ${g.body.toLowerCase()}` : '', g.event, g.src ? `source: ${g.src.toLowerCase()}${g.src2 ? `, ${g.src2.toLowerCase()}` : ''}` : ''].filter(Boolean).map(esc).join(' · ')}</div>` +
      `<div class="muted">OSHA report ${esc(g.id)}${g.naics ? ` · NAICS ${esc(g.naics)}` : ''}${g.insp ? ` · <a href="https://www.osha.gov/ords/imis/establishment.inspection_detail?id=${encodeURIComponent(g.insp)}" target="_blank" rel="noopener">OSHA inspection ${esc(g.insp)} ↗</a>` : ' · no inspection listed'}</div></div>`).join('') +
      `<div class="nlrb-src">From OSHA's severe injury reports${SIR && SIR.updated ? `, added to the map ${esc(SIR.updated)}` : ''}${SIR && SIR.range && SIR.range[0] ? `; injuries from ${esc(fedDay(SIR.range[0]))} to ${esc(fedDay(SIR.range[1]))}` : ''}. Employers must report to OSHA within 24 hours any work-related inpatient hospitalization, amputation or loss of an eye; the summary is OSHA's. Reports in states with their own OSHA plans aren't included, and Illinois's public employers report to the State, so these are private employers. A report is joined to the place whose name is like the employer's, or, where none is, to the places at its address if there are three or fewer. <a href="https://www.osha.gov/severe-injury-reports" target="_blank" rel="noopener">OSHA's severe injury reports ↗</a></div>`;
  }
  // Union-avoidance consultant reports (OLMS Form LM-20, via Labor Data)
  const lm20Sum = (s) => { const ss = s.slice().sort((a, b) => String(b.received || '').localeCompare(String(a.received || '')));
    return { s: ss, n: ss.length, latest: ss.length ? ss[0].received || '' : '' }; };
  function lm20Html(r) {
    const b = r._lm20; if (!b) return '';
    return b.s.map((g) => { const a0 = (g.acts || [])[0] || {}; const unions = [...new Set((g.acts || []).map((a) => a.unions).filter((u) => u && !/^(none|no union|n\/?a)$/i.test(u)))];
      return `<div class="lobby-person"><div><b><span class="rec-date">${esc(fedDay(g.entered || g.received))}</span></b> · <b>Hired a labor relations consultant</b>${g.how === 'addr' ? ' <span class="muted">(an employer at this address)</span>' : ''}</div>` +
        `<div>Employer: ${esc(titleCaseName(g.employer || ''))}${g.dba && g.dba !== g.employer ? ` <span class="muted">(${esc(g.dba)})</span>` : ''}</div>` +
        `<div>Consultant: <b>${esc(titleCaseName(g.consultant || ''))}</b>${g.consultantCity ? `, ${esc(g.consultantCity)}` : ''}${g.person && g.person !== g.consultant ? ` · ${esc(titleCaseName(g.person))}` : ''}</div>` +
        (String(g.directText || '').length > 3 ? `<div class="sir-text"><b>Planned, directly with workers:</b> ${esc(g.directText)}</div>` : '') +
        (String(g.indirectText || '').length > 3 ? `<div class="sir-text"><b>Planned, through managers:</b> ${esc(g.indirectText)}</div>` : '') +
        (g.acts || []).map((a) => `<div class="sir-text">${a.what ? esc(a.what) : ''}${a.workers ? `<div class="muted">Workers targeted: ${esc(a.workers)}</div>` : ''}${a.when || a.extent ? `<div class="muted">${[a.when ? `When: ${a.when}` : '', a.extent ? `Extent: ${a.extent}` : ''].filter(Boolean).map(esc).join(' · ')}</div>` : ''}</div>`).join('') +
        (unions.length ? `<div>Union involved: ${esc(unions.join('; '))}</div>` : '') +
        (g.terms ? `<div class="muted">Terms: ${esc(g.terms)}</div>` : '') +
        `<div class="muted">${g.amount ? `Amount: ${esc(g.amount)} · ` : ''}${g.ended ? `ended ${esc(fedDay(g.ended))} · ` : ''}Form LM-20 received ${esc(fedDay(g.received))}${g.url ? ` · <a href="${esc(g.url)}" target="_blank" rel="noopener">the filing at OLMS ↗</a>` : ''}</div></div>`; }).join('') +
      `<div class="nlrb-src">From reports labor relations consultants file with the U.S. Department of Labor's Office of Labor-Management Standards (Form LM-20) within 30 days of agreeing with an employer to persuade its workers about unionizing, or to gather information on them or a union; copied from the Department's site by Forest Gregg's Labor Data project (labordata.bunkum.us)${LM20 && LM20.updated ? `, added to the map ${esc(LM20.updated)}` : ''}. A filing is joined to the place with the employer's name at the employer's address on the filing. Not every consultant files, so no report here does not mean no consultant was hired.</div>`;
  }
  // Foreign worker visa filings (DOL OFLC disclosure data): y = {FY: [[program, job, SOC, filings, certified, workers, wage from, to, unit, prevailing, its unit, level, latest, flags]]}
  const visaSum = (s) => { const g = s.flatMap((x) => Object.entries(x.y || {}).flatMap(([y, rows]) => rows.map((r) => [+y, ...r, x])));
    g.sort((a, b) => b[0] - a[0] || String(b[13]).localeCompare(String(a[13])) || b[4] - a[4]);
    const by = {}; g.forEach((r) => { const b = by[r[1]] = by[r[1]] || { n: 0, w: 0 }; b.n += r[4]; b.w += r[6]; });
    return { s, g, n: g.reduce((a, r) => a + r[4], 0), by, progs: Object.keys(by), years: [...new Set(g.map((r) => r[0]))], latest: g.reduce((a, r) => (r[13] > a ? r[13] : a), '') }; };
  const visaPay = (v, u) => (v == null ? '' : (u === 'hour' ? '$' + (+v).toFixed(2) : money(Math.round(v))) + (u ? ` a${u === 'hour' ? 'n' : ''} ${u}` : ''));
  function visaHtml(r) {
    const b = r._visa; if (!b) return '';
    const NAMES = { 'H-1B': 'H-1B (specialty occupation; H-1B1 and E-3 included)', 'H-2B': 'H-2B (temporary non-farm work)', PERM: 'PERM (permanent labor certification, for a green card)', PW: 'Prevailing wages the Department set (requests)' };
    const pwRow = (x) => `<div class="asb-n"><div><b>FY${x[0]}</b> · prevailing wage · <b>${esc(titleCase(x[2] || ''))}</b>${x[3] && x[3] !== x[2] ? ` <span class="muted">(${esc(x[3])})</span>` : ''}</div>` +
      `<div>${x[7] != null ? `Set at <b>${visaPay(x[7], '')}${x[8] != null && x[8] !== x[7] ? '–' + visaPay(x[8], x[9]) : ' ' + (x[9] ? `a${x[9] === 'hour' ? 'n' : ''} ${x[9]}` : '')}</b>` : 'No wage given'}${x[12] ? ` (level ${esc(x[12])})` : ''} · ${x[4].toLocaleString()} request${x[4] === 1 ? '' : 's'}${x[5] !== x[4] ? ` (${x[5].toLocaleString()} decided)` : ''}</div>` +
      ((x[14] || []).length ? `<div class="muted">${(x[14] || []).map(esc).join(' · ')}</div>` : '') + '</div>';
    const row = (x) => x[1] === 'PW' ? pwRow(x) : `<div class="asb-n"><div><b>FY${x[0]}</b> · ${esc(x[1])} · <b>${esc(titleCase(x[2] || ''))}</b>${x[3] && x[3] !== x[2] ? ` <span class="muted">(${esc(x[3])})</span>` : ''}</div>` +
      `<div>${x[4].toLocaleString()} filing${x[4] === 1 ? '' : 's'}${x[5] !== x[4] ? ` (${x[5].toLocaleString()} certified)` : ' (all certified)'}${x[6] ? ` · ${x[6].toLocaleString()} worker${x[6] === 1 ? '' : 's'}` : ''}${x[7] != null ? ` · offered ${visaPay(x[7], '')}${x[8] != null && x[8] !== x[7] ? '–' + visaPay(x[8], x[9]) : ' ' + (x[9] ? `a${x[9] === 'hour' ? 'n' : ''} ${x[9]}` : '')}` : ''}</div>` +
      (x[10] != null || (x[14] || []).length ? `<div class="muted">${x[10] != null ? `prevailing wage from ${visaPay(x[10], x[11])}${x[12] ? ` (level ${esc(x[12])})` : ''}` : ''}${x[10] != null && (x[14] || []).length ? ' · ' : ''}${(x[14] || []).map(esc).join(' · ')}</div>` : '') + '</div>';
    const SHOW = 10;
    return `<div class="pay-sum">${b.progs.map((p) => `${esc(NAMES[p] || p)}: <b>${b.by[p].n.toLocaleString()}</b> ${p === 'PW' ? 'request' : 'filing'}${b.by[p].n === 1 ? '' : 's'}${b.by[p].w && p !== 'PW' ? `, ${b.by[p].w.toLocaleString()} workers` : ''}`).join('<br>')}<br><span class="muted">Fiscal years ${b.years.slice().sort().map((y) => 'FY' + y).join(', ')}</span></div>` +
      b.g.slice(0, SHOW).map(row).join('') + (b.g.length > SHOW ? `<details class="sr-more"><summary>${(b.g.length - SHOW).toLocaleString()} more</summary>${b.g.slice(SHOW).map(row).join('')}</details>` : '') +
      `<div class="nlrb-src">From the U.S. Department of Labor's Office of Foreign Labor Certification disclosure data${VISA && VISA.updated ? `, added to the map ${esc(VISA.updated)}` : ''}: applications employers file to hire workers on H-1B and H-2B visas, and for permanent labor certification (PERM), and the prevailing wages employers ask the Department to set for these jobs. Filings are grouped by fiscal year (October to September), program and job; wages are the employer's offer and the prevailing wage the Department set. A certified application is not a visa issued. Filings are joined to the place at the worksite address with the employer's name (or, for an H-1B worker placed at a client, the client's). Who the workers are is not in the data. <a href="https://www.dol.gov/agencies/eta/foreign-labor/performance" target="_blank" rel="noopener">OFLC's Performance Data ↗</a></div>`;
  }
  // Illinois professional licenses held by businesses (IDFPR): lic = [[type, description, number, status, issued, expires, specialty, disciplined, action, reason, discipline start, end, case]]
  const idfprSum = (s) => { const l = s.flatMap((g) => (g.lic || []).map((x) => [...x, g])); return { s, l, n: l.length, active: l.filter((x) => /^active/i.test(x[3] || '')).length, disc: l.filter((x) => x[7]).length, types: [...new Set(l.map((x) => x[0]).filter(Boolean))], latest: l.reduce((a, x) => (x[4] > a ? x[4] : a), '') }; };
  function idfprHtml(r) {
    const b = r._idfpr; if (!b) return '';
    const one = (x) => { const g = x[13];
      return `<div class="asb-n"><div><b>${esc(titleCase(x[1] && x[1] !== x[0] ? x[1] : x[0] || ''))}</b> · <span${/^active/i.test(x[3] || '') ? '' : ' class="muted"'}>${esc(titleCase(x[3] || ''))}</span></div>` +
        `<div class="muted">${esc(titleCaseName(g.name || ''))}${g.dba && g.dba !== g.name ? ` (${esc(g.dba)})` : ''} · license ${esc(x[2] || '')}${x[4] ? ` · issued ${esc(fedDay(x[4]))}` : ''}${x[5] ? ` · expires ${esc(fedDay(x[5]))}` : ''}${x[6] ? ` · ${esc(x[6])}` : ''}</div>` +
        (x[7] || x[8] ? `<div class="dlq">Disciplined${x[8] ? `: ${esc(x[8])}` : ''}${x[9] ? ` (${esc(x[9])})` : ''}${x[10] ? `, ${esc(fedDay(x[10]))}${x[11] ? ' to ' + esc(fedDay(x[11])) : ''}` : ''}${x[12] ? ` · case ${esc(x[12])}` : ''}</div>` : '') + '</div>'; };
    // one heading per license type (Cosmetology, Pharmacy ...), its licenses under it, each led by its kind (Salon ...)
    const byType = new Map(); b.l.forEach((x) => { const t = x[0] || 'Other'; if (!byType.has(t)) byType.set(t, []); byType.get(t).push(x); });
    return [...byType].sort((a, c) => a[0].localeCompare(c[0])).map(([t, xs]) => `<div class="idfpr-type"><div class="idfpr-type-h">${esc(titleCase(t))} <span class="muted">(${xs.length} license${xs.length === 1 ? '' : 's'})</span></div>${xs.slice().sort((p, q) => (p[1] || '').localeCompare(q[1] || '') || (q[4] || '').localeCompare(p[4] || '')).map(one).join('')}</div>`).join('') +
      `<div class="nlrb-src">From the Illinois Department of Financial and Professional Regulation's license data (data.illinois.gov)${IDFPR && IDFPR.updated ? `, added to the map ${esc(IDFPR.updated)}` : ''}. The State gives a ZIP code, not an address, so a license is joined only to the one place in the same ZIP code with the same name. <a href="https://idfpr.illinois.gov/checklicense.html" target="_blank" rel="noopener">IDFPR License Lookup ↗</a></div>`;
  }
  // Illinois WARN layoff and closing notices (Illinois workNet's export, uploaded by the team)
  const warnClose = (g) => /clos/i.test(g.type || '');
  const warnSum = (s) => { const d = s.map((g) => g.reported || '').sort();
    return { s: s.slice().sort((a, b) => String(b.reported || '').localeCompare(String(a.reported || ''))), n: s.length, latest: d[d.length - 1] || '',
      workers: s.reduce((a, g) => a + (g.revised || g.expected || 0), 0), close: s.some(warnClose) }; };
  function warnHtml(r) {
    const b = r._warn; if (!b) return '';
    return b.s.map((g) => { const n = g.revised || g.expected || 0; const ev = (g.events || []).slice().sort((a, c) => String(a[0]).localeCompare(String(c[0])));
      return `<div class="lobby-person"><div><b>${esc(g.type || 'Layoff')}</b>${n ? `: <b>${n.toLocaleString()} worker${n === 1 ? '' : 's'}</b>` : ''} · reported <span class="rec-date">${esc(fedDay(g.reported))}</span>${g.how === 'addr' ? ' <span class="muted">(an employer at this address)</span>' : ''}</div>` +
        `<div>${esc(titleCaseName(g.name || ''))}${g.dba && g.dba !== g.name ? ` <span class="muted">(${esc(g.dba)})</span>` : ''}</div>` +
        ((g.cause || g.status) ? `<div>${g.cause ? `Cause: ${esc(g.cause)}` : ''}${g.cause && g.status ? ' · ' : ''}${g.status ? `Status: ${esc(g.status)}` : ''}</div>` : '') +
        (ev.length ? `<div>Layoff date${ev.length > 1 ? 's' : ''}: ${ev.map((e) => `${esc(fedDay(e[0]))}${e[1] ? ` (${(+e[1]).toLocaleString()})` : ''}`).join(' · ')}</div>` : '') +
        `<div class="muted">${g.warn ? 'Notice under the WARN Act' : 'Reported without a WARN notice'}${g.emp ? ` · about ${g.emp.toLocaleString()} full-time employees at the site` : ''}${g.expected && g.revised && g.expected !== g.revised ? ` · first expected ${g.expected.toLocaleString()}` : ''}${g.union ? ` · union${g.unions ? `: ${esc(g.unions)}` : ' involved'}` : ''}${g.trade ? ' · trade-related' : ''}${g.naics ? ` · ${esc(g.naics)}` : ''}${g.iebs ? ` · IEBS ${esc(g.iebs)}` : ''}</div></div>`; }).join('') +
      `<div class="nlrb-src">From the Illinois Department of Commerce's layoff notices, as Illinois workNet publishes them${WARN && WARN.updated ? `, added to the map ${esc(WARN.updated)}` : ''}${WARN && WARN.range ? `; notices reported ${esc(fedDay(WARN.range[0]))} to ${esc(fedDay(WARN.range[1]))}` : ''}. Employers with 75 or more workers must give 60 days' notice of a mass layoff or closing under the Illinois WARN Act. A notice is joined to the place whose name is like the employer's, or, where none is, to the places at its address if there are three or fewer. <a href="https://www.illinoisworknet.com/LayoffRecovery/Pages/IllinoisWARNData.aspx" target="_blank" rel="noopener">Illinois workNet ↗</a></div>`;
  }

  /* ---- Asbestos and demolition notifications (data/asb.json): notices of intent filed with the City, shown on every place at
     the notice's address (the notice names the building's owner or the contractor, not the business inside); an address
     whose only places are Data Axle or Mergent listings shows by the listings' names and the address alone. Each notice:
     [start, end, type (an index into ASB.types), owner or applicant, comment, application ID]. */
  const ASB_DEMO = /demo/i, ASB_ASB = /asbestos|neshap/i;
  const asbType = (i) => (ASB && ASB.types && ASB.types[i]) || '';
  const asbSum = (s) => { const ns = s.flatMap((g) => g.n.map((x) => [...x, g.address])).sort((a, b) => (b[0] || '').localeCompare(a[0] || ''));
    const dates = ns.map((x) => x[0]).filter((d) => d && d <= new Date().toISOString().slice(0, 10)).sort();
    return { s, ns, n: ns.length, latest: dates.length ? dates[dates.length - 1] : '', first: dates[0] || '',
      demo: ns.some((x) => ASB_DEMO.test(asbType(x[2]))), asb: ns.some((x) => ASB_ASB.test(asbType(x[2]))) }; };
  function applyAsb(rows) {
    if (!ASB || !Array.isArray(ASB.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    ASB.sites.forEach((g) => {
      const ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
      if (ts.size) { ts.forEach((t) => { t._asb = asbSum([...(t._asb ? t._asb.s : []), g]); }); return; }
      if (!g.own || g.lat == null) return;
      const names = Array.isArray(g.names) && g.names.length ? g.names : (g.names && typeof g.names === 'object' ? Object.values(g.names) : ['']);
      names.forEach((nm, j) => {
        const k = g.key.split('-');
        const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1] + (j ? String.fromCharCode(97 + j) : ''), 'DOING BUSINESS AS NAME': nm ? titleCaseName(nm) : 'Building at ' + titleCase(g.address), ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
          'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood || '', LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
          'NAICS CODE': '', 'NAICS TITLE': '', 'NAICS 2-DIGIT': '', 'NAICS SECTOR': '', 'NAICS SOURCE': '', _own: 1, _ownName: nm || '', _source: 'asb' };
        rec._asb = asbSum([g]); rows.push(rec); byId.set(idOf(rec), rec);
      });
    });
    return rows;
  }
  const asbDay = (iso) => { const m = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? `${+m[2]}/${+m[3]}/${m[1]}` : ''; };
  const asbTypeText = (t) => ({ 'NOI DEMO/RENOVATION': 'Notice of intent: demolition or renovation', 'NOI NESHAP': 'Notice of intent: asbestos (federal NESHAP rule)', 'Both Asbestos Abatement and Demo Notification': 'Asbestos abatement and demolition' }[t] || t);
  function asbHtml(r) {
    const b = r._asb; if (!b) return '';
    const many = b.s.length > 1;
    return b.ns.map((x) => `<div class="asb-n"><div><b>${x[0] ? `<span class="rec-date">${esc(asbDay(x[0]))}</span>` : 'No start date'}${x[1] ? ` to <span class="rec-date">${esc(asbDay(x[1]))}</span>` : ''}</b> · ${esc(asbTypeText(asbType(x[2])))}${many ? ` · ${esc(titleCase(x[6]))}` : ''}</div>` +
      (x[3] ? `<div>Owner or applicant: ${esc(titleCaseName(x[3].replace(/\*+$/, '')))}</div>` : '') + (x[4] ? `<div class="muted">${esc(x[4])}</div>` : '') + (x[5] ? `<div class="asb-id">Application ${esc(x[5])}</div>` : '') + '</div>').join('') +
      `<div class="nlrb-src">From the City of Chicago's asbestos and demolition notifications (Chicago Data Portal): notices of intent for asbestos abatement and demolition that owners or contractors must file before the work${ASB && ASB.range ? `, ${esc(asbDay(ASB.range[0]))} to ${esc(asbDay(ASB.range[1]))}` : ''}. Shown on every place at the notice's address: the notice names the building's owner or the contractor, not necessarily the business here. <a href="https://data.cityofchicago.org/d/qhb4-qx8k" target="_blank" rel="noopener">See the dataset ↗</a>${ASB && ASB.updated ? ` Added to the map ${esc(ASB.updated)}.` : ''}</div>`;
  }
  /* ---- 311 complaints (data/sr311.json): the request types the map team chose, at addresses with three or fewer places.
     Each site: {key SV-n, match, address, r: [[created, type index (SR311.types), status, closed, SR number], ...]}. */
  const srType = (i) => (SR311 && SR311.types && SR311.types[i]) || '';
  const sr311Sum = (s) => { const rs = s.flatMap((g) => g.r.map((x) => { const y = x.slice(0, 9); while (y.length < 9) y.push(y.length === 5 || y.length === 6 ? -1 : ''); y.push(g.address); return y; })).sort((a, b) => (b[0] || '').localeCompare(a[0] || ''));
    const by = {}; rs.forEach((x) => { by[x[1]] = (by[x[1]] || 0) + 1; });
    return { s, rs, n: rs.length, latest: rs.length ? rs[0][0] : '', types: Object.keys(by).map(Number), by, open: rs.filter((x) => /open/i.test(x[2] || '')).length }; };
  function applySr311(rows) {
    if (!SR311 || !Array.isArray(SR311.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    SR311.sites.forEach((g) => {
      const ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
      if (ts.size) { ts.forEach((t) => { t._sr311 = sr311Sum([...(t._sr311 ? t._sr311.s : []), g]); }); return; }
      if (!g.own || g.lat == null) return;
      const names = Array.isArray(g.names) && g.names.length ? g.names : (g.names && typeof g.names === 'object' ? Object.values(g.names) : ['']);
      names.forEach((nm, j) => {
        const k = g.key.split('-');
        const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1] + (j ? String.fromCharCode(97 + j) : ''), 'DOING BUSINESS AS NAME': nm ? titleCaseName(nm) : 'Building at ' + titleCase(g.address), ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
          'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood || '', LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
          'NAICS CODE': '', 'NAICS TITLE': '', 'NAICS 2-DIGIT': '', 'NAICS SECTOR': '', 'NAICS SOURCE': '', _own: 1, _ownName: nm || '', _source: 'sr311' };
        rec._sr311 = sr311Sum([g]); rows.push(rec); byId.set(idOf(rec), rec);
      });
    });
    return rows;
  }
  function sr311Html(r) {
    const b = r._sr311; if (!b) return '';
    const many = b.s.length > 1, SHOW = 12;
    const dept = (i) => (i >= 0 && SR311 && SR311.depts && SR311.depts[i]) || '', orig = (i) => { const o = (i >= 0 && SR311 && SR311.origins && SR311.origins[i]) || ''; if (!o) return '';
      const M = [[/in.?house|internal|city staff/i, 'City staff (made by the City, not the public)'], [/phone|call/i, 'phone'], [/mobile|app/i, 'the mobile app'], [/internet|web|online/i, 'the web'], [/e-?mail/i, 'email'], [/alderman|ward/i, "the alderperson's office"]];
      const hit = M.find(([re]) => re.test(o)); return hit ? hit[1] : o.toLowerCase(); };
    const row = (x) => `<div class="asb-n"><div><b><span class="rec-date">${esc(fedDay(x[0]))}</span></b> · ${esc(srType(x[1]))}${many ? ` · ${esc(titleCase(x[9]))}` : ''}</div>` +
      (dept(x[5]) || orig(x[6]) ? `<div>${dept(x[5]) ? `Handled by ${esc(dept(x[5]))}` : ''}${dept(x[5]) && orig(x[6]) ? ' · ' : ''}${orig(x[6]) ? `came in by ${esc(orig(x[6]))}` : ''}</div>` : '') +
      `<div class="muted">${esc(x[2] || 'Status not given')}${x[3] ? `, closed ${esc(fedDay(x[3]))}` : ''}${x[7] ? ` · last updated ${esc(fedDay(x[7]))}` : ''}${x[4] ? ` · ${esc(x[4])}` : ''}${x[8] ? ` · follows request ${esc(x[8])}` : ''}</div></div>`;
    return `<div class="pay-sum">${Object.keys(b.by).sort((p, q) => b.by[q] - b.by[p]).map((t) => `${esc(srType(+t))}: <b>${b.by[t].toLocaleString()}</b>`).join(' · ')}</div>` +
      b.rs.slice(0, SHOW).map(row).join('') +
      (b.n > SHOW ? `<details class="sr-more"><summary>${(b.n - SHOW).toLocaleString()} earlier</summary>${b.rs.slice(SHOW).map(row).join('')}</details>` : '') +
      `<div class="nlrb-src">From the City of Chicago's 311 service requests (Chicago Data Portal)${SR311 && SR311.since ? `, made since ${esc(fedDay(SR311.since))}` : ''}${SR311 && SR311.updated ? `, added to the map ${esc(SR311.updated)}` : ''}. A request is a complaint someone made, not a finding. 311 records give an address, not a business, so a request is shown on every place at its address, and only where there are three or fewer places there. Duplicate requests are left out. <a href="https://data.cityofchicago.org/d/v6vf-nfxy" target="_blank" rel="noopener">See the dataset ↗</a></div>`;
  }
  const bldgSum = (s) => { const insp = s.flatMap((g) => g.insp.map((x, i) => [...x, g.key, i, g.address])).sort((a, b) => b[0].localeCompare(a[0]) || String(b[1]).localeCompare(String(a[1])));
    const cases = s.flatMap((g) => (g.cases || []).map((x, i) => [...x, g.key, i, g.address])).sort((a, b) => (b[2] || b[0]).localeCompare(a[2] || a[0]));
    const dates = [...insp.map((x) => x[0]), ...cases.flatMap((x) => [x[0], x[2]])].filter((d) => d && d >= '1990' && d <= BLDG_TODAY).sort();   // (a few dates in the data are typos: year 1110, 5112)
    return { s, insp, cases, dates, n: insp.reduce((k, x) => k + (+x[5] || 0), 0), nc: cases.length, fines: cases.reduce((k, x) => k + (+x[4] || 0), 0),
      latest: dates.length ? dates[dates.length - 1] : '', first: dates[0] || '' }; };
  function applyBldg(rows) {
    if (!BLDG || !Array.isArray(BLDG.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    BLDG.sites.forEach((g) => {
      const ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
      if (ts.size) { ts.forEach((t) => { t._bldg = bldgSum([...(t._bldg ? t._bldg.s : []), g]); }); return; }
      if (!g.own || g.lat == null) return;
      /* an address whose only places are Data Axle or Mergent listings the visitor can't see: each listing by its business name
         alone (the server sends nothing else of them), or the building under its address when no name came */
      const names = Array.isArray(g.names) && g.names.length ? g.names : [''];
      names.forEach((nm, j) => {
      const k = g.key.split('-');
      const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1] + (j ? String.fromCharCode(97 + j) : ''), 'DOING BUSINESS AS NAME': nm ? titleCaseName(nm) : 'Building at ' + titleCase(g.address), ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
        'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood || '', LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': '', 'NAICS TITLE': '', 'NAICS 2-DIGIT': '', 'NAICS SECTOR': '', 'NAICS SOURCE': '', _own: 1, _ownName: nm || '', _source: 'bldg' };
      rec._bldg = bldgSum([g]); rows.push(rec); byId.set(idOf(rec), rec);
      });
    });
    return rows;
  }
  const bldgDay = (iso) => { const m = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? `${+m[2]}/${+m[3]}/${m[1]}` : ''; };
  const bldgCase = (t) => String(t || '').toLowerCase().replace(/(^|[\s/(-])([a-z])/g, (m, a, c) => a + c.toUpperCase());
  function bldgHtml(r) {
    const b = r._bldg; if (!b) return '';
    const many = b.s.length > 1;
    const row = (x) => `<details class="bv-insp" data-bvi="${esc(x[6])}:${x[7]}"><summary><b>${esc(bldgDay(x[0]))}</b>${many ? ` · ${esc(titleCase(x[8]))}` : ''} · ${esc(bldgCase(x[3]) || 'Inspection')} · ${esc(bldgCase(x[4]))}${x[2] ? ` · <span class="bv-st bv-st-${esc(x[2].toLowerCase())}">${esc(bldgCase(x[2]))}</span>` : ''} · ${(+x[5]).toLocaleString()} violation${+x[5] === 1 ? '' : 's'}</summary><div class="bv-list" aria-live="polite"></div></details>`;
    const money = (v) => '$' + (+v || 0).toLocaleString();
    const crow = (x) => { const next = x[2] && x[2] > BLDG_TODAY;
      return `<details class="bv-case" data-bvc="${esc(x[7])}:${x[8]}" data-dk="${esc(x[1])}"><summary><b>${esc((x[0] >= '1990' && x[0] <= BLDG_TODAY && bldgDay(x[0])) || 'Case')}</b>${many ? ` · ${esc(titleCase(x[9]))}` : ''} · ${(+x[6]).toLocaleString()} violation${+x[6] === 1 ? '' : 's'} · ${next ? `next hearing ${esc(bldgDay(x[2]))}` : `<span class="bv-disp bv-disp-${esc(String(x[3] || '').toLowerCase().replace(/[^a-z]+/g, '-'))}">${esc(x[3] || 'no result yet')}</span>${x[2] ? ` ${esc(bldgDay(x[2]))}` : ''}`}${+x[4] || +x[5] ? ` · fine ${money(x[4])}${+x[5] ? ` + ${money(x[5])} costs` : ''}` : ''}</summary><div class="bv-list" aria-live="polite"></div></details>`; };
    return `<div class="bv-note">The violations are the building's: the City inspects the building at ${many ? 'these addresses' : 'this address'}, not one business in it.${many ? '' : ` Address: ${esc(titleCase(b.s[0].address))}.`} Click an inspection or a case for its details.</div>` +
      (b.insp.length ? `<div class="bv-h">Inspections with violations (${b.insp.length.toLocaleString()})</div>` + b.insp.map(row).join('') : '') +
      (b.cases.length ? `<div class="bv-h">Administrative Hearings cases (${b.cases.length.toLocaleString()})${b.fines ? ` <span class="bv-fines">fines ${money(b.fines)} in all</span>` : ''}</div>` + b.cases.map(crow).join('') : '') +
      `<div class="nlrb-src">From the City of Chicago Department of Buildings' building violations (Chicago Data Portal), at addresses where a place on the map is: ${BLDG && BLDG.range ? `violations dated ${esc(bldgDay(BLDG.range[0]))} to ${esc(bldgDay(BLDG.range[1]))}` : ''}${BLDG && BLDG.status ? `, ${esc(BLDG.status)}` : ''}. The inspection's status (passed, failed, closed) is as the City last recorded it.${BLDG && BLDG.ord ? ` Hearing cases from the Department of Administrative Hearings' ordinance violations (Chicago Data Portal): building code cases the City brought there (not those in the Circuit Court), violations dated ${esc(bldgDay(BLDG.ord.range[0]))} to ${esc(bldgDay(BLDG.ord.range[1]))}, with the respondents, each hearing, the result and the fine and costs imposed. <a href="https://catalog.data.gov/dataset/ordinance-violations" target="_blank" rel="noopener">About the ordinance violations data ↗</a>` : ''} <a href="https://data.cityofchicago.org/d/22u3-xenr" target="_blank" rel="noopener">Building violations on the Chicago Data Portal ↗</a>${BLDG && BLDG.updated ? ` Added to the map ${esc(BLDG.updated)}.` : ''}</div>`;
  }
  /* (The detail files below are fetched with cache: 'no-cache': the browser asks the server whether its copy is still current,
     since a refresh can change a file the same day, when the date in its address stays the same.) */
  let BLDG_ROWS = null;
  // a hearing case's details: respondents, notices of violation, every hearing, and the violations
  document.addEventListener('toggle', async (e) => {
    const d = e.target; if (!d.matches || !d.matches('details.bv-case') || !d.open) return;
    const box = d.querySelector('.bv-list'); if (box.dataset.done) return;
    box.textContent = 'Loading…';
    if (!BLDG_ROWS) BLDG_ROWS = fetch('data/bldg_rows.json' + (BLDG && BLDG.updated ? '?v=' + encodeURIComponent(BLDG.updated) : ''), { cache: 'no-cache' }).then((x) => (x.ok ? x.json() : null)).catch(() => null);
    const all = await BLDG_ROWS;
    const [k, i] = d.dataset.bvc.split(':'), c = all && all.cases && all.cases[k] && all.cases[k][+i];
    if (!c) { BLDG_ROWS = null; box.textContent = "Couldn't load this case. Close it and open it again to try once more."; return; }
    const money = (v) => '$' + (+v || 0).toLocaleString();
    box.innerHTML = (d.dataset.dk ? `<div class="bv-meta">Docket ${esc(d.dataset.dk)}</div>` : '') +
      ((c.r || []).length ? `<div class="bv-resp"><b>Respondent${c.r.length > 1 ? 's' : ''}:</b> ${c.r.map((x) => esc(x)).join('; ')}</div>` : '') +
      ((c.nov || []).length ? `<div class="bv-meta">Notice of violation ${c.nov.map(esc).join(', ')}</div>` : '') +
      ((c.h || []).length ? `<table class="bv-hear"><thead><tr><th scope="col">Hearing</th><th scope="col">Result</th><th scope="col">Fine</th><th scope="col">Costs</th></tr></thead><tbody>${c.h.slice().reverse().map(([dt, r, f, k2]) => `<tr><td>${esc(bldgDay(dt))}${dt > BLDG_TODAY ? ' <i>(scheduled)</i>' : ''}</td><td>${esc(r || '—')}</td><td>${+f ? money(f) : ''}</td><td>${+k2 ? money(k2) : ''}</td></tr>`).join('')}</tbody></table>` : '') +
      (c.v || []).map((code) => `<div class="bv-v"><div>${esc(((all.ocodes || {})[code]) || code)} <span class="bv-code">${esc(code)}</span></div></div>`).join('');
    box.dataset.done = '1';
  }, true);
  document.addEventListener('toggle', async (e) => {
    const d = e.target; if (!d.matches || !d.matches('details.bv-insp') || !d.open) return;
    const box = d.querySelector('.bv-list'); if (box.dataset.done) return;
    box.textContent = 'Loading…';
    if (!BLDG_ROWS) BLDG_ROWS = fetch('data/bldg_rows.json' + (BLDG && BLDG.updated ? '?v=' + encodeURIComponent(BLDG.updated) : ''), { cache: 'no-cache' }).then((x) => (x.ok ? x.json() : null)).catch(() => null);
    const all = await BLDG_ROWS;
    const [k, i] = d.dataset.bvi.split(':'), vs = all && all.sites && all.sites[k] && all.sites[k][+i];
    if (!vs) { BLDG_ROWS = null; box.textContent = "Couldn't load these violations. Close the inspection and open it again to try once more."; return; }
    box.innerHTML = vs.map(([code, st, sd, loc, com]) => { const c = (all.codes || {})[code] || ['', ''];
      return `<div class="bv-v"><div><b>${esc(bldgCase(c[0]) || code)}</b> <span class="bv-code">${esc(code)}</span></div>` +
        `<div class="bv-meta">${esc(bldgCase(st))}${sd ? ' ' + esc(bldgDay(sd)) : ''}${loc ? ` · ${esc(bldgCase(loc))}` : ''}</div>` +
        (com ? `<div class="bv-com">Inspector: ${esc(com)}</div>` : '') + (c[1] ? `<div class="bv-ord">${esc(c[1])}</div>` : '') + '</div>'; }).join('');
    box.dataset.done = '1';
  }, true);
  /* ---- City lobbyists (data/lobby.json): the City of Chicago's registered lobbyists, by the organization that employs them.
     An organization is joined to a place only when its lobbyists give the place's address as theirs and the place has the
     organization's name: the organization lobbies City Hall with its own staff. A lobbying or law firm's clients are not in
     this data. Each entry: the organization's names and, by year, how many of its lobbyists registered. An entry whose only
     places are Data Axle or Mergent listings the visitor can't see shows by the listing's name and address alone. */
  const lobbySum = (s) => { const y = {}; s.forEach((g) => Object.entries(g.y).forEach(([k, n]) => { y[k] = Math.max(y[k] || 0, n); }));
    const ys = Object.keys(y).sort(); return { s, y, years: ys.length, latest: ys.length ? ys[ys.length - 1] : '', first: ys[0] || '' }; };
  function applyLobby(rows) {
    if (!LOBBY || !Array.isArray(LOBBY.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    LOBBY.sites.forEach((g) => {
      const ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
      if (ts.size) { ts.forEach((t) => { t._lobby = lobbySum([...(t._lobby ? t._lobby.s : []), g]); }); return; }
      if (!g.own || g.lat == null || !Array.isArray(g.names)) return;
      g.names.forEach((nm, j) => {
        const k = g.key.split('-');
        const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1] + (j ? String.fromCharCode(97 + j) : ''), 'DOING BUSINESS AS NAME': nm, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
          'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood || '', LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
          'NAICS CODE': '', 'NAICS TITLE': '', 'NAICS 2-DIGIT': '', 'NAICS SECTOR': '', 'NAICS SOURCE': '', _own: 1, _ownName: nm || '', _source: 'lobby' };
        rec._lobby = lobbySum([g]); rows.push(rec); byId.set(idOf(rec), rec);
      });
    });
    return rows;
  }
  const lobbyPhone = (p) => { const d = String(p || '').replace(/\D/g, ''); return d.length === 10 ? `(${d.slice(0, 3)}) ${d.slice(3, 6)}-${d.slice(6)}` : String(p || ''); };
  const lobbyDay = (s) => { const m = String(s || '').match(/^(\d{2})\/(\d{2})\/(\d{4})/); return m ? `${+m[1]}/${+m[2]}/${m[3]}` : String(s || ''); };
  // one registered lobbyist, as the City publishes the registration: name, ID, years (with the date each was filed and the
  // employer as registered that year), office address, email, phone and fax
  function lobbyPerson(o) {
    const reg = (o.reg || []).slice().sort((a, b) => b[0].localeCompare(a[0]));
    const emps = [...new Set(reg.map((x) => x[2]).filter(Boolean))];
    const ph = lobbyPhone(o.phone), fx = lobbyPhone(o.fax), mail = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(o.email || '') ? o.email : '';
    return `<div class="lobby-person"><div><b>${esc(titleCaseName(o.name))}</b> <span class="lobby-id">Lobbyist ID ${esc(o.id)}</span></div>` +
      `<div class="lobby-reg">Registered for ${reg.map((x) => `<span class="rec-date">${esc(x[0])}</span>${x[1] ? ` <span class="lobby-filed">(filed ${esc(lobbyDay(x[1]))})</span>` : ''}`).join(', ')}</div>` +
      (emps.length ? `<div class="lobby-emp">Employer as registered: ${emps.map((n) => esc(titleCaseName(n))).join('; ')}${reg[0] && reg[0][3] ? ` <span class="lobby-id">Employer ID ${esc(reg[0][3])}</span>` : ''}</div>` : '') +
      (o.addr ? `<div>${esc(titleCase(o.addr).replace(/\b(Il|In|Wi|Ny|Ca|Dc)\b(?= \d{5}|$)/, (m) => m.toUpperCase()))}</div>` : '') +
      (mail ? `<div><a href="mailto:${esc(mail)}">${esc(mail)}</a></div>` : o.email ? `<div>${esc(o.email)}</div>` : '') +
      (ph ? `<div>Phone ${esc(ph)}${fx ? ` · Fax ${esc(fx)}` : ''}</div>` : fx ? `<div>Fax ${esc(fx)}</div>` : '') + '</div>';
  }
  function lobbyHtml(r) {
    const b = r._lobby; if (!b) return '';
    const one = (g) => { const ys = Object.keys(g.y).sort().reverse();
      return `<div class="lobby-org"><div><b>${esc(titleCaseName(g.employer))}</b>${(g.also || []).length ? ` <span class="lobby-also">(also registered as ${g.also.map((x) => esc(titleCaseName(x))).join('; ')})</span>` : ''}</div>` +
        `<table class="lobby-yrs"><thead><tr><th scope="col">Year</th><th scope="col">Lobbyists registered</th></tr></thead><tbody>${ys.map((y) => `<tr><td>${esc(y)}</td><td>${(+g.y[y]).toLocaleString()}</td></tr>`).join('')}</tbody></table>` +
        ((g.lob || []).length ? `<details class="lobby-people"><summary>The lobbyists (${g.lob.length})</summary>${g.lob.map(lobbyPerson).join('')}</details>` : '') + '</div>'; };
    return b.s.map(one).join('') +
      `<div class="nlrb-src">From the lobbyists registered each year with the City of Chicago Board of Ethics (Chicago Data Portal, Lobbyist Data – Lobbyists${LOBBY && LOBBY.years ? `, ${esc(LOBBY.years[0])} to ${esc(LOBBY.years[1])}` : ''}). Shown here: lobbyists this organization employs itself, who give this address as theirs, with their registrations as the City publishes them. Who a lobbying or law firm lobbies for (its clients) and what was lobbied on are in other City datasets, not yet on the map.${LOBBY && LOBBY.updated ? ` Added to the map ${esc(LOBBY.updated)}.` : ''}</div>`;
  }
  /* ---- State lobbying entities (data/slobby.json): organizations registered with the Illinois Secretary of State as lobbying
     entities (2022 on), joined where the organization registered a place's address under a name like the place's. Each:
     [entity ID, name, address registered at the place, phone, years registered, its latest address if it moved]. An entry
     whose only places are Data Axle or Mergent listings shows by the listing's name and address alone. */
  const slobSum = (s) => { const ents = s.flatMap((g) => g.ents || []); const years = [...new Set(ents.flatMap((e) => e[4] || []))].sort();
    return { s, ents, years, latest: years[years.length - 1] || '', first: years[0] || '' }; };
  function applySlob(rows) {
    if (!SLOB || !Array.isArray(SLOB.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    SLOB.sites.forEach((g) => {
      const ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
      if (ts.size) { ts.forEach((t) => { t._slob = slobSum([...(t._slob ? t._slob.s : []), g]); }); return; }
      if (!g.own || g.lat == null || !g.names) return;
      Object.values(g.names).forEach((nm, j) => {
        const k = g.key.split('-');
        const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1] + (j ? String.fromCharCode(97 + j) : ''), 'DOING BUSINESS AS NAME': nm, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
          'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood || '', LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
          'NAICS CODE': '', 'NAICS TITLE': '', 'NAICS 2-DIGIT': '', 'NAICS SECTOR': '', 'NAICS SOURCE': '', _own: 1, _ownName: nm || '', _source: 'slobby' };
        rec._slob = slobSum([g]); rows.push(rec); byId.set(idOf(rec), rec);
      });
    });
    return rows;
  }
  const slobAddr = (a) => titleCase(String(a || '')).replace(/\b(Il|In|Wi|Ny|Ca|Dc|Mo|Oh|Mi)\b(?= \d{5}|$)/, (m) => m.toUpperCase());
  function slobHtml(r) {
    const b = r._slob; if (!b) return '';
    return b.ents.map((e) => `<div class="lobby-person"><div><b>${esc(titleCaseName(e[1]))}</b> <span class="lobby-id">Entity ID ${esc(e[0])}</span></div>` +
      `<div class="lobby-reg">Registered for ${(e[4] || []).map((y) => `<span class="rec-date">${esc(y)}</span>`).join(', ')}</div>` +
      `<div>${esc(slobAddr(e[2]))}</div>` + (e[5] ? `<div class="muted">Latest address registered: ${esc(slobAddr(e[5]))}</div>` : '') +
      (e[3] ? `<div>Phone ${esc(e[3])}</div>` : '') + '</div>').join('') +
      `<div class="nlrb-src">From the Illinois Secretary of State's list of active lobbying entities: organizations registered to lobby State government, or that employ or hire lobbyists${SLOB && SLOB.years ? `, ${esc(SLOB.years[0])} to ${esc(SLOB.years[SLOB.years.length - 1])}` : ''}, joined where the organization registered this place's address under a name like the place's. <a href="https://apps.ilsos.gov/lobbyistsearch/" target="_blank" rel="noopener">Search the Secretary of State's lobbyist records ↗</a>${SLOB && SLOB.updated ? ` Added to the map ${esc(SLOB.updated)}.` : ''}</div>`;
  }
  /* ---- Campaign contributions: what organizations on the map gave to political committees, from the receipts the committees
     report. Two files of the same kind: Illinois political contributions (data/pol.json, from the State Board of Elections)
     and Federal campaign contributions (data/fedc.json, uploaded). Gifts from individuals are left out. An organization is
     joined to a place only when it gave from the place's address under a name like the place's. A place lists each committee
     it gave to once, with the total, the number of gifts and the first and last dates; each gift loads on request from the
     file's _rows.json. An entry whose only places are Data Axle or Mergent listings the visitor can't see shows by the
     listing's name and address alone. A committee's name and party may come apart from the file (see TEXT_SPLIT in
     admin/data.php). */
  const polMoney = (v) => '$' + (+v || 0).toLocaleString(undefined, { maximumFractionDigits: 2 });
  const polDay = (iso) => { const m = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? `${+m[2]}/${+m[3]}/${m[1]}` : ''; };
  const POL_KIND = { '1A': 'contribution', '2A': 'transfer', '5A': 'in-kind' };
  // the kind of committee, from its type as the file gives it: candidate, party, PAC or other
  const polClass = (t) => (/candidate|house|senate|presiden|governor/i.test(t || '') ? 'cand' : /party/i.test(t || '') ? 'party' : /political action|\bpac\b/i.test(t || '') ? 'pac' : 'other');
  function makeContrib(o) {
    const sum = (s) => { const by = new Map();
      s.forEach((g) => g.rc.forEach((c, i) => { const x = by.get(c[0]) || { id: c[0], name: c[1], type: c[2], party: c[3], total: 0, n: 0, first: c[6], last: c[7], parts: [] };
        x.total += +c[4] || 0; x.n += +c[5] || 0; if (c[6] < x.first) x.first = c[6]; if (c[7] > x.last) x.last = c[7]; x.parts.push([g.key, i]); by.set(c[0], x); }));
      const rc = [...by.values()].sort((a, b) => b.total - a.total), y = {};
      s.forEach((g) => Object.entries(g.y || {}).forEach(([k, v]) => { y[k] = (y[k] || 0) + v; }));
      return { s, rc, y, total: rc.reduce((k, c) => k + c.total, 0), n: rc.reduce((k, c) => k + c.n, 0), latest: rc.reduce((m, c) => (c.last > m ? c.last : m), ''), first: rc.reduce((m, c) => (!m || c.first < m ? c.first : m), '') }; };
    function apply(rows) {
      const F = o.data();
      if (!F || !Array.isArray(F.sites)) return rows;
      const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
      F.sites.forEach((g) => {
        const ts = new Set((g.match || []).map((k) => byId.get(k)).filter(Boolean));
        if (ts.size) { ts.forEach((t) => { t[o.prop] = sum([...(t[o.prop] ? t[o.prop].s : []), g]); }); return; }
        if (!g.own || g.lat == null || !g.names) return;
        Object.values(g.names).forEach((nm, j) => {
          const k = g.key.split('-');
          const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1] + (j ? String.fromCharCode(97 + j) : ''), 'DOING BUSINESS AS NAME': nm, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
            'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood || '', LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
            'NAICS CODE': '', 'NAICS TITLE': '', 'NAICS 2-DIGIT': '', 'NAICS SECTOR': '', 'NAICS SOURCE': '', _own: 1, _ownName: nm || '', _source: o.source };
          rec[o.prop] = sum([g]); rows.push(rec); byId.set(idOf(rec), rec);
        });
      });
      return rows;
    }
    let KEY = null;
    const src = (c) => { const F = o.data(); if (!KEY || KEY.n !== F) { KEY = new Map((F && F.sites || []).map((g) => [g.key, g])); KEY.n = F; } const p = c.parts[0], g = p && KEY.get(p[0]); return (g && g.rc[p[1]]) || []; };
    function html(r) {
      const b = r[o.prop], F = o.data(); if (!b) return '';
      b.rc.forEach((c) => { if (c.name == null) c.name = src(c)[1] ?? null; if (c.party == null) c.party = src(c)[3] ?? null; });
      const donors = [...new Set(b.s.flatMap((g) => [g.donor, ...(g.also || [])]))].slice(0, 6);
      const row = (c) => `<details class="pol-rc" data-polk="${o.key}" data-pol="${esc(JSON.stringify(c.parts))}"><summary><b>${esc(c.name || '')}</b> <span class="pol-type">${esc([/^political action/i.test(c.type || '') ? 'PAC' : c.type, c.party && c.party !== 'Nonpartisan' ? c.party : ''].filter(Boolean).join(', '))}</span>` +
        `<span class="pol-amt">${polMoney(c.total)}</span><div class="pol-meta">${c.n.toLocaleString()} gift${c.n === 1 ? '' : 's'}, ${c.first === c.last ? esc(polDay(c.first)) : `${esc(polDay(c.first))} to ${esc(polDay(c.last))}`}</div></summary><div class="pol-gifts" aria-live="polite"></div></details>`;
      const cand = b.rc.filter((c) => polClass(c.type) === 'cand'), other = b.rc.filter((c) => polClass(c.type) !== 'cand');
      const tot = (l) => polMoney(l.reduce((k, c) => k + c.total, 0));
      return `<div class="pol-who">${o.who || 'Given as'} ${donors.map((d) => `<b>${esc(d)}</b>`).join('; ')}</div>` +
        (cand.length ? `<div class="pol-h">Candidates (${cand.length.toLocaleString()}, ${tot(cand)})</div>` + cand.map(row).join('') : '') +
        (other.length ? `<div class="pol-h">Party, PAC and other committees (${other.length.toLocaleString()}, ${tot(other)})</div>` + other.map(row).join('') : '') +
        `<div class="nlrb-src">${o.about}${F && F.range ? `, ${esc(polDay(F.range[0]))} to ${esc(polDay(F.range[1]))}` : ''}, ${o.joined || (F && F.joined) || "joined where the organization gave this place's address under a name like the place's"}. Each committee is listed once, with the total; click it for each gift. ${o.people ? '' : 'Gifts from individuals are not included. '}${o.link}${F && F.updated ? ` Added to the map ${esc(F.updated)}.` : ''}</div>`;
    }
    let ROWS = null;
    const rows = () => { const F = o.data(); if (!ROWS) ROWS = fetch(o.rows + (F && F.updated ? '?v=' + encodeURIComponent(F.updated) : ''), { cache: 'no-cache' }).then((x) => (x.ok ? x.json() : null)).catch(() => null); return ROWS; };
    return { sum, apply, html, rows, reset: () => { ROWS = null; } };
  }
  const POLK = makeContrib({ key: 'pol', prop: '_pol', source: 'pol', data: () => POL, rows: 'data/pol_rows.json',
    about: 'From the reports Illinois political committees file with the State Board of Elections: contributions, transfers and in-kind gifts they received from this organization',
    link: '<a href="https://www.elections.il.gov/CampaignDisclosure/ContributionSearchByAllContributions.aspx" target="_blank" rel="noopener">Search the State Board of Elections ↗</a>' });
  const FEDK = makeContrib({ key: 'fedc', prop: '_fedc', source: 'fedc', data: () => FEDC, rows: 'data/fedc_rows.json',
    about: 'From the receipts federal political committees report to the Federal Election Commission: gifts they received from this organization',
    link: '<a href="https://www.fec.gov/data/receipts/" target="_blank" rel="noopener">Search the Federal Election Commission ↗</a>' });
  // gifts from people, by the employer they list (fedc.json "emp"): the same, with each gift's donor and occupation
  let FEDE_V = null;
  const fedEmp = () => { if (!FEDC || !Array.isArray(FEDC.emp) || !FEDC.emp.length) return null; if (!FEDE_V || FEDE_V.of !== FEDC) FEDE_V = { of: FEDC, sites: FEDC.emp, range: FEDC.range, updated: FEDC.updated }; return FEDE_V; };
  const FEDE = makeContrib({ key: 'fede', prop: '_fede', source: 'fedc', data: fedEmp, rows: 'data/fedc_rows.json', people: true, who: 'Employer as the donors list it:',
    about: 'From the receipts federal political committees report to the Federal Election Commission: gifts from people who list this place as their employer',
    joined: "joined where the employer's name is this place's and no other place's on the map (the FEC gives the employer's name only, not where the person works)",
    link: '<a href="https://www.fec.gov/data/receipts/individual-contributions/" target="_blank" rel="noopener">Search the Federal Election Commission ↗</a>' });
  // gifts from owners and officers of the place (fedc.json "ownr"): by the City's Business Owners data
  let FEDO_V = null;
  const fedOwn = () => { if (!FEDC || !Array.isArray(FEDC.ownr) || !FEDC.ownr.length) return null; if (!FEDO_V || FEDO_V.of !== FEDC) FEDO_V = { of: FEDC, sites: FEDC.ownr, range: FEDC.range, updated: FEDC.updated }; return FEDO_V; };
  const FEDO = makeContrib({ key: 'fedo', prop: '_fedo', source: 'fedc', data: fedOwn, rows: 'data/fedc_rows.json', people: true, who: 'Owners and officers who gave:',
    about: "From the receipts federal political committees report to the Federal Election Commission: gifts from people with the name of one of this business's owners or officers (the City's Business Owners data)",
    joined: "joined where the donor's first and last name (and middle initial, where both give one) is an owner's or officer's of this business, the donor gives an Illinois address, and no business at another address has an owner by that name (a match of names, not a confirmed identity)",
    link: '<a href="https://www.fec.gov/data/receipts/individual-contributions/" target="_blank" rel="noopener">Search the Federal Election Commission ↗</a>' });
  const fedoSum = FEDO.sum, applyFedo = FEDO.apply, fedoHtml = FEDO.html;
  const polSum = POLK.sum, applyPol = POLK.apply, polHtml = POLK.html;
  const fedSum = FEDK.sum, applyFed = FEDK.apply, fedHtml = FEDK.html;
  const fedeSum = FEDE.sum, applyFede = FEDE.apply, fedeHtml = FEDE.html;
  document.addEventListener('toggle', async (e) => {
    const d = e.target; if (!d.matches || !d.matches('details.pol-rc') || !d.open) return;
    const box = d.querySelector('.pol-gifts'); if (box.dataset.done) return;
    const K = d.dataset.polk === 'fedc' ? FEDK : d.dataset.polk === 'fede' ? FEDE : d.dataset.polk === 'fedo' ? FEDO : POLK;
    box.textContent = 'Loading…';
    const all = await K.rows(); let parts = []; try { parts = JSON.parse(d.dataset.pol); } catch (er) { /* */ }
    const gifts = parts.flatMap(([k, i]) => (all && all.sites && all.sites[k] && all.sites[k][i]) || []).sort((a, b) => b[0].localeCompare(a[0]));
    if (!gifts.length) { K.reset(); box.textContent = "Couldn't load the gifts. Close this and open it again to try once more."; return; }
    const who = gifts.some((x) => x[3]);   // gifts from people: the donor and occupation as the FEC lists them
    box.innerHTML = `<table class="pol-tbl"><thead><tr><th scope="col">Received</th><th scope="col">Amount</th>${who ? '<th scope="col">Donor</th><th scope="col">Occupation</th>' : '<th scope="col">Kind</th>'}</tr></thead><tbody>${gifts.map(([dt, amt, k, nm, occ]) => `<tr><td>${esc(polDay(dt))}</td><td>${polMoney(amt)}</td>${who ? `<td>${esc(titleCaseName(nm || ''))}</td><td>${esc(titleCase(occ || ''))}</td>` : `<td>${esc(POL_KIND[k] || k)}</td>`}</tr>`).join('')}</tbody></table>`;
    box.dataset.done = '1';
  }, true);
  const itaRate = (cases, hours) => (hours > 0 ? (cases * 200000 / hours) : null);
  const itaN = (n, one, many) => `${(+n || 0).toLocaleString()} ${(+n || 0) === 1 ? one : (many || one + 's')}`;
  function itaHtml(r) {
    const g = r._ita; if (!g) return '';
    const yrs = g.y.map((x) => x[0]), first = Math.min(...yrs), last = Math.max(...yrs);
    const row = (x) => { const [y, emp, hrs, dafw, djtr, oth, dth] = x, cases = (+dafw || 0) + (+djtr || 0) + (+oth || 0), tr = itaRate(cases, +hrs), dart = itaRate((+dafw || 0) + (+djtr || 0), +hrs);
      const part = itaPart(y);
      return `<details class="ita-yr" data-ita-id="${esc(x[9])}"><summary><b>${y}</b>${part ? ` <span class="ita-part">filed through ${esc(part)}</span>` : ''} · ${itaN(emp, 'employee')}${dth ? ` · <span class="os-v os-v-W">${itaN(dth, 'death')}</span>` : ''} · ${cases ? `${itaN(cases, 'recordable case')}${dafw ? ` (${(+dafw).toLocaleString()} with days away)` : ''}` : 'no recordable cases'}${tr != null && cases ? ` · rate ${tr.toFixed(1)}` : ''}${dart != null && dafw + djtr ? `, DART ${dart.toFixed(1)}` : ''}${+x[10] ? ` · <span class="ita-cn">${itaN(x[10], 'case detail')}</span>` : ''}</summary>${+x[10] ? itaCasesBox(x[9], x[10]) : ''}<div class="ita-cols" aria-live="polite"></div></details>`; };
    const xrow = (x) => `<details class="ita-yr ita-yr-x"><summary><b>${x[0]}</b> · <span class="ita-cn">${itaN(x[2], 'case detail')}</span> <span class="muted">(this year's summary isn't in the data)</span></summary>${itaCasesBox(x[1], x[2])}</details>`;
    const ys = g.y;
    return `<div class="cc-sum"><b>${g.years} year${g.years > 1 ? 's' : ''} of reports</b>${first !== last ? ` (${first}–${last})` : ` (${last})`}. In all: ${g.deaths ? `<b>${itaN(g.deaths, 'death')}</b>, ` : ''}${itaN(g.dafw, 'case')} with days away from work, ${(+g.djtr).toLocaleString()} with job transfer or restriction, ${(+g.other).toLocaleString()} other recordable.</div>` +
      `<div class="cc-meta muted">Click a year for everything in that report${g.details ? `, and its case details for each injury or illness (${g.details.toLocaleString()} in all, 2023 on)` : ''}.</div>` +
      (g.xc || []).map(xrow).join('') + ys.slice(0, 6).map(row).join('') + (ys.length > 6 ? `<details class="cc-more"><summary>Show ${ys.length - 6} more report${ys.length > 7 ? 's' : ''}</summary>${ys.slice(6).map(row).join('')}</details>` : '') +
      `<div class="nlrb-src">From the summaries of work-related injuries and illnesses (OSHA Form 300A) that employers file each year through OSHA's Injury Tracking Application: establishments with 250 or more employees, and those with 20 to 249 in certain industries.${g.details ? ' Case details, for 2023 to 2025: the injury and illness log and incident reports (OSHA Forms 300 and 301) that establishments with 100 or more employees in certain high-hazard industries must also file, as OSHA publishes them, without names; 2025 has those filed so far.' : ''} ${ITA && ITA.years ? Object.keys(ITA.years).filter((y) => !itaPart(y)).sort().join(', ').replace(/^(\d{4}).*(\d{4})$/, '$1–$2') + ' are complete' : ''}${ITA && Object.keys(ITA.years || {}).some(itaPart) ? `; ${Object.keys(ITA.years).filter(itaPart).map((y) => `${y} has the reports filed through ${itaPart(y)}`).join(', ')}` : ''}. The rate is the recordable cases per 100 full-time workers, and DART the cases with days away, job transfer or restriction, worked out by the map from the hours reported.${ITA && ITA.updated ? ` Added to the map ${esc(ITA.updated)}.` : ''}</div>`;
  }
  // every column of a report, by the names in OSHA's data dictionary; codes with their meaning
  const ITA_COL = { id: 'Report ID', establishment_name: 'Establishment name', establishment_id: 'Establishment ID', ein: 'Employer Identification Number (EIN)', company_name: 'Company name',
    street_address: 'Street address', city: 'City', state: 'State', zip_code: 'ZIP code', naics_code: 'NAICS code', naics_year: 'NAICS version', industry_description: 'Industry description',
    establishment_type: 'Establishment type', size: 'Size', annual_average_employees: 'Annual average number of employees', total_hours_worked: 'Total hours worked by all employees',
    no_injuries_illnesses: 'Any injuries or illnesses', total_deaths: 'Deaths', total_dafw_cases: 'Cases with days away from work', total_djtr_cases: 'Cases with job transfer or restriction',
    total_other_cases: 'Other recordable cases', total_dafw_days: 'Days away from work', total_djtr_days: 'Days of job transfer or restriction', total_injuries: 'Injuries',
    total_skin_disorders: 'Skin disorders', total_respiratory_conditions: 'Respiratory conditions', total_poisonings: 'Poisonings', total_hearing_loss: 'Hearing loss', total_other_illnesses: 'All other illnesses',
    change_reason: 'Reason for a change', created_timestamp: 'Created', date_submitted: 'Date submitted', year_filing_for: 'Year reported' };
  const ITA_CODE = { establishment_type: { 1: 'private industry', 2: 'state government', 3: 'local government' },
    size: { 1: 'fewer than 20 employees', 2: '20 to 249 employees', 21: '20 to 99 employees', 22: '100 to 249 employees', 3: '250 or more employees' },
    no_injuries_illnesses: { 1: 'yes, the establishment had injuries or illnesses', 2: 'no injuries or illnesses' } };
  let ITA_ROWS = null;
  /* ---- Case details (OSHA Forms 300 and 301, filed through the Injury Tracking Application for 2023 on by establishments
     with 100 or more employees in certain industries): each recordable case, with the job, what happened, the injury or
     illness, its outcome and days, and OSHA's coding of it. Narratives are as OSHA publishes them, with its redactions. */
  const ITAC_COL = { case_number: 'Case number', date_of_incident: 'Date of injury or illness', incident_outcome: 'Outcome', dafw_num_away: 'Days away from work', djtr_num_tr: 'Days of job transfer or restriction',
    type_of_incident: 'Type', time_started_work: 'Time the employee began work', time_of_incident: 'Time of the event', time_unknown: 'Time unknown', date_of_death: 'Date of death',
    job_description: 'Job title', soc_code: 'Occupation code (SOC)', soc_description: 'Occupation (SOC, coded by NIOSH)', soc_probability: 'Occupation coding probability',
    new_incident_location: 'Where the event occurred', new_nar_before_incident: 'What the employee was doing just before', new_nar_what_happened: 'What happened', new_nar_injury_illness: 'The injury or illness, and the part of the body',
    new_nar_object_substance: 'What object or substance directly harmed the employee', new_incident_description: 'Description of the injury or illness',
    nature_title_pred: 'Nature (OIICS, predicted)', part_title_pred: 'Part of body (OIICS, predicted)', event_title_pred: 'Event or exposure (OIICS, predicted)', source_title_pred: 'Source (OIICS, predicted)', sec_source_title_pred: 'Secondary source (OIICS, predicted)',
    unexpected_naics_soc_combo: 'Unexpected industry and occupation', date_submitted: 'Submitted', id: 'Case ID' };
  const ITAC_CODE = { incident_outcome: { 1: 'death', 2: 'days away from work', 3: 'job transfer or restriction', 4: 'other recordable case' },
    type_of_incident: { 1: 'injury', 2: 'skin disorder', 3: 'respiratory condition', 4: 'poisoning', 5: 'hearing loss', 6: 'all other illnesses' }, time_unknown: { 0: 'no', 1: 'yes' } };
  const itaCasesBox = (id, n) => `<details class="ita-cs" data-ita-cs="${esc(id)}"><summary>Case details (${(+n).toLocaleString()})</summary><div class="ita-cs-list" aria-live="polite"></div></details>`;
  let ITA_CASES = null;
  document.addEventListener('toggle', async (e) => {
    const d = e.target; if (!d.matches || !d.matches('details.ita-cs') || !d.open) return;
    const box = d.querySelector('.ita-cs-list'); if (box.dataset.done) return;
    box.textContent = 'Loading…';
    if (!ITA_CASES) ITA_CASES = fetch('data/ita_cases.json' + (ITA && ITA.updated ? '?v=' + encodeURIComponent(ITA.updated) + 'c' : ''), { cache: 'no-cache' }).then((x) => (x.ok ? x.json() : null)).catch(() => null);
    const all = await ITA_CASES, list = all && all.rows ? all.rows[d.dataset.itaCs] : null;
    if (!list) { ITA_CASES = null; box.textContent = "Couldn't load the case details. Close them and open them again to try once more."; return; }
    const ix = (c) => all.cols.indexOf(c);
    const day = (v) => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? `${+m[2]}/${+m[3]}/${m[1]}` : String(v || ''); };
    box.innerHTML = list.map((v) => {
      const out = +v[ix('incident_outcome')], days = out === 2 ? v[ix('dafw_num_away')] : out === 3 ? v[ix('djtr_num_tr')] : '';
      const what = v[ix('new_incident_description')] || v[ix('new_nar_injury_illness')] || '';
      return `<details class="ita-case"><summary><b>${esc(day(v[ix('date_of_incident')]) || 'Date not given')}</b>${v[ix('job_description')] ? ` · ${esc(v[ix('job_description')])}` : ''} · <span class="ita-out ita-out-${out || 0}">${esc((ITAC_CODE.incident_outcome[out] || 'outcome not given'))}${+days ? `, ${(+days).toLocaleString()} day${+days === 1 ? '' : 's'}` : ''}</span>${what ? `<div class="ita-case-what">${esc(what.length > 140 ? what.slice(0, 137) + '…' : what)}</div>` : ''}</summary>` +
        `<table class="ita-table"><tbody>${all.cols.map((c, i) => { const x = v[i]; if (x === '' || x == null) return '';
          const code = ITAC_CODE[c] ? ITAC_CODE[c][x] : ''; const shown = /date_/.test(c) ? day(x) : typeof x === 'number' ? x.toLocaleString() : String(x);
          return `<tr><th scope="row">${esc(ITAC_COL[c] || c)}</th><td>${esc(shown)}${code ? ` <span class="muted">(${esc(code)})</span>` : ''}</td></tr>`; }).join('')}</tbody></table></details>`; }).join('') +
      '<div class="cc-meta muted">Narratives as OSHA publishes them, with its redactions. The OIICS codes and the occupation (SOC) are coded by machine (NIOSH and OSHA), not by the employer.</div>';
    box.dataset.done = '1';
    document.dispatchEvent(new Event('gl:popup-resized'));
  }, true);
  document.addEventListener('toggle', async (e) => {
    const d = e.target; if (!d.matches || !d.matches('details.ita-yr') || !d.open) return;
    const box = d.querySelector(':scope > .ita-cols'); if (!box || box.dataset.done) return;
    box.textContent = 'Loading…';
    if (!ITA_ROWS) ITA_ROWS = fetch('data/ita_rows.json' + (ITA && ITA.updated ? '?v=' + encodeURIComponent(ITA.updated) : ''), { cache: 'no-cache' }).then((x) => (x.ok ? x.json() : null)).catch(() => null);
    const all = await ITA_ROWS;
    const v = all && all.rows ? all.rows[d.dataset.itaId] : null;
    if (!v) { ITA_ROWS = null; box.textContent = "Couldn't load this report. Close it and open it again to try once more."; return; }
    box.dataset.done = '1';
    box.innerHTML = `<table class="ita-table"><tbody>${all.cols.map((c, i) => { const x = v[i], code = ITA_CODE[c] && x !== '' && x != null ? ITA_CODE[c][x] : '';
      const shown = x === '' || x == null ? '<span class="muted">(blank)</span>' : esc(typeof x === 'number' ? x.toLocaleString() : String(x)) + (code ? ` <span class="muted">(${esc(code)})</span>` : '');
      return `<tr><th scope="row">${esc(ITA_COL[c] || c)}<span class="ita-key">${esc(c)}</span></th><td>${shown}</td></tr>`; }).join('')}</tbody></table>`;
    document.dispatchEvent(new Event('gl:popup-resized'));
  }, true);
  /* OSHA's own pages number inspections differently from the Labor Department's enforcement data the map uses (inspection
     349278341 in the data is activity 1927834 on osha.gov), so a direct link can't be made. The button opens OSHA's
     establishment search for the name, in Illinois, on the day the inspection opened: the inspection is in the results. */
  function oshaFindUrl(i) {
    const [y, m, d] = String(i.d || '').split('-');
    const name = String(i.e || '').replace(/[^A-Za-z0-9& ]/g, ' ').split(/\s+/).filter((w) => w && !/^(inc|llc|co|corp|corporation|company|the|ltd|lp|dba)$/i.test(w)).slice(0, 2).join(' ');
    const q = { p_logger: 1, establishment: name, State: 'IL', officetype: 'all', Office: 'all', sitezip: '', p_case: 'all', p_violations_exist: 'all' };
    if (y && m && d) Object.assign(q, { startmonth: m, startday: d, startyear: y, endmonth: m, endday: d, endyear: y });
    return 'https://www.osha.gov/ords/imis/establishment.search?' + Object.entries(q).map(([k, v]) => k + '=' + encodeURIComponent(v)).join('&');
  }
  // ---- OSHA inspections (data/osha.json; citations load on request from data/osha_citations.json). An inspection at a
  //      fixed workplace joins the record it matches, or one at the same address under a similar name, or the workplace is
  //      added from OSHA's record. An inspection at a construction site joins a record only when the inspected employer is
  //      the business at that address; otherwise it stays with the site, shown as a construction-site marker of its own.
  const OSHA_TYPE = { A: 'Accident', B: 'Complaint', C: 'Referral', D: 'Monitoring', E: 'Variance', F: 'Follow-up', G: 'Unprogrammed, related', H: 'Planned', I: 'Programmed, related', J: 'Unprogrammed, other', K: 'Programmed, other', L: 'Other' };
  const OSHA_SCOPE = { A: 'complete inspection', B: 'partial inspection', C: 'records only', D: 'no inspection made' };
  const OSHA_VIOL = { W: 'willful', R: 'repeat', S: 'serious', O: 'other-than-serious', U: 'unclassified' };
  const OSHA_GOV = { B: 'local government employer', C: 'state government employer', D: 'federal government employer' };
  const OSHA_STD = { '1903.19': 'Abatement verification', '1904.29': 'Injury and illness recordkeeping forms', '1904.32': 'Annual summary of injuries and illnesses', '1904.39': 'Reporting fatalities, hospitalizations, amputations and losses of an eye', '1904.40': 'Providing records to government representatives', '1904.41': 'Electronic submission of injury and illness records',
    '1910.36': 'Exit routes: design and construction', '1910.37': 'Exit routes: maintenance, safeguards and operation', '1910.38': 'Emergency action plans', '1910.39': 'Fire prevention plans', '1910.94': 'Ventilation', '1910.95': 'Occupational noise exposure', '1910.101': 'Compressed gases', '1910.106': 'Flammable liquids', '1910.107': 'Spray finishing with flammable materials', '1910.110': 'Liquefied petroleum gases', '1910.119': 'Process safety management of highly hazardous chemicals', '1910.120': 'Hazardous waste operations and emergency response',
    '1910.132': 'Personal protective equipment: general requirements', '1910.133': 'Eye and face protection', '1910.134': 'Respiratory protection', '1910.135': 'Head protection', '1910.136': 'Foot protection', '1910.138': 'Hand protection', '1910.141': 'Sanitation', '1910.144': 'Safety color code for physical hazards', '1910.145': 'Accident prevention signs and tags', '1910.146': 'Permit-required confined spaces', '1910.147': 'Control of hazardous energy (lockout/tagout)', '1910.151': 'Medical services and first aid', '1910.157': 'Portable fire extinguishers',
    '1910.176': 'Materials handling and storage', '1910.178': 'Powered industrial trucks (forklifts)', '1910.179': 'Overhead and gantry cranes', '1910.184': 'Slings', '1910.212': 'Machine guarding: general requirements', '1910.213': 'Woodworking machinery', '1910.215': 'Abrasive wheel machinery', '1910.217': 'Mechanical power presses', '1910.219': 'Mechanical power-transmission apparatus', '1910.242': 'Hand and portable powered tools', '1910.243': 'Guarding of portable powered tools', '1910.252': 'Welding, cutting and brazing: general requirements', '1910.253': 'Oxygen-fuel gas welding and cutting', '1910.254': 'Arc welding and cutting',
    '1910.303': 'Electrical: general requirements', '1910.304': 'Electrical wiring design and protection', '1910.305': 'Electrical wiring methods and equipment', '1910.332': 'Electrical safety training', '1910.333': 'Electrical safety work practices', '1910.334': 'Use of electrical equipment', '1910.335': 'Electrical safeguards for personnel',
    '1910.1000': 'Air contaminants', '1910.1001': 'Asbestos', '1910.1025': 'Lead', '1910.1026': 'Chromium (VI)', '1910.1027': 'Cadmium', '1910.1028': 'Benzene', '1910.1030': 'Bloodborne pathogens', '1910.1048': 'Formaldehyde', '1910.1052': 'Methylene chloride', '1910.1053': 'Respirable crystalline silica', '1910.1200': 'Hazard communication', '1910.1450': 'Hazardous chemicals in laboratories',
    '1926.20': 'Construction: general safety and health provisions', '1926.21': 'Construction safety training and education', '1926.25': 'Housekeeping', '1926.28': 'Personal protective equipment', '1926.50': 'Medical services and first aid', '1926.55': 'Gases, vapors, fumes, dusts and mists', '1926.59': 'Hazard communication', '1926.62': 'Lead', '1926.95': 'Personal protective equipment: criteria', '1926.100': 'Head protection', '1926.102': 'Eye and face protection', '1926.150': 'Fire protection', '1926.152': 'Flammable liquids', '1926.200': 'Accident prevention signs and tags', '1926.300': 'Tools: general requirements', '1926.302': 'Power-operated hand tools', '1926.304': 'Woodworking tools',
    '1926.403': 'Electrical: general requirements', '1926.404': 'Electrical wiring design and protection', '1926.405': 'Electrical wiring methods and equipment', '1926.416': 'Electrical safety work practices', '1926.451': 'Scaffolds: general requirements', '1926.452': 'Scaffolds: specific types', '1926.453': 'Aerial lifts', '1926.454': 'Scaffold training', '1926.501': 'Duty to have fall protection', '1926.502': 'Fall protection systems', '1926.503': 'Fall protection training',
    '1926.651': 'Excavations: specific requirements', '1926.652': 'Excavations: protective systems', '1926.701': 'Concrete and masonry: general requirements', '1926.760': 'Steel erection: fall protection', '1926.1052': 'Stairways', '1926.1053': 'Ladders', '1926.1060': 'Stairway and ladder training', '1926.1101': 'Asbestos', '1926.1127': 'Cadmium', '1926.1153': 'Respirable crystalline silica' };
  const oshaStd = (s) => { if (s === '5(a)(1)') return 'General Duty Clause, OSH Act section 5(a)(1)'; const k = s.split('(')[0]; return OSHA_STD[k] ? `${OSHA_STD[k]} (29 CFR ${s})` : `29 CFR ${s}`; };
  const OSHA_ORDER = 'WRSOU';
  const oshaWorst = (ins) => { const s = new Set(); ins.forEach((i) => Object.keys(i.v || {}).forEach((k) => s.add(k))); return [...OSHA_ORDER].find((k) => s.has(k)) || ''; };
  const oshaSum = (ins) => ({ insp: ins, latest: ins.reduce((m, i) => (i.d > m ? i.d : m), ''), worst: oshaWorst(ins), pen: ins.reduce((n, i) => n + (i.p || 0), 0) });
  function applyOsha(rows) {
    if (!OSHA || !Array.isArray(OSHA.sites)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const byAddr = new Map(); rows.forEach((r) => { const k = addrKey(r.ADDRESS); if (k) { if (!byAddr.has(k)) byAddr.set(k, []); byAddr.get(k).push(r); } });
    const words = (s) => new Set(normName(s).split(' ').filter((w) => w.length > 2));
    const like = (a, b) => { const A = words(a), B = words(b); let n = 0; A.forEach((w) => { if (B.has(w)) n++; }); return n && n / Math.min(A.size, B.size) >= 0.5; };
    const here = (g, names) => (byAddr.get(addrKey(g.address)) || []).find((r) => !r._inactive && !r._site && names.some((n) => like(n, nameOf(r)) || like(n, r['LEGAL NAME'] || '')));
    const join = (t, ins) => { t._osha = oshaSum([...(t._osha ? t._osha.insp : []), ...ins].sort((a, b) => b.d.localeCompare(a.d))); };
    const add = (g, rec) => { rows.push(rec); byId.set(g.key, rec); const ak = addrKey(g.address); if (ak) { if (!byAddr.has(ak)) byAddr.set(ak, []); byAddr.get(ak).push(rec); } };
    const base = (g, name, n) => { const k = g.key.split('-');
      return { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1], 'DOING BUSINESS AS NAME': name, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
        'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood, LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? "From OSHA's inspection record" : '', _source: 'osha', _naicsVersion: '2022' }; };
    OSHA.sites.forEach((g) => {
      if (g.site) {   // a construction site: an inspection joins a business here only when the employer inspected is that business
        const left = [];
        g.insp.forEach((i) => { const t = i.e && here(g, [i.e]); if (t) join(t, [i]); else left.push(i); });
        if (!left.length) return;
        const rec = base(g, 'Construction site', { code: '23', title: 'Construction', sector: 'Construction' });
        rec._site = true; rec._osha = oshaSum(left); add(g, rec); return;
      }
      let t = g.match && byId.get(g.match);
      if (!t && !g.match) t = here(g, [g.name, ...g.insp.map((i) => i.e)].filter(Boolean));
      if (t) { join(t, g.insp); return; }
      if (!g.name) return;
      const rec = base(g, g.name, g.naics || {});
      rec._osha = oshaSum(g.insp);
      // (not in Cicero: the test is for a City-licensed business at the address, and Cicero is outside the City)
      if (!g.active && String(g.city || g.caName || '').toUpperCase() !== 'CICERO') rec._inactive = { reason: 'not_seen', closed: isoMd(g.latest), note: "Its latest OSHA inspection is more than 10 years old, and no City-licensed business at that address has a similar name; it may have closed or moved.", osha: true };
      add(g, rec);
    });
    return rows;
  }
  function oshaHtml(r) {
    const g = r._osha; if (!g) return '';
    const nm = normName(nameOf(r)), vc = {}; let nc = 0;
    g.insp.forEach((i) => Object.entries(i.v || {}).forEach(([k, n]) => { vc[k] = (vc[k] || 0) + n; nc += n; }));
    const vtxt = (v) => [...OSHA_ORDER].filter((k) => v[k]).map((k) => `${v[k]} ${OSHA_VIOL[k]}`).join(', ');
    const row = (i) => { const n = Object.values(i.v || {}).reduce((a, b) => a + b, 0);
      return `<div class="cc-row os-row" data-os-nr="${esc(i.n)}">
        <div class="cc-head"><b>${esc(isoMdy(i.d))}</b> · ${esc(OSHA_TYPE[i.t] || 'Other (OSHA code ' + i.t + ')')} · ${i.k === 'H' ? 'health' : 'safety'}, ${esc(OSHA_SCOPE[i.s] || '')}</div>
        ${r._site || (i.e && normName(i.e) !== nm) || i.pw ? `<div class="cc-meta">Employer inspected: ${i.pw ? "<i>name withheld (a person's name)</i>" : esc(i.e)}</div>` : ''}
        <div class="cc-meta">${n ? `<span class="os-v os-v-${[...OSHA_ORDER].find((k) => (i.v || {})[k])}">${n} citation${n > 1 ? 's' : ''}</span>: ${esc(vtxt(i.v))}` : 'No citations'}${i.p ? ` · ${money(i.p)} in penalties${i.ip ? ` (first proposed ${money(i.ip)})` : ''}` : (i.ip ? ` · no penalty (first proposed ${money(i.ip)})` : '')}</div>
        ${[i.u ? 'union workplace' : '', OSHA_GOV[i.g] || '', i.c ? '' : 'case still open'].filter(Boolean).length ? `<div class="cc-meta">${[i.u ? 'Union workplace' : '', OSHA_GOV[i.g] ? 'A ' + OSHA_GOV[i.g] : '', i.c ? '' : 'Case still open'].filter(Boolean).map(esc).join(' · ')}</div>` : ''}
        <div class="fi-btns">${n ? '<button type="button" class="ce-small" data-os-cit>Show the citations</button>' : ''}<a class="ce-small os-link" href="${oshaFindUrl(i)}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer" title="Opens OSHA's establishment search for this inspection's day: click its activity number there for OSHA's full record">OSHA's record ↗</a></div>
        <div class="os-cits"></div></div>`; };
    const ins = g.insp;
    return `<div class="cc-sum"><b>${ins.length} inspection${ins.length > 1 ? 's' : ''}</b> since 2007, latest ${esc(isoMdy(g.latest))}${nc ? `; ${nc} citation${nc > 1 ? 's' : ''} (${esc(vtxt(vc))})` : '; no citations'}${g.pen ? `; ${money(g.pen)} in penalties` : ''}.</div>` +
      ins.slice(0, 5).map(row).join('') + (ins.length > 5 ? `<details class="cc-more"><summary>Show ${ins.length - 5} more inspection${ins.length > 6 ? 's' : ''}</summary>${ins.slice(5).map(row).join('')}</details>` : '') +
      `<div class="nlrb-src">From the U.S. Department of Labor's OSHA enforcement data (inspections opened since 1/1/2007 and the citations issued)${OSHA && OSHA.updated ? `, added to the map ${esc(OSHA.updated)}` : ''}.${r._site ? ' Inspections at a construction site are of the contractors working there, not of the property.' : ''} Penalties are the current amounts, after any settlement or appeal.</div>`;
  }
  let OSHA_CITS = null;
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-os-cit]'); if (!b) return;
    const box = b.closest('.os-row'), out = box.querySelector('.os-cits');
    if (out.innerHTML) { out.innerHTML = ''; b.textContent = 'Show the citations'; document.dispatchEvent(new Event('gl:popup-resized')); return; }
    b.disabled = true; b.textContent = 'Loading…';
    if (!OSHA_CITS) OSHA_CITS = fetch('data/osha_citations.json' + (OSHA && OSHA.updated ? '?v=' + encodeURIComponent(OSHA.updated) : ''), { cache: 'no-cache' }).then((x) => (x.ok ? x.json() : null)).catch(() => null);
    const all = await OSHA_CITS; b.disabled = false;
    if (!all) { OSHA_CITS = null; b.textContent = "Couldn't load the citations. Try again"; return; }
    const cs = (all.citations || {})[box.dataset.osNr] || [];
    out.innerHTML = cs.length ? `<table class="fi-tbl os-tbl"><thead><tr><th>Standard</th><th>Type</th><th title="Current penalty">Penalty</th><th title="Workers exposed">Exp.</th></tr></thead><tbody>${cs.map((c) =>
      `<tr><td>${esc(oshaStd(c[0]))}</td><td class="os-v os-v-${esc(c[1])}">${esc(OSHA_VIOL[c[1]] || c[1])}</td><td>${c[3] ? money(c[3]) : (c[4] ? '<span title="First proposed ' + esc(money(c[4])) + '">$0</span>' : '—')}</td><td>${c[5] || ''}</td></tr>`).join('')}</tbody></table>
      <div class="cc-meta">Penalties grouped under one citation are listed with its first item.</div>` : '<div class="cc-meta">No citation details recorded.</div>';
    b.textContent = 'Hide the citations';
    document.dispatchEvent(new Event('gl:popup-resized'));
  });
  // ---- Neighborhood Opportunity Fund grants (data/nof.json): a grant joins the record it matches. One outside Greater
  //      Lawndale (or with no match) is also looked for in the browser at the same address under a similar name, so it
  //      finds a business the license update has added there; failing that, the workplace is added from the grant record.
  // ---- TIF Works workforce training grants (data/tifworks.json): joined like the Neighborhood Opportunity Fund grants
  function applyTifWorks(rows) {
    if (!TIFWORKS || !Array.isArray(TIFWORKS.projects)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const byAddr = new Map(); rows.forEach((r) => { const k = addrKey(r.ADDRESS); if (k) { if (!byAddr.has(k)) byAddr.set(k, []); byAddr.get(k).push(r); } });
    const words = (s) => new Set(normName(s).split(' ').filter((w) => w.length > 2));
    const like = (a, b) => { const A = words(a), B = words(b); let n = 0; A.forEach((w) => { if (B.has(w)) n++; }); return n && n / Math.min(A.size, B.size) >= 0.5; };
    const join = (t, g) => { t._tw = t._tw ? { projects: [...t._tw.projects, ...g.projects], total: t._tw.total + g.total, latest: g.latest > t._tw.latest ? g.latest : t._tw.latest } : g; };
    TIFWORKS.projects.forEach((g) => {
      let t = g.match && byId.get(g.match);
      if (!t && !g.match) {   // same address, similar name (the grant's project or applicant name)
        const names = [g.name, ...g.projects.map((p) => p.name)].filter(Boolean);
        t = (byAddr.get(addrKey(g.address)) || []).find((r) => !r._inactive && names.some((n) => like(n, nameOf(r)) || like(n, r['LEGAL NAME'] || '')));
      }
      if (!t && g.atAddr) t = firstAt(byAddr.get(addrKey(g.address)));
      if (t) { join(t, g); return; }
      if (!g.name || g.atAddr) return;
      const n = g.naics || {}, k = g.key.split('-');
      const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1], 'DOING BUSINESS AS NAME': g.name, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
        'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood, LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'Estimated by the map team from the sector the City lists' : '' };
      rec._source = 'tifworks'; rec._naicsVersion = '2022'; rec._tw = g;
      if (!g.active) rec._inactive = { reason: 'not_seen', closed: isoMd(g.latest), note: 'Its latest TIF Works grant is more than 10 years old, and no City-licensed business at that address has a similar name; it may have closed or moved.', tw: true };
      rows.push(rec); byId.set(g.key, rec);
      const ak = addrKey(g.address); if (ak) { if (!byAddr.has(ak)) byAddr.set(ak, []); byAddr.get(ak).push(rec); }
    });
    return rows;
  }
  function applyNof(rows) {
    if (!NOF || !Array.isArray(NOF.projects)) return rows;
    const byId = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((k) => { if (!byId.has(k)) byId.set(k, r); }));
    const byAddr = new Map(); rows.forEach((r) => { const k = addrKey(r.ADDRESS); if (k) { if (!byAddr.has(k)) byAddr.set(k, []); byAddr.get(k).push(r); } });
    const words = (s) => new Set(normName(s).split(' ').filter((w) => w.length > 2));
    const like = (a, b) => { const A = words(a), B = words(b); let n = 0; A.forEach((w) => { if (B.has(w)) n++; }); return n && n / Math.min(A.size, B.size) >= 0.5; };
    const join = (t, g) => { t._nof = t._nof ? { projects: [...t._nof.projects, ...g.projects], total: t._nof.total + g.total, latest: g.latest > t._nof.latest ? g.latest : t._nof.latest } : g; };
    NOF.projects.forEach((g) => {
      let t = g.match && byId.get(g.match);
      if (!t && !g.match) {   // same address, similar name (the grant's project or applicant name)
        const names = [g.name, ...g.projects.map((p) => p.name)].filter(Boolean);
        t = (byAddr.get(addrKey(g.address)) || []).find((r) => !r._inactive && names.some((n) => like(n, nameOf(r)) || like(n, r['LEGAL NAME'] || '')));
      }
      if (!t && g.atAddr) t = firstAt(byAddr.get(addrKey(g.address)));
      if (t) { join(t, g); return; }
      if (!g.name || g.atAddr) return;
      const n = g.naics || {}, k = g.key.split('-');
      const rec = { 'ACCOUNT NUMBER': k[0], 'SITE NUMBER': k[1], 'DOING BUSINESS AS NAME': g.name, ADDRESS: g.address, CITY: 'CHICAGO', STATE: 'IL', 'ZIP CODE': '',
        'COMMUNITY AREA': g.ca || '', 'COMMUNITY AREA NAME': g.caName || '', NEIGHBORHOOD: g.hood, LATITUDE: String(g.lat), LONGITUDE: String(g.lon),
        'NAICS CODE': n.code || '', 'NAICS TITLE': n.title || '', 'NAICS 2-DIGIT': (n.code || '').slice(0, 2), 'NAICS SECTOR': n.sector || '', 'NAICS SOURCE': n.code ? 'Estimated by the map team from the grant record' : '' };
      rec._source = 'nof'; rec._naicsVersion = '2022'; rec._nof = g;
      rows.push(rec); byId.set(g.key, rec);
      const ak = addrKey(g.address); if (ak) { if (!byAddr.has(ak)) byAddr.set(ak, []); byAddr.get(ak).push(rec); }
    });
    return rows;
  }
  function nofHtml(r) {
    const g = r._nof; if (!g) return '';
    const dk = (d) => (d || '').split('/').map((x, i) => (i < 2 ? x.padStart(2, '0') : x)).reverse().join('');
    const ps = [...g.projects].sort((a, b) => dk(b.approved).localeCompare(dk(a.approved)));
    const nm = normName(nameOf(r));
    return `<div class="cc-sum"><b>${ps.length} grant${ps.length > 1 ? 's' : ''}</b>, ${money(g.total)} in all.</div>` + ps.map((p) => `<div class="cc-row">
        <div class="cc-head"><span class="cc-amt">${money(p.amount)}</span> ${esc(p.fund === 'Large' ? 'Large' : 'Small')} grant${p.cost ? ` toward a ${money(p.cost)} project` : ''}</div>
        ${p.desc ? `<div class="cc-desc">${esc(p.desc)}</div>` : ''}
        <div class="cc-meta">${[p.approved ? 'approved ' + p.approved : '', p.completed ? 'completed ' + p.completed : '', p.type, p.sqft ? Number(p.sqft).toLocaleString() + ' sq ft' : ''].filter(Boolean).map(esc).join(' \u00b7 ')}</div>
        ${p.created || p.retained ? `<div class="cc-meta">Jobs the project aimed to create: ${esc(p.created || '0')}; to keep: ${esc(p.retained || '0')}</div>` : ''}
        ${normName(p.name) !== nm ? `<div class="cc-meta">Project: ${esc(p.name)}</div>` : ''}${p.applicant ? `<div class="cc-meta">Applicant: ${esc(p.applicant)}</div>` : ''}
      </div>`).join('') +
      `<div class="nlrb-src">From the City of Chicago's Neighborhood Opportunity Fund data (grants for commercial projects in neighborhoods on the South, Southwest and West Sides, paid from downtown density bonus fees)${NOF && NOF.updated ? `, added to the map ${esc(NOF.updated)}` : ''}.</div>`;
  }
  function twHtml(r) {
    const g = r._tw; if (!g) return '';
    const dk = (p) => [p.completed, p.approved].map((d) => (d || '').split('/').map((x, i) => (i < 2 ? x.padStart(2, '0') : x)).reverse().join('')).sort().pop();
    const ps = [...g.projects].sort((a, b) => dk(b).localeCompare(dk(a)));
    const nm = normName(nameOf(r));
    return `<div class="cc-sum"><b>${ps.length} training grant${ps.length > 1 ? 's' : ''}</b>, ${money(g.total)} in all.</div>` + ps.map((p) => `<div class="cc-row">
        <div class="cc-head"><span class="cc-amt">${money(p.amount)}</span> toward ${p.cost && p.cost !== p.amount ? `a ${money(p.cost)} training program` : 'training'}</div>
        ${p.desc ? `<div class="cc-desc">${esc(p.desc)}</div>` : ''}
        <div class="cc-meta">${[p.approved ? 'approved ' + p.approved : '', p.completed ? 'completed ' + p.completed : '', p.sector, p.tif ? 'TIF district: ' + p.tif : ''].filter(Boolean).map(esc).join(' \u00b7 ')}</div>
        ${p.created || p.retained ? `<div class="cc-meta">Jobs the employer aimed to create: ${esc(p.created || '0')}; to keep: ${esc(p.retained || '0')}</div>` : ''}
        ${normName(p.name) !== nm ? `<div class="cc-meta">Project: ${esc(p.name)}</div>` : ''}${p.applicant && normName(p.applicant) !== normName(p.name) ? `<div class="cc-meta">Applicant: ${esc(p.applicant)}</div>` : ''}
      </div>`).join('') +
      `<div class="nlrb-src">From the City of Chicago's TIF Works data (TIF funds paying for employers' workforce training)${TIFWORKS && TIFWORKS.updated ? `, added to the map ${esc(TIFWORKS.updated)}` : ''}.</div>`;
  }
  const money = (x) => (x < 0 ? '\u2212' : '') + '$' + Math.abs(Math.round(x)).toLocaleString();
  // A contract's revisions, folded: the date the City approved each, the amount it added or took back, and its own description
  // when that differs from the contract's (older records have only the date and amount)
  const isoUs = (s) => (/^\d{4}-\d\d-\d\d$/.test(s || '') ? `${+s.slice(5, 7)}/${+s.slice(8, 10)}/${s.slice(0, 4)}` : s || '');
  function revsHtml(c) {
    const h = c.hist || [];
    if (h.length < 2) return '';
    const amt = (x, i) => (i && x > 0 ? '+' : '') + money(x);
    return `<details class="cc-revs"><summary>Show revisions (${h.length})</summary><ol class="cc-rev-list">${h.map((e, i) => {
      const n = e[2] == null || e[2] === '' ? '' : (+e[2] === 0 ? 'Original award' : 'Revision ' + e[2]);
      return `<li><span class="cc-rev-head">${esc(isoUs(e[0]))}${n ? ` \u00b7 ${esc(n)}` : ''} \u00b7 <b>${esc(amt(e[1], i))}</b></span>${e[3] ? `<span class="cc-rev-desc">${esc(e[3])}</span>` : ''}</li>`;
    }).join('')}</ol></details>`;
  }
  /* ---- Cook County contract bids (data/cookcounty.json; see admin/portal_county.php). The County lists each bidder's company
     name, city and state, but no street address, so a bidder in Chicago or Cicero joins a business here by name alone: the
     business with the same name (its name or legal name, without Inc, LLC and the like) in the same town. A name that is
     only common words (AUTO REPAIR, FAMILY DENTAL ...), a name that may be a person's, and a name shared by more than one
     business (other than sites of the same license account, which all get the company's bids) join nothing. On the record: r._county = {keys, n, latest, max, low};
     the bids themselves come when a popup needs them (data/cookcounty_bids.json). */
  function applyCounty(rows) {
    if (!COUNTY || !Array.isArray(COUNTY.bidders)) return;
    const distinct = (n) => n.length >= 4 && n.split(' ').some((w) => w.length >= 3 && !GENERIC_WORDS.has(w) && !/^\d+$/.test(w));
    const byName = new Map();
    rows.forEach((r) => {
      if (r._site || r._inactive || r._mergedInto) return;
      const town = String(r.CITY || '').toUpperCase().replace(/[^A-Z]/g, '');
      new Set([nameOf(r), r['DOING BUSINESS AS NAME'], r['LEGAL NAME']].filter(Boolean).map((x) => normName(x))).forEach((n) => {
        if (!n) return; const k = (town || '*') + '|' + n;
        if (!byName.has(k)) byName.set(k, new Set()); byName.get(k).add(r);
      });
    });
    COUNTY.bidders.forEach((b) => {
      if (b.p) return;
      const n = normName(b.name); if (!distinct(n)) return;
      // a one-word name (ALLSTATE) on a business whose legal name is someone else's is an agent or franchise, not the bidder
      const hits = [...new Set([...(byName.get(b.town + '|' + n) || []), ...(byName.get('*|' + n) || [])])]
        .filter((r) => n.includes(' ') || !r['LEGAL NAME'] || joinWords(r['LEGAL NAME']).has(n));
      if (!hits.length) return;
      const accts = new Set(hits.map((r) => (r._source ? '' : r['ACCOUNT NUMBER']) || idOf(r)));
      if (accts.size > 1) return;   // more than one business by this name: can't tell which
      hits.forEach((r) => {
        const a = r._county;
        r._county = a ? { keys: [...a.keys, b.k], n: a.n + b.n, latest: b.latest > a.latest ? b.latest : a.latest, max: Math.max(a.max || 0, b.max || 0) || null, low: a.low + b.low, names: [...a.names, b.name], rh: a.rh && b.rh ? [...a.rh, ...b.rh] : undefined }
          : { keys: [b.k], n: b.n, latest: b.latest, max: b.max, low: b.low, names: [b.name], rh: b.rh };
      });
    });
  }
  let KC_REQ = null;
  const needsKc = (r) => !!(r && r._county && !r._county.sols);
  function ensureKc(r) {
    if (!needsKc(r)) return Promise.resolve(r);
    if (!KC_REQ) KC_REQ = fetch('data/cookcounty_bids.json' + (COUNTY && COUNTY.updated ? '?v=' + encodeURIComponent(COUNTY.updated) : ''), { cache: 'no-cache' })
      .then((y) => (y.ok ? y.json() : null)).catch(() => null).then((j) => { if (!j) KC_REQ = null; return j; });   // a failure is tried again next time
    return KC_REQ.then((j) => {
      if (!j) return r;
      const x = r._county, keys = [...new Set([].concat(...x.keys.map((k) => (j.by && j.by[k]) || [])))];
      x.sols = keys.map((k) => j.sols[k]).filter(Boolean).sort((a, b) => (b.d || '').localeCompare(a.d || ''));
      x.mine = new Set(x.keys); return r;
    });
  }
  const kcTown = (c, st) => { const x = String(c || '').toUpperCase().replace(/[^A-Z]/g, ''), s2 = String(st || '').toUpperCase().replace(/[^A-Z]/g, '');
    if (s2 && s2 !== 'IL' && s2 !== 'ILLINOIS') return '';
    return ['CHICAGO', 'CICERO'].find((t) => x === t || (x.length >= 5 && lev1(x, t))) || ''; };
  // at most one letter added, dropped or changed (CHICAGOQ, CHICGO, CHICAGAO)
  function lev1(a, b) {
    if (a === b) return true; if (Math.abs(a.length - b.length) > 1) return false;
    let i = 0; while (i < a.length && i < b.length && a[i] === b[i]) i++;
    return a.slice(i + 1) === b.slice(i + 1) || a.slice(i) === b.slice(i + 1) || a.slice(i + 1) === b.slice(i);
  }
  const kcDate = (iso) => (/^\d{4}-\d\d-\d\d$/.test(iso || '') ? `${+iso.slice(5, 7)}/${+iso.slice(8, 10)}/${iso.slice(0, 4)}` : '');
  const kcAmt = (a) => (a == null ? 'no amount listed' : '$' + Number(a).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
  // The popup section: each solicitation this business bid on, newest first: its bid, then every bid opened (lowest first)
  function countyHtml(r) {
    const x = r._county; if (!x) return '';
    const ownNames = new Set(x.names.map((n) => normName(n)));
    const isMine = (b) => ownNames.has(normName(b[0])) && kcTown(b[1], b[2]);
    const one = (S) => {
      // a solicitation bid by group or line item (a company with more than one bid on it): bids listed by group, and no ranking
      const per = {}; S.b.forEach((b) => { const k = normName(b[0]); per[k] = (per[k] || 0) + 1; });
      const lines = Object.values(per).some((v) => v > 1);
      const byAmt = (a, b) => (a[3] == null || a[3] === 0) - (b[3] == null || b[3] === 0) || (a[3] || 0) - (b[3] || 0);
      const bids = [...S.b].sort(lines ? (a, b) => String(a[4]).localeCompare(String(b[4]), 'en', { numeric: true }) || byAmt(a, b) : byAmt);
      const mine = bids.filter(isMine), priced = lines ? [] : bids.filter((b) => b[3] != null && b[3] > 0);
      const low = priced.length > 1 && mine.some((b) => b[3] != null && b[3] > 0 && b[3] <= priced[0][3]);
      const amts = mine.map((b) => b[3]).filter((a) => a != null && a > 0), lo = Math.min(...amts), hi = Math.max(...amts);
      const head = mine.length < 2 ? esc(kcAmt(mine[0] ? mine[0][3] : null)) : `${mine.length} bids${amts.length ? ` of ${esc(kcAmt(lo))}${hi > lo ? ' to ' + esc(kcAmt(hi)) : ''}` : ''}`;
      return `<div class="cc-row kc-row">
        <div class="cc-head"><span class="cc-amt">${head}</span> Contract ${esc(S.n)}</div>
        <div class="cc-desc">${esc(S.p || '(no project name)')}</div>
        <div class="cc-meta">Bids opened ${esc(kcDate(S.d))}${S.dep ? ` · ${esc(S.dep)}` : ''}</div>
        <div class="cc-meta">${[S.t, S.c ? 'Procurement contact: ' + S.c : ''].filter(Boolean).map(esc).join(' · ')}</div>
        ${mine.length === 1 && mine[0][4] ? `<div class="cc-meta">Note: ${esc(mine[0][4])}</div>` : ''}
        <div class="cc-meta">${lines ? `${bids.length} bids from ${Object.keys(per).length} companies, by group or line item` : `${bids.length} bid${bids.length > 1 ? 's' : ''}`}${priced.length > 1 ? (low ? ' · <b>lowest amount bid</b>' : ` · lowest bid ${esc(kcAmt(priced[0][3]))}`) : ''}</div>
        ${bids.length > 1 ? `<details class="cc-revs"><summary>Show all ${bids.length} bids</summary><ol class="cc-rev-list">${bids.map((b) =>
          `<li${isMine(b) ? ' class="kc-mine"' : ''}><span class="cc-rev-head"><b>${esc(kcAmt(b[3]))}</b> · ${esc(b[0])}${b[1] || b[2] ? ` (${esc([b[1], b[2]].filter(Boolean).join(', '))})` : ''}</span>${b[4] ? `<span class="cc-rev-desc">${esc(b[4])}</span>` : ''}</li>`).join('')}</ol></details>` : ''}
      </div>`;
    };
    const ss = x.sols || [], first = ss.slice(0, 5), rest = ss.slice(5);
    return `<div class="cc-sum">Bid on <b>${x.n.toLocaleString()} Cook County solicitation${x.n > 1 ? 's' : ''}</b>, the latest opened ${esc(kcDate(x.latest))}${x.max ? `; the largest bid ${esc(kcAmt(x.max))}` : ''}${x.low ? `. The lowest amount bid ${x.low > 1 ? 'on ' + x.low + ' of them' : 'on one of them'}` : ''}.</div>` +
      `<div class="kc-note">Joined by name: the County lists ${esc(x.names.join(', '))} in ${esc([...new Set(x.keys.map((k) => k.split('|')[0]))].map((t) => t[0] + t.slice(1).toLowerCase()).join(' and '))}, with no street address. A lowest bid is not always the winning one; these records do not say which bid won.</div>` +
      (x.sols ? '' : '<div class="popup-loading">Loading the bids…</div>') + first.map(one).join('') +
      (rest.length ? `<details class="cc-more"><summary>Show ${rest.length.toLocaleString()} more</summary>${rest.map(one).join('')}</details>` : '') +
      `<div class="nlrb-src">From Cook County's Procurement - Bid Tabulations dataset (Office of the Chief Procurement Officer)${COUNTY && COUNTY.updated ? `, added to the map ${esc(COUNTY.updated)} (bids opened ${COUNTY.since ? 'from ' + esc(COUNTY.since) + ' ' : ''}through ${esc(COUNTY.through)})` : ''}.</div>`;
  }
  /* ---- Cook County awarded contracts (data/cookcounty_award_vendors.json and data/cookcounty_awards/N.json; see
     admin/portal_county.php and admin/countyawardslib.php). The County lists no address or city for its vendors, so a vendor
     joins a business by name: a vendor whose name (without Inc, LLC and the like) is the name or legal name of exactly one
     business on the map (or of sites of one license account), not only common words and not a person's.
       - Placed by itself (everyone sees it) when a company of the same name also bid on County contracts from Chicago or
         Cicero (data/cookcounty.json): r._award, with items [{k, name, ids, ev, auto: true}].
       - Otherwise a possible match, shown to the team only until a team member confirms it: r._awardProv. (A one-word
         name needs the bid as well.)
       - Confirmed by the team (admin/private/county_awards.json, through data.php?f=countyawards): r._award too.
       - A team member can say a vendor is not this business; it is then left off the place, for everyone.
     r._award / r._awardProv = {keys, names, n, lines, total, first, latest, items}; the contracts come when a popup needs them. */
  let CA = null;
  const AWC = new Map();   // vendor key -> its awards and amendments, newest first
  function applyCountyAwards(rows, X, all) {
    CA = X; if (!X) return;
    Object.entries(X.awards || {}).forEach(([k, l]) => AWC.set(k, l));
    const bySite = new Map(); rows.forEach((r) => [idOf(r), ...splitList(r.all_site_ids)].forEach((s2) => { if (!bySite.has(s2)) bySite.set(s2, r); }));
    const at = (id) => { let r = bySite.get(id); if (r && r._mergedInto) r = bySite.get(r._mergedInto.id) || r; return r; };
    const add = (r, prop, v, item) => {
      const a = r[prop];
      if (a && a.keys.includes(v.k)) return;
      r[prop] = a ? { keys: [...a.keys, v.k], names: [...a.names, v.name], n: a.n + v.n, lines: a.lines + v.lines, total: a.total + v.total,
        first: [a.first, v.first].filter(Boolean).sort()[0] || '', latest: [a.latest, v.latest].sort().pop() || '', items: [...a.items, item || { k: v.k, name: v.name }], rh: a.rh && v.rh ? [...a.rh, ...v.rh] : undefined }
        : { keys: [v.k], names: [v.name], n: v.n, lines: v.lines, total: v.total, first: v.first, latest: v.latest, items: [item || { k: v.k, name: v.name }], rh: v.rh };
    };
    Object.entries(X.places || {}).forEach(([id, ks]) => { const r = at(id); if (!r) return;
      ks.forEach((k) => { const v = (X.vendors || {})[k]; if (v) add(r, '_award', v, { k, name: v.name, confirmed: true }); }); });
    if (!all || !Array.isArray(all.vendors)) return;
    const dec = X.decisions || {}, rej = X.rejected || {};
    const no = (k, ids) => { const d = dec[k]; return ids.some((id) => (rej[k] || []).includes(id) || (d && d.status === 'no' && (d.places || []).includes(id))); };
    const distinct = (n) => n.length >= 4 && n.split(' ').some((w) => w.length >= 3 && !GENERIC_WORDS.has(w) && !/^\d+$/.test(w));
    const byName = new Map();
    rows.forEach((r) => {
      if (r._site || r._inactive || r._mergedInto) return;
      new Set([nameOf(r), r['DOING BUSINESS AS NAME'], r['LEGAL NAME']].filter(Boolean).map((x) => normName(x))).forEach((n) => {
        if (!n) return; if (!byName.has(n)) byName.set(n, new Set()); byName.get(n).add(r); });
    });
    const bidTown = new Map(); ((COUNTY && COUNTY.bidders) || []).forEach((b) => { if (!b.p) bidTown.set(normName(b.name), b.town); });
    all.vendors.forEach((v) => {
      const d = dec[v.k]; if (v.p || (d && d.status === 'yes')) return;
      const n = normName(v.name); if (!distinct(n)) return;
      const hits = [...(byName.get(n) || [])].filter((r) => n.includes(' ') || !r['LEGAL NAME'] || joinWords(r['LEGAL NAME']).has(n));
      if (!hits.length) return;
      const accts = new Set(hits.map((r) => (r._source ? '' : r['ACCOUNT NUMBER']) || idOf(r)));
      if (accts.size > 1) return;   // more than one business by this name: can't tell which
      const ids = hits.map(idOf);
      if (no(v.k, ids)) return;   // checked: not this business
      const ev = [];
      const town = bidTown.get(n); if (town) ev.push(`a company of this name bid on County contracts from ${town[0] + town.slice(1).toLowerCase()}`);
      if (hits.some((r) => r['LEGAL NAME'] && normName(r['LEGAL NAME']) === n)) ev.push('the same legal name');
      if (town) hits.forEach((r) => add(r, '_award', v, { k: v.k, name: v.name, ids, ev, auto: true }));
      else if (EDITOR && n.includes(' ')) hits.forEach((r) => add(r, '_awardProv', v, { k: v.k, name: v.name, ids, ev }));
    });
  }
  // the contracts, from the files that hold the vendors (by the same hash as admin/countyawardslib.php)
  const AW_REQ = new Map();
  const awShard = (k) => { let h = 0; for (const ch of k) h = (h * 31 + ch.codePointAt(0)) % 1000003; return h % ((CA && CA.shards) || 16); };
  const awKeys = (r) => [...(r._award ? r._award.keys : []), ...(r._awardProv && EDITOR ? r._awardProv.keys : [])];
  const needsAw = (r) => !!(r && awKeys(r).some((k) => !AWC.has(k)));
  function ensureAw(r) {
    if (!needsAw(r)) return Promise.resolve(r);
    return Promise.all(awKeys(r).filter((k) => !AWC.has(k)).map((k) => { const sh = awShard(k);
      if (!AW_REQ.has(sh)) AW_REQ.set(sh, fetch(`data/cookcounty_awards/${sh}.json` + (CA && CA.updated ? '?v=' + encodeURIComponent(CA.updated) : ''), { cache: 'no-cache' })
        .then((y) => (y.ok ? y.json() : null)).catch(() => null).then((j) => { if (!j) AW_REQ.delete(sh); return j; }));   // a failure is tried again next time
      return AW_REQ.get(sh).then((j) => { if (j) AWC.set(k, (j.awards || {})[k] || []); }); })).then(() => r);
  }
  // The popup section: the totals, then each award or amendment, newest first; how each vendor was matched, and for the
  // team the buttons to confirm or reject a possible match (or to take off one placed by name)
  function awardsHtml(r, prov) {
    const x = prov ? r._awardProv : r._award; if (!x) return '';
    const loaded = x.keys.every((k) => AWC.has(k));
    const list = x.keys.map((k, i) => (AWC.get(k) || []).map((a) => ({ ...a, _v: x.names[i] }))).flat().sort((a, b) => (b.d || '').localeCompare(a.d || ''));
    const one = (a) => `<div class="cc-row">
        <div class="cc-head"><span class="cc-amt">${a.a == null ? 'no amount listed' : money(a.a)}</span> ${safeUrl(a.url) ? `<a href="${esc(a.url)}" target="_blank" rel="noopener" title="${esc(a.cat || 'Document')}">Contract ${esc(a.n)}</a>` : `Contract ${esc(a.n)}`}</div>
        <div class="cc-desc">${esc(a.desc || '')}</div>
        <div class="cc-meta">${[a.cat, a.dep].filter(Boolean).map(esc).join(' · ')}</div>
        <div class="cc-meta">Released ${esc(kcDate(a.d) || '?')}${a.s || a.e ? ` · ${esc(kcDate(a.s) || '?')} to ${esc(kcDate(a.e) || '?')}` : ''}${a.b ? ' · Board approved' : ''}</div>
        ${a.ct ? `<div class="cc-meta">${esc(a.ct)}</div>` : ''}
        ${x.keys.length > 1 ? `<div class="cc-meta">Vendor: ${esc(a._v || '')}</div>` : ''}
      </div>`;
    const btn = (it, st, label, cls) => `<button type="button" class="${cls || 'ctc-3d-btn'}" data-aw="${st}" data-aw-k="${esc(it.k)}" data-aw-ids="${esc((it.ids || [idOf(r)]).join(','))}" data-aw-name="${esc(it.name)}">${label}</button>`;
    const why = (it) => `the same name as this business${it.ev && it.ev.length ? ', and ' + esc(it.ev.join(', and ')) : ''}${it.ids && it.ids.length > 1 ? ` (on ${it.ids.length} sites of the same license account)` : ''}`;
    const check = x.items.map((it) => {
      if (prov) return `<div class="aw-check" data-aw-box>
        <div><b>${esc(it.name)}</b>: the County lists no address or city for this vendor. Suggested because it has ${why(it)}. Is it this business?</div>
        <div class="aw-btns">${btn(it, 'yes', 'Yes, show it here')} ${btn(it, 'no', 'Not this business')}</div><div class="aw-msg" role="status"></div></div>`;
      if (it.auto) return `<div class="aw-check aw-done aw-auto" data-aw-box><b>${esc(it.name)}</b>: matched by name (the County lists no address or city for its vendors): ${why(it)}.${EDITOR ? ` ${btn(it, 'no', 'Not this business', 'popup-linkbtn')}` : ''}<div class="aw-msg" role="status"></div></div>`;
      if (!EDITOR) return `<div class="aw-check aw-done" data-aw-box><b>${esc(it.name)}</b>: the County lists no address or city for this vendor; the map team confirmed it is this business.</div>`;
      const d = (CA && CA.decisions && CA.decisions[it.k]) || {};
      return `<div class="aw-check aw-done" data-aw-box><b>${esc(it.name)}</b>: confirmed${d.by ? ` by ${esc(d.by)}` : ''}${d.when ? ` on ${esc(kcDate(String(d.when).slice(0, 10)))}` : ''}. ${btn(it, 'undo', 'Undo', 'popup-linkbtn')}<div class="aw-msg" role="status"></div></div>`;
    }).join('');
    const first = list.slice(0, 5), rest = list.slice(5);
    return `<div class="cc-sum"><b>${x.n.toLocaleString()} contract${x.n > 1 ? 's' : ''}</b>${x.lines > x.n ? ` (${x.lines.toLocaleString()} awards and amendments)` : ''}, ${money(x.total)} in all${x.first ? `, ${esc(kcDate(x.first))} to ${esc(kcDate(x.latest))}` : ''}.</div>` + check +
      (loaded ? '' : '<div class="popup-loading">Loading the contracts…</div>') + first.map(one).join('') +
      (rest.length ? `<details class="cc-more"><summary>Show ${rest.length.toLocaleString()} more</summary>${rest.map(one).join('')}</details>` : '') +
      `<div class="nlrb-src">From Cook County's Procurement - Awarded Contracts &amp; Amendments dataset${CA && CA.updated ? `, added to the map ${esc(CA.updated)} (released through ${esc(CA.through)})` : ''}. Each amount is a new contract or an amendment (extension, renewal, increase or decrease), added up in the total.${prov ? ' Not shown to the public until a team member confirms it.' : ''}</div>`;
  }
  // confirming or rejecting a possible match (team members and administrators)
  document.addEventListener('click', async (e) => {
    if (e.target.closest('[data-aw-reload]')) { keepView(); location.reload(); return; }
    const b = e.target.closest('[data-aw]'); if (!b || !EDITOR) return;
    e.preventDefault();
    const box = b.closest('[data-aw-box]'), msg = box && box.querySelector('.aw-msg');
    box.querySelectorAll('button').forEach((x) => { x.disabled = true; });
    if (msg) msg.textContent = 'Saving…';
    try {
      const res = await fetch('admin/api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'county_award', k: b.dataset.awK, status: b.dataset.aw, places: b.dataset.awIds.split(','), name: b.dataset.awName, csrf: EDITOR.csrf }) });
      const out = await res.json().catch(() => ({ error: 'The server sent an unexpected reply.' }));
      if (!res.ok || !out.ok) throw new Error(out.error || 'Could not save.');
      if (CA) { CA.decisions = CA.decisions || {}; if (out.decision) CA.decisions[b.dataset.awK] = out.decision; else delete CA.decisions[b.dataset.awK]; }
      const rl = ' <button type="button" class="popup-linkbtn" data-aw-reload>Reload the map</button>';
      box.innerHTML = b.dataset.aw === 'yes' ? '<b>Confirmed.</b> The public map shows these contracts too.' + rl + ' to see them in the popup and the filters.'
        : b.dataset.aw === 'no' ? '<b>Marked as not this business.</b> These contracts are no longer shown or suggested here, on the public map too.' + rl + ' to update it.'
        : '<b>Decision cleared.</b>' + rl + ': it will suggest the match again for checking.';
      document.dispatchEvent(new Event('gl:popup-resized'));
    } catch (err) {
      box.querySelectorAll('button').forEach((x) => { x.disabled = false; });
      if (msg) { msg.textContent = err.message === 'Failed to fetch' ? 'Could not reach the server. Try again.' : err.message; msg.className = 'aw-msg ce-err'; }
    }
  });
  // The popup section: totals, then each contract, newest first (the first few shown, the rest folded)
  /* ---- City payments (data/payments.json) to the contract vendors on the map: by vendor key, totals by year, by contract
     number, and direct vouchers (payments without a contract) by department */
  function payOf(keys) {
    const vs = (keys || []).map((k) => PAY && PAY.vendors && PAY.vendors[k]).filter(Boolean); if (!vs.length) return null;
    const o = { t: 0, n: 0, first: '', last: '', y: {}, c: {}, dv: [0, 0, ''], dd: {} };
    vs.forEach((v) => {
      o.t += v.t; o.n += v.n; if (v.first && (!o.first || v.first < o.first)) o.first = v.first; if (v.last > o.last) o.last = v.last;
      Object.entries(v.y || {}).forEach(([y, a]) => { o.y[y] = (o.y[y] || 0) + a; });
      Object.entries(v.c || {}).forEach(([k, c]) => { const x = o.c[k] || (o.c[k] = [0, 0, '']); x[0] += c[0]; x[1] += c[1]; if (c[2] > x[2]) x[2] = c[2]; });
      if (v.dv) { o.dv[0] += v.dv[0]; o.dv[1] += v.dv[1]; if (v.dv[2] > o.dv[2]) o.dv[2] = v.dv[2]; Object.entries(v.dd || {}).forEach(([d, a]) => { o.dd[d] = (o.dd[d] || 0) + a; }); }
    });
    return o;
  }
  const payDay = (iso) => { const m = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? (m[2] === '12' && m[3] === '31' && iso < '2013' ? m[1] : `${+m[2]}/${+m[3]}/${m[1]}`) : ''; };
  const deptName = (d) => titleCaseName(d).replace(/\bOf\b/g, 'of').replace(/\bAnd\b/g, 'and').replace(/\bThe\b/g, 'the').replace(/^the/, 'The');
  function payHtml(p) {
    if (!p) return '';
    const ys = Object.keys(p.y).sort(), recent = ys.slice(-6).reverse();
    const ct = p.t - p.dv[0];
    return `<div class="pay-sum"><b>Paid by the City: ${money(p.t)}</b> in ${p.n.toLocaleString()} payment${p.n > 1 ? 's' : ''}${p.last ? `, the last ${esc(payDay(p.last))}` : ''}` +
      (p.dv[1] ? (p.dv[1] === p.n ? `, all in direct vouchers (payments without a contract)` : ` (${money(ct)} under its contracts, ${money(p.dv[0])} in ${p.dv[1].toLocaleString()} direct voucher${p.dv[1] > 1 ? 's' : ''}, payments without a contract)`) : '') + '.</div>' +
      (recent.length ? `<div class="cc-meta">By year: ${recent.map((y) => `${y} ${money(p.y[y])}`).join(' · ')}${ys.length > 6 ? ' · earlier ' + money(ys.slice(0, -6).reduce((a, y) => a + p.y[y], 0)) : ''}</div>` : '') +
      (p.dv[1] ? `<div class="cc-meta">Direct vouchers from ${Object.entries(p.dd).sort((a, b) => b[1] - a[1]).slice(0, 4).map(([d, a]) => `${esc(deptName(d))} (${money(a)})`).join(', ')}${Object.keys(p.dd).length > 4 ? ' and others' : ''}</div>` : '');
  }
  // The popup section for City payments: the total, every year, each contract paid under (largest first) and direct
  // vouchers by department
  function payFullHtml(r) {
    const p = r._pay; if (!p) return '';
    const ys = Object.keys(p.y).sort().reverse();
    const cs = Object.entries(p.c).sort((a, b) => b[1][0] - a[1][0]);
    const crow = ([num, [a, n, l]]) => `<div class="pay-row"><span class="cc-amt">${money(a)}</span> under contract ${esc(num)} <span class="muted">(${n.toLocaleString()} payment${n > 1 ? 's' : ''}${l ? `, the last ${esc(payDay(l))}` : ''})</span></div>`;
    const ds = Object.entries(p.dd).sort((a, b) => b[1] - a[1]);
    return payHtml(p).replace(/<div class="cc-meta">(By year|Direct vouchers from)[\s\S]*$/, '') +
      (ys.length ? `<div class="pay-h">By year</div><div class="pay-years">${ys.map((y) => `<span><b>${y}</b> ${money(p.y[y])}</span>`).join('')}</div>` : '') +
      (cs.length ? `<div class="pay-h">Under contracts</div>${cs.slice(0, 8).map(crow).join('')}${cs.length > 8 ? `<details class="cc-more"><summary>Show ${(cs.length - 8).toLocaleString()} more</summary>${cs.slice(8).map(crow).join('')}</details>` : ''}` : '') +
      (p.dv[1] ? `<div class="pay-h">Direct vouchers (payments without a contract)</div><div class="pay-row">${money(p.dv[0])} in ${p.dv[1].toLocaleString()} payment${p.dv[1] > 1 ? 's' : ''}${p.dv[2] ? `, the last ${esc(payDay(p.dv[2]))}` : ''}</div>` +
        ds.map(([d, a]) => `<div class="pay-row muted">${esc(deptName(d))}: ${money(a)}</div>`).join('') : '') +
      `<div class="nlrb-src">From the City of Chicago's Payments dataset${PAY && PAY.updated ? `, added to the map ${esc(PAY.updated)}` : ''}${PAY && PAY.through ? `, checks through ${esc(payDay(PAY.through))}` : ''}. Payments are joined to the vendors on the map that hold City contracts: by contract number, and direct vouchers where the payee's name is exactly one of the vendor's names on its contracts, so the totals can be lower than all the City has paid this business. Payments before 2013 are given by year. <a href="https://data.cityofchicago.org/d/pkr3-4xv7" target="_blank" rel="noopener">The data ↗</a></div>`;
  }
  function contractsHtml(r) {
    const v = r._contracts; if (!v) return '';
    const cs = v.contracts || [], nm = normName(nameOf(r)), pay = payOf(v.keys);
    const one = (c) => `<div class="cc-row">
        <div class="cc-head"><span class="cc-amt">${money(c.total)}</span> ${safeUrl(c.pdf) ? `<a href="${esc(c.pdf)}" target="_blank" rel="noopener" title="Contract document">Contract ${esc(c.num)}</a>` : `Contract ${esc(c.num)}`}</div>
        <div class="cc-desc">${esc(c.desc)}</div>
        <div class="cc-meta">${[c.dept, c.type, c.how].filter(Boolean).map(esc).join(' \u00b7 ')}</div>
        <div class="cc-meta">${c.start || c.end ? `${esc(c.start || '?')} to ${esc(c.end || '?')}` : `Approved ${esc(c.approved)}`}${c.revs > 1 ? ` \u00b7 ${c.revs} revisions, last ${esc(c.last)}` : ''}</div>
        ${c.vendor && normName(c.vendor) !== nm ? `<div class="cc-meta">Vendor: ${esc(c.vendor)}</div>` : ''}
        ${c.spec || c.vid ? `<div class="cc-meta">${[c.spec ? 'Specification ' + c.spec : '', c.vid ? 'City vendor ID ' + c.vid : ''].filter(Boolean).map(esc).join(' \u00b7 ')}</div>` : ''}
        ${pay && pay.c[String(c.num).toUpperCase()] ? (([a, n, l]) => `<div class="cc-meta cc-paid">Paid ${money(a)} in ${n.toLocaleString()} payment${n > 1 ? 's' : ''}${l ? `, the last ${esc(payDay(l))}` : ''}</div>`)(pay.c[String(c.num).toUpperCase()]) : ''}
        ${revsHtml(c)}
      </div>`;
    const first = cs.slice(0, 5), rest = cs.slice(5);
    const ago = new Date(Date.now() - 365 * 864e5).toISOString().slice(0, 10); let any = false, yr = 0;
    v.rh.forEach(([d, a]) => { if (d >= ago) { any = true; yr += a; } });
    return `<div class="cc-sum"><b>${v.n.toLocaleString()} contract${v.n > 1 ? 's' : ''}</b>, ${money(v.total)} in all${v.first ? `, the first approved ${esc(v.first)}` : ''}.
      ${any ? `In the past 12 months the City approved ${money(yr)} in awards and revisions.` : 'Nothing approved in the past 12 months.'}</div>` +
      (v.contracts ? '' : '<div class="popup-loading">Loading the contracts\u2026</div>') + first.map(one).join('') +
      (rest.length ? `<details class="cc-more"><summary>Show ${rest.length.toLocaleString()} more</summary>${rest.map(one).join('')}</details>` : '') +
      `<div class="nlrb-src">From the City of Chicago's Contracts dataset${CONTRACTS && CONTRACTS.updated ? `, added to the map ${esc(CONTRACTS.updated)}${CONTRACTS.through ? ` (approvals ${CONTRACTS.since ? 'from ' + esc(CONTRACTS.since) + ' ' : ''}through ${esc(CONTRACTS.through)})` : ''}` : ''}: each amount adds up the contract's revisions (some are negative, when money is taken back). Delegate-agency and grant agreements are included.${pay ? ` Payments are from the City's Payments dataset${PAY.updated ? `, added to the map ${esc(PAY.updated)}` : ''}: under its contracts by contract number, and direct vouchers where the payee's name is one of this vendor's names on its contracts.` : ''}</div>`;
  }
  // The popup section: every petition since 2007, newest first
  function nlrbHtml(r) {
    const x = r._nlrb; if (!x) return '';
    const link = (u, t) => (safeUrl(u) ? `<a href="${esc(u)}" target="_blank" rel="noopener">${t}</a>` : '');
    const dt = (s) => new Date(s).getTime() || 0;
    const ps = [...x.petitions].sort((a, b) => dt(b.filed) - dt(a.filed));
    const nameOfR = normName(nameOf(r));
    return (x.closed && !(r._inactive && r._inactive.nlrb) ? `<div class="nlrb-closed"><b>Closed ${esc(x.closed.when)}.</b> ${esc(x.closed.note || '')} ${link(x.closed.url, 'Source')}</div>` : '') +
      (x.note ? `<div class="nlrb-note">${esc(x.note)} ${link(x.note_url, 'Source')}</div>` : '') +
      ps.map((p) => `<div class="nlrb-pet">
        <div class="nlrb-head"><a href="https://www.nlrb.gov/case/${esc(p.case)}" target="_blank" rel="noopener" title="Case record at nlrb.gov">${esc(p.case)}</a>
          <span class="nlrb-out nlrb-${/certified/i.test(p.outcome) ? 'won' : /lost/i.test(p.outcome) ? 'lost' : /open|pending/i.test(p.outcome) ? 'open' : 'other'}">${esc(p.outcome || p.status || '')}</span></div>
        ${normName(p.employer) !== nameOfR ? row('Employer on the petition', p.employer) : ''}
        ${row('Union', p.union + (p.certified && p.certified !== p.union ? ` (certified: ${p.certified})` : ''))}
        ${row('Filed', p.filed + (p.closed ? ` · closed ${p.closed}` : ''))}
        ${p.workers || p.voters ? row('Workers', [p.workers ? p.workers + ' on the petition' : '', p.voters ? p.voters + ' eligible to vote' : ''].filter(Boolean).join(', ')) : ''}
        ${p.unit ? `<div class="popup-row"><span class="popup-label">Bargaining unit:</span> <span class="nlrb-unit">${esc(p.unit.length > 260 ? p.unit.slice(0, 260) + '…' : p.unit)}</span></div>` : ''}
        ${p.others ? row('Other unions involved', p.others) : ''}
        ${p.note ? row('Note', p.note) : ''}
        ${p.address && normName(p.address.split(',')[0]).replace(/\b(STREET|ST|AVENUE|AVE|ROAD|RD|BLVD|PARKWAY|PKWY)\b/g, '').trim() !== normName(r.ADDRESS || '').replace(/\b(STREET|ST|AVENUE|AVE|ROAD|RD|BLVD|PARKWAY|PKWY|1ST|1)\b/g, '').trim() ? row('Address on the petition', p.address) : ''}
      </div>`).join('') +
      `<div class="nlrb-src">From the NLRB's case records (representation petitions filed since 2007)${NLRB && NLRB.updated ? `, added to the map ${esc(NLRB.updated)}` : ''}. The case numbers link to nlrb.gov.</div>`;
  }
  // "How we know": the public sources a verified item was confirmed from
  const howText = (v) => [(v.how || []).join('; '), v.date ? 'checked ' + v.date.replace(/^(\d{4})-(\d{2})-(\d{2})$/, (m, y, mo, d) => `${+mo}/${+d}/${y}`) : ''].filter(Boolean).join(', ');

  function showError(err, el) {
    (el || document.querySelector('main')).innerHTML = `<p class="load-error">${esc(err.message)}. Check that the data folder (businesses.json and community_areas.geojson) was uploaded next to map.html. If you opened the page straight from your computer, serve the folder from a web server instead; browsers block loading local JSON.</p>`;
  }

  // Revision date in the banner: this page's last-modified date as reported by the web server
  function fillRevision() {
    const el = document.getElementById('banner-rev'); if (!el) return;
    const d = new Date(document.lastModified);
    el.textContent = isNaN(d) ? '' : `Revised ${d.getMonth() + 1}/${d.getDate()}/${d.getFullYear()}`;
    const h = document.querySelector('#map-banner h1'); if (h && el.textContent) h.title = el.textContent;   // the banner is too thin to show it
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fillRevision); else fillRevision();

  /* ---- Each record's date in a popup stands out (and its web addresses are links, below): bold, a little larger, on a pale yellow (dark text on it passes WCAG AA,
     about 15:1). Dates are marked wherever a popup's content appears or changes (a section opened, details loaded), in the
     map's popups and the A–Z directory's panel alike; the notes saying where data comes from and when it was added, and
     the edit forms, are left as they are. */
  // a date, or a term (start to end) as one
  const D1 = '(?:\\d{1,2}\\/\\d{1,2}\\/\\d{4}|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\\.? (?:\\d{1,2}, )?\\d{4}|\\d{1,2}\\/\\d{1,2}\\/\\d{2}|\\d{4}-\\d{2}(?:-\\d{2})?|\\d{1,2}\\/\\d{4})';   // (with a month and year alone: "March 2024", "3/2024", "2024-03")
  const DATE_RE = new RegExp(`\\b(?:${D1}(?:\\s*(?:to|through|\\u2013|-)\\s*${D1})?)(?![\\w/-])`, 'g');
  const DATE_SKIP = '.nlrb-src, .popup-source, .popup-public, .popup-data-date, .popup-contact-date, .ce-srcline, .cc-meta.muted, .popup-how, .bv-note, .zon-note, .popup-edit, form, textarea, input, select, option, script, style, .rec-date';
  /* Web addresses in the sources' text (a news story, a grant's website, a notes field) become links that open in a new tab.
     Not inside a link already or an edit form. */
  const URL_RE = /\b(?:https?:\/\/|www\.)[^\s<>"'`]+[^\s<>"'`.,;:!?)\]}]/gi;
  const URL_SKIP = 'a, form, textarea, input, select, option, script, style, button, .rec-date';
  // a yearly record's year: in parentheses ("(2022)", "(2016–2024)"), after "report for" or "report,", or a year alone in its
  // table cell or row (the year columns of the OSHA reports, the D&B estimates, the grants)
  const YR = '(?:19|20)\\d{2}';
  const MARK_RE = new RegExp(`(${URL_RE.source})|(${DATE_RE.source})|(\\(${YR}(?:\\s*[\\u2013-]\\s*${YR})?\\))|(report(?: for|,) )(${YR})\\b`, 'gi');
  const YEAR_ALONE = new RegExp(`^\\s*${YR}\\s*$`);
  function markDates(root) {
    if (!root || root.nodeType !== 1) return;
    root.querySelectorAll('.ita-yr > summary > b:first-child, .lobby-yrs tbody td:first-child').forEach((b) => b.classList.add('rec-date'));
    const w = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, { acceptNode: (t) => {
      const pe = t.parentElement; if (!pe) return NodeFilter.FILTER_REJECT;
      URL_RE.lastIndex = 0; DATE_RE.lastIndex = 0;
      MARK_RE.lastIndex = 0;
      return (URL_RE.test(t.nodeValue) && !pe.closest(URL_SKIP)) || ((MARK_RE.test(t.nodeValue) || YEAR_ALONE.test(t.nodeValue)) && !pe.closest(DATE_SKIP)) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT; } });
    const hits = []; while (w.nextNode()) hits.push(w.currentNode);
    hits.forEach((t) => {
      const pe = t.parentElement, linkOk = !pe.closest(URL_SKIP), dateOk = !pe.closest(DATE_SKIP);
      const f = document.createDocumentFragment(), v = t.nodeValue; let at = 0, m, changed = false;
      if (dateOk && YEAR_ALONE.test(v) && (pe.matches('td:first-child, th, b, .popup-row') || (pe.matches('td') && /year/i.test((pe.previousElementSibling || {}).textContent || '')))) {
        if (pe.matches('td, th') && pe.childNodes.length === 1) { pe.classList.add('rec-date'); return; }
        const lead = v.match(/^\s*/)[0], yr = v.trim(), sp = document.createElement('span'); sp.className = 'rec-date'; sp.textContent = yr;
        f.appendChild(document.createTextNode(lead)); f.appendChild(sp); f.appendChild(document.createTextNode(v.slice(lead.length + yr.length)));
        t.parentNode.replaceChild(f, t); return;
      }
      MARK_RE.lastIndex = 0;
      while ((m = MARK_RE.exec(v))) {
        let el = null;
        if (m[1] && linkOk) {
          el = document.createElement('a'); el.href = /^www\./i.test(m[1]) ? 'https://' + m[1] : m[1];
          el.target = '_blank'; el.rel = 'noopener noreferrer'; el.className = 'src-link'; el.textContent = m[1];
        } else if (m[2] && dateOk && !/[\w/-]/.test(v[m.index - 1] || '')) {   // (not part of a longer number or ID)
          el = document.createElement('span'); el.className = 'rec-date'; el.textContent = m[2];
        } else if (m[3] && dateOk) { el = document.createElement('span'); el.className = 'rec-date'; el.textContent = m[3];
        } else if (m[5] && dateOk) {
          if (m.index > at) f.appendChild(document.createTextNode(v.slice(at, m.index)));
          f.appendChild(document.createTextNode(m[4])); at = m.index + m[4].length;
          el = document.createElement('span'); el.className = 'rec-date'; el.textContent = m[5];
          f.appendChild(el); at += m[5].length; changed = true; continue; }
        if (!el) continue;
        if (m.index > at) f.appendChild(document.createTextNode(v.slice(at, m.index)));
        f.appendChild(el); at = m.index + m[0].length; changed = true;
      }
      if (!changed) return;
      if (at < v.length) f.appendChild(document.createTextNode(v.slice(at)));
      t.parentNode.replaceChild(f, t);
    });
  }
  if (typeof MutationObserver === 'function') {
    let queued = new Set(), raf = 0;
    const flush = () => { raf = 0; const q = queued; queued = new Set(); q.forEach((n) => { if (n.isConnected) markDates(n); }); };
    new MutationObserver((muts) => {
      muts.forEach((mu) => mu.addedNodes.forEach((n) => {
        if (n.nodeType !== 1 || n.classList.contains('rec-date') || n.classList.contains('src-link')) return;
        const pop = n.closest('.gl-popup');
        if (pop) queued.add(n); else if (n.querySelector && n.querySelector('.gl-popup')) n.querySelectorAll('.gl-popup').forEach((x) => queued.add(x));
      }));
      if (queued.size && !raf) raf = requestAnimationFrame(flush);
    }).observe(document.documentElement, { childList: true, subtree: true });
  }
  // the people known to work at a place: its employee count, or else the best public estimate (see empLine); null when neither
  function empCount(r) { const n = +String(r.EMPLOYEES == null ? '' : r.EMPLOYEES).replace(/,/g, ''); if (clean(r.EMPLOYEES) !== '' && isFinite(n)) return n; const e = empEstimate(r); return e ? e.n : null; }
  window.GL = { fetchRetry, empCount, get LOAD_FAILED() { return LOAD_FAILED.slice(); }, get DATA_DOWNLOADED() { return DATA_DOWNLOADED; }, get AXLE() { return AXLE; }, get MERGENT() { return MERGENT; }, get LICENSED() { return LICENSED; }, get VERIFIED() { return VERIFIED; }, get ENV() { return ENV; }, get SBIF() { return SBIF; }, get TIF() { return TIF; }, get FOOD() { return FOOD; }, get NOF() { return NOF; }, get TIFWORKS() { return TIFWORKS; }, get OSHA() { return OSHA; }, get ITA() { return ITA; }, get BLDG() { return BLDG; }, get LOBBY() { return LOBBY; }, get POL() { return POL; }, get SLOB() { return SLOB; }, get FEDC() { return FEDC; }, get ASB() { return ASB; }, get CERT() { return CERT; }, get TAX_KIND() { return TAX_KIND; }, get TAXEX() { return TAXEX; }, get CITYLAND() { return CITYLAND; }, get CITYSVC() { return CITYSVC; }, cityOrg, get PAY() { return PAY; }, get PARCELS() { return PARCELS; }, get DELINQ() { return DELINQ; }, get PERMITS() { return PERMITS; }, get ECHO() { return ECHO; }, get PPP() { return PPP; }, get USASP() { return USASP; }, get STG() { return STG; }, get STC() { return STC; }, get DTLA() { return DTLA; }, get IDB() { return IDB; }, get IPEA() { return IPEA; }, get NHV() { return NHV; }, get DCA() { return DCA; }, get EDG() { return EDG; }, get IHR() { return IHR; }, get IWC() { return IWC; }, get IRS() { return IRS; }, get IRS_W() { return IRS_W; }, get TRI() { return TRI; }, get WARN() { return WARN; }, get SR311() { return SR311; }, get SIR() { return SIR; }, get LM20() { return LM20; }, get VISA() { return VISA; }, get IDFPR() { return IDFPR; }, get COUNTY() { return COUNTY; }, get WHD() { return WHD; }, get CDG() { return CDG; }, isInactive: (r) => !!r._inactive, inactiveReason: (r) => (r._inactive ? (r._inactive.reason === 'merged' && r._inactive.dup_of ? 'Merged into ' + r._inactive.dup_of : reasonOf(r._inactive).label) : ''), contactsFor, contactHtml, CONTACT_FIELDS, get EDITOR() { return EDITOR; }, titleCaseName, addrOf, naics8, licensesOf, licenseIcon, markerLicenseGroup, NO_LICENSE_STYLE, LICENSE_GROUPS, LICENSE_GROUP_ORDER, industryOf, industryCase, loadData, markerTriSvg, recordHTML, unconfRing, unconfTag, ensureDetail, needsDetail, openPrintable, sectorOf, styleOf, colorOf, nameOf, idOf, titleCase, esc, clean,
    markerFillSvg, smallMarkerHtml, sectorSwatch, STATE_GROUPS, stateGroupOfType, stateIcon, sourcesOf, sourceSummary, sourceOf, sourceSwatch, SOURCE_STYLE, SOURCE_ORDER, setColorBy, get COLOR_BY() { return COLOR_BY; }, setIconBy, get ICON_BY() { return ICON_BY; }, ringShadow, directionsHref, getProvider, setProvider, PROVIDERS,
    SECTOR_STYLE, SECTOR_ORDER, SECTOR_CODE, sectorCode, sectorLabel, UNCLASSIFIED, isMobileView, showError };
})();
