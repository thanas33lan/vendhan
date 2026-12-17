package com.codewemedia.billing;

import java.util.regex.Matcher;
import java.util.regex.Pattern;

/**
 * App 1.62: reads "money received" out of a UPI app's notification text. Plain Java (no Android), checked by tests/pay_text.sh.
 * read() = null when it is not money that came in (paid, requested, failed, cashback, settlement to the bank …).
 */
final class PayText {
    final double amount; final String from;
    private PayText(double a, String f) { amount = a; from = f; }

    private static final String CUR = "(?:₹|\\bRs\\.?|\\bINR)";
    private static final Pattern MONEY = Pattern.compile(CUR + "\\s*([0-9][0-9,]*(?:\\.[0-9]{1,2})?)", Pattern.CASE_INSENSITIVE);
    private static final Pattern IN = Pattern.compile("\\breceived\\b|\\bcredited\\b|\\bpaid (?:to )?you\\b|\\bsent you\\b|\\bpayment from\\b|\\bhas (?:paid|sent)\\b|பெற்ற|பெறப்பட்ட|வந்துள்ளது|प्राप्त|मिले", Pattern.CASE_INSENSITIVE);
    private static final Pattern NOT = Pattern.compile("\\brequest|\\byou(?:'ve| have)? (?:paid|sent)\\b|\\bpaid to (?!you\\b)|\\bsent to (?!you\\b)|\\bdebited\\b|\\bfail|\\bdeclin|\\bcashback\\b|\\breward|\\boffer\\b|\\bscratch|"
            + "\\bwin\\b|\\bwon\\b|\\bsettle|\\bpending\\b|\\brefund|\\bnot (?:been )?received\\b|\\bloan\\b|\\bdue\\b|\\bwill be\\b|\\bremind|\\bvoucher|\\bcoupon|\\btotal\\b|\\btoday's\\b|\\bsummary\\b|\\bso far\\b", Pattern.CASE_INSENSITIVE);
    private static final Pattern[] WHO = {
        Pattern.compile("\\bfrom\\s+([^\\n₹·|]{2,50}?)(?=\\s+(?:via|on|to|in|into|using|for|through|at|with|is|has|was)\\b|\\s*[.,!·|\\n(]|\\s*$)", Pattern.CASE_INSENSITIVE),
        Pattern.compile("(?:^|[\\n·|])\\s*([^\\n₹·|]{2,50}?)\\s+(?:has\\s+)?(?:paid|sent)\\b", Pattern.CASE_INSENSITIVE) };

    static PayText read(String text) {
        if (text == null) return null;
        String t = text.replace(' ', ' ').replace(' ', ' ').trim();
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
        return new PayText(a, who);
    }
}
