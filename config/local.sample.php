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
// defined('BILL_OCR_MODEL') || define('BILL_OCR_MODEL', 'claude-opus-5-5');

// ---- Licence (Demo / Professional / Enterprise — includes/licence.php)
// Address of the licence server; licence keys are checked there.
// defined('LICENCE_SERVER_URL') || define('LICENCE_SERVER_URL', 'https://<licence server>/licence_api.php');
// Support chat ("Message your software provider", every edition): the licence server's address. Set '' to turn it off.
// defined('SUPPORT_SERVER_URL') || define('SUPPORT_SERVER_URL', 'https://<licence server>/');
// ONLY on the licence server itself (never on a customer's copy): the secret that signs licences.
// defined('LICENCE_SIGN_SECRET') || define('LICENCE_SIGN_SECRET', '<base64 secret key>');
