#!/bin/sh
# App 1.62: the reader of "money received" messages (PayText.java), without Android. Run: sh tests/pay_text.sh
set -e
D=$(mktemp -d); trap 'rm -rf "$D"' EXIT; R=$(cd "$(dirname "$0")/.." && pwd)
mkdir -p "$D/com/codewemedia/billing"; cp "$R/mobile/android/app/src/main/java/com/codewemedia/billing/PayText.java" "$D/com/codewemedia/billing/"
cat > "$D/com/codewemedia/billing/T.java" <<'J'
package com.codewemedia.billing;
public class T { static int bad = 0, n = 0;
  static void is(String t, double a, String f) { n++; PayText p = PayText.read(t); if (p == null || Math.abs(p.amount - a) > .004 || !p.from.equals(f)) { bad++; System.out.println("FAIL " + t + " -> " + (p == null ? "null" : p.amount + " / " + p.from)); } }
  static void no(String t) { n++; PayText p = PayText.read(t); if (p != null) { bad++; System.out.println("FAIL (not money in) " + t + " -> " + p.amount); } }
  public static void main(String[] x) {
    is("Payment received\n₹1.00 received from SEELAN K", 1, "SEELAN K"); is("₹850 received from Ravi Motors via UPI", 850, "Ravi Motors");
    is("Received ₹1,250.50 from ANAND on Google Pay", 1250.5, "ANAND"); is("RAVI KUMAR paid you ₹850\nTap to view", 850, "RAVI KUMAR");
    is("Priya sent you ₹ 20.00", 20, "Priya"); is("Payment of Rs. 12,450 received\nfrom Anand Two Wheelers.", 12450, "Anand Two Wheelers");
    is("You received a payment\n₹5", 5, ""); is("Rs.300 credited\nMoney received from 98xxxxxx10@ybl", 300, "98xxxxxx10@ybl"); is("₹1 received\n₹1 received from M. Selvam", 1, "M. Selvam");
    no("You paid ₹500 to Ravi"); no("Ravi requested ₹500"); no("₹500 sent to Ravi"); no("Payment of ₹500 failed"); no("You received a cashback of ₹20"); no("₹5,000 settled to your bank account");
    no("Total received today ₹5,400"); no("₹500 debited from your account"); no("You've received a reward worth ₹100"); no("₹100 received from A, ₹200 received from B"); no("Hello"); no(null); no("₹500 refund received from Amazon"); no("Payment from Ravi of ₹10 is pending");
    System.out.println((n - bad) + " passed, " + bad + " failed"); System.exit(bad > 0 ? 1 : 0); } }
J
cd "$D" && javac -encoding UTF-8 com/codewemedia/billing/*.java && java -Dfile.encoding=UTF-8 com.codewemedia.billing.T
