-- Vendhan Spare Parts Billing Software - Schema
-- MySQL 8.0+  /  DB: vendhan

SET FOREIGN_KEY_CHECKS = 0;

-- Versioned migrations applied to this database (tools/migrate.php). This file is the FULL current schema:
-- a fresh install loads it and marks every file in config/migrations/ as applied (install.php).
CREATE TABLE IF NOT EXISTS schema_migrations (
  version     INT PRIMARY KEY,
  name        VARCHAR(150) NOT NULL,
  checksum    CHAR(64) NOT NULL,
  applied_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  baseline    TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(100) NOT NULL,
  username      VARCHAR(50)  NOT NULL UNIQUE,
  email         VARCHAR(150) NULL DEFAULT NULL UNIQUE,    -- V046: sign in with email (includes/login_directory.php)
  password_hash VARCHAR(255) NOT NULL,
  role          VARCHAR(40) NOT NULL DEFAULT 'staff',     -- roles.slug
  party_scope   TINYINT(1) NOT NULL DEFAULT 0,            -- V047: 1 = sees only its own customers / suppliers (user_parties)
  item_scope    TINYINT(1) NOT NULL DEFAULT 0,            -- V060: 1 = sees only its own products (user_parties 'item')
  route_any_customer TINYINT(1) NOT NULL DEFAULT 0,       -- V061: may visit customers not in today's plan
  active        TINYINT(1) NOT NULL DEFAULT 1,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  photo         MEDIUMBLOB DEFAULT NULL,                   -- V056: small photo (Settings → Users; app lock screen, reviews)
  dob               DATE         NULL DEFAULT NULL,        -- V058: profile + ID card
  blood_group       VARCHAR(5)   NULL DEFAULT NULL,
  phone             VARCHAR(20)  NULL DEFAULT NULL,
  address           VARCHAR(255) NULL DEFAULT NULL,
  emergency_contact VARCHAR(120) NULL DEFAULT NULL,
  id_no             VARCHAR(30)  NULL DEFAULT NULL,        -- <shop code>-<year>-<nnnn>
  applock_required  TINYINT(1)   NULL DEFAULT NULL,        -- V058: NULL = on (default); 0 = may switch it off on the phone
  applock_bio       TINYINT(1)   NOT NULL DEFAULT 1,       -- may unlock with the fingerprint
  applock_reset_at  DATETIME     NULL DEFAULT NULL,        -- Reset PIN: phones set up before this ask for the password again
  UNIQUE KEY uq_users_id_no (id_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V047: customers / suppliers a login with party_scope = 1 may see (includes/party_scope.php)
CREATE TABLE IF NOT EXISTS user_parties (
  user_id    INT NOT NULL,
  party_type ENUM('customer','supplier','item') NOT NULL,   -- 'item': V060
  party_id   INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, party_type, party_id),
  INDEX (party_type, party_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS settings (
  k VARCHAR(60) PRIMARY KEY,
  v TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS items (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  item_no        INT NULL UNIQUE,                      -- permanent number, last part of the part number
  part_number    VARCHAR(80)  NOT NULL UNIQUE,         -- auto: VEN + 3 brand + 3 category letters + item_no
  mfr_part_no    VARCHAR(80)  DEFAULT NULL,            -- supplier's / manufacturer's own part number
  barcode        VARCHAR(40)  DEFAULT NULL,            -- printed barcode (EAN) — scan to bill
  name           VARCHAR(180) NOT NULL,
  base_name      VARCHAR(180) DEFAULT NULL,            -- grocery: product name without the pack size
  pack_size      VARCHAR(30)  DEFAULT NULL,            -- grocery: 50 GM, 1 KG, 500 ML …
  group_id       INT NULL DEFAULT NULL,                -- grocery: all pack sizes of one product share the id of the first size
  brand          VARCHAR(100) DEFAULT NULL,
  category       VARCHAR(100) DEFAULT NULL,
  supplier_id    INT NULL DEFAULT NULL,                -- usual supplier (product form)
  hsn_code       VARCHAR(20)  DEFAULT NULL,
  unit           VARCHAR(20)  NOT NULL DEFAULT 'Nos',
  gst_rate       DECIMAL(5,2) NOT NULL DEFAULT 18.00,
  purchase_price DECIMAL(12,4) NOT NULL DEFAULT 0,   -- prices are stored before GST
  sale_price     DECIMAL(12,4) NOT NULL DEFAULT 0,
  dealer_price   DECIMAL(12,4) NOT NULL DEFAULT 0,   -- 0 = use sale_price for dealers too
  mrp            DECIMAL(12,2) NOT NULL DEFAULT 0,   -- MRP always includes GST
  price_includes_gst TINYINT(1) NOT NULL DEFAULT 0,  -- enter/show this item's prices including GST
  stock_qty      DECIMAL(12,3) NOT NULL DEFAULT 0,
  reorder_level  DECIMAL(12,3) NOT NULL DEFAULT 0,
  rack_location  VARCHAR(60)  DEFAULT NULL,
  active         TINYINT(1) NOT NULL DEFAULT 1,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  has_serial     TINYINT(1) NOT NULL DEFAULT 0,             -- V031: every unit has its own serial number (battery …)
  warranty_months SMALLINT UNSIGNED DEFAULT NULL,           -- V075: warranty from the bill date
  INDEX (name), INDEX (brand), INDEX (category), INDEX (mfr_part_no), INDEX (supplier_id), INDEX (group_id), INDEX (barcode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stock_movements (
  id         BIGINT AUTO_INCREMENT PRIMARY KEY,
  item_id    INT NOT NULL,
  godown_id  INT NULL DEFAULT NULL,                    -- V039: godown the stock moved in (NULL = main godown)
  type       ENUM('purchase','sale','adjustment','sale_return','purchase_return','opening','free','waste','transfer') NOT NULL,
  qty_change DECIMAL(12,3) NOT NULL,
  balance    DECIMAL(12,3) NOT NULL DEFAULT 0,
  ref_type   VARCHAR(30) DEFAULT NULL,
  ref_id     BIGINT DEFAULT NULL,
  note       VARCHAR(255) DEFAULT NULL,
  created_by INT DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (item_id), INDEX (created_at), INDEX (ref_type, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS suppliers (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(150) NOT NULL,
  legal_name      VARCHAR(200) DEFAULT NULL,          -- V065: legal name as per GST (name = trade name)
  phone           VARCHAR(20) DEFAULT NULL,
  phone2          VARCHAR(20) DEFAULT NULL,           -- V034: second phone
  gstin           VARCHAR(20) DEFAULT NULL,
  state_code      VARCHAR(2)  DEFAULT NULL,
  address         VARCHAR(400) DEFAULT NULL,
  opening_balance DECIMAL(12,2) NOT NULL DEFAULT 0,   -- +ve = we owe them
  customer_id     INT NULL DEFAULT NULL,              -- V025: the same party as this customer (one account)
  active          TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (name), UNIQUE KEY uq_supplier_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS customers (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(150) NOT NULL,
  legal_name      VARCHAR(200) DEFAULT NULL,          -- legal name as per GST (name = trade name); required for dealers
  customer_type   ENUM('retail','dealer') NOT NULL DEFAULT 'retail',
  day_bill        TINYINT(1) NOT NULL DEFAULT 0,      -- GST bills go as receipts of the DIRECT CUSTOMERS day bill (no GSTIN only)
  phone           VARCHAR(20) DEFAULT NULL,
  whatsapp        VARCHAR(20) DEFAULT NULL,
  gstin           VARCHAR(20) DEFAULT NULL,
  state_code      VARCHAR(2)  DEFAULT NULL,
  address         VARCHAR(400) DEFAULT NULL,
  vehicle_no      VARCHAR(20) DEFAULT NULL,
  vehicle_model   VARCHAR(80) DEFAULT NULL,
  opening_balance DECIMAL(12,2) NOT NULL DEFAULT 0,   -- +ve = they owe us
  active          TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  latitude        DECIMAL(10,7) NULL DEFAULT NULL,    -- V044: where the customer's shop is (photo: party_files kind 'shop')
  longitude       DECIMAL(10,7) NULL DEFAULT NULL,
  INDEX (name), INDEX (phone), INDEX (vehicle_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS purchases (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT NOT NULL,
  bill_no     VARCHAR(60) DEFAULT NULL,
  bill_date   DATE NOT NULL,
  subtotal    DECIMAL(12,2) NOT NULL DEFAULT 0,
  gst_amount  DECIMAL(12,2) NOT NULL DEFAULT 0,
  other_charges DECIMAL(12,2) NOT NULL DEFAULT 0,
  total       DECIMAL(12,2) NOT NULL DEFAULT 0,
  paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  notes       VARCHAR(400) DEFAULT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (supplier_id), INDEX (bill_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS purchase_items (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  purchase_id BIGINT NOT NULL,
  item_id     INT NOT NULL,
  part_number VARCHAR(80) DEFAULT NULL,
  description VARCHAR(200) DEFAULT NULL,
  qty         DECIMAL(12,3) NOT NULL DEFAULT 0,
  free_qty    DECIMAL(12,3) NOT NULL DEFAULT 0,         -- free from the supplier (10 + 1): into stock, not charged
  rate        DECIMAL(12,2) NOT NULL DEFAULT 0,
  gst_rate    DECIMAL(5,2) NOT NULL DEFAULT 0,
  amount      DECIMAL(12,2) NOT NULL DEFAULT 0,
  batch_no    VARCHAR(40) DEFAULT NULL,
  expiry_date DATE DEFAULT NULL,
  serials     TEXT DEFAULT NULL,                         -- V031: serial numbers of the units (one per line)
  INDEX (purchase_id), INDEX (item_id), INDEX (expiry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS supplier_payments (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT NOT NULL,
  purchase_id BIGINT DEFAULT NULL,
  amount      DECIMAL(12,2) NOT NULL,
  mode        VARCHAR(20) NOT NULL DEFAULT 'Cash',
  paid_on     DATE NOT NULL,
  note        VARCHAR(255) DEFAULT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  account_id  INT NULL DEFAULT NULL,                    -- V072: bank account of the money (NULL = by payment mode)
  INDEX (supplier_id), INDEX (paid_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS day_bills (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  invoice_no  VARCHAR(40) NOT NULL UNIQUE,          -- reserved GST bill number, e.g. VEN2026-27/26
  bill_date   DATE NOT NULL,
  status      ENUM('open','closed','void') NOT NULL DEFAULT 'open',   -- void = closed with no receipts left
  next_seq    INT NOT NULL DEFAULT 1,               -- next receipt letter: 1 = A, 2 = B …
  auto_closed TINYINT(1) NOT NULL DEFAULT 0,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_at   DATETIME DEFAULT NULL,
  closed_by   INT DEFAULT NULL,
  INDEX (bill_date, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoices (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  invoice_no    VARCHAR(40) NOT NULL UNIQUE,
  invoice_type  ENUM('gst','non_gst') NOT NULL DEFAULT 'gst',
  account_only  TINYINT(1) NOT NULL DEFAULT 0,       -- customer's account only (imported credit book): not in sales / GST / stock reports
  day_bill_id   INT NULL DEFAULT NULL,              -- receipt (26A…) of a DIRECT CUSTOMERS day bill
  customer_id   INT DEFAULT NULL,
  customer_name VARCHAR(150) DEFAULT NULL,
  customer_phone VARCHAR(20) DEFAULT NULL,
  customer_note VARCHAR(200) NULL DEFAULT NULL,      -- DIRECT CUSTOMERS: who actually bought (printed under the name)
  invoice_date  DATE NOT NULL,
  gst_period    CHAR(7) NULL DEFAULT NULL,           -- late bill (…/12LT001): GST return month (YYYY-MM) it is reported in; NULL = its own month
  order_date    DATE NULL DEFAULT NULL,             -- customer's order date (optional, printed when set)
  vehicle_no    VARCHAR(20) NULL DEFAULT NULL,       -- motor vehicle no. (transport), printed on the Tally-style bill
  lr_no         VARCHAR(40) NULL DEFAULT NULL,       -- bill of lading / LR-RR no.
  is_interstate TINYINT(1) NOT NULL DEFAULT 0,
  prices_include_gst TINYINT(1) NOT NULL DEFAULT 0,   -- rates were entered including GST (stored line rates are before GST)
  subtotal      DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount      DECIMAL(12,2) NOT NULL DEFAULT 0,
  taxable_value DECIMAL(12,2) NOT NULL DEFAULT 0,
  cgst          DECIMAL(12,2) NOT NULL DEFAULT 0,
  sgst          DECIMAL(12,2) NOT NULL DEFAULT 0,
  igst          DECIMAL(12,2) NOT NULL DEFAULT 0,
  round_off     DECIMAL(6,2) NOT NULL DEFAULT 0,
  total         DECIMAL(12,2) NOT NULL DEFAULT 0,
  paid_amount   DECIMAL(12,2) NOT NULL DEFAULT 0,
  payment_mode  VARCHAR(20) NOT NULL DEFAULT 'Cash',
  status        ENUM('paid','partial','unpaid') NOT NULL DEFAULT 'unpaid',
  notes         VARCHAR(400) DEFAULT NULL,
  created_by    INT DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,   -- payments change it; saved PDF (with pay QR) is rebuilt
  account_id  INT NULL DEFAULT NULL,                    -- V072: bank account of the money (NULL = by payment mode)
  INDEX (customer_id), INDEX (invoice_date), INDEX (status), INDEX (day_bill_id), INDEX idx_gst_period (gst_period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoice_items (
  id             BIGINT AUTO_INCREMENT PRIMARY KEY,
  invoice_id     BIGINT NOT NULL,
  item_id        INT DEFAULT NULL,
  part_number    VARCHAR(80) DEFAULT NULL,
  description    VARCHAR(200) NOT NULL,
  hsn_code       VARCHAR(20) DEFAULT NULL,
  qty            DECIMAL(12,3) NOT NULL DEFAULT 0,
  rate           DECIMAL(12,4) NOT NULL DEFAULT 0,
  discount       DECIMAL(12,2) NOT NULL DEFAULT 0,
  gst_rate       DECIMAL(5,2) NOT NULL DEFAULT 0,
  taxable_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  cgst           DECIMAL(12,2) NOT NULL DEFAULT 0,
  sgst           DECIMAL(12,2) NOT NULL DEFAULT 0,
  igst           DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount         DECIMAL(12,2) NOT NULL DEFAULT 0,
  serials     TEXT DEFAULT NULL,                         -- V031: serial numbers of the units (one per line)
  INDEX (invoice_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS customer_payments (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  invoice_id  BIGINT DEFAULT NULL,
  amount      DECIMAL(12,2) NOT NULL,
  mode        VARCHAR(20) NOT NULL DEFAULT 'Cash',
  paid_on     DATE NOT NULL,
  note        VARCHAR(255) DEFAULT NULL,
  account_only TINYINT(1) NOT NULL DEFAULT 0,          -- imported credit book: left out of collection reports
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  account_id  INT NULL DEFAULT NULL,                    -- V072: bank account of the money (NULL = by payment mode)
  INDEX (customer_id), INDEX (paid_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- goods bought from a customer: into stock, credited to the customer's account
CREATE TABLE IF NOT EXISTS customer_goods (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  entry_no    VARCHAR(30) NOT NULL,
  entry_date  DATE NOT NULL,
  total       DECIMAL(12,2) NOT NULL DEFAULT 0,
  note        VARCHAR(255) DEFAULT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (customer_id), INDEX (entry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS customer_goods_items (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  goods_id    INT NOT NULL,
  item_id     INT NOT NULL,
  part_number VARCHAR(80) DEFAULT NULL,
  description VARCHAR(255) NOT NULL,
  qty         DECIMAL(12,3) NOT NULL,
  rate        DECIMAL(12,2) NOT NULL,
  amount      DECIMAL(12,2) NOT NULL,
  INDEX (goods_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS quotations (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  quote_no    VARCHAR(40) NOT NULL UNIQUE,
  doc_kind    ENUM('quote','proforma','challan') NOT NULL DEFAULT 'quote',   -- V036: quotation / proforma invoice / delivery challan
  customer_id INT DEFAULT NULL,
  customer_name VARCHAR(150) DEFAULT NULL,
  customer_phone VARCHAR(20) DEFAULT NULL,
  quote_date  DATE NOT NULL,
  valid_until DATE DEFAULT NULL,
  vehicle_no  VARCHAR(20) NULL DEFAULT NULL,                 -- V036: delivery challan
  is_interstate TINYINT(1) NOT NULL DEFAULT 0,
  subtotal    DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount    DECIMAL(12,2) NOT NULL DEFAULT 0,
  gst_amount  DECIMAL(12,2) NOT NULL DEFAULT 0,
  total       DECIMAL(12,2) NOT NULL DEFAULT 0,
  status      ENUM('pending','accepted','rejected','converted') NOT NULL DEFAULT 'pending',
  converted_invoice_id BIGINT DEFAULT NULL,
  notes       VARCHAR(400) DEFAULT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  visit_id    BIGINT NULL DEFAULT NULL,                      -- V062: taken at a route visit
  client_uuid VARCHAR(40) NULL DEFAULT NULL,                 -- V062: made on the phone (a retry never makes two)
  seen_at     DATETIME NULL DEFAULT NULL,                    -- V062: admin opened it (the route user can no longer change it)
  seen_by     INT NULL DEFAULT NULL,
  INDEX (customer_id), INDEX (quote_date), INDEX (status), INDEX idx_doc_kind (doc_kind),
  UNIQUE KEY uq_quote_uuid (client_uuid), INDEX idx_quote_visit (visit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS quotation_items (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  quotation_id  BIGINT NOT NULL,
  item_id       INT DEFAULT NULL,
  part_number   VARCHAR(80) DEFAULT NULL,
  description   VARCHAR(200) NOT NULL,
  hsn_code      VARCHAR(20) DEFAULT NULL,
  qty           DECIMAL(12,3) NOT NULL DEFAULT 0,
  rate          DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount      DECIMAL(12,2) NOT NULL DEFAULT 0,
  gst_rate      DECIMAL(5,2) NOT NULL DEFAULT 0,
  amount        DECIMAL(12,2) NOT NULL DEFAULT 0,
  INDEX (quotation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS expense_categories (
  id   INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS expenses (
  id         BIGINT AUTO_INCREMENT PRIMARY KEY,
  category   VARCHAR(80) NOT NULL,
  amount     DECIMAL(12,2) NOT NULL,
  spent_on   DATE NOT NULL,
  paid_to    VARCHAR(150) DEFAULT NULL,
  mode       VARCHAR(20) NOT NULL DEFAULT 'Cash',
  note       VARCHAR(300) DEFAULT NULL,
  created_by INT DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  photo      MEDIUMBLOB DEFAULT NULL,                    -- V057: receipt photo (JPEG) from the app
  account_id  INT NULL DEFAULT NULL,                    -- V072: bank account of the money (NULL = by payment mode)
  INDEX (spent_on), INDEX (category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS service_reminders (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  customer_id   INT NOT NULL,
  invoice_id    BIGINT DEFAULT NULL,
  service_type  ENUM('oil','battery','tyre','general') NOT NULL DEFAULT 'general',
  vehicle_no    VARCHAR(20) DEFAULT NULL,
  last_service_date DATE DEFAULT NULL,
  due_date      DATE NOT NULL,
  note          VARCHAR(300) DEFAULT NULL,
  status        ENUM('pending','sent','done','cancelled') NOT NULL DEFAULT 'pending',
  last_sent_at  DATETIME DEFAULT NULL,
  created_by    INT DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (customer_id), INDEX (due_date), INDEX (status), INDEX (service_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS reminder_log (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  reminder_kind ENUM('service','payment_due') NOT NULL,
  customer_id   INT DEFAULT NULL,
  ref_id        BIGINT DEFAULT NULL,
  phone         VARCHAR(20) DEFAULT NULL,
  message       TEXT,
  sent_by       INT DEFAULT NULL,
  sent_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (customer_id), INDEX (sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Photo-based purchase bill entry: one row per uploaded supplier bill photo.
-- Nothing in purchases / items / stock changes until the draft is confirmed.
CREATE TABLE IF NOT EXISTS purchase_bill_drafts (
  id             BIGINT AUTO_INCREMENT PRIMARY KEY,
  image_file     VARCHAR(80)  NOT NULL,            -- random file name inside BILL_STORAGE_DIR
  image_sha256   CHAR(64)     NOT NULL,
  status         ENUM('uploaded','extracted','failed','saved','discarded') NOT NULL DEFAULT 'uploaded',
  extracted_json MEDIUMTEXT   DEFAULT NULL,        -- normalised extraction result
  error          VARCHAR(400) DEFAULT NULL,        -- user-facing extraction error
  purchase_id    BIGINT       DEFAULT NULL,        -- set when confirmed and saved
  created_by     INT          DEFAULT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (status), INDEX (purchase_id), INDEX (image_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS = 1;

-- Every change to a product's buying / selling price, with where it came from (supplier purchase, a bill's
-- "save as new price", or the item form). Changes from a supplier purchase start unseen (seen_at NULL) and
-- show as a notification on the Stock list and the product page until marked as seen.
CREATE TABLE IF NOT EXISTS item_price_changes (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  item_id     INT NOT NULL,
  field       VARCHAR(20) NOT NULL,            -- purchase_price | sale_price | dealer_price | mrp
  old_value   DECIMAL(12,4) NOT NULL DEFAULT 0, -- before GST (mrp: incl. GST), same as items
  new_value   DECIMAL(12,4) NOT NULL DEFAULT 0,
  source      VARCHAR(20) NOT NULL,            -- purchase | bill | manual
  ref_id      INT DEFAULT NULL,                -- purchases.id / invoices.id
  supplier_id INT DEFAULT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  seen_at     DATETIME DEFAULT NULL,
  INDEX (item_id, id), INDEX (seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Roles and privileges. Everything lives in the database:
--   permissions       the catalogue: one row per page or action (module, label, kind). `pages` = the PHP pages this
--                     privilege opens (checked automatically when the page loads).
--   roles             admin / staff (built in) + any roles the admin adds.
--   role_permissions  explicit allow / deny per role. NO ROW = ALLOWED (every privilege is on until switched off).
-- users.role holds the role's slug.

CREATE TABLE IF NOT EXISTS permissions (
  perm         VARCHAR(60) PRIMARY KEY,
  module       VARCHAR(40) NOT NULL,
  module_label VARCHAR(60) NOT NULL,
  module_icon  VARCHAR(40) NOT NULL DEFAULT 'bi-grid',
  label        VARCHAR(120) NOT NULL,
  description  VARCHAR(255) DEFAULT NULL,
  kind         ENUM('page','action') NOT NULL DEFAULT 'action',
  pages        VARCHAR(400) DEFAULT NULL,
  sort         INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS roles (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  slug        VARCHAR(40) NOT NULL UNIQUE,
  name        VARCHAR(60) NOT NULL,
  description VARCHAR(255) DEFAULT NULL,
  is_system   TINYINT(1) NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_route_collection TINYINT(1) NOT NULL DEFAULT 0      -- V061: route line collection role (includes/route_collection.php)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS role_permissions (
  role_id    INT NOT NULL,
  perm       VARCHAR(60) NOT NULL,
  allowed    TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (role_id, perm)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


INSERT IGNORE INTO roles (slug, name, description, is_system) VALUES
  ('admin', 'Admin', 'Owner — everything allowed unless you switch it off', 1),
  ('staff', 'Staff', 'Counter staff — billing, stock and customers', 1);

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('dashboard.view',     'dashboard', 'Dashboard',  'bi-speedometer2',    'Open the Dashboard', 'Sales, collections and dues at a glance', 'page', 'admin/index.php', 100),

  ('bills.quick',        'bills',     'Billing',    'bi-receipt',         'Quick Bill', 'The fast billing screen', 'page', 'admin/invoices/quick.php', 200),
  ('bills.view',         'bills',     'Billing',    'bi-receipt',         'Bill list, bill view & PDF', 'See saved bills, print and download them', 'page', 'admin/invoices/index.php,admin/invoices/view.php,admin/invoices/pdf.php', 201),
  ('bills.create',       'bills',     'Billing',    'bi-receipt',         'Save new bills', 'Full bill form, and saving from Quick Bill', 'action', NULL, 202),
  ('bills.price_save',   'bills',     'Billing',    'bi-receipt',         'Save a new product price from a bill', 'The "Save price" option on bill lines', 'action', NULL, 203),
  ('bills.edit',         'bills',     'Billing',    'bi-receipt',         'Edit saved bills', 'Add / remove items on a bill; the bill date stays', 'action', NULL, 204),
  ('bills.delete',       'bills',     'Billing',    'bi-receipt',         'Cancel / delete bills', 'Puts the stock back', 'action', NULL, 205),

  ('daybills.view',      'daybills',  'Day Bills',  'bi-calendar-check',  'Day Bills page', 'Direct-customer receipts of the day', 'page', 'admin/invoices/day_bills.php,admin/invoices/day_bill_pdf.php', 300),
  ('daybills.close',     'daybills',  'Day Bills',  'bi-calendar-check',  'Close a day bill', 'Makes the GST invoice for the day', 'action', NULL, 301),

  ('quotes.view',        'quotes',    'Quotations', 'bi-file-earmark-text', 'Quotation list & view', NULL, 'page', 'admin/quotations/index.php,admin/quotations/view.php', 400),
  ('quotes.create',      'quotes',    'Quotations', 'bi-file-earmark-text', 'Create quotations', NULL, 'action', NULL, 401),
  ('quotes.edit',        'quotes',    'Quotations', 'bi-file-earmark-text', 'Edit quotations', NULL, 'action', NULL, 402),
  ('quotes.status',      'quotes',    'Quotations', 'bi-file-earmark-text', 'Mark accepted / rejected', NULL, 'action', NULL, 403),
  ('quotes.convert',     'quotes',    'Quotations', 'bi-file-earmark-text', 'Convert a quotation to a bill', 'Reduces stock', 'action', NULL, 404),

  ('items.view',         'items',     'Stock',      'bi-box-seam',        'Stock list & item history', 'Products, stock levels, movement history', 'page', 'admin/items/index.php,admin/items/ledger.php,admin/items/price_seen.php', 500),
  ('items.create',       'items',     'Stock',      'bi-box-seam',        'Add products', 'Item form and "Add new product" while billing', 'action', NULL, 501),
  ('items.edit',         'items',     'Stock',      'bi-box-seam',        'Edit products & prices', NULL, 'action', NULL, 502),
  ('items.adjust',       'items',     'Stock',      'bi-box-seam',        'Adjust stock', 'Correct the stock count by hand', 'action', 'admin/items/adjust.php', 503),
  ('items.import',       'items',     'Stock',      'bi-box-seam',        'Import products from CSV', NULL, 'action', 'admin/items/import.php', 504),
  ('items.cost',         'items',     'Stock',      'bi-box-seam',        'See purchase (cost) prices', 'Buy price, stock value and supplier price alerts', 'action', NULL, 505),

  ('purchases.view',     'purchases', 'Purchases',  'bi-truck',           'Purchase list & view', NULL, 'page', 'admin/purchases/index.php,admin/purchases/view.php,admin/purchases/bill_image.php', 600),
  ('purchases.create',   'purchases', 'Purchases',  'bi-truck',           'Enter purchases', 'Adds stock and updates buy prices', 'action', 'admin/purchases/edit.php', 601),
  ('purchases.scan',     'purchases', 'Purchases',  'bi-truck',           'Purchase from bill photo', NULL, 'action', 'admin/purchases/scan.php,admin/purchases/scan_review.php', 602),
  ('purchases.edit',     'purchases', 'Purchases',  'bi-truck',           'Edit purchase bills', 'Change quantities, rates and payment of a saved purchase; stock follows', 'action', NULL, 603),
  ('purchases.delete',   'purchases', 'Purchases',  'bi-truck',           'Delete purchase bills', 'Removes the bill and takes its stock back out', 'action', NULL, 604),

  ('customers.view',     'customers', 'Customers',  'bi-people',          'Customer list, ledger & statement', NULL, 'page', 'admin/customers/index.php,admin/customers/view.php,admin/customers/statement_pdf.php', 700),
  ('customers.create',   'customers', 'Customers',  'bi-people',          'Add customers', NULL, 'action', NULL, 701),
  ('customers.edit',     'customers', 'Customers',  'bi-people',          'Edit customers', NULL, 'action', NULL, 702),
  ('payments.receive',   'customers', 'Customers',  'bi-people',          'Receive payments', 'From the customer page and the bill page', 'action', NULL, 703),
  ('payments.pay',       'customers', 'Customers',  'bi-people',          'Pay money to a customer', NULL, 'action', NULL, 704),
  ('payments.delete',    'customers', 'Customers',  'bi-people',          'Delete received / paid amounts', NULL, 'action', NULL, 705),
  ('payments.edit',      'customers', 'Customers',  'bi-people',          'Change received / paid amounts', 'Amount, mode, date, note and bill of a saved payment (customers and suppliers)', 'action', NULL, 706),
  ('goods.create',       'customers', 'Customers',  'bi-people',          'Record goods from a customer', NULL, 'action', NULL, 706),
  ('goods.edit',         'customers', 'Customers',  'bi-people',          'Edit goods entries', NULL, 'action', NULL, 707),
  ('goods.delete',       'customers', 'Customers',  'bi-people',          'Delete goods entries', NULL, 'action', NULL, 708),

  ('suppliers.view',     'suppliers', 'Suppliers',  'bi-building',        'Supplier list & ledger', NULL, 'page', 'admin/suppliers/index.php,admin/suppliers/view.php', 800),
  ('suppliers.create',   'suppliers', 'Suppliers',  'bi-building',        'Add suppliers', NULL, 'action', NULL, 801),
  ('suppliers.edit',     'suppliers', 'Suppliers',  'bi-building',        'Edit suppliers', NULL, 'action', NULL, 802),
  ('suppliers.pay',      'suppliers', 'Suppliers',  'bi-building',        'Pay suppliers', NULL, 'action', NULL, 803),

  ('expenses.view',      'expenses',  'Expenses',   'bi-cash-stack',      'Expenses page', NULL, 'page', 'admin/expenses/index.php', 900),
  ('expenses.add',       'expenses',  'Expenses',   'bi-cash-stack',      'Add expenses', NULL, 'action', NULL, 901),
  ('expenses.delete',    'expenses',  'Expenses',   'bi-cash-stack',      'Delete expenses', NULL, 'action', NULL, 902),

  ('reminders.view',     'reminders', 'Reminders',  'bi-whatsapp',        'Reminders page', 'Payment-due and service reminders', 'page', 'admin/reminders/index.php', 1000),
  ('reminders.send',     'reminders', 'Reminders',  'bi-whatsapp',        'Send reminders & update them', 'WhatsApp reminders, mark done / cancelled', 'action', 'admin/reminders/mark_sent.php', 1001),

  ('reports.view',       'reports',   'Reports',    'bi-bar-chart',       'Reports', 'Sales, purchase, profit and stock reports', 'page', 'admin/reports/index.php', 1100),
  ('reports.gst',        'reports',   'Reports',    'bi-bar-chart',       'GST Monthly & GST export', NULL, 'page', 'admin/reports/gst_month.php,admin/reports/gst_export.php', 1101),

  ('site.manage',        'site',      'Website',    'bi-globe2',          'Manage the public website', 'Theme, colours, text and pictures of the shop website', 'page', 'admin/site/index.php', 1150),

  ('settings.view',      'settings',  'Settings',   'bi-sliders',         'Open Settings', NULL, 'page', 'admin/settings/index.php', 1200),
  ('settings.company',   'settings',  'Settings',   'bi-sliders',         'Company & invoice details', 'Name, GSTIN, logo, bank, prefixes', 'action', NULL, 1201),
  ('settings.messages',  'settings',  'Settings',   'bi-sliders',         'WhatsApp message templates', NULL, 'action', NULL, 1202),
  ('settings.categories','settings',  'Settings',   'bi-sliders',         'Expense categories', NULL, 'action', NULL, 1203),
  ('settings.users',     'settings',  'Settings',   'bi-sliders',         'Users, roles & privileges', 'Add users, reset passwords, change what each role may do', 'action', 'admin/settings/roles.php', 1204)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- Staff keeps exactly what it could do before roles existed (these were admin-only).
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p
WHERE r.slug = 'staff' AND p.perm IN ('bills.edit', 'bills.delete', 'purchases.edit', 'purchases.delete', 'payments.delete', 'payments.edit', 'goods.edit', 'goods.delete', 'expenses.delete',
  'settings.view', 'settings.company', 'settings.messages', 'settings.categories', 'settings.users', 'site.manage');

-- V018 grocery mode / stock control
-- new shops: any business (old copies keep 'spares' / 'grocery' — they only give the defaults of Settings → Features)
INSERT IGNORE INTO settings (k, v) VALUES ('business_type', 'general');

-- Goods sent back to a supplier (debit note). Reduces stock and what we owe the supplier.
CREATE TABLE IF NOT EXISTS purchase_returns (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  return_no   VARCHAR(30) NOT NULL UNIQUE,              -- PR/<FY>/0001
  supplier_id INT NOT NULL,
  purchase_id BIGINT NULL DEFAULT NULL,                 -- the supplier bill the goods came on (optional)
  return_date DATE NOT NULL,
  subtotal    DECIMAL(12,2) NOT NULL DEFAULT 0,
  gst_amount  DECIMAL(12,2) NOT NULL DEFAULT 0,
  total       DECIMAL(12,2) NOT NULL DEFAULT 0,
  reason      VARCHAR(60) NULL DEFAULT NULL,
  note        VARCHAR(255) NULL DEFAULT NULL,
  created_by  INT NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (supplier_id), INDEX (purchase_id), INDEX (return_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS purchase_return_items (
  id               BIGINT AUTO_INCREMENT PRIMARY KEY,
  return_id        INT NOT NULL,
  purchase_item_id BIGINT NULL DEFAULT NULL,
  item_id          INT NOT NULL,
  part_number      VARCHAR(80) NULL DEFAULT NULL,
  description      VARCHAR(200) NOT NULL,
  qty              DECIMAL(12,3) NOT NULL,
  rate             DECIMAL(12,2) NOT NULL,              -- before GST, as on the purchase
  gst_rate         DECIMAL(5,2) NOT NULL DEFAULT 0,
  amount           DECIMAL(12,2) NOT NULL,              -- qty x rate (before GST)
  serials          TEXT DEFAULT NULL,                   -- V032: serial numbers of the units sent back
  INDEX (return_id), INDEX (item_id), INDEX (purchase_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Goods a supplier takes from our stock. The value is taken off what we owe them (or they pay for it).
CREATE TABLE IF NOT EXISTS supplier_goods (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT NOT NULL,
  entry_no    VARCHAR(30) NOT NULL UNIQUE,              -- SG/<FY>/0001
  entry_date  DATE NOT NULL,
  total       DECIMAL(12,2) NOT NULL DEFAULT 0,
  note        VARCHAR(255) NULL DEFAULT NULL,
  created_by  INT NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (supplier_id), INDEX (entry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS supplier_goods_items (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  goods_id    INT NOT NULL,
  item_id     INT NOT NULL,
  part_number VARCHAR(80) NULL DEFAULT NULL,
  description VARCHAR(200) NOT NULL,
  qty         DECIMAL(12,3) NOT NULL,
  rate        DECIMAL(12,2) NOT NULL,                   -- agreed rate (final, incl. GST if any)
  amount      DECIMAL(12,2) NOT NULL,
  INDEX (goods_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Stock that leaves without a sale: free goods (offers, samples, gifts) and wastage (expired, damaged …).
CREATE TABLE IF NOT EXISTS stock_issues (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  issue_no    VARCHAR(30) NOT NULL UNIQUE,              -- FR/<FY>/0001 (free) · WS/<FY>/0001 (waste)
  kind        ENUM('free','waste') NOT NULL,
  issue_date  DATE NOT NULL,
  customer_id INT NULL DEFAULT NULL,                    -- free: which shop / customer got it
  invoice_id  BIGINT NULL DEFAULT NULL,                 -- free: given with this bill
  offer_id    INT NULL DEFAULT NULL,                    -- free: given by this offer (auto from a bill)
  reason      VARCHAR(60) NOT NULL,
  note        VARCHAR(255) NULL DEFAULT NULL,
  total_cost  DECIMAL(12,2) NOT NULL DEFAULT 0,         -- value at purchase price
  created_by  INT NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (kind, issue_date), INDEX (customer_id), INDEX (invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stock_issue_items (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  issue_id    INT NOT NULL,
  item_id     INT NOT NULL,
  part_number VARCHAR(80) NULL DEFAULT NULL,
  description VARCHAR(200) NOT NULL,
  qty         DECIMAL(12,3) NOT NULL,
  cost_rate   DECIMAL(12,2) NOT NULL DEFAULT 0,         -- purchase price before GST at the time
  cost        DECIMAL(12,2) NOT NULL DEFAULT 0,
  INDEX (issue_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Offers: buy N get M free (e.g. 10 + 1). Applied when a bill is saved; the free goods are recorded as a free issue.
CREATE TABLE IF NOT EXISTS offers (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(120) NOT NULL,
  item_id       INT NOT NULL,                           -- buy this product
  buy_qty       DECIMAL(12,3) NOT NULL,
  free_item_id  INT NULL DEFAULT NULL,                  -- get this product free (NULL = the same product)
  free_qty      DECIMAL(12,3) NOT NULL,
  customer_type ENUM('all','retail','dealer') NOT NULL DEFAULT 'all',
  valid_from    DATE NULL DEFAULT NULL,
  valid_to      DATE NULL DEFAULT NULL,
  active        TINYINT(1) NOT NULL DEFAULT 1,
  created_by    INT NULL DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (item_id), INDEX (active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('purchases.return', 'purchases', 'Purchases', 'bi-truck', 'Purchase returns', 'Send goods back to a supplier (debit note); reduces stock and the supplier due', 'action', NULL, 603),
  ('purchases.returns_view', 'purchases', 'Purchases', 'bi-truck', 'Purchase return list & debit notes', NULL, 'page', 'admin/purchases/returns.php', 604),
  ('suppliers.goods', 'suppliers', 'Suppliers', 'bi-building', 'Goods taken by a supplier', 'Supplier takes stock from us; value taken off what we owe', 'action', 'admin/suppliers/goods.php', 804),
  ('suppliers.statement', 'suppliers', 'Suppliers', 'bi-building', 'Supplier statement PDF', NULL, 'page', 'admin/suppliers/statement_pdf.php', 805),
  ('stock.free', 'stockctl', 'Free & Wastage', 'bi-gift', 'Free goods', 'Record goods given free (offers, samples, gifts)', 'page', 'admin/stock/issues.php', 1050),
  ('stock.waste', 'stockctl', 'Free & Wastage', 'bi-gift', 'Wastage', 'Record expired / damaged / spoiled stock', 'action', NULL, 1051),
  ('stock.offers', 'stockctl', 'Free & Wastage', 'bi-gift', 'Offers (buy N get M free)', NULL, 'page', 'admin/stock/offers.php', 1052),
  ('reports.stock', 'reports', 'Reports', 'bi-bar-chart', 'Stock reports', 'Spend, reorder, free goods, wastage, expiry', 'page', 'admin/stock/report.php', 1102)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- V020 Tamil / English (Settings → Language)
INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('settings.language', 'settings', 'Settings', 'bi-sliders', 'Language & Tamil text', 'Default language and Tamil words for the website and admin', 'action', NULL, 1205)
ON DUPLICATE KEY UPDATE label = VALUES(label), description = VALUES(description), sort = VALUES(sort);
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, 'settings.language', 0 FROM roles r WHERE r.slug = 'staff';
INSERT IGNORE INTO settings (k, v) VALUES ('default_lang', 'en');
-- New shops start with English only and add their languages in Settings → Languages (older shops keep Tamil until they choose).
INSERT IGNORE INTO settings (k, v) VALUES ('langs_on', '[]');

-- V022 Reports menu: one privilege per report + downloads
INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('reports.view',      'reports', 'Reports', 'bi-bar-chart', 'Business summary', 'Profit & loss, daily sale, GST and payment-mode summary', 'page', 'admin/reports/index.php', 1100),
  ('reports.sales',     'reports', 'Reports', 'bi-bar-chart', 'Sales report', 'Bills, sales trend, products, payment modes, by customer', 'page', 'admin/reports/sales.php', 1103),
  ('reports.customers', 'reports', 'Reports', 'bi-bar-chart', 'Customer report', 'Customer-wise sales, collections, dues and ageing', 'page', 'admin/reports/customers.php', 1104),
  ('reports.purchases', 'reports', 'Reports', 'bi-bar-chart', 'Purchase report', 'Purchase bills, suppliers, categories, payments due', 'page', 'admin/reports/purchases.php', 1105),
  ('reports.expenses',  'reports', 'Reports', 'bi-bar-chart', 'Expenses report', 'Expenses by category, mode and month', 'page', 'admin/reports/expenses.php', 1106),
  ('reports.export',    'reports', 'Reports', 'bi-bar-chart', 'Download reports', 'Excel, PDF and image downloads of report charts and tables', 'action', NULL, 1107)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- Each role starts the way it fits: a new report is off for a role that may not open Reports, or may not see that
-- area (customers / purchases / expenses). Change it any time in Settings → Users → Roles & privileges.
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, n.perm, 0 FROM roles r JOIN (
  SELECT 'reports.sales' perm, 'bills.view' area UNION ALL SELECT 'reports.customers', 'customers.view'
  UNION ALL SELECT 'reports.purchases', 'purchases.view' UNION ALL SELECT 'reports.expenses', 'expenses.view'
  UNION ALL SELECT 'reports.export', 'reports.view') n
WHERE EXISTS (SELECT 1 FROM role_permissions d WHERE d.role_id = r.id AND d.allowed = 0 AND d.perm IN ('reports.view', n.area));

-- V023 Licence keys (licence server only; see config/migrations/V023__licence_keys.sql)
CREATE TABLE IF NOT EXISTS licence_keys (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  licence_key      VARCHAR(40) NOT NULL UNIQUE,                 -- VPRO-XXXXX-XXXXX-XXXXX-XXXXX / VENT-…
  edition          ENUM('professional','enterprise','premium') NOT NULL,   -- V033: premium (VPRM-…)
  server_addr      VARCHAR(190) DEFAULT NULL,                   -- V024: licence server address encoded in the key
  status           ENUM('new','used','revoked') NOT NULL DEFAULT 'new',
  for_name         VARCHAR(150) DEFAULT NULL,                   -- who it was made for (note)
  for_phone        VARCHAR(30) DEFAULT NULL,
  note             VARCHAR(255) DEFAULT NULL,
  created_by       INT DEFAULT NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  used_at          DATETIME DEFAULT NULL,
  used_company     VARCHAR(150) DEFAULT NULL,
  used_gstin       VARCHAR(20) DEFAULT NULL,
  used_phone       VARCHAR(30) DEFAULT NULL,
  used_install_id  CHAR(32) DEFAULT NULL,
  used_host        VARCHAR(190) DEFAULT NULL,
  used_ip          VARCHAR(45) DEFAULT NULL,
  last_try_at      DATETIME DEFAULT NULL,                       -- last refused try (wrong edition, already used …)
  last_try_company VARCHAR(150) DEFAULT NULL,
  revoked_at       DATETIME DEFAULT NULL,                       -- V028: cancelled at any time, with a reason
  revoked_reason   VARCHAR(255) DEFAULT NULL,
  last_seen_at     DATETIME DEFAULT NULL,                       -- V028: last check from the copy that uses the key
  INDEX (edition, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V026 Many vehicles per customer; photos of old records behind an opening balance
CREATE TABLE IF NOT EXISTS customer_vehicles (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  vehicle_no  VARCHAR(20) NOT NULL,
  model       VARCHAR(80) DEFAULT NULL,
  sort        INT NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_customer_vehicle (customer_id, vehicle_no),
  INDEX (vehicle_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS party_files (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  party_type  ENUM('customer','supplier') NOT NULL,
  party_id    INT NOT NULL,
  kind        VARCHAR(20) NOT NULL DEFAULT 'opening',   -- opening = proof of the opening balance (old records)
  title       VARCHAR(150) DEFAULT NULL,                -- original file name
  mime        VARCHAR(40) NOT NULL DEFAULT 'image/jpeg',
  width       INT DEFAULT NULL,
  height      INT DEFAULT NULL,
  bytes       INT NOT NULL DEFAULT 0,
  data        MEDIUMBLOB NOT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (party_type, party_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V027 Group quotations (one price list, several customers' quantities)
CREATE TABLE IF NOT EXISTS group_quotes (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  quote_no    VARCHAR(30) NOT NULL UNIQUE,              -- GQ/<FY>/0001
  title       VARCHAR(120) NOT NULL,                    -- e.g. Sep 26 Order
  order_month DATE NOT NULL,                            -- first day of the order month
  notes       VARCHAR(400) DEFAULT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME DEFAULT NULL,
  INDEX (order_month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_quote_parties (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  gq_id       INT NOT NULL,
  customer_id INT DEFAULT NULL,                         -- empty = a name typed only
  name        VARCHAR(60) NOT NULL,                     -- short column name: TS, Anbu …
  sort        INT NOT NULL DEFAULT 0,
  INDEX (gq_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_quote_lines (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  gq_id       INT NOT NULL,
  item_id     INT DEFAULT NULL,
  product     VARCHAR(150) NOT NULL,                    -- 4T SM
  pack_size   VARCHAR(30) DEFAULT NULL,                 -- nett quantity: 350ml, 1L
  unit        VARCHAR(20) NOT NULL DEFAULT 'Box',       -- what the quantity is counted in: Box, Case, Pack, Nos …
  per_unit    DECIMAL(10,3) NOT NULL DEFAULT 1,         -- packs in one unit (40 bottles in a box)
  rate        DECIMAL(12,4) NOT NULL DEFAULT 0,         -- price per pack BEFORE GST
  gst_rate    DECIMAL(5,2) NOT NULL DEFAULT 18,
  sort        INT NOT NULL DEFAULT 0,
  INDEX (gq_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_quote_qty (
  line_id     INT NOT NULL,
  party_id    INT NOT NULL,
  qty         DECIMAL(10,3) NOT NULL DEFAULT 0,
  PRIMARY KEY (line_id, party_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V028 Licence server only: chat between the software provider and a customer copy (see the migration)
CREATE TABLE IF NOT EXISTS licence_messages (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  key_id      INT DEFAULT NULL,
  thread_id   INT DEFAULT NULL,                     -- V029: the conversation (support_threads)
  sender      ENUM('customer','admin') NOT NULL,
  sender_name VARCHAR(100) DEFAULT NULL,
  body        TEXT DEFAULT NULL,
  file_name   VARCHAR(190) DEFAULT NULL,
  file_type   VARCHAR(100) DEFAULT NULL,
  file_size   INT DEFAULT NULL,
  file_data   MEDIUMBLOB DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  read_at     DATETIME DEFAULT NULL,
  ai          TINYINT NOT NULL DEFAULT 0,            -- V074: 1 = answered by the AI assistant, 2 = passed to the support team
  INDEX (key_id, id),
  INDEX (thread_id, id),
  CONSTRAINT fk_licence_msg_key FOREIGN KEY (key_id) REFERENCES licence_keys(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V029 Licence server only: support chat for every copy (also Demo) — one conversation per copy (see the migration)
CREATE TABLE IF NOT EXISTS support_threads (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  install_id   CHAR(32) NOT NULL UNIQUE,
  secret_hash  CHAR(64) DEFAULT NULL,
  key_id       INT DEFAULT NULL,
  company      VARCHAR(150) DEFAULT NULL,
  contact      VARCHAR(100) DEFAULT NULL,
  phone        VARCHAR(30) DEFAULT NULL,
  app_url      VARCHAR(190) DEFAULT NULL,
  edition      VARCHAR(20) DEFAULT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME DEFAULT NULL,
  last_ip      VARCHAR(45) DEFAULT NULL,
  client_cleared_id INT NOT NULL DEFAULT 0,          -- V030: the shop cleared its view up to this message
  client_cleared_at DATETIME DEFAULT NULL,
  ai_off       TINYINT(1) NOT NULL DEFAULT 0,        -- V074: the owner answers this shop alone
  ai_upto      INT NOT NULL DEFAULT 0,               -- V074: the newest shop message the AI has dealt with
  ai_lang      VARCHAR(5) DEFAULT NULL,              -- V074: answers in en / ta; NULL = the language the shop writes in
  INDEX (key_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V031 Serial numbers (batteries …): the register of every unit — in stock or sold, from which purchase, on which bill
CREATE TABLE IF NOT EXISTS item_serials (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  item_id     INT NOT NULL,
  serial      VARCHAR(80) NOT NULL,
  status      ENUM('in_stock','sold','returned') NOT NULL DEFAULT 'in_stock',   -- V032: returned to the supplier
  purchase_id BIGINT DEFAULT NULL,
  invoice_id  BIGINT DEFAULT NULL,
  return_id   INT DEFAULT NULL,                    -- V032: purchase return it went back on
  sold_on     DATE DEFAULT NULL,
  warranty_until DATE DEFAULT NULL,                -- V075: last day of the warranty, from the bill date
  claim_id    INT DEFAULT NULL,                    -- V075: a new unit the company gave (service_claims)
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_item_serial (item_id, serial),
  INDEX (serial), INDEX (invoice_id), INDEX (purchase_id), INDEX (return_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V033 Premium edition: daily count of AI calls per licence through the provider's server (licence server only)
CREATE TABLE IF NOT EXISTS ai_usage (
  key_id  INT NOT NULL DEFAULT 0,
  day     DATE NOT NULL,
  calls   INT NOT NULL DEFAULT 0,
  PRIMARY KEY (key_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V035 Sales returns (credit notes): goods a customer brings back. Stock comes back in (unless damaged), the customer's
-- due goes down — or the money is paid back (refund, recorded as money paid to the customer). GST is reduced in the
-- month of the credit note (GSTR-1 credit notes).
CREATE TABLE IF NOT EXISTS credit_notes (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  note_no        VARCHAR(30) NOT NULL UNIQUE,              -- CN/<FY>/0001
  note_type      ENUM('gst','non_gst') NOT NULL DEFAULT 'gst',
  invoice_id     BIGINT NULL DEFAULT NULL,                 -- the bill the goods were sold on (optional)
  customer_id    INT NULL DEFAULT NULL,
  customer_name  VARCHAR(150) NULL DEFAULT NULL,
  customer_phone VARCHAR(20) NULL DEFAULT NULL,
  note_date      DATE NOT NULL,
  is_interstate  TINYINT(1) NOT NULL DEFAULT 0,
  taxable_value  DECIMAL(12,2) NOT NULL DEFAULT 0,
  cgst           DECIMAL(12,2) NOT NULL DEFAULT 0,
  sgst           DECIMAL(12,2) NOT NULL DEFAULT 0,
  igst           DECIMAL(12,2) NOT NULL DEFAULT 0,
  round_off      DECIMAL(6,2) NOT NULL DEFAULT 0,
  total          DECIMAL(12,2) NOT NULL DEFAULT 0,
  restock        TINYINT(1) NOT NULL DEFAULT 1,            -- 1 = goods back into stock, 0 = damaged / thrown away
  refund_mode    VARCHAR(20) NULL DEFAULT NULL,            -- NULL = taken off the customer's due; else money paid back (Cash, UPI …)
  refund_payment_id BIGINT NULL DEFAULT NULL,              -- the customer_payments row (negative) of that refund
  reason         VARCHAR(60) NULL DEFAULT NULL,
  note           VARCHAR(255) NULL DEFAULT NULL,
  created_by     INT NULL DEFAULT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  account_id  INT NULL DEFAULT NULL,                    -- V072: bank account of the money (NULL = by payment mode)
  INDEX (invoice_id), INDEX (customer_id), INDEX (note_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS credit_note_items (
  id              BIGINT AUTO_INCREMENT PRIMARY KEY,
  credit_note_id  INT NOT NULL,
  invoice_item_id BIGINT NULL DEFAULT NULL,
  item_id         INT NULL DEFAULT NULL,
  part_number     VARCHAR(80) NULL DEFAULT NULL,
  description     VARCHAR(200) NOT NULL,
  hsn_code        VARCHAR(20) NULL DEFAULT NULL,
  qty             DECIMAL(12,3) NOT NULL,
  rate            DECIMAL(12,4) NOT NULL,                  -- before GST, after the bill's discounts
  gst_rate        DECIMAL(5,2) NOT NULL DEFAULT 0,
  taxable_amount  DECIMAL(12,2) NOT NULL DEFAULT 0,
  cgst            DECIMAL(12,2) NOT NULL DEFAULT 0,
  sgst            DECIMAL(12,2) NOT NULL DEFAULT 0,
  igst            DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount          DECIMAL(12,2) NOT NULL DEFAULT 0,
  serials         TEXT DEFAULT NULL,
  INDEX (credit_note_id), INDEX (invoice_item_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('creditnotes.view',   'bills', 'Billing', 'bi-receipt', 'Sales returns list & credit notes', NULL, 'page', 'admin/invoices/credit_notes.php', 206),
  ('creditnotes.create', 'bills', 'Billing', 'bi-receipt', 'Sales return (credit note)', 'Goods back from a customer: into stock, off their due or refunded', 'action', 'admin/invoices/credit_note.php', 207),
  ('creditnotes.delete', 'bills', 'Billing', 'bi-receipt', 'Delete credit notes', 'Takes the goods out of stock again', 'action', NULL, 208)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, 'creditnotes.delete', 0 FROM roles r WHERE r.slug = 'staff';
-- V037 Cash & bank books, cheques, day book and profit & loss.
--   bank_accounts    the shop's bank accounts; `modes` = payment modes that land in it (e.g. "UPI,Card"). Cash in hand
--                    is not a row: its opening balance is in settings (cash_opening_balance / cash_opening_date).
--   money_transfers  money moved without a bill: cash deposited in the bank, withdrawn, owner's money in, bank
--                    charges … from_acc / to_acc: 0 = cash in hand, n = bank_accounts.id, NULL = outside the business.
--   cheques          status of payments made by cheque (pending → cleared / bounced). A cheque counts in the bank
--                    book on the day it clears; a bounced cheque is reversed on the party's account.
CREATE TABLE IF NOT EXISTS bank_accounts (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(100) NOT NULL,
  account_no      VARCHAR(40) NULL DEFAULT NULL,
  ifsc            VARCHAR(20) NULL DEFAULT NULL,
  modes           VARCHAR(120) NULL DEFAULT NULL,
  opening_balance DECIMAL(12,2) NOT NULL DEFAULT 0,
  opening_date    DATE NULL DEFAULT NULL,
  is_default      TINYINT(1) NOT NULL DEFAULT 0,
  active          TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  settles_to      INT NULL DEFAULT NULL                    -- V073: a merchant QR; its money is deposited in this bank account
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS money_transfers (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  entry_date  DATE NOT NULL,
  from_acc    INT NULL DEFAULT NULL,
  to_acc      INT NULL DEFAULT NULL,
  amount      DECIMAL(12,2) NOT NULL,
  note        VARCHAR(255) NULL DEFAULT NULL,
  created_by  INT NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  loan_id     INT NULL DEFAULT NULL,                -- V059: booked by a loan (taken / EMI paid)
  cash_day    DATE NULL DEFAULT NULL,               -- V059: booked by a day open / close (cash short / extra)
  INDEX (entry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cheques (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  source          ENUM('invoice','customer_payment','supplier_payment') NOT NULL,
  source_id       BIGINT NOT NULL,
  cheque_no       VARCHAR(30) NULL DEFAULT NULL,
  cheque_date     DATE NULL DEFAULT NULL,
  bank_name       VARCHAR(80) NULL DEFAULT NULL,
  status          ENUM('pending','cleared','bounced') NOT NULL DEFAULT 'pending',
  status_date     DATE NULL DEFAULT NULL,
  bank_account_id INT NULL DEFAULT NULL,
  reversal_id     BIGINT NULL DEFAULT NULL,
  note            VARCHAR(255) NULL DEFAULT NULL,
  updated_by      INT NULL DEFAULT NULL,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cheque_source (source, source_id), INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('books.view',     'books',   'Cash & Bank', 'bi-bank2', 'Cash & bank books, cheques', 'Cash in hand, bank balances, running books, cheque register', 'page', 'admin/books/index.php', 950),
  ('books.manage',   'books',   'Cash & Bank', 'bi-bank2', 'Bank accounts, money entries & cheque status', 'Add bank accounts, deposit / withdraw, clear or bounce cheques', 'action', NULL, 951),
  ('reports.daybook','reports', 'Reports',     'bi-bar-chart', 'Day book', 'Every bill, payment, purchase and expense of a day', 'page', 'admin/reports/daybook.php', 1108),
  ('reports.pnl',    'reports', 'Reports',     'bi-bar-chart', 'Profit & loss statement', 'Sales, cost of goods, expenses and net profit', 'page', 'admin/reports/pnl.php', 1109)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);
UPDATE permissions SET pages = 'admin/reports/gst_month.php,admin/reports/gst_export.php,admin/reports/gstr.php', label = 'GST Monthly, GST returns & export' WHERE perm = 'reports.gst';
-- Staff: like the other money reports, off until the admin switches them on
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p WHERE r.slug = 'staff' AND p.perm IN ('books.view', 'books.manage', 'reports.pnl');
-- V038 Purchase orders: what we ask a supplier to send (PO/<FY>/0001). No stock or money moves until the goods
-- come: "Receive goods" opens the purchase entry filled from the order; saving it marks the lines received.
CREATE TABLE IF NOT EXISTS purchase_orders (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  po_no         VARCHAR(30) NOT NULL UNIQUE,
  supplier_id   INT NOT NULL,
  po_date       DATE NOT NULL,
  expected_date DATE NULL DEFAULT NULL,
  status        ENUM('open','partial','received','cancelled') NOT NULL DEFAULT 'open',
  subtotal      DECIMAL(12,2) NOT NULL DEFAULT 0,
  gst_amount    DECIMAL(12,2) NOT NULL DEFAULT 0,
  total         DECIMAL(12,2) NOT NULL DEFAULT 0,
  notes         VARCHAR(400) NULL DEFAULT NULL,
  last_purchase_id BIGINT NULL DEFAULT NULL,
  created_by    INT NULL DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (supplier_id), INDEX (po_date), INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS purchase_order_items (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_id      INT NOT NULL,
  item_id       INT NOT NULL,
  part_number   VARCHAR(80) NULL DEFAULT NULL,
  description   VARCHAR(200) NOT NULL,
  qty           DECIMAL(12,3) NOT NULL,
  received_qty  DECIMAL(12,3) NOT NULL DEFAULT 0,
  rate          DECIMAL(12,2) NOT NULL DEFAULT 0,          -- before GST
  gst_rate      DECIMAL(5,2) NOT NULL DEFAULT 0,
  amount        DECIMAL(12,2) NOT NULL DEFAULT 0,           -- qty × rate
  INDEX (order_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('purchases.orders', 'purchases', 'Purchases', 'bi-truck', 'Purchase orders', 'Order goods from a supplier, send by WhatsApp, receive them as a purchase', 'page', 'admin/purchases/orders.php,admin/purchases/order.php', 605)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- V039 Godowns (stock in more than one place). The main godown is not stored per product: it holds whatever is not
-- in another godown (items.stock_qty − godown_stock of the others), so every existing stock movement keeps working.
-- A user works in one godown at a time (switch in the top bar); their bills / purchases / returns move that
-- godown's stock. Stock transfers move goods between godowns without changing the total.
CREATE TABLE IF NOT EXISTS godowns (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(80) NOT NULL,
  address    VARCHAR(255) NULL DEFAULT NULL,
  is_main    TINYINT(1) NOT NULL DEFAULT 0,
  active     TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO godowns (name, is_main) SELECT 'Main shop', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM godowns WHERE is_main = 1);

CREATE TABLE IF NOT EXISTS godown_stock (
  item_id    INT NOT NULL,
  godown_id  INT NOT NULL,
  qty        DECIMAL(12,3) NOT NULL DEFAULT 0,
  PRIMARY KEY (item_id, godown_id), INDEX (godown_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stock_transfers (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  transfer_no  VARCHAR(30) NOT NULL UNIQUE,
  from_godown  INT NOT NULL,
  to_godown    INT NOT NULL,
  transfer_date DATE NOT NULL,
  note         VARCHAR(255) NULL DEFAULT NULL,
  created_by   INT NULL DEFAULT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (transfer_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stock_transfer_items (
  id           BIGINT AUTO_INCREMENT PRIMARY KEY,
  transfer_id  INT NOT NULL,
  item_id      INT NOT NULL,
  description  VARCHAR(200) NOT NULL,
  qty          DECIMAL(12,3) NOT NULL,
  INDEX (transfer_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('stock.godowns', 'items', 'Stock', 'bi-box-seam', 'Godowns & stock transfers', 'Add godowns, see stock per godown, move goods between them', 'page', 'admin/stock/godowns.php', 506)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- V040 Mobile app (Android). The app signs in with the shop's web address + username + password and gets a token;
-- every later call sends it (header X-Auth-Token). Tokens are stored hashed. Roles / edition rules are the web's.
CREATE TABLE IF NOT EXISTS mobile_tokens (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  user_id      INT NOT NULL,
  token_hash   CHAR(64) NOT NULL UNIQUE,
  device       VARCHAR(100) NULL DEFAULT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL DEFAULT NULL,
  INDEX (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- wrong passwords from the app, to slow down guessing (10 per 15 minutes per address)
CREATE TABLE IF NOT EXISTS mobile_login_fails (
  id  BIGINT AUTO_INCREMENT PRIMARY KEY,
  ip  VARCHAR(45) NOT NULL,
  at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (ip, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('mobile.use',     'mobile', 'Mobile app', 'bi-phone', 'Use the mobile app', 'Sign in from the Android app — every screen in it follows this role''s other privileges', 'action', NULL, 1210),
  ('mobile.reports', 'mobile', 'Mobile app', 'bi-phone', 'Reports in the app', 'Sales, products, customers, suppliers, expenses — charts with details on a tap', 'action', NULL, 1211)   -- V058
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- V042 Own reminders: cheques, payments, to-dos (once / weekly / monthly), shown in the header "Today" strip.
CREATE TABLE IF NOT EXISTS task_reminders (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  kind          ENUM('cheque','payment','task') NOT NULL DEFAULT 'task',
  title         VARCHAR(150) NOT NULL,
  supplier_id   INT NULL DEFAULT NULL,
  customer_id   INT NULL DEFAULT NULL,
  amount        DECIMAL(12,2) NULL DEFAULT NULL,
  cheque_no     VARCHAR(30) NULL DEFAULT NULL,
  bank_name     VARCHAR(80) NULL DEFAULT NULL,
  due_date      DATE NOT NULL,
  due_time      TIME NULL DEFAULT NULL,                   -- V047: ring at this time (the app)
  remind_before TINYINT UNSIGNED NOT NULL DEFAULT 1,      -- days before due_date it starts showing
  repeat_every  ENUM('none','day','week','month') NOT NULL DEFAULT 'none',
  note          VARCHAR(255) NULL DEFAULT NULL,
  status        ENUM('open','done','cancelled') NOT NULL DEFAULT 'open',
  last_done_on  DATE NULL DEFAULT NULL,
  created_by    INT NULL DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  whole_due     TINYINT(1) NULL DEFAULT NULL,              -- V070: 1 = asks for the customer's whole balance and follows it
  INDEX (status, due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V043 Morning notification in the browser (web push): one row per browser that turned it on.
CREATE TABLE IF NOT EXISTS push_subscriptions (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       INT NOT NULL,
  endpoint      TEXT NOT NULL,
  endpoint_hash CHAR(64) NOT NULL UNIQUE,
  p256dh        VARCHAR(200) NULL DEFAULT NULL,
  auth          VARCHAR(100) NULL DEFAULT NULL,
  device        VARCHAR(150) NULL DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_sent_at  DATETIME NULL DEFAULT NULL,
  fails         INT NOT NULL DEFAULT 0,
  INDEX (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V045 Delete requests: the app asks, the website reviews (delete for good, hide when used, or keep).
CREATE TABLE IF NOT EXISTS delete_requests (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  kind          VARCHAR(20) NOT NULL,                       -- purchase, customer, supplier, item
  record_id     BIGINT NOT NULL,
  label         VARCHAR(200) NOT NULL,                      -- what it was when asked
  reason        VARCHAR(250) NULL DEFAULT NULL,
  via           VARCHAR(10) NOT NULL DEFAULT 'app',
  requested_by  INT NULL DEFAULT NULL,
  requested_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status        VARCHAR(12) NOT NULL DEFAULT 'pending',     -- pending, deleted, hidden, kept, cancelled
  reviewed_by   INT NULL DEFAULT NULL,
  reviewed_at   DATETIME NULL DEFAULT NULL,
  review_note   VARCHAR(250) NULL DEFAULT NULL,
  INDEX (status),
  INDEX (kind, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('deletions.review', 'settings', 'Settings', 'bi-sliders', 'Review delete requests', 'See what the app asked to delete; delete for good, hide or keep', 'action', NULL, 1215)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.perm = 'deletions.review' WHERE r.slug = 'staff';

-- V049 What the paid AI costs (includes/ai.php): one row per AI answer, numbers only; licence-server tables for other copies.
CREATE TABLE IF NOT EXISTS ai_log (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  feature       VARCHAR(20) NOT NULL,                -- bill_read, voice
  model         VARCHAR(40) NOT NULL,
  input_tokens  INT NOT NULL DEFAULT 0,
  output_tokens INT NOT NULL DEFAULT 0,
  cost_usd      DECIMAL(12,6) NOT NULL DEFAULT 0,
  user_id       INT NULL,
  ref_id        INT NULL,                            -- the bill draft that was read
  install_id    CHAR(32) NULL,                       -- licence server: the copy the AI ran for (voice); NULL = this site
  company       VARCHAR(150) NULL,
  KEY ai_log_time (created_at),
  KEY ai_log_copy (install_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS ai_remote_usage (
  install_id    CHAR(32) NOT NULL,
  month         CHAR(7) NOT NULL,                    -- 2026-12
  feature       VARCHAR(20) NOT NULL,
  uses          INT NOT NULL DEFAULT 0,
  input_tokens  BIGINT NOT NULL DEFAULT 0,
  output_tokens BIGINT NOT NULL DEFAULT 0,
  cost_usd      DECIMAL(12,6) NOT NULL DEFAULT 0,
  company       VARCHAR(150) NULL,
  app_url       VARCHAR(190) NULL,
  updated_at    DATETIME NOT NULL,
  PRIMARY KEY (install_id, month, feature)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS ai_blocked (
  install_id    CHAR(32) NOT NULL PRIMARY KEY,
  blocked_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- V050 Online shop on the public website (shop.php, product.php, cart.php, checkout.php, order.php — includes/shop.php).
-- Product photos (up to 3 shown per product), orders placed on the website (cash on delivery) and the admin pages
-- admin/shop/orders.php + order.php. An order becomes a normal bill with "Make bill" (admin/invoices/edit.php?web_order=).

-- Photos of a product for the website: an upload (shop's own photo) or a free picture (public domain / CC0, Openverse).
CREATE TABLE IF NOT EXISTS item_images (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  item_id     INT NOT NULL,
  file        VARCHAR(190) NOT NULL,                 -- relative to the app folder: assets/uploads[/c/<code>]/products/…webp
  sort        TINYINT NOT NULL DEFAULT 0,            -- 0 = main picture
  source      ENUM('upload','free') NOT NULL DEFAULT 'upload',
  licence     VARCHAR(20)  NULL DEFAULT NULL,        -- free pictures: cc0 / pdm
  credit      VARCHAR(255) NULL DEFAULT NULL,        -- free pictures: title and creator
  source_url  VARCHAR(400) NULL DEFAULT NULL,        -- free pictures: page the picture came from
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (item_id, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Orders from the website. Prices are the shop's prices including GST at the moment of ordering.
CREATE TABLE IF NOT EXISTS web_orders (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  order_no        VARCHAR(20) NOT NULL UNIQUE,       -- W00001
  token           CHAR(32) NOT NULL,                 -- the buyer's link to their order page (order.php?no=&t=)
  customer_id     INT NULL DEFAULT NULL,             -- matched by phone, or set when the bill is made
  name            VARCHAR(150) NOT NULL,
  phone           VARCHAR(20) NOT NULL,
  email           VARCHAR(150) NULL DEFAULT NULL,
  address         VARCHAR(400) NOT NULL,
  city            VARCHAR(80) NULL DEFAULT NULL,
  pincode         VARCHAR(10) NULL DEFAULT NULL,
  vehicle         VARCHAR(80) NULL DEFAULT NULL,     -- vehicle the parts are for (optional)
  note            VARCHAR(500) NULL DEFAULT NULL,
  payment         VARCHAR(20) NOT NULL DEFAULT 'cod',
  status          ENUM('new','confirmed','packed','shipped','delivered','cancelled') NOT NULL DEFAULT 'new',
  items_total     DECIMAL(12,2) NOT NULL DEFAULT 0,  -- incl. GST
  delivery_charge DECIMAL(12,2) NOT NULL DEFAULT 0,
  total           DECIMAL(12,2) NOT NULL DEFAULT 0,
  invoice_id      BIGINT NULL DEFAULT NULL,          -- the bill made from this order
  staff_note      VARCHAR(500) NULL DEFAULT NULL,
  ip              VARCHAR(45) NULL DEFAULT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (status, created_at), INDEX (phone), INDEX (invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS web_order_items (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  order_id    INT NOT NULL,
  item_id     INT NULL DEFAULT NULL,
  part_number VARCHAR(80) NULL DEFAULT NULL,
  name        VARCHAR(180) NOT NULL,
  qty         DECIMAL(12,3) NOT NULL,
  rate        DECIMAL(12,2) NOT NULL,                -- per unit incl. GST
  gst_rate    DECIMAL(5,2) NOT NULL DEFAULT 0,
  amount      DECIMAL(12,2) NOT NULL,
  INDEX (order_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('shop.orders', 'shop', 'Online shop', 'bi-cart3', 'See and handle online orders', 'Orders from the website: confirm, pack, deliver, make the bill', 'page', 'admin/shop/orders.php,admin/shop/order.php', 1160),
  ('shop.photos', 'shop', 'Online shop', 'bi-cart3', 'Add / remove product photos', 'Photos shown in the online shop (own photos and free pictures)', 'page', 'admin/items/photos.php', 1161)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- the shop is open on the website once this migration is applied (Online orders → Shop settings can close it)
INSERT IGNORE INTO settings (k, v) VALUES ('shop_on', '1');

-- V051 Photos on a sales bill (a battery's warranty card, the fitted part …): kept as resized JPEG in the database
-- (private, served by admin/invoices/photo.php; part of the daily backup). includes/bill_files.php.
CREATE TABLE IF NOT EXISTS invoice_files (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  invoice_id  INT NOT NULL,
  title       VARCHAR(150) DEFAULT NULL,                -- original file name
  width       INT DEFAULT NULL,
  height      INT DEFAULT NULL,
  bytes       INT NOT NULL DEFAULT 0,
  data        MEDIUMBLOB NOT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- V052 The online shop (V050) is taken out for now: its pages and menu are gone, so its permissions and switch go too.
-- The tables item_images, web_orders and web_order_items stay (no data is lost); they are unused until the shop comes back.
DELETE FROM role_permissions WHERE perm IN ('shop.orders', 'shop.photos');
DELETE FROM permissions WHERE perm IN ('shop.orders', 'shop.photos');
DELETE FROM settings WHERE k = 'shop_on';

-- V053 What each supplier calls our products: the name written on their bill → the product we picked for it.
-- Learned when a scanned bill is saved (website or app), so the next bill from that supplier with the same
-- written name picks the product by itself (it can still be changed). includes/bill_scan.php bill_memory_*.
CREATE TABLE IF NOT EXISTS supplier_item_names (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  supplier_id  INT NOT NULL,
  name_key     VARCHAR(190) NOT NULL,            -- the written name, upper case, letters and digits only
  bill_name    VARCHAR(255) NOT NULL,            -- as it was read, for showing
  item_id      INT NOT NULL,
  uses         INT NOT NULL DEFAULT 1,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY supplier_name (supplier_id, name_key),
  INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V054 Messages to app / website users (includes/app_messages.php), phone push through Firebase (includes/fcm.php),
-- the software provider's messages to every shop (includes/owner_messages.php) and app reviews (testimonials).

-- A message written on this shop (admin → its users) or brought in from the software provider (owner_id set).
CREATE TABLE IF NOT EXISTS app_messages (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  kind        VARCHAR(20) NOT NULL DEFAULT 'message',   -- message | update (a new app version)
  title       VARCHAR(150) DEFAULT NULL,
  body        TEXT,
  file_name   VARCHAR(150) DEFAULT NULL,
  file_mime   VARCHAR(80)  DEFAULT NULL,
  file_size   INT NOT NULL DEFAULT 0,
  file_data   MEDIUMBLOB,                               -- photo (JPEG) or file, private: served only to its readers
  sent_by     INT DEFAULT NULL,                          -- users.id here; NULL = the software provider
  from_name   VARCHAR(100) DEFAULT NULL,
  owner_id    INT DEFAULT NULL,                          -- the provider's message id (owner_messages.id on the licence server)
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (owner_id), INDEX (sent_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Who gets it, and when it reached the phone / was opened (on the app or the website).
CREATE TABLE IF NOT EXISTS app_message_to (
  message_id   INT NOT NULL,
  user_id      INT NOT NULL,
  pushed_at    DATETIME DEFAULT NULL,
  delivered_at DATETIME DEFAULT NULL,
  read_at      DATETIME DEFAULT NULL,
  reported_at  DATETIME DEFAULT NULL,                    -- provider's messages: delivered / read told back to the provider
  PRIMARY KEY (message_id, user_id),
  INDEX (user_id, read_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The phone's push address (Firebase) and what the app told about itself.
ALTER TABLE mobile_tokens
  ADD COLUMN fcm_token   VARCHAR(255) DEFAULT NULL,
  ADD COLUMN push_on     TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN app_version VARCHAR(20) DEFAULT NULL,
  ADD COLUMN app_base    VARCHAR(190) DEFAULT NULL;

-- Licence server only (empty elsewhere): the provider's messages to shops, who received / read them,
-- each shop's app users as last reported, and app reviews waiting for approval.
CREATE TABLE IF NOT EXISTS owner_messages (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  kind        VARCHAR(20) NOT NULL DEFAULT 'message',
  title       VARCHAR(150) DEFAULT NULL,
  body        TEXT,
  file_name   VARCHAR(150) DEFAULT NULL,
  file_mime   VARCHAR(80)  DEFAULT NULL,
  file_size   INT NOT NULL DEFAULT 0,
  file_data   MEDIUMBLOB,
  sent_by     INT DEFAULT NULL,
  status      VARCHAR(10) NOT NULL DEFAULT 'sent',        -- 'draft' = made by itself (a release, a general notice): waits for the owner to edit + approve
  source      VARCHAR(60) DEFAULT NULL,                   -- what made a draft, e.g. 'release:1.28.0' (one draft per release)
  audience    VARCHAR(10) NOT NULL DEFAULT 'all',         -- 'all' = every user of each company · 'admins' = its admins
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at     DATETIME DEFAULT NULL,
  UNIQUE KEY uq_owner_msg_source (source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS owner_message_to (
  message_id  INT NOT NULL,
  thread_id   INT NOT NULL,                              -- support_threads.id = the shop
  user_ids    TEXT,                                      -- "admins" (JSON) = the company's admins only; NULL = all its users
  fetched_at  DATETIME DEFAULT NULL,
  PRIMARY KEY (message_id, thread_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS owner_message_status (
  message_id   INT NOT NULL,
  thread_id    INT NOT NULL,
  user_id      INT NOT NULL,
  delivered_at DATETIME DEFAULT NULL,
  read_at      DATETIME DEFAULT NULL,
  PRIMARY KEY (message_id, thread_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS owner_app_users (
  thread_id    INT NOT NULL,
  user_id      INT NOT NULL,
  name         VARCHAR(100) NOT NULL,
  role         VARCHAR(30) DEFAULT NULL,
  has_app      TINYINT(1) NOT NULL DEFAULT 0,
  push_on      TINYINT(1) NOT NULL DEFAULT 0,
  app_version  VARCHAR(20) DEFAULT NULL,
  app_seen_at  DATETIME DEFAULT NULL,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (thread_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_reviews (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  thread_id    INT DEFAULT NULL,                         -- the shop (NULL = the licence server's own shop)
  shop         VARCHAR(150) DEFAULT NULL,
  user_name    VARCHAR(100) DEFAULT NULL,
  city         VARCHAR(80) DEFAULT NULL,
  rating       TINYINT NOT NULL,
  comment      TEXT,
  app_version  VARCHAR(20) DEFAULT NULL,
  shop_logo    MEDIUMBLOB DEFAULT NULL,                   -- V055: small copy of the shop's logo (testimonials.php?logo=<id>)
  user_photo   MEDIUMBLOB DEFAULT NULL,                   -- V056: the writer's photo (testimonials.php?logo=p<id>), shown before the logo
  status       VARCHAR(10) NOT NULL DEFAULT 'pending',   -- pending | approved | hidden
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at   DATETIME DEFAULT NULL,
  INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sending messages to the shop's own users: Admin yes, Staff off until the admin switches it on.
INSERT IGNORE INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('messages.send', 'settings', 'Settings', 'bi-sliders', 'Send messages to users', 'Text, photo or file to the shop''s users on the app and the website, with who is online', 'action', 'admin/messages/send.php', 1205);
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.perm = 'messages.send' WHERE r.slug = 'staff';

-- V059 (app 1.35): day open / close of cash, loans with EMI reminders, time spent per login
CREATE TABLE IF NOT EXISTS cash_days (
  day               DATE PRIMARY KEY,
  opening           DECIMAL(12,2) NULL DEFAULT NULL,       -- counted in the morning
  opening_expected  DECIMAL(12,2) NULL DEFAULT NULL,       -- what the books said (the last closing)
  opened_by         INT NULL DEFAULT NULL,
  opened_at         DATETIME NULL DEFAULT NULL,
  closing           DECIMAL(12,2) NULL DEFAULT NULL,       -- counted at night
  closing_expected  DECIMAL(12,2) NULL DEFAULT NULL,
  closed_by         INT NULL DEFAULT NULL,
  closed_at         DATETIME NULL DEFAULT NULL,
  note              VARCHAR(255) NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS loans (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  lender         VARCHAR(120) NOT NULL,
  principal      DECIMAL(12,2) NOT NULL,
  interest_rate  DECIMAL(6,2) NOT NULL DEFAULT 0,          -- % per year
  emi_amount     DECIMAL(12,2) NOT NULL DEFAULT 0,
  emi_every      ENUM('day','week','month') NOT NULL DEFAULT 'month',
  emis           INT NOT NULL DEFAULT 0,                   -- how many EMIs in all (0 = not fixed)
  first_emi      DATE NOT NULL,
  taken_on       DATE NOT NULL,
  into_acc       INT NOT NULL DEFAULT 0,                   -- 0 = cash in hand, n = bank_accounts.id
  reminder_id    INT NULL DEFAULT NULL,
  note           VARCHAR(255) NULL DEFAULT NULL,
  active         TINYINT(1) NOT NULL DEFAULT 1,
  created_by     INT NULL DEFAULT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_usage (
  user_id  INT NOT NULL,
  day      DATE NOT NULL,
  seconds  INT NOT NULL DEFAULT 0,
  last_at  DATETIME NOT NULL,
  PRIMARY KEY (user_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V061 Route collection (phase 1): routes, weekly schedule, reasons, discounts, settings — see the migration file.
CREATE TABLE IF NOT EXISTS routes (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL,
  area        VARCHAR(120) NULL DEFAULT NULL,                -- area / beat
  notes       VARCHAR(400) NULL DEFAULT NULL,
  active      TINYINT(1) NOT NULL DEFAULT 1,
  created_by  INT NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_customers (
  route_id    INT NOT NULL,
  customer_id INT NOT NULL,
  seq         INT NOT NULL DEFAULT 0,                        -- order of the stops
  radius_m    INT NULL DEFAULT NULL,                         -- check-in radius; NULL = setting route_radius_m
  PRIMARY KEY (route_id, customer_id),
  INDEX (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_schedule (
  user_id     INT NOT NULL,
  weekday     TINYINT NOT NULL,                              -- 1 = Monday … 7 = Sunday (ISO)
  route_id    INT NOT NULL,
  PRIMARY KEY (user_id, weekday),
  INDEX (route_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_schedule_overrides (
  user_id     INT NOT NULL,
  day         DATE NOT NULL,
  route_id    INT NULL DEFAULT NULL,                         -- NULL with absent = 1: leave
  absent      TINYINT(1) NOT NULL DEFAULT 0,
  note        VARCHAR(255) NULL DEFAULT NULL,
  created_by  INT NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, day),
  INDEX (day), INDEX (route_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_reasons (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  type        ENUM('nocollect','delay','reject') NOT NULL,
  label       VARCHAR(120) NOT NULL,
  asks_date   TINYINT(1) NOT NULL DEFAULT 0,                 -- "Promised to pay on date": the user picks the date
  sort        INT NOT NULL DEFAULT 0,
  active      TINYINT(1) NOT NULL DEFAULT 1,                 -- switched off, never deleted (visits point to it)
  INDEX (type, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_discounts (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  brand       VARCHAR(100) NOT NULL DEFAULT '',              -- '' = not for one brand (items.brand)
  item_id     INT NOT NULL DEFAULT 0,                        -- 0 = not for one product
  pct         DECIMAL(5,2) NOT NULL DEFAULT 0,               -- % off the MRP
  updated_by  INT NULL DEFAULT NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_route_discount (customer_id, brand, item_id),
  INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO route_reasons (type, label, asks_date, sort) VALUES
  ('nocollect', 'Shop closed', 0, 1),
  ('nocollect', 'Owner not available', 0, 2),
  ('nocollect', 'Promised to pay on date', 1, 3),
  ('nocollect', 'Payment dispute / bill mismatch', 0, 4),
  ('nocollect', 'Cash not ready', 0, 5),
  ('nocollect', 'Will pay online', 0, 6),
  ('nocollect', 'Other', 0, 7),
  ('delay', 'Waiting for owner', 0, 1),
  ('delay', 'Order discussion', 0, 2),
  ('delay', 'Stock check / returns', 0, 3),
  ('delay', 'Payment counting', 0, 4),
  ('delay', 'Dispute', 0, 5),
  ('delay', 'Other', 0, 6),
  ('reject', 'Money not received in account', 0, 1),
  ('reject', 'Screenshot fake / old / used twice', 0, 2),
  ('reject', 'Amount mismatch', 0, 3),
  ('reject', 'Wrong customer', 0, 4),
  ('reject', 'Cheque details wrong / unreadable', 0, 5),
  ('reject', 'Cash handed over is short', 0, 6),
  ('reject', 'Other', 0, 7);

INSERT IGNORE INTO settings (k, v) VALUES
  ('route_radius_m', '100'), ('route_away_m', '250'), ('route_away_min', '3'), ('route_delay_min', '30'),
  ('route_gps_min', '2'), ('route_auto_end', '21:00'), ('route_idle_min', '10'), ('route_overdue_days', '15'),
  ('route_voice_max_s', '120'), ('route_rank_weights', '40,25,20,15');

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('route.routes',    'route', 'Route Collection', 'bi-signpost-split', 'Routes', 'Make routes: the customers in visiting order, on a map', 'page', 'admin/route/routes.php', 1300),
  ('route.schedule',  'route', 'Route Collection', 'bi-signpost-split', 'Weekly schedule', 'Which route each route user visits on each weekday, and one-day changes / leave', 'page', 'admin/route/schedule.php', 1301),
  ('route.reasons',   'route', 'Route Collection', 'bi-signpost-split', 'Reasons', 'Reasons for no collection, delay and rejected collections', 'page', 'admin/route/reasons.php', 1302),
  ('route.discounts', 'route', 'Route Collection', 'bi-signpost-split', 'Discounts', 'Discount % from MRP per customer, brand or product', 'page', 'admin/route/discounts.php', 1303),
  ('route.settings',  'route', 'Route Collection', 'bi-signpost-split', 'Route collection settings', 'Settings → Route collection: radius, delay limit, GPS, rank weights', 'action', NULL, 1304)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- roles that may not open Settings start without the route admin pages
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.module = 'route'
WHERE EXISTS (SELECT 1 FROM role_permissions d WHERE d.role_id = r.id AND d.allowed = 0 AND d.perm = 'settings.view');

-- ---------------------------------------------------------------- V062 route collection, phase 2: field work
CREATE TABLE IF NOT EXISTS route_days (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  day         DATE NOT NULL,
  route_id    INT NULL DEFAULT NULL,                         -- NULL: no route (unplanned visits only)
  route_name  VARCHAR(100) NULL DEFAULT NULL,
  started_at  DATETIME NOT NULL,
  ended_at    DATETIME NULL DEFAULT NULL,
  auto_ended  TINYINT(1) NOT NULL DEFAULT 0,
  start_lat   DECIMAL(10,7) NULL DEFAULT NULL, start_lng DECIMAL(10,7) NULL DEFAULT NULL,
  end_lat     DECIMAL(10,7) NULL DEFAULT NULL, end_lng   DECIMAL(10,7) NULL DEFAULT NULL,
  UNIQUE KEY uq_route_day (user_id, day),
  INDEX (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_stops (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  day_id      BIGINT NOT NULL,
  customer_id INT NOT NULL,
  seq         INT NOT NULL DEFAULT 0,
  planned     TINYINT(1) NOT NULL DEFAULT 1,
  status      ENUM('planned','checked_in','visited','missed') NOT NULL DEFAULT 'planned',
  UNIQUE KEY uq_route_stop (day_id, customer_id),
  INDEX (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS visits (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  client_uuid   VARCHAR(40) NOT NULL,
  user_id       INT NOT NULL,
  customer_id   INT NOT NULL,
  day_id        BIGINT NULL DEFAULT NULL,
  stop_id       BIGINT NULL DEFAULT NULL,
  in_at         DATETIME NOT NULL,
  in_lat        DECIMAL(10,7) NULL DEFAULT NULL,
  in_lng        DECIMAL(10,7) NULL DEFAULT NULL,
  in_accuracy_m INT NULL DEFAULT NULL,
  in_distance_m INT NULL DEFAULT NULL,
  selfie_id     BIGINT NULL DEFAULT NULL,                    -- route_files
  out_at        DATETIME NULL DEFAULT NULL,
  out_lat       DECIMAL(10,7) NULL DEFAULT NULL,
  out_lng       DECIMAL(10,7) NULL DEFAULT NULL,
  out_mode      ENUM('manual','auto','day_end') NULL DEFAULT NULL,
  minutes       INT NULL DEFAULT NULL,
  nocollect_reason_id INT NULL DEFAULT NULL,
  nocollect_note VARCHAR(255) NULL DEFAULT NULL,
  promise_date  DATE NULL DEFAULT NULL,
  delay_reason_id INT NULL DEFAULT NULL,
  delay_note    VARCHAR(255) NULL DEFAULT NULL,
  reasons_done  TINYINT(1) NOT NULL DEFAULT 0,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_visit_uuid (client_uuid),
  INDEX (user_id, in_at), INDEX (customer_id), INDEX (day_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_collections (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  client_uuid   VARCHAR(40) NOT NULL,
  user_id       INT NOT NULL,
  customer_id   INT NOT NULL,
  visit_id      BIGINT NULL DEFAULT NULL,                    -- NULL: entered on the website
  mode          ENUM('cash','upi','bank','cheque') NOT NULL,
  amount        DECIMAL(12,2) NOT NULL,
  ref_no        VARCHAR(60) NULL DEFAULT NULL,               -- UPI / bank reference
  cheque_no     VARCHAR(30) NULL DEFAULT NULL,
  cheque_date   DATE NULL DEFAULT NULL,
  cheque_bank   VARCHAR(80) NULL DEFAULT NULL,
  note          VARCHAR(255) NULL DEFAULT NULL,
  proof_id      BIGINT NULL DEFAULT NULL,                    -- route_files: cash photo / screenshot / cheque photo
  ack_id        BIGINT NULL DEFAULT NULL,                    -- route_files: photo of a handwritten acknowledgement
  status        ENUM('awaiting','needs_correction','verified','rejected','cancelled') NOT NULL DEFAULT 'awaiting',
  reject_reason_id INT NULL DEFAULT NULL,
  reject_note   VARCHAR(255) NULL DEFAULT NULL,
  verified_by   INT NULL DEFAULT NULL,
  verified_at   DATETIME NULL DEFAULT NULL,
  payment_id    BIGINT NULL DEFAULT NULL,                    -- customer_payments, made when verified (phase 3)
  collected_at  DATETIME NOT NULL,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_rcol_uuid (client_uuid),
  INDEX (user_id, collected_at), INDEX (customer_id, status), INDEX (visit_id), INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_files (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  kind        ENUM('selfie','proof','ack') NOT NULL,
  user_id     INT NULL DEFAULT NULL,
  width       INT NOT NULL DEFAULT 0,
  height      INT NOT NULL DEFAULT 0,
  bytes       INT NOT NULL DEFAULT 0,
  data        MEDIUMBLOB NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS quotation_files (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  quotation_id  BIGINT NOT NULL,
  kind          ENUM('photo','voice') NOT NULL,
  mime          VARCHAR(40) NOT NULL DEFAULT 'image/jpeg',
  seconds       INT NULL DEFAULT NULL,                       -- voice length
  bytes         INT NOT NULL DEFAULT 0,
  data          MEDIUMBLOB NOT NULL,
  created_by    INT NULL DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (quotation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V063 Route collection, phase 3: verification, receipts, cash handover, collections dashboard
-- (docs/route-collection/phase-3-collections.md, includes/route_collection.php).
--   cash_handovers   cash a route user hands over to the office. pending until the admin confirms it: received (the full
--                    amount) or short (received_amount less than the amount, short_amount = the difference).
--                    Cash in hand = cash collected (not rejected / cancelled) − received_amount of confirmed handovers.
--   permissions      route.verify (verify / reject collections), route.collections (the 3-level dashboard),
--                    route.cash (confirm cash handovers, daily cash report).
--   route_receipt_auto  1: the WhatsApp receipt opens as soon as a collection is verified; 0: a "Send receipt" button.
CREATE TABLE IF NOT EXISTS cash_handovers (
  id              BIGINT AUTO_INCREMENT PRIMARY KEY,
  client_uuid     VARCHAR(40) NOT NULL,
  user_id         INT NOT NULL,
  amount          DECIMAL(12,2) NOT NULL,
  note            VARCHAR(255) NULL DEFAULT NULL,
  handed_at       DATETIME NOT NULL,
  status          ENUM('pending','received','short','cancelled') NOT NULL DEFAULT 'pending',
  received_amount DECIMAL(12,2) NULL DEFAULT NULL,
  short_amount    DECIMAL(12,2) NOT NULL DEFAULT 0,
  confirmed_by    INT NULL DEFAULT NULL,
  confirmed_at    DATETIME NULL DEFAULT NULL,
  confirm_note    VARCHAR(255) NULL DEFAULT NULL,
  UNIQUE KEY uq_cho_uuid (client_uuid),
  INDEX (user_id, handed_at), INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO settings (k, v) VALUES ('route_receipt_auto', '1');

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('route.verify',      'route', 'Route Collection', 'bi-signpost-split', 'Verify collections', 'Verify or reject what route users collected; verified money goes into the customer''s account', 'page', 'admin/route/verify.php', 1305),
  ('route.collections', 'route', 'Route Collection', 'bi-signpost-split', 'Collections dashboard', 'Collected per route user, cash / online, per customer', 'page', 'admin/route/collections.php', 1306),
  ('route.cash',        'route', 'Route Collection', 'bi-signpost-split', 'Cash handover', 'Confirm cash handed over by route users; daily cash in hand', 'page', 'admin/route/cash.php', 1307)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- roles that may not open Settings start without the new route admin pages (as in V061)
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.perm IN ('route.verify', 'route.collections', 'route.cash')
WHERE EXISTS (SELECT 1 FROM role_permissions d WHERE d.role_id = r.id AND d.allowed = 0 AND d.perm = 'settings.view');

-- V064 Route collection, phase 4: GPS tracking, live map, timeline, rank (docs/route-collection/phase-4-tracking-rank.md).
--   gps_points   where a route user was while on duty (Start Day … End Day): one point every few minutes from the
--                phone's on-duty service, stored on the phone when offline and uploaded later (client_uuid: never twice).
--                at = the phone's time of the point; battery in %.
--   permissions  route.live (live map and day timeline), route.rank (rank report).
CREATE TABLE IF NOT EXISTS gps_points (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  client_uuid VARCHAR(40) NOT NULL,
  user_id     INT NOT NULL,
  at          DATETIME NOT NULL,
  lat         DECIMAL(10,7) NOT NULL,
  lng         DECIMAL(10,7) NOT NULL,
  accuracy_m  INT NULL DEFAULT NULL,
  battery     TINYINT NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_gps_uuid (client_uuid),
  INDEX idx_gps_user_at (user_id, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('route.live', 'route', 'Route Collection', 'bi-signpost-split', 'Live map & timeline', 'Where route users are now, and the path and visits of any day', 'page', 'admin/route/live.php', 1308),
  ('route.rank', 'route', 'Route Collection', 'bi-signpost-split', 'Rank', 'Route users ranked: collection, visits, overdue, proof', 'page', 'admin/route/rank.php', 1309)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.perm IN ('route.live', 'route.rank')
WHERE EXISTS (SELECT 1 FROM role_permissions d WHERE d.role_id = r.id AND d.allowed = 0 AND d.perm = 'settings.view');

-- V066 (app 1.48) Loans in detail: without interest, paid back in daily / weekly / monthly instalments, also for a supplier's bills.
--   kind         money    = money borrowed: booked in when taken, every instalment is booked out
--                supplier = a supplier's bills paid in instalments: no money comes in, every instalment is a payment to that
--                           supplier (supplier_payments.loan_id), so what we owe the supplier goes down with it
--   repay_total  what has to be given back in all (no interest: the amount itself). NULL = older loans: EMI × number of EMIs
--   settled      closed by hand before everything was paid
ALTER TABLE loans
  ADD COLUMN kind ENUM('money','supplier') NOT NULL DEFAULT 'money' AFTER id,
  ADD COLUMN supplier_id INT NULL DEFAULT NULL AFTER kind,
  ADD COLUMN repay_total DECIMAL(12,2) NULL DEFAULT NULL AFTER interest_rate,
  ADD COLUMN phone VARCHAR(20) NULL DEFAULT NULL AFTER lender,
  ADD COLUMN ref_no VARCHAR(60) NULL DEFAULT NULL AFTER phone,
  ADD COLUMN settled TINYINT(1) NOT NULL DEFAULT 0 AFTER active;
ALTER TABLE supplier_payments ADD COLUMN loan_id INT NULL DEFAULT NULL;

-- V067 (app 1.49) Privileges per role for the mobile app alone: app_allowed = 0 → not in the app, the website as `allowed` says.
-- The app never gets more than the website. Everyone starts with what they have today.
ALTER TABLE role_permissions ADD COLUMN app_allowed TINYINT(1) NOT NULL DEFAULT 1 AFTER allowed;

-- V068 (app 1.54) Photos with a payment: the signed receipt, a G-Pay / bank screenshot … of money received from or given to a
-- customer or a supplier. Kept as resized JPEG in the database (private, served by admin/party/payment_photos.php; part of the
-- daily backup). includes/payment_files.php.
CREATE TABLE IF NOT EXISTS payment_files (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  kind        ENUM('customer','supplier') NOT NULL,     -- customer_payments or supplier_payments
  payment_id  BIGINT NOT NULL,
  width       INT DEFAULT NULL,
  height      INT DEFAULT NULL,
  bytes       INT NOT NULL DEFAULT 0,
  data        MEDIUMBLOB NOT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (kind, payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V069 (app 1.67) Bank messages answered in the app: which customer, supplier, loan or expense a bank SMS was (money in, money
-- out, a cheque that came to the bank), or that it was not the shop's. One row per message, so it is never saved twice, and the next
-- message with the same name picks the same party by itself. The SMS itself stays on the phone. includes/bank_messages.php.
CREATE TABLE IF NOT EXISTS bank_messages (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  ukey        CHAR(40) NOT NULL,                        -- the bank's reference (or amount + name + time) as a hash
  kind        ENUM('in','out','cheque') NOT NULL,
  amount      DECIMAL(14,2) NOT NULL,
  who         VARCHAR(80) DEFAULT NULL,                 -- the name as the bank wrote it
  who_key     VARCHAR(80) DEFAULT NULL,                 -- … letters and digits only, for the next message
  ref_no      VARCHAR(40) DEFAULT NULL,
  account     VARCHAR(8) DEFAULT NULL,                  -- last digits of the shop's account
  msg_at      DATETIME NOT NULL,
  status      ENUM('saved','ignored') NOT NULL DEFAULT 'saved',
  party_type  ENUM('customer','supplier','loan','expense') DEFAULT NULL,
  party_id    INT DEFAULT NULL,                         -- the customer, supplier or loan
  category    VARCHAR(80) DEFAULT NULL,                 -- the expense's category
  source      VARCHAR(20) DEFAULT NULL,                 -- where the money was entered: customer_payments, supplier_payments,
  source_id   BIGINT DEFAULT NULL,                      -- money_transfers (loans) or expenses, and its id
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bank_message (ukey),
  INDEX (who_key, kind),
  INDEX (source, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V071 (app 1.68) Photos and PDFs with a reminder: the cheque, front and back, the supplier's bill … Photos are kept as resized JPEG,
-- a PDF as it came (its data starts with %PDF-); private (served by admin/reminders/file.php and the app's API), part of the daily
-- backup. includes/reminder_files.php.
CREATE TABLE IF NOT EXISTS reminder_files (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  reminder_id  INT NOT NULL,
  title        VARCHAR(150) DEFAULT NULL,                -- original file name
  width        INT DEFAULT NULL,
  height       INT DEFAULT NULL,
  bytes        INT NOT NULL DEFAULT 0,
  data         MEDIUMBLOB NOT NULL,
  created_by   INT DEFAULT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (reminder_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- V075 Service and warranty (includes/service_jobs.php, includes/warranty.php): a phone the shop repairs (shops with "Mobile phones: IMEI
-- numbers" on) or a product under warranty (every other shop), from the customer's request on the website or the counter, to ready /
-- handed over or declined. The customer follows it with the tracking code and gets an email at the start, when it is ready, and when it is
-- declined. service_claims = units sent back to the company / distributor, and what came back.
CREATE TABLE IF NOT EXISTS service_jobs (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  job_no        VARCHAR(30) NOT NULL,                      -- SRV/26-27/0001
  track_code    CHAR(8) NOT NULL,                          -- what the customer types; shown as XXXX-XXXX, printed on the label
  source        ENUM('shop','web') NOT NULL DEFAULT 'shop',
  kind          VARCHAR(10) NOT NULL DEFAULT 'phone',      -- phone (repair) | warranty
  status        VARCHAR(12) NOT NULL DEFAULT 'received',   -- requested, received, repairing, waiting, sent, back, ready, delivered, declined
  customer_id   INT DEFAULT NULL,
  cust_name     VARCHAR(150) NOT NULL,
  cust_phone    VARCHAR(20) DEFAULT NULL,
  cust_email    VARCHAR(150) DEFAULT NULL,
  brand         VARCHAR(60) DEFAULT NULL,
  model         VARCHAR(180) DEFAULT NULL,
  imei          VARCHAR(80) DEFAULT NULL,                  -- IMEI / serial number
  item_id       INT DEFAULT NULL,                          -- warranty: the product, its bill and how long the warranty runs
  invoice_id    INT DEFAULT NULL,
  bill_no       VARCHAR(40) DEFAULT NULL,
  sold_on       DATE DEFAULT NULL,
  warranty_until DATE DEFAULT NULL,
  service_need  VARCHAR(200) NOT NULL,                     -- screen, battery …
  comments      VARCHAR(2000) DEFAULT NULL,                -- the customer's own words
  accessories   VARCHAR(200) DEFAULT NULL,                 -- left with the phone: charger, SIM …
  estimate      DECIMAL(12,2) DEFAULT NULL,                -- the customer sees it
  promised_on   DATE DEFAULT NULL,                         -- … and this
  reason        VARCHAR(30) DEFAULT NULL,                  -- why it was declined: SERVICE_REASONS
  reason_note   VARCHAR(500) DEFAULT NULL,                 -- … in the shop's own words; the customer sees both
  staff_note    VARCHAR(1000) DEFAULT NULL,                -- only the shop sees it
  received_at   DATETIME DEFAULT NULL,                     -- the phone is (was) in the shop
  mailed_received DATETIME DEFAULT NULL,                   -- each email goes by itself once
  mailed_ready    DATETIME DEFAULT NULL,
  mailed_declined DATETIME DEFAULT NULL,
  client_uuid   VARCHAR(40) DEFAULT NULL,                  -- the app / form sends a job again after a lost answer: never twice
  ip_hash       CHAR(40) DEFAULT NULL,                     -- website requests: how many from one address
  created_by    INT DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_service_job_no (job_no),
  UNIQUE KEY uq_service_track (track_code),
  UNIQUE KEY uq_service_uuid (client_uuid),
  INDEX (status), INDEX (customer_id), INDEX (cust_phone), INDEX (imei), INDEX (ip_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- every change of the status, for the customer's timeline
CREATE TABLE IF NOT EXISTS service_job_events (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  job_id      INT NOT NULL,
  status      VARCHAR(12) NOT NULL,
  note        VARCHAR(500) DEFAULT NULL,                   -- the customer sees it
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- one unit sent back to the company / distributor: which number, when, and what came back when (back_on NULL = still there)
CREATE TABLE IF NOT EXISTS service_claims (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  claim_no      VARCHAR(30) NOT NULL,                      -- CLM/26-27/0001
  job_id        INT DEFAULT NULL,                          -- the customer's service / warranty job; NULL = the shop's own unit
  item_id       INT DEFAULT NULL,
  product       VARCHAR(180) NOT NULL,
  serial_out    VARCHAR(80) DEFAULT NULL,                  -- the number given to the company
  prev_status   VARCHAR(12) DEFAULT NULL,                  -- … and what it was on the register (item_serials): sold | in_stock
  invoice_id    INT DEFAULT NULL,                          -- the bill it was sold on
  supplier_id   INT DEFAULT NULL,
  company       VARCHAR(150) NOT NULL,
  ref_no        VARCHAR(80) DEFAULT NULL,                  -- the company's complaint / docket number
  courier       VARCHAR(150) DEFAULT NULL,
  sent_on       DATE NOT NULL,
  note_out      VARCHAR(500) DEFAULT NULL,
  outcome       VARCHAR(12) DEFAULT NULL,                  -- replaced, repaired, credit, rejected
  serial_in     VARCHAR(80) DEFAULT NULL,                  -- the number of the new unit
  amount        DECIMAL(12,2) DEFAULT NULL,                -- credit given / charge paid
  back_on       DATE DEFAULT NULL,
  note_back     VARCHAR(500) DEFAULT NULL,
  client_uuid   VARCHAR(40) DEFAULT NULL,
  created_by    INT DEFAULT NULL,
  closed_by     INT DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_service_claim_no (claim_no),
  UNIQUE KEY uq_service_claim_uuid (client_uuid),
  INDEX (job_id), INDEX (item_id, serial_out), INDEX (serial_in), INDEX (supplier_id), INDEX (back_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- photos (resized JPEG, in data) and one video (a private file, its name in disk_name) of the phone; only the shop sees them
CREATE TABLE IF NOT EXISTS service_job_files (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  job_id      INT NOT NULL,
  kind        ENUM('photo','video') NOT NULL DEFAULT 'photo',
  title       VARCHAR(150) DEFAULT NULL,
  mime        VARCHAR(40) NOT NULL,
  bytes       INT NOT NULL DEFAULT 0,
  data        MEDIUMBLOB DEFAULT NULL,
  disk_name   VARCHAR(80) DEFAULT NULL,
  created_by  INT DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('service.view', 'service', 'Service and warranty', 'bi-tools', 'See service and warranty jobs', 'The list of jobs, one job and its label, the units sent to the company', 'page', 'admin/service/index.php,admin/service/view.php,admin/service/file.php,admin/service/claims.php', 1400),
  ('service.manage', 'service', 'Service and warranty', 'bi-tools', 'Add and update service and warranty jobs', 'Take in a phone or product, change its status, decline, email the customer, send units to the company and take them back', 'action', 'admin/service/edit.php', 1401)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);
