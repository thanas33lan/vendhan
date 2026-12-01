# Vendhan — Billing Software for Spare Parts and Grocery Shops

PHP 8 + MySQL, no framework. Runs on Apache with the `vendhan` database.

## First-time setup

1. `git clone` the repo into `/var/www/vendhan`, then `composer install --no-dev` (PDF / QR / Anthropic SDK into `vendor/`).
2. Open **`http://<server>/vendhan/`** in a browser. A new install goes straight to the **setup wizard** (`install.php`):
   1. **Database** — database name, MySQL host / username / password. It checks the login, **creates the database
      if it does not exist** (empty), creates all tables, and saves the login in `config/local.php`.
      If the web server may not write `config/`, it shows the file's text to save by hand.
      (Manual alternative: `cp config/local.sample.php config/local.php` and fill it in — then this step is skipped.)
   2. **Your shop** — name, phone, address, state, GSTIN (checked against the state), bill number prefix.
   3. **Your login** — the owner's admin account.
   Then Sign In opens **Quick Bill**. With no products yet, type a product name and press Enter: a short form asks
   the selling price, GST, qty for this bill and how many are in the shop, saves the product and bills it.
   The database step appears only while `config/local.php` does not exist; once a login exists the wizard is closed.
3. Keep `config/local.php` private: `chmod 640 config/local.php && setfacl -m u:www-data:r config/local.php`
   (it holds the database password and is in `.gitignore`).
4. Delete `install.php` afterwards (optional).
5. More details (logo, signature, bank, UPI QR, terms) in **Settings → Company & Invoice**.
6. The MySQL user needs rights to create the database — or create it empty in your hosting panel first.
7. Add staff logins under **Settings → Users**.
8. Turn on the nightly backup (see **Database backups** below).

## Grocery or spare parts

The setup wizard (`install.php`, step "Your shop") asks **what the shop sells**: *Grocery shop* or *Spare parts shop*.
It can be changed later in Settings → Company. The data stays the same; what changes:

| | Grocery | Spare parts |
|---|---|---|
| Words | Product, Item Code, **Wholesale** price/customers | Item, Part No., Dealer |
| Product form | one product with many **pack sizes** (50 GM, 1 KG, LOOSE per KG …), each with its own buy / retail / wholesale / MRP / stock / reorder / barcode | one item per part number |
| Defaults | GST 5 %, units Kg/Gm/Pkt/Ltr…, green theme, grocery logo, grocery website text & artwork | GST 18 %, Nos, blue theme |
| Hidden | vehicle service reminders | — |

Quantities have 3 decimals (0.250 KG loose sales). Non-GST walk-in customers are billed as **DIRECT CUSTOMERS** (day bills;
created by the wizard).

### Stock control (both kinds of shop)
- **Purchase returns** (debit note) — Purchases → *Return goods*, from a supplier bill (checks how many can go back) or without one.
  Stock goes out, the supplier due goes down. List: sidebar *Purchase Returns*.
- **Free qty from supplier**, batch no. and **expiry date** on purchase lines.
- **Goods taken by a supplier** — supplier page → *Goods taken by supplier*: stock out, value off what we owe (or "Received now").
- **Supplier statement** — supplier page tabs Statement / Purchases / Returns / Goods taken / Payments, date range, PDF.
  Payments can be *Paid to* or *Received from* the supplier.
- **Free goods** (which shop, why) and **Wastage** (why) — sidebar *Free & Wastage*; valued at purchase price.
- **Offers** (buy N get M free, e.g. 10 + 1) — given automatically when a bill is saved, recorded as free goods for that shop,
  printed on the bill as FREE lines; Quick Bill shows the offer on the cart line.
- **Stock Reports** — Spend (by supplier / category / product, returns, expenses), Reorder (suggested qty from recent sales,
  WhatsApp order per supplier), Free goods, Wastage, Expiry.

### Bill design (GST invoice PDF)
Settings → Company → **Bill design**: *Classic (Tally style)* — the grocery default — or *Modern (blue)*.
Classic = ruled table with Sl No, Description of Goods, HSN/SAC, GST Rate, Quantity (10.000 KGS), Rate (Incl. of Tax), Rate, per,
Amount; *Less: Discount (−)2 %*, CGST, SGST, Round Off inside the table; amount in words; HSN-wise tax summary; declaration
(editable in Settings), bank details, customer's seal and authorised signatory. Bill form has **Vehicle No.**, **LR / RR No.**
and **Discount %**. GST is charged on the amount after the bill discount. Tamil (or any Tamil + English) product / customer
names print correctly: they are drawn with ImageMagick + Pango (`php-imagick`, a Tamil font such as Lohit Tamil / Noto Sans
Tamil) — without those the text falls back to the PDF font. Code: `includes/invoice_pdf_tally.php`, `pdf_text()`.
Migration `V019__invoice_transport.sql`.

