<?php
declare(strict_types=1);

/*
 * Recherche d'informations sur un livre (fiche) :
 *  - Wikipédia FR + Wikidata : œuvre, résumé, date de première publication, auteur et sa page, visuel ;
 *  - Open Library : ISBN, couvertures, année de publication ;
 *  - Google Livres (facultatif, seulement si GOOGLE_BOOKS_KEY est défini).
 * Les visuels sont téléchargés et rangés dans data/covers/.
 */

const ENRICH_VERSION = 1;

function http_get(string $url, int $timeout = 10, int $max = 4_000_000): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 4,
        CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => $timeout,
        CURLOPT_USERAGENT => 'Bibliotheque/1.0 (bibliotheque personnelle; ' . (env('CONTACT_EMAIL') ?: 'contact non renseigné') . ')',
        CURLOPT_HTTPHEADER => ['Accept: application/json, image/*;q=0.9, */*;q=0.5', 'Accept-Language: fr,en;q=0.5'],
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        CURLOPT_NOPROGRESS => false,
        CURLOPT_PROGRESSFUNCTION => fn($c, $dlt, $dl) => $dl > $max ? 1 : 0,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $GLOBALS['http_stats'][$code > 0 ? 'ok' : 'fail'] = ($GLOBALS['http_stats'][$code > 0 ? 'ok' : 'fail'] ?? 0) + 1; // joignable ou non
    return ($body !== false && $code >= 200 && $code < 300) ? $body : null;
}
function http_json(string $url): ?array {
    $b = http_get($url);
    $j = $b ? json_decode($b, true) : null;
    return is_array($j) ? $j : null;
}

