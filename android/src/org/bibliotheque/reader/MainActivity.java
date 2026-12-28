package org.bibliotheque.reader;

import android.Manifest;
import android.app.Activity;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.ClipData;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.database.Cursor;
import android.graphics.Bitmap;
import android.graphics.Color;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.provider.OpenableColumns;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.view.WindowManager;
import android.webkit.CookieManager;
import android.webkit.DownloadListener;
import android.webkit.RenderProcessGoneDetail;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.ByteArrayInputStream;
import java.io.InputStream;
import java.net.URLDecoder;
import java.util.ArrayList;
import java.util.HashMap;
import java.util.List;
import java.util.UUID;

/** Client Android de la bibliothèque : le site, avec ce qu'un navigateur ne fait pas (partage de fichiers, barres, écran allumé). */
public class MainActivity extends Activity {
    static final int VERSION = 3;                       // = versionCode
    static final int REQ_FILES = 1, REQ_STORAGE = 2;

    private FrameLayout root;
    private WebView web;
    private ProgressBar bar;
    private View offline;
    private boolean failed;
    private LoginView login;
    private String server;                              // « https://livres.exemple.fr », null tant qu'on ne s'est pas connecté
    private String next = "/";                          // page à ouvrir après la connexion
    private String lastUrl;
    private ValueCallback<Uri[]> chooser;
    private String[] pendingDownload;                   // en attente de l'autorisation (Android 9 et avant)
    private final List<Uri> shared = new ArrayList<Uri>();                       // fichiers partagés, pas encore envoyés
    private final HashMap<String, Uri> served = new HashMap<String, Uri>();      // adresses internes -> fichiers partagés

