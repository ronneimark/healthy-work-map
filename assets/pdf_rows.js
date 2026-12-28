/* Workplace Record - reads a list of PDFs in the browser and sends the server their text, for the update cards whose
 * source publishes its records only as PDFs the server can't read: the Illinois Human Rights Commission's decisions, and the Workers' Compensation Commission's monthly
 * indexes of its decisions (data-pdf-mode="iwcc": each index's table rows are sent, as JSON, in place of its text). Used
 * on the Data Updates page (admin/sources.php) by a form with data-pdf-rows: the server first lists the PDFs to read
 * (data-list), each PDF comes through the server (data-pdf + its number, since the source's site doesn't let other
 * sites' pages fetch it), and the start and end of each one's text go back gzipped, as the file "rows". PDF.js (Mozilla)
 * is loaded from cdnjs. */
(function () {
  'use strict';
  const PDFJS = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.4.168/pdf.min.mjs';
  const WORKER = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.4.168/pdf.worker.min.mjs';
  const HEAD = 4000, TAIL = 8000;
  // the Workers' Compensation Commission's monthly index tables (data-pdf-mode="iwcc"): items [{p,x,y,s}] -> rows [{d,c,n,a,t,f}]
  function iwccRows(items) {
    const DEC = /^\s*(\d\d)\s*IWCC\s*(\d{0,4})\s*$/i, CASE = /^\s*\d\dW?C\d{5,6}\s*$|^\s*\d\d\s*(WC|OD)\s*\d{4,6}\s*$/i;
    const DATE = /^\s*(\d{1,2}\/\d{1,2}\/\d{4}|[A-Z][a-z]{2}\s+\d{1,2},?\s+\d{4})\s*$/;
    const out = []; let cols = null;
    const pages = [...new Set(items.map(i => i.p))];
    for (const p of pages) {
      const it = items.filter(i => i.p === p && i.s.trim());
      const hName = it.find(i => /case\s*name/i.test(i.s)), hAuth = it.find(i => /^\s*(author|decision issued by|jurisdiction)\b/i.test(i.s) || /issued by/i.test(i.s)), hProc = it.find(i => /proceeding/i.test(i.s)), hDate = it.find(i => /date\s*filed/i.test(i.s));
      if (hAuth) cols = { auth: hAuth.x, proc: hProc ? hProc.x : null, date: hDate ? hDate.x : null };
      if (!cols) continue;
      const top = hAuth ? Math.min(hAuth.y, hName ? hName.y : Infinity) - 2 : Infinity;
      const decs = it.filter(i => DEC.test(i.s) && i.y < top);
      if (!decs.length) continue;
      const decX = Math.min(...decs.map(d => d.x));
      const rows = decs.map(d => ({ d: d.s.replace(DEC, (m, a, b) => (b.length >= 3 ? a + 'IWCC' + b.padStart(4, '0') : '')), y: d.y, items: [] }));
      const gap = rows.length > 1 ? Math.min(...rows.slice(1).map((r, k) => Math.abs(rows[k].y - r.y)).filter(g => g > 1)) : 30;
      for (const i of it) {
        if (i.y >= top || DEC.test(i.s)) continue;
        let best = null, bd = 1e9; for (const r of rows) { const dd = Math.abs(r.y - i.y); if (dd < bd) { bd = dd; best = r; } }
        if (best && bd <= Math.max(gap * 0.75, 12)) best.items.push(i);
      }
      for (const r of rows) {
        const c = r.items.find(i => CASE.test(i.s)), dt = r.items.find(i => DATE.test(i.s));
        const caseX = c ? c.x : decX + 60;
        // the author column starts where its first value starts if left of the header
        const rest = r.items.filter(i => i !== c && i !== dt);
        const nameI = rest.filter(i => i.x > caseX + 15 && i.x < cols.auth - 8);
        const authI = rest.filter(i => i.x >= cols.auth - 8 && (cols.proc == null || i.x < cols.proc - 8));
        const procI = cols.proc == null ? [] : rest.filter(i => i.x >= cols.proc - 8 && (cols.date == null || i.x < cols.date - 8));
        const j = a => a.sort((u, v) => (v.y - u.y) || (u.x - v.x)).map(i => i.s.trim()).join(' ').replace(/\s+/g, ' ').trim();
        let f = dt ? dt.s.trim() : '', a = j(authI);
        if (!f) { const m = r.items.map((i) => i.s).join(' ').match(/\b(\d{1,2}\/\d{1,2}\/\d{4}|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\.?\s*\d{1,2},?\s+\d{4})\b/i); if (m) { f = m[1]; a = a.replace(m[1], '').trim(); } }
        out.push({ d: r.d, c: c ? c.s.replace(/\s+/g, '') : '', n: j(nameI), a, t: j(procI), f });
      }
    }
    return out;
  }
  async function tableOf(pdfjs, buf) {
    const doc = await pdfjs.getDocument({ data: buf }).promise; const items = [];
    for (let p = 1; p <= doc.numPages; p++) { const tc = await (await doc.getPage(p)).getTextContent(); for (const i of tc.items) if (i.str.trim()) items.push({ p, x: Math.round(i.transform[4] * 10) / 10, y: Math.round(i.transform[5] * 10) / 10, s: i.str }); }
    return JSON.stringify(iwccRows(items));
  }
  /* the Workers' Compensation Commission's month of decisions (from 2022 on, when the files have text): each decision's
     first page and the city where the arbitrator heard the case ("...Arbitrator of the Commission, in the city of Chicago") */
  async function decOf(pdfjs, buf, tick, nums) {   // (nums: the month's decision numbers, so a decision cited in another's text isn't taken for it)
    const doc = await pdfjs.getDocument({ data: buf }).promise; const out = {}; let cur = null;
    for (let p = 1; p <= doc.numPages; p++) {
      const tc = await (await doc.getPage(p)).getTextContent(); const t = tc.items.map((i) => i.str).join(' ').replace(/\s+/g, ' ');
      for (const m of t.matchAll(/\b(\d\d)\s?IWCC\s?0*(\d{1,4})\b/gi)) { const k = m[1] + 'IWCC' + m[2].padStart(4, '0'); if (nums && nums.size && !nums.has(k)) continue; cur = k; if (!out[cur]) out[cur] = [p, '']; break; }
      if (cur && !out[cur][1]) { const v = t.match(/Arbitrator of the Commission,?\s+in the city of\s+([A-Za-z][A-Za-z .'-]{1,30}?)\s*,/i) || t.match(/hearing (?:was )?held before (?:Commissioner|Arbitrator)[^.]{0,60}?\s+in\s+([A-Z][A-Za-z .'-]{1,30}?),\s+Illinois/); if (v) out[cur][1] = v[1].trim().toUpperCase(); }
      if (tick && p % 50 === 0) tick(p, doc.numPages);
    }
    await doc.destroy();
    return out;
  }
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
        say.textContent = form.dataset.pdfMode === 'iwcc' ? 'Listing the monthly indexes not yet read…' : 'Listing the decisions whose respondent is a place on the map…';
        const L = await fetch(form.dataset.list, { credentials: 'same-origin' }).then((r) => { if (!r.ok) throw new Error('the server could not list them (' + r.status + ')'); return r.json(); });
        if (L.error) throw new Error(L.error);
        const pdfjs = await import(PDFJS); pdfjs.GlobalWorkerOptions.workerSrc = WORKER;
        const rows = []; let done = 0, failed = 0; const todo = L.cands.slice();
        const work = async () => { while (todo.length) { const c = todo.shift();
          try { const buf = await fetch(form.dataset.pdf + c.i, { credentials: 'same-origin' }).then((r) => { if (!r.ok) throw new Error(r.status); return r.arrayBuffer(); });
            if (form.dataset.pdfMode === 'iwcc') {
              const R = { rows: JSON.parse(await tableOf(pdfjs, buf)) };
              if (c.d) {   // (and the month's decisions: where each case was heard, and its page)
                const b2 = await fetch(form.dataset.pdf + c.i + '&d=1', { credentials: 'same-origin' }).then((r) => { if (!r.ok) throw new Error(r.status); return r.arrayBuffer(); });
                R.dec = await decOf(pdfjs, b2, (p, n) => { say.textContent = `Reading ${c.title}'s decisions: page ${p} of ${n} (${done} of ${L.cands.length} months done)… keep this page open.`; }, new Set(R.rows.map((x) => x.d).filter(Boolean)));
              }
              rows.push({ i: c.i, t: JSON.stringify(R) });
            } else rows.push({ i: c.i, t: await textOf(pdfjs, buf) }); }
          catch (err) { failed++; rows.push({ i: c.i, t: '' }); }
          done++; say.textContent = `Reading ${form.dataset.pdfMode === 'iwcc' ? 'the monthly indexes' : 'the decisions'}: ${done} of ${L.cands.length}${failed ? ` (${failed} could not be read)` : ''}… keep this page open.`; } };
        await Promise.all([work(), work(), work()]);
        say.textContent = 'Sending what was read…';
        const gz = await new Response(new Blob([JSON.stringify({ rows })]).stream().pipeThrough(new CompressionStream('gzip'))).blob();
        const dt = new DataTransfer(); dt.items.add(new File([gz], 'rows.json.gz', { type: 'application/gzip' })); input.files = dt.files;
        form.dataset.ready = '1'; HTMLFormElement.prototype.submit.call(form);
      } catch (err) { say.textContent = 'Stopped: ' + (err && err.message ? err.message : err); btn.disabled = false; btn.textContent = label; }
    });
  });
})();
