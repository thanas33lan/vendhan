# Billora — Android app

A small companion app for every shop that runs this billing software. It has only:

- **Home**: today's sales, pending dues, purchases and stock, with charts for sales, dues and purchases (last 6 months).
- **Billing**: make a **GST bill** or a **cash bill** on the phone: pick the customer (or walk-in), add products by
  search, change qty / rate / discount, take the payment (Cash, UPI, Card, Bank, Credit) and open the bill PDF.
  "Change price" on a product sets this sale's price and qty before adding it. After saving, the bill shows total
  paid, pending amount and the customer's balance (all bills), and the bill PDF or the receipt can be opened or sent
  on **WhatsApp** (the PDF file is attached; the customer's chat opens when their number is saved).
  Recent bills are listed below. Bills follow the website's rules: bill numbers, day bill receipts for direct
  customers, dealer prices, IGST for other-state customers, stock goes out, offers apply.
- **Customers**: list with balances, bills (opens the PDF), ledger (opening, bills, received, closing) and
  statement PDF. You can also receive a payment, add or edit a customer, and call or WhatsApp them.
- **Stock**: counts of in stock / running low / out of stock; add, remove or set stock; set the low-stock alert level.
- **Purchases**: suppliers (what we bought, what we owe), their purchase bills and the lines on each bill.
- **Settings** (gear at the top right): company details and logo (for the whole shop), and the look (light/dark, colour, background), which is
  saved on each phone.

Sign-in needs three things: the shop's **website** (e.g. `phoenix.codewemedia.com`), a **username** and a **password**.
The app talks only to that shop's own server (`admin/api/mobile.php`), so each shop's edition and each user's role
apply exactly as they do on the website. Colours and backgrounds are not in the Demo edition. An admin can turn the app
off for a role with the privilege **Use the mobile app** (Settings → Roles). One phone can hold several shops.

The phone's back button closes an open sheet or goes back one screen; from a tab it goes Home, and only on Home does
pressing it twice leave the app. Every wait shows a thin bar at the top, and buttons show a spinner while they work.

The server needs database update **V040** (`php tools/migrate.php`) before the app can sign in.

## Build the APK

Needs Node 18+, JDK 17 and the Android SDK (`~/Android/Sdk`).

```bash
cd mobile
npm install
npx cap sync android
cd android && ./gradlew clean assembleRelease   # -> android/app/build/outputs/apk/release/app-release.apk (never hand out a debug build)
```

**Download — one place only:** `https://codewemedia.com/downloads/billora` always hands out the newest app. To release:
upload the build as `Billora-x.y.z.apk` to `public_html/downloads/` of codewemedia.com (not in git) and delete the older
one; `downloads/latest.php` (codewemedia repo) picks the highest version, and the phone saves it as `Billora-x.y.z.apk`.
Every site's "Get the Android app" (sign-in page, admin top bar, landing page, `app.php`) links there — set
`APP_DOWNLOAD_URL` in `config/local.php` only to change that (`''` hides the link). The link has no `.apk` on purpose:
Hostinger's CDN caches `.apk` addresses and would keep handing out an old version.

For the Play Store or a wide install, build `assembleRelease` signed with your own keystore. Keep the keystore out of git.

Files: `www/` holds the app (HTML/CSS/JS, no framework) and `www/img/logo.png` is the built-in logo. `resources/logo-source.png` (transparent)
is the built-in logo source; `resources/icon-source.png` (black background) is the source for the launcher icon and splash images in `android/app/src/main/res`.
Software by [CodeWeMedia](https://codewemedia.com).
