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
