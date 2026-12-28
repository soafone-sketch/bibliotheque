<?php
declare(strict_types=1);

/* Préférences d'affichage de l'utilisateur (thème, police…) : stockées en base, partagées entre appareils. */
function user_prefs(?array $u): array {
    $p = $u && $u['prefs'] ? json_decode($u['prefs'], true) : [];
    return is_array($p) ? $p : [];
}

function page_head(string $title, array $o = []): void {
    $u = current_user();
    $prefs = user_prefs($u);
    $bare = $o['bare'] ?? false;           // pages de connexion : pas de barre de navigation
    $f = flash();
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store');
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($title) ?> · <?= e(APP_NAME) ?></title>
<meta name="robots" content="noindex">
<link rel="icon" href="/assets/icon.svg" type="image/svg+xml">
<link rel="manifest" href="/manifest.webmanifest">
<meta name="theme-color" content="#1f1d1a">
<link rel="stylesheet" href="/assets/fonts/fonts.css">
<link rel="stylesheet" href="/assets/app.css?v=<?= @filemtime(__DIR__ . '/../public/assets/app.css') ?>">
<?php foreach ($o['css'] ?? [] as $c): ?><link rel="stylesheet" href="<?= e($c) ?>?v=<?= @filemtime(__DIR__ . '/../public' . $c) ?>">
<?php endforeach; ?>
<script>
// thème appliqué avant l'affichage pour éviter un flash blanc
window.PREFS = <?= json_encode((object)$prefs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
(function () {
  var p = window.PREFS || {}; try { p = Object.assign(JSON.parse(localStorage.getItem('liseuse.prefs') || '{}'), p); } catch (e) {}
  var s = p.skin || 'auto';
  if (s === 'auto') s = matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  document.documentElement.dataset.skin = s;
})();
</script>
</head>
<body class="<?= e($o['body'] ?? '') ?>">
<?php if (!$bare && $u): ?>
<nav class="top">
  <a class="brand" href="/"><?= e(APP_NAME) ?></a>
  <span class="grow"></span>
  <a href="/" class="<?= ($o['nav'] ?? '') === 'lib' ? 'on' : '' ?>">Livres</a>
  <?php if ($u['role'] === 'admin'): ?><a href="/admin.php" class="<?= ($o['nav'] ?? '') === 'admin' ? 'on' : '' ?>">Administration</a><?php endif; ?>
  <a href="/account.php" class="<?= ($o['nav'] ?? '') === 'account' ? 'on' : '' ?>" title="<?= e($u['email']) ?>">Mon compte</a>
  <form method="post" action="/logout.php"><?= csrf_field() ?><button>Déconnexion</button></form>
</nav>
<?php endif; ?>
<?php if ($f): ?><div class="flash <?= e($f[0]) ?>" role="status"><?= $f[0] === 'html' ? $f[1] : e($f[1]) ?></div><?php endif; ?>
<?php
}

function page_foot(array $scripts = []): void {
    foreach ($scripts as $s) echo '<script src="' . e($s) . '?v=' . @filemtime(__DIR__ . '/../public' . $s) . '"></script>' . "\n";
    echo "</body>\n</html>\n";
}
