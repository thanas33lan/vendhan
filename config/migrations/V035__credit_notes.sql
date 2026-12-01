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
