<?php
require __DIR__ . '/../src/bootstrap.php';
$u = require_login();
$err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = $_POST['action'] ?? '';
    if ($act === 'name') {
        q('UPDATE users SET name = ? WHERE id = ?', [mb_substr(trim((string)$_POST['name']), 0, 120), $u['id']]);
        flash('Nom enregistré.'); redirect('/account.php');
    }
    if ($act === 'password') {
        $pw = (string)($_POST['password'] ?? '');
        if (!password_verify((string)($_POST['current'] ?? ''), (string)$u['password_hash'])) $err = 'Mot de passe actuel incorrect.';
        elseif ($e = valid_password($pw)) $err = $e;
        elseif ($pw !== ($_POST['password2'] ?? '')) $err = 'Les deux mots de passe ne correspondent pas.';
        else {
            $v = bin2hex(random_bytes(4));
            q('UPDATE users SET password_hash = ?, pw_version = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $v, $u['id']]);
            $_SESSION['pwv'] = $v;  // cette session reste ouverte, les autres sont déconnectées
            flash('Mot de passe modifié. Vos autres appareils devront se reconnecter.'); redirect('/account.php');
        }
    }
}
page_head('Mon compte', ['nav' => 'account']);
?>
<main class="wrap" style="max-width:640px">
  <h1 class="big">Mon compte</h1>
  <p style="color:var(--mut)"><?= e($u['email']) ?> · <?= $u['role'] === 'admin' ? 'administrateur' : 'lecteur' ?></p>
  <form class="panel" method="post" style="margin-top:20px">
    <?= csrf_field() ?><input type="hidden" name="action" value="name">
    <label class="f">Nom affiché<input name="name" value="<?= e($u['name']) ?>" autocomplete="name"></label>
    <button class="btn ghost">Enregistrer</button>
  </form>
  <?php if (is_file(APK_FILE)): ?>
  <h2 class="sec">Application Android</h2>
  <div class="panel"><p style="margin:0 0 14px"><?php $v = app_version(); if (!$v): ?>Retrouvez la bibliothèque sur votre téléphone ou votre tablette.
    <?php elseif ($v < APK_VERSION): ?>Une nouvelle version de l'application est disponible.<?php else: ?>Votre application est à jour (version <?= APK_NAME ?>).<?php endif; ?></p>
    <a class="btn ghost" href="/appli.php"><?= !$v ? 'Installer l\'application' : ($v < APK_VERSION ? 'Mettre à jour' : 'Voir la page de l\'application') ?></a></div>
  <?php endif; ?>
  <h2 class="sec">Changer de mot de passe</h2>
  <form class="panel" method="post">
    <?php if ($err): ?><div class="flash err" style="width:auto;margin:0 0 16px"><?= e($err) ?></div><?php endif; ?>
    <?= csrf_field() ?><input type="hidden" name="action" value="password">
    <input type="email" name="username" value="<?= e($u['email']) ?>" autocomplete="username" hidden>
    <label class="f">Mot de passe actuel<input type="password" name="current" required autocomplete="current-password"></label>
    <label class="f">Nouveau mot de passe<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
    <label class="f">Confirmez<input type="password" name="password2" required minlength="10" autocomplete="new-password"></label>
    <button class="btn">Changer le mot de passe</button>
  </form>
</main>
<?php page_foot();
