/* Methods page: a "Data sources" tab beside the methods, with a table of every source on the map: its title, who publishes
   it, the address of its API (or of the file or page it comes from, where it has no API), when the map's copy was last
   updated, and how it is updated. The dates come from the data files themselves (admin/data.php?f=sourcedates), so they stay
   current; the rest is the list below. Runs on the public page and again on the team's version, which replaces it. */
(function () {
  var C = function (id) { return 'https://data.cityofchicago.org/resource/' + id + '.json'; };
  var K = function (id) { return 'https://datacatalog.cookcountyil.gov/resource/' + id + '.json'; };
  var M = {
    lic: 'Update data page (team): download, preview each change, accept; about weekly',
    portal: 'Download on the data updates page (team); reviewed, then accepted',
    upload: 'Exported from the source, uploaded on the data updates page (team), reviewed and accepted',
    team: 'Rebuilt by the map team when the source is refreshed',
    file: 'Built by the map team from the file the source publishes'
  };
  var S = [
    ['Licenses and owners'],
    ['Business licenses', 'City of Chicago, Department of Business Affairs and Consumer Protection', [C('r5kz-chrr')], 'licenses', M.lic],
    ['Business owners', 'City of Chicago, Department of Business Affairs and Consumer Protection', [C('ezma-pppn')], 'owners', M.portal],
    ['Contracts and payments'],
    ['City contracts', 'City of Chicago, Department of Procurement Services', [C('rsxa-ify5')], 'contracts', M.portal],
    ['City payments (vouchers paid)', 'City of Chicago, Department of Finance (Comptroller)', [C('pkr3-4xv7')], 'pay', M.portal],
    ['Certified firms (MBE, WBE, VBE, BEPD, DBE, ACDBE)', 'City of Chicago, Department of Procurement Services', [['https://chicago.mwdbe.com', 'chicago.mwdbe.com (no API: the directory\'s search results, exported)']], 'cert', M.upload],
    ['Cook County bids', 'Cook County, Office of the Chief Procurement Officer', [K('32au-zaqn')], 'county', M.portal],
    ['Cook County awarded contracts and amendments', 'Cook County, Office of the Chief Procurement Officer', [K('qh8j-6k63')], 'county_awards', M.portal],
    ['EDGE tax credit agreements', 'Illinois Department of Commerce and Economic Opportunity', [['https://dceo.illinois.gov/expandrelocate/incentives/edgeagreements.html', 'dceo.illinois.gov EDGE Agreements (the page\'s table data, JSON)']], 'edge', M.portal],
    ['State incentive progress reports (Corporate Accountability for Tax Expenditures Act)', 'Illinois Department of Commerce and Economic Opportunity', [['https://dceoapps.ildceo.net/ilcorpacct/corpacct/ProgressReport.aspx', 'dceoapps.ildceo.net (no API: the list of reports and one PDF a report, read by the server)']], 'dceoca', 'Read from DCEO\'s site by the server on the data updates page (team); reviewed, then accepted'],
    ['Population (American Community Survey 5-year estimates)', 'U.S. Census Bureau', [['https://www.census.gov/programs-surveys/acs', 'Census Data API (ACS 5-year, table B01003) and TIGERweb block group centers']], 'census', M.portal],
    ['Jobs and workplaces by ZIP code (Where Workers Work)', 'Illinois Department of Employment Security', [['https://ides.illinois.gov/resources/labor-market-information/where-workers-work.html', 'ides.illinois.gov Where Workers Work (no API: a yearly ZIP of spreadsheets, read in the browser)']], 'ideswww', M.upload],
    ['Motor carrier registrations (Company Census File)', 'U.S. Department of Transportation, Federal Motor Carrier Safety Administration', ['https://data.transportation.gov/resource/az4n-8mr2.json'], 'fmcsa', M.portal],
    ['Nursing home violations (Nursing Home Care Act)', 'Illinois Department of Public Health', [['https://dph.illinois.gov/topics-services/health-care-regulation/nursing-homes/violator-quarterly-reports.html', 'dph.illinois.gov quarterly reports (no API: one page a quarter, read by the server)']], 'idphnh', 'Read from the Department\'s pages by the server on the data updates page (team); reviewed, then accepted'],
    ['Tax-exempt organizations', 'Internal Revenue Service', [['https://www.irs.gov/charities-non-profits/exempt-organizations-business-master-file-extract-eo-bmf', 'Exempt Organizations Business Master File, Illinois (eo_il.csv)']], 'irs', 'Downloaded by the server on the data updates page, or uploaded (team); reviewed, then accepted'],
    ['Workers\' compensation decisions', 'Illinois Workers\' Compensation Commission', [['https://iwcc.illinois.gov/resources/resources-for/decisions.html', 'iwcc.illinois.gov Commission-Level Decisions (a monthly index PDF and a PDF of the month\'s decisions, since 2014)']], 'iwcc', 'Listed by the server and read in the team member\'s browser on the data updates page (team); new months added to those kept; reviewed, then accepted'],
    ['Discrimination and harassment decisions', 'Illinois Human Rights Commission', [['https://hrc.illinois.gov/decisions.html', 'hrc.illinois.gov Decisions (the page\'s table data, JSON, and one PDF a decision)']], 'ihrc', 'Listed by the server and read in the team member\'s browser on the data updates page (team); reviewed, then accepted'],
    ['Registered day and temporary labor agencies', 'Illinois Department of Labor', [['https://labor.illinois.gov/laws-rules/fls/day-temporary-labor.html', 'labor.illinois.gov (no API: the list of registered agencies, a PDF)']], 'dtla', 'Downloaded from the Department\'s page and uploaded on the data updates page (team), read in the browser, reviewed and accepted'],
    ['Public works debarred contractors', 'Illinois Department of Labor', [['https://labor.illinois.gov/laws-rules/conmed/debarred-contractors.html', 'labor.illinois.gov notice page (no API)']], 'idoldebar', 'Read from the Department\'s page by the server on the data updates page (team); reviewed, then accepted'],
    ['Private employment agencies with revoked or suspended licenses', 'Illinois Department of Labor', [['https://labor.illinois.gov/laws-rules/fls/private-employment-agencies-debarred.html', 'labor.illinois.gov notice page (no API)']], 'idolpea', 'Read from the Department\'s page by the server on the data updates page (team); reviewed, then accepted'],
    ['State contracts', 'Illinois Office of the Comptroller', [['https://illinoiscomptroller.gov/financial-reports-data/find-a-report/state-contracts', 'illinoiscomptroller.gov State Contracts (no API: each agency\'s contract list, read by the server)']], 'stcontracts', 'Read from the Comptroller\'s site by the server on the data updates page (team); reviewed, then accepted'],
    ['State grants (Catalog of State Financial Assistance, GATA)', 'State of Illinois, Governor\'s Office of Management and Budget', [['https://omb.illinois.gov/public/gata/csfa/ProgramList.aspx', 'omb.illinois.gov CSFA (no API: each program\'s award list, read by the server)']], 'stgrants', 'Read from the State\'s grant catalog by the server on the data updates page (team); reviewed, then accepted'],
    ['Federal contracts and grants', 'USAspending.gov (U.S. Department of the Treasury)', ['https://api.usaspending.gov/api/v2/bulk_download/awards/'], 'usasp', 'Requested from USAspending by the server on the data updates page (team); reviewed, then accepted']
    ['Property taxes and ownership'],
    ['Property tax incentives (Classes 6b, 7, 8 and others)', 'City of Chicago, Department of Planning and Development', [C('wy5s-xrw5')], 'pta', M.portal],
    ['Property tax-exempt parcels', 'Cook County Assessor', [K('vgzx-68gb')], 'taxex', M.portal],
    ['City services: fire and police stations, public schools, libraries, Park District buildings, senior centers, community service centers, workforce centers, public health clinics, warming and cooling centers', 'Chicago Fire Department, Chicago Police Department, Chicago Public Schools, Chicago Public Library, Chicago Park District, Department of Family and Support Services, Department of Public Health', [C('28km-gtjn'), C('z8bn-74gv'), C('pb6d-zzuh'), C('x8fc-8rcq'), C('vcti-mbcd'), C('qhfc-4cw2'), C('bspy-6mw8'), C('cs4s-nsna'), C('kcki-hnch'), C('h243-v2q5'), C('msrk-w9ih')], 'citysvc', M.portal],
    ['City-owned land (City-Owned Land Inventory)', 'City of Chicago, Department of Planning and Development', [C('aksk-kvfp')], 'cityland', M.portal],
    ['Property records: parcels, owners, taxpayers and assessed values', 'Cook County Assessor', [K('3723-97qp'), K('uzyt-m557')], 'parcels', M.portal],
    ['Delinquent property taxes (sold, forfeited or open)', 'Cook County Clerk', [['https://www.cookcountyclerkil.gov/property-taxes/delinquent-property-tax-search', 'cookcountyclerkil.gov (no API: the monthly delinquent property file)']], 'delinq', M.upload],
    ['Grants'],
    ['Small Business Improvement Fund', 'City of Chicago, Department of Planning and Development', [C('etqr-sz5x')], 'sbif', M.portal],
    ['TIF-funded projects (RDA and IGA)', 'City of Chicago, Department of Planning and Development', [C('mex4-ppfc')], 'tif', M.portal],
    ['TIF Works', 'City of Chicago, Department of Planning and Development', [C('v7gx-e2v6')], 'tifworks', M.portal],
    ['Neighborhood Opportunity Fund (Large and Small)', 'City of Chicago, Department of Planning and Development', [C('j7ew-b73u'), C('rym7-49n8')], 'nof', M.portal],
    ['Community Development Grants', 'City of Chicago, Department of Planning and Development', [['https://www.chicago.gov/cdg', 'chicago.gov/cdg (no API: the City\'s award lists)']], 'cdg', M.file],
    ['Paycheck Protection Program loans', 'U.S. Small Business Administration', [['https://data.sba.gov/dataset/ppp-foia', 'data.sba.gov PPP FOIA files']], 'ppp', 'Downloaded from SBA by the server on the data updates page (team); reviewed, then accepted']
    ['Health and safety'],
    ['Environmental permits, complaints, inspections and enforcement', 'City of Chicago, Department of Public Health (and the former Department of Environment)', [C('ir7v-8mc8'), C('fypr-ksnz'), C('i9rk-duva'), C('yqn4-3th2')], 'env', M.portal],
    ['Food inspections', 'City of Chicago, Department of Public Health', [C('4ijn-s7e5')], 'food', M.portal],
    ['Building violations and Administrative Hearings building cases', 'City of Chicago, Department of Buildings and Department of Administrative Hearings', [C('22u3-xenr'), C('6br9-quuz')], 'bldg', M.portal],
    ['Building permits', 'City of Chicago, Department of Buildings', [C('ydr8-5enu')], 'permits', M.portal],
    ['EPA facility compliance (air, water, hazardous waste, TRI)', 'U.S. Environmental Protection Agency (ECHO)', [['https://echo.epa.gov/files/echodownloads/echo_exporter.zip', 'echo.epa.gov ECHO Exporter (national file)']], 'echo', 'Downloaded from EPA by the server on the data updates page (team); reviewed, then accepted']
    ['Severe injury reports (OSHA)', 'U.S. Department of Labor, OSHA', [['https://www.osha.gov/severe-injury-reports', 'OSHA severe injury reports (CSV download)']], 'sir', 'Downloaded from OSHA, uploaded on the Data Updates page (administrator), reviewed and accepted; each upload adds to the reports already on the map']
    ['Toxics Release Inventory (chemicals released, by year)', 'U.S. Environmental Protection Agency', [['https://www.epa.gov/toxics-release-inventory-tri-program/tri-basic-data-files-calendar-years-1987-present', 'epa.gov TRI Basic Data Files (yearly CSVs)']], 'tri', 'Exported from EPA one year at a time, uploaded on the data updates page (team), reviewed and accepted']
    ['311 Service Requests (complaints chosen by the map team)', 'City of Chicago (311)', [['https://data.cityofchicago.org/resource/v6vf-nfxy.json', 'data.cityofchicago.org/resource/v6vf-nfxy.json']], 'sr311', 'Request types counted and chosen, then downloaded, on the Data Updates page (administrator), reviewed and accepted']
    ['Asbestos and demolition notifications', 'City of Chicago, Department of Environment', [C('qhb4-qx8k')], 'asb', M.portal],
    ['OSHA inspections and citations', 'U.S. Department of Labor, OSHA', ['https://apiprod.dol.gov/v4/get/OSHA/inspection/json', 'https://apiprod.dol.gov/v4/get/OSHA/violation/json'], 'osha', M.team],
    ['OSHA injury and illness reports (Form 300A summaries)', 'U.S. Department of Labor, OSHA Injury Tracking Application', [['https://www.osha.gov/Establishment-Specific-Injury-and-Illness-Data', 'osha.gov (no API: yearly data files)']], 'ita', M.file],
    ['OSHA injury report case details (Forms 300 and 301)', 'U.S. Department of Labor, OSHA Injury Tracking Application', [['https://www.osha.gov/Establishment-Specific-Injury-and-Illness-Data', 'osha.gov (no API: yearly data files)']], 'itac', M.upload],
    ['Labor and employment relations'],
    ['Wage and Hour Division compliance actions', 'U.S. Department of Labor, Wage and Hour Division', [['https://enforcedata.dol.gov/views/data_catalogs.php', 'DOL enforcement data catalog (national data file)']], 'whd', M.file],
    ['Professional licenses', 'Illinois Department of Financial and Professional Regulation', [['https://data.illinois.gov/resource/pzzh-kp68.json', 'data.illinois.gov/resource/pzzh-kp68.json']], 'idfpr', 'Downloaded on the Data Updates page (administrator), reviewed and accepted']
    ['Foreign worker visas and prevailing wages (H-1B, H-2B, PERM, PW)', 'U.S. Department of Labor, Office of Foreign Labor Certification', [['https://www.dol.gov/agencies/eta/foreign-labor/performance', 'OFLC Performance Data (disclosure .xlsx files)']], 'visa', 'Downloaded by the map team from OFLC and read in the browser on the Data Updates page (administrator), a fiscal year at a time; the current year again after each quarterly release']
    ['Union-avoidance consultant reports (Form LM-20)', 'U.S. Department of Labor, OLMS (via Labor Data, labordata.bunkum.us)', [['https://labordata.bunkum.us/lm20', 'labordata.bunkum.us/lm20 (Datasette JSON API)']], 'lm20', 'Downloaded on the Data Updates page (administrator), reviewed and accepted; each download gets every Chicago filing again']
    ['Layoff and closing notices (Illinois WARN Act)', 'Illinois Department of Commerce and Economic Opportunity', [['https://www.illinoisworknet.com/LayoffRecovery/Pages/IllinoisWARNData.aspx', 'Illinois workNet layoff data (Excel export, city set to Chicago)']], 'warn', 'Exported from Illinois workNet, uploaded on the data updates page (team), reviewed and accepted; each upload adds to the notices already on the map']
    ['Union representation petitions', 'National Labor Relations Board', [['https://www.nlrb.gov/search/case', 'nlrb.gov case search (no API)']], 'nlrb', M.team],
    ['Political Activity'],
    ['Ward alderpersons', 'City of Chicago, City Council', [C('htai-wnw4')], 'wards', M.portal],
    ['Political districts and officeholders (U.S. House, Illinois Senate and House, Cook County Board)', 'U.S. Census Bureau (TIGERweb); Cook County Clerk (Cook County GIS); Open States; congress-legislators', [['https://tigerweb.geo.census.gov/arcgis/rest/services/TIGERweb/tigerWMS_ACS2025/MapServer', 'TIGERweb: 119th Congressional and 2024 State Legislative Districts'], ['https://gis.cookcountyil.gov/traditional/rest/services/politicalBoundary/MapServer', 'Cook County GIS politicalBoundary map service'], ['https://open.pluralpolicy.com/data/', 'Open States current legislators (Illinois)'], ['https://github.com/unitedstates/congress-legislators', 'congress-legislators (U.S. House)']], 'districts', M.portal],
    ['City lobbyists', 'City of Chicago, Board of Ethics', [C('tq3e-t5yq')], 'lobby', M.portal],
    ['State lobbying entities', 'Illinois Secretary of State, Index Department', [['', 'No API: the Secretary of State\'s list of active lobbying entities']], 'slobby', M.file],
    ['Political contributions (IL)', 'Illinois State Board of Elections', [['https://www.elections.il.gov/', 'elections.il.gov (no API: campaign disclosure downloads)']], 'pol', M.upload],
    ['Federal campaign contributions', 'Federal Election Commission', [['https://www.fec.gov/data/browse-data/?tab=bulk-data', 'fec.gov bulk data files']], 'fedc', M.upload],
    ['News and maps'],
    ['News stories', 'Media Cloud online news archive, checked by the map team', [['https://www.mediacloud.org/', 'mediacloud.org']], '', 'Searched by the map team; team members add stories on the news page'],
    ['Zoning districts', 'City of Chicago, Department of Planning and Development', [C('dj47-wfun')], 'zoning', M.team],
    ['Community area boundaries', 'City of Chicago', [C('igwz-8jzy')], '', M.team],
    ['Licensed business lists (team view only)', 'Data Axle and Mergent (D&B), under license', [['', 'No public API: licensed exports']], '', 'Exports loaded by the map team; never shown to visitors', true]
  ];
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
  var DATES = null;
  function dates() { return DATES || (DATES = fetch('admin/data.php?f=sourcedates', { cache: 'no-cache' }).then(function (r) { return r.ok ? r.json() : {}; }).catch(function () { return {}; })); }
  function table(team, D) {
    var h = '<div class="m-scroll"><table class="m-table m-src-table"><thead><tr><th>Data</th><th>Source</th><th>API or file</th><th>Last updated on the map</th><th>How it is updated</th></tr></thead><tbody>';
    S.forEach(function (s) {
      if (s.length === 1) { h += '<tr class="m-src-g"><td colspan="5">' + esc(s[0]) + '</td></tr>'; return; }
      if (s[5] && !team) return;
      var api = s[2].map(function (a) {
        var u = Array.isArray(a) ? a[0] : a, t = Array.isArray(a) ? a[1] : a;
        return u ? '<a href="' + esc(u) + '" target="_blank" rel="noopener"><code>' + esc(t) + '</code></a>' : esc(t);
      }).join('<br>');
      var d = s[3] && D[s[3]], when = d && d.updated ? esc(d.updated) + (d.through ? '<br><span class="muted">records through ' + esc(d.through) + '</span>' : '') : (s[3] ? '<span class="muted">Not yet on the map</span>' : '<span class="muted">—</span>');
      h += '<tr><td><b>' + esc(s[0]) + '</b></td><td>' + esc(s[1]) + '</td><td class="m-src-api">' + api + '</td><td>' + when + '</td><td>' + esc(s[4]) + '</td></tr>';
    });
    return h + '</tbody></table></div>';
  }
  function init() {
    var doc = document.querySelector('.m-doc'); if (!doc || doc.querySelector('.m-tabs')) return;
    var team = !!document.querySelector('.m-team, .m-team-note');
    var sub = doc.querySelector('.m-sub');
    var tabs = document.createElement('div'); tabs.className = 'm-tabs'; tabs.setAttribute('role', 'tablist');
    tabs.innerHTML = '<button type="button" role="tab" data-mtab="methods">Methods</button><button type="button" role="tab" data-mtab="data-sources">Data sources table</button>';
    var methods = document.createElement('div'); methods.id = 'm-panel-methods'; methods.setAttribute('role', 'tabpanel');
    var after = sub || doc.querySelector('h1');
    var n = after.nextSibling; while (n) { var x = n.nextSibling; methods.appendChild(n); n = x; }
    var src = document.createElement('div'); src.id = 'm-panel-data-sources'; src.setAttribute('role', 'tabpanel'); src.hidden = true;
    src.innerHTML = '<h2 id="data-sources">Data sources</h2><p>Every source of the map\'s information: who publishes it, the address of its API (or of the file or page it comes from where it has none), when the map\'s copy was last updated and how it is updated. The <a href="#sources" data-mtab-go="methods">Sources</a> section of the methods says what each one shows and how it is joined to the businesses.</p><div class="m-src-body"><p class="muted">Loading the dates&hellip;</p></div>';
    after.after(tabs, methods, src);
    var toc = document.querySelector('.m-toc ol');
    if (toc && !toc.querySelector('[href="#data-sources"]')) { var li = document.createElement('li'); li.innerHTML = '<a href="#data-sources">Data sources table</a>'; toc.insertBefore(li, toc.children[2] || null); }
    var show = function (k, scroll) {
      var ds = k === 'data-sources';
      methods.hidden = ds; src.hidden = !ds;
      tabs.querySelectorAll('[data-mtab]').forEach(function (b) { var on = b.dataset.mtab === k; b.setAttribute('aria-selected', on); b.classList.toggle('on', on); });
      if (ds) dates().then(function (D) { src.querySelector('.m-src-body').innerHTML = table(team, D || {}); });
      if (scroll) (ds ? src : methods).scrollIntoView({ block: 'start' });
    };
    tabs.addEventListener('click', function (e) { var b = e.target.closest('[data-mtab]'); if (!b) return; show(b.dataset.mtab); history.replaceState(null, '', b.dataset.mtab === 'data-sources' ? '#data-sources' : location.pathname + location.search); });
    document.addEventListener('click', function (e) {
      var a = e.target.closest('a[href^="#"]'); if (!a) return;
      var id = a.getAttribute('href').slice(1);
      if (id === 'data-sources') { e.preventDefault(); show('data-sources', true); history.replaceState(null, '', '#data-sources'); }
      else if (methods.hidden && methods.contains(document.getElementById(id))) show('methods');
    });
    show(location.hash === '#data-sources' ? 'data-sources' : 'methods', location.hash === '#data-sources');
    window.addEventListener('hashchange', function () { if (location.hash === '#data-sources') show('data-sources', true); else if (methods.hidden && location.hash) { show('methods'); var t = document.getElementById(location.hash.slice(1)); if (t) t.scrollIntoView(); } });
  }
  window.GLSourcesTab = { init: init };
})();
