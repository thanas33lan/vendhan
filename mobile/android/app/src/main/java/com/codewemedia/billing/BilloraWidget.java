package com.codewemedia.billing;

import android.app.PendingIntent;
import android.appwidget.AppWidgetManager;
import android.appwidget.AppWidgetProvider;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.graphics.Bitmap;
import android.graphics.Canvas;
import android.graphics.LinearGradient;
import android.graphics.Paint;
import android.graphics.RectF;
import android.graphics.Shader;
import android.graphics.Typeface;
import android.os.Bundle;
import android.view.View;
import android.widget.RemoteViews;
import java.text.NumberFormat;
import java.util.Locale;
import org.json.JSONArray;
import org.json.JSONObject;

/**
 * The home-screen widget (app 1.30, redesigned in 1.31): today's figure, a 7-day bar chart with Sales / Collected /
 * Purchases chips, today's reminders (orange strip, red when one is overdue) and + Bill / + Reminder buttons.
 * The app hands over the figures whenever Home loads (BilloraNative.setWidget(data, {base, token})); the widget also asks
 * the shop itself every 30 minutes (admin/api/mobile.php?a=closing) and the evening summary refreshes it.
 * Tapping opens the app (the app lock still asks for the fingerprint / PIN).
 */
public class BilloraWidget extends AppWidgetProvider {
    static final String PREFS = "widget";
    static final String ACT_MODE = "com.codewemedia.billing.WIDGET_MODE";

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
        for (int id : ids) m.updateAppWidget(id, views(ctx, m, id));
    }

    static String inr(double v) {
        NumberFormat f = NumberFormat.getIntegerInstance(new Locale("en", "IN"));
        return "₹" + f.format(Math.round(v));
    }

    /** ₹1.2L / ₹45.6k / ₹950 — for the chart's top label */
    static String shortInr(double v) {
        if (v >= 100000) return "₹" + String.format(Locale.US, "%.1fL", v / 100000);
        if (v >= 1000) return "₹" + String.format(Locale.US, "%.1fk", v / 1000);
        return inr(v);
    }

    static PendingIntent openApp(Context ctx, int req, String hash) {
        Intent it = new Intent(ctx, MainActivity.class).setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP).putExtra("open", hash);
        return PendingIntent.getActivity(ctx, req, it, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
    }

    static PendingIntent modeIntent(Context ctx, String mode, int req) {
        Intent it = new Intent(ctx, BilloraWidget.class).setAction(ACT_MODE).putExtra("mode", mode);
        return PendingIntent.getBroadcast(ctx, req, it, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
    }

    static RemoteViews views(Context ctx, AppWidgetManager m, int id) {
        RemoteViews rv = new RemoteViews(ctx.getPackageName(), R.layout.widget_today);
        SharedPreferences p = ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
        String mode = p.getString("mode", "s");
        JSONObject d;
        try { d = new JSONObject(p.getString("data", "{}")); } catch (Exception e) { d = new JSONObject(); }
        boolean has = d.has("sales");
        JSONArray days = d.optJSONArray("days");
        boolean purch = d.optBoolean("purch", false);
        if ("p".equals(mode) && !purch) mode = "s";

        rv.setTextViewText(R.id.w_shop, has ? d.optString("shop", "Billora") : "Billora");
        rv.setTextViewText(R.id.w_at, has ? "Updated " + d.optString("at", "") : "");

        // the big figure follows the chip: today's sales / collected / purchases
        double todayV = 0, week = 0;
        String key = "c".equals(mode) ? "c" : "p".equals(mode) ? "p" : "s";
        if (days != null) for (int i = 0; i < days.length(); i++) { double v = days.optJSONObject(i).optDouble(key, 0); week += v; if (i == days.length() - 1) todayV = v; }
        if (!has) {
            rv.setTextViewText(R.id.w_label, "Today's sales");
            rv.setTextViewText(R.id.w_sales, "—");
            rv.setTextViewText(R.id.w_bills, "Open Billora once\nto fill this in");
        } else if ("s".equals(mode) || days == null) {
            rv.setTextViewText(R.id.w_label, "Today's sales");
            rv.setTextViewText(R.id.w_sales, inr(d.optDouble("sales", 0)));
            int bills = d.optInt("bills", 0);
            rv.setTextViewText(R.id.w_bills, bills + (bills == 1 ? " bill" : " bills") + (d.isNull("dues") ? "" : "\nTo collect " + inr(d.optDouble("dues", 0))));
        } else if ("c".equals(mode)) {
            rv.setTextViewText(R.id.w_label, "Collected today");
            rv.setTextViewText(R.id.w_sales, inr(todayV));
            rv.setTextViewText(R.id.w_bills, "cash · UPI · card" + (d.isNull("dues") ? "" : "\nTo collect " + inr(d.optDouble("dues", 0))));
        } else {
            rv.setTextViewText(R.id.w_label, "Purchases today");
            rv.setTextViewText(R.id.w_sales, inr(todayV));
            rv.setTextViewText(R.id.w_bills, "from suppliers");
        }
        rv.setTextViewText(R.id.w_week, days != null ? "7 days " + shortInr(week) : "");

        // chips
        int[] chip = {R.id.w_m_s, R.id.w_m_c, R.id.w_m_p};
        String[] cm = {"s", "c", "p"};
        for (int i = 0; i < 3; i++) {
            boolean on = cm[i].equals(mode);
            rv.setInt(chip[i], "setBackgroundResource", on ? R.drawable.wchip_on : R.drawable.wchip_off);
            rv.setTextColor(chip[i], on ? 0xFF1E3A8A : 0xFFFFFFFF);
            rv.setOnClickPendingIntent(chip[i], modeIntent(ctx, cm[i], 910 + i));
        }
        rv.setViewVisibility(R.id.w_m_p, purch ? View.VISIBLE : View.GONE);

        // chart, drawn at the widget's own size so text stays sharp
        float dens = ctx.getResources().getDisplayMetrics().density;
        int wDp = 300, hDp = 90;
        if (m != null && id != 0) {
            Bundle o = m.getAppWidgetOptions(id);
            int mw = o.getInt(AppWidgetManager.OPTION_APPWIDGET_MIN_WIDTH, 0), mh = o.getInt(AppWidgetManager.OPTION_APPWIDGET_MAX_HEIGHT, 0);
            if (mw > 0) wDp = mw - 28;
            if (mh > 0) hDp = Math.max(56, Math.min(160, mh - 205));
        }
        rv.setImageViewBitmap(R.id.w_chart, chart(days, key, Math.round(wDp * dens), Math.round(hDp * dens), dens));

        // reminders
        JSONObject rem = d.optJSONObject("rem");
        if (rem == null) {
            rv.setViewVisibility(R.id.w_rem, has ? View.GONE : View.VISIBLE);
            rv.setTextViewText(R.id.w_rem_h, "🔔 Reminders");
            rv.setTextViewText(R.id.w_rem_1, has ? "" : "Cheques, payments and to-dos show here");
            rv.setTextViewText(R.id.w_rem_2, "");
        } else {
            rv.setViewVisibility(R.id.w_rem, View.VISIBLE);
            int n = rem.optInt("n", 0), late = rem.optInt("late", 0);
            rv.setInt(R.id.w_rem, "setBackgroundResource", late > 0 ? R.drawable.wrem_late : R.drawable.wrem_bg);
            rv.setTextViewText(R.id.w_rem_h, n == 0 ? "🔔 No reminders today 🎉" : "🔔 " + n + (n == 1 ? " reminder" : " reminders") + (late > 0 ? " · " + late + " overdue" : " today"));
            JSONArray it = rem.optJSONArray("items");
            int[] line = {R.id.w_rem_1, R.id.w_rem_2};
            for (int i = 0; i < 2; i++) {
                JSONObject r = it != null && i < it.length() ? it.optJSONObject(i) : null;
                rv.setTextViewText(line[i], r == null ? "" : (r.optBoolean("late") ? "⚠ " : "• ") + r.optString("t") + "  ·  " + r.optString("w"));
                rv.setViewVisibility(line[i], r == null ? View.GONE : View.VISIBLE);
            }
            rv.setOnClickPendingIntent(R.id.w_rem, openApp(ctx, 903, "#/reminders"));
        }

        rv.setOnClickPendingIntent(R.id.w_root, openApp(ctx, 900, "#/home"));
        rv.setOnClickPendingIntent(R.id.w_chart, openApp(ctx, 904, "#/home"));
        rv.setOnClickPendingIntent(R.id.w_b_bill, openApp(ctx, 901, "#/bill/gst"));
        rv.setOnClickPendingIntent(R.id.w_b_rem, openApp(ctx, 902, "#/reminders/new"));
        return rv;
    }

    /** 7 rounded bars (today brightest, with its value on top), day letters under them, a faint baseline. */
    static Bitmap chart(JSONArray days, String key, int w, int h, float dens) {
        w = Math.max(w, 100); h = Math.max(h, 50);
        Bitmap bm = Bitmap.createBitmap(w, h, Bitmap.Config.ARGB_8888);
        Canvas c = new Canvas(bm);
        int n = days == null ? 7 : Math.max(1, days.length());
        double max = 0;
        for (int i = 0; days != null && i < days.length(); i++) max = Math.max(max, days.optJSONObject(i).optDouble(key, 0));
        float labelH = 14 * dens, topH = 14 * dens, base = h - labelH, avail = base - topH;
        float slot = (float) w / n, bw = Math.min(slot * 0.56f, 34 * dens), r = Math.min(bw / 2, 7 * dens);
        int top = "c".equals(key) ? 0xFF34D399 : "p".equals(key) ? 0xFFFBBF24 : 0xFF60A5FA;
        int bot = "c".equals(key) ? 0xFF059669 : "p".equals(key) ? 0xFFD97706 : 0xFF2563EB;

        Paint line = new Paint(Paint.ANTI_ALIAS_FLAG); line.setColor(0x33FFFFFF); line.setStrokeWidth(dens);
        c.drawLine(0, base, w, base, line);
        Paint txt = new Paint(Paint.ANTI_ALIAS_FLAG); txt.setTextAlign(Paint.Align.CENTER); txt.setTextSize(10 * dens);
        Paint bar = new Paint(Paint.ANTI_ALIAS_FLAG);
        for (int i = 0; i < n; i++) {
            JSONObject o = days == null ? null : days.optJSONObject(i);
            double v = o == null ? 0 : o.optDouble(key, 0);
            boolean today = i == n - 1;
            float cx = slot * i + slot / 2;
            float bh = max > 0 ? (float) (v / max) * avail : 0;
            if (v > 0) bh = Math.max(bh, 3 * dens);
            RectF rr = new RectF(cx - bw / 2, base - bh, cx + bw / 2, base);
            if (bh > 0) {
                bar.setShader(new LinearGradient(0, rr.top, 0, base, top, bot, Shader.TileMode.CLAMP));
                bar.setAlpha(today ? 255 : 150);
                c.drawRoundRect(rr, r, r, bar);
                c.drawRect(rr.left, Math.max(rr.top, base - r), rr.right, base, bar);   // square bottom
            } else {
                Paint dot = new Paint(Paint.ANTI_ALIAS_FLAG); dot.setColor(0x40FFFFFF);
                c.drawCircle(cx, base - 2 * dens, 2 * dens, dot);
            }
            if (today && v > 0) {
                txt.setColor(0xFFFFFFFF); txt.setTypeface(Typeface.DEFAULT_BOLD);
                c.drawText(shortInr(v), cx, Math.max(topH - 3 * dens, base - bh - 4 * dens), txt);
            }
            txt.setTypeface(today ? Typeface.DEFAULT_BOLD : Typeface.DEFAULT);
            txt.setColor(today ? 0xFFFFFFFF : 0x99FFFFFF);
            String lb = o == null ? "" : o.optString("d", "");
            c.drawText(today ? "Today" : (lb.length() > 3 ? lb.substring(0, 3) : lb), cx, h - 3 * dens, txt);
        }
        if (max <= 0) {
            txt.setColor(0x99FFFFFF); txt.setTypeface(Typeface.DEFAULT); txt.setTextSize(11 * dens);
            c.drawText(days == null ? "Open Billora to load the chart" : "Nothing in the last 7 days yet", w / 2f, base / 2 + 4 * dens, txt);
        }
        return bm;
    }

    @Override
    public void onReceive(Context ctx, Intent intent) {
        if (ACT_MODE.equals(intent.getAction())) {   // a chip was tapped: Sales / Collected / Purchases
            ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit().putString("mode", intent.getStringExtra("mode")).apply();
            refreshAll(ctx);
            return;
        }
        super.onReceive(ctx, intent);
    }

    @Override
    public void onAppWidgetOptionsChanged(Context ctx, AppWidgetManager m, int id, Bundle newOptions) {
        m.updateAppWidget(id, views(ctx, m, id));   // resized: redraw the chart at the new size
    }

    @Override
    public void onUpdate(Context ctx, AppWidgetManager m, int[] ids) {
        for (int id : ids) m.updateAppWidget(id, views(ctx, m, id));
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
