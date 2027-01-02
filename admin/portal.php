<?php
/* Greater Lawndale Healthy Work Map - refreshing the City of Chicago data portal sources (admin/sources.php).
 *
 * Each source is downloaded from the City's data portal (the same way the business licenses are), rebuilt into the
 * map's files, and staged in admin/private/portal/<source>/ with a summary of what changed. Nothing reaches the map until
 * an administrator accepts it; the files it replaces are kept in data/backup/portal/.
 *
 * The rebuild keeps everything the map team decided by hand: which business a record belongs to (the match), names,
 * industry codes, places left out. Records that are new since the last refresh are handled by the rules used when the
 * West Side and Southwest Side were added: places are joined to a business at the same address with a similar name in the
 * browser (or by license number, for food inspections), a place with no match gets a record of its own when it is
 * recent enough, and nothing named only for a person is put on the map by itself.
 *
 * Rules for names of people and estimated industry codes: admin/private/portal_rules.json. Street grid for placing
 * contract vendors' addresses: admin/private/portal_grid.json.
 */
if (!defined('GL_ADMIN')) { http_response_code(403); exit; }

// the dataset IDs (data.cityofchicago.org/d/<id>, or on the 'base' portal); if the City or County replaces a dataset, change its ID here
const PORTAL_SOURCES = [
  'contracts' => ['title' => 'City contracts', 'ids' => ['rsxa-ify5'], 'files' => ['contracts.json', 'contract_records/'],
    'about' => 'Contracts and their revisions approved since 1/1/2007, for vendors at addresses in the 23 community areas.'],
  'food' => ['title' => 'Food inspections', 'ids' => ['4ijn-s7e5'], 'files' => ['food.json', 'food_records/', '../admin/private/food_review.json'],
    'about' => 'Food inspections since 7/1/2018 in the 23 community areas, with the violations cited.'],
  'env' => ['title' => 'Environmental records', 'ids' => ['ir7v-8mc8', 'fypr-ksnz', 'i9rk-duva', 'yqn4-3th2'], 'files' => ['env.json', 'env_records/'],
    'about' => 'Environmental permits, complaints, inspections and enforcement cases (four datasets) in the 23 community areas.'],
  'sbif' => ['title' => 'Small Business Improvement Fund', 'ids' => ['etqr-sz5x'], 'files' => ['sbif.json'],
    'about' => 'Small Business Improvement Fund grants in the 23 community areas.'],
  'tif' => ['title' => 'TIF-funded projects', 'ids' => ['mex4-ppfc'], 'files' => ['tif.json'],
    'about' => 'TIF-funded redevelopment (RDA) and intergovernmental (IGA) projects in the 23 community areas.'],
  'pta' => ['title' => 'Property tax incentives', 'ids' => ['wy5s-xrw5'], 'files' => ['pta.json'],
    'about' => 'Cook County property tax incentives (classes 6b, 7a to 7d, 8 and C) the City has supported since 2021 (Financial Incentive Projects - Property Tax Abatement - 2021-Current): the estimated tax savings, project cost, jobs and dates. Each project joins the business at its address with a similar name, or is shown on its own.'],
  'tifworks' => ['title' => 'TIF Works', 'ids' => ['v7gx-e2v6'], 'files' => ['tifworks.json'],
    'about' => 'TIF Works workforce training grants in the 23 community areas.'],
  'nof' => ['title' => 'Neighborhood Opportunity Fund', 'ids' => ['j7ew-b73u', 'rym7-49n8'], 'files' => ['nof.json'],
    'about' => 'Neighborhood Opportunity Fund grants (Large and Small, two datasets) in the 23 community areas.'],
  'county' => ['title' => 'Cook County bids', 'ids' => ['32au-zaqn'], 'base' => 'https://datacatalog.cookcountyil.gov', 'files' => ['cookcounty.json', 'cookcounty_bids.json'],
    'about' => 'Bids (not awards) opened by Cook County\'s Office of the Chief Procurement Officer (Procurement - Bid Tabulations): every bid by a company in Chicago or Cicero, and the other bids on the same solicitations. Each bidder is joined to the business on the map with the same name.'],
  'county_awards' => ['title' => 'Cook County awarded contracts', 'ids' => ['qh8j-6k63'], 'base' => 'https://datacatalog.cookcountyil.gov', 'files' => ['cookcounty_award_vendors.json', 'cookcounty_awards/'],
    'about' => 'New contracts and amendments Cook County awarded (Procurement - Awarded Contracts & Amendments). The County lists no address or city for its vendors, so a vendor goes on a business by name: by itself when a company of that name also bid from Chicago or Cicero, otherwise when a team member confirms it.'],
  'owners' => ['title' => 'Business owners', 'ids' => ['ezma-pppn'], 'files' => ['owners.json'],
    'about' => 'Owners and officers listed with the license accounts of the businesses on the map.'],
  'wards' => ['title' => 'Ward alderpersons', 'ids' => ['htai-wnw4'], 'files' => ['wards.json'],
    'about' => 'Each ward\'s alderperson and ward office (Ward Offices), shown with the wards in the Map tab and in a ward\'s popup.'],
  'bldg' => ['title' => 'Building violations and hearing cases', 'ids' => ['22u3-xenr', '6br9-quuz'], 'files' => ['bldg.json', 'bldg_rows.json'],
    'about' => 'Building code violations the Department of Buildings recorded (Building Violations), and the building code cases at the Department of Administrative Hearings (Ordinance Violations), at addresses in the 23 community areas where a place is already on the map. Every violation status is downloaded (open, complied, no entry).'],
  'asb' => ['title' => 'Asbestos and demolition notifications', 'ids' => ['qhb4-qx8k'], 'files' => ['asb.json'],
    'about' => 'Notices of intent for asbestos abatement and demolition filed with the City (Asbestos and Demolition Notification), at addresses in the 23 community areas where a place is already on the map. The notice names the building\'s owner or the contractor, so it is shown on every place at its address.'],
  'pay' => ['title' => 'City payments to contract vendors', 'ids' => ['pkr3-4xv7'], 'files' => ['payments.json'],
    'about' => 'What the City has paid the vendors on the map that hold City contracts (the Payments dataset: every voucher paid, with the payee, amount, check date, department and contract number). It has no vendor ID or address, so a payment is joined by its contract number to the vendor holding that contract; a direct voucher (DV, a payment without a contract) is joined only where the payee\'s name is exactly one of a vendor\'s names on its contracts. Download the City contracts first, so payments under new contracts are found. It takes several minutes.'],
  'parcels' => ['title' => 'Property records (Cook County Assessor)', 'ids' => ['3723-97qp', 'uzyt-m557'], 'base' => 'https://datacatalog.cookcountyil.gov', 'files' => ['parcels.json'],
    'about' => 'For every address with a place on the map: the parcels there, their owners and taxpayers as the Assessor lists them (the Assessor says these are only intermittently updated), their class and latest assessed values, with an estimated market value. The mailing addresses are shown to the team only. Joined by street address, so a parcel shows on every place at its address. Download the licenses and other sources first, so new addresses are looked up. It takes several minutes.'],
  'delinq' => ['title' => 'Delinquent property taxes (Cook County Clerk)', 'ids' => [], 'upload' => true, 'files' => ['delinq.json'],
    'link' => 'https://www.cookcountyclerkil.gov/property-taxes/delinquent-property-tax-search', 'linkText' => 'the Cook County Clerk\'s delinquent property tax page',
    'about' => 'Property taxes sold at the tax sale, forfeited or still open, for the parcels in the map\'s property records. On the Clerk\'s delinquent property tax page, download the full delinquent property file (updated monthly) and upload it here as it comes (CSV or text, or zipped). Download the property records (Cook County Assessor) first. It replaces the delinquent taxes on the map.'],
  'permits' => ['title' => 'Building permits', 'ids' => ['ydr8-5enu'], 'files' => ['permits.json'],
    'about' => 'Building permits the City\'s Department of Buildings has issued since 2016 (new construction, renovation, electrical, demolition, signs and others) at addresses where a place is already on the map, in the 23 community areas. A permit is shown on every place at its address, with the owners, contractors, architects and others named on it (their city and ZIP for the team only). It takes a few minutes.'],
  'echo' => ['title' => 'EPA facility compliance (ECHO)', 'ids' => [], 'from' => 'EPA', 'files' => ['echo.json'], 'link' => 'https://echo.epa.gov', 'linkText' => 'EPA\'s ECHO',
    'about' => 'Facilities EPA and Illinois regulate under the air, water and hazardous waste laws (and TRI and greenhouse gas reporting), with their inspections, enforcement actions, penalties and compliance status, from EPA\'s ECHO Exporter. Download reads EPA\'s national file (about 400 MB) and keeps the facilities in the 23 community areas at addresses with a place on the map. It takes 5 to 15 minutes.'],
  'ppp' => ['title' => 'Paycheck Protection Program loans (SBA)', 'ids' => [], 'from' => 'SBA', 'files' => ['ppp.json'], 'link' => 'https://data.sba.gov/dataset/ppp-foia', 'linkText' => 'SBA\'s PPP data',
    'about' => 'PPP loans from 2020 and 2021: amount, date, jobs reported, lender and forgiveness. Download reads all of SBA\'s PPP files (about 1 GB in all, one file at a time) and keeps loans to borrowers at a place on the map with a name like the borrower\'s; loans to sole proprietors under their own names are left out, and so are owners\' demographics. The program has ended, so this needs downloading only once. It takes 15 to 30 minutes.'],
  'usasp' => ['title' => 'Federal contracts and grants (USAspending)', 'ids' => [], 'from' => 'USAspending', 'files' => ['usasp.json'], 'link' => 'https://www.usaspending.gov', 'linkText' => 'USAspending.gov',
    'about' => 'Federal prime contracts and grants since fiscal 2017 to recipients in Cook County, from USAspending.gov\'s bulk download, joined to places on the map with the recipient\'s name and address. USAspending prepares the file first, so it can take 10 to 40 minutes.'],
  'dtla' => ['title' => 'Registered day and temporary labor agencies (Illinois Department of Labor)', 'ids' => [], 'upload' => true, 'accept' => '.pdf,.csv,application/pdf,text/csv', 'pdfHead' => 'Name|Address|City|Branch', 'files' => ['dtla.json'],
    'link' => 'https://labor.illinois.gov/laws-rules/fls/day-temporary-labor.html', 'linkText' => 'the Department of Labor\'s Day and Temporary Labor Services Act page',
    'about' => 'The agencies and branch offices registered with the Illinois Department of Labor under the Day and Temporary Labor Services Act, which must register before placing day or temporary workers (a client company using an unregistered agency breaks the law too). On the Department\'s page, download the list of registered agencies (a PDF, updated every few months) and choose it here: this page reads the PDF in your browser and uploads the table. A branch at an address with a place on the map joins the place there with a like name; a temporary help service on the map (NAICS 561320) whose name is not on the list is marked as not found on it (it may be registered under another name). Each upload replaces the last.'],
  'idoldebar' => ['title' => 'Public works debarred contractors (Illinois Department of Labor)', 'ids' => [], 'from' => 'the Illinois Department of Labor', 'files' => ['idoldebar.json'],
    'link' => 'https://labor.illinois.gov/laws-rules/conmed/debarred-contractors.html', 'linkText' => 'the Department of Labor\'s debarred contractors notice',
    'about' => 'Contractors the Department of Labor has barred from public works contracts for four years after violating the Prevailing Wage Act twice, and firms named with them, from the Department\'s notice page. The notice gives no address, so a contractor is joined to a place on the map only when its name is that place\'s name and fits no other place. Download takes a few seconds; the page\'s other lines are listed in the update\'s details, in case its wording changes.'],
  'idolpea' => ['title' => 'Private employment agencies, licenses revoked or suspended (Illinois Department of Labor)', 'ids' => [], 'from' => 'the Illinois Department of Labor', 'files' => ['idolpea.json'],
    'link' => 'https://labor.illinois.gov/laws-rules/fls/private-employment-agencies-debarred.html', 'linkText' => 'the Department of Labor\'s revoked or suspended agencies notice',
    'about' => 'Private employment agencies whose licenses the Department of Labor has revoked or suspended, from the Department\'s notice page (often none). Joined to a place on the map only by a name that fits that place alone. Download takes a few seconds.'],
  'idphnh' => ['title' => 'Nursing home violations (Illinois Department of Public Health)', 'ids' => [], 'from' => 'the Department of Public Health', 'files' => ['idphnh.json'],
    'link' => 'https://dph.illinois.gov/topics-services/health-care-regulation/nursing-homes/violator-quarterly-reports.html', 'linkText' => 'the Department\'s quarterly reports of nursing home violations',
    'about' => 'Nursing homes the Illinois Department of Public Health has cited under the Nursing Home Care Act, from its quarterly reports since 2017: the facility, the operating company (licensee), the survey date, each violation\'s type (AA, the most serious: a violation that caused a resident\'s death; A: a substantial probability of death or serious harm; then B and C) with the sections of the Code and the fine, the total, any final order, and a link to the Department\'s notice. Kept: facilities in Chicago, joined to the place at the address with a like name, or to the places there when there are three or fewer. Download reads every quarterly report again (about 40 pages), so later reports and corrections come in by themselves; it takes a minute or two.'],
  'dceoca' => ['title' => 'State incentive progress reports (DCEO Corporate Accountability)', 'ids' => [], 'from' => 'DCEO\'s Corporate Accountability site', 'files' => ['dceoca.json'],
    'link' => 'https://dceoapps.ildceo.net/ilcorpacct/corpacct/ProgressReport.aspx', 'linkText' => 'DCEO\'s Corporate Accountability progress reports',
    'about' => 'The yearly progress reports companies receiving State economic development assistance (EDGE tax credits, Enterprise Zone and High Impact Business exemptions, State grants and loans) must file with the Department of Commerce and Economic Opportunity under the Corporate Accountability for Tax Expenditures Act: the assistance and agreement, the project site\'s address, employees when the company applied and at the end of the year by job classification (with average wages and the gain or loss), the jobs the agreement says will be created and retained, planned hires, whether the assistance cut jobs at another Illinois site, and the company\'s explanation of any shortfall. Download reads the list for the last five report years and every report for a project site in Chicago (a PDF each); a report joins the place at its address with a like name, or the one place there. It takes a few minutes.'],
  'edge' => ['title' => 'EDGE tax credit agreements (DCEO)', 'ids' => [], 'from' => 'DCEO', 'files' => ['edge.json'],
    'link' => 'https://dceo.illinois.gov/expandrelocate/incentives/edgeagreements.html', 'linkText' => 'DCEO\'s EDGE Agreements page',
    'about' => 'EDGE (Economic Development for a Growing Economy) tax credit agreements DCEO has signed since 2015: the company, the date, the project location, the new and retained jobs the company must reach to earn the credit, the estimated value of the credit, whether the site is in an underserved area, and the agreement itself. Kept: agreements for Chicago locations. The list gives towns, not street addresses, so an agreement joins the place named in the company\'s Corporate Accountability report (download the State incentive progress reports first), or else a place whose name is the company\'s and fits no other place. Download takes a few seconds.'],
  'ihrc' => ['title' => 'Discrimination and harassment decisions (Illinois Human Rights Commission)', 'ids' => [], 'browserRead' => true, 'from' => 'the Human Rights Commission', 'files' => ['ihrc.json'],
    'link' => 'https://hrc.illinois.gov/decisions.html', 'linkText' => 'the Commission\'s decisions',
    'about' => 'Decisions of the Illinois Human Rights Commission on charges of discrimination, harassment and retaliation under the Illinois Human Rights Act (some 6,000 since 2001). The Commission\'s list names the parties but not the outcome, so a decision is kept when its respondent\'s name is the name of a single place on the map, and its outcome is read from the decision itself: found discrimination or harassment, dismissed, IDHR\'s dismissal upheld on review, sent back to IDHR, settled or withdrawn, or unclear. The public map shows only decisions that found discrimination or harassment; the team sees all, each with its outcome. (The Department of Human Rights\' yearly report of findings employers disclose gives totals only, without names.)'],
  'iwcc' => ['title' => 'Workers\' compensation decisions (Illinois Workers\' Compensation Commission)', 'ids' => [], 'browserRead' => true, 'from' => 'the Workers\' Compensation Commission', 'files' => ['iwcc.json'],
    'readList' => 'sources.php?iwcc_list=1', 'readPdf' => 'sources.php?iwcc_pdf=', 'readMode' => 'iwcc', 'readButton' => 'Read the monthly indexes and preview',
    'readNote' => 'Your browser does this part: the server lists the Commission\'s monthly indexes of its decisions that have not been read yet (from 2018 on; from 2022 on it also reads each month\'s decisions, some 700 pages a month, to find where each case was heard, so the first run takes most of an hour; after that, only new months), your browser reads each one (keep this page open), and the server keeps the employer\'s side of each case and joins it to the map.',
    'link' => 'https://iwcc.illinois.gov/resources/resources-for/decisions.html', 'linkText' => 'the Commission-level decisions',
    'about' => 'Commission-level decisions of the Illinois Workers\' Compensation Commission (some 400 a year since 2014): appeals of arbitrators\' decisions on workers\' injury claims, and the Insurance Compliance Division\'s cases against employers that failed to carry workers\' compensation insurance. Each month\'s index names the parties, the case and the proceeding, but not the outcome. Only the employer\'s side of each case name is kept, never the worker\'s name; a decision is joined to the map when the employer\'s name is the name of a single place on the map. The Commission\'s page may drop old months, so each update adds the new months to the decisions already kept. These are only the disputed claims that reached the Commission, not all of an employer\'s injuries or claims.'],
  'irs' => ['title' => 'Tax-exempt organizations (IRS)', 'ids' => [], 'orUpload' => true, 'from' => 'the IRS', 'files' => ['irs.json'],
    'link' => 'https://www.irs.gov/charities-non-profits/exempt-organizations-business-master-file-extract-eo-bmf', 'linkText' => 'the IRS\'s Exempt Organizations Business Master File',
    'about' => 'Every organization in Illinois the IRS recognizes as tax-exempt (some 60,000; the IRS refreshes the file monthly), with its EIN, its kind under section 501(c) (a charity, a labor union, a business league, an employees\' benefit fund...), whether it is a church, a school or a hospital, its activity code, and the assets, income and revenue on its latest return. Chicago\'s organizations join the place of their name at their address; labor unions, employee benefit funds, workforce programs, worker centers and rights groups, and business leagues and chambers in the map area become places of their own where the map has none; and the owners of tax-exempt parcels are matched to their IRS records, which says what kind of organization owns each. Organizations covered by a group ruling (many Catholic parishes, for one) may not be listed on their own. The organization\'s "in care of" name is not kept.'],
  'stgrants' => ['title' => 'State grants (GATA)', 'ids' => [], 'from' => 'the State\'s grant catalog', 'files' => ['stgrants.json'],
    'link' => 'https://omb.illinois.gov/public/gata/csfa/ProgramList.aspx', 'linkText' => 'the Catalog of State Financial Assistance',
    'about' => 'Grants State agencies award under each program of the Catalog of State Financial Assistance (the Grant Accountability and Transparency Act, GATA, run by the Governor\'s Office of Management and Budget): the award, the grantee, the program and agency, the dates and the amount, for the State fiscal years from two years ago on. The catalog gives the grantee\'s name but no address, so a grantee is joined to a place on the map only when its name is that place\'s name and fits no other place; nothing named for a person is joined, and no grant adds a place of its own. Download reads every program\'s award lists (some 1,600 programs); it takes 10 to 20 minutes.'],
  'stcontracts' => ['title' => 'State contracts (Illinois Comptroller)', 'ids' => [], 'from' => 'the Illinois Comptroller', 'files' => ['stcontracts.json'],
    'link' => 'https://illinoiscomptroller.gov/financial-reports-data/find-a-report/state-contracts', 'linkText' => 'the Comptroller\'s State Contracts page',
    'about' => 'Contracts State agencies file with the Illinois Comptroller (construction, professional services, leases, grants and the rest), every agency, for the Comptroller\'s three fiscal years: the vendor, agency, contract number and amount, and, for the contracts joined to a place, the type, award code, class, dates, amount spent and a link to the Comptroller\'s record. The Comptroller lists a vendor\'s name, cut to 30 characters, and no address, so a vendor is joined to a place on the map only when its name is that place\'s name (or, cut short, begins it) and fits no other place; nothing named for a person is joined, and no contract adds a place of its own. Grants the Comptroller lists that are also in the State grants are shown there, not counted twice. It takes 10 to 20 minutes.'],
  'sr311' => ['title' => '311 complaints', 'ids' => ['v6vf-nfxy'], 'files' => ['sr311.json'], 'types' => true,
    'about' => 'Complaints made to the City\'s 311 service about a business, a building or a work site (restaurant and sanitation complaints, building and permit complaints, illegal dumping, rats, unlicensed businesses and others), over the past five years, joined to the places at the request\'s address where there are three or fewer. First count the request types (the City\'s 311 data has about a hundred, most of them requests for a City service), tick the ones to put on the map and save the choice; then download. A request is a complaint, not a finding. Who made it is not in the City\'s data.'],
  'warn' => ['title' => 'Layoff and closing notices (Illinois WARN)', 'ids' => [], 'upload' => true, 'multi' => true, 'range' => true, 'files' => ['warn.json'],
    'link' => 'https://www.illinoisworknet.com/LayoffRecovery/Pages/IllinoisWARNData.aspx', 'linkText' => 'Illinois workNet\'s WARN data',
    'about' => 'Notices employers file before mass layoffs and closings, with the number of workers affected. On Illinois workNet\'s WARN data page, search with the city set to Chicago (not a keyword) for the months you want, export to Excel and upload the .xlsx here as it comes. Upload one export or several; each notice is kept by its ID, so later exports add new notices and update ones already here.'],
  'fmcsa' => ['title' => 'Motor carrier registrations (FMCSA)', 'ids' => ['az4n-8mr2'], 'base' => 'https://data.transportation.gov', 'from' => 'data.transportation.gov', 'files' => ['fmcsa.json', '../admin/private/fmcsa_team.json'],
    'link' => 'https://data.transportation.gov/d/az4n-8mr2', 'linkText' => 'FMCSA\'s Company Census File',
    'about' => 'Trucking and bus companies, and businesses running their own trucks, registered with the Federal Motor Carrier Safety Administration (a USDOT number), from the registration (MCS-150) each must keep up to date: the physical address, interstate or intrastate operation, for-hire or private, power units, drivers and CDL drivers, hazardous materials, cargo carried, mileage, the MC docket number and any FMCSA safety rating. Download reads the active registrations in the map area\'s ZIP codes (the file is updated daily). A carrier at an address with a place on the map of a like name joins that place. A carrier registered under a person\'s name is skipped (most likely a home address). Any other carrier goes on a list for the team to review, in the update\'s details, before it becomes a place: many small carriers are owner-operators registered at home. Company officers\' names are for the team only. It takes a minute or two.'],
  'districts' => ['title' => 'Political districts and officeholders (Census TIGERweb, Cook County GIS, Chicago Data Portal, Open States, congress-legislators)', 'ids' => [], 'base' => 'https://gis.cookcountyil.gov', 'files' => ['districts.geojson'],
    'link' => 'https://gis.cookcountyil.gov/traditional/rest/services/politicalBoundary/MapServer', 'linkText' => 'Cook County GIS political boundaries',
    'about' => 'U.S. House, Illinois Senate, Illinois House, Cook County Board and Board of Review districts, Chicago police districts (District Councils), Chicago Board of Education subdistricts, and Circuit Court of Cook County judicial subcircuits and municipal districts reaching into Cook County (the maps in force since the 2022 election: the U.S. House and Illinois legislative districts whole, from the Census Bureau\'s TIGERweb; the County Board districts from Cook County GIS), with who holds each seat, for the map backgrounds and outlines. Download reads the boundaries again and refreshes the officeholders: Illinois senators and representatives from Open States\' current-members file; Illinois members of the U.S. House from the congress-legislators project (a seat changes only where its term began on or after the one listed, so a file not yet updated for a new Congress changes nothing). Cook County Board and Board of Review commissioners, police District Council members and Board of Education members are not kept in any machine-readable list, so their names stay as listed until the team updates them by hand (next changes: the Board of Education members-elect on January 15, 2027, and the District Council election in February 2027). Check the listed changes before accepting. The 105th Illinois General Assembly is seated January 13, 2027: run this again after that date.'],
  'census' => ['title' => 'Population (U.S. Census Bureau, American Community Survey)', 'ids' => [], 'base' => 'https://api.census.gov', 'census' => true, 'files' => ['census_pop.json'],
    'link' => 'https://www.census.gov/programs-surveys/acs', 'linkText' => 'the American Community Survey',
    'about' => 'Population estimates for ZIP codes, community areas, wards and neighborhoods, from the Census Bureau\'s American Community Survey 5-year estimates (total population, table B01003), with margins of error. ZIP codes come straight from the survey (as ZIP Code Tabulation Areas), with every yearly release back to 2011; community areas, wards and neighborhoods are not Census areas, so their totals add up the block groups whose centers fall in them. They show in the tooltips of those map backgrounds and in a Population tab of the ZIP code popups, as denominators for rates. The Current Population Survey is not used: it has no estimates below the state. The Census Bureau publishes a new 5-year release each December; download once a year.'],
  'ideswww' => ['title' => 'Jobs and workplaces by ZIP code (IDES, Where Workers Work)', 'ids' => [], 'upload' => true, 'years' => true, 'accept' => '.zip,.pdf,.json,application/zip,application/x-zip-compressed,application/pdf,application/json', 'wwwPdf' => true, 'files' => ['ideswww.json'],
    'link' => 'https://ides.illinois.gov/resources/labor-market-information/where-workers-work.html', 'linkText' => 'IDES\'s Where Workers Work page',
    'about' => 'Private-sector jobs covered by unemployment insurance in each Chicago ZIP code, by industry sector, and the number of covered establishments in each ZIP code since 2006, from the yearly Where Workers Work report of the Illinois Department of Employment Security (published each December with March figures). IDES publishes only these totals: its employer records are confidential by law. On IDES\'s page, download a year\'s ZIP file (not the Excel file, which has only some of the tables) and choose it here: this page reads its spreadsheets in your browser and uploads the tables. A year\'s PDF works too, but can miss tables IDES printed as pictures (2024 has five). Leave out the September 2020 special edition. Each report also gives every ZIP code\'s jobs and workplaces in each of the past twenty years. Upload one report for each year you want to compare (IDES\'s page has ZIPs back to 2017): each is kept, and uploading a year again replaces only that year. The map shows them as a layer of ZIP code circles with a year to choose, how many of each ZIP code\'s jobs the map already accounts for, and the trend over the years.'],
  'idfpr' => ['title' => 'Illinois professional licenses (IDFPR)', 'ids' => ['pzzh-kp68'], 'base' => 'https://data.illinois.gov', 'from' => 'data.illinois.gov', 'files' => ['idfpr.json', 'idfpr_zip.json', 'idfpr_people/'],
    'link' => 'https://data.illinois.gov/d/pzzh-kp68', 'linkText' => 'the State\'s professional licensing dataset',
    'about' => 'Every license the Illinois Department of Financial and Professional Regulation issues (nurses, barbers and cosmetologists, pharmacies, real estate, funeral directors, engineers, collection agencies and some 100 more), with any discipline. The State gives a city and ZIP code, not a street address. Licenses held by a business are joined to the place in the same ZIP code with a like name (or, a looser match, sharing a distinctive word of it); licenses held by individuals are counted by ZIP code and license type on a separate layer, which the team can open to list a ZIP\'s licensees of a type with every column the State publishes. Kept: licenses with a ZIP code in the map area, current or ended in the past five years. Takes several minutes.'],
  'visa' => ['title' => 'Foreign worker visas and prevailing wages (DOL: H-1B, H-2B, PERM)', 'ids' => [], 'from' => 'your computer', 'years' => true, 'fyPick' => true, 'files' => ['visa.json'],
    'link' => 'https://www.dol.gov/agencies/eta/foreign-labor/performance', 'linkText' => 'OFLC\'s Performance Data page',
    'about' => 'Applications employers file with the U.S. Department of Labor to hire workers on H-1B visas (labor condition applications, with their additional worksites), H-2B visas (temporary non-farm work, with a job contractor\'s clients and the foreign labor recruiters named) and for permanent labor certification (PERM, the first step of an employer-sponsored green card), and the prevailing wages the Department sets for these jobs: the job, the workers, the wage offered and the wage required. The Department\'s site turns the server away and its files are large, so they are read here in your browser and only the Chicago rows are sent. A federal fiscal year at a time (October to September; the years below are fiscal years); each quarter the Department adds to the current year\'s files, so read the current year again after each release. Kept: filings whose worksite is in Chicago, joined to the place at the worksite with the employer\'s name (or the client\'s, for a worker placed at a client).'],
  'lm20' => ['title' => 'Union-avoidance consultant reports (OLMS LM-20)', 'ids' => [], 'from' => 'Labor Data', 'files' => ['lm20.json'],
    'link' => 'https://labordata.bunkum.us/lm20', 'linkText' => 'Labor Data\'s LM-20 database',
    'about' => 'Reports labor relations consultants file with the U.S. Department of Labor within 30 days of agreeing to persuade an employer\'s workers about unionizing (or to gather information on them or a union): the employer, the consultant, the work and the workers it targets, and the union. Downloaded from Forest Gregg\'s Labor Data project, which copies every filing from the Department\'s Online Public Disclosure Room each night; every filing links to the Department\'s original. To update, click Download: it takes a minute and gets every Chicago filing again, so new ones and amendments come in by themselves. Filings that can\'t be joined to a place are listed on this card.'],
  'sir' => ['title' => 'Severe injury reports (OSHA)', 'ids' => [], 'upload' => true, 'multi' => true, 'range' => true, 'rangeWords' => ['Reports', 'injuries from', 'reports'], 'files' => ['sir.json'],
    'link' => 'https://www.osha.gov/severe-injury-reports', 'linkText' => 'OSHA\'s severe injury reports page',
    'about' => 'Reports employers must make to OSHA within 24 hours of a work-related inpatient hospitalization, amputation or loss of an eye, with OSHA\'s summary of what happened. On OSHA\'s severe injury reports page, download the data for Illinois (or all states) and upload the CSV here; each upload adds to the reports already on the map. Kept: reports at Chicago addresses, joined to the place with the employer\'s name at the address, or to the places there if there are three or fewer.'],
  'tri' => ['title' => 'Toxics Release Inventory (EPA)', 'ids' => [], 'upload' => true, 'multi' => true, 'years' => true, 'files' => ['tri.json'],
    'link' => 'https://www.epa.gov/toxics-release-inventory-tri-program/tri-basic-data-files-calendar-years-1987-present', 'linkText' => 'EPA\'s TRI Basic Data Files',
    'about' => 'Toxic chemicals that facilities report releasing or transferring each year. On EPA\'s TRI Basic Data Files page, choose a year and Illinois, download the CSV, and upload it here: one year at a time, or several years at once. A year you upload replaces that year on the map; the other years stay.'],
  'taxex' => ['title' => 'Property tax-exempt parcels', 'ids' => ['vgzx-68gb'], 'base' => 'https://datacatalog.cookcountyil.gov', 'files' => ['taxex.json'],
    'about' => 'Parcels the Cook County Assessor lists as exempt from property tax (Property Tax-Exempt Parcels): property of religious, charitable and educational organizations and of units of government, each tax year from 2022 on, at addresses in the 23 community areas where a place is already on the map. The parcel\'s owner is not necessarily the business there, so it is shown on every place at its address. Download reads Chicago\'s parcels from the County portal (about 250,000 rows; it takes several minutes).'],
  'citysvc' => ['title' => 'City services: fire and police stations, schools, libraries, parks, senior, community service and workforce centers, clinics', 'ids' => ['28km-gtjn', 'z8bn-74gv', 'pb6d-zzuh', 'x8fc-8rcq', 'vcti-mbcd', 'qhfc-4cw2', 'bspy-6mw8', 'cs4s-nsna', 'kcki-hnch', 'h243-v2q5', 'msrk-w9ih'], 'files' => ['citysvc.json'],
    'about' => 'City datasets of public facilities: Fire Stations, Police Stations, Chicago Public Schools School Locations, Chicago Public Library locations, Senior Centers, Community Service Centers and Workforce Centers (Family and Support Services), the Department of Public Health\'s clinics, and the Chicago Park District\'s buildings people use or work in (fieldhouses, gyms, pools, cultural centers, offices, maintenance buildings, garages, greenhouses; comfort stations, sheds, shelters and gazebos are left out). Each facility in the 23 community areas is a public place on the map, confirmed by the City\'s records; where a place is already on the map at its address (a listing from Data Axle, say), the facility confirms it and gives it its name. Warming and Cooling Centers are marked on the places they are in (most are libraries, Park District buildings and senior centers), not added as places. If a dataset can\'t be read, the summary says why and the others still come.'],
  'cityland' => ['title' => 'City-owned land', 'ids' => ['aksk-kvfp'], 'files' => ['cityland.json', 'cityland_parcels.json'],
    'about' => 'The City-Owned Land Inventory: parcels the City owns, leases or has sold, with the department managing each, its size, value, zoning and whether it is offered for sale. The parcels the City owns or leases now in the 23 community areas are a map layer of their own (City-owned land, in the bar above the map); every parcel at the address of a place on the map is joined to that place, and a City office there is confirmed by it.'],
  'cert' => ['title' => 'Certified firms (MBE, WBE and others)', 'ids' => [], 'upload' => true, 'files' => ['cert.json'],
    'link' => 'https://chicago.mwdbe.com', 'linkText' => 'the City\'s directory of certified firms',
    'about' => 'Firms certified by the City or Cook County as minority-, women-, veteran- or disability-owned businesses (MBE, WBE, VBE, BEPD) or as disadvantaged business enterprises (DBE, ACDBE). Search the directory at chicago.mwdbe.com, download the results (the CSV it gives) and upload it here. A firm is joined to a place on the map only when its physical address is the place\'s and its name is like the place\'s. Owners\' ethnicity, phone and email are not kept. It replaces the certified firms on the map.'],
  'lobby' => ['title' => 'City lobbyists', 'ids' => ['tq3e-t5yq'], 'files' => ['lobby.json'],
    'about' => 'Lobbyists registered with the Board of Ethics (Lobbyist Data - Lobbyists), joined to a place on the map only where they give its address and their employer has its name.'],
  'pol' => ['title' => 'Political contributions (IL)', 'ids' => [], 'upload' => true, 'files' => ['pol.json', 'pol_rows.json'],
    'link' => 'https://www.elections.il.gov/CampaignDisclosure/DownloadList.aspx', 'linkText' => 'the State Board of Elections\' campaign disclosure data',
    'about' => 'Gifts from organizations to Illinois political committees, from the receipts the committees report to the State Board of Elections. Upload the receipts file (CSV or tab-separated, or zipped as .zip or .gz) with the State Board\'s columns (ID, CommitteeID, LastOnlyName, FirstName, RcvDate, Amount, Address1, City, D2Part, Archived, CommitteeName, TypeOfCommittee, CmtePartyAffiliation). It replaces the contributions on the map.'],
  'fedc' => ['title' => 'Federal campaign contributions', 'ids' => [], 'upload' => true, 'removable' => true, 'files' => ['fedc.json', 'fedc_rows.json'],
    'link' => 'https://www.fec.gov/data/browse-data/?tab=bulk-data', 'linkText' => 'the Federal Election Commission\'s bulk data',
    'about' => 'Gifts from organizations to federal political committees. Upload the FEC\'s contributions file (CSV or tab-separated, or zipped as .zip or .gz) with the columns CMTE_ID, AMNDT_IND, RPT_TP, TRANSACTION_PGI, IMAGE_NUM, TRANSACTION_TP, ENTITY_TP, NAME, CITY, STATE, ZIP_CODE, EMPLOYER, OCCUPATION, TRANSACTION_DT, TRANSACTION_AMT, OTHER_ID, TRAN_ID, FILE_NUM, MEMO_CD, MEMO_TEXT, SUB_ID, zip5, cycle, CMTE_NM, CMTE_TP, CMTE_DSGN, CMTE_PTY_AFFILIATION, CAND_ID, CAND_NAME, CAND_PTY_AFFILIATION, CAND_OFFICE, CAND_OFFICE_ST, CAND_OFFICE_DISTRICT, amount, date, year, edge_zip, memo. Gifts from organizations (ENTITY_TP ORG, PAC, COM, PTY or CCM) are joined to a place by ZIP code and a closely matching name, since the FEC gives no street address. Gifts from people (IND) whose first and last name is that of an owner or officer of a business on the map (the City\'s Business Owners data), with an Illinois address, are joined to that business when the name is found at one address only. Other gifts from people are joined to their employer when the EMPLOYER name is the name of a place at one address only (chains and companies at several addresses are skipped), and shown with the donor\'s name and occupation. Memo entries and refunds are left out. It replaces the federal contributions on the map.'],
  'itac' => ['title' => 'OSHA injury report case details', 'ids' => [], 'upload' => true, 'files' => ['ita_cases.json', 'ita.json'],
    'link' => 'https://www.osha.gov/Establishment-Specific-Injury-and-Illness-Data',
    'about' => 'The case details (OSHA Forms 300 and 301) for the OSHA injury reports on the map. OSHA publishes one file a year; download the year\'s case detail CSV from OSHA (the whole file, or cut down to Chicago) and upload it here. It replaces the cases of the years it has and keeps the others.'],
  // ---- sources that had no update card: the DOL's enforcement data through its Data API (OSHA inspections, Wage and Hour
  //      cases), and those still updated by hand (portal_build10.php) ----
  'osha' => ['title' => 'OSHA inspections', 'ids' => [], 'dol' => true, 'from' => 'the Department of Labor', 'files' => ['osha.json'],
    'link' => 'https://dataportal.dol.gov/datasets', 'linkText' => "the Department of Labor's Data API (OSHA inspections and violations)",
    'about' => "OSHA's inspections of workplaces in Chicago and Cicero, with their citations and penalties. Each download asks the Department of Labor's Data API for the inspections opened in the past 18 months before the latest one on the map (so cases that closed or were penalized since are brought up to date) and adds the new ones: to the place on the map at the same address, or as a new place where the address is in the 23 community areas. The rest of the file is kept as it is. Needs the team's DOL Data API key (below)."],
  'whd' => ['title' => 'Wage and Hour cases', 'ids' => [], 'dol' => true, 'from' => 'the Department of Labor', 'files' => ['whd.json'],
    'link' => 'https://dataportal.dol.gov/datasets', 'linkText' => "the Department of Labor's Data API (Wage and Hour compliance actions)",
    'about' => "The Wage and Hour Division's concluded cases (back wages, civil money penalties and the laws violated) at workplaces in Chicago and Cicero. Each download asks the Department of Labor's Data API for the cases concluded in the year before the latest one on the map and adds or updates them, as for OSHA inspections. Needs the team's DOL Data API key (below)."],
  'nlrb' => ['title' => 'NLRB representation petitions', 'ids' => [], 'upload' => true, 'manual' => true, 'accept' => '.json,application/json', 'files' => ['nlrb.json'],
    'link' => 'https://www.nlrb.gov/search/case', 'linkText' => "the NLRB's case search",
    'about' => "Union representation (RC) petitions filed since 2007 for workplaces on the West and Southwest Sides, each with its outcome, union and unit, placed on the map by the team (some with notes on what happened since)."],
  'ita' => ['title' => 'OSHA injury reports (yearly summaries)', 'ids' => [], 'upload' => true, 'manual' => true, 'accept' => '.json,application/json', 'files' => ['ita.json'],
    'link' => 'https://www.osha.gov/Establishment-Specific-Injury-and-Illness-Data', 'linkText' => "OSHA's injury and illness data",
    'about' => "Workplaces' yearly OSHA Form 300A summaries (workers, hours, injuries and illnesses, days away from work). The case details card above adds the Form 300 and 301 details to these establishments; a new year of summaries is put together by hand."],
  'cdg' => ['title' => 'Community Development Grants', 'ids' => [], 'upload' => true, 'manual' => true, 'accept' => '.json,application/json', 'files' => ['cdg.json'],
    'link' => 'https://www.chicago.gov/cdg', 'linkText' => "the City's Community Development Grant pages",
    'about' => "The City's Community Development Grant awards and pre-development grants. The City publishes them as web pages and announcements, not as a dataset, so the list is put together by hand."],
  'slobby' => ['title' => 'State lobbying entities', 'ids' => [], 'upload' => true, 'manual' => true, 'accept' => '.json,application/json', 'files' => ['slobby.json'],
    'link' => 'https://apps.ilsos.gov/lobbyistsearch/', 'linkText' => "the Illinois Secretary of State's lobbyist search",
    'about' => "Businesses and organizations registered with the Illinois Secretary of State as lobbying entities, by year, joined to places on the map."],
  'axle' => ['title' => 'Data Axle (licensed)', 'ids' => [], 'upload' => true, 'manual' => true, 'accept' => '.json,application/json', 'files' => ['axle.json'],
    'link' => 'https://www.data-axle.com/', 'linkText' => 'Data Axle (Reference Solutions)',
    'about' => "Data Axle's business records for the map area: employees, sales, industry codes and contacts, shown to signed-in team members only (its terms of use). Exports are made by hand from the library's Data Axle account and put together into the map's file."],
  'mergent' => ['title' => 'Mergent Intellect (licensed)', 'ids' => [], 'upload' => true, 'manual' => true, 'accept' => '.json,application/json', 'files' => ['mergent.json'],
    'link' => 'https://www.mergentintellect.com/', 'linkText' => 'Mergent Intellect (Dun & Bradstreet)',
    'about' => "Mergent Intellect's Dun & Bradstreet records for businesses on the map, shown to signed-in team members only (its terms of use). Exports are made by hand from the library's Mergent account; establishments added from them are reviewed on the Mergent page and kept apart, so a new file doesn't lose them."],
];
const PORTAL_CONTRACTS_SINCE = '2007-01-01';
const PORTAL_FOOD_SINCE = '2018-07-01';

