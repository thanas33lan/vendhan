#!/bin/sh
# App 1.67: the reader of bank SMS (BankText.java), without Android. Run: sh tests/bank_text.sh
set -e
D=$(mktemp -d); trap 'rm -rf "$D"' EXIT; R=$(cd "$(dirname "$0")/.." && pwd)
mkdir -p "$D/com/codewemedia/billing"; cp "$R/mobile/android/app/src/main/java/com/codewemedia/billing/BankText.java" "$D/com/codewemedia/billing/"
cat > "$D/com/codewemedia/billing/T.java" <<'J'
package com.codewemedia.billing;
public class T { static int bad = 0, n = 0;
  static void is(String t, String want) { n++; BankText b = BankText.read(t); String got = b == null ? "null" : b.kind + "|" + b.amount + "|" + b.who + "|" + b.ref + "|" + b.acc + "|" + (b.at < 0 ? "" : new java.text.SimpleDateFormat(b.timed ? "dd-MM-yyyy HH:mm" : "dd-MM-yyyy").format(new java.util.Date(b.at))); if (!got.equals(want)) { bad++; System.out.println("FAIL " + t + "\n  want " + want + "\n  got  " + got); } }
  static void no(String t) { is(t, "null"); }
  static void from(boolean w, String s) { n++; if (BankText.bankSender(s) != w) { bad++; System.out.println("FAIL sender " + s); } }
  static void many(String t, String want) { n++; StringBuilder g = new StringBuilder(); for (String p : BankText.split(t)) { BankText b = BankText.read(p); g.append(' ').append(b == null ? "null" : b.amount + "/" + b.ref); } if (!g.toString().trim().equals(want)) { bad++; System.out.println("FAIL many " + g); } }
  public static void main(String[] x) {
    // Union Bank of India, as they really came (Dec 2026, names changed)
    is("Union Bank of India A/c*0006 Dr Rs1800.00 on 16-12-26 11:08 by MB 635054923000 Fv.NEW T, Bal Rs508.03 Not U?Call 18002333/SMS BLOCK 0006 to 8879600000", "out|1800.0|NEW T|635054923000|0006|16-12-2026 11:08");
    is("Union Bank of India A/c*0006 Dr Rs120.00 on 18-12-26 12:14 by MB 225700202000 Fv.  RAJ, Bal Rs937.03 Not U?Call 18002333/SMS BLOCK 0006 to 8879600000", "out|120.0|RAJ|225700202000|0006|18-12-2026 12:14");
    is("Dear Customer, Cheque No. 72010000 for Rs. 5000.00 favouring MANI P presented today in your A/c XXXXXXXX0007 through clearing. Secure payments of Rs.2.00 lakh & above using Positive Pay System. If not you, call 18002333 - Union Bank of India.", "cheque|5000.0|MANI P|72010000|0007|");
    is("Your CC A/c *0007 Credited for Rs.766.00 on 18-12-2026 05:26:04 by NEFT/ GOOGLE INDIA DIGITAL SERVICES PVT LTD Avl Bal Rs:2210.56 -Union Bank of India", "in|766.0|GOOGLE INDIA DIGITAL SERVICES PVT LTD||0007|18-12-2026 05:26");
    is("Your CC A/c *0007 Credited for Rs.766.00 on 18-12-2026 05:26:04 by NEFT/ GOOGLE INDIA DIGITAL", "in|766.0|GOOGLE INDIA DIGITAL||0007|18-12-2026 05:26");
    is("A/c *0007 Credited for Rs:3000.00 on 18-12-2026 10:56:51 by Mob Bk ref no 279300193000 Avl Bal Rs:5210.56.Never Share OTP/PIN/CVV-Union Bank of India", "in|3000.0||279300193000|0007|18-12-2026 10:56");
    // other banks
    is("Sent Rs.500.00\nFrom HDFC Bank A/C *1234\nTo RAVI KUMAR\nOn 16/12/26\nRef 635012345678\nNot You? Call 18002586161", "out|500.0|RAVI KUMAR|635012345678|1234|16-12-2026");
    is("Dear Customer, INR 1,25,000.00 credited to your A/c No XX5678 on 15-Dec-26 by NEFT-SBIN126350012345-ANAND MOTORS. Avl Bal INR 2,00,000.00", "in|125000.0|ANAND MOTORS|SBIN126350012345|5678|15-12-2026");
    is("Dear UPI user A/C X4321 debited by Rs 250.0 on date 16-12-26 trf to SELVAM STORES Refno 635099999999. If not u? call 1800111109 -SBI", "out|250.0|SELVAM STORES|635099999999|4321|16-12-2026");
    is("Your a/c XX9999 is debited for Rs.4,000.00 towards Cheque No 123456 on 17-12-2026. Avl Bal Rs.900.00 - Indian Bank", "cheque|4000.0||123456|9999|17-12-2026");
    no("123456 is your OTP for Rs.500.00 at A/c XX1234. Union Bank"); no("Cheque No. 72010000 for Rs. 5000.00 in your A/c XX0007 returned due to insufficient funds - Union Bank of India");
    no("Rs.500 will be debited from your A/c XX1234 on 20-12-26"); no("Your A/c XX1234: payment of Rs.500 failed"); no("Get a pre-approved loan of Rs.5,00,000 on your A/c XX1234"); no("Your order of Rs.500 is paid"); no("Hello"); no(null); no("EMI of Rs.2000 is due on A/c XX1234");
    // several copied together
    String u1 = "A/c *0007 Credited for Rs:80.00 on 20-12-2026 10:56:51 by Mob Bk ref no 279300193000 Avl Bal Rs:5210.56.Never Share OTP/PIN/CVV-Union Bank of India", hd = "Sent Rs.500.00\nFrom HDFC Bank A/C *1234\nTo RAVI KUMAR\nOn 16/12/26\nRef 635012345678\nNot You? Call 18002586161", otp = "123456 is your OTP for Rs.500.00 at A/c XX1234. Union Bank";
    many(u1, "80.0/279300193000"); many(hd, "500.0/635012345678"); many(u1 + "\n" + hd + "\n" + otp + "\n" + u1.replace("80.00", "90.00"), "80.0/279300193000 500.0/635012345678 null 90.0/279300193000");
    many(hd + "\r\n\r\nDear Customer,\r\n" + u1 + "\n\nSee you tomorrow", "500.0/635012345678 80.0/279300193000"); many("hello\nthere", ""); many("", "");
    from(true, "VA-UNIONB-S"); from(true, "JX-UNIONB-S"); from(true, "AD-HDFCBK"); from(true, "Union Bank of India"); from(false, "+91 98765 43210"); from(false, "9876543210"); from(false, "Ravi"); from(false, "VM-UNIONB-P"); from(false, null); from(false, "Bank 9876543210");
    System.out.println((n - bad) + " passed, " + bad + " failed"); System.exit(bad > 0 ? 1 : 0); } }
J
cd "$D" && javac -encoding UTF-8 com/codewemedia/billing/*.java && java -Dfile.encoding=UTF-8 com.codewemedia.billing.T
