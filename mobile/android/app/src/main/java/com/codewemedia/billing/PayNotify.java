package com.codewemedia.billing;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.os.Build;
import android.os.Bundle;
import android.service.notification.NotificationListenerService;
import android.service.notification.StatusBarNotification;
import androidx.core.app.NotificationCompat;
import androidx.core.app.NotificationManagerCompat;
import java.util.HashMap;
import java.util.Map;
import org.json.JSONArray;
import org.json.JSONObject;

/**
 * App 1.62: "money received" messages of the UPI apps (Google Pay for Business, PhonePe, Paytm, BHIM …). The owner switches
 * this on in Android's "Notification access". Only these apps are looked at, nothing is sent anywhere: the amount and the
 * sender's name wait on the phone (last 40, two days) until the person says whose payment it is (www/payin.js).
 * App 1.67: the bank's SMS too (money in, money out, a cheque that came to the bank), from the notification of the phone's SMS
 * app, only after the owner switched that on in Billora (www/bank.js). They wait a week.
 */
public class PayNotify extends NotificationListenerService {
    private static final String PREFS = "pay_in", CHANNEL = "payin";
    static final String ACTION = "com.codewemedia.billing.PAYIN";
    private static final long KEEP = 2 * 86400000L;
    private static final Map<String, String> APPS = new HashMap<>();
    static {
        APPS.put("com.google.android.apps.nbu.paisa.merchant", "Google Pay for Business");
        APPS.put("com.google.android.apps.nbu.paisa.user", "Google Pay");
        APPS.put("com.phonepe.app.business", "PhonePe Business");
        APPS.put("com.phonepe.app", "PhonePe");
        APPS.put("com.paytm.business", "Paytm for Business");
        APPS.put("net.one97.paytm", "Paytm");
        APPS.put("in.org.npci.upiapp", "BHIM");
    }

    private static final long KEEP_BANK = 7 * 86400000L;
    private static boolean sms(Context c, String pkg) {
        return "com.google.android.apps.messaging".equals(pkg) || "com.samsung.android.messaging".equals(pkg) || (pkg != null && pkg.equals(android.provider.Telephony.Sms.getDefaultSmsPackage(c)));
    }
    static boolean bankOn(Context c) { return prefs(c).getBoolean("bankOn", false); }
    static void bankSet(Context c, boolean on) { prefs(c).edit().putBoolean("bankOn", on).apply(); }