function portal_dir($src = '') { $d = PRIVATE_DIR . 'portal/' . ($src ? "$src/" : ''); if (!is_dir($d)) mkdir($d, 0755, true); return $d; }
function portal_rules() { static $r = null; return $r ??= json_decode((string) @file_get_contents(PRIVATE_DIR . 'portal_rules.json'), true) ?: []; }
function portal_re($k) { static $c = []; return $c[$k] ??= '~' . str_replace('~', '\~', portal_rules()[$k]) . '~i'; }

/* ---------------- download ---------------- */
// the dataset's columns: label (upper case) => API field name
function portal_columns($id) {
  $meta = http_get_json(CITY_API_BASE . '/api/views/' . $id . '.json');
  $map = [];
  foreach ($meta['columns'] ?? [] as $c) if (!empty($c['fieldName']) && $c['fieldName'][0] !== ':') $map[strtoupper(trim($c['name']))] = $c['fieldName'];
  if (!$map) throw new RuntimeException("The City data portal sent no column list for dataset $id.");
  return $map;
}
// every row matching $where, one page at a time, each as label => text (dates as m/d/Y, a point as "POINT (lon lat)")
function portal_rows($id, $where, $need, callable $each, &$log) {
  $cols = portal_columns($id);
  foreach ($need as $label) if (!isset($cols[$label])) throw new RuntimeException("The City dataset $id no longer has a \"$label\" column, so it can't be refreshed. The dataset's layout may have changed.");
  $w = preg_replace_callback('/\{([^}]+)\}/', function ($m) use ($cols, $id) {
    if (!isset($cols[$m[1]])) throw new RuntimeException("The City dataset $id has no \"{$m[1]}\" column to search by.");
    return $cols[$m[1]]; }, $where);
  $n = 0;
  for ($offset = 0; ; $offset += 10000) {
    $q = ['$limit' => 10000, '$offset' => $offset, '$order' => ':id'];
    if ($w !== '') $q['$where'] = $w;
    $page = http_get_json(CITY_API_BASE . '/resource/' . $id . '.json?' . http_build_query($q));
    foreach ($page as $p) {
      $r = [];
      foreach ($cols as $label => $f) {
        $v = $p[$f] ?? '';
        if (is_array($v)) $v = isset($v['coordinates']) ? 'POINT (' . $v['coordinates'][0] . ' ' . $v['coordinates'][1] . ')'
          : (isset($v['url']) ? $v['url'] : (isset($v['longitude']) ? 'POINT (' . $v['longitude'] . ' ' . $v['latitude'] . ')' : ''));
        $r[$label] = is_string($v) ? trim(iso_to_us($v)) : (string) $v;
      }
      $each($r); $n++;
    }
    $got = count($page); unset($page);
    if ($got < 10000) break;
  }
  $log[] = number_format($n) . " rows downloaded from the City's dataset $id.";
  return $n;
}
// SoQL: ZIP codes of the map area, and the boxes it is searched by
function portal_zip_in($label) { return '{' . $label . '} in(' . implode(',', array_map(fn($z) => "'$z'", map_area_zips())) . ')'; }
function portal_boxes($label) {
  return '(' . implode(' OR ', array_map(fn($b) => sprintf('within_box({%s}, %.4f, %.4f, %.4f, %.4f)', $label, $b[3], $b[0], $b[1], $b[2]), map_area()['boxes'])) . ')';
}

