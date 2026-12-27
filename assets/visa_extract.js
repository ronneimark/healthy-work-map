/* Workplace Record - reads the Department of Labor's OFLC disclosure files (.xlsx, 10 to 200 MB each) in the browser, on
 * the team member's own computer, and sends the server only the rows for Chicago (a few hundred KB, gzipped), since
 * dol.gov turns the server away and the files are larger than the server takes in an upload. Used on the Data Updates
 * page (admin/sources.php), on the foreign worker visa card.
 * A file's kind is told from its header. The rows kept: worksite in Chicago (LCA, LCA additional worksites, H-2B, PERM,
 * prevailing wage), an H-2B job contractor's client in Chicago (H-2B Appendix D), and the H-1B and H-2B filings and
 * recruiters (H-2B Appendix C) that go with those. Contact people, attorneys and preparers are not read. */
(function () {
  'use strict';
  const KINDS = {
    // kind: [test on the header, filter columns (any), columns kept: key -> header names (first found)]
    'H-1B-ws': [(h) => h.has('WORKSITE_WORKERS') && h.has('PW_TRACKING_NUMBER') && !h.has('VISA_CLASS'), ['WORKSITE_CITY'],
      { case: ['CASE_NUMBER'], workers: ['WORKSITE_WORKERS'], client: ['SECONDARY_ENTITY_BUSINESS_NAME'], address: ['WORKSITE_ADDRESS1'], city: ['WORKSITE_CITY'], state: ['WORKSITE_STATE'],
        from: ['WAGE_RATE_OF_PAY_FROM'], to: ['WAGE_RATE_OF_PAY_TO'], unit: ['WAGE_UNIT_OF_PAY'], pw: ['PREVAILING_WAGE'], pwUnit: ['PW_UNIT_OF_PAY'], level: ['PW_WAGE_LEVEL'] }],
    'H-2B-D': [(h) => h.has('EMPLOYER_CLIENT_LEGAL_BUSINESS_NAME'), ['EMPLOYER_CLIENT_CITY'],
      { case: ['CASE_NUMBER'], client: ['EMPLOYER_CLIENT_LEGAL_BUSINESS_NAME'], clientDba: ['EMPLOYER_CLIENT_TRADE_NAME_DBA'], address: ['EMPLOYER_CLIENT_ADDRESS1'], city: ['EMPLOYER_CLIENT_CITY'], state: ['EMPLOYER_CLIENT_STATE'], naics: ['EMPLOYER_CLIENT_NAICS_CODE'] }],
    'H-1B': [(h) => h.has('VISA_CLASS') && h.has('EMPLOYER_NAME'), ['WORKSITE_CITY'],
      { case: ['CASE_NUMBER'], status: ['CASE_STATUS'], received: ['RECEIVED_DATE'], decision: ['DECISION_DATE'], visa: ['VISA_CLASS'], job: ['JOB_TITLE'], soc: ['SOC_TITLE'], full: ['FULL_TIME_POSITION'],
        workers: ['WORKSITE_WORKERS', 'TOTAL_WORKER_POSITIONS'], employer: ['EMPLOYER_NAME'], dba: ['TRADE_NAME_DBA'], client: ['SECONDARY_ENTITY_BUSINESS_NAME'], address: ['WORKSITE_ADDRESS1'], city: ['WORKSITE_CITY'], state: ['WORKSITE_STATE'],
        naics: ['NAICS_CODE'], from: ['WAGE_RATE_OF_PAY_FROM'], to: ['WAGE_RATE_OF_PAY_TO'], unit: ['WAGE_UNIT_OF_PAY'], pw: ['PREVAILING_WAGE'], pwUnit: ['PW_UNIT_OF_PAY'], level: ['PW_WAGE_LEVEL'],
        dependent: ['H_1B_DEPENDENT'], willful: ['WILLFUL_VIOLATOR'], sites: ['TOTAL_WORKSITE_LOCATIONS'] }],
    'H-2B': [(h) => h.has('NATURE_OF_TEMPORARY_NEED') || h.has('TOTAL_WORKERS_REQUESTED'), ['WORKSITE_CITY'],
      { case: ['CASE_NUMBER'], status: ['CASE_STATUS'], received: ['RECEIVED_DATE'], decision: ['DECISION_DATE'], job: ['JOB_TITLE'], soc: ['SOC_TITLE'], workers: ['TOTAL_WORKERS_REQUESTED'], certified: ['TOTAL_WORKERS_CERTIFIED'],
        employer: ['EMPLOYER_NAME'], dba: ['TRADE_NAME_DBA'], address: ['WORKSITE_ADDRESS1'], city: ['WORKSITE_CITY'], state: ['WORKSITE_STATE'], naics: ['NAICS_CODE'], from: ['BASIC_WAGE_RATE_FROM'], to: ['BASIC_WAGE_RATE_TO'],
        unit: ['PER'], hours: ['ANTICIPATED_NUMBER_OF_HOURS'], type: ['TYPE_OF_EMPLOYER'], begin: ['EMPLOYMENT_BEGIN_DATE'], end: ['EMPLOYMENT_END_DATE'] }],
    'H-2B-C': [(h) => h.has('RECRUITER_EMPLOYER_NAME'), [],
      { case: ['CASE_NUMBER'], recruiter: ['RECRUITER_EMPLOYER_NAME'], rcity: ['RECRUITER_EMPLOYER_CITY'], rcountry: ['RECRUITER_EMPLOYER_COUNTRY'] }],
    PERM: [(h) => h.has('EMP_BUSINESS_NAME') || h.has('WAGE_OFFER_FROM_9089'), ['PRIMARY_WORKSITE_CITY', 'WORKSITE_CITY'],
      { case: ['CASE_NUMBER'], status: ['CASE_STATUS'], received: ['RECEIVED_DATE'], decision: ['DECISION_DATE'], job: ['JOB_TITLE', 'JOB_INFO_JOB_TITLE'], soc: ['PWD_SOC_TITLE', 'PW_SOC_TITLE'],
        employer: ['EMP_BUSINESS_NAME', 'EMPLOYER_NAME'], dba: ['EMP_TRADE_NAME'], address: ['PRIMARY_WORKSITE_ADDR1', 'WORKSITE_ADDRESS_1', 'WORKSITE_ADDRESS1'], city: ['PRIMARY_WORKSITE_CITY', 'WORKSITE_CITY'],
        state: ['PRIMARY_WORKSITE_STATE', 'WORKSITE_STATE'], naics: ['EMP_NAICS', 'NAICS_CODE'], payroll: ['EMP_NUM_PAYROLL', 'EMPLOYER_NUM_EMPLOYEES'], from: ['JOB_OPP_WAGE_FROM', 'WAGE_OFFER_FROM_9089'],
        to: ['JOB_OPP_WAGE_TO', 'WAGE_OFFER_TO_9089'], unit: ['JOB_OPP_WAGE_PER', 'WAGE_OFFER_UNIT_OF_PAY_9089'], pw: ['PW_AMOUNT_9089'], pwUnit: ['PW_UNIT_OF_PAY_9089'], level: ['PW_LEVEL_9089'] }],
    PW: [(h) => h.has('PWD_WAGE_RATE'), ['PRIMARY_WORKSITE_CITY'],
      { case: ['CASE_NUMBER'], status: ['CASE_STATUS'], received: ['RECEIVED_DATE'], decision: ['DETERMINATION_DATE'], redetermined: ['REDETERMINATION_DATE'], review: ['CENTER_DIRECTOR_REVIEW_DATE'], visa: ['VISA_CLASS'],
        employer: ['EMPLOYER_LEGAL_BUSINESS_NAME'], dba: ['TRADE_NAME_DBA'], naics: ['NAICS_CODE'], cba: ['CBA'], job: ['JOB_TITLE'], education: ['REQUIRED_EDUCATION_LEVEL'], experience: ['REQUIRED_EXPERIENCE_MONTHS'],
        training: ['REQUIRED_TRAINING_MONTHS'], language: ['SPEC_REQ_FOREIGN_LANG'], address: ['PRIMARY_WORKSITE_ADDRESS_1'], city: ['PRIMARY_WORKSITE_CITY'], state: ['PRIMARY_WORKSITE_STATE'], soc: ['PWD_SOC_TITLE'],
        suggested: ['SUGGESTED_SOC_TITLE'], from: ['PWD_WAGE_RATE'], unit: ['PWD_UNIT_OF_PAY'], level: ['PWD_OES_WAGE_LEVEL'], source: ['PWD_WAGE_SOURCE'], h2bHighest: ['H2B_HIGHEST_PWD'], expires: ['PWD_WAGE_EXPIRATION_DATE'] }],
  };
  // read files of these kinds first: their case numbers bring in other files' rows
  const ORDER = ['H-1B-ws', 'H-2B-D', 'H-1B', 'H-2B', 'PERM', 'PW', 'H-2B-C'];

  /* ---- the .xlsx (a zip) read from the file in pieces ---- */
  async function zipEntries(file) {
    const tailLen = Math.min(file.size, 66000), tail = new DataView(await file.slice(file.size - tailLen).arrayBuffer());
    let e = tailLen - 22; while (e >= 0 && tail.getUint32(e, true) !== 0x06054b50) e--;
    if (e < 0) throw new Error(file.name + ' is not an .xlsx file.');
    let n = tail.getUint16(e + 10, true), cdSize = tail.getUint32(e + 12, true), cdOff = tail.getUint32(e + 16, true);
    if (cdOff === 0xffffffff || n === 0xffff) {   // zip64
      const loc = e - 20; if (loc >= 0 && tail.getUint32(loc, true) === 0x07064b50) {
        const off64 = Number(tail.getBigUint64(loc + 8, true)), rec = new DataView(await file.slice(off64, off64 + 56).arrayBuffer());
        n = Number(rec.getBigUint64(32, true)); cdSize = Number(rec.getBigUint64(40, true)); cdOff = Number(rec.getBigUint64(48, true)); } }
    const cd = new DataView(await file.slice(cdOff, cdOff + cdSize).arrayBuffer()), td = new TextDecoder(), out = {};
    let p = 0;
    for (let i = 0; i < n && p < cd.byteLength; i++) {
      const method = cd.getUint16(p + 10, true); let cs = cd.getUint32(p + 20, true); const us = cd.getUint32(p + 24, true), fl = cd.getUint16(p + 28, true), xl = cd.getUint16(p + 30, true), cl = cd.getUint16(p + 32, true);
      let off = cd.getUint32(p + 42, true);
      const name = td.decode(new Uint8Array(cd.buffer, p + 46, fl));
      if (cs === 0xffffffff || off === 0xffffffff || us === 0xffffffff) {   // zip64 extra field
        let q = p + 46 + fl; const end = q + xl;
        while (q < end) { const id = cd.getUint16(q, true), sz = cd.getUint16(q + 2, true); if (id === 1) { let r = q + 4; if (us === 0xffffffff) r += 8; if (cs === 0xffffffff) { cs = Number(cd.getBigUint64(r, true)); r += 8; } if (off === 0xffffffff) off = Number(cd.getBigUint64(r, true)); } q += 4 + sz; } }
      out[name] = { method, cs, off }; p += 46 + fl + xl + cl;
    }
    return out;
  }
  async function entryStream(file, en) {
    const lh = new DataView(await file.slice(en.off, en.off + 30).arrayBuffer());
    const start = en.off + 30 + lh.getUint16(26, true) + lh.getUint16(28, true);
    const raw = file.slice(start, start + en.cs).stream();
    return (en.method === 0 ? raw : raw.pipeThrough(new DecompressionStream('deflate-raw'))).pipeThrough(new TextDecoderStream());
  }
  async function entryText(file, en) { if (!en) return ''; let s = ''; const r = (await entryStream(file, en)).getReader(); for (;;) { const { done, value } = await r.read(); if (done) break; s += value; } return s; }
  // calls fn(piece) for each complete element ending in `close` (a regexp for the closing tag); stops when fn returns false
  async function eachElement(file, en, close, fn) {
    if (!en) return;
    const r = (await entryStream(file, en)).getReader(); let buf = '';
    for (;;) {
      const { done, value } = await r.read(); if (done) break; buf += value;
      let last = 0, m; close.lastIndex = 0;
      while ((m = close.exec(buf))) { if (fn(buf.slice(last, m.index + m[0].length)) === false) { r.cancel().catch(() => {}); return; } last = m.index + m[0].length; }
      buf = buf.slice(last);
    }
  }
  const unesc = (s) => s.replace(/&(lt|gt|amp|quot|apos|#\d+|#x[0-9a-f]+);/gi, (m, e) => ({ lt: '<', gt: '>', amp: '&', quot: '"', apos: "'" }[e.toLowerCase()] || String.fromCodePoint(e[1] === 'x' || e[1] === 'X' ? parseInt(e.slice(2), 16) : +e.slice(1))));
  const colIdx = (ref) => { let n = 0; for (const ch of ref.replace(/\d+$/, '')) n = n * 26 + ch.charCodeAt(0) - 64; return n - 1; };
  function rowCells(xml) {
    const cells = {}; let i = -1; const re = /<(?:\w+:)?c\b([^>]*?)(?:\/>|>([\s\S]*?)<\/(?:\w+:)?c>)/g; let m;
    while ((m = re.exec(xml))) {
      const r = /\br="([A-Z]+)\d*"/.exec(m[1]); i = r ? colIdx(r[1]) : i + 1;
      const t = (/\bt="(\w+)"/.exec(m[1]) || [])[1] || 'n', inner = m[2] || '';
      if (t === 'inlineStr') { const ts = [...inner.matchAll(/<(?:\w+:)?t\b[^>]*>([\s\S]*?)<\/(?:\w+:)?t>/g)].map((x) => x[1]).join(''); cells[i] = ['i', unesc(ts)]; }
      else { const v = /<(?:\w+:)?v>([\s\S]*?)<\/(?:\w+:)?v>/.exec(inner); if (v) cells[i] = [t === 's' ? 's' : 'v', unesc(v[1])]; }
    }
    return cells;
  }
  const siText = (xml) => unesc([...xml.matchAll(/<(?:\w+:)?t\b[^>]*>([\s\S]*?)<\/(?:\w+:)?t>/g)].map((x) => x[1]).join(''));
  const ROW_END = /<\/(?:\w+:)?row>|<(?:\w+:)?row\b[^>]*\/>/g, SI_END = /<\/(?:\w+:)?si>/g;

  async function openBook(file) {
    const ents = await zipEntries(file);
    const wb = await entryText(file, ents['xl/workbook.xml']), rels = await entryText(file, ents['xl/_rels/workbook.xml.rels']);
    let sheet = 'xl/worksheets/sheet1.xml';
    const rid = (/<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"/.exec(wb) || [])[1];
    if (rid) { const rel = [...rels.matchAll(/<Relationship\b[^>]*>/g)].map((x) => x[0]).find((x) => x.includes('Id="' + rid + '"')); const t = rel && (/Target="([^"]+)"/.exec(rel) || [])[1]; if (t) sheet = t[0] === '/' ? t.slice(1) : 'xl/' + t; }
    const book = { file, ents, sheet: ents[sheet], ss: ents['xl/sharedStrings.xml'] };
    // the header: the first row, its shared strings looked up (they come first, so the read stops early)
    let head = null; await eachElement(file, book.sheet, ROW_END, (x) => { if (!/<(?:\w+:)?c\b/.test(x)) return true; head = rowCells(x); return false; });
    if (!head) throw new Error(file.name + ' has no rows.');
    const need = {}; let max = -1; Object.entries(head).forEach(([i, [t, v]]) => { if (t === 's') { need[+v] = +i; max = Math.max(max, +v); } });
    const H = {}; Object.entries(head).forEach(([i, [t, v]]) => { if (t !== 's') H[+i] = v; });
    if (max >= 0) { let k = 0; await eachElement(file, book.ss, SI_END, (x) => { if (k in need) H[need[k]] = siText(x); return ++k <= max; }); }
    book.byName = {}; Object.entries(H).forEach(([i, n]) => { book.byName[String(n).trim().toUpperCase()] = +i; });
    const names = new Set(Object.keys(book.byName));
    book.kind = ORDER.find((k) => KINDS[k][0](names)) || '';
    return book;
  }
  // the rows whose filter columns hold one of `values`, or whose case number is in `cases`; their kept columns as text
  async function extract(book, values, cases, progress) {
    const [, filterCols, want] = KINDS[book.kind];
    const pick = (names) => { for (const n of names) if (n in book.byName) return book.byName[n]; return null; };
    const fc = filterCols.map((n) => pick([n])).filter((x) => x !== null), ci = pick(['CASE_NUMBER']);
    const cols = {}; Object.entries(want).forEach(([k, names]) => { const i = pick(names); if (i !== null) cols[k] = i; });
    // pass 1: which shared strings are the values or case numbers looked for
    const vSet = new Set(), cSet = new Set(); let k = 0;
    if (book.ss) await eachElement(book.file, book.ss, SI_END, (x) => { const s = siText(x).trim(), u = s.toUpperCase(); if (values.has(u)) vSet.add(k); if (cases.size && cases.has(s)) cSet.add(k); if (++k % 200000 === 0) progress('strings ' + k.toLocaleString()); return true; });
    // pass 2: the rows
    const rows = [], refs = new Set(); let n = 0, first = true;
    const isHit = (cell, set, vals) => cell && (cell[0] === 's' ? set.has(+cell[1]) : vals.has(String(cell[1]).trim().toUpperCase()));
    await eachElement(book.file, book.sheet, ROW_END, (x) => {
      if (!/<(?:\w+:)?c\b/.test(x)) return true;
      if (first) { first = false; return true; }
      const c = rowCells(x); n++; if (n % 20000 === 0) progress('rows ' + n.toLocaleString());
      const hit = fc.some((i) => isHit(c[i], vSet, values)) || (cases.size && ci !== null && isHit(c[ci], cSet, cases));
      if (!hit) return true;
      const r = {}; Object.entries(cols).forEach(([key, i]) => { if (c[i]) { r[key] = c[i]; if (c[i][0] === 's') refs.add(+c[i][1]); } });
      rows.push(r); return true;
    });
    // pass 3: the text of the strings those rows use
    const txt = new Map(); k = 0;
    if (refs.size && book.ss) await eachElement(book.file, book.ss, SI_END, (x) => { if (refs.has(k)) txt.set(k, siText(x)); k++; return true; });
    rows.forEach((r) => Object.keys(r).forEach((key) => { const [t, v] = r[key]; r[key] = t === 's' ? (txt.get(+v) ?? '') : v; }));
    return [rows, n];
  }

  async function run(form) {
    const status = form.querySelector('.vx-status'), btn = form.querySelector('button[type="submit"]');
    const say = (s) => { status.textContent = s; };
    const files = [...form.querySelector('input[type="file"]').files];
    if (!files.length) { say('Choose the files first.'); return; }
    if (!('DecompressionStream' in window) || !('CompressionStream' in window)) { say('This browser cannot read these files. Use a current Chrome, Edge, Firefox or Safari.'); return; }
    btn.disabled = true;
    try {
      const books = [], skipped = [];
      for (const f of files) { say('Opening ' + f.name + '…'); let b = null; try { b = await openBook(f); } catch (e) { b = null; } if (b && b.kind) books.push(b); else skipped.push(f.name); }
      if (!books.length) throw new Error('None of the files is an OFLC disclosure file this card reads (LCA, LCA worksites, H-2B, H-2B Appendix C or D, PERM, prevailing wage).');
      books.sort((a, b) => ORDER.indexOf(a.kind) - ORDER.indexOf(b.kind));
      const CHI = new Set(['CHICAGO']), out = {}, seen = [], cases = { 'H-1B': new Set(), 'H-2B': new Set() };
      for (const b of books) {
        const t0 = Date.now();
        const caseSet = b.kind === 'H-1B' ? cases['H-1B'] : b.kind === 'H-2B' ? cases['H-2B'] : b.kind === 'H-2B-C' ? cases['H-2B'] : new Set();
        const [rows, n] = await extract(b, b.kind === 'H-2B-C' ? new Set() : CHI, caseSet, (p) => say(b.file.name + ': ' + p + '…'));
        if (b.kind === 'H-1B-ws') rows.forEach((r) => cases['H-1B'].add(String(r.case || '').trim()));
        if (b.kind === 'H-2B-D' || b.kind === 'H-2B') rows.forEach((r) => cases['H-2B'].add(String(r.case || '').trim()));
        (out[b.kind] = out[b.kind] || []).push(...rows);
        seen.push(b.file.name + ' (' + b.kind + '): ' + n.toLocaleString() + ' rows, ' + rows.length.toLocaleString() + ' kept, ' + Math.round((Date.now() - t0) / 1000) + ' s');
      }
      say('Sending ' + Object.values(out).reduce((a, r) => a + r.length, 0).toLocaleString() + ' rows to the server…');
      const body = new Blob([JSON.stringify({ fy: +form.querySelector('select[name="fy"]').value, files: seen, skipped, rows: out })]);
      const gz = await new Response(body.stream().pipeThrough(new CompressionStream('gzip'))).blob();
      const fd = new FormData(form); fd.delete('file[]'); fd.set('rows', gz, 'visa-rows.json.gz');
      const res = await fetch(form.getAttribute('action') || location.pathname, { method: 'POST', body: fd, credentials: 'same-origin', redirect: 'follow' });
      if (!res.ok) throw new Error('The server answered HTTP ' + res.status + '.');
      location.href = 'sources.php#src-visa'; location.reload();
    } catch (e) { say('Stopped: ' + (e && e.message ? e.message : e)); btn.disabled = false; }
  }
  document.addEventListener('submit', (e) => { const f = e.target.closest('form.vx-form'); if (!f) return; e.preventDefault(); run(f); });
})();
