-- V039 Godowns (stock in more than one place). The main godown is not stored per product: it holds whatever is not
-- in another godown (items.stock_qty − godown_stock of the others), so every existing stock movement keeps working.
-- A user works in one godown at a time (switch in the top bar); their bills / purchases / returns move that
-- godown's stock. Stock transfers move goods between godowns without changing the total.
CREATE TABLE IF NOT EXISTS godowns (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(80) NOT NULL,
  address    VARCHAR(255) NULL DEFAULT NULL,
  is_main    TINYINT(1) NOT NULL DEFAULT 0,
  active     TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO godowns (name, is_main) SELECT 'Main shop', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM godowns WHERE is_main = 1);

CREATE TABLE IF NOT EXISTS godown_stock (
  item_id    INT NOT NULL,
  godown_id  INT NOT NULL,
  qty        DECIMAL(12,3) NOT NULL DEFAULT 0,
  PRIMARY KEY (item_id, godown_id), INDEX (godown_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stock_transfers (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  transfer_no  VARCHAR(30) NOT NULL UNIQUE,
  from_godown  INT NOT NULL,
  to_godown    INT NOT NULL,
  transfer_date DATE NOT NULL,
  note         VARCHAR(255) NULL DEFAULT NULL,
  created_by   INT NULL DEFAULT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (transfer_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stock_transfer_items (
  id           BIGINT AUTO_INCREMENT PRIMARY KEY,
  transfer_id  INT NOT NULL,
  item_id      INT NOT NULL,
  description  VARCHAR(200) NOT NULL,
  qty          DECIMAL(12,3) NOT NULL,
  INDEX (transfer_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE stock_movements
  MODIFY type ENUM('purchase','sale','adjustment','sale_return','purchase_return','opening','free','waste','transfer') NOT NULL,
  ADD COLUMN godown_id INT NULL DEFAULT NULL AFTER item_id;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('stock.godowns', 'items', 'Stock', 'bi-box-seam', 'Godowns & stock transfers', 'Add godowns, see stock per godown, move goods between them', 'page', 'admin/stock/godowns.php', 506)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);