    /** Bank messages waiting for an answer, newest first: [{k, kind, amount, who, ref, cheque, acc, upi, at, raw}]. */
    static synchronized String bankList(Context c) {
        JSONArray out = new JSONArray(), a = arr(c, "bank"), in = arr(c, "in"); long min = System.currentTimeMillis() - KEEP_BANK;
        for (int i = 0; i < a.length(); i++) {
            JSONObject o = a.optJSONObject(i);
            if (o == null || o.optLong("seen") <= min || o.optBoolean("done") || twice(o, in, false)) continue;   // the UPI app told it too: that one has the name
            out.put(o);
        }
        return out.toString();
    }
    /** Money in told by the UPI app and by the bank: the same amount within three minutes. doneOnly: only one already answered counts. */
    private static boolean twice(JSONObject o, JSONArray list, boolean doneOnly) {
        if (o.has("kind") && !("in".equals(o.optString("kind")) && o.optBoolean("timed"))) return false;
        for (int i = 0; i < list.length(); i++) {
            JSONObject d = list.optJSONObject(i);
            if (d == null || (doneOnly && !d.optBoolean("done")) || (d.has("kind") && !("in".equals(d.optString("kind")) && d.optBoolean("timed")))) continue;
            if (Math.abs(d.optDouble("amount") - o.optDouble("amount")) < .005 && Math.abs(d.optLong("at") - o.optLong("at")) < 180000) return true;
        }
        return false;
    }
    static synchronized void bankDone(Context c, String key) {
        JSONArray a = arr(c, "bank");
        for (int i = 0; i < a.length(); i++) { JSONObject o = a.optJSONObject(i); if (o != null && key.equals(o.optString("k"))) try { o.put("done", true); } catch (Exception ignored) { } }
        prefs(c).edit().putString("bank", a.toString()).commit();
        NotificationManagerCompat.from(c).cancel(("bank" + key).hashCode());
    }
    /** Keeps one bank SMS. Returns its row, or null when it is not about money or (not pasted) already known. */
    static synchronized JSONObject bankPut(Context c, String text, long got, boolean pasted) throws Exception {
        BankText b = BankText.read(text);
        if (b == null) return null;
        long at = b.at < 0 || b.at > System.currentTimeMillis() + 86400000L ? got : b.at;
        String id = b.ref.isEmpty() ? b.kind + b.amount + b.who + b.acc + (b.at < 0 ? text : String.valueOf(at)) : b.kind + b.ref + b.amount, key = Integer.toHexString(id.hashCode());
        JSONArray a = arr(c, "bank"), n = new JSONArray();
        for (int i = 0; i < a.length(); i++) {
            JSONObject o = a.optJSONObject(i); if (o == null || !key.equals(o.optString("k"))) continue;
            if (!pasted) return null;
            o.remove("done"); o.put("seen", got); prefs(c).edit().putString("bank", a.toString()).commit(); return o;
        }
        JSONObject o = new JSONObject().put("k", key).put("kind", b.kind).put("amount", b.amount).put("who", b.who).put("ref", b.ref).put("cheque", b.cheque).put("acc", b.acc)
                .put("upi", b.upi).put("at", at).put("timed", b.timed).put("seen", got).put("raw", text.length() > 400 ? text.substring(0, 400) : text);
        n.put(o);
        for (int i = 0; i < a.length() && n.length() < 60; i++) n.put(a.opt(i));
        prefs(c).edit().putString("bank", n.toString()).commit();
        return o;
    }
    /** App 1.69.2: messages the person shared to Billora or pasted, one or many. Returns the rows of those about money: they wait in bankList() like the others. */
    static JSONArray bankAdd(Context c, String text) {
        JSONArray out = new JSONArray(); java.util.Set<String> seen = new java.util.HashSet<>(); int n = 0;
        for (String t : BankText.split(text != null && text.length() > 60000 ? text.substring(0, 60000) : text)) {
            if (++n > 50) break;
            try { JSONObject o = bankPut(c, t, System.currentTimeMillis(), true); if (o != null && seen.add(o.optString("k"))) out.put(o); } catch (Exception ignored) { }
        }
        return out;
    }
    /** The SMS app's notification: every message in it that a bank sent. */
    private void takeSms(StatusBarNotification s) throws Exception {
        Notification n = s.getNotification();
        if (!bankOn(this) || n == null || n.extras == null || (n.flags & Notification.FLAG_GROUP_SUMMARY) != 0) return;
        Bundle x = n.extras;
        if (!BankText.bankSender(str(x.getCharSequence(Notification.EXTRA_TITLE)))) return;
        java.util.LinkedHashMap<String, Long> all = new java.util.LinkedHashMap<>();
        android.os.Parcelable[] ms = x.getParcelableArray("android.messages");   // a conversation: several messages not read yet
        if (ms != null) for (android.os.Parcelable m : ms) if (m instanceof Bundle) { String t = str(((Bundle) m).getCharSequence("text")); if (!t.isEmpty()) all.put(t, ((Bundle) m).getLong("time", s.getPostTime())); }
        if (all.isEmpty()) {
            String text = str(x.getCharSequence(Notification.EXTRA_TEXT)), big = str(x.getCharSequence(Notification.EXTRA_BIG_TEXT));
            all.put(big.length() >= text.length() ? big : text, s.getPostTime());
        }
        boolean any = false;
        for (Map.Entry<String, Long> m : all.entrySet()) {
            if (System.currentTimeMillis() - m.getValue() > KEEP_BANK) continue;
            JSONObject o = bankPut(this, m.getKey(), m.getValue(), false);
            if (o == null) continue;
            any = true;
            if (!MainActivity.front && !twice(o, arr(this, "in"), false)) tellBank(this, o);
        }
        if (any) sendBroadcast(new Intent(ACTION).setPackage(getPackageName()));
    }

    static boolean allowed(Context c) { return NotificationManagerCompat.getEnabledListenerPackages(c).contains(c.getPackageName()); }

    private static SharedPreferences prefs(Context c) { return c.getSharedPreferences(PREFS, MODE_PRIVATE); }
    private static JSONArray arr(Context c, String k) { try { return new JSONArray(prefs(c).getString(k, "[]")); } catch (Exception e) { return new JSONArray(); } }