/* ---------------- places ---------------- */
// the community area (of the 23) a point is in: [id, NAME], or null. A point within about 20 m of Greater Lawndale's
// outline counts as in it; elsewhere a point must be inside the line, unless $near (as contract and food records were placed)
function portal_ca($lat, $lon, $near = false) {
  static $F = null;
  if ($F === null) {
    $F = [];
    foreach ((read_json('boundaries.geojson', [])['features'] ?? []) as $f) {
      $p = $f['properties'];
      if (($p['layer'] ?? '') !== 'ca' || !in_array($p['region'] ?? '', ['west', 'sw'], true)) continue;
      $g = $f['geometry']; $polys = $g['type'] === 'Polygon' ? [$g['coordinates']] : $g['coordinates'];
      $bx = [999, 999, -999, -999];
      foreach ($polys as $poly) foreach ($poly[0] as [$x, $y]) { $bx = [min($bx[0], $x), min($bx[1], $y), max($bx[2], $x), max($bx[3], $y)]; }
      $F[] = [(string) $p['id'], strtoupper($p['name']), $polys, $bx];
    }
  }
  if (!is_numeric($lat) || !is_numeric($lon)) return null;
  $x = (float) $lon; $y = (float) $lat; $tol = 0.0002;
  usort($F, fn($a, $b) => (in_array($b[0], COMMUNITY_AREAS, true) <=> in_array($a[0], COMMUNITY_AREAS, true)));   // Greater Lawndale first
  foreach ($F as [$id, $name, $polys, $bx]) {
    $near1 = $near || in_array($id, COMMUNITY_AREAS, true);
    if ($x < $bx[0] - $tol || $x > $bx[2] + $tol || $y < $bx[1] - $tol || $y > $bx[3] + $tol) continue;
    foreach ($polys as $poly) {
      $in = function ($ring, $x, $y) { $c = false; for ($i = 0, $n = count($ring), $j = $n - 1; $i < $n; $j = $i++) { [$x1, $y1] = $ring[$j]; [$x2, $y2] = $ring[$i];
        if (($y1 > $y) !== ($y2 > $y) && $x < ($x2 - $x1) * ($y - $y1) / ($y2 - $y1) + $x1) $c = !$c; } return $c; };
      $hit = $in($poly[0], $x, $y);
      if (!$hit && $near1) foreach ([[$tol, 0], [-$tol, 0], [0, $tol], [0, -$tol], [$tol * .7, $tol * .7], [-$tol * .7, $tol * .7], [$tol * .7, -$tol * .7], [-$tol * .7, -$tol * .7]] as [$dx, $dy]) if ($in($poly[0], $x + $dx, $y + $dy)) { $hit = true; break; }   // on the line
      if ($hit) { foreach (array_slice($poly, 1) as $h) if ($in($h, $x, $y)) $hit = false; }
      if ($hit) return [$id, $name];
    }
  }
  return null;
}
function portal_point($s) { return preg_match('/POINT \(([-\d.]+) ([-\d.]+)\)/', (string) $s, $m) ? [(float) $m[2], (float) $m[1]] : null; }
// an address as house number, direction and street ("1650 W 21ST PL" -> [1650, 'W', '21']), as the map team's scripts read it
const PORTAL_SUF = ['STREET' => 'ST', 'ST' => 'ST', 'AVENUE' => 'AVE', 'AVE' => 'AVE', 'AV' => 'AVE', 'ROAD' => 'RD', 'RD' => 'RD', 'BOULEVARD' => 'BLVD', 'BLVD' => 'BLVD',
  'PARKWAY' => 'PKWY', 'PKWY' => 'PKWY', 'PLACE' => 'PL', 'PL' => 'PL', 'DRIVE' => 'DR', 'DR' => 'DR', 'COURT' => 'CT', 'CT' => 'CT', 'APRK' => 'PARK'];
