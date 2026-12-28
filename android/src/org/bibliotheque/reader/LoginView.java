package org.bibliotheque.reader;

import android.content.Context;
import android.text.InputType;
import android.view.Gravity;
import android.view.KeyEvent;
import android.view.View;
import android.view.ViewGroup;
import android.view.inputmethod.EditorInfo;
import android.view.inputmethod.InputMethodManager;
import android.widget.Button;
import android.widget.EditText;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;

/** Écran de connexion : adresse du serveur, e-mail et mot de passe. */
abstract class LoginView extends ScrollView {
    private final EditText server, email, password;
    private final TextView error;
    private final Button connect, forgot;
    private final int ink;

    abstract void onConnect(String address, String email, String password);
    abstract void onForgot(String address);

    LoginView(Context c) {
        super(c);
        ink = c.getResources().getColor(R.color.ink, c.getTheme());
        setBackgroundColor(c.getResources().getColor(R.color.bg, c.getTheme()));
        setFillViewport(true);
        setClickable(true);
        LinearLayout l = new LinearLayout(c);
        l.setOrientation(LinearLayout.VERTICAL);
        l.setGravity(Gravity.CENTER_VERTICAL);
        l.setPadding(dp(28), dp(32), dp(28), dp(32));

        TextView title = label(R.string.app_name, 28, 0);
        title.setTypeface(android.graphics.Typeface.SERIF);
        l.addView(title);
        l.addView(label(R.string.login_text, 16, 6));
        error = label(0, 16, 18);
        error.setTextColor(c.getResources().getColor(R.color.error, c.getTheme()));
        error.setAccessibilityLiveRegion(View.ACCESSIBILITY_LIVE_REGION_POLITE);
        error.setVisibility(GONE);
        l.addView(error);

        server = field(l, R.string.login_server, InputType.TYPE_TEXT_VARIATION_URI, null);
        server.setHint(R.string.login_server_hint);
        email = field(l, R.string.login_email, InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS, "emailAddress");
        password = field(l, R.string.login_password, InputType.TYPE_TEXT_VARIATION_PASSWORD, "password");
        password.setImeOptions(EditorInfo.IME_ACTION_GO);
        password.setOnEditorActionListener(new TextView.OnEditorActionListener() {
            @Override public boolean onEditorAction(TextView v, int action, KeyEvent e) {
                if (action != EditorInfo.IME_ACTION_GO) return false;
                submit();
                return true;
            }
        });

        connect = new Button(c, null, 0, android.R.style.Widget_Material_Button_Colored);
        connect.setText(R.string.login_connect);
        connect.setOnClickListener(new OnClickListener() { @Override public void onClick(View v) { submit(); } });
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(56));
        p.topMargin = dp(24);
        l.addView(connect, p);
        forgot = new Button(c, null, android.R.attr.borderlessButtonStyle);
        forgot.setText(R.string.login_forgot);
        forgot.setAllCaps(false);
        forgot.setOnClickListener(new OnClickListener() {
            @Override public void onClick(View v) {
                if (text(server).isEmpty()) { showError(getResources().getString(R.string.login_missing_server)); server.requestFocus(); return; }
                start(); onForgot(text(server));
            }
        });
        l.addView(forgot, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(48)));

        // sur tablette, le formulaire reste étroit et centré
        int max = dp(460), w = c.getResources().getDisplayMetrics().widthPixels;
        addView(l, new FrameLayout.LayoutParams(w > max ? max : ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT, Gravity.CENTER_HORIZONTAL));
    }

    private void submit() {
        if (!connect.isEnabled()) return;
        if (text(server).isEmpty() || text(email).isEmpty() || password.length() == 0) { showError(getResources().getString(R.string.login_missing)); return; }
        start();
        onConnect(text(server), text(email), password.getText().toString());
    }

    private void start() {
        error.setVisibility(GONE);
        ((InputMethodManager) getContext().getSystemService(Context.INPUT_METHOD_SERVICE)).hideSoftInputFromWindow(getWindowToken(), 0);
    }

    boolean isEmpty() { return text(server).isEmpty() && text(email).isEmpty(); }
    void fill(String address, String mail) {
        server.setText(address == null ? "" : address.startsWith("https://") ? address.substring(8) : address);
        email.setText(mail);
        clearPassword();
        error.setVisibility(GONE);
    }
    void clearPassword() { password.setText(""); }
    void showError(String s) { error.setText(s); error.setVisibility(VISIBLE); fullScroll(FOCUS_UP); }
    void setBusy(boolean on) {
        connect.setEnabled(!on); forgot.setEnabled(!on);
        connect.setText(on ? R.string.login_busy : R.string.login_connect);
    }

    private static String text(EditText e) { return e.getText().toString().trim(); }

    private TextView label(int text, int size, int top) {
        TextView t = new TextView(getContext());
        if (text != 0) t.setText(text);
        t.setTextSize(size); t.setTextColor(ink); t.setPadding(0, dp(top), 0, 0);
        return t;
    }

    private EditText field(LinearLayout l, int name, int variation, String autofill) {
        TextView t = label(name, 14, 20);
        EditText e = new EditText(getContext());
        e.setId(View.generateViewId());
        e.setInputType(InputType.TYPE_CLASS_TEXT | variation);
        e.setSingleLine(true);
        if (variation == InputType.TYPE_TEXT_VARIATION_PASSWORD) e.setTransformationMethod(android.text.method.PasswordTransformationMethod.getInstance());
        e.setImeOptions(EditorInfo.IME_ACTION_NEXT);
        e.setTextSize(17); e.setTextColor(ink); e.setMinHeight(dp(48));
        // gestionnaires de mots de passe : Android 8 et suivants (absent de l'API 23 utilisée pour compiler)
        if (autofill != null) try { View.class.getMethod("setAutofillHints", String[].class).invoke(e, (Object) new String[]{autofill}); } catch (Exception x) { /* Android 7 */ }
        t.setLabelFor(e.getId());
        l.addView(t);
        l.addView(e, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT));
        return e;
    }

    private int dp(int v) { return Math.round(v * getResources().getDisplayMetrics().density); }
}
