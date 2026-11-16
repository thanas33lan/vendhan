-- Goods a customer gives the shop (the shop buys material from a customer). The items go into stock and the
-- total is credited to the customer's account (reduces what they owe). Kept apart from supplier purchases, so it
-- stays out of the GST purchase register.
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
