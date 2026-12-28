/* Bibliothèque : recherche, tri, envoi de PDF (titre, auteur et couverture lus dans le navigateur). */
{
const $ = id => document.getElementById(id);
const lib = window.pdfjsLib;
if (lib) lib.GlobalWorkerOptions.workerSrc = '/assets/vendor/pdf.worker.min.js';

// recherche et tri
const all = $('all');
const norm = s => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[’']/g, ' ').replace(/œ/g, 'oe').toLowerCase();
const items = [...all.querySelectorAll('.book')].map(el => ({ el, q: norm(el.dataset.q), g: el.dataset.g ? el.dataset.g.split('|') : [], y: el.dataset.y === '' ? null : +el.dataset.y, a: el.dataset.a, t: el.dataset.t, d: el.dataset.d }));
const NONE = '-';                       // « non précisé »
const roman = n => ['', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII', 'XIII', 'XIV', 'XV', 'XVI', 'XVII', 'XVIII', 'XIX', 'XX', 'XXI'][n] || n;
const century = y => y < 0 ? -Math.ceil(-y / 100) : Math.ceil(y / 100);
const centuryName = c => `${roman(Math.abs(c))}${Math.abs(c) === 1 ? 'er' : 'e'} siècle${c < 0 ? ' av. J.-C.' : ''}`;
const yearName = y => y < 0 ? `${-y} av. J.-C.` : String(y);
const lastName = a => a.split(' ').pop() + ' ' + a;
const F = { genre: '', annee: '', auteur: '' }, SEL = { genre: 'fGenre', annee: 'fYear', auteur: 'fAuthor' };
const match = {
  genre: (b, v) => !v || (v === NONE ? !b.g.length : b.g.includes(v)),
  annee: (b, v) => !v || (v === NONE ? b.y === null : b.y !== null && (v[0] === 's' ? century(b.y) === +v.slice(1) : b.y === +v)),
  auteur: (b, v) => !v || (v === NONE ? !b.a : b.a === v),
};
const uniq = a => [...new Set(a)];
const OPTS = {
  genre: [['Tous les genres', ''], ...uniq(items.flatMap(b => b.g)).sort((a, b) => a.localeCompare(b, 'fr')).map(g => [g, g]), ['Non précisé', NONE]],
  annee: [['Toutes les années', ''],
    ...uniq(items.filter(b => b.y !== null).map(b => century(b.y))).sort((a, b) => b - a).map(c => [centuryName(c), 's' + c, 'Par siècle']),
    ...uniq(items.filter(b => b.y !== null).map(b => b.y)).sort((a, b) => b - a).map(y => [yearName(y), String(y), 'Par année']), ['Non précisée', NONE]],
  auteur: [['Tous les auteurs', ''], ...uniq(items.map(b => b.a).filter(Boolean)).sort((a, b) => lastName(a).localeCompare(lastName(b), 'fr')).map(a => [a, a]), ['Non précisé', NONE]],
};
for (const k in OPTS) {                 // construction des listes
  const sel = $(SEL[k]); let grp = null;
  for (const [label, val, group] of OPTS[k]) {
    if (val === NONE && !items.some(b => match[k](b, NONE))) continue;
    const o = new Option(label, val); o.dataset.label = label;
    if (group) { if (!grp || grp.label !== group) { grp = document.createElement('optgroup'); grp.label = group; sel.append(grp); } grp.append(o); } else sel.append(o);
  }
  sel.addEventListener('change', () => { F[k] = sel.value; filter(); });
}
function filter() {
  const words = norm($('search').value).split(/\s+/).filter(Boolean);
  const text = items.map(b => words.every(w => b.q.includes(w)));
  let n = 0;
  items.forEach((b, i) => { const ok = text[i] && Object.keys(F).every(k => match[k](b, F[k])); b.el.hidden = !ok; n += ok; });
  // nombre de livres par choix, compte tenu des autres filtres
  for (const k in F) for (const o of $(SEL[k]).options) {
    if (!o.value) continue;
    const c = items.filter((b, i) => text[i] && Object.keys(F).every(x => match[x](b, x === k ? o.value : F[x]))).length;
    o.textContent = `${o.dataset.label} (${c})`; o.disabled = !c && o.value !== F[k];
  }
  const active = Object.values(F).some(Boolean) || words.length;
  $('count').textContent = active ? `${n} livre${n > 1 ? 's' : ''} sur ${items.length}` : `${items.length} livre${items.length > 1 ? 's' : ''}`;
  $('clear').hidden = !active;
  if ($('resume')) $('resume').hidden = !!active;
  for (const k in F) $(SEL[k]).classList.toggle('on', !!F[k]);
  $('nores').hidden = n > 0 || !items.length;
  const p = new URLSearchParams(); for (const k in F) if (F[k]) p.set(k, F[k]); if ($('search').value.trim()) p.set('q', $('search').value.trim());
  const qs = p.toString();
  history.replaceState(null, '', qs ? '/?' + qs : '/');
  try { sessionStorage.setItem('books.filters', qs); } catch (e) {}
}
function sort() {
  const k = $('sort').value, byT = (a, b) => a.t.localeCompare(b.t, 'fr');
  const cmp = { t: byT, d: (a, b) => b.d.localeCompare(a.d), a: (a, b) => (a.a ? 0 : 1) - (b.a ? 0 : 1) || lastName(a.a).localeCompare(lastName(b.a), 'fr') || byT(a, b), y: (a, b) => (a.y ?? 9999) - (b.y ?? 9999) || byT(a, b) }[k];
  [...items].sort(cmp).forEach(b => all.appendChild(b.el));
  try { localStorage.setItem('books.sort', k); } catch (e) {}
}
// filtres de l'adresse (liens des fiches), sinon ceux de la visite en cours
{
  let qs = location.search.slice(1);
  if (!qs) try { qs = sessionStorage.getItem('books.filters') || ''; } catch (e) {}
  const p = new URLSearchParams(qs);
  for (const k in F) { const v = p.get(k) || ''; if ([...$(SEL[k]).options].some(o => o.value === v)) { F[k] = v; $(SEL[k]).value = v; } }
  $('search').value = p.get('q') || '';
}
$('search').addEventListener('input', filter);
$('sort').addEventListener('change', sort);
$('clear').addEventListener('click', () => { for (const k in F) { F[k] = ''; $(SEL[k]).value = ''; } $('search').value = ''; filter(); });
try { const s = localStorage.getItem('books.sort'); if (s) { $('sort').value = s; sort(); } } catch (e) {}
$('filters').hidden = !items.length;
filter();

// envoi
const cleanName = n => n.replace(/\.(pdf|epub|cbz|cbr|md|markdown|mdown|mkd|txt)$/i, '').replace(/[\s_]*\(?(z-library|1lib|z-lib).*$/i, '').replace(/_+/g, ' ').replace(/\s+/g, ' ').trim() || n;
const kind = f => /\.cb[rz]$/i.test(f.name) ? 'bd' : /\.epub$/i.test(f.name) || f.type === 'application/epub+zip' ? 'epub' : /\.(md|markdown|mdown|mkd|txt)$/i.test(f.name) ? 'md' : /\.pdf$/i.test(f.name) || /pdf$/i.test(f.type) ? 'pdf' : '';
const estPages = chars => Math.max(1, Math.round(chars / 1800));   // ≈ une page de livre
async function inspect(file) {
  const out = { title: cleanName(file.name), author: '', pages: 0, cover: '', desc: '' };
  const k = kind(file);
  if (k === 'epub' && window.Ebook) {
    try {
      const bk = await Ebook.openEpub(await file.arrayBuffer());
      if (bk.title) out.title = bk.title;
      out.author = bk.author;
      out.desc = bk.description || '';
      out.cover = await Ebook.coverJpeg(bk);
      let chars = 0;
      for (const it of bk.spine) { try { chars += (await bk.text(it.href)).replace(/<[^>]+>/g, '').replace(/\s+/g, ' ').length; } catch (e) {} }
      out.pages = estPages(chars);
    } catch (e) { /* EPUB abîmé : le serveur vérifiera */ }
    return out;
  }
  if (k === 'bd') {
    try {
      const bd = await Comic.inspect(file);
      // sans ComicInfo.xml, le titre vient du nom du fichier, sans les mentions entre crochets ou finales : « [équipe] … (2010) (Digital) »
      out.title = bd.title || out.title.replace(/^(\[[^\[\]]*\]\s*)+|(\s*(\([^()]*\)|\[[^\[\]]*\]))+$/g, '') || out.title;
      out.author = bd.author; out.desc = bd.desc; out.pages = bd.pages; out.cover = bd.cover;
    } catch (e) { /* archive abîmée : le serveur vérifiera */ }
    return out;
  }
  if (k === 'md' && window.Ebook) {
    const t = await file.text();
    const m = Ebook.parseMarkdown(t);
    if (m.title) out.title = m.title.replace(/[*_`]/g, '');
    out.author = m.author;
    out.pages = estPages(m.body.length);
    return out;
  }
  if (!lib) return out;
  try {
    const d = await lib.getDocument({ data: new Uint8Array(await file.arrayBuffer()) }).promise;
    out.pages = d.numPages;
    const info = (await d.getMetadata().catch(() => ({}))).info || {};
    if (info.Title && !/^(untitled|sans titre|microsoft word|document)/i.test(info.Title.trim())) out.title = info.Title.trim();
    if (info.Author) out.author = info.Author.trim();
    const pg = await d.getPage(1), v = pg.getViewport({ scale: 1 }), vp = pg.getViewport({ scale: 320 / v.width });
    const c = document.createElement('canvas'); c.width = vp.width; c.height = vp.height;
    const ctx = c.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
    await pg.render({ canvasContext: ctx, viewport: vp }).promise;
    out.cover = c.toDataURL('image/jpeg', 0.82);
    d.destroy();
  } catch (e) { /* PDF illisible par le navigateur : on envoie quand même, le serveur vérifiera */ }
  return out;
}
function row(name) {
  const el = document.createElement('div'); el.className = 'q';
  el.innerHTML = '<span></span><div class="bar"><i style="width:0"></i></div><small></small>';
  el.querySelector('span').textContent = name;
  $('queue').appendChild(el);
  return { el, bar: el.querySelector('i'), msg: el.querySelector('small') };
}
function send(file, meta, r) {
  return new Promise(res => {
    const fd = new FormData();
    fd.append('csrf', window.CSRF); fd.append('file', file);
    fd.append('title', meta.title); fd.append('author', meta.author); fd.append('pages', meta.pages); fd.append('cover', meta.cover); fd.append('desc', meta.desc || '');
    const x = new XMLHttpRequest();
    x.open('POST', '/api.php?action=upload');
    x.upload.onprogress = e => { if (e.lengthComputable) { r.bar.style.width = (e.loaded / e.total * 100) + '%'; r.msg.textContent = Math.round(e.loaded / e.total * 100) + ' %'; } };
    x.onload = () => { let j = {}; try { j = JSON.parse(x.responseText); } catch (e) {} res(x.status === 200 && j.ok ? j : { error: j.error || ('Erreur ' + x.status) }); };
    x.onerror = () => res({ error: 'Connexion interrompue' });
    x.send(fd);
  });
}
let added = 0; const fresh = [];
async function upload(files) {
  const all = [...files], list = all.filter(kind);
  all.filter(f => !kind(f)).forEach(f => { const r = row(f.name); r.el.classList.add('err'); r.msg.textContent = 'Format non pris en charge (PDF, EPUB, CBZ, CBR ou .md)'; });
  if (!list.length) return;
  for (let f of list) {
    const r = row(cleanName(f.name));
    if (f.size > window.MAX_MB * 1048576) { r.el.classList.add('err'); r.msg.textContent = `Trop gros (max ${window.MAX_MB} Mo)`; continue; }
    r.msg.textContent = 'Lecture…';
    if (kind(f) === 'bd') {   // les CBR deviennent des CBZ ici, sans perte
      try { f = await Comic.prepare(f, t => { r.msg.textContent = t; }); } catch (e) { r.el.classList.add('err'); r.msg.textContent = e.message; continue; }
      if (f.size > window.MAX_MB * 1048576) { r.el.classList.add('err'); r.msg.textContent = `Trop gros une fois converti (max ${window.MAX_MB} Mo)`; continue; }
      r.msg.textContent = 'Lecture…';
    }
    const meta = await inspect(f);
    r.el.querySelector('span').textContent = meta.title;
    const j = await send(f, meta, r);
    if (j.error) { r.el.classList.add('err'); r.msg.textContent = j.error; }
    else { r.msg.textContent = j.duplicate ? 'Déjà dans la bibliothèque' : 'Ajouté'; added++; if (!j.duplicate) fresh.push([j.id, r]); }
  }
  // fiche : recherche des infos sur internet pour les nouveaux livres
  for (const [id, r] of fresh) {
    r.msg.textContent = 'Ajouté · recherche de la fiche…';
    try { await fetch(`/api.php?action=enrich&id=${id}`, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': window.CSRF }, body: '{}' }); } catch (e) {}
    r.msg.textContent = 'Ajouté';
  }
  fresh.length = 0;
  if (added) setTimeout(() => location.reload(), 900);
}
window.addBooks = upload;   // utilisé par l'application Android (fichiers partagés)
$('file').addEventListener('change', e => { upload(e.target.files); e.target.value = ''; });
let dragN = 0;
addEventListener('dragenter', e => { e.preventDefault(); dragN++; document.body.classList.add('dragging'); });
addEventListener('dragleave', () => { if (--dragN <= 0) { dragN = 0; document.body.classList.remove('dragging'); } });
addEventListener('dragover', e => e.preventDefault());
addEventListener('drop', e => { e.preventDefault(); dragN = 0; document.body.classList.remove('dragging'); if (e.dataTransfer.files.length) upload(e.dataTransfer.files); });
}
