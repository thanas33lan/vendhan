package com.codewemedia.billing;

import android.Manifest;
import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.content.pm.ServiceInfo;
import android.location.Location;
import android.location.LocationListener;
import android.location.LocationManager;
import android.os.BatteryManager;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.IBinder;
import android.os.Looper;
import androidx.core.app.NotificationCompat;
import androidx.core.content.ContextCompat;
import org.json.JSONArray;
import org.json.JSONObject;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.text.SimpleDateFormat;
import java.util.Date;
import java.util.HashSet;
import java.util.Locale;
import java.util.Set;
import java.util.UUID;

/**
 * App 1.47 (route collection, V064): while a route user is on duty (Start Day … End Day) this keeps a notification
 * "On duty — location shared with the office" and saves where the phone is every few minutes (route_gps_min), with
 * accuracy and battery. Points wait in a queue on the phone (no signal: kept until there is one) and are uploaded to
 * the shop (API rc_gps, the login's token) in order; the shop answers duty:false when the day has ended → stop.
 * It also stops at the auto End Day time, and when the login is signed out (401).
 */
public class DutyService extends Service {
    static final String PREFS = "duty";
    static final String CHANNEL = "duty";
    static final int NOTE_ID = 7301;
    private static final int MAX_QUEUE = 3000;

    private LocationManager lm;
    private final Handler h = new Handler(Looper.getMainLooper());
    private long lastSaved = 0;
    private volatile boolean uploading = false;
    private final LocationListener listener = new LocationListener() {
        @Override public void onLocationChanged(Location l) { got(l); }
        @Override public void onStatusChanged(String p, int s, Bundle b) { }
        @Override public void onProviderEnabled(String p) { }
        @Override public void onProviderDisabled(String p) { }
    };
    private final Runnable tick = new Runnable() {
        @Override public void run() {
            if (pastEnd()) { stopDuty(); return; }
            if (System.currentTimeMillis() - lastSaved > intervalMs() * 2) {   // no fresh fix for a while: the last known one, if recent
                Location l = lastKnown();
                if (l != null && System.currentTimeMillis() - l.getTime() < intervalMs() * 2) got(l);
            }
            upload();
            h.postDelayed(this, intervalMs());
        }
    };

    static SharedPreferences prefs(Context c) { return c.getSharedPreferences(PREFS, Context.MODE_PRIVATE); }

    /** From the app (BilloraNative.dutyStart): the shop's address, the login's token, minutes between points, auto End Day "21:00". */
    static void start(Context c, String base, String token, int minutes, String end) {
        prefs(c).edit().putBoolean("on", true).putString("base", base).putString("token", token)
                .putInt("min", Math.max(1, Math.min(30, minutes))).putString("end", end == null ? "21:00" : end)
                .putString("day", new SimpleDateFormat("yyyy-MM-dd", Locale.US).format(new Date())).apply();
        Intent it = new Intent(c, DutyService.class);
        if (Build.VERSION.SDK_INT >= 26) c.startForegroundService(it); else c.startService(it);
    }

    static void stop(Context c) {
        prefs(c).edit().putBoolean("on", false).apply();
        c.stopService(new Intent(c, DutyService.class));
    }

    static boolean on(Context c) { return prefs(c).getBoolean("on", false); }

    static int queued(Context c) {
        try { return new JSONArray(prefs(c).getString("q", "[]")).length(); } catch (Exception e) { return 0; }
    }

    static boolean allowed(Context c) {
        return ContextCompat.checkSelfPermission(c, Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED;
    }

    private long intervalMs() { return prefs(this).getInt("min", 2) * 60000L; }

    @Override public IBinder onBind(Intent i) { return null; }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        if (!on(this) || !allowed(this)) { stopSelf(); return START_NOT_STICKY; }
        Notification n = note();
        try {
            if (Build.VERSION.SDK_INT >= 29) startForeground(NOTE_ID, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION);
            else startForeground(NOTE_ID, n);
        } catch (Exception e) { stopSelf(); return START_NOT_STICKY; }
        listen();
        h.removeCallbacks(tick);
        h.postDelayed(tick, 15000);
        return START_STICKY;   // Android restarts it if it had to close it; on(…) says whether duty is still on
    }

    @Override
    public void onDestroy() {
        h.removeCallbacks(tick);
        try { if (lm != null) lm.removeUpdates(listener); } catch (Exception ignored) { }
        super.onDestroy();
    }

    private Notification note() {
        if (Build.VERSION.SDK_INT >= 26) {
            NotificationManager nm = getSystemService(NotificationManager.class);
            if (nm != null && nm.getNotificationChannel(CHANNEL) == null) {
                NotificationChannel ch = new NotificationChannel(CHANNEL, "On duty (route collection)", NotificationManager.IMPORTANCE_LOW);
                ch.setDescription("Shown while your day is started: your location is shared with the office");
                nm.createNotificationChannel(ch);
            }
        }
        Intent it = new Intent(this, MainActivity.class).setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP).putExtra("open", "#/home");
        PendingIntent pi = PendingIntent.getActivity(this, NOTE_ID, it, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        return PushService.brand(this, new NotificationCompat.Builder(this, CHANNEL))
                .setContentTitle("On duty")
                .setContentText("Location shared with the office until End Day")
                .setOngoing(true).setOnlyAlertOnce(true).setContentIntent(pi)
                .setPriority(NotificationCompat.PRIORITY_LOW).build();
    }

