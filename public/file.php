<?php
// Envoie le fichier d'un livre (PDF, EPUB, Markdown, BD) aux utilisateurs connectés uniquement.
require __DIR__ . '/../src/bootstrap.php';
require_login(true);
session_write_close();
$b = q('SELECT file, title, format FROM books WHERE id = ?', [(int)($_GET['id'] ?? 0)])->fetch();
$path = $b ? DATA_DIR . '/uploads/' . $b['file'] : '';
if (!$b || !is_file($path)) { http_response_code(404); exit('Introuvable'); }
$etag = '"' . substr($b['file'], 0, 40) . '"';
header('ETag: ' . $etag);
header('Cache-Control: private, max-age=31536000, immutable');
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
$fmt = FORMATS[$b['format']] ?? FORMATS['pdf'];
header('Content-Type: ' . $fmt['mime']);
header('Content-Length: ' . filesize($path));
header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode(preg_replace('/[\\\\\/:*?"<>|]+/', ' ', $b['title']) . '.' . $fmt['ext']));
header('X-Content-Type-Options: nosniff');
readfile($path);
