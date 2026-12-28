<?php
// Une page de bande dessinée : ?id= livre, &n= numéro de page (à partir de 0). Utilisateurs connectés uniquement.
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/comic.php';
require_login(true);
session_write_close();
$n = (int)($_GET['n'] ?? 0);
$b = q('SELECT file FROM books WHERE id = ? AND format = ?', [(int)($_GET['id'] ?? 0), 'cbz'])->fetch();
$path = $b ? DATA_DIR . '/uploads/' . $b['file'] : '';
if (!$b || !is_file($path)) { http_response_code(404); exit('Introuvable'); }
$etag = '"' . substr($b['file'], 0, 40) . "-$n\"";
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
$page = comic_pages($path)[$n] ?? null;
if (!$page) { http_response_code(404); exit('Introuvable'); }
header('ETag: ' . $etag);
header('Cache-Control: private, max-age=31536000, immutable');
header('Content-Type: ' . $page['mime']);
header('X-Content-Type-Options: nosniff');
foreach (comic_read($path, $page) as $data) echo $data;
