<?php
// Points d'accès JSON utilisés par la bibliothèque et la liseuse.
require __DIR__ . '/../src/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$u = require_login(true);
$action = (string)($_GET['action'] ?? '');

function out(array $data, int $code = 200): never { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function book_or_404(int $id): array { $b = q('SELECT * FROM books WHERE id = ?', [$id])->fetch(); if (!$b) out(['error' => 'Livre introuvable'], 404); return $b; }
function body_json(int $max): array {
    $raw = file_get_contents('php://input', false, null, 0, $max + 1);
    if ($raw === false || strlen($raw) > $max) out(['error' => 'Données trop volumineuses'], 413);
    $j = json_decode($raw, true);
    if (!is_array($j)) out(['error' => 'JSON invalide'], 400);
    return $j;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // un envoi plus gros que post_max_size arrive vide : on le signale clairement
    if ($action === 'upload' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) out(['error' => 'Fichier trop gros (max ' . MAX_UPLOAD_MB . ' Mo)'], 413);
    check_csrf();
}

switch ($action) {

case 'upload': {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'POST attendu'], 405);
    $f = $_FILES['file'] ?? null;
    if (!$f || is_array($f['error']) || $f['error'] !== UPLOAD_ERR_OK) {
        $code = $f['error'] ?? -1;
        out(['error' => in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'Fichier trop gros (max ' . MAX_UPLOAD_MB . ' Mo)' : "Envoi incomplet (code $code)"], 400);
    }
    if ($f['size'] > MAX_UPLOAD_MB * 1048576) out(['error' => 'Fichier trop gros (max ' . MAX_UPLOAD_MB . ' Mo)'], 413);
    $format = detect_format($f['tmp_name'], (string)$f['name']);
    if (!$format && file_get_contents($f['tmp_name'], false, null, 0, 4) === 'Rar!') out(['error' => 'Les CBR se convertissent dans le navigateur : rechargez la page, puis ajoutez de nouveau la BD'], 415);
    if (!$format) out(['error' => 'Format non reconnu : seuls les PDF, EPUB, Markdown (.md), CBZ et CBR sont acceptés'], 415);
    $comicPages = 0;
    if ($format === 'cbz') {
        require __DIR__ . '/../src/comic.php';
        $comicPages = count(comic_pages($f['tmp_name']));
        if (!$comicPages) out(['error' => 'Aucune image lisible dans cette BD'], 415);
    }
    if ($format === 'md') {
        if ($f['size'] > 20 * 1048576) out(['error' => 'Fichier Markdown trop gros (max 20 Mo)'], 413);
        $txt = file_get_contents($f['tmp_name']);
        if (!mb_check_encoding($txt, 'UTF-8')) {   // fichiers Windows (ANSI) : conversion en UTF-8
            file_put_contents($f['tmp_name'], mb_convert_encoding($txt, 'UTF-8', 'Windows-1252'));
            $f['size'] = filesize($f['tmp_name']);
        }
    }

    $hash = sha1_file($f['tmp_name']);
    $file = $hash . '.' . FORMATS[$format]['ext'];
    $dup = q('SELECT id, title FROM books WHERE file = ?', [$file])->fetch();
    if ($dup) out(['ok' => true, 'id' => (int)$dup['id'], 'duplicate' => true, 'title' => $dup['title']]);

    $title = trim(mb_substr((string)($_POST['title'] ?? ''), 0, 255));
    if ($title === '') $title = preg_replace('/\.[a-z0-9]+$/i', '', basename((string)$f['name']));
    $author = trim(mb_substr((string)($_POST['author'] ?? ''), 0, 255));
    $pages = $comicPages ?: max(0, min(100000, (int)($_POST['pages'] ?? 0)));
    $desc = trim(mb_substr(strip_tags((string)($_POST['desc'] ?? '')), 0, 5000));

    if (!(is_uploaded_file($f['tmp_name']) ? move_uploaded_file($f['tmp_name'], DATA_DIR . '/uploads/' . $file) : rename($f['tmp_name'], DATA_DIR . '/uploads/' . $file))) out(['error' => "Impossible d'enregistrer le fichier sur le disque"], 500);
    @chmod(DATA_DIR . '/uploads/' . $file, 0664);
    q('INSERT INTO books (title, author, format, pages, file, size, uploaded_by, created_at, epub_desc) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$title, $author, $format, $pages, $file, (int)$f['size'], $u['id'], now_utc(), $desc !== '' ? $desc : null]);
    $id = (int)db()->lastInsertId();

    // couverture : image JPEG produite par le navigateur (première page du PDF)
    $cover = (string)($_POST['cover'] ?? '');
    if (preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $cover, $m)) {
        $bin = base64_decode($m[1], true);
        if ($bin !== false && strlen($bin) < 800000 && str_starts_with($bin, "\xFF\xD8")) {
            file_put_contents(DATA_DIR . "/covers/$id.jpg", $bin);
            q('UPDATE books SET has_cover = 1 WHERE id = ?', [$id]);
        }
    }
    if ($format === 'cbz') {
        q('UPDATE books SET genres = ? WHERE id = ?', ['Bande dessinée', $id]);
        comic_plan($id, DATA_DIR . '/uploads/' . $file);   // prépare l'ouverture dans la liseuse
    }
    out(['ok' => true, 'id' => $id, 'title' => $title, 'format' => $format]);
}

