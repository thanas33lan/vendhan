# Billing — Android app

A small companion app for every shop that runs this billing software. It has only:

- **Home**: today's sales, pending dues, purchases and stock, with charts for sales, dues and purchases (last 6 months).
- **Customers**: list with balances, bills (opens the PDF), ledger (opening, bills, received, closing) and
  statement PDF. You can also receive a payment, add or edit a customer, and call or WhatsApp them.
- **Stock**: counts of in stock / running low / out of stock; add, remove or set stock; set the low-stock alert level.
- **Purchases**: suppliers (what we bought, what we owe), their purchase bills and the lines on each bill.
- **Settings**: company details and logo (for the whole shop), and the look (light/dark, colour, background), which is
  saved on each phone.

Sign-in needs three things: the shop's **website** (e.g. `phoenix.codewemedia.com`), a **username** and a **password**.
The app talks only to that shop's own server (`admin/api/mobile.php`), so each shop's edition and each user's role
apply exactly as they do on the website. Colours and backgrounds are not in the Demo edition. An admin can turn the app
off for a role with the privilege **Use the mobile app** (Settings → Roles). One phone can hold several shops.

The server needs database update **V040** (`php tools/migrate.php`) before the app can sign in.

## Build the APK

Needs Node 18+, JDK 17 and the Android SDK (`~/Android/Sdk`).

```bash
cd mobile
npm install
npx cap sync android
cd android && ./gradlew assembleDebug        # -> android/app/build/outputs/apk/debug/app-debug.apk
```

For the Play Store or a wide install, build `assembleRelease` signed with your own keystore. Keep the keystore out of git.

Files: `www/` holds the app (HTML/CSS/JS, no framework) and `www/img/logo.png` is the built-in logo. `resources/logo-source.png`
is the source for the icon and splash images in `android/app/src/main/res`.
Software by [Code We Media](https://codewemedia.com).
