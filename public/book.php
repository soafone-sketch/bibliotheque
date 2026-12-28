<?php
// Fiche d'un livre : visuels, auteur, date, ISBN, résumé, lien Wikipédia, et accès à la lecture.
require __DIR__ . '/../src/bootstrap.php';
$u = require_login();
$id = (int)($_GET['id'] ?? 0);
$b = q('SELECT b.*, u.name AS up_name, u.email AS up_email FROM books b LEFT JOIN users u ON u.id = b.uploaded_by WHERE b.id = ?', [$id])->fetch();
if (!$b) { flash("Ce livre n'existe plus.", 'err'); redirect('/'); }
$canEdit = can_edit_book($u, $b);
$summary = $b['summary'] ?: ($b['epub_desc'] && $b['epub_desc'] !== '-' ? short_summary($b['epub_desc']) : null);
$summarySrc = $b['summary'] ? $b['summary_src'] : ($summary ? 'présentation contenue dans le fichier' : null);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
    check_csrf();
    $t = fn($k, $n = 255) => trim(mb_substr((string)($_POST[$k] ?? ''), 0, $n));
    $url = fn($k) => preg_match('#^https?://\S+$#i', $t($k, 500)) ? $t($k, 500) : null;
    $isbn = $t('isbn', 30);
    $isbn = $isbn === '' ? null : (format_isbn($isbn) ?? $isbn);
    $title = $t('title') ?: $b['title'];
    $sum = $t('summary', 3000);
    q('UPDATE books SET title = ?, author = ?, meta_status = IFNULL(meta_status, "ok"), meta_at = IFNULL(meta_at, ?) WHERE id = ?', [$title, $t('author'), now_utc(), $id]);
    save_manual($b, ['author_name' => $t('author_name'), 'published' => $t('published', 40), 'isbn' => (string)$isbn, 'author_url' => (string)$url('author_url'),
        'work_url' => (string)$url('work_url'), 'genres' => implode(',', clean_genres((array)($_POST['genres'] ?? [])))]);
    $norm = fn($x) => trim(str_replace("\r\n", "\n", (string)$x));
    if ($norm($sum) !== $norm($summary)) {
        save_manual($b = q('SELECT * FROM books WHERE id = ?', [$id])->fetch(), ['summary' => $sum]);
        q('UPDATE books SET summary_src = ? WHERE id = ?', [$sum === '' ? null : 'saisi à la main', $id]);
    }
    flash('Fiche enregistrée.');
    redirect('/book.php?id=' . $id);
}

$prog = q('SELECT pct, updated_at FROM progress WHERE user_id = ? AND book_id = ?', [$u['id'], $id])->fetch();
$pct = $prog ? (float)$prog['pct'] : 0;
$visuals = json_decode((string)$b['visuals'], true) ?: [];
$images = [];
if (has_bnf_cover($b)) $images[] = ['src' => cover_url($b), 'label' => 'Couverture : BnF'];
if ($b['has_cover']) $images[] = ['src' => "/cover.php?id=$id", 'label' => 'Couverture du fichier'];
foreach ($visuals as $v) $images[] = ['src' => "/cover.php?id=$id&v=" . (int)$v['n'], 'label' => 'Visuel : ' . $v['src']];
$author = book_author($b);
$genres = book_genres($b);
$year = year_of($b['published']);
$fmt = FORMATS[$b['format']]['label'] ?? strtoupper($b['format']);
$needEnrich = $b['meta_status'] === null;
$needEpubDesc = !$b['summary'] && $b['format'] === 'epub' && $b['epub_desc'] === null;
$by = $b['up_name'] ?: ($b['up_email'] ? strtok($b['up_email'], '@') : null);

