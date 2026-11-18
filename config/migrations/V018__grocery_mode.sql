-- Grocery mode + stock control for both kinds of shop.
--   * settings.business_type: 'spares' (auto spare parts, the original) or 'grocery' — chosen in the setup wizard.
--   * Quantities get 3 decimals (10.250 KG, 0.500 KG loose sales).
--   * Pack sizes: one product in several weights / packs, each its own stock item with its own prices
--     (items.group_id = id of the first size; base_name + pack_size make the name, e.g. "50 GM" + "Turmeric Powder").
--   * Barcode on items; batch / expiry / free qty on purchase lines.
--   * Purchase returns (debit notes to the supplier), goods the supplier takes from us, free goods & wastage, offers (10 + 1 free).

INSERT IGNORE INTO settings (k, v) VALUES ('business_type', 'spares');

ALTER TABLE items
  MODIFY stock_qty DECIMAL(12,3) NOT NULL DEFAULT 0,
  MODIFY reorder_level DECIMAL(12,3) NOT NULL DEFAULT 0,
  ADD COLUMN base_name VARCHAR(180) NULL DEFAULT NULL AFTER name,
  ADD COLUMN pack_size VARCHAR(30) NULL DEFAULT NULL AFTER base_name,
  ADD COLUMN group_id INT NULL DEFAULT NULL AFTER pack_size,
  ADD COLUMN barcode VARCHAR(40) NULL DEFAULT NULL AFTER mfr_part_no,
  ADD INDEX (group_id), ADD INDEX (barcode);

ALTER TABLE stock_movements
  MODIFY type ENUM('purchase','sale','adjustment','sale_return','purchase_return','opening','free','waste') NOT NULL,
  MODIFY qty_change DECIMAL(12,3) NOT NULL,
  MODIFY balance DECIMAL(12,3) NOT NULL DEFAULT 0;

ALTER TABLE purchase_items
  MODIFY qty DECIMAL(12,3) NOT NULL DEFAULT 0,
  ADD COLUMN free_qty DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER qty,
  ADD COLUMN batch_no VARCHAR(40) NULL DEFAULT NULL,
  ADD COLUMN expiry_date DATE NULL DEFAULT NULL,
  ADD INDEX (expiry_date);

ALTER TABLE invoice_items        MODIFY qty DECIMAL(12,3) NOT NULL DEFAULT 0;
ALTER TABLE quotation_items      MODIFY qty DECIMAL(12,3) NOT NULL DEFAULT 0;
ALTER TABLE customer_goods_items MODIFY qty DECIMAL(12,3) NOT NULL;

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
