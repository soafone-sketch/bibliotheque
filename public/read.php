<?php
require __DIR__ . '/../src/bootstrap.php';
$u = require_login();
$b = q('SELECT id, title, author, pages, format, file FROM books WHERE id = ?', [(int)($_GET['id'] ?? 0)])->fetch();
if (!$b) { flash("Ce livre n'existe plus.", 'err'); redirect('/'); }
$p = q('SELECT pos FROM progress WHERE user_id = ? AND book_id = ?', [$u['id'], $b['id']])->fetchColumn();
$comic = $b['format'] === 'cbz';
$fromStart = !empty($_GET['debut']);   // « Recommencer » depuis la fiche
$book = ['id' => (int)$b['id'], 'title' => $b['title'], 'pages' => (int)$b['pages'], 'format' => $b['format'], 'pos' => ($p && !$fromStart) ? json_decode($p, true) : null, 'csrf' => csrf_token()];
if ($comic) {
    require __DIR__ . '/../src/comic.php';
    $book['plan'] = comic_plan((int)$b['id'], DATA_DIR . '/uploads/' . $b['file']);   // taille de chaque page
}
page_head($b['title'], ['bare' => true, 'css' => ['/assets/reader.css']]);
?>
<div id="reader">
  <div class="chrome" id="top">
    <div class="row">
      <button class="ib" id="back" aria-label="Retour à la fiche du livre"><svg class="ico" viewBox="0 0 24 24"><path d="M15 5l-7 7 7 7"/></svg></button>
      <button class="ib" id="tocBtn" aria-label="Sommaire" aria-expanded="false"><svg class="ico" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h10"/></svg></button>
      <div id="bookTitle"><?= e($b['title']) ?></div><span class="sp"></span>
      <div class="seg" role="group" aria-label="Mode de lecture">
        <button id="mText" aria-pressed="true">Texte</button>
        <button id="mPage" aria-pressed="false">Page</button>
      </div>
      <a class="ib" id="dl" href="/file.php?id=<?= (int)$b['id'] ?>" download aria-label="Télécharger le fichier" title="Télécharger le fichier"><svg class="ico" viewBox="0 0 24 24"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg></a>
      <button class="ib" id="setBtn" aria-label="Réglages d'affichage" aria-expanded="false"><svg viewBox="0 0 24 24" class="ico"><path d="M4 19l5-14 5 14M6 14h6M15 19l3-8 3 8M16 16.5h4"/></svg></button>
    </div>
  </div>
  <article id="text" lang="fr"></article>
  <div id="prep"><div><span id="prepTxt">Chargement du livre…</span><div class="bar"><i id="prepBar" style="width:0"></i></div></div></div>
  <div id="pages" hidden></div>
  <div class="chrome" id="bot">
    <div class="row"><input type="range" id="prog" min="0" max="1000" value="0" aria-label="Position dans le livre"></div>
    <div id="where"><span id="wPage"></span><span id="wLeft"></span></div>
  </div>
</div>
<?php
// panneaux réglages + sommaire (identiques à la maquette)
readfile(__DIR__ . '/../src/reader_panels.html');
?>
<script>window.BOOK = <?= json_encode($book, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;</script>
<?php page_foot($comic ? ['/assets/reader.js'] : ($b['format'] === 'pdf'
    ? ['/assets/vendor/pdf.min.js', '/assets/reflow.js', '/assets/reader.js']
    : ['/assets/vendor/jszip.min.js', '/assets/vendor/marked.min.js', '/assets/vendor/purify.min.js', '/assets/ebook.js', '/assets/reader.js']));
