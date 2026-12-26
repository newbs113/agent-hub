package com.agenthub.app;

import android.app.*;
import android.content.*;
import android.content.res.Configuration;
import android.database.Cursor;
import android.graphics.*;
import android.graphics.drawable.*;
import android.media.MediaPlayer;
import android.net.Uri;
import android.os.*;
import android.provider.*;
import android.text.*;
import android.util.LruCache;
import android.util.TypedValue;
import android.view.*;
import android.widget.*;
import java.io.*;
import java.net.*;
import javax.net.ssl.HttpsURLConnection;
import java.text.SimpleDateFormat;
import java.util.*;
import org.json.*;
import android.security.keystore.*;
import android.util.Base64;
import java.security.KeyStore;
import java.security.MessageDigest;
import java.security.SecureRandom;
import javax.crypto.*;
import javax.crypto.spec.GCMParameterSpec;

public class MainActivity extends Activity {
    static final String APP_VERSION = "v1.7.8";
    static final String[] PROVIDERS = {"Muse", "Claude", "Gemini", "ChatGPT", "Grok", "DeepSeek"};
    static final String[] COMPANIES = {"Meta", "Anthropic", "Google", "OpenAI", "xAI", "DeepSeek"};
    static final int[] MEDIA_PALETTE = {0xFF009B8D, 0xFFE55D5D, 0xFF4D88FF, 0xFFF2B441, 0xFF9366F9, 0xFF4CC970};

    boolean light = false;
    String tab = "Hub", screen = "main", param = "", param2 = "", param3 = "", backTo = "main";
    int paramSid = 0; // v1.6.7: space identity is server id, name is display only
    FrameLayout root;
    FrameLayout appContainer; // v1.6.9: ONE container, setContentView once
    boolean destroyed = false;
    LinearLayout topBar, content, bottomDock;
    ScrollView scrollView;
    SharedPreferences prefs;
    SharedPreferences rawPrefs;
    Typeface fontReg, fontMed, fontSemi, fontBold;
    Handler handler = new Handler(Looper.getMainLooper());
    int buildGen = 0; // v1.6.8 ghost guard: async UI work is gen-bound

    Map<String, String> form = new HashMap<>();
    Map<String, Integer> formPos = new HashMap<>();
    String pickedUri = "", pickedName = "", spacePhotoUri = "", spacePhotoName = "", workflowName = "";
    String pendingToast = "", replyTo = "", replySender = "", forwardMsg = "";
    String lastAddedName = "", lastAddedCat = "Muse", lastAddedModel = "";
    String lastAddedUsage = "—", lastAddedSub = "—";

    boolean addOpen = false, appearanceOpen = true, viewPopupOpen = false;
    String selectedProvider = "Muse", mediaView = "Grid", discoverFilter = "All", discoverView = "Grid";
    String projFilter = "All", projTab = "Overview", addVis = "Private", projVis = "Private", spaceVis = "Private";
    String hubQuery = "", spaceQuery = "", mediaQuery = "", projQuery = "", discQuery = "";

    Set<String> collapsed = new HashSet<>(), acctCollapsed = new HashSet<>();
    Set<String> checkedAgents = new LinkedHashSet<>();
    Set<String> forwardSel = new LinkedHashSet<>();
    List<String> mediaTags = new ArrayList<>();
    int selectedMsg = -1;
    MediaPlayer player = null;
    LruCache<String, Bitmap> thumbCache = new LruCache<>(32);

    int teal = 0xFF00D8C8;
    int red = 0xFFFF4D5E;

    int bg() { return light ? 0xFFF2F6FC : 0xFF080912; }
    int fg() { return light ? 0xFF0F172A : 0xFFFFFFFF; }
    int muted() { return light ? 0xFF5B6B82 : 0xFF9496A6; }
    int card() { return light ? 0xF2FFFFFF : 0xE6181924; }
    int card2() { return light ? 0xFFFFFFFF : 0xFF232432; }
    int fieldBg() { return light ? 0xFFFFFFFF : 0xFF21222D; }
    int borderCol() { return light ? 0x260F172A : 0x24FFFFFF; }
    int lineCol() { return light ? 0x1A0F172A : 0x1FFFFFFF; }
    int tealText() { return light ? 0xFF008F82 : 0xFF00D8C8; }

    int dp(float v) { return Math.round(v * getResources().getDisplayMetrics().density); }

    Typeface tf(int weight) {
        if (weight >= 700) return fontBold != null ? fontBold : Typeface.DEFAULT_BOLD;
        if (weight >= 600) return fontSemi != null ? fontSemi : (fontBold != null ? fontBold : Typeface.DEFAULT_BOLD);
        if (weight >= 500) return fontMed != null ? fontMed : (fontReg != null ? fontReg : Typeface.DEFAULT);
        return fontReg != null ? fontReg : Typeface.DEFAULT;
    }

    GradientDrawable shape(int c, float r) {
        GradientDrawable g = new GradientDrawable();
        g.setColor(c);
        g.setCornerRadius(dp(r));
        g.setStroke(Math.max(1, dp(0.9f)), borderCol());
        return g;
    }

    GradientDrawable shapeFlat(int c, float r) {
        GradientDrawable g = new GradientDrawable();
        g.setColor(c);
        g.setCornerRadius(dp(r));
        return g;
    }

    GradientDrawable shapeStroke(int c, float r, int stroke, float strokeDp) {
        GradientDrawable g = new GradientDrawable();
        g.setColor(c);
        g.setCornerRadius(dp(r));
        g.setStroke(Math.max(1, dp(strokeDp)), stroke);
        return g;
    }

    GradientDrawable oval(int c) {
        GradientDrawable g = new GradientDrawable();
        g.setShape(GradientDrawable.OVAL);
        g.setColor(c);
        return g;
    }

    GradientDrawable ovalStroke(int c, int stroke, float strokeDp) {
        GradientDrawable g = new GradientDrawable();
        g.setShape(GradientDrawable.OVAL);
        g.setColor(c);
        g.setStroke(Math.max(1, dp(strokeDp)), stroke);
        return g;
    }

    void clipOval(View v) {
        v.setOutlineProvider(new ViewOutlineProvider() {
            @Override public void getOutline(View view, Outline outline) {
                outline.setOval(0, 0, view.getWidth(), view.getHeight());
            }
        });
        v.setClipToOutline(true);
    }

    void clipRound(View v, final float radiusDp) {
        v.setOutlineProvider(new ViewOutlineProvider() {
            @Override public void getOutline(View view, Outline outline) {
                outline.setRoundRect(0, 0, view.getWidth(), view.getHeight(), dp(radiusDp));
            }
        });
        v.setClipToOutline(true);
    }

    Bitmap loadThumb(String uriStr, int targetPx) {
        if (uriStr == null || uriStr.isEmpty()) return null;
        String key = uriStr + "@" + targetPx;
        Bitmap cached = thumbCache.get(key);
        if (cached != null && !cached.isRecycled()) return cached;
        try {
            Uri uri = Uri.parse(uriStr);
            BitmapFactory.Options opts = new BitmapFactory.Options();
            opts.inJustDecodeBounds = true;
            try (InputStream is = getContentResolver().openInputStream(uri)) {
                if (is == null) return null;
                BitmapFactory.decodeStream(is, null, opts);
            }
            if (opts.outWidth <= 0 || opts.outHeight <= 0) return null;
            int sample = 1;
            while (opts.outWidth / (sample * 2) >= targetPx && opts.outHeight / (sample * 2) >= targetPx) {
                sample *= 2;
            }
            BitmapFactory.Options dOpts = new BitmapFactory.Options();
            dOpts.inSampleSize = sample;
            try (InputStream is2 = getContentResolver().openInputStream(uri)) {
                if (is2 == null) return null;
                Bitmap bmp = BitmapFactory.decodeStream(is2, null, dOpts);
                if (bmp != null) thumbCache.put(key, bmp);
                return bmp;
            }
        } catch (Exception e) {
            return null;
        }
    }

    // v1.6.1: Discover thumbnails come from server storage URLs.
    // Async + cached; palette/icon stays only as loading/failure fallback.
    String discoverMediaUrl(String detail) {
        // v1.6.2: direct /storage/ URLs are denied server-side; files
        // stream via api.php?action=file (Public open, Private owner).
        if (detail == null) return "";
        String u = detail.split("\\|", -1)[0].trim();
        if (u.startsWith("https://agent-hub.biz.id/storage/"))
            u = u.substring("https://agent-hub.biz.id/".length());
        if (!u.startsWith("storage/")) return "";
        try {
            return "https://agent-hub.biz.id/api.php?action=file&path="
                    + java.net.URLEncoder.encode(u, "UTF-8");
        } catch (Exception e) { return ""; }
    }
    void loadRemoteThumb(final ImageView iv, final View fallback, String url) {
        if (url == null || url.isEmpty()) return;
        iv.setTag(url);
        Bitmap cached = thumbCache.get(url + "@remote");
        if (cached != null && !cached.isRecycled()) {
            iv.setImageBitmap(cached);
            if (fallback != null) fallback.setVisibility(View.GONE);
            return;
        }
        final String tok = sessionToken();
        final int ep = sessionEpoch;
        new Thread(() -> {
            Bitmap bmp = null;
            try {
                HttpsURLConnection c = (HttpsURLConnection) new URL(url).openConnection();
                if (!tok.isEmpty()) c.setRequestProperty("Authorization", "Bearer " + tok);
                c.setConnectTimeout(8000); c.setReadTimeout(8000);
                try (InputStream is = c.getInputStream();
                     ByteArrayOutputStream bos = new ByteArrayOutputStream()) {
                    byte[] buf = new byte[8192]; int n;
                    while ((n = is.read(buf)) > 0) {
                        bos.write(buf, 0, n);
                        if (bos.size() > 8 * 1024 * 1024) break;
                    }
                    byte[] data = bos.toByteArray();
                    BitmapFactory.Options o = new BitmapFactory.Options();
                    o.inJustDecodeBounds = true;
                    BitmapFactory.decodeByteArray(data, 0, data.length, o);
                    int sample = 1;
                    while (o.outWidth / (sample * 2) >= 320 && o.outHeight / (sample * 2) >= 320) sample *= 2;
                    BitmapFactory.Options d = new BitmapFactory.Options();
                    d.inSampleSize = sample;
                    bmp = BitmapFactory.decodeByteArray(data, 0, data.length, d);
                }
            } catch (Exception ignored) {}
            if (bmp == null) return;
            final Bitmap fb = bmp;
            runOnUiThread(() -> {
                if (ep != sessionEpoch) return;
                thumbCache.put(url + "@remote", fb);
                if (!url.equals(iv.getTag())) return;
                if (!iv.isAttachedToWindow()) return; // old screen, cache only
                iv.setImageBitmap(fb);
                if (fallback != null) fallback.setVisibility(View.GONE);
            });
        }).start();
    }

    GradientDrawable gradBtn(float r) {
        GradientDrawable g = new GradientDrawable(GradientDrawable.Orientation.LEFT_RIGHT,
                new int[]{0xFF14E0C8, 0xFF00A2E0});
        g.setCornerRadius(dp(r));
        return g;
    }

    TextView tv(String s, float sizeDp, int color, int weight) {
        TextView t = new TextView(this);
        t.setText(s);
        t.setTextSize(TypedValue.COMPLEX_UNIT_DIP, sizeDp);
        t.setTextColor(color);
        t.setTypeface(tf(weight));
        t.setIncludeFontPadding(false);
        return t;
    }

    TextView tv(String s, float sizeDp, int color, boolean bold) {
        return tv(s, sizeDp, color, bold ? 700 : 400);
    }

    ImageView iconView(Drawable d, int sizeDp) {
        ImageView iv = new ImageView(this);
        iv.setImageDrawable(d);
        iv.setScaleType(ImageView.ScaleType.FIT_CENTER);
        return iv;
    }

    LinearLayout col() {
        LinearLayout l = new LinearLayout(this);
        l.setOrientation(LinearLayout.VERTICAL);
        return l;
    }

    LinearLayout row() {
        LinearLayout l = new LinearLayout(this);
        l.setOrientation(LinearLayout.HORIZONTAL);
        l.setGravity(Gravity.CENTER_VERTICAL);
        return l;
    }

    void add(ViewGroup parent, View v, int w, int h, float ml, float mt, float mr, float mb) {
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(w < 0 ? w : dp(w), h < 0 ? h : dp(h));
        p.setMargins(dp(ml), dp(mt), dp(mr), dp(mb));
        parent.addView(v, p);
    }

    void spacer(LinearLayout parent) {
        View sp = new View(this);
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, 1);
        p.weight = 1;
        parent.addView(sp, p);
    }

    void weight(LinearLayout parent, View v) {
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, -2);
        p.weight = 1;
        parent.addView(v, p);
    }

    String clean(String s) {
        return s == null ? "" : s.replace("|", " ").replace("\n", " ").trim();
    }

    int colorFor(String s) {
        if (s == null) return 0xFF2563EB;
        switch (s) {
            case "Omega": case "Main Space": return 0xFF3B82F6;
            case "Alpha": case "Review": return 0xFFEF4444;
            case "Beta": case "Project Alpha": case "design-gemini": return 0xFF0EA5E9;
            case "Gamma": case "Miu & Mio": case "gpt-1": return 0xFF22C55E;
            case "dev-claude": return 0xFFF97316;
            case "claude-2": return 0xFFEC4899;
            case "gpt-2": return 0xFF34D399;
            case "gemini-2": return 0xFF60A5FA;
            case "Agent Hub": case "Content Engine": return 0xFF00C4B4;
            case "Shop Assistant": return 0xFFF59E0B;
            case "UMKM Service": case "Video Factory": return 0xFF8B5CF6;
            case "Study Buddy": return 0xFF34D399;
        }
        int[] c = {0xFF3B82F6, 0xFFF97316, 0xFFEC4899, 0xFF00B8A9, 0xFF8B5CF6, 0xFF22C55E, 0xFF0EA5E9};
        return c[Math.abs(s.hashCode()) % c.length];
    }

    String defaultModelFor(String provider, String name) {
        switch (provider) {
            case "Claude": return "Opus 5.5";
            case "Gemini": return "Neon";
            case "Muse": return "Muse Spark";
            case "ChatGPT": return "GPT-5";
            case "Grok": return "Grok 3";
            case "DeepSeek": return "DeepSeek R1";
            default: return "—";
        }
    }

    String defaultDurFor(String name) { return ""; }

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        installCrashHandler();
        // v1.6.6: no window enter/exit animation. Returning from the
        // OAuth tab / switching screens blended old+new frames
        // (titles/cards ghosting over each other in Joe's video).
        if (getWindow() != null) {
            getWindow().setWindowAnimations(0);
            // v1.6.8: opaque window background. A translucent/default
            // window let the previous frame smear under the new screen
            // on Joe's device (ghost titles/cards on every transition).
            getWindow().setBackgroundDrawable(new ColorDrawable(0xFF080912));
        }
        rawPrefs = getSharedPreferences("agenthub", 0);
        // v1.7.8: active account partition encrypted at rest (AES-GCM
        // AndroidKeyStore, AAD per key) via a transparent wrapper.
        // Snapshot non-aktif sudah terenkripsi sejak v1.6.7; partisi
        // aktif tidak lagi plaintext di shared_prefs.
        prefs = new EncPrefs(rawPrefs);
        migrateActiveEncryption();
        migrateTemplates141();
        migrateTemplates142();
        migrateTemplates152();
        migrate155();
        migrateDeleted153();
        migrate156();
        migrate160();
        migrate163();
        migrate167();
        migrate168();
        try { fontReg = Typeface.createFromAsset(getAssets(), "PlusJakartaSans-Regular.ttf"); } catch (Exception e) { fontReg = null; }
        try { fontMed = Typeface.createFromAsset(getAssets(), "PlusJakartaSans-Medium.ttf"); } catch (Exception e) { fontMed = fontReg; }
        try { fontSemi = Typeface.createFromAsset(getAssets(), "PlusJakartaSans-SemiBold.ttf"); } catch (Exception e) { fontSemi = fontBold; }
        try { fontBold = Typeface.createFromAsset(getAssets(), "PlusJakartaSans-Bold.ttf"); } catch (Exception e) { fontBold = null; }
        if (fontSemi == null) fontSemi = fontBold;

        String mode = prefs.getString("themeMode", prefs.contains("light") ? (prefs.getBoolean("light", false) ? "light" : "dark") : "dark");
        light = "light".equals(mode) || ("system".equals(mode) && (getResources().getConfiguration().uiMode & Configuration.UI_MODE_NIGHT_MASK) != Configuration.UI_MODE_NIGHT_YES);
        mediaView = prefs.getString("mediaView", "Grid");
        discoverView = prefs.getString("discoverView", "Grid");
        handleDeepLink(getIntent());
        // v1.6.9 ghost root fix: one container for the activity's
        // whole life; build() swaps its single child, never calls
        // setContentView again (old roots smeared under new screens).
        appContainer = new FrameLayout(this);
        appContainer.setBackgroundColor(0xFF080912);
        setContentView(appContainer);
        overridePendingTransition(0, 0);
        build();
        syncFromServer(false);
    }

    @Override
    protected void onResume() {
        super.onResume();
        // v1.7.5 ghost: returning from OAuth Custom Tab / picker must
        // not blend the previous window frame over the current screen.
        overridePendingTransition(0, 0);
        if (appContainer != null) {
            // v1.7.6 ghost: force a full repaint of the single child
            // after Custom Tab return, no rebuild, no blend.
            appContainer.invalidate();
            if (root != null) root.invalidate();
            appContainer.postInvalidate();
        }
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        overridePendingTransition(0, 0);
        if (handleDeepLink(intent)) build();
    }

    boolean handleDeepLink(Intent intent) {
        if (intent == null || intent.getData() == null) return false;
        Uri u = intent.getData();
        if (!"agenthub".equals(u.getScheme()) || !"login".equals(u.getHost())) return false;
        // v1.6.7 P0-1: only code+state. A token in the query is the
        // legacy session-fixation vector: reject, store nothing, no sync.
        String code = u.getQueryParameter("code");
        String state = u.getQueryParameter("state");
        String p = u.getQueryParameter("provider");
        if (u.getQueryParameter("token") != null || code == null || code.isEmpty()
                || state == null || state.isEmpty()) {
            toastNow("Login link expired, sign in again", Toast.LENGTH_LONG);
            screen = "main";
            return true;
        }
        JSONObject pending = consumePendingAuth(state);
        if (pending == null) {
            toastNow("Login link expired, sign in again", Toast.LENGTH_LONG);
            screen = "main";
            return true;
        }
        if (p != null && !p.isEmpty()) lastAddedCat = p;
        lastAddedModel = "\u2014";
        exchangeHandoff(code, pending.optString("verifier"), lastAddedCat);
        return true;
    }
    String b64url(byte[] b) {
        return Base64.encodeToString(b, Base64.URL_SAFE | Base64.NO_WRAP | Base64.NO_PADDING);
    }
    String randB64(int bytes) {
        byte[] b = new byte[bytes]; new SecureRandom().nextBytes(b); return b64url(b);
    }
    // Pending auth (state+PKCE verifier) encrypted at rest, 10 min TTL,
    // consumed (deleted) before exchange so a replayed link finds nothing.
    // v1.7.6: synchronous commit + honest result. A failed store
    // must abort the sign-in, never open OAuth without pendingAuth
    // (callback then cannot return to Hub).
    boolean storePendingAuth(String state, String verifier) {
        try {
            JSONObject o = new JSONObject();
            o.put("state", state); o.put("verifier", verifier);
            o.put("exp", System.currentTimeMillis() + 10 * 60 * 1000L);
            return prefs.edit().putString("pendingAuthEnc",
                    encryptText("agenthub_session", "pendingAuth", o.toString())).commit();
        } catch (Exception e) { return false; }
    }
    JSONObject consumePendingAuth(String state) {
        String enc = prefs.getString("pendingAuthEnc", "");
        prefs.edit().remove("pendingAuthEnc").commit(); // one-time, win or lose, sync
        if (enc.isEmpty()) return null;
        try {
            JSONObject o = new JSONObject(decryptText("agenthub_session", "pendingAuth", enc));
            if (o.optLong("exp") < System.currentTimeMillis()) return null;
            String want = o.optString("state");
            if (!MessageDigest.isEqual(want.getBytes("UTF-8"), state.getBytes("UTF-8"))) return null;
            if (o.optString("verifier").length() < 32) return null;
            return o;
        } catch (Exception e) { return null; }
    }
    String beginOAuth(String u) {
        // Attach state + PKCE S256 to app sign-in connect URLs only.
        if (!u.contains("?app=1")) return u;
        try {
            String state = randB64(32), verifier = randB64(32);
            String challenge = b64url(MessageDigest.getInstance("SHA-256")
                    .digest(verifier.getBytes("UTF-8")));
            if (!storePendingAuth(state, verifier)) return "";
            return u + "&auth_state=" + Uri.encode(state)
                    + "&code_challenge=" + Uri.encode(challenge)
                    + "&code_challenge_method=S256";
        } catch (Exception e) { return ""; }
    }

    // ===== v1.5.0 native server session (visual/feature locked, data path only) =====
    boolean applyingSync = false;
    int sessionEpoch = 0;
    interface ApiCb { void done(JSONObject o); }

    SecretKey keyFor(String alias) throws Exception {
        KeyStore ks = KeyStore.getInstance("AndroidKeyStore"); ks.load(null);
        if (!ks.containsAlias(alias)) {
            KeyGenerator g = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore");
            g.init(new KeyGenParameterSpec.Builder(alias,
                    KeyProperties.PURPOSE_ENCRYPT | KeyProperties.PURPOSE_DECRYPT)
                    .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                    .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).build());
            return g.generateKey();
        }
        return (SecretKey) ks.getKey(alias, null);
    }
    SecretKey sessionKey() throws Exception { return keyFor("agenthub_session"); }
    String encryptText(String alias, String aad, String plain) throws Exception {
        Cipher c = Cipher.getInstance("AES/GCM/NoPadding");
        c.init(Cipher.ENCRYPT_MODE, keyFor(alias));
        if (aad != null) c.updateAAD(aad.getBytes("UTF-8"));
        return "enc1:" + Base64.encodeToString(c.getIV(), Base64.NO_WRAP) + ":" +
                Base64.encodeToString(c.doFinal(plain.getBytes("UTF-8")), Base64.NO_WRAP);
    }
    String decryptText(String alias, String aad, String enc) throws Exception {
        String[] a = enc.split(":", 3);
        if (a.length != 3 || !"enc1".equals(a[0])) throw new Exception("bad enc");
        Cipher c = Cipher.getInstance("AES/GCM/NoPadding");
        c.init(Cipher.DECRYPT_MODE, keyFor(alias),
                new GCMParameterSpec(128, Base64.decode(a[1], Base64.NO_WRAP)));
        if (aad != null) c.updateAAD(aad.getBytes("UTF-8"));
        return new String(c.doFinal(Base64.decode(a[2], Base64.NO_WRAP)), "UTF-8");
    }
    void storeSessionToken(String tok) {
        sessionEpoch++;
        try {
            // Legacy format iv:ct (no prefix/AAD) kept for session token
            // so an in-place upgrade never strands a live session.
            Cipher c = Cipher.getInstance("AES/GCM/NoPadding");
            c.init(Cipher.ENCRYPT_MODE, sessionKey());
            String enc = Base64.encodeToString(c.getIV(), Base64.NO_WRAP) + ":" +
                    Base64.encodeToString(c.doFinal(tok.getBytes("UTF-8")), Base64.NO_WRAP);
            prefs.edit().putString("sessionTokenEnc", enc).apply();
        } catch (Exception e) { /* never fall back to plaintext */ }
    }
    String sessionToken() {
        String enc = prefs.getString("sessionTokenEnc", "");
        if (enc.isEmpty() || !enc.contains(":")) return "";
        try {
            String[] a = enc.split(":", 2);
            Cipher c = Cipher.getInstance("AES/GCM/NoPadding");
            c.init(Cipher.DECRYPT_MODE, sessionKey(),
                    new GCMParameterSpec(128, Base64.decode(a[0], Base64.NO_WRAP)));
            return new String(c.doFinal(Base64.decode(a[1], Base64.NO_WRAP)), "UTF-8");
        } catch (Exception e) { return ""; }
    }
    void clearSession() {
        sessionEpoch++;
        prefs.edit().remove("sessionTokenEnc").remove("sessionProvider").apply();
    }
    // v1.7.2: GitHub Connected binds to the native session created
    // by explicit GitHub Connect (hash only). Agent login = new
    // session = bind mismatch = Not connected, always.
    String sessionBind() {
        String t = sessionToken();
        if (t.isEmpty()) return "";
        try {
            byte[] h = MessageDigest.getInstance("SHA-256").digest(t.getBytes("UTF-8"));
            StringBuilder sb = new StringBuilder();
            for (int i = 0; i < 12; i++) sb.append(String.format("%02x", h[i]));
            return sb.toString();
        } catch (Exception e) { return ""; }
    }
    boolean githubExplicitHere() {
        String b = sessionBind();
        return !b.isEmpty() && b.equals(prefs.getString("githubBind", ""));
    }
    void clearGithubLocal() {
        prefs.edit().putBoolean("githubConnected", false)
                .remove("githubUser").remove("githubBind").apply();
    }
    void api(String method, String action, JSONObject body, ApiCb cb) {
        final String tok = sessionToken();
        final int ep = sessionEpoch;
        final boolean isExchange = "exchange".equals(action);
        final boolean isLogout = "logout".equals(action);
        new Thread(() -> {
            JSONObject out = null;
            try {
                HttpsURLConnection c = (HttpsURLConnection) new URL(
                        "https://agent-hub.biz.id/api.php?action=" + action).openConnection();
                c.setConnectTimeout(8000); c.setReadTimeout(8000);
                c.setRequestMethod(method);
                if (!isExchange && !tok.isEmpty()) c.setRequestProperty("Authorization", "Bearer " + tok);
                if (body != null) {
                    c.setDoOutput(true);
                    c.setRequestProperty("Content-Type", "application/json");
                    OutputStream os = c.getOutputStream();
                    os.write(body.toString().getBytes("UTF-8")); os.close();
                }
                InputStream is = c.getResponseCode() < 400 ? c.getInputStream() : c.getErrorStream();
                if (is != null) {
                    BufferedReader r = new BufferedReader(new InputStreamReader(is, "UTF-8"));
                    StringBuilder sb = new StringBuilder(); String line;
                    while ((line = r.readLine()) != null) sb.append(line);
                    if (sb.length() > 0) out = new JSONObject(sb.toString());
                    if (c.getResponseCode() >= 400) out = null;
                }
            } catch (Exception ignored) {}
            final JSONObject fo = out;
            runOnUiThread(() -> {
                if (destroyed) return;
                if (!isExchange && !isLogout && ep != sessionEpoch) return;
                cb.done(fo);
            });
        }).start();
    }
    interface UploadCb { void done(JSONObject o, String err); }
    boolean uploadingPending = false;
    boolean legacyDeleteToastShown = false;
    /** v1.5.7: real binary upload. Add Media Save used to store only a
     *  local content:// uri; v1.5.6 rightly stopped pushing that record,
     *  so Public media never reached server storage / Discover. Now the
     *  file itself goes multipart to action=upload (Bearer session) and
     *  the returned storage/ detail is what gets saved locally. */
    void uploadMediaFile(String name, String uriStr, String vis, String desc,
                         String tags, String proj, String space, UploadCb cb) {
        final String tok = sessionToken();
        final int ep = sessionEpoch;
        final String acct = activeAccount();
        new Thread(() -> {
            JSONObject out = null; String err = "Upload failed";
            try {
                Uri uri = Uri.parse(uriStr);
                // v1.5.8: read bytes first, send fixed Content-Length.
                // Chunked streaming (v1.5.7) is rejected intermittently
                // by shared-hosting front ends (LiteSpeed/ModSecurity):
                // first upload landed, the next died with no $_FILES.
                java.io.ByteArrayOutputStream data = new java.io.ByteArrayOutputStream();
                try (InputStream is = getContentResolver().openInputStream(uri)) {
                    if (is == null) throw new Exception("Cannot read file");
                    byte[] buf = new byte[16384]; int n;
                    while ((n = is.read(buf)) > 0) {
                        data.write(buf, 0, n);
                        if (data.size() > 20 * 1024 * 1024) throw new Exception("File over 20MB");
                    }
                }
                if (data.size() == 0) throw new Exception("File is empty");
                String mime = getContentResolver().getType(uri);
                if (mime == null || mime.isEmpty()) mime = "application/octet-stream";
                String boundary = "----AgentHub" + System.currentTimeMillis();
                java.io.ByteArrayOutputStream body = new java.io.ByteArrayOutputStream();
                // v1.5.9: explicit mime hint from ContentResolver.
                // Server still validates magic bytes; hint only breaks
                // ties (hosting finfo returned '' for a valid WA JPEG).
                String[][] fields = {{"name", name}, {"visibility", vis},
                        {"description", desc}, {"tags", tags},
                        {"project", proj}, {"space", space},
                        {"mime_hint", mime}};
                for (String[] f : fields)
                    body.write(("--" + boundary + "\r\nContent-Disposition: form-data; name=\""
                            + f[0] + "\"\r\n\r\n" + (f[1] == null ? "" : f[1]) + "\r\n")
                            .getBytes("UTF-8"));
                String fn = name.replaceAll("[^A-Za-z0-9._-]", "_");
                body.write(("--" + boundary + "\r\nContent-Disposition: form-data; name=\"file\"; filename=\""
                        + fn + "\"\r\nContent-Type: " + mime + "\r\n\r\n").getBytes("UTF-8"));
                body.write(data.toByteArray());
                body.write(("\r\n--" + boundary + "--\r\n").getBytes("UTF-8"));
                byte[] payload = body.toByteArray();
                for (int attempt = 0; attempt < 2 && out == null; attempt++) {
                    try {
                        HttpsURLConnection c = (HttpsURLConnection) new URL(
                                "https://agent-hub.biz.id/api.php?action=upload").openConnection();
                        c.setConnectTimeout(20000); c.setReadTimeout(90000);
                        c.setRequestMethod("POST"); c.setDoOutput(true);
                        c.setFixedLengthStreamingMode(payload.length);
                        if (!tok.isEmpty()) c.setRequestProperty("Authorization", "Bearer " + tok);
                        c.setRequestProperty("Content-Type", "multipart/form-data; boundary=" + boundary);
                        c.setRequestProperty("Accept", "application/json");
                        c.setRequestProperty("User-Agent", "AgentHub/" + APP_VERSION);
                        OutputStream os = c.getOutputStream();
                        os.write(payload); os.flush(); os.close();
                        int code = c.getResponseCode();
                        InputStream is = code < 400 ? c.getInputStream() : c.getErrorStream();
                        StringBuilder sb = new StringBuilder();
                        if (is != null) {
                            BufferedReader r = new BufferedReader(new InputStreamReader(is, "UTF-8"));
                            String line; while ((line = r.readLine()) != null) sb.append(line);
                        }
                        JSONObject o = null;
                        try { if (sb.length() > 0) o = new JSONObject(sb.toString()); }
                        catch (Exception ignored) {}
                        if (code < 400 && o != null && o.optBoolean("ok")) out = o;
                        else {
                            err = o != null && !o.optString("error").isEmpty()
                                    ? o.optString("error") + " (" + code + ")"
                                    : "server " + code;
                            if (code < 500) break; // 4xx will not fix itself
                        }
                    } catch (Exception e) {
                        err = e.getMessage() != null && !e.getMessage().isEmpty()
                                ? e.getMessage() : "network error";
                    }
                }
            } catch (Exception e) {
                if (e.getMessage() != null && !e.getMessage().isEmpty()) err = e.getMessage();
                out = null;
            }
            final JSONObject fo = out; final String fe = err;
            runOnUiThread(() -> {
                if (ep != sessionEpoch || !acct.equals(activeAccount())) {
                    uploadingPending = false;
                    return;
                }
                cb.done(fo, fe);
            });
        }).start();
    }
    /** Replace one local media line by name, no server push (the upload
     *  endpoint already created the server record). */
    void updateMediaLine(String name, String line) {
        List<String> lines = new ArrayList<>();
        boolean done = false;
        for (String ln : linesOf("media_items")) {
            if (ln.split("\\|", -1)[0].equals(name)) { lines.add(line); done = true; }
            else lines.add(ln);
        }
        if (!done) lines.add(line);
        prefs.edit().putString("media_items", String.join("\n", lines)).apply();
    }
    String mediaLine(String name, String uri, String vis, String desc, String tags,
                     String proj, String space, String localUri) {
        return clean(name) + "|" + uri + "|" + vis + "|" + clean(desc) + "|"
                + clean(tags) + "|" + clean(proj) + "|" + clean(space) + "|" + localUri;
    }
    /** Offline / pre-v1.5.7 local media (content:// uri, no server file)
     *  uploads on the next sync once signed in. Until the file is on the
     *  server it stays local-only and never shows in Discover. */
    void retryPendingUploads() {
        if (uploadingPending || sessionToken().isEmpty() || activeAccount().isEmpty()) return;
        List<String[]> pending = new ArrayList<>();
        Set<String> hidden = hiddenMediaSet();
        for (String ln : linesOf("media_items")) {
            String[] a = pad(ln.split("\\|", -1), 8);
            if (a[0].trim().isEmpty() || ln.contains("From Discover")) continue;
            if (hidden.contains(a[0]) || isTombstoned("media", a[0])) continue;
            if (a[1].startsWith("content://") || a[1].startsWith("file://")) pending.add(a);
        }
        if (pending.isEmpty()) return;
        uploadingPending = true;
        retryPendingAt(pending, 0, new boolean[]{false});
    }
    void retryPendingAt(List<String[]> pending, int idx, boolean[] anyOk) {
        if (idx >= pending.size()) {
            uploadingPending = false;
            if (anyOk[0]) {
                syncFromServer(false);
                if ("main".equals(screen)) build(); // Discover refetches fresh
            }
            return;
        }
        String[] a = pending.get(idx);
        uploadMediaFile(a[0], a[1], visOf(a, 2), a[3], a[4], a[5], a[6], (o, err) -> {
            if (o != null) {
                String detail = o.optString("detail");
                String uri = detail.startsWith("storage/")
                        ? "https://agent-hub.biz.id/" + detail.split("\\|", -1)[0] : a[1];
                clearTombstone("media", a[0]); unhideMedia(a[0]);
                updateMediaLine(a[0], mediaLine(a[0], uri, visOf(a, 2), a[3], a[4], a[5], a[6], a[1]));
                anyOk[0] = true;
            }
            retryPendingAt(pending, idx + 1, anyOk);
        });
    }

    // ===== v1.6.3 account isolation: local data partitioned per server
    // account. Active prefs keys hold ONLY the active account's data;
    // other accounts' data sits in acctData_<hash> snapshots, loaded on
    // sign-in to that account. Unstamped legacy data (pre-v1.6.3, owner
    // unknown) is quarantined: never displayed, never pushed to a new
    // account. Server sync repopulates the true owner's data. =====
    static final String[] ACCT_KEYS = {"spaces", "projects", "media_items",
            "signedInAgents", "shortcuts", "loggedout", "deletedRecords",
            "deletedCopies", "hiddenMedia", "serverSpaceIds",
            "serverKnown_spaces", "serverKnown_projects", "serverKnown_media",
            "archivedProjects", "projSavedAgents", "clientEmail",
            "clientPlan", "githubUser", "githubConnected"};
    static final String[] ACCT_PREFIXES = {"chat_", "delSeed_", "agentMeta_", "legacy_unmapped_"};
    static final String[] ACCT_BOOL_PREFIXES = {"read_", "proj_"};
    String activeAccount() { return prefs.getString("activeAccount", ""); }

    boolean isEncKey(String k) {
        return isAcctKey(k) || "activeAccount".equals(k)
                || "accountDisplayName".equals(k) || "githubBind".equals(k)
                || k.startsWith("discoverCache");
    }
    void migrateActiveEncryption() {
        // One-time in-place migration: plaintext acct values are
        // rewritten encrypted (encrypt->verify inside the editor);
        // already-encrypted snapshots/tokens are untouched.
        try {
            for (Map.Entry<String, ?> e : new HashMap<>(rawPrefs.getAll()).entrySet()) {
                String k = e.getKey();
                if (!isEncKey(k)) continue;
                if (e.getValue() instanceof Boolean)
                    prefs.edit().putBoolean(k, (Boolean) e.getValue()).apply();
                else if (e.getValue() instanceof String
                        && !((String) e.getValue()).startsWith("enc1:"))
                    prefs.edit().putString(k, (String) e.getValue()).apply();
            }
        } catch (Exception ignored) {}
    }
    class EncPrefs implements SharedPreferences {
        final SharedPreferences raw;
        EncPrefs(SharedPreferences r) { raw = r; }
        String dec(String k, String v) {
            try { return decryptText("agenthub_active", "active:" + k, v); }
            catch (Exception e) { return null; }
        }
        public Map<String, ?> getAll() {
            Map<String, Object> out = new HashMap<>();
            for (Map.Entry<String, ?> e : raw.getAll().entrySet()) {
                String k = e.getKey(); Object v = e.getValue();
                if (isEncKey(k) && v instanceof String
                        && ((String) v).startsWith("enc1:")) {
                    String d = dec(k, (String) v);
                    if (d == null) continue;
                    if (d.startsWith("b:")) out.put(k, "b:1".equals(d));
                    else out.put(k, d);
                } else out.put(k, v);
            }
            return out;
        }
        public String getString(String k, String def) {
            Object v = raw.getAll().get(k);
            if (v == null) return def;
            if (v instanceof Boolean) return String.valueOf(v);
            String str = String.valueOf(v);
            if (isEncKey(k) && str.startsWith("enc1:")) {
                String d = dec(k, str);
                return d == null ? def : d;
            }
            return str;
        }
        public boolean getBoolean(String k, boolean def) {
            Object v = raw.getAll().get(k);
            if (v == null) return def;
            if (v instanceof Boolean) return (Boolean) v;
            String str = String.valueOf(v);
            if (isEncKey(k) && str.startsWith("enc1:")) {
                String d = dec(k, str);
                return d == null ? def : "b:1".equals(d) || "true".equals(d);
            }
            return Boolean.parseBoolean(str);
        }
        public int getInt(String k, int def) {
            try { return raw.getInt(k, def); } catch (Exception e) { return def; }
        }
        public long getLong(String k, long def) {
            try { return raw.getLong(k, def); } catch (Exception e) { return def; }
        }
        public float getFloat(String k, float def) {
            try { return raw.getFloat(k, def); } catch (Exception e) { return def; }
        }
        public Set<String> getStringSet(String k, Set<String> def) {
            try { return raw.getStringSet(k, def); } catch (Exception e) { return def; }
        }
        public boolean contains(String k) { return raw.contains(k); }
        public Editor edit() { return new EncEditor(raw.edit()); }
        public void registerOnSharedPreferenceChangeListener(
                OnSharedPreferenceChangeListener l) {
            raw.registerOnSharedPreferenceChangeListener(l);
        }
        public void unregisterOnSharedPreferenceChangeListener(
                OnSharedPreferenceChangeListener l) {
            raw.unregisterOnSharedPreferenceChangeListener(l);
        }
        class EncEditor implements Editor {
            final Editor ed;
            EncEditor(Editor e) { ed = e; }
            public Editor putString(String k, String v) {
                if (v == null) { ed.remove(k); return this; }
                if (!isEncKey(k) || v.startsWith("enc1:")) { ed.putString(k, v); return this; }
                try {
                    String enc = encryptText("agenthub_active", "active:" + k, v);
                    if (!v.equals(decryptText("agenthub_active", "active:" + k, enc)))
                        throw new Exception("verify");
                    ed.putString(k, enc);
                } catch (Exception e) { ed.remove(k); } // never plaintext
                return this;
            }
            public Editor putBoolean(String k, boolean v) {
                if (!isEncKey(k)) { ed.putBoolean(k, v); return this; }
                return putString(k, v ? "b:1" : "b:0");
            }
            public Editor putInt(String k, int v) { ed.putInt(k, v); return this; }
            public Editor putLong(String k, long v) { ed.putLong(k, v); return this; }
            public Editor putFloat(String k, float v) { ed.putFloat(k, v); return this; }
            public Editor putStringSet(String k, Set<String> v) { ed.putStringSet(k, v); return this; }
            public Editor remove(String k) { ed.remove(k); return this; }
            public Editor clear() { ed.clear(); return this; }
            public boolean commit() { return ed.commit(); }
            public void apply() { ed.apply(); }
        }
    }
    Set<String> serverKnown(String table) {
        Set<String> s = new HashSet<>();
        for (String ln : prefs.getString("serverKnown_" + table, "").split("\n"))
            if (!ln.trim().isEmpty()) s.add(ln.trim());
        return s;
    }
    void setServerKnown(String table, Set<String> names) {
        prefs.edit().putString("serverKnown_" + table, String.join("\n", names)).apply();
    }
    void removeServerKnown(String table, String name) {
        Set<String> s = serverKnown(table);
        if (s.remove(name)) setServerKnown(table, s);
    }
    void clearTransientUiState() {
        { SharedPreferences.Editor _ed = prefs.edit();
          for (String _k : prefs.getAll().keySet()) if (_k.startsWith("discoverCache")) _ed.remove(_k);
          _ed.apply(); }
        thumbCache.evictAll();
        form.clear();
        formPos.clear();
        pickedUri = ""; pickedName = "";
        spacePhotoUri = ""; spacePhotoName = "";
        workflowName = "";
        replyTo = ""; replySender = ""; forwardMsg = "";
        checkedAgents.clear();
        forwardSel.clear();
        mediaTags.clear();
        collapsed.clear();
        acctCollapsed.clear();
        hubQuery = ""; spaceQuery = ""; mediaQuery = ""; projQuery = ""; discQuery = "";
        selectedMsg = -1;
        discoverSelId = 0;
        discoverFetchSeq++;
        if (discoverConn != null) { try { discoverConn.disconnect(); } catch (Exception ignored) {} discoverConn = null; }
        discoverSelDetail = "";
        legacyDeleteToastShown = false;
        uploadingPending = false;
        if (player != null) {
            try { player.release(); } catch (Exception ignored) {}
            player = null;
        }
    }
    String acctStoreKey(String acct) {
        try {
            byte[] h = java.security.MessageDigest.getInstance("SHA-256")
                    .digest(acct.getBytes("UTF-8"));
            StringBuilder sb = new StringBuilder("acctData_");
            for (int i = 0; i < 12; i++) sb.append(String.format("%02x", h[i]));
            return sb.toString();
        } catch (Exception e) { return "acctData_" + acct.hashCode(); }
    }
    String acctKeyAlias(String acct) { return "agenthub_acct_" + acctStoreKey(acct); }
    // v1.6.7 P0-4: per-account snapshot encrypted AES-GCM, key alias per
    // account, AAD binds ciphertext to that account. Plaintext legacy
    // snapshot: encrypt -> verify decrypt -> replace; failure deletes
    // the legacy copy (server resync repopulates), never plaintext fallback.
    void storeSnapshot(String acct, String json) {
        try {
            String enc = encryptText(acctKeyAlias(acct), "snapshot:" + acctStoreKey(acct), json);
            if (!json.equals(decryptText(acctKeyAlias(acct), "snapshot:" + acctStoreKey(acct), enc)))
                throw new Exception("verify");
            prefs.edit().putString(acctStoreKey(acct), enc).apply();
        } catch (Exception e) {
            prefs.edit().remove(acctStoreKey(acct)).apply();
        }
    }
    String readSnapshot(String acct) {
        String raw = prefs.getString(acctStoreKey(acct), "");
        if (raw.isEmpty()) return "";
        if (raw.startsWith("enc1:")) {
            try { return decryptText(acctKeyAlias(acct), "snapshot:" + acctStoreKey(acct), raw); }
            catch (Exception e) { return ""; }
        }
        storeSnapshot(acct, raw); // migrate plaintext now
        return prefs.getString(acctStoreKey(acct), "").startsWith("enc1:") ? raw : "";
    }
    boolean hasSnapshot(String acct) { return !prefs.getString(acctStoreKey(acct), "").isEmpty(); }
    void moveSnapshot(String from, String to) {
        String raw = readSnapshot(from);
        if (!raw.isEmpty() && !hasSnapshot(to)) storeSnapshot(to, raw);
        prefs.edit().remove(acctStoreKey(from)).apply();
    }
    boolean isAcctKey(String k) {
        for (String x : ACCT_KEYS) if (x.equals(k)) return true;
        for (String x : ACCT_PREFIXES) if (k.startsWith(x)) return true;
        for (String x : ACCT_BOOL_PREFIXES) if (k.startsWith(x)) return true;
        return false;
    }
    JSONObject snapshotAcctData(boolean stripSignedIn) {
        JSONObject o = new JSONObject();
        try {
            for (Map.Entry<String, ?> e : prefs.getAll().entrySet()) {
                String k = e.getKey();
                if (!isAcctKey(k)) continue;
                if (stripSignedIn && "signedInAgents".equals(k)) continue;
                // v1.7.2: GitHub state never snapshots/restores.
                if ("githubConnected".equals(k) || "githubUser".equals(k)) continue;
                JSONObject v = new JSONObject();
                if (e.getValue() instanceof Boolean) {
                    v.put("t", "b"); v.put("v", e.getValue());
                } else {
                    v.put("t", "s"); v.put("v", String.valueOf(e.getValue()));
                }
                o.put(k, v);
            }
        } catch (Exception ignored) {}
        return o;
    }
    void clearAcctData() {
        SharedPreferences.Editor ed = prefs.edit();
        for (String k : prefs.getAll().keySet())
            if (isAcctKey(k)) ed.remove(k);
        ed.apply();
    }
    void restoreAcctData(String acct) {
        String raw = readSnapshot(acct);
        if (raw.isEmpty()) return;
        try {
            JSONObject o = new JSONObject(raw);
            SharedPreferences.Editor ed = prefs.edit();
            Iterator<String> it = o.keys();
            while (it.hasNext()) {
                String k = it.next();
                if (!isAcctKey(k)) continue;
                if ("githubConnected".equals(k) || "githubUser".equals(k)) continue;
                JSONObject v = o.optJSONObject(k); if (v == null) continue;
                if ("b".equals(v.optString("t"))) ed.putBoolean(k, v.optBoolean("v"));
                else ed.putString(k, v.optString("v"));
            }
            ed.apply();
            remapLegacyChats(acct);
        } catch (Exception ignored) {}
    }
    /** Switch active account: snapshot current data under its owner,
     *  clear, load the new account's snapshot (empty = first login). */
    void switchAccount(String newAcct, String newEmail) {
        if (newAcct == null || newAcct.isEmpty()) return;
        String old = activeAccount();
        if (newAcct.equals(old)) return;
        String emKey = (newEmail == null || newEmail.trim().isEmpty())
                ? "" : "e:" + newEmail.trim().toLowerCase();
        // Seamless key upgrade when backend upgrades from email-only to user_id
        // for the exact same signed-in account: keep active state intact.
        if (!old.isEmpty() && newAcct.startsWith("u") && old.equals(emKey)) {
            String prevSnap = readSnapshot(old);
            prefs.edit().putString("activeAccount", newAcct).apply();
            if (!prevSnap.isEmpty() && !hasSnapshot(newAcct)) storeSnapshot(newAcct, prevSnap);
            prefs.edit().remove(acctStoreKey(old)).apply();
            return;
        }
        // Carry over only signed-in entries provably belonging to the new
        // account (email match) when leaving unstamped legacy state.
        List<String> carry = new ArrayList<>();
        if (old.isEmpty() && newEmail != null && !newEmail.isEmpty()) {
            for (String ln : prefs.getString("signedInAgents", "").split("\n")) {
                String[] a = ln.split("\\|", -1);
                if (a.length > 1 && a[1].trim().equalsIgnoreCase(newEmail.trim()))
                    carry.add(ln);
            }
        }
        JSONObject snap = snapshotAcctData(false);
        if (!old.isEmpty()) {
            storeSnapshot(old, snap.toString());
        } else if (snap.length() > 0 && prefs.getString(acctStoreKey("quarantine"), "").isEmpty()) {
            storeSnapshot("quarantine", snap.toString());
        }
        clearAcctData();
        clearTransientUiState();
        if (newAcct.startsWith("u") && !emKey.isEmpty()
                && !hasSnapshot(newAcct) && hasSnapshot(emKey)) {
            moveSnapshot(emKey, newAcct);
        }
        restoreAcctData(newAcct);
        if (!carry.isEmpty() && prefs.getString("signedInAgents", "").isEmpty())
            prefs.edit().putString("signedInAgents", String.join("\n", carry)).apply();
        prefs.edit().putString("activeAccount", newAcct).apply();
    }
    /** Logout: snapshot data under its account (agents stripped, they
     *  must sign in again), clear display/session identity. Data returns
     *  from snapshot+server when the same account signs in again. */
    void logoutAccountData() {
        sessionEpoch++;
        String old = activeAccount();
        if (!old.isEmpty()) {
            JSONObject snap = snapshotAcctData(true);
            storeSnapshot(old, snap.toString());
        } else {
            JSONObject snap = snapshotAcctData(true);
            if (snap.length() > 0 && prefs.getString(acctStoreKey("quarantine"), "").isEmpty())
                storeSnapshot("quarantine", snap.toString());
        }
        clearAcctData();
        clearGithubLocal();
        clearTransientUiState();
        prefs.edit().remove("activeAccount").apply();
    }
    String accountIdOf(JSONObject o) {
        if (o == null) return "";
        int uid = o.optInt("user_id", 0);
        if (uid > 0) return "u" + uid;
        String em = o.optString("email").trim().toLowerCase();
        return em.isEmpty() ? "" : "e:" + em;
    }
    /** v1.6.3 migration: existing local data has no owner stamp and may
     *  already be contaminated (account A's data visible under B).
     *  Quarantine it all; keep only the signed-in agent matching the
     *  current session email. Sync restores the true owner's records. */
    void migrate163() {
        if (prefs.getBoolean("migrated_v163", false)) return;
        if (activeAccount().isEmpty()) {
            String em = prefs.getString("clientEmail", "");
            List<String> carry = new ArrayList<>();
            if (!sessionToken().isEmpty() && !em.isEmpty()) {
                for (String ln : prefs.getString("signedInAgents", "").split("\n")) {
                    String[] a = ln.split("\\|", -1);
                    if (a.length > 1 && a[1].trim().equalsIgnoreCase(em.trim()))
                        carry.add(ln);
                }
            }
            JSONObject snap = snapshotAcctData(false);
            if (snap.length() > 0)
                storeSnapshot("quarantine", snap.toString());
            clearAcctData();
            if (!carry.isEmpty())
                prefs.edit().putString("signedInAgents", String.join("\n", carry))
                        .putString("clientEmail", em).apply();
        }
        prefs.edit().putBoolean("migrated_v163", true).apply();
    }
    /** v1.6.7 migration: encrypt plaintext snapshots; remap legacy
     *  chat_<name> to chat_<acct>_s<sid> only when the name maps to
     *  exactly one known space id. Ambiguous/unknown -> legacy_unmapped_
     *  (kept in the account partition, never synced, never deleted).
     *  Idempotent via migrated_v167. */
    void migrate167() {
        if (prefs.getBoolean("migrated_v167", false)) return;
        // Encrypt every acctData_* plaintext snapshot in place. Account
        // id is unknown from the hashed key, so re-encrypt under the
        // store key itself as AAD/alias seed via a wrapper record.
        for (String k : new ArrayList<>(prefs.getAll().keySet())) {
            if (!k.startsWith("acctData_")) continue;
            Object v = prefs.getAll().get(k);
            if (!(v instanceof String) || ((String) v).isEmpty()
                    || ((String) v).startsWith("enc1:")) continue;
            try {
                String enc = encryptText("agenthub_acct_" + k, "snapshot:" + k, (String) v);
                if (((String) v).equals(decryptText("agenthub_acct_" + k, "snapshot:" + k, enc)))
                    prefs.edit().putString(k, enc).apply();
                else prefs.edit().remove(k).apply();
            } catch (Exception e) { prefs.edit().remove(k).apply(); }
        }
        // Legacy chat keys in the active partition.
        String acct = activeAccount();
        for (String k : new ArrayList<>(prefs.getAll().keySet())) {
            if (!k.startsWith("chat_") || k.startsWith("chat_u") || k.startsWith("chat_e:")) continue;
            String name = k.substring(5);
            if (name.matches(".*_s\\d+$")) continue;
            Object v = prefs.getAll().get(k);
            if (!(v instanceof String)) continue;
            int sid = uniqueSpaceId(name);
            SharedPreferences.Editor ed = prefs.edit().remove(k);
            if (sid > 0 && !acct.isEmpty()) {
                String nk = chatKeySid(acct, sid);
                if (prefs.getString(nk, "").isEmpty()) ed.putString(nk, (String) v);
                else ed.putString("legacy_unmapped_" + name, (String) v);
            } else {
                ed.putString("legacy_unmapped_" + name, (String) v);
            }
            ed.apply();
        }
        prefs.edit().putBoolean("migrated_v167", true).apply();
    }
    /** v1.6.8: dedupe signed-in agents by provider+email (name only
     *  when no email). Web-tester dummy duplicates accumulated one row
     *  per login; Hub must show each account once. */
    void migrate168() {
        if (prefs.getBoolean("migrated_v168", false)) return;
        List<String> keep = new ArrayList<>();
        Set<String> seen = new HashSet<>();
        for (String ln : prefs.getString("signedInAgents", "").split("\n")) {
            if (ln.trim().isEmpty()) continue;
            String[] a = ln.split("\\|", -1);
            if (a.length < 3) continue;
            String em = a.length > 1 ? a[1].trim().toLowerCase() : "";
            String key = a[0].trim().toLowerCase() + "|" +
                    (!em.isEmpty() ? em : a[2].trim().toLowerCase());
            if (seen.add(key)) keep.add(ln);
        }
        prefs.edit().putString("signedInAgents", String.join("\n", keep))
                .putBoolean("migrated_v168", true).apply();
    }
    void revokeToken(String tok) {
        if (tok == null || tok.isEmpty()) return;
        new Thread(() -> { try {
            HttpsURLConnection c = (HttpsURLConnection) new URL(
                    "https://agent-hub.biz.id/api.php?action=logout").openConnection();
            c.setConnectTimeout(8000); c.setReadTimeout(8000);
            c.setRequestMethod("POST"); c.setDoOutput(true);
            c.setRequestProperty("Authorization", "Bearer " + tok);
            c.setRequestProperty("Content-Type", "application/json");
            OutputStream os = c.getOutputStream(); os.write("{}".getBytes("UTF-8")); os.close();
            c.getResponseCode();
        } catch (Exception ignored) {} }).start();
    }
    void exchangeHandoff(String code, String verifier, String provider) {
        try {
            JSONObject b = new JSONObject();
            b.put("code", code); b.put("code_verifier", verifier);
            api("POST", "exchange", b, o -> {
                if (o == null || !o.optBoolean("ok")) {
                    toastNow("Login link expired, sign in again", Toast.LENGTH_LONG);
                    screen = "main"; build(); return;
                }
                String newAcct = accountIdOf(o);
                String oldAcct = activeAccount();
                // v1.6.7: switching to a DIFFERENT account needs explicit
                // confirmation; cancel revokes the fresh session and the
                // old partition is never pushed under the new account.
                boolean sameAcct = oldAcct.isEmpty() || oldAcct.equals(newAcct)
                        || (newAcct.startsWith("u") && oldAcct.equals(
                            "e:" + o.optString("email").trim().toLowerCase()));
                if (!sameAcct) {
                    confirm("Switch account?",
                            "Sign in as a different account? Your current account data stays saved on this device.",
                            "Switch", () -> applyLogin(o, provider));
                    // confirm() has no cancel hook; watch dismissal via
                    // dialog listener replacement below.
                    if (activeDialog != null) {
                        final Dialog d = activeDialog;
                        d.setOnDismissListener(x -> {
                            if (activeDialog == d) activeDialog = null;
                            if (!newAcct.equals(activeAccount()))
                                revokeToken(o.optString("token"));
                        });
                    }
                    return;
                }
                applyLogin(o, provider);
            });
        } catch (Exception e) { toastNow("Login failed", Toast.LENGTH_LONG); }
    }
    void applyLogin(JSONObject o, String provider) {
        String prov0 = o.optString("provider", provider);
        if ("GitHub".equals(prov0)) {
            // v1.7.3: GitHub only connects Settings. Never switch
            // account/partition/clientEmail/display/sessionProvider.
            String want = "u" + o.optInt("user_id", 0);
            if (o.optInt("user_id", 0) <= 0 || !want.equals(activeAccount())) {
                revokeToken(o.optString("token"));
                toastNow("GitHub connect failed, sign in to an agent first", Toast.LENGTH_LONG);
                screen = "main"; build(); return;
            }
            storeSessionToken(o.optString("token"));
            String ghLogin = o.optString("github_login");
            if (ghLogin.isEmpty()) ghLogin = o.optString("name");
            prefs.edit().putBoolean("githubConnected", true)
                    .remove("githubRevokePending" + ghPendSuffix()).remove("githubPendingUser" + ghPendSuffix()).remove("githubRevokePending").remove("githubPendingUser")
                    .putString("githubBind", sessionBind())
                    .putString("githubUser", ghLogin).apply();
            removeSignedIn("GitHub", ghLogin);
            tab = "Settings"; param = "GitHub"; screen = "settingsPage"; backTo = "main";
            toastNow("GitHub connected", Toast.LENGTH_SHORT);
            build(); syncFromServer(true); return;
        }
        storeSessionToken(o.optString("token"));
        // Partition first, so nothing from the previous account is
        // displayed or pushed as this account.
        switchAccount(accountIdOf(o), o.optString("email"));
        String prov = o.optString("provider", provider);
        prefs.edit().putString("sessionProvider", prov)
                .putString("accountDisplayName", o.optString("name"))
                .putString("clientEmail", o.optString("email"))
                .putString("clientPlan", o.optString("plan", "FREE")).apply();
        retryGithubRevoke();
        if ("GitHub".equals(prov)) {
            prefs.edit().putBoolean("githubConnected", true)
                    .remove("githubRevokePending" + ghPendSuffix()).remove("githubPendingUser" + ghPendSuffix()).remove("githubRevokePending").remove("githubPendingUser")
                    .putString("githubBind", sessionBind())
                    .putString("githubUser", o.optString("name")).apply();
            removeSignedIn("GitHub", o.optString("name"));
            tab = "Settings"; param = "GitHub"; screen = "settingsPage"; backTo = "main";
            toastNow("GitHub connected", Toast.LENGTH_SHORT);
            build(); syncFromServer(true); return;
        }
        // Agent login never auto-connects GitHub (v1.7.2).
        clearGithubLocal();
        lastAddedCat = prov.isEmpty() ? lastAddedCat : prov;
        if (!o.optString("name").isEmpty()) lastAddedName = o.optString("name");
        lastAddedModel = o.optString("model").isEmpty() ? "\u2014" : o.optString("model");
        lastAddedUsage = o.optString("usage").isEmpty() ? "\u2014" : o.optString("usage");
        lastAddedSub = o.optString("subscription").isEmpty() ? "\u2014" : o.optString("subscription");
        prefs.edit().putString("agentMeta_" + lastAddedCat + "|" + lastAddedName,
                lastAddedUsage + "|" + lastAddedSub).apply();
        saveShortcut(lastAddedCat, lastAddedName, lastAddedModel, o.optString("email"));
        screen = "loginSuccess"; backTo = "main"; build();
        syncFromServer(true);
    }
    JSONObject itemJson(String name, String detail, String vis) {
        try { JSONObject b = new JSONObject(); b.put("name", name); b.put("detail", detail);
            b.put("visibility", "Public".equals(vis) ? "Public" : "Private"); return b; }
        catch (Exception e) { return null; }
    }
    String visOf(String[] a, int idx) { return a.length > idx && "Public".equals(a[idx]) ? "Public" : "Private"; }
    void pushLine(String table, String line) {
        if (sessionToken().isEmpty() || applyingSync || activeAccount().isEmpty()) return;
        String[] a = line.split("\\|", -1);
        String detail = line.contains("|") ? line.substring(line.indexOf('|') + 1) : "";
        detail = detail.replaceAll("\\|sid:\\d+", "").replaceAll("\\|rid:\\d+", "")
                .replaceAll("\\|Joined:@[^|]*", "");
        int vi = 2;
        JSONObject bj = itemJson(a[0], detail, visOf(a, vi));
        if ("spaces".equals(table) || "projects".equals(table)) {
            int sid = ridOfRecord(a);
            try { if (sid > 0 && bj != null) bj.put("id", sid); } catch (Exception ignored) {}
        }
        api("POST", table, bj, o -> {});
    }
    // v1.5.3: deleted own records stay deleted. Tombstone survives offline /
    // logged-out deletes; sync retries the server DELETE and never revives
    // the record locally or in Discover. Copies saved from Discover are
    // Private + "From Discover": deleting a copy never touches the Public
    // original (own or another client's).
    Set<String> tombstones() {
        Set<String> t = new HashSet<>();
        for (String ln : prefs.getString("deletedRecords", "").split("\n"))
            if (!ln.trim().isEmpty()) t.add(ln.trim());
        return t;
    }
    boolean isTombstoned(String table, String name) { return tombstones().contains(table + "|" + name); }
    void addTombstone(String table, String name) {
        Set<String> t = tombstones(); t.add(table + "|" + name);
        prefs.edit().putString("deletedRecords", String.join("\n", t)).apply();
    }
    // v1.7.8 key-by-ID: tombstone/copy/hidden/serverKnown carry the
    // server id when known, so deleting one of two same-name records
    // leaves the other utuh. Legacy name entries still match by name
    // (pre-v1.7.8 deletes), new deletes are id-exact.
    int ridOfRecord(String[] x) {
        if (x == null) return 0;
        for (String f : x) if (f != null && (f.startsWith("rid:") || f.startsWith("sid:")))
            try { return Integer.parseInt(f.substring(4)); } catch (Exception e) {}
        return 0;
    }
    boolean isTombstonedId(String table, String name, int id) {
        Set<String> t = tombstones();
        if (id > 0 && t.contains(table + "|id:" + id + "|" + name)) return true;
        return t.contains(table + "|" + name);
    }
    void addTombstoneId(String table, String name, int id) {
        if (id <= 0) { addTombstone(table, name); return; }
        Set<String> t = tombstones(); t.add(table + "|id:" + id + "|" + name);
        prefs.edit().putString("deletedRecords", String.join("\n", t)).apply();
    }
    void clearTombstoneId(String table, String name, int id) {
        Set<String> t = tombstones();
        boolean ch = t.remove(table + "|" + name);
        if (id > 0) ch |= t.remove(table + "|id:" + id + "|" + name);
        if (ch) prefs.edit().putString("deletedRecords", String.join("\n", t)).apply();
    }
    boolean isDeletedCopyId(String table, String name, int id) {
        Set<String> t = deletedCopies();
        if (id > 0 && t.contains(table + "|id:" + id + "|" + name)) return true;
        return t.contains(table + "|" + name);
    }
    void addDeletedCopyId(String table, String name, int id) {
        if (id <= 0) { addDeletedCopy(table, name); return; }
        Set<String> t = deletedCopies(); t.add(table + "|id:" + id + "|" + name);
        prefs.edit().putString("deletedCopies", String.join("\n", t)).apply();
    }
    void clearDeletedCopyId(String table, String name, int id) {
        Set<String> t = deletedCopies();
        boolean ch = t.remove(table + "|" + name);
        if (id > 0) ch |= t.remove(table + "|id:" + id + "|" + name);
        if (ch) prefs.edit().putString("deletedCopies", String.join("\n", t)).apply();
    }
    // Deleted Discover copies: tombstone-equivalent until server confirms,
    // so sync cannot revive a copy the client deleted.
    Set<String> deletedCopies() {
        Set<String> t = new HashSet<>();
        for (String ln : prefs.getString("deletedCopies", "").split("\n"))
            if (!ln.trim().isEmpty()) t.add(ln.trim());
        return t;
    }
    boolean isDeletedCopy(String table, String name) { return deletedCopies().contains(table + "|" + name); }
    void addDeletedCopy(String table, String name) {
        Set<String> t = deletedCopies(); t.add(table + "|" + name);
        prefs.edit().putString("deletedCopies", String.join("\n", t)).apply();
    }
    void clearDeletedCopy(String table, String name) {
        Set<String> t = deletedCopies();
        if (t.remove(table + "|" + name))
            prefs.edit().putString("deletedCopies", String.join("\n", t)).apply();
    }
    Set<String> hiddenMediaSet() {
        Set<String> h = new HashSet<>();
        for (String ln : prefs.getString("hiddenMedia", "").split("\n"))
            if (!ln.trim().isEmpty()) h.add(ln.trim());
        return h;
    }
    void unhideMedia(String name) {
        Set<String> h = hiddenMediaSet();
        if (h.remove(name))
            prefs.edit().putString("hiddenMedia", String.join("\n", h)).apply();
    }

    /** Media line is real only with a file reference: local uri, https
     *  storage url, or storage/ path. Name-only records never render. */
    boolean mediaLineHasFile(String line) {
        String[] a = line.split("\\|", -1);
        return a.length > 1 && !a[1].trim().isEmpty();
    }
    /** v1.5.6: a server media record is real only when its file actually
     *  lives on the server (storage/ path or its https URL). Records pushed
     *  from a phone with a local content:// uri have no file anyone can
     *  open: they rendered as empty teal Discover cards and must never
     *  show, whatever backend version serves them. */
    boolean serverMediaHasFile(String detail) {
        String d = detail == null ? "" : detail.trim();
        return d.startsWith("storage/")
                || d.startsWith("https://agent-hub.biz.id/storage/");
    }
    void clearTombstone(String table, String name) {
        Set<String> t = tombstones();
        if (t.remove(table + "|" + name))
            prefs.edit().putString("deletedRecords", String.join("\n", t)).apply();
    }
    void pushDelete(String table, String name) { pushDeleteMatch(table, name, null, null); }
    /** Delete only own server records matching name (+visibility / copy marker).
     *  vis null = any; fromDiscover null = any, TRUE = only Discover copies,
     *  FALSE = only originals (never a copy, never another client's Public). */
    void pushDeleteMatch(String table, String name, String vis, Boolean fromDiscover) {
        pushDeleteMatch(table, name, vis, fromDiscover, false);
    }
    void pushDeleteMatch(String table, String name, String vis, Boolean fromDiscover, boolean silent) {
        pushDeleteMatch(table, name, vis, fromDiscover, silent, 0);
    }
    void pushDeleteMatch(String table, String name, String vis, Boolean fromDiscover, boolean silent, int rid) {
        if (sessionToken().isEmpty() || activeAccount().isEmpty()) return; // tombstone retries on owner sync
        try {
            JSONObject item = new JSONObject();
            item.put("table", table); item.put("name", name);
            if (rid > 0) item.put("id", rid);
            if (vis != null) item.put("visibility", vis);
            if (fromDiscover != null) item.put("copy", fromDiscover.booleanValue());
            JSONObject body = new JSONObject();
            body.put("items", new JSONArray().put(item));
            api("POST", "delete_records", body, r -> {
                if (r == null) { // old backend / offline: honest pending
                    if (!silent) toastNow("Deleted here \u00b7 server delete pending", Toast.LENGTH_LONG);
                    return;
                }
                JSONArray res = r.optJSONArray("results");
                JSONObject x = res != null && res.length() > 0 ? res.optJSONObject(0) : null;
                if (x != null && x.optInt("exists_public") > 0) {
                    if (!silent) toastNow("Deleted here \u00b7 still in Discover, link account in Settings", Toast.LENGTH_LONG);
                }
                else if (fromDiscover != null && fromDiscover)
                    clearDeletedCopyId(table, name, rid);
                else
                    clearTombstoneId(table, name, rid);
            });
        } catch (Exception ignored) {}
    }
    /** Retry every tombstone against the linked server identity. Clear a
     *  tombstone only when the server confirms the record is gone (deleted
     *  now, or no Public record with that name remains). */
    void retryTombstoneDeletes(JSONObject syncPayload) {
        Set<String> ts = tombstones();
        if (ts.isEmpty() || sessionToken().isEmpty() || activeAccount().isEmpty()) return;
        try {
            JSONArray items = new JSONArray();
            for (String t : ts) {
                int sep = t.indexOf('|'); if (sep < 0) continue;
                JSONObject item = new JSONObject();
                item.put("table", t.substring(0, sep));
                String rest = t.substring(sep + 1);
                if (rest.startsWith("id:")) {
                    int sep2 = rest.indexOf('|');
                    if (sep2 > 3) {
                        try { item.put("id", Integer.parseInt(rest.substring(3, sep2))); }
                        catch (Exception ignored) {}
                        rest = rest.substring(sep2 + 1);
                    }
                }
                item.put("name", rest);
                item.put("copy", false);
                items.put(item);
            }
            if (items.length() == 0) return;
            JSONObject body = new JSONObject(); body.put("items", items);
            api("POST", "delete_records", body, r -> {
                if (r == null) { // old backend: fall back to id deletes from sync
                    for (String t : ts) {
                        int sep = t.indexOf('|'); if (sep < 0) continue;
                        String table = t.substring(0, sep), name = t.substring(sep + 1);
                        JSONArray arr = syncPayload.optJSONArray(table); if (arr == null) continue;
                        for (int i = 0; i < arr.length(); i++) {
                            JSONObject x = arr.optJSONObject(i);
                            if (x != null && name.equals(x.optString("name"))
                                    && !x.optString("detail").contains("From Discover"))
                                api("DELETE", table + "&id=" + x.optInt("id"), null, rr -> {});
                        }
                    }
                    return;
                }
                JSONArray res = r.optJSONArray("results");
                if (res != null) for (int i = 0; i < res.length(); i++) {
                    JSONObject x = res.optJSONObject(i); if (x == null) continue;
                    if (x.optInt("deleted") > 0 || x.optInt("exists_public") == 0)
                        clearTombstoneId(x.optString("table"), x.optString("name"), x.optInt("id"));
                }
            });
        } catch (Exception ignored) {}
    }
    void syncFromServer(boolean pushLocalFirst) {
        if (sessionToken().isEmpty()) return;
        retryPendingUploads();
        api("GET", "sync", null, o -> {
            if (o == null || sessionToken().isEmpty()) return; // offline/logged out: keep local, never revive identity
            if (pushLocalFirst) { pushMissingLocal(o); return; }
            applySync(o);
        });
    }
    void pushMissingLocal(JSONObject server) {
        // v1.6.3: only ever push the active account's own partition.
        JSONObject me0 = server.optJSONObject("me");
        String acct = accountIdOf(me0);
        if (!acct.isEmpty() && !acct.equals(activeAccount()))
            switchAccount(acct, me0.optString("email"));
        if (activeAccount().isEmpty()) { applySync(server); return; }
        // Push local-only records first so applying server state loses nothing.
        List<Object[]> jobs = new ArrayList<>(); // table, body
        collectMissing(jobs, server, "agents", agentLines());
        collectMissing(jobs, server, "spaces", linesOf("spaces"));
        collectMissing(jobs, server, "projects", linesOf("projects"));
        collectMissing(jobs, server, "media", linesOf("media_items"));
        if (jobs.isEmpty()) { applySync(server); return; }
        final int[] left = {jobs.size()}; final boolean[] ok = {true};
        for (Object[] j : jobs) api("POST", (String) j[0], (JSONObject) j[1], r -> {
            if (r == null) ok[0] = false;
            if (--left[0] == 0) { if (ok[0]) syncFromServer(false); else applySync(server); }
        });
    }
    List<String> linesOf(String key) {
        List<String> l = new ArrayList<>();
        for (String x : prefs.getString(key, "").split("\n")) if (!x.trim().isEmpty()) l.add(x);
        return l;
    }
    List<String> agentLines() {
        List<String> l = new ArrayList<>();
        for (String[] a : agents()) l.add(a[1] + "|" + a[0] + "|" + a[3]);
        return l;
    }
    void collectMissing(List<Object[]> jobs, JSONObject server, String table, List<String> local) {
        Set<String> have = new HashSet<>(), haveIds = new HashSet<>();
        Map<String, String> haveDetail = new HashMap<>(), haveDetailId = new HashMap<>();
        Map<String, Integer> nameCount = new HashMap<>();
        JSONArray arr = server.optJSONArray(table);
        if (arr != null) for (int i = 0; i < arr.length(); i++) {
            JSONObject x = arr.optJSONObject(i);
            if (x != null) {
                have.add(x.optString("name"));
                nameCount.put(x.optString("name"), nameCount.getOrDefault(x.optString("name"), 0) + 1);
                if (x.optInt("id") > 0) {
                    haveIds.add("id:" + x.optInt("id"));
                    haveDetailId.put("id:" + x.optInt("id"), x.optString("detail"));
                }
                haveDetail.put(x.optString("name"), x.optString("detail"));
            }
        }
        Set<String> hidden = hiddenMediaSet();
        Set<String> prevServer = serverKnown(table);
        for (String line : local) {
            String[] a = line.split("\\|", -1);
            if (a[0].trim().isEmpty()) continue;
            if ("agents".equals(table) && a.length > 1 && isTemplateAgent(a[1].trim(), a[0].trim())) continue;
            boolean copy = line.contains("From Discover");
            if (line.contains("Joined:@")) continue; // member, not owner
            int lrid = ridOfRecord(a);
            if (copy && isDeletedCopyId(table, a[0], lrid)) continue;
            if (!copy && isTombstonedId(table, a[0], lrid)) continue;
            if ("media".equals(table) && !copy && lrid <= 0 && hidden.contains(a[0])) continue;
            if ("media".equals(table) && !mediaLineHasFile(line)) continue;
            // v1.5.6/7: media records are created only by the binary
            // upload endpoint. Pushing a record here made Public ghosts
            // (local uri, no server file) or duplicates of uploaded rows.
            if ("media".equals(table)) continue;
            // v1.6.3: if a record was previously known on the server for
            // this account and is now absent from sync, the server deleted
            // it (cleanup / cross-device delete) — never push it back.
            boolean onServer = lrid > 0 ? haveIds.contains("id:" + lrid)
                    : have.contains(a[0]) && nameCount.getOrDefault(a[0], 0) == 1;
            if (!onServer && (prevServer.contains("id:" + lrid)
                    || (lrid <= 0 && prevServer.contains(a[0])))) continue;
            String detail = line.contains("|") ? line.substring(line.indexOf('|') + 1) : "";
            detail = detail.replaceAll("\\|sid:\\d+", "").replaceAll("\\|rid:\\d+", "")
                    .replaceAll("\\|Joined:@[^|]*", "");
            // v1.6.1: project agents/workflow live in detail; if the
            // server row is missing them, push an upsert so Discover
            // detail shows what the client actually saved.
            String serverDetail = lrid > 0 ? haveDetailId.get("id:" + lrid)
                    : haveDetail.get(a[0]);
            if (onServer
                    && !(("projects".equals(table) || "spaces".equals(table)) && !copy && !detail.equals(serverDetail)))
                continue;
            String cleanDetail = detail;
            JSONObject bj = itemJson(a[0], cleanDetail, visOf(a, 2));
            if (("spaces".equals(table) || "projects".equals(table)) && bj != null) {
                try { if (lrid > 0) bj.put("id", lrid); } catch (Exception ignored) {}
            }
            jobs.add(new Object[]{table, bj});
        }
    }
    String syncFingerprint() {
        return prefs.getString("clientEmail", "") + "|" + prefs.getString("clientPlan", "")
                + "|" + prefs.getString("accountDisplayName", "")
                + "|" + prefs.getBoolean("githubConnected", false)
                + "|" + prefs.getString("githubUser", "")
                + "|" + prefs.getString("spaces", "")
                + "|" + prefs.getString("projects", "")
                + "|" + prefs.getString("media_items", "")
                + "|" + prefs.getString("serverSpaceIds", "");
    }
    void applySync(JSONObject o) {
        final String fpBefore = syncFingerprint();
        JSONObject mePre = o.optJSONObject("me");
        String acctPre = accountIdOf(mePre);
        if (!acctPre.isEmpty() && !acctPre.equals(activeAccount()))
            switchAccount(acctPre, mePre.optString("email"));
        retryTombstoneDeletes(o);
        applyingSync = true;
        try {
            JSONObject me = o.optJSONObject("me");
            if (me != null) {
                if (!me.optString("email").isEmpty())
                    prefs.edit().putString("clientEmail", me.optString("email")).apply();
                prefs.edit().putString("clientPlan", me.optString("plan", "FREE")).apply();
                if (!me.optString("name").isEmpty())
                    prefs.edit().putString("accountDisplayName", me.optString("name")).apply();
                // v1.7.0: GitHub Connected = server truth only
                // (github_tokens active). Old session provider/name
                // revived arasxjoe Connected after disconnect.
                JSONObject gh = me.optJSONObject("github");
                if (gh != null) {
                    if (gh.optBoolean("connected", false) && githubExplicitHere())
                        prefs.edit().putBoolean("githubConnected", true)
                                .putString("githubUser", gh.optString("login")).apply();
                    else if (!ghRevokePending())
                        clearGithubLocal();
                }
            }
            // v1.5.5: Hub shows only agents signed in on THIS device
            // (signedInAgents). The server agent list must never revive a
            // provider the client did not sign in here / already logged
            // out. Only template cleanup still runs against the server.
            JSONArray ag = o.optJSONArray("agents");
            if (ag != null) for (int i = 0; i < ag.length(); i++) {
                JSONObject x = ag.optJSONObject(i); if (x == null) continue;
                String[] d = x.optString("detail").split("\\|", -1);
                String cat = d.length > 0 && !d[0].isEmpty() ? d[0] : "Muse";
                if (isTemplateAgent(cat, x.optString("name")) || "GitHub".equals(cat))
                    api("DELETE", "agents&id=" + x.optInt("id"), null, r -> {});
            }
            applyTable(o, "spaces", "spaces");
            applyTable(o, "projects", "projects");
            applyTable(o, "media", "media_items");
            // remember server space ids for messages
            StringBuilder ids = new StringBuilder();
            JSONArray sp = o.optJSONArray("spaces");
            if (sp != null) for (int i = 0; i < sp.length(); i++) {
                JSONObject x = sp.optJSONObject(i); if (x == null) continue;
                String spName = x.optString("name");
                if (isTombstoned("spaces", spName)) continue;
                if (ids.length() > 0) ids.append("\n");
                ids.append(x.optInt("id"));
                pullMessages(spName, x.optInt("id"));
            }
            prefs.edit().putString("serverSpaceIds", ids.toString()).apply();
        } finally { applyingSync = false; }
        retryPendingUploads();
        // v1.7.5 ghost: applySync rebuilt WHATEVER screen was open on
        // every sync (title/card flash, scroll reset, form focus loss
        // mid-navigation). Rebuild only when visible data changed and
        // a data screen is open; forms/chat/detail pick it up on the
        // next user navigation (chat poll rebuilds on new messages).
        boolean dataScreen = "main".equals(screen) || "settingsPage".equals(screen)
                || "accounts".equals(screen) || "accountDetail".equals(screen);
        if (dataScreen && !fpBefore.equals(syncFingerprint())) {
            harvest(root);
            build();
        }
    }
    void applyTable(JSONObject o, String table, String key) {
        JSONArray arr = o.optJSONArray(table); if (arr == null) return;
        StringBuilder sb = new StringBuilder();
        Set<String> seen = new HashSet<>(), seenIds = new HashSet<>(), hidden = hiddenMediaSet();
        Set<String> prevServer = serverKnown(table), nowServer = new HashSet<>();
        // Legacy hiddenMedia is name-keyed: ambiguous same-name rows
        // must not all vanish; id tombstones decide those.
        Map<String, Integer> srvNameCount = new HashMap<>();
        for (int i = 0; i < arr.length(); i++) {
            JSONObject x0 = arr.optJSONObject(i);
            if (x0 != null) srvNameCount.put(x0.optString("name"),
                    srvNameCount.getOrDefault(x0.optString("name"), 0) + 1);
        }
        for (int i = 0; i < arr.length(); i++) {
            JSONObject x = arr.optJSONObject(i); if (x == null) continue;
            String name = x.optString("name");
            if (name.trim().isEmpty()) continue;
            int xid = x.optInt("id");
            nowServer.add(xid > 0 ? "id:" + xid : name);
            if (xid > 0 ? seenIds.contains("id:" + xid) : seen.contains(name)) continue;
            String d = x.optString("detail");
            boolean copy = d.contains("From Discover");
            // Tombstone wins over server until DELETE is confirmed.
            if (copy && isDeletedCopyId(table, name, xid)) continue;
            if (!copy && isTombstonedId(table, name, xid)) continue;
            if ("media".equals(table)) {
                if (!copy && hidden.contains(name)
                        && srvNameCount.getOrDefault(name, 0) == 1) continue;
                // Server record without a valid file never renders.
                if (x.has("file_ok") && x.optInt("file_ok") == 0) continue;
                // v1.5.6: old backends call local-uri records file_ok;
                // trust only an actual server storage file.
                if (!serverMediaHasFile(d)) continue;
                if (d.startsWith("storage/")) {
                    // v1.5.7 upload record detail:
                    // storage/<uid>/<file>|desc|tags|project|space
                    String[] dp = pad(d.split("\\|", -1), 5);
                    String localUri = "", lDesc = dp[1], lTags = dp[2], lProj = dp[3], lSpace = dp[4];
                    for (String ln : linesOf(key)) {
                        String[] la = pad(ln.split("\\|", -1), 8);
                        if (!la[0].equals(name)) continue;
                        if (la[7].startsWith("content://") || la[7].startsWith("file://")) localUri = la[7];
                        else if (la[1].startsWith("content://") || la[1].startsWith("file://")) localUri = la[1];
                        if (lDesc.isEmpty()) lDesc = la[3];
                        if (lTags.isEmpty()) lTags = la[4];
                        if (lProj.isEmpty()) lProj = la[5];
                        if (lSpace.isEmpty()) lSpace = la[6];
                    }
                    d = "https://agent-hub.biz.id/" + dp[0] + "|" + x.optString("visibility", "Private")
                            + "|" + (copy && lDesc.isEmpty() ? "From Discover" : lDesc)
                            + "|" + lTags + "|" + lProj + "|" + lSpace + "|" + localUri;
                } else if (!mediaLineHasFile(name + "|" + d)) continue;
            }
            // v1.6.5: server visibility column is truth. Detail field
            // could carry a stale Public (pre-v1.6.4 leftover form
            // value) and sync-push would resurrect a Private space
            // into Discover. Rewrite local vis from the column.
            if (("spaces".equals(table) || "projects".equals(table)) && !d.isEmpty()) {
                String[] dp2 = d.split("\\|", -1);
                if (dp2.length > 1) {
                    dp2[1] = "Public".equals(x.optString("visibility")) ? "Public" : "Private";
                    d = String.join("|", dp2);
                }
            }
            seen.add(name);
            if (xid > 0) seenIds.add("id:" + xid);
            if (sb.length() > 0) sb.append("\n");
            sb.append(name);
            if (!d.isEmpty()) sb.append("|").append(d);
            if (("projects".equals(table) || "media".equals(table)) && xid > 0)
                sb.append("|rid:").append(xid);
            // v1.6.4: joined Public space (member, not owner). Marker
            // blocks push-as-own and owner-delete; leave instead.
            if ("spaces".equals(table) && x.has("mine") && x.optInt("mine") == 0)
                sb.append("|Joined:@").append(x.optString("owner"));
            if ("spaces".equals(table) && x.optInt("id") > 0)
                sb.append("|sid:").append(x.optInt("id"));
        }
        // Keep local-only records the server does not know yet, unless
        // deleted here (tombstone/hidden/copy), deleted on server, or
        // server-storage media absent from the server response.
        for (String line : linesOf(key)) {
            String[] a = line.split("\\|", -1);
            int lrid = ridOfRecord(a);
            if (a[0].trim().isEmpty()) continue;
            if (lrid > 0 ? seenIds.contains("id:" + lrid)
                    : seen.contains(a[0]) && srvNameCount.getOrDefault(a[0], 0) == 1) continue;
            if (prevServer.contains("id:" + lrid)
                    || (lrid <= 0 && prevServer.contains(a[0]))) continue;
            boolean copy = line.contains("From Discover");
            if (copy && isDeletedCopyId(table, a[0], lrid)) continue;
            if (!copy && isTombstonedId(table, a[0], lrid)) continue;
            if ("media".equals(table) && !copy && lrid <= 0 && hidden.contains(a[0])) continue;
            if ("media".equals(table) && !mediaLineHasFile(line)) continue;
            if ("media".equals(table) && a.length > 1
                    && (a[1].startsWith("https://agent-hub.biz.id/storage/") || a[1].startsWith("storage/")))
                continue;
            seen.add(a[0]);
            if (lrid > 0) seenIds.add("id:" + lrid);
            if (sb.length() > 0) sb.append("\n");
            sb.append(line);
        }
        setServerKnown(table, nowServer);
        prefs.edit().putString(key, sb.toString()).apply();
    }
    int sidOfRecord(String[] x) {
        if (x == null) return 0;
        for (String f : x) if (f != null && f.startsWith("sid:"))
            try { return Integer.parseInt(f.substring(4)); } catch (Exception e) {}
        return 0;
    }
    String[] findSpaceBySid(int sid) {
        if (sid > 0) for (String[] x : spaces()) if (sidOfRecord(x) == sid) return x;
        return null;
    }
    // Unique id for a display name, or 0 when unknown/ambiguous.
    // Ambiguous names must never resolve to the first match.
    int uniqueSpaceId(String name) {
        Set<Integer> ids = new HashSet<>();
        for (String[] x : spaces()) if (x[0].equals(name) && sidOfRecord(x) > 0) ids.add(sidOfRecord(x));
        if (ids.isEmpty()) { // legacy serverSpaceIds name|id (pre-v1.6.7)
            for (String ln : prefs.getString("serverSpaceIds", "").split("\n")) {
                String[] a = ln.split("\\|", -1);
                if (a.length > 1 && a[0].equals(name))
                    try { ids.add(Integer.parseInt(a[1])); } catch (Exception e) {}
            }
        }
        return ids.size() == 1 ? ids.iterator().next() : 0;
    }
    boolean spaceNameAmbiguous(String name) {
        Set<Integer> ids = new HashSet<>(); int rows = 0;
        for (String[] x : spaces()) if (x[0].equals(name)) { rows++; if (sidOfRecord(x) > 0) ids.add(sidOfRecord(x)); }
        return ids.size() > 1 || (rows > 1 && ids.size() != rows);
    }
    void rememberSpaceId(String name, int id) {
        if (id <= 0 || name == null || name.isEmpty()) return;
        // serverSpaceIds is now an id-only list; the name->id binding
        // lives as a sid: marker on the space record itself.
        Set<String> ids = new LinkedHashSet<>();
        for (String ln : prefs.getString("serverSpaceIds", "").split("\n")) {
            String t = ln.trim();
            if (t.matches("\\d+")) ids.add(t);
        }
        ids.add(String.valueOf(id));
        prefs.edit().putString("serverSpaceIds", String.join("\n", ids)).apply();
        List<String[]> items = spaces();
        int candidates = 0;
        for (String[] x : items) if (x[0].equals(name) && sidOfRecord(x) == 0) candidates++;
        if (candidates != 1) return; // ambiguous: sync will stamp by id
        List<String> lines = new ArrayList<>();
        for (String[] x : items) {
            String line = String.join("|", x);
            if (x[0].equals(name) && sidOfRecord(x) == 0) line = line + "|sid:" + id;
            lines.add(line);
        }
        prefs.edit().putString("spaces", String.join("\n", lines)).apply();
    }
    int serverSpaceId(String name) { return uniqueSpaceId(name); }
    String chatKeySid(String acct, int sid) { return "chat_" + acct + "_s" + sid; }
    String chatKey(String space, int sid) {
        String acct = activeAccount();
        if (sid > 0) return chatKeySid(acct, sid);
        int u = uniqueSpaceId(space);
        if (u > 0) return chatKeySid(acct, u);
        // Local-only / ambiguous: account-scoped name key, never shared
        // across accounts; remapped once a unique sid is known.
        return "chat_" + acct + "_n_" + Integer.toHexString(space.hashCode());
    }
    void remapLegacyChats(String acct) {
        if (acct == null || acct.isEmpty()) return;
        for (String k : new ArrayList<>(prefs.getAll().keySet())) {
            if (!k.startsWith("chat_") || k.startsWith("chat_u") || k.startsWith("chat_e:")) continue;
            String name = k.substring(5);
            Object v = prefs.getAll().get(k);
            if (!(v instanceof String)) continue;
            int sid = uniqueSpaceId(name);
            SharedPreferences.Editor ed = prefs.edit().remove(k);
            String nk = sid > 0 ? chatKeySid(acct, sid) : "legacy_unmapped_" + name;
            if (prefs.getString(nk, "").isEmpty()) ed.putString(nk, (String) v);
            else if (!nk.startsWith("legacy_unmapped_"))
                ed.putString("legacy_unmapped_" + name, (String) v);
            ed.apply();
        }
    }
    void pullMessages(String space, int sid) {
        if (sid <= 0) return;
        pullMessagesRaw(space, sid);
    }
    void pullMessagesRaw(String space, int sid) {
        final String tok = sessionToken();
        final int ep = sessionEpoch;
        final String acct = activeAccount();
        if (tok.isEmpty() || acct.isEmpty()) return;
        new Thread(() -> {
            try {
                HttpsURLConnection c = (HttpsURLConnection) new URL(
                        "https://agent-hub.biz.id/api.php?action=messages&space_id=" + sid).openConnection();
                c.setConnectTimeout(8000); c.setReadTimeout(8000);
                c.setRequestProperty("Authorization", "Bearer " + tok);
                BufferedReader r = new BufferedReader(new InputStreamReader(c.getInputStream(), "UTF-8"));
                StringBuilder sb = new StringBuilder(); String line;
                while ((line = r.readLine()) != null) sb.append(line);
                JSONArray arr = new JSONArray(sb.toString());
                if (arr.length() == 0) return;
                StringBuilder out = new StringBuilder();
                for (int i = 0; i < arr.length(); i++) {
                    JSONObject x = arr.optJSONObject(i); if (x == null) continue;
                    // v1.6.7 P0-3: sender comes from server session
                    // fields (mine/sender), never a client body prefix.
                    String b = x.optString("body");
                    // v1.6.8: sender label is the account display name
                    // (server-stamped), never the email username.
                    // v1.7.3 Joe: chat id = client email.
                    String myEmail = prefs.getString("clientEmail", "");
                    String sender = myEmail.isEmpty() ? "You" : myEmail;
                    if (x.has("mine") || !x.optString("sender").isEmpty()) {
                        sender = x.optInt("mine") == 1 ? sender : x.optString("sender", sender);
                    } else {
                        int sep = b.indexOf("||");
                        if (sep > 0 && sep < 80) { sender = b.substring(0, sep); b = b.substring(sep + 2); }
                    }
                    if (out.length() > 0) out.append("\n");
                    out.append(sender).append("||").append(clean(b));
                }
                final int count = arr.length();
                final String chatPayload = out.toString();
                runOnUiThread(() -> {
                    if (ep != sessionEpoch || !acct.equals(activeAccount())) return;
                    // Only adopt server chat when local is empty or shorter (no loss).
                    int local = userMessages(space, sid).size();
                    // Shared Public space: server is the truth so other
                    // clients' messages always land. Own space keeps
                    // the no-loss rule.
                    String[] rec = findSpaceBySid(sid);
                    if (rec == null) rec = findSpace(space);
                    boolean joined = String.join("|", rec).contains("Joined:@");
                    boolean shared = joined || "Public".equals(visOf(rec, 2));
                    // v1.6.5: shared space = server truth merged with
                    // local-only extras (unsent), deduped by sender|body.
                    // Owner no longer misses member messages just
                    // because local count was higher.
                    String merged = chatPayload;
                    if (shared) {
                        // v1.6.6: server order is truth. Local extras
                        // only count when they sit AFTER the last
                        // local message the server already has, and
                        // dedupe is by body (local "You" vs server
                        // account name made the same "tes" survive
                        // twice and land after newer messages, so
                        // the Space preview showed stale "tes").
                        Set<String> haveBody = new HashSet<>();
                        for (String ln : chatPayload.split("\n")) {
                            String[] p = ln.split("\\|\\|", 2);
                            if (p.length == 2) haveBody.add(p[1]);
                        }
                        List<String[]> localMsgs = userMessages(space, sid);
                        int lastKnown = -1;
                        for (int i = 0; i < localMsgs.size(); i++)
                            if (haveBody.contains(localMsgs.get(i)[2])) lastKnown = i;
                        StringBuilder mb = new StringBuilder(chatPayload);
                        for (int i = lastKnown + 1; i < localMsgs.size(); i++) {
                            String[] m = localMsgs.get(i);
                            if (haveBody.contains(m[2])) continue;
                            haveBody.add(m[2]);
                            if (mb.length() > 0) mb.append("\n");
                            mb.append(m[0]).append("||").append(m[2]);
                        }
                        merged = mb.toString();
                    }
                    boolean changed = !merged.equals(prefs.getString(chatKey(space, sid), ""));
                    if ((shared || count >= local) && changed) {
                        prefs.edit().putString(chatKey(space, sid), merged).apply();
                        if ("spaceChat".equals(screen) && sid == paramSid) { harvest(root); build(); }
                    }
                });
            } catch (Exception ignored) {}
        }).start();
    }
    void pushMessage(String space, int sidHint, String body) {
        if (sessionToken().isEmpty() || activeAccount().isEmpty()) return;
        int sid = sidHint > 0 ? sidHint : serverSpaceId(space);
        if (sid > 0) { postMessage(space, sid, body); return; }
        if (spaceNameAmbiguous(space)) {
            toastNow("Message not sent \u00b7 duplicate space name, reopen the space",
                    Toast.LENGTH_LONG);
            return;
        }
        api("GET", "sync", null, o -> {
            int found = 0, matches = 0;
            JSONArray sp = o == null ? null : o.optJSONArray("spaces");
            if (sp != null) for (int i = 0; i < sp.length(); i++) {
                JSONObject x = sp.optJSONObject(i);
                if (x != null && space.equals(x.optString("name"))) { found = x.optInt("id"); matches++; }
            }
            if (matches == 1 && found > 0) {
                rememberSpaceId(space, found);
                postMessage(space, found, body);
            } else {
                toastNow("Message not sent \u00b7 space not synced yet",
                        Toast.LENGTH_LONG);
            }
        });
    }
    void postMessage(String space, int sid, String body) {
        try { JSONObject b = new JSONObject(); b.put("space_id", sid);
            // v1.6.7: no sender/from field; server stamps sender from
            // session. client_message_id makes retries idempotent.
            b.put("content", body);
            b.put("client_message_id", java.util.UUID.randomUUID().toString());
            api("POST", "messages", b, o -> {
                if (o == null)
                    toastNow("Message not sent \u00b7 check connection",
                            Toast.LENGTH_LONG);
                else pullMessages(space, sid);
            }); } catch (Exception ignored) {}
    }
    void revokeSession() {
        if (!sessionToken().isEmpty()) api("POST", "logout", new JSONObject(), o -> {});
        clearSession();
    }

    void harvest(View v) {
        if (v == null) return;
        if (v.getTag() instanceof String) {
            String k = (String) v.getTag();
            if (v instanceof EditText) form.put(k, ((EditText) v).getText().toString());
            else if (v instanceof Spinner) formPos.put(k, ((Spinner) v).getSelectedItemPosition());
        }
        if (v instanceof ViewGroup) {
            ViewGroup g = (ViewGroup) v;
            for (int i = 0; i < g.getChildCount(); i++) harvest(g.getChildAt(i));
        }
    }

    boolean hideBottomNav() {
        return Arrays.asList(
                "addAccount", "loginSuccess", "createSpace", "addMedia",
                "mediaDetail", "createProject", "projectDetail", "discoverDetail",
                "githubAuthorize"
        ).contains(screen);
    }

    @Override
    public void onBackPressed() {
        if (viewPopupOpen) {
            viewPopupOpen = false;
            build();
            return;
        }
        if ("spaceChat".equals(screen) && selectedMsg >= 0) {
            selectedMsg = -1;
            build();
            return;
        }
        if (!"main".equals(screen)) {
            harvest(root);
            screen = backTo.equals(screen) ? "main" : backTo;
            if ("main".equals(screen)) backTo = "main";
            build();
        } else {
            super.onBackPressed();
        }
    }

    void go(String scr, String back) {
        harvest(root);
        viewPopupOpen = false;
        screen = scr;
        backTo = back;
        build();
    }

    // v1.7.5 ghost: NO native Toast. The system toast window painted
    // over the next screen (ghost toast in Joe's video) and cancel()
    // raced the swap. Every toast is the in-app box on the current
    // root: toastNow queues it, build() shows it on the NEW root, and
    // if no build follows within 60ms it shows on the current root.
    View toastBox = null;
    int pendingToastMs = 1500;
    void toastNow(String msg, int dur) {
        pendingToast = msg;
        pendingToastMs = dur == Toast.LENGTH_LONG ? 2600 : 1500;
        handler.removeCallbacksAndMessages("toastshow");
        handler.postDelayed(() -> showToast(), "toastshow", 60);
    }
    void toast1(String msg) { pendingToast = msg; pendingToastMs = 1500; }

    void showToast() {
        if (pendingToast.isEmpty() || root == null) return;
        final String m = pendingToast;
        pendingToast = "";
        if (toastBox != null && toastBox.getParent() instanceof ViewGroup)
            ((ViewGroup) toastBox.getParent()).removeView(toastBox);
        toastBox = null;
        LinearLayout box = row();
        box.setPadding(dp(16), dp(9), dp(18), dp(9));
        box.setBackground(shapeFlat(0xFF14C36E, 22));
        box.setElevation(0);
        add(box, iconView(Icons.glyph(this, "check", 0xFF042212, 15), 15), 15, 15, 0, 0, 7, 0);
        add(box, tv(m, 13f, 0xFF042212, 700), -2, -2, 0, 0, 0, 0);
        FrameLayout.LayoutParams p = new FrameLayout.LayoutParams(-2, -2);
        p.gravity = Gravity.TOP | Gravity.CENTER_HORIZONTAL;
        p.topMargin = dp(48);
        box.setLayerType(View.LAYER_TYPE_NONE, null);
        root.addView(box, p);
        toastBox = box;
        final FrameLayout toastRoot = root;
        final int gen = buildGen;
        handler.removeCallbacksAndMessages("toast");
        handler.postDelayed(() -> {
            if (gen == buildGen) toastRoot.removeView(box);
            if (toastBox == box) toastBox = null;
        }, "toast", pendingToastMs);
    }

    // v1.6.8: recursively stop animations so no old view keeps
    // painting into the new frame.
    void killAnims(View v) {
        if (v == null) return;
        v.clearAnimation();
        v.animate().cancel();
        if (android.os.Build.VERSION.SDK_INT >= 21) v.setStateListAnimator(null);
        v.setPressed(false);
        if (v instanceof ViewGroup) {
            ViewGroup g = (ViewGroup) v;
            for (int i = 0; i < g.getChildCount(); i++) killAnims(g.getChildAt(i));
        }
    }
    // v1.7.5 ghost: zero elevation/translationZ/shadow animators on
    // the whole new tree so no card shadow smears across the swap.
    void flatten(View v) {
        if (v == null) return;
        if (android.os.Build.VERSION.SDK_INT >= 21) {
            v.setElevation(0);
            v.setTranslationZ(0);
            v.setStateListAnimator(null);
        }
        v.setLayerType(View.LAYER_TYPE_NONE, null);
        if (v instanceof ViewGroup) {
            ViewGroup g = (ViewGroup) v;
            for (int i = 0; i < g.getChildCount(); i++) flatten(g.getChildAt(i));
        }
    }
    void dismissActiveDialog() {
        if (activeDialog != null) {
            Dialog d = activeDialog; activeDialog = null;
            try { if (d.isShowing()) d.dismiss(); } catch (Exception ignored) {}
        }
    }
    // Every dialog registers here: one at a time, no window animation,
    // dismissed by build() so it can never ghost over the next screen.
    Dialog newDialog() {
        // v1.6.9 CRASH ROOT: this called itself recursively
        // (StackOverflowError on every dialog in v1.6.8).
        dismissActiveDialog();
        final Dialog d = new Dialog(this);
        activeDialog = d;
        d.setOnDismissListener(x -> { if (activeDialog == d) activeDialog = null; });
        if (d.getWindow() != null) {
            d.getWindow().setWindowAnimations(0);
            // v1.7.6 ghost: no dim fade either; dialog appears and
            // leaves in the same frame as the screen under it.
            d.getWindow().setDimAmount(0f);
        }
        return d;
    }
    // Crash trace to a private file (stack + version + screen only,
    // no tokens/PII), chained to the default handler. Next crash is
    // diagnosable from Settings instead of guessed.
    void installCrashHandler() {
        final Thread.UncaughtExceptionHandler prev =
                Thread.getDefaultUncaughtExceptionHandler();
        Thread.setDefaultUncaughtExceptionHandler((t, e) -> {
            try {
                StringBuilder sb = new StringBuilder();
                sb.append(APP_VERSION).append(" screen=").append(screen)
                  .append(" tab=").append(tab).append("\n");
                java.io.StringWriter sw = new java.io.StringWriter();
                e.printStackTrace(new java.io.PrintWriter(sw));
                String trace = sw.toString();
                if (trace.length() > 8000) trace = trace.substring(0, 8000);
                sb.append(trace);
                File f = new File(getFilesDir(), "last_crash.txt");
                FileOutputStream fos = new FileOutputStream(f);
                fos.write(sb.toString().getBytes("UTF-8")); fos.close();
            } catch (Exception ignored) {}
            if (prev != null) prev.uncaughtException(t, e);
        });
    }
    boolean building = false, rebuildQueued = false;
    void build() {
        if (destroyed || isFinishing()) return; // no UI after destroy
        // v1.7.5 ghost: render() side effects / async callbacks calling
        // build() mid-build swapped roots twice in one frame. Queue one
        // rebuild for after this frame instead.
        if (building) { rebuildQueued = true; return; }
        building = true;
        try { buildInner(); } finally {
            building = false;
            if (rebuildQueued) {
                rebuildQueued = false;
                // v1.7.6 ghost: coalesce queued rebuilds into ONE
                // post-frame swap, never a burst of flashes.
                handler.removeCallbacksAndMessages("rebuild");
                handler.postDelayed(() -> build(), "rebuild", 16);
            }
        }
    }
    void buildInner() {
        // v1.6.8 ghost fix (systematic, all screens/dialogs/scroll):
        // 1) generation++ invalidates async UI callbacks of old screen
        // 2) dialog of old screen dismissed, pending handler work of
        //    old screen cancelled (chat poll / discover debounce /
        //    toast timer re-register in render if still needed)
        // 3) old tree detached from window + animations killed
        // 4) opaque window bg + clipped scroll area, fresh scroll pos
        buildGen++;
        dismissActiveDialog();
        toastBox = null; // in-app toast lived on old root, detached with it
        handler.removeCallbacksAndMessages(null);
        // v1.7.0 ghost: build the new root DETACHED, swap container
        // child once at the end. Emptying old root/container before
        // render let a mid-render frame paint old+new titles mixed.
        final FrameLayout oldRoot = root;
        if (getWindow() != null) {
            getWindow().setWindowAnimations(0);
            getWindow().setBackgroundDrawable(new ColorDrawable(
                    "githubAuthorize".equals(screen) ? 0xFFF6F8FA : bg()));
        }
        root = new FrameLayout(this);
        root.setClipChildren(true);
        root.setClipToPadding(true);
        boolean ghAuth = "githubAuthorize".equals(screen);
        if (ghAuth) {
            root.setBackgroundColor(light ? 0xFFFFFFFF : 0xFFF6F8FA);
        } else if (light) {
            root.setBackground(new GradientDrawable(GradientDrawable.Orientation.TL_BR,
                    new int[]{0xFFE6FCF7, 0xFFF1F5FF, 0xFFFFF5E8}));
        } else {
            root.setBackgroundColor(bg());
        }

        if (!ghAuth) {
            int ga = light ? 0x34 : 0x20;
            int[][] glows = {
                    {ga << 24 | (light ? 0x00C9B7 : 0x00D8C8), -65, -55, 250},
                    {ga << 24 | (light ? 0x8B5CF6 : 0x7028E4), 210, 260, 260},
                    {ga << 24 | (light ? 0xFF9820 : 0xFF7A18), -70, 540, 250}
            };
            for (int[] g : glows) {
                View v = new View(this);
                GradientDrawable gd = new GradientDrawable();
                gd.setShape(GradientDrawable.OVAL);
                gd.setGradientType(GradientDrawable.RADIAL_GRADIENT);
                gd.setGradientRadius(dp(g[3] / 2f));
                gd.setColors(new int[]{g[0], g[0] & 0x00FFFFFF});
                v.setBackground(gd);
                FrameLayout.LayoutParams p = new FrameLayout.LayoutParams(dp(g[3]), dp(g[3]));
                p.leftMargin = dp(g[1]);
                p.topMargin = dp(g[2]);
                root.addView(v, p);
            }
        }

        LinearLayout main = col();
        root.addView(main, new FrameLayout.LayoutParams(-1, -1));

        // 1. Fixed non-overlapping top header zone (OUTSIDE ScrollView)
        topBar = col();
        topBar.setClipChildren(true);
        add(main, topBar, -1, -2, 0, 0, 0, 0);

        // 2. Scrollable content area (clipped strictly between topBar and bottomDock/nav)
        scrollView = new ScrollView(this);
        scrollView.setFillViewport(true);
        scrollView.setVerticalScrollBarEnabled(false);
        scrollView.setOverScrollMode(View.OVER_SCROLL_NEVER);
        scrollView.setClipChildren(true);
        scrollView.setClipToPadding(true);
        scrollView.scrollTo(0, 0);
        content = col();
        content.setClipChildren(true);
        boolean hasFloatingBottom = "main".equals(screen) && Arrays.asList("Hub", "Space", "Media", "Project", "Discover").contains(tab);
        int bottomPad = "spaceChat".equals(screen) ? dp(12) : (hasFloatingBottom ? dp(82) : dp(22));
        content.setPadding(dp(18), dp(4), dp(18), bottomPad);
        scrollView.addView(content, new FrameLayout.LayoutParams(-1, -2));
        LinearLayout.LayoutParams svp = new LinearLayout.LayoutParams(-1, 0);
        svp.weight = 1;
        main.addView(scrollView, svp);

        // 3. Fixed bottom dock (Chat composer, Accounts Log out all, etc.)
        bottomDock = col();
        add(main, bottomDock, -1, -2, 0, 0, 0, 0);

        // 4. Bottom Navigation Bar (hidden on all form & detail screens per locked mockups)
        if (!hideBottomNav()) {
            View nb = new View(this);
            nb.setBackgroundColor(light ? 0x260F172A : 0x2AFFFFFF);
            add(main, nb, -1, -2, 0, 0, 0, 0);
            nb.getLayoutParams().height = Math.max(1, dp(0.8f));

            LinearLayout nav = row();
            nav.setBackgroundColor(light ? 0xF7FFFFFF : 0xFF0C0D16);
            String[] menus = {"Hub", "Space", "Media", "Project", "Discover", "Settings"};
            for (int i = 0; i < 6; i++) {
                final String m = menus[i];
                boolean active = m.equals(tab);
                int col = active ? tealText() : (light ? 0xFF64748B : 0xFF8E90A2);
                LinearLayout item = col();
                item.setGravity(Gravity.CENTER);
                item.setPadding(0, dp(7), 0, dp(7));
                add(item, iconView(Icons.nav(this, m, col), 20), 20, 20, 0, 0, 0, 3);
                TextView lb = tv(m, 9.5f, col, active ? 700 : 500);
                lb.setGravity(Gravity.CENTER);
                add(item, lb, -1, -2, 0, 0, 0, 0);
                item.setOnClickListener(v -> {
                    if ("main".equals(screen) && m.equals(tab) && !viewPopupOpen) return;
                    viewPopupOpen = false;
                    tab = m;
                    screen = "main";
                    backTo = "main";
                    selectedMsg = -1;
                    build();
                });
                LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, -2);
                p.weight = 1;
                nav.addView(item, p);
                if (i < 5) {
                    View vDiv = new View(this);
                    vDiv.setBackgroundColor(light ? 0x160F172A : 0x1AFFFFFF);
                    LinearLayout.LayoutParams vp = new LinearLayout.LayoutParams(Math.max(1, dp(0.8f)), dp(34));
                    vp.gravity = Gravity.CENTER_VERTICAL;
                    nav.addView(vDiv, vp);
                }
            }
            add(main, nav, -1, -2, 0, 0, 0, 0);
        }

        // Render screen contents into topBar, content, bottomDock, and root overlays
        render();

        // 5. Small 3D raised '+' FAB on Hub, Space, Media, Project main tabs
        if ("main".equals(screen) && Arrays.asList("Hub", "Space", "Media", "Project").contains(tab)) {
            ImageView plus = iconView(Icons.fab3D(this, 46, light), 46);
            plus.setElevation(0);
            FrameLayout.LayoutParams p = new FrameLayout.LayoutParams(dp(46), dp(46));
            p.gravity = Gravity.BOTTOM | Gravity.END;
            p.rightMargin = dp(18);
            p.bottomMargin = dp(70);
            root.addView(plus, p);
            plus.setOnClickListener(v -> {
                form.clear();
                formPos.clear();
                pickedUri = "";
                pickedName = "";
                spacePhotoUri = "";
                spacePhotoName = "";
                workflowName = "";
                // v1.6.1: Saved agents belong to one Create Project form,
                // never prefilled from a previous project.
                prefs.edit().remove("projSavedAgents").apply();
                mediaTags.clear();
                checkedAgents.clear();
                addOpen = false;
                viewPopupOpen = false;
                // v1.6.5: every new Space starts Private; a previous
                // Public pick must never carry into the next create.
                spaceVis = "Private";
                screen = "Hub".equals(tab) ? "addAccount" : "Space".equals(tab) ? "createSpace" : "Media".equals(tab) ? "addMedia" : "createProject";
                backTo = "main";
                build();
            });
        }

        // v1.6.9: single container, exactly one child. Assertion is
        // a log, never a production crash.
        if (appContainer == null) {
            appContainer = new FrameLayout(this);
            setContentView(appContainer);
        }
        // v1.7.1 ghost: opaque container, new root measured/laid out
        // BEFORE swap so the first painted frame is already complete
        // (no half-layout frame mixing old/new titles), old root
        // hidden+emptied before detach.
        appContainer.setBackgroundColor(ghAuth ? 0xFFF6F8FA : bg());
        appContainer.setLayerType(View.LAYER_TYPE_NONE, null);
        root.setLayerType(View.LAYER_TYPE_NONE, null);
        int cw = appContainer.getWidth(), chh = appContainer.getHeight();
        if (cw > 0 && chh > 0) {
            root.measure(View.MeasureSpec.makeMeasureSpec(cw, View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(chh, View.MeasureSpec.EXACTLY));
            root.layout(0, 0, cw, chh);
        }
        flatten(root);
        // v1.7.6 ghost: atomic swap in one frame. Old root is
        // detached (not GONE first, which requested an extra layout
        // pass painting old+new), emptied after detach; container
        // clips to padding and repaints fully.
        if (oldRoot != null) killAnims(oldRoot);
        appContainer.setClipToPadding(true);
        appContainer.removeAllViews();
        appContainer.addView(root, new FrameLayout.LayoutParams(-1, -1));
        if (oldRoot != null && oldRoot != root) oldRoot.removeAllViews();
        appContainer.requestLayout();
        if (appContainer.getChildCount() != 1)
            android.util.Log.w("AgentHub", "container childCount="
                    + appContainer.getChildCount());
        root.invalidate();
        appContainer.setClipChildren(true);
        appContainer.invalidate();
        appContainer.postInvalidate();
        showToast();
    }

    View themeToggle() {
        LinearLayout t = row();
        t.setPadding(dp(4), dp(3), dp(4), dp(3));
        t.setBackground(shapeStroke(light ? 0xFFE2E8F0 : 0xFF232533, 15, light ? 0xFFCBD5E1 : 0xFF4A4D62, 1f));
        if (light) {
            FrameLayout knob = new FrameLayout(this);
            knob.setBackground(oval(0xFFFFFFFF));
            ImageView sun = iconView(Icons.glyph(this, "sun", 0xFFF59E0B, 13), 13);
            FrameLayout.LayoutParams sp = new FrameLayout.LayoutParams(dp(13), dp(13), Gravity.CENTER);
            knob.addView(sun, sp);
            add(t, knob, 21, 21, 0, 0, 5, 0);
            add(t, iconView(Icons.glyph(this, "moon", 0xFF64748B, 13), 13), 13, 13, 1, 0, 3, 0);
        } else {
            add(t, iconView(Icons.glyph(this, "sun", 0xFFFFC72C, 14), 14), 14, 14, 3, 0, 5, 0);
            FrameLayout knob = new FrameLayout(this);
            knob.setBackground(oval(0xFFFFFFFF));
            ImageView moon = iconView(Icons.glyph(this, "moon", 0xFF14151F, 12), 12);
            FrameLayout.LayoutParams mp = new FrameLayout.LayoutParams(dp(12), dp(12), Gravity.CENTER);
            knob.addView(moon, mp);
            add(t, knob, 21, 21, 0, 0, 0, 0);
        }
        t.setOnClickListener(v -> {
            harvest(root);
            light = !light;
            prefs.edit().putBoolean("light", light).putString("themeMode", light ? "light" : "dark").apply();
            build();
        });
        return t;
    }

    /** Utility top bar with subtle version on left and theme toggle on right. */
    void addUtilityRow() {
        LinearLayout head = row();
        head.setPadding(dp(18), dp(10), dp(18), dp(2));
        TextView ver = tv(APP_VERSION, 11f, muted(), 500);
        ver.setAlpha(0.65f);
        add(head, ver, -2, -2, 0, 0, 0, 0);
        spacer(head);
        add(head, themeToggle(), -2, -2, 0, 0, 0, 0);
        add(topBar, head, -1, -2, 0, 0, 0, 0);
    }

    /** Fixed page header for main tabs (Hub, Space, Media, Project, Discover, Settings). */
    void addMainHeader(String titleText, String subtitleText) {
        addUtilityRow();
        TextView t = tv(titleText, 25f, fg(), 700);
        t.setGravity(Gravity.CENTER);
        if (light) {
            t.getPaint().setShader(new LinearGradient(0, 0, dp(280), 0,
                    new int[]{0xFF0F172A, 0xFF00796B, 0xFF4338CA}, null, Shader.TileMode.CLAMP));
        }
        add(topBar, t, -1, -2, 18, 0, 18, subtitleText == null ? 10 : 3);
        if (subtitleText != null) {
            TextView sub = tv(subtitleText, 11.5f, muted(), 400);
            sub.setGravity(Gravity.CENTER);
            add(topBar, sub, -1, -2, 18, 0, 18, 10);
        }
    }

    /** Fixed subpage header with version row + '<  Title' row (Add Account, Settings subpages). */
    void addBackHeaderWithVer(String titleText, String to) {
        addUtilityRow();
        LinearLayout r = row();
        r.setPadding(dp(14), dp(2), dp(18), dp(10));
        FrameLayout backWrap = new FrameLayout(this);
        ImageView b = iconView(Icons.glyph(this, "chevLeft", fg(), 20), 20);
        backWrap.addView(b, new FrameLayout.LayoutParams(dp(20), dp(20), Gravity.CENTER));
        add(r, backWrap, 32, 32, 0, 0, 4, 0);
        backWrap.setOnClickListener(v -> go(to, "main"));
        TextView t = tv(titleText, 21f, fg(), 700);
        t.setGravity(Gravity.CENTER);
        weight(r, t);
        add(r, new View(this), 36, 1, 0, 0, 0, 0);
        add(topBar, r, -1, -2, 0, 0, 0, 0);
    }

    /** Compact single-row fixed header '<  Title  [extra] [themeToggle]' for dense forms & detail pages. */
    void addCompactFormHeader(String titleText, String to, View extraRight) {
        LinearLayout r = row();
        r.setPadding(dp(12), dp(10), dp(14), dp(8));
        FrameLayout backWrap = new FrameLayout(this);
        ImageView b = iconView(Icons.glyph(this, "chevLeft", fg(), 19), 19);
        backWrap.addView(b, new FrameLayout.LayoutParams(dp(19), dp(19), Gravity.CENTER));
        add(r, backWrap, 32, 32, 0, 0, 4, 0);
        backWrap.setOnClickListener(v -> go(to, "main"));

        TextView t = tv(titleText, 17f, fg(), 700);
        t.setGravity(Gravity.CENTER);
        t.setMaxLines(1);
        t.setEllipsize(TextUtils.TruncateAt.END);
        weight(r, t);

        if (extraRight != null) add(r, extraRight, -2, -2, 4, 0, 6, 0);
        add(r, themeToggle(), -2, -2, 0, 0, 0, 0);
        add(topBar, r, -1, -2, 0, 0, 0, 0);
    }

    /** Fixed search bar inside topBar so Title + Search never disappear or overlap on scroll. */
    EditText addFixedSearchBox(String hint, String initialVal, boolean withMagnifier, boolean bordered, java.util.function.Consumer<String> onChange) {
        LinearLayout r = row();
        int bgCol = bordered ? (light ? 0xFFFFFFFF : 0xFF181926) : (light ? 0xFFE5EAF2 : 0xFF2B2C34);
        r.setBackground(bordered
                ? shapeStroke(bgCol, 21, light ? 0xFFCBD5E1 : 0xFF36384E, 1f)
                : shapeFlat(bgCol, 21));
        r.setPadding(dp(14), 0, dp(10), 0);
        if (withMagnifier) {
            add(r, iconView(Icons.glyph(this, "search", muted(), 16), 16), 16, 16, 0, 0, 8, 0);
        }
        EditText e = new EditText(this);
        e.setHint(hint);
        e.setHintTextColor(muted());
        e.setTextColor(fg());
        e.setSingleLine(true);
        e.setMaxLines(1);
        e.setTextSize(TypedValue.COMPLEX_UNIT_DIP, 13f);
        e.setTypeface(tf(400));
        e.setBackgroundColor(0);
        e.setPadding(0, dp(9), 0, dp(9));
        if (initialVal != null && !initialVal.isEmpty()) {
            e.setText(initialVal);
            e.setSelection(initialVal.length());
        }
        weight(r, e);

        FrameLayout clearBtn = new FrameLayout(this);
        clearBtn.setBackground(oval(light ? 0xFFCBD5E1 : 0xFF424452));
        clearBtn.addView(iconView(Icons.glyph(this, "close", 0xFFFFFFFF, 10), 10),
                new FrameLayout.LayoutParams(dp(10), dp(10), Gravity.CENTER));
        clearBtn.setVisibility((initialVal != null && !initialVal.isEmpty()) ? View.VISIBLE : View.GONE);
        add(r, clearBtn, 20, 20, 6, 0, 2, 0);
        clearBtn.setOnClickListener(v -> e.setText(""));

        e.addTextChangedListener(new TextWatcher() {
            public void beforeTextChanged(CharSequence a, int b, int c, int d) {}
            public void onTextChanged(CharSequence a, int b, int c, int d) {
                String val = a.toString();
                clearBtn.setVisibility(val.isEmpty() ? View.GONE : View.VISIBLE);
                onChange.accept(val);
            }
            public void afterTextChanged(Editable a) {}
        });
        add(topBar, r, -1, -2, 18, 0, 18, 10);
        return e;
    }

    void sectionLabel(LinearLayout parent, String s) {
        TextView t = tv(s, 11f, light ? 0xFF00796B : 0xFF8F91A2, 600);
        t.setLetterSpacing(0.05f);
        add(parent, t, -1, -2, 0, 4, 0, 6);
    }

    void fieldLabel(String s) {
        add(content, tv(s, 11.5f, light ? 0xFF475569 : 0xFF9A9CA8, 500), -1, -2, 2, 6, 0, 4);
    }

    EditText singleField(String hint, String tag, boolean tealFocusBorder) {
        EditText e = new EditText(this);
        e.setHint(hint);
        e.setHintTextColor(muted());
        e.setTextColor(fg());
        e.setTag(tag);
        e.setSingleLine(true);
        e.setMaxLines(1);
        e.setEllipsize(TextUtils.TruncateAt.END);
        e.setTextSize(TypedValue.COMPLEX_UNIT_DIP, 13.5f);
        e.setTypeface(tf(400));
        if (form.containsKey(tag)) e.setText(form.get(tag));
        e.setPadding(dp(14), dp(10), dp(14), dp(10));
        e.setBackground(tealFocusBorder
                ? shapeStroke(fieldBg(), 12, teal, 1.2f)
                : shape(fieldBg(), 12));
        add(content, e, -1, -2, 0, 0, 0, 8);
        return e;
    }

    EditText multiField(String hint, String tag, int minHeightDp) {
        EditText e = new EditText(this);
        e.setHint(hint);
        e.setHintTextColor(muted());
        e.setTextColor(fg());
        e.setTag(tag);
        e.setGravity(Gravity.TOP | Gravity.START);
        e.setMinHeight(dp(minHeightDp));
        e.setMaxLines(3);
        e.setTextSize(TypedValue.COMPLEX_UNIT_DIP, 13.5f);
        e.setTypeface(tf(400));
        if (form.containsKey(tag)) e.setText(form.get(tag));
        e.setPadding(dp(14), dp(10), dp(14), dp(10));
        e.setBackground(shape(fieldBg(), 12));
        add(content, e, -1, -2, 0, 0, 0, 8);
        return e;
    }

    TextView primaryBtn(String s, boolean darkText) {
        TextView btn = tv(s, 14.5f, darkText ? 0xFF041820 : 0xFFFFFFFF, 700);
        btn.setGravity(Gravity.CENTER);
        btn.setPadding(0, dp(12), 0, dp(12));
        btn.setBackground(gradBtn(13));
        add(content, btn, -1, -2, 0, 8, 0, 10);
        return btn;
    }

    TextView whiteBtn(String s) {
        TextView btn = tv(s, 14.5f, 0xFF11121A, 700);
        btn.setGravity(Gravity.CENTER);
        btn.setPadding(0, dp(12), 0, dp(12));
        btn.setBackground(shapeStroke(0xFFFFFFFF, 13, 0x22000000, 1f));
        add(content, btn, -1, -2, 0, 8, 0, 10);
        return btn;
    }

    TextView redBtn(String s, boolean fill) {
        TextView btn = tv(s, 14f, fill ? 0xFFFFFFFF : 0xFFFF6B7A, 700);
        btn.setGravity(Gravity.CENTER);
        btn.setPadding(0, dp(11.5f), 0, dp(11.5f));
        btn.setBackground(fill
                ? shapeFlat(red, 13)
                : shapeStroke(light ? 0xFFFFF1F2 : 0xFF28131B, 13, 0xFFCC3B4C, 1f));
        add(content, btn, -1, -2, 0, 6, 0, 8);
        return btn;
    }

    void hairline(LinearLayout parent, float leftDp) {
        View line = new View(this);
        line.setBackgroundColor(lineCol());
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(-1, Math.max(1, dp(0.8f)));
        p.setMargins(dp(leftDp), 0, 0, 0);
        parent.addView(line, p);
    }

    FrameLayout avatar(String name, int sizeDp, int color, boolean dot) {
        FrameLayout f = new FrameLayout(this);
        String letter = (name == null || name.isEmpty()) ? "?" : name.substring(0, 1).toUpperCase();
        TextView av = tv(letter, sizeDp * 0.42f, color == 0xFFFFFFFF ? 0xFF111111 : 0xFFFFFFFF, 700);
        av.setGravity(Gravity.CENTER);
        av.setBackground(oval(color));
        f.addView(av, new FrameLayout.LayoutParams(dp(sizeDp), dp(sizeDp)));
        if (dot) {
            int dotSz = Math.max(10, Math.round(sizeDp * 0.28f));
            View d = new View(this);
            d.setBackground(ovalStroke(0xFF22C55E, bg(), 1.5f));
            FrameLayout.LayoutParams p = new FrameLayout.LayoutParams(dp(dotSz), dp(dotSz));
            p.gravity = Gravity.BOTTOM | Gravity.END;
            f.addView(d, p);
        }
        return f;
    }

    /** Synced Space avatar used across Space List, Chat Space header, Forward dialog, and Project Detail. */
    View spaceAvatar(String spaceName, String photoUri, int sizeDp) {
        if (photoUri != null && !photoUri.isEmpty()) {
            Bitmap bmp = loadThumb(photoUri, dp(sizeDp));
            if (bmp != null) {
                ImageView iv = new ImageView(this);
                iv.setScaleType(ImageView.ScaleType.CENTER_CROP);
                iv.setImageBitmap(bmp);
                clipOval(iv);
                return iv;
            }
        }
        return avatar(spaceName, sizeDp, colorFor(spaceName), false);
    }

    ImageView providerIcon(String cat, int sizeDp) {
        return iconView(Icons.providerLogo(this, cat, sizeDp), sizeDp);
    }

    List<String[]> savedItems(String key, String[][] defaults, int width) {
        List<String[]> l = new ArrayList<>();
        for (String[] d : defaults) l.add(pad(d, width));
        String s = prefs.getString(key, "");
        for (String x : s.split("\n")) {
            if (x.trim().isEmpty()) continue;
            String[] it = pad(x.split("\\|", -1), width);
            boolean replaced = false;
            for (int i = 0; i < l.size(); i++) {
                if (l.get(i)[0].equals(it[0])) {
                    l.set(i, it);
                    replaced = true;
                    break;
                }
            }
            if (!replaced) l.add(it);
        }
        return l;
    }

    String[] pad(String[] a, int n) {
        String[] it = new String[Math.max(n, a.length)];
        Arrays.fill(it, "");
        System.arraycopy(a, 0, it, 0, a.length);
        return it;
    }

    void appendItem(String key, String line) {
        String table = "media_items".equals(key) ? "media" : key;
        String name = line.split("\\|", -1)[0];
        removeServerKnown(table, name);
        boolean copy = line.contains("From Discover");
        if (copy) clearDeletedCopy(table, name);
        else {
            clearTombstone(table, name);
            if ("media".equals(table)) {
                Set<String> h = hiddenMediaSet();
                if (h.remove(name))
                    prefs.edit().putString("hiddenMedia", String.join("\n", h)).apply();
            }
        }
        List<String> lines = new ArrayList<>();
        int newRid = ridOfRecord(line.split("\\|", -1));
        for (String ln : prefs.getString(key, "").split("\n")) {
            if (ln.trim().isEmpty()) continue;
            // v1.7.8: same-name records coexist; replace only the
            // exact same line or the same server id.
            if (ln.equals(line)) continue;
            if (newRid > 0 && ridOfRecord(ln.split("\\|", -1)) == newRid) continue;
            lines.add(ln);
        }
        lines.add(line);
        prefs.edit().putString(key, String.join("\n", lines)).apply();
        // Discover copies already exist server-side (use/download endpoint);
        // pushing them again would duplicate and resurrect after delete.
        if (!copy && Arrays.asList("spaces", "projects").contains(table))
            pushLine(table, line);
    }

    void replaceItems(String key, List<String[]> items, String[][] defaults) {
        Set<String> def = new HashSet<>();
        for (String[] d : defaults) def.add(d[0]);
        StringBuilder sb = new StringBuilder();
        for (String[] it : items) {
            if (def.contains(it[0])) continue;
            if (sb.length() > 0) sb.append("\n");
            sb.append(it[0]);
            for (int i = 1; i < it.length; i++) sb.append("|").append(it[i]);
        }
        prefs.edit().putString(key, sb.toString()).apply();
    }

    /** Hub v52 locked default agents + persisted user shortcuts & loggedout state.
     *  Format: [0]=category, [1]=name, [2]=duration, [3]=model */
    List<String[]> agents() {
        // v1.5.5: Hub = signed-in set on this device only
        // (provider|email|name|model). Server sync never adds agents.
        List<String[]> l = new ArrayList<>();
        Set<String> seenAgents = new HashSet<>();
        for (String x : prefs.getString("signedInAgents", "").split("\n")) {
            if (!x.contains("|")) continue;
            String[] parts = x.split("\\|", -1);
            if (parts.length < 3) continue;
            String cat = parts[0].trim(), nm = parts[2].trim();
            if (cat.isEmpty() || nm.isEmpty() || "GitHub".equals(cat)) continue;
            String mod = parts.length > 3 && !parts[3].isEmpty() ? parts[3] : "\u2014";
            // v1.6.8: one row per provider+email (name fallback).
            String em = parts.length > 1 ? parts[1].trim().toLowerCase() : "";
            String key = cat.toLowerCase() + "|" + (!em.isEmpty() ? em : nm.toLowerCase());
            if (seenAgents.add(key)) l.add(new String[]{cat, nm, "", mod});
        }
        return l;
    }
    void removeSignedIn(String cat, String nm) {
        List<String> keep = new ArrayList<>();
        for (String x : prefs.getString("signedInAgents", "").split("\n")) {
            if (x.trim().isEmpty()) continue;
            String[] a = x.split("\\|", -1);
            if (a.length > 2 && a[0].trim().equals(cat) && a[2].trim().equals(nm)) continue;
            keep.add(x);
        }
        prefs.edit().putString("signedInAgents", String.join("\n", keep)).apply();
    }

    void saveShortcut(String cat, String nm) { saveShortcut(cat, nm, "", ""); }

    void saveShortcut(String cat, String nm, String model, String email) {
        if ("GitHub".equals(cat)) return; // identity only, never an agent
        String em = email == null ? "" : email.trim().toLowerCase();
        String entry = cat + "|" + em + "|" + nm + "|"
                + (model == null || model.isEmpty() ? "\u2014" : model);
        List<String> lines = new ArrayList<>();
        boolean exists = false;
        for (String line : prefs.getString("signedInAgents", "").split("\n")) {
            if (line.trim().isEmpty()) continue;
            String[] a = line.split("\\|", -1);
            boolean same = a.length > 1 && a[0].trim().equals(cat)
                    && (em.isEmpty() ? (a.length > 2 && a[2].trim().equals(nm))
                                     : a[1].trim().equalsIgnoreCase(em));
            if (same) { lines.add(entry); exists = true; } else lines.add(line);
        }
        if (!exists) lines.add(entry);
        prefs.edit().putString("signedInAgents", String.join("\n", lines)).apply();
        List<String> out = new ArrayList<>(Arrays.asList(prefs.getString("loggedout", "").split("\n")));
        out.remove(cat + "|" + nm);
        out.removeIf(String::isEmpty);
        prefs.edit().putString("loggedout", String.join("\n", out)).apply();
        if (!applyingSync) pushLine("agents", nm + "|" + cat + "|" + (model == null || model.isEmpty() ? "\u2014" : model));
    }

    /** v1.4.1: templates were code defaults, never client data. Clean only exact
     *  template leftovers in prefs once; client entries (incl. same names created
     *  by the client in spaces/projects/media) are kept. */
    void migrateTemplates141() {
        if (prefs.getBoolean("migrated_v141", false)) return;
        SharedPreferences.Editor ed = prefs.edit();
        if ("Omega|Coordinator\nAlpha|Content\nGamma|Design".equals(prefs.getString("projSavedAgents", "")))
            ed.remove("projSavedAgents");
        // seed chat keys for template spaces only if space itself was never created by client
        Set<String> clientSpaces = new HashSet<>();
        for (String line : prefs.getString("spaces", "").split("\n")) {
            if (!line.trim().isEmpty()) clientSpaces.add(line.split("\\|", -1)[0]);
        }
        for (String t : new String[]{"Main Space", "Review", "Project Alpha", "Miu & Mio"}) {
            if (!clientSpaces.contains(t)) {
                ed.remove("chat_" + t); ed.remove("read_" + t); ed.remove("delSeed_" + t);
            }
        }
        ed.putBoolean("migrated_v141", true).apply();
    }

    /** v1.4.2: form templates (workflow/tags/project/space defaults, fake
     *  GitHub identity) were code defaults, never client data. Clean only
     *  exact template leftovers in prefs once; client records kept. */
    void migrateTemplates142() {
        if (prefs.getBoolean("migrated_v142", false)) return;
        SharedPreferences.Editor ed = prefs.edit();
        Set<String> projNames = new HashSet<>(), spaceNamesSet = new HashSet<>(), agentNames = new HashSet<>();
        for (String line : prefs.getString("projects", "").split("\n"))
            if (!line.trim().isEmpty()) projNames.add(line.split("\\|", -1)[0]);
        for (String line : prefs.getString("spaces", "").split("\n"))
            if (!line.trim().isEmpty()) spaceNamesSet.add(line.split("\\|", -1)[0]);
        for (String line : prefs.getString("shortcuts", "").split("\n")) {
            String[] a = line.split("\\|", -1);
            if (a.length > 1 && !a[1].trim().isEmpty()) agentNames.add(a[1].trim());
        }
        // saved project agents: only agents the client actually has in Hub
        String saved = prefs.getString("projSavedAgents", "");
        if (!saved.isEmpty()) {
            List<String> keep = new ArrayList<>();
            for (String ln : saved.split("\n")) {
                if (!ln.contains("|")) continue;
                if (agentNames.contains(ln.split("\\|", 2)[0].trim())) keep.add(ln);
            }
            if (keep.isEmpty()) ed.remove("projSavedAgents");
            else ed.putString("projSavedAgents", String.join("\n", keep));
        }
        // media saved with template project/space/tags defaults
        String media = prefs.getString("media_items", "");
        if (!media.isEmpty()) {
            List<String> out = new ArrayList<>();
            for (String ln : media.split("\n")) {
                if (ln.trim().isEmpty()) continue;
                String[] a = pad(ln.split("\\|", -1), 7);
                if ("design,photo,draft".equals(a[4])) a[4] = "";
                if ("Agent Hub".equals(a[5]) && !projNames.contains("Agent Hub")) a[5] = "";
                if ("Main Space".equals(a[6]) && !spaceNamesSet.contains("Main Space")) a[6] = "";
                out.add(String.join("|", a));
            }
            ed.putString("media_items", String.join("\n", out));
        }
        // GitHub "connected as newbs113" was a code default, not a session
        if (!prefs.contains("githubUser")) ed.remove("githubConnected");
        ed.putBoolean("migrated_v142", true).apply();
    }


    /** v1.5.2: muse-agent etc were tester-era template records on the server,
     *  synced in on first OAuth login. Exact template combos only. */
    boolean isTemplateAgent(String cat, String nm) {
        return ("Muse".equals(cat) && "muse-agent".equals(nm))
            || ("Claude".equals(cat) && ("dev-claude".equals(nm) || "claude-2".equals(nm)))
            || ("Gemini".equals(cat) && "design-gemini".equals(nm))
            || ("ChatGPT".equals(cat) && "gpt-1".equals(nm));
    }
    void migrateTemplates152() {
        if (prefs.getBoolean("migrated_v152", false)) return;
        List<String> keep = new ArrayList<>();
        for (String line : prefs.getString("shortcuts", "").split("\n")) {
            if (line.trim().isEmpty()) continue;
            String[] a = line.split("\\|", -1);
            if (a.length > 1 && isTemplateAgent(a[0].trim(), a[1].trim())) continue;
            keep.add(line);
        }
        prefs.edit().putString("shortcuts", String.join("\n", keep))
                .putBoolean("migrated_v152", true).apply();
    }

    /** v1.5.3: media deleted in <=v1.5.2 only vanished locally (hiddenMedia)
     *  while the Public server record stayed in Discover. Tombstone those
     *  names once so sync deletes the server record and Discover hides it. */
    void migrateDeleted153() {
        if (prefs.getBoolean("migrated_v153", false)) return;
        Set<String> local = new HashSet<>();
        for (String ln : prefs.getString("media_items", "").split("\n"))
            if (!ln.trim().isEmpty()) local.add(ln.split("\\|", -1)[0]);
        for (String h : prefs.getString("hiddenMedia", "").split("\n"))
            if (!h.trim().isEmpty() && !local.contains(h.trim())) addTombstone("media", h.trim());
        prefs.edit().putBoolean("migrated_v153", true).apply();
    }

    /** v1.5.5: (a) Hub signed-in set: keep only the active session
     *  provider, clean agents revived by server sync without a sign-in on
     *  this device. (b) Tombstone legacy records already deleted locally
     *  (project tes + 3 screenshots) so the linked-identity server delete
     *  removes their Public originals from Discover. Existing installs
     *  only; fresh clients are untouched. */
    void migrate155() {
        if (prefs.getBoolean("migrated_v155", false)) return;
        boolean existing = prefs.getBoolean("migrated_v153", false)
                || prefs.getBoolean("migrated_v152", false);
        SharedPreferences.Editor ed = prefs.edit();
        if (existing) {
            String prov = prefs.getString("sessionProvider", "");
            String email = prefs.getString("clientEmail", "");
            Set<String> out = new HashSet<>(Arrays.asList(prefs.getString("loggedout", "").split("\n")));
            String keep = "";
            if (!prov.isEmpty() && !sessionToken().isEmpty()) {
                for (String line : prefs.getString("shortcuts", "").split("\n")) {
                    String[] a = line.split("\\|", -1);
                    if (a.length > 1 && a[0].trim().equals(prov)
                            && !out.contains(prov + "|" + a[1].trim())) {
                        String mod = a.length > 3 && !a[3].isEmpty() ? a[3] : "\u2014";
                        keep = prov + "|" + email.trim().toLowerCase() + "|" + a[1].trim() + "|" + mod;
                        break;
                    }
                }
            }
            ed.putString("signedInAgents", keep);
            // legacy tombstones, unless still present locally as originals
            Set<String> localProj = new HashSet<>(), localMed = new HashSet<>();
            for (String ln : prefs.getString("projects", "").split("\n"))
                if (!ln.trim().isEmpty() && !ln.contains("From Discover"))
                    localProj.add(ln.split("\\|", -1)[0]);
            for (String ln : prefs.getString("media_items", "").split("\n"))
                if (!ln.trim().isEmpty() && !ln.contains("From Discover"))
                    localMed.add(ln.split("\\|", -1)[0]);
            if (!localProj.contains("tes")) addTombstone("projects", "tes");
            for (String nm : new String[]{"Screenshot_20261225-195234.jpg",
                    "Screenshot_20261226-083922.jpg", "Screenshot_20261226-113341.jpg"})
                if (!localMed.contains(nm)) addTombstone("media", nm);
        }
        ed.putBoolean("migrated_v155", true).apply();
    }

    /** v1.5.6: every media name ever deleted on this device (hiddenMedia)
     *  gets a tombstone, so its Public original is hidden in Discover and
     *  retried against the server whatever legacy owner it carries. The
     *  exact-name list in migrate155 missed later screenshots. */
    void migrate156() {
        if (prefs.getBoolean("migrated_v156", false)) return;
        Set<String> local = new HashSet<>();
        for (String ln : prefs.getString("media_items", "").split("\n"))
            if (!ln.trim().isEmpty() && !ln.contains("From Discover"))
                local.add(ln.split("\\|", -1)[0]);
        for (String h : hiddenMediaSet())
            if (!local.contains(h)) addTombstone("media", h);
        prefs.edit().putBoolean("migrated_v156", true).apply();
    }

    /** v1.6.0: GitHub is not an AI agent. Remove it from the Hub
     *  signed-in set / legacy shortcuts / loggedout; Settings GitHub
     *  Connected, session and identity merge stay untouched. */
    void migrate160() {
        if (prefs.getBoolean("migrated_v160", false)) return;
        SharedPreferences.Editor ed = prefs.edit();
        for (String key : new String[]{"signedInAgents", "shortcuts", "loggedout"}) {
            List<String> keep = new ArrayList<>();
            for (String line : prefs.getString(key, "").split("\n")) {
                if (line.trim().isEmpty()) continue;
                String[] a = line.split("\\|", -1);
                if (a.length > 0 && "GitHub".equals(a[0].trim())) continue;
                keep.add(line);
            }
            ed.putString(key, String.join("\n", keep));
        }
        ed.putBoolean("migrated_v160", true).apply();
    }

    boolean isJoinedSpace(String name) {
        return String.join("|", findSpace(name)).contains("Joined:@");
    }

    void leaveSpace(String name) {
        confirm("Leave space?", "Leave \"" + name + "\"? The owner keeps the space and its messages.", "Leave", () -> {
            int sid = serverSpaceId(name);
            try {
                JSONObject b = new JSONObject(); b.put("id", sid);
                api("POST", "leave_space", b, o -> syncFromServer(false));
            } catch (Exception ignored) {}
            List<String[]> items = spaces();
            items.removeIf(it -> sid > 0 ? sidOfRecord(it) == sid : it[0].equals(name));
            replaceItems("spaces", items, new String[][]{});
            prefs.edit().remove(chatKey(name, sid))
                    .remove("read_" + activeAccount() + "_s" + sid).apply();
            tab = "Space"; screen = "main";
            toast1("Left space");
            build();
        });
    }

    void joinDiscoverSpace(String name, int id) {
        if (sessionToken().isEmpty()) {
            toastNow("Sign in first to join a space", Toast.LENGTH_LONG);
            return;
        }
        try {
            JSONObject b = new JSONObject(); b.put("id", id);
            api("POST", "join_space", b, o -> {
                rememberSpaceId(name, id);
                if (o == null || !o.optBoolean("joined")) {
                    toastNow("Could not join space", Toast.LENGTH_LONG);
                    return;
                }
                toast1("Joined " + name);
                syncFromServer(false);
                tab = "Space"; screen = "main";
                build();
            });
        } catch (Exception ignored) {}
    }

    void deleteSpace(String name) {
        if (isJoinedSpace(name)) { leaveSpace(name); return; }
        confirm("Delete space?", "Delete \"" + name + "\"? Its messages will be deleted too.", "Delete", () -> {
            int dsid = serverSpaceId(name);
            List<String[]> items = spaces();
            items.removeIf(it -> dsid > 0 ? sidOfRecord(it) == dsid : it[0].equals(name));
            replaceItems("spaces", items, new String[][]{});
            addTombstoneId("spaces", name, dsid);
            pushDeleteMatch("spaces", name, null, false, false, dsid);
            prefs.edit().remove(chatKey(name, dsid))
                    .remove("read_" + activeAccount() + "_s" + dsid)
                    .remove("delSeed_" + activeAccount() + "_s" + dsid).apply();
            tab = "Space"; screen = "main";
            toast1("Deleted");
            build();
        });
    }

    void deleteProject(String name) {
        confirm("Delete project?", "Delete \"" + name + "\"?", "Delete", () -> {
            List<String[]> items = projects();
            String[] rec = null;
            for (String[] it : items) if (it[0].equals(name)) { rec = it; break; }
            boolean copy = rec != null && String.join("|", rec).contains("From Discover");
            int drid = ridOfRecord(rec);
            items.removeIf(it -> drid > 0 ? ridOfRecord(it) == drid : it[0].equals(name));
            replaceItems("projects", items, new String[][]{});
            List<String> arch = new ArrayList<>(Arrays.asList(prefs.getString("archivedProjects", "").split("\n")));
            arch.remove(name); arch.removeIf(String::isEmpty);
            prefs.edit().putString("archivedProjects", String.join("\n", arch)).apply();
            if (copy) { addDeletedCopyId("projects", name, drid); pushDeleteMatch("projects", name, "Private", true, false, drid); }
            else {
                addTombstoneId("projects", name, drid);
                pushDeleteMatch("projects", name, rec != null && rec.length > 2 ? rec[2] : null, false, false, drid);
            }
            tab = "Project"; screen = "main";
            toast1("Deleted");
            build();
        });
    }

    void openUrl(String u) {
        try { startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(u))); }
        catch (Exception e) { toastNow("Cannot open link", Toast.LENGTH_SHORT); }
    }

    // v1.6.6: OAuth in a Chrome Custom Tab (no AndroidX needed: the
    // extras below are the Custom Tabs protocol). A plain ACTION_VIEW
    // left a full Chrome tab behind after the agenthub://login
    // redirect, so tabs piled up every sign-in. A Custom Tab is
    // discarded by Chrome when the callback deep link fires, landing
    // straight back in the app. Falls back to plain browser if no
    // Custom Tabs provider is installed.
    void openOAuth(String u) {
        // v1.7.3: GitHub Connect/Switch binds to current agent session
        // server-side first. Unbound GitHub OAuth used to resolve a
        // client identity from the GitHub email and switch accounts.
        if (u.contains("github.php")) {
            if (sessionToken().isEmpty() || activeAccount().isEmpty()) {
                toastNow("Sign in to an agent first", Toast.LENGTH_LONG);
                return;
            }
            try {
                String state = randB64(32), verifier = randB64(32);
                String challenge = b64url(MessageDigest.getInstance("SHA-256")
                        .digest(verifier.getBytes("UTF-8")));
                if (!storePendingAuth(state, verifier)) {
                    toastNow("Sign-in could not start, try again", Toast.LENGTH_LONG);
                    return;
                }
                JSONObject b = new JSONObject();
                b.put("auth_state", state); b.put("code_challenge", challenge);
                final String url = u + "&auth_state=" + Uri.encode(state)
                        + "&code_challenge=" + Uri.encode(challenge)
                        + "&code_challenge_method=S256";
                api("POST", "github_bind", b, o -> {
                    if (o == null || !o.optBoolean("ok")) {
                        toastNow("GitHub connect failed, try again", Toast.LENGTH_LONG);
                        return;
                    }
                    openOAuthUrl(url);
                });
            } catch (Exception e) { toastNow("GitHub connect failed", Toast.LENGTH_LONG); }
            return;
        }
        String url = beginOAuth(u);
        if (url.isEmpty()) {
            toastNow("Sign-in could not start, try again", Toast.LENGTH_LONG);
            return;
        }
        openOAuthUrl(url);
    }
    void openOAuthUrl(String url) {
        try {
            Intent i = new Intent(Intent.ACTION_VIEW, Uri.parse(url));
            Bundle ct = new Bundle();
            ct.putBinder("android.support.customtabs.extra.SESSION", null);
            i.putExtras(ct);
            i.putExtra("android.support.customtabs.extra.TOOLBAR_COLOR",
                    light ? 0xFFFFFFFF : 0xFF0C0D16);
            i.putExtra("android.support.customtabs.extra.TITLE_VISIBILITY", 1);
            i.putExtra("android.support.customtabs.extra.ENABLE_URLBAR_HIDING", true);
            // No NEW_TASK: tab stays in our task, deep-link return pops it.
            startActivity(i);
        } catch (Exception e) { openUrl(url); }
    }

    void openProvider(String cat) {
        // Panel utama: buka app resmi provider bila terinstall (Claude/Gemini
        // dst), fallback web panel bila tidak ada.
        Map<String, String> pkg = new HashMap<>();
        pkg.put("Claude", "com.anthropic.claude");
        pkg.put("Gemini", "com.google.android.apps.bard");
        pkg.put("ChatGPT", "com.openai.chatgpt");
        pkg.put("Grok", "ai.x.grok");
        pkg.put("DeepSeek", "com.deepseek.chat");
        String p = pkg.get(cat);
        if (p != null) {
            try {
                Intent launch = getPackageManager().getLaunchIntentForPackage(p);
                if (launch != null) {
                    launch.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                    startActivity(launch);
                    return;
                }
            } catch (Exception ignored) {}
        }
        Map<String, String> u = new HashMap<>();
        u.put("Muse", "https://muse.ai");
        u.put("Claude", "https://claude.ai");
        u.put("Gemini", "https://gemini.google.com");
        u.put("ChatGPT", "https://chatgpt.com");
        u.put("Grok", "https://grok.com");
        u.put("DeepSeek", "https://chat.deepseek.com");
        if (u.containsKey(cat)) openUrl(u.get(cat));
    }

    Dialog activeDialog;
    void confirm(String t, String msg, String ok, Runnable run) {
        // v1.6.6: one confirm at a time; a double-tap stacked two
        // Disconnect/Log out dialogs (ghost double in the video).
        if (activeDialog != null && activeDialog.isShowing()) return;
        Dialog d = newDialog();
        LinearLayout c = col();
        c.setPadding(dp(20), dp(18), dp(20), dp(16));
        c.setBackground(shapeStroke(light ? 0xFFFFFFFF : 0xFF1D1F2B, 18, light ? 0xFFCBD5E1 : 0xFF3A3D52, 1f));
        TextView tt = tv(t, 17f, fg(), 700);
        tt.setGravity(Gravity.CENTER);
        add(c, tt, -1, -2, 0, 0, 0, 8);
        TextView mm = tv(msg, 13f, muted(), 400);
        mm.setGravity(Gravity.CENTER);
        add(c, mm, -1, -2, 0, 0, 0, 16);

        LinearLayout r = row();
        TextView cancel = tv("Cancel", 13.5f, fg(), 600);
        cancel.setGravity(Gravity.CENTER);
        cancel.setPadding(0, dp(10.5f), 0, dp(10.5f));
        cancel.setBackground(shapeFlat(light ? 0xFFE2E8F0 : 0xFF323442, 11));
        LinearLayout.LayoutParams cp = new LinearLayout.LayoutParams(0, -2);
        cp.weight = 1;
        cp.setMargins(0, 0, dp(8), 0);
        r.addView(cancel, cp);

        boolean danger = ok.toLowerCase().contains("log out") || ok.toLowerCase().contains("disconnect")
                || ok.toLowerCase().contains("delete") || ok.toLowerCase().contains("clear");
        TextView okb = tv(ok, 13.5f, danger ? 0xFFFFFFFF : 0xFF041820, 700);
        okb.setGravity(Gravity.CENTER);
        okb.setPadding(0, dp(10.5f), 0, dp(10.5f));
        okb.setBackground(danger ? shapeFlat(red, 11) : gradBtn(11));
        LinearLayout.LayoutParams op = new LinearLayout.LayoutParams(0, -2);
        op.weight = 1;
        r.addView(okb, op);
        add(c, r, -1, -2, 0, 0, 0, 0);

        cancel.setOnClickListener(v -> d.dismiss());
        // Run after dismiss so the rebuild never paints under the dialog.
        okb.setOnClickListener(v -> { d.dismiss(); handler.post(run); });
        d.setContentView(c);
        if (d.getWindow() != null) {
            d.getWindow().setBackgroundDrawable(new ColorDrawable(0));
            d.getWindow().setWindowAnimations(0);
            d.getWindow().setLayout((int) (getResources().getDisplayMetrics().widthPixels * 0.82f), -2);
        }
        d.show();
    }

    void menuDialog(String title, String[] items, Runnable[] actions) {
        if (activeDialog != null && activeDialog.isShowing()) return;
        Dialog d = newDialog();
        LinearLayout c = col();
        c.setPadding(dp(18), dp(15), dp(18), dp(10));
        c.setBackground(shapeStroke(light ? 0xFFFFFFFF : 0xFF1D1F2B, 18, light ? 0xFFCBD5E1 : 0xFF3A3D52, 1f));
        add(c, tv(title, 15.5f, fg(), 700), -1, -2, 4, 0, 4, 8);
        for (int i = 0; i < items.length; i++) {
            final int idx = i;
            boolean danger = "Delete".equals(items[i]) || items[i].startsWith("Log out");
            TextView t = tv(items[i], 14f, danger ? 0xFFFF6B7A : fg(), 500);
            t.setPadding(dp(6), dp(11), dp(6), dp(11));
            add(c, t, -1, -2, 0, 0, 0, 0);
            t.setOnClickListener(v -> { d.dismiss(); if (actions[idx] != null) handler.post(actions[idx]); });
            if (i < items.length - 1) hairline(c, 0);
        }
        d.setContentView(c);
        if (d.getWindow() != null) {
            d.getWindow().setBackgroundDrawable(new ColorDrawable(0));
            d.getWindow().setWindowAnimations(0);
            d.getWindow().setLayout((int) (getResources().getDisplayMetrics().widthPixels * 0.80f), -2);
        }
        d.show();
    }

    /** Slim bordered row card matching Settings v13 / GitHub v2 / Storage v2 / About v1. */
    LinearLayout slimCardRow(String name, String sub, View icon, int iconSizeDp, String rightText, int rightColor, boolean showChev, Runnable click) {
        LinearLayout r = row();
        r.setBackground(shape(card(), 13));
        r.setPadding(dp(12), dp(10), dp(12), dp(10));
        if (icon != null) add(r, icon, iconSizeDp, iconSizeDp, 0, 0, 11, 0);
        LinearLayout c = col();
        TextView nm = tv(name, 13.5f, fg(), 700);
        nm.setMaxLines(1);
        nm.setEllipsize(TextUtils.TruncateAt.END);
        add(c, nm, -1, -2, 0, 0, 0, (sub != null && !sub.isEmpty()) ? 1.5f : 0);
        if (sub != null && !sub.isEmpty()) {
            TextView sb = tv(sub, 11.5f, muted(), 400);
            sb.setMaxLines(1);
            sb.setEllipsize(TextUtils.TruncateAt.END);
            add(c, sb, -1, -2, 0, 0, 0, 0);
        }
        weight(r, c);
        if (rightText != null && !rightText.isEmpty()) {
            add(r, tv(rightText, 12f, rightColor, 600), -2, -2, 8, 0, showChev ? 4 : 0, 0);
        }
        if (showChev) {
            add(r, iconView(Icons.glyph(this, "chevRight", muted(), 14), 14), 14, 14, 6, 0, 0, 0);
        }
        if (click != null) r.setOnClickListener(v -> click.run());
        add(content, r, -1, -2, 0, 0, 0, 7);
        return r;
    }

    FrameLayout badgeTile(String letter, int color, int sizeDp, float radiusDp) {
        FrameLayout f = new FrameLayout(this);
        f.setBackground(shapeFlat(color, radiusDp));
        TextView t = tv(letter, sizeDp * 0.42f, 0xFFFFFFFF, 700);
        t.setGravity(Gravity.CENTER);
        f.addView(t, new FrameLayout.LayoutParams(-1, -1));
        return f;
    }

    /** Rounded progress bar (capsule track + capsule fill). */
    FrameLayout progressBar(int percent, int fillCol, float heightDp) {
        FrameLayout track = new FrameLayout(this);
        track.setBackground(shapeFlat(light ? 0xFFE2E8F0 : 0xFF323442, heightDp));
        LinearLayout row = row();
        int p = Math.max(0, Math.min(100, percent));
        if (p > 0) {
            View fill = new View(this);
            fill.setBackground(shapeFlat(fillCol, heightDp));
            LinearLayout.LayoutParams fp = new LinearLayout.LayoutParams(0, dp(heightDp));
            fp.weight = p;
            row.addView(fill, fp);
        }
        if (p < 100) {
            View rest = new View(this);
            LinearLayout.LayoutParams rp = new LinearLayout.LayoutParams(0, dp(heightDp));
            rp.weight = 100 - p;
            row.addView(rest, rp);
        }
        track.addView(row, new FrameLayout.LayoutParams(-1, dp(heightDp)));
        return track;
    }

    void render() {
        switch (screen) {
            case "addAccount": addAccount(); return;
            case "loginSuccess": loginSuccess(); return;
            case "createSpace": createSpace(); return;
            case "spaceChat": spaceChat(); return;
            case "forward": forwardScreen(); return;
            case "addMedia": addMedia(); return;
            case "mediaDetail": mediaDetail(); return;
            case "createProject": createProject(); return;
            case "projectDetail": projectDetail(); return;
            case "discoverDetail": discoverDetail(); return;
            case "settingsPage": settingsPage(); return;
            case "githubConnect": githubConnect(); return;
            case "githubAuthorize": githubAuthorize(); return;
            case "accounts": accountsScreen(); return;
            case "accountDetail": accountDetail(); return;
        }
        switch (tab) {
            case "Hub": hubScreen(); break;
            case "Space": spaceList(); break;
            case "Media": mediaScreen(); break;
            case "Project": projectScreen(); break;
            case "Discover": discoverScreen(); break;
            default: settingsScreen(); break;
        }
    }

    // ================= 1. HUB & ADD ACCOUNT (Hub v52, Add Account v14/v17/v20) =================

    void hubScreen() {
        addMainHeader("Agent Hub", null);
        LinearLayout list = col();
        addFixedSearchBox("Search", hubQuery, true, false, q -> {
            hubQuery = q;
            drawAgents(list, q);
        });
        add(content, list, -1, -2, 0, 0, 0, 0);
        drawAgents(list, hubQuery);
    }

    void drawAgents(LinearLayout list, String q) {
        list.removeAllViews();
        String ql = q == null ? "" : q.trim().toLowerCase();
        Map<String, List<String[]>> cats = new LinkedHashMap<>();
        for (String[] a : agents()) {
            String hay = (a[0] + " " + a[1] + " " + a[3]).toLowerCase();
            if (ql.isEmpty() || hay.contains(ql)) {
                if (!cats.containsKey(a[0])) cats.put(a[0], new ArrayList<>());
                cats.get(a[0]).add(a);
            }
        }
        if (ql.isEmpty()) {
            sectionLabel(list, "YOUR AGENTS");
        } else {
            int n = 0;
            for (List<String[]> v : cats.values()) n += v.size();
            sectionLabel(list, n + (n == 1 ? " RESULT" : " RESULTS"));
        }
        if (cats.isEmpty()) {
            LinearLayout emp = col();
            emp.setGravity(Gravity.CENTER);
            ImageView ic = iconView(Icons.glyph(this, "search", muted(), 48), 48);
            ic.setAlpha(0.45f);
            add(emp, ic, 48, 48, 0, 38, 0, 10);
            TextView t = tv(ql.isEmpty() ? "No agents yet" : "No agents found", 16f, fg(), 700);
            t.setGravity(Gravity.CENTER);
            add(emp, t, -1, -2, 0, 0, 0, 4);
            TextView s2 = tv(ql.isEmpty() ? "Tap + to add your first agent." : "No results for \"" + q + "\"", 12.5f, muted(), 400);
            s2.setGravity(Gravity.CENTER);
            add(emp, s2, -1, -2, 0, 0, 0, 0);
            add(list, emp, -1, -2, 0, 0, 0, 0);
            return;
        }
        for (Map.Entry<String, List<String[]>> e : cats.entrySet()) {
            final String catName = e.getKey();
            boolean isCol = collapsed.contains(catName);
            LinearLayout h = row();
            h.setPadding(0, dp(9), dp(2), dp(8));
            add(h, providerIcon(catName, 24), 24, 24, 0, 0, 10, 0);
            add(h, tv(catName, 15f, fg(), 700), -2, -2, 0, 0, 0, 0);
            spacer(h);
            add(h, tv(e.getValue().size() + " agent", 12f, muted(), 400), -2, -2, 0, 0, 8, 0);
            add(h, iconView(Icons.glyph(this, isCol ? "chevRight" : "chevDown", muted(), 15), 15), 15, 15, 0, 0, 0, 0);
            h.setOnClickListener(v -> {
                if (isCol) collapsed.remove(catName); else collapsed.add(catName);
                drawAgents(list, q);
            });
            add(list, h, -1, -2, 0, 2, 0, 0);
            hairline(list, 0);
            if (isCol) continue;

            for (String[] ag : e.getValue()) {
                String nm = ag[1], dur = ag[2], model = ag[3];
                LinearLayout r = row();
                r.setPadding(dp(14), dp(8.5f), dp(2), dp(8.5f));
                add(r, avatar(nm, 34, colorFor(nm), true), 34, 34, 0, 0, 11, 0);

                LinearLayout nameDur = row();
                int screenWidthDp = Math.round(getResources().getDisplayMetrics().widthPixels / getResources().getDisplayMetrics().density);
                int maxNameDp = Math.max(100, screenWidthDp - 222);
                TextView nmTv = tv(nm, 14f, fg(), 600);
                nmTv.setSingleLine(true);
                nmTv.setEllipsize(TextUtils.TruncateAt.END);
                nmTv.setMaxWidth(dp(maxNameDp));
                add(nameDur, nmTv, -2, -2, 0, 0, 7, 0);
                if (dur != null && !dur.isEmpty()) {
                    TextView durTv = tv(dur, 11.5f, muted(), 400);
                    durTv.setSingleLine(true);
                    add(nameDur, durTv, -2, -2, 0, 0, 0, 0);
                }
                weight(r, nameDur);

                TextView pill = tv(model, 11f, light ? 0xFF1E293B : 0xFFE6E8F0, 600);
                pill.setPadding(dp(11), dp(4.5f), dp(11), dp(4.5f));
                pill.setBackground(shapeStroke(light ? 0xFFE8EEF6 : 0xFF262834, 14, light ? 0xFFCBD5E1 : 0xFF3A3D4D, 0.9f));
                add(r, pill, -2, -2, 6, 0, 0, 0);

                r.setOnClickListener(v -> openProvider(catName));
                add(list, r, -1, -2, 0, 0, 0, 0);
                hairline(list, 14);
            }
        }
    }

    int providerIndex(String p) {
        for (int i = 0; i < PROVIDERS.length; i++) if (PROVIDERS[i].equals(p)) return i;
        return 0;
    }

    void addAccount() {
        addBackHeaderWithVer("Add Account", "main");
        fieldLabel("Email");
        EditText email = singleField("email@example.com", "email", false);
        email.setInputType(InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS);

        fieldLabel("Choose agent");
        int sel = providerIndex(selectedProvider);

        if (!addOpen) {
            // Closed state matching Add Account v17
            LinearLayout outer = col();
            outer.setBackground(shapeStroke(light ? 0xFFF8FAFC : 0xFF171822, 15, light ? 0xFF94A3B8 : 0xFF565278, 1f));
            outer.setPadding(dp(6), dp(6), dp(6), dp(6));
            LinearLayout fieldRow = row();
            fieldRow.setPadding(dp(10), dp(9), dp(12), dp(9));
            fieldRow.setBackground(shape(fieldBg(), 11));
            add(fieldRow, providerIcon(selectedProvider, 26), 26, 26, 0, 0, 10, 0);
            add(fieldRow, tv(selectedProvider, 14f, fg(), 600), -2, -2, 0, 0, 0, 0);
            spacer(fieldRow);
            add(fieldRow, tv(COMPANIES[sel], 12f, muted(), 400), -2, -2, 0, 0, 10, 0);
            add(fieldRow, iconView(Icons.glyph(this, "chevDown", fg(), 15), 15), 15, 15, 0, 0, 0, 0);
            add(outer, fieldRow, -1, -2, 0, 0, 0, 0);
            outer.setOnClickListener(v -> { harvest(root); addOpen = true; build(); });
            add(content, outer, -1, -2, 0, 0, 0, 12);
        } else {
            // Open dropdown state matching Add Account v14
            LinearLayout list = col();
            list.setBackground(shapeStroke(light ? 0xFFFFFFFF : 0xFF1D1E28, 16, light ? 0xFF94A3B8 : 0xFF565278, 1f));
            list.setElevation(0);
            list.setPadding(dp(7), dp(7), dp(7), dp(7));
            for (int i = 0; i < PROVIDERS.length; i++) {
                final String p = PROVIDERS[i];
                boolean isSel = p.equals(selectedProvider);
                LinearLayout r = row();
                r.setPadding(dp(10), dp(8.5f), dp(10), dp(8.5f));
                if (isSel) r.setBackground(shapeStroke(light ? 0xFFEFFCF9 : 0xFF252834, 11, teal, 1.2f));
                add(r, providerIcon(p, 25), 25, 25, 0, 0, 11, 0);
                add(r, tv(p, 14f, fg(), isSel ? 600 : 500), -2, -2, 0, 0, 0, 0);
                spacer(r);
                add(r, tv(COMPANIES[i], 12f, muted(), 400), -2, -2, 0, 0, isSel ? 8 : 4, 0);
                if (isSel) add(r, iconView(Icons.glyph(this, "check", fg(), 15), 15), 15, 15, 0, 0, 0, 0);
                r.setOnClickListener(v -> {
                    harvest(root);
                    selectedProvider = p;
                    addOpen = false;
                    build();
                });
                add(list, r, -1, -2, 0, 0, 0, 2);
            }
            add(content, list, -1, -2, 0, 0, 0, 18);
        }

        TextView btn = primaryBtn("Sign In", true);
        btn.setOnClickListener(v -> {
            harvest(root);
            String cat = selectedProvider;
            // Only path to add an agent: OAuth with the provider itself.
            // Name/model/subscription/usage/email come from the verified server session after OAuth.
            if ("Claude".equals(cat)) openOAuth("https://agent-hub.biz.id/claude.php?app=1");
            else if ("Gemini".equals(cat)) openOAuth("https://agent-hub.biz.id/google.php?app=1");
            else { toast1(cat + " sign-in is not available yet"); build(); }
        });
    }

    void loginSuccess() {
        addUtilityRow();
        TextView headTitle = tv("Add Account", 22f, fg(), 700);
        headTitle.setGravity(Gravity.CENTER);
        add(topBar, headTitle, -1, -2, 18, 2, 18, 10);

        ImageView ic = new ImageView(this);
        int res = getResources().getIdentifier("ic_app", "drawable", getPackageName());
        if (res != 0) ic.setImageResource(res);
        LinearLayout wrap = row();
        wrap.setGravity(Gravity.CENTER);
        add(wrap, ic, 78, 78, 0, 4, 0, 16);
        add(content, wrap, -1, -2, 0, 0, 0, 0);

        LinearLayout c = col();
        c.setBackground(shape(card(), 16));
        c.setPadding(dp(15), dp(4), dp(15), dp(4));
        Object[][] rows = {
                {providerIcon(lastAddedCat, 22), "Agent", lastAddedCat},
                {iconView(Icons.glyph(this, "chip", muted(), 20), 20), "Model", lastAddedModel},
                {iconView(Icons.glyph(this, "user", fg(), 22), 22), "Agent name", lastAddedName},
                {iconView(Icons.glyph(this, "gauge", 0xFF22C55E, 22), 22), "Usage", lastAddedUsage},
                {iconView(Icons.glyph(this, "crown", 0xFFFACC15, 22), 22), "Subscription", lastAddedSub}
        };
        for (int i = 0; i < rows.length; i++) {
            LinearLayout r = row();
            r.setPadding(0, dp(10.5f), 0, dp(10.5f));
            add(r, (View) rows[i][0], 22, 22, 0, 0, 10, 0);
            add(r, tv((String) rows[i][1], 12.5f, muted(), 400), -2, -2, 0, 0, 0, 0);
            spacer(r);
            add(r, tv((String) rows[i][2], 13.5f, fg(), 700), -2, -2, 0, 0, 0, 0);
            add(c, r, -1, -2, 0, 0, 0, 0);
            if (i < rows.length - 1) hairline(c, 0);
        }
        add(content, c, -1, -2, 0, 0, 0, 16);

        LinearLayout okRow = row();
        okRow.setGravity(Gravity.CENTER);
        FrameLayout chk = new FrameLayout(this);
        chk.setBackground(oval(0xFF22C55E));
        chk.addView(iconView(Icons.glyph(this, "check", 0xFFFFFFFF, 12), 12),
                new FrameLayout.LayoutParams(dp(12), dp(12), Gravity.CENTER));
        add(okRow, chk, 20, 20, 0, 0, 8, 0);
        add(okRow, tv("Login successful", 13.5f, fg(), 600), -2, -2, 0, 0, 0, 0);
        add(content, okRow, -1, -2, 0, 0, 0, 14);

        LinearLayout back = row();
        back.setGravity(Gravity.CENTER);
        back.setPadding(0, dp(12), 0, dp(12));
        back.setBackground(shapeStroke(0xFFFFFFFF, 14, 0x22000000, 1f));
        add(back, iconView(Icons.glyph(this, "backArrow", 0xFF11121A, 18), 18), 18, 18, 0, 0, 10, 0);
        add(back, tv("Back to Hub", 14.5f, 0xFF11121A, 700), -2, -2, 0, 0, 0, 0);
        add(content, back, -1, -2, 0, 0, 0, 10);
        back.setOnClickListener(v -> {
            tab = "Hub";
            screen = "main";
            toast1(lastAddedName + " added to Hub");
            build();
        });
    }

    // ================= 2. SPACE LIST, CREATE SPACE, & CHAT SPACE (Bugs #1, #2, #3) =================

    String[][] spaceDefaults() { return new String[][]{}; }

    List<String[]> spaces() {
        // v1.6.7: no name dedupe (savedItems collapsed duplicate names,
        // mixing own + joined spaces). Identity is sid: marker.
        List<String[]> l = new ArrayList<>();
        for (String x : prefs.getString("spaces", "").split("\n")) {
            if (x.trim().isEmpty()) continue;
            l.add(pad(x.split("\\|", -1), 5));
        }
        l.removeIf(x -> isTombstonedId("spaces", x[0], sidOfRecord(x)));
        return l;
    }

    String[] findSpace(String name) {
        for (String[] x : spaces()) if (x[0].equals(name)) return x;
        return new String[]{name, "", "Private", "", ""};
    }

    // chatKey(space,sid) defined with sid helpers (v1.6.7).

    List<String[]> seedMessages(String space) { return new ArrayList<>(); }

    List<String[]> userMessages(String space) { return userMessages(space, 0); }
    List<String[]> userMessages(String space, int sid) {
        List<String[]> l = new ArrayList<>();
        String raw = prefs.getString(chatKey(space, sid), "");
        for (String line : raw.split("\n")) {
            if (line.trim().isEmpty()) continue;
            String[] a = line.split("\\|", -1);
            String sender = a.length >= 3 ? a[0] : "You";
            String time = a.length >= 3 ? a[1] : "";
            String body = a.length >= 3 ? a[2] : line;
            if (body.startsWith("You: ")) body = body.substring(5);
            l.add(new String[]{sender, time, body});
        }
        return l;
    }
    List<String[]> allMessages(String space) { return allMessages(space, paramSid); }
    List<String[]> allMessages(String space, int sid) {
        List<String[]> all = new ArrayList<>(seedMessages(space));
        all.addAll(userMessages(space, sid));
        return all;
    }
    void saveUserMessages(String space, List<String[]> msgs) {
        saveUserMessages(space, space.equals(param) ? paramSid : 0, msgs);
    }
    void saveUserMessages(String space, int sid, List<String[]> msgs) {
        int before = userMessages(space, sid).size();
        StringBuilder sb = new StringBuilder();
        for (String[] m : msgs) {
            if (sb.length() > 0) sb.append("\n");
            String body = clean(m[2]);
            if (body.startsWith("You: ")) body = body.substring(5);
            sb.append(m[0]).append("|").append(m[1]).append("|").append(body);
        }
        prefs.edit().putString(chatKey(space, sid), sb.toString()).apply();
        if (!applyingSync && msgs.size() > before && !msgs.isEmpty()) {
            String[] last = msgs.get(msgs.size() - 1);
            pushMessage(space, sid, last[2]);
        }
    }
    String spacePreviewText(String[] sp) {
        List<String[]> u = userMessages(sp[0], sidOfRecord(sp));
        if (!u.isEmpty()) return u.get(u.size() - 1)[2];
        return sp.length > 3 && !sp[3].isEmpty() ? sp[3] : "Tap to start chatting";
    }

    String spacePreviewTime(String[] sp) {
        List<String[]> u = userMessages(sp[0], sidOfRecord(sp));
        if (!u.isEmpty() && !u.get(u.size() - 1)[1].isEmpty()) return u.get(u.size() - 1)[1].replace('.', ':');
        return "";
    }

    int spaceUnreadBadge(String name) {
        if (prefs.getBoolean("read_" + name, false)) return 0;
        if (!userMessages(name).isEmpty()) return 0;
        return 0;
    }

    void spaceList() {
        addMainHeader("Space", null);
        LinearLayout list = col();
        addFixedSearchBox("Search spaces", spaceQuery, true, false, q -> {
            spaceQuery = q;
            drawSpaces(list, q);
        });
        add(content, list, -1, -2, 0, 0, 0, 0);
        drawSpaces(list, spaceQuery);
    }

    void drawSpaces(LinearLayout list, String q) {
        list.removeAllViews();
        String ql = q == null ? "" : q.trim().toLowerCase();
        sectionLabel(list, "YOUR SPACES");
        hairline(list, 0);
        int count = 0;
        for (String[] x : spaces()) {
            if (!ql.isEmpty() && !(x[0] + " " + x[1]).toLowerCase().contains(ql)) continue;
            count++;
            LinearLayout r = row();
            r.setPadding(0, dp(10), 0, dp(10));
            String photo = x.length > 4 ? x[4] : "";
            add(r, spaceAvatar(x[0], photo, 42), 42, 42, 0, 0, 12, 0);

            LinearLayout c = col();
            TextView title = tv(x[0], 14.5f, fg(), 700);
            title.setSingleLine(true);
            title.setEllipsize(TextUtils.TruncateAt.END);
            add(c, title, -1, -2, 0, 0, 0, 2);

            TextView prev = tv(spacePreviewText(x), 12f, muted(), 400);
            prev.setSingleLine(true);
            prev.setEllipsize(TextUtils.TruncateAt.END);
            add(c, prev, -1, -2, 0, 0, 0, 0);
            weight(r, c);

            LinearLayout rightCol = col();
            rightCol.setGravity(Gravity.END);
            String tm = spacePreviewTime(x);
            if (!tm.isEmpty()) {
                add(rightCol, tv(tm, 10.5f, muted(), 400), -2, -2, 0, 0, 0, 4);
            }
            int unread = spaceUnreadBadge(x[0]);
            if (unread > 0) {
                TextView badge = tv(String.valueOf(unread), 10f, 0xFFFFFFFF, 700);
                badge.setGravity(Gravity.CENTER);
                badge.setBackground(oval(0xFFEF4444));
                add(rightCol, badge, 18, 18, 0, 0, 0, 0);
            }
            add(r, rightCol, -2, -2, 8, 0, 0, 0);

            final String n = x[0], members = x[1];
            final boolean joinedSpace = String.join("|", x).contains("Joined:@");
            r.setOnLongClickListener(v -> {
                if (joinedSpace)
                    menuDialog(n, new String[]{"Leave space"}, new Runnable[]{() -> leaveSpace(n)});
                else
                    menuDialog(n, new String[]{"Delete"}, new Runnable[]{() -> deleteSpace(n)});
                return true;
            });
            final int rowSid = sidOfRecord(x);
            r.setOnClickListener(v -> {
                prefs.edit().putBoolean("read_" + activeAccount() + "_s" + rowSid, true).apply();
                paramSid = rowSid;
                param = n;
                param2 = members;
                selectedMsg = -1;
                replyTo = "";
                replySender = "";
                form.remove("chatInput");
                go("spaceChat", "main");
            });
            add(list, r, -1, -2, 0, 0, 0, 0);
            hairline(list, 0);
        }
        if (count == 0) {
            TextView emp = tv(ql.isEmpty() ? "No spaces yet\nTap + to create your first space." : "No spaces found", 14f, muted(), 500);
            emp.setGravity(Gravity.CENTER);
            add(list, emp, -1, -2, 0, 32, 0, 0);
        }
    }

    void createSpace() {
        // Fixed header matching Create Space v5 foto (← top-left, toggle top-right, Create Space centered, NO bottom nav)
        LinearLayout util = row();
        util.setPadding(dp(14), dp(10), dp(16), dp(2));
        FrameLayout backBtn = new FrameLayout(this);
        backBtn.addView(iconView(Icons.glyph(this, "backArrow", fg(), 19), 19),
                new FrameLayout.LayoutParams(dp(19), dp(19), Gravity.CENTER));
        add(util, backBtn, 32, 32, 0, 0, 0, 0);
        backBtn.setOnClickListener(v -> go("main", "main"));
        spacer(util);
        add(util, themeToggle(), -2, -2, 0, 0, 0, 0);
        add(topBar, util, -1, -2, 0, 0, 0, 0);

        TextView headTitle = tv("Create Space", 22f, fg(), 700);
        headTitle.setGravity(Gravity.CENTER);
        add(topBar, headTitle, -1, -2, 18, 0, 18, 8);

        // Synced circular photo picker
        LinearLayout wrap = col();
        wrap.setGravity(Gravity.CENTER);
        FrameLayout photo = new FrameLayout(this);
        if (!spacePhotoUri.isEmpty()) {
            ImageView iv = new ImageView(this);
            iv.setScaleType(ImageView.ScaleType.CENTER_CROP);
            Bitmap bmp = loadThumb(spacePhotoUri, dp(72));
            if (bmp != null) iv.setImageBitmap(bmp);
            clipOval(iv);
            photo.addView(iv, new FrameLayout.LayoutParams(dp(72), dp(72)));
            View ring = new View(this);
            ring.setBackground(ovalStroke(0x00000000, teal, 1.5f));
            photo.addView(ring, new FrameLayout.LayoutParams(dp(72), dp(72)));
        } else {
            photo.addView(iconView(Icons.spaceLandscape(this, 72, true), 72),
                    new FrameLayout.LayoutParams(dp(72), dp(72)));
        }
        FrameLayout plusBadge = new FrameLayout(this);
        plusBadge.setBackground(oval(0xFF00D2BE));
        plusBadge.addView(iconView(Icons.glyph(this, "plus", 0xFF04221E, 12), 12),
                new FrameLayout.LayoutParams(dp(12), dp(12), Gravity.CENTER));
        FrameLayout.LayoutParams pp = new FrameLayout.LayoutParams(dp(23), dp(23));
        pp.gravity = Gravity.BOTTOM | Gravity.END;
        photo.addView(plusBadge, pp);
        photo.setOnClickListener(v -> { harvest(root); pickFile(43, "image/*"); });
        add(wrap, photo, 72, 72, 0, 2, 0, 5);

        TextView photoLbl = tv(spacePhotoName.isEmpty() ? "Add photo" : spacePhotoName, 11.5f, muted(), 500);
        photoLbl.setGravity(Gravity.CENTER);
        photoLbl.setSingleLine(true);
        photoLbl.setEllipsize(TextUtils.TruncateAt.END);
        add(wrap, photoLbl, -1, -2, 20, 0, 20, 4);
        add(content, wrap, -1, -2, 0, 0, 0, 2);

        fieldLabel("Space name");
        EditText name = singleField("e.g. Main Space", "spaceName", false);

        fieldLabel("Description");
        EditText desc = multiField("What is this space for?", "spaceDesc", 56);

        // v1.6.4: Space visibility, same control as Media/Project.
        // Public spaces appear in Discover and other clients can join
        // the shared chat; Private spaces never leave this account.
        fieldLabel("Visibility");
        segControl(new String[]{"Private", "Public"}, spaceVis, v -> spaceVis = v);

        fieldLabel("Add agents");
        List<String[]> candList = new ArrayList<>();
        for (String[] a : agents()) candList.add(new String[]{a[1], a[0]});
        String[][] cand = candList.toArray(new String[0][]);
        if (cand.length == 0) add(content, tv("No agents yet. Add an agent in Hub first.", 12.5f, muted(), 400), -1, -2, 2, 2, 2, 8);
        for (String[] a : cand) {
            LinearLayout r = row();
            r.setPadding(0, dp(7.5f), 0, dp(7.5f));
            add(r, avatar(a[0], 34, colorFor(a[0]), false), 34, 34, 0, 0, 11, 0);
            LinearLayout c = col();
            add(c, tv(a[0], 13.5f, fg(), 700), -1, -2, 0, 0, 0, 1);
            add(c, tv(a[1], 11.5f, muted(), 400), -1, -2, 0, 0, 0, 0);
            weight(r, c);

            boolean on = checkedAgents.contains(a[0]);
            FrameLayout chk = new FrameLayout(this);
            if (on) {
                chk.setBackground(oval(0xFF22C55E));
                chk.addView(iconView(Icons.glyph(this, "check", 0xFFFFFFFF, 14), 14),
                        new FrameLayout.LayoutParams(dp(14), dp(14), Gravity.CENTER));
            } else {
                chk.setBackground(ovalStroke(light ? 0xFFF1F5F9 : 0xFF23242F, light ? 0xFFCBD5E1 : 0xFF45475A, 1f));
            }
            add(r, chk, 24, 24, 0, 0, 0, 0);
            r.setOnClickListener(v -> {
                harvest(root);
                if (on) checkedAgents.remove(a[0]); else checkedAgents.add(a[0]);
                build();
            });
            add(content, r, -1, -2, 0, 0, 0, 0);
            hairline(content, 0);
        }

        TextView btn = primaryBtn("Create", true);
        btn.setOnClickListener(v -> {
            harvest(root);
            String nm = clean(name.getText().toString());
            if (nm.isEmpty()) {
                toastNow("Space name is required", Toast.LENGTH_SHORT);
                return;
            }
            confirm("Create Space?", "Are you sure you want to\ncreate \"" + nm + "\" space?", "Create", () -> {
                List<String> memList = new ArrayList<>();
                for (String[] a : agents()) if (checkedAgents.contains(a[1])) memList.add(a[1]);
                String members = memList.isEmpty() ? "You" : String.join(", ", memList);
                appendItem("spaces", nm + "|" + members + "|" + spaceVis + "|" + clean(desc.getText().toString()) + "|" + spacePhotoUri);
                spaceVis = "Private";
                form.clear();
                spacePhotoUri = "";
                spacePhotoName = "";
                tab = "Space";
                screen = "main";
                toast1(nm + " created");
                build();
            });
        });
    }

    void segControl(String[] opts, String current, java.util.function.Consumer<String> onPick) {
        LinearLayout r = row();
        r.setBackground(shape(fieldBg(), 12));
        r.setPadding(dp(3.5f), dp(3.5f), dp(3.5f), dp(3.5f));
        for (String o : opts) {
            boolean on = o.equals(current);
            TextView t = tv(o, 13f, on ? 0xFF11121A : muted(), on ? 700 : 500);
            t.setGravity(Gravity.CENTER);
            t.setPadding(0, dp(8), 0, dp(8));
            if (on) t.setBackground(shapeStroke(0xFFFFFFFF, 9.5f, 0x18000000, 0.8f));
            LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, -2);
            p.weight = 1;
            r.addView(t, p);
            t.setOnClickListener(v -> {
                harvest(root);
                onPick.accept(o);
                build();
            });
        }
        add(content, r, -1, -2, 0, 0, 0, 8);
    }

    void pickFile(int req, String type) {
        Intent i = new Intent(Intent.ACTION_OPEN_DOCUMENT);
        i.addCategory(Intent.CATEGORY_OPENABLE);
        i.setType(type);
        try { startActivityForResult(i, req); }
        catch (Exception e) { toastNow("No file picker available", Toast.LENGTH_SHORT); }
    }

    void spaceChat() {
        // v1.6.4 real sync: pull shared messages now and keep polling
        // while this chat stays open, so other clients' messages land.
        final String chatSpace = param;
        int chatSid = paramSid > 0 ? paramSid : serverSpaceId(chatSpace);
        if (chatSid > 0) paramSid = chatSid;
        if (chatSid <= 0) syncFromServer(false); // resolve server id, then poll
        if (chatSid > 0) {
            pullMessages(chatSpace, chatSid);
            handler.removeCallbacksAndMessages("chatpoll");
            Runnable[] poll = new Runnable[1];
            poll[0] = () -> {
                if ("spaceChat".equals(screen) && chatSpace.equals(param)) {
                    pullMessages(chatSpace, chatSid);
                    handler.postDelayed(poll[0], "chatpoll", 5000);
                }
            };
            handler.postDelayed(poll[0], "chatpoll", 5000);
        }
        String[] spRec = findSpaceBySid(paramSid);
        if (spRec == null) spRec = findSpace(param);
        // v1.6.6: header says who owns the space. It used to show
        // the create-form members text ("You") even for a joined
        // Public space owned by another client.
        String joinedOwner = "";
        for (String f : spRec) if (f != null && f.startsWith("Joined:@")) joinedOwner = f.substring(8);
        String spaceVisLabel = "Public".equals(visOf(spRec, 2)) ? "Public" : "Private";
        String myEmailHdr = prefs.getString("clientEmail", "");
        String members = !joinedOwner.isEmpty()
                ? spaceVisLabel + " \u00b7 Owner " + joinedOwner
                : spaceVisLabel + " \u00b7 Owner " + (myEmailHdr.isEmpty() ? "You" : myEmailHdr);
        String photo = spRec.length > 4 ? spRec[4] : "";
        List<String[]> shown = allMessages(param, paramSid);

        // 1. Fixed Chat Header or Selection Toolbar in topBar (OUTSIDE ScrollView)
        if (selectedMsg >= 0 && selectedMsg < shown.size()) {
            LinearLayout bar = row();
            bar.setBackgroundColor(light ? 0xFFE2E8F0 : 0xFF12131C);
            bar.setPadding(dp(12), dp(10), dp(12), dp(10));
            FrameLayout back = new FrameLayout(this);
            back.addView(iconView(Icons.glyph(this, "backArrow", fg(), 19), 19),
                    new FrameLayout.LayoutParams(dp(19), dp(19), Gravity.CENTER));
            add(bar, back, 30, 30, 0, 0, 6, 0);
            back.setOnClickListener(v -> { selectedMsg = -1; build(); });

            add(bar, tv("1", 15.5f, fg(), 700), -2, -2, 0, 0, 8, 0);
            spacer(bar);

            String[] sel = shown.get(selectedMsg);
            String[][] acts = {
                    {"reply", "reply"}, {"star", "star"}, {"pin", "pin"},
                    {"trash", "trash"}, {"forward", "forward"}, {"copy", "copy"}, {"more", "more"}
            };
            for (String[] a : acts) {
                FrameLayout btn = new FrameLayout(this);
                btn.addView(iconView(Icons.glyph(this, a[0], fg(), 17), 17),
                        new FrameLayout.LayoutParams(dp(17), dp(17), Gravity.CENTER));
                add(bar, btn, 30, 30, 1, 0, 1, 0);
                btn.setOnClickListener(v -> bubbleAction(a[1], sel, shown));
            }
            add(bar, themeToggle(), -2, -2, 4, 0, 0, 0);
            add(topBar, bar, -1, -2, 0, 0, 0, 0);
        } else {
            LinearLayout head = row();
            head.setPadding(dp(10), dp(10), dp(16), dp(10));
            FrameLayout back = new FrameLayout(this);
            back.addView(iconView(Icons.glyph(this, "chevLeft", fg(), 22), 22),
                    new FrameLayout.LayoutParams(dp(22), dp(22), Gravity.CENTER));
            add(head, back, 30, 34, 0, 0, 4, 0);
            back.setOnClickListener(v -> go("main", "main"));

            add(head, spaceAvatar(param, photo, 40), 40, 40, 0, 0, 10, 0);

            LinearLayout c = col();
            TextView title = tv(param, 16f, fg(), 700);
            title.setSingleLine(true);
            title.setEllipsize(TextUtils.TruncateAt.END);
            add(c, title, -1, -2, 0, 0, 0, 1);
            TextView mem = tv(members, 11f, muted(), 400);
            mem.setSingleLine(true);
            mem.setEllipsize(TextUtils.TruncateAt.END);
            add(c, mem, -1, -2, 0, 0, 0, 0);
            weight(head, c);

            add(head, themeToggle(), -2, -2, 8, 0, 0, 0);
            add(topBar, head, -1, -2, 0, 0, 0, 0);
        }
        hairline(topBar, 0);

        // 2. Scrollable messages area
        int maxBubblePx = (int) (getResources().getDisplayMetrics().widthPixels * 0.72f);
        if (shown.isEmpty()) {
            TextView empty = tv("No messages yet. Say hello!", 13.5f, muted(), 400);
            empty.setGravity(Gravity.CENTER);
            add(content, empty, -1, -2, 0, 28, 0, 14);
        }
        for (int i = 0; i < shown.size(); i++) {
            final int idx = i;
            String[] m = shown.get(i);
            boolean you = "You".equals(m[0]);
            String rawBody = m[2].startsWith("You: ") ? m[2].substring(5) : m[2];

            LinearLayout r = row();
            r.setGravity(Gravity.TOP | (you ? Gravity.END : Gravity.START));
            r.setPadding(0, dp(6), 0, dp(2));
            if (!you) {
                add(r, avatar(m[0], 28, colorFor(m[0]), false), 28, 28, 0, 2, 8, 0);
            }

            LinearLayout bc = col();
            bc.setGravity(you ? Gravity.END : Gravity.START);

            // Bubble tightly wraps text (WRAP_CONTENT), NO "You:" prefix, timestamp outside below bubble
            LinearLayout bubble = col();
            bubble.setPadding(dp(13), dp(8), dp(13), dp(8.5f));
            int agCol = colorFor(m[0]);
            int border = you ? (light ? 0xFF64748B : 0xFFD8DCE8) : agCol;
            boolean isSel = (idx == selectedMsg);
            GradientDrawable bgd = shapeStroke(
                    isSel ? (light ? 0xFFDFFBF6 : 0xFF1A363A) : (light ? 0xFFFFFFFF : 0xFF23242E),
                    15,
                    isSel ? teal : border,
                    isSel ? 2f : 1f
            );
            bubble.setBackground(bgd);

            if (!you) {
                String senderLabel = m[0];
                if ("You".equals(senderLabel)
                        || senderLabel.equals(prefs.getString("githubUser", "\0"))) {
                    String em = prefs.getString("clientEmail", "");
                    if (!em.isEmpty()) senderLabel = em;
                }
                TextView senderTv = tv(senderLabel, 11f, agCol, 700);
                add(bubble, senderTv, -2, -2, 0, 0, 0, 2);
            }
            TextView msgTv = tv(rawBody, 13.5f, fg(), 500);
            msgTv.setMaxWidth(maxBubblePx);
            add(bubble, msgTv, -2, -2, 0, 0, 0, 0);

            bubble.setOnLongClickListener(v -> { selectedMsg = idx; build(); return true; });
            bubble.setOnClickListener(v -> { if (selectedMsg >= 0) { selectedMsg = -1; build(); } });
            add(bc, bubble, -2, -2, 0, 0, 0, 2);

            if (m[1] != null && !m[1].isEmpty()) {
                TextView tm = tv(m[1], 10f, muted(), 400);
                LinearLayout.LayoutParams tp = new LinearLayout.LayoutParams(-2, -2);
                tp.gravity = Gravity.END;
                tp.setMargins(dp(2), 0, dp(3), 0);
                bc.addView(tm, tp);
            }
            r.addView(bc, new LinearLayout.LayoutParams(-2, -2));
            add(content, r, -1, -2, 0, 0, 0, 0);
        }

        final ScrollView chatScroll = scrollView;
        final int chatGen = buildGen;
        chatScroll.post(() -> {
            if (chatGen == buildGen && "spaceChat".equals(screen))
                chatScroll.fullScroll(View.FOCUS_DOWN);
        });

        // 3. Fixed Composer in bottomDock (ALWAYS at bottom of screen right above bottom nav!)
        if (!replyTo.isEmpty()) {
            LinearLayout rb = row();
            rb.setBackground(shapeStroke(card2(), 12, 0xFF3B82F6, 1f));
            rb.setPadding(dp(10), dp(7), dp(8), dp(7));
            View acc = new View(this);
            acc.setBackground(shapeFlat(0xFF3B82F6, 2));
            add(rb, acc, 3, 30, 0, 0, 9, 0);
            LinearLayout c = col();
            add(c, tv("Reply to " + (replySender.isEmpty() ? "message" : replySender), 11f, 0xFF3B82F6, 700), -1, -2, 0, 0, 0, 1);
            TextView rt = tv(replyTo, 12f, muted(), 400);
            rt.setSingleLine(true);
            rt.setEllipsize(TextUtils.TruncateAt.END);
            add(c, rt, -1, -2, 0, 0, 0, 0);
            weight(rb, c);
            FrameLayout close = new FrameLayout(this);
            close.addView(iconView(Icons.glyph(this, "close", muted(), 14), 14),
                    new FrameLayout.LayoutParams(dp(14), dp(14), Gravity.CENTER));
            add(rb, close, 28, 28, 4, 0, 0, 0);
            close.setOnClickListener(v -> { harvest(root); replyTo = ""; replySender = ""; build(); });
            add(bottomDock, rb, -1, -2, 14, 4, 14, 2);
        }

        LinearLayout comp = row();
        comp.setPadding(dp(14), dp(6), dp(14), dp(8));

        FrameLayout attach = new FrameLayout(this);
        attach.setBackground(oval(light ? 0xFFE2E8F0 : 0xFF282934));
        attach.addView(iconView(Icons.glyph(this, "plus", fg(), 18), 18),
                new FrameLayout.LayoutParams(dp(18), dp(18), Gravity.CENTER));
        add(comp, attach, 38, 38, 0, 0, 8, 0);
        attach.setOnClickListener(v -> menuDialog("Attach",
                new String[]{"File", "Media", "Location", "Contact", "Camera"},
                new Runnable[]{
                        () -> { harvest(root); pickFile(44, "*/*"); },
                        () -> { harvest(root); pickFile(44, "image/*"); },
                        () -> openUrl("https://maps.google.com"),
                        () -> {
                            try { startActivity(new Intent(Intent.ACTION_PICK, ContactsContract.Contacts.CONTENT_URI)); }
                            catch (Exception e) { toastNow("No contacts app", Toast.LENGTH_SHORT); }
                        },
                        () -> {
                            try { startActivity(new Intent(MediaStore.ACTION_IMAGE_CAPTURE)); }
                            catch (Exception e) { toastNow("No camera app", Toast.LENGTH_SHORT); }
                        }
                }));

        LinearLayout fieldWrap = row();
        fieldWrap.setBackground(shapeStroke(light ? 0xFFFFFFFF : 0xFF242530, 22, light ? 0xFFCBD5E1 : 0xFF383A4A, 1f));
        fieldWrap.setPadding(dp(11), 0, dp(10), 0);
        ImageView smile = iconView(Icons.glyph(this, "smile", muted(), 18), 18);
        add(fieldWrap, smile, 18, 18, 0, 0, 8, 0);

        EditText in = new EditText(this);
        in.setHint("Enter your text");
        in.setHintTextColor(muted());
        in.setTextColor(fg());
        in.setTag("chatInput");
        in.setSingleLine(true);
        in.setTextSize(TypedValue.COMPLEX_UNIT_DIP, 13.5f);
        in.setTypeface(tf(400));
        in.setBackgroundColor(0);
        if (form.containsKey("chatInput")) {
            String prevTxt = form.get("chatInput");
            in.setText(prevTxt);
            in.setSelection(prevTxt.length());
        }
        in.setPadding(0, dp(9), 0, dp(9));
        weight(fieldWrap, in);

        smile.setOnClickListener(v -> {
            in.requestFocus();
        });

        ImageView cam = iconView(Icons.glyph(this, "camera", muted(), 18), 18);
        add(fieldWrap, cam, 18, 18, 6, 0, 2, 0);
        cam.setOnClickListener(v -> {
            try { startActivity(new Intent(MediaStore.ACTION_IMAGE_CAPTURE)); }
            catch (Exception e) { pickFile(44, "image/*"); }
        });

        LinearLayout.LayoutParams fp = new LinearLayout.LayoutParams(0, -2);
        fp.weight = 1;
        fp.setMargins(0, 0, dp(8), 0);
        comp.addView(fieldWrap, fp);

        FrameLayout send = new FrameLayout(this);
        send.setBackground(ovalStroke(0xFFFFFFFF, 0x22000000, 1f));
        send.setElevation(0);
        send.addView(iconView(Icons.glyph(this, "sendReturn", 0xFF11121A, 18), 18),
                new FrameLayout.LayoutParams(dp(18), dp(18), Gravity.CENTER));
        add(comp, send, 40, 40, 0, 0, 0, 0);
        add(bottomDock, comp, -1, -2, 0, 0, 0, 0);

        Runnable doSend = () -> {
            String m = clean(in.getText().toString());
            if (m.isEmpty()) return;
            if (m.startsWith("You: ")) m = m.substring(5).trim();
            List<String[]> userMsgs = userMessages(param);
            String time = new SimpleDateFormat("HH.mm", Locale.US).format(new Date());
            String body = replyTo.isEmpty() ? m : "↩ " + replySender + ": " + replyTo + " — " + m;
            userMsgs.add(new String[]{"You", time, body});
            saveUserMessages(param, userMsgs);
            form.remove("chatInput");
            replyTo = "";
            replySender = "";
            selectedMsg = -1;
            build();
        };
        send.setOnClickListener(v -> doSend.run());
        in.setOnEditorActionListener((v, actionId, event) -> { doSend.run(); return true; });
    }

    void bubbleAction(String act, String[] sel, List<String[]> shown) {
        String cleanBody = sel[2].startsWith("You: ") ? sel[2].substring(5) : sel[2];
        switch (act) {
            case "reply":
                replySender = sel[0];
                replyTo = cleanBody;
                selectedMsg = -1;
                build();
                break;
            case "star":
                selectedMsg = -1;
                toast1("Message starred");
                build();
                break;
            case "pin":
                selectedMsg = -1;
                toast1("Message pinned");
                build();
                break;
            case "copy": {
                android.content.ClipboardManager cm = (android.content.ClipboardManager) getSystemService(CLIPBOARD_SERVICE);
                if (cm != null) cm.setPrimaryClip(ClipData.newPlainText("message", cleanBody));
                selectedMsg = -1;
                toast1("Copied");
                build();
                break;
            }
            case "trash":
                confirm("Delete message?", "This message will be deleted.", "Delete", () -> {
                    List<String[]> u = userMessages(param);
                    boolean removed = u.removeIf(m -> m[0].equals(sel[0]) && m[2].equals(cleanBody));
                    if (removed) {
                        saveUserMessages(param, u);
                    } else {
                        String cur = prefs.getString("delSeed_" + activeAccount() + "_s" + paramSid, "");
                        String tok = sel[0] + ":" + cleanBody;
                        prefs.edit().putString("delSeed_" + activeAccount() + "_s" + paramSid, cur.isEmpty() ? tok : cur + "\n" + tok).apply();
                    }
                    selectedMsg = -1;
                    build();
                });
                break;
            case "forward":
                forwardMsg = cleanBody;
                forwardSel.clear();
                selectedMsg = -1;
                showForwardModal();
                break;
            default:
                menuDialog("Message", new String[]{"Reply", "Copy", "Forward", "Delete"},
                        new Runnable[]{
                                () -> bubbleAction("reply", sel, shown),
                                () -> bubbleAction("copy", sel, shown),
                                () -> bubbleAction("forward", sel, shown),
                                () -> bubbleAction("trash", sel, shown)
                        });
                break;
        }
    }

    /** Forward modal matching agenthub-space-forward-list.png, with fallback forwardScreen preserved. */
    void showForwardModal() {
        Dialog d = newDialog();
        LinearLayout c = col();
        c.setPadding(dp(18), dp(16), dp(18), dp(14));
        c.setBackground(shapeStroke(light ? 0xFFFFFFFF : 0xFF1D1F2B, 18, light ? 0xFFCBD5E1 : 0xFF3A3D52, 1f));
        LinearLayout head = row();
        add(head, tv("Forward to", 16.5f, fg(), 700), -2, -2, 0, 0, 0, 0);
        spacer(head);
        FrameLayout xBtn = new FrameLayout(this);
        xBtn.addView(iconView(Icons.glyph(this, "close", muted(), 15), 15),
                new FrameLayout.LayoutParams(dp(15), dp(15), Gravity.CENTER));
        add(head, xBtn, 28, 28, 0, 0, 0, 0);
        xBtn.setOnClickListener(v -> d.dismiss());
        add(c, head, -1, -2, 0, 0, 0, 10);

        List<String[]> sps = spaces();
        if (sps.isEmpty()) add(c, tv("No spaces yet", 13f, muted(), 400), -1, -2, 4, 2, 4, 10);
        for (int i = 0; i < sps.size(); i++) {
            final String[] sp = sps.get(i);
            LinearLayout r = row();
            r.setPadding(0, dp(9), 0, dp(9));
            add(r, spaceAvatar(sp[0], sp.length > 4 ? sp[4] : "", 36), 36, 36, 0, 0, 12, 0);
            add(r, tv(sp[0], 14f, fg(), 600), -2, -2, 0, 0, 0, 0);
            r.setOnClickListener(v -> {
                d.dismiss();
                String time = new SimpleDateFormat("HH.mm", Locale.US).format(new Date());
                List<String[]> u = userMessages(sp[0], sidOfRecord(sp));
                u.add(new String[]{"You", time, forwardMsg});
                saveUserMessages(sp[0], u);
                toast1("Forwarded to " + sp[0]);
                build();
            });
            add(c, r, -1, -2, 0, 0, 0, 0);
            if (i < sps.size() - 1) hairline(c, 0);
        }
        d.setContentView(c);
        if (d.getWindow() != null) {
            d.getWindow().setBackgroundDrawable(new ColorDrawable(0));
            d.getWindow().setWindowAnimations(0);
            d.getWindow().setLayout((int) (getResources().getDisplayMetrics().widthPixels * 0.84f), -2);
        }
        d.show();
    }

    void forwardScreen() {
        addCompactFormHeader("Forward to", backTo, null);
        if (spaces().isEmpty()) add(content, tv("No spaces yet", 13.5f, muted(), 400), -1, -2, 0, 24, 0, 0);
        for (String[] x : spaces()) {
            LinearLayout r = row();
            r.setPadding(0, dp(9), 0, dp(9));
            add(r, spaceAvatar(x[0], x.length > 4 ? x[4] : "", 38), 38, 38, 0, 0, 12, 0);
            LinearLayout c = col();
            add(c, tv(x[0], 14f, fg(), 700), -1, -2, 0, 0, 0, 1);
            add(c, tv(x[1], 11.5f, muted(), 400), -1, -2, 0, 0, 0, 0);
            weight(r, c);
            boolean on = forwardSel.contains(x[0]);
            FrameLayout chk = new FrameLayout(this);
            if (on) {
                chk.setBackground(oval(0xFF22C55E));
                chk.addView(iconView(Icons.glyph(this, "check", 0xFFFFFFFF, 13), 13),
                        new FrameLayout.LayoutParams(dp(13), dp(13), Gravity.CENTER));
            } else {
                chk.setBackground(ovalStroke(fieldBg(), borderCol(), 1f));
            }
            add(r, chk, 24, 24, 0, 0, 0, 0);
            r.setOnClickListener(v -> {
                if (on) forwardSel.remove(x[0]); else forwardSel.add(x[0]);
                build();
            });
            add(content, r, -1, -2, 0, 0, 0, 0);
            hairline(content, 50);
        }
        TextView btn = primaryBtn("Forward (" + forwardSel.size() + ")", true);
        btn.setOnClickListener(v -> {
            if (forwardSel.isEmpty()) { toastNow("Select a Space first", Toast.LENGTH_SHORT); return; }
            String time = new SimpleDateFormat("HH.mm", Locale.US).format(new Date());
            for (String sp : forwardSel) {
                int fsid = serverSpaceId(sp);
                if (spaceNameAmbiguous(sp)) continue;
                List<String[]> all = userMessages(sp, fsid);
                all.add(new String[]{"You", time, forwardMsg});
                saveUserMessages(sp, fsid, all);
            }
            screen = backTo;
            toast1("Forwarded");
            build();
        });
    }

    // ================= 3. MEDIA, ADD MEDIA, & MEDIA DETAIL (Bugs #4 & #5) =================

    String[][] mediaDefaults() { return new String[][]{}; }

    List<String[]> mediaItems() {
        List<String[]> l = savedItems("media_items", mediaDefaults(), 8);
        Set<String> h = hiddenMediaSet();
        l.removeIf(x -> {
            boolean copy = String.join("|", x).contains("From Discover");
            int mrid = ridOfRecord(x);
            if (copy && isDeletedCopyId("media", x[0], mrid)) return true;
            if (!copy && ((mrid <= 0 && h.contains(x[0]))
                    || isTombstonedId("media", x[0], mrid))) return true;
            return x.length < 2 || x[1].trim().isEmpty(); // no file, no card
        });
        for (String[] x : l)
            if (x[1].startsWith("storage/")) x[1] = "https://agent-hub.biz.id/" + x[1];
        return l;
    }

    String mediaType(String n) {
        String s = n == null ? "" : n.toLowerCase();
        if (s.endsWith(".mp3") || s.endsWith(".wav") || s.endsWith(".m4a") || s.endsWith(".ogg")) return "music";
        if (s.endsWith(".mp4") || s.endsWith(".mov") || s.endsWith(".mkv") || s.endsWith(".webm")) return "video";
        if (s.endsWith(".jpg") || s.endsWith(".jpeg") || s.endsWith(".png") || s.endsWith(".svg") || s.endsWith(".webp")) return "image";
        return "file";
    }

    int mediaPaletteColor(int idx, String name) {
        if (idx >= 0) return MEDIA_PALETTE[idx % MEDIA_PALETTE.length];
        return MEDIA_PALETTE[Math.abs(name.hashCode()) % MEDIA_PALETTE.length];
    }

    FrameLayout mediaThumbView(String[] x, int idx, float radiusDp, int iconDp) {
        FrameLayout tile = new FrameLayout(this);
        int col = mediaPaletteColor(idx, x[0]);
        String type = mediaType(x[0]);
        tile.setBackground(shapeFlat(col, radiusDp));
        clipRound(tile, radiusDp);

        boolean loadedImg = false;
        String thumbUri = x.length > 7 && (x[7].startsWith("content://") || x[7].startsWith("file://"))
                ? x[7] : (x.length > 1 ? x[1] : "");
        ImageView remoteIv = null;
        if (!thumbUri.isEmpty() && "image".equals(type)) {
            Bitmap bmp = loadThumb(thumbUri, dp(130));
            if (bmp != null) {
                ImageView iv = new ImageView(this);
                iv.setScaleType(ImageView.ScaleType.CENTER_CROP);
                iv.setImageBitmap(bmp);
                tile.addView(iv, new FrameLayout.LayoutParams(-1, -1));
                loadedImg = true;
            } else if (thumbUri.startsWith("https://agent-hub.biz.id/storage/")
                    || thumbUri.startsWith("storage/")) {
                remoteIv = new ImageView(this);
                remoteIv.setScaleType(ImageView.ScaleType.CENTER_CROP);
                tile.addView(remoteIv, new FrameLayout.LayoutParams(-1, -1));
            }
        }
        if (!loadedImg) {
            ImageView ic = iconView(Icons.mediaTypeIcon(this, type, 0xF2FFFFFF, iconDp), iconDp);
            ic.setAlpha(0.92f);
            tile.addView(ic, new FrameLayout.LayoutParams(dp(iconDp), dp(iconDp), Gravity.CENTER));
            if (remoteIv != null) loadRemoteThumb(remoteIv, ic, discoverMediaUrl(thumbUri));
        }
        return tile;
    }

    void mediaScreen() {
        addMainHeader("Media", null);
        LinearLayout holder = col();
        addFixedSearchBox("Search media", mediaQuery, false, false, q -> {
            mediaQuery = q;
            drawMedia(holder, q);
        });
        add(content, holder, -1, -2, 0, 0, 0, 0);
        drawMedia(holder, mediaQuery);
        addBottomLeftViewDropdown(mediaView, v -> {
            mediaView = v;
            prefs.edit().putString("mediaView", v).apply();
            viewPopupOpen = false;
            build();
        });
    }

    void drawMedia(LinearLayout holder, String q) {
        holder.removeAllViews();
        String ql = q == null ? "" : q.trim().toLowerCase();
        List<String[]> items = new ArrayList<>();
        for (String[] x : mediaItems()) if (ql.isEmpty() || x[0].toLowerCase().contains(ql)) items.add(x);

        if (items.isEmpty()) {
            LinearLayout emp = col();
            emp.setGravity(Gravity.CENTER);
            ImageView ic = iconView(Icons.nav(this, "Media", muted()), 46);
            ic.setAlpha(0.45f);
            add(emp, ic, 46, 46, 0, 42, 0, 10);
            TextView t = tv("No media yet", 16f, fg(), 700);
            t.setGravity(Gravity.CENTER);
            add(emp, t, -1, -2, 0, 0, 0, 4);
            TextView s2 = tv("Tap + to add your first media.", 12.5f, muted(), 400);
            s2.setGravity(Gravity.CENTER);
            add(emp, s2, -1, -2, 0, 0, 0, 0);
            add(holder, emp, -1, -2, 0, 0, 0, 0);
            return;
        }

        if ("List".equals(mediaView)) {
            for (int i = 0; i < items.size(); i++) {
                final String[] x = items.get(i);
                LinearLayout r = row();
                r.setPadding(0, dp(8), 0, dp(8));
                add(r, mediaThumbView(x, i, 10f, 20), 40, 40, 0, 0, 12, 0);
                LinearLayout c = col();
                TextView nm = tv(x[0], 13.5f, fg(), 700);
                nm.setSingleLine(true);
                nm.setEllipsize(TextUtils.TruncateAt.END);
                add(c, nm, -1, -2, 0, 0, 0, 2);
                String vis = (x.length > 2 && !x[2].isEmpty()) ? x[2] : "Private";
                add(c, tv(mediaType(x[0]) + " · " + vis, 11.5f, muted(), 400), -1, -2, 0, 0, 0, 0);
                weight(r, c);

                FrameLayout more = new FrameLayout(this);
                more.addView(iconView(Icons.glyph(this, "more", muted(), 16), 16),
                        new FrameLayout.LayoutParams(dp(16), dp(16), Gravity.CENTER));
                add(r, more, 28, 32, 4, 0, 0, 0);
                more.setOnClickListener(v -> mediaOptions(x));
                r.setOnClickListener(v -> openMedia(x));
                add(holder, r, -1, -2, 0, 0, 0, 0);
                hairline(holder, 52);
            }
        } else if ("Tiles".equals(mediaView)) {
            for (int r = 0; r * 2 < items.size(); r++) {
                LinearLayout row = row();
                for (int c = 0; c < 2; c++) {
                    int idx = r * 2 + c;
                    LinearLayout cell = col();
                    if (idx < items.size()) {
                        final String[] x = items.get(idx);
                        FrameLayout thumb = mediaThumbView(x, idx, 14f, 30);
                        add(cell, thumb, -1, 134, 0, 0, 0, 5);
                        TextView nm = tv(x[0], 12f, fg(), 600);
                        nm.setSingleLine(true);
                        nm.setEllipsize(TextUtils.TruncateAt.END);
                        add(cell, nm, -1, -2, 2, 0, 2, 0);
                        cell.setOnClickListener(v -> openMedia(x));
                        cell.setOnLongClickListener(v -> { mediaOptions(x); return true; });
                    }
                    LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, -2);
                    p.weight = 1;
                    p.setMargins(dp(c == 0 ? 0 : 5), dp(4), dp(c == 0 ? 5 : 0), dp(8));
                    row.addView(cell, p);
                }
                add(holder, row, -1, -2, 0, 0, 0, 0);
            }
        } else {
            // 3-column portrait Grid matching Media v14
            for (int r = 0; r * 3 < items.size(); r++) {
                LinearLayout row = row();
                for (int c = 0; c < 3; c++) {
                    int idx = r * 3 + c;
                    View cell;
                    if (idx < items.size()) {
                        final String[] x = items.get(idx);
                        FrameLayout tile = mediaThumbView(x, idx, 13f, 24);
                        tile.setOnClickListener(v -> openMedia(x));
                        tile.setOnLongClickListener(v -> { mediaOptions(x); return true; });
                        cell = tile;
                    } else {
                        cell = new View(this);
                    }
                    LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, dp(112));
                    p.weight = 1;
                    p.setMargins(dp(c == 0 ? 0 : 4), dp(4), dp(c == 2 ? 0 : 4), dp(4));
                    row.addView(cell, p);
                }
                add(holder, row, -1, -2, 0, 0, 0, 0);
            }
        }
    }

    /** Floating bottom-left View switcher + anchored bottom-left upward dropdown (Bug #4 fix!). */
    void addBottomLeftViewDropdown(String currentView, java.util.function.Consumer<String> onSelect) {
        if (viewPopupOpen) {
            View scrim = new View(this);
            scrim.setBackgroundColor(0x01000000);
            scrim.setOnClickListener(v -> { viewPopupOpen = false; build(); });
            root.addView(scrim, new FrameLayout.LayoutParams(-1, -1));

            LinearLayout pop = col();
            pop.setBackground(shapeStroke(light ? 0xFFFFFFFF : 0xFF1F212D, 14, light ? 0xFFCBD5E1 : 0xFF3E4156, 1f));
            pop.setPadding(dp(6), dp(6), dp(6), dp(6));
            pop.setElevation(0);
            String[][] opts = {{"Grid", "grid"}, {"Tiles", "tiles"}, {"List", "list"}};
            for (int i = 0; i < opts.length; i++) {
                final String vName = opts[i][0];
                boolean on = vName.equals(currentView);
                LinearLayout item = row();
                item.setPadding(dp(10), dp(8.5f), dp(12), dp(8.5f));
                if (on) item.setBackground(shapeFlat(light ? 0xFFE8EEF6 : 0xFF2D3040, 9));
                add(item, iconView(Icons.glyph(this, opts[i][1], on ? tealText() : fg(), 15), 15), 15, 15, 0, 0, 10, 0);
                add(item, tv(vName, 13f, on ? tealText() : fg(), on ? 700 : 500), -2, -2, 0, 0, 0, 0);
                item.setOnClickListener(v -> onSelect.accept(vName));
                add(pop, item, -1, -2, 0, 0, 0, 0);
            }
            FrameLayout.LayoutParams pp = new FrameLayout.LayoutParams(dp(132), -2);
            pp.gravity = Gravity.BOTTOM | Gravity.START;
            pp.leftMargin = dp(18);
            pp.bottomMargin = dp(112);
            root.addView(pop, pp);
        }

        LinearLayout btn = row();
        btn.setPadding(dp(12), dp(8.5f), dp(12), dp(8.5f));
        btn.setBackground(shapeStroke(light ? 0xFFFFFFFF : 0xFF1F212D, 12, light ? 0xFFCBD5E1 : 0xFF3A3D4F, 1f));
        btn.setElevation(0);
        String icKind = "Grid".equals(currentView) ? "grid" : "Tiles".equals(currentView) ? "tiles" : "list";
        add(btn, iconView(Icons.glyph(this, icKind, fg(), 15), 15), 15, 15, 0, 0, 8, 0);
        add(btn, tv(currentView, 12.5f, fg(), 700), -2, -2, 0, 0, 8, 0);
        add(btn, iconView(Icons.glyph(this, viewPopupOpen ? "chevUp" : "chevDown", muted(), 13), 13), 13, 13, 0, 0, 0, 0);
        btn.setOnClickListener(v -> { viewPopupOpen = !viewPopupOpen; build(); });

        FrameLayout.LayoutParams bp = new FrameLayout.LayoutParams(-2, -2);
        bp.gravity = Gravity.BOTTOM | Gravity.START;
        bp.leftMargin = dp(18);
        bp.bottomMargin = dp(72);
        root.addView(btn, bp);
    }

    void openMedia(String[] x) {
        param = x[0];
        param2 = x.length > 7 && (x[7].startsWith("content://") || x[7].startsWith("file://"))
                ? x[7] : (x.length > 1 ? x[1] : "");
        param3 = (x.length > 2 && !x[2].isEmpty()) ? x[2] : "Private";
        go("mediaDetail", "main");
    }

    void mediaOptions(String[] x) {
        menuDialog(x[0], new String[]{"Rename", "Delete", "Copy", "Detail", "Forward"},
                new Runnable[]{
                        () -> renameMedia(x),
                        () -> deleteMedia(x),
                        () -> {
                            String[] cp = pad(x, 7); cp[0] = clean(x[0]) + " copy";
                            appendItem("media_items", String.join("|", cp));
                            toast1("Copied");
                            build();
                        },
                        () -> openMedia(x),
                        () -> {
                            forwardMsg = "📎 " + x[0];
                            showForwardModal();
                        }
                });
    }

    void renameMedia(String[] x) {
        Dialog d = newDialog();
        LinearLayout c = col();
        c.setPadding(dp(20), dp(18), dp(20), dp(16));
        c.setBackground(shapeStroke(light ? 0xFFFFFFFF : 0xFF1D1F2B, 18, borderCol(), 1f));
        add(c, tv("Rename", 16.5f, fg(), 700), -1, -2, 0, 0, 0, 10);
        EditText e = new EditText(this);
        e.setText(x[0]);
        e.setSingleLine(true);
        e.setTextColor(fg());
        e.setTextSize(TypedValue.COMPLEX_UNIT_DIP, 13.5f);
        e.setTypeface(tf(400));
        e.setPadding(dp(12), dp(10), dp(12), dp(10));
        e.setBackground(shape(fieldBg(), 11));
        add(c, e, -1, -2, 0, 0, 0, 14);

        LinearLayout r = row();
        TextView cancel = tv("Cancel", 13.5f, fg(), 600);
        cancel.setGravity(Gravity.CENTER);
        cancel.setPadding(0, dp(10), 0, dp(10));
        cancel.setBackground(shapeFlat(card2(), 11));
        LinearLayout.LayoutParams cp = new LinearLayout.LayoutParams(0, -2);
        cp.weight = 1;
        cp.setMargins(0, 0, dp(8), 0);
        r.addView(cancel, cp);

        TextView save = tv("Save", 13.5f, 0xFF041820, 700);
        save.setGravity(Gravity.CENTER);
        save.setPadding(0, dp(10), 0, dp(10));
        save.setBackground(gradBtn(11));
        LinearLayout.LayoutParams op = new LinearLayout.LayoutParams(0, -2);
        op.weight = 1;
        r.addView(save, op);
        add(c, r, -1, -2, 0, 0, 0, 0);

        cancel.setOnClickListener(v -> d.dismiss());
        save.setOnClickListener(v -> {
            String nm = clean(e.getText().toString());
            d.dismiss();
            if (nm.isEmpty()) return;
            List<String[]> items = mediaItems();
            for (String[] it : items) if (it[0].equals(x[0])) it[0] = nm;
            replaceItems("media_items", items, mediaDefaults());
            boolean wasDefault = false;
            for (String[] dd : mediaDefaults()) if (dd[0].equals(x[0])) wasDefault = true;
            if (wasDefault) {
                Set<String> hidden = new HashSet<>(Arrays.asList(prefs.getString("hiddenMedia", "").split("\n")));
                hidden.add(x[0]);
                prefs.edit().putString("hiddenMedia", String.join("\n", hidden)).apply();
                appendItem("media_items", nm + "|" + (x.length > 1 ? x[1] : "") + "|" + (x.length > 2 ? x[2] : "Private"));
            }
            param = nm;
            toast1("Renamed");
            build();
        });
        d.setContentView(c);
        if (d.getWindow() != null) {
            d.getWindow().setBackgroundDrawable(new ColorDrawable(0));
            d.getWindow().setWindowAnimations(0);
            d.getWindow().setLayout((int) (getResources().getDisplayMetrics().widthPixels * 0.82f), -2);
        }
        d.show();
    }

    void deleteMedia(String[] x) {
        confirm("Delete media?", "Delete \"" + x[0] + "\"?", "Delete", () -> {
            boolean copy = String.join("|", x).contains("From Discover");
            int drid = ridOfRecord(x);
            List<String[]> items = mediaItems();
            items.removeIf(it -> drid > 0 ? ridOfRecord(it) == drid : it[0].equals(x[0]));
            replaceItems("media_items", items, mediaDefaults());
            if (!copy && drid <= 0) {
                Set<String> hidden = hiddenMediaSet();
                hidden.add(x[0]);
                prefs.edit().putString("hiddenMedia", String.join("\n", hidden)).apply();
            }
            // v1.5.3: actually delete the server record too (incl. Public),
            // so it leaves Discover. A Discover copy deletes only itself.
            if (copy) { addDeletedCopyId("media", x[0], drid); pushDeleteMatch("media", x[0], "Private", true, false, drid); }
            else {
                addTombstoneId("media", x[0], drid);
                pushDeleteMatch("media", x[0], x.length > 2 ? x[2] : null, false, false, drid);
            }
            tab = "Media";
            screen = "main";
            toast1("Deleted");
            build();
        });
    }

    void addMedia() {
        // Fixed compact header, bottom nav HIDDEN (Add Media v6, Bug #5 fix!)
        addCompactFormHeader("Add Media", "main", null);

        fieldLabel("Upload media");
        LinearLayout up = col();
        up.setGravity(Gravity.CENTER);
        up.setPadding(dp(14), dp(15), dp(14), dp(15));
        up.setBackground(shape(fieldBg(), 14));
        add(up, iconView(Icons.glyph(this, "uploadArrow", fg(), 19), 19), 19, 19, 0, 0, 0, 6);
        TextView t1 = tv("Tap to upload", 13.5f, fg(), 700);
        t1.setGravity(Gravity.CENTER);
        add(up, t1, -1, -2, 0, 0, 0, 2);
        TextView t2 = tv(pickedName.isEmpty() ? "Image, video, audio, file" : "Selected: " + pickedName,
                11.5f, pickedName.isEmpty() ? muted() : tealText(), pickedName.isEmpty() ? 400 : 600);
        t2.setGravity(Gravity.CENTER);
        t2.setSingleLine(true);
        t2.setEllipsize(TextUtils.TruncateAt.MIDDLE);
        add(up, t2, -1, -2, 8, 0, 8, 0);
        add(content, up, -1, -2, 0, 0, 0, 6);
        up.setOnClickListener(v -> { harvest(root); pickFile(42, "*/*"); });

        fieldLabel("File name");
        EditText name = singleField("e.g. photo-1.jpg", "mediaName", false);
        if (name.getText().toString().isEmpty() && !pickedName.isEmpty()) name.setText(pickedName);

        fieldLabel("Project");
        List<String> projOptList = new ArrayList<>();
        projOptList.add("No project");
        projOptList.addAll(Arrays.asList(projectNames()));
        String[] projOpts = projOptList.toArray(new String[0]);
        String curProj = form.getOrDefault("mediaProject", "No project");
        if (!projOptList.contains(curProj)) curProj = "No project";
        dropdownFieldWithBadge(curProj, projOpts, "mediaProject", true);

        fieldLabel("Visibility");
        segControl(new String[]{"Private", "Public"}, addVis, v -> addVis = v);

        fieldLabel("Description");
        EditText desc = multiField("What is this media about?", "mediaDesc", 52);

        fieldLabel("Tags");
        HorizontalScrollView tagScroll = new HorizontalScrollView(this);
        tagScroll.setHorizontalScrollBarEnabled(false);
        LinearLayout tags = row();
        for (final String tg : new ArrayList<>(mediaTags)) {
            TextView chip = tv(tg + "  ×", 12f, fg(), 600);
            chip.setPadding(dp(13), dp(6.5f), dp(13), dp(6.5f));
            chip.setBackground(shape(fieldBg(), 16));
            add(tags, chip, -2, -2, 0, 0, 7, 0);
            chip.setOnClickListener(v -> { harvest(root); mediaTags.remove(tg); build(); });
        }
        FrameLayout addTag = new FrameLayout(this);
        addTag.setBackground(ovalStroke(0xFFFFFFFF, 0x22000000, 1f));
        addTag.addView(iconView(Icons.glyph(this, "plus", 0xFF11121A, 13), 13),
                new FrameLayout.LayoutParams(dp(13), dp(13), Gravity.CENTER));
        add(tags, addTag, 29, 29, 0, 0, 0, 0);
        addTag.setOnClickListener(v -> promptAddTag());
        tagScroll.addView(tags);
        add(content, tagScroll, -1, -2, 0, 0, 0, 6);

        fieldLabel("Add to Space");
        List<String> spaceOptList = new ArrayList<>();
        spaceOptList.add("No space");
        spaceOptList.addAll(Arrays.asList(spaceNames()));
        String curSpace = form.getOrDefault("mediaSpace", "No space");
        if (!spaceOptList.contains(curSpace)) curSpace = "No space";
        dropdownFieldWithBadge(curSpace, spaceOptList.toArray(new String[0]), "mediaSpace", false);

        TextView btn = primaryBtn("Save", false);
        btn.setOnClickListener(v -> {
            harvest(root);
            String nm = clean(name.getText().toString());
            if (nm.isEmpty()) nm = pickedName;
            if (nm.isEmpty()) {
                toastNow("Enter a file name or upload a file first", Toast.LENGTH_SHORT);
                return;
            }
            if (pickedUri.isEmpty()) {
                toastNow("Upload a file first", Toast.LENGTH_SHORT);
                return;
            }
            String joinedTags = String.join(",", mediaTags);
            final String nmF = clean(nm), uriF = pickedUri, visF = addVis;
            final String descF = clean(desc.getText().toString());
            final String projF = "No project".equals(form.getOrDefault("mediaProject", "No project")) ? "" : form.get("mediaProject");
            final String spaceF = "No space".equals(form.getOrDefault("mediaSpace", "No space")) ? "" : form.get("mediaSpace");
            Runnable finishLocal = () -> {
                form.clear(); formPos.clear();
                pickedUri = ""; pickedName = ""; mediaTags.clear();
                tab = "Media"; screen = "main"; build();
            };
            if (sessionToken().isEmpty()) {
                // Offline/logged out: pending local, uploads on next sync,
                // never in Discover before the server file exists.
                appendItem("media_items", mediaLine(nmF, uriF, visF, descF, joinedTags, projF, spaceF, uriF));
                toast1(nmF + " saved on this device \u00b7 sign in to upload");
                finishLocal.run();
                return;
            }
            btn.setText("Uploading\u2026");
            btn.setEnabled(false);
            uploadMediaFile(nmF, uriF, visF, descF, joinedTags, projF, spaceF, (o, err) -> {
                if (o == null) {
                    appendItem("media_items", mediaLine(nmF, uriF, visF, descF, joinedTags, projF, spaceF, uriF));
                    toast1("Upload failed: " + err + " \u00b7 saved, will retry");
                } else {
                    String detail = o.optString("detail");
                    String uri = detail.startsWith("storage/")
                            ? "https://agent-hub.biz.id/" + detail.split("\\|", -1)[0] : uriF;
                    clearTombstone("media", nmF); unhideMedia(nmF);
                    appendItem("media_items", mediaLine(nmF, uri, visF, descF, joinedTags, projF, spaceF, uriF));
                    toast1(nmF + ("Public".equals(visF) ? " uploaded \u00b7 now in Discover" : " uploaded"));
                    syncFromServer(false);
                }
                finishLocal.run();
            });
        });
    }

    void promptAddTag() {
        Dialog d = newDialog();
        LinearLayout c = col();
        c.setPadding(dp(18), dp(16), dp(18), dp(14));
        c.setBackground(shapeStroke(light ? 0xFFFFFFFF : 0xFF1D1F2B, 16, borderCol(), 1f));
        add(c, tv("Add tag", 15.5f, fg(), 700), -1, -2, 0, 0, 0, 8);
        EditText e = new EditText(this);
        e.setHint("e.g. final");
        e.setHintTextColor(muted());
        e.setTextColor(fg());
        e.setSingleLine(true);
        e.setTextSize(TypedValue.COMPLEX_UNIT_DIP, 13.5f);
        e.setTypeface(tf(400));
        e.setPadding(dp(12), dp(9), dp(12), dp(9));
        e.setBackground(shape(fieldBg(), 10));
        add(c, e, -1, -2, 0, 0, 0, 12);
        TextView addB = tv("Add", 13.5f, 0xFF041820, 700);
        addB.setGravity(Gravity.CENTER);
        addB.setPadding(0, dp(10), 0, dp(10));
        addB.setBackground(gradBtn(10));
        add(c, addB, -1, -2, 0, 0, 0, 0);
        addB.setOnClickListener(v -> {
            String tg = clean(e.getText().toString());
            d.dismiss();
            if (!tg.isEmpty() && !mediaTags.contains(tg)) {
                harvest(root);
                mediaTags.add(tg);
                build();
            }
        });
        d.setContentView(c);
        if (d.getWindow() != null) {
            d.getWindow().setBackgroundDrawable(new ColorDrawable(0));
            d.getWindow().setWindowAnimations(0);
            d.getWindow().setLayout((int) (getResources().getDisplayMetrics().widthPixels * 0.78f), -2);
        }
        d.show();
    }

    String[] spaceNames() {
        List<String> n = new ArrayList<>();
        for (String[] x : spaces()) n.add(x[0]);
        return n.toArray(new String[0]);
    }

    String[] projectNames() {
        List<String> n = new ArrayList<>();
        for (String[] x : projects()) n.add(x[0]);
        return n.toArray(new String[0]);
    }

    void dropdownFieldWithBadge(String defVal, String[] opts, String tag, boolean showBadge) {
        String cur = form.getOrDefault(tag, defVal);
        LinearLayout r = row();
        r.setBackground(shape(fieldBg(), 12));
        r.setPadding(dp(12), dp(9), dp(12), dp(9));
        if (showBadge) {
            String ch = (cur.isEmpty() || "No project".equals(cur)) ? "—" : cur.substring(0, 1).toUpperCase();
            add(r, badgeTile(ch, colorFor(cur), 24, 7f), 24, 24, 0, 0, 10, 0);
        }
        TextView labelTv = tv(cur, 13.5f, fg(), 600);
        labelTv.setSingleLine(true);
        labelTv.setEllipsize(TextUtils.TruncateAt.END);
        weight(r, labelTv);
        add(r, iconView(Icons.glyph(this, "chevDown", muted(), 14), 14), 14, 14, 8, 0, 0, 0);
        add(content, r, -1, -2, 0, 0, 0, 8);
        r.setOnClickListener(v -> {
            harvest(root);
            Runnable[] acts = new Runnable[opts.length];
            for (int i = 0; i < opts.length; i++) {
                final String o = opts[i];
                acts[i] = () -> { form.put(tag, o); build(); };
            }
            menuDialog("Choose", opts, acts);
        });
    }

    void mediaDetail() {
        String[] item = null;
        int itemIdx = 0;
        List<String[]> allM = mediaItems();
        for (int i = 0; i < allM.size(); i++) {
            if (allM.get(i)[0].equals(param)) { item = allM.get(i); itemIdx = i; break; }
        }
        final String[] it = item == null ? new String[]{param, param2, param3, "", "", "", ""} : item;

        FrameLayout moreBtn = new FrameLayout(this);
        moreBtn.addView(iconView(Icons.glyph(this, "more", fg(), 18), 18),
                new FrameLayout.LayoutParams(dp(18), dp(18), Gravity.CENTER));
        moreBtn.setPadding(dp(6), dp(6), dp(6), dp(6));
        moreBtn.setOnClickListener(v -> mediaOptions(it));
        addCompactFormHeader(param, "main", moreBtn);

        String type = mediaType(param);
        if ("image".equals(type) && !param2.isEmpty()) {
            ImageView iv = new ImageView(this);
            iv.setScaleType(ImageView.ScaleType.CENTER_CROP);
            Bitmap bmp = loadThumb(param2, dp(320));
            if (bmp != null) iv.setImageBitmap(bmp);
            else if (param2.startsWith("https://agent-hub.biz.id/storage/") || param2.startsWith("storage/"))
                loadRemoteThumb(iv, null, discoverMediaUrl(param2));
            else { try { iv.setImageURI(Uri.parse(param2)); } catch (Exception ignored) {} }
            iv.setBackground(shapeFlat(0xFF1A1B26, 16));
            clipRound(iv, 16f);
            add(content, iv, -1, 240, 0, 4, 0, 12);
        } else if ("music".equals(type)) {
            LinearLayout prev = col();
            prev.setGravity(Gravity.CENTER);
            prev.setBackground(shape(card(), 18));
            prev.setPadding(dp(18), dp(24), dp(18), dp(22));
            add(prev, mediaThumbView(it, itemIdx, 18f, 44), 116, 116, 0, 0, 0, 14);
            TextView title = tv(param, 16f, fg(), 700);
            title.setGravity(Gravity.CENTER);
            add(prev, title, -1, -2, 0, 0, 0, 2);
            TextView ua = tv("—", 12f, muted(), 400);
            ua.setGravity(Gravity.CENTER);
            add(prev, ua, -1, -2, 0, 0, 0, 14);
            add(prev, progressBar(0, teal, 4f), -1, -2, 0, 0, 0, 6);
            LinearLayout times = row();
            add(times, tv("—", 11f, muted(), 400), -2, -2, 0, 0, 0, 0);
            spacer(times);
            add(times, tv("—", 11f, muted(), 400), -2, -2, 0, 0, 0, 0);
            add(prev, times, -1, -2, 0, 0, 0, 12);

            FrameLayout playBtn = new FrameLayout(this);
            playBtn.setBackground(oval(0xFFFFFFFF));
            final ImageView playIc = iconView(Icons.mediaTypeIcon(this, "video", 0xFF11121A, 22), 22);
            playBtn.addView(playIc, new FrameLayout.LayoutParams(dp(22), dp(22), Gravity.CENTER));
            LinearLayout ctrl = row();
            ctrl.setGravity(Gravity.CENTER);
            add(ctrl, playBtn, 48, 48, 0, 0, 0, 0);
            add(prev, ctrl, -1, -2, 0, 0, 0, 0);
            playBtn.setOnClickListener(v -> togglePlay());
            add(content, prev, -1, -2, 0, 4, 0, 12);
        } else {
            FrameLayout prev = mediaThumbView(it, itemIdx, 16f, 48);
            if ("video".equals(type)) prev.setOnClickListener(v -> openFile());
            add(content, prev, -1, 190, 0, 4, 0, 12);
        }

        TextView fn = tv(param, 15.5f, fg(), 700);
        fn.setSingleLine(true);
        fn.setEllipsize(TextUtils.TruncateAt.MIDDLE);
        add(content, fn, -1, -2, 0, 0, 0, 2);
        add(content, tv(type + " · " + param3, 12f, muted(), 400), -1, -2, 0, 0, 0, 12);

        sectionLabel(content, "DETAIL");
        LinearLayout c = col();
        c.setBackground(shape(card(), 14));
        c.setPadding(dp(14), dp(4), dp(14), dp(4));
        String[][] rows = {
                {"Name", param},
                {"Type", type},
                {"Visibility", param3},
                {"Description", it.length > 3 && !it[3].isEmpty() ? it[3] : "—"},
                {"Project", it.length > 5 && !it[5].isEmpty() ? it[5] : "—"},
                {"Space", it.length > 6 && !it[6].isEmpty() ? it[6] : "—"}
        };
        for (int i = 0; i < rows.length; i++) {
            LinearLayout r = row();
            r.setPadding(0, dp(9.5f), 0, dp(9.5f));
            add(r, tv(rows[i][0], 12.5f, muted(), 400), -2, -2, 0, 0, 12, 0);
            TextView val = tv(rows[i][1], 12.5f, fg(), 600);
            val.setSingleLine(true);
            val.setEllipsize(TextUtils.TruncateAt.MIDDLE);
            val.setGravity(Gravity.END);
            weight(r, val);
            add(c, r, -1, -2, 0, 0, 0, 0);
            if (i < rows.length - 1) hairline(c, 0);
        }
        add(content, c, -1, -2, 0, 0, 0, 12);
        if (!param2.isEmpty()) {
            TextView btn = primaryBtn("Open file", true);
            btn.setOnClickListener(v -> openFile());
        }
    }

    void togglePlay() {
        if (param2 == null || param2.isEmpty()) {
            toastNow("No audio file", Toast.LENGTH_SHORT);
            return;
        }
        try {
            if (player != null && player.isPlaying()) { player.pause(); return; }
            if (player == null) {
                player = new MediaPlayer();
                player.setDataSource(this, Uri.parse(param2));
                player.prepare();
            }
            player.start();
        } catch (Exception e) {
            toastNow("Cannot play this file", Toast.LENGTH_SHORT);
        }
    }

    void openFile() {
        if (param2 == null || param2.isEmpty()) return;
        try {
            Intent i = new Intent(Intent.ACTION_VIEW);
            i.setData(Uri.parse(param2));
            i.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
            startActivity(i);
        } catch (Exception e) {
            toastNow("Cannot open this file", Toast.LENGTH_SHORT);
        }
    }

    @Override
    protected void onActivityResult(int req, int res, Intent data) {
        super.onActivityResult(req, res, data);
        if (res != RESULT_OK || data == null || data.getData() == null) return;
        Uri uri = data.getData();
        try { getContentResolver().takePersistableUriPermission(uri, Intent.FLAG_GRANT_READ_URI_PERMISSION); }
        catch (Exception ignored) {}
        String nm = queryName(uri);
        if (nm.isEmpty()) nm = uri.getLastPathSegment() == null ? "file" : uri.getLastPathSegment();
        if (req == 42) {
            pickedUri = uri.toString();
            pickedName = nm;
            form.put("mediaName", nm);
            build();
        } else if (req == 43) {
            spacePhotoUri = uri.toString();
            spacePhotoName = nm;
            build();
        } else if (req == 44) {
            List<String[]> all = userMessages(param);
            String time = new SimpleDateFormat("HH.mm", Locale.US).format(new Date());
            all.add(new String[]{"You", time, "📎 " + nm});
            saveUserMessages(param, all);
            build();
        } else if (req == 45) {
            workflowName = nm;
            build();
        }
    }

    String queryName(Uri uri) {
        try (Cursor c = getContentResolver().query(uri, null, null, null, null)) {
            if (c != null && c.moveToFirst()) {
                int i = c.getColumnIndex(OpenableColumns.DISPLAY_NAME);
                if (i >= 0) return c.getString(i);
            }
        } catch (Exception ignored) {}
        return "";
    }

    // ================= 4. PROJECT, PROJECT DETAIL, & CREATE PROJECT (Bug #6) =================

    String[][] projectDefaults() { return new String[][]{}; }

    List<String[]> projects() {
        List<String[]> l = savedItems("projects", projectDefaults(), 6);
        l.removeIf(x -> String.join("|", x).contains("From Discover")
                ? isDeletedCopyId("projects", x[0], ridOfRecord(x))
                : isTombstonedId("projects", x[0], ridOfRecord(x)));
        Set<String> arch = new HashSet<>(Arrays.asList(prefs.getString("archivedProjects", "").split("\n")));
        for (String[] x : l) {
            if (arch.contains(x[0])) x[3] = "Archived";
        }
        return l;
    }

    int projProgress(String[] x) {
        try { return Integer.parseInt(x[4]); }
        catch (Exception e) {
            java.util.regex.Matcher m = java.util.regex.Pattern.compile("(\\d+)%").matcher(x[1]);
            return m.find() ? Integer.parseInt(m.group(1)) : 0;
        }
    }

    String projStatus(String[] x) {
        if (!x[3].isEmpty()) return x[3];
        return x[1].contains("Draft") ? "Draft" : x[1].contains("Archived") ? "Archived" : "Active";
    }

    String projVisibility(String[] x) {
        if (!x[2].isEmpty()) return x[2];
        return x[1].contains("Public") ? "Public" : "Private";
    }

    void projectScreen() {
        addMainHeader("Project", null);
        LinearLayout holder = col();
        addFixedSearchBox("Search projects", projQuery, false, false, q -> {
            projQuery = q;
            drawProjects(holder, projects(), q);
        });

        List<String[]> projs = projects();
        // Compact 3-column stats matching Project v15
        LinearLayout stats = row();
        int progSum = 0;
        for (String[] px : projs) progSum += projProgress(px);
        String progDisplay = (projs.isEmpty() ? 0 : progSum / projs.size()) + "%";
        String[][] statItems = {{String.valueOf(projs.size()), "Projects"}, {String.valueOf(agents().size()), "Agents"}, {progDisplay, "Progress"}};
        for (int i = 0; i < 3; i++) {
            LinearLayout c = col();
            c.setGravity(Gravity.CENTER);
            c.setBackground(shape(card(), 13));
            c.setPadding(0, dp(9), 0, dp(9));
            TextView n = tv(statItems[i][0], 17.5f, fg(), 700);
            n.setGravity(Gravity.CENTER);
            add(c, n, -1, -2, 0, 0, 0, 1);
            TextView l = tv(statItems[i][1], 10.5f, muted(), 500);
            l.setGravity(Gravity.CENTER);
            add(c, l, -1, -2, 0, 0, 0, 0);
            LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, -2);
            p.weight = 1;
            p.setMargins(dp(i == 0 ? 0 : 4), 0, dp(i == 2 ? 0 : 4), 0);
            stats.addView(c, p);
        }
        add(content, stats, -1, -2, 0, 2, 0, 10);

        // Filter pills row matching Project v15 / Draft v4 / Archived v2
        LinearLayout f = row();
        for (String x : new String[]{"All", "Active", "Draft", "Archived"}) {
            boolean on = x.equals(projFilter);
            TextView t = tv(x, 12f, on ? 0xFF11121A : fg(), on ? 700 : 500);
            t.setPadding(dp(14), dp(6.5f), dp(14), dp(6.5f));
            t.setBackground(on
                    ? shapeStroke(0xFFFFFFFF, 16, 0x18000000, 0.8f)
                    : shape(card(), 16));
            add(f, t, -2, -2, 0, 0, 7, 0);
            t.setOnClickListener(v -> { projFilter = x; build(); });
        }
        add(content, f, -1, -2, 0, 0, 0, 10);

        add(content, holder, -1, -2, 0, 0, 0, 0);
        drawProjects(holder, projs, projQuery);
    }

    void drawProjects(LinearLayout holder, List<String[]> projs, String q) {
        holder.removeAllViews();
        String ql = q == null ? "" : q.trim().toLowerCase();
        int shown = 0;
        for (String[] x : projs) {
            if (!ql.isEmpty() && !x[0].toLowerCase().contains(ql)) continue;
            String st = projStatus(x);
            if (!"All".equals(projFilter) && !st.equals(projFilter)) continue;
            shown++;

            LinearLayout c = col();
            c.setBackground(shape(card(), 15));
            c.setPadding(dp(13), dp(11), dp(13), dp(11));

            LinearLayout r = row();
            int pCol = colorFor(x[0]);
            add(r, badgeTile(x[0].substring(0, 1).toUpperCase(), pCol, 36, 10f), 36, 36, 0, 0, 11, 0);

            LinearLayout cc = col();
            TextView nm = tv(x[0], 14.5f, fg(), 700);
            nm.setSingleLine(true);
            nm.setEllipsize(TextUtils.TruncateAt.END);
            add(cc, nm, -1, -2, 0, 0, 0, 1.5f);
            String agInfo = x[1].isEmpty() ? st : x[1];
            add(cc, tv(agInfo, 11.5f, muted(), 400), -1, -2, 0, 0, 0, 0);
            weight(r, cc);

            TextView pill = tv(projVisibility(x), 10.5f, muted(), 600);
            pill.setPadding(dp(10), dp(3.5f), dp(10), dp(3.5f));
            pill.setBackground(shapeStroke(0x00000000, 12, light ? 0xFFCBD5E1 : 0xFF3E4052, 1f));
            add(r, pill, -2, -2, 8, 0, 0, 0);
            add(c, r, -1, -2, 0, 0, 0, 10);

            int prog = projProgress(x);
            add(c, progressBar(prog, pCol, 5f), -1, -2, 0, 0, 0, 7);

            LinearLayout meta = row();
            String metaLeft = (x.length > 5 && !x[5].isEmpty())
                    ? (x[5].startsWith("Due") || x[5].startsWith("No ") ? x[5] : "Due " + x[5])
                    : "No due date";
            add(meta, tv(metaLeft, 11f, muted(), 400), -2, -2, 0, 0, 0, 0);
            spacer(meta);
            add(meta, tv(prog + "%", 11f, muted(), 600), -2, -2, 0, 0, 0, 0);
            add(c, meta, -1, -2, 0, 0, 0, 0);

            final String projName = x[0];
            c.setOnLongClickListener(v -> {
                menuDialog(projName, new String[]{"Delete"}, new Runnable[]{() -> deleteProject(projName)});
                return true;
            });
            c.setOnClickListener(v -> {
                param = x[0];
                param2 = x[1];
                projTab = "Overview";
                go("projectDetail", "main");
            });
            add(holder, c, -1, -2, 0, 0, 0, 9);
        }

        if (shown == 0) {
            if ("Archived".equals(projFilter)) {
                LinearLayout emp = col();
                emp.setGravity(Gravity.CENTER);
                FrameLayout box = new FrameLayout(this);
                box.setBackground(shapeStroke(light ? 0xFFFFFFFF : 0xFF151720, 13, light ? 0xFF94A3B8 : 0xFF565A6E, 1.2f));
                box.addView(iconView(Icons.glyph(this, "close", muted(), 28), 28),
                        new FrameLayout.LayoutParams(dp(28), dp(28), Gravity.CENTER));
                add(emp, box, 56, 56, 0, 38, 0, 12);
                TextView t = tv("No archived projects", 15.5f, fg(), 700);
                t.setGravity(Gravity.CENTER);
                add(emp, t, -1, -2, 0, 0, 0, 4);
                TextView s2 = tv("Archived projects will show here.", 12f, muted(), 400);
                s2.setGravity(Gravity.CENTER);
                add(emp, s2, -1, -2, 0, 0, 0, 0);
                add(holder, emp, -1, -2, 0, 0, 0, 0);
            } else {
                TextView t = tv(projs.isEmpty() && ql.isEmpty() ? "No projects yet\nTap + to create your first project." : "No projects found", 14f, muted(), 500);
                t.setGravity(Gravity.CENTER);
                add(holder, t, -1, -2, 0, 36, 0, 0);
            }
        }
    }

    void projectDetail() {
        FrameLayout moreBtn = new FrameLayout(this);
        moreBtn.addView(iconView(Icons.glyph(this, "more", fg(), 18), 18),
                new FrameLayout.LayoutParams(dp(18), dp(18), Gravity.CENTER));
        moreBtn.setPadding(dp(6), dp(6), dp(6), dp(6));
        moreBtn.setOnClickListener(v -> menuDialog(param, new String[]{"Archive", "Delete"},
                new Runnable[]{
                        () -> {
                            String cur = prefs.getString("archivedProjects", "");
                            if (!Arrays.asList(cur.split("\n")).contains(param))
                                prefs.edit().putString("archivedProjects", cur.isEmpty() ? param : cur + "\n" + param).apply();
                            toast1("Archived");
                            tab = "Project";
                            screen = "main";
                            build();
                        },
                        () -> deleteProject(param)
                }));
        addCompactFormHeader(param, "main", moreBtn);

        // Fixed horizontal sub-tabs bar matching Project detail v3
        HorizontalScrollView hsv = new HorizontalScrollView(this);
        hsv.setHorizontalScrollBarEnabled(false);
        LinearLayout tabs = row();
        tabs.setPadding(dp(18), dp(2), dp(18), dp(10));
        for (String x : new String[]{"Overview", "Tasks", "Workflow", "Files", "Git"}) {
            boolean on = x.equals(projTab);
            TextView tb = tv(x, 12f, on ? 0xFF11121A : muted(), on ? 700 : 600);
            tb.setPadding(dp(15), dp(6.5f), dp(15), dp(6.5f));
            tb.setBackground(on
                    ? shapeStroke(0xFFFFFFFF, 16, 0x18000000, 0.8f)
                    : shape(card(), 16));
            add(tabs, tb, -2, -2, 0, 0, 7, 0);
            tb.setOnClickListener(v -> { projTab = x; build(); });
        }
        hsv.addView(tabs);
        add(topBar, hsv, -1, -2, 0, 0, 0, 0);

        String[] proj = null;
        for (String[] x : projects()) if (x[0].equals(param)) proj = x;
        int prog = proj == null ? 0 : projProgress(proj);
        String status = proj == null ? "Active" : projStatus(proj);
        String due = (proj != null && proj.length > 5 && !proj[5].isEmpty()) ? proj[5] : "No due date";

        if ("Overview".equals(projTab)) {
            // Exact Project detail v3 layout: Progress card -> Tasks -> Workflow -> Git card (+ non-overlapping Agents/Spaces/Media below)
            LinearLayout c = col();
            c.setBackground(shape(card(), 16));
            c.setPadding(dp(15), dp(13), dp(15), dp(13));
            LinearLayout r = row();
            add(r, tv("Progress", 13f, muted(), 500), -2, -2, 0, 0, 0, 0);
            spacer(r);
            add(r, tv(prog + "%", 18.5f, fg(), 700), -2, -2, 0, 0, 0, 0);
            add(c, r, -1, -2, 0, 0, 0, 10);
            add(c, progressBar(prog, teal, 6f), -1, -2, 0, 0, 0, 11);
            LinearLayout meta = row();
            add(meta, tv("Status: " + status, 12f, fg(), 700), -2, -2, 0, 0, 0, 0);
            spacer(meta);
            add(meta, tv(due, 12f, muted(), 500), -2, -2, 0, 0, 0, 0);
            add(c, meta, -1, -2, 0, 0, 0, 0);
            add(content, c, -1, -2, 0, 2, 0, 16);

            renderProjectTasksSection();
            renderProjectWorkflowSection(false);
            renderProjectGitCard();

            // Clean non-overlapping Agents, Spaces, Media sections below fold so all links remain 100% functional
            add(content, tv("Agents", 14.5f, fg(), 700), -1, -2, 0, 16, 0, 6);
            List<String[]> pAgents = new ArrayList<>();
            if (proj != null && proj.length > 8 && !proj[8].isEmpty())
                for (String e : proj[8].split(";")) {
                    String[] kv = e.split(":", 2);
                    if (!kv[0].isEmpty()) pAgents.add(new String[]{kv[0], kv.length > 1 ? kv[1] : ""});
                }
            if (pAgents.isEmpty()) add(content, tv("No agents yet.", 12.5f, muted(), 400), -1, -2, 0, 0, 0, 8);
            for (String[] a : pAgents) {
                LinearLayout ar = row();
                ar.setPadding(0, dp(7.5f), 0, dp(7.5f));
                add(ar, avatar(a[0], 34, colorFor(a[0]), true), 34, 34, 0, 0, 11, 0);
                LinearLayout ac = col();
                add(ac, tv(a[0], 13.5f, fg(), 700), -1, -2, 0, 0, 0, 1);
                add(ac, tv(a[1], 11.5f, muted(), 400), -1, -2, 0, 0, 0, 0);
                weight(ar, ac);
                add(ar, iconView(Icons.glyph(this, "chevRight", muted(), 14), 14), 14, 14, 6, 0, 0, 0);
                ar.setOnClickListener(v -> openProvider(a[1]));
                add(content, ar, -1, -2, 0, 0, 0, 0);
                hairline(content, 45);
            }

            add(content, tv("Spaces", 14.5f, fg(), 700), -1, -2, 0, 16, 0, 8);
            add(content, tv("No spaces yet.", 12.5f, muted(), 400), -1, -2, 0, 0, 0, 8);

            add(content, tv("Media", 14.5f, fg(), 700), -1, -2, 0, 10, 0, 8);
            LinearLayout thumbs = row();
            List<String[]> mList = new ArrayList<>();
            for (String[] mx : mediaItems()) if (mx.length > 5 && param.equals(mx[5])) mList.add(mx);
            if (mList.isEmpty()) add(content, tv("No media yet.", 12.5f, muted(), 400), -1, -2, 0, 0, 0, 8);
            for (int i = 0; i < Math.min(3, mList.size()); i++) {
                final String[] mx = mList.get(i);
                FrameLayout th = mediaThumbView(mx, i, 12f, 22);
                LinearLayout.LayoutParams tp = new LinearLayout.LayoutParams(0, dp(76));
                tp.weight = 1;
                tp.setMargins(dp(i == 0 ? 0 : 4), 0, dp(i == 2 ? 0 : 4), 0);
                thumbs.addView(th, tp);
                th.setOnClickListener(v -> openMedia(mx));
            }
            add(content, thumbs, -1, -2, 0, 0, 0, 8);
        } else if ("Tasks".equals(projTab)) {
            renderProjectTasksSection();
        } else if ("Workflow".equals(projTab)) {
            renderProjectWorkflowSection(true);
        } else if ("Files".equals(projTab)) {
            add(content, tv("Files", 15f, fg(), 700), -1, -2, 0, 2, 0, 10);
            List<String[]> mList = new ArrayList<>();
            for (String[] mx : mediaItems()) if (mx.length > 5 && param.equals(mx[5])) mList.add(mx);
            if (mList.isEmpty()) add(content, tv("No files yet.", 12.5f, muted(), 400), -1, -2, 0, 0, 0, 8);
            for (int i = 0; i < Math.min(6, mList.size()); i++) {
                final String[] mx = mList.get(i);
                slimCardRow(mx[0], mediaType(mx[0]), mediaThumbView(mx, i, 9f, 18), 34,
                        null, 0, true, () -> openMedia(mx));
            }
        } else {
            renderProjectGitCard();
        }
    }

    void renderProjectTasksSection() {
        add(content, tv("Tasks", 15f, fg(), 700), -1, -2, 0, 0, 0, 8);
        String[][] tasks = {};
        if (tasks.length == 0) add(content, tv("No tasks yet.", 12.5f, muted(), 400), -1, -2, 0, 0, 0, 8);
        for (String[] x : tasks) {
            final String key = "proj_" + param + "_" + x[2];
            final boolean done = prefs.getBoolean(key, "1".equals(x[3]));
            LinearLayout r = row();
            r.setPadding(0, dp(8.5f), 0, dp(8.5f));
            FrameLayout chk = new FrameLayout(this);
            if (done) {
                chk.setBackground(oval(0xFF22C55E));
                chk.addView(iconView(Icons.glyph(this, "check", 0xFFFFFFFF, 13), 13),
                        new FrameLayout.LayoutParams(dp(13), dp(13), Gravity.CENTER));
            } else {
                chk.setBackground(ovalStroke(0x00000000, light ? 0xFF94A3B8 : 0xFF5A5D70, 1.3f));
            }
            add(r, chk, 23, 23, 0, 0, 12, 0);
            add(r, tv(x[0], 13.5f, fg(), 600), -2, -2, 0, 0, 0, 0);
            spacer(r);
            add(r, tv(x[1], 12f, muted(), 500), -2, -2, 0, 0, 0, 0);
            r.setOnClickListener(v -> {
                prefs.edit().putBoolean(key, !done).apply();
                build();
            });
            add(content, r, -1, -2, 0, 0, 0, 0);
        }
    }

    void renderProjectWorkflowSection(boolean showFileCard) {
        add(content, tv("Workflow", 15f, fg(), 700), -1, -2, 0, 12, 0, 10);
        LinearLayout steps = row();
        String[] names = {"Plan", "Build", "QC", "Ship"};
        for (int i = 0; i < 4; i++) {
            LinearLayout c = col();
            c.setGravity(Gravity.CENTER);
            TextView n = tv(String.valueOf(i + 1), 13f, fg(), 700);
            n.setGravity(Gravity.CENTER);
            n.setBackground(ovalStroke(light ? 0xFFE2E8F0 : 0xFF282A36, borderCol(), 1f));
            add(c, n, 32, 32, 0, 0, 0, 5);
            TextView lb = tv(names[i], 11f, muted(), 500);
            lb.setGravity(Gravity.CENTER);
            add(c, lb, -1, -2, 0, 0, 0, 0);
            LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, -2);
            p.weight = 1;
            steps.addView(c, p);
            if (i < 3) {
                View line = new View(this);
                line.setBackgroundColor(light ? 0xFFCBD5E1 : 0xFF3A3C4E);
                LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(dp(22), dp(1.5f));
                lp.gravity = Gravity.CENTER_VERTICAL;
                lp.bottomMargin = dp(8);
                steps.addView(line, lp);
            }
        }
        add(content, steps, -1, -2, 0, 0, 0, 16);
        if (showFileCard) {
            String wf = "";
            for (String[] x : projects()) if (x[0].equals(param) && x.length > 6) wf = x[6];
            if (!wf.isEmpty())
                slimCardRow(wf, "Uploaded", badgeTile("{}", 0xFF00B8A9, 34, 9f), 34,
                        null, 0, false, null);
            else
                add(content, tv("No workflow file yet.", 12.5f, muted(), 400), -1, -2, 0, 0, 0, 8);
        }
    }

    void renderProjectGitCard() {
        LinearLayout c = row();
        c.setBackground(shape(card(), 15));
        c.setPadding(dp(15), dp(13), dp(15), dp(13));
        LinearLayout cc = col();
        String repo = "";
        for (String[] x : projects()) if (x[0].equals(param) && x.length > 7) repo = x[7];
        add(cc, tv(repo.isEmpty() ? "Git · Not connected" : "Git · " + repo, 14f, fg(), 700), -1, -2, 0, 0, 0, 2);
        add(cc, tv(repo.isEmpty() ? "No repository yet" : "Repository", 11.5f, muted(), 400), -1, -2, 0, 0, 0, 0);
        weight(c, cc);
        TextView push = tv("Push", 13f, 0xFF11121A, 700);
        push.setPadding(dp(18), dp(8.5f), dp(18), dp(8.5f));
        push.setBackground(shapeStroke(0xFFFFFFFF, 11, 0x18000000, 0.8f));
        add(c, push, -2, -2, 10, 0, 0, 0);
        push.setOnClickListener(v -> openOAuth("https://agent-hub.biz.id/github.php?app=1"));
        add(content, c, -1, -2, 0, 2, 0, 6);
    }

    void createProject() {
        addCompactFormHeader("Create Project", "main", null);

        fieldLabel("Project name");
        EditText name = singleField("e.g. Agent Hub", "projName", false);

        fieldLabel("Add agents");
        List<String> agOptList = new ArrayList<>();
        for (String[] a : agents()) agOptList.add(a[1] + " · " + a[0]);
        if (agOptList.isEmpty()) agOptList.add("No agents yet");
        String[] agOpts = agOptList.toArray(new String[0]);
        String curAg = form.getOrDefault("projAgent", agOpts[0]);
        if (!agOptList.contains(curAg)) curAg = agOpts[0];
        String agFirst = curAg.split(" · ")[0];
        LinearLayout agDrop = row();
        agDrop.setBackground(shape(fieldBg(), 12));
        agDrop.setPadding(dp(11), dp(8.5f), dp(12), dp(8.5f));
        add(agDrop, avatar(agFirst, 24, colorFor(agFirst), false), 24, 24, 0, 0, 10, 0);
        weight(agDrop, tv(curAg, 13.5f, fg(), 600));
        add(agDrop, iconView(Icons.glyph(this, "chevDown", muted(), 14), 14), 14, 14, 8, 0, 0, 0);
        add(content, agDrop, -1, -2, 0, 0, 0, 8);
        agDrop.setOnClickListener(v -> {
            harvest(root);
            Runnable[] acts = new Runnable[agOpts.length];
            for (int i = 0; i < agOpts.length; i++) {
                final String o = agOpts[i];
                acts[i] = () -> { form.put("projAgent", o); build(); };
            }
            menuDialog("Choose agent", agOpts, acts);
        });

        fieldLabel("Agent role");
        LinearLayout roleRow = row();
        EditText role = new EditText(this);
        role.setHint("e.g. Coordinator");
        role.setHintTextColor(muted());
        role.setTextColor(fg());
        role.setTag("projRole");
        role.setSingleLine(true);
        role.setTextSize(TypedValue.COMPLEX_UNIT_DIP, 13.5f);
        role.setTypeface(tf(500));
        if (form.containsKey("projRole")) role.setText(form.get("projRole"));
        role.setPadding(dp(14), dp(9.5f), dp(14), dp(9.5f));
        role.setBackground(shape(fieldBg(), 12));
        LinearLayout.LayoutParams rp = new LinearLayout.LayoutParams(0, -2);
        rp.weight = 1;
        rp.setMargins(0, 0, dp(8), 0);
        roleRow.addView(role, rp);

        TextView saveRole = tv("Save", 13.5f, 0xFF11121A, 700);
        saveRole.setGravity(Gravity.CENTER);
        saveRole.setPadding(dp(20), dp(10), dp(20), dp(10));
        saveRole.setBackground(shapeStroke(0xFFFFFFFF, 12, 0x18000000, 0.8f));
        add(roleRow, saveRole, -2, -2, 0, 0, 0, 0);
        add(content, roleRow, -1, -2, 0, 0, 0, 8);
        saveRole.setOnClickListener(v -> {
            harvest(root);
            String agSel = form.getOrDefault("projAgent", agOpts[0]);
            if (!agOptList.contains(agSel) || "No agents yet".equals(agSel)) {
                toastNow("Add an agent in Hub first", Toast.LENGTH_SHORT);
                return;
            }
            String ag = agSel.split(" · ")[0];
            String rl = clean(role.getText().toString());
            if (rl.isEmpty()) {
                toastNow("Agent role is required", Toast.LENGTH_SHORT);
                return;
            }
            String cur = prefs.getString("projSavedAgents", "");
            List<String> lines = new ArrayList<>();
            boolean updated = false;
            for (String ln : cur.split("\n")) {
                if (ln.trim().isEmpty()) continue;
                if (ln.startsWith(ag + "|")) { lines.add(ag + "|" + rl); updated = true; }
                else lines.add(ln);
            }
            if (!updated) lines.add(ag + "|" + rl);
            prefs.edit().putString("projSavedAgents", String.join("\n", lines)).apply();
            form.put("projRole", "");
            build();
        });

        fieldLabel("Saved agents");
        String saved = prefs.getString("projSavedAgents", "");
        String[] savedLines = saved.split("\n");
        LinearLayout savedCard = col();
        savedCard.setBackground(shape(card(), 14));
        savedCard.setPadding(dp(12), dp(3), dp(12), dp(3));
        List<String> validSaved = new ArrayList<>();
        for (String ln : savedLines) if (ln.contains("|")) validSaved.add(ln);
        for (int i = 0; i < validSaved.size(); i++) {
            final String line = validSaved.get(i);
            String[] a = line.split("\\|", 2);
            LinearLayout r = row();
            r.setPadding(0, dp(7.5f), 0, dp(7.5f));
            add(r, avatar(a[0], 30, colorFor(a[0]), false), 30, 30, 0, 0, 10, 0);
            LinearLayout c = col();
            add(c, tv(a[0], 13f, fg(), 700), -1, -2, 0, 0, 0, 1);
            add(c, tv(a[1], 11f, muted(), 400), -1, -2, 0, 0, 0, 0);
            weight(r, c);

            FrameLayout edit = new FrameLayout(this);
            edit.addView(iconView(Icons.glyph(this, "pencil", fg(), 14), 14),
                    new FrameLayout.LayoutParams(dp(14), dp(14), Gravity.CENTER));
            add(r, edit, 28, 28, 2, 0, 2, 0);
            edit.setOnClickListener(v -> {
                harvest(root);
                form.put("projRole", a[1]);
                String full = a[0];
                for (String o : agOpts) if (o.startsWith(a[0] + " · ")) full = o;
                form.put("projAgent", full);
                build();
            });

            FrameLayout del = new FrameLayout(this);
            del.addView(iconView(Icons.glyph(this, "close", muted(), 13), 13),
                    new FrameLayout.LayoutParams(dp(13), dp(13), Gravity.CENTER));
            add(r, del, 26, 28, 0, 0, 0, 0);
            del.setOnClickListener(v -> {
                harvest(root);
                List<String> ls = new ArrayList<>(validSaved);
                ls.remove(line);
                prefs.edit().putString("projSavedAgents", String.join("\n", ls)).apply();
                build();
            });
            add(savedCard, r, -1, -2, 0, 0, 0, 0);
            if (i < validSaved.size() - 1) hairline(savedCard, 40);
        }
        if (validSaved.isEmpty())
            add(content, tv("No saved agents yet.", 12.5f, muted(), 400), -1, -2, 2, 2, 2, 8);
        else
            add(content, savedCard, -1, -2, 0, 0, 0, 8);

        fieldLabel("Script / workflow");
        LinearLayout upRow = row();
        upRow.setBackground(shape(fieldBg(), 12));
        upRow.setPadding(dp(12), dp(10.5f), dp(12), dp(10.5f));
        add(upRow, iconView(Icons.glyph(this, "uploadArrow", fg(), 15), 15), 15, 15, 0, 0, 9, 0);
        add(upRow, tv("Upload script/workflow file", 13f, fg(), 600), -2, -2, 0, 0, 0, 0);
        add(content, upRow, -1, -2, 0, 0, 0, 7);
        upRow.setOnClickListener(v -> { harvest(root); pickFile(45, "*/*"); });

        if (!workflowName.isEmpty()) {
            LinearLayout wfRow = row();
            wfRow.setBackground(shape(card(), 12));
            wfRow.setPadding(dp(11), dp(8.5f), dp(11), dp(8.5f));
            add(wfRow, badgeTile("{}", 0xFF00C4B4, 30, 8f), 30, 30, 0, 0, 10, 0);
            LinearLayout wc = col();
            TextView wfn = tv(workflowName, 13f, fg(), 700);
            wfn.setSingleLine(true);
            wfn.setEllipsize(TextUtils.TruncateAt.MIDDLE);
            add(wc, wfn, -1, -2, 0, 0, 0, 1);
            add(wc, tv("Uploaded", 11f, muted(), 400), -1, -2, 0, 0, 0, 0);
            weight(wfRow, wc);
            FrameLayout del = new FrameLayout(this);
            del.addView(iconView(Icons.glyph(this, "close", muted(), 13), 13),
                    new FrameLayout.LayoutParams(dp(13), dp(13), Gravity.CENTER));
            add(wfRow, del, 26, 26, 4, 0, 0, 0);
            del.setOnClickListener(v -> { harvest(root); workflowName = ""; build(); });
            add(content, wfRow, -1, -2, 0, 0, 0, 8);
        }

        fieldLabel("Push repo to Git");
        LinearLayout repoRow = row();
        EditText repo = new EditText(this);
        repo.setHint("Repository name");
        repo.setHintTextColor(muted());
        repo.setTextColor(fg());
        repo.setTag("projRepo");
        repo.setSingleLine(true);
        repo.setTextSize(TypedValue.COMPLEX_UNIT_DIP, 13.5f);
        repo.setTypeface(tf(400));
        if (form.containsKey("projRepo")) repo.setText(form.get("projRepo"));
        repo.setPadding(dp(14), dp(9.5f), dp(14), dp(9.5f));
        repo.setBackground(shape(fieldBg(), 12));
        LinearLayout.LayoutParams rep = new LinearLayout.LayoutParams(0, -2);
        rep.weight = 1;
        rep.setMargins(0, 0, dp(8), 0);
        repoRow.addView(repo, rep);

        TextView push = tv("Push", 13.5f, 0xFF11121A, 700);
        push.setGravity(Gravity.CENTER);
        push.setPadding(dp(20), dp(10), dp(20), dp(10));
        push.setBackground(shapeStroke(0xFFFFFFFF, 12, 0x18000000, 0.8f));
        add(repoRow, push, -2, -2, 0, 0, 0, 0);
        add(content, repoRow, -1, -2, 0, 0, 0, 8);
        push.setOnClickListener(v -> { harvest(root); openOAuth("https://agent-hub.biz.id/github.php?app=1"); });

        LinearLayout dv = row();
        LinearLayout dc = col();
        add(dc, tv("Due date", 11.5f, muted(), 500), -1, -2, 2, 0, 0, 4);
        LinearLayout dateBox = row();
        dateBox.setPadding(dp(11), dp(9.5f), dp(11), dp(9.5f));
        dateBox.setBackground(shape(fieldBg(), 12));
        add(dateBox, iconView(Icons.glyph(this, "calendar", muted(), 15), 15), 15, 15, 0, 0, 8, 0);
        String dStr = form.getOrDefault("projDate", "Select date");
        TextView dateTv = tv(dStr, 12.5f, "Select date".equals(dStr) ? muted() : fg(), 500);
        dateTv.setSingleLine(true);
        add(dateBox, dateTv, -2, -2, 0, 0, 0, 0);
        add(dc, dateBox, -1, -2, 0, 0, 0, 0);
        LinearLayout.LayoutParams dp1 = new LinearLayout.LayoutParams(0, -2);
        dp1.weight = 1;
        dp1.setMargins(0, 0, dp(8), 0);
        dv.addView(dc, dp1);
        dateBox.setOnClickListener(v -> {
            harvest(root);
            Calendar cal = Calendar.getInstance();
            new DatePickerDialog(this, (view, y, m, d) -> {
                form.put("projDate", d + "/" + (m + 1) + "/" + y);
                build();
            }, cal.get(Calendar.YEAR), cal.get(Calendar.MONTH), cal.get(Calendar.DAY_OF_MONTH)).show();
        });

        LinearLayout vc = col();
        add(vc, tv("Visibility", 11.5f, muted(), 500), -1, -2, 2, 0, 0, 4);
        LinearLayout seg = row();
        seg.setBackground(shape(fieldBg(), 12));
        seg.setPadding(dp(3), dp(3), dp(3), dp(3));
        for (String o : new String[]{"Private", "Public"}) {
            boolean on = o.equals(projVis);
            TextView t = tv(o, 12f, on ? 0xFF11121A : muted(), on ? 700 : 500);
            t.setGravity(Gravity.CENTER);
            t.setPadding(0, dp(7), 0, dp(7));
            if (on) t.setBackground(shapeStroke(0xFFFFFFFF, 9f, 0x18000000, 0.8f));
            LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, -2);
            p.weight = 1;
            seg.addView(t, p);
            t.setOnClickListener(v -> { harvest(root); projVis = o; build(); });
        }
        add(vc, seg, -1, -2, 0, 0, 0, 0);
        LinearLayout.LayoutParams vp = new LinearLayout.LayoutParams(0, -2);
        vp.weight = 1;
        dv.addView(vc, vp);
        add(content, dv, -1, -2, 0, 0, 0, 12);

        TextView btn = whiteBtn("Create");
        btn.setOnClickListener(v -> {
            harvest(root);
            String nm = clean(name.getText().toString());
            if (nm.isEmpty()) {
                toastNow("Project name is required", Toast.LENGTH_SHORT);
                return;
            }
            String dueStr = form.getOrDefault("projDate", "");
            String meta = ("Select date".equals(dueStr) || dueStr.isEmpty()) ? "No due date" : "Due " + dueStr;
            List<String> snap = new ArrayList<>();
            for (String ln : prefs.getString("projSavedAgents", "").split("\n"))
                if (ln.contains("|")) snap.add(ln.replace("|", ":"));
            appendItem("projects", nm + "|Draft|" + projVis + "|Draft|0|" + meta + "|"
                    + clean(workflowName) + "|" + clean(repo.getText().toString()) + "|"
                    + String.join(";", snap));
            form.clear();
            workflowName = "";
            prefs.edit().remove("projSavedAgents").apply();
            tab = "Project";
            screen = "main";
            toast1(nm + " created");
            build();
        });
    }

    // ================= 5. DISCOVER (Discover v8, projects v3, media list v6 — Bug #7) =================

    void discoverScreen() {
        addMainHeader("Discover", "Public spaces, projects & media from other clients");
        LinearLayout holder = col();

        // Full-width un-truncated search box matching Discover v8
        EditText s = addFixedSearchBox("Search public spaces, projects & media", discQuery, false, true, q -> {
            discQuery = q;
            handler.removeCallbacksAndMessages("disc");
            handler.postDelayed(() -> fetchDiscover(holder, q), "disc", 400);
        });

        // Filter pills matching Discover v8 / Projects v3 / Media List v6
        LinearLayout f = row();
        f.setPadding(dp(18), 0, dp(18), dp(10));
        for (String x : new String[]{"All", "Spaces", "Projects", "Media"}) {
            boolean on = x.equals(discoverFilter);
            TextView t = tv(x, 12.5f, on ? 0xFF041C1A : (light ? 0xFF334155 : 0xFFC8CAD8), on ? 700 : 500);
            t.setSingleLine(true);
            t.setPadding(dp(13), dp(7), dp(13), dp(7));
            t.setBackground(on
                    ? shapeFlat(0xFF00D8C4, 18)
                    : shapeStroke(light ? 0xFFFFFFFF : 0xFF191A28, 18, light ? 0xFFCBD5E1 : 0xFF3A3C54, 1f));
            add(f, t, -2, -2, 0, 0, 6, 0);
            t.setOnClickListener(v -> {
                if (x.equals(discoverFilter) && !viewPopupOpen) return;
                discoverFilter = x;
                viewPopupOpen = false;
                build();
            });
        }
        add(topBar, f, -1, -2, 0, 0, 0, 0);

        add(content, holder, -1, -2, 0, 0, 0, 0);
        fetchDiscover(holder, s.getText().toString());

        if ("Media".equals(discoverFilter)) {
            addBottomLeftViewDropdown(discoverView, v -> {
                discoverView = v;
                prefs.edit().putString("discoverView", v).apply();
                viewPopupOpen = false;
                build();
            });
        }
    }

    void discoverSectionTitle(LinearLayout holder, String text, float topMarginDp) {
        LinearLayout h = row();
        add(h, iconView(Icons.glyph(this, "bars", fg(), 14), 14), 14, 14, 0, 0, 7, 0);
        add(h, tv(text, 14.5f, fg(), 700), -2, -2, 0, 0, 0, 0);
        add(holder, h, -1, -2, 0, topMarginDp, 0, 9);
    }

    void discoverProjectCard(LinearLayout holder, String name, String meta, int id, String detail) {
        LinearLayout c = row();
        int tint = colorFor(name);
        int leftTint = light ? ((tint & 0x00FFFFFF) | 0x26000000) : ((tint & 0x00FFFFFF) | 0x45000000);
        int rightTint = light ? 0xFFFFFFFF : 0xFF191D29;
        int strokeTint = light ? ((tint & 0x00FFFFFF) | 0x55000000) : ((tint & 0x00FFFFFF) | 0x66000000);
        GradientDrawable bgd = new GradientDrawable(GradientDrawable.Orientation.LEFT_RIGHT, new int[]{leftTint, rightTint});
        bgd.setCornerRadius(dp(14));
        bgd.setStroke(Math.max(1, dp(1f)), strokeTint);
        c.setBackground(bgd);
        c.setPadding(dp(12), dp(11), dp(12), dp(11));

        View badge;
        if ("Projects".equals(discoverFilter)) {
            FrameLayout fb = new FrameLayout(this);
            fb.setBackground(shapeFlat(tint, 10f));
            fb.addView(iconView(Icons.glyph(this, "folder", 0xFFFFFFFF, 22), 22),
                    new FrameLayout.LayoutParams(dp(22), dp(22), Gravity.CENTER));
            badge = fb;
        } else {
            badge = badgeTile(name.isEmpty() ? "P" : name.substring(0, 1).toUpperCase(), tint, 38, 10f);
        }
        add(c, badge, 38, 38, 0, 0, 11, 0);

        LinearLayout cc = col();
        TextView nm = tv(name, 14f, fg(), 700);
        nm.setSingleLine(true);
        nm.setEllipsize(TextUtils.TruncateAt.END);
        add(cc, nm, -1, -2, 0, 0, 0, 2);
        TextView mt = tv(meta, 11.5f, light ? 0xFF475569 : 0xFFC0C4D4, 400);
        mt.setSingleLine(true);
        mt.setEllipsize(TextUtils.TruncateAt.END);
        add(cc, mt, -1, -2, 0, 0, 0, 0);
        weight(c, cc);

        TextView use = tv("Use", 12.5f, 0xFF11121A, 700);
        use.setPadding(dp(15), dp(7.5f), dp(15), dp(7.5f));
        use.setBackground(shapeStroke(0xFFFFFFFF, 10.5f, 0x18000000, 0.8f));
        add(c, use, -2, -2, 8, 0, 0, 0);

        use.setOnClickListener(v -> useDiscoverProject(name, id));
        c.setOnClickListener(v -> {
            discoverSelId = id;
            discoverSelDetail = detail == null ? "" : detail;
            param = name;
            param2 = meta;
            param3 = "Discover Project";
            go("discoverDetail", "main");
        });
        add(holder, c, -1, -2, 0, 0, 0, 9);
    }

    void discoverSpaceCard(LinearLayout holder, String[] x) {
        // Same card language as Discover projects; action is Join/Open
        // (shared chat), never a copy.
        String name = x[0], meta = x[1];
        int id = x.length > 2 ? Integer.parseInt(x[2]) : 0;
        boolean joined = x.length > 3 && "1".equals(x[3]);
        boolean mine = x.length > 4 && "1".equals(x[4]);
        LinearLayout c = row();
        int tint = colorFor(name);
        int leftTint = light ? ((tint & 0x00FFFFFF) | 0x26000000) : ((tint & 0x00FFFFFF) | 0x45000000);
        int rightTint = light ? 0xFFFFFFFF : 0xFF191D29;
        int strokeTint = light ? ((tint & 0x00FFFFFF) | 0x55000000) : ((tint & 0x00FFFFFF) | 0x66000000);
        GradientDrawable bgd = new GradientDrawable(GradientDrawable.Orientation.LEFT_RIGHT, new int[]{leftTint, rightTint});
        bgd.setCornerRadius(dp(14));
        bgd.setStroke(Math.max(1, dp(1f)), strokeTint);
        c.setBackground(bgd);
        c.setPadding(dp(12), dp(11), dp(12), dp(11));
        add(c, spaceAvatar(name, "", 38), 38, 38, 0, 0, 11, 0);
        LinearLayout cc = col();
        TextView nm = tv(name, 14f, fg(), 700);
        nm.setSingleLine(true);
        nm.setEllipsize(TextUtils.TruncateAt.END);
        add(cc, nm, -1, -2, 0, 0, 0, 2);
        TextView mt = tv(meta, 11.5f, light ? 0xFF475569 : 0xFFC0C4D4, 400);
        mt.setSingleLine(true);
        mt.setEllipsize(TextUtils.TruncateAt.END);
        add(cc, mt, -1, -2, 0, 0, 0, 0);
        weight(c, cc);
        TextView act = tv(mine || joined ? "Open" : "Join", 12.5f, 0xFF11121A, 700);
        act.setPadding(dp(15), dp(7.5f), dp(15), dp(7.5f));
        act.setBackground(shapeStroke(0xFFFFFFFF, 10.5f, 0x18000000, 0.8f));
        add(c, act, -2, -2, 8, 0, 0, 0);
        Runnable open = () -> {
            rememberSpaceId(name, id);
            if (mine || joined) {
                paramSid = id;
                param = name;
                String[] rec = findSpaceBySid(id);
                param2 = rec != null ? rec[1] : findSpace(name)[1];
                selectedMsg = -1; replyTo = ""; replySender = "";
                form.remove("chatInput");
                go("spaceChat", "main");
            } else joinDiscoverSpace(name, id);
        };
        act.setOnClickListener(v -> open.run());
        c.setOnClickListener(v -> open.run());
        add(holder, c, -1, -2, 0, 0, 0, 9);
    }

    void discoverMediaGrid(LinearLayout holder, List<String[]> items) {
        if ("List".equals(discoverView) && "Media".equals(discoverFilter)) {
            // Exact Discover Media List v6 layout
            for (int i = 0; i < items.size(); i++) {
                final String[] x = items.get(i);
                LinearLayout r = row();
                r.setPadding(0, dp(8), 0, dp(8));
                FrameLayout th = new FrameLayout(this);
                th.setBackground(shapeFlat(mediaPaletteColor(i, x[0]), 10f));
                clipRound(th, 10f);
                ImageView thIv = new ImageView(this);
                thIv.setScaleType(ImageView.ScaleType.CENTER_CROP);
                th.addView(thIv, new FrameLayout.LayoutParams(-1, -1));
                ImageView thIc = iconView(Icons.mediaTypeIcon(this, mediaType(x[0]), 0xFFFFFFFF, 20), 20);
                th.addView(thIc, new FrameLayout.LayoutParams(dp(20), dp(20), Gravity.CENTER));
                if ("image".equals(mediaType(x[0])))
                    loadRemoteThumb(thIv, thIc, discoverMediaUrl(x.length > 3 ? x[3] : ""));
                add(r, th, 38, 38, 0, 0, 12, 0);

                LinearLayout c = col();
                TextView nm = tv(x[0], 13.5f, fg(), 700);
                nm.setSingleLine(true);
                nm.setEllipsize(TextUtils.TruncateAt.END);
                add(c, nm, -1, -2, 0, 0, 0, 1.5f);
                add(c, tv(x[1], 11.5f, muted(), 400), -1, -2, 0, 0, 0, 0);
                weight(r, c);

                FrameLayout dl = new FrameLayout(this);
                dl.setBackground(ovalStroke(0xFFFFFFFF, 0x22000000, 0.8f));
                dl.addView(iconView(Icons.glyph(this, "downloadArrow", 0xFF11121A, 14), 14),
                        new FrameLayout.LayoutParams(dp(14), dp(14), Gravity.CENTER));
                add(r, dl, 27, 27, 8, 0, 0, 0);
                dl.setOnClickListener(v -> downloadDiscoverMedia(x[0], x.length > 2 ? Integer.parseInt(x[2]) : 0));
                r.setOnClickListener(v -> {
                    discoverSelId = x.length > 2 ? Integer.parseInt(x[2]) : 0;
                    discoverSelDetail = x.length > 3 ? x[3] : "";
                    param = x[0];
                    param2 = x[1];
                    param3 = "Discover Media";
                    go("discoverDetail", "main");
                });
                add(holder, r, -1, -2, 0, 0, 0, 0);
                hairline(holder, 0);
            }
            return;
        }

        int cols = ("Tiles".equals(discoverView) && "Media".equals(discoverFilter)) ? 2 : 3;
        int topH = cols == 2 ? 96 : 60;
        for (int r = 0; r * cols < items.size(); r++) {
            LinearLayout row = row();
            for (int c = 0; c < cols; c++) {
                int idx = r * cols + c;
                if (idx < items.size()) {
                    final String[] x = items.get(idx);
                    // Split card matching Discover v8: colored top + dark bottom filename bar!
                    LinearLayout cardWrap = col();
                    cardWrap.setBackground(shapeStroke(light ? 0xFFFFFFFF : 0xFF131420, 12, borderCol(), 0.9f));
                    clipRound(cardWrap, 12f);

                    FrameLayout topArea = new FrameLayout(this);
                    topArea.setBackgroundColor(mediaPaletteColor(idx, x[0]));
                    ImageView topIv = new ImageView(this);
                    topIv.setScaleType(ImageView.ScaleType.CENTER_CROP);
                    topArea.addView(topIv, new FrameLayout.LayoutParams(-1, -1));
                    ImageView topIc = iconView(Icons.mediaTypeIcon(this, mediaType(x[0]), 0xF2FFFFFF, 26), 26);
                    topIc.setAlpha(0.92f);
                    topArea.addView(topIc, new FrameLayout.LayoutParams(dp(26), dp(26), Gravity.CENTER));
                    if ("image".equals(mediaType(x[0])))
                        loadRemoteThumb(topIv, topIc, discoverMediaUrl(x.length > 3 ? x[3] : ""));
                    FrameLayout dl = new FrameLayout(this);
                    dl.setBackground(oval(0xFFFFFFFF));
                    dl.addView(iconView(Icons.glyph(this, "downloadArrow", 0xFF11121A, 12), 12),
                            new FrameLayout.LayoutParams(dp(12), dp(12), Gravity.CENTER));
                    FrameLayout.LayoutParams dlp = new FrameLayout.LayoutParams(dp(22), dp(22));
                    dlp.gravity = Gravity.TOP | Gravity.END;
                    dlp.setMargins(0, dp(6), dp(6), 0);
                    topArea.addView(dl, dlp);
                    dl.setOnClickListener(v -> downloadDiscoverMedia(x[0], x.length > 2 ? Integer.parseInt(x[2]) : 0));
                    add(cardWrap, topArea, -1, topH, 0, 0, 0, 0);

                    TextView nm = tv(x[0], 11f, fg(), 600);
                    nm.setSingleLine(true);
                    nm.setEllipsize(TextUtils.TruncateAt.END);
                    nm.setPadding(dp(8), dp(6), dp(8), dp(7));
                    add(cardWrap, nm, -1, -2, 0, 0, 0, 0);

                    cardWrap.setOnClickListener(v -> {
                        discoverSelId = x.length > 2 ? Integer.parseInt(x[2]) : 0;
                        discoverSelDetail = x.length > 3 ? x[3] : "";
                        param = x[0];
                        param2 = x[1];
                        param3 = "Discover Media";
                        go("discoverDetail", "main");
                    });
                    LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, -2);
                    p.weight = 1;
                    p.setMargins(dp(c == 0 ? 0 : 4), dp(4), dp(c == cols - 1 ? 0 : 4), dp(4));
                    row.addView(cardWrap, p);
                } else {
                    View empty = new View(this);
                    LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(0, dp(topH + 28));
                    p.weight = 1;
                    p.setMargins(dp(c == 0 ? 0 : 4), dp(4), dp(c == cols - 1 ? 0 : 4), dp(4));
                    row.addView(empty, p);
                }
            }
            add(holder, row, -1, -2, 0, 0, 0, 0);
        }
    }

    int discoverSelId = 0;
    String discoverSelDetail = "";
    void downloadDiscoverMedia(String name) { downloadDiscoverMedia(name, discoverSelId); }
    void downloadDiscoverMedia(String name, int id) {
        if (sessionToken().isEmpty() || id <= 0) {
            toastNow("Sign in first to download", Toast.LENGTH_LONG);
            return;
        }
        try {
            JSONObject b = new JSONObject(); b.put("id", id);
            api("POST", "download_media", b, r -> {
                String detail = r == null ? "" : r.optString("detail");
                if (r == null || !r.optBoolean("ok") || !detail.startsWith("storage/")) {
                    toastNow("Download failed, file not available", Toast.LENGTH_LONG);
                    return;
                }
                appendItem("media_items", clean(name) + "|https://agent-hub.biz.id/" + detail
                        + "|Private|From Discover|||");
                toast1("Saved to your Media");
                tab = "Media"; screen = "main"; build();
            });
        } catch (Exception ignored) {}
    }
    void useDiscoverProject(String name, int id) {
        if (sessionToken().isEmpty() || id <= 0) {
            toastNow("Sign in first to use this project", Toast.LENGTH_LONG);
            return;
        }
        try {
            JSONObject b = new JSONObject(); b.put("id", id);
            api("POST", "use_project", b, r -> {
                if (r == null || !r.optBoolean("ok")) {
                    toastNow("Could not save project", Toast.LENGTH_LONG);
                    return;
                }
                String d = r.optString("detail");
                String[] dp = pad(d.split("\\|", -1), 8);
                // detail: status|vis|status|count|meta|workflow|repo|agents[|From Discover]
                String wf = dp[5], repo = dp[6], ags = dp[7];
                if (ags.contains("From Discover")) ags = "";
                appendItem("projects", clean(name) + "|Active|Private|Active|0|From Discover|"
                        + clean(wf) + "|" + clean(repo) + "|" + ags.replace("|", " "));
                toast1("Saved to your Projects");
                tab = "Project"; screen = "main"; build();
            });
        } catch (Exception ignored) {}
    }

    void discoverDetail() {
        boolean isMedia = "Discover Media".equals(param3);
        addCompactFormHeader(isMedia ? "Media" : "Project", "main", null);

        LinearLayout hero = row();
        int tint = colorFor(param);
        GradientDrawable gd = new GradientDrawable(GradientDrawable.Orientation.TL_BR,
                new int[]{(tint & 0x00FFFFFF) | 0x66000000, light ? 0xFFE2E8F0 : 0xFF171A26});
        gd.setCornerRadius(dp(16));
        gd.setStroke(Math.max(1, dp(1f)), borderCol());
        hero.setBackground(gd);
        hero.setPadding(dp(16), dp(18), dp(16), dp(18));

        if (isMedia) {
            FrameLayout th = new FrameLayout(this);
            th.setBackground(shapeFlat(tint, 13f));
            clipRound(th, 13f);
            ImageView thIv = new ImageView(this);
            thIv.setScaleType(ImageView.ScaleType.CENTER_CROP);
            th.addView(thIv, new FrameLayout.LayoutParams(-1, -1));
            ImageView thIc = iconView(Icons.mediaTypeIcon(this, mediaType(param), 0xFFFFFFFF, 26), 26);
            th.addView(thIc, new FrameLayout.LayoutParams(dp(26), dp(26), Gravity.CENTER));
            if ("image".equals(mediaType(param)))
                loadRemoteThumb(thIv, thIc, discoverMediaUrl(discoverSelDetail));
            add(hero, th, 52, 52, 0, 0, 14, 0);
        } else {
            add(hero, badgeTile(param.isEmpty() ? "P" : param.substring(0, 1).toUpperCase(), tint, 52, 13f), 52, 52, 0, 0, 14, 0);
        }
        LinearLayout hc = col();
        add(hc, tv(param, 18f, fg(), 700), -1, -2, 0, 0, 0, 3);
        add(hc, tv(param2.contains("Public") ? param2 : param2 + " · Public", 12f, muted(), 500), -1, -2, 0, 0, 0, 0);
        weight(hero, hc);
        add(content, hero, -1, -2, 0, 4, 0, 16);

        add(content, tv("About", 14.5f, fg(), 700), -1, -2, 0, 0, 0, 4);
        add(content, tv(isMedia
                ? "Public media shared by another client. Download saves a copy directly to your Media."
                : "Public project shared by another client. Use saves a copy to your Projects.", 13f, muted(), 400), -1, -2, 0, 0, 0, 14);

        if (!isMedia) {
            add(content, tv("Agents & roles", 14.5f, fg(), 700), -1, -2, 0, 0, 0, 6);
            // v1.6.1: agents/workflow saved at Create Project ride in
            // the server detail (status|vis|status|count|meta|workflow|
            // repo|name:role;name:role) — show them, never hardcode empty.
            String[] dparts = pad(discoverSelDetail.split("\\|", -1), 8);
            List<String[]> agList = new ArrayList<>();
            for (String e : dparts[7].split(";")) {
                String t = e.trim();
                if (t.isEmpty() || t.contains("From Discover")) continue;
                int ci = t.indexOf(':');
                if (ci > 0) agList.add(new String[]{t.substring(0, ci).trim(), t.substring(ci + 1).trim()});
                else agList.add(new String[]{t, ""});
            }
            if (agList.isEmpty())
                add(content, tv("No agents listed.", 12.5f, muted(), 400), -1, -2, 0, 0, 0, 4);
            String[][] ags = agList.toArray(new String[0][]);
            for (String[] a : ags) {
                LinearLayout r = row();
                r.setPadding(0, dp(7.5f), 0, dp(7.5f));
                add(r, avatar(a[0], 30, colorFor(a[0]), false), 30, 30, 0, 0, 10, 0);
                add(r, tv(a[0], 13.5f, fg(), 600), -2, -2, 0, 0, 0, 0);
                spacer(r);
                add(r, tv(a[1], 12f, muted(), 500), -2, -2, 0, 0, 0, 0);
                add(content, r, -1, -2, 0, 0, 0, 0);
                hairline(content, 0);
            }
            add(content, tv("Included", 14.5f, fg(), 700), -1, -2, 0, 14, 0, 6);
            String wfName = dparts[5].trim();
            if (wfName.isEmpty())
                add(content, tv("No included files listed.", 12.5f, muted(), 400), -1, -2, 0, 0, 0, 4);
            // Workflow binary is not uploaded to the server yet: name
            // only, honestly labelled, no fake download claim.
            for (String inc : wfName.isEmpty() ? new String[]{} : new String[]{wfName + "  ·  name only"}) {
                LinearLayout ir = row();
                ir.setPadding(0, dp(5), 0, dp(5));
                add(ir, iconView(Icons.glyph(this, "bars", tealText(), 13), 13), 13, 13, 0, 0, 10, 0);
                add(ir, tv(inc, 13f, fg(), 500), -2, -2, 0, 0, 0, 0);
                add(content, ir, -1, -2, 0, 0, 0, 0);
            }
        }

        TextView btn = primaryBtn(isMedia ? "Download to Media" : "Use this project", true);
        btn.setOnClickListener(v -> {
            if (isMedia) downloadDiscoverMedia(param);
            else useDiscoverProject(param, discoverSelId);
        });
    }

    int discoverFetchSeq = 0;
    volatile HttpsURLConnection discoverConn = null;
    void fetchDiscover(final LinearLayout holder, final String queryStr) {
        final int seq = ++discoverFetchSeq;
        final int gen = buildGen;
        final int ep = sessionEpoch;
        final String acct = activeAccount();
        if (discoverConn != null) { try { discoverConn.disconnect(); } catch (Exception ignored) {} }
        // v1.6.1: clear old results first — Loading never overlaps
        // headings/cards and stale results never mix into a new filter.
        holder.removeAllViews();
        add(holder, tv("Loading...", 13f, muted(), 400), -1, -2, 0, 4, 0, 10);
        new Thread(() -> {
            List<String[]> proj = new ArrayList<>(), med = new ArrayList<>(), spc = new ArrayList<>();
            int[] hiddenLegacy = {0};
            boolean[] loadFailed = {false};
            try {
                // v1.7.3: error JSON / non-200 used to parse as empty
                // sections (Discover kosong padahal Public ada).
                // Validate shape; retry once without Bearer (public).
                JSONObject root = null;
                for (int attempt = 0; attempt < 2 && root == null; attempt++) {
                    HttpsURLConnection c = (HttpsURLConnection) new URL(
                            "https://agent-hub.biz.id/api.php?action=discover&_=" + System.currentTimeMillis()).openConnection();
                    discoverConn = c;
                    c.setUseCaches(false);
                    c.setRequestProperty("Cache-Control", "no-cache");
                    String tok = sessionToken();
                    if (attempt == 0 && !tok.isEmpty()) c.setRequestProperty("Authorization", "Bearer " + tok);
                    c.setConnectTimeout(15000);
                    c.setReadTimeout(15000);
                    int code = c.getResponseCode();
                    InputStream is = code < 400 ? c.getInputStream() : c.getErrorStream();
                    StringBuilder sb = new StringBuilder();
                    if (is != null) {
                        BufferedReader r = new BufferedReader(new InputStreamReader(is, "UTF-8"));
                        String line;
                        while ((line = r.readLine()) != null) sb.append(line);
                    }
                    if (code != 200 || sb.length() == 0) continue;
                    JSONObject cand = new JSONObject(sb.toString());
                    if (cand.has("error") || !cand.has("projects")
                            || !cand.has("media") || !cand.has("spaces")) continue;
                    root = cand;
                }
                if (root == null) {
                    String cached = prefs.getString("discoverCache_" + acctStoreKey(acct), "");
                    if (cached.isEmpty()) throw new Exception("discover");
                    root = new JSONObject(cached);
                    loadFailed[0] = true; // show cache + retry banner
                } else {
                    if (acct.equals(activeAccount())) prefs.edit().putString("discoverCache_" + acctStoreKey(acct), root.toString()).apply();
                }
                if (ep != sessionEpoch || !acct.equals(activeAccount())) return;
                String myEmail = prefs.getString("clientEmail", "");
                for (String table : new String[]{"projects", "media", "spaces"}) {
                    JSONArray arr = root.optJSONArray(table);
                    if (arr == null) continue;
                    boolean isMed = "media".equals(table);
                    for (int i = 0; i < arr.length(); i++) {
                        JSONObject x = arr.optJSONObject(i); if (x == null) continue;
                        String nm = x.optString("name");
                        String ow = x.optString("owner");
                        boolean mine = x.optInt("mine") == 1;
                        // Own record deleted on this device never reappears,
                        // incl. legacy unlinked owner rows (*.local) whose
                        // Public original is still awaiting identity link.
                        if (isTombstonedId(table, nm, x.optInt("id")) && (mine || x.optInt("legacy") == 1)) {
                            if (!mine) hiddenLegacy[0]++;
                            continue;
                        }
                        if (isMed) {
                            // v1.5.6: media deleted here stays hidden in
                            // Discover whatever owner the legacy record
                            // carries, and media with no file on the
                            // server (local content:// uri pushed as a
                            // record, empty detail, file_ok=0) never
                            // renders as an empty card. Other clients'
                            // Public media with a real server file is
                            // untouched.
                            // Tombstone hides only own/legacy media,
                            // never another client's same-name Public.
                            if ((mine || x.optInt("legacy") == 1)
                                    && (isTombstonedId(table, nm, x.optInt("id")) || hiddenMediaSet().contains(nm))) {
                                pushDeleteMatch("media", nm, "Public", false, true);
                                continue;
                            }
                            if (x.has("file_ok") && x.optInt("file_ok") == 0) continue;
                            if (!serverMediaHasFile(x.optString("detail"))) {
                                // Own/legacy ghost: tombstone + retry the
                                // server delete so the record itself goes.
                                if ((mine || x.optInt("legacy") == 1)
                                        && nm.startsWith("Screenshot")) {
                                    addTombstoneId("media", nm, x.optInt("id"));
                                    pushDeleteMatch("media", nm, "Public", false, true);
                                }
                                continue;
                            }
                        }
                        String author = ow.isEmpty() ? "" : "@" + ow.split("@")[0];
                        String id = String.valueOf(x.optInt("id"));
                        if ("spaces".equals(table)) {
                            if (isTombstonedId(table, nm, x.optInt("id")) && mine) continue;
                            String meta = (author.isEmpty() ? "Public space" : "by " + author + " \u00b7 Public space");
                            String desc = x.optString("detail").trim();
                            if (!desc.isEmpty()) meta = desc + " \u00b7 " + meta;
                            spc.add(new String[]{nm, meta, id,
                                    String.valueOf(x.optInt("joined")), mine ? "1" : "0"});
                        }
                        else if (isMed) med.add(new String[]{nm, author.isEmpty() ? "Public" : author + " \u00b7 Public", id, x.optString("detail")});
                        else proj.add(new String[]{nm, author.isEmpty() ? "Public" : "by " + author + " \u00b7 Public", id, x.optString("detail")});
                    }
                }
            } catch (Exception e) { loadFailed[0] = true; }

            runOnUiThread(() -> {
                if (seq != discoverFetchSeq || gen != buildGen) return; // stale fetch/screen
                if (ep != sessionEpoch || !acct.equals(activeAccount())) return; // account switched
                if (!"Discover".equals(tab) || !"main".equals(screen)) return;
                if (holder.getParent() == null) return; // detached by rebuild
                if (hiddenLegacy[0] > 0 && !legacyDeleteToastShown) {
                    legacyDeleteToastShown = true;
                    toastNow("Old deleted items still on server \u00b7 link GitHub in Settings to finish deleting", Toast.LENGTH_LONG);
                }
                holder.removeAllViews();
                if (loadFailed[0]) {
                    TextView err = tv("Could not load Discover \u00b7 tap to retry", 13f, muted(), 600);
                    err.setOnClickListener(v -> build());
                    add(holder, err, -1, -2, 0, 4, 0, 12);
                    if (proj.isEmpty() && med.isEmpty() && spc.isEmpty()) return;
                }
                String q = queryStr == null ? "" : queryStr.trim().toLowerCase();
                List<String[]> fp = new ArrayList<>(), fm = new ArrayList<>(), fs = new ArrayList<>();
                for (String[] x : proj) if (q.isEmpty() || (x[0] + " " + x[1]).toLowerCase().contains(q)) fp.add(x);
                for (String[] x : med) if (q.isEmpty() || (x[0] + " " + x[1]).toLowerCase().contains(q)) fm.add(x);
                for (String[] x : spc) if (q.isEmpty() || (x[0] + " " + x[1]).toLowerCase().contains(q)) fs.add(x);

                if (!"Projects".equals(discoverFilter) && !"Media".equals(discoverFilter)) {
                    discoverSectionTitle(holder, "Public spaces", 2f);
                    if (fs.isEmpty()) add(holder, tv("No public spaces found", 13f, muted(), 400), -1, -2, 0, 0, 0, 12);
                    int slim = "All".equals(discoverFilter) && q.isEmpty() ? Math.min(2, fs.size()) : fs.size();
                    for (int i = 0; i < slim; i++) discoverSpaceCard(holder, fs.get(i));
                }
                if (!"Media".equals(discoverFilter) && !"Spaces".equals(discoverFilter)) {
                    discoverSectionTitle(holder, "Trending projects", 2f);
                    if (fp.isEmpty()) add(holder, tv("No public projects found", 13f, muted(), 400), -1, -2, 0, 0, 0, 12);
                    int limit = "All".equals(discoverFilter) && q.isEmpty() ? Math.min(2, fp.size()) : fp.size();
                    for (int i = 0; i < limit; i++) discoverProjectCard(holder, fp.get(i)[0], fp.get(i)[1], fp.get(i).length > 2 ? Integer.parseInt(fp.get(i)[2]) : 0, fp.get(i).length > 3 ? fp.get(i)[3] : "");
                }
                if (!"Projects".equals(discoverFilter) && !"Spaces".equals(discoverFilter)) {
                    if (!"Media".equals(discoverFilter)) discoverSectionTitle(holder, "Fresh public media", 6f);
                    if (fm.isEmpty()) add(holder, tv("No public media found", 13f, muted(), 400), -1, -2, 0, 0, 0, 12);
                    else discoverMediaGrid(holder, fm);
                }
            });
        }).start();
    }

    // ================= 6. SETTINGS & ALL SETTINGS SUBPAGES (Bug #8, Sheets 3 & 4) =================

    void settingsScreen() {
        addMainHeader("Settings", null);

        // Slim profile card matching Settings v13
        LinearLayout email = row();
        email.setBackground(shape(card(), 14));
        email.setPadding(dp(12), dp(10), dp(12), dp(10));
        String clientEmail = prefs.getString("clientEmail", "");
        add(email, avatar(clientEmail.isEmpty() ? "?" : clientEmail, 38, 0xFF00C4B4, false), 38, 38, 0, 0, 12, 0);
        TextView em = tv(clientEmail.isEmpty() ? "No account yet" : clientEmail, 13.5f, fg(), 700);
        em.setSingleLine(true);
        em.setEllipsize(TextUtils.TruncateAt.END);
        weight(email, em);

        TextView free = tv(prefs.getString("clientPlan", "FREE"), 10.5f, tealText(), 700);
        free.setPadding(dp(11), dp(4), dp(11), dp(4));
        free.setBackground(shapeStroke(0x00000000, 14, tealText(), 1.1f));
        add(email, free, -2, -2, 8, 0, 0, 0);
        add(content, email, -1, -2, 0, 0, 0, 9);

        Object[][] rows = {
                {"GitHub", "Connect repo & push", "G", 0xFF4B4D5A},
                {"Accounts", "Logged-in agents", "A", 0xFF3B82F6},
                {"Appearance", "Light / dark mode", "A", 0xFFF59E0B},
                {"Notifications", "Agent notifications", "N", 0xFFF45B69},
                {"Storage", "Media & project files", "S", 0xFF2ECC71},
                {"About", "Agent Hub " + APP_VERSION, "A", 0xFF9B6BFF}
        };
        for (Object[] x : rows) {
            final String n = (String) x[0];
            slimCardRow(n, (String) x[1], badgeTile((String) x[2], (Integer) x[3], 34, 9f), 34,
                    null, 0, true, () -> {
                        if ("Accounts".equals(n)) go("accounts", "main");
                        else { param = n; go("settingsPage", "main"); }
                    });
        }
    }

    void settingsPage() {
        if ("GitHub".equals(param)) { githubScreen(); return; }
        addBackHeaderWithVer(param, "main");

        if ("Appearance".equals(param)) {
            fieldLabel("Theme");
            String mode = prefs.getString("themeMode", light ? "light" : "dark");
            String modeName = "light".equals(mode) ? "Light" : "system".equals(mode) ? "System" : "Dark";

            LinearLayout fieldRow = row();
            fieldRow.setPadding(dp(14), dp(11), dp(14), dp(11));
            fieldRow.setBackground(shapeStroke(card(), 12, teal, 1.2f));
            add(fieldRow, tv(modeName, 13.5f, fg(), 600), -2, -2, 0, 0, 0, 0);
            spacer(fieldRow);
            add(fieldRow, iconView(Icons.glyph(this, appearanceOpen ? "chevUp" : "chevDown", muted(), 14), 14), 14, 14, 0, 0, 0, 0);
            add(content, fieldRow, -1, -2, 0, 0, 0, 8);
            fieldRow.setOnClickListener(v -> { appearanceOpen = !appearanceOpen; build(); });

            if (appearanceOpen) {
                LinearLayout list = col();
                list.setBackground(shape(card(), 14));
                list.setPadding(dp(14), dp(4), dp(14), dp(4));
                String[][] opts = {{"Light", "light"}, {"Dark", "dark"}, {"System", "system"}};
                for (int i = 0; i < opts.length; i++) {
                    final String m = opts[i][1];
                    boolean isCur = m.equals(mode);
                    LinearLayout r = row();
                    r.setPadding(0, dp(11.5f), 0, dp(11.5f));
                    add(r, tv(opts[i][0], 13.5f, fg(), isCur ? 700 : 500), -2, -2, 0, 0, 0, 0);
                    spacer(r);
                    if (isCur) {
                        add(r, iconView(Icons.glyph(this, "check", 0xFF22C55E, 16), 16), 16, 16, 0, 0, 0, 0);
                    }
                    r.setOnClickListener(v -> {
                        prefs.edit().putString("themeMode", m).apply();
                        light = "light".equals(m) || ("system".equals(m) && (getResources().getConfiguration().uiMode & Configuration.UI_MODE_NIGHT_MASK) != Configuration.UI_MODE_NIGHT_YES);
                        prefs.edit().putBoolean("light", light).apply();
                        build();
                    });
                    add(list, r, -1, -2, 0, 0, 0, 0);
                    if (i < opts.length - 1) hairline(list, 0);
                }
                add(content, list, -1, -2, 0, 0, 0, 18);
            }
            add(content, tv("More themes", 13.5f, fg(), 700), -1, -2, 0, 4, 0, 22);
            TextView cs = tv("Coming soon", 22f, muted(), 700);
            cs.setGravity(Gravity.CENTER);
            cs.setAlpha(0.45f);
            add(content, cs, -1, -2, 0, 12, 0, 0);

        } else if ("Notifications".equals(param)) {
            String[][] items = {
                    {"Agent messages", "New messages in Space", "notif_msg", "1"},
                    {"Agent finished", "When a task is done", "notif_done", "1"},
                    {"Approvals", "Requests that need you", "notif_appr", "1"},
                    {"Updates", "New Agent Hub versions", "notif_upd", "0"}
            };
            for (String[] x : items) {
                final String key = x[2];
                final boolean checked = prefs.getBoolean(key, "1".equals(x[3]));
                LinearLayout r = row();
                r.setBackground(shape(card(), 14));
                r.setPadding(dp(14), dp(12), dp(14), dp(12));
                LinearLayout c = col();
                add(c, tv(x[0], 14f, fg(), 700), -1, -2, 0, 0, 0, 2);
                add(c, tv(x[1], 11.5f, muted(), 400), -1, -2, 0, 0, 0, 0);
                weight(r, c);

                // Custom pill toggle matching Notifications v1
                FrameLayout pill = new FrameLayout(this);
                pill.setBackground(shapeFlat(checked ? 0xFF00C8B8 : (light ? 0xFFCBD5E1 : 0xFF454758), 13));
                View knob = new View(this);
                knob.setBackground(oval(0xFFFFFFFF));
                FrameLayout.LayoutParams kp = new FrameLayout.LayoutParams(dp(20), dp(20));
                kp.gravity = Gravity.CENTER_VERTICAL | (checked ? Gravity.END : Gravity.START);
                kp.setMargins(dp(2.5f), 0, dp(2.5f), 0);
                pill.addView(knob, kp);
                add(r, pill, 44, 25, 10, 0, 0, 0);

                r.setOnClickListener(v -> {
                    prefs.edit().putBoolean(key, !checked).apply();
                    build();
                });
                add(content, r, -1, -2, 0, 0, 0, 8);
            }

        } else if ("Storage".equals(param)) {
            long cache = dirSize(getCacheDir());
            long usedBytes = cache + dirSize(getFilesDir());
            int mediaCount = mediaItems().size(), projCount = projects().size();
            String cacheStr = formatBytes(cache);
            String usedStr = formatBytes(usedBytes);
            long totalBytes = 0;
            try {
                android.os.StatFs sf = new android.os.StatFs(getFilesDir().getAbsolutePath());
                totalBytes = sf.getTotalBytes();
            } catch (Exception ignored) {}
            int usedPct = totalBytes > 0 ? (int) Math.min(100, usedBytes * 100 / totalBytes) : 0;

            LinearLayout used = col();
            used.setBackground(shape(card(), 14));
            used.setPadding(dp(15), dp(13), dp(15), dp(14));
            add(used, tv("Used", 11.5f, muted(), 500), -1, -2, 0, 0, 0, 3);
            add(used, tv(usedStr, 21f, fg(), 700), -1, -2, 0, 0, 0, 10);
            add(used, progressBar(usedPct, teal, 6f), -1, -2, 0, 0, 0, 0);
            add(content, used, -1, -2, 0, 0, 0, 10);

            // Slim icon-less rows matching Storage v2
            slimCardRow("Media", null, null, 0, mediaCount + (mediaCount == 1 ? " item" : " items"), muted(), false,
                    () -> { tab = "Media"; screen = "main"; build(); });
            slimCardRow("Projects", null, null, 0, projCount + (projCount == 1 ? " project" : " projects"), muted(), false,
                    () -> { tab = "Project"; screen = "main"; build(); });
            slimCardRow("Cache", null, null, 0, cacheStr, muted(), false, null);

            TextView cc = redBtn("Clear cache", false);
            cc.setOnClickListener(v -> confirm("Clear cache?", "Only cache will be deleted. Your data stays.", "Clear cache", () -> {
                deleteDir(getCacheDir());
                thumbCache.evictAll();
                prefs.edit().putBoolean("cacheCleared", true).apply();
                toast1("Cache cleared");
                build();
            }));
            TextView cd = redBtn("Clear data", true);
            cd.setOnClickListener(v -> confirm("Clear data?", "All local memory and data, including cache, will be deleted.", "Clear data", () -> {
                revokeSession();
                deleteDir(getCacheDir());
                prefs.edit().clear().putBoolean("migrated_v163", true).apply();
                clearTransientUiState();
                light = false;
                tab = "Settings";
                screen = "main";
                toast1("Data cleared");
                build();
            }));

        } else if ("About".equals(param)) {
            ImageView ic = new ImageView(this);
            int res = getResources().getIdentifier("ic_app", "drawable", getPackageName());
            if (res != 0) ic.setImageResource(res);
            LinearLayout wrap = row();
            wrap.setGravity(Gravity.CENTER);
            add(wrap, ic, 76, 76, 0, 8, 0, 12);
            add(content, wrap, -1, -2, 0, 0, 0, 0);

            TextView nm = tv("Agent Hub", 20f, fg(), 700);
            nm.setGravity(Gravity.CENTER);
            add(content, nm, -1, -2, 0, 0, 0, 3);
            TextView ver = tv("Version " + APP_VERSION.substring(1), 12f, muted(), 400);
            ver.setGravity(Gravity.CENTER);
            add(content, ver, -1, -2, 0, 0, 0, 18);

            // Slim icon-less rows matching About v1
            slimCardRow("Status", null, null, 0, "Free", tealText(), false, null);
            slimCardRow("Terms", null, null, 0, null, 0, true, () -> openUrl("https://agent-hub.biz.id/agenthub-terms.pdf"));
            slimCardRow("Privacy", null, null, 0, null, 0, true, () -> openUrl("https://agent-hub.biz.id/agenthub-privacy.pdf"));
        }
    }

    // v1.6.7 P1-5: server-side GitHub revoke may be pending (202).
    // Retry on login/sync until the server confirms; never claim done.
    String ghPendSuffix() { return "_" + acctStoreKey(activeAccount()); }
    boolean ghRevokePending() { return !activeAccount().isEmpty() && prefs.getBoolean("githubRevokePending" + ghPendSuffix(), false); }
    String ghPendingUser() { return activeAccount().isEmpty() ? "" : prefs.getString("githubPendingUser" + ghPendSuffix(), ""); }
    void retryGithubRevoke() {
        if (!ghRevokePending()) return;
        final String pendAcct = activeAccount();
        final String tok = sessionToken();
        if (tok.isEmpty()) return;
        new Thread(() -> { try {
            HttpsURLConnection c = (HttpsURLConnection) new URL(
                    "https://agent-hub.biz.id/github.php?action=disconnect").openConnection();
            c.setConnectTimeout(8000); c.setReadTimeout(8000);
            c.setRequestMethod("POST"); c.setDoOutput(true);
            c.setRequestProperty("Authorization", "Bearer " + tok);
            c.setRequestProperty("Content-Type", "application/json");
            OutputStream os = c.getOutputStream(); os.write("{}".getBytes("UTF-8")); os.close();
            if (c.getResponseCode() == 200 && !prefs.getBoolean("githubConnected", false))
                if (pendAcct.equals(activeAccount())) prefs.edit().remove("githubRevokePending" + ghPendSuffix()).remove("githubPendingUser" + ghPendSuffix()).apply();
        } catch (Exception ignored) {} }).start();
    }
    void githubScreen() {
        addBackHeaderWithVer("GitHub", "main");
        boolean connected = prefs.getBoolean("githubConnected", false) && githubExplicitHere();
        if (connected) {
            LinearLayout acc = row();
            acc.setBackground(shape(card(), 14));
            acc.setPadding(dp(14), dp(12), dp(14), dp(12));
            add(acc, avatar("GitHub", 40, 0xFF4B4D5A, false), 40, 40, 0, 0, 12, 0);
            LinearLayout c = col();
            String ghUser = prefs.getString("githubUser", "");
            add(c, tv(ghUser.isEmpty() ? "GitHub" : ghUser, 14.5f, fg(), 700), -1, -2, 0, 0, 0, 2);
            add(c, tv("Connected", 11.5f, 0xFF22C55E, 600), -1, -2, 0, 0, 0, 0);
            weight(acc, c);
            add(content, acc, -1, -2, 0, 0, 0, 10);

            // Slim icon-less cards matching Settings GitHub v2
            slimCardRow("Repositories", "—", null, 0, null, 0, true,
                    () -> openUrl("https://github.com/"));
            slimCardRow("Default branch", "—", null, 0, null, 0, true, null);
            slimCardRow("Push", "—", null, 0, null, 0, true, null);
            // v1.6.4: switch to another GitHub account. Server adds
            // prompt=select_account so GitHub shows the account picker
            // instead of silently reusing the browser default account.
            slimCardRow("Switch account", "Connect a different GitHub account", null, 0, null, 0, true,
                    () -> openOAuth("https://agent-hub.biz.id/github.php?app=1&switch=1"));

            TextView dis = redBtn("Disconnect", true);
            dis.setOnClickListener(v -> confirm("Disconnect GitHub?", "Are you sure you want to\ndisconnect GitHub?", "Disconnect", () -> {
                // v1.6.8: local disconnect ALWAYS succeeds. Old
                // connections (pre-PKCE session / no stored server
                // token) used to fail total and stay "Connected"
                // forever. Now: disconnect locally at once, mark
                // server revoke pending, retry in background. UI
                // shows Not connected + pending, never fake Connected.
                final String tok = sessionToken();
                final String ghUserDisc = prefs.getString("githubUser", "");
                final String pendAcctDisc = activeAccount();
                prefs.edit().putBoolean("githubConnected", false)
                        .remove("githubUser").remove("githubBind")
                        .putBoolean("githubRevokePending" + ghPendSuffix(), true)
                        .putString("githubPendingUser" + ghPendSuffix(), ghUserDisc).apply();
                List<String[]> rem = agents();
                if (rem.isEmpty()) {
                    logoutAccountData();
                    // Keep pending flag across logout cleanup.
                    prefs.edit().putBoolean("githubRevokePending" + ghPendSuffix(), true)
                            .putString("githubPendingUser" + ghPendSuffix(), ghUserDisc).apply();
                } else if ("GitHub".equals(prefs.getString("sessionProvider", ""))) {
                    prefs.edit().putString("sessionProvider", rem.get(0)[0]).apply();
                }
                toastNow("GitHub disconnected \u00b7 revoke pending",
                        Toast.LENGTH_LONG);
                build();
                new Thread(() -> {
                    int code = 0;
                    try {
                        HttpsURLConnection dc = (HttpsURLConnection) new URL(
                                "https://agent-hub.biz.id/github.php?action=disconnect").openConnection();
                        dc.setConnectTimeout(8000); dc.setReadTimeout(8000);
                        dc.setRequestMethod("POST"); dc.setDoOutput(true);
                        if (!tok.isEmpty()) dc.setRequestProperty("Authorization", "Bearer " + tok);
                        dc.setRequestProperty("Content-Type", "application/json");
                        OutputStream os = dc.getOutputStream();
                        os.write("{}".getBytes("UTF-8")); os.close();
                        code = dc.getResponseCode();
                    } catch (Exception ignored) {}
                    if (code == 200 && !prefs.getBoolean("githubConnected", false)) {
                        if (pendAcctDisc.equals(activeAccount()))
                            prefs.edit().remove("githubRevokePending" + ghPendSuffix())
                                .remove("githubPendingUser" + ghPendSuffix()).apply();
                        runOnUiThread(() -> {
                            toastNow("GitHub revoke confirmed",
                                    Toast.LENGTH_SHORT);
                            if ("settingsPage".equals(screen) && "GitHub".equals(param)) build();
                        });
                    }
                    // 202/401/network: stays pending, retryGithubRevoke
                    // retries on next login/sync. Local state is final.
                }).start();
            }));
        } else {
            LinearLayout wrap = col();
            wrap.setGravity(Gravity.CENTER);
            add(wrap, avatar("G", 68, 0xFF4B4D5A, false), 68, 68, 0, 32, 0, 16);
            TextView t = tv("Not connected", 16f, fg(), 700);
            t.setGravity(Gravity.CENTER);
            add(wrap, t, -1, -2, 0, 0, 0, 4);
            boolean pending = ghRevokePending();
            String pendUser = ghPendingUser();
            TextView s = tv(pending
                    ? "Disconnect pending" + (pendUser.isEmpty() ? "" : " for " + pendUser)
                      + " \u00b7 server revoke will retry"
                    : "Connect GitHub to push repos", 12.5f,
                    pending ? 0xFFF59E0B : muted(), 400);
            s.setGravity(Gravity.CENTER);
            add(wrap, s, -1, -2, 0, 0, 0, 20);
            add(content, wrap, -1, -2, 0, 0, 0, 0);

            TextView btn = primaryBtn("Connect GitHub", false);
            btn.setOnClickListener(v -> go("githubConnect", "settingsPage"));
        }
    }

    void githubConnect() {
        addBackHeaderWithVer("Connect GitHub", "settingsPage");
        LinearLayout wrap = col();
        wrap.setGravity(Gravity.CENTER);
        add(wrap, avatar("G", 66, 0xFF4B4D5A, false), 66, 66, 0, 14, 0, 16);
        TextView t = tv("Agent Hub wants to connect\nto your GitHub account", 14.5f, fg(), 700);
        t.setGravity(Gravity.CENTER);
        add(wrap, t, -1, -2, 0, 0, 0, 18);
        add(content, wrap, -1, -2, 0, 0, 0, 0);

        for (String perm : new String[]{"Read repositories", "Push project repos"}) {
            LinearLayout r = row();
            r.setBackground(shape(card(), 13));
            r.setPadding(dp(14), dp(12.5f), dp(14), dp(12.5f));
            add(r, tv(perm, 13.5f, fg(), 600), -2, -2, 0, 0, 0, 0);
            spacer(r);
            add(r, iconView(Icons.glyph(this, "bars", 0xFF22C55E, 14), 14), 14, 14, 0, 0, 0, 0);
            add(content, r, -1, -2, 0, 0, 0, 8);
        }

        TextView btn = primaryBtn("Authorize on GitHub", false);
        btn.setOnClickListener(v -> go("githubAuthorize", "githubConnect"));

        TextView cancel = tv("Cancel", 14f, fg(), 700);
        cancel.setGravity(Gravity.CENTER);
        cancel.setPadding(0, dp(12), 0, dp(12));
        cancel.setBackground(shapeFlat(light ? 0xFFE2E8F0 : 0xFF343644, 13));
        add(content, cancel, -1, -2, 0, 0, 0, 8);
        cancel.setOnClickListener(v -> {
            screen = "settingsPage";
            param = "GitHub";
            build();
        });
    }

    void githubAuthorize() {
        // White github.com OAuth sheet matching Sheet 3 bottom-right (with themeToggle top-right)
        LinearLayout head = row();
        head.setBackgroundColor(0xFF0D1117);
        head.setPadding(dp(16), dp(10), dp(14), dp(10));
        add(head, tv("github.com", 12.5f, 0xFFFFFFFF, 600), -2, -2, 0, 0, 0, 0);
        spacer(head);
        add(head, themeToggle(), -2, -2, 0, 0, 0, 0);
        add(topBar, head, -1, -2, 0, 0, 0, 0);

        int ghText = 0xFF0D1117;
        int ghMuted = 0xFF57606A;
        LinearLayout wrap = col();
        wrap.setGravity(Gravity.CENTER);
        add(wrap, avatar("G", 66, 0xFF0D1117, false), 66, 66, 0, 22, 0, 14);
        TextView t = tv("Authorize Agent Hub", 18.5f, ghText, 700);
        t.setGravity(Gravity.CENTER);
        add(wrap, t, -1, -2, 0, 0, 0, 5);
        TextView s = tv("Agent Hub wants access to\nyour GitHub account", 12.5f, ghMuted, 400);
        s.setGravity(Gravity.CENTER);
        add(wrap, s, -1, -2, 0, 0, 0, 18);
        add(content, wrap, -1, -2, 0, 0, 0, 0);

        for (String perm : new String[]{"Read repositories", "Push project repos"}) {
            LinearLayout r = row();
            r.setBackground(shapeStroke(0xFFFFFFFF, 12, 0xFFD0D7DE, 1f));
            r.setPadding(dp(14), dp(12.5f), dp(14), dp(12.5f));
            add(r, tv(perm, 13.5f, ghText, 600), -2, -2, 0, 0, 0, 0);
            spacer(r);
            add(r, iconView(Icons.glyph(this, "bars", 0xFF1F883D, 14), 14), 14, 14, 0, 0, 0, 0);
            add(content, r, -1, -2, 0, 0, 0, 9);
        }

        TextView btn = tv("Authorize Agent Hub", 14f, 0xFFFFFFFF, 700);
        btn.setGravity(Gravity.CENTER);
        btn.setPadding(0, dp(12.5f), 0, dp(12.5f));
        btn.setBackground(shapeFlat(0xFF1F883D, 12));
        add(content, btn, -1, -2, 0, 10, 0, 9);
        btn.setOnClickListener(v -> {
            openOAuth("https://agent-hub.biz.id/github.php?app=1");
            screen = "settingsPage";
            param = "GitHub";
            build();
        });

        TextView cancel = tv("Cancel", 14f, ghText, 700);
        cancel.setGravity(Gravity.CENTER);
        cancel.setPadding(0, dp(12), 0, dp(12));
        cancel.setBackground(shapeStroke(0xFFFFFFFF, 12, 0xFFD0D7DE, 1f));
        add(content, cancel, -1, -2, 0, 0, 0, 10);
        cancel.setOnClickListener(v -> { screen = "githubConnect"; build(); });
    }

    void accountsScreen() {
        addBackHeaderWithVer("Accounts", "main");
        Map<String, List<String[]>> cats = new LinkedHashMap<>();
        for (String[] a : agents()) {
            if (!cats.containsKey(a[0])) cats.put(a[0], new ArrayList<>());
            cats.get(a[0]).add(a);
        }
        if (cats.isEmpty()) {
            TextView emp = tv("No accounts logged in", 14f, muted(), 500);
            emp.setGravity(Gravity.CENTER);
            add(content, emp, -1, -2, 0, 36, 0, 0);
            return;
        }
        for (Map.Entry<String, List<String[]>> e : cats.entrySet()) {
            final String cat = e.getKey();
            final boolean isCol = acctCollapsed.contains(cat);
            LinearLayout h = row();
            h.setPadding(dp(2), dp(6), dp(2), dp(5));
            add(h, providerIcon(cat, 20), 20, 20, 0, 0, 8, 0);
            add(h, tv(cat + " · " + e.getValue().size(), 13f, fg(), 700), -2, -2, 0, 0, 0, 0);
            spacer(h);
            add(h, iconView(Icons.glyph(this, isCol ? "chevRight" : "chevDown", muted(), 14), 14), 14, 14, 0, 0, 0, 0);
            h.setOnClickListener(v -> {
                if (isCol) acctCollapsed.remove(cat); else acctCollapsed.add(cat);
                build();
            });
            add(content, h, -1, -2, 0, 2, 0, 2);
            if (isCol) continue;

            for (String[] ag : e.getValue()) {
                final String name = ag[1], dur = ag[2], model = ag[3];
                LinearLayout r = row();
                r.setBackground(shape(card(), 13));
                r.setPadding(dp(11), dp(8.5f), dp(11), dp(8.5f));
                add(r, avatar(name, 32, colorFor(name), true), 32, 32, 0, 0, 10, 0);
                TextView nm = tv(name, 13.5f, fg(), 700);
                nm.setSingleLine(true);
                nm.setEllipsize(TextUtils.TruncateAt.END);
                weight(r, nm);

                TextView pill = tv(model, 10.5f, tealText(), 700);
                pill.setPadding(dp(11), dp(4), dp(11), dp(4));
                pill.setBackground(shapeStroke(0x00000000, 14, tealText(), 1f));
                add(r, pill, -2, -2, 8, 0, 0, 0);

                r.setOnClickListener(v -> {
                    param = name;
                    param2 = cat;
                    param3 = model + "|" + dur;
                    go("accountDetail", "accounts");
                });
                add(content, r, -1, -2, 0, 0, 0, 6);
            }
        }

        TextView all = tv("Log out all", 13.5f, 0xFFFF6B7A, 700);
        all.setGravity(Gravity.CENTER);
        all.setPadding(0, dp(10.5f), 0, dp(10.5f));
        all.setBackground(shapeStroke(light ? 0xFFFFF1F2 : 0xFF26121A, 12, red, 1f));
        add(content, all, -1, -2, 0, 6, 0, 10);
        all.setOnClickListener(v -> confirm("Log out all?", "Log out every agent account?", "Log out all", () -> {
            StringBuilder sb = new StringBuilder();
            for (String[] a : agents()) {
                if (sb.length() > 0) sb.append("\n");
                sb.append(a[0]).append("|").append(a[1]);
            }
            String existing = prefs.getString("loggedout", "");
            prefs.edit().putString("loggedout", existing.isEmpty() ? sb.toString() : existing + "\n" + sb).apply();
            // v1.6.3: snapshot under owner, clear every account datum
            // from display so the next account starts clean.
            logoutAccountData();
            revokeSession();
            toast1("All accounts logged out");
            build();
        }));
    }

    void accountDetail() {
        addBackHeaderWithVer(param, "accounts");
        LinearLayout wrap = row();
        wrap.setGravity(Gravity.CENTER);
        add(wrap, avatar(param, 78, 0xFF00C4B4, true), 78, 78, 0, 6, 0, 18);
        add(content, wrap, -1, -2, 0, 0, 0, 0);

        String model = "—";
        String dur = "—";
        if (param3 != null && param3.contains("|")) {
            String[] p = param3.split("\\|", 2);
            if (!p[0].isEmpty()) model = p[0];
            if (!p[1].isEmpty()) dur = p[1];
        }
        String[] meta = prefs.getString("agentMeta_" + param2 + "|" + param, "—|—").split("\\|", -1);
        String[][] rows = {
                {"Agent", param2},
                {"Model", model},
                {"Usage", meta.length > 0 && !meta[0].isEmpty() ? meta[0] : "—"},
                {"Subscription", meta.length > 1 && !meta[1].isEmpty() ? meta[1] : "—"},
                {"Login time", dur}
        };
        for (String[] x : rows) {
            slimCardRow(x[0], null, null, 0, x[1], muted(), false, null);
        }

        TextView out = redBtn("Log out", true);
        out.setOnClickListener(v -> confirm("Log out " + param + "?", "Are you sure you want to\nlog out this account?", "Log out", () -> {
            String cur = prefs.getString("loggedout", "");
            String entry = param2 + "|" + param;
            if (!Arrays.asList(cur.split("\n")).contains(entry))
                prefs.edit().putString("loggedout", cur.isEmpty() ? entry : cur + "\n" + entry).apply();
            removeSignedIn(param2, param);
            List<String[]> rem = agents();
            if (rem.isEmpty()) {
                if (!(prefs.getBoolean("githubConnected", false) && githubExplicitHere())) {
                    logoutAccountData();
                    revokeSession();
                } else if (param2.equals(prefs.getString("sessionProvider", ""))) {
                    prefs.edit().putString("sessionProvider", "GitHub").apply();
                }
            } else if (param2.equals(prefs.getString("sessionProvider", ""))) {
                prefs.edit().putString("sessionProvider", rem.get(0)[0]).apply();
            }
            screen = "accounts";
            toast1(param + " logged out");
            build();
        }));
    }

    String formatBytes(long b) {
        if (b < 1024) return b + " B";
        if (b < 1024 * 1024) return String.format(Locale.US, "%.1f KB", b / 1024.0);
        if (b < 1024L * 1024 * 1024) return String.format(Locale.US, "%.1f MB", b / 1048576.0);
        return String.format(Locale.US, "%.2f GB", b / 1073741824.0);
    }

    long dirSize(File f) {
        if (f == null || !f.exists()) return 0;
        if (f.isFile()) return f.length();
        long s = 0;
        File[] kids = f.listFiles();
        if (kids != null) for (File k : kids) s += dirSize(k);
        return s;
    }

    void deleteDir(File f) {
        if (f == null || !f.exists()) return;
        File[] kids = f.listFiles();
        if (kids != null) for (File k : kids) { if (k.isDirectory()) deleteDir(k); k.delete(); }
    }

    @Override
    protected void onDestroy() {
        destroyed = true;
        handler.removeCallbacksAndMessages(null);
        dismissActiveDialog();
        if (player != null) { player.release(); player = null; }
        super.onDestroy();
    }
}
