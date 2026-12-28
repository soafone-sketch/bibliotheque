<?php
declare(strict_types=1);

/* ---------- configuration (variables d'environnement, voir .env) ---------- */
function env(string $k, string $def = ''): string { $v = getenv($k); return ($v === false || $v === '') ? $def : $v; }

define('APP_NAME', env('APP_NAME', 'Bibliothèque'));
define('APP_URL', rtrim(env('APP_URL', 'http://localhost:8088'), '/'));
// Accès de l'extérieur par le tunnel Cloudflare : la requête arrive d'une adresse privée (cloudflared) avec les en-têtes CF-*
function via_cloudflare(): bool {
    return isset($_SERVER['HTTP_CF_CONNECTING_IP']) && !filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}
// Autre proxy inverse (Nginx, Caddy, Traefik…) : ses en-têtes X-Forwarded-* ne sont crus que si TRUST_PROXY=1
function via_proxy(): bool { return env('TRUST_PROXY', '0') === '1'; }
function is_https(): bool { return !empty($_SERVER['HTTPS']) || ((via_cloudflare() || via_proxy()) && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'); }
define('DATA_DIR', rtrim(env('DATA_DIR', dirname(__DIR__, 2) . '/data'), '/'));
define('MAX_UPLOAD_MB', via_cloudflare() ? min(99, (int)env('MAX_UPLOAD_MB', '300')) : (int)env('MAX_UPLOAD_MB', '300'));   // Cloudflare refuse les envois de plus de 100 Mo

date_default_timezone_set(env('TZ', 'Europe/Paris'));
mb_internal_encoding('UTF-8');

foreach (['uploads', 'covers', 'reflow'] as $d) {
    if (!is_dir(DATA_DIR . "/$d")) @mkdir(DATA_DIR . "/$d", 0775, true);
}

/* ---------- base de données ---------- */
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', env('DB_HOST', 'db'), env('DB_PORT', '3306'), env('DB_NAME', 'books'));
    $tries = 0;
    while (true) {
        try {
            $pdo = new PDO($dsn, env('DB_USER', 'books'), env('DB_PASSWORD', ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            break;
        } catch (PDOException $e) {
            if (++$tries >= 5) { http_response_code(503); exit('Base de données indisponible. Réessayez dans un instant.'); }
            sleep(2);
        }
    }
    $pdo->exec("SET time_zone = '+00:00'");
    migrate($pdo);
    return $pdo;
}

function migrate(PDO $pdo): void {
    $ver = function () use ($pdo): int { try { return (int)$pdo->query("SELECT v FROM meta WHERE k='schema'")->fetchColumn(); } catch (PDOException $e) { return 0; } };
    $v = $ver();
    if ($v >= 5) return;
    if ($v < 1) {   // installation neuve
        foreach (preg_split('/;\s*\n/', file_get_contents(__DIR__ . '/schema.sql')) as $stmt) {
            if (trim($stmt) !== '') $pdo->exec($stmt);
        }
        $v = $ver();
    }
    if ($v < 2) {   // v2 : EPUB et Markdown
        $cols = $pdo->query("SHOW COLUMNS FROM books LIKE 'format'")->fetch();
        if (!$cols) $pdo->exec("ALTER TABLE books ADD COLUMN format VARCHAR(8) NOT NULL DEFAULT 'pdf' AFTER author");
        $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '2') ON DUPLICATE KEY UPDATE v = '2'");
    }
    if ($v < 3) {   // v3 : fiche du livre (infos trouvées sur internet)
        $have = array_column($pdo->query('SHOW COLUMNS FROM books')->fetchAll(), 'Field');
        $cols = ['summary' => 'TEXT NULL', 'summary_src' => 'VARCHAR(40) NULL', 'published' => 'VARCHAR(40) NULL', 'isbn' => 'VARCHAR(20) NULL',
                 'author_name' => 'VARCHAR(255) NULL', 'author_url' => 'VARCHAR(500) NULL', 'author_img' => 'VARCHAR(5) NULL', 'work_url' => 'VARCHAR(500) NULL',
                 'visuals' => 'TEXT NULL', 'meta_sources' => 'VARCHAR(120) NULL', 'meta_status' => 'VARCHAR(10) NULL', 'meta_at' => 'DATETIME NULL', 'epub_desc' => 'TEXT NULL'];
        foreach ($cols as $c => $def) if (!in_array($c, $have, true)) $pdo->exec("ALTER TABLE books ADD COLUMN $c $def");
        $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '3') ON DUPLICATE KEY UPDATE v = '3'");
    }
    if ($v < 4) {   // v4 : genres, et champs corrigés à la main (jamais écrasés par la recherche)
        $have = array_column($pdo->query('SHOW COLUMNS FROM books')->fetchAll(), 'Field');
        foreach (['genres' => 'VARCHAR(255) NULL', 'manual' => 'VARCHAR(255) NULL'] as $c => $def) if (!in_array($c, $have, true)) $pdo->exec("ALTER TABLE books ADD COLUMN $c $def");
        $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '4') ON DUPLICATE KEY UPDATE v = '4'");
    }
    if ($v < 5) {   // v5 : couverture de la BnF « ark|date », ou « - » si l'utilisateur n'en veut pas
        if (!$pdo->query("SHOW COLUMNS FROM books LIKE 'cover_bnf'")->fetch()) $pdo->exec('ALTER TABLE books ADD COLUMN cover_bnf VARCHAR(80) NULL');
        $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '5') ON DUPLICATE KEY UPDATE v = '5'");
    }
}