Logic: `includes/business.php` (kind of shop), `includes/stock_ops.php` (returns, supplier goods, free/waste, offers, supplier
ledger). Migration `V018__grocery_mode.sql`. Tests: `php tests/grocery.php`. Grocery website artwork: `python3 tools/grocery_art.py`.

## Roles & privileges

Settings → **Users & Roles → Roles & privileges** (`admin/settings/roles.php`) switches every page and action on or off per role.
Everything is in the database — no files:

| Table | What |
|-------|------|
| `permissions` | the catalogue: one row per page or action (`kind`), its module, and `pages` = the PHP pages it opens |
| `roles` | Admin and Staff (built in) + roles you add (e.g. Cashier) |
| `role_permissions` | per-role switches. **No row = allowed** — every privilege is on until switched off |

- Admin starts with everything; "Users, roles & privileges" can never be switched off for Admin (no lock-out),
  and nobody can change their own role.
- Staff starts with the old limits: no deleting bills / payments / goods / expenses, no Settings.
- In code: `can('bills.delete')` to show a button, `need('bills.delete')` before doing it. A page listed in
  `permissions.pages` is checked automatically by `includes/header.php` (or `need_page()` for PDF / file endpoints).
- A new privilege = a migration that inserts its `permissions` row (it starts allowed for every role).

## Configuration

| File | In git? | What |
|------|---------|------|
| `config/config.php` | yes | Loads `local.php`, then defaults. No secrets. |
| `config/local.sample.php` | yes | Template — copy to `local.php`. |
| `config/local.php` | **no** | DB host/port/name/user/password, `BACKUP_DIR`, API keys, private paths. |

Every setting can also come from an environment variable of the same name (used when `local.php` does not set it).

## Database migrations (versioned)

- `config/schema.sql` — the **full current** schema. Fresh installs load it.
- `config/migrations/V001__name.sql`, `V002__…` — each change to an existing database, run once, in order.
  Applied versions are recorded in the `schema_migrations` table (with a checksum).

```
php tools/migrate.php status             # what is applied / pending
php tools/migrate.php                    # apply pending ones (takes a backup first, into BACKUP_DIR/manual/)
php tools/migrate.php new add vehicle model   # creates the next file: config/migrations/V011__add_vehicle_model.sql
php tools/migrate.php --db=vendhan_copy  # rehearse on a copy first
```

To change the database: `migrate.php new …`, write the SQL, make the **same change in `config/schema.sql`**,
run `php tools/migrate.php`, commit both files. Never edit a migration that was already applied — add a new one.
(`baseline [N]` marks migrations as applied without running them — only for a database that already has them.)

## Database backups

`tools/backup.php` dumps the whole database (`mysqldump`, gzipped, checked for completeness) into `BACKUP_DIR`
(default `~/vendhan-backups`, outside the web root and **not in git** — it holds customer data):

| Folder | When | Kept |
|--------|------|------|
| `daily/` | every night by cron | `BACKUP_KEEP_DAYS` (30) |
| `monthly/` | first backup of each month | `BACKUP_KEEP_MONTHS` (12) |
| `manual/` | `--label=…` or before migrations | until you delete them |

```
crontab -e      # add:
0 23 * * * /usr/bin/php /var/www/vendhan/tools/backup.php >> $HOME/vendhan-backups/backup.log 2>&1

php tools/backup.php --list                    # show backups
php tools/backup.php --label=before_big_change # one-off backup
gunzip -c ~/vendhan-backups/daily/vendhan_2026-11-13_2300.sql.gz | mysql -u root -p vendhan   # RESTORE (overwrites!)
```

Bill PDFs (`bills/`) and uploads (`assets/uploads/`) are files, not in the database — copy those folders too
if you move the shop to another machine (they can be regenerated except uploads).

### Serving it

- Easiest: it already works at `http://<server>/vendhan/` through the default site.
- Cleaner: install the bundled vhost —
  ```
  sudo cp /var/www/vendhan/vendhan.conf /etc/apache2/sites-available/
  sudo a2ensite vendhan && sudo systemctl reload apache2
  ```

## Public website (front page)

`/vendhan/` (root `index.php`) is a public one-page website for the shop — no login. The billing software's
software lives entirely under **`/vendhan/admin/`**: dashboard `admin/index.php`, sign-in `admin/login.php` (also linked in the
website footer; the old `/vendhan/login.php` redirects there), and every module folder — `admin/invoices/` (Quick Bill, bills, day bills),
`admin/quotations/`, `admin/items/`, `admin/purchases/`, `admin/customers/`, `admin/suppliers/`, `admin/expenses/`, `admin/reminders/`,
`admin/reports/`, `admin/settings/`, `admin/site/` and the JSON helpers in `admin/api/`. Shared code stays in `includes/`, `config/`, `assets/`.

