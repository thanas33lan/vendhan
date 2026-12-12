package com.codewemedia.billing;

import android.content.Context;
import android.content.pm.PackageInfo;
import android.content.pm.PackageManager;
import java.io.File;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;

/**
 * App 1.50: the new version of the app, kept in this app's private cache (update/Billora-<version>.apk) from the download
 * until it is installed. A file still being downloaded ends in .part, so a half file is never offered for installing.
 * clean() removes what is installed or older: when the app starts, and straight after an update (MorningBrief, MY_PACKAGE_REPLACED).
 */
class AppUpdate {
    interface Failed { void say(String message); }

    private static volatile int percent = -1;   // 0–99 while a download runs, else -1

    private static File dir(Context ctx) { return new File(ctx.getCacheDir(), "update"); }

    /** 1.50.0 against 1.49.0 → above zero. */
    static int compare(String a, String b) {
        String[] x = (a == null ? "" : a).split("\\."), y = (b == null ? "" : b).split("\\.");
        for (int i = 0; i < Math.max(x.length, y.length); i++) {
            int d = num(x, i) - num(y, i);
            if (d != 0) return d;
        }
        return 0;
    }

    private static int num(String[] p, int i) {
        try { return i < p.length ? Integer.parseInt(p[i].replaceAll("[^0-9]", "")) : 0; } catch (NumberFormatException e) { return 0; }
    }

    private static String versionOf(File f) { return f.getName().replaceAll("^Billora-|\\.apk$", ""); }

    private static String installed(Context ctx) {
        try { return ctx.getPackageManager().getPackageInfo(ctx.getPackageName(), 0).versionName; }
        catch (PackageManager.NameNotFoundException e) { return ""; }
    }

    /** The complete download of this version (or a newer one), null when it is not on the phone. */
    static File file(Context ctx, String version) {
        File[] all = dir(ctx).listFiles();
        if (all != null) for (File f : all) if (f.getName().endsWith(".apk") && compare(versionOf(f), version) >= 0) return f;
        return null;
    }

    static int state(Context ctx, String version) {
        int p = percent;
        return p >= 0 ? p : file(ctx, version) != null ? 100 : -1;
    }

    static void clean(Context ctx) {
        File[] all = dir(ctx).listFiles();
        if (all == null) return;
        String now = installed(ctx);
        for (File f : all) {
            if (f.getName().endsWith(".apk") ? compare(versionOf(f), now) <= 0 : percent < 0) f.delete();
        }
    }

    /** Downloads in the background; a second call while one runs does nothing. */
    static synchronized void fetch(Context context, String url, String version, Failed failed) {
        if (percent >= 0) return;
        final Context ctx = context.getApplicationContext();
        percent = 0;
        new Thread(() -> {
            File part = new File(dir(ctx), "Billora.part");
            String error = null;
            try {
                if (url == null || !url.startsWith("https://")) throw new Exception("The download address is wrong.");
                if (!dir(ctx).exists()) dir(ctx).mkdirs();
                File[] old = dir(ctx).listFiles();
                if (old != null) for (File f : old) f.delete();
                HttpURLConnection con = (HttpURLConnection) new URL(url).openConnection();
                long got = 0, total;
                try {
                    con.setConnectTimeout(20000);
                    con.setReadTimeout(60000);
                    con.setInstanceFollowRedirects(true);
                    if (con.getResponseCode() != 200) throw new Exception("The download did not start (" + con.getResponseCode() + ").");
                    total = con.getContentLengthLong();
                    try (InputStream in = con.getInputStream(); OutputStream os = new FileOutputStream(part)) {
                        byte[] buf = new byte[65536];
                        for (int n; (n = in.read(buf)) > 0; ) {
                            os.write(buf, 0, n); got += n;
                            if (total > 0) percent = (int) Math.min(99, got * 100 / total);
                        }
                    }
                } finally { con.disconnect(); }
                if (total > 0 && got != total) throw new Exception("The download stopped — try again.");
                PackageInfo p = ctx.getPackageManager().getPackageArchiveInfo(part.getPath(), 0);
                if (p == null || !ctx.getPackageName().equals(p.packageName)) throw new Exception("The downloaded file is damaged — try again.");
                if (compare(p.versionName, version) < 0) throw new Exception("The new version is not there yet — try again later.");
                if (!part.renameTo(new File(dir(ctx), "Billora-" + p.versionName + ".apk"))) throw new Exception("No space to keep the download.");
            } catch (java.io.IOException e) {
                error = "The download stopped. Check the internet and try again.";
            } catch (Exception e) {
                error = e.getMessage() == null ? "The download failed." : e.getMessage();
            }
            if (error != null) part.delete();
            percent = -1;
            if (error != null) failed.say(error);
        }).start();
    }
}
