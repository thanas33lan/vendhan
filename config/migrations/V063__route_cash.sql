-- V063 Route collection, phase 3: verification, receipts, cash handover, collections dashboard
-- (docs/route-collection/phase-3-collections.md, includes/route_collection.php).
--   cash_handovers   cash a route user hands over to the office. pending until the admin confirms it: received (the full
--                    amount) or short (received_amount less than the amount, short_amount = the difference).
--                    Cash in hand = cash collected (not rejected / cancelled) − received_amount of confirmed handovers.
--   permissions      route.verify (verify / reject collections), route.collections (the 3-level dashboard),
--                    route.cash (confirm cash handovers, daily cash report).
--   route_receipt_auto  1: the WhatsApp receipt opens as soon as a collection is verified; 0: a "Send receipt" button.
CREATE TABLE IF NOT EXISTS cash_handovers (
  id              BIGINT AUTO_INCREMENT PRIMARY KEY,
  client_uuid     VARCHAR(40) NOT NULL,
  user_id         INT NOT NULL,
  amount          DECIMAL(12,2) NOT NULL,
  note            VARCHAR(255) NULL DEFAULT NULL,
  handed_at       DATETIME NOT NULL,
  status          ENUM('pending','received','short','cancelled') NOT NULL DEFAULT 'pending',
  received_amount DECIMAL(12,2) NULL DEFAULT NULL,
  short_amount    DECIMAL(12,2) NOT NULL DEFAULT 0,
  confirmed_by    INT NULL DEFAULT NULL,
  confirmed_at    DATETIME NULL DEFAULT NULL,
  confirm_note    VARCHAR(255) NULL DEFAULT NULL,
  UNIQUE KEY uq_cho_uuid (client_uuid),
  INDEX (user_id, handed_at), INDEX (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO settings (k, v) VALUES ('route_receipt_auto', '1');

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('route.verify',      'route', 'Route Collection', 'bi-signpost-split', 'Verify collections', 'Verify or reject what route users collected; verified money goes into the customer''s account', 'page', 'admin/route/verify.php', 1305),
  ('route.collections', 'route', 'Route Collection', 'bi-signpost-split', 'Collections dashboard', 'Collected per route user, cash / online, per customer', 'page', 'admin/route/collections.php', 1306),
  ('route.cash',        'route', 'Route Collection', 'bi-signpost-split', 'Cash handover', 'Confirm cash handed over by route users; daily cash in hand', 'page', 'admin/route/cash.php', 1307)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- roles that may not open Settings start without the new route admin pages (as in V061)
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.perm IN ('route.verify', 'route.collections', 'route.cash')
WHERE EXISTS (SELECT 1 FROM role_permissions d WHERE d.role_id = r.id AND d.allowed = 0 AND d.perm = 'settings.view');
