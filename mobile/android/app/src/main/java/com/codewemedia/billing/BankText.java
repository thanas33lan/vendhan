package com.codewemedia.billing;

import java.util.regex.Matcher;
import java.util.regex.Pattern;

/**
 * App 1.67: reads a bank's SMS: money in, money out, or one of the shop's own cheques that came to the bank. Plain Java
 * (no Android), checked by tests/bank_text.sh. read() = null when it is none of these (OTP, failed, due, cheque returned …).
 */
final class BankText {
    String kind = "";        // in · out · cheque
    double amount; String who = "", ref = "", cheque = "", acc = "";
    long at = -1;            // the date and time written in the message, -1 = none
    boolean timed;           // … with the time of day
    boolean upi;

    private static final int I = Pattern.CASE_INSENSITIVE;
    private static Pattern p(String s) { return Pattern.compile(s, I); }
    private static final Pattern MONEY = p("(?:₹|\\bRs\\b\\.?|\\bINR\\b|\\bRs\\.?(?=\\d))\\s*[:.]?\\s*([0-9][0-9,]*(?:\\.[0-9]{1,2})?)(\\s*(?:lakh|lac|crore))?");
    private static final Pattern BAL = p("(?:\\bbal(?:ance)?\\b|\\blimit\\b|\\blmt\\b)[^0-9₹]{0,14}$");
    private static final Pattern NOT = p("\\bOTP (?:is|for)\\b|\\bis (?:your|the) OTP\\b|\\bone time password\\b|\\brequest|\\bfail|\\bdeclin|\\bunsuccessful|\\brevers|\\bwill be\\b|\\bdue\\b|\\bmandate\\b|\\boffer\\b|\\bpre-?approved\\b|\\bcashback\\b|\\bdishonou?r|\\breturned\\b|\\bbounce|\\binsufficient\\b|\\bstop(?:ped)? payment\\b|\\bnot (?:been )?(?:credited|debited|paid|passed)\\b");
    private static final Pattern ACC = p("(?:\\ba/?c\\b|\\bacct\\b|\\baccount\\b)[^0-9\\n]{0,14}?[x*.]*\\s*([0-9]{3,18})\\b");
    private static final Pattern CHEQUE = p("\\b(?:cheque|chq|cq)\\b\\s*(?:no|number)?\\s*[.:#-]*\\s*([0-9]{5,12})\\b");
    private static final Pattern CAME = p("\\bpresented\\b|\\bcleared\\b|\\bpassed\\b|\\bpaid\\b|\\bdebited\\b|\\bdr\\b");
    private static final Pattern OUT = p("\\bdebited\\b|\\bdr\\b|\\bsent\\b|\\bwithdrawn\\b|\\bpaid\\b|\\btransferred (?:from|to)\\b");
    private static final Pattern IN = p("\\bcredited\\b|\\bcr\\b|\\breceived\\b|\\bdeposited\\b");
    private static final Pattern REF = p("(?:\\bref(?:erence)?\\.?\\s*(?:no|id)?|\\b(?:NEFT|RTGS|IMPS)\\s*[/-]|\\bUTR\\b\\s*(?:no)?|\\bRRN\\b|\\bby MB\\b|\\bUPI[:/])[\\s.:#-]*([A-Z]{0,6}[0-9]{6,22})\\b");
    private static final Pattern DATE = p("\\b(\\d{1,2})[-/.](\\d{1,2}|[a-z]{3})[-/.](\\d{4}|\\d{2})\\b(?:,?\\s*(?:at\\s*)?(\\d{1,2}):(\\d{2})(?::\\d{2})?\\s*([ap]m)?)?");
    private static final String END = "(?=\\s*(?:[,;\\n(]|\\.(?:\\s|$|[A-Z])|$)|\\s+(?:avl|avail|bal|ref(?:no)?|on|via|presented|utr|not|if|for|through|using|info|upi|from|in your|is|has)\\b)";
    private static final Pattern FAV = p("\\b(?:favou?ring|fvg?|in favou?r of)\\b[.:]?\\s*([^\\n,;]{2,60}?)" + END);
    private static final Pattern NEFT = p("\\b(?:NEFT|RTGS|IMPS|ACH|UPI)\\s*[/:-]\\s*(?:[A-Z]{0,6}[0-9]{6,22}\\s*[/:-]\\s*)?([A-Z][^\\n,;/]{1,60}?)" + END);
    private static final Pattern TO = p("\\b(?:to|towards)\\s+(?:VPA\\s+)?([^\\n,;]{2,60}?)" + END);
    private static final Pattern FROM = p("\\b(?:from|by)\\s+(?:VPA\\s+)?([^\\n,;]{2,60}?)" + END);
    private static final Pattern NOBODY = p("^(?:you|your|a/?c|acct|account|mob|mb|bank|cash|neft|rtgs|imps|upi|clearing|transfer|block|cheque|atm|[0-9 ]+$|.*\\bbank\\b.*a/?c).*");

