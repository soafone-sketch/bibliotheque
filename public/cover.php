<?php
// Images d'un livre : couverture envoyée (?id=), visuels trouvés sur internet (&v=1..3), portrait de l'auteur (&a=1).
require __DIR__ . '/../src/bootstrap.php';
require_login(true);
session_write_close();
$id = (int)($_GET['id'] ?? 0);
if (isset($_GET['v'])) $pattern = DATA_DIR . "/covers/{$id}-w" . max(1, min(9, (int)$_GET['v'])) . '.*';
elseif (isset($_GET['b'])) $pattern = DATA_DIR . "/covers/{$id}-bnf.*";
elseif (isset($_GET['a'])) $pattern = DATA_DIR . "/covers/{$id}-author.*";
else $pattern = DATA_DIR . "/covers/{$id}.jpg";
$path = (glob($pattern) ?: [null])[0];
if (!$path || !is_file($path)) { http_response_code(404); exit; }
$mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'][pathinfo($path, PATHINFO_EXTENSION)] ?? 'image/jpeg';
header('Content-Type: ' . $mime);
header('Cache-Control: private, max-age=86400');
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
readfile($path);
