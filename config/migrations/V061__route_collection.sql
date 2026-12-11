-- V061 Route collection, phase 1: admin setup (docs/route-collection, includes/route_collection.php).
--   roles.is_route_collection   1 = "Route line collection role": its users see only the customers on their routes
--                               (party_scope forced on) and may only use statements, past bills and quotations.
--   users.route_any_customer    1 = may visit customers that are not in today's plan.
--   routes / route_customers    a route = an ordered list of customers (seq), each with an optional check-in radius.
--   route_schedule              per user: Mon (1) … Sun (7) → route; repeats every week.
--   route_schedule_overrides    one date for one user: another route, or absent / leave.
--   route_reasons               reasons the route user picks: no collection, delay over the limit, collection rejected.
--   route_discounts             discount % from MRP set by the admin: per customer, optionally per brand or product.
--                               Most specific wins: product > brand > customer > the product's own dealer price.
--   settings route_*            check-in radius, auto check-out, delay limit, GPS interval, auto End Day, rank weights …
ALTER TABLE roles ADD COLUMN is_route_collection TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN route_any_customer TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS routes (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL,
  area        VARCHAR(120) NULL DEFAULT NULL,                -- area / beat
  notes       VARCHAR(400) NULL DEFAULT NULL,
  active      TINYINT(1) NOT NULL DEFAULT 1,
  created_by  INT NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_customers (
  route_id    INT NOT NULL,
  customer_id INT NOT NULL,
  seq         INT NOT NULL DEFAULT 0,                        -- order of the stops
  radius_m    INT NULL DEFAULT NULL,                         -- check-in radius; NULL = setting route_radius_m
  PRIMARY KEY (route_id, customer_id),
  INDEX (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_schedule (
  user_id     INT NOT NULL,
  weekday     TINYINT NOT NULL,                              -- 1 = Monday … 7 = Sunday (ISO)
  route_id    INT NOT NULL,
  PRIMARY KEY (user_id, weekday),
  INDEX (route_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_schedule_overrides (
  user_id     INT NOT NULL,
  day         DATE NOT NULL,
  route_id    INT NULL DEFAULT NULL,                         -- NULL with absent = 1: leave
  absent      TINYINT(1) NOT NULL DEFAULT 0,
  note        VARCHAR(255) NULL DEFAULT NULL,
  created_by  INT NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, day),
  INDEX (day), INDEX (route_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_reasons (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  type        ENUM('nocollect','delay','reject') NOT NULL,
  label       VARCHAR(120) NOT NULL,
  asks_date   TINYINT(1) NOT NULL DEFAULT 0,                 -- "Promised to pay on date": the user picks the date
  sort        INT NOT NULL DEFAULT 0,
  active      TINYINT(1) NOT NULL DEFAULT 1,                 -- switched off, never deleted (visits point to it)
  INDEX (type, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS route_discounts (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  brand       VARCHAR(100) NOT NULL DEFAULT '',              -- '' = not for one brand (items.brand)
  item_id     INT NOT NULL DEFAULT 0,                        -- 0 = not for one product
  pct         DECIMAL(5,2) NOT NULL DEFAULT 0,               -- % off the MRP
  updated_by  INT NULL DEFAULT NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_route_discount (customer_id, brand, item_id),
  INDEX (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO route_reasons (type, label, asks_date, sort) VALUES
  ('nocollect', 'Shop closed', 0, 1),
  ('nocollect', 'Owner not available', 0, 2),
  ('nocollect', 'Promised to pay on date', 1, 3),
  ('nocollect', 'Payment dispute / bill mismatch', 0, 4),
  ('nocollect', 'Cash not ready', 0, 5),
  ('nocollect', 'Will pay online', 0, 6),
  ('nocollect', 'Other', 0, 7),
  ('delay', 'Waiting for owner', 0, 1),
  ('delay', 'Order discussion', 0, 2),
  ('delay', 'Stock check / returns', 0, 3),
  ('delay', 'Payment counting', 0, 4),
  ('delay', 'Dispute', 0, 5),
  ('delay', 'Other', 0, 6),
  ('reject', 'Money not received in account', 0, 1),
  ('reject', 'Screenshot fake / old / used twice', 0, 2),
  ('reject', 'Amount mismatch', 0, 3),
  ('reject', 'Wrong customer', 0, 4),
  ('reject', 'Cheque details wrong / unreadable', 0, 5),
  ('reject', 'Cash handed over is short', 0, 6),
  ('reject', 'Other', 0, 7);

INSERT IGNORE INTO settings (k, v) VALUES
  ('route_radius_m', '100'), ('route_away_m', '250'), ('route_away_min', '3'), ('route_delay_min', '30'),
  ('route_gps_min', '2'), ('route_auto_end', '21:00'), ('route_idle_min', '10'), ('route_overdue_days', '15'),
  ('route_voice_max_s', '120'), ('route_rank_weights', '40,25,20,15');

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('route.routes',    'route', 'Route Collection', 'bi-signpost-split', 'Routes', 'Make routes: the customers in visiting order, on a map', 'page', 'admin/route/routes.php', 1300),
  ('route.schedule',  'route', 'Route Collection', 'bi-signpost-split', 'Weekly schedule', 'Which route each route user visits on each weekday, and one-day changes / leave', 'page', 'admin/route/schedule.php', 1301),
  ('route.reasons',   'route', 'Route Collection', 'bi-signpost-split', 'Reasons', 'Reasons for no collection, delay and rejected collections', 'page', 'admin/route/reasons.php', 1302),
  ('route.discounts', 'route', 'Route Collection', 'bi-signpost-split', 'Discounts', 'Discount % from MRP per customer, brand or product', 'page', 'admin/route/discounts.php', 1303),
  ('route.settings',  'route', 'Route Collection', 'bi-signpost-split', 'Route collection settings', 'Settings → Route collection: radius, delay limit, GPS, rank weights', 'action', NULL, 1304)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- roles that may not open Settings start without the route admin pages
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.module = 'route'
WHERE EXISTS (SELECT 1 FROM role_permissions d WHERE d.role_id = r.id AND d.allowed = 0 AND d.perm = 'settings.view');
