package com.codewemedia.billing;

import java.util.regex.Matcher;
import java.util.regex.Pattern;

/**
 * App 1.62: reads "money received" out of a UPI app's notification text. Plain Java (no Android), checked by tests/pay_text.sh.
 * read() = null when it is not money that came in (paid, requested, failed, cashback, settlement to the bank …).
 */
final class PayText {
    final double amount; final String from;
    final int minute;   // the time written in the message as minutes of the day ("at 5:37 pm" = 1057), -1 = none
    private PayText(double a, String f, int m) { amount = a; from = f; minute = m; }

    private static final String CUR = "(?:₹|\\bRs\\.?|\\bINR)";
    private static final Pattern MONEY = Pattern.compile(CUR + "\\s*([0-9][0-9,]*(?:\\.[0-9]{1,2})?)", Pattern.CASE_INSENSITIVE);
    private static final Pattern IN = Pattern.compile("\\breceived\\b|\\bcredited\\b|\\bpaid (?:to )?you\\b|\\bsent you\\b|\\bpayment from\\b|\\bhas (?:paid|sent)\\b|பெற்ற|பெறப்பட்ட|வந்துள்ளது|प्राप्त|मिले", Pattern.CASE_INSENSITIVE);
    private static final Pattern NOT = Pattern.compile("\\brequest|\\byou(?:'ve| have)? (?:paid|sent)\\b|\\bpaid to (?!you\\b)|\\bsent to (?!you\\b)|\\bdebited\\b|\\bfail|\\bdeclin|\\bcashback\\b|\\breward|\\boffer\\b|\\bscratch|"
            + "\\bwin\\b|\\bwon\\b|\\bsettle|\\bpending\\b|\\brefund|\\bnot (?:been )?received\\b|\\bloan\\b|\\bdue\\b|\\bwill be\\b|\\bremind|\\bvoucher|\\bcoupon|\\btotal\\b|\\btoday's\\b|\\bsummary\\b|\\bso far\\b", Pattern.CASE_INSENSITIVE);
    /** Google Pay for Business keeps one notification with this heading and changes the line under it. */
    private static final Pattern HEAD = Pattern.compile("payments? you(?:'ve)? receive[d]? will be shown here\\.?", Pattern.CASE_INSENSITIVE);
    private static final Pattern TIME = Pattern.compile("\\bat\\s+(\\d{1,2})[:.](\\d{2})(?:\\s*([ap])\\.?\\s?m\\b)?", Pattern.CASE_INSENSITIVE);
    private static final Pattern[] WHO = {
        Pattern.compile("\\bfrom\\s+([^\\n₹·|]{2,50}?)(?=\\s+(?:via|on|to|in|into|using|for|through|at|with|is|has|was)\\b|\\s*[.,!·|\\n(]|\\s*$)", Pattern.CASE_INSENSITIVE),
        Pattern.compile("(?:^|[\\n·|])\\s*([^\\n₹·|]{2,50}?)\\s+(?:has\\s+)?(?:paid|sent)\\b", Pattern.CASE_INSENSITIVE) };

    private static String name(String f) { return f == null ? "" : f.toLowerCase(java.util.Locale.ROOT).replaceAll("[^\\p{L}\\p{M}\\p{N}]", ""); }
    /**
     * App 1.64.1: is this the same payment told again? UPI apps post one payment more than once, with other words around it or
     * hours later. Same amount and sender (a message without a name fits any), and the same minute of the day when both say the
     * time (a message shown again the next day gets that day's date), or a few minutes apart when they do not.
     */
    static boolean same(double a1, String f1, long at1, boolean t1, double a2, String f2, long at2, boolean t2) {
        if (Math.abs(a1 - a2) > .004) return false;
        String x = name(f1), y = name(f2);
        if (!x.isEmpty() && !y.isEmpty() && !x.startsWith(y) && !y.startsWith(x)) return false;
        long gap = Math.abs(at1 - at2), day = 86400000L;
        if (t1 && t2) return gap < 60000 || (gap < 7 * day && gap % day < 60000 && !x.isEmpty() && x.equals(y));
        return gap < (t1 || t2 ? 180000 : 60000);
    }

    static PayText read(String text) {
        if (text == null) return null;
        String t = text.replace('\u00a0', ' ').replace('\u202f', ' ').replace('\u2009', ' ');
        t = HEAD.matcher(t).replaceAll(" ").trim();
        if (t.length() > 600 || !IN.matcher(t).find() || NOT.matcher(t).find()) return null;
        Matcher m = MONEY.matcher(t);
        double a = 0;
        while (m.find()) {
            double v; try { v = Double.parseDouble(m.group(1).replace(",", "")); } catch (NumberFormatException e) { continue; }
            if (a == 0) a = v; else if (Math.abs(a - v) > 0.004) return null;   // two different amounts: not sure which one was paid
        }
        if (a <= 0 || a > 9999999) return null;
        String who = "";
        for (Pattern p : WHO) { Matcher w = p.matcher(t); if (w.find()) { who = w.group(1).trim(); break; } }
        if (who.matches("(?i)you|your.*|a customer|customer|someone|payment|upi|bank.*")) who = "";
        int min = -1;
        Matcher c = TIME.matcher(t);
        if (c.find()) {
            int h = Integer.parseInt(c.group(1)), mi = Integer.parseInt(c.group(2)); String ap = c.group(3);
            if (ap != null && h >= 1 && h <= 12) h = h % 12 + (ap.equalsIgnoreCase("p") ? 12 : 0);
            if (h < 24 && mi < 60) min = h * 60 + mi;
        }
        return new PayText(a, who, min);
    }
}
