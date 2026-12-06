package com.codewemedia.billing;

import android.app.AlarmManager;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.os.Build;
import androidx.core.app.NotificationCompat;
import androidx.core.app.NotificationManagerCompat;
import java.util.Iterator;
import org.json.JSONArray;
import org.json.JSONObject;

/**
 * Reminders with a time (a customer's due date, a cheque …): the phone rings at that time. The web app hands over each
 * shop's upcoming timed reminders with BilloraNative.setAlarms(base, json) — [{id, at (ms), title, text, open}] — when
 * it starts, opens Reminders or saves one. They are kept in private preferences and set as alarms; after a restart
 * of the phone or an update of the app they are set again. Tapping the notification opens that customer (or Reminders).
 */
public class ReminderAlarm extends BroadcastReceiver {
    static final String PREFS = "timed_reminders";
    static final String CHANNEL = "reminders";
    static final String ACTION_RING = "com.codewemedia.billing.REMINDER";

    /** Replaces one shop's timed reminders and sets the alarms again. */
    static synchronized void set(Context ctx, String base, String json) {
        SharedPreferences sp = ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
        JSONObject all;
        try { all = new JSONObject(sp.getString("all", "{}")); } catch (Exception e) { all = new JSONObject(); }
        cancelAll(ctx, all);
        try { all.put(base == null ? "" : base, new JSONArray(json == null || json.isEmpty() ? "[]" : json)); } catch (Exception ignored) { }
        sp.edit().putString("all", all.toString()).apply();
        scheduleAll(ctx, all);
    }

    static int code(String base, int id) { return 50000 + Math.abs((base + "#" + id).hashCode() % 1000000); }

    static PendingIntent pending(Context ctx, String base, JSONObject r) {
        Intent it = new Intent(ctx, ReminderAlarm.class).setAction(ACTION_RING)
                .putExtra("base", base).putExtra("id", r.optInt("id"))
                .putExtra("title", r.optString("title", "Reminder")).putExtra("text", r.optString("text", ""))
                .putExtra("open", r.optString("open", "#/reminders"));
        return PendingIntent.getBroadcast(ctx, code(base, r.optInt("id")), it, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
    }

    static void cancelAll(Context ctx, JSONObject all) {
        AlarmManager am = (AlarmManager) ctx.getSystemService(Context.ALARM_SERVICE);
        if (am == null) return;
        for (Iterator<String> k = all.keys(); k.hasNext(); ) {
            String base = k.next();
            JSONArray list = all.optJSONArray(base);
            for (int i = 0; list != null && i < list.length(); i++) { JSONObject r = list.optJSONObject(i); if (r != null) am.cancel(pending(ctx, base, r)); }
        }
    }

    static void scheduleAll(Context ctx, JSONObject all) {
        AlarmManager am = (AlarmManager) ctx.getSystemService(Context.ALARM_SERVICE);
        if (am == null) return;
        long now = System.currentTimeMillis();
        for (Iterator<String> k = all.keys(); k.hasNext(); ) {
            String base = k.next();
            JSONArray list = all.optJSONArray(base);
            for (int i = 0; list != null && i < list.length(); i++) {
                JSONObject r = list.optJSONObject(i);
                if (r == null || r.optLong("at") <= now) continue;
                PendingIntent pi = pending(ctx, base, r);
                try {
                    if (Build.VERSION.SDK_INT >= 31 && !am.canScheduleExactAlarms()) am.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, r.optLong("at"), pi);
                    else am.setExactAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, r.optLong("at"), pi);
                } catch (SecurityException e) {
                    am.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, r.optLong("at"), pi);
                }
            }
        }
    }

    @Override
    public void onReceive(Context ctx, Intent intent) {
        if (!ACTION_RING.equals(intent.getAction())) {   // phone restarted / app updated: set the alarms again
            try { scheduleAll(ctx, new JSONObject(ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getString("all", "{}"))); } catch (Exception ignored) { }
            return;
        }
        if (!MorningBrief.allowed(ctx)) return;
        if (Build.VERSION.SDK_INT >= 26) {
            NotificationManager nm = ctx.getSystemService(NotificationManager.class);
            if (nm != null && nm.getNotificationChannel(CHANNEL) == null) {
                NotificationChannel ch = new NotificationChannel(CHANNEL, "Reminders at a time", NotificationManager.IMPORTANCE_HIGH);
                ch.setDescription("Due dates and to-dos you gave a time");
                nm.createNotificationChannel(ch);
            }
        }
        String base = intent.getStringExtra("base");
        int id = intent.getIntExtra("id", 0);
        Intent open = new Intent(ctx, MainActivity.class)
                .setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .putExtra("open", intent.getStringExtra("open")).putExtra("base", base);
        PendingIntent pi = PendingIntent.getActivity(ctx, code(base, id), open, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        NotificationCompat.Builder nb = new NotificationCompat.Builder(ctx, CHANNEL)
                .setSmallIcon(R.drawable.ic_stat_billora).setColor(PushService.BRAND).setLargeIcon(android.graphics.BitmapFactory.decodeResource(ctx.getResources(), R.drawable.notif_app_icon))
                .setContentTitle(intent.getStringExtra("title"))
                .setContentText(intent.getStringExtra("text"))
                .setStyle(new NotificationCompat.BigTextStyle().bigText(intent.getStringExtra("title") + "\n" + intent.getStringExtra("text")))
                .setContentIntent(pi)
                .setAutoCancel(true)
                .setCategory(NotificationCompat.CATEGORY_REMINDER)
                .setPriority(NotificationCompat.PRIORITY_HIGH);
        try { NotificationManagerCompat.from(ctx).notify(code(base, id), nb.build()); } catch (SecurityException ignored) { }
    }
}
