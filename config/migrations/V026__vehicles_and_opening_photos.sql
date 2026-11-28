-- V026 (1) A customer can have many vehicles (a school with 5 buses …): customer_vehicles, one row each.
--          customers.vehicle_no / vehicle_model keep the FIRST vehicle, so bills, search and PDFs work as before.
--      (2) Photos of old records behind an opening balance (old credit book pages …), for customers and suppliers.
--          Kept in the database (private, and inside the daily database backup), resized JPEG.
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

INSERT IGNORE INTO customer_vehicles (customer_id, vehicle_no, model, sort)
SELECT id, UPPER(TRIM(vehicle_no)), NULLIF(TRIM(vehicle_model), ''), 0 FROM customers WHERE TRIM(COALESCE(vehicle_no, '')) <> '';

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
