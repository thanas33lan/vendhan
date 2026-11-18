-- V020 Tamil / English: privilege for Settings → Language (default language + the shop's own Tamil phrases).
-- The phrases themselves live in lang/ta.txt and the `lang_custom_ta` setting; nothing else changes in the data.
INSERT INTO permissions (perm, module, module_label, module_icon, label, description, kind, pages, sort) VALUES
  ('settings.language', 'settings', 'Settings', 'bi-sliders', 'Language & Tamil text', 'Default language and Tamil words for the website and admin', 'action', NULL, 1205)
ON DUPLICATE KEY UPDATE module = VALUES(module), module_label = VALUES(module_label), module_icon = VALUES(module_icon), label = VALUES(label),
  description = VALUES(description), kind = VALUES(kind), pages = VALUES(pages), sort = VALUES(sort);

INSERT IGNORE INTO role_permissions (role_id, perm, allowed)
SELECT r.id, 'settings.language', 0 FROM roles r WHERE r.slug = 'staff';

INSERT IGNORE INTO settings (k, v) VALUES ('default_lang', 'en');