    private void listen() {
        lm = (LocationManager) getSystemService(LOCATION_SERVICE);
        if (lm == null) return;
        try {
            lm.removeUpdates(listener);
            long every = Math.max(30000L, intervalMs() / 2);
            if (lm.isProviderEnabled(LocationManager.GPS_PROVIDER)) lm.requestLocationUpdates(LocationManager.GPS_PROVIDER, every, 0, listener, Looper.getMainLooper());
            if (lm.isProviderEnabled(LocationManager.NETWORK_PROVIDER)) lm.requestLocationUpdates(LocationManager.NETWORK_PROVIDER, every, 0, listener, Looper.getMainLooper());
        } catch (SecurityException ignored) { }
    }

    private Location lastKnown() {
        if (lm == null) return null;
        Location best = null;
        try {
            for (String p : new String[]{LocationManager.GPS_PROVIDER, LocationManager.NETWORK_PROVIDER}) {
                Location l = lm.getLastKnownLocation(p);
                if (l != null && (best == null || l.getTime() > best.getTime())) best = l;
            }
        } catch (SecurityException ignored) { }
        return best;
    }

    /** A fix: saved when the interval has passed (a better-accuracy fix within the same minute replaces nothing). */
    private void got(Location l) {
        long now = System.currentTimeMillis();
        if (now - lastSaved < intervalMs() - 20000) return;
        lastSaved = now;
        try {
            JSONObject p = new JSONObject()
                    .put("uuid", "g-" + UUID.randomUUID().toString().substring(0, 30))
                    .put("at", new SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US).format(new Date(l.getTime() > 0 && Math.abs(now - l.getTime()) < 600000 ? l.getTime() : now)))
                    .put("lat", l.getLatitude()).put("lng", l.getLongitude())
                    .put("acc", l.hasAccuracy() ? Math.round(l.getAccuracy()) : JSONObject.NULL)
                    .put("bat", battery());
            synchronized (DutyService.class) {
                JSONArray q = new JSONArray(prefs(this).getString("q", "[]"));
                q.put(p);
                while (q.length() > MAX_QUEUE) q.remove(0);
                prefs(this).edit().putString("q", q.toString()).apply();
            }
        } catch (Exception ignored) { }
        upload();
    }

    private int battery() {
        try { BatteryManager bm = (BatteryManager) getSystemService(BATTERY_SERVICE); return bm == null ? -1 : bm.getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY); }
        catch (Exception e) { return -1; }
    }

    private boolean pastEnd() {
        SharedPreferences p = prefs(this);
        String today = new SimpleDateFormat("yyyy-MM-dd", Locale.US).format(new Date());
        if (!today.equals(p.getString("day", today))) return true;   // a new day: Start Day again
        String now = new SimpleDateFormat("HH:mm", Locale.US).format(new Date());
        return now.compareTo(p.getString("end", "21:00")) >= 0;
    }

    private void stopDuty() {
        upload();
        prefs(this).edit().putBoolean("on", false).apply();
        h.postDelayed(() -> { stopForeground(true); stopSelf(); }, 8000);   // let the last upload go
    }

    /** Sends the queue (oldest first, 200 at a time); what the shop saved (or already had) leaves the queue. */
    private void upload() {
        if (uploading) return;
        uploading = true;
        new Thread(() -> {
            try {
                for (int round = 0; round < 15; round++) {
                    SharedPreferences p = prefs(this);
                    JSONArray q = new JSONArray(p.getString("q", "[]"));
                    if (q.length() == 0) break;
                    JSONArray batch = new JSONArray();
                    for (int i = 0; i < Math.min(200, q.length()); i++) batch.put(q.get(i));
                    HttpURLConnection con = (HttpURLConnection) new URL(p.getString("base", "") + "admin/api/mobile.php?a=rc_gps").openConnection();
                    con.setConnectTimeout(15000); con.setReadTimeout(20000);
                    con.setRequestMethod("POST"); con.setDoOutput(true);
                    con.setRequestProperty("Content-Type", "application/json");
                    con.setRequestProperty("Accept", "application/json");
                    con.setRequestProperty("X-Auth-Token", p.getString("token", ""));
                    try (OutputStream o = con.getOutputStream()) { o.write(new JSONObject().put("points", batch).toString().getBytes(StandardCharsets.UTF_8)); }
                    int code = con.getResponseCode();
                    if (code == 401) { h.post(this::stopDuty); break; }
                    if (code != 200) break;
                    String body;
                    try (InputStream in = con.getInputStream(); java.io.ByteArrayOutputStream bo = new java.io.ByteArrayOutputStream()) {
                        byte[] buf = new byte[8192];
                        for (int n; (n = in.read(buf)) > 0; ) bo.write(buf, 0, n);
                        body = bo.toString("UTF-8");
                    }
                    con.disconnect();
                    JSONObject r = new JSONObject(body);
                    if (!r.optBoolean("ok")) break;
                    Set<String> sent = new HashSet<>();
                    for (int i = 0; i < batch.length(); i++) sent.add(batch.getJSONObject(i).optString("uuid"));
                    synchronized (DutyService.class) {
                        JSONArray now = new JSONArray(prefs(this).getString("q", "[]")), keep = new JSONArray();
                        for (int i = 0; i < now.length(); i++) if (!sent.contains(now.getJSONObject(i).optString("uuid"))) keep.put(now.get(i));
                        prefs(this).edit().putString("q", keep.toString()).apply();
                    }
                    if (r.has("duty") && !r.optBoolean("duty", true)) { h.post(this::stopDuty); break; }
                }
            } catch (Exception ignored) { /* no signal: the queue waits */ }
            finally { uploading = false; }
        }).start();
    }
}
