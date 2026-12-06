package com.codewemedia.billing;

import android.Manifest;
import android.app.AlarmManager;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.os.Build;
import androidx.core.app.NotificationCompat;
import androidx.core.app.NotificationManagerCompat;
import androidx.core.content.ContextCompat;
import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.text.SimpleDateFormat;
import java.util.Calendar;
import java.util.Date;
import java.util.Locale;
import org.json.JSONArray;
import org.json.JSONObject;

/**
 * App 1.30: the evening closing summary — the same way as the morning notification (MorningBrief): the web app hands
 * over {on, hour, minute, shops:[{base, token, name}]} with BilloraNative.setEveningBrief(); an alarm at that time asks
 * each shop for admin/api/mobile.php?a=closing and shows: sales and bills, money collected by cash / UPI / card,
 * expenses, dues, low stock. A day without sales or money = no notification. It also refreshes the home-screen widget.
 */
public class EveningBrief extends BroadcastReceiver {
    static final String PREFS = "evening_brief";
    static final String CHANNEL = "closing";
    static final String ACTION_FIRE = "com.codewemedia.billing.CLOSING";
    static final String EXTRA_RETRY = "retry";

    /** Saves the settings from the app and sets (or clears) the alarm. */
    static void configure(Context ctx, String json) {
        ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit().putString("cfg", json == null ? "" : json).apply();
        schedule(ctx, 0);
    }

    static JSONObject config(Context ctx) {
        try { return new JSONObject(ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getString("cfg", "{}")); }
        catch (Exception e) { return new JSONObject(); }
    }

    /** Next alarm: at hour:minute (tomorrow when that time has passed), or in 15 minutes for a retry. */
    static void schedule(Context ctx, int retry) {
        AlarmManager am = (AlarmManager) ctx.getSystemService(Context.ALARM_SERVICE);
        if (am == null) return;
        Intent it = new Intent(ctx, EveningBrief.class).setAction(ACTION_FIRE).putExtra(EXTRA_RETRY, retry);
        PendingIntent pi = PendingIntent.getBroadcast(ctx, 8, it, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        am.cancel(pi);
        JSONObject cfg = config(ctx);
        if (!cfg.optBoolean("on", false) || cfg.optJSONArray("shops") == null || cfg.optJSONArray("shops").length() == 0) return;
        long at;
        if (retry > 0) at = System.currentTimeMillis() + 15 * 60 * 1000L;
        else {
            Calendar c = Calendar.getInstance();
            c.set(Calendar.HOUR_OF_DAY, cfg.optInt("hour", 20));
            c.set(Calendar.MINUTE, cfg.optInt("minute", 0));
            c.set(Calendar.SECOND, 0);
            c.set(Calendar.MILLISECOND, 0);
            // today's time already passed, or today's brief already shown: tomorrow
            if (c.getTimeInMillis() <= System.currentTimeMillis() || today().equals(ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getString("shown", "")))
                c.add(Calendar.DAY_OF_MONTH, 1);
            at = c.getTimeInMillis();
        }
        am.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, at, pi);
    }

    static String today() { return new SimpleDateFormat("yyyy-MM-dd", Locale.US).format(new Date()); }

