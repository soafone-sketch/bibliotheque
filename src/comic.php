<?php
// Bandes dessinées (CBZ) : une archive ZIP d'images, lue page par page sans tout extraire ni télécharger.
// Les CBR (RAR) sont convertis en CBZ par le navigateur au moment de l'ajout (voir assets/comic.js).
declare(strict_types=1);

const COMIC_MIME = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif', 'bmp' => 'image/bmp'];
const COMIC_PAGE_MAX = 80 * 1048576;   // taille maximale d'une page décompressée

/** Clé de tri « naturelle » : page 2 avant page 10. Même règle que sortKey() dans comic.js. */
function comic_sort_key(string $name): string {
    return preg_replace_callback('/\d+/', fn($m) => str_pad(ltrim($m[0], '0'), 12, '0', STR_PAD_LEFT), strtolower($name));
}

/** Pages de l'archive, dans l'ordre de lecture : [['name', 'mime', 'method', 'csize', 'size', 'offset'], …]. Vide si l'archive est illisible. */
function comic_pages(string $path): array {
    $size = (int)@filesize($path);
    $fh = $size ? @fopen($path, 'rb') : false;
    if (!$fh) return [];
    try {
        // fin du répertoire central : dans les 64 derniers Ko
        $tail = min($size, 65557);
        fseek($fh, -$tail, SEEK_END);
        $end = (string)stream_get_contents($fh);
        $p = strrpos($end, "PK\x05\x06");
        if ($p === false || strlen($end) < $p + 22) return [];
        $dir = unpack('vcount/Vlen/Voffset', $end, $p + 10);
        if ($dir['offset'] + $dir['len'] > $size) return [];
        fseek($fh, $dir['offset']);
        $cd = $dir['len'] ? (string)stream_get_contents($fh, $dir['len']) : '';
    } finally { fclose($fh); }

    $pages = [];
    for ($o = 0, $n = strlen($cd); $o + 46 <= $n && substr($cd, $o, 4) === "PK\x01\x02";) {
        $h = unpack('vflags/vmethod', $cd, $o + 8) + unpack('Vcsize/Vsize/vname/vextra/vcomment', $cd, $o + 20) + unpack('Voffset', $cd, $o + 42);
        $name = str_replace('\\', '/', substr($cd, $o + 46, $h['name']));
        $o += 46 + $h['name'] + $h['extra'] + $h['comment'];
        $mime = COMIC_MIME[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        if (!$mime || preg_match('#(^|/)(\.|__MACOSX/)#', $name)) continue;                  // fichiers cachés, doublons de macOS
        if (($h['flags'] & 1) || !in_array($h['method'], [0, 8], true)) continue;            // chiffré, ou compression inconnue
        if (!$h['size'] || $h['size'] > COMIC_PAGE_MAX || $h['offset'] + $h['csize'] > $size) continue;
        $pages[] = ['name' => $name, 'mime' => $mime, 'method' => $h['method'], 'csize' => $h['csize'], 'size' => $h['size'], 'offset' => $h['offset']];
    }
    usort($pages, fn($a, $b) => strcmp(comic_sort_key($a['name']), comic_sort_key($b['name'])));
    return $pages;
}

/** Contenu d'une page, par morceaux. Ne dépasse jamais la taille annoncée. */
function comic_read(string $path, array $page): Generator {
    $fh = fopen($path, 'rb');
    try {
        fseek($fh, $page['offset']);
        $h = (string)fread($fh, 30);
        if (strlen($h) < 30 || !str_starts_with($h, "PK\x03\x04")) return;
        $n = unpack('vname/vextra', $h, 26);
        fseek($fh, $page['offset'] + 30 + $n['name'] + $n['extra']);
        $left = $page['csize']; $out = 0;
        $z = $page['method'] === 8 ? inflate_init(ZLIB_ENCODING_RAW) : null;
        while ($left > 0 && $out < $page['size'] && ($raw = fread($fh, min($left, 65536))) !== false && $raw !== '') {
            $left -= strlen($raw);
            $data = $z ? @inflate_add($z, $raw) : $raw;
            if ($data === false) return;
            $data = substr($data, 0, $page['size'] - $out);
            $out += strlen($data);
            if ($data !== '') yield $data;
        }
    } finally { fclose($fh); }
}

/** [largeur, hauteur] d'une page d'après le début du fichier, [0, 0] si inconnues. */
function comic_dimensions(string $path, array $page): array {
    $head = '';
    foreach (comic_read($path, $page) as $data) {
        $head .= $data;
        if (($s = @getimagesizefromstring($head)) && $s[0] && $s[1]) return [$s[0], $s[1]];
        if (strlen($head) > 1048576) break;
    }
    return [0, 0];
}

/** Plan de la BD pour la liseuse : [[largeur, hauteur, dossier], …], calculé une fois puis gardé sur le disque. */
function comic_plan(int $id, string $path): array {
    $cache = DATA_DIR . "/reflow/$id-bd.json";
    $plan = is_file($cache) ? json_decode((string)file_get_contents($cache), true) : null;
    if (is_array($plan)) return $plan;
    @set_time_limit(120);
    $plan = array_map(function ($p) use ($path) {
        $dir = dirname($p['name']);
        return [...comic_dimensions($path, $p), $dir === '.' ? '' : mb_scrub(basename($dir))];
    }, comic_pages($path));
    if ($plan) file_put_contents($cache, json_encode($plan, JSON_UNESCAPED_UNICODE), LOCK_EX);
    return $plan;
}
