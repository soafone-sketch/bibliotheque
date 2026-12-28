<?php
require __DIR__ . '/../src/bootstrap.php';
$me = require_admin();

function invite_link(int $uid, int $hours): string { return APP_URL . '/reset.php?token=' . make_reset_token($uid, $hours); }
function link_flash(string $msg, string $url): void {
    flash(e($msg) . '<br><small>Lien à transmettre vous-même : <a href="' . e($url) . '">' . e($url) . '</a></small>', 'html');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = (string)($_POST['action'] ?? '');

    if ($act === 'create_user') {
        $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
        $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'user';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('Adresse e-mail invalide.', 'err'); redirect('/admin.php'); }
        if (q('SELECT id FROM users WHERE email = ?', [$email])->fetch()) { flash('Un compte existe déjà pour ' . $email . '.', 'err'); redirect('/admin.php'); }
        q('INSERT INTO users (email, name, role, pw_version) VALUES (?, ?, ?, ?)', [$email, $name, $role, bin2hex(random_bytes(4))]);
        $uid = (int)db()->lastInsertId();
        $url = invite_link($uid, 24 * 7);
        $sent = mail_link($email, 'Votre accès à ' . APP_NAME,
            "Bonjour" . ($name ? " $name" : '') . ",\n\n" . ($me['name'] ?: $me['email']) . " vous a créé un compte sur « " . APP_NAME . " », la bibliothèque de livres partagée.\nVotre identifiant est votre adresse e-mail : $email",
            'Choisir mon mot de passe', $url, 'Ce lien est valable 7 jours.');
        if ($sent) flash("Compte créé pour $email. Une invitation lui a été envoyée par e-mail.");
        else link_flash("Compte créé pour $email, mais l'e-mail n'a pas pu partir (envoi d'e-mails non configuré ou en erreur).", $url);
        redirect('/admin.php');
    }

    if ($act === 'test_mail') {
        $ok = send_mail($me['email'], 'Test d’envoi — ' . APP_NAME,
            "Bonjour,\n\nSi vous lisez ce message, l'envoi d'e-mails de « " . APP_NAME . " » fonctionne : les invitations et les liens « mot de passe oublié » partiront normalement.\n\n— " . APP_NAME);
        if ($ok) flash('E-mail de test envoyé à ' . $me['email'] . '. Vérifiez votre boîte (et les indésirables).');
        else {
            $err = mail_last_error();
            $hint = '';
            if (preg_match('/\b535\b|5\.7\.8|identifiants refusés/i', $err)) $hint = ' Le serveur refuse l’identifiant ou le mot de passe. Pour Gmail : SMTP_USER doit être votre adresse complète et SMTP_PASS un mot de passe d’application (16 lettres), pas votre mot de passe habituel.';
            elseif (preg_match('/5\.7\.9|534/i', $err)) $hint = ' Google exige un mot de passe d’application (validation en deux étapes activée).';
            elseif (preg_match('/connexion .* impossible/i', $err)) $hint = ' Le serveur n’arrive pas à joindre le serveur d’envoi : vérifiez SMTP_HOST et SMTP_PORT (587 avec SMTP_SECURE=tls, ou 465 avec ssl).';
            flash('Échec de l’envoi : ' . $err . '.' . $hint, 'err');
        }
        redirect('/admin.php');
    }

    if ($act === 'reset_link') {
        $u = q('SELECT * FROM users WHERE id = ?', [(int)$_POST['id']])->fetch();
        if ($u) {
            $url = invite_link((int)$u['id'], 24 * 7);
            $sent = mail_link($u['email'], 'Choisissez votre mot de passe',
                "Bonjour" . ($u['name'] ? ' ' . $u['name'] : '') . ",\n\nVoici un lien pour (re)définir le mot de passe de votre compte « " . APP_NAME . " ».",
                'Choisir mon mot de passe', $url, 'Ce lien est valable 7 jours.');
            if ($sent) flash('Lien envoyé à ' . $u['email'] . '.');
            else link_flash("L'e-mail n'a pas pu partir.", $url);
        }
        redirect('/admin.php');
    }

    if ($act === 'role') {
        $id = (int)$_POST['id'];
        if ($id === (int)$me['id']) { flash('Vous ne pouvez pas changer votre propre rôle.', 'err'); redirect('/admin.php'); }
        q('UPDATE users SET role = ? WHERE id = ?', [($_POST['role'] ?? '') === 'admin' ? 'admin' : 'user', $id]);
        flash('Rôle modifié.'); redirect('/admin.php');
    }

    if ($act === 'delete_user') {
        $id = (int)$_POST['id'];
        if ($id === (int)$me['id']) { flash('Vous ne pouvez pas supprimer votre propre compte.', 'err'); redirect('/admin.php'); }
        $u = q('SELECT email FROM users WHERE id = ?', [$id])->fetch();
        q('DELETE FROM users WHERE id = ?', [$id]);   // ses livres restent, sa progression est effacée
        flash('Compte ' . ($u['email'] ?? '') . ' supprimé. Les livres qu\'il avait ajoutés restent dans la bibliothèque.');
        redirect('/admin.php');
    }

    if ($act === 'delete_book') {
        $b = q('SELECT * FROM books WHERE id = ?', [(int)$_POST['id']])->fetch();
        if ($b) {
            q('DELETE FROM books WHERE id = ?', [$b['id']]);
            @unlink(DATA_DIR . '/uploads/' . basename($b['file']));
            foreach (array_merge([DATA_DIR . "/covers/{$b['id']}.jpg"], glob(DATA_DIR . "/covers/{$b['id']}-*.*") ?: []) as $f) @unlink($f);
            @unlink(DATA_DIR . "/reflow/{$b['id']}.json");
            @unlink(DATA_DIR . "/reflow/{$b['id']}-bd.json");
            flash('« ' . $b['title'] . ' » a été supprimé.');
        }
        redirect('/admin.php#livres');
    }

    if ($act === 'edit_book') {
        $title = trim(mb_substr((string)($_POST['title'] ?? ''), 0, 255));
        if ($title !== '') q('UPDATE books SET title = ?, author = ? WHERE id = ?', [$title, trim(mb_substr((string)($_POST['author'] ?? ''), 0, 255)), (int)$_POST['id']]);
        flash('Livre modifié.'); redirect('/admin.php#livres');
    }
}

