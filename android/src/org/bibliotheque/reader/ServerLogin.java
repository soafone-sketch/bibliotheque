package org.bibliotheque.reader;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.IDN;
import java.net.URI;
import java.net.URL;
import java.net.URLEncoder;
import java.net.UnknownHostException;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

import javax.net.ssl.SSLException;

/** Trouve le serveur à partir de l'adresse saisie, puis s'y connecte par son formulaire habituel. */
final class ServerLogin {
    static final class Result {
        String origin;   // « https://livres.exemple.fr » ou « http://192.168.1.20:8088 »
        String cookie;   // cookie de session, tel que le serveur l'a envoyé
        String path;     // page à ouvrir à la place de la connexion (installation non terminée)
        String error;    // message à afficher, sinon null
    }

    private static final String SESSION = "books_sid=";
    private static final Pattern CSRF = Pattern.compile("name=\"csrf\" value=\"([a-f0-9]+)\"");
    private static final Pattern ERROR = Pattern.compile("<div class=\"flash err\">([^<]+)</div>");

    private ServerLogin() {}

    /* ---------- adresses ---------- */
    static String origin(String scheme, String host, int port) {
        if (scheme == null || host == null) return null;
        scheme = scheme.toLowerCase(Locale.ROOT);
        boolean std = port == -1 || port == ("https".equals(scheme) ? 443 : 80);
        return scheme + "://" + host.toLowerCase(Locale.ROOT) + (std ? "" : ":" + port);
    }

    static String safePath(String p) { return p != null && p.startsWith("/") && !p.startsWith("//") && !p.startsWith("/\\") ? p : "/"; }

    /** Adresse du réseau de la maison : la seule où http, non chiffré, est accepté. */
    static boolean isLocal(String host) {
        String h = host.toLowerCase(Locale.ROOT);
        if (h.startsWith("[")) return h.equals("[::1]") || h.startsWith("[fc") || h.startsWith("[fd") || h.startsWith("[fe80:");
        if (h.matches("\\d{1,3}(\\.\\d{1,3}){3}")) {
            String[] p = h.split("\\.");
            int a = Integer.parseInt(p[0]), b = Integer.parseInt(p[1]);
            return a == 10 || a == 127 || (a == 192 && b == 168) || (a == 172 && b >= 16 && b <= 31) || (a == 169 && b == 254) || (a == 100 && b >= 64 && b <= 127);
        }
        return h.indexOf('.') < 0 || h.matches(".*\\.(local|lan|home|internal|home\\.arpa)");
    }

    /** Adresses à essayer, dans l'ordre. Vide si la saisie n'est pas une adresse. */
    static List<String> candidates(String typed) {
        List<String> out = new ArrayList<String>();
        String t = typed.trim();
        Matcher m = Pattern.compile("^(?:(https?)://)?([^/?#@\\s]+)(?:[/?#].*)?$", Pattern.CASE_INSENSITIVE).matcher(t);
        if (!m.matches()) return out;
        String scheme = m.group(1), host = m.group(2); int port = -1;
        try {
            Matcher p = Pattern.compile("^(\\[[0-9a-fA-F:.]+\\]|[^:\\[\\]]+)(?::(\\d{1,5}))?$").matcher(host);
            if (!p.matches()) return out;
            host = p.group(1);
            if (p.group(2) != null) { port = Integer.parseInt(p.group(2)); if (port < 1 || port > 65535) return out; }
            if (!host.startsWith("[")) host = IDN.toASCII(host);
            if (new URI("https://" + host + "/").getHost() == null) return out;
        } catch (Exception e) { return out; }
        if (scheme != null) out.add(origin(scheme, host, port));
        else {
            out.add(origin("https", host, port));
            if (isLocal(host)) out.add(origin("http", host, port));
        }
        return out;
    }

    /* ---------- connexion ---------- */
    /** email null : vérifie seulement que l'adresse est celle d'une bibliothèque. */
    static Result connect(String typed, String email, String password, String ua) {
        List<String> list = candidates(typed);
        if (list.isEmpty()) return fail("Cette adresse n'est pas valable. Exemple : livres.exemple.fr");
        Result r = null;
        for (String o : list) {
            try { return attempt(o, email, password, ua); }
            catch (UnknownHostException e) { r = fail("Adresse introuvable. Vérifiez-la, ainsi que votre connexion internet."); }
            catch (SSLException e) { r = fail("La connexion sécurisée (https) à ce serveur a échoué. Son certificat n'est peut-être pas valable."); }
            catch (IOException e) { r = fail("Le serveur ne répond pas. Vérifiez l'adresse, ainsi que votre connexion."); }
        }
        return r;
    }

