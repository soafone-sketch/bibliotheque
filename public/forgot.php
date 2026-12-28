<?php
require __DIR__ . '/../src/bootstrap.php';
$sent = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    // limite : 3 demandes par adresse et par heure
    $recent = (int)q('SELECT COUNT(*) FROM password_resets r JOIN users u ON u.id = r.user_id WHERE u.email = ? AND r.expires_at > ?',
        [$email, gmdate('Y-m-d H:i:s', time() + 0)])->fetchColumn();
    $u = q('SELECT * FROM users WHERE email = ? AND active = 1', [$email])->fetch();
    if ($u && $recent < 3) {
        $token = make_reset_token((int)$u['id'], 1);
        mail_link($u['email'], 'Réinitialisation de votre mot de passe',
            "Bonjour" . ($u['name'] ? ' ' . $u['name'] : '') . ",\n\nVous avez demandé à changer le mot de passe de votre compte « " . APP_NAME . " ».",
            'Choisir un nouveau mot de passe', APP_URL . '/reset.php?token=' . $token,
            "Ce lien est valable une heure. Si vous n'êtes pas à l'origine de cette demande, ignorez ce message : votre mot de passe ne change pas.");
    }
    $sent = true; // même réponse que l'adresse existe ou non
}
page_head('Mot de passe oublié', ['bare' => true]);
?>
<main class="auth"><form class="card" method="post">
  <h1>Mot de passe oublié</h1>
  <?php if ($sent): ?>
    <p class="sub">Si un compte existe pour cette adresse, un e-mail vient de partir avec un lien pour choisir un nouveau mot de passe. Il est valable une heure.</p>
    <a class="btn ghost" href="/login.php">Retour à la connexion</a>
  <?php else: ?>
    <p class="sub">Indiquez l'adresse de votre compte : vous recevrez un lien pour choisir un nouveau mot de passe.</p>
    <?= csrf_field() ?>
    <label class="f">E-mail<input type="email" name="email" required autocomplete="email" autofocus></label>
    <button class="btn">Envoyer le lien</button>
    <div class="links"><a href="/login.php">Retour à la connexion</a></div>
  <?php endif; ?>
</form></main>
<?php page_foot();
