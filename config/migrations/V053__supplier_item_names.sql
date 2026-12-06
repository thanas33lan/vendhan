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
