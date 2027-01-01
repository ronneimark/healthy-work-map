/* Workplace Record - reads IDES's "Where Workers Work" report (a PDF) in the browser and uploads its Chicago ZIP code tables
 * as JSON, for the Data Updates card "Jobs and workplaces by ZIP code (IDES)". Two kinds of table are read:
 *   - Tables 9-16, UI-covered (private sector) employment in each Chicago district by ZIP code, in March of the report year:
 *     one column per ZIP code (after a TOTALS column), one row per industry sector; "A/" is a suppressed figure.
 *   - Table 35, the number of UI-covered establishments in the City of Chicago by district and ZIP code, one column a year.
 * Each row holds one figure per column, in order, so the figures are matched to columns by position. PDF.js (Mozilla) is
 * loaded from cdnjs only when a PDF is chosen. */
(function () {
  'use strict';
  const PDFJS = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.4.168/pdf.min.mjs';
  const WORKER = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.4.168/pdf.worker.min.mjs';
  const zipKey = (s) => (/60610\s*&\s*(606)?54/.test(s) ? '60610,60654' : /O'?HARE/i.test(s) ? '60666' : s.replace(/\*$/, ''));
  async function lines(doc, p) {
    const tc = await (await doc.getPage(p)).getTextContent(); const R = [];
    tc.items.forEach((it) => { const s = (it.str || '').trim(); if (!s) return; const y = it.transform[5]; const r = R.find((q) => Math.abs(q.y - y) <= 3);
      if (r) r.c.push([it.transform[4], s]); else R.push({ y, c: [[it.transform[4], s]] }); });
    return R.sort((a, b) => b.y - a.y).map((r) => r.c.sort((a, b) => a[0] - b[0]));
  }
  async function readWww(file, status) {
    const pdfjs = await import(PDFJS); pdfjs.GlobalWorkerOptions.workerSrc = WORKER;
    const doc = await pdfjs.getDocument({ data: await file.arrayBuffer() }).promise;
    const emp = {}, est = {}, sectors = {}; let year = '', years = [], problems = [];
    const num = (s) => (s === 'A/' || s === '-' ? null : +s.replace(/,/g, ''));
    for (let p = 1; p <= doc.numPages; p++) {
      status(`Reading page ${p} of ${doc.numPages}…`);
      const L = await lines(doc, p); const title = L.slice(0, 4).map((r) => r.map((c) => c[1]).join(' ')).join(' ');
      if (/EMPLOYMENT IN .* BY ZIP CODE/i.test(title) && !/through/i.test(title)) {
        const y = /March (\d{4})/.exec(title); if (y) year = y[1];
        const hi = L.findIndex((r) => r.some((c) => /INDUSTRY/.test(c[1]))); if (hi < 0) continue;
        const h = L[hi].filter((c) => !/INDUSTRY/.test(c[1])).map((c) => c[1]); const H = [];
        for (let i = 0; i < h.length; i++) { let s = h[i]; if (/^\d{1,4}$/.test(s) && /^\d+$/.test(h[i + 1] || '') && (s + h[i + 1]).length === 5) { s += h[i + 1]; i++; } H.push(s === 'TOTALS' ? '_total' : zipKey(s)); }
        for (let i = hi + 1; i < L.length; i++) {
          const row = L[i], lab = row[0][1]; const m = /\(([\d-]+)\)\s*$/.exec(lab), all = /^ALL INDUSTRIES/.test(lab);
          if (row[0][0] > 140 || (!m && !all)) continue;
          const code = all ? 'all' : m[1]; if (!all) sectors[code] = lab.replace(/\s*\([\d-]+\)\s*$/, '');
          const vals = row.slice(1).map((c) => c[1]).filter((s) => /^[\d,]+$|^A\/$/.test(s));
          if (vals.length !== H.length) { problems.push(`page ${p}, ${code}`); continue; }
          H.forEach((k, j) => { if (k !== '_total') (emp[k] = emp[k] || {})[code] = num(vals[j]); });
        }
      } else if (/NUMBER OF UI COVERED ESTABLISHMENTS IN THE CITY OF CHICAGO/i.test(title)) {
        L.forEach((row) => {
          const t = row.map((c) => c[1]);
          if (/GEOGRAPHIC DISTRICT/.test(t[0])) { years = t.slice(1).map((s) => s.replace(/p$/, '')); return; }
          let lab = t[0]; if (/^60$/.test(lab) && /^\d{3}$/.test(t[1] || '')) { lab = '60' + t[1]; t.splice(1, 1); }
          if (!/^60\d{3}\*?$|60610\s*&|O'?HARE/i.test(lab)) return;
          const vals = t.slice(1).filter((s) => /^[\d,]+$|^-$/.test(s)).map(num);
          if (years.length && vals.length === years.length) est[zipKey(lab)] = vals;
        });
      }
    }
    if (!Object.keys(emp).length) throw new Error('No ZIP code employment tables (Tables 9-16) were found: this may not be the Where Workers Work report.');
    return { source: 'Illinois Department of Employment Security, Where Workers Work (' + file.name + ')', year, years, sectors, emp, est, problems };
  }
  document.querySelectorAll('form[data-www-pdf]').forEach((form) => {
    const input = form.querySelector('input[type=file]'), btn = form.querySelector('button');
    const say = form.querySelector('.pdf-status') || form.appendChild(Object.assign(document.createElement('span'), { className: 'muted small pdf-status' }));
    let ready = false;
    form.addEventListener('submit', async (e) => {
      const f = input && input.files && input.files[0];
      if (ready || !f || !/\.pdf$/i.test(f.name)) return;   // (a JSON made from it goes up as it is)
      e.preventDefault(); e.stopImmediatePropagation();
      if (btn) { btn.disabled = true; btn.textContent = 'Reading the PDF…'; }
      try {
        const out = await readWww(f, (m) => { say.textContent = m; });
        const dt = new DataTransfer(); dt.items.add(new File([JSON.stringify(out)], f.name.replace(/\.pdf$/i, '.json'), { type: 'application/json' })); input.files = dt.files;
        say.textContent = 'Read. Uploading…'; ready = true; if (btn) btn.textContent = 'Starting…';
        HTMLFormElement.prototype.submit.call(form);
      } catch (err) {
        say.textContent = 'The PDF could not be read: ' + (err && err.message ? err.message : err); if (btn) { btn.disabled = false; btn.textContent = 'Upload and preview'; }
      }
    }, true);
  });
})();
