#!/bin/sh
# App 1.69.2: the sums of the calculator widget (CalcText.java), without Android. Run: sh tests/calc_text.sh
set -e
D=$(mktemp -d); trap 'rm -rf "$D"' EXIT; R=$(cd "$(dirname "$0")/.." && pwd)
mkdir -p "$D/com/codewemedia/billing"; cp "$R/mobile/android/app/src/main/java/com/codewemedia/billing/CalcText.java" "$D/com/codewemedia/billing/"
cat > "$D/com/codewemedia/billing/T.java" <<'J'
package com.codewemedia.billing;
public class T { static int bad = 0, n = 0;
  static void is(String keys, String want) { n++; CalcText c = new CalcText(); for (String k : keys.split(" ")) c.press(k); if (!c.value().equals(want)) { bad++; System.out.println("FAIL " + keys + " -> " + c.value() + " (" + c.expr + "), expected " + want); } }
  static void note(String keys, String want) { n++; CalcText c = new CalcText(); for (String k : keys.split(" ")) c.press(k); if (!c.note.equals(want)) { bad++; System.out.println("FAIL note " + keys + " -> " + c.note); } }
  public static void main(String[] x) {
    is("1 2 + 3 × 4 =", "24"); is("1 0 ÷ 4 =", "2.5"); is("2 00 + 1 0 % =", "220"); is("2 00 − 1 0 % =", "180"); is("5 0 % × 8 0 =", "40"); is("2 00 × 5 % =", "10");
    is("1 00 +18%", "118"); is("1 1 8 −18%", "100"); is("1 0 5 −5%", "100"); note("1 00 +18%", "100 + GST 18% (₹18)"); note("1 1 8 −18%", "118 without GST 18% (₹18)"); note("2 + 3 =", "2 + 3 =".replace(" + ", "+"));
    is("2 + 3 = 7", "7"); is("2 + 3 = × 2 =", "10"); is("2 + 3 = =", "5"); is("1 2 +", "12"); is("1 2 + ×", "12"); is("1 2 + × 2 =", "24"); is("5 ÷ 0 =", "…"); is("5 ÷ 0", "…");
    is(". 5 + . 5 =", "1"); is("1 . 2 . 3", "1.23"); is("− 5 + 2 =", "−3"); is("− 5 + 2 = + 1 0 =", "7"); is("× 5", "5"); is("5 % 2", "0.05"); is("5 + %", "5"); is("− ×", "…"); is("C", "0"); is("5 ⌫ ⌫", "0"); is("=", "0"); is("+18%", "0");
    is("1 2 3 4 5 6 7 . 5 =", "12,34,567.5"); is("1 00 00 00 00", "10,00,00,000"); is("9 9 9", "999"); is("1 00 0", "1,000"); is(". 1 + . 2 =", "0.3"); is("1 0 ÷ 3 =", "3.33");
    for (int i = 0; i < 200000; i++) { CalcText c = new CalcText(); java.util.Random r = new java.util.Random(i); StringBuilder s = new StringBuilder(); try { for (int j = 0; j < 14; j++) { String k = CalcText.KEYS[r.nextInt(24)]; s.append(k).append(' '); c.press(k); c.value(); } } catch (Exception e) { bad++; System.out.println("CRASH " + s + e); break; } }
    n++; System.out.println((n - bad) + " passed, " + bad + " failed"); System.exit(bad > 0 ? 1 : 0); } }
J
cd "$D" && javac -encoding UTF-8 com/codewemedia/billing/*.java && java -Dfile.encoding=UTF-8 com.codewemedia.billing.T
