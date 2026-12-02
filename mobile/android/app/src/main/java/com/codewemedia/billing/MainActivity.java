package com.codewemedia.billing;

import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;
import android.util.Base64;
import android.webkit.JavascriptInterface;
import android.webkit.WebView;
import androidx.activity.OnBackPressedCallback;
import androidx.core.content.FileProvider;
import com.getcapacitor.BridgeActivity;
import java.io.File;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import org.json.JSONObject;

/**
 * - The phone's back button goes to the app (appBack() in www/app.js): it closes an open sheet, steps back one screen,
 *   or from a tab goes to Home. Only on Home, pressed twice, does it leave the app.
 * - BilloraNative.sharePdf(): downloads a bill / receipt PDF and hands it to WhatsApp (the customer's chat when the
 *   number is known), else to the phone's share menu. The result comes back through window.shareDone(ok, message).
 * - BilloraNative.shareImage(): the same for a picture the app drew itself (receipt / statement image), sent as base64 PNG.
 */
public class MainActivity extends BridgeActivity {
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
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
        if (phone != null && !phone.isEmpty()) it.putExtra("jid", phone + "@s.whatsapp.net");   // opens that customer's chat
        for (String pkg : new String[]{"com.whatsapp", "com.whatsapp.w4b"}) {
            try { it.setPackage(pkg); startActivity(it); reply(true, ""); return; } catch (ActivityNotFoundException ignored) { }
        }
        it.setPackage(null);
        it.removeExtra("jid");
        try { startActivity(Intent.createChooser(it, "Share bill")); reply(true, ""); }
        catch (Exception e) { reply(false, "No app found to share it."); }
    }
}
