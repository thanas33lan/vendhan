-- Public one-page website at the app root; the dashboard moved to admin/index.php.
-- Website content, theme and images live in the `settings` table (key site_content, JSON) — see includes/site.php.

UPDATE permissions SET pages = 'admin/index.php' WHERE perm = 'dashboard.view';

INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('site.manage', 'site', 'Website', 'bi-globe2', 'Manage the public website', 'Theme, colours, text and pictures of the shop website', 'page', 'admin/site/index.php', 1150)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

-- Staff may not change the website (admin can switch it on in Roles & privileges).
INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT id, 'site.manage', 0 FROM roles WHERE slug = 'staff';