page_head($b['title'], ['nav' => 'lib']);
?>
<main class="wrap fiche">
  <a class="backlink" href="/">← Bibliothèque</a>
  <div class="fiche-grid">
    <section class="gallery" aria-label="Visuels">
      <div class="main-visual">
        <?php if ($images): ?><img id="mainImg" src="<?= e($images[0]['src']) ?>" alt="<?= e($images[0]['label']) ?>">
        <?php else: ?><div class="cover-ph"><span><?= e($b['title']) ?></span><?php if ($author): ?><small><?= e($author) ?></small><?php endif; ?></div><?php endif; ?>
      </div>
      <?php if (count($images) > 1): ?>
      <div class="thumbs" role="group" aria-label="Choisir un visuel">
        <?php foreach ($images as $i => $im): ?>
          <button type="button" class="thumb" aria-pressed="<?= $i ? 'false' : 'true' ?>" data-src="<?= e($im['src']) ?>" title="<?= e($im['label']) ?>"><img src="<?= e($im['src']) ?>" alt="<?= e($im['label']) ?>" loading="lazy"></button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </section>

    <section class="info">
      <p class="kicker"><?= e($fmt) ?> · <?= exact_pages($b['format']) ? '' : '≈ ' ?><?= (int)$b['pages'] ?> pages</p>
      <h1><?= e($b['title']) ?></h1>
      <?php if ($author): ?>
      <p class="byline">
        <?php if ($b['author_img']): ?><img src="/cover.php?id=<?= $id ?>&a=1" alt="" class="portrait"><?php endif; ?>
        <?php if ($b['author_url']): ?><a href="<?= e($b['author_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($author) ?> <span aria-hidden="true">↗</span></a>
          <small>Page Wikipédia de l'auteur · <a href="/?auteur=<?= urlencode($author) ?>">tous ses livres</a></small>
        <?php else: ?><span><?= e($author) ?></span><small><a href="/?auteur=<?= urlencode($author) ?>">Tous ses livres</a></small><?php endif; ?>
      </p>
      <?php endif; ?>

      <dl class="facts">
        <div><dt>Genre</dt><dd><?php if ($genres): foreach ($genres as $g): ?><a class="gtag" href="/?genre=<?= urlencode($g) ?>"><?= e($g) ?></a> <?php endforeach; else: ?><span class="na">non précisé</span><?php endif; ?></dd></div>
        <div><dt>Première publication</dt><dd><?= $b['published'] ? ($year !== null ? '<a class="plain" href="/?annee=' . $year . '">' . e($b['published']) . '</a>' : e($b['published'])) : '<span class="na">inconnue</span>' ?></dd></div>
        <div><dt>ISBN</dt><dd><?= $b['isbn'] ? e($b['isbn']) : '<span class="na">non trouvé</span>' ?></dd></div>
        <div><dt>Ajouté</dt><dd><?= e(substr(fmt_date($b['created_at']), 0, 10)) ?><?= $by ? ' par ' . e($by) : '' ?></dd></div>
      </dl>

      <div class="summary" id="summary">
        <?php if ($needEnrich): ?>
          <p class="searching" id="searching">Recherche d'informations sur internet…</p>
        <?php elseif ($summary): ?>
          <p><?= e($summary) ?></p>
          <p class="src">Résumé : <?= e($summarySrc) ?><?php if ($b['work_url']): ?> · <a href="<?= e($b['work_url']) ?>" target="_blank" rel="noopener noreferrer">article Wikipédia du livre ↗</a><?php endif; ?></p>
        <?php else: ?>
          <p class="na">Aucun résumé trouvé pour ce livre.<?= $canEdit ? ' Vous pouvez en écrire un avec « Modifier la fiche ».' : '' ?></p>
          <?php if ($b['work_url']): ?><p class="src"><a href="<?= e($b['work_url']) ?>" target="_blank" rel="noopener noreferrer">Article Wikipédia du livre ↗</a></p><?php endif; ?>
        <?php endif; ?>
      </div>

      <div class="actions">
        <?php if ($pct > 0.001 && $pct < 0.995): ?>
          <a class="btn big" href="/read.php?id=<?= $id ?>">Reprendre la lecture</a>
          <a class="btn ghost" href="/read.php?id=<?= $id ?>&amp;debut=1">Recommencer</a>
        <?php elseif ($pct >= 0.995): ?>
          <a class="btn big" href="/read.php?id=<?= $id ?>&amp;debut=1">Relire depuis le début</a>
        <?php else: ?>
          <a class="btn big" href="/read.php?id=<?= $id ?>">Commencer la lecture</a>
        <?php endif; ?>
        <a class="btn ghost" href="/file.php?id=<?= $id ?>" download>Télécharger</a>
      </div>
      <?php if ($prog && $pct > 0.001): ?>
        <div class="readprog"><div class="bar"><i style="width:<?= round($pct * 100) ?>%"></i></div>
          <span><?= $pct >= 0.995 ? 'Terminé' : round($pct * 100) . ' % lu' ?> · dernière lecture le <?= e(substr(fmt_date($prog['updated_at']), 0, 10)) ?></span></div>
      <?php endif; ?>

      <div class="metatools">
        <span><?php if ($b['meta_status'] === 'error'): ?>La dernière recherche d'informations a échoué.
          <?php elseif ($b['meta_sources']): ?>Infos : <?= e($b['meta_sources']) ?>, le <?= e(substr(fmt_date($b['meta_at']), 0, 10)) ?>.
          <?php elseif (!$needEnrich): ?>Aucune information trouvée sur internet.<?php endif; ?>
          <?php if (has_bnf_cover($b)): ?>Couverture : Bibliothèque nationale de France, récupérée le <?= e(implode('/', array_reverse(explode('-', explode('|', $b['cover_bnf'])[1] ?? '')))) ?>.<?php endif; ?></span>
        <?php if ($canEdit): ?>
          <button type="button" class="linkbtn" id="refresh">Actualiser les infos</button>
          <?php if (has_bnf_cover($b)): ?><button type="button" class="linkbtn" id="coverBtn" data-to="0">Revenir à l'ancienne couverture</button>
          <?php else: ?><button type="button" class="linkbtn" id="coverBtn" data-to="1">Chercher la couverture à la BnF</button><?php endif; ?>
          <button type="button" class="linkbtn" id="editBtn" aria-expanded="false" aria-controls="editForm">Modifier la fiche</button>
        <?php endif; ?>
      </div>

      <?php if ($canEdit): ?>
      <form method="post" class="panel editform" id="editForm" hidden>
        <?= csrf_field() ?>
        <label class="f">Titre<input name="title" value="<?= e($b['title']) ?>" required></label>
        <div class="two">
          <label class="f">Auteur (tel que dans le fichier)<input name="author" value="<?= e($b['author']) ?>"></label>
          <label class="f">Auteur affiché<input name="author_name" value="<?= e($b['author_name']) ?>" placeholder="ex. Fiodor Dostoïevski"></label>
        </div>
        <div class="two">
          <label class="f">Première publication<input name="published" value="<?= e($b['published']) ?>" placeholder="ex. 1866"></label>
          <label class="f">ISBN<input name="isbn" value="<?= e($b['isbn']) ?>" inputmode="numeric" placeholder="978-2-…"></label>
        </div>
        <fieldset class="genres"><legend>Genres</legend>
          <?php foreach (GENRES as $g): ?><label><input type="checkbox" name="genres[]" value="<?= e($g) ?>" <?= in_array($g, $genres, true) ? 'checked' : '' ?>><span><?= e($g) ?></span></label><?php endforeach; ?>
        </fieldset>
        <label class="f">Résumé (environ 5 lignes)<textarea name="summary" rows="6" class="inp"><?= e($b['summary'] ?: $summary) ?></textarea></label>
        <label class="f">Page Wikipédia de l'auteur<input name="author_url" type="url" value="<?= e($b['author_url']) ?>" placeholder="https://fr.wikipedia.org/wiki/…"></label>
        <label class="f">Page Wikipédia du livre<input name="work_url" type="url" value="<?= e($b['work_url']) ?>" placeholder="https://fr.wikipedia.org/wiki/…"></label>
        <button class="btn">Enregistrer</button>
      </form>
      <?php endif; ?>
    </section>
  </div>
</main>
<script>
window.FICHE = <?= json_encode(['id' => $id, 'csrf' => csrf_token(), 'enrich' => $needEnrich, 'epubDesc' => $needEpubDesc], JSON_HEX_TAG) ?>;
</script>
<?php page_foot($needEpubDesc ? ['/assets/vendor/jszip.min.js', '/assets/vendor/marked.min.js', '/assets/vendor/purify.min.js', '/assets/ebook.js', '/assets/book.js'] : ['/assets/book.js']);
