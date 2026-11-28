/*
 * harvest.js — harvest every exam programme from UU's cursusplanner.
 *
 * cursusplanner has no public API and its course lists depend on a server
 * session, so this runs in a browser: open https://cursusplanner.uu.nl/,
 * paste this file into the developer console, and wait (~20 min, one
 * programme at a time; keep the tab in the foreground, browsers throttle
 * background tabs). When it finishes it downloads harvest-<year>.json;
 * put that in data/ and run `php build.php`.
 *
 *   window.cpHarvest      progress and results while it runs
 *   cpDownload()          download whatever has been harvested so far
 *
 * The output is raw: one entry per programme with the rows exactly as
 * cursusplanner lists them. build.php turns it into the catalogue.
 */
(async () => {
  const DELAY_MS = 250; // be polite: one request pair at a time, small pause

  const parse = html => new DOMParser().parseFromString(html, 'text/html');
  const text = el => (el?.textContent || '').replace(/\s+/g, ' ').trim();
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  // cursusplanner occasionally never answers; don't let one request hang the run
  const get = url => fetch(url, { signal: AbortSignal.timeout(30000) });

  // 1. Programme list, with the faculty / type / group headings above each.
  const home = parse(await (await fetch('/')).text());
  const headings = el => {
    const out = [];
    for (let n = el.parentElement; n; n = n.parentElement) {
      if (n.id && n.id.startsWith('collapse-')) {
        const a = home.querySelector(`a[href="#${CSS.escape(n.id)}"]`);
        if (a) out.unshift(text(a));
      }
    }
    return out.filter(h => h !== "Examenprogramma's");
  };
  const programmes = [...home.querySelectorAll('input.examprogram-checkboxes-hidden')].map(cb => ({
    code: cb.value,
    name: (cb.dataset.name || '').trim(),
    path: headings(cb), // e.g. ["Faculteit Bètawetenschappen", "Bachelors", "Wiskunde"]
  }));
  const yearSel = [...home.querySelectorAll('select option')].find(o => o.selected && /\d{4}\s*\/\s*\d{4}/.test(o.textContent));
  const year = text(yearSel) || '';

  const out = window.cpHarvest = {
    source: location.origin,
    year,
    started: new Date().toISOString(),
    finished: null,
    done: 0,
    total: programmes.length,
    errors: [],
    programmes,
  };

  window.cpDownload = () => {
    const blob = new Blob([JSON.stringify(out)], { type: 'application/json' });
    const a = Object.assign(document.createElement('a'), {
      href: URL.createObjectURL(blob),
      download: `harvest-${(year || 'unknown').replace(/\D+/g, '-').replace(/^-|-$/g, '')}.json`,
    });
    document.body.append(a);
    a.click();
    a.remove();
  };

  // 2. Each programme: select it (sets the server session), then read the list.
  //    "session showed nothing" usually means the programme has no courses
  //    this year (old cohorts); those are retried once and then left out.
  const harvestOne = async p => {
    await get('/study/' + encodeURIComponent(p.code));
    const d = parse(await (await get('/Curriculum/getCourseList')).text());
    const main = d.querySelector('.mainStudy input.courseID')?.value;
    if (main !== p.code) throw new Error(`session showed ${main ?? 'nothing'}`);
    const rows = [];
    let section = null;
    d.querySelectorAll('h3, tr.multiaccordion-entry').forEach(el => {
      if (el.tagName === 'H3') { section = text(el); return; }
      const cell = c => el.querySelector('.' + c);
      const slotSpan = cell('ep-timeslot')?.querySelector('[title]');
      const comp = cell('ep-ep')?.querySelector('div');
      rows.push({
        id: (el.id || '').replace(/^course/, ''),
        code: text(cell('ep-courseID')),
        title: text(cell('ep-coursename')),
        level: text(cell('ep-niveau')),
        ec: text(cell('ep-ects')),
        slot: text(cell('ep-timeslot')),           // "AD BC" = AD or BC (parallel groups)
        slotTitle: slotSpan?.getAttribute('title') || '',
        section,
        comp: comp?.getAttribute('title') || '',
        compShort: text(comp),
      });
    });
    p.rows = rows;
  };

  for (const p of programmes) {
    try {
      await harvestOne(p);
    } catch (e) {
      out.errors.push({ code: p.code, error: String(e) });
    }
    out.done++;
    if (out.done % 25 === 0) console.log(`cursusplanner harvest: ${out.done}/${out.total}`);
    await sleep(DELAY_MS);
  }

  // 3. Retry failures once; what still fails is reported in out.errors.
  const failed = out.errors.map(e => e.code);
  out.errors = [];
  for (const code of failed) {
    const p = programmes.find(x => x.code === code);
    try {
      await harvestOne(p);
    } catch (e) {
      out.errors.push({ code, error: String(e) });
    }
    await sleep(DELAY_MS * 2);
  }

  out.finished = new Date().toISOString();
  console.log(`cursusplanner harvest done: ${out.total} programmes, ${out.errors.length} errors`);
  if (!window.cpNoAutoDownload) window.cpDownload();
})();
