/* Workplace Record - reads a PDF list (a table of text) in the browser and uploads it as a CSV, for the update cards whose
 * source publishes only a PDF: the Illinois Department of Labor's registered day and temporary labor agencies. Used on the
 * Data Updates page (admin/sources.php) by any upload form with data-pdf-csv. The columns are told from the header row (the
 * first line holding every word in data-pdf-head) by where each header starts across the page; each later line's text goes
 * in the column it starts under. PDF.js (Mozilla) is loaded from cdnjs only when a PDF is chosen. */
(function () {
  'use strict';
  const PDFJS = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.4.168/pdf.min.mjs';
  const WORKER = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.4.168/pdf.worker.min.mjs';
  const csvCell = (s) => (/[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s);
  async function pdfToCsv(file, headWords, status) {
    const pdfjs = await import(PDFJS); pdfjs.GlobalWorkerOptions.workerSrc = WORKER;
    const doc = await pdfjs.getDocument({ data: await file.arrayBuffer() }).promise;
    let cols = null; const out = [];
    for (let p = 1; p <= doc.numPages; p++) {
      status(`Reading page ${p} of ${doc.numPages}…`);
      const tc = await (await doc.getPage(p)).getTextContent();
      // the page's text by line (top to bottom), each line's pieces left to right
      const lines = new Map();
      tc.items.forEach((it) => { const s = (it.str || '').trim(); if (!s) return; const y = Math.round(it.transform[5]); const key = [...lines.keys()].find((k) => Math.abs(k - y) <= 2); const k = key === undefined ? y : key; if (!lines.has(k)) lines.set(k, []); lines.get(k).push([it.transform[4], s]); });
      [...lines.keys()].sort((a, b) => b - a).forEach((y) => {
        const parts = lines.get(y).sort((a, b) => a[0] - b[0]);
        const text = parts.map((x) => x[1]).join(' ');
        if (headWords.every((w) => text.toUpperCase().includes(w.toUpperCase()))) { if (!cols) { cols = parts.map((x) => [x[0], x[1]]); out.push(cols.map((c) => csvCell(c[1])).join(',')); } return; }   // (the header, again on each page)
        if (!cols) return;
        const row = cols.map(() => []);
        parts.forEach(([x, s]) => { let i = 0; cols.forEach((c, j) => { if (x >= c[0] - 3) i = j; }); row[i].push(s); });
        out.push(row.map((r) => csvCell(r.join(' '))).join(','));
      });
    }
    if (!cols) throw new Error('No header row (' + headWords.join(', ') + ') was found in the PDF, so it may not be the right file.');
    return out.join('\n');
  }
  document.querySelectorAll('form[data-pdf-csv]').forEach((form) => {
    const input = form.querySelector('input[type=file]'), btn = form.querySelector('button'), say = form.querySelector('.pdf-status') || form.appendChild(Object.assign(document.createElement('span'), { className: 'muted small pdf-status' }));
    const head = (form.dataset.pdfHead || '').split('|').filter(Boolean);
    let ready = false;
    form.addEventListener('submit', async (e) => {
      const f = input && input.files && input.files[0];
      if (ready || !f || !/\.pdf$/i.test(f.name)) return;   // (a CSV goes up as it is)
      e.preventDefault(); e.stopImmediatePropagation();
      if (btn) { btn.disabled = true; btn.textContent = 'Reading the PDF…'; }
      try {
        const asOf = (f.name.match(/(\d{1,2})[-_.](\d{1,2})[-_.](\d{2,4})/) || [])[0] || '';
        const csv = (asOf ? '# as of ' + asOf.replace(/[_.]/g, '-') + '\n' : '') + await pdfToCsv(f, head, (m) => { say.textContent = m; });
        const dt = new DataTransfer(); dt.items.add(new File([csv], f.name.replace(/\.pdf$/i, '.csv'), { type: 'text/csv' })); input.files = dt.files;
        say.textContent = 'Read. Uploading…'; ready = true; if (btn) btn.textContent = 'Starting…';
        HTMLFormElement.prototype.submit.call(form);
      } catch (err) {
        say.textContent = 'The PDF could not be read: ' + (err && err.message ? err.message : err); if (btn) { btn.disabled = false; btn.textContent = 'Upload and preview'; }
      }
    }, true);
  });
})();