    /** Payments waiting for an answer, newest first: [{k, app, amount, from, at}]. */
    static synchronized String list(Context c) {
        JSONArray out = new JSONArray(), a = arr(c, "in"); long min = System.currentTimeMillis() - KEEP;
        for (int i = 0; i < a.length(); i++) {
            JSONObject o = a.optJSONObject(i); if (o == null || o.optLong("at") <= min || o.optBoolean("done")) continue;
            boolean told = false;   // already answered, or already in this list
            for (int j = 0; j < a.length() && !told; j++) { JSONObject d = a.optJSONObject(j); told = d != null && d.optBoolean("done") && same(o, d); }
            for (int j = 0; j < out.length() && !told; j++) told = same(o, out.optJSONObject(j));
            if (!told && !twice(o, arr(c, "bank"), true)) out.put(o);   // already answered on the bank's message
        }
        return out.toString();
    }
    private static boolean same(JSONObject a, JSONObject b) {
        return PayText.same(a.optDouble("amount"), a.optString("from"), a.optLong("at"), a.optBoolean("timed"), b.optDouble("amount"), b.optString("from"), b.optLong("at"), b.optBoolean("timed"));
    }
    /** Money messages the app did not understand (shown on the help page only): [{app, text, at}]. */
    static synchronized String unread(Context c) { return arr(c, "odd").toString(); }

    static synchronized void done(Context c, String key) {
        JSONArray a = arr(c, "in");
        JSONObject me = null;
        for (int i = 0; i < a.length(); i++) { JSONObject o = a.optJSONObject(i); if (o != null && key.equals(o.optString("k"))) me = o; }
        if (me == null) return;
        for (int i = 0; i < a.length(); i++) {   // with every copy of the same payment
            JSONObject o = a.optJSONObject(i); if (o == null || (o != me && !same(o, me))) continue;
            try { o.put("done", true); } catch (Exception ignored) { }
            NotificationManagerCompat.from(c).cancel(("payin" + o.optString("k")).hashCode());
        }
        prefs(c).edit().putString("in", a.toString()).commit();   // on the disk before anything else: it must not come back
    }
    /** The shop a tapped message opens. */
    static void shop(Context c, String base) { prefs(c).edit().putString("base", base == null ? "" : base).apply(); }

    private static synchronized boolean put(Context c, String list, JSONObject row, int max) {
        JSONArray a = arr(c, list), b = new JSONArray();
        for (int i = 0; i < a.length(); i++) {
            JSONObject o = a.optJSONObject(i); if (o == null) continue;
            long gap = Math.abs(row.optLong("at") - o.optLong("at"));
            if (row.optBoolean("timed") && row.optString("raw").equals(o.optString("raw")) && gap < 1000) return false;   // it says when it was paid: the same payment shown again later
            if (row.optString("raw").equals(o.optString("raw")) && !row.optBoolean("timed") && (gap < 60000 || row.optLong("when") == o.optLong("when"))) return false;   // the same message, shown again
            if (list.equals("in") && same(row, o)) return false;   // the same payment in other words, or shown again later
            if (list.equals("in") && gap < 120000 && !row.optString("app").equals(o.optString("app")) && Math.abs(row.optDouble("amount") - o.optDouble("amount")) < 0.005) return false;   // one payment told by two apps
        }
        b.put(row);
        for (int i = 0; i < a.length() && b.length() < max; i++) b.put(a.opt(i));
        prefs(c).edit().putString(list, b.toString()).apply();
        return true;
    }

    @Override public void onListenerConnected() {   // also what arrived while the phone had stopped this service
        try { for (StatusBarNotification s : getActiveNotifications()) if (System.currentTimeMillis() - s.getPostTime() < KEEP) take(s); } catch (Exception ignored) { }
    }
    @Override public void onNotificationPosted(StatusBarNotification s) { try { take(s); } catch (Exception ignored) { } }

    private static String str(CharSequence s) { return s == null ? "" : s.toString().trim(); }