function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }

/* ---------- session ---------- */
// sessions rangées dans data/ : elles survivent aux redémarrages et mises à jour du conteneur
$sessDir = DATA_DIR . '/sessions';
if (!is_dir($sessDir)) @mkdir($sessDir, 0700, true);
if (is_dir($sessDir) && is_writable($sessDir)) session_save_path($sessDir);
ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 30));
session_name('books_sid');
session_set_cookie_params([
    'lifetime' => 60 * 60 * 24 * 30,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => is_https(),   // l'accès local en http doit rester possible
]);
session_start();

/* ---------- utilitaires ---------- */
function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function redirect(string $to): never { header('Location: ' . $to); exit; }
function flash(?string $msg = null, string $kind = 'ok'): ?array {
    if ($msg !== null) { $_SESSION['flash'] = [$kind, $msg]; return null; }
    $f = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $f;
}
/* Application Android : version proposée (= versionCode de l'APK), et version utilisée par le visiteur (0 = navigateur) */
const APK_FILE = __DIR__ . '/../android/bibliotheque.apk';
const APK_VERSION = 3;
const APK_NAME = '2.1';
function app_version(): int { return preg_match('/BibliothequeApp\/(\d+)/', $_SERVER['HTTP_USER_AGENT'] ?? '', $m) ? (int)$m[1] : 0; }
function client_ip(): string {
    $cf = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
    if (via_cloudflare() && filter_var($cf, FILTER_VALIDATE_IP)) return $cf;
    if (via_proxy()) {   // la dernière adresse est celle ajoutée par le proxy, les précédentes peuvent être inventées
        $fwd = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        $ip = trim(end($fwd));
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}
function now_utc(): string { return gmdate('Y-m-d H:i:s'); }

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }
function check_csrf(): void {
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!is_string($t) || !hash_equals(csrf_token(), $t)) { http_response_code(400); exit('Formulaire expiré : rechargez la page et recommencez.'); }
}

/* ---------- utilisateurs ---------- */
function current_user(): ?array {
    static $u = false;
    if ($u !== false) return $u;
    $id = $_SESSION['uid'] ?? null;
    $u = $id ? (q('SELECT * FROM users WHERE id = ? AND active = 1', [$id])->fetch() ?: null) : null;
    if ($id && !$u) unset($_SESSION['uid']);
    // une session ouverte avant un changement de mot de passe n'est plus valable
    if ($u && ($_SESSION['pwv'] ?? null) !== $u['pw_version']) { unset($_SESSION['uid']); $u = null; }
    return $u;
}
function require_login(bool $api = false): array {
    $u = current_user();
    if (!$u) {
        if ($api) { http_response_code(401); header('Content-Type: application/json'); exit('{"error":"auth"}'); }
        redirect('/login.php?next=' . urlencode($_SERVER['REQUEST_URI'] ?? '/'));
    }
    return $u;
}
function require_admin(): array {
    $u = require_login();
    if ($u['role'] !== 'admin') { http_response_code(403); exit('Réservé aux administrateurs.'); }
    return $u;
}
function login_user(array $u): void {
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['pwv'] = $u['pw_version'];
    q('UPDATE users SET last_login = ? WHERE id = ?', [now_utc(), $u['id']]);
}
function valid_password(string $p): ?string {
    if (mb_strlen($p) < 10) return 'Le mot de passe doit faire au moins 10 caractères.';
    if (mb_strlen($p) > 200) return 'Mot de passe trop long.';
    return null;
}

/* jetons de réinitialisation / d'invitation (seul le hachage est stocké) */
function make_reset_token(int $uid, int $hours): string {
    $token = bin2hex(random_bytes(32));
    q('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [now_utc(), $uid]);
    q('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)',
        [$uid, hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + $hours * 3600)]);
    return $token;
}
function find_reset(string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $r = q('SELECT r.*, u.email, u.name FROM password_resets r JOIN users u ON u.id = r.user_id
            WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > ? AND u.active = 1',
        [hash('sha256', $token), now_utc()])->fetch();
    return $r ?: null;
}

