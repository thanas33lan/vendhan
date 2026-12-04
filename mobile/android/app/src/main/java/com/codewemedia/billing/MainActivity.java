package com.codewemedia.billing;

import android.Manifest;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.database.Cursor;
import android.provider.ContactsContract;
import android.os.Build;
import android.net.Uri;
import android.os.Bundle;
import android.util.Base64;
import android.webkit.JavascriptInterface;
import android.webkit.WebView;
import androidx.activity.OnBackPressedCallback;
import androidx.core.app.ActivityCompat;
import androidx.core.content.FileProvider;
import com.getcapacitor.BridgeActivity;
import java.io.File;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import androidx.core.content.ContextCompat;
import org.json.JSONArray;
import org.json.JSONObject;

/**
 * - The phone's back button goes to the app (appBack() in www/app.js): it closes an open sheet, steps back one screen,
 *   or from a tab goes to Home. Only on Home, pressed twice, does it leave the app.
 * - BilloraNative.sharePdf(): downloads a bill / receipt PDF and opens the phone's share menu (WhatsApp, Gmail,
 *   Drive, Bluetooth…); WhatsApp opens the customer's chat when the number is known. The result comes back through window.shareDone(ok, message).
 * - BilloraNative.shareImage(): the same for a picture the app drew itself (receipt / statement image), sent as base64 PNG.
 * - BilloraNative.setMorningBrief() / notifyAllowed() / askNotify() / takeOpen(): the morning notification (MorningBrief).
 *   Tapping it opens the app on Reminders of that shop: takeOpen() on a cold start, window.openFromNotice() otherwise.
 * - BilloraNative.contactsAllowed() / askContacts() / contacts(): the phone's contacts for New customer / New supplier
 *   (name + number, read on the phone only). The permission answer comes back through window.contactsState(ok).
 */
public class MainActivity extends BridgeActivity {
    private String pendingOpen = "";   // {"open":"#/reminders","base":"…"} from a tapped notification, until the page asks

    private void keepOpen(Intent it) {
        if (it == null || it.getStringExtra("open") == null) return;
        try { pendingOpen = new JSONObject().put("open", it.getStringExtra("open")).put("base", it.getStringExtra("base")).toString(); }
        catch (Exception ignored) { }
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        keepOpen(intent);
        if (pendingOpen.isEmpty()) return;
        WebView w = getBridge() != null ? getBridge().getWebView() : null;
        if (w != null) {
            String js = "window.openFromNotice&&window.openFromNotice(" + pendingOpen + ")";
            pendingOpen = "";
            w.evaluateJavascript(js, null);
        }
    }