const PORTAL_DIRS = ['N' => 'N', 'S' => 'S', 'E' => 'E', 'W' => 'W', 'NORTH' => 'N', 'SOUTH' => 'S', 'EAST' => 'E', 'WEST' => 'W'];
function portal_parse($a) {
  $a = preg_replace('/[.,#]/', ' ', strtoupper((string) $a)); $a = str_replace('HARRSION', 'HARRISON', $a);
  $a = preg_replace('/\bEFT\b|\bATTN\b.*$/', '', $a); $a = preg_replace('/\b(SUITE|STE|UNIT|FL|FLOOR|RM|ROOM|APT|BLDG)\b.*$/', '', $a);
  $t = preg_split('/\s+/', trim($a), -1, PREG_SPLIT_NO_EMPTY);
  if (!$t || !preg_match('/^\d+(-\d+)?$/', $t[0])) return null;
  $n = (int) explode('-', $t[0])[0]; $t = array_slice($t, 1);
  $d = $t ? (PORTAL_DIRS[$t[0]] ?? null) : null;
  if ($d) $t = array_slice($t, 1);
  $t = array_map(fn($w) => PORTAL_SUF[$w] ?? $w, $t);
  $sufs = ['ST', 'AVE', 'RD', 'BLVD', 'PKWY', 'PL', 'DR', 'CT'];
  $name = [];
  foreach ($t as $w) { $name[] = $w; if (in_array($w, $sufs, true)) break; }
  $key = ($name && in_array(end($name), $sufs, true) && count($name) > 1) ? implode(' ', array_slice($name, 0, -1)) : implode(' ', $name);
  $key = preg_replace('/\b(\d+)(ST|ND|RD|TH)\b/', '$1', $key);
  return [$n, $d, $key];
}
function portal_addr_key($a) { $p = portal_parse($a); return $p ? $p[0] . '|' . ($p[1] ?? 'None') . '|' . $p[2] : ''; }
// dates: "m/d/Y" (as shown) and "Y-m-d" (to sort); blank for none or nonsense
// (a year before 1985 or after this one is a typing error in the City's data)
function portal_md($s) { return preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', (string) $s, $m) && $m[3] >= 1985 && $m[3] <= date('Y') ? (int) $m[1] . '/' . (int) $m[2] . '/' . $m[3] : ''; }
function portal_iso($s) { return preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', (string) $s, $m) && $m[3] >= 1985 && $m[3] <= date('Y') ? sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]) : ''; }
function portal_amt($s) { $s = trim((string) $s); $neg = str_starts_with($s, '-') || str_starts_with($s, '(') || str_contains($s, '$-'); $v = (float) preg_replace('/[^\d.]/', '', $s); return $neg ? -$v : $v; }
// how far a long update has got, for the source's card while it runs (sources.php sets PORTAL_PROGRESS); at most every 5 seconds
function portal_progress($msg) { static $last = 0; if (empty($GLOBALS['PORTAL_PROGRESS']) || time() - $last < 5) return; $last = time(); ($GLOBALS['PORTAL_PROGRESS'])($msg); }
function portal_ws($s, $n = 0) { $s = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $s) ?? (string) $s); return $n ? mb_substr($s, 0, $n) : $s; }
function portal_tidy($n) { return trim(preg_replace('/\s+/', ' ', preg_replace('/,?\s*\b(Inc|LLC|L\.L\.C|Corp|Co)\b\.?/i', '', (string) $n)), ' ,-'); }
function portal_hash($k, $n) { $h = 0; foreach (preg_split('//u', (string) $k, -1, PREG_SPLIT_NO_EMPTY) as $ch) $h = ($h * 31 + mb_ord($ch)) % 1000003; return $h % $n; }