$users = q('SELECT u.*, (SELECT COUNT(*) FROM books b WHERE b.uploaded_by = u.id) AS nbooks,
                   (SELECT COUNT(*) FROM password_resets r WHERE r.user_id = u.id AND r.used_at IS NULL AND r.expires_at > ?) AS pending
            FROM users u ORDER BY u.created_at', [now_utc()])->fetchAll();
$books = q('SELECT b.*, u.email AS up_email, u.name AS up_name,
                   (SELECT COUNT(*) FROM progress p WHERE p.book_id = b.id AND p.pct > 0.001) AS readers
            FROM books b LEFT JOIN users u ON u.id = b.uploaded_by ORDER BY b.created_at DESC')->fetchAll();
$total = array_sum(array_map(fn($b) => (int)$b['size'], $books));
$mailOk = env('SMTP_HOST') !== '';

page_head('Administration', ['nav' => 'admin']);
?>
<main class="wrap">
  <h1 class="big">Administration</h1>
  <div class="panel" style="display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin-bottom:24px">
    <div style="flex:1 1 320px">
      <strong>Envoi d'e-mails</strong><br>
      <?php if ($mailOk): ?>
        <span style="color:var(--mut);font-size:14px">Configuré : <?= e(env('SMTP_HOST')) ?>:<?= e(env('SMTP_PORT', '587')) ?>, expéditeur <?= e(env('MAIL_FROM', env('SMTP_USER'))) ?>.</span>
      <?php else: ?>
        <span style="color:var(--mut);font-size:14px">Pas encore configuré (SMTP_HOST vide). Les liens d'invitation et de réinitialisation s'afficheront ici pour que vous les transmettiez vous-même.</span>
      <?php endif; ?>
    </div>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="test_mail">
      <button class="btn ghost" <?= $mailOk ? '' : 'disabled' ?>>Envoyer un e-mail de test à <?= e($me['email']) ?></button></form>
  </div>

  <div class="grid2">
    <form class="panel" method="post">
      <h2 class="sec" style="margin-top:0">Créer un compte</h2>
      <?= csrf_field() ?><input type="hidden" name="action" value="create_user">
      <label class="f">E-mail<input type="email" name="email" required autocomplete="off"></label>
      <label class="f">Nom<input name="name" autocomplete="off"></label>
      <label class="f">Rôle<select name="role"><option value="user">Lecteur</option><option value="admin">Administrateur</option></select></label>
      <p class="hint" style="margin-top:0">La personne reçoit un lien par e-mail pour choisir son mot de passe (valable 7 jours).</p>
      <button class="btn">Créer et inviter</button>
    </form>

    <section>
      <h2 class="sec" style="margin-top:0">Comptes (<?= count($users) ?>)</h2>
      <div class="scroll"><table class="stack">
        <thead><tr><th>Utilisateur</th><th>Rôle</th><th>Livres</th><th>Dernière connexion</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): $self = (int)$u['id'] === (int)$me['id']; ?>
          <tr>
            <td><strong><?= e($u['name'] ?: '—') ?></strong><br><small style="color:var(--mut)"><?= e($u['email']) ?></small>
              <?php if (!$u['password_hash']): ?><br><span class="tag">invitation en attente</span><?php endif; ?></td>
            <td><?php if ($self): ?><span class="tag admin">admin (vous)</span><?php else: ?>
              <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="role"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                <select name="role" class="inp" style="height:36px;margin:0;width:auto" onchange="this.form.submit()" aria-label="Rôle de <?= e($u['email']) ?>">
                  <option value="user" <?= $u['role'] === 'user' ? 'selected' : '' ?>>Lecteur</option>
                  <option value="admin" <?= $u['role'] === 'admin' ? 'selected' : '' ?>>Admin</option>
                </select></form><?php endif; ?></td>
            <td class="n"><?= (int)$u['nbooks'] ?></td>
            <td class="n"><?= fmt_date($u['last_login']) ?></td>
            <td style="white-space:nowrap">
              <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="reset_link"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                <button class="btn ghost sm" title="Envoyer un lien pour choisir un mot de passe"><?= $u['password_hash'] ? 'Lien mot de passe' : 'Renvoyer l\'invitation' ?></button></form>
              <?php if (!$self): ?>
              <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="delete_user"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                <button class="btn ghost sm" data-confirm="Confirmer la suppression">Supprimer</button></form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>
  </div>

  <h2 class="sec" id="livres">Livres (<?= count($books) ?> · <?= fmt_size($total) ?>)</h2>
  <?php $todo = array_values(array_map(fn($b) => (int)$b['id'], array_filter($books, fn($b) => $b['meta_status'] === null || $b['meta_status'] === 'error'))); ?>
  <div class="panel" style="display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin-bottom:18px">
    <div style="flex:1 1 320px"><strong>Fiches des livres</strong><br>
      <span style="color:var(--mut);font-size:14px" id="enrichMsg"><?= $todo ? count($todo) . ' livre(s) sans fiche : visuels, résumé, date, ISBN et page de l’auteur sont cherchés sur Wikipédia, Wikidata, Open Library et la BnF.' : 'Toutes les fiches ont été complétées.' ?></span>
      <div class="bar" id="enrichBar" hidden style="margin-top:8px"><i style="width:0"></i></div></div>
    <button class="btn ghost" id="enrichAll" data-ids="<?= e(json_encode($todo)) ?>" <?= $todo ? '' : 'disabled' ?>>Compléter les fiches</button>
    <button class="btn ghost sm" id="enrichRedo" data-ids="<?= e(json_encode(array_map(fn($b) => (int)$b['id'], $books))) ?>" title="Relance la recherche pour tous les livres (remplace les infos actuelles)">Tout actualiser</button>
  </div>
  <?php if (!$books): ?><p class="empty">Aucun livre pour l'instant.</p><?php else: ?>
  <div class="scroll"><table class="stack">
    <thead><tr><th>Titre</th><th>Ajouté par</th><th>Pages</th><th>Fichier</th><th>Lecteurs</th><th>Ajouté le</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($books as $b): ?>
      <tr>
        <td><a href="/book.php?id=<?= (int)$b['id'] ?>" class="tag" style="float:right;margin-left:6px;text-decoration:none">fiche</a><form method="post" class="inline edit" style="display:flex;gap:6px;flex-wrap:wrap"><?= csrf_field() ?><input type="hidden" name="action" value="edit_book"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
          <input class="inp" name="title" value="<?= e($b['title']) ?>" aria-label="Titre" style="height:36px;margin:0;flex:2 1 180px">
          <input class="inp" name="author" value="<?= e($b['author']) ?>" placeholder="Auteur" aria-label="Auteur" style="height:36px;margin:0;flex:1 1 120px">
          <button class="btn ghost sm">OK</button></form></td>
        <td><?= e($b['up_name'] ?: ($b['up_email'] ?? '—')) ?></td>
        <td class="n"><?= (int)$b['pages'] ?></td>
        <td class="n"><?= e(FORMATS[$b['format']]['label'] ?? $b['format']) ?> · <?= fmt_size((int)$b['size']) ?></td>
        <td class="n"><?= (int)$b['readers'] ?></td>
        <td class="n"><?= fmt_date($b['created_at']) ?></td>
        <td style="white-space:nowrap"><a class="btn ghost sm" href="/read.php?id=<?= (int)$b['id'] ?>">Lire</a>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="delete_book"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
            <button class="btn ghost sm" data-confirm="Confirmer la suppression">Supprimer</button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</main>
<script>
// complétion des fiches, un livre après l'autre
{
  const csrf = <?= json_encode(csrf_token()) ?>;
  async function run(btn, force) {
    const ids = JSON.parse(btn.dataset.ids || '[]'); if (!ids.length) return;
    document.querySelectorAll('#enrichAll,#enrichRedo').forEach(b => b.disabled = true);
    const bar = document.getElementById('enrichBar'), msg = document.getElementById('enrichMsg'); bar.hidden = false;
    let ok = 0, ko = 0;
    for (let i = 0; i < ids.length; i++) {
      msg.textContent = `Recherche ${i + 1} sur ${ids.length}… (${ok} complétées${ko ? ', ' + ko + ' en échec' : ''})`;
      try {
        const r = await fetch(`/api.php?action=enrich&id=${ids[i]}${force ? '&force=1' : ''}`, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf }, body: '{}' }).then(r => r.json());
        r.error ? ko++ : ok++;
      } catch (e) { ko++; }
      bar.firstElementChild.style.width = ((i + 1) / ids.length * 100) + '%';
    }
    msg.textContent = `Terminé : ${ok} fiche(s) complétée(s)${ko ? ', ' + ko + ' en échec' : ''}.`;
  }
  document.getElementById('enrichAll').addEventListener('click', e => run(e.currentTarget, false));
  const redo = document.getElementById('enrichRedo');
  redo.addEventListener('click', e => {
    if (!redo.dataset.armed) { redo.dataset.armed = 1; redo.textContent = 'Confirmer (remplace les infos)'; redo.classList.add('danger'); return; }
    run(redo, true);
  });
}
// suppression en deux clics, sans boîte de dialogue
document.addEventListener('click', e => {
  const b = e.target.closest('[data-confirm]'); if (!b) return;
  if (b.dataset.armed) return;            // second clic : on envoie
  e.preventDefault();
  b.dataset.armed = 1; b.dataset.label = b.textContent; b.textContent = b.dataset.confirm; b.classList.remove('ghost'); b.classList.add('danger');
  setTimeout(() => { if (b.isConnected) { delete b.dataset.armed; b.textContent = b.dataset.label; b.classList.add('ghost'); b.classList.remove('danger'); } }, 4000);
});
</script>
<?php page_foot();
