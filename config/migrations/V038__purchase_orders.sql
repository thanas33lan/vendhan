-- V038 Purchase orders: what we ask a supplier to send (PO/<FY>/0001). No stock or money moves until the goods
-- come: "Receive goods" opens the purchase entry filled from the order; saving it marks the lines received.
CREATE TABLE IF NOT EXISTS purchase_orders (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  po_no         VARCHAR(30) NOT NULL UNIQUE,
  supplier_id   INT NOT NULL,
  po_date       DATE NOT NULL,
  expected_date DATE NULL DEFAULT NULL,
  status        ENUM('open','partial','received','cancelled') NOT NULL DEFAULT 'open',
  subtotal      DECIMAL(12,2) NOT NULL DEFAULT 0,
  gst_amount    DECIMAL(12,2) NOT NULL DEFAULT 0,
  total         DECIMAL(12,2) NOT NULL DEFAULT 0,
  notes         VARCHAR(400) NULL DEFAULT NULL,
  last_purchase_id BIGINT NULL DEFAULT NULL,
  created_by    INT NULL DEFAULT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (supplier_id), INDEX (po_date), INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS purchase_order_items (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  order_id      INT NOT NULL,
  item_id       INT NOT NULL,
  part_number   VARCHAR(80) NULL DEFAULT NULL,
  description   VARCHAR(200) NOT NULL,
  qty           DECIMAL(12,3) NOT NULL,
  received_qty  DECIMAL(12,3) NOT NULL DEFAULT 0,
  rate          DECIMAL(12,2) NOT NULL DEFAULT 0,          -- before GST
  gst_rate      DECIMAL(5,2) NOT NULL DEFAULT 0,
  amount        DECIMAL(12,2) NOT NULL DEFAULT 0,           -- qty × rate
  INDEX (order_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('purchases.orders', 'purchases', 'Purchases', 'bi-truck', 'Purchase orders', 'Order goods from a supplier, send by WhatsApp, receive them as a purchase', 'page', 'admin/purchases/orders.php,admin/purchases/order.php', 605)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);
