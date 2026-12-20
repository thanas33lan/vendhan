package com.codewemedia.billing;

import android.app.PendingIntent;
import android.appwidget.AppWidgetManager;
import android.appwidget.AppWidgetProvider;
import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.os.Build;
import android.widget.RemoteViews;
import android.widget.Toast;

/**
 * App 1.69.2: a calculator on the home screen. Every key works there, the app does not open; a tap on the result copies it.
 * The sums are in CalcText. It holds only what is typed: nothing of the shop, no internet.
 */
public class CalcWidget extends AppWidgetProvider {
    static final String ACT_KEY = "com.codewemedia.billing.CALC_KEY";
    static final String PREFS = "calc_widget";
    private static final int[] IDS = {R.id.k0, R.id.k1, R.id.k2, R.id.k3, R.id.k4, R.id.k5, R.id.k6, R.id.k7, R.id.k8, R.id.k9, R.id.k10, R.id.k11,
            R.id.k12, R.id.k13, R.id.k14, R.id.k15, R.id.k16, R.id.k17, R.id.k18, R.id.k19, R.id.k20, R.id.k21, R.id.k22, R.id.k23};

    private static CalcText load(Context ctx) {
        SharedPreferences p = ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
        CalcText c = new CalcText(); c.expr = p.getString("expr", ""); c.note = p.getString("note", ""); c.done = p.getBoolean("done", false);
        return c;
    }

    private static PendingIntent key(Context ctx, int n) {   // n = place in CalcText.KEYS, -1 = copy
        Intent it = new Intent(ctx, CalcWidget.class).setAction(ACT_KEY).putExtra("k", n).addFlags(Intent.FLAG_RECEIVER_FOREGROUND);
        return PendingIntent.getBroadcast(ctx, 950 + n, it, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
    }

    private static void show(Context ctx, CalcText c, RemoteViews rv) {
        rv.setTextViewText(R.id.c_expr, c.note.isEmpty() ? c.expr : c.note);
        rv.setTextViewText(R.id.c_val, c.value());
    }

    @Override
    public void onUpdate(Context ctx, AppWidgetManager m, int[] ids) {
        RemoteViews rv = new RemoteViews(ctx.getPackageName(), R.layout.widget_calc);
        show(ctx, load(ctx), rv);
        for (int i = 0; i < IDS.length; i++) rv.setOnClickPendingIntent(IDS[i], key(ctx, i));
        rv.setOnClickPendingIntent(R.id.c_screen, key(ctx, -1));
        m.updateAppWidget(ids, rv);
    }

    @Override
    public void onReceive(Context ctx, Intent intent) {
        if (!ACT_KEY.equals(intent.getAction())) { super.onReceive(ctx, intent); return; }
        int n = intent.getIntExtra("k", -2);
        CalcText c = load(ctx);
        if (n == -1) {
            ClipboardManager cb = (ClipboardManager) ctx.getSystemService(Context.CLIPBOARD_SERVICE);
            if (cb == null || c.value().equals("…")) return;
            cb.setPrimaryClip(ClipData.newPlainText("Billora", c.value().replace(",", "").replace('−', '-')));
            if (Build.VERSION.SDK_INT < 33) Toast.makeText(ctx, "Copied " + c.value(), Toast.LENGTH_SHORT).show();   // newer Android says it by itself
            return;
        }
        if (n < 0 || n >= CalcText.KEYS.length) return;
        c.press(CalcText.KEYS[n]);
        ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit().putString("expr", c.expr).putString("note", c.note).putBoolean("done", c.done).apply();
        RemoteViews rv = new RemoteViews(ctx.getPackageName(), R.layout.widget_calc);
        show(ctx, c, rv);
        AppWidgetManager m = AppWidgetManager.getInstance(ctx);
        m.partiallyUpdateAppWidget(m.getAppWidgetIds(new ComponentName(ctx, CalcWidget.class)), rv);   // only the two lines change: quick
    }

    /** Can the app put it on the home screen itself (Android 8 and a home screen that allows it)? */
    static boolean canPin(Context ctx) { return Build.VERSION.SDK_INT >= 26 && AppWidgetManager.getInstance(ctx).isRequestPinAppWidgetSupported(); }
    static boolean pin(Context ctx) { return canPin(ctx) && AppWidgetManager.getInstance(ctx).requestPinAppWidget(new ComponentName(ctx, CalcWidget.class), null, null); }
}