/* ---------- normalisation et comparaison ---------- */
function plain(string $s): string {
    $s = mb_strtolower(trim($s));
    $s = strtr($s, ['à'=>'a','â'=>'a','ä'=>'a','á'=>'a','ã'=>'a','å'=>'a','ç'=>'c','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i',
        'ñ'=>'n','ó'=>'o','ò'=>'o','ô'=>'o','ö'=>'o','õ'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ý'=>'y','ÿ'=>'y','œ'=>'oe','æ'=>'ae','’'=>"'",'ß'=>'ss']);
    $s = preg_replace("/[^a-z0-9]+/", ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}
function similar(string $a, string $b): float {
    $a = plain($a); $b = plain($b);
    if ($a === '' || $b === '') return 0.0;
    if ($a === $b) return 1.0;
    $a = substr($a, 0, 120); $b = substr($b, 0, 120);
    return 1 - levenshtein($a, $b) / max(strlen($a), strlen($b));
}
// titre sans article initial, pour comparer « L'Écume des jours » et « Écume des jours »
function core_title(string $t): string { return preg_replace("/^(le|la|les|l|un|une|des|the|a|an) /", '', plain($t)); }
function title_sim(string $a, string $b): float { return max(similar($a, $b), similar(core_title($a), core_title($b))); }

function clean_title(string $t): string {
    $t = str_replace('_', ' ', $t);
    $t = preg_replace('/\s*\((?:[^()]*\d{4}[^()]*|roman|nouvelles?|french edition|édition [^()]*)\)\s*/iu', ' ', $t);
    $t = preg_replace('/\s*[-–:]\s*(roman|nouvelles?|ebook|epub|french edition)\s*$/iu', '', $t);
    $t = trim(preg_replace('/\s+/', ' ', $t));
    if ($t === mb_strtoupper($t) && preg_match('/\p{Lu}{3}/u', $t)) $t = mb_convert_case(mb_strtolower($t), MB_CASE_TITLE); // titres en capitales
    return $t;
}
function search_title(string $t): string { // pour la recherche : sans « Tome II », « suivi de … »
    $t = preg_replace('/\b([XVILC]+)(?:ème|eme|ième)\b/u', '$1e', $t);
    $t = preg_replace('/\s*[,.\-–]?\s*(tome|vol\.?|volume|livre)\s*([ivxlc]+|\d+)\b.*$/iu', '', $t);
    $t = preg_replace('/,\s*par\s+\S.*$/iu', '', $t);                              // « …, par M. Alexandre Dumas »
    $t = preg_replace('/\s+T\.?\s?\d+\b.*$/u', '', $t);                             // « … T2 : Le kulindros »
    $t = preg_replace('/(\s*\([^()]*\)?)+\s*$/u', '', $t);                          // « 1984 (George Orwell) »
    $t = preg_replace('/\s+(suivi d[e\']|et autres?)\b.*$/iu', '', $t);
    return trim($t);
}
/** Plusieurs personnes ? « Dave Eggers, Juliette Bourdin » oui ; « Cassar Scalia, Cristina » non (nom, prénom). */
function split_authors(string $a): array {
    $p = array_values(array_unique(array_filter(array_map('trim', explode(',', $a)))));
    if (count($p) < 2) return $p;
    foreach ($p as $x) if (!str_contains($x, ' ')) return [trim($a)];
    return $p;
}
function clean_author(string $a): string {
    $a = preg_replace('/\s*\(?\d{3,4}\s*[-–]\s*\d{3,4}\)?\s*/u', ' ', $a);
    $a = trim(preg_replace('/\s+/', ' ', $a));
    if (preg_match('/^(inconnu|anonyme|unknown|auteur inconnu)/iu', $a)) return '';
    $parts = split_authors($a);
    if (count($parts) > 1) return implode(', ', $parts);                           // « Dave Eggers, Juliette Bourdin »
    $a = $parts[0] ?? $a;
    if (preg_match('/^([^,]+),\s*([^,]+)$/u', $a, $m)) $a = $m[2] . ' ' . $m[1];  // « Dostoïevski, Fiodor »
    return $a;
}
function last_name(string $a): string { $p = preg_split('/\s+/', trim($a)); return $p ? end($p) : ''; }
function author_match(string $bookAuthor, string $candidate): float {
    if ($bookAuthor === '' || $candidate === '') return 0.0;
    $best = similar($bookAuthor, $candidate);
    foreach (explode(' ', plain($bookAuthor)) as $x) foreach (explode(' ', plain($candidate)) as $y)
        if (strlen($x) > 3 && strlen($y) > 3) $best = max($best, similar($x, $y));
    return $best;
}

/** Même personne ? Nom de famille proche ET prénom compatible (« Fyodor Dostoyevsky » = « Fiodor Dostoïevski », « Myriam Atlan » ≠ « Liliane Atlan »). */
function same_author(string $a, string $b): bool {
    $b = preg_split('/ /', plain(preg_replace('/\([^)]*\)/u', '', $b)), -1, PREG_SPLIT_NO_EMPTY);
    foreach (preg_split('/\s*(?:&|;|,| et | and )\s*/u', $a) as $one) {
        $x = preg_split('/ /', plain(preg_replace('/\([^)]*\)/u', '', $one)), -1, PREG_SPLIT_NO_EMPTY);
        if (!$x || !$b || similar(end($x), end($b)) < 0.8) continue;
        if (count($x) === 1 || count($b) === 1) return true;
        if (similar($x[0], $b[0]) >= 0.55 || (min(strlen($x[0]), strlen($b[0])) === 1 && $x[0][0] === $b[0][0])) return true;
    }
    return false;
}

/** Résumé court (≈ 5 lignes) coupé en fin de phrase. */
function short_summary(string $text, int $max = 520): string {
    $t = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = preg_replace('/\[\d+\]|\[réf\.[^\]]*\]/u', '', $t);
    $t = preg_replace('/\s*\[[^\]]{0,60}\]/u', '', $t);                               // prononciations [stɛ̃.dal]
    $t = preg_replace('/\s*\((?:[^()]*(?:prononc|en russe|en allemand|en italien|en anglais|en espagnol|:)[^()]*)\)/iu', '', $t);
    $t = preg_replace('/\s*\([^()]*[\p{Cyrillic}\p{Greek}\p{Han}\p{Arabic}\p{Hebrew}\p{Hiragana}\p{Katakana}][^()]*\)/u', '', $t); // titres originaux
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    if (mb_strlen($t) <= $max) return $t;
    $out = '';
    foreach (preg_split('/(?<=[.!?…])\s+(?=[«"A-ZÀ-Ý])/u', $t) as $s) {
        if (mb_strlen($out . ' ' . $s) > $max) break;
        $out = trim($out . ' ' . $s);
    }
    if (mb_strlen($out) < 160) $out = rtrim(mb_substr($t, 0, $max - 1), " ,;:") . '…';
    return $out;
}
function looks_french(string $t): bool {
    $w = preg_split('/\s+/', mb_strtolower($t));
    $fr = count(array_intersect($w, ['le', 'la', 'les', 'de', 'des', 'et', 'un', 'une', 'est', 'dans', 'qui', 'que', 'du', 'en', 'il', 'elle', 'pour', 'sur']));
    return $fr >= max(3, count($w) * 0.06);
}

/* ---------- Wikidata ---------- */
const WORK_TYPES = ['Q7725634', 'Q47461344', 'Q8261', 'Q49084', 'Q571', 'Q1279564', 'Q35760', 'Q25379', 'Q5185279', 'Q1667921', 'Q7725310', 'Q12308638', 'Q17518461', 'Q482', 'Q1371849', 'Q191067', 'Q128758', 'Q699', 'Q112983', 'Q37484'];
function wd_entities(array $ids, string $props = 'labels|aliases|claims|sitelinks|descriptions'): array {
    $ids = array_values(array_unique(array_filter($ids)));
    if (!$ids) return [];
    $j = http_json('https://www.wikidata.org/w/api.php?' . http_build_query(['action' => 'wbgetentities', 'ids' => implode('|', array_slice($ids, 0, 40)), 'props' => $props, 'languages' => 'fr|en', 'sitefilter' => 'frwiki', 'format' => 'json']));
    return $j['entities'] ?? [];
}
function wd_claim_ids(array $e, string $p): array { return array_values(array_filter(array_map(fn($c) => $c['mainsnak']['datavalue']['value']['id'] ?? null, $e['claims'][$p] ?? []))); }
function wd_date(array $e): ?string {   // date de première publication (P577), la plus ancienne ; à défaut date de création (P571)
    $best = null;
    foreach ($e['claims']['P577'] ?? $e['claims']['P571'] ?? [] as $c) {
        $v = $c['mainsnak']['datavalue']['value'] ?? null; if (!$v) continue;
        if (!preg_match('/^([+-]\d{4,})-(\d\d)-(\d\d)/', $v['time'], $m)) continue;
        $y = (int)$m[1]; $prec = (int)($v['precision'] ?? 9);
        if ($prec < 9 && $y > 0) continue;
        $txt = $prec >= 11 && $m[2] !== '00' && $m[3] !== '00' ? fr_date((int)$m[3], (int)$m[2], $y) : ($prec == 10 && $m[2] !== '00' ? fr_month((int)$m[2]) . ' ' . $y : ($y < 0 ? 'vers ' . -$y . ' av. J.-C.' : (string)$y));
        if ($best === null || $y < $best[0]) $best = [$y, $txt];
    }
    return $best[1] ?? null;
}
function fr_month(int $m): string { return ['janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'][$m - 1] ?? ''; }
function fr_date(int $d, int $m, int $y): string { return ($d === 1 ? '1er' : $d) . ' ' . fr_month($m) . ' ' . $y; }
function wd_label(array $e): string { return $e['labels']['fr']['value'] ?? $e['labels']['en']['value'] ?? ''; }

/* ---------- Wikipédia ---------- */
function wp_query(array $params): array {
    $j = http_json('https://fr.wikipedia.org/w/api.php?' . http_build_query($params + ['action' => 'query', 'format' => 'json', 'formatversion' => 2, 'redirects' => 1]));
    $pages = $j['query']['pages'] ?? [];
    usort($pages, fn($a, $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
    return $pages;
}
function wp_url(string $title): string { return 'https://fr.wikipedia.org/wiki/' . str_replace('%2F', '/', rawurlencode(str_replace(' ', '_', $title))); }

const WRITER_RE = '/(écrivain|écrivaine|romancier|romancière|poète|poétesse|auteur|autrice|dramaturge|essayiste|philosophe|psychanalyste|neurologue|psychiatre|journaliste|homme de lettres|femme de lettres|historien|historienne|nouvelliste|scénariste|parolier|critique|médecin|théologien|sociologue|politologue|économiste|physicien|biologiste|universitaire|enseignant|chroniqueur|moraliste|mémorialiste)/iu';

function life_years(string $qid): array {
    $c = wd_entities([$qid], 'claims')[$qid]['claims'] ?? [];
    $y = fn($p) => preg_match('/^([+-]\d{4})/', $c[$p][0]['mainsnak']['datavalue']['value']['time'] ?? '', $m) ? (int)$m[1] : null;
    return [$y('P569'), $y('P570')];
}
/** Une première publication tombe du vivant de l'auteur (ou peu après sa mort) ; sinon c'est une réédition. */
function plausible_year(int $y, ?int $birth, ?int $death): bool { return ($birth === null || $y >= $birth + 16) && ($death === null || $y <= $death + 5); }
/** Cherche la page Wikipédia d'un auteur à partir de son nom. */
function find_author_page(string $author): ?array {
    if ($author === '') return null;
    $pages = wp_query(['generator' => 'search', 'gsrsearch' => $author, 'gsrlimit' => 5, 'prop' => 'description|pageimages|pageprops', 'piprop' => 'thumbnail', 'pithumbsize' => 400, 'ppprop' => 'wikibase_item']);
    foreach ($pages as $p) {
        if (!preg_match(WRITER_RE, $p['description'] ?? '')) continue;
        if (!same_author($author, $p['title'])) continue;
        return ['name' => preg_replace('/\s*\([^)]*\)$/', '', $p['title']), 'url' => wp_url($p['title']), 'img' => $p['thumbnail']['source'] ?? null, 'desc' => $p['description'] ?? '', 'qid' => $p['pageprops']['wikibase_item'] ?? null];
    }
    return null;
}

/* ---------- Open Library ---------- */
function ol_lookup(string $title, string $author): ?array {
    $q = ['title' => $title, 'limit' => 8, 'fields' => 'key,title,author_name,first_publish_year,cover_i,isbn,language,edition_count,subject'];
    if ($author !== '') $q['author'] = last_name($author);
    $j = http_json('https://openlibrary.org/search.json?' . http_build_query($q));
    $best = null;
    foreach ($j['docs'] ?? [] as $d) {
        $ts = title_sim($title, $d['title'] ?? '');
        if ($ts < 0.7) continue;
        if ($author !== '' && !empty($d['author_name']) && author_match($author, implode(' ', $d['author_name'])) < 0.6) continue;
        $score = $ts + (in_array('fre', $d['language'] ?? [], true) ? 0.3 : 0) + min(0.2, ($d['edition_count'] ?? 0) / 100);
        if (!$best || $score > $best[0]) $best = [$score, $d];
    }
    if (!$best) return null;
    $d = $best[1];
    // ISBN : uniquement une édition en français (978-2…, 979-10…, ou ancien ISBN à 10 chiffres commençant par 2)
    $isbn = null;
    foreach (array_merge([$d], $j['docs']) as $x) {
        if (title_sim($title, $x['title'] ?? '') < 0.7) continue;
        foreach ($x['isbn'] ?? [] as $i) {
            if (preg_match('/^(9782\d{9}|97910\d{8})$/', $i)) { $isbn = $i; break 2; }
            if (!$isbn && preg_match('/^2\d{8}[\dX]$/i', $i)) $isbn = $i;
        }
    }
    $covers = [];
    foreach ($j['docs'] as $x) if (($x['cover_i'] ?? 0) && title_sim($title, $x['title'] ?? '') >= 0.7 && count($covers) < 2) $covers[] = 'https://covers.openlibrary.org/b/id/' . $x['cover_i'] . '-L.jpg?default=false';
    return ['isbn' => $isbn, 'year' => $d['first_publish_year'] ?? null, 'covers' => array_values(array_unique($covers)), 'subjects' => array_slice($d['subject'] ?? [], 0, 25), 'key' => $d['key'] ?? null];
}
// ISBN sans tirets (leur place dépend de l'éditeur)
function format_isbn(?string $i): ?string {
    if (!$i) return null;
    $i = strtoupper(preg_replace('/[^0-9X]/i', '', $i));
    return (strlen($i) === 13 || strlen($i) === 10) ? $i : null;
}

/* ---------- Catalogue général de la BnF (API SRU, licence ouverte) ---------- */
function roman_int(string $s): int {
    if (ctype_digit($s)) return (int)$s;
    $v = ['I' => 1, 'V' => 5, 'X' => 10, 'L' => 50, 'C' => 100]; $n = 0; $c = str_split(strtoupper($s));
    foreach ($c as $i => $x) $n += (($v[$x] ?? 0) < ($v[$c[$i + 1] ?? ''] ?? 0)) ? -($v[$x] ?? 0) : ($v[$x] ?? 0);
    return $n;
}
/** Numéro de tome contenu dans un titre, ou null. */
function volume_of(string $t): ?int {
    return preg_match('/(?:\bT\.?\s?|\btome\s*|\bvol(?:ume|\.)?\s*|\bt\.\s*)(\d{1,3}|[IVX]+)\b/u', str_replace('_', ' ', $t), $m) ? roman_int($m[1]) : null;
}
/** Notices UNIMARC -> tableaux [titre, partie, auteurs, isbn, année, résumé…]. */
/** La notice signale-t-elle une image de première de couverture ? */
function bnf_has_cover(array $f): bool {
    foreach (array_merge($f['856'] ?? [], $f['950'] ?? []) as $x) foreach ($x['b'] ?? [] as $v) if ($v === 'C1' || str_starts_with($v, 'Première de couv')) return true;
    return false;
}
function bnf_parse(string $xml): array {
    $d = new DOMDocument();
    if (!@$d->loadXML($xml, LIBXML_NONET)) return [];
    $xp = new DOMXPath($d); $out = [];
    foreach ($xp->query("//*[local-name()='recordData']/*[local-name()='record']") as $rec) {
        $f = [];
        foreach ($xp->query("*[local-name()='datafield']", $rec) as $df) {
            $sub = []; foreach ($df->childNodes as $c) if ($c instanceof DOMElement) $sub[$c->getAttribute('code')][] = trim($c->textContent);
            $f[$df->getAttribute('tag')][] = $sub;
        }
        $t = $f['200'][0] ?? []; $pub = array_merge($f['210'] ?? [], $f['214'] ?? []);
        $names = []; $death = null;
        foreach (['700', '701'] as $tag) foreach ($f[$tag] ?? [] as $a) {
            $names[] = trim(($a['b'][0] ?? '') . ' ' . ($a['a'][0] ?? ''));
            if (preg_match('/-(\d{4})/', $a['f'][0] ?? '', $m)) $death = (int)$m[1];
        }
        $year = null; foreach ($pub as $x) if (preg_match('/\b(1[4-9]\d\d|20\d\d)\b/', $x['d'][0] ?? '', $m)) { $year = (int)$m[1]; break; }
        if (!$year && preg_match('/^\d{8}d(\d{4})/', $f['100'][0]['a'][0] ?? '', $m)) $year = (int)$m[1];
        $isbn = null; foreach ($f['010'] ?? [] as $x) if ($isbn = format_isbn($x['a'][0] ?? null)) break;
        $out[] = ['title' => $t['a'][0] ?? '', 'sub' => $t['e'][0] ?? '', 'vol' => isset($t['h'][0]) && preg_match('/(\d+|[IVX]+)\W*$/', $t['h'][0], $m) ? roman_int($m[1]) : null,
            'ark' => preg_match('#ark:/12148/cb\w+#', $rec->getAttribute('id'), $m) ? $m[0] : null, 'cover' => bnf_has_cover($f),
            'part' => $t['i'][0] ?? '', 'resp' => $t['f'][0] ?? '', 'names' => $names, 'death' => $death, 'year' => $year, 'isbn' => $isbn,
            'desc' => $f['330'][0]['a'][0] ?? '', 'translated' => !empty($f['101'][0]['c']) || preg_match('/\btrad(uit|uction|\.)/iu', ($t['f'][0] ?? '') . ' ' . implode(' ', $t['g'] ?? [])) === 1];
    }
    return $out;
}
function bnf_search(string $title, string $last): array {
    $words = plain($title); if ($words === '') return [];
    $q = 'bib.title all "' . $words . '"' . ($last !== '' ? ' and bib.author all "' . plain($last) . '"' : '') . ' and bib.doctype any "a"';
    $x = http_get('https://catalogue.bnf.fr/api/SRU?' . http_build_query(['version' => '1.2', 'operation' => 'searchRetrieve', 'recordSchema' => 'unimarcXchange', 'maximumRecords' => 200, 'query' => $q]), 20);
    return $x ? bnf_parse($x) : [];
}
/** Trie les notices : bon titre, bon auteur, bon tome. */
function bnf_pick(array $recs, string $full, array $titles, string $author, array $life = [null, null]): ?array {
    $vol = volume_of($full);
    $subt = preg_match('/:\s*(.{4,})$/u', $full, $m) ? $m[1] : '';                 // titre propre du tome
    $ok = [];
    foreach ($recs as $r) {
        $ts = 0; foreach ([$r['title'], $r['title'] . ' ' . $r['part'], $r['part'], $r['title'] . ' ' . $r['sub']] as $n) foreach ($titles as $t) if ($n !== '') $ts = max($ts, title_sim($t, $n));
        $partOk = $subt !== '' && max(title_sim($subt, $r['part'] ?: '-'), title_sim($subt, $r['title'])) >= 0.8;
        if ($ts < 0.85 && !$partOk) continue;
        $named = $r['names'] || $r['resp'] !== '';
        $am = false; foreach ($r['names'] as $n) $am = $am || same_author($author, $n);
        $ln = plain(last_name($author));
        if (!$am && strlen($ln) > 2 && str_contains(' ' . plain($r['resp'] . ' ' . $r['desc']) . ' ', " $ln ")) $am = !$r['names'];
        if (!$am && ($named || $author === '' || $ts < 0.95 || substr_count(core_title($titles[0]), ' ') < 1)) continue;
        $r['exact'] = $vol === null ? $r['vol'] === null || $partOk : ($r['vol'] === $vol || $partOk || ($vol === 1 && $r['vol'] === null && $r['part'] === ''));
        $ok[] = $r;
    }
    if (!$ok) return null;
    $res = ['isbn' => null, 'year' => null, 'translated' => false, 'desc' => '', 'labels' => [], 'names' => [], 'covers' => []];
    foreach ($ok as $r) {
        if ($r['sub'] !== '') $res['labels'][] = $r['sub'];
        $res['names'] = array_merge($res['names'], $r['names']);
        if (!$r['exact']) continue;
        if ($r['cover'] && $r['ark']) $res['covers'][] = ['ark' => $r['ark'], 'isbn' => $r['isbn'], 'year' => (int)$r['year']];
        if ($r['isbn'] && (!$res['isbn'] || (strlen($res['isbn']) < 13 && strlen($r['isbn']) === 13))) $res['isbn'] = $r['isbn'];
        if (mb_strlen($r['desc']) > mb_strlen($res['desc'])) $res['desc'] = $r['desc'];
        if ($r['translated']) $res['translated'] = true;
        if ($r['year'] && plausible_year($r['year'], $life[0], $life[1] ?? $r['death'])) $res['year'] = min($res['year'] ?? 9999, $r['year']);   // au-delà : réédition
    }
    return $res;
}

/** Interroge la BnF : par titre et auteur, puis par le titre propre du tome, puis sans auteur. */
function bnf_find(string $title, string $main, array $titles, string $who, array $life = [null, null]): ?array {
    $recs = bnf_search($main, last_name($who));
    $bnf = $recs ? bnf_pick($recs, $title, $titles, $who, $life) : null;
    if ((!$bnf || !$bnf['isbn']) && preg_match('/:\s*([^:]{4,})$/u', $title, $m) && ($recs = bnf_search($m[1], last_name($who)))) $bnf = bnf_pick($recs, $title, $titles, $who, $life) ?: $bnf;
    if (!$bnf && $who !== '' && ($recs = bnf_search($main, ''))) $bnf = bnf_pick($recs, $title, $titles, $who, $life);   // notice sans auteur
    return $bnf;
}
/** Télécharge la couverture BnF (service Couvertures, api.bnf.fr) : l'édition du même ISBN d'abord, sinon la plus récente. */
function save_bnf_cover(array $b, array $covers): bool {
    $isbn = preg_replace('/\D/', '', (string)$b['isbn']);
    usort($covers, fn($x, $y) => [$y['isbn'] && preg_replace('/\D/', '', $y['isbn']) === $isbn, $y['year']] <=> [$x['isbn'] && preg_replace('/\D/', '', $x['isbn']) === $isbn, $x['year']]);
    $try = array_map(fn($c) => ['idArk' => $c['ark']], array_slice($covers, 0, 2));
    if (!$try && strlen($isbn) === 13) $try[] = ['EAN' => $isbn];
    foreach ($try as $k) {
        $got = fetch_image('https://openapi.bnf.fr/couverture/image/image/recupererImage?' . http_build_query($k + ['couverture' => 1, 'taille' => 'originale', 'largeur' => 800, 'hauteur' => 1200]));
        if (!$got) continue;
        foreach (glob(DATA_DIR . "/covers/{$b['id']}-bnf.*") ?: [] as $f) @unlink($f);
        file_put_contents(DATA_DIR . "/covers/{$b['id']}-bnf.{$got[1]}", $got[0]);
        q('UPDATE books SET cover_bnf = ? WHERE id = ?', [($k['idArk'] ?? 'EAN ' . $isbn) . '|' . gmdate('Y-m-d'), $b['id']]);
        return true;
    }
    return false;
}
/** Couverture BnF d'un livre déjà enregistré (sans refaire toute la recherche). */
function bnf_cover(array $b): bool {
    $title = clean_title($b['title']); $stitle = search_title($title);
    $main = trim(preg_split('/\s*:\s+|\s+[–—\/-]\s+/u', $stitle)[0]);
    $who = split_authors(book_author($b))[0] ?? '';
    $bnf = $who === '' ? null : bnf_find($title, $main, $main !== $stitle ? [$stitle, $main] : [$stitle], $who);
    return save_bnf_cover($b, $bnf['covers'] ?? []);
}

/* ---------- Google Livres (facultatif) ---------- */
function gb_lookup(string $title, string $author): ?array {
    $key = env('GOOGLE_BOOKS_KEY'); if ($key === '') return null;
    $q = 'intitle:' . $title . ($author !== '' ? ' inauthor:' . last_name($author) : '');
    $j = http_json('https://www.googleapis.com/books/v1/volumes?' . http_build_query(['q' => $q, 'langRestrict' => 'fr', 'maxResults' => 8, 'printType' => 'books', 'key' => $key]));
    foreach ($j['items'] ?? [] as $it) {
        $v = $it['volumeInfo'] ?? [];
        if (title_sim($title, $v['title'] ?? '') < 0.7) continue;
        $isbn = null; foreach ($v['industryIdentifiers'] ?? [] as $x) if ($x['type'] === 'ISBN_13') $isbn = $x['identifier'];
        $img = $v['imageLinks']['thumbnail'] ?? null;
        return ['isbn' => $isbn, 'desc' => $v['description'] ?? '', 'img' => $img ? str_replace('http://', 'https://', $img) . '&fife=w800' : null];
    }
    return null;
}

/* ---------- recherche complète ---------- */
function enrich_lookup(array $book): array {
    $title = clean_title($book['title']);
    $stitle = search_title($title);
    // auteur : corrigé à la main, sinon celui du fichier, sinon celui déjà trouvé
    $author = str_contains((string)$book['manual'], 'author_name') ? (string)$book['author_name'] : (clean_author((string)$book['author']) ?: (string)$book['author_name']);
    $people = split_authors($author); $author = $people[0] ?? '';
    $r = ['summary' => null, 'summary_src' => null, 'published' => null, 'isbn' => null, 'author_name' => null, 'author_url' => null,
          'author_img' => null, 'work_url' => null, 'genres' => [], 'images' => [], 'sources' => []];

    // 1. l'auteur sur Wikipédia : son nom « officiel » améliore la recherche de l'œuvre (Dostoyevsky -> Dostoïevski)
    $authorPage = $author !== '' ? find_author_page($author) : null;
    $canon = $authorPage ? preg_replace('/\s*\([^)]*\)$/', '', $authorPage['name']) : '';
    [$birth, $death] = $authorPage && $authorPage['qid'] ? life_years($authorPage['qid']) : [null, null];
    $r['life'] = [$birth, $death];
    $main = trim(preg_split('/\s*:\s+|\s+[–—\/-]\s+/u', $stitle)[0]);                    // titre sans sous-titre
    $titles = $main !== $stitle ? [$stitle, $main] : [$stitle];
    $queries = array_values(array_unique(array_filter([
        $canon ? $stitle . ' ' . last_name($canon) : null,
        trim($stitle . ' ' . last_name($author)),
        $stitle,
        $main !== $stitle ? trim($main . ' ' . last_name($canon ?: $author)) : null,
    ])));
    $work = null; $authEnts = [];
    foreach ($queries as $query) {
        [$work, $authEnts] = find_work($query, $titles, $canon ?: $author);
        if ($work) break;
    }
    if (!$work) [$work, $authEnts] = find_work_by_title($titles, $canon ?: $author);
    if ($work) {
        [$p, $e] = $work;
        $r['work_url'] = wp_url($p['title']);
        if (!empty($p['extract'])) { $r['summary'] = short_summary($p['extract']); $r['summary_src'] = 'Wikipédia'; }
        if ($e) $r['published'] = wd_date($e);
        $r['genres'] = work_genres($p, $e);
        if (!empty($p['thumbnail']['source'])) $r['images'][] = ['url' => $p['thumbnail']['source'], 'src' => 'Wikipédia'];
        $aid = $e ? (wd_claim_ids($e, 'P50')[0] ?? null) : null;
        if ($aid && isset($authEnts[$aid])) {
            $site = $authEnts[$aid]['sitelinks']['frwiki']['title'] ?? null;
            $r['author_name'] = preg_replace('/\s*\([^)]*\)$/', '', $site ?: wd_label($authEnts[$aid]));
            if ($site) {
                $r['author_url'] = wp_url($site);
                $ap = wp_query(['titles' => $site, 'prop' => 'pageimages', 'piprop' => 'thumbnail', 'pithumbsize' => 400]);
                $r['author_img'] = $ap[0]['thumbnail']['source'] ?? null;
            }
        }
        $r['sources'][] = 'Wikipédia'; $r['sources'][] = 'Wikidata';
    }
    // 2. l'auteur seul, si l'œuvre n'est pas sur Wikipédia
    if (!$r['author_url'] && $authorPage) {
        $r['author_name'] = $authorPage['name']; $r['author_url'] = $authorPage['url']; $r['author_img'] = $authorPage['img'];
        if (!in_array('Wikipédia', $r['sources'], true)) $r['sources'][] = 'Wikipédia';
    }
    // 3. Open Library : ISBN, couvertures, année
    $ol = ol_lookup($main, $r['author_name'] ?: $author);
    if ($ol) {
        $r['isbn'] = $ol['isbn'];
        if (!$r['genres']) $r['genres'] = genres_from($ol['subjects']);
        if (!$r['published'] && $ol['year']) {
            if (plausible_year($ol['year'], $birth, $death)) $r['published'] = (string)$ol['year'];   // sinon : date d'une réédition
        }
        foreach ($ol['covers'] as $c) $r['images'][] = ['url' => $c, 'src' => 'Open Library'];
        $r['sources'][] = 'Open Library';
    }
    // 4. BnF : ISBN, première édition connue en France, présentation de l'éditeur
    $who = $author ?: (string)$r['author_name'];
    $bnf = bnf_find($title, $main, $titles, $who, [$birth, $death]);
    if ($bnf) {
        if (!$r['isbn']) $r['isbn'] = $bnf['isbn'];
        if ($bnf['year']) {
            if ($bnf['translated']) { if (!$r['published']) $r['published'] = $bnf['year'] . ' (édition française)'; }
            elseif (!$r['published'] || (!$work && year_of($r['published']) > $bnf['year'])) $r['published'] = (string)$bnf['year'];
        }
        if (!$r['summary'] && mb_strlen($bnf['desc']) > 60) { $r['summary'] = short_summary($bnf['desc']); $r['summary_src'] = "présentation de l'éditeur (BnF)"; }
        if (!$r['genres']) $r['genres'] = genres_from($bnf['labels']);
        if (count($people) > 1 && !$r['author_name'])   // le fichier mêle auteurs et traducteurs : la BnF distingue
            $r['author_name'] = implode(', ', array_filter($people, fn($x) => (bool)array_filter($bnf['names'], fn($n) => same_author($x, $n)))) ?: null;
        $r['sources'][] = 'BnF';
    }
    // genre : à défaut, d'après le titre et la présentation de l'éditeur
    if (!$r['genres']) $r['genres'] = genres_from_blurb($book['title'] . ". \n" . ($bnf['desc'] ?? '') . "\n" . $book['epub_desc']);
    // 5. Google Livres (si une clé est configurée)
    if ($gb = gb_lookup($stitle, $r['author_name'] ?: $author)) {
        if (!$r['isbn'] && $gb['isbn']) $r['isbn'] = $gb['isbn'];
        if (!$r['summary'] && $gb['desc'] && looks_french($gb['desc'])) { $r['summary'] = short_summary($gb['desc']); $r['summary_src'] = 'Google Livres'; }
        if ($gb['img']) $r['images'][] = ['url' => $gb['img'], 'src' => 'Google Livres'];
        $r['sources'][] = 'Google Livres';
    }
    $r['isbn'] = format_isbn($r['isbn']);
    $r['covers'] = $bnf['covers'] ?? [];
    return $r;
}

const WP_PROPS = ['prop' => 'description|pageprops|pageimages|extracts', 'ppprop' => 'wikibase_item', 'piprop' => 'thumbnail', 'pithumbsize' => 800,
    'exintro' => 1, 'explaintext' => 1, 'exlimit' => 8];

/* ---------- genres ---------- */
/** Traduit des libellés (Wikidata, Wikipédia, Open Library) en genres de la bibliothèque. */
function genres_from(array $labels): array {
    $map = ['Science-fiction' => 'science[ -]fiction|dystop|anticipation|uchronie|space opera|cyberpunk', 'Policier' => 'policier|roman noir|thriller|espionnage|detective|mystery fiction|crime fiction',
        'Fantasy' => 'fantasy|romantasy|médiéval[- ]fantastique', 'Romance' => '\bromances?\b|romantasy|roman d.amour|love stor', 'Fantastique' => 'fantastique|horreur|horror|merveilleux|gothique|paranormal', 'Aventure' => 'aventure|cape et d|adventure', 'Historique' => 'roman historique|fiction historique|historical fiction|chroniques? italienne',
        'Nouvelles' => '^nouvelles?\b|recueil de nouvelles|(une|de|longue|courte) nouvelle\b|short stor|novella', 'Conte' => '\bcontes?\b|fairy tale|\bfable', 'Théâtre' => 'théâtr|pièce|comédie|tragédie|\bdrama\b',
        'Poésie' => 'poésie|poème|recueil de poè|poetry', 'Philosophie' => 'philosoph', 'Psychanalyse' => 'psychanaly|psychoanaly', 'Essai' => '\bessai|traité|pamphlet|essays?\b', 'Biographie' => 'biograph|mémoires|\bmemoir',
        'Politique' => 'science politique|politique publique|political science', 'Sciences' => 'vulgarisation|popular science', 'Bande dessinée' => 'bande dessinée|manga|comics', 'Jeunesse' => 'jeunesse|children', 'Histoire' => "livre d.histoire|histoire de l.humanité|world history",
        'Roman' => '\broman\b|romans\b|\bnovel\b'];
    $out = [];
    foreach ($labels as $l) foreach ($map as $g => $re) if (preg_match("/$re/iu", $l)) $out[$g] = 1;
    if (isset($out['Policier']) || isset($out['Historique'])) if (!isset($out['Nouvelles'])) $out['Roman'] = 1;
    if (isset($out['Nouvelles'], $out['Roman']) && count($labels) > 5) unset($out['Roman']);
    return clean_genres(array_keys($out));
}
/** Genres d'après un texte libre (présentation) : uniquement des tournures sans ambiguïté. */
function genres_from_blurb(string $t): array {
    $map = ['Nouvelles' => '(recueil|recueils) de (\w+ )?nouvelles|\b(deux|trois|quatre|cinq|six|sept|huit|neuf|dix|douze|treize|quatorze|quinze|vingt) nouvelles\b|nouvelles (inédites|fantastiques)|: nouvelles\b|novella',
        'Policier' => 'roman (policier|noir)|\bthriller|\bpolar\b|enquête policière', 'Science-fiction' => 'science[ -]fiction|dystopi|post-?apocalyp|space opera',
        'Fantasy' => '\bfantasy|romantasy', 'Romance' => '\bromance\b|romantasy', 'Fantastique' => 'roman fantastique|maître de l.horreur|roman d.horreur|surnaturel|gothique|paranormal',
        'Historique' => 'roman historique', 'Conte' => 'recueil de contes|\bcontes (pour|de f)', 'Théâtre' => 'pièce de théâtre',
        'Roman' => '\b(ce|son|un|premier|nouveau|grand|court|dernier|deuxième|second|le) roman\b|\broman (fantastique|d|de|pour|policier|noir|initiatique|jeunesse|court)\b'];
    $out = [];
    foreach ($map as $g => $re) if (preg_match("/$re/iu", $t)) $out[] = $g;
    if (in_array('Nouvelles', $out, true)) $out = array_diff($out, ['Roman']);
    elseif (array_intersect($out, ['Policier', 'Science-fiction', 'Fantasy', 'Romance', 'Historique'])) $out[] = 'Roman';
    return clean_genres(array_unique($out));
}
/** Genres d'une œuvre : Wikidata (genre P136, forme P7937, nature P31), description, sinon première phrase de l'article. */
function work_genres(array $p, ?array $e): array {
    $labels = [$p['description'] ?? ''];
    if ($e) foreach (wd_entities(array_merge(wd_claim_ids($e, 'P136'), wd_claim_ids($e, 'P7937'), wd_claim_ids($e, 'P31')), 'labels') as $x) $labels[] = wd_label($x);
    $g = genres_from($labels);
    $first = preg_split('/(?<=[.!?])\s/u', mb_substr($p['extract'] ?? '', 0, 600))[0] ?? '';
    if (!$g) return genres_from([$first]);
    // Wikidata range souvent l'horreur et le merveilleux sous « fantasy » : l'article tranche
    $txt = ($p['description'] ?? '') . ' ' . $first;
    if (in_array('Fantasy', $g, true) && !preg_match('/fantasy/iu', $txt)) {
        $g = array_diff($g, ['Fantasy']);
        if (!in_array('Science-fiction', $g, true)) $g[] = 'Fantastique';
        $g = clean_genres(array_unique($g));
    }
    return $g;
}

/** Cherche l'œuvre sur Wikipédia FR (recherche plein texte) et la valide avec Wikidata. */
function find_work(string $query, array $titles, string $author): array {
    return validate_work(wp_query(['generator' => 'search', 'gsrsearch' => $query, 'gsrlimit' => 6] + WP_PROPS), $titles, $author);
}
/** Essaie directement les titres d'article « Titre », « Titre (roman) », « Titre (nouvelle) »… */
function find_work_by_title(array $titles, string $author): array {
    $cand = [];
    foreach ($titles as $t) {
        $t = mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1);
        foreach (['', ' (roman)', ' (nouvelle)', ' (livre)', ' (essai)', ' (' . last_name($author) . ')'] as $suf) $cand[] = $t . $suf;
    }
    return validate_work(wp_query(['titles' => implode('|', array_slice(array_unique($cand), 0, 20))] + WP_PROPS), $titles, $author);
}
function validate_work(array $pages, array $titles, string $author): array {
    $pages = array_values(array_filter($pages, fn($p) => empty($p['missing'])));
    $ents = wd_entities(array_map(fn($p) => $p['pageprops']['wikibase_item'] ?? null, $pages));
    $authorIds = []; foreach ($ents as $e) $authorIds = array_merge($authorIds, wd_claim_ids($e, 'P50'));
    $authEnts = wd_entities($authorIds, 'labels|sitelinks');
    $work = null; $best = 0;
    foreach ($pages as $p) {
        $e = $ents[$p['pageprops']['wikibase_item'] ?? ''] ?? null;
        $isWork = ($e && array_intersect(wd_claim_ids($e, 'P31'), WORK_TYPES)) || preg_match('/^(roman|livre|nouvelle|recueil|essai|œuvre|ouvrage|pièce|conte|poème|récit)\b/iu', $p['description'] ?? '');
        if (!$isWork) continue;
        $names = [$p['title'], preg_replace('/\s*\([^)]*\)$/', '', $p['title'])];
        if ($e) { $names[] = wd_label($e); foreach (['fr', 'en'] as $l) foreach ($e['aliases'][$l] ?? [] as $al) $names[] = $al['value']; }
        $ts = 0; foreach ($names as $n) foreach ($titles as $tt) $ts = max($ts, title_sim($tt, $n));
        $am = 0; foreach ($e ? wd_claim_ids($e, 'P50') : [] as $aid) $am = max($am, author_match($author, wd_label($authEnts[$aid] ?? [])));
        // auteur absent de Wikidata ou pseudonyme : on accepte si l'article le nomme
        $ln = plain(last_name($author));
        if ($am < 0.6 && strlen($ln) > 3 && str_contains(plain(($p['description'] ?? '') . ' ' . mb_substr($p['extract'] ?? '', 0, 400)), $ln)) $am = 0.8;
        if ($author === '' && $am == 0) $am = 0.5;                         // auteur inconnu : on se fie au titre
        $ok = ($ts >= 0.8 && ($author === '' || $am >= 0.6)) || ($ts >= 0.75 && $am >= 0.75);   // « Le Rose et le Vert » n'est pas « Le Rouge et le Noir »
        $score = $ts + $am;
        if ($ok && $score > $best) { $best = $score; $work = [$p, $e]; }
    }
    return [$work, $authEnts];
}

/** Télécharge une image distante ; renvoie [binaire, extension] ou null. */
function fetch_image(string $url): ?array {
    $bin = http_get($url, 15, 3_000_000);
    if (!$bin || strlen($bin) < 2000) return null;
    $info = @getimagesizefromstring($bin);
    if (!$info || $info[0] < 120 || $info[1] < 120) return null;
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$info['mime']] ?? null;
    return $ext ? [$bin, $ext] : null;
}

/** Lance la recherche pour un livre et enregistre le résultat. */
function enrich_book(int $id, bool $reset = false): array {
    $b = q('SELECT * FROM books WHERE id = ?', [$id])->fetch();
    if (!$b) throw new RuntimeException('Livre introuvable');
    @set_time_limit(90);
    $GLOBALS['http_stats'] = ['ok' => 0, 'fail' => 0];
    $r = enrich_lookup($b);
    if ($GLOBALS['http_stats']['ok'] === 0 && $GLOBALS['http_stats']['fail'] > 0)
        throw new RuntimeException("le NAS n'arrive pas à joindre Wikipédia ni Open Library ni la BnF (connexion internet ?)");

    // visuels : on ne remplace les anciens que si on en a trouvé de nouveaux
    $new = []; $visuals = []; $seen = [];
    foreach ($r['images'] as $im) {
        if (count($new) >= 3) break;
        $got = fetch_image($im['url']); if (!$got) continue;
        $h = md5($got[0]); if (isset($seen[$h])) continue; $seen[$h] = 1;
        $new[] = [$got, $im['src']];
    }
    if ($new || $reset) {
        foreach (glob(DATA_DIR . "/covers/{$id}-w*.*") ?: [] as $f) @unlink($f);
        foreach ($new as $i => [$got, $src]) {
            $n = $i + 1;
            file_put_contents(DATA_DIR . "/covers/{$id}-w{$n}.{$got[1]}", $got[0]);
            $visuals[] = ['n' => $n, 'ext' => $got[1], 'src' => $src];
        }
    } else $visuals = json_decode((string)$b['visuals'], true) ?: [];
    $authorImg = $b['author_img'];
    if ($r['author_img'] && ($got = fetch_image($r['author_img']))) {
        foreach (glob(DATA_DIR . "/covers/{$id}-author.*") ?: [] as $f) @unlink($f);
        file_put_contents(DATA_DIR . "/covers/{$id}-author.{$got[1]}", $got[0]);
        $authorImg = $got[1];
    }
    // ancien auteur mal identifié (homonyme) : on l'oublie
    $fileAuthor = clean_author((string)$b['author']);
    if ($b['author_name'] && !$b['work_url'] && $fileAuthor !== '' && !str_contains((string)$b['manual'], 'author_name') && !same_author($fileAuthor, $b['author_name'])) {
        $b['author_name'] = $b['author_url'] = null;
        if (!$r['author_img']) { $authorImg = null; foreach (glob(DATA_DIR . "/covers/{$id}-author.*") ?: [] as $f) @unlink($f); }
    }
    // date : une réédition n'efface pas une date plus ancienne ; une date impossible pour cet auteur est retirée
    if ($b['published'] && !str_contains($b['published'], 'édition')) {
        $old = year_of($b['published']); [$birth, $death] = $r['life'];
        if ($old && !plausible_year($old, $birth, $death)) $b['published'] = null;
        elseif ($old && $r['published'] && !$r['work_url'] && year_of($r['published']) > $old) $r['published'] = $b['published'];
    }
    // on garde les champs corrigés à la main, et l'ancienne valeur quand la recherche ne trouve rien
    if ($b['format'] === 'cbz') $r['genres'] = clean_genres([...$r['genres'], 'Bande dessinée']);
    $r['genres'] = implode(',', $r['genres']) ?: null;
    $manual = array_filter(explode(',', (string)$b['manual']));
    if (in_array('summary', $manual, true) || (!$r['summary'] && !$reset)) { $r['summary'] = $b['summary']; $r['summary_src'] = $b['summary_src']; }
    foreach (['published', 'isbn', 'author_name', 'author_url', 'work_url', 'genres'] as $k)
        if (in_array($k, $manual, true) || (!$r[$k] && !$reset)) $r[$k] = $b[$k];
    $found = array_filter([$r['summary'], $r['published'], $r['isbn'], $r['author_url'], $visuals]);
    q('UPDATE books SET summary = ?, summary_src = ?, published = ?, isbn = ?, author_name = ?, author_url = ?, author_img = ?, work_url = ?,
              visuals = ?, genres = ?, meta_sources = ?, meta_status = ?, meta_at = ? WHERE id = ?', [
        $r['summary'], $r['summary_src'], $r['published'], $r['isbn'], $r['author_name'], $r['author_url'], $authorImg, $r['work_url'],
        json_encode($visuals), $r['genres'], implode(', ', array_unique($r['sources'])), $found ? 'ok' : 'none', now_utc(), $id]);
    // une BD garde sa première page : la BnF pourrait proposer la couverture du roman adapté
    if (!$b['cover_bnf'] && $b['format'] !== 'cbz') save_bnf_cover(['id' => $id, 'isbn' => $r['isbn']], $r['covers']);
    return ['ok' => true, 'found' => count($found), 'visuals' => count($visuals), 'work' => (bool)$r['work_url'], 'author' => $r['author_name']];
}