    private static Result attempt(String origin, String email, String password, String ua) throws IOException {
        URL url = new URL(origin + "/login.php");
        Reply g = null;
        for (int hop = 0; ; hop++) {
            if ("http".equals(url.getProtocol()) && !isLocal(url.getHost())) return fail("Ce serveur n'est pas en https : votre mot de passe circulerait en clair. Demandez son adresse https à la personne qui le gère.");
            g = request(url, null, g == null ? null : g.cookie, ua);
            if (g.location == null) break;
            if (hop >= 5) return fail("Cette adresse redirige sans fin.");
            url = new URL(url, g.location);
            if (!url.getProtocol().startsWith("http")) return fail("Cette adresse n'est pas celle d'une Bibliothèque.");
            if ("/setup.php".equals(url.getPath())) {                                       // aucun compte : le premier se crée sur le site
                Result r = new Result(); r.origin = origin(url.getProtocol(), url.getHost(), url.getPort()); r.path = "/setup.php";
                return r;
            }
        }
        if (g.code >= 500) return fail("Le serveur est en panne ou redémarre (erreur " + g.code + "). Réessayez dans un instant.");
        Matcher m = CSRF.matcher(g.body);
        if (g.code != 200 || !m.find() || g.cookie == null || !g.body.contains("name=\"password\"")) return fail("Cette adresse répond, mais ce n'est pas celle d'une Bibliothèque.");
        Result r = new Result();
        r.origin = origin(url.getProtocol(), url.getHost(), url.getPort());
        if (email == null) return r;

        String form = "csrf=" + m.group(1) + "&next=%2F&email=" + URLEncoder.encode(email.trim(), "UTF-8") + "&password=" + URLEncoder.encode(password, "UTF-8");
        Reply p = request(url, form, g.cookie, ua);
        if (p.location != null && p.cookie != null && !p.cookie.equals(g.cookie)) { r.cookie = p.cookie; return r; }
        if (p.code >= 500) return fail("Le serveur est en panne ou redémarre (erreur " + p.code + "). Réessayez dans un instant.");
        Matcher e = ERROR.matcher(p.body);
        return fail(e.find() ? text(e.group(1)) : "La connexion a échoué. Réessayez.");
    }

    private static final class Reply { int code; String location, body = "", cookie; }

    private static Reply request(URL url, String form, String cookie, String ua) throws IOException {
        HttpURLConnection c = (HttpURLConnection) url.openConnection();
        try {
            c.setInstanceFollowRedirects(false);
            c.setUseCaches(false);
            c.setConnectTimeout(10000);
            c.setReadTimeout(20000);
            if (ua != null) c.setRequestProperty("User-Agent", ua);
            if (cookie != null) c.setRequestProperty("Cookie", cookie.split(";", 2)[0]);
            if (form != null) {
                byte[] b = form.getBytes("UTF-8");
                c.setRequestMethod("POST");
                c.setDoOutput(true);
                c.setRequestProperty("Content-Type", "application/x-www-form-urlencoded");
                c.setFixedLengthStreamingMode(b.length);
                c.getOutputStream().write(b);
            }
            Reply r = new Reply();
            r.code = c.getResponseCode();
            if (r.code >= 300 && r.code < 400) r.location = c.getHeaderField("Location");
            r.cookie = cookie;
            for (Map.Entry<String, List<String>> h : c.getHeaderFields().entrySet()) {
                if (!"set-cookie".equalsIgnoreCase(h.getKey())) continue;
                for (String v : h.getValue()) if (v.startsWith(SESSION)) r.cookie = v;
            }
            InputStream in = r.code >= 400 ? c.getErrorStream() : c.getInputStream();
            if (in != null) {
                ByteArrayOutputStream o = new ByteArrayOutputStream();
                byte[] buf = new byte[8192]; int n;
                while (o.size() < 1 << 20 && (n = in.read(buf)) > 0) o.write(buf, 0, n);
                r.body = o.toString("UTF-8");
            }
            return r;
        } finally { c.disconnect(); }
    }

    private static String text(String html) {
        return html.replace("&#039;", "'").replace("&quot;", "\"").replace("&lt;", "<").replace("&gt;", ">").replace("&amp;", "&").trim();
    }

    private static Result fail(String message) { Result r = new Result(); r.error = message; return r; }
}
