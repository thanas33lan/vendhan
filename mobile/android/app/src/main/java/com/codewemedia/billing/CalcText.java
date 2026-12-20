package com.codewemedia.billing;

import java.math.BigDecimal;
import java.math.RoundingMode;
import java.util.ArrayList;
import java.util.List;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

/**
 * App 1.69.2: the sums of the calculator widget, without Android (tests/calc_text.sh). The same rules as calcEval() in
 * www/app.js: × ÷ before + −, "200 + 10%" = 220, two decimals; +18% adds GST, −18% takes the GST out of an amount with GST.
 */
final class CalcText {
    static final String[] KEYS = {"+5%", "+18%", "−5%", "−18%", "C", "⌫", "%", "÷", "7", "8", "9", "×", "4", "5", "6", "−", "1", "2", "3", "+", "00", "0", ".", "="};
    private static final int MAX = 60;

    String expr = "";      // what is typed
    boolean done = false;  // "=" or GST was the last key: a digit starts a new sum, a sign carries on
    String note = "";      // line above after "=" or GST: "200 + 10% =", "GST 18% = ₹36"

    void press(String k) {
        boolean digit = k.matches("\\d+|\\.");
        if (k.equals("C")) { expr = ""; note = ""; done = false; return; }
        if (k.equals("⌫")) { if (!expr.isEmpty()) expr = expr.substring(0, expr.length() - 1); note = ""; done = false; return; }
        if (k.equals("=")) {
            double v = eval(expr);
            if (expr.isEmpty() || Double.isNaN(v) || done) return;
            note = expr + " ="; expr = plain(v); done = true; return;
        }
        if (k.length() > 1 && k.endsWith("%")) {   // GST
            double v = eval(expr); if (Double.isNaN(v)) return;
            double g = Double.parseDouble(k.substring(1, k.length() - 1));
            double r = round(k.charAt(0) == '+' ? v * (1 + g / 100) : v / (1 + g / 100));
            note = plain(v) + (k.charAt(0) == '+' ? " + GST " : " without GST ") + plain(g) + "% (₹" + money(Math.abs(round(r - v))) + ")";
            expr = plain(r); done = true; return;
        }
        if (digit && done) expr = "";
        done = false; note = "";
        if (digit) {
            if (expr.endsWith("%")) return;
            String last = expr.replaceAll(".*[÷×−+%]", "");
            if (k.equals(".") && last.contains(".")) return;
            if (k.equals(".") && last.isEmpty()) k = "0.";
            if (expr.length() < MAX) expr += k;
            return;
        }
        // a sign or %
        if (expr.isEmpty()) { if (k.equals("−")) expr = "−"; return; }
        String cut = expr.replaceAll("[÷×−+]$", "");
        if (k.equals("%")) { if (cut.equals(expr) && !expr.endsWith("%")) expr += "%"; return; }
        if (cut.isEmpty()) return;                       // only a minus so far
        if (expr.length() < MAX) expr = cut + k;         // changes the sign just typed
    }

    /** The big number: the result so far ("12 +" still shows 12). */
    String value() {
        if (expr.isEmpty()) return "0";
        double v = eval(expr);
        if (Double.isNaN(v)) v = eval(expr.replaceAll("[÷×−+]$", ""));
        return Double.isNaN(v) ? "…" : money(v);
    }

    // ------------------------------------------------------------------ the sum
    private static final Pattern TOK = Pattern.compile("\\d+(?:\\.\\d*)?%?|[-+*/]");

    static double eval(String s) {
        Matcher m = TOK.matcher(s.replace('×', '*').replace('÷', '/').replace('−', '-').replace(",", ""));
        List<String> t = new ArrayList<>(); while (m.find()) t.add(m.group());
        int[] i = {0};
        double v;
        try { v = sum(t, i); } catch (RuntimeException e) { return Double.NaN; }   // a sum that is not finished
        return Double.isNaN(v) || Double.isInfinite(v) || i[0] < t.size() ? Double.NaN : round(v);
    }
    private static double num(List<String> t, int[] i) {
        String x = t.get(i[0]++);
        if (x.equals("-")) return -num(t, i);
        return x.endsWith("%") ? Double.parseDouble(x.substring(0, x.length() - 1)) / 100 : Double.parseDouble(x);
    }
    private static boolean at(List<String> t, int i, String ops) { return i < t.size() && ops.contains(t.get(i)); }
    private static double prod(List<String> t, int[] i) {
        double v = num(t, i);
        while (at(t, i[0], "*/")) { boolean mul = t.get(i[0]++).equals("*"); double w = num(t, i); v = mul ? v * w : v / w; }
        return v;
    }
    private static double sum(List<String> t, int[] i) {
        double v = prod(t, i);
        while (at(t, i[0], "+-")) {
            boolean add = t.get(i[0]++).equals("+");
            boolean pct = i[0] < t.size() && t.get(i[0]).endsWith("%") && !at(t, i[0] + 1, "*/");
            double w = prod(t, i); if (pct) w = v * w;
            v = add ? v + w : v - w;
        }
        return v;
    }

    private static double round(double v) { return Double.isNaN(v) || Double.isInfinite(v) ? v : Math.round(v * 100) / 100.0; }
    static String plain(double v) {
        String s = new BigDecimal(String.valueOf(v)).setScale(2, RoundingMode.HALF_UP).stripTrailingZeros().toPlainString();
        return s.startsWith("-") ? "−" + s.substring(1) : s;
    }
    /** 1234567.5 → 12,34,567.5 */
    static String money(double v) {
        String s = plain(v), sign = s.startsWith("−") ? "−" : ""; s = s.substring(sign.length());
        int dot = s.indexOf('.'); String dec = dot < 0 ? "" : s.substring(dot), n = dot < 0 ? s : s.substring(0, dot);
        if (n.length() > 3) n = n.substring(0, n.length() - 3).replaceAll("(?<=\\d)(?=(\\d\\d)+$)", ",") + "," + n.substring(n.length() - 3);
        return sign + n + dec;
    }
}
