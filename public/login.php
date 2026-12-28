<?php
require __DIR__ . '/../src/bootstrap.php';
if (!users_exist()) redirect('/setup.php');
if (current_user()) redirect('/');

$next = (string)($_GET['next'] ?? $_POST['next'] ?? '/');
if (!preg_match('#^/(?!/)#', $next)) $next = '/';   // pas de redirection vers un autre site
$err = null;
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $pw = (string)($_POST['password'] ?? '');
    $since = gmdate('Y-m-d H:i:s', time() - 15 * 60);
    $byMail = (int)q('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND at > ?', [$email, $since])->fetchColumn();
    $byIp = (int)q('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND at > ?', [client_ip(), $since])->fetchColumn();
    if ($byMail >= 6 || $byIp >= 30) {
        $err = 'Trop de tentatives. Patientez 15 minutes ou utilisez « Mot de passe oublié ».';
    } else {
        $u = q('SELECT * FROM users WHERE email = ? AND active = 1', [$email])->fetch();
        $hash = $u['password_hash'] ?? null;
        $ok = password_verify($pw, $hash ?: '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
        if ($u && $hash && $ok) {
            q('DELETE FROM login_attempts WHERE email = ?', [$email]);
            if (password_needs_rehash($hash, PASSWORD_DEFAULT)) q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
            login_user($u);
            redirect($next);
        }
        q('INSERT INTO login_attempts (email, ip, at) VALUES (?, ?, ?)', [$email, client_ip(), now_utc()]);
        q('DELETE FROM login_attempts WHERE at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
        $err = 'E-mail ou mot de passe incorrect.';
    }
}
page_head('Connexion', ['bare' => true]);
?>
<main class="auth"><form class="card" method="post">
  <h1><?= e(APP_NAME) ?></h1>
  <p class="sub">Connectez-vous pour retrouver vos livres.</p>
  <?php if ($err): ?><div class="flash err"><?= e($err) ?></div><?php endif; ?>
  <?php if ($f = flash()): ?><div class="flash <?= e($f[0]) ?>"><?= e($f[1]) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <input type="hidden" name="next" value="<?= e($next) ?>">
  <label class="f">E-mail<input type="email" name="email" required autocomplete="username" autofocus value="<?= e($email) ?>"></label>
  <label class="f">Mot de passe<input type="password" name="password" required autocomplete="current-password"></label>
  <button class="btn">Se connecter</button>
  <div class="links"><a href="/forgot.php">Mot de passe oublié ?</a></div>
</form></main>
<?php page_foot();
