package com.codewemedia.billing;

import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.os.Build;
import androidx.core.app.NotificationCompat;
import androidx.core.app.NotificationManagerCompat;
import com.google.firebase.messaging.FirebaseMessaging;
import com.google.firebase.messaging.FirebaseMessagingService;
import com.google.firebase.messaging.RemoteMessage;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.util.Map;

/**
 * App 1.28: phone notifications through Firebase. The shop's website (includes/app_messages.php) sends DATA messages
 * {type: note|update, id, title, body, open, base}; this shows them, and a tap opens the app on that message
 * (MainActivity → window.openFromNotice, the same way as the morning summary).
 * The phone's push address (token) is kept here and handed to the app (BilloraNative.pushToken), which tells every
 * shop it is signed in to (API push_register).
 */
public class PushService extends FirebaseMessagingService {
    static final String CHANNEL = "messages";
    static final String CHANNEL_UPDATE = "updates";
    private static final String PREFS = "push";

    @Override
    public void onNewToken(String token) { save(this, token); }

    @Override
    public void onMessageReceived(RemoteMessage msg) {
        Map<String, String> d = msg.getData();
        String title = d.get("title"), body = d.get("body");
        if ((title == null || title.isEmpty()) && msg.getNotification() != null) { title = msg.getNotification().getTitle(); body = msg.getNotification().getBody(); }
        if (title == null || title.isEmpty()) return;
        String type = d.get("type") == null ? "note" : d.get("type");
        int id;
        try { id = 50000 + (int) (Long.parseLong(d.get("id") == null ? "0" : d.get("id")) % 100000); } catch (Exception e) { id = (int) (System.currentTimeMillis() % 100000); }
        show(this, id, "update".equals(type), title, body == null ? "" : body, d.get("open") == null ? "#/notes" : d.get("open"), d.get("base") == null ? "" : d.get("base"),
             picture(d.get("image")));
        // the open app updates its bell at once
        Intent ping = new Intent("com.codewemedia.billing.PUSH").setPackage(getPackageName());
        sendBroadcast(ping);
    }

    private static Bitmap appIcon;
    static final int BRAND = 0xFF1D4ED8;   // Billora blue: tints the small icon and the app name

    /**
     * App 1.28.2: every Billora notification (messages, morning summary, reminders) shows the Billora app icon in full
     * colour beside the text, and the "</>" of the logo in the status bar (Android draws that one in a single colour).
     */
    static NotificationCompat.Builder brand(Context ctx, NotificationCompat.Builder b) {
        if (appIcon == null) { try { appIcon = BitmapFactory.decodeResource(ctx.getResources(), R.drawable.notif_app_icon); } catch (Exception ignored) { } }
        b.setSmallIcon(R.drawable.ic_stat_billora).setColor(BRAND);
        if (appIcon != null) b.setLargeIcon(appIcon);
        return b;
    }

    static void channels(Context ctx) {
        if (Build.VERSION.SDK_INT < 26) return;
        NotificationManager nm = ctx.getSystemService(NotificationManager.class);
        if (nm == null) return;
        if (nm.getNotificationChannel(CHANNEL) == null) {
            NotificationChannel ch = new NotificationChannel(CHANNEL, "Messages", NotificationManager.IMPORTANCE_HIGH);
            ch.setDescription("Messages from your shop's admin and from Billora");
            nm.createNotificationChannel(ch);
        }
        if (nm.getNotificationChannel(CHANNEL_UPDATE) == null) {
            NotificationChannel ch = new NotificationChannel(CHANNEL_UPDATE, "App updates", NotificationManager.IMPORTANCE_DEFAULT);
            ch.setDescription("A new version of Billora is ready");
            nm.createNotificationChannel(ch);
        }
    }

    /** App 1.28.2: the message's picture (its photo, or the Billora banner for an update) — null when none or it does not load in time. */
    static Bitmap picture(String url) {
        if (url == null || !url.startsWith("https://")) return null;
        HttpURLConnection con = null;
        try {
            con = (HttpURLConnection) new URL(url).openConnection();
            con.setConnectTimeout(6000); con.setReadTimeout(8000); con.setInstanceFollowRedirects(true);
            if (con.getResponseCode() != 200) return null;
            byte[] data;
            try (InputStream in = con.getInputStream(); java.io.ByteArrayOutputStream bo = new java.io.ByteArrayOutputStream()) {   // (readAllBytes is Android 13+)
                byte[] buf = new byte[32768];
                for (int n; (n = in.read(buf)) > 0; ) { bo.write(buf, 0, n); if (bo.size() > 12 * 1024 * 1024) return null; }
                data = bo.toByteArray();
            }
            BitmapFactory.Options o = new BitmapFactory.Options();
            o.inJustDecodeBounds = true;
            BitmapFactory.decodeByteArray(data, 0, data.length, o);
            int sample = 1;
            while (o.outWidth / (sample * 2) >= 1000) sample *= 2;   // a notification picture needs ~1000 px at most
            o = new BitmapFactory.Options(); o.inSampleSize = sample;
            return BitmapFactory.decodeByteArray(data, 0, data.length, o);
        } catch (Throwable e) { return null; }
        finally { if (con != null) con.disconnect(); }
    }

    static void show(Context ctx, int id, boolean update, String title, String text, String open, String base) { show(ctx, id, update, title, text, open, base, null); }

    static void show(Context ctx, int id, boolean update, String title, String text, String open, String base, Bitmap pic) {
        if (!MorningBrief.allowed(ctx)) return;
        channels(ctx);
        Intent it = new Intent(ctx, MainActivity.class)
                .setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .putExtra("open", open).putExtra("base", base);
        PendingIntent pi = PendingIntent.getActivity(ctx, id, it, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        NotificationCompat.Builder nb = brand(ctx, new NotificationCompat.Builder(ctx, update ? CHANNEL_UPDATE : CHANNEL))
                .setContentTitle(title)
                .setContentText(text)
                .setStyle(pic != null ? new NotificationCompat.BigPictureStyle().bigPicture(pic).bigLargeIcon((Bitmap) null).setSummaryText(text)
                                      : new NotificationCompat.BigTextStyle().bigText(text))
                .setContentIntent(pi)
                .setAutoCancel(true)
                .setPriority(update ? NotificationCompat.PRIORITY_DEFAULT : NotificationCompat.PRIORITY_HIGH);
        try { NotificationManagerCompat.from(ctx).notify(id, nb.build()); } catch (SecurityException ignored) { }
    }

    static void save(Context ctx, String token) {
        ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit().putString("token", token == null ? "" : token).apply();
    }

    /** The push address known so far ("" until Firebase gives one); asks Firebase for it in the background. */
    static String token(Context ctx) {
        SharedPreferences p = ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
        try {
            FirebaseMessaging.getInstance().getToken().addOnSuccessListener(t -> { if (t != null) save(ctx, t); });
        } catch (Exception ignored) { /* Firebase not set up in this build */ }
        return p.getString("token", "");
    }
}
