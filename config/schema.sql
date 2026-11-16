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
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('admin','staff') NOT NULL DEFAULT 'staff',
  active        TINYINT(1) NOT NULL DEFAULT 1,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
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
  name           VARCHAR(180) NOT NULL,
  brand          VARCHAR(100) DEFAULT NULL,
  category       VARCHAR(100) DEFAULT NULL,
  hsn_code       VARCHAR(20)  DEFAULT NULL,
  unit           VARCHAR(20)  NOT NULL DEFAULT 'Nos',
  gst_rate       DECIMAL(5,2) NOT NULL DEFAULT 18.00,
  purchase_price DECIMAL(12,4) NOT NULL DEFAULT 0,   -- prices are stored before GST
  sale_price     DECIMAL(12,4) NOT NULL DEFAULT 0,
  dealer_price   DECIMAL(12,4) NOT NULL DEFAULT 0,   -- 0 = use sale_price for dealers too
  mrp            DECIMAL(12,2) NOT NULL DEFAULT 0,   -- MRP always includes GST
  price_includes_gst TINYINT(1) NOT NULL DEFAULT 0,  -- enter/show this item's prices including GST
  stock_qty      DECIMAL(12,2) NOT NULL DEFAULT 0,
  reorder_level  DECIMAL(12,2) NOT NULL DEFAULT 0,
  rack_location  VARCHAR(60)  DEFAULT NULL,
  active         TINYINT(1) NOT NULL DEFAULT 1,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (name), INDEX (brand), INDEX (category), INDEX (mfr_part_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stock_movements (
  id         BIGINT AUTO_INCREMENT PRIMARY KEY,
  item_id    INT NOT NULL,
  type       ENUM('purchase','sale','adjustment','sale_return','purchase_return','opening') NOT NULL,
  qty_change DECIMAL(12,2) NOT NULL,
  balance    DECIMAL(12,2) NOT NULL DEFAULT 0,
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
  phone           VARCHAR(20) DEFAULT NULL,
  gstin           VARCHAR(20) DEFAULT NULL,
  state_code      VARCHAR(2)  DEFAULT NULL,
  address         VARCHAR(400) DEFAULT NULL,
  opening_balance DECIMAL(12,2) NOT NULL DEFAULT 0,   -- +ve = we owe them
  active          TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (name)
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
  qty         DECIMAL(12,2) NOT NULL DEFAULT 0,
  rate        DECIMAL(12,2) NOT NULL DEFAULT 0,
  gst_rate    DECIMAL(5,2) NOT NULL DEFAULT 0,
  amount      DECIMAL(12,2) NOT NULL DEFAULT 0,
  INDEX (purchase_id), INDEX (item_id)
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
  order_date    DATE NULL DEFAULT NULL,             -- customer's order date (optional, printed when set)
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
  INDEX (customer_id), INDEX (invoice_date), INDEX (status), INDEX (day_bill_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoice_items (
  id             BIGINT AUTO_INCREMENT PRIMARY KEY,
  invoice_id     BIGINT NOT NULL,
  item_id        INT DEFAULT NULL,
  part_number    VARCHAR(80) DEFAULT NULL,
  description    VARCHAR(200) NOT NULL,
  hsn_code       VARCHAR(20) DEFAULT NULL,
  qty            DECIMAL(12,2) NOT NULL DEFAULT 0,
  rate           DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount       DECIMAL(12,2) NOT NULL DEFAULT 0,
  gst_rate       DECIMAL(5,2) NOT NULL DEFAULT 0,
  taxable_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  cgst           DECIMAL(12,2) NOT NULL DEFAULT 0,
  sgst           DECIMAL(12,2) NOT NULL DEFAULT 0,
  igst           DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount         DECIMAL(12,2) NOT NULL DEFAULT 0,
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
  qty         DECIMAL(12,2) NOT NULL,
  rate        DECIMAL(12,2) NOT NULL,
  amount      DECIMAL(12,2) NOT NULL,
  INDEX (goods_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS quotations (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  quote_no    VARCHAR(40) NOT NULL UNIQUE,
  customer_id INT DEFAULT NULL,
  customer_name VARCHAR(150) DEFAULT NULL,
  customer_phone VARCHAR(20) DEFAULT NULL,
  quote_date  DATE NOT NULL,
  valid_until DATE DEFAULT NULL,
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
  INDEX (customer_id), INDEX (quote_date), INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS quotation_items (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  quotation_id  BIGINT NOT NULL,
  item_id       INT DEFAULT NULL,
  part_number   VARCHAR(80) DEFAULT NULL,
  description   VARCHAR(200) NOT NULL,
  hsn_code      VARCHAR(20) DEFAULT NULL,
  qty           DECIMAL(12,2) NOT NULL DEFAULT 0,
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