    private static String who(String t, Pattern... list) {
        for (Pattern x : list) {
            Matcher m = x.matcher(t);
            while (m.find()) { String w = m.group(1).replaceAll("\\s+", " ").replaceAll("^[ .:/-]+|[ .:/-]+$", ""); if (w.length() > 1 && !NOBODY.matcher(w).matches()) return w; }
        }
        return "";
    }

    /** The name an SMS from a business has: "VA-UNIONB-S". Never a phone number, so a person cannot send a false "credited" message. */
    static boolean bankSender(String s) {
        if (s == null) return false;
        s = s.trim();
        if (s.matches("(?s).*\\d{7,}.*")) return false;
        return s.matches("(?i)[A-Z]{2}-[A-Z0-9]{3,11}(?:-[STG])?(?:\\s*\\(.*)?") || s.matches("(?i).*\\bbank\\b.*");
    }

    /** A line with an amount that is not the balance and not a notice's "Rs.2.00 lakh". */
    private static boolean money(String t) {
        Matcher m = MONEY.matcher(t);
        while (m.find()) if (m.group(2) == null && !BAL.matcher(t.substring(0, m.start())).find()) return true;
        return false;
    }
    /** App 1.69.2: several messages copied or shared together, one under the other: each has one amount, so a new one starts with the next amount (or after an empty line). */
    static java.util.List<String> split(String text) {
        java.util.List<String> out = new java.util.ArrayList<>();
        if (text == null) return out;
        StringBuilder cur = new StringBuilder(); boolean has = false;
        for (String line : text.replace("\r", "").split("\n")) {
            boolean m = money(line), gap = line.trim().isEmpty();
            if (has && (m || gap)) { out.add(cur.toString().trim()); cur.setLength(0); has = false; }
            if (!gap) { cur.append(line).append('\n'); has |= m; }
        }
        if (has) out.add(cur.toString().trim());
        return out;
    }

    static BankText read(String text) {
        if (text == null) return null;
        String t = text.replace('\u00a0', ' ').replace('\u202f', ' ').replace('\u2009', ' ').trim();
        if (t.length() < 15 || t.length() > 900 || NOT.matcher(t).find()) return null;
        BankText b = new BankText();
        Matcher m = MONEY.matcher(t);
        while (m.find()) {   // the first amount that is not the balance and not a "Rs.2.00 lakh" in a notice
            if (m.group(2) != null || BAL.matcher(t.substring(0, m.start())).find()) continue;
            try { b.amount = Double.parseDouble(m.group(1).replace(",", "")); } catch (NumberFormatException e) { continue; }
            break;
        }
        if (b.amount <= 0 || b.amount > 999999999) return null;
        if ((m = ACC.matcher(t)).find()) { String d = m.group(1); b.acc = d.length() > 4 ? d.substring(d.length() - 4) : d; }
        if (b.acc.isEmpty() && !p("\\bbank\\b").matcher(t).find()) return null;   // a shop's or a wallet's message
        Matcher q = CHEQUE.matcher(t), in = IN.matcher(t), out = OUT.matcher(t);
        boolean i = in.find(), o = out.find();
        if (q.find() && !i && CAME.matcher(t).find()) { b.kind = "cheque"; b.cheque = b.ref = q.group(1); }
        else if (i && (!o || in.start() < out.start())) b.kind = "in";
        else if (o) b.kind = "out";
        else return null;
        if (b.ref.isEmpty() && (m = REF.matcher(t)).find()) b.ref = m.group(1).toUpperCase(java.util.Locale.ROOT);
        b.upi = p("\\bUPI\\b|\\bVPA\\b").matcher(t).find();
        b.who = b.kind.equals("cheque") ? who(t, FAV) : b.kind.equals("out") ? who(t, FAV, NEFT, TO) : who(t, NEFT, FROM);
        if ((m = DATE.matcher(t)).find()) b.when(m);
        return b;
    }

    private void when(Matcher m) {
        int mon = m.group(2).matches("\\d+") ? Integer.parseInt(m.group(2)) : "janfebmaraprmayjunjulaugsepoctnovdec".indexOf(m.group(2).toLowerCase(java.util.Locale.ROOT)) / 3 + 1;
        int day = Integer.parseInt(m.group(1)), y = Integer.parseInt(m.group(3)); if (y < 100) y += 2000;
        if (mon < 1 || mon > 12 || day < 1 || day > 31) return;
        int h = 12, mi = 0;
        if (m.group(4) != null) {
            h = Integer.parseInt(m.group(4)); mi = Integer.parseInt(m.group(5)); String ap = m.group(6);
            if (ap != null && h >= 1 && h <= 12) h = h % 12 + (ap.equalsIgnoreCase("pm") ? 12 : 0);
            if (h > 23 || mi > 59) return;
            timed = true;
        }
        java.util.Calendar c = java.util.Calendar.getInstance(); c.clear(); c.set(y, mon - 1, day, h, mi, 0);
        at = c.getTimeInMillis();
    }
}
