-- V064 Route collection, phase 4: GPS tracking, live map, timeline, rank (docs/route-collection/phase-4-tracking-rank.md).
--   gps_points   where a route user was while on duty (Start Day … End Day): one point every few minutes from the
--                phone's on-duty service, stored on the phone when offline and uploaded later (client_uuid: never twice).
--                at = the phone's time of the point; battery in %.
--   permissions  route.live (live map and day timeline), route.rank (rank report).
CREATE TABLE IF NOT EXISTS gps_points (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  client_uuid VARCHAR(40) NOT NULL,
  user_id     INT NOT NULL,
  at          DATETIME NOT NULL,
  lat         DECIMAL(10,7) NOT NULL,
  lng         DECIMAL(10,7) NOT NULL,
  accuracy_m  INT NULL DEFAULT NULL,
  battery     TINYINT NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_gps_uuid (client_uuid),
  INDEX idx_gps_user_at (user_id, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('route.live', 'route', 'Route Collection', 'bi-signpost-split', 'Live map & timeline', 'Where route users are now, and the path and visits of any day', 'page', 'admin/route/live.php', 1308),
  ('route.rank', 'route', 'Route Collection', 'bi-signpost-split', 'Rank', 'Route users ranked: collection, visits, overdue, proof', 'page', 'admin/route/rank.php', 1309)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, p.perm, 0 FROM roles r JOIN permissions p ON p.perm IN ('route.live', 'route.rank')
WHERE EXISTS (SELECT 1 FROM role_permissions d WHERE d.role_id = r.id AND d.allowed = 0 AND d.perm = 'settings.view');