/* ---------------- names ---------------- */
const PORTAL_STOP = ['inc', 'llc', 'co', 'corp', 'corporation', 'company', 'the', 'of', 'and', 'd', 'b', 'a', 'dba', 'ltd', 'lp', 'nfp', 'limited', 'chicago', 'center', 'incorporated', 'cntr', 'ctr', 'eft'];
function portal_norm($s) { return implode(' ', array_filter(preg_split('/\s+/', preg_replace('/[^a-z0-9 ]/', ' ', strtolower((string) $s))), fn($w) => $w !== '' && !in_array($w, PORTAL_STOP, true))); }
// how alike two names are, 0 to 1: the share of the shorter name's words in the other, or how alike the letters are
function portal_sim($a, $b) {
  $a = portal_norm($a); $b = portal_norm($b);
  if ($a === '' || $b === '') return 0;
  $ta = array_unique(explode(' ', $a)); $tb = array_unique(explode(' ', $b));
  similar_text($a, $b, $pct);
  return max($pct / 100, count(array_intersect($ta, $tb)) / min(count($ta), count($tb)));
}
function portal_is_person($n) {
  $R = portal_rules(); static $FN = null, $SN = null, $SEEN = null;
  $FN ??= array_flip($R['FN']); $SN ??= array_flip($R['SN']); $SEEN ??= array_flip($R['PERSON_SEEN']);
  $n = preg_replace('/^\s*(DR|MR|MRS|MS)\.?\s+/i', '', trim((string) $n));
  // "LAST, FIRST"
  if (str_contains($n, ',') && !preg_match(portal_re('BIZ'), $n)) { [$l, $f] = array_map('trim', explode(',', $n, 2)); if ($f !== '' && !preg_match('/\d/', $f)) $n = "$f $l"; }
  if (preg_match(portal_re('BIZ'), $n) || preg_match(portal_re('BIZ2'), $n) || preg_match("/\d|&|'S\b|\bTHE\b|\bOF\b|\/|,/i", $n)) return false;
  $t = array_values(array_filter(preg_split('/\s+/', preg_replace('/[^A-Za-z ]/', ' ', strtoupper($n))), fn($w) => strlen($w) > 1));
  if (count($t) < 2 || count($t) > 3 || in_array($t[0], $R['PLACE_FIRST'], true)) return false;
  return isset($SEEN[implode(' ', $t)]) || (isset($FN[$t[0]]) && (count($t) === 2 || isset($SN[end($t)])));
}
// looser: a first name the owners data often has, then a common surname (two to four words, no business words)
function portal_is_person_loose($n) {
  $R = portal_rules(); static $FN = null, $SN = null; $FN ??= array_flip($R['FN']); $SN ??= array_flip($R['SN']);
  if (preg_match(portal_re('BIZ'), $n) || preg_match("/\d|&|'S\b|\bTHE\b|\bOF\b|\bDBA\b|\//i", $n)) return false;
  $t = preg_split('/\s+/', strtoupper(trim(preg_replace('/[^A-Za-z, ]/', ' ', $n))));
  if (in_array(',', $t, true) || str_contains($n, ',')) { [$l, $f] = array_map('trim', explode(',', strtoupper(preg_replace('/[^A-Za-z, ]/', ' ', $n)), 2)); $t = preg_split('/\s+/', trim("$f $l")); }
  $t = array_values(array_filter($t, fn($w) => strlen($w) > 1));
  return count($t) >= 2 && count($t) <= 4 && isset($FN[$t[0]]) && isset($SN[end($t)]);
}
// an industry code estimated from a name ('' when nothing in it is clear), and its title and sector
function portal_est($name, $contracts = false) {
  $R = portal_rules();
  foreach (array_merge($contracts ? $R['EST_CONTRACTS'] : [], $R['EST']) as [$p, $c]) if (preg_match('~' . str_replace('~', '\~', $p) . '~i', (string) $name)) return $c;
  return '';
}
function portal_naics($code) {
  static $T = null, $SEC = ['11' => 'Agriculture, Forestry, Fishing and Hunting', '21' => 'Mining, Quarrying, and Oil and Gas Extraction', '22' => 'Utilities', '23' => 'Construction',
    '31' => 'Manufacturing', '32' => 'Manufacturing', '33' => 'Manufacturing', '42' => 'Wholesale Trade', '44' => 'Retail Trade', '45' => 'Retail Trade', '48' => 'Transportation and Warehousing',
    '49' => 'Transportation and Warehousing', '51' => 'Information', '52' => 'Finance and Insurance', '53' => 'Real Estate and Rental and Leasing', '54' => 'Professional, Scientific, and Technical Services',
    '55' => 'Management of Companies and Enterprises', '56' => 'Administrative and Support and Waste Management and Remediation Services', '61' => 'Educational Services',
    '62' => 'Health Care and Social Assistance', '71' => 'Arts, Entertainment, and Recreation', '72' => 'Accommodation and Food Services', '81' => 'Other Services (except Public Administration)', '92' => 'Public Administration'];
  if ($T === null) { $T = []; foreach (read_json('naics_codes.json', []) as $lst) foreach ($lst as [$c, $t]) $T[$c] = $t; }
  $c = preg_replace('/\D/', '', (string) $code);
  if ($c === '') return new stdClass();
  $t = $T[$c] ?? '';
  for ($i = strlen($c) - 1; $t === '' && $i >= 2; $i--) $t = $T[substr($c, 0, $i)] ?? '';
  return ['code' => $c, 'title' => $t ?: ($SEC[substr($c, 0, 2)] ?? ''), 'sector' => $SEC[substr($c, 0, 2)] ?? ''];
}

