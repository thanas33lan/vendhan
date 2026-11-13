-- Day bills: one merged GST invoice per day for all receipts to DIRECT CUSTOMERS (see includes/day_bill.php).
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
ALTER TABLE invoices ADD COLUMN day_bill_id INT NULL DEFAULT NULL AFTER invoice_type, ADD INDEX idx_day_bill (day_bill_id);
