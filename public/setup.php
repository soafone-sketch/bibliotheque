<?php
// Création du premier compte administrateur (uniquement tant qu'aucun compte n'existe).
require __DIR__ . '/../src/bootstrap.php';
if (users_exist()) redirect('/login.php');

$err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $name = trim((string)($_POST['name'] ?? ''));
    $pw = (string)($_POST['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'Adresse e-mail invalide.';
    elseif ($e = valid_password($pw)) $err = $e;
    elseif ($pw !== ($_POST['password2'] ?? '')) $err = 'Les deux mots de passe ne correspondent pas.';
    else {
        q('INSERT INTO users (email, name, password_hash, pw_version, role) VALUES (?, ?, ?, ?, "admin")',
            [$email, $name, password_hash($pw, PASSWORD_DEFAULT), bin2hex(random_bytes(4))]);
        login_user(q('SELECT * FROM users WHERE email = ?', [$email])->fetch());
        flash('Compte administrateur créé. Bienvenue !');
        redirect('/');
    }
}
page_head('Installation', ['bare' => true]);
?>
<main class="auth"><form class="card" method="post">
  <h1>Bienvenue</h1>
  <p class="sub">Créez le compte administrateur de la bibliothèque.</p>
  <?php if ($err): ?><div class="flash err"><?= e($err) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <label class="f">Nom<input name="name" autocomplete="name" value="<?= e($_POST['name'] ?? '') ?>"></label>
  <label class="f">E-mail<input type="email" name="email" required autocomplete="email" value="<?= e($_POST['email'] ?? '') ?>"></label>
  <label class="f">Mot de passe<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
  <p class="hint">10 caractères minimum.</p>
  <label class="f">Confirmez le mot de passe<input type="password" name="password2" required minlength="10" autocomplete="new-password"></label>
  <button class="btn">Créer le compte</button>
</form></main>
<?php page_foot();
