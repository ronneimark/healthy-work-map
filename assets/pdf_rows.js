/* Workplace Record - reads a list of PDFs in the browser and sends the server their text, for the update cards whose
 * source publishes its records only as PDFs the server can't read: the Illinois Human Rights Commission's decisions. Used
 * on the Data Updates page (admin/sources.php) by a form with data-pdf-rows: the server first lists the PDFs to read
 * (data-list), each PDF comes through the server (data-pdf + its number, since the source's site doesn't let other
 * sites' pages fetch it), and the start and end of each one's text go back gzipped, as the file "rows". PDF.js (Mozilla)
 * is loaded from cdnjs. */
(function () {
  'use strict';
  const PDFJS = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.4.168/pdf.min.mjs';
  const WORKER = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.4.168/pdf.worker.min.mjs';
  const HEAD = 4000, TAIL = 8000;
  async function textOf(pdfjs, buf) {
    const doc = await pdfjs.getDocument({ data: buf }).promise;
    const want = [...new Set([1, 2, 3, doc.numPages - 2, doc.numPages - 1, doc.numPages].filter((p) => p >= 1 && p <= doc.numPages))];
    const parts = [];
    for (const p of want) { const tc = await (await doc.getPage(p)).getTextContent(); parts.push(tc.items.map((i) => i.str).join(' ')); }
    const t = parts.join('\n').replace(/\s+/g, ' ');
    return t.length > HEAD + TAIL ? t.slice(0, HEAD) + ' … ' + t.slice(-TAIL) : t;
  }
  document.querySelectorAll('form[data-pdf-rows]').forEach((form) => {
    const btn = form.querySelector('button'), say = form.querySelector('.pdf-status'), input = form.querySelector('input[type=file][name=rows]');
    form.addEventListener('submit', async (e) => {
      if (form.dataset.ready) return;
      e.preventDefault();
      btn.disabled = true; const label = btn.textContent;
      try {
        say.textContent = 'Listing the decisions whose respondent is a place on the map…';
        const L = await fetch(form.dataset.list, { credentials: 'same-origin' }).then((r) => { if (!r.ok) throw new Error('the server could not list them (' + r.status + ')'); return r.json(); });
        if (L.error) throw new Error(L.error);
        const pdfjs = await import(PDFJS); pdfjs.GlobalWorkerOptions.workerSrc = WORKER;
        const rows = []; let done = 0, failed = 0; const todo = L.cands.slice();
        const work = async () => { while (todo.length) { const c = todo.shift();
          try { const buf = await fetch(form.dataset.pdf + c.i, { credentials: 'same-origin' }).then((r) => { if (!r.ok) throw new Error(r.status); return r.arrayBuffer(); }); rows.push({ i: c.i, t: await textOf(pdfjs, buf) }); }
          catch (err) { failed++; rows.push({ i: c.i, t: '' }); }
          done++; say.textContent = `Reading the decisions: ${done} of ${L.cands.length}${failed ? ` (${failed} could not be read)` : ''}… keep this page open.`; } };
        await Promise.all([work(), work(), work()]);
        say.textContent = 'Sending what was read…';
        const gz = await new Response(new Blob([JSON.stringify({ rows })]).stream().pipeThrough(new CompressionStream('gzip'))).blob();
        const dt = new DataTransfer(); dt.items.add(new File([gz], 'rows.json.gz', { type: 'application/gzip' })); input.files = dt.files;
        form.dataset.ready = '1'; HTMLFormElement.prototype.submit.call(form);
      } catch (err) { say.textContent = 'Stopped: ' + (err && err.message ? err.message : err); btn.disabled = false; btn.textContent = label; }
    });
  });
})();
