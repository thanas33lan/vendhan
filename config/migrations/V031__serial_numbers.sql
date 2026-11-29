-- V031 Serial numbers for products where every unit has its own number (batteries, inverters …).
-- items.has_serial switches it on per product. The serials typed on a purchase / bill line are kept on the line
-- (printed under the product name) and in item_serials, the register of every unit: in stock or sold, from which
-- purchase, on which bill. Serials are optional; a serial sold that was never purchased is added as sold.
ALTER TABLE items ADD COLUMN has_serial TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE purchase_items ADD COLUMN serials TEXT DEFAULT NULL;
ALTER TABLE invoice_items ADD COLUMN serials TEXT DEFAULT NULL;

CREATE TABLE IF NOT EXISTS item_serials (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  item_id     INT NOT NULL,
  serial      VARCHAR(80) NOT NULL,
  status      ENUM('in_stock','sold') NOT NULL DEFAULT 'in_stock',
  purchase_id BIGINT DEFAULT NULL,                    -- bought on (NULL: never entered on a purchase)
  invoice_id  BIGINT DEFAULT NULL,                    -- sold on
  sold_on     DATE DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_item_serial (item_id, serial),
  INDEX (serial), INDEX (invoice_id), INDEX (purchase_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