    private void take(StatusBarNotification s) throws Exception {
        if (s != null && sms(this, s.getPackageName())) { takeSms(s); return; }
        String app = s == null ? null : APPS.get(s.getPackageName());
        if (app == null) return;
        Notification n = s.getNotification();
        if (n == null || (n.flags & Notification.FLAG_GROUP_SUMMARY) != 0) return;
        Bundle x = n.extras; if (x == null) return;
        String title = str(x.getCharSequence(Notification.EXTRA_TITLE)), text = str(x.getCharSequence(Notification.EXTRA_TEXT)), big = str(x.getCharSequence(Notification.EXTRA_BIG_TEXT));
        String raw = title + "\n" + (big.length() >= text.length() ? big : text);
        CharSequence[] lines = x.getCharSequenceArray(Notification.EXTRA_TEXT_LINES);
        if (big.isEmpty() && text.isEmpty() && lines != null && lines.length > 0) raw = title + "\n" + str(lines[lines.length - 1]);
        PayText p = PayText.read(raw);
        JSONObject o = new JSONObject().put("app", app).put("raw", raw.length() > 300 ? raw.substring(0, 300) : raw).put("at", s.getPostTime()).put("when", n.when);
        if (p == null) { if (raw.matches("(?s).*(₹|Rs\\.?|INR)\\s*\\d.*")) put(this, "odd", o, 5); return; }
        long at = p.minute < 0 ? s.getPostTime() : paidAt(p.minute, s.getPostTime());
        o.put("at", at).put("timed", p.minute >= 0);
        String key = Integer.toHexString((s.getPackageName() + raw + at).hashCode());
        o.put("k", key).put("amount", p.amount).put("from", p.from);
        if (!put(this, "in", o, 40)) return;
        sendBroadcast(new Intent(ACTION).setPackage(getPackageName()));
        if (!MainActivity.front) tell(this, key, p, app);
    }

    /** The minute written in the message, on the day it was shown (the day before when that minute is still to come). */
    private static long paidAt(int minute, long shown) {
        java.util.Calendar c = java.util.Calendar.getInstance(); c.setTimeInMillis(shown);
        c.set(java.util.Calendar.HOUR_OF_DAY, minute / 60); c.set(java.util.Calendar.MINUTE, minute % 60); c.set(java.util.Calendar.SECOND, 0); c.set(java.util.Calendar.MILLISECOND, 0);
        if (c.getTimeInMillis() > shown + 120000) c.add(java.util.Calendar.DAY_OF_MONTH, -1);
        return c.getTimeInMillis();
    }

    private static String money(double a) { return "₹" + (a == Math.rint(a) ? String.valueOf((long) a) : String.format(java.util.Locale.ENGLISH, "%.2f", a)); }
    private static void tell(Context c, String key, PayText p, String app) {
        show(c, CHANNEL, "UPI money received", "payin", key, money(p.amount) + " received" + (p.from.isEmpty() ? "" : " from " + p.from), "Tap to save it in Billora · " + app);
    }
    private static void tellBank(Context c, JSONObject o) {
        String kind = o.optString("kind"), who = o.optString("who"), amt = money(o.optDouble("amount"));
        show(c, "bank", "Bank messages", "bank", o.optString("k"),
                kind.equals("cheque") ? "Cheque " + amt + " came to the bank" + (who.isEmpty() ? "" : " · " + who) : kind.equals("out") ? amt + " paid" + (who.isEmpty() ? "" : " to " + who) : amt + " came to the bank" + (who.isEmpty() ? "" : " from " + who),
                kind.equals("cheque") ? "Tap to mark it done or not" : "Tap to save it in Billora");
    }
    private static void show(Context c, String channel, String channelName, String page, String key, String title, String text) {
        if (!MorningBrief.allowed(c)) return;
        if (Build.VERSION.SDK_INT >= 26) {
            NotificationManager nm = c.getSystemService(NotificationManager.class);
            if (nm != null && nm.getNotificationChannel(channel) == null) nm.createNotificationChannel(new NotificationChannel(channel, channelName, NotificationManager.IMPORTANCE_HIGH));
        }
        int id = (page + key).hashCode();
        Intent open = new Intent(c, MainActivity.class).setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .putExtra("open", "#/" + page + "/" + key).putExtra("base", prefs(c).getString("base", ""));
        NotificationCompat.Builder nb = new NotificationCompat.Builder(c, channel).setSmallIcon(R.drawable.ic_stat_billora).setColor(PushService.BRAND)
                .setContentTitle(title).setContentText(text)
                .setContentIntent(PendingIntent.getActivity(c, id, open, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE))
                .setAutoCancel(true).setVisibility(NotificationCompat.VISIBILITY_PRIVATE).setPriority(NotificationCompat.PRIORITY_HIGH);
        try { NotificationManagerCompat.from(c).notify(id, nb.build()); } catch (SecurityException ignored) { }
    }
}