- **Manage it** in the sidebar → **Website** (`admin/site/index.php`, privilege `site.manage`; staff role has it off by default).
  Tabs: Theme & colours (light / dark / auto, visitor switch, colour presets, font, corner roundness, animations),
  Sections & order (show / hide / reorder), Hero, Numbers, Products, Why choose us, Brands, About, Gallery, Reviews,
  Call-to-action, Contact & footer, Google & sharing. Every tab has "Reset to original".
- **Shop name, logo, phone, email, address, GSTIN** always come from Settings → Company.
- Content is one JSON setting, `site_content`, merged over the defaults in `includes/site.php`.
- Text can use live numbers: `{parts}` `{brands}` `{categories}` `{customers}` `{years}` (from the stock / bills tables).
- Pictures: built-in artwork `assets/site/img/*.svg`, or uploads re-encoded to WEBP in `assets/uploads/site/`
  (unused uploads are deleted on save). Front-end files: `assets/site/site.css`, `assets/site/site.js`.
- The enquiry form and "Ask price" links open WhatsApp to the shop number (nothing is stored on the server).

## Tamil / English

Every page of the website and the admin has a **தமிழ் | EN** switch (top bar, website menu, sign-in page). Each browser
remembers its choice; until then the shop default from **Settings → Language** is used.

- Tamil phrases live in `lang/ta.txt` (one line per phrase: `English<TAB>Tamil`; `{x}` matches any text, e.g. a bill number).
  The finished page is translated on the server (`includes/lang.php`, PHP 8.4 HTML parser); text that scripts add later
  (popups, search lists, alert / confirm) is translated in the browser by `assets/js/lang.js` from the same dictionary.
- **Settings → Language** (privilege `settings.language`, off for Staff): default language, Tamil for the website's own
  text, and the shop's own word changes (saved in the `lang_custom_ta` setting; they win over `lang/ta.txt`).
- Mark text that must never be translated (names, codes) with `translate="no"`. Use `__('Phrase')` in PHP for text
  that is not part of a page (e.g. a WhatsApp message).
- **Tamil PDF bills**: Settings → Company → *Bill language* (`bill_lang` = en / ta). GST invoice (both designs), day bill
  and 80 mm receipt: labels, totals and the amount in words (`amount_words_ta()`) print in Tamil (`includes/pdf_lang.php`).
  dompdf cannot join Tamil letters, so Tamil words are drawn by pango (Imagick) as small pictures sized in `em`; drawn
  words are cached in `<tmp>/vendhan-pdf-ta/`. A Tamil bill takes about twice as long to make the first time (~8–10 s).
  Names, addresses and product names print as typed. Statements and GST reports stay English.
- The setup wizard (`install.php`) is English only.

## Modules

| Menu        | What it does |
|-------------|--------------|
| Dashboard   | Today's sale, collections, expenses, receivables/payables, low stock, due service reminders |
| Billing     | GST invoices & cash bills. Reduces stock, tracks paid/partial/unpaid, print & WhatsApp share. Optional auto service reminder per bill. |
| Quotations  | Create/print/share quotes, mark accepted, one-click **Convert to Bill** |
| Stock       | Items with **unique part number**, brand/category/HSN, buy/sell/MRP, reorder level, rack. CSV import (`items-import-template.csv`), stock adjust, movement ledger |
| Purchases   | Supplier purchase entry — adds stock, updates cost/price, records payment |
| Customers   | Ledger, outstanding balance, collect payment, service reminders, WhatsApp due reminder |
| Suppliers   | Ledger, pending dues, record payments |
| Expenses    | Category-wise expense tracker with date-range totals |
| Reminders   | Service reminders (oil / battery / tyre / general) + payment-due list, all as WhatsApp click-to-send links; sent log |
| Reports     | Daily sale, GST output summary by rate, collection by mode, item-wise profit, period P&L |
| Settings    | Company/invoice config, WhatsApp message templates, expense categories, users |

### Professional-edition modules (V035–V039)

Each module's pages say "needs the database update" and hide from the menu until its migration has run.

