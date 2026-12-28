<?php
require __DIR__ . '/../src/bootstrap.php';
if (!users_exist()) redirect('/setup.php');
$u = require_login();

$books = q('SELECT b.*, u.name AS up_name, u.email AS up_email, p.pct, p.updated_at AS read_at
            FROM books b
            LEFT JOIN users u ON u.id = b.uploaded_by
            LEFT JOIN progress p ON p.book_id = b.id AND p.user_id = ?
            ORDER BY b.created_at DESC', [$u['id']])->fetchAll();
$reading = array_filter($books, fn($b) => $b['pct'] !== null && $b['pct'] > 0.001 && $b['pct'] < 0.995);
usort($reading, fn($a, $b) => strcmp((string)$b['read_at'], (string)$a['read_at']));
$reading = array_slice($reading, 0, 6);

function card(array $b, bool $toReader = false): string {
    $pct = $b['pct'] !== null ? (float)$b['pct'] : 0;
    $state = $b['pct'] === null || $pct < 0.001 ? 'Non commencé' : ($pct >= 0.995 ? 'Terminé' : round($pct * 100) . ' %');
    $by = $b['up_name'] ?: ($b['up_email'] ? strtok($b['up_email'], '@') : '');
    $author = book_author($b);
    return '<a class="book" href="/' . ($toReader ? 'read' : 'book') . '.php?id=' . (int)$b['id'] . '" data-q="' . e(mb_strtolower($b['title'] . ' ' . $b['author'] . ' ' . $author . ' ' . implode(' ', book_genres($b)))) . '" data-g="' . e(implode('|', book_genres($b))) . '" data-y="' . (year_of($b['published']) ?? '') . '" data-a="' . e($author) . '" data-t="' . e(mb_strtolower($b['title'])) . '" data-d="' . e($b['created_at']) . '">'
        . '<div class="cover">' . (($cv = cover_url($b)) ? '<img loading="lazy" alt="" src="' . e($cv) . '">' : '<span>' . e($b['title']) . ($author ? '<small>' . e($author) . '</small>' : '') . '</span>')
        . ($b['format'] !== 'pdf' ? '<em class="fmt">' . e(FORMATS[$b['format']]['label'] ?? $b['format']) . '</em>' : '') . '</div>'
        . '<div class="t">' . e($b['title']) . '</div>'
        . ($author ? '<div class="a">' . e($author) . '</div>' : '')
        . '<div class="bar"><i style="width:' . round($pct * 100) . '%"></i></div>'
        . '<div class="m">' . $state . ' · ' . (exact_pages($b['format']) ? '' : '≈ ') . (int)$b['pages'] . ' p.' . ($by ? ' · ajouté par ' . e($by) : '') . '</div></a>';
}

page_head('Livres', ['nav' => 'lib']);
?>
<main class="wrap">
  <?php if (is_file(APK_FILE) && (($av = app_version()) ? $av < APK_VERSION : str_contains($_SERVER['HTTP_USER_AGENT'] ?? '', 'Android'))): ?>
  <p class="applink"><?= $av ? 'Une nouvelle version de l\'application est disponible.' : 'La bibliothèque existe en application Android.' ?> <a href="/appli.php"><?= $av ? 'Mettre à jour' : 'Installer' ?></a></p>
  <?php endif; ?>
  <?php if ($reading): ?>
  <section id="resume">
  <h2 class="sec" style="margin-top:8px">Reprendre la lecture</h2>
  <div class="shelf"><?= implode('', array_map(fn($b) => card($b, true), $reading)) ?></div>
  </section>
  <?php endif; ?>

  <div class="libhead" style="margin-top:<?= $reading ? '44px' : '10px' ?>">
    <h1 class="big" style="margin:0">Tous les livres</h1>
    <input class="inp" type="search" id="search" placeholder="Rechercher un titre, un auteur" aria-label="Rechercher">
    <select class="inp" id="sort" aria-label="Trier" style="width:auto"><option value="d">Plus récents</option><option value="t">Titre A → Z</option><option value="a">Auteur A → Z</option><option value="y">Année de publication</option></select>
    <label class="btn" for="file"><svg class="ico" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>Ajouter des livres</label>
    <input type="file" id="file" accept=".pdf,.epub,.cbz,.cbr,.md,.markdown,.txt,application/pdf,application/epub+zip,text/markdown" multiple hidden>
  </div>
  <div class="filters" id="filters" role="group" aria-label="Filtres">
    <label>Genre<select class="inp" id="fGenre"></select></label>
    <label>Année de publication<select class="inp" id="fYear"></select></label>
    <label>Auteur<select class="inp" id="fAuthor"></select></label>
    <p id="count" aria-live="polite"></p>
    <button type="button" class="linkbtn" id="clear" hidden>Effacer les filtres</button>
  </div>
  <div id="drop">Glissez des livres ici pour les ajouter à la bibliothèque : PDF, EPUB, BD (CBZ, CBR) ou Markdown (.md), jusqu'à <?= MAX_UPLOAD_MB ?> Mo chacun.</div>
  <div id="queue"></div>

  <?php if (!$books): ?>
    <p class="empty">La bibliothèque est vide. Ajoutez votre premier livre !</p>
  <?php endif; ?>
  <div class="shelf" id="all" style="margin-top:26px"><?= implode('', array_map('card', $books)) ?></div>
  <p class="empty" id="nores" hidden>Aucun livre ne correspond.</p>
</main>
<script>window.CSRF = <?= json_encode(csrf_token()) ?>; window.MAX_MB = <?= MAX_UPLOAD_MB ?>;</script>
<?php page_foot(['/assets/vendor/pdf.min.js', '/assets/vendor/jszip.min.js', '/assets/vendor/marked.min.js', '/assets/vendor/purify.min.js', '/assets/ebook.js', '/assets/comic.js', '/assets/library.js']);
