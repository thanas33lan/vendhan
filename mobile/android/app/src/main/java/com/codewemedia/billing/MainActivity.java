package com.codewemedia.billing;

import android.Manifest;
import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothDevice;
import android.bluetooth.BluetoothSocket;
import com.google.mlkit.vision.codescanner.GmsBarcodeScanning;
import com.google.android.gms.tasks.Tasks;
import com.google.mlkit.common.MlKitException;
import com.google.mlkit.vision.barcode.BarcodeScanner;
import com.google.mlkit.vision.barcode.BarcodeScanning;
import com.google.mlkit.vision.barcode.common.Barcode;
import com.google.mlkit.vision.common.InputImage;
import com.google.mlkit.vision.text.Text;
import com.google.mlkit.vision.text.TextRecognition;
import com.google.mlkit.vision.text.TextRecognizer;
import com.google.mlkit.vision.text.latin.TextRecognizerOptions;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import java.util.concurrent.TimeUnit;
import java.util.UUID;
import androidx.biometric.BiometricManager;
import androidx.biometric.BiometricPrompt;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.provider.Settings;
import android.content.pm.PackageManager;
import android.database.Cursor;
import android.provider.ContactsContract;
import android.os.Build;
import android.net.Uri;
import android.os.Bundle;
import android.speech.RecognitionListener;
import android.speech.RecognizerIntent;
import android.speech.SpeechRecognizer;
import android.speech.tts.TextToSpeech;
import android.speech.tts.UtteranceProgressListener;
import java.util.ArrayList;
import java.util.Locale;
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
 * - Voice assistant (app 1.18): BilloraNative.voiceAllowed() / askVoice() (microphone permission → window.voiceState(ok)),
 *   listen(lang) / stopListening(): the phone's own speech recogniser (ta-IN / en-IN); everything it hears comes back
 *   through window.voiceEvent({type: level|partial|final|error|end, …}) — "level" (0–1) drives the animated screen.
 *   speak(text, lang) / stopSpeaking(): the phone's text-to-speech; window.voiceEvent({type:"spoken"}) when it is done.
 *   setSpeechRate(rate) (app 1.19): how fast it talks (default 0.85, a little slower than normal).
 * - App 1.30: scanCode() barcode · btAllowed/askBt/printers/printRaw Bluetooth receipt printer · openUpi() · setWidget() ·
 *   setEveningBrief()/testEvening() closing summary (EveningBrief) · home-screen widget (BilloraWidget) · launcher shortcuts (res/xml/shortcuts.xml).
 * - App 1.29: bioState() / bioAsk(title, sub) — the app lock's fingerprint (PIN is checked in www/app.js).
 * - App 1.28: pushToken() = this phone's Firebase address (PushService); a message arriving while the app is open calls
 *   window.pushArrived(). App updates (1.50): fetchUpdate() downloads (updateState() = how far), installDownloaded() opens Android's install screen,
 *   AppUpdate removes the file once it is installed (REQUEST_INSTALL_PACKAGES, owner's choice);
 */
public class MainActivity extends BridgeActivity {
    private String pendingOpen = "";
    private SpeechRecognizer recognizer;
    private TextToSpeech tts;
    private boolean ttsReady = false;   // {"open":"#/reminders","base":"…"} from a tapped notification, until the page asks
    private float speechRate = 0.85f;   // a little slower than the phone's normal: shop owners asked for it (app 1.19)
    private final BroadcastReceiver pushArrived = new BroadcastReceiver() {
        @Override public void onReceive(Context c, Intent i) { js("window.pushArrived&&window.pushArrived()"); }
    };
    static volatile boolean front = false;   // the app is on the screen: PayNotify shows no notification of its own
    private final BroadcastReceiver payArrived = new BroadcastReceiver() {
        @Override public void onReceive(Context c, Intent i) { js("window.payArrived&&window.payArrived()"); }
    };

    private void js(String code) {
        runOnUiThread(() -> { WebView w = getBridge() != null ? getBridge().getWebView() : null; if (w != null) w.evaluateJavascript(code, null); });
    }


    @Override
    public void onResume() {
        super.onResume();
        front = true;
        js("window.appResumed&&window.appResumed()");   // back from the background: the bell catches up
    }

    @Override
    public void onPause() { front = false; super.onPause(); }

    private void updateEvent(String json) { js("window.updateEvent&&window.updateEvent(" + json + ")"); }

    private void openInstaller(File f) {
        Uri uri = FileProvider.getUriForFile(this, getPackageName() + ".fileprovider", f);
        Intent it = new Intent(Intent.ACTION_VIEW).setDataAndType(uri, "application/vnd.android.package-archive")
                .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION | Intent.FLAG_ACTIVITY_NEW_TASK);
        try { startActivity(it); updateEvent("{\"type\":\"ready\"}"); }
        catch (Exception e) { updateEvent("{\"type\":\"error\",\"message\":\"Android could not open the installer.\"}"); }
    }

    private boolean installAllowed() { return Build.VERSION.SDK_INT < 26 || getPackageManager().canRequestPackageInstalls(); }

    private void keepOpen(Intent it) {
        if (it != null && Intent.ACTION_SEND.equals(it.getAction())) {   // app 1.69.2: a bank's SMS shared to Billora → More, Bank messages
            CharSequence t = it.getCharSequenceExtra(Intent.EXTRA_TEXT); it.setAction(Intent.ACTION_MAIN);
            if (t == null || (it.getFlags() & Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY) != 0) return;
            try { pendingOpen = new JSONObject().put("open", "#/settings/bank").put("shared", PayNotify.bankAdd(this, t.toString()).length()).toString(); } catch (Exception ignored) { }
            return;
        }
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
        if (code == 43) w.evaluateJavascript("window.voiceState&&window.voiceState(" + micOk() + ")", null);
        if (code == 44) w.evaluateJavascript("window.btState&&window.btState(" + btOk() + ")", null);
        if (code == 45) w.evaluateJavascript("window.locState&&window.locState(" + DutyService.allowed(this) + ")", null);
    }

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        keepOpen(getIntent());
        WebView web = getBridge() != null ? getBridge().getWebView() : null;
        if (web != null) web.addJavascriptInterface(new NativeShare(), "BilloraNative");
        PushService.channels(this);
        new Thread(() -> AppUpdate.clean(this)).start();   // app 1.50: the installed version's file is not needed any more
        try { ContextCompat.registerReceiver(this, pushArrived, new IntentFilter("com.codewemedia.billing.PUSH"), ContextCompat.RECEIVER_NOT_EXPORTED);
              ContextCompat.registerReceiver(this, payArrived, new IntentFilter(PayNotify.ACTION), ContextCompat.RECEIVER_NOT_EXPORTED); }
        catch (Exception ignored) { }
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
        /** App 1.62: UPI "money received" messages (PayNotify). Allowed in Android's settings; new ones → window.payArrived(). */
        public boolean payAllowed() { return PayNotify.allowed(MainActivity.this); }
        public String payList() { return PayNotify.list(MainActivity.this); }
        public String payUnread() { return PayNotify.unread(MainActivity.this); }
        @JavascriptInterface
        public void payDone(String key) { PayNotify.done(MainActivity.this, key); }
        @JavascriptInterface
        public void payShop(String base) { PayNotify.shop(MainActivity.this, base); }
        /** App 1.67: the bank's SMS (PayNotify, BankText): on / off, waiting ones, answered, one pasted by hand ("" = not a bank message about money). */
        @JavascriptInterface
        public boolean bankOn() { return PayNotify.bankOn(MainActivity.this); }
        @JavascriptInterface
        public void bankSet(boolean on) { PayNotify.bankSet(MainActivity.this, on); }
        @JavascriptInterface
        public String bankList() { return PayNotify.bankList(MainActivity.this); }
        @JavascriptInterface
        public void bankDone(String key) { PayNotify.bankDone(MainActivity.this, key); }
        @JavascriptInterface
        public String bankRead(String text) {
            try { JSONObject o = PayNotify.bankPut(MainActivity.this, text, System.currentTimeMillis(), true); return o == null ? "" : o.toString(); } catch (Exception e) { return ""; }
        }
        /** App 1.69.2: one or many messages in one text → the rows of those about money ("[]" = none). */
        @JavascriptInterface
        public String bankAdd(String text) { return PayNotify.bankAdd(MainActivity.this, text).toString(); }
        /** The text the person copied; read only when they tap Paste. */
        @JavascriptInterface
        public String clipText() {
            try {
                android.content.ClipData d = ((android.content.ClipboardManager) getSystemService(Context.CLIPBOARD_SERVICE)).getPrimaryClip();
                if (d == null) return "";
                StringBuilder s = new StringBuilder();
                for (int i = 0; i < d.getItemCount(); i++) { CharSequence t = d.getItemAt(i).coerceToText(MainActivity.this); if (t != null) s.append(t).append("\n\n"); }
                return s.toString().trim();
            } catch (Exception e) { return ""; }
        }
        /** what = access: Android's Notification access list · app: Billora's App info ("Allow restricted settings"). */
        @JavascriptInterface
        public void payOpen(String what) {
            runOnUiThread(() -> {
                try { startActivity("app".equals(what) ? new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:" + getPackageName())) : new Intent(Settings.ACTION_NOTIFICATION_LISTENER_SETTINGS)); }
                catch (Exception e) { try { startActivity(new Intent(Settings.ACTION_SETTINGS)); } catch (Exception ignored) { } }
            });
        }

        /** App 1.47 (route collection): may the app use the location? askLoc → window.locState(ok). */
        @JavascriptInterface
        public boolean locAllowed() { return DutyService.allowed(MainActivity.this); }

        @JavascriptInterface
        public void askLoc() {
            if (DutyService.allowed(MainActivity.this)) { js("window.locState&&window.locState(true)"); return; }
            runOnUiThread(() -> ActivityCompat.requestPermissions(MainActivity.this,
                    new String[]{Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION}, 45));
        }

        /** On duty (Start Day … End Day): the location every few minutes, uploaded to the shop by DutyService. */
        @JavascriptInterface
        public boolean dutyStart(String base, String token, int minutes, String end) {
            if (!DutyService.allowed(MainActivity.this)) return false;
            try { DutyService.start(MainActivity.this, base, token, minutes, end); return true; } catch (Exception e) { return false; }
        }

        @JavascriptInterface
        public void dutyStop() { DutyService.stop(MainActivity.this); }

        @JavascriptInterface
        public boolean dutyOn() { return DutyService.on(MainActivity.this); }

        /** GPS points waiting on the phone to be uploaded. */
        @JavascriptInterface
        public int dutyQueued() { return DutyService.queued(MainActivity.this); }

        /** App 1.30: scans a barcode / QR with Google's code scanner → window.scanResult({ok, code} | {ok:false, cancel|msg}). */
        @JavascriptInterface
        public void scanCode() {
            runOnUiThread(() -> {
                try {
                    GmsBarcodeScanning.getClient(MainActivity.this).startScan()
                        .addOnSuccessListener(b -> js("window.scanResult&&window.scanResult({ok:true,code:" + JSONObject.quote(b.getRawValue() == null ? "" : b.getRawValue()) + "})"))
                        .addOnCanceledListener(() -> js("window.scanResult&&window.scanResult({ok:false,cancel:true})"))
                        .addOnFailureListener(e -> js("window.scanResult&&window.scanResult({ok:false,msg:" + JSONObject.quote(String.valueOf(e.getMessage())) + "})"));
                } catch (Throwable e) {
                    js("window.scanResult&&window.scanResult({ok:false,msg:" + JSONObject.quote(String.valueOf(e.getMessage())) + "})");
                }
            });
        }

        /** App 1.55: barcodes / QR codes and printed lines on a photo (base64 JPEG), read on the phone → window.labelRead({ok, codes, text} | {ok:false, msg}). */
        @JavascriptInterface
        public void readLabel(String b64) {
            new Thread(() -> {
                JSONObject out = new JSONObject();
                String why = null;
                boolean any = false;
                try (BarcodeScanner bs = BarcodeScanning.getClient(); TextRecognizer tr = TextRecognition.getClient(TextRecognizerOptions.DEFAULT_OPTIONS)) {
                    byte[] data = Base64.decode(b64, Base64.DEFAULT);
                    Bitmap bmp = BitmapFactory.decodeByteArray(data, 0, data.length);
                    if (bmp == null) throw new Exception("This photo could not be read");
                    InputImage img = InputImage.fromBitmap(bmp, 0);
                    JSONArray codes = new JSONArray(), text = new JSONArray();
                    try { for (Barcode b : Tasks.await(bs.process(img), 25, TimeUnit.SECONDS)) if (b.getRawValue() != null) codes.put(b.getRawValue()); any = true; }
                    catch (Exception e) { why = reason(e); }
                    try { for (Text.TextBlock b : Tasks.await(tr.process(img), 25, TimeUnit.SECONDS).getTextBlocks()) for (Text.Line l : b.getLines()) text.put(l.getText()); any = true; }
                    catch (Exception e) { why = reason(e); }
                    out.put("codes", codes).put("text", text);
                } catch (Throwable e) { why = e.getMessage(); }
                try { out.put("ok", any); if (!any) out.put("msg", why == null ? "This photo could not be read" : why); } catch (Exception ignored) { }
                js("window.labelRead&&window.labelRead(" + out + ")");
            }).start();
        }

        /** The first time, Google Play services still has to fetch the reader. */
        private String reason(Exception e) {
            Throwable c = e.getCause() != null ? e.getCause() : e;
            return c instanceof MlKitException && ((MlKitException) c).getErrorCode() == MlKitException.UNAVAILABLE
                ? "The phone is still downloading the photo reader. Try again in a minute." : c.getMessage();
        }

        /** App 1.30: Bluetooth printer — may this app use Bluetooth (Android 12+ asks once)? */
        @JavascriptInterface
        public boolean btAllowed() { return btOk(); }

        @JavascriptInterface
        public void askBt() {
            if (Build.VERSION.SDK_INT >= 31 && !btOk())
                runOnUiThread(() -> ActivityCompat.requestPermissions(MainActivity.this, new String[]{Manifest.permission.BLUETOOTH_CONNECT}, 44));
            else js("window.btState&&window.btState(" + btOk() + ")");
        }

        /** The printers paired in the phone's Bluetooth settings: {ok, list:[{name, addr}]} or {ok:false, why: nobt|off|perm}. */
        @JavascriptInterface
        public String printers() {
            try {
                BluetoothAdapter ad = BluetoothAdapter.getDefaultAdapter();
                if (ad == null) return "{\"ok\":false,\"why\":\"nobt\"}";
                if (!btOk()) return "{\"ok\":false,\"why\":\"perm\"}";
                if (!ad.isEnabled()) return "{\"ok\":false,\"why\":\"off\"}";
                JSONArray a = new JSONArray();
                for (BluetoothDevice d : ad.getBondedDevices()) a.put(new JSONObject().put("name", d.getName() == null ? d.getAddress() : d.getName()).put("addr", d.getAddress()));
                return new JSONObject().put("ok", true).put("list", a).toString();
            } catch (Throwable e) { return "{\"ok\":false,\"why\":\"perm\"}"; }
        }

        /** Sends ESC/POS bytes (base64) to the printer at addr → window.printDone(ok, message). */
        @JavascriptInterface
        public void printRaw(String addr, String b64) {
            new Thread(() -> {
                BluetoothSocket so = null;
                try {
                    if (!btOk()) throw new Exception("Allow Bluetooth for Billora first.");
                    byte[] data = Base64.decode(b64, Base64.DEFAULT);
                    BluetoothAdapter ad = BluetoothAdapter.getDefaultAdapter();
                    if (ad == null || !ad.isEnabled()) throw new Exception("Turn on Bluetooth on the phone.");
                    try { ad.cancelDiscovery(); } catch (Throwable ignored) { }
                    BluetoothDevice d = ad.getRemoteDevice(addr);
                    UUID spp = UUID.fromString("00001101-0000-1000-8000-00805F9B34FB");
                    try { so = d.createRfcommSocketToServiceRecord(spp); so.connect(); }
                    catch (Exception first) {   // some printers only take the "insecure" channel
                        try { if (so != null) so.close(); } catch (Exception ignored) { }
                        so = d.createInsecureRfcommSocketToServiceRecord(spp); so.connect();
                    }
                    OutputStream os = so.getOutputStream();
                    for (int i = 0; i < data.length; i += 512) { os.write(data, i, Math.min(512, data.length - i)); os.flush(); Thread.sleep(15); }
                    Thread.sleep(400);
                    js("window.printDone&&window.printDone(true,'')");
                } catch (Throwable e) {
                    js("window.printDone&&window.printDone(false," + JSONObject.quote(e.getMessage() == null ? "The printer did not answer. Is it on and paired?" : e.getMessage()) + ")");
                } finally { try { if (so != null) so.close(); } catch (Exception ignored) { } }
            }).start();
        }

        /** App 1.30: opens the phone's UPI apps (GPay, PhonePe, Paytm…) for a upi://pay request. */
        @JavascriptInterface
        public boolean openUpi(String uri) {
            try {
                if (uri == null || !uri.startsWith("upi://")) return false;
                Intent ch = Intent.createChooser(new Intent(Intent.ACTION_VIEW, Uri.parse(uri)), "Pay with");
                ch.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                startActivity(ch);
                return true;
            } catch (Exception e) { return false; }
        }

        /** App 1.30: the home-screen widget's figures {shop, sales, bills, collected, dues, at} and the shop it asks {base, token}. */
        @JavascriptInterface
        public void setWidget(String data, String cfg) { BilloraWidget.save(MainActivity.this, data, cfg); }

        /** App 1.69.2: the calculator widget — can the app offer it, and put it on the home screen (Android asks first). */
        @JavascriptInterface
        public boolean calcPinOk() { return CalcWidget.canPin(MainActivity.this); }
        @JavascriptInterface
        public void calcPin() { runOnUiThread(() -> CalcWidget.pin(MainActivity.this)); }

        /** App 1.30: the evening closing summary — {on, hour, minute, shops:[{base, token, name}]} (EveningBrief). */
        @JavascriptInterface
        public void setEveningBrief(String json) { EveningBrief.configure(MainActivity.this, json); }

        @JavascriptInterface
        public void testEvening() { new Thread(() -> EveningBrief.run(MainActivity.this, 0, true)).start(); }

        /** App 1.29: app lock. "ready" = a fingerprint / face can unlock; "none_enrolled" = the phone has none set up; "none" = no sensor. */
        @JavascriptInterface
        public String bioState() {
            try {
                int r = BiometricManager.from(MainActivity.this).canAuthenticate(BiometricManager.Authenticators.BIOMETRIC_WEAK);
                if (r == BiometricManager.BIOMETRIC_SUCCESS) return "ready";
                if (r == BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED) return "none_enrolled";
            } catch (Throwable ignored) { }
            return "none";
        }

        /** Shows the phone's fingerprint sheet; the answer comes back through window.bioResult({ok, code, msg}). */
        @JavascriptInterface
        public void bioAsk(String title, String sub) {
            runOnUiThread(() -> {
                try {
                    BiometricPrompt p = new BiometricPrompt(MainActivity.this, ContextCompat.getMainExecutor(MainActivity.this),
                        new BiometricPrompt.AuthenticationCallback() {
                            @Override public void onAuthenticationSucceeded(BiometricPrompt.AuthenticationResult r) { js("window.bioResult&&window.bioResult({ok:true})"); }
                            @Override public void onAuthenticationError(int code, CharSequence msg) {
                                js("window.bioResult&&window.bioResult({ok:false,code:" + code + ",msg:" + JSONObject.quote(String.valueOf(msg)) + "})");
                            }
                        });
                    p.authenticate(new BiometricPrompt.PromptInfo.Builder()
                        .setTitle(title == null || title.isEmpty() ? "Unlock Billora" : title)
                        .setSubtitle(sub == null ? "" : sub)
                        .setNegativeButtonText("Use PIN")
                        .setAllowedAuthenticators(BiometricManager.Authenticators.BIOMETRIC_WEAK)
                        .build());
                } catch (Throwable e) {
                    js("window.bioResult&&window.bioResult({ok:false,code:-1,msg:" + JSONObject.quote(String.valueOf(e.getMessage())) + "})");
                }
            });
        }

        /** May this app install its own new version (Android's "Allow from this source")? */
        @JavascriptInterface
        public boolean canInstallApps() { return installAllowed(); }

        /** App 1.50: where the download of this version stands: -1 not on the phone, 0–99 downloading, 100 ready to install. */
        @JavascriptInterface
        public int updateState(String version) { return AppUpdate.state(MainActivity.this, version); }

        /** Downloads only; Android's install screen opens when the person taps Install (installDownloaded). */
        @JavascriptInterface
        public void fetchUpdate(String url, String version) {
            AppUpdate.fetch(MainActivity.this, url, version, msg ->
                updateEvent("{\"type\":\"error\",\"message\":" + JSONObject.quote(msg) + "}"));
        }

        /** Opens the installer with the version on the phone; asks for "Allow from this source" first when it is off. */
        @JavascriptInterface
        public boolean installDownloaded(String version) {
            File f = AppUpdate.file(MainActivity.this, version);
            if (f == null) return false;
            if (!installAllowed()) {
                updateEvent("{\"type\":\"permission\"}");
                runOnUiThread(() -> { try { startActivity(new Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.parse("package:" + getPackageName()))); } catch (Exception ignored) { } });
                return true;
            }
            runOnUiThread(() -> openInstaller(f));
            return true;
        }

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

        /** App 1.28: this phone's Firebase push address ("" until known — ask again a little later). */
        @JavascriptInterface
        public String pushToken() { return PushService.token(MainActivity.this); }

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

        @JavascriptInterface
        public boolean voiceAllowed() { return micOk(); }

        /** Asks for the microphone; the answer comes back via window.voiceState(ok). */
        @JavascriptInterface
        public void askVoice() {
            if (micOk()) { voiceEvent("perm", "ok", true); runOnUiThread(() -> { WebView w = getBridge() != null ? getBridge().getWebView() : null;
                if (w != null) w.evaluateJavascript("window.voiceState&&window.voiceState(true)", null); }); return; }
            runOnUiThread(() -> ActivityCompat.requestPermissions(MainActivity.this, new String[]{Manifest.permission.RECORD_AUDIO}, 43));
        }

        @JavascriptInterface
        public void listen(String lang) { runOnUiThread(() -> startListening("ta-IN".equals(lang) ? "ta-IN" : "en-IN")); }

        @JavascriptInterface
        public void stopListening() { runOnUiThread(() -> { if (recognizer != null) recognizer.cancel(); }); }

        @JavascriptInterface
        public void speak(String text, String lang) { runOnUiThread(() -> say(text == null ? "" : text, lang)); }

        @JavascriptInterface
        public void stopSpeaking() { runOnUiThread(() -> { if (tts != null) tts.stop(); }); }

        /** App 1.19: how fast the assistant talks — 1.0 = the phone's normal; the app asks 0.85 (a little slower) or 0.7 (slow). */
        @JavascriptInterface
        public void setSpeechRate(float rate) { speechRate = Math.max(0.5f, Math.min(1.5f, rate)); }

        /** Shows today's notification now (to try it), whatever the time. */
        @JavascriptInterface
        public void testBrief() { new Thread(() -> MorningBrief.run(MainActivity.this, 0, true)).start(); }

        @JavascriptInterface
        public void sharePdf(String url, String fileName, String text, String phone) { shareFile(url, fileName, text, phone, "application/pdf"); }

        /** App 1.69: the bill with its photos and PDFs in one share. json = [{name, mime, url | data}]: all of them, or none is sent. */
        @JavascriptInterface
        public void shareFiles(String json, String text, String phone) {
            new Thread(() -> {
                try {
                    JSONArray a = new JSONArray(json);
                    ArrayList<Uri> uris = new ArrayList<>();
                    boolean img = true, pdf = true;
                    for (int i = 0; i < a.length(); i++) {
                        JSONObject o = a.getJSONObject(i);
                        String mime = o.optString("mime", "image/jpeg"), name = (i + 1) + "_" + o.optString("name", "file");
                        File out = i == 0 ? freshShareFile(name, "bill") : new File(new File(getCacheDir(), "share"), name.replaceAll("[^A-Za-z0-9._-]", "_"));   // the first empties the folder
                        try (OutputStream os = new FileOutputStream(out)) {
                            if (o.has("data")) os.write(Base64.decode(o.getString("data").replaceFirst("^data:[^,]*,", ""), Base64.DEFAULT));
                            else {
                                HttpURLConnection con = (HttpURLConnection) new URL(o.getString("url")).openConnection();
                                con.setConnectTimeout(20000);
                                con.setReadTimeout(60000);
                                try {
                                    if (con.getResponseCode() != 200) throw new Exception("The shop did not send the file (" + con.getResponseCode() + ").");
                                    try (InputStream in = con.getInputStream()) { byte[] buf = new byte[16384]; for (int n; (n = in.read(buf)) > 0; ) os.write(buf, 0, n); }
                                } finally { con.disconnect(); }
                            }
                        }
                        img &= mime.startsWith("image/"); pdf &= mime.equals("application/pdf");
                        uris.add(FileProvider.getUriForFile(MainActivity.this, getPackageName() + ".fileprovider", out));
                    }
                    if (uris.isEmpty()) throw new Exception("Nothing to share.");
                    String type = img ? "image/*" : pdf ? "application/pdf" : "*/*";
                    runOnUiThread(() -> {
                        Intent it = new Intent(Intent.ACTION_SEND_MULTIPLE);
                        it.setType(type);
                        it.putParcelableArrayListExtra(Intent.EXTRA_STREAM, uris);
                        if (text != null && !text.isEmpty()) it.putExtra(Intent.EXTRA_TEXT, text);
                        it.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
                        if (phone != null && !phone.isEmpty()) it.putExtra("jid", phone + "@s.whatsapp.net");
                        try { startActivity(Intent.createChooser(it, "Share")); reply(true, ""); }
                        catch (Exception e) { reply(false, "No app found to share it."); }
                    });
                } catch (Exception e) { reply(false, e.getMessage() != null ? e.getMessage() : "Could not get the files. Check the internet."); }
            }).start();
        }

        /** App 1.56: any file of the shop (a report as Excel) to the share menu. */
        @JavascriptInterface
        public void shareFile(String url, String fileName, String text, String phone, String mime) {
            new Thread(() -> {
                try {
                    File out = freshShareFile(fileName, "bill.pdf");
                    HttpURLConnection con = (HttpURLConnection) new URL(url).openConnection();
                    con.setConnectTimeout(20000);
                    con.setReadTimeout(60000);
                    if (con.getResponseCode() != 200) throw new Exception("The shop did not send the file (" + con.getResponseCode() + ").");
                    try (InputStream in = con.getInputStream(); OutputStream os = new FileOutputStream(out)) {
                        byte[] buf = new byte[16384];
                        for (int n; (n = in.read(buf)) > 0; ) os.write(buf, 0, n);
                    } finally { con.disconnect(); }
                    Uri uri = FileProvider.getUriForFile(MainActivity.this, getPackageName() + ".fileprovider", out);
                    runOnUiThread(() -> send(uri, text, phone, mime));
                } catch (Exception e) {
                    reply(false, e.getMessage() != null ? e.getMessage() : "Could not get the file. Check the internet.");
                }
            }).start();
        }

        /** App 1.63: keep a poster in Pictures/Billora. Reports by window.shareDone(false, message) (a short message on the screen). */
        @JavascriptInterface
        public void saveImage(String base64, String fileName) {
            new Thread(() -> {
                try {
                    byte[] bytes = Base64.decode(base64.replaceFirst("^data:[^,]*,", ""), Base64.DEFAULT);
                    String name = fileName.replaceAll("[\\\\/:*?\"<>|]", "-");
                    if (Build.VERSION.SDK_INT < 29) { shareImage(base64, name, "", ""); return; }   // old Android: the share list has Files / Gallery
                    android.content.ContentValues v = new android.content.ContentValues();
                    v.put(android.provider.MediaStore.Images.Media.DISPLAY_NAME, name);
                    v.put(android.provider.MediaStore.Images.Media.MIME_TYPE, name.endsWith(".jpg") ? "image/jpeg" : "image/png");
                    v.put(android.provider.MediaStore.Images.Media.RELATIVE_PATH, "Pictures/Billora");
                    Uri uri = getContentResolver().insert(android.provider.MediaStore.Images.Media.EXTERNAL_CONTENT_URI, v);
                    if (uri == null) throw new Exception("Could not save the picture.");
                    try (OutputStream os = getContentResolver().openOutputStream(uri)) { if (os == null) throw new Exception("Could not save the picture."); os.write(bytes); }
                    reply(false, "Saved in your gallery: Pictures / Billora");
                } catch (Exception e) { reply(false, e.getMessage() != null ? e.getMessage() : "Could not save the picture."); }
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
                    runOnUiThread(() -> send(uri, text, phone, out.getName().endsWith(".jpg") ? "image/jpeg" : "image/png"));
                } catch (Exception e) {
                    reply(false, e.getMessage() != null ? e.getMessage() : "Could not share the picture.");
                }
            }).start();
        }
    }

    private boolean btOk() {
        return Build.VERSION.SDK_INT < 31 || ContextCompat.checkSelfPermission(this, Manifest.permission.BLUETOOTH_CONNECT) == PackageManager.PERMISSION_GRANTED;
    }

    private boolean micOk() {
        return ContextCompat.checkSelfPermission(this, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED;
    }

    /** window.voiceEvent(json) on the page. */
    private void voiceEvent(JSONObject o) {
        runOnUiThread(() -> {
            WebView w = getBridge() != null ? getBridge().getWebView() : null;
            if (w != null) w.evaluateJavascript("window.voiceEvent&&window.voiceEvent(" + o.toString() + ")", null);
        });
    }
    private void voiceEvent(String type, String key, Object val) {
        try { JSONObject o = new JSONObject().put("type", type); if (key != null) o.put(key, val); voiceEvent(o); } catch (Exception ignored) { }
    }

    private void startListening(String lang) {
        if (!SpeechRecognizer.isRecognitionAvailable(this)) { voiceEvent("error", "message", "This phone has no speech recognition (install or update the Google app)."); return; }
        if (recognizer == null) {
            recognizer = SpeechRecognizer.createSpeechRecognizer(this);
            recognizer.setRecognitionListener(new RecognitionListener() {
                @Override public void onReadyForSpeech(Bundle b) { voiceEvent("ready", null, null); }
                @Override public void onBeginningOfSpeech() { voiceEvent("begin", null, null); }
                @Override public void onRmsChanged(float db) { voiceEvent("level", "v", Math.max(0, Math.min(1, (db + 2) / 12.0))); }
                @Override public void onBufferReceived(byte[] buf) { }
                @Override public void onEndOfSpeech() { voiceEvent("end", null, null); }
                @Override public void onError(int err) {
                    String m = err == SpeechRecognizer.ERROR_NO_MATCH || err == SpeechRecognizer.ERROR_SPEECH_TIMEOUT ? "nomatch"
                             : err == SpeechRecognizer.ERROR_NETWORK || err == SpeechRecognizer.ERROR_NETWORK_TIMEOUT ? "network"
                             : err == SpeechRecognizer.ERROR_INSUFFICIENT_PERMISSIONS ? "permission" : "error" + err;
                    voiceEvent("error", "code", m);
                }
                @Override public void onResults(Bundle b) { voiceEvent("final", "text", first(b)); }
                @Override public void onPartialResults(Bundle b) { voiceEvent("partial", "text", first(b)); }
                @Override public void onEvent(int t, Bundle b) { }
                private String first(Bundle b) {
                    ArrayList<String> r = b == null ? null : b.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION);
                    return r == null || r.isEmpty() ? "" : r.get(0);
                }
            });
        }
        Intent it = new Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH);
        it.putExtra(RecognizerIntent.EXTRA_LANGUAGE_MODEL, RecognizerIntent.LANGUAGE_MODEL_FREE_FORM);
        it.putExtra(RecognizerIntent.EXTRA_LANGUAGE, lang);
        it.putExtra(RecognizerIntent.EXTRA_LANGUAGE_PREFERENCE, lang);
        it.putExtra(RecognizerIntent.EXTRA_PARTIAL_RESULTS, true);
        it.putExtra(RecognizerIntent.EXTRA_MAX_RESULTS, 1);
        it.putExtra(RecognizerIntent.EXTRA_SPEECH_INPUT_COMPLETE_SILENCE_LENGTH_MILLIS, 1500L);
        recognizer.startListening(it);
    }

    private void say(String text, String lang) {
        if (tts == null) {
            tts = new TextToSpeech(this, st -> {
                ttsReady = st == TextToSpeech.SUCCESS;
                if (ttsReady) say(text, lang); else voiceEvent("spoken", null, null);
            });
            tts.setOnUtteranceProgressListener(new UtteranceProgressListener() {
                @Override public void onStart(String id) { }
                @Override public void onDone(String id) { voiceEvent("spoken", null, null); }
                @Override public void onError(String id) { voiceEvent("spoken", null, null); }
            });
            return;
        }
        if (!ttsReady) return;
        Locale loc = "ta-IN".equals(lang) ? new Locale("ta", "IN") : new Locale("en", "IN");
        if (tts.isLanguageAvailable(loc) < TextToSpeech.LANG_AVAILABLE) loc = Locale.ENGLISH;
        tts.setLanguage(loc);
        tts.setSpeechRate(speechRate);
        tts.speak(text, TextToSpeech.QUEUE_FLUSH, null, "billora");
    }

    @Override
    public void onDestroy() {
        try { unregisterReceiver(payArrived); } catch (Exception ignored) { }
        try { unregisterReceiver(pushArrived); } catch (Exception ignored) { }
        if (recognizer != null) recognizer.destroy();
        if (tts != null) tts.shutdown();
        super.onDestroy();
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
