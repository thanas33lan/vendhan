-- V050 Online shop on the public website (shop.php, product.php, cart.php, checkout.php, order.php — includes/shop.php).
-- Product photos (up to 3 shown per product), orders placed on the website (cash on delivery) and the admin pages
-- admin/shop/orders.php + order.php. An order becomes a normal bill with "Make bill" (admin/invoices/edit.php?web_order=).

-- Photos of a product for the website: an upload (shop's own photo) or a free picture (public domain / CC0, Openverse).
CREATE TABLE IF NOT EXISTS item_images (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  item_id     INT NOT NULL,
  file        VARCHAR(190) NOT NULL,                 -- relative to the app folder: assets/uploads[/c/<code>]/products/…webp
  sort        TINYINT NOT NULL DEFAULT 0,            -- 0 = main picture
  source      ENUM('upload','free') NOT NULL DEFAULT 'upload',
  licence     VARCHAR(20)  NULL DEFAULT NULL,        -- free pictures: cc0 / pdm
  credit      VARCHAR(255) NULL DEFAULT NULL,        -- free pictures: title and creator
  source_url  VARCHAR(400) NULL DEFAULT NULL,        -- free pictures: page the picture came from
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (item_id, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Orders from the website. Prices are the shop's prices including GST at the moment of ordering.
CREATE TABLE IF NOT EXISTS web_orders (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  order_no        VARCHAR(20) NOT NULL UNIQUE,       -- W00001
  token           CHAR(32) NOT NULL,                 -- the buyer's link to their order page (order.php?no=&t=)
  customer_id     INT NULL DEFAULT NULL,             -- matched by phone, or set when the bill is made
  name            VARCHAR(150) NOT NULL,
  phone           VARCHAR(20) NOT NULL,
  email           VARCHAR(150) NULL DEFAULT NULL,
  address         VARCHAR(400) NOT NULL,
  city            VARCHAR(80) NULL DEFAULT NULL,
  pincode         VARCHAR(10) NULL DEFAULT NULL,
  vehicle         VARCHAR(80) NULL DEFAULT NULL,     -- vehicle the parts are for (optional)
  note            VARCHAR(500) NULL DEFAULT NULL,
  payment         VARCHAR(20) NOT NULL DEFAULT 'cod',
  status          ENUM('new','confirmed','packed','shipped','delivered','cancelled') NOT NULL DEFAULT 'new',
  items_total     DECIMAL(12,2) NOT NULL DEFAULT 0,  -- incl. GST
  delivery_charge DECIMAL(12,2) NOT NULL DEFAULT 0,
  total           DECIMAL(12,2) NOT NULL DEFAULT 0,
  invoice_id      BIGINT NULL DEFAULT NULL,          -- the bill made from this order
  staff_note      VARCHAR(500) NULL DEFAULT NULL,
  ip              VARCHAR(45) NULL DEFAULT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (status, created_at), INDEX (phone), INDEX (invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS web_order_items (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  order_id    INT NOT NULL,
  item_id     INT NULL DEFAULT NULL,
  part_number VARCHAR(80) NULL DEFAULT NULL,
  name        VARCHAR(180) NOT NULL,
  qty         DECIMAL(12,3) NOT NULL,
  rate        DECIMAL(12,2) NOT NULL,                -- per unit incl. GST
  gst_rate    DECIMAL(5,2) NOT NULL DEFAULT 0,
  amount      DECIMAL(12,2) NOT NULL,
  INDEX (order_id), INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('shop.orders', 'shop', 'Online shop', 'bi-cart3', 'See and handle online orders', 'Orders from the website: confirm, pack, deliver, make the bill', 'page', 'admin/shop/orders.php,admin/shop/order.php', 1160),
  ('shop.photos', 'shop', 'Online shop', 'bi-cart3', 'Add / remove product photos', 'Photos shown in the online shop (own photos and free pictures)', 'page', 'admin/items/photos.php', 1161)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- the shop is open on the website once this migration is applied (Online orders → Shop settings can close it)
INSERT IGNORE INTO settings (k, v) VALUES ('shop_on', '1');
