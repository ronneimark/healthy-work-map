/* Workplace Record - reads IDES's "Where Workers Work" report in the browser and uploads its Chicago ZIP code tables. The ZIP
 * file IDES offers for each year (2017 on) is read first choice: its spreadsheets hold every table as numbers. The PDF (2019 on)
 * is read as a fallback, by where each figure stands on the page.
 * as JSON, for the Data Updates card "Jobs and workplaces by ZIP code (IDES)". Two kinds of table are read:
 *   - Tables 9-16, UI-covered (private sector) employment in each Chicago district by ZIP code, in March of the report year:
 *     one column per ZIP code (after a TOTALS column), one row per industry sector; "A/" is a suppressed figure.
 *   - Tables 25-32, the same jobs (all industries) in March of each of the past twenty years, one row a year.
 *   - Table 35, the number of UI-covered establishments in the City of Chicago by district and ZIP code, one column a year.
 * Some years print these pages sideways: the text is read upright. 
 * Each row holds one figure per column, in order, so the figures are matched to columns by position. PDF.js (Mozilla) is
 * loaded from cdnjs only when a PDF is chosen. */
(function () {
  'use strict';
  const PDFJS = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.4.168/pdf.min.mjs';
  const WORKER = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.4.168/pdf.worker.min.mjs';
  // a column or row label as a ZIP code key: O'Hare is 60666; ZIP codes reported together ("60610 & 54", "60606 & 60661") are
  // joined with a comma; the report's footnote marks (* newly broken out, ** see the note) are dropped
  const zipKey = (s) => {
    s = s.replace(/\s*\*+$/, '').trim(); if (/O'?HARE/i.test(s)) return '60666';
    const m = /^(\d{5})\s*&\s*(\d{2,5})$/.exec(s); return m ? m[1] + ',' + (m[2].length < 5 ? m[1].slice(0, 5 - m[2].length) + m[2] : m[2]) : s;
  };
  // where a table's columns stand: the places down the page its figures line up at (one cluster of x positions per column)
  function columnsAt(rows, n) {
    const xs = rows.flat().map((c) => c[0]).sort((a, b) => a - b); const C = [];
    xs.forEach((x) => { const c = C[C.length - 1]; if (c && x - c[c.length - 1] <= 14) c.push(x); else C.push([x]); });
    return C.length === n ? C.map((c) => c.reduce((a, x) => a + x, 0) / c.length) : null;
  }
  // a page's text as rows (top to bottom) of [x, text] cells (left to right), upright even where the page is printed sideways
  async function lines(doc, p) {
    const pg = await doc.getPage(p), vp = pg.getViewport({ scale: 1 }), tc = await pg.getTextContent(); const R = [];
    tc.items.forEach((it) => { const s = (it.str || '').trim(); if (!s) return; const [x, y] = vp.convertToViewportPoint(it.transform[4], it.transform[5]);
      const r = R.find((q) => Math.abs(q.y - y) <= 3); if (r) r.c.push([x, s]); else R.push({ y, c: [[x, s]] }); });
    return R.sort((a, b) => a.y - b.y).map((r) => r.c.sort((a, b) => a[0] - b[0]));
  }
  // a table's column heads (the row with TOTALS): ZIP codes, a ZIP code printed in two pieces joined again
  function heads(row) {
    const h = row.map((c) => c[1]).filter((s) => !/INDUSTRY/.test(s)); const H = [];
    for (let i = 0; i < h.length; i++) { let s = h[i]; if (/^\d{1,4}$/.test(s) && /^\d+$/.test(h[i + 1] || '') && (s + h[i + 1]).length === 5) { s += h[i + 1]; i++; } H.push(s === 'TOTALS' ? '_total' : zipKey(s)); }
    return H;
  }
  // a row's figures, one per column: in order when every column has one; otherwise each figure goes to the column whose figure
  // stands nearest it in a full row of the same table (a ZIP code IDES broke out recently is blank in the early years), the rest blank
  function fit(cells, H, ref) {
    if (cells.length === H.length) return cells.map((c) => c[1]);
    if (!ref || cells.length > H.length) return null;
    const out = H.map(() => undefined);
    for (const c of cells) {
      let j = 0; ref.forEach((x, k) => { if (Math.abs(x - c[0]) < Math.abs(ref[j] - c[0])) j = k; });
      if (Math.abs(ref[j] - c[0]) > 25 || out[j] !== undefined) return null;
      out[j] = c[1];
    }
    return out.map((v) => (v === undefined ? '-' : v));
  }
  async function readWww(file, status) {
    const pdfjs = await import(PDFJS); pdfjs.GlobalWorkerOptions.workerSrc = WORKER;
    const doc = await pdfjs.getDocument({ data: await file.arrayBuffer() }).promise;
    const emp = {}, est = {}, jobs = {}, sectors = {}; let year = '', estYears = [], jobYears = [], problems = [];
    const num = (s) => (/^[\d,]+$/.test(s) ? +s.replace(/,/g, '') : null);
    const isNum = (s) => /^[\d,]+$|^A\/$|^-$|^\*+$/.test(s);
    for (let p = 1; p <= doc.numPages; p++) {
      status(`Reading page ${p} of ${doc.numPages}…`);
      const L = await lines(doc, p); const title = L.slice(0, 5).map((r) => r.map((c) => c[1]).join(' ')).join(' ');
      if (/EMPLOYMENT IN .* BY ZIP CODE/i.test(title)) {
        const hi = L.findIndex((r) => r.some((c) => c[1] === 'TOTALS')); if (hi < 0) { problems.push(`page ${p}: no column heads`); continue; }
        const H = heads(L[hi]), isNum2 = (c) => isNum(c[1]);
        const body = L.slice(hi + 1).filter((r) => /^\d{4}p?$|\([\d-]+\)\s*$|^ALL INDUSTRIES/.test(r[0][1])).map((r) => r.slice(1).filter(isNum2));
        const full = body.filter((c) => c.length === H.length).pop(), ref = columnsAt(body, H.length) || (full && full.map((c) => c[0]));
        if (/through/i.test(title)) {   // Tables 25-32: every ZIP code's jobs in March of each of twenty years
          for (let i = hi + 1; i < L.length; i++) {
            const row = L[i], y = /^(\d{4})p?$/.exec(row[0][1]); if (!y) continue;
            const cells = row.slice(1).filter(isNum2), vals = fit(cells, H, ref);
            if (!vals) { problems.push(`page ${p}, ${y[1]}: ${cells.length} figures for ${H.length} columns`); continue; }
            if (!jobYears.includes(y[1])) jobYears.push(y[1]);
            H.forEach((k, j) => { if (k !== '_total') (jobs[k] = jobs[k] || {})[y[1]] = num(vals[j]); });
          }
        } else {   // Tables 9-16: jobs by industry in March of the report's year
          const y = /March (\d{4})/.exec(title); if (y) year = y[1];
          for (let i = hi + 1; i < L.length; i++) {
            const row = L[i], lab = row[0][1]; const m = /\(([\d-]+)\)\s*$/.exec(lab), all = /^ALL INDUSTRIES/.test(lab);
            if (!m && !all) continue;
            const code = all ? 'all' : m[1]; if (!all) sectors[code] = lab.replace(/\s*\([\d-]+\)\s*$/, '');
            const cells = row.slice(1).filter(isNum2), vals = fit(cells, H, ref);
            if (!vals) { problems.push(`page ${p}, ${code}: ${cells.length} figures for ${H.length} columns`); continue; }
            H.forEach((k, j) => { if (k !== '_total') (emp[k] = emp[k] || {})[code] = num(vals[j]); });
          }
        }
      } else if (/NUMBER OF UI COVERED ESTABLISHMENTS IN THE CITY OF CHICAGO/i.test(title)) {   // Table 35
        const rows = [];
        L.forEach((row) => {
          const t = row.map((c) => c[1]);
          if (/GEOGRAPHIC DISTRICT/.test(t[0])) { estYears = t.slice(1).map((s) => s.replace(/p$/, '')).filter((s) => /^\d{4}$/.test(s)); return; }
          let lab = t[0], cells = row.slice(1); if (/^60$/.test(lab) && /^\d{3}$/.test(t[1] || '')) { lab = '60' + t[1]; cells = row.slice(2); }
          if (!/^60\d{3}\b|O'?HARE/i.test(lab)) return;
          rows.push([lab, cells.filter((c) => isNum(c[1]))]);
        });
        const ref = columnsAt(rows.map((r) => r[1]), estYears.length);
        rows.forEach(([lab, cells]) => {
          if (!cells.some((c) => /\d/.test(c[1]))) return;   // (a ZIP code no longer in use, with no figures)
          const vals = fit(cells, estYears, ref);
          if (vals) est[zipKey(lab)] = vals.map(num); else problems.push(`Table 35, ${lab}: ${cells.length} figures for ${estYears.length} years`);
        });
      }
    }
    if (!Object.keys(emp).length && !Object.keys(jobs).length) throw new Error('No ZIP code employment tables were found: this may not be the Where Workers Work report.');
    jobYears.sort();
    return { source: 'Illinois Department of Employment Security, Where Workers Work (' + file.name + ')', year: year || jobYears[jobYears.length - 1] || '', sectors, emp, est, estYears, jobs, jobYears, problems };
  }
  /* ---- the ZIP: three spreadsheets (Tables 1-16, 17-32, 33-35), read with SheetJS and JSZip (loaded from jsDelivr when a ZIP
     is chosen). The same tables as the PDF, found by their titles, with each figure taken from its column: the jobs by industry
     (with manufacturing's subsectors, which have no code in the report), twenty years of jobs, and twenty years of workplaces. ---- */
  const XLSX_URL = 'https://cdn.jsdelivr.net/npm/xlsx@0.18.5/+esm', JSZIP_URL = 'https://cdn.jsdelivr.net/npm/jszip@3.10.1/+esm';
  async function readWwwZip(file, status) {
    status('Opening the ZIP…');
    const [X, JSZip] = await Promise.all([import(XLSX_URL), import(JSZIP_URL).then((m) => m.default)]);
    const txt = (c) => String(c == null ? '' : c).replace(/\s+/g, ' ').trim();
    const num = (c) => (typeof c === 'number' ? Math.round(c) : /^[\d,]+$/.test(txt(c)) ? +txt(c).replace(/,/g, '') : null);
    const filled = (c) => txt(c) !== '';
    const emp = {}, est = {}, jobs = {}, mfg = {}, sectors = {}; let year = '', month = '', estYears = [], jobYears = [], problems = [];
    const z = await JSZip.loadAsync(await file.arrayBuffer());
    const files = Object.values(z.files).filter((f) => !f.dir && /\.xlsx?$/i.test(f.name));
    if (!files.length) throw new Error('The ZIP has no spreadsheets in it: it may not be IDES\'s Where Workers Work ZIP.');
    for (const f of files) {
      status(`Reading ${f.name.split('/').pop()}…`);
      const wb = X.read(await f.async('arraybuffer'));
      for (const sn of wb.SheetNames) {
        const R = X.utils.sheet_to_json(wb.Sheets[sn], { header: 1, raw: true, defval: '' });
        const title = R.slice(0, 5).map((r) => r.filter(filled).map(txt).join(' ')).join(' '), where = `${f.name.split('/').pop()}, ${sn.trim()}`;
        if (/DIFF/i.test(f.name)) continue;   // (a table of differences, in a special edition)
        if (/EMPLOYMENT IN .* BY ZIP CODE/i.test(title)) {
          const hi = R.findIndex((r) => r.some((c) => txt(c) === 'TOTALS')); if (hi < 0) { problems.push(`${where}: no column heads`); continue; }
          const cols = []; R[hi].forEach((c, i) => { const t = txt(c); if (t && i > 0 && !/INDUSTRY/i.test(t)) cols.push([i, t === 'TOTALS' ? '_total' : zipKey(t)]); });
          const vals = (r) => { let v = cols.map(([i]) => r[i]); if (!v.some(filled) && r.slice(1).filter(filled).length === cols.length) v = r.slice(1).filter(filled); return v; };
          if (/through/i.test(title)) {   // Tables 25-32
            for (const r of R.slice(hi + 1)) {
              const y = /^(\d{4})p?$/.exec(txt(r[0])); if (!y) continue;
              const v = vals(r); if (!v.some(filled)) { problems.push(`${where}, ${y[1]}: no figures`); continue; }
              if (!jobYears.includes(y[1])) jobYears.push(y[1]);
              cols.forEach(([, k], j) => { if (k !== '_total') (jobs[k] = jobs[k] || {})[y[1]] = num(v[j]); });
            }
          } else {   // Tables 9-16
            const m = /(January|February|March|April|May|June|July|August|September|October|November|December) (\d{4})/i.exec(title); if (m) { month = m[1]; year = m[2]; }
            let inMfg = false;
            for (const r of R.slice(hi + 1)) {
              const lab = txt(r[0]); if (!lab) continue; const c = /\(([\d-]+)\)$/.exec(lab), all = /^ALL INDUSTRIES/i.test(lab);
              const v = vals(r); if (!v.some(filled)) continue;
              if (c || all) {
                const code = all ? 'all' : c[1]; inMfg = code === '31-33'; if (!all) sectors[code] = lab.replace(/\s*\([\d-]+\)$/, '');
                cols.forEach(([, k], j) => { if (k !== '_total') (emp[k] = emp[k] || {})[code] = num(v[j]); });
              } else if (inMfg) cols.forEach(([, k], j) => { if (k !== '_total') (mfg[k] = mfg[k] || {})[lab] = num(v[j]); });
            }
          }
        } else if (/NUMBER OF UI COVERED ESTABLISHMENTS IN THE CITY OF CHICAGO/i.test(title)) {   // Table 35
          const hi = R.findIndex((r) => /GEOGRAPHIC DISTRICT/i.test(txt(r[0]))); if (hi < 0) { problems.push(`${where}: no column heads`); continue; }
          const cols = []; R[hi].forEach((c, i) => { const y = /^(\d{4})p?$/.exec(txt(c)); if (y && i > 0) cols.push([i, y[1]]); });
          estYears = cols.map((c) => c[1]);
          for (const r of R.slice(hi + 1)) {
            const lab = txt(r[0]); if (!/^60\d{3}\b|O'?HARE/i.test(lab)) continue;
            const v = cols.map(([i]) => r[i]); if (v.some((x) => num(x) != null)) est[zipKey(lab)] = v.map(num);
          }
        }
      }
    }
    if (month && !/^March$/i.test(month)) throw new Error(`This is IDES's ${month} ${year} special edition. The map keeps the yearly March reports: choose a year's regular ZIP instead.`);
    if (!Object.keys(emp).length && !Object.keys(jobs).length) throw new Error('No ZIP code employment tables were found: this may not be the Where Workers Work ZIP.');
    jobYears.sort();
    return { source: 'Illinois Department of Employment Security, Where Workers Work (' + file.name + ')', year: year || jobYears[jobYears.length - 1] || '', sectors, emp, mfg, est, estYears, jobs, jobYears, problems };
  }
  document.querySelectorAll('form[data-www-pdf]').forEach((form) => {
    const input = form.querySelector('input[type=file]'), btn = form.querySelector('button');
    const say = form.querySelector('.pdf-status') || form.appendChild(Object.assign(document.createElement('span'), { className: 'muted small pdf-status' }));
    let ready = false;
    form.addEventListener('submit', async (e) => {
      const f = input && input.files && input.files[0];
      if (ready || !f || !/\.(pdf|zip)$/i.test(f.name)) return;   // (a JSON made from it goes up as it is)
      e.preventDefault(); e.stopImmediatePropagation();
      const isZip = /\.zip$/i.test(f.name);
      if (btn) { btn.disabled = true; btn.textContent = isZip ? 'Reading the ZIP…' : 'Reading the PDF…'; }
      try {
        const out = await (isZip ? readWwwZip : readWww)(f, (m) => { say.textContent = m; });
        const dt = new DataTransfer(); dt.items.add(new File([JSON.stringify(out)], f.name.replace(/\.(pdf|zip)$/i, '.json'), { type: 'application/json' })); input.files = dt.files;
        say.textContent = 'Read. Uploading…'; ready = true; if (btn) btn.textContent = 'Starting…';
        HTMLFormElement.prototype.submit.call(form);
      } catch (err) {
        say.textContent = (isZip ? 'The ZIP' : 'The PDF') + ' could not be read: ' + (err && err.message ? err.message : err); if (btn) { btn.disabled = false; btn.textContent = 'Upload and preview'; }
      }
    }, true);
  });
})();
