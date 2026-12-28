{
const $ = id => document.getElementById(id);
const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
// typographie française : espaces insécables fines autour de « » : ; ! ?
const fr = s => s.replace(/\s+([:;!?»])/g, '\u202F$1').replace(/«\s+/g, '«\u202F').replace(/\s+([%])/g, '\u202F$1');
const lib = window.pdfjsLib;
if (lib) lib.GlobalWorkerOptions.workerSrc = '/assets/vendor/pdf.worker.min.js';
const B = window.BOOK; // { id, title, pages, format, pos, csrf }
const FMT = B.format || 'pdf';      // pdf | epub | md | cbz
const COMIC = FMT === 'cbz';        // BD : uniquement le mode page, en images
let ready = false, nParts = 0, ebookToc = null, anchorMap = new Map();

/* ---------- appels au serveur ---------- */
function api(action, body, opts = {}) {
  return fetch(`/api.php?action=${action}&id=${B.id}`, {
    method: body === undefined ? 'GET' : 'POST', credentials: 'same-origin', keepalive: !!opts.keepalive,
    headers: body === undefined ? {} : { 'Content-Type': 'application/json', 'X-CSRF': B.csrf },
    body: body === undefined ? undefined : JSON.stringify(body)
  }).then(r => { if (r.status === 401) { location.href = '/login.php?next=' + encodeURIComponent(location.pathname + location.search); throw new Error('auth'); } return r.json(); });
}

/* ---------- préférences ---------- */
const FONTS = [
  ['Literata', '"Literata",Georgia,serif'], ['Source Serif', '"Source Serif 4",Georgia,serif'], ['Garamond', '"EB Garamond",Garamond,serif'],
  ['Atkinson', '"Atkinson Hyperlegible",system-ui,sans-serif'], ['Lexend', '"Lexend",system-ui,sans-serif'], ['Système', 'system-ui,-apple-system,"Segoe UI",sans-serif']
];
const DEF = { skin: 'auto', font: 0, fs: 20, lh: 1.6, mw: 36, just: true, indent: true, zoom: 100, tint: true, taps: true, bd: 'ecran' };
let P = { ...DEF };
// préférences : celles du compte (serveur), à défaut celles de cet appareil
let local = {};
try { local = JSON.parse(localStorage.getItem('liseuse.prefs') || '{}'); } catch (e) {}
const server = window.PREFS || {};
P = { ...DEF, ...local, ...server };
if (!Object.keys(server).length && !Object.keys(local).length && innerWidth < 600) P.fs = 18;
let prefT = 0, prefsReady = false;
const savePrefs = () => {
  try { localStorage.setItem('liseuse.prefs', JSON.stringify(P)); } catch (e) {}
  if (!prefsReady) return;
  clearTimeout(prefT); prefT = setTimeout(() => api('prefs', P).catch(() => {}), 1200);
};

function effSkin() {
  if (P.skin !== 'auto') return P.skin;
  const t = document.documentElement.dataset.theme;
  if (t === 'dark' || t === 'light') return t;
  return matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
}
const fitted = () => COMIC && P.bd !== 'largeur';   // une page de BD = un écran
function applyPrefs() {
  document.documentElement.dataset.skin = effSkin();
  const s = document.documentElement.style;
  s.setProperty('--ff', FONTS[P.font][1]); s.setProperty('--fs', P.fs + 'px'); s.setProperty('--lh', P.lh); s.setProperty('--mw', P.mw + 'em');
  $('text').classList.toggle('just', P.just); $('text').classList.toggle('indent', P.indent);
  document.body.classList.toggle('tint', P.tint && !COMIC);
  document.documentElement.classList.toggle('fit', fitted());
  $('zoomGrp').hidden = fitted();
  document.querySelectorAll('#bdFit button').forEach(b => b.setAttribute('aria-pressed', b.dataset.v === P.bd));
  $('fs').value = P.fs; $('fsV').textContent = P.fs + ' px';
  $('lh').value = P.lh; $('lhV').textContent = (+P.lh).toFixed(2).replace('.', ',');
  $('mw').value = P.mw; $('mwV').textContent = P.mw < 31 ? 'Étroite' : P.mw < 42 ? 'Moyenne' : 'Large';
  $('zoom').value = P.zoom; $('zV').textContent = P.zoom + ' %';
  $('just').checked = P.just; $('indent').checked = P.indent; $('tint').checked = P.tint; $('taps').checked = P.taps;
  document.querySelectorAll('#skins button').forEach(b => b.setAttribute('aria-pressed', b.dataset.v === P.skin));
  document.querySelectorAll('#fonts button').forEach((b, i) => b.setAttribute('aria-pressed', i === P.font));
  savePrefs();
}
$('fonts').innerHTML = FONTS.map(([n, f], i) => `<button data-i="${i}" style="font-family:${esc(f)}">${n}</button>`).join('');
matchMedia('(prefers-color-scheme: dark)').addEventListener?.('change', applyPrefs);

/* ---------- état du lecteur ---------- */
let quietUntil = 0; // défilements faits par le programme : ne pas masquer les menus
let book = null, doc = null, blocks = null, cum = null, total = 1, mode = 'text', heads = [], els = [];
let pageEls = [], ratio = 0.7071;

/* ---------- ouverture du livre ---------- */
async function openBook() {
  if (COMIC) return openComic();
  $('prep').hidden = false; $('prepTxt').textContent = 'Chargement du livre…';
  let buf;
  try {
    const r = await fetch('/file.php?id=' + B.id, { credentials: 'same-origin' });
    if (r.status === 401) { location.href = '/login.php'; return; }
    if (!r.ok) throw new Error('HTTP ' + r.status);
    const len = +r.headers.get('Content-Length') || 0, reader = r.body.getReader(), parts = []; let got = 0;
    for (;;) {
      const { done, value } = await reader.read(); if (done) break;
      parts.push(value); got += value.length;
      if (len) { $('prepBar').style.width = (got / len * 100) + '%'; $('prepTxt').textContent = `Chargement du livre… ${Math.round(got / 1048576 * 10) / 10} / ${Math.round(len / 1048576 * 10) / 10} Mo`; }
    }
    buf = new Uint8Array(got); let o = 0; for (const p of parts) { buf.set(p, o); o += p.length; }
    if (FMT !== 'pdf') return openEbook(buf);
    doc = await lib.getDocument({ data: buf }).promise;
    nParts = doc.numPages; ready = true;
  } catch (e) {
    $('prepTxt').textContent = 'Impossible d’ouvrir ce livre (' + (e.message || e) + ').'; return;
  }
  $('prep').hidden = true; $('prepBar').style.width = '0';
  const v = (await doc.getPage(1)).getViewport({ scale: 1 }); ratio = v.width / v.height;
  const pos = B.pos || {};
  let start = pos.mode;
  if (!start) { // PDF scanné ? on ouvre directement en mode page
    let chars = 0;
    for (let i = 1; i <= Math.min(6, doc.numPages); i++) chars += (await (await doc.getPage(i)).getTextContent()).items.reduce((s, it) => s + (it.str || '').trim().length, 0);
    start = chars < 40 ? 'page' : 'text';
  }
  mode = start;
  await setMode(start, pos);
}
/* BD : les images arrivent une par une, sans télécharger toute l'archive */
async function openComic() {
  document.querySelector('.seg').hidden = true;
  $('bdOpts').hidden = false; $('tintRow').hidden = true;
  if (!B.plan?.length) { $('prepTxt').textContent = 'Impossible d’ouvrir cette BD : aucune image lisible.'; return; }
  doc = { numPages: B.plan.length };
  nParts = doc.numPages; ready = true;
  $('prep').hidden = true;
  await setMode('page', B.pos || {});
}
/* EPUB et Markdown : uniquement le mode texte */
async function openEbook(buf) {
  document.querySelector('.seg').hidden = true;
  $('prepTxt').textContent = 'Mise en forme…'; $('prepBar').style.width = '0';
  try {
    if (FMT === 'epub') {
      const bk = await Ebook.openEpub(buf);
      const r = await Ebook.epubBlocks(bk, (i, n) => { $('prepTxt').textContent = `Mise en forme… chapitre ${i} sur ${n}`; $('prepBar').style.width = (i / n * 100) + '%'; });
      blocks = r.blocks; nParts = bk.spine.length;
      blocks.forEach((b, i) => (b.anchors || []).forEach(a => { if (!anchorMap.has(a)) anchorMap.set(a, i); }));
      ebookToc = bk.toc.map(t => ({ title: t.title, level: t.level, i: anchorMap.get(t.href) ?? anchorMap.get(t.href.split('#')[0]) })).filter(t => t.i !== undefined && t.title);
      if (!ebookToc.length) ebookToc = null;
    } else {
      const r = await Ebook.markdownBlocks(new TextDecoder('utf-8').decode(buf));
      blocks = r.blocks; nParts = r.sections;
    }
  } catch (e) { $('prepTxt').textContent = 'Impossible d’ouvrir ce livre (' + (e.message || e) + ').'; return; }
  if (!blocks.length) { $('prepTxt').textContent = 'Ce fichier ne contient pas de texte lisible.'; return; }
  $('prep').hidden = true; ready = true;
  renderText();
  const pos = B.pos && B.pos.mode === 'text' ? B.pos : {};
  mode = 'text';
  await setMode('text', pos);
}
// liens internes (sommaire du livre, notes de bas de page)
$('text').addEventListener('click', e => {
  const a = e.target.closest('a[data-href]'); if (!a) return;
  e.preventDefault();
  const t = a.dataset.href;
  const el = $('text').querySelector(`[data-anchor="${CSS.escape(t)}"]`);
  if (el) { quietUntil = Date.now() + 400; scrollTo(0, scrollY + el.getBoundingClientRect().top - 80); return; }
  const i = anchorMap.get(t) ?? anchorMap.get(t.split('#')[0]);
  if (i !== undefined) goBlock(i);
});
function partLabel(p) {
  return FMT === 'pdf' ? `Page ${p + 1} sur ${nParts}` : FMT === 'epub' ? `Chapitre ${Math.min(p + 1, nParts)} sur ${nParts}` : '';
}
function closeBook() { savePos(true); location.href = '/book.php?id=' + B.id; }
$('back').onclick = closeBook;

/* ---------- mode texte ---------- */
async function hasImage(pg) {
  try { const ops = await pg.getOperatorList(), O = lib.OPS; return ops.fnArray.some(f => f === O.paintImageXObject || f === O.paintJpegXObject || f === O.paintInlineImageXObject || f === O.paintImageMaskXObject); }
  catch (e) { return false; }
}
async function getBlocks() {
  // texte déjà remis en forme par un autre lecteur ?
  try { const c = await api('reflow'); if (c && c.v === Reflow.version && Array.isArray(c.blocks)) return c.blocks; } catch (e) {}
  $('prep').hidden = false;
  const pages = [], n = doc.numPages;
  for (let i = 1; i <= n; i++) {
    const pg = await doc.getPage(i);
    const pl = Reflow.pageLines(await pg.getTextContent(), pg.getViewport({ scale: 1 }));
    if (!pl.lines.length) pl.img = await hasImage(pg);
    pages.push(pl);
    if (i % 4 === 0 || i === n) { $('prepTxt').textContent = `Mise en forme du texte… page ${i} sur ${n}`; $('prepBar').style.width = (i / n * 100) + '%'; await new Promise(r => setTimeout(r)); }
  }
  const b = Reflow.buildBlocks(pages);
  $('prep').hidden = true;
  api('reflow', { v: Reflow.version, blocks: b }).catch(() => {});
  return b;
}
function renderText() {
  const chars = blocks.reduce((s, b) => s + b.text.length, 0);
  const scanned = FMT === 'pdf' && chars < nParts * 150;
  cum = []; let acc = 0;
  blocks.forEach(b => { cum.push(acc); acc += Math.max(b.text.length, b.type === 'fig' ? 600 : 1); });
  total = acc || 1;
  heads = [];
  let html = scanned ? `<div class="warn">Ce PDF contient peu ou pas de texte (pages scannées ou images) : il se lit mieux en <button data-go-page>mode page</button>. Pour en tirer un vrai texte, il faudrait d’abord lui appliquer une reconnaissance de caractères (OCR).</div>` : '';
  html += blocks.map((b, i) => {
    if (b.type === 'html') {
      if (b.head && b.text) heads.push({ i, text: b.text, page: b.page, level: b.head === 1 ? 1 : 2 });
      return b.html.replace(/^<([a-z0-9]+)/i, `<$1 data-i="${i}"`);
    }
    if (b.type === 'h') { if (/[A-Za-zÀ-ÿ]{2}/.test(b.text)) heads.push({ i, text: b.text, page: b.page, level: b.level }); const t = b.level === 1 ? 'h2' : 'h3'; return `<${t} data-i="${i}">${esc(fr(b.text))}</${t}>`; }
    if (b.type === 'fig') return `<figure data-i="${i}" data-p="${b.page}"><canvas></canvas><figcaption>Illustration, page ${b.page + 1}</figcaption></figure>`;
    if (b.type === 'note') return `<p class="nt" data-i="${i}">${esc(fr(b.text))}</p>`;
    const m = b.tab && b.text.match(/^(.*?)[\s…]+(\d{1,4})$/);
    if (m) return `<p class="tb" data-i="${i}"><span>${esc(fr(m[1]))}</span><span>${m[2]}</span></p>`;
    return `<p${b.tab ? ' class="tb"' : ''} data-i="${i}">${esc(fr(b.text))}</p>`;
  }).join('') + `<div class="end">Fin · ${esc(B.title)}</div>`;
  $('text').innerHTML = html;
  els = [...$('text').querySelectorAll('[data-i]')];
  if (FMT !== 'pdf') { // typographie française dans le HTML des EPUB / Markdown
    const w = document.createTreeWalker($('text'), NodeFilter.SHOW_TEXT, { acceptNode: n => n.parentElement.closest('pre,code') ? 2 : 1 });
    for (let n; (n = w.nextNode());) { const v = fr(n.nodeValue); if (v !== n.nodeValue) n.nodeValue = v; }
  }
  $('text').querySelectorAll('figure[data-p]').forEach(f => figObs.observe(f));
  buildToc();
}
const figObs = new IntersectionObserver(es => es.forEach(async e => {
  if (!e.isIntersecting || e.target.dataset.done) return;
  e.target.dataset.done = 1; figObs.unobserve(e.target);
  if (!doc) return;
  const cv = e.target.querySelector('canvas'), pg = await doc.getPage(+e.target.dataset.p + 1).catch(() => null);
  if (!pg) return;
  const v1 = pg.getViewport({ scale: 1 }), w = Math.min(460, e.target.clientWidth || 460) * Math.min(devicePixelRatio || 1, 2);
  const vp = pg.getViewport({ scale: w / v1.width });
  cv.width = vp.width; cv.height = vp.height; cv.style.setProperty('--ar', v1.width / v1.height);
  pg.render({ canvasContext: cv.getContext('2d'), viewport: vp });
}), { rootMargin: '800px 0px' });

function topBlock() {
  const y = (document.body.classList.contains('calm') ? 12 : 72);
  let lo = 0, hi = els.length - 1, best = 0;
  while (lo <= hi) { const m = (lo + hi) >> 1; const r = els[m].getBoundingClientRect(); if (r.bottom <= y) lo = m + 1; else { best = m; hi = m - 1; } }
  const el = els[best]; if (!el) return { i: 0, f: 0 };
  const r = el.getBoundingClientRect();
  return { i: +el.dataset.i, f: Math.max(0, Math.min(1, (y - r.top) / (r.height || 1))) };
}
function goBlock(i, f = 0) {
  const el = $('text').querySelector(`[data-i="${i}"]`); if (!el) return;
  const r = el.getBoundingClientRect();
  quietUntil = Date.now() + 400;
  scrollTo(0, scrollY + r.top + r.height * f - 72);
}

/* ---------- mode page ---------- */
let pageObs = null, rendering = new Map();
function buildPages() {
  const n = doc.numPages;
  $('pages').style.setProperty('--pw', Math.round(860 * P.zoom / 100) + 'px');
  $('pages').innerHTML = COMIC
    ? B.plan.map(([w, h], i) => `<div class="pg bd" style="--ar:${w && h ? w / h : ratio}"><img alt="Page ${i + 1}" draggable="false"></div>`).join('')
    : Array.from({ length: n }, (_, i) => `<div class="pg" data-n="${i + 1}" style="aspect-ratio:${ratio}"><canvas></canvas></div>`).join('');
  pageEls = [...$('pages').children];
  pageObs?.disconnect();
  pageObs = new IntersectionObserver(es => es.forEach(e => {
    const i = pageEls.indexOf(e.target);
    if (e.isIntersecting) drawPage(i); else dropPage(i);
  }), { rootMargin: '150% 0px' });
  pageEls.forEach(el => pageObs.observe(el));
  buildToc();
}
async function drawPage(i) {
  if (COMIC) {
    const el = pageEls[i], im = el?.firstChild; if (!im || im.getAttribute('src')) return;
    im.onload = () => el.style.setProperty('--ar', im.naturalWidth / im.naturalHeight);
    im.onerror = () => el.classList.add('ko');
    im.src = `/page.php?id=${B.id}&n=${i}`;
    return;
  }
  const el = pageEls[i]; if (!el || el.dataset.w == el.clientWidth) return;
  rendering.get(i)?.cancel();
  const pg = await doc.getPage(i + 1);
  const v1 = pg.getViewport({ scale: 1 });
  el.style.aspectRatio = v1.width / v1.height;
  const w = el.clientWidth, dpr = Math.min(devicePixelRatio || 1, 2.5);
  const vp = pg.getViewport({ scale: w / v1.width * dpr });
  const off = document.createElement('canvas'); off.width = Math.floor(vp.width); off.height = Math.floor(vp.height);
  const task = pg.render({ canvasContext: off.getContext('2d'), viewport: vp });
  rendering.set(i, task);
  try { await task.promise; } catch (e) { return; } finally { if (rendering.get(i) === task) rendering.delete(i); }
  const cv = el.querySelector('canvas'); cv.width = off.width; cv.height = off.height; cv.getContext('2d').drawImage(off, 0, 0);
  el.dataset.w = w;
}
function dropPage(i) {
  if (COMIC) { const im = pageEls[i]?.firstChild; if (im) { im.onload = im.onerror = null; im.removeAttribute('src'); } return; }
  const el = pageEls[i]; if (!el || !el.dataset.w) return;
  rendering.get(i)?.cancel();
  const cv = el.querySelector('canvas'); cv.width = 0; cv.height = 0; delete el.dataset.w;
}
function curPage() {
  const y = innerHeight * 0.35; let lo = 0, hi = pageEls.length - 1, best = 0;
  while (lo <= hi) { const m = (lo + hi) >> 1; const r = pageEls[m].getBoundingClientRect(); if (r.top <= y) { best = m; lo = m + 1; } else hi = m - 1; }
  const r = pageEls[best]?.getBoundingClientRect();
  return { p: best, f: r ? Math.max(0, Math.min(1, (y - r.top) / r.height)) : 0 };
}
function goPage(p, f = 0) { const el = pageEls[p]; if (!el) return; quietUntil = Date.now() + 400; const r = el.getBoundingClientRect(); if (fitted()) { scrollTo(0, scrollY + r.top); return; } scrollTo(0, scrollY + r.top + r.height * f - innerHeight * 0.35 + (f ? 0 : innerHeight * 0.35 - 64)); }
function rezoom() {
  if (mode !== 'page') return;
  const keep = curPage();
  $('pages').style.setProperty('--pw', Math.round(860 * P.zoom / 100) + 'px');
  pageEls.forEach(el => delete el.dataset.w);
  requestAnimationFrame(() => { goPage(keep.p, keep.f); pageEls.forEach((el, i) => { const r = el.getBoundingClientRect(); if (r.bottom > -innerHeight && r.top < innerHeight * 2) drawPage(i); }); });
}

/* ---------- bascule de mode ---------- */
async function setMode(m, pos = {}) {
  // position actuelle, exprimée en page du PDF pour passer d'un mode à l'autre
  let page = pos.page ?? 0, frac = pos.f ?? 0, bi = pos.block;
  if (blocks && mode === 'text' && !$('text').hidden && pos.page === undefined) { const t = topBlock(); bi = t.i; frac = t.f; page = blocks[t.i]?.page ?? 0; }
  else if (mode === 'page' && pageEls.length && pos.page === undefined) { const c = curPage(); page = c.p; frac = c.f; bi = undefined; }
  mode = m;
  $('mText').setAttribute('aria-pressed', m === 'text'); $('mPage').setAttribute('aria-pressed', m === 'page');
  $('textOpts').hidden = m !== 'text'; $('pageOpts').hidden = m !== 'page';
  $('text').hidden = m !== 'text'; $('pages').hidden = m !== 'page';
  if (m === 'text') {
    if (!blocks) { blocks = await getBlocks(); renderText(); }
    else buildToc();
    if (bi === undefined || pos.mode !== 'text') { const k = blocks.findIndex(b => b.page >= page); bi = k < 0 ? 0 : k; if (pos.mode !== 'text') frac = 0; }
    requestAnimationFrame(() => goBlock(bi, frac));
  } else {
    if (!pageEls.length) buildPages(); else buildToc();
    requestAnimationFrame(() => { goPage(page, pos.mode === 'page' ? frac : 0); });
  }
  setTimeout(updateWhere, 60);
}
$('mText').onclick = () => mode !== 'text' && setMode('text');
$('mPage').onclick = () => FMT === 'pdf' && mode !== 'page' && setMode('page');

/* ---------- progression, sommaire, position ---------- */
function fmtLeft(chars) {
  const min = Math.round(chars / 1100);
  if (min < 1) return 'Presque fini';
  return min < 60 ? `≈ ${min} min restantes` : `≈ ${Math.floor(min / 60)} h ${String(min % 60).padStart(2, '0')} restantes`;
}
let pct = 0;
function updateWhere() {
  if (!ready || $('reader').hidden) return;
  if (mode === 'text' && blocks?.length) {
    const t = topBlock(), b = blocks[t.i];
    pct = Math.min(1, (cum[t.i] + t.f * Math.max(b.text.length, 1)) / total);
    if (scrollY + innerHeight >= document.documentElement.scrollHeight - 4) pct = 1;
    $('wPage').textContent = [partLabel(b.page), Math.round(pct * 100) + ' %'].filter(Boolean).join(' · ');
    $('wLeft').textContent = fmtLeft(total * (1 - pct));
    markToc(t.i);
  } else if (mode === 'page' && pageEls.length) {
    const c = curPage(); pct = (c.p + c.f) / doc.numPages;
    if (scrollY + innerHeight >= document.documentElement.scrollHeight - 4) pct = 1;
    $('wPage').textContent = `Page ${c.p + 1} sur ${doc.numPages} · ${Math.round(pct * 100)} %`;
    $('wLeft').textContent = '';
  }
  if (!dragging) $('prog').value = Math.round(pct * 1000);
}
let saveT = 0;
let lastSent = '';
function savePos(now) {
  if (!ready) return;
  clearTimeout(saveT);
  const go = () => {
    let pos = null;
    if (mode === 'text' && blocks && els.length) { const t = topBlock(); pos = { mode, block: t.i, f: +t.f.toFixed(4), page: blocks[t.i]?.page ?? 0 }; }
    else if (mode === 'page' && pageEls.length) { const c = curPage(); pos = { mode, page: c.p, f: +c.f.toFixed(4) }; }
    if (!pos) return;
    const body = { pos, pct: +pct.toFixed(4) }, key = JSON.stringify(body);
    if (key === lastSent) return;
    lastSent = key; B.pos = pos;
    api('progress', body, { keepalive: !!now }).catch(() => { lastSent = ''; });
  };
  now ? go() : (saveT = setTimeout(go, 1500));
}
let dragging = false;
$('prog').oninput = () => {
  dragging = true; const v = $('prog').value / 1000;
  if (mode === 'text' && blocks) { const target = v * total; let i = cum.findIndex(c => c > target) - 1; if (i < -1) i = blocks.length - 1; if (i < 0) i = 0; goBlock(i); }
  else { const x = v * doc.numPages; goPage(Math.min(doc.numPages - 1, Math.floor(x)), x % 1); }
};
$('prog').onchange = () => { dragging = false; updateWhere(); savePos(); };

function buildToc() {
  let items = '';
  if (ebookToc) {
    items = '<h4>Sommaire</h4>' + ebookToc.map(t => `<a href="#" data-b="${t.i}" class="${t.level ? 'l2' : ''}"><span>${esc(t.title.length > 80 ? t.title.slice(0, 78) + '…' : t.title)}</span><span></span></a>`).join('');
  } else if (mode === 'text' && heads.length) {
    items = '<h4>Sommaire</h4>' + heads.map(h => `<a href="#" data-b="${h.i}" class="${h.level === 2 && heads.some(x => x.level === 1) ? 'l2' : ''}"><span>${esc(h.text.length > 80 ? h.text.slice(0, 78) + '…' : h.text)}</span><span>${FMT === 'pdf' ? h.page + 1 : ''}</span></a>`).join('');
  }
  $('toc').innerHTML = items || '<h4>Sommaire</h4>';
  if (!items && doc) outlineToc();
  else if (!items) $('toc').innerHTML += '<p style="padding:8px 12px;color:var(--mut);font-size:14px">Ce livre n’a pas de titres de chapitres.</p>';
}
async function outlineToc() {
  let out = [];
  if (COMIC) { B.plan.forEach(([, , dir], p) => { if (dir && dir !== B.plan[p - 1]?.[2]) out.push({ t: dir, p, lvl: 0 }); }); if (out.length < 2) out = []; }   // un dossier = un chapitre
  else try {
    const ol = await doc.getOutline();
    const walk = async (arr, lvl) => { for (const o of arr || []) { let p = null; try { const dest = typeof o.dest === 'string' ? await doc.getDestination(o.dest) : o.dest; if (dest) p = await doc.getPageIndex(dest[0]); } catch (e) {} if (p !== null) out.push({ t: o.title, p, lvl }); if (lvl < 1) await walk(o.items, lvl + 1); } };
    await walk(ol, 0);
  } catch (e) {}
  if (!out.length) { const step = Math.max(1, Math.round(doc.numPages / 20)); for (let p = 0; p < doc.numPages; p += step) out.push({ t: 'Page ' + (p + 1), p, lvl: 0 }); }
  $('toc').innerHTML = '<h4>Sommaire</h4>' + out.map(o => `<a href="#" data-p="${o.p}" class="${o.lvl ? 'l2' : ''}"><span>${esc(o.t)}</span><span>${o.p + 1}</span></a>`).join('');
}
function markToc(i) {
  let on = null; $('toc').querySelectorAll('a[data-b]').forEach(a => { a.classList.remove('on'); if (+a.dataset.b <= i) on = a; });
  on?.classList.add('on');
}
$('toc').onclick = e => {
  const a = e.target.closest('a'); if (!a) return; e.preventDefault();
  if (a.dataset.b !== undefined) { if (mode !== 'text') setMode('text', { mode: 'text', block: +a.dataset.b, f: 0 }); else goBlock(+a.dataset.b); }
  else { const p = +a.dataset.p; if (mode === 'text' && blocks) { const k = blocks.findIndex(b => b.page >= p); goBlock(k < 0 ? 0 : k); } else goPage(p); }
  closeSheets();
};

/* ---------- panneaux ---------- */
function closeSheets() { ['settings', 'toc'].forEach(id => $(id).hidden = true); $('setBtn').setAttribute('aria-expanded', false); $('tocBtn').setAttribute('aria-expanded', false); $('scrim').hidden = true; }
function toggleSheet(id, btn) {
  const open = $(id).hidden; closeSheets();
  if (open) { $(id).hidden = false; btn.setAttribute('aria-expanded', true); $('scrim').hidden = false; document.body.classList.remove('calm'); if (id === 'toc') $('toc').querySelector('a.on')?.scrollIntoView({ block: 'center' }); }
}
$('setBtn').onclick = () => toggleSheet('settings', $('setBtn'));
$('tocBtn').onclick = () => toggleSheet('toc', $('tocBtn'));
$('scrim').onclick = closeSheets;

function keepPlace(fn) {
  if (mode !== 'text' || !blocks || $('reader').hidden) { fn(); return; }
  const t = topBlock(); fn(); requestAnimationFrame(() => goBlock(t.i, t.f));
}
$('skins').onclick = e => { const b = e.target.closest('button'); if (b) { P.skin = b.dataset.v; applyPrefs(); } };
$('fonts').onclick = e => { const b = e.target.closest('button'); if (b) keepPlace(() => { P.font = +b.dataset.i; applyPrefs(); }); };
const num = (id, k, conv = Number) => $(id).addEventListener('input', () => keepPlace(() => { P[k] = conv($(id).value); applyPrefs(); }));
num('fs', 'fs'); num('lh', 'lh'); num('mw', 'mw');
$('fsM').onclick = () => keepPlace(() => { P.fs = Math.max(14, P.fs - 1); applyPrefs(); });
$('fsP').onclick = () => keepPlace(() => { P.fs = Math.min(32, P.fs + 1); applyPrefs(); });
['just', 'indent'].forEach(k => $(k).onchange = () => keepPlace(() => { P[k] = $(k).checked; applyPrefs(); }));
$('tint').onchange = () => { P.tint = $('tint').checked; applyPrefs(); };
$('taps').onchange = () => { P.taps = $('taps').checked; applyPrefs(); };
$('bdFit').onclick = e => { const b = e.target.closest('button'); if (!b || b.dataset.v === P.bd) return; const { p } = curPage(); P.bd = b.dataset.v; applyPrefs(); requestAnimationFrame(() => goPage(p)); };
$('zoom').oninput = () => { P.zoom = +$('zoom').value; applyPrefs(); rezoom(); };
$('zM').onclick = () => { P.zoom = Math.max(50, P.zoom - 10); applyPrefs(); rezoom(); };
$('zP').onclick = () => { P.zoom = Math.min(200, P.zoom + 10); applyPrefs(); rezoom(); };

/* ---------- navigation : défilement, touches, toucher ---------- */
let lastY = scrollY, tick = false;
addEventListener('scroll', () => {
  if ($('reader').hidden || tick) return; tick = true;
  requestAnimationFrame(() => {
    tick = false;
    const dy = scrollY - lastY;
    if (Math.abs(dy) > 6 && $('settings').hidden && $('toc').hidden && Date.now() > quietUntil) document.body.classList.toggle('calm', dy > 0 && scrollY > 120);
    lastY = scrollY;
    updateWhere(); savePos();
  });
}, { passive: true });
function turn(dir) {
  if (fitted()) { document.body.classList.add('calm'); goPage(Math.max(0, Math.min(doc.numPages - 1, curPage().p + dir))); return; }
  const h = innerHeight - (document.body.classList.contains('calm') ? 0 : 120);
  const step = Math.max(200, h - parseFloat(getComputedStyle($('text')).fontSize) * P.lh * 1.5);
  scrollBy({ top: dir * step, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
}
// BD en page entière : la molette tourne une page par cran, le pavé tactile une page par geste (l'élan qui suit est ignoré)
let wheelAt = 0, wheelTurn = 0;
addEventListener('wheel', e => {
  if (!fitted() || e.ctrlKey || !e.deltaY || e.target.closest('.sheet')) return;
  e.preventDefault();
  const now = Date.now(), gap = now - wheelAt; wheelAt = now;
  if (now - wheelTurn < 250 || (gap < 180 && Math.abs(e.deltaY) < 80)) return;
  wheelTurn = now; turn(Math.sign(e.deltaY));
}, { passive: false });
addEventListener('keydown', e => {
  if ($('reader').hidden || e.target.matches('input,select,textarea') || e.metaKey || e.ctrlKey || e.altKey) return;
  if (e.key === 'Escape') { if (!$('settings').hidden || !$('toc').hidden) closeSheets(); else closeBook(); }
  else if (['ArrowRight', 'PageDown', ' '].includes(e.key) && !e.shiftKey) { e.preventDefault(); mode === 'page' && e.key === 'ArrowRight' && !fitted() ? goPage(Math.min(doc.numPages - 1, curPage().p + 1)) : turn(1); }
  else if (['ArrowLeft', 'PageUp'].includes(e.key) || (e.key === ' ' && e.shiftKey)) { e.preventDefault(); mode === 'page' && e.key === 'ArrowLeft' && !fitted() ? goPage(Math.max(0, curPage().p - (curPage().f > 0.05 ? 0 : 1))) : turn(-1); }
  else if (e.key === '+' || e.key === '=') { if (mode === 'text') $('fsP').click(); else $('zP').click(); }
  else if (e.key === '-') { if (mode === 'text') $('fsM').click(); else $('zM').click(); }
  else if (e.key === 't' && !COMIC) $('mText').click(); else if (e.key === 'p' && FMT === 'pdf') $('mPage').click();
});
let ptr = null;
addEventListener('pointerdown', e => { ptr = { x: e.clientX, y: e.clientY, t: Date.now(), type: e.pointerType }; });
addEventListener('click', e => {
  if ($('reader').hidden || !ptr || e.target.closest('.chrome,.sheet,#scrim,button,a,input,label,.warn')) return;
  if (Math.hypot(e.clientX - ptr.x, e.clientY - ptr.y) > 10 || Date.now() - ptr.t > 500) return;
  if (String(getSelection())) return;
  const x = e.clientX / innerWidth;
  if (ptr.type !== 'mouse' && P.taps && x < 0.28) turn(-1);
  else if (ptr.type !== 'mouse' && P.taps && x > 0.72) turn(1);
  else document.body.classList.toggle('calm');
});
$('text').addEventListener('click', e => { if (e.target.closest('[data-go-page]')) setMode('page'); });
let rz = 0; addEventListener('resize', () => { clearTimeout(rz); rz = setTimeout(rezoom, 250); });
addEventListener('pagehide', () => savePos(true));
document.addEventListener('visibilitychange', () => document.hidden && savePos(true));

/* ---------- démarrage ---------- */
applyPrefs();
prefsReady = true;
if (FMT === 'pdf' && !lib) $('prepTxt').textContent = 'La bibliothèque PDF n’a pas pu se charger.';
else if (FMT !== 'pdf' && !COMIC && !(window.Ebook && window.DOMPurify)) $('prepTxt').textContent = 'Les bibliothèques EPUB/Markdown n’ont pas pu se charger.';
else openBook();
}
