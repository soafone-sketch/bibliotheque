/* Fiche du livre : choix du visuel, modification, recherche des infos sur internet. */
{
const $ = id => document.getElementById(id);
const F = window.FICHE;
const post = (action, body) => fetch(`/api.php?action=${action}&id=${F.id}${action === 'enrich' && body?.force ? '&force=1' : ''}`, {
  method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': F.csrf }, body: JSON.stringify(body || {})
}).then(r => r.json().catch(() => ({ error: 'Réponse invalide (' + r.status + ')' })));

// galerie
document.querySelectorAll('.thumb').forEach(t => t.addEventListener('click', () => {
  $('mainImg').src = t.dataset.src; $('mainImg').alt = t.title;
  document.querySelectorAll('.thumb').forEach(x => x.setAttribute('aria-pressed', x === t));
}));

// formulaire de modification
$('editBtn')?.addEventListener('click', () => {
  const f = $('editForm'), open = f.hidden; f.hidden = !open;
  $('editBtn').setAttribute('aria-expanded', open);
  if (open) f.querySelector('input').focus();
});

// recherche des infos (automatique à la première visite, ou sur demande)
async function enrich(force) {
  const btn = $('refresh');
  if (btn) { btn.disabled = true; btn.textContent = 'Recherche en cours…'; }
  if (!$('searching')) $('summary').insertAdjacentHTML('afterbegin', '<p class="searching" id="searching">Recherche d’informations sur internet…</p>');
  const r = await post('enrich', { force });
  if (r.error) {
    $('searching').textContent = r.error;
    if (btn) { btn.disabled = false; btn.textContent = 'Réessayer'; }
    return;
  }
  location.reload();
}
$('refresh')?.addEventListener('click', () => enrich(true));
if (F.enrich) enrich(false);

// couverture : BnF ou ancienne
$('coverBtn')?.addEventListener('click', async ev => {
  const b = ev.currentTarget, on = b.dataset.to === '1';
  b.disabled = true; if (on) b.textContent = 'Recherche à la BnF…';
  const r = await post('bnf_cover', { on });
  if (r.error) { b.disabled = false; b.textContent = r.error; }
  else if (on && !r.found) b.textContent = 'La BnF n’a pas de couverture pour ce livre';
  else location.reload();
});

// EPUB sans résumé : on récupère la présentation de l'éditeur contenue dans le fichier
if (F.epubDesc && !F.enrich && window.Ebook) {
  (async () => {
    try {
      const buf = await fetch('/file.php?id=' + F.id, { credentials: 'same-origin' }).then(r => r.arrayBuffer());
      const bk = await Ebook.openEpub(buf);
      await post('epub_desc', { desc: bk.description || '' });
      if (bk.description) location.reload();
    } catch (e) { /* EPUB illisible : tant pis */ }
  })();
}
}
