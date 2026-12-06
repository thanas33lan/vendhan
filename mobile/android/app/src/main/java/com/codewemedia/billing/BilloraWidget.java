package com.codewemedia.billing;

import android.app.PendingIntent;
import android.appwidget.AppWidgetManager;
import android.appwidget.AppWidgetProvider;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.widget.RemoteViews;
import java.text.NumberFormat;
import java.util.Locale;
import org.json.JSONObject;

/**
 * App 1.30: the home-screen widget — today's sales, bills, money collected and what customers owe, for the shop open in
 * the app. The app hands over the figures whenever Home loads (BilloraNative.setWidget(data, {base, token})); the widget
 * also asks the shop itself every 30 minutes (admin/api/mobile.php?a=closing) and the evening summary refreshes it.
 * Tapping it opens the app (the app lock still asks for the fingerprint / PIN).
 */
public class BilloraWidget extends AppWidgetProvider {
    static final String PREFS = "widget";

    /** From the app: the figures (JSON) and, when given, the shop to ask later. */
    static void save(Context ctx, String data, String cfg) {
        SharedPreferences.Editor ed = ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit();
        if (data != null && !data.isEmpty()) ed.putString("data", data);
        if (cfg != null) ed.putString("cfg", cfg);
        ed.apply();
        refreshAll(ctx);
    }

    /** New figures only (from a fetch). */
    static void store(Context ctx, String data) { save(ctx, data, null); }

    static void refreshAll(Context ctx) {
        AppWidgetManager m = AppWidgetManager.getInstance(ctx);
        int[] ids = m.getAppWidgetIds(new ComponentName(ctx, BilloraWidget.class));
        for (int id : ids) m.updateAppWidget(id, views(ctx));
    }

    static String inr(double v) {
        NumberFormat f = NumberFormat.getIntegerInstance(new Locale("en", "IN"));
        return "₹" + f.format(Math.round(v));
    }

    static RemoteViews views(Context ctx) {
        RemoteViews rv = new RemoteViews(ctx.getPackageName(), R.layout.widget_today);
        JSONObject d;
        try { d = new JSONObject(ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getString("data", "{}")); } catch (Exception e) { d = new JSONObject(); }
        if (d.has("sales")) {
            rv.setTextViewText(R.id.w_shop, d.optString("shop", "Billora"));
            rv.setTextViewText(R.id.w_sales, inr(d.optDouble("sales", 0)));
            int bills = d.optInt("bills", 0);
            rv.setTextViewText(R.id.w_bills, bills + (bills == 1 ? " bill today" : " bills today") + (d.optDouble("collected", 0) > 0 ? " · collected " + inr(d.optDouble("collected", 0)) : ""));
            rv.setTextViewText(R.id.w_dues, d.isNull("dues") ? "" : "To collect " + inr(d.optDouble("dues", 0)));
            rv.setTextViewText(R.id.w_at, "Updated " + d.optString("at", ""));
        } else {
            rv.setTextViewText(R.id.w_shop, "Billora");
            rv.setTextViewText(R.id.w_sales, "—");
            rv.setTextViewText(R.id.w_bills, "Open Billora once to show today's sales");
            rv.setTextViewText(R.id.w_dues, "");
            rv.setTextViewText(R.id.w_at, "");
        }
        Intent open = new Intent(ctx, MainActivity.class).setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP).putExtra("open", "#/home");
        rv.setOnClickPendingIntent(R.id.w_root, PendingIntent.getActivity(ctx, 900, open, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE));
        return rv;
    }

    @Override
    public void onUpdate(Context ctx, AppWidgetManager m, int[] ids) {
        for (int id : ids) m.updateAppWidget(id, views(ctx));
        final PendingResult pending = goAsync();
        new Thread(() -> {   // fresh figures from the shop (every 30 minutes, and when the widget is added)
            try {
                JSONObject cfg = new JSONObject(ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getString("cfg", "{}"));
                if (!cfg.optString("token").isEmpty()) {
                    JSONObject b = EveningBrief.fetch(cfg.optString("base") + "admin/api/mobile.php?a=closing", cfg.optString("token"));
                    if (b.optBoolean("ok", false) && b.optJSONObject("widget") != null) store(ctx, b.optJSONObject("widget").toString());
                }
            } catch (Exception ignored) { /* no internet: the last figures stay */ }
            finally { pending.finish(); }
        }).start();
    }
}
