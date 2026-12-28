<?php
// Choix d'un nouveau mot de passe (lien « mot de passe oublié » ou invitation envoyée par l'administrateur).
require __DIR__ . '/../src/bootstrap.php';
$token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
$r = find_reset($token);
$err = null;
if ($r && $_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $pw = (string)($_POST['password'] ?? '');
    if ($e = valid_password($pw)) $err = $e;
    elseif ($pw !== ($_POST['password2'] ?? '')) $err = 'Les deux mots de passe ne correspondent pas.';
    else {
        q('UPDATE users SET password_hash = ?, pw_version = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), bin2hex(random_bytes(4)), $r['user_id']]);
        q('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [now_utc(), $r['user_id']]);
        q('DELETE FROM login_attempts WHERE email = ?', [$r['email']]);
        login_user(q('SELECT * FROM users WHERE id = ?', [$r['user_id']])->fetch());
        flash('Mot de passe enregistré. Vous êtes connecté.');
        redirect('/');
    }
}
page_head('Nouveau mot de passe', ['bare' => true]);
?>
<main class="auth"><form class="card" method="post">
  <?php if (!$r): ?>
    <h1>Lien expiré</h1>
    <p class="sub">Ce lien n'est plus valable (déjà utilisé ou trop ancien). Vous pouvez en demander un nouveau.</p>
    <a class="btn" href="/forgot.php">Demander un nouveau lien</a>
  <?php else: ?>
    <h1>Nouveau mot de passe</h1>
    <p class="sub">Pour le compte <strong><?= e($r['email']) ?></strong>.</p>
    <?php if ($err): ?><div class="flash err"><?= e($err) ?></div><?php endif; ?>
    <?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <input type="email" name="username" value="<?= e($r['email']) ?>" autocomplete="username" hidden>
    <label class="f">Mot de passe<input type="password" name="password" required minlength="10" autocomplete="new-password" autofocus></label>
    <p class="hint">10 caractères minimum.</p>
    <label class="f">Confirmez<input type="password" name="password2" required minlength="10" autocomplete="new-password"></label>
    <button class="btn">Enregistrer</button>
  <?php endif; ?>
</form></main>
<?php page_foot();