    static boolean allowed(Context ctx) {
        return Build.VERSION.SDK_INT < 33 || ContextCompat.checkSelfPermission(ctx, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED;
    }

    @Override
    public void onReceive(Context ctx, Intent intent) {
        String action = intent.getAction();
        if (!ACTION_FIRE.equals(action)) { schedule(ctx, 0); return; }   // phone restarted / app updated
        final int retry = intent.getIntExtra(EXTRA_RETRY, 0);
        final PendingResult pending = goAsync();
        new Thread(() -> {
            try { run(ctx, retry, false); } finally { pending.finish(); }
        }).start();
    }

    /** Asks each shop and shows the notifications, then sets the next alarm. test = "Try it now" in the app's settings:
     *  shows even an empty brief and leaves today's real one alone. */
    static void run(Context ctx, int retry, boolean test) {
        SharedPreferences sp = ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
        JSONObject cfg = config(ctx);
        JSONArray shops = cfg.optJSONArray("shops");
        if (shops == null || (!test && !cfg.optBoolean("on", false))) return;
        boolean failed = false;
        for (int i = 0; i < shops.length(); i++) {
            JSONObject s = shops.optJSONObject(i);
            if (s == null || s.optString("token").isEmpty()) continue;
            try {
                JSONObject b = fetch(s.optString("base") + "admin/api/mobile.php?a=closing", s.optString("token"));
                if (!b.optBoolean("ok", false)) continue;          // signed out / not allowed: nothing to show
                if (i == 0 && b.optJSONObject("widget") != null) BilloraWidget.store(ctx, b.optJSONObject("widget").toString());
                if (b.optBoolean("empty", true)) {                  // nothing to collect, pay or remember
                    if (test) show(ctx, 300 + i, b.optString("title", "Today's closing"), "No sales today", "No sales today", s.optString("base"));
                    continue;
                }
                JSONArray body = b.optJSONArray("body");
                StringBuilder all = new StringBuilder();
                for (int k = 0; body != null && k < body.length(); k++) { if (k > 0) all.append('\n'); all.append(body.optString(k)); }
                String first = body != null && body.length() > 0 ? body.optString(0) : "";
                show(ctx, 300 + i, b.optString("title", "Today's closing"), first, all.toString(), s.optString("base"));
            } catch (Exception e) {
                failed = true;
            }
        }
        if (test) return;
        if (failed && retry < 4) { schedule(ctx, retry + 1); return; }
        sp.edit().putString("shown", today()).apply();
        schedule(ctx, 0);
    }

    static JSONObject fetch(String url, String token) throws Exception {
        HttpURLConnection con = (HttpURLConnection) new URL(url).openConnection();
        con.setConnectTimeout(20000);
        con.setReadTimeout(30000);
        con.setRequestProperty("X-Auth-Token", token);
        con.setRequestProperty("Accept", "application/json");
        try {
            int code = con.getResponseCode();
            if (code == 401 || code == 403) return new JSONObject().put("ok", false);
            if (code != 200) throw new Exception("HTTP " + code);
            try (InputStream in = con.getInputStream(); ByteArrayOutputStream out = new ByteArrayOutputStream()) {
                byte[] buf = new byte[8192];
                for (int n; (n = in.read(buf)) > 0; ) out.write(buf, 0, n);
                return new JSONObject(out.toString("UTF-8"));
            }
        } finally { con.disconnect(); }
    }

    static void channel(Context ctx) {
        if (Build.VERSION.SDK_INT < 26) return;
        NotificationManager nm = ctx.getSystemService(NotificationManager.class);
        if (nm == null || nm.getNotificationChannel(CHANNEL) != null) return;
        NotificationChannel ch = new NotificationChannel(CHANNEL, "Evening closing summary", NotificationManager.IMPORTANCE_DEFAULT);
        ch.setDescription("Every evening: sales, money collected (cash, UPI…), expenses and dues");
        nm.createNotificationChannel(ch);
    }

    static void show(Context ctx, int id, String title, String text, String big, String base) {
        if (!allowed(ctx)) return;
        channel(ctx);
        Intent open = new Intent(ctx, MainActivity.class)
                .setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .putExtra("open", "#/home").putExtra("base", base);
        PendingIntent pi = PendingIntent.getActivity(ctx, id, open, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        NotificationCompat.Builder nb = new NotificationCompat.Builder(ctx, CHANNEL)
                .setSmallIcon(R.drawable.ic_stat_billora).setColor(PushService.BRAND).setLargeIcon(android.graphics.BitmapFactory.decodeResource(ctx.getResources(), R.drawable.notif_app_icon))
                .setContentTitle(title)
                .setContentText(text)
                .setStyle(new NotificationCompat.BigTextStyle().bigText(big))
                .setContentIntent(pi)
                .setAutoCancel(true)
                .setPriority(NotificationCompat.PRIORITY_DEFAULT);
        try { NotificationManagerCompat.from(ctx).notify(id, nb.build()); } catch (SecurityException ignored) { }
    }
}
