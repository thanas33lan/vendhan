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