/* ---------------- staging, accepting, discarding ---------------- */
function portal_staged($src) { $p = portal_dir($src) . 'summary.json'; return is_file($p) ? json_decode(file_get_contents($p), true) : null; }
// write a rebuilt file (or a folder of files) into the staging folder
function portal_stage_file($src, $name, $value) {
  $p = portal_dir($src) . 'files/' . $name; if (!is_dir(dirname($p))) mkdir(dirname($p), 0755, true);
  $j = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  if ($j === false) throw new RuntimeException("The rebuilt $name couldn't be written (" . json_last_error_msg() . ').');
  file_put_contents($p, $j);
}
function portal_rm($p) {
  if (is_dir($p)) { foreach (array_diff(scandir($p), ['.', '..']) as $f) portal_rm("$p/$f"); rmdir($p); } elseif (is_file($p)) unlink($p);
}
function portal_copy($from, $to) {
  if (is_dir($from)) { if (!is_dir($to)) mkdir($to, 0755, true); foreach (array_diff(scandir($from), ['.', '..']) as $f) portal_copy("$from/$f", "$to/$f"); }
  elseif (is_file($from)) { if (!is_dir(dirname($to))) mkdir(dirname($to), 0755, true); copy($from, $to); }
}
function portal_discard($src) { portal_rm(rtrim(portal_dir($src), '/')); }
function portal_run($src, $who, $file = null) {
  if (!isset(PORTAL_SOURCES[$src])) throw new RuntimeException('Unknown source.');
  portal_discard($src);
  $log = []; $fn = 'portal_build_' . $src;
  $sum = $file !== null ? $fn($log, $file) : $fn($log);
  $sum += ['source' => $src, 'title' => PORTAL_SOURCES[$src]['title'], 'when' => date('n/j/Y g:i a'), 'by' => $who, 'log' => $log];
  write_json(portal_dir($src) . 'summary.json', $sum);
  return $sum;
}
// put the staged files on the map, keeping the ones they replace in data/backup/portal/<stamp>-<source>/
/* The updates put on the map, newest first (admin/private/portal/history/<source>.json): each update's summary as it was
   previewed, when it was downloaded or uploaded and by whom, and when it was accepted and by whom; the last 30 are kept */