    @Override
    public void onRequestPermissionsResult(int code, String[] perms, int[] res) {
        super.onRequestPermissionsResult(code, perms, res);
        WebView w = getBridge() != null ? getBridge().getWebView() : null;
        if (w == null) return;
        if (code == 41) w.evaluateJavascript("window.notifyState&&window.notifyState(" + MorningBrief.allowed(this) + ")", null);
        if (code == 42) w.evaluateJavascript("window.contactsState&&window.contactsState(" + contactsOk() + ")", null);
    }

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        keepOpen(getIntent());
        WebView web = getBridge() != null ? getBridge().getWebView() : null;
        if (web != null) web.addJavascriptInterface(new NativeShare(), "BilloraNative");
        getOnBackPressedDispatcher().addCallback(this, new OnBackPressedCallback(true) {
            @Override
            public void handleOnBackPressed() {
                WebView w = getBridge() != null ? getBridge().getWebView() : null;
                if (w == null) { finish(); return; }
                w.evaluateJavascript("(function(){try{return window.appBack?!!window.appBack():false}catch(e){return false}})()", result -> {
                    if (!"true".equals(result)) finish();
                });
            }
        });
    }

    private void reply(boolean ok, String msg) {
        runOnUiThread(() -> {
            WebView w = getBridge() != null ? getBridge().getWebView() : null;
            if (w != null) w.evaluateJavascript("window.shareDone&&window.shareDone(" + ok + "," + JSONObject.quote(msg) + ")", null);
        });
    }

    private class NativeShare {
        @JavascriptInterface
        public void setMorningBrief(String json) { MorningBrief.configure(MainActivity.this, json); }

        @JavascriptInterface
        public void setAlarms(String base, String json) { ReminderAlarm.set(MainActivity.this, base, json); }

        @JavascriptInterface
        public boolean notifyAllowed() { return MorningBrief.allowed(MainActivity.this); }

        /** Android 13+: asks for the notification permission (the answer comes back via window.notifyState). */
        @JavascriptInterface
        public void askNotify() {
            if (Build.VERSION.SDK_INT >= 33 && !MorningBrief.allowed(MainActivity.this))
                runOnUiThread(() -> ActivityCompat.requestPermissions(MainActivity.this, new String[]{Manifest.permission.POST_NOTIFICATIONS}, 41));
            else reply2(MorningBrief.allowed(MainActivity.this));
        }

        @JavascriptInterface
        public String takeOpen() { String o = pendingOpen; pendingOpen = ""; return o; }

        @JavascriptInterface
        public boolean contactsAllowed() { return contactsOk(); }

        /** Asks for the contacts permission; the answer comes back via window.contactsState(ok). */
        @JavascriptInterface
        public void askContacts() {
            if (contactsOk()) { runOnUiThread(() -> { WebView w = getBridge() != null ? getBridge().getWebView() : null;
                if (w != null) w.evaluateJavascript("window.contactsState&&window.contactsState(true)", null); }); return; }
            runOnUiThread(() -> ActivityCompat.requestPermissions(MainActivity.this, new String[]{Manifest.permission.READ_CONTACTS}, 42));
        }

        /** Every phone number in the contacts as [[name, number], …], sorted by name; "[]" without the permission. */
        @JavascriptInterface
        public String contacts() {
            JSONArray out = new JSONArray();
            if (!contactsOk()) return out.toString();
            String[] cols = {ContactsContract.CommonDataKinds.Phone.DISPLAY_NAME_PRIMARY, ContactsContract.CommonDataKinds.Phone.NUMBER};
            try (Cursor c = getContentResolver().query(ContactsContract.CommonDataKinds.Phone.CONTENT_URI, cols, null, null,
                    ContactsContract.CommonDataKinds.Phone.DISPLAY_NAME_PRIMARY + " COLLATE NOCASE ASC")) {
                while (c != null && c.moveToNext()) {
                    String name = c.getString(0), num = c.getString(1);
                    if (num == null || num.trim().isEmpty()) continue;
                    out.put(new JSONArray().put(name == null ? "" : name).put(num));
                }
            } catch (Exception ignored) { }
            return out.toString();
        }

        /** Shows today's notification now (to try it), whatever the time. */
        @JavascriptInterface
        public void testBrief() { new Thread(() -> MorningBrief.run(MainActivity.this, 0, true)).start(); }

        @JavascriptInterface
        public void sharePdf(String url, String fileName, String text, String phone) {
            new Thread(() -> {
                try {
                    File out = freshShareFile(fileName, "bill.pdf");
                    HttpURLConnection con = (HttpURLConnection) new URL(url).openConnection();
                    con.setConnectTimeout(20000);
                    con.setReadTimeout(60000);
                    if (con.getResponseCode() != 200) throw new Exception("The shop did not send the PDF (" + con.getResponseCode() + ").");
                    try (InputStream in = con.getInputStream(); OutputStream os = new FileOutputStream(out)) {
                        byte[] buf = new byte[16384];
                        for (int n; (n = in.read(buf)) > 0; ) os.write(buf, 0, n);
                    } finally { con.disconnect(); }
                    Uri uri = FileProvider.getUriForFile(MainActivity.this, getPackageName() + ".fileprovider", out);
                    runOnUiThread(() -> send(uri, text, phone));
                } catch (Exception e) {
                    reply(false, e.getMessage() != null ? e.getMessage() : "Could not get the PDF. Check the internet.");
                }
            }).start();
        }

        @JavascriptInterface
        public void shareImage(String base64, String fileName, String text, String phone) {
            new Thread(() -> {
                try {
                    String b64 = base64 == null ? "" : base64.replaceFirst("^data:[^,]*,", "");
                    byte[] bytes = Base64.decode(b64, Base64.DEFAULT);
                    if (bytes.length == 0) throw new Exception("The picture is empty.");
                    File out = freshShareFile(fileName, "receipt.png");
                    try (OutputStream os = new FileOutputStream(out)) { os.write(bytes); }
                    Uri uri = FileProvider.getUriForFile(MainActivity.this, getPackageName() + ".fileprovider", out);
                    runOnUiThread(() -> send(uri, text, phone, "image/png"));
                } catch (Exception e) {
                    reply(false, e.getMessage() != null ? e.getMessage() : "Could not share the picture.");
                }
            }).start();
        }
    }

    private boolean contactsOk() {
        return ContextCompat.checkSelfPermission(this, Manifest.permission.READ_CONTACTS) == PackageManager.PERMISSION_GRANTED;
    }

    private void reply2(boolean ok) {
        runOnUiThread(() -> {
            WebView w = getBridge() != null ? getBridge().getWebView() : null;
            if (w != null) w.evaluateJavascript("window.notifyState&&window.notifyState(" + ok + ")", null);
        });
    }

    private File freshShareFile(String fileName, String fallback) {
        File dir = new File(getCacheDir(), "share");
        if (!dir.exists()) dir.mkdirs();
        File[] old = dir.listFiles();
        if (old != null) for (File f : old) f.delete();
        String safe = fileName == null || fileName.isEmpty() ? fallback : fileName.replaceAll("[^A-Za-z0-9._-]", "_");
        return new File(dir, safe);
    }

    private void send(Uri uri, String text, String phone) { send(uri, text, phone, "application/pdf"); }

    private void send(Uri uri, String text, String phone, String type) {
        Intent it = new Intent(Intent.ACTION_SEND);
        it.setType(type);
        it.putExtra(Intent.EXTRA_STREAM, uri);
        if (text != null && !text.isEmpty()) it.putExtra(Intent.EXTRA_TEXT, text);
        it.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        if (phone != null && !phone.isEmpty()) it.putExtra("jid", phone + "@s.whatsapp.net");   // if WhatsApp is picked: that customer's chat
        try { startActivity(Intent.createChooser(it, "Share")); reply(true, ""); }   // always the share menu: the user picks the app
        catch (Exception e) { reply(false, "No app found to share it."); }
    }
}