    @Override protected void onCreate(Bundle state) {
        super.onCreate(state);
        root = new FrameLayout(this);
        root.setFitsSystemWindows(true);
        setContentView(root);
        bar = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        createWeb();
        root.addView(bar, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(3), Gravity.TOP));
        bar.setVisibility(View.GONE);
        server = prefs().getString("server", null);
        if (server == null) { handle(getIntent()); showLogin(true); return; }
        if (state != null && web.restoreState(state) != null) return;
        if (!handle(getIntent())) web.loadUrl(home());
    }

    private SharedPreferences prefs() { return getSharedPreferences("connexion", MODE_PRIVATE); }
    private String home() { return server + "/"; }

    private void createWeb() {
        web = new WebView(this);
        web.setBackgroundColor(getResources().getColor(R.color.bg, getTheme()));
        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setAllowFileAccess(false);
        s.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);
        s.setBuiltInZoomControls(true);
        s.setDisplayZoomControls(false);
        s.setUseWideViewPort(true);
        s.setLoadWithOverviewMode(true);
        s.setUserAgentString(s.getUserAgentString() + " BibliothequeApp/" + VERSION);
        CookieManager.getInstance().setAcceptCookie(true);
        web.setWebViewClient(new Client());
        web.setWebChromeClient(new Chrome());
        web.setDownloadListener(new DownloadListener() {
            @Override public void onDownloadStart(String url, String ua, String disposition, String mime, long length) {
                download(url, ua, disposition, mime);
            }
        });
        root.addView(web, 0, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
    }

    /* ---------- ouverture : fichier partagé ---------- */
    @Override protected void onNewIntent(Intent i) { super.onNewIntent(i); setIntent(i); handle(i); }

    private boolean handle(Intent i) {
        if (i == null || i.getAction() == null) return false;
        if ((i.getFlags() & Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY) != 0) return false;   // déjà traité
        List<Uri> in = new ArrayList<Uri>();
        if (Intent.ACTION_SEND.equals(i.getAction())) {
            Object o = i.getParcelableExtra(Intent.EXTRA_STREAM);
            if (o instanceof Uri) in.add((Uri) o);
        } else if (Intent.ACTION_SEND_MULTIPLE.equals(i.getAction())) {
            ArrayList<Uri> l = i.getParcelableArrayListExtra(Intent.EXTRA_STREAM);
            if (l != null) in.addAll(l);
        }
        for (Uri u : in) if (u != null && "content".equals(u.getScheme())) shared.add(u);     // jamais file:// : fichiers privés
        if (shared.isEmpty()) return false;
        if (server != null) web.loadUrl(home());                                              // l'envoi part quand la bibliothèque est affichée
        return true;
    }

    /** Vrai si l'adresse est celle du serveur choisi (même protocole, même nom, même port). */
    private boolean ours(Uri u) { return server != null && u != null && server.equals(ServerLogin.origin(u.getScheme(), u.getHost(), u.getPort())); }

    /** Donne les fichiers partagés à la page, qui les ajoute comme si on les avait choisis dedans. */
    private void sendShared() {
        if (shared.isEmpty()) return;
        web.evaluateJavascript("!!window.addBooks", new ValueCallback<String>() {
            @Override public void onReceiveValue(String ok) {
                if (!"true".equals(ok) || shared.isEmpty()) return;                           // pas encore connecté : on attend
                try {
                    JSONArray list = new JSONArray();
                    for (Uri u : shared) {
                        String path = "/__partage/" + UUID.randomUUID();
                        synchronized (served) { served.put(path, u); }
                        list.put(new JSONObject().put("url", path).put("name", fileName(u)).put("type", String.valueOf(getContentResolver().getType(u))));
                    }
                    shared.clear();
                    web.evaluateJavascript("(async function(l){try{var f=[];for(const x of l){const r=await fetch(x.url);if(!r.ok)throw 0;f.push(new File([await r.blob()],x.name,{type:x.type}));}window.addBooks(f);}"
                        + "catch(e){alert('Impossible de lire le fichier partagé.');}})(" + list + ")", null);
                } catch (Exception e) { toast("Impossible de lire le fichier partagé."); }
            }
        });
    }

    private String fileName(Uri u) {
        String n = null;
        try {
            Cursor c = getContentResolver().query(u, new String[]{OpenableColumns.DISPLAY_NAME}, null, null, null);
            if (c != null) { try { if (c.moveToFirst()) n = c.getString(0); } finally { c.close(); } }
        } catch (Exception e) { /* fournisseur sans nom */ }
        if (n == null) n = u.getLastPathSegment();
        if (n == null) n = "livre";
        String t = getContentResolver().getType(u);
        if (n.lastIndexOf('.') < 0) n += "application/pdf".equals(t) ? ".pdf" : "application/epub+zip".equals(t) ? ".epub" : t != null && t.contains("markdown") ? ".md" : t != null && t.matches(".*(comicbook|cb[rz]).*") ? ".cbz" : "";
        return n;
    }

    /* ---------- pages ---------- */
    private class Client extends WebViewClient {
        @SuppressWarnings("deprecation")
        @Override public boolean shouldOverrideUrlLoading(WebView v, String url) { return outside(Uri.parse(url)); }
        // appelée par Android 7 et suivants (absente de l'API 23 utilisée pour compiler)
        public boolean shouldOverrideUrlLoading(WebView v, WebResourceRequest r) { return outside(r.getUrl()); }

        @Override public WebResourceResponse shouldInterceptRequest(WebView v, WebResourceRequest r) {
            Uri u = r.getUrl();
            if (!ours(u) || u.getPath() == null || !u.getPath().startsWith("/__partage/")) return null;
            Uri f; synchronized (served) { f = served.remove(u.getPath()); }
            try {
                InputStream in = f == null ? null : getContentResolver().openInputStream(f);
                if (in != null) return new WebResourceResponse("application/octet-stream", null, in);
            } catch (Exception e) { /* fichier illisible */ }
            return new WebResourceResponse("text/plain", "utf-8", 404, "Introuvable", new HashMap<String, String>(), new ByteArrayInputStream(new byte[0]));
        }

        @Override public void onPageStarted(WebView v, String url, Bitmap icon) {
            failed = false; lastUrl = url;
            bar.setVisibility(View.VISIBLE);
            Uri u = Uri.parse(url);
            boolean out = ours(u) && "/login.php".equals(u.getPath());                         // déconnecté : l'écran de connexion remplace la page
            if (out) next = ServerLogin.safePath(u.getQueryParameter("next"));
            showLogin(out);
            boolean reading = "/read.php".equals(u.getPath());
            if (reading) getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
            else getWindow().clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        }

        @Override public void onPageFinished(WebView v, String url) {
            bar.setVisibility(View.GONE);
            if (failed) return;
            showOffline(false);
            CookieManager.getInstance().flush();
            if (!loginShown()) tintBars();
            sendShared();
        }

        @Override public void onReceivedError(WebView v, WebResourceRequest r, WebResourceError e) {
            if (!r.isForMainFrame()) return;
            failed = true; lastUrl = r.getUrl().toString();
            showOffline(true);
        }

        @Override public void onReceivedHttpError(WebView v, WebResourceRequest r, WebResourceResponse e) {
            // 502, 521, 530… : le proxy répond, mais pas le serveur
            if (!r.isForMainFrame() || e.getStatusCode() < 502) return;
            failed = true; lastUrl = r.getUrl().toString();
            showOffline(true);
        }

        /** Mémoire insuffisante (très gros PDF) : on recrée la page au lieu de fermer l'application. */
        public boolean onRenderProcessGone(WebView v, RenderProcessGoneDetail d) {
            root.removeView(v); v.destroy();
            createWeb();
            web.loadUrl(home());
            toast("La page a été rechargée.");
            return true;
        }
    }

    /** Les liens vers d'autres sites (Wikipédia…) s'ouvrent dans le navigateur. */
    private boolean outside(Uri u) {
        if (ours(u)) return false;
        String s = u.getScheme();
        if ("https".equals(s) || "http".equals(s) || "mailto".equals(s)) {
            try { startActivity(new Intent(Intent.ACTION_VIEW, u).addCategory(Intent.CATEGORY_BROWSABLE)); }
            catch (ActivityNotFoundException e) { toast("Aucune application pour ouvrir ce lien."); }
        }
        return true;
    }

    private class Chrome extends WebChromeClient {
        @Override public void onProgressChanged(WebView v, int p) { bar.setProgress(p); if (p >= 100) bar.setVisibility(View.GONE); }

        @Override public boolean onShowFileChooser(WebView v, ValueCallback<Uri[]> cb, FileChooserParams p) {
            if (chooser != null) chooser.onReceiveValue(null);
            chooser = cb;
            Intent i = new Intent(Intent.ACTION_GET_CONTENT).addCategory(Intent.CATEGORY_OPENABLE).setType("*/*");   // beaucoup de téléphones ignorent le type .md
            i.putExtra(Intent.EXTRA_ALLOW_MULTIPLE, p.getMode() == FileChooserParams.MODE_OPEN_MULTIPLE);
            try { startActivityForResult(Intent.createChooser(i, "Choisir des livres"), REQ_FILES); }
            catch (ActivityNotFoundException e) { chooser = null; toast("Aucun gestionnaire de fichiers."); return false; }
            return true;
        }
    }

    @Override protected void onActivityResult(int req, int res, Intent data) {
        if (req != REQ_FILES || chooser == null) return;
        Uri[] out = null;
        if (res == RESULT_OK && data != null) {
            ClipData c = data.getClipData();
            if (c != null && c.getItemCount() > 0) { out = new Uri[c.getItemCount()]; for (int k = 0; k < out.length; k++) out[k] = c.getItemAt(k).getUri(); }
            else if (data.getData() != null) out = new Uri[]{data.getData()};
        }
        chooser.onReceiveValue(out);
        chooser = null;
    }

    /* ---------- téléchargements ---------- */
    private void download(String url, String ua, String disposition, String mime) {
        if (!ours(Uri.parse(url))) { outside(Uri.parse(url)); return; }                       // le cookie de session reste chez nous
        if (Build.VERSION.SDK_INT <= 28 && checkSelfPermission(Manifest.permission.WRITE_EXTERNAL_STORAGE) != PackageManager.PERMISSION_GRANTED) {
            pendingDownload = new String[]{url, ua, disposition, mime};
            requestPermissions(new String[]{Manifest.permission.WRITE_EXTERNAL_STORAGE}, REQ_STORAGE);
            return;
        }
        String name = downloadName(url, disposition, mime);
        try {
            DownloadManager.Request r = new DownloadManager.Request(Uri.parse(url));
            String cookie = CookieManager.getInstance().getCookie(url);
            if (cookie != null) r.addRequestHeader("Cookie", cookie);
            r.addRequestHeader("User-Agent", ua);
            r.setTitle(name);
            r.setMimeType(name.endsWith(".apk") ? "application/vnd.android.package-archive" : mime);
            r.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
            r.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name);
            ((DownloadManager) getSystemService(Context.DOWNLOAD_SERVICE)).enqueue(r);
            toast("Téléchargement de « " + name + " »…");
        } catch (Exception e) { toast("Téléchargement impossible."); }
    }

    static String downloadName(String url, String disposition, String mime) {
        String n = null;
        int k = disposition == null ? -1 : disposition.toLowerCase().indexOf("filename*=utf-8''");
        if (k >= 0) {
            String v = disposition.substring(k + 17); int end = v.indexOf(';'); if (end >= 0) v = v.substring(0, end);
            try { n = URLDecoder.decode(v.trim().replace("+", "%2B"), "UTF-8"); } catch (Exception e) { n = null; }
        }
        if (n == null || n.isEmpty()) n = URLUtil.guessFileName(url, disposition, mime);
        n = n.replaceAll("[\\\\/:*?\"<>|\\p{Cntrl}]+", " ").trim();
        int dot = n.lastIndexOf('.'); String ext = dot > 0 ? n.substring(dot) : "";
        String base = dot > 0 ? n.substring(0, dot) : n;
        while (base.getBytes(java.nio.charset.Charset.forName("UTF-8")).length > 180) base = base.substring(0, base.length() - 1);   // limite d'Android
        return base.trim() + ext;
    }

    @Override public void onRequestPermissionsResult(int req, String[] p, int[] g) {
        if (req != REQ_STORAGE || pendingDownload == null) return;
        String[] d = pendingDownload; pendingDownload = null;
        if (g.length > 0 && g[0] == PackageManager.PERMISSION_GRANTED) download(d[0], d[1], d[2], d[3]);
        else toast("Autorisez l'accès au stockage pour enregistrer les livres.");
    }

    /* ---------- apparence ---------- */
    /** Les barres du téléphone prennent la couleur du thème choisi dans la bibliothèque. */
    private void tintBars() {
        web.evaluateJavascript("getComputedStyle(document.documentElement).getPropertyValue('--bg').trim()", new ValueCallback<String>() {
            @Override public void onReceiveValue(String v) {
                try {
                    String h = v.replace("\"", "");
                    if (h.length() == 4) h = "#" + h.charAt(1) + h.charAt(1) + h.charAt(2) + h.charAt(2) + h.charAt(3) + h.charAt(3);
                    paintBars(Color.parseColor(h));
                } catch (Exception e) { /* couleur inattendue : on garde l'actuelle */ }
            }
        });
    }

    private void paintBars(int c) {
        boolean light = Color.red(c) * 3 + Color.green(c) * 6 + Color.blue(c) > 1400;
        View d = getWindow().getDecorView();
        int f = d.getSystemUiVisibility(), nav = 0x10;                                        // SYSTEM_UI_FLAG_LIGHT_NAVIGATION_BAR (Android 8)
        f = light ? f | View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR | nav : f & ~(View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR | nav);
        d.setSystemUiVisibility(f);
        getWindow().setStatusBarColor(c);
        root.setBackgroundColor(c);
        if (Build.VERSION.SDK_INT >= 26 || !light) getWindow().setNavigationBarColor(c);
        else getWindow().setNavigationBarColor(Color.rgb(0x1f, 0x1d, 0x1a));
    }

    /* ---------- connexion : adresse du serveur, e-mail, mot de passe ---------- */
    private boolean loginShown() { return login != null && login.getVisibility() == View.VISIBLE; }

    private void showLogin(boolean on) {
        if (!on) { if (login != null) login.setVisibility(View.GONE); return; }
        if (login == null) {
            login = new LoginView(this) {
                @Override void onConnect(String address, String email, String password) { connect(address, email, password); }
                @Override void onForgot(String address) { connect(address, null, null); }
            };
            root.addView(login, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
        }
        if (!loginShown() || login.isEmpty()) login.fill(server, prefs().getString("email", ""));
        login.setVisibility(View.VISIBLE);
        login.bringToFront();
        paintBars(getResources().getColor(R.color.bg, getTheme()));
    }

    /** Vérifie l'adresse et se connecte. Sans e-mail : ouvre seulement « Mot de passe oublié ». Le mot de passe n'est jamais enregistré. */
    private void connect(final String address, final String email, final String password) {
        login.setBusy(true);
        final String ua = web.getSettings().getUserAgentString();
        new Thread(new Runnable() {
            @Override public void run() {
                final ServerLogin.Result r = ServerLogin.connect(address, email, password, ua);
                runOnUiThread(new Runnable() { @Override public void run() { if (!isDestroyed()) connected(r, email); } });
            }
        }).start();
    }

    private void connected(final ServerLogin.Result r, String email) {
        login.setBusy(false);
        if (r.error != null) { login.showError(r.error); return; }
        final CookieManager cm = CookieManager.getInstance();
        final String page = r.path != null ? r.path : email == null ? "/forgot.php" : next;
        final boolean moved = !r.origin.equals(server);
        server = r.origin;
        SharedPreferences.Editor ed = prefs().edit().putString("server", server);
        if (email != null) ed.putString("email", email.trim());
        ed.apply();
        next = "/";
        login.clearPassword();
        final Runnable open = new Runnable() {
            @Override public void run() {
                if (r.cookie != null) cm.setCookie(server, r.cookie);
                cm.flush();
                web.loadUrl(server + page);
            }
        };
        if (!moved) { open.run(); return; }
        web.clearHistory();
        cm.removeAllCookies(new ValueCallback<Boolean>() { @Override public void onReceiveValue(Boolean b) { open.run(); } });
    }

    private void showOffline(boolean on) {
        if (offline == null) {
            if (!on) return;
            LinearLayout l = new LinearLayout(this);
            l.setOrientation(LinearLayout.VERTICAL); l.setGravity(Gravity.CENTER); l.setPadding(dp(32), dp(32), dp(32), dp(32));
            l.setBackgroundColor(getResources().getColor(R.color.bg, getTheme()));
            l.setClickable(true);
            int ink = getResources().getColor(R.color.ink, getTheme());
            TextView t = new TextView(this); t.setText(R.string.offline_title); t.setTextSize(22); t.setTextColor(ink); t.setGravity(Gravity.CENTER);
            TextView m = new TextView(this); m.setText(R.string.offline_text); m.setTextSize(16); m.setTextColor(ink); m.setGravity(Gravity.CENTER); m.setPadding(0, dp(12), 0, dp(24));
            Button b = new Button(this); b.setText(R.string.retry);
            b.setOnClickListener(new View.OnClickListener() { @Override public void onClick(View v) { web.loadUrl(lastUrl != null ? lastUrl : home()); } });
            l.addView(t); l.addView(m);
            l.addView(b, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT));
            Button c = new Button(this, null, android.R.attr.borderlessButtonStyle); c.setText(R.string.change_server);
            c.setOnClickListener(new View.OnClickListener() { @Override public void onClick(View v) { showLogin(true); } });
            l.addView(c, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT));
            offline = l;
            root.addView(l, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
        }
        offline.setVisibility(on ? View.VISIBLE : View.GONE);
    }

    /* ---------- cycle de vie ---------- */
    @Override public void onBackPressed() {
        if (loginShown()) { moveTaskToBack(true); return; }
        String p = Uri.parse(String.valueOf(web.getUrl())).getPath();
        if (web.canGoBack() && !"/".equals(p) && !"/login.php".equals(p)) web.goBack();
        else moveTaskToBack(true);
    }
    @Override protected void onSaveInstanceState(Bundle b) { super.onSaveInstanceState(b); web.saveState(b); }
    // onPause de la WebView : la page reçoit « visibilitychange » et enregistre la position de lecture
    @Override protected void onPause() { web.onPause(); CookieManager.getInstance().flush(); super.onPause(); }
    @Override protected void onResume() { super.onResume(); web.onResume(); }
    @Override protected void onDestroy() { root.removeAllViews(); web.destroy(); super.onDestroy(); }

    private int dp(int v) { return Math.round(v * getResources().getDisplayMetrics().density); }
    private void toast(String s) { Toast.makeText(this, s, Toast.LENGTH_LONG).show(); }
}