case 'progress': {
    $b = book_or_404((int)($_GET['id'] ?? 0));
    $j = body_json(4000);
    $pos = $j['pos'] ?? null;
    $pct = max(0.0, min(1.0, (float)($j['pct'] ?? 0)));
    q('INSERT INTO progress (user_id, book_id, pos, pct, updated_at) VALUES (?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE pos = VALUES(pos), pct = VALUES(pct), updated_at = VALUES(updated_at)',
        [$u['id'], $b['id'], json_encode($pos), $pct, now_utc()]);
    out(['ok' => true]);
}

case 'prefs': {
    $j = body_json(4000);
    $allowed = ['skin', 'font', 'fs', 'lh', 'mw', 'just', 'indent', 'zoom', 'tint', 'taps', 'bd'];
    $p = array_intersect_key($j, array_flip($allowed));
    q('UPDATE users SET prefs = ? WHERE id = ?', [json_encode($p), $u['id']]);
    out(['ok' => true]);
}

case 'reflow': {
    // texte remis en forme, calculé une fois par le premier lecteur puis partagé
    $b = book_or_404((int)($_GET['id'] ?? 0));
    $path = DATA_DIR . "/reflow/{$b['id']}.json";
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $raw = file_get_contents('php://input', false, null, 0, 40 * 1048576 + 1);
        if ($raw === false || strlen($raw) > 40 * 1048576) out(['error' => 'Trop volumineux'], 413);
        $j = json_decode($raw, true);
        if (!is_array($j) || !isset($j['v'], $j['blocks']) || !is_array($j['blocks'])) out(['error' => 'Format invalide'], 400);
        file_put_contents($path . '.tmp', json_encode(['v' => (int)$j['v'], 'blocks' => $j['blocks']], JSON_UNESCAPED_UNICODE));
        rename($path . '.tmp', $path);
        out(['ok' => true]);
    }
    if (!is_file($path)) out(['v' => 0]);
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

case 'enrich': {
    // recherche des infos du livre sur internet (Wikipédia, Wikidata, Open Library)
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'POST attendu'], 405);
    $b = book_or_404((int)($_GET['id'] ?? 0));
    $force = !empty($_GET['force']);
    if (!$force && $b['meta_at'] && strtotime($b['meta_at'] . ' UTC') > time() - 60) out(['ok' => true, 'skipped' => true]);
    session_write_close();
    try { out(enrich_book((int)$b['id'], !empty($_GET['reset']) && can_edit_book($u, $b))); }
    catch (Throwable $e) {
        q('UPDATE books SET meta_status = ?, meta_at = ? WHERE id = ?', ['error', now_utc(), $b['id']]);
        out(['error' => 'Recherche impossible : ' . $e->getMessage()], 502);
    }
}

case 'bnf_cover': {
    // couverture de la BnF : { on: true } la cherche, { on: false } revient à l'ancienne (et n'y touche plus)
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'POST attendu'], 405);
    $b = book_or_404((int)($_GET['id'] ?? 0));
    if (!can_edit_book($u, $b)) out(['error' => 'Non autorisé'], 403);
    $j = body_json(2000);
    session_write_close();
    if (empty($j['on'])) {
        q('UPDATE books SET cover_bnf = ? WHERE id = ?', ['-', $b['id']]);
        out(['ok' => true]);
    }
    @set_time_limit(90);
    out(['ok' => true, 'found' => bnf_cover($b)]);
}

case 'meta': {
    // correction de champs de la fiche (partielle)
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'POST attendu'], 405);
    $b = book_or_404((int)($_GET['id'] ?? 0));
    if (!can_edit_book($u, $b)) out(['error' => 'Non autorisé'], 403);
    $j = body_json(20000);
    $new = [];
    foreach (['published' => 40, 'author_name' => 255] as $k => $n) if (isset($j[$k])) $new[$k] = trim(mb_substr((string)$j[$k], 0, $n));
    if (isset($j['author_url'])) $new['author_url'] = preg_match('#^https?://\S+$#i', (string)$j['author_url']) ? mb_substr((string)$j['author_url'], 0, 500) : '';
    if (isset($j['genres']) && is_array($j['genres'])) $new['genres'] = implode(',', clean_genres($j['genres']));
    save_manual($b, $new);
    out(['ok' => true]);
}

case 'epub_desc': {
    // présentation contenue dans l'EPUB (dc:description), utilisée si aucun résumé n'a été trouvé
    $b = book_or_404((int)($_GET['id'] ?? 0));
    $j = body_json(20000);
    $d = trim(mb_substr(strip_tags((string)($j['desc'] ?? '')), 0, 5000));
    q('UPDATE books SET epub_desc = ? WHERE id = ?', [$d === '' ? '-' : $d, $b['id']]);
    out(['ok' => true]);
}

case 'rename': {
    $b = book_or_404((int)($_GET['id'] ?? 0));
    if ($u['role'] !== 'admin' && (int)$b['uploaded_by'] !== (int)$u['id']) out(['error' => 'Non autorisé'], 403);
    $j = body_json(2000);
    $title = trim(mb_substr((string)($j['title'] ?? ''), 0, 255));
    if ($title === '') out(['error' => 'Titre vide'], 400);
    q('UPDATE books SET title = ?, author = ? WHERE id = ?', [$title, trim(mb_substr((string)($j['author'] ?? ''), 0, 255)), $b['id']]);
    out(['ok' => true]);
}

default:
    out(['error' => 'Action inconnue'], 404);
}
