<?php
// Copy to config/local.php and fill in. config/local.php is NOT part of the source code:
// it is listed in .gitignore — never commit it or share it.
// Every value can instead come from an environment variable of the same name.

// ---- Database (required)
defined('DB_HOST') || define('DB_HOST', 'localhost');
defined('DB_PORT') || define('DB_PORT', 3306);
defined('DB_NAME') || define('DB_NAME', 'billing');   // keep "defined() ||": the tests use their own database
defined('DB_USER') || define('DB_USER', 'root');
defined('DB_PASS') || define('DB_PASS', '');

// ---- Daily database backups (tools/backup.php, run from cron)
// Folder OUTSIDE the web root, writable by the user that runs cron.
// defined('BACKUP_DIR') || define('BACKUP_DIR', '/home/<user>/vendhan-backups');
// defined('BACKUP_KEEP_DAYS') || define('BACKUP_KEEP_DAYS', 30);     // daily dumps kept this many days
// defined('BACKUP_KEEP_MONTHS') || define('BACKUP_KEEP_MONTHS', 12);   // plus one dump per month kept this many months

// ---- Photo-based purchase bill entry
// Anthropic API key (https://console.anthropic.com/). Bill photos are sent to Anthropic's API for reading when this is set.
defined('ANTHROPIC_API_KEY') || define('ANTHROPIC_API_KEY', '');

// Private folder for bill photos. Must be OUTSIDE the web root and writable by www-data:
//   sudo mkdir -p /var/lib/vendhan/bills && sudo chown www-data:www-data /var/lib/vendhan/bills && sudo chmod 750 /var/lib/vendhan/bills
// defined('BILL_STORAGE_DIR') || define('BILL_STORAGE_DIR', '/var/lib/vendhan/bills');

// Optional: model used to read bills.
// defined('BILL_OCR_MODEL') || define('BILL_OCR_MODEL', 'claude-haiku-5-5');   // cheapest; claude-sonnet-5-5 / claude-opus-5-5 read hard bills better

// ---- GSTIN search on the supplier form: fills legal name, trade name, address, state from the GST records.
// Cashfree Verification (https://merchant.cashfree.com → Secure ID → Developers → API keys). Charged per search.
// Cashfree needs this server's IP whitelisted (Developers → Whitelisting), or the 2FA public key below.
// defined('CASHFREE_CLIENT_ID') || define('CASHFREE_CLIENT_ID', '');
// defined('CASHFREE_CLIENT_SECRET') || define('CASHFREE_CLIENT_SECRET', '');
// defined('CASHFREE_ENV') || define('CASHFREE_ENV', 'production');   // or 'sandbox' with test keys
// defined('CASHFREE_PUBLIC_KEY') || define('CASHFREE_PUBLIC_KEY', '/home/<user>/cashfree_public_key.pem');   // only if 2FA public key is on

// ---- Phone notifications (app 1.28+, includes/fcm.php): the Firebase service-account key, OUTSIDE the website folder
// defined('FIREBASE_SA_FILE') || define('FIREBASE_SA_FILE', '/home/<user>/vendhan-data/firebase-sa.json');

// ---- Licence (Demo / Professional / Enterprise — includes/licence.php)
// Address of the licence server; licence keys are checked there.
// defined('LICENCE_SERVER_URL') || define('LICENCE_SERVER_URL', 'https://<licence server>/licence_api.php');
// Support chat ("Message your software provider", every edition): the licence server's address. Set '' to turn it off.
// defined('SUPPORT_SERVER_URL') || define('SUPPORT_SERVER_URL', 'https://<licence server>/');
// ONLY on the licence server itself (never on a customer's copy): the secret that signs licences.
// defined('LICENCE_SIGN_SECRET') || define('LICENCE_SIGN_SECRET', '<base64 secret key>');

// ---- Many companies on one copy and one database (billora.codewemedia.com — includes/tenant.php)
// Companies register at register.php (website) or in the app; each lives at https://<host>/<code>/ with its own tables (c_<code>_…).
// defined('MULTI_COMPANY') || define('MULTI_COMPANY', true);
// defined('TRIAL_DAYS') || define('TRIAL_DAYS', 14);                 // free trial of a new company, then the website and app lock
// defined('BILL_STORAGE_BASE') || define('BILL_STORAGE_BASE', '/home/<user>/vendhan-data/billora/bill-photos');   // + /c/<code>
// Email for registration codes. Without MAIL_SMTP_HOST PHP mail() is used.
// defined('MAIL_FROM') || define('MAIL_FROM', 'no-reply@codewemedia.com');
// defined('MAIL_FROM_NAME') || define('MAIL_FROM_NAME', 'Billora');
// defined('MAIL_SMTP_HOST') || define('MAIL_SMTP_HOST', 'smtp.hostinger.com');
// defined('MAIL_SMTP_PORT') || define('MAIL_SMTP_PORT', 465);
// defined('MAIL_SMTP_USER') || define('MAIL_SMTP_USER', 'no-reply@codewemedia.com');
// defined('MAIL_SMTP_PASS') || define('MAIL_SMTP_PASS', '<mailbox password>');

// Licence server only: read the billora copy's database for Licence → Customers → Billora companies (read-only use)
// defined('BILLORA_DB_NAME') || define('BILLORA_DB_NAME', '<billora database>');
// defined('BILLORA_DB_USER') || define('BILLORA_DB_USER', '<billora database user>');
// defined('BILLORA_DB_PASS') || define('BILLORA_DB_PASS', '<password>');
// defined('BILLORA_URL') || define('BILLORA_URL', 'https://billora.codewemedia.com/');
// (Licence Customers → delete a Billora company also moves its folders next to the backup)
// defined('BILLORA_DIR') || define('BILLORA_DIR', '/home/<user>/domains/<domain>/public_html/billora');
// defined('BILLORA_BILL_STORAGE_BASE') || define('BILLORA_BILL_STORAGE_BASE', '/home/<user>/vendhan-data/billora/bill-photos');

// Android app download link on this site ('' = none). Default: the one central place, always the latest version.
// defined('APP_DOWNLOAD_URL') || define('APP_DOWNLOAD_URL', 'https://codewemedia.com/downloads/billora');
// Multi-company copy that is also the provider's product page under another address (index.html served for these hosts):
// defined('PRODUCT_PAGE_HOSTS') || define('PRODUCT_PAGE_HOSTS', 'codewemedia.com,www.codewemedia.com');

// Licence server only: private folder of Settings → Configure (old config files, SSH / FTP details). Default: next to BILL_STORAGE_DIR.
// defined('CONFIGURE_DIR') || define('CONFIGURE_DIR', '/home/<user>/vendhan-data/vendhan/configure');
