<?php
// Application Android : réservée aux personnes qui ont un compte.
require __DIR__ . '/../src/bootstrap.php';
$u = require_login();
if (!is_file(APK_FILE)) { http_response_code(404); exit('Application indisponible'); }
if (isset($_GET['apk'])) {
    session_write_close();
    header('Content-Type: application/vnd.android.package-archive');
    header('Content-Length: ' . filesize(APK_FILE));
    header('Content-Disposition: attachment; filename="bibliotheque-' . APK_NAME . '.apk"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile(APK_FILE);
    exit;
}
$v = app_version();
page_head('Application Android', ['nav' => 'account']);
?>
<main class="wrap" style="max-width:640px">
  <h1 class="big">Application Android</h1>
  <p style="color:var(--mut)">Version <?= APK_NAME ?> · <?= e(fmt_size(filesize(APK_FILE))) ?> · Android 7 ou plus récent</p>
  <?php if ($v >= APK_VERSION): ?><p>Votre application est à jour.</p><?php endif; ?>
  <p style="margin:22px 0"><a class="btn big" href="/appli.php?apk=1"><?= $v && $v < APK_VERSION ? 'Télécharger la mise à jour' : 'Télécharger l\'application' ?></a></p>
  <h2 class="sec">Installation</h2>
  <div class="panel"><ol class="steps">
    <li>Ouvrez cette page sur votre téléphone et touchez « Télécharger l'application ».</li>
    <li>Ouvrez le fichier téléchargé. Android demande d'autoriser votre navigateur à installer des applications : acceptez, puis revenez en arrière.</li>
    <li>Touchez « Installer ». Android peut signaler que l'application ne vient pas du Play Store : c'est normal.</li>
    <li>Ouvrez « Bibliothèque » et remplissez l'adresse du serveur, <strong><?= e(preg_replace('#^https://#', '', APP_URL)) ?></strong>, puis votre e-mail et votre mot de passe habituels.</li>
  </ol></div>
  <h2 class="sec">Ce qu'elle ajoute</h2>
  <div class="panel"><ol class="steps" style="list-style:disc">
    <li>Pour changer de serveur ou de compte, déconnectez-vous : l'écran de connexion revient.</li>
    <li>Depuis vos fichiers, « Partager » puis « Bibliothèque » ajoute un PDF, un EPUB, une BD (CBZ, CBR) ou un fichier Markdown.</li>
    <li>L'écran reste allumé pendant la lecture, et votre position est la même que sur le site.</li>
  </ol></div>
</main>
<?php page_foot();
