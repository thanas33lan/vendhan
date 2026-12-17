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
            if (!told) out.put(o);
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

    private static void tell(Context c, String key, PayText p, String app) {
        if (!MorningBrief.allowed(c)) return;
        if (Build.VERSION.SDK_INT >= 26) {
            NotificationManager nm = c.getSystemService(NotificationManager.class);
            if (nm != null && nm.getNotificationChannel(CHANNEL) == null) nm.createNotificationChannel(new NotificationChannel(CHANNEL, "UPI money received", NotificationManager.IMPORTANCE_HIGH));
        }
        int id = ("payin" + key).hashCode();
        Intent open = new Intent(c, MainActivity.class).setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .putExtra("open", "#/payin/" + key).putExtra("base", prefs(c).getString("base", ""));
        String amt = p.amount == Math.rint(p.amount) ? String.valueOf((long) p.amount) : String.format(java.util.Locale.ENGLISH, "%.2f", p.amount);
        NotificationCompat.Builder nb = new NotificationCompat.Builder(c, CHANNEL).setSmallIcon(R.drawable.ic_stat_billora).setColor(PushService.BRAND)
                .setContentTitle("₹" + amt + " received" + (p.from.isEmpty() ? "" : " from " + p.from)).setContentText("Tap to save it in Billora · " + app)
                .setContentIntent(PendingIntent.getActivity(c, id, open, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE))
                .setAutoCancel(true).setVisibility(NotificationCompat.VISIBILITY_PRIVATE).setPriority(NotificationCompat.PRIORITY_HIGH);
        try { NotificationManagerCompat.from(c).notify(id, nb.build()); } catch (SecurityException ignored) { }
    }
}