| Menu | What it does | Code |
|------|--------------|------|
| Sales → Returns | **Sales return / credit note** (CN/…) from a bill (rate after the bill's discounts, can't return more than sold) or without one. Stock back in (or "damaged"), off the customer's due — or refunded (a negative customer payment; walk-ins always). Counts in the bill's status, ledger, GST (CDNR / B2C). A bill with returns can't be edited or cancelled until they are deleted. | `includes/credit_notes.php`, V035 |
| Sales → Proforma / Challans | **Proforma invoice** (PI/…) and **delivery challan** (DC/…, vehicle no.) are kinds of the quotation (`quotations.doc_kind`): same form, print, Convert to Bill (now in the shop's own bill series). A challan's goods leave stock when saved, come back when cancelled, and move to the bill on conversion (not taken out twice). | `includes/sales_docs.php`, V036 |
| Reports → GST Returns | **GSTR-1** (B2B, B2CL, B2CS, CDNR, CDNUR, HSN B2B / B2C, documents) with a ZIP of CSVs for the GST offline tool, and **GSTR-3B** (3.1, 3.2, ITC less purchase returns, cash to pay after set-off, rule 88A). | `includes/gstr.php` |
| Reports → Profit & Loss / Day Book | Trading + P&L statement (opening / closing stock at purchase price, purchases less returns, sales less returns, expenses by category). Day book: every bill, payment, purchase, return, expense of a day with money by mode. | `admin/reports/pnl.php`, `daybook.php` |
| Money → Cash & Bank | Cash in hand + bank accounts (payment modes mapped to a bank), running books, money entries (deposit, withdraw, owner's money, charges), **cheque register** (pending / cleared → in the bank book / bounced → reversed on the party's account). | `includes/books.php`, V037 |
| Purchases → Orders | **Purchase orders** (PO/…), WhatsApp / print to the supplier; "Receive goods" fills the purchase entry with what is still to come; partial → received. | `includes/purchase_orders.php`, V038 |
| Stock → Godowns | **Godowns**: the main godown holds everything not in another one; each user works in one godown (top-bar switch) and their bills / purchases move its stock; stock per godown, transfers. | `includes/godowns.php`, V039 |

Tests: `php tests/credit_notes.php`, `php tests/mybillbook.php`.

## WhatsApp reminders

Uses **click-to-send** `wa.me` links — no API or paid gateway. Clicking a WhatsApp
button opens WhatsApp (Web or app) with the message pre-filled to the customer's
number; staff press send. Message wording is editable in **Settings → WhatsApp
Messages** with placeholders `{name} {vehicle} {due} {company} {phone} {amount}`.

## UI theme

The admin UI uses **[Hope UI](https://github.com/iqonicdesignofficial/hope-ui-html-admin-dashboard)**
(Bootstrap 5, MIT licensed). Its assets are vendored under `assets/hope-ui/`
(CSS/JS/vendor/images + `LICENSE`). The layout lives in `includes/header.php`
(sidebar + top navbar) and `includes/footer.php` (script bundle). App-specific
overrides are in `assets/css/app.css`. Bootstrap's JS is bundled inside
`assets/hope-ui/js/core/libs.min.js`, so pages no longer pull Bootstrap from a CDN
(Bootstrap Icons is still a CDN font). To update the theme, re-copy `dist/assets/`
from a newer Hope UI release into `assets/hope-ui/`.

**Shop logo** — upload one under **Settings → Company & Invoice → Shop Logo**
(PNG/JPG/WEBP/GIF, max 2 MB). It's stored at `assets/uploads/logo.<ext>` with the
path in the `company_logo` setting, and appears on printed **invoices**,
**quotations** and **reports**, plus the sidebar / login screen. "Remove logo"
clears it. The `assets/uploads/` folder must be writable by the web server
(`www-data`) — it's created `chmod 777`; tighten to `chown www-data` if you can.

**Fallback logo / favicon** live in `assets/img/` — `logo-default.png` (the software provider's
mark, shown until the shop uploads its own logo in Settings → Company) and `favicon-32.png` /
`favicon-192.png` / `favicon.ico` / `apple-touch-icon.png` made from it. An uploaded shop logo
replaces all of them automatically (sidebar, login, website, browser tab, bills).

## Notes

- GST: per-line GST rate; CGST+SGST for local sales, IGST when "Inter-state" is
  ticked (auto-set from customer state code vs company state code).
- Profit report uses each item's current `purchase_price` as cost — keep purchase
  entries up to date for accurate margins.
- Bill cancellation (admin only) restores stock.

## Purchase from bill photo

Purchases → **From Bill Photo** (or **Upload bill photo** on the New Purchase page). Take or choose a photo of a
supplier bill; it is read by Anthropic's Claude API (the image is sent to Anthropic). You then review it beside
the photo, pick supplier/item matches, resolve total differences and duplicate warnings, and confirm.
Nothing is written to purchases, items, suppliers or stock until you confirm.

One-time setup:

1. `sudo mkdir -p /var/lib/vendhan/bills && sudo chown www-data:www-data /var/lib/vendhan/bills && sudo chmod 750 /var/lib/vendhan/bills`
2. `cp config/local.sample.php config/local.php` and set `ANTHROPIC_API_KEY` (or set the env var).
3. Existing databases: `php tools/migrate.php` (adds the `purchase_bill_drafts` table, V001).

Without an API key the feature still works as "photo beside manual entry". Tests: `php tests/run.php`
(uses a throwaway `vendhan_test` database).