/* formats acceptés : extension stockée, type MIME, libellé */
const FORMATS = [
    'pdf'  => ['ext' => 'pdf',  'mime' => 'application/pdf',                'label' => 'PDF'],
    'epub' => ['ext' => 'epub', 'mime' => 'application/epub+zip',           'label' => 'EPUB'],
    'md'   => ['ext' => 'md',   'mime' => 'text/markdown; charset=utf-8',    'label' => 'Markdown'],
    'cbz'  => ['ext' => 'cbz',  'mime' => 'application/vnd.comicbook+zip',   'label' => 'BD'],
];
/** Reconnaît le format d'un fichier envoyé d'après son contenu (et son nom pour le Markdown et les BD). */
function detect_format(string $path, string $name): ?string {
    $fh = fopen($path, 'rb'); $head = (string)fread($fh, 4096); fclose($fh);
    if (str_contains(substr($head, 0, 1024), '%PDF-')) return 'pdf';
    if (str_starts_with($head, "PK\x03\x04")) {
        if (substr($head, 30, 28) === 'mimetypeapplication/epub+zip' || preg_match('/\.epub$/i', $name)) return 'epub';
        if (preg_match('/\.cb[zr]$/i', $name)) return 'cbz';
        return null;
    }
    if (preg_match('/\.(md|markdown|mdown|mkd|txt)$/i', $name) && !str_contains($head, "\0")) return 'md';
    return null;
}

/** Formats dont le nombre de pages est exact (pour les autres, c'est une estimation). */
function exact_pages(string $format): bool { return in_array($format, ['pdf', 'cbz'], true); }

/** Peut modifier la fiche d'un livre : l'administrateur ou la personne qui l'a ajouté. */
function can_edit_book(array $u, array $b): bool { return $u['role'] === 'admin' || (int)$b['uploaded_by'] === (int)$u['id']; }
/** Auteur à afficher : nom trouvé sur Wikipédia, sinon celui du fichier. */
function book_author(array $b): string { return trim((string)($b['author_name'] ?? '')) ?: clean_author((string)$b['author']); }

/* ---------- genres, années ---------- */
const GENRES = ['Roman', 'Nouvelles', 'Conte', 'Théâtre', 'Poésie', 'Policier', 'Science-fiction', 'Fantasy', 'Fantastique', 'Romance', 'Aventure', 'Historique',
    'Jeunesse', 'Bande dessinée', 'Essai', 'Philosophie', 'Psychanalyse', 'Histoire', 'Sciences', 'Politique', 'Biographie', 'Pratique'];
/** Liste de genres valide, dans l'ordre de GENRES. */
function clean_genres(array $g): array { return array_values(array_intersect(GENRES, array_map('strval', array_filter($g, 'is_scalar')))); }
function book_genres(array $b): array { return clean_genres(explode(',', (string)($b['genres'] ?? ''))); }
/** Année (entier, négative avant J.-C.) tirée du texte de la date : « 1er février 1846 », « vers 375 av. J.-C. ». */
function year_of(?string $d): ?int {
    if (!$d) return null;
    if (preg_match('/(\d{1,4})\s*(?:av\.|avant)\s*J/iu', $d, $m)) return -(int)$m[1];
    return preg_match('/\b(\d{4})\b/', $d, $m) ? (int)$m[1] : (preg_match('/\b(\d{3})\b/', $d, $m) ? (int)$m[1] : null);
}
/** Enregistre des champs de la fiche corrigés à la main et les protège des recherches automatiques. */
function save_manual(array $b, array $new): void {
    $manual = array_filter(explode(',', (string)$b['manual']));
    $set = []; $vals = [];
    foreach ($new as $k => $v) {
        $v = ($v === '' ? null : $v);
        if ((string)$v === (string)$b[$k]) continue;
        $set[] = "$k = ?"; $vals[] = $v;
        $manual = $v === null ? array_diff($manual, [$k]) : array_merge($manual, [$k]);   // champ vidé : la recherche peut le remplir
    }
    if (!$set) return;
    q('UPDATE books SET ' . implode(', ', $set) . ', manual = ? WHERE id = ?', [...$vals, implode(',', array_unique($manual)), $b['id']]);
}

/** Adresse de la couverture affichée : celle de la BnF si on l'a, sinon celle du fichier. */
function has_bnf_cover(array $b): bool { return ($b['cover_bnf'] ?? '') !== '' && $b['cover_bnf'] !== null && $b['cover_bnf'] !== '-'; }
function cover_url(array $b): ?string {
    if (has_bnf_cover($b)) return '/cover.php?id=' . (int)$b['id'] . '&b=' . substr(md5($b['cover_bnf']), 0, 6);
    return $b['has_cover'] ? '/cover.php?id=' . (int)$b['id'] : null;
}

function users_exist(): bool { return (int)q('SELECT COUNT(*) FROM users')->fetchColumn() > 0; }

function fmt_size(int $b): string {
    if ($b >= 1048576) return number_format($b / 1048576, 1, ',', ' ') . ' Mo';
    return max(1, (int)round($b / 1024)) . ' Ko';
}
function fmt_date(?string $utc): string {
    if (!$utc) return '—';
    $d = new DateTime($utc, new DateTimeZone('UTC'));
    $d->setTimezone(new DateTimeZone(date_default_timezone_get()));
    return $d->format('d/m/Y H:i');
}

require __DIR__ . '/mail.php';
require __DIR__ . '/enrich.php';
require __DIR__ . '/layout.php';