function portal_history($src) { $h = json_decode((string) @file_get_contents(portal_dir('history') . "$src.json"), true); return is_array($h) ? $h : []; }
function portal_archive($src, array $s, $who, $bk = '') {
  $h = portal_history($src);
  array_unshift($h, ['accepted' => date('n/j/Y g:i a'), 'acceptedBy' => (string) $who, 'when' => $s['when'] ?? '', 'by' => $s['by'] ?? '', 'lines' => $s['lines'] ?? [], 'log' => array_slice($s['log'] ?? [], 0, 40),
    'backup' => $bk !== '' ? 'data/' . substr($bk, strlen(DATA_DIR)) : 'data/backup/portal/']);
  write_json(portal_dir('history') . "$src.json", array_slice($h, 0, 30));
}
function portal_accept($src, $who = '') {
  $s = portal_staged($src); if (!$s) throw new RuntimeException('There is nothing waiting to be accepted for this source.');
  $stage = portal_dir($src) . 'files/';
  $bk = DATA_DIR . 'backup/portal/' . date('Ymd-His') . "-$src/";
  portal_archive($src, $s, $who, $bk);
  if (!is_dir(DATA_DIR . 'backup/portal/')) mkdir(DATA_DIR . 'backup/portal/', 0755, true);
  foreach (PORTAL_SOURCES[$src]['files'] as $f) {
    $name = rtrim($f, '/'); $from = $stage . basename($name); $live = DATA_DIR . $name;
    if (!file_exists($from)) continue;
    if (file_exists($live)) portal_copy($live, $bk . basename($name));
    if (is_dir($from)) { $tmp = $live . '.new'; portal_rm($tmp); portal_copy($from, $tmp); $old = $live . '.old'; portal_rm($old); if (is_dir($live)) rename($live, $old); rename($tmp, $live); portal_rm($old); }
    else { copy($from, $live . '.tmp'); rename($live . '.tmp', $live); }
  }
  portal_discard($src);
  merge_auto_safe();   // records the update brought in with the same name and address as one already there
  return $s;
}

require __DIR__ . '/portal_sources.php';
require __DIR__ . '/portal_build.php';
require __DIR__ . '/portal_county.php';
require __DIR__ . '/portal_build4.php';
require __DIR__ . '/portal_build5.php';
require __DIR__ . '/portal_build6.php';
require __DIR__ . '/portal_build7.php';
require __DIR__ . '/portal_build8.php';
require __DIR__ . '/portal_build9.php';
require __DIR__ . '/portal_build10.php';
require __DIR__ . '/portal_build11.php';
require __DIR__ . '/portal_build12.php';
require __DIR__ . '/portal_build13.php';
require __DIR__ . '/portal_build14.php';
require __DIR__ . '/portal_build15.php';
require __DIR__ . '/portal_build16.php';
require __DIR__ . '/portal_build17.php';
require __DIR__ . '/portal_build18.php';
require __DIR__ . '/portal_build19.php';
require __DIR__ . '/portal_build20.php';
require __DIR__ . '/portal_build21.php';
require __DIR__ . '/portal_build22.php';
